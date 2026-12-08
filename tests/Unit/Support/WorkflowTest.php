<?php

declare(strict_types=1);

namespace FolderFolio\Tests\Unit\Support;

use PHPUnit\Framework\TestCase;

/**
 * The pipeline that builds what is released (security audit, lead 14).
 *
 * Read as text: a YAML parser is not among the test dependencies, and the
 * three things asked of the file are about how it is written.
 */
final class WorkflowTest extends TestCase
{
    /** @return array<string, string> file name => contents */
    private static function workflows(): array
    {
        $found = [];

        foreach ((array) glob(dirname(__DIR__, 3) . '/.github/workflows/*.{yml,yaml}', GLOB_BRACE) as $path) {
            $found[basename((string) $path)] = (string) file_get_contents((string) $path);
        }

        return $found;
    }

    public function test_there_is_a_workflow_to_read(): void
    {
        $this->assertArrayHasKey('build-plugin.yml', self::workflows());
    }

    public function test_every_action_is_named_by_its_commit(): void
    {
        $loose = [];
        $seen = 0;

        foreach (self::workflows() as $name => $yaml) {
            foreach (explode("\n", $yaml) as $number => $line) {
                if (1 !== preg_match('/^\s*(?:-\s*)?uses:\s*(\S+)(.*)$/', $line, $found)) {
                    continue;
                }

                ++$seen;

                // owner/action@<forty hex>, then the version as a comment —
                // a commit says nothing to the person who has to update it.
                if (
                    1 !== preg_match('/^[\w.-]+\/[\w.\/-]+@[0-9a-f]{40}$/', $found[1])
                    || 1 !== preg_match('/^\s+#\s*v?\d+\.\d+\.\d+\s*$/', $found[2])
                ) {
                    $loose[] = $name . ':' . ($number + 1) . ' ' . trim($found[1] . $found[2]);
                }
            }
        }

        $this->assertGreaterThan(5, $seen);
        $this->assertSame([], $loose, 'an action named by a tag, or with no version beside its commit');
    }

    public function test_the_token_reads_and_does_nothing_else(): void
    {
        foreach (self::workflows() as $name => $yaml) {
            $this->assertSame(
                1,
                preg_match('/^permissions:\n  contents: read\n(?!  \S)/m', $yaml),
                "{$name}: a top-level `permissions:` of `contents: read` and nothing more"
            );

            $this->assertSame(
                0,
                preg_match('/^\s+[\w-]+:\s*write\s*$/m', $yaml),
                "{$name}: no job is given a write permission"
            );
        }
    }

    public function test_no_workflow_runs_a_fork_s_code_with_the_repository_s_token(): void
    {
        foreach (self::workflows() as $name => $yaml) {
            $this->assertStringNotContainsString('pull_request_target', $yaml, $name);
            $this->assertStringNotContainsString('secrets.', $yaml, $name);
        }
    }
}
