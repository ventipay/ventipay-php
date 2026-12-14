<?php

declare(strict_types=1);

// A server that writes its answers byte by byte, for what PHP's built-in one cannot say or do:
// an interim answer before the real one, an answer that is not HTTP at all, and a connection
// kept open for the next request.

$server = stream_socket_server("tcp://127.0.0.1:{$argv[1]}");
if ($server === false) {
    exit(1);
}
$answer = static fn(string $body, string $connection): string => "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nX-Request-Id: req_final\r\n"
    . 'Content-Length: ' . strlen($body) . "\r\nConnection: {$connection}\r\n\r\n{$body}";
$connections = 0;

while (true) {
    $connection = @stream_socket_accept($server, -1);
    if ($connection === false) {
        continue;
    }
    $connections++;
    // A client that keeps its connection and never closes it does not keep the server from the next one.
    stream_set_timeout($connection, 2);
    while (true) {
        $request = '';
        while (!str_contains($request, "\r\n\r\n")) {
            $chunk = fread($connection, 8192);
            if ($chunk === false || $chunk === '') {
                break 2;
            }
            $request .= $chunk;
        }
        if (!str_contains($request, ' /v1/connection ')) {
            fwrite($connection, match (true) {
                str_contains($request, ' /v1/garbage ') => "garbage\r\n\r\n",
                default => "HTTP/1.1 103 Early Hints\r\nX-Interim: 1\r\nX-Request-Id: req_interim\r\n\r\n" . $answer('{"id":"chk_1"}', 'close'),
            });

            break;
        }
        // Which connection the request came over, counted from the first the server took.
        fwrite($connection, $answer((string) json_encode(['connection' => $connections]), 'keep-alive'));
    }
    fclose($connection);
}
