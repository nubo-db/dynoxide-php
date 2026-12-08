<?php

declare(strict_types=1);

// A small HTTP or HTTPS server for download tests. It serves one connection at
// a time, which is all the downloader needs.
//
// Usage: php http-server.php <routes.json> <log.jsonl> [<tls-cert-and-key.pem>]
//
// Prints "PORT <n>" once listening. routes.json is read for every request, so a
// test can change it while the server runs. Each route is keyed by path:
//   {"status": 200, "file": "/path", "body": "text", "headers": {"Location": "..."},
//    "stall": true, "stallAfter": 100, "truncate": 100, "rename": ["/from", "/to"],
//    "drip": "head" | "body", "chunked": true, "continue": true, "keepOpen": true,
//    "raw": "bytes"}
// "drip" sends a header line or a body byte every 0.2 seconds, so no single read
// ever waits long. "chunked" sends the body in chunks of 1000 bytes; with
// "truncate" it stops part-way through. "continue" sends a 100 response first.
// "keepOpen" holds the connection open after the response. "raw" sends exactly
// the bytes given, as the whole response.
// A POST with an X-Amz-Target header is routed on the operation instead of
// the path: see http-responder.php.
// Each request is appended to the log as one JSON line: method, target, headers.

require __DIR__ . '/http-responder.php';

[$_, $routesFile, $logFile] = $argv;
$cert = $argv[3] ?? null;

$context = stream_context_create($cert === null ? [] : ['ssl' => [
    'local_cert' => $cert,
    'verify_peer' => false,
]]);
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
if ($server === false) {
    fwrite(STDERR, "listen failed: {$errstr}\n");
    exit(1);
}
$port = (int) substr((string) strrchr(stream_socket_get_name($server, false), ':'), 1);
fwrite(STDOUT, "PORT {$port}\n");
fflush(STDOUT);

while (true) {
    $conn = @stream_socket_accept($server, 3600);
    if ($conn === false) {
        continue;
    }
    if ($cert !== null) {
        stream_set_blocking($conn, true);
        if (@stream_socket_enable_crypto($conn, true, STREAM_CRYPTO_METHOD_TLS_SERVER) !== true) {
            fclose($conn);
            continue;
        }
    }
    serve($conn, $routesFile, $logFile);
}
