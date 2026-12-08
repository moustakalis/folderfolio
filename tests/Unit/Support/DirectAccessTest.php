<?php

declare(strict_types=1);

namespace FolderFolio\Tests\Unit\Support;

use PHPUnit\Framework\TestCase;

/**
 * Every PHP file the plugin ships stops when it is asked for by its address.
 *
 * Two class files had no guard (security audit, phase 1, Notes). Requested
 * directly they did nothing — a class definition runs no code — which is the
 * reason it was a note and not a finding, and also a property of what those
 * two files happen to contain. This makes it a property of every file.
 *
 * The generated `*.asset.php` manifests under `assets/build` are esbuild's,
 * return an array and are not in the repository; they are not read here.
 */
final class DirectAccessTest extends TestCase
{
    public function test_every_shipped_php_file_refuses_a_direct_request(): void
    {
        $root = dirname(__DIR__, 3);
        $files = [$root . '/folderfolio.php', $root . '/uninstall.php'];

        foreach (['includes', 'blocks'] as $dir) {
            $found = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $dir));

            foreach ($found as $file) {
                if ($file->getExtension() === 'php') {
                    $files[] = $file->getPathname();
                }
            }
        }

        $this->assertGreaterThan(80, count($files));

        $unguarded = [];

        foreach ($files as $path) {
            if (!self::guarded((string) file_get_contents($path))) {
                $unguarded[] = substr($path, strlen($root) + 1);
            }
        }

        $this->assertSame([], $unguarded, 'no `defined(ABSPATH) || exit` before the first declaration');
    }

    /**
     * The guard, as code and before anything is declared: a comment that
     * mentions ABSPATH is not one, and neither is a check inside a method.
     */
    private static function guarded(string $source): bool
    {
        $tokens = array_values(array_filter(
            token_get_all($source),
            static fn ($token): bool => !is_array($token)
                || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
        ));

        foreach ($tokens as $i => $token) {
            if (is_array($token) && in_array($token[0], [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM, T_FUNCTION], true)) {
                return false;
            }

            if (
                is_array($token)
                && $token[0] === T_STRING
                && strtolower($token[1]) === 'defined'
                && is_array($tokens[$i + 2] ?? null)
                && in_array($tokens[$i + 2][1], ["'ABSPATH'", '"ABSPATH"', "'WP_UNINSTALL_PLUGIN'", '"WP_UNINSTALL_PLUGIN"'], true)
            ) {
                // …and what follows the test is a way out.
                foreach (array_slice($tokens, $i + 3, 8) as $next) {
                    if (is_array($next) && $next[0] === T_EXIT) {
                        return true;
                    }
                }
            }
        }

        return false;
    }
}
