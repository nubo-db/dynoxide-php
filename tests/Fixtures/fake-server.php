<?php

// A stand-in for `dynoxide serve`, run through PHP so it works on every
// platform. FAKE_MODE picks the behaviour. FAKE_RECORD, if set, is a file that
// gets the arguments, the variable named 606356171, and the names of any
// variables that are DYNOXIDE_ENCRYPTION_KEY in some case. FAKE_MARKER, if
// set, is written when stdin reaches end-of-file. FAKE_STDERR, if set, is a
// line written to stderr before anything else, and FAKE_DELAY the seconds
// waited after it, in every mode; with FAKE_SPLIT set, the line is written
// in two parts a moment apart.

declare(strict_types=1);

$mode = getenv('FAKE_MODE') ?: 'ready';
$record = getenv('FAKE_RECORD');
if ($record !== false && $record !== '') {
    file_put_contents($record, json_encode([
        'args' => array_slice($argv, 1),
        'numbered' => getenv('606356171'),
        'encryptionKeys' => array_values(array_filter(
            array_keys(getenv()),
            static fn ($name): bool => strcasecmp((string) $name, 'DYNOXIDE_ENCRYPTION_KEY') === 0,
        )),
    ]));
}

$first = getenv('FAKE_STDERR');
if ($first !== false && $first !== '') {
    if (getenv('FAKE_SPLIT')) {
        fwrite(STDERR, substr($first, 0, 20));
        usleep(300_000);
        $first = substr($first, 20);
    }
    fwrite(STDERR, $first . "\n");
}
usleep((int) ((float) (getenv('FAKE_DELAY') ?: 0) * 1e6));

$ready = static function (int $port = 54321, string $host = '127.0.0.1'): void {
    // Field order differs from the engine's, and there's a field the package doesn't know.
    fwrite(STDOUT, json_encode([
        'port' => $port, 'something_new' => true, 'event' => 'ready', 'schema' => 1, 'version' => '1.7.0',
        'host' => $host, 'endpoint' => "http://{$host}:{$port}", 'pid' => getmypid(),
    ]) . "\n");
};

$untilEndOfInput = static function (): never {
    while (fgets(STDIN) !== false) {
    }
    $marker = getenv('FAKE_MARKER');
    if ($marker !== false && $marker !== '') {
        file_put_contents($marker, 'stdin closed');
    }
    exit(0);
};

switch ($mode) {
    case 'ready':
        fwrite(STDERR, "Dynoxide listening on http://127.0.0.1:54321\n");
        $ready();
        $untilEndOfInput();

    case 'silent':
        fwrite(STDERR, "still warming up\n");
        $untilEndOfInput();

    // What the engine prints and exits with when its --port is taken.
    case 'port-in-use':
        $port = $argv[array_search('--port', $argv, true) + 1];
        fwrite(STDERR, "error: port {$port} is already in use (detected listener on 127.0.0.1:{$port})\n");
        exit(4);

    case 'exit':
        fwrite(STDERR, "boom: the database is locked\n");
        exit((int) (getenv('FAKE_EXIT_CODE') ?: 3));

    case 'garbage-noisy':
        fwrite(STDERR, "error: unexpected argument\n");
        fwrite(STDOUT, "Dynoxide is starting\n");
        $untilEndOfInput();

    // An older binary reporting a port that can't be right.
    case 'legacy-badport':
        fwrite(STDERR, "Dynoxide listening on http://127.0.0.1:99999\n");
        $untilEndOfInput();

    case 'garbage':
        fwrite(STDOUT, "Dynoxide is starting\n");
        $untilEndOfInput();

    case 'port0':
        $ready(0);
        $untilEndOfInput();

    case 'wide':
        $ready(54321, '0.0.0.0');
        $untilEndOfInput();

    // Ignores stdin, so only a signal or a kill stops it.
    case 'deaf':
        $ready();
        while (true) {
            sleep(1);
        }

    // A binary from before --ready-json: says where it's listening on stderr
    // and answers GET /.
    // legacy-split writes its listening line in two parts, breaking it inside
    // the port number.
    case 'legacy':
    case 'legacy-mute':
    case 'legacy-split':
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr((string) stream_socket_get_name($server, false), strrpos((string) stream_socket_get_name($server, false), ':') + 1);
        if ($mode === 'legacy-split') {
            fwrite(STDERR, 'Dynoxide listening on http://127.0.0.1:' . substr((string) $port, 0, 1));
            usleep(500_000);
            fwrite(STDERR, substr((string) $port, 1) . "\n");
        } else {
            fwrite(STDERR, "Dynoxide listening on http://127.0.0.1:{$port}\n");
        }
        while (true) {
            $client = @stream_socket_accept($server, 60);
            if ($client === false) {
                continue;
            }
            fgets($client);
            fwrite($client, $mode !== 'legacy-mute' ? "HTTP/1.1 200 OK\r\nContent-Length: 0\r\n\r\n" : "HTTP/1.1 503 Busy\r\nContent-Length: 0\r\n\r\n");
            fclose($client);
        }

    // Answers DynamoDB calls through http-responder.php, with the routes in
    // the file FAKE_ROUTES and each request logged to FAKE_LOG. Stops once
    // stdin closes, except on Windows, which can't wait on a pipe.
    case 'dynamo':
        require __DIR__ . '/http-responder.php';
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string) stream_socket_get_name($server, false);
        $ready((int) substr($name, strrpos($name, ':') + 1));
        $windows = PHP_OS_FAMILY === 'Windows';
        while (true) {
            $read = $windows ? [$server] : [$server, STDIN];
            $none = null;
            if (@stream_select($read, $none, $none, 1) < 1) {
                continue;
            }
            if (in_array(STDIN, $read, true) && fgets(STDIN) === false) {
                exit(0);
            }
            if (in_array($server, $read, true) && ($client = @stream_socket_accept($server, 0)) !== false) {
                serve($client, (string) getenv('FAKE_ROUTES'), (string) getenv('FAKE_LOG'));
            }
        }

    default:
        fwrite(STDERR, "unknown FAKE_MODE {$mode}\n");
        exit(64);
}
