<?php

/*
 * A small ingest for the tests, run with `php -S`. It writes what it received
 * to INGEST_DIR. The files there steer the answer: `delay` (milliseconds),
 * `status` (answer the whole request with it), `body` (answer 200 with it) and
 * `statuses` (JSON, payload => status of that trace, null to leave it out).
 */

$directory = (string) getenv('INGEST_DIR');
$body = (string) file_get_contents('php://input');

$offset = 4;
$next = function () use ($body, &$offset): string {
    $length = unpack('N', substr($body, $offset, 4))[1];
    $part = substr($body, $offset + 4, $length);
    if (strlen($part) !== $length) {
        http_response_code(400);
        exit('short part');
    }
    $offset += 4 + $length;

    return $part;
};

$traces = [];
while ($offset < strlen($body)) {
    $header = json_decode($next(), true);
    $payload = $next();
    $traces[] = ['header' => $header, 'sha1' => sha1($payload), 'bytes' => strlen($payload),
        'start' => strlen($payload) > 200 ? '' : $payload];
}

$record = [
    'magic' => substr($body, 0, 4),
    'bytes' => strlen($body),
    'method' => $_SERVER['REQUEST_METHOD'],
    'path' => $_SERVER['REQUEST_URI'],
    'length' => $_SERVER['CONTENT_LENGTH'] ?? '',
    'authorization' => $_SERVER['HTTP_AUTHORIZATION'] ?? '',
    'type' => $_SERVER['CONTENT_TYPE'] ?? '',
    'traces' => $traces,
];
file_put_contents($directory . '/' . sprintf('request-%.6F-%d.json', microtime(true), getmypid()), json_encode($record, JSON_INVALID_UTF8_SUBSTITUTE));

usleep(1000 * (int) @file_get_contents($directory . '/delay'));

// Like the real ingest: the limit is on the whole body.
$status = strlen($body) > 16 * 1024 * 1024 ? 413 : (int) @file_get_contents($directory . '/status');
if ($status !== 0) {
    if ($status >= 300 && $status < 400) {
        header('Location: /elsewhere');
    }
    http_response_code($status);
    exit('markerH8 server error text');
}

if (is_file($directory . '/body')) {
    exit((string) file_get_contents($directory . '/body'));
}

// As the real ingest: a header over 1 KB fails the request.
foreach ($traces as $trace) {
    if (strlen((string) json_encode($trace['header'])) > 1024) {
        http_response_code(400);
        exit('header too long');
    }
}

$statuses = json_decode((string) @file_get_contents($directory . '/statuses'), true) ?: [];
$results = [];
foreach ($traces as $trace) {
    $code = array_key_exists($trace['start'], $statuses) ? $statuses[$trace['start']] : 202;
    if ($code !== null) {
        $results[] = ['id' => $trace['header']['id'], 'status' => $code];
    }
}

header('Content-Type: application/json');
echo json_encode(['results' => $results]);
