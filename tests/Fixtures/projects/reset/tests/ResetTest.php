<?php

declare(strict_types=1);

use Dynoxide\Tests\Support\ResetFixture;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * Each test that writes is followed by one that counts what's left. They're
 * in one file, run in order, since ParaTest shares out whole files.
 */
final class ResetTest extends TestCase
{
    protected function setUp(): void
    {
        if ($this->name() === 'testSetUpWritesThenThrows') {
            ResetFixture::table();
            ResetFixture::write('from-set-up');
            throw new \RuntimeException('set-up failing on purpose');
        }
        if ($this->name() === 'testSetUpWritesThenSkips') {
            ResetFixture::table();
            ResetFixture::write('from-skipped-set-up');
            $this->markTestSkipped('set-up skipping on purpose');
        }
        if ($this->name() === 'testSetUpWritesThenIsIncomplete') {
            ResetFixture::table();
            ResetFixture::write('from-incomplete-set-up');
            $this->markTestIncomplete('set-up incomplete on purpose');
        }
    }

    public function testFirst(): void
    {
        ResetFixture::record('first');
        ResetFixture::write('passed');
        $this->addToAssertionCount(1);
    }

    public function testAfterAPassingTest(): void
    {
        self::assertSame(0, ResetFixture::record('after-passing'));
    }

    public function testWritesThenFails(): void
    {
        ResetFixture::record('failing');
        ResetFixture::write('failed');
        self::fail('failing on purpose');
    }

    public function testAfterAFailingTest(): void
    {
        self::assertSame(0, ResetFixture::record('after-failing'));
    }

    public function testWritesThenErrors(): void
    {
        ResetFixture::record('erroring');
        ResetFixture::write('errored');
        throw new \RuntimeException('erroring on purpose');
    }

    public function testAfterAnErroringTest(): void
    {
        self::assertSame(0, ResetFixture::record('after-erroring'));
    }

    public function testSetUpWritesThenThrows(): void
    {
        ResetFixture::record('set-up-body-ran');
    }

    /** Only records: what happens after a set-up error is what's being found out. */
    public function testAfterASetUpThatThrew(): void
    {
        ResetFixture::record('after-set-up-error');
        $this->addToAssertionCount(1);
    }

    public function testSetUpWritesThenSkips(): void
    {
        ResetFixture::record('skipped-body-ran');
    }

    /** Only records, as after the set-up error. */
    public function testAfterASetUpThatSkipped(): void
    {
        ResetFixture::record('after-set-up-skip');
        $this->addToAssertionCount(1);
    }

    public function testSetUpWritesThenIsIncomplete(): void
    {
        ResetFixture::record('incomplete-body-ran');
    }

    /** Only records, as after the set-up error. */
    public function testAfterASetUpThatWasIncomplete(): void
    {
        ResetFixture::record('after-set-up-incomplete');
        $this->addToAssertionCount(1);
    }

    #[RunInSeparateProcess]
    public function testWritesInASeparateProcess(): void
    {
        ResetFixture::record('separate-process');
        ResetFixture::write('separate-process');
        $this->addToAssertionCount(1);
    }

    /** Only records, as after the set-up error. */
    public function testAfterASeparateProcess(): void
    {
        ResetFixture::record('after-separate-process');
        $this->addToAssertionCount(1);
    }
}
