<?php

declare(strict_types=1);

namespace FolderFolio\Tests\Unit\Admin;

use FolderFolio\Admin\FolderDownload;
use PHPUnit\Framework\TestCase;

/**
 * Which bytes of a ZIP a `Range` header asks for (tier 2 item 11; security
 * audit, R1).
 *
 * A browser's Resume sends one range and an `If-Range`. Everything else that
 * can be written in the header is either the whole archive or a 416 — never a
 * 206 that names bytes which do not exist.
 */
final class FolderDownloadRangeTest extends TestCase
{
    private const LENGTH = 1000;
    private const ETAG = '"abc"';

    /** @return array{0: int, 1: int}|null */
    private function range(string $header, string $ifRange = ''): ?array
    {
        return FolderDownload::range($header, $ifRange, self::LENGTH, self::ETAG);
    }

    public function test_the_ranges_a_resume_sends(): void
    {
        $this->assertSame([0, 999], $this->range(''));
        $this->assertSame([500, 999], $this->range('bytes=500-'));
        $this->assertSame([500, 599], $this->range('bytes=500-599'));
        $this->assertSame([0, 0], $this->range('bytes=0-0'));
        $this->assertSame([999, 999], $this->range('bytes=999-'));
        $this->assertSame([900, 999], $this->range('bytes=-100'));
        // More than there is, from the end: all of it.
        $this->assertSame([0, 999], $this->range('bytes=-5000'));
        // An end past the last byte stops at the last byte.
        $this->assertSame([500, 999], $this->range('bytes=500-99999999999999999999999'));
    }

    public function test_a_range_that_names_no_byte_is_unsatisfiable(): void
    {
        // R1: "the last zero bytes" was answered 206, `bytes 1000-999/1000`.
        $this->assertNull($this->range('bytes=-0'));
        $this->assertNull($this->range('bytes=-00'));
        $this->assertNull($this->range('bytes=1000-'));
        $this->assertNull($this->range('bytes=5000-6000'));
        $this->assertNull($this->range('bytes=600-500'));
        $this->assertNull($this->range('bytes=99999999999999999999999-'));
    }

    public function test_every_satisfiable_range_names_bytes_that_exist(): void
    {
        $headers = ['bytes=-0', 'bytes=-1', 'bytes=-999', 'bytes=-1000', 'bytes=-1001', 'bytes=0-', 'bytes=999-999', 'bytes=1000-1000', 'bytes=0-5000'];

        foreach ($headers as $header) {
            $range = $this->range($header);

            if (null === $range) {
                continue;
            }

            [$start, $end] = $range;
            $this->assertGreaterThanOrEqual(0, $start, $header);
            $this->assertLessThanOrEqual($end, $start, $header);
            $this->assertLessThan(self::LENGTH, $end, $header);
        }
    }

    public function test_what_is_not_one_range_of_bytes_is_the_whole_archive(): void
    {
        foreach (['bytes=0-10,20-30', 'bytes=-', 'bytes=a-b', 'items=0-10', 'bytes=-5-', 'bytes 0-10', '0-10'] as $header) {
            $this->assertSame([0, 999], $this->range($header), $header);
        }
    }

    public function test_nginx_is_not_told_to_stop_buffering(): void
    {
        // Security audit, F1: `X-Accel-Buffering: no` made nginx hand a slow
        // reader's wait to the PHP worker. Six slow downloads with nginx's
        // buffer left on cost nothing; four with the header stopped the site.
        // A comment may name the header; no string the code sends may.
        $sent = [];

        foreach (token_get_all((string) file_get_contents(dirname(__DIR__, 3) . '/includes/Admin/FolderDownload.php')) as $token) {
            if (is_array($token) && T_CONSTANT_ENCAPSED_STRING === $token[0]) {
                $sent[] = strtolower($token[1]);
            }
        }

        $this->assertNotEmpty($sent);

        foreach ($sent as $string) {
            $this->assertStringNotContainsString('x-accel-buffering', $string);
        }
    }

    public function test_an_if_range_for_another_archive_starts_over(): void
    {
        $this->assertSame([500, 999], $this->range('bytes=500-', self::ETAG));
        $this->assertSame([0, 999], $this->range('bytes=500-', '"other"'));
        $this->assertSame([0, 999], $this->range('bytes=500-', 'Tue, 08 Dec 2026 10:00:00 GMT'));
        // A changed archive is sent whole even when the old range no longer fits it.
        $this->assertSame([0, 999], $this->range('bytes=5000-', '"other"'));
    }
}
