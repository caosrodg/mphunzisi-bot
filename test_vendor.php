<?php
// Open http://localhost/mphuzitsi_2026/test_vendor.php  -> every line should say OK. Delete this file afterwards.
require __DIR__ . '/vendor/autoload.php';
header('Content-Type: text/plain');
$n = 'Smalot\\PdfParser\\';
$list = ['Parser', 'Document', 'PDFObject', 'Page', 'Pages', 'Font', 'Header', 'Config', 'Element', 'Element\\ElementArray',
         'Element\\ElementHexa', 'Font\\FontType0', 'Font\\FontTrueType', 'Encoding\\WinAnsiEncoding', 'Encoding\\EncodingLocator',
         'XObject\\Form', 'XObject\\Image', 'RawData\\RawDataParser', 'RawData\\FilterHelper', 'Exception\\EmptyPdfException'];
foreach ($list as $c) echo (class_exists($n . $c) ? 'OK   ' : 'FAIL ') . $c . "\n";
try { new \Smalot\PdfParser\Parser(); echo "OK   Parser can be created\n"; } catch (Throwable $e) { echo 'FAIL ' . $e->getMessage() . "\n"; }
echo "\nFiles in your project's vendor folder should now be 3.\n";
