<?php

// The event receiver of the benchmark. It writes each request for the path /events as one JSON line to the
// file /log/requests and accepts it. Another path answers 404.
//
// It does not check the signature and does no work: the benchmark measures the delivery of the platform.
// The functional tests of the delivery use the example merchant application "oxid-nova/merchant-server".
//
// "at" is the time of the receiver in seconds, for the delivery lag of the benchmark.

declare(strict_types=1);

$uri = $_SERVER['REQUEST_URI'] ?? null;
if (parse_url(is_string($uri) ? $uri : '/', PHP_URL_PATH) !== '/events') {
    http_response_code(404);

    return;
}
$header = $_SERVER['HTTP_X_PLATFORM_SIGNATURE'] ?? null;
$entry = [
    'path' => '/events',
    'signature' => is_string($header) ? $header : '',
    'body' => (string) file_get_contents('php://input'),
    'accepted' => true,
    'at' => microtime(true),
];
file_put_contents('/log/requests', json_encode($entry) . "\n", FILE_APPEND | LOCK_EX);
http_response_code(204);
