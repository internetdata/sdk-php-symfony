<?php

declare(strict_types=1);

// A stand-in for an API whose key is past its quota, run under `php -S`: every request
// is a `429` with no `Retry-After` and the body the shared corpus holds for it, and one
// line of `requests.jsonl` in `FAKE_API_DIR` records it.

$dir = (string) getenv('FAKE_API_DIR');
file_put_contents($dir . '/requests.jsonl', json_encode([
    'path' => parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH),
]) . "\n", FILE_APPEND);

$corpus = json_decode((string) file_get_contents(__DIR__ . '/../testdata/testdata.json'), true);
http_response_code($corpus['middleware']['quotaSpent']['status']);
header('Content-Type: application/json');
echo json_encode($corpus['middleware']['quotaSpent']['body']);
