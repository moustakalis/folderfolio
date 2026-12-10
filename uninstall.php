<?php

/**
 * Removes every trace of FolderFolio when the plugin is deleted.
 *
 * Deactivation deliberately keeps folder data - people deactivate to test
 * something and expect their folders back. Deleting the plugin is the explicit
 * "I am done with this" action, so that is where cleanup belongs.
 */

declare(strict_types=1);

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

/**
 * Drop this site's FolderFolio tables and options.
 */
function folderfolio_uninstall_site(): void
{
    global $wpdb;

    $tables = [
        'folderfolio_attachment_folders',
        'folderfolio_folder_meta',
        'folderfolio_folders',
    ];

    // Schema::RETIRED_TABLES — made by an earlier version and dropped by the
    // upgrade, which a site may not have run before the plugin was deleted.
    $retired = [
        'folderfolio_user_preferences',
    ];

    foreach ([...$tables, ...$retired] as $table) {
        $name = $wpdb->prefix . $table;

        // Table names cannot be bound as parameters — %i quotes one as an
        // identifier; these are built from the install's own prefix and a
        // fixed list, never from input.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- dropping our own tables on uninstall; a schema change by definition.
        $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $name));
    }

    // The ZIP download's cache of each file's checksum (FolderArchive).
    delete_post_meta_by_key('_folderfolio_crc32');

    // Smart folders (tier 3 item 13) and the size index their size rule reads.
    delete_option('folderfolio_smart_folders');
    delete_option('folderfolio_filesizes_checked');
    delete_post_meta_by_key('_folderfolio_filesize');

    // Settings, a stored import file and the last import run — the readme
    // promises every option goes, and until 24 Sep these three stayed.
    delete_option('folderfolio_settings');
    delete_option('folderfolio_import_file');
    delete_option('folderfolio_import_run');
    delete_option('folderfolio_import_stop');

    delete_option('folderfolio_db_version');
    delete_transient('folderfolio_upgrading');
    delete_transient('folderfolio_elsewhere');
}

/**
 * Each person's rail: width, collapsed, stars, starting folder.
 *
 * A user option since 25 Sep, so each site's copy is a row of user meta
 * carrying that site's prefix, and the unprefixed row is the older form
 * (and a single site's fallback). Asked of the table by name and not site
 * by site: a site that was deleted from a network left its rows behind, and
 * walking the sites that exist never came to them (security audit, X1).
 */
function folderfolio_uninstall_rails(): void
{
    global $wpdb;

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- which keys there are, once, on uninstall; core has no reader for "every meta key like".
    $keys = $wpdb->get_col(
        $wpdb->prepare(
            'SELECT DISTINCT meta_key FROM %i WHERE meta_key = %s OR meta_key LIKE %s',
            $wpdb->usermeta,
            'folderfolio_rail',
            $wpdb->esc_like($wpdb->base_prefix) . '%' . $wpdb->esc_like('folderfolio_rail')
        )
    ) ?: [];

    // This install's prefix, a site's number or none, and the name — and
    // nothing else that happens to end the same way.
    $ours = '/^(' . preg_quote($wpdb->base_prefix, '/') . '(\d+_)?)?folderfolio_rail$/';

    foreach ($keys as $folderfolio_key) {
        if (1 === preg_match($ours, (string) $folderfolio_key)) {
            delete_metadata('user', 0, (string) $folderfolio_key, '', true);
        }
    }
}

/**
 * Remove the download slots' lock files: a few empty files in the server's
 * temporary directory, named for this install (`Support\DownloadSlots`,
 * whose `install()` this repeats — the uninstaller runs without the plugin).
 */
function folderfolio_uninstall_lock_files(): void
{
    global $wpdb;

    $database = defined('DB_NAME') ? (string) constant('DB_NAME') : '';
    $install = substr(wp_hash('folderfolio-zip|' . $database . '|' . $wpdb->base_prefix), 0, 12);

    foreach (glob(get_temp_dir() . 'folderfolio-zip-' . $install . '-*.lock') ?: [] as $folderfolio_lock_file) {
        @unlink($folderfolio_lock_file); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- an empty lock file in the temporary directory.
    }
}

if (is_multisite()) {
    foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $folderfolio_site_id) {
        switch_to_blog((int) $folderfolio_site_id);
        folderfolio_uninstall_site();
        restore_current_blog();
    }
} else {
    folderfolio_uninstall_site();
}

folderfolio_uninstall_rails();
folderfolio_uninstall_lock_files();
