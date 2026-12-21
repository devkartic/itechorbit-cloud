<?php

use Smalot\PdfParser\Config;
use Smalot\PdfParser\Parser;

// Launched only by PdfKnowledge with a restricted PHP process; never boot Laravel,
// load application configuration, execute PDF actions, or inherit secret env vars.
require dirname(__DIR__).'/vendor/autoload.php';

try {
    $path = $argv[1] ?? '';
    if (! is_file($path) || filesize($path) > 2 * 1024 * 1024) {
        exit(2);
    }
    $config = new Config;
    $config->setDecodeMemoryLimit(8 * 1024 * 1024);
    $document = (new Parser([], $config))->parseFile($path);
    $pages = $document->getPages();
    if (count($pages) < 1 || count($pages) > 10) {
        exit(2);
    }
    $text = '';
    foreach ($pages as $page) {
        $text .= $page->getText()."\n";
        if (mb_strlen($text) > 8000) {
            exit(2);
        }
    }
    $text = trim($text);
    if ($text === '' || ! mb_check_encoding($text, 'UTF-8')) {
        exit(2);
    }
    echo json_encode(['text' => $text, 'pages' => count($pages)], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
} catch (Throwable) {
    exit(2);
}
