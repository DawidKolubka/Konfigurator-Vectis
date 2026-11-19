<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$count = 0;
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__))) as $file) {
    if ($file->getExtension() !== 'php') continue;
    token_get_all(file_get_contents($file->getPathname()), TOKEN_PARSE);
    $count++;
}
echo "PASS: $count PHP files parsed.\n";
