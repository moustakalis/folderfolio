<?php

declare(strict_types=1);

namespace FolderFolio\Tests\Unit\Modules\Import;

use FolderFolio\Modules\Import\Runner;
use PHPUnit\Framework\TestCase;

/**
 * What the database's answer to `GET_LOCK()` means for an import's batch.
 *
 * One batch runs at a time (review M5), under a named database lock. The
 * check used to be `'1' ===`. On WordPress Playground — SQLite, and the
 * plugin's own preview on wordpress.org — there are no named locks and the
 * call is answered with the text `1=1`; nothing equal to `'1'` ever came
 * back, so **no batch ever ran**. The run sat at nought, the wizard polled,
 * and nothing said why. CI found it on 8 Dec 2026: five browser tests, the
 * first run with the driver that hands that text back as it is.
 */
final class ImportLockTest extends TestCase
{
    public function test_the_lock_is_this_batchs(): void
    {
        $this->assertTrue(Runner::lockGranted('1'));
        $this->assertTrue(Runner::lockGranted(1));
    }

    public function test_somebody_else_has_it(): void
    {
        // The one answer that means another batch is running.
        $this->assertFalse(Runner::lockGranted('0'));
        $this->assertFalse(Runner::lockGranted(0));
        $this->assertFalse(Runner::lockGranted(" 0\n"));
    }

    public function test_a_database_with_no_named_locks_runs_without_one(): void
    {
        // WordPress's SQLite driver, as it answers today.
        $this->assertTrue(Runner::lockGranted('1=1'));
        // A driver that does not know the function at all: the query fails.
        $this->assertTrue(Runner::lockGranted(null));
        $this->assertTrue(Runner::lockGranted(''));
        $this->assertTrue(Runner::lockGranted(false));
    }
}
