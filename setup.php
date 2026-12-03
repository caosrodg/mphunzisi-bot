<?php
declare(strict_types=1);
// setup.php: creates (or updates) every table. Run it once:
//   http://localhost/mphuzitsi-glok/setup.php?key=YOUR_SMS_WEBHOOK_SECRET
// The database named in config.php (DB_NAME) must already exist (create an empty one in phpMyAdmin).
// Delete this file when it shows all OK.
define('NO_SESSION', true);
require_once __DIR__ . '/config.php';
header('Content-Type: text/plain; charset=utf-8');

if (!webhook_key_ok()) {
    http_response_code(403);
    exit("Set SMS_WEBHOOK_SECRET in config.php to your own long random text, then open this page with ?key=THAT_TEXT on the end.\n");
}

$tables = [
    <<<'SQL'
CREATE TABLE IF NOT EXISTS schools (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(150) NOT NULL,
  district VARCHAR(60) NOT NULL,
  lat DECIMAL(9,6) NULL,
  lng DECIMAL(9,6) NULL,
  UNIQUE KEY uq_school (name, district)
) ENGINE=InnoDB
SQL,
    <<<'SQL'
CREATE TABLE IF NOT EXISTS users (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  username VARCHAR(30) NULL UNIQUE,            -- web users
  password_hash VARCHAR(255) NULL,
  phone VARCHAR(20) NULL UNIQUE,               -- SMS users, E.164 (+265...)
  full_name VARCHAR(100) NOT NULL DEFAULT '',
  role ENUM('teacher','admin') NOT NULL DEFAULT 'teacher',
  school_id INT UNSIGNED NULL,
  district VARCHAR(60) NOT NULL DEFAULT '',
  class_level VARCHAR(30) NOT NULL DEFAULT '',
  language ENUM('auto','en','ny') NOT NULL DEFAULT 'auto',   -- SMS answer language: auto = same as the question
  channel ENUM('web','sms') NOT NULL DEFAULT 'web',
  share_location TINYINT(1) NOT NULL DEFAULT 0,
  consent_at DATETIME NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  last_seen DATETIME NULL,
  FOREIGN KEY (school_id) REFERENCES schools(id) ON DELETE SET NULL
) ENGINE=InnoDB
SQL,
    <<<'SQL'
CREATE TABLE IF NOT EXISTS documents (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  title VARCHAR(255) NOT NULL,
  subject VARCHAR(80) NOT NULL DEFAULT '',
  class_level VARCHAR(30) NOT NULL DEFAULT '',
  uploaded_by INT UNSIGNED NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (uploaded_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB
SQL,
    <<<'SQL'
CREATE TABLE IF NOT EXISTS chunks (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  document_id INT UNSIGNED NOT NULL,
  page INT UNSIGNED NOT NULL DEFAULT 1,
  content TEXT NOT NULL,
  FULLTEXT KEY ft_content (content),
  FOREIGN KEY (document_id) REFERENCES documents(id) ON DELETE CASCADE
) ENGINE=InnoDB
SQL,
    <<<'SQL'
CREATE TABLE IF NOT EXISTS queries (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NULL,
  channel ENUM('web','sms') NOT NULL,
  question VARCHAR(500) NOT NULL,
  q_key CHAR(40) NOT NULL,                     -- same key for the same question worded slightly differently
  topic VARCHAR(80) NOT NULL DEFAULT 'General',
  source ENUM('books','web','both','none') NOT NULL DEFAULT 'none',
  school_id INT UNSIGNED NULL,
  district VARCHAR(60) NOT NULL DEFAULT '',
  class_level VARCHAR(30) NOT NULL DEFAULT '',
  lat DECIMAL(9,6) NULL,
  lng DECIMAL(9,6) NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  KEY k_created (created_at), KEY k_qkey (q_key), KEY k_topic (topic), KEY k_school (school_id), KEY k_user (user_id),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
  FOREIGN KEY (school_id) REFERENCES schools(id) ON DELETE SET NULL
) ENGINE=InnoDB
SQL,
    <<<'SQL'
CREATE TABLE IF NOT EXISTS sms_log (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  direction ENUM('in','out') NOT NULL,
  phone VARCHAR(20) NOT NULL,
  message VARCHAR(1000) NOT NULL,
  provider_id VARCHAR(100) NULL,
  status VARCHAR(60) NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_provider (direction, provider_id),
  KEY k_phone (phone), KEY k_created (created_at)
) ENGINE=InnoDB
SQL,
    <<<'SQL'
CREATE TABLE IF NOT EXISTS sms_session (
  user_id INT UNSIGNED PRIMARY KEY,
  last_question VARCHAR(500) NOT NULL,
  last_answer TEXT NOT NULL,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB
SQL,
    <<<'SQL'
CREATE TABLE IF NOT EXISTS broadcasts (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  created_by INT UNSIGNED NULL,
  message VARCHAR(500) NOT NULL,
  audience VARCHAR(255) NOT NULL,
  recipients INT UNSIGNED NOT NULL DEFAULT 0,
  sent INT UNSIGNED NOT NULL DEFAULT 0,
  failed INT UNSIGNED NOT NULL DEFAULT 0,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB
SQL,
];

try {
    $pdo = db();
    foreach ($tables as $sql) {
        $pdo->exec($sql);
        preg_match('/EXISTS (\w+)/', $sql, $m);
        echo "[ OK ] table {$m[1]}\n";
    }
    // Databases made from the first schema need this column.
    $has = $pdo->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'users' AND column_name = 'language'")->fetchColumn();
    if (!(int)$has) {
        $pdo->exec("ALTER TABLE users ADD COLUMN language ENUM('auto','en','ny') NOT NULL DEFAULT 'auto' AFTER class_level");
        echo "[ OK ] added users.language\n";
    }
    echo "\nAll done. Now delete setup.php, then open index.php.\n";
} catch (Throwable $e) {
    http_response_code(500);
    echo "[FAIL] " . $e->getMessage() . "\n\nCheck DB_HOST, DB_NAME, DB_USER and DB_PASS in config.php, and that the database exists.\n";
}
