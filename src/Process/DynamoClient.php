<?php

declare(strict_types=1);

namespace Dynoxide\Process;

use Dynoxide\AwsEnvironment;
use Dynoxide\Exception\TableResetException;
use Dynoxide\Exception\TableResetTimeoutException;

/**
 * Just enough of a DynamoDB client for the package to call its own server,
 * with no AWS SDK. It speaks JSON 1.0 over a plain socket to the server's
 * loopback address, so proxy settings never apply, and each call has its own
 * timeout covering everything from connecting to the last byte. Dynoxide
 * checks the Authorization header is complete, never its signature, so the
 * header carries the package's dummy credentials and a signature of zeros.
 *
 * Every failure is a TableResetException naming the call and, where there is
 * one, the table.
 *
 * @internal
 */
final class DynamoClient
{
    private const TARGET_PREFIX = 'DynamoDB_20120810.';
    private const MAX_HEAD_BYTES = 65536;
    private const MAX_LINE_BYTES = 4096;
    private const BODY_EXCERPT_BYTES = 200;

    /** @var resource|null */
    private $socket = null;
    private string $buffer = '';
    private float $deadline = 0.0;
    private string $operation = '';
    private ?string $table = null;

    /** @param float $timeout seconds each call may take, from connecting to the last byte */
    public function __construct(
        private readonly string $host,
        private readonly int $port,
        private readonly float $timeout = 30.0,
    ) {
    }

    /**
     * Makes one call and returns the decoded answer.
     *
     * @param array<string, mixed> $input
     * @param string|null $table the table the call is about, for error messages
     * @return array<string, mixed>
     */
    public function call(string $operation, array $input, ?string $table = null): array
    {
        return $this->send($operation, $input, $table, false) ?? [];
    }

    /**
     * Like call(), but a table that doesn't exist (ResourceNotFoundException)
     * gives null rather than an exception, since a caller emptying tables
     * passes over those.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>|null
     */
    public function callOnTable(string $operation, array $input, string $table): ?array
    {
        return $this->send($operation, $input, $table, true);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>|null
     */
    private function send(string $operation, array $input, ?string $table, bool $missingIsNull): ?array
    {
        $this->operation = $operation;
        $this->table = $table;
        try {
            // An empty input is still a JSON object, which DynamoDB requires.
            $payload = json_encode($input === [] ? new \stdClass() : $input, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        } catch (\JsonException $e) {
            throw $this->fail("its {$operation} request couldn't be encoded as JSON ({$e->getMessage()})", $e);
        }

        [$status, $body] = $this->exchange($operation, $payload);

        if ($status >= 200 && $status < 300) {
            $decoded = $this->decode($body);
            if ($decoded === null) {
                throw $this->fail("Dynoxide's answer to {$operation} isn't a JSON object");
            }

            return $decoded;
        }

        $error = $this->decode($body);
        if ($error === null || !is_string($error['__type'] ?? null)) {
            throw $this->fail("Dynoxide answered {$operation} with HTTP {$status} and this body: " . self::excerpt($body));
        }
        $hash = strrpos($error['__type'], '#');
        $type = $hash === false ? $error['__type'] : substr($error['__type'], $hash + 1);
        if ($missingIsNull && $type === 'ResourceNotFoundException') {
            return null;
        }
        $message = is_string($error['message'] ?? null) ? $error['message'] : (is_string($error['Message'] ?? null) ? $error['Message'] : '');

        throw $this->fail("Dynoxide refused {$operation} with {$type}" . ($message === '' ? '' : ' (' . rtrim($message, '.') . ')'));
    }

    /** @return array{int, string} the status and the body */
    private function exchange(string $operation, string $payload): array
    {
        $this->deadline = microtime(true) + $this->timeout;
        $this->buffer = '';
        $address = str_contains($this->host, ':') ? "[{$this->host}]" : $this->host;
        error_clear_last();
        $socket = @stream_socket_client("tcp://{$address}:{$this->port}", $errno, $errstr, $this->timeout);
        if ($socket === false) {
            $this->checkDeadline();
            throw $this->fail(
                "couldn't connect to the Dynoxide server at {$address}:{$this->port} ("
                . ($errstr !== '' ? $errstr : (error_get_last()['message'] ?? 'unknown error'))
                . '). Check the server is still running',
            );
        }
        $this->socket = $socket;

        try {
            $date = gmdate('Ymd\THis\Z');
            $this->write(implode("\r\n", [
                'POST / HTTP/1.1',
                "Host: {$address}:{$this->port}",
                'Content-Type: application/x-amz-json-1.0',
                'X-Amz-Target: ' . self::TARGET_PREFIX . $operation,
                "X-Amz-Date: {$date}",
                'Authorization: AWS4-HMAC-SHA256 Credential=' . AwsEnvironment::ACCESS_KEY_ID . '/' . substr($date, 0, 8)
                    . '/' . AwsEnvironment::REGION . '/dynamodb/aws4_request, SignedHeaders=host;x-amz-date, Signature='
                    . str_repeat('0', 64),
                'User-Agent: dynoxide-php',
                'Content-Length: ' . strlen($payload),
                'Connection: close',
                '',
                '',
            ]) . $payload);

            [$status, $headers] = $this->head();

            return [$status, $this->body($headers)];
        } finally {
            fclose($socket);
            $this->socket = null;
        }
    }

    /** @return array<string, mixed>|null */
    private function decode(string $body): ?array
    {
        try {
            $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (\JsonException) {
            return null;
        }

        return is_array($decoded) && ($decoded === [] || !array_is_list($decoded)) ? $decoded : null;
    }

    private function write(string $data): void
    {
        while ($data !== '') {
            $this->arm();
            error_clear_last();
            $written = @fwrite($this->socket(), $data);
            $this->checkTimedOut();
            if ($written === false || $written === 0) {
                throw $this->fail(
                    "couldn't send {$this->operation} to the Dynoxide server ("
                    . (error_get_last()['message'] ?? 'the connection closed') . '). Check the server is still running',
                );
            }
            $data = substr($data, $written);
        }
    }

    /**
     * The status line and headers, skipping any 1xx responses.
     *
     * @return array{int, array<string, string>} the status and the headers, names in lower case
     */
    private function head(): array
    {
        while (true) {
            while (($end = strpos($this->buffer, "\r\n\r\n")) === false) {
                if (strlen($this->buffer) > self::MAX_HEAD_BYTES) {
                    throw $this->fail("the Dynoxide server's answer to {$this->operation} has headers that are too long");
                }
                if (!$this->pull()) {
                    throw $this->cutShort();
                }
            }
            $lines = explode("\r\n", substr($this->buffer, 0, $end));
            $this->buffer = substr($this->buffer, $end + 4);
            if (preg_match('#^HTTP/1\.[01] (\d{3})#', (string) array_shift($lines), $m) !== 1) {
                throw $this->fail("the Dynoxide server's answer to {$this->operation} isn't HTTP");
            }
            $status = (int) $m[1];
            if ($status >= 100 && $status < 200) {
                continue;
            }
            $headers = [];
            foreach ($lines as $line) {
                $colon = strpos($line, ':');
                if ($colon !== false) {
                    $headers[strtolower(trim(substr($line, 0, $colon)))] = trim(substr($line, $colon + 1));
                }
            }

            return [$status, $headers];
        }
    }

    /**
     * The body: chunked, or as long as Content-Length says, or up to the
     * connection closing when neither is given.
     *
     * @param array<string, string> $headers
     */
    private function body(array $headers): string
    {
        if (strtolower($headers['transfer-encoding'] ?? '') === 'chunked') {
            return $this->chunked();
        }
        $length = $headers['content-length'] ?? null;
        if ($length === null) {
            while ($this->pull()) {
            }

            return $this->buffer;
        }
        if (!ctype_digit($length)) {
            throw $this->fail("the Dynoxide server's answer to {$this->operation} has a malformed Content-Length");
        }
        // Stop once it has all arrived, whether or not the server closes.
        while (strlen($this->buffer) < (int) $length) {
            if (!$this->pull()) {
                throw $this->cutShort();
            }
        }

        return substr($this->buffer, 0, (int) $length);
    }

    private function chunked(): string
    {
        $body = '';
        while (true) {
            $size = trim(explode(';', $this->line(), 2)[0]);
            if ($size === '' || strlen($size) > 12 || !ctype_xdigit($size)) {
                throw $this->malformedChunk();
            }
            $left = (int) hexdec($size);
            if ($left === 0) {
                return $body;
            }
            while (strlen($this->buffer) < $left) {
                if (!$this->pull()) {
                    throw $this->cutShort();
                }
            }
            $body .= substr($this->buffer, 0, $left);
            $this->buffer = substr($this->buffer, $left);
            if ($this->line() !== '') {
                throw $this->malformedChunk();
            }
        }
    }

    private function line(): string
    {
        while (($end = strpos($this->buffer, "\r\n")) === false) {
            if (strlen($this->buffer) > self::MAX_LINE_BYTES) {
                throw $this->malformedChunk();
            }
            if (!$this->pull()) {
                throw $this->cutShort();
            }
        }
        $line = substr($this->buffer, 0, $end);
        $this->buffer = substr($this->buffer, $end + 2);

        return $line;
    }

    /** Reads what's there into the buffer; false once the connection has closed. */
    private function pull(): bool
    {
        $this->arm();
        error_clear_last();
        $data = @fread($this->socket(), 65536);
        $this->checkTimedOut();
        if ($data === false) {
            throw $this->fail(
                "reading the Dynoxide server's answer to {$this->operation} failed ("
                . (error_get_last()['message'] ?? 'unknown error') . ')',
            );
        }
        if ($data === '') {
            return !feof($this->socket());
        }
        $this->buffer .= $data;

        return true;
    }

    /** @return resource */
    private function socket()
    {
        if ($this->socket === null) {
            throw new \LogicException('No connection is open.');
        }

        return $this->socket;
    }

    private function arm(): void
    {
        $left = $this->checkDeadline();
        stream_set_timeout($this->socket(), (int) $left, (int) (fmod($left, 1.0) * 1e6));
    }

    /** The seconds left for this call; a timeout once there are none. */
    private function checkDeadline(): float
    {
        $left = $this->deadline - microtime(true);
        if ($left <= 0) {
            throw $this->timedOut();
        }

        return $left;
    }

    private function checkTimedOut(): void
    {
        if (stream_get_meta_data($this->socket())['timed_out']) {
            throw $this->timedOut();
        }
    }

    private function timedOut(): TableResetTimeoutException
    {
        return new TableResetTimeoutException($this->failure(
            "the Dynoxide server didn't answer {$this->operation} within " . self::seconds($this->timeout)
            . '. It may have hung; stop it and start another',
        ));
    }

    private function cutShort(): TableResetException
    {
        return $this->fail("the Dynoxide server closed the connection before it had answered {$this->operation} in full");
    }

    private function malformedChunk(): TableResetException
    {
        return $this->fail("the Dynoxide server's answer to {$this->operation} has a malformed chunk");
    }

    private function fail(string $why, ?\Throwable $previous = null): TableResetException
    {
        return new TableResetException($this->failure($why), 0, $previous);
    }

    /** @param string $why what went wrong, completing "Couldn't empty the table x: " */
    private function failure(string $why): string
    {
        $what = $this->table === null ? "list the server's tables" : "empty the table {$this->table}";

        return "Couldn't {$what}: {$why}.";
    }

    /** A number of seconds as messages give it: "0.5 seconds", "1 second", "10 seconds". */
    public static function seconds(float $seconds): string
    {
        $text = rtrim(rtrim(sprintf('%.3f', $seconds), '0'), '.');

        return $text . ($text === '1' ? ' second' : ' seconds');
    }

    private static function excerpt(string $body): string
    {
        $text = trim((string) preg_replace('/[^\x20-\x7e]+/', ' ', substr($body, 0, self::BODY_EXCERPT_BYTES)));
        if ($text === '') {
            return '(empty)';
        }

        return '"' . $text . (strlen($body) > self::BODY_EXCERPT_BYTES ? '...' : '') . '"';
    }
}
