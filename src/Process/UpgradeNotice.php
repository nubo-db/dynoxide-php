<?php

declare(strict_types=1);

namespace Dynoxide\Process;

/**
 * Watches a starting server's stderr for the line saying it's upgrading its
 * database, which Dynoxide 1.9.0 and later print before an upgrade that can
 * outlast the ready timeout (launcher contract 3). Only the start of a line
 * counts, and the rest of it can change. Each call reads on from where the
 * last one stopped.
 *
 * @internal
 */
final class UpgradeNotice
{
    public const LINE_START = 'Dynoxide is upgrading this database';

    private int $offset = 0;

    /** The start of the line still being written, which is all a match needs. */
    private string $partial = '';

    private bool $seen = false;

    public function __construct(private readonly string $stderrFile)
    {
    }

    /** Whether a line written so far starts with LINE_START. Once true, stays true. */
    public function seen(): bool
    {
        if ($this->seen) {
            return true;
        }
        $chunk = (string) @file_get_contents($this->stderrFile, false, null, $this->offset, 65536);
        $this->offset += strlen($chunk);
        $lines = explode("\n", $this->partial . $chunk);
        $this->partial = substr((string) array_pop($lines), 0, strlen(self::LINE_START));
        $lines[] = $this->partial;
        foreach ($lines as $line) {
            if (str_starts_with($line, self::LINE_START)) {
                return $this->seen = true;
            }
        }

        return false;
    }
}
