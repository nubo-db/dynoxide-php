<?php

declare(strict_types=1);

use Dynoxide\Tests\Support\ResetFixture;

// Each test that writes is followed by one that counts what's left, in one
// file so they run in order.

test('first', function (): void {
    ResetFixture::record('first');
    ResetFixture::write('passed');
    expect(true)->toBeTrue();
});

test('after a passing test', function (): void {
    expect(ResetFixture::record('after-passing'))->toBe(0);
});

test('writes then fails', function (): void {
    ResetFixture::record('failing');
    ResetFixture::write('failed');
    expect('failing on purpose')->toBe('');
});

test('after a failing test', function (): void {
    expect(ResetFixture::record('after-failing'))->toBe(0);
});

test('writes then errors', function (): void {
    ResetFixture::record('erroring');
    ResetFixture::write('errored');
    throw new \RuntimeException('erroring on purpose');
});

test('after an erroring test', function (): void {
    expect(ResetFixture::record('after-erroring'))->toBe(0);
});

describe('a set-up that writes then throws', function (): void {
    beforeEach(function (): void {
        ResetFixture::table();
        ResetFixture::write('from-set-up');
        throw new \RuntimeException('set-up failing on purpose');
    });

    test('never runs', function (): void {
        ResetFixture::record('set-up-body-ran');
    });
});

// Only records: what happens after a set-up error is what's being found out.
test('after a set-up that threw', function (): void {
    ResetFixture::record('after-set-up-error');
    expect(true)->toBeTrue();
});

describe('a set-up that writes then skips', function (): void {
    beforeEach(function (): void {
        ResetFixture::table();
        ResetFixture::write('from-skipped-set-up');
        $this->markTestSkipped('set-up skipping on purpose');
    });

    test('never runs', function (): void {
        ResetFixture::record('skipped-body-ran');
    });
});

// Only records, as after the set-up error.
test('after a set-up that skipped', function (): void {
    ResetFixture::record('after-set-up-skip');
    expect(true)->toBeTrue();
});
