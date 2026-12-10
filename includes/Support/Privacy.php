<?php

declare(strict_types=1);

namespace FolderFolio\Support;

use FolderFolio\Domain\FolderRepository;
use FolderFolio\Domain\SmartFolders;
use FolderFolio\Plugin;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * What the plugin keeps about a person, and what it does when they go.
 *
 * Two things: the id of who made each folder and each smart folder, and
 * each person's own rail (its width, whether it is open, their stars and
 * the folder their library opens in). WordPress removes the rail with the
 * person. The id stayed, naming nobody (security audit, B1): it is cleared
 * here. And the site's privacy policy page is offered a paragraph saying
 * so, the way core offers its own.
 */
final class Privacy
{
    public function register(): void
    {
        add_action('deleted_user', [$this, 'forget']);
        add_action('wpmu_delete_user', [$this, 'forgetEverywhere']);
        add_action('admin_init', [$this, 'suggestText']);
    }

    /**
     * A person deleted from this site — on a network, removed from it.
     *
     * @param mixed $userId
     */
    public function forget($userId): void
    {
        $userId = (int) $userId;

        // No schema yet, nothing made: as Plugin::forgetPost().
        if ($userId <= 0 || get_option(Plugin::DB_VERSION_OPTION) === false) {
            return;
        }

        (new FolderRepository())->forgetCreator($userId);
        (new SmartFolders())->forgetCreator($userId);
    }

    /**
     * A person deleted from a whole network: every site they were on, asked
     * before core takes them off those sites.
     *
     * @param mixed $userId
     */
    public function forgetEverywhere($userId): void
    {
        $userId = (int) $userId;

        if ($userId <= 0 || !is_multisite()) {
            return;
        }

        foreach (get_blogs_of_user($userId) as $site) {
            switch_to_blog((int) $site->userblog_id);
            $this->forget($userId);
            restore_current_blog();
        }
    }

    public function suggestText(): void
    {
        if (!function_exists('wp_add_privacy_policy_content')) {
            return;
        }

        wp_add_privacy_policy_content(
            'FolderFolio',
            wp_kses_post(
                '<p>' . __('FolderFolio keeps two things about the people who sign in to this site. With each folder and each smart folder it keeps which user made it; that is shown only to people who may see the list of users, and it is cleared when the user is deleted. And it keeps each person\'s own folder panel — its width, whether it is open, the folders they starred and the folder their library opens in — which only they see, and which is removed with their account.', 'folderfolio') . '</p>'
                . '<p>' . __('It keeps nothing about visitors, sets no cookies, and sends nothing to any other site.', 'folderfolio') . '</p>'
            )
        );
    }
}
