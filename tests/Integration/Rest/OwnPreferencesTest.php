<?php

namespace FolderFolio\Tests\Integration\Rest;

use FolderFolio\Admin\RailPreferences;
use FolderFolio\Support\Capabilities;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * A person's own rail belongs to them wherever they have one (security
 * audit, A1).
 *
 * `/preferences` holds the rail's width, whether it is open, and the stars.
 * It asked for the media library's capability, so a Contributor — who has a
 * rail on the Posts screen and cannot upload — was answered 403 on every
 * screen they opened, and their rail forgot its width. The route now asks
 * whether the person uses folders *anywhere*.
 */
class OwnPreferencesTest extends WP_UnitTestCase
{
    /** @return array{0: int, 1: mixed} */
    private function send(string $method, array $rail = []): array
    {
        $request = new WP_REST_Request($method, '/folderfolio/v1/preferences');

        if ('POST' === $method) {
            $request->set_header('Content-Type', 'application/json');
            $request->set_body((string) wp_json_encode(['rail' => $rail]));
        }

        $response = rest_do_request($request);

        return [$response->get_status(), $response->get_data()];
    }

    private function trees(array $postTypes): void
    {
        update_option('folderfolio_settings', ['post_types' => $postTypes]);
    }

    /** @test */
    public function a_contributor_keeps_their_own_rail_on_the_posts_screen(): void
    {
        $this->trees(['post']);
        $contributor = self::factory()->user->create(['role' => 'contributor']);
        wp_set_current_user($contributor);

        $this->assertFalse(Capabilities::canUseFolders(), 'the fixture: a Contributor does not reach the media library');
        $this->assertTrue(Capabilities::canUseFolders('post'));

        $this->assertSame(200, $this->send('GET')[0]);

        [$status, $data] = $this->send('POST', ['width' => 333, 'open' => false]);

        $this->assertSame(200, $status);
        $this->assertSame(333, $data['data']['rail']['width']);
        $this->assertSame(333, RailPreferences::forUser($contributor)['width'], 'and it is stored, for them');
        $this->assertFalse(RailPreferences::forUser($contributor)['open']);
    }

    /** @test */
    public function with_no_tree_to_use_there_is_no_rail_to_keep(): void
    {
        // Media only: the Contributor's one tree is switched off.
        $this->trees([]);
        $contributor = self::factory()->user->create(['role' => 'contributor']);
        wp_set_current_user($contributor);

        $this->assertSame(403, $this->send('GET')[0]);
        $this->assertSame(403, $this->send('POST', ['width' => 333])[0]);
        $this->assertSame([], array_filter((array) get_user_option(RailPreferences::META_KEY, $contributor)), 'nothing was written');
    }

    /** @test */
    public function a_subscriber_and_a_visitor_are_still_refused(): void
    {
        $this->trees(['post', 'page']);

        wp_set_current_user(self::factory()->user->create(['role' => 'subscriber']));
        $this->assertSame(403, $this->send('GET')[0]);
        $this->assertSame(403, $this->send('POST', ['width' => 333])[0]);

        wp_set_current_user(0);
        $this->assertSame(401, $this->send('GET')[0]);
        $this->assertSame(401, $this->send('POST', ['width' => 333])[0]);
    }

    /** @test */
    public function the_filter_that_closes_a_tree_closes_the_rail_with_it(): void
    {
        $this->trees(['post']);
        wp_set_current_user(self::factory()->user->create(['role' => 'contributor']));

        add_filter('folderfolio_user_can_use_folders', '__return_false');

        try {
            $this->assertSame(403, $this->send('GET')[0]);
        } finally {
            remove_filter('folderfolio_user_can_use_folders', '__return_false');
        }
    }
}
