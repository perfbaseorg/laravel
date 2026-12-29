<?php

/*
 * A small ingest for the tests, run with `php -S`. It writes what it received
 * to INGEST_DIR, waits as long as the file `delay` says, and accepts every trace.
 */

$directory = (string) getenv('INGEST_DIR');
$body = (string) file_get_contents('php://input');

// Like the real ingest: the limit is on the whole body.
if (strlen($body) > 16 * 1024 * 1024) {
    http_response_code(413);
    exit('Payload too large');
}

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
    $traces[] = ['header' => $header, 'sha1' => sha1($payload), 'bytes' => strlen($payload)];
}

$record = [
    'magic' => substr($body, 0, 4),
    'method' => $_SERVER['REQUEST_METHOD'],
    'path' => $_SERVER['REQUEST_URI'],
    'authorization' => $_SERVER['HTTP_AUTHORIZATION'] ?? '',
    'type' => $_SERVER['CONTENT_TYPE'] ?? '',
    'traces' => $traces,
];
file_put_contents($directory . '/' . uniqid('request-', true) . '.json', json_encode($record));

usleep(1000 * (int) @file_get_contents($directory . '/delay'));

header('Content-Type: application/json');
echo json_encode(['results' => array_map(function (array $trace): array {
    return ['id' => $trace['header']['id'], 'status' => 202];
}, $traces)]);
