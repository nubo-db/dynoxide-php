<?php

declare(strict_types=1);

namespace Dynoxide\Tests\Unit\Process;

use Dynoxide\Exception\TableResetException;
use Dynoxide\Exception\TableResetTimeoutException;
use Dynoxide\Process\DynamoClient;
use Dynoxide\Tests\Support\Served;
use Dynoxide\Tests\Support\TempDir;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DynamoClientTest extends TestCase
{
    use TempDir;

    private ?Served $served = null;

    protected function tearDown(): void
    {
        $this->served?->stop();
    }

    /** @param array<string, list<array<string, mixed>>> $routes by operation */
    private function serve(array $routes): Served
    {
        $prefixed = [];
        foreach ($routes as $operation => $responses) {
            $prefixed["DynamoDB_20120810.{$operation}"] = $responses;
        }

        return $this->served = Served::http($this->tempDir(), $prefixed);
    }

    private function client(Served $served, float $timeout = 5.0): DynamoClient
    {
        return new DynamoClient('127.0.0.1', $served->port(), $timeout);
    }

    public function testSendsADynamoDbRequestAndDecodesTheAnswer(): void
    {
        $served = $this->serve(['DescribeTable' => [['body' => '{"Table":{"TableName":"orders","ItemCount":3}}']]]);

        $answer = $this->client($served)->call('DescribeTable', ['TableName' => 'orders'], 'orders');

        self::assertSame(['Table' => ['TableName' => 'orders', 'ItemCount' => 3]], $answer);
        $request = $served->log()[0];
        self::assertSame(['POST', '/'], [$request['method'], $request['target']]);
        $headers = $request['headers'];
        self::assertSame('application/x-amz-json-1.0', $headers['content-type'] ?? null);
        self::assertSame('DynamoDB_20120810.DescribeTable', $headers['x-amz-target'] ?? null);
        self::assertMatchesRegularExpression('/^\d{8}T\d{6}Z$/', $headers['x-amz-date'] ?? '');
        self::assertMatchesRegularExpression(
            '#^AWS4-HMAC-SHA256 Credential=dynoxide/' . substr($headers['x-amz-date'] ?? '', 0, 8)
            . '/us-east-1/dynamodb/aws4_request, SignedHeaders=host;x-amz-date, Signature=0{64}$#',
            $headers['authorization'] ?? '',
        );
        self::assertSame('close', $headers['connection'] ?? null);
        self::assertSame('{"TableName":"orders"}', $request['body'] ?? null);
        self::assertSame((string) strlen('{"TableName":"orders"}'), $headers['content-length'] ?? null);
    }

    public function testSendsAnEmptyInputAsAnObject(): void
    {
        $served = $this->serve(['ListTables' => [['body' => '{"TableNames":[]}']]]);

        self::assertSame(['TableNames' => []], $this->client($served)->call('ListTables', []));
        self::assertSame('{}', $served->log()[0]['body'] ?? null);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function framings(): iterable
    {
        yield 'Content-Length' => [[]];
        yield 'chunked' => [['chunked' => true]];
    }

    /** @param array<string, mixed> $framing */
    #[DataProvider('framings')]
    public function testReadsTheBodyHoweverItsFramed(array $framing): void
    {
        $names = array_map(static fn (int $i): string => sprintf('table-%04d', $i), range(1, 300));
        $served = $this->serve(['ListTables' => [['body' => json_encode(['TableNames' => $names])] + $framing]]);

        self::assertSame(['TableNames' => $names], $this->client($served)->call('ListTables', []));
    }

    public function testARefusalNamesTheCallTheTableAndTheError(): void
    {
        $served = $this->serve(['Scan' => [['status' => 400, 'body' => json_encode([
            '__type' => 'com.amazon.coral.validate#ValidationException',
            'message' => 'Invalid ProjectionExpression.',
        ])]]]);

        $this->expectException(TableResetException::class);
        $this->expectExceptionMessage(
            "Couldn't empty the table orders: Dynoxide refused Scan with ValidationException (Invalid ProjectionExpression).",
        );

        $this->client($served)->call('Scan', ['TableName' => 'orders'], 'orders');
    }

    public function testAMissingTableIsAnErrorUnlessTheCallerPassesOverIt(): void
    {
        $served = $this->serve(['DescribeTable' => [['status' => 400, 'body' => json_encode([
            '__type' => 'com.amazonaws.dynamodb.v20120810#ResourceNotFoundException',
            'message' => 'Requested resource not found: Table: orders not found',
        ])]]]);
        $client = $this->client($served);

        self::assertNull($client->callOnTable('DescribeTable', ['TableName' => 'orders'], 'orders'));

        $this->expectException(TableResetException::class);
        $this->expectExceptionMessage('Dynoxide refused DescribeTable with ResourceNotFoundException (Requested resource not found: Table: orders not found).');
        $client->call('DescribeTable', ['TableName' => 'orders'], 'orders');
    }

    public function testAnErrorThatIsntJsonGivesTheStatusAndTheStartOfTheBody(): void
    {
        $served = $this->serve(['ListTables' => [['status' => 500, 'body' => '<html><body>Internal error</body></html>']]]);

        $this->expectException(TableResetException::class);
        $this->expectExceptionMessage(
            "Couldn't list the server's tables: Dynoxide answered ListTables with HTTP 500 and this body: \"<html><body>Internal error</body></html>\".",
        );

        $this->client($served)->call('ListTables', []);
    }

    public function testASuccessThatIsntJsonIsAnError(): void
    {
        $served = $this->serve(['ListTables' => [['body' => 'not json']]]);

        $this->expectException(TableResetException::class);
        $this->expectExceptionMessage("Couldn't list the server's tables: Dynoxide's answer to ListTables isn't a JSON object.");

        $this->client($served)->call('ListTables', []);
    }

    public function testAnAnswerCutShortIsAnError(): void
    {
        $served = $this->serve(['ListTables' => [['body' => '{"TableNames":["a","b"]}', 'truncate' => 5]]]);

        $this->expectException(TableResetException::class);
        $this->expectExceptionMessage('closed the connection before it had answered ListTables in full');

        $this->client($served)->call('ListTables', []);
    }

    public function testAServerThatNeverAnswersTimesOut(): void
    {
        $served = $this->serve(['Scan' => [['stall' => true]]]);
        $started = microtime(true);

        try {
            $this->client($served, 0.5)->call('Scan', ['TableName' => 'orders'], 'orders');
            self::fail('The call should have timed out.');
        } catch (TableResetException $e) {
            self::assertInstanceOf(TableResetTimeoutException::class, $e, 'so the extension can tell a hung server');
            self::assertSame(
                "Couldn't empty the table orders: the Dynoxide server didn't answer Scan within 0.5 seconds. It may have hung; stop it and start another.",
                $e->getMessage(),
            );
        }
        self::assertLessThan(3.0, microtime(true) - $started);
    }

    public function testAServerThatIsntListeningIsAnError(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($socket);
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        $this->expectException(TableResetException::class);
        $this->expectExceptionMessageMatches("/^Couldn't list the server's tables: couldn't connect to the Dynoxide server at 127\\.0\\.0\\.1:\\d+ \\(.+\\)\\. Check the server is still running\\.$/");

        // A generous timeout: a refused connection can take a moment on Windows.
        (new DynamoClient('127.0.0.1', (int) substr($name, strrpos($name, ':') + 1), 10.0))->call('ListTables', []);
    }

    public function testIgnoresProxySettings(): void
    {
        $served = $this->serve(['ListTables' => [['body' => '{"TableNames":["a"]}']]]);
        $saved = [];
        foreach (['HTTP_PROXY', 'http_proxy', 'ALL_PROXY'] as $name) {
            $saved[$name] = getenv($name);
            putenv("{$name}=http://127.0.0.1:1");
        }

        try {
            self::assertSame(['TableNames' => ['a']], $this->client($served)->call('ListTables', []));
        } finally {
            foreach ($saved as $name => $value) {
                putenv($value === false ? $name : "{$name}={$value}");
            }
        }
        self::assertCount(1, $served->log());
    }
}
