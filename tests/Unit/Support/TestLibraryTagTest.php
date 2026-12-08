<?php

declare(strict_types=1);

namespace FolderFolio\Tests\Unit\Support;

use PHPUnit\Framework\TestCase;

/**
 * Which wordpress-develop tag holds a release's test library.
 *
 * WordPress 7.2 came out on 8 Dec 2026. CI's "latest" became 7.2,
 * `bin/setup-wp-tests.sh` asked GitHub for the tag `7.2`, and every PHP job
 * failed on a 404 before a single test ran: that repository tags a release
 * with three parts, `7.2.0`. A two-part version is the state of "latest" for
 * the weeks between every x.y and its x.y.1.
 */
final class TestLibraryTagTest extends TestCase
{
    private function tag(string $version): string
    {
        $output = [];
        $status = 1;
        exec('bash ' . escapeshellarg(dirname(__DIR__, 3) . '/bin/setup-wp-tests.sh') . ' --tag ' . escapeshellarg($version) . ' 2>&1', $output, $status);

        $this->assertSame(0, $status, implode("\n", $output));

        return implode("\n", $output);
    }

    public function test_a_release_with_two_parts_is_tagged_with_three(): void
    {
        $this->assertSame('7.2.0', $this->tag('7.2'));
        $this->assertSame('6.4.0', $this->tag('6.4'));
        $this->assertSame('10.0.0', $this->tag('10.0'));
    }

    public function test_a_release_with_three_parts_is_its_own_tag(): void
    {
        $this->assertSame('7.1.5', $this->tag('7.1.5'));
        $this->assertSame('6.9.12', $this->tag('6.9.12'));
    }

    public function test_asking_for_the_tag_downloads_nothing(): void
    {
        // The whole script would make var/ and fetch a core; --tag answers
        // and stops. Shown by how long it takes.
        $started = microtime(true);
        $this->tag('7.2');
        $this->assertLessThan(2.0, microtime(true) - $started);
    }
}
