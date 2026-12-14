<?php

declare(strict_types=1);

// A server for the tests of the library's own HTTP client, run by PHP's built-in one:
// it answers with what it was sent, or the way its path asks it to.

$path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$seen = [
    'method' => $_SERVER['REQUEST_METHOD'] ?? '',
    'uri' => $_SERVER['REQUEST_URI'] ?? '',
    'headers' => array_change_key_case(getallheaders(), CASE_LOWER),
    'body' => file_get_contents('php://input'),
    'fields' => $_POST,
    'files' => array_map(
        static fn(array $file): array => [
            'name' => $file['name'],
            'type' => $file['type'],
            // In base 64: what a file holds is not always text JSON can carry.
            'contents' => array_map(static fn(string $path): string => base64_encode((string) file_get_contents($path)), (array) $file['tmp_name']),
        ],
        $_FILES,
    ),
];

if ($path === '/v1/slow') {
    usleep(700_000);
} elseif ($path === '/v1/moved') {
    http_response_code(302);
    header('Location: /v1/elsewhere');
} elseif ($path === '/v1/declined') {
    http_response_code(402);
    header('X-Request-Id: req_local');
    echo json_encode(['error' => ['type' => 'charge_error', 'code' => 'insufficient_funds', 'message' => 'Fondos insuficientes.']]);

    return;
} elseif ($path === '/v1/twice') {
    header('X-Note: a');
    header('X-Note: b', false);
} elseif ($path === '/v1/compressed') {
    header('Content-Encoding: gzip');
    echo gzencode((string) json_encode($seen));

    return;
} elseif ($path === '/v1/nothing') {
    http_response_code(204);

    return;
}

header('Content-Type: application/json');
header('X-Request-Id: req_local');
echo json_encode($seen);
