<?php

declare(strict_types=1);

// The request handling behind http-server.php, and behind fake-server.php's
// dynamo mode, which answers DynamoDB calls.
//
// A POST with an X-Amz-Target header is a DynamoDB call. Its route is the list
// under the target's name, such as "DynamoDB_20120810.Scan": the first call
// gets the first entry, the next call the next, and once the list runs out the
// last entry answers every call after it. Each entry takes the same keys as a
// route by path. These calls also log their request body as "body".

/** @param resource $conn */
function serve($conn, string $routesFile, string $logFile): void
{
    stream_set_timeout($conn, 5);
    $head = '';
    while (!str_contains($head, "\r\n\r\n")) {
        $line = fgets($conn);
        if ($line === false) {
            fclose($conn);

            return;
        }
        $head .= $line;
    }

    $lines = explode("\r\n", trim($head));
    [$method, $target] = explode(' ', array_shift($lines)) + [1 => ''];
    $headers = [];
    foreach ($lines as $line) {
        [$name, $value] = explode(':', $line, 2) + [1 => ''];
        $headers[strtolower(trim($name))] = trim($value);
    }
    $routes = json_decode((string) file_get_contents($routesFile), true) ?: [];
    $operation = $method === 'POST' ? ($headers['x-amz-target'] ?? null) : null;
    if ($operation === null) {
        file_put_contents($logFile, json_encode(['method' => $method, 'target' => $target, 'headers' => $headers]) . "\n", FILE_APPEND | LOCK_EX);
        $path = parse_url($target, PHP_URL_PATH) ?: $target;
        $route = $routes[$path] ?? ['status' => 404, 'body' => 'not found'];
    } else {
        $body = '';
        $length = (int) ($headers['content-length'] ?? 0);
        while (strlen($body) < $length && ($piece = fread($conn, $length - strlen($body))) !== false && $piece !== '') {
            $body .= $piece;
        }
        file_put_contents($logFile, json_encode(['method' => $method, 'target' => $target, 'headers' => $headers, 'body' => $body]) . "\n", FILE_APPEND | LOCK_EX);

        // How many calls of each operation this process has answered.
        static $answered = [];
        $calls = $answered[$operation] ?? 0;
        $answered[$operation] = $calls + 1;
        $list = $routes[$operation] ?? [['status' => 400, 'body' => json_encode(['__type' => 'test#UnknownOperationException', 'message' => "No route for {$operation}"])]];
        $route = $list[min($calls, count($list) - 1)];
    }

    // Lets a test make something happen mid-download, such as another
    // process finishing its install.
    if (isset($route['rename']) && file_exists($route['rename'][0])) {
        rename($route['rename'][0], $route['rename'][1]);
    }

    if (isset($route['raw'])) {
        fwrite($conn, (string) $route['raw']);
        fclose($conn);

        return;
    }

    if (!empty($route['stall'])) {
        sleep(30);
        fclose($conn);

        return;
    }

    $body = isset($route['file']) ? (string) file_get_contents($route['file']) : (string) ($route['body'] ?? '');
    $status = (int) ($route['status'] ?? 200);
    if (!empty($route['continue'])) {
        fwrite($conn, "HTTP/1.1 100 Continue\r\n\r\n");
    }

    if (($route['drip'] ?? null) === 'head') {
        fwrite($conn, "HTTP/1.1 200 X\r\n");
        for ($i = 0; $i < 150 && @fwrite($conn, "X-Drip-{$i}: x\r\n") !== false; $i++) {
            usleep(200_000);
        }
        fclose($conn);

        return;
    }

    if (!empty($route['chunked'])) {
        $out = "HTTP/1.1 {$status} X\r\nTransfer-Encoding: chunked\r\nConnection: close\r\n\r\n";
        foreach (str_split($body, 1000) as $piece) {
            $out .= dechex(strlen($piece)) . "; ext=1\r\n{$piece}\r\n";
        }
        $out .= "0\r\n\r\n";
        fwrite($conn, isset($route['truncate']) ? substr($out, 0, (int) $route['truncate']) : $out);
        fclose($conn);

        return;
    }

    $out = "HTTP/1.1 {$status} X\r\nContent-Length: " . strlen($body) . "\r\nConnection: close\r\n";
    foreach ($route['headers'] ?? [] as $name => $value) {
        $out .= "{$name}: {$value}\r\n";
    }
    $out .= "\r\n";

    if (($route['drip'] ?? null) === 'body') {
        fwrite($conn, $out);
        for ($i = 0; $i < strlen($body) && @fwrite($conn, $body[$i]) !== false; $i++) {
            usleep(200_000);
        }
        fclose($conn);

        return;
    }
    if (isset($route['truncate'])) {
        $body = substr($body, 0, (int) $route['truncate']);
    }
    if (isset($route['stallAfter'])) {
        // Headers and the start of the body, then nothing.
        fwrite($conn, $out . substr($body, 0, (int) $route['stallAfter']));
        sleep(30);
        fclose($conn);

        return;
    }
    fwrite($conn, $out . $body);
    if (!empty($route['keepOpen'])) {
        sleep(30);
    }
    fclose($conn);
}
