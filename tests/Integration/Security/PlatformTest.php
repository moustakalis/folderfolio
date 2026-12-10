<?php

namespace FolderFolio\Tests\Integration\Security;

use FolderFolio\Admin\RailPreferences;
use FolderFolio\Database\StatusReport;
use FolderFolio\Domain\SmartFolders;
use FolderFolio\Rest\People;
use FolderFolio\Support\Privacy;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Security audit, phase 8 — the platform. What was found there and fixed:
 *
 *   X1  a deleted site's rails, which the uninstaller never found
 *       (the deletion itself is NetworkTest's, which needs a network)
 *   H1  the server's PHP version, told to a site's administrator on a
 *       network
 *   B1  who made a folder: told to anyone who may use folders, kept when
 *       that person was deleted, and nothing said to the privacy tools
 *
 * Y1 is NewFileTest's.
 */
class PlatformTest extends WP_UnitTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        // The tables and the schema's version: the hooks that clear a
        // deleted person's id ask for the second, as forgetPost() does.
        \FolderFolio\Plugin::install();

        global $wpdb;

        foreach (['folderfolio_attachment_folders', 'folderfolio_folders', 'folderfolio_folder_meta'] as $table) {
            $wpdb->query("DELETE FROM {$wpdb->prefix}{$table}");
        }

        delete_option('folderfolio_settings');
        delete_option(SmartFolders::OPTION);
    }

    /**
     * @param array<string, mixed> $params
     * @return array{0: int, 1: mixed}
     */
    private function send(string $method, string $path, array $params = []): array
    {
        $request = new WP_REST_Request($method, '/folderfolio/v1' . $path);

        if ('GET' === $method) {
            $request->set_query_params($params);
        } else {
            $request->set_header('Content-Type', 'application/json');
            $request->set_body((string) wp_json_encode($params));
        }

        $response = rest_do_request($request);

        return [$response->get_status(), json_decode((string) wp_json_encode($response->get_data()), true)];
    }

    /**
     * Every `created_by` anywhere in an answer.
     *
     * @return list<mixed>
     */
    private static function creators(mixed $data): array
    {
        $found = [];

        if (is_array($data)) {
            foreach ($data as $key => $value) {
                if ('created_by' === $key) {
                    $found[] = $value;
                } else {
                    array_push($found, ...self::creators($value));
                }
            }
        }

        return $found;
    }

    // -------------------------------------------------------------------- X1

    /**
     * The other half of X1: what earlier deletions left, and what a site
     * deleted while the plugin was not loaded leaves. The uninstaller asks
     * the table for every such key and not each site that exists.
     *
     * @test
     */
    public function uninstall_removes_the_rails_of_sites_that_are_gone(): void
    {
        global $wpdb;

        $userId = self::factory()->user->create();
        $gone = $wpdb->base_prefix . '987_' . RailPreferences::META_KEY;
        $notOurs = $wpdb->base_prefix . 'another_folderfolio_rail';
        $elsewhere = 'other_987_' . RailPreferences::META_KEY;

        RailPreferences::save($userId, ['width' => 430]);
        update_user_meta($userId, $gone, ['width' => 440]);
        update_user_meta($userId, RailPreferences::META_KEY, ['width' => 450]);
        update_user_meta($userId, $notOurs, 'theirs');
        update_user_meta($userId, $elsewhere, 'theirs');

        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/uninstall.php');
        $this->assertSame(1, preg_match('/^function folderfolio_uninstall_rails\(\): void\n\{.*?^\}/ms', $source, $function));
        $this->assertStringContainsString("\nfolderfolio_uninstall_rails();\n", $source, 'and it is called');

        if (!function_exists('folderfolio_uninstall_rails')) {
            eval($function[0]); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- the uninstaller's own function, from its file.
        }

        folderfolio_uninstall_rails();
        wp_cache_flush();

        $this->assertSame('', get_user_meta($userId, $gone, true), 'a deleted site\'s rail');
        $this->assertSame('', get_user_meta($userId, $wpdb->get_blog_prefix() . RailPreferences::META_KEY, true), 'this site\'s rail');
        $this->assertSame('', get_user_meta($userId, RailPreferences::META_KEY, true), 'the older, unprefixed rail');
        $this->assertSame('theirs', get_user_meta($userId, $notOurs, true), 'A key that only ends the same way is not ours.');
        $this->assertSame('theirs', get_user_meta($userId, $elsewhere, true), 'Nor one of another install\'s prefix.');
    }

    // -------------------------------------------------------------------- H1

    /**
     * Core shows Site Health — where the PHP version is — to an
     * administrator on a single site and to a super admin on a network.
     * The Status report and `/health` told a site's administrator too.
     *
     * @test
     */
    public function the_servers_php_is_for_whoever_sees_site_health(): void
    {
        $admin = self::factory()->user->create(['role' => 'administrator']);
        wp_set_current_user($admin);

        // A site's administrator: all of it on a single site, and on a
        // network the WordPress version without the server's.
        $mayKnow = !is_multisite();
        $this->assertSame($mayKnow, StatusReport::mayKnowTheServer());

        [$status, $health] = $this->send('GET', '/health');
        $this->assertSame(200, $status);
        $this->assertSame($mayKnow ? PHP_VERSION : null, $health['data']['php']);
        $this->assertSame(get_bloginfo('version'), $health['data']['wordpress']);

        $report = (new StatusReport())->text();
        $this->assertSame($mayKnow, str_contains($report, PHP_VERSION), $report);
        $this->assertStringContainsString('WordPress ' . get_bloginfo('version'), $report);

        if (is_multisite()) {
            grant_super_admin($admin);

            $this->assertTrue(StatusReport::mayKnowTheServer());
            $this->assertSame(PHP_VERSION, $this->send('GET', '/health')[1]['data']['php']);
            $this->assertStringContainsString('PHP ' . PHP_VERSION, (new StatusReport())->text());

            revoke_super_admin($admin);
        }
    }

    // -------------------------------------------------------------------- B1

    /**
     * Over REST, who made a folder is for the people who may list users.
     * An Author read the administrator's id off every folder.
     *
     * @test
     */
    public function who_made_a_folder_is_told_to_those_who_may_list_users(): void
    {
        $admin = self::factory()->user->create(['role' => 'administrator']);
        $author = self::factory()->user->create(['role' => 'author']);

        wp_set_current_user($admin);
        $top = \FolderFolio::createFolder('B1 top');
        $inner = \FolderFolio::createFolder('B1 inner', $top->id);
        $deep = \FolderFolio::createFolder('B1 deep', $inner->id);
        $file = self::factory()->attachment->create(['post_author' => $author]);
        \FolderFolio::assign([$file], $deep->id);
        $smart = (new SmartFolders())->create('B1 smart', 'attachment', [['field' => 'type', 'op' => 'is', 'value' => 'image']]);
        $this->assertIsArray($smart);

        // The facade is code's, and says who.
        $this->assertSame($admin, \FolderFolio::getFolder($top->id)->createdBy);

        $asked = [
            ['GET', '/folders', []],
            ['GET', '/folders', ['counts' => 'none']],
            ['GET', "/folders/{$deep->id}", []],
            ['GET', "/folders/{$deep->id}/ancestors", []],
            ['GET', "/attachments/{$file}/folders", []],
            ['GET', '/smart', []],
            ['POST', '/folders', ['name' => 'B1 made by the reader']],
            ['POST', "/folders/{$deep->id}/duplicate", []],
            ['POST', '/smart', ['name' => 'B1 smart of the reader', 'rules' => [['field' => 'type', 'op' => 'is', 'value' => 'image']]]],
        ];

        // An administrator may list a site's users — on a network too,
        // where the site's own users are theirs to see.
        foreach ([[$admin, true], [$author, false]] as [$reader, $mayBeTold]) {
            wp_set_current_user($reader);
            $this->assertSame($mayBeTold, People::mayBeNamed());

            foreach ($asked as [$method, $path, $params]) {
                // The Author may not make a smart folder; the others answer.
                [$status, $answer] = $this->send($method, $path, $params + ('POST' === $method && isset($params['name']) ? ['name' => $params['name'] . ' ' . $reader] : []));

                if ($status >= 400) {
                    $this->assertSame($author, $reader, "{$method} {$path}: {$status}");
                    continue;
                }

                $creators = self::creators($answer);
                $this->assertNotEmpty($creators, "{$method} {$path} sends no created_by at all");

                if ($mayBeTold) {
                    $this->assertNotEmpty(array_filter($creators), "{$method} {$path}: nobody named, to somebody who may be told");
                } else {
                    $this->assertSame([], array_values(array_filter($creators, static fn ($by): bool => null !== $by)), "{$method} {$path} told " . wp_json_encode($creators));
                }
            }
        }
    }

    /**
     * A folder kept the id of the person who made it after that person was
     * deleted.
     *
     * @test
     */
    public function a_deleted_person_is_no_longer_who_made_their_folders(): void
    {
        global $wpdb;

        // Nothing registered here: the plugin's own boot does it.
        $stays = self::factory()->user->create(['role' => 'administrator']);
        $goes = self::factory()->user->create(['role' => 'administrator']);

        wp_set_current_user($stays);
        $kept = \FolderFolio::createFolder('B1 kept');
        $keptSmart = (new SmartFolders())->create('B1 kept smart', 'attachment', [['field' => 'type', 'op' => 'is', 'value' => 'image']]);

        wp_set_current_user($goes);
        $theirs = \FolderFolio::createFolder('B1 theirs');
        $theirSmart = (new SmartFolders())->create('B1 their smart', 'attachment', [['field' => 'type', 'op' => 'is', 'value' => 'image']]);
        $this->assertSame($goes, \FolderFolio::getFolder($theirs->id)->createdBy, 'Precondition.');
        $this->assertSame($goes, (new SmartFolders())->get($theirSmart['id'])['created_by'], 'Precondition.');

        wp_set_current_user($stays);

        if (is_multisite()) {
            require_once ABSPATH . 'wp-admin/includes/ms.php';
            wpmu_delete_user($goes);
        } else {
            require_once ABSPATH . 'wp-admin/includes/user.php';
            wp_delete_user($goes);
        }

        wp_cache_flush();

        $this->assertNull(\FolderFolio::getFolder($theirs->id)->createdBy, 'the folder still names the person who is gone');
        $this->assertSame('B1 theirs', \FolderFolio::getFolder($theirs->id)->name, 'The folder stays.');
        $this->assertSame(0, (new SmartFolders())->get($theirSmart['id'])['created_by'], 'the smart folder still names them');
        $this->assertSame($stays, \FolderFolio::getFolder($kept->id)->createdBy, 'Somebody else\'s folder keeps its maker.');
        $this->assertSame($stays, (new SmartFolders())->get($keptSmart['id'])['created_by']);
        $this->assertSame(0, (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}folderfolio_folders WHERE created_by = %d", $goes)));
    }

    /**
     * And the privacy policy page is offered a paragraph, the way core
     * offers its own.
     *
     * @test
     */
    public function the_privacy_policy_is_offered_a_paragraph(): void
    {
        require_once ABSPATH . 'wp-admin/includes/class-wp-privacy-policy-content.php';

        // Core takes suggestions on admin_init only.
        set_current_screen('dashboard');
        global $wp_actions;
        $wp_actions['admin_init'] = ($wp_actions['admin_init'] ?? 0) + 1;

        (new Privacy())->suggestText();

        $ours = array_values(array_filter(
            \WP_Privacy_Policy_Content::get_suggested_policy_text(),
            static fn (array $block): bool => 'FolderFolio' === ($block['plugin_name'] ?? '')
        ));

        $this->assertCount(1, $ours);
        $this->assertStringContainsString('which user made it', $ours[0]['policy_text']);
        $this->assertStringContainsString('sends nothing to any other site', $ours[0]['policy_text']);
    }
}
