<?php

namespace FolderFolio\Tests\Integration\Support;

use FolderFolio\Support\ClientConfig;
use WP_UnitTestCase;

/**
 * Security audit, phase 1, Notes: the plugin's inline config was JSON printed
 * inside `<script>` with core's default flags, which leave `<` as it is.
 */
class InlineJsonTest extends WP_UnitTestCase
{
    /** Strings that mean something to an HTML parser inside a script element. */
    private const HOSTILE = [
        'comment' => '<!--<script>',
        'close' => '</script><img src=x onerror=alert(1)>',
        'cdata' => ']]><x>',
        'entity' => 'Brand &amp; <b>Logos</b>',
        'greek' => 'Βιβλιοθήκη — “Λογότυπα”',
    ];

    /** @test */
    public function json_for_a_script_element_holds_no_html(): void
    {
        $json = ClientConfig::encode(['i18n' => self::HOSTILE, 'n' => 3, 'on' => true]);

        $this->assertStringNotContainsString('<', $json);
        $this->assertStringNotContainsString('>', $json);
        $this->assertStringNotContainsString('&', $json);

        $this->assertSame(
            ['i18n' => self::HOSTILE, 'n' => 3, 'on' => true],
            json_decode($json, true),
            'and it is the same value to the script that reads it'
        );
    }

    /** @test */
    public function the_config_script_holds_no_html(): void
    {
        $script = ClientConfig::script(['i18n' => self::HOSTILE, 'title' => '<!--<script>']);

        $this->assertStringNotContainsString('<', $script);
        $this->assertStringNotContainsString('&', $script);
        // Written as escapes a script reads back as the same characters.
        $this->assertStringContainsString('\u003C!--\u003Cscript\u003E', $script);
    }

    /**
     * @test
     *
     * Three writers printed config and two of them encoded it themselves. A
     * new screen that does the same is caught here, not in a review.
     */
    public function no_screen_encodes_its_own_inline_json(): void
    {
        $root = dirname(__DIR__, 3) . '/includes';
        $found = [];

        foreach (['Admin', 'Blocks'] as $dir) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $dir));

            foreach ($files as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }

                foreach (token_get_all((string) file_get_contents($file->getPathname())) as $token) {
                    if (
                        is_array($token)
                        && $token[0] === T_STRING
                        && in_array(strtolower($token[1]), ['wp_json_encode', 'json_encode'], true)
                    ) {
                        $found[] = $dir . '/' . $file->getFilename() . ':' . $token[2];
                    }
                }
            }
        }

        $this->assertSame([], $found, 'print inline JSON with ClientConfig::encode()');
    }
}
