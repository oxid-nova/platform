<?php

// A merchant application for the container tests. It writes each request for one of its two paths as one
// JSON line to the file /log/requests, and answers as the path says. Another path answers 404.
//
//
//   /events     accepts each event
//   /verified   accepts an event only with a valid signature for the signing key in the file /log/key
//
// "at" is the time of the receiver in seconds, for the delivery lag of the benchmark.

declare(strict_types=1);

$uri = $_SERVER['REQUEST_URI'] ?? null;
$path = (string) parse_url(is_string($uri) ? $uri : '/', PHP_URL_PATH);
$body = (string) file_get_contents('php://input');
$header = $_SERVER['HTTP_X_PLATFORM_SIGNATURE'] ?? null;
$signature = is_string($header) ? $header : '';
$key = trim((string) @file_get_contents('/log/key'));

$accepted = match ($path) {
    '/events' => true,
    '/verified' => $key !== '' && hash_equals('sha256=' . hash_hmac('sha256', $body, $key), $signature),
    default => null,
};
if ($accepted === null) {
    http_response_code(404);

    return;
}
$entry = ['path' => $path, 'signature' => $signature, 'body' => $body, 'accepted' => $accepted];
$entry['at'] = microtime(true);
file_put_contents('/log/requests', json_encode($entry) . "\n", FILE_APPEND | LOCK_EX);
http_response_code($accepted ? 204 : 503);
