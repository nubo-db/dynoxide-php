<?php

declare(strict_types=1);

namespace Dynoxide\Tests\Support;

/**
 * Used by the tests in tests/Fixtures/projects/reset and reset-pest, which
 * check the extension's reset parameter: writes items to one table and
 * records, as a JSON line in the file FIXTURE_REPORT names, how many items a
 * test found there when it began.
 */
final class ResetFixture
{
    public const TABLE = 'reset_items';

    /** Creates the table if it isn't there yet. Reset empties tables; it doesn't drop them. */
    public static function table(): void
    {
        [$status, $body] = Dynamo::call(self::endpoint(), 'CreateTable', [
            'TableName' => self::TABLE,
            'AttributeDefinitions' => [['AttributeName' => 'id', 'AttributeType' => 'S']],
            'KeySchema' => [['AttributeName' => 'id', 'KeyType' => 'HASH']],
            'BillingMode' => 'PAY_PER_REQUEST',
        ], 10.0);
        if ($status !== 200 && !str_ends_with((string) ($body['__type'] ?? ''), 'ResourceInUseException')) {
            throw new \RuntimeException('CreateTable failed: ' . json_encode($body));
        }
    }

    public static function write(string $id): void
    {
        [$status, $body] = Dynamo::call(self::endpoint(), 'PutItem', [
            'TableName' => self::TABLE,
            'Item' => ['id' => ['S' => $id]],
        ], 10.0);
        if ($status !== 200) {
            throw new \RuntimeException('PutItem failed: ' . json_encode($body));
        }
    }

    /** Records how many items the table holds, and returns the count. */
    public static function record(string $label): int
    {
        self::table();
        [$status, $body] = Dynamo::call(self::endpoint(), 'Scan', ['TableName' => self::TABLE, 'Select' => 'COUNT'], 10.0);
        if ($status !== 200) {
            throw new \RuntimeException('Scan failed: ' . json_encode($body));
        }
        $count = (int) $body['Count'];
        file_put_contents((string) getenv('FIXTURE_REPORT'), json_encode([
            'label' => $label,
            'count' => $count,
            'pid' => getmypid(),
            'phpunit' => \PHPUnit\Runner\Version::id(),
        ]) . "\n", FILE_APPEND | LOCK_EX);

        return $count;
    }

    private static function endpoint(): string
    {
        return (string) getenv('AWS_ENDPOINT_URL_DYNAMODB');
    }
}
