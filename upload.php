<?php
declare(strict_types=1);
require __DIR__ . '/config.php';
require __DIR__ . '/vendor/autoload.php'; // composer require smalot/pdfparser

$admin = require_admin();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(['error' => 'POST required.'], 405);
csrf_guard();
set_time_limit(300);

$f = $_FILES['file'] ?? null;
if (!$f || $f['error'] !== UPLOAD_ERR_OK) out(['error' => 'Upload failed. Check the file size limit in php.ini.'], 400);
if ($f['size'] > MAX_UPLOAD_BYTES) out(['error' => 'File is too large.'], 413);

$mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
$pages = []; // page number => text

if ($mime === 'application/pdf') {
    $pdf = (new \Smalot\PdfParser\Parser())->parseFile($f['tmp_name']);
    foreach ($pdf->getPages() as $i => $page) {
        $pages[$i + 1] = $page->getText();
    }
} elseif ($mime === 'text/plain') {
    $pages[1] = (string)file_get_contents($f['tmp_name']);
} else {
    out(['error' => 'Only PDF or plain text files are allowed.'], 415);
}

$title = trim((string)($_POST['title'] ?? '')) ?: pathinfo($f['name'], PATHINFO_FILENAME);
$title = mb_substr($title, 0, 255);

$pdo = db();
$pdo->beginTransaction();
$subject = mb_substr(trim((string)($_POST['subject'] ?? '')), 0, 80);
$classLevel = mb_substr(trim((string)($_POST['class_level'] ?? '')), 0, 30);
$pdo->prepare('INSERT INTO documents (title, subject, class_level, uploaded_by) VALUES (?, ?, ?, ?)')->execute([$title, $subject, $classLevel, $admin['id']]);
$docId = (int)$pdo->lastInsertId();
$ins = $pdo->prepare('INSERT INTO chunks (document_id, page, content) VALUES (?, ?, ?)');

$count = 0;
foreach ($pages as $pageNo => $text) {
    $words = preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY);
    for ($i = 0; $i < count($words); $i += 90) {
        $part = implode(' ', array_slice($words, $i, 120));
        if (mb_strlen($part) < 40) continue;
        $ins->execute([$docId, $pageNo, $part]);
        $count++;
    }
}
if ($count === 0) {
    $pdo->rollBack();
    out(['error' => 'No readable text found. Scanned PDFs need OCR first.'], 422);
}
$pdo->commit();
out(['ok' => true, 'document_id' => $docId, 'title' => $title, 'passages' => $count], 201);
