<?php

namespace FolderFolio\Tests\Integration\Admin;

use FolderFolio\Admin\ImportPage;
use FolderFolio\Admin\SettingsPage;
use FolderFolio\Support\Settings;
use WP_UnitTestCase;
use WPDieException;

/**
 * The settings form's two doors refuse with 403 — security audit, A3.
 *
 * `admin-post.php?action=folderfolio_save_settings` and `…_run_tool` are for
 * `manage_options`. They always refused everybody else and nothing was ever
 * saved or run; but they refused with `wp_die( $message )`, which answers
 * **500**. That is the status for "the server broke", and an Editor's stray
 * click is not an outage.
 */
class SettingsRefusalTest extends WP_UnitTestCase
{
    private SettingsPage $page;

    public function setUp(): void
    {
        parent::setUp();

        $this->page = new SettingsPage(new ImportPage());
    }

    public function tearDown(): void
    {
        $_POST = [];
        $_REQUEST = [];

        parent::tearDown();
    }

    /** @return array<string, array{0: string}> */
    public function doors(): array
    {
        return [
            'saving the settings' => ['handleSave'],
            'running a repair' => ['handleTool'],
            'opening the page' => ['renderPage'],
        ];
    }

    /** @return array{0: int, 1: string} the status wp_die() was given, and its message */
    private function knock(string $door): array
    {
        try {
            ob_start();
            $this->page->{$door}();
        } catch (WPDieException $refused) {
            return [$refused->getCode(), $refused->getMessage()];
        } finally {
            ob_end_clean();
        }

        $this->fail("{$door}() did not refuse");
    }

    /**
     * @test
     * @dataProvider doors
     */
    public function somebody_who_does_not_run_the_site_is_answered_403(string $door): void
    {
        $before = Settings::get();

        foreach (['editor', 'subscriber', ''] as $role) {
            wp_set_current_user('' === $role ? 0 : self::factory()->user->create(['role' => $role]));

            // With everything a real submission carries, their own valid
            // nonce included: the capability is asked first.
            $action = 'handleTool' === $door ? SettingsPage::TOOL_ACTION : SettingsPage::SAVE_ACTION;
            $_POST = $_REQUEST = [
                '_wpnonce' => wp_create_nonce($action),
                'count_mode' => 'none',
                'tool' => 'remove-orphans',
            ];

            [$status, $message] = $this->knock($door);

            $who = '' === $role ? 'a visitor' : "role {$role}";

            $this->assertSame(403, $status, "{$who}: the refusal's status");
            $this->assertStringContainsString('permission', $message, $who);
            $this->assertSame($before, Settings::get(), "{$who}: nothing was saved");
        }
    }

    /** @test */
    public function an_administrator_without_the_forms_nonce_is_answered_403_by_core(): void
    {
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));

        $before = Settings::get();
        $_POST = $_REQUEST = ['count_mode' => 'none'];

        $this->assertSame(403, $this->knock('handleSave')[0]);
        $this->assertSame($before, Settings::get());
    }
}
