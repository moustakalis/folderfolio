<?php

namespace FolderFolio\Tests\Integration\Admin;

use FolderFolio\Admin\PluginsRow;
use WP_UnitTestCase;

/**
 * *Settings* on the plugin's own row — first, and only for whoever may open
 * the screen it links to (manual test, 27 Sep: the row had only Deactivate).
 */
class PluginsRowLinksTest extends WP_UnitTestCase
{
    private function links(): array
    {
        (new PluginsRow())->register();

        return apply_filters(
            'plugin_action_links_' . plugin_basename(FOLDERFOLIO_PLUGIN_DIR . 'folderfolio.php'),
            ['deactivate' => '<a href="#">Deactivate</a>']
        );
    }

    /**
     * @test
     */
    public function an_administrator_gets_settings_first(): void
    {
        wp_set_current_user($this->factory->user->create(['role' => 'administrator']));

        $links = $this->links();

        $this->assertSame(['settings', 'deactivate'], array_keys($links));
        $this->assertStringContainsString('admin.php?page=folderfolio', $links['settings']);
        $this->assertStringContainsString('>Settings<', $links['settings']);
    }

    /**
     * @test
     */
    public function someone_the_screen_refuses_gets_no_link_to_it(): void
    {
        wp_set_current_user($this->factory->user->create(['role' => 'editor']));

        $this->assertSame(['deactivate'], array_keys($this->links()));
    }
}
