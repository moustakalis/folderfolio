<?php
/**
 * "The importer only reads" — security audit, phase 8.
 *
 *   wp --path=<rig> --user=sec_admin eval-file tests/security/only-reads.php
 *
 * **The rig only.** The readme says an import "adds, never moves: your
 * existing plugin's data is read and left untouched", and that undo "removes
 * exactly what that run created". This makes the nine sources' data (three
 * plugins' tables as their installers make them, six taxonomies' terms),
 * takes a checksum of **everything in the database that is not the plugin's
 * own** — every table but its three, every option, post meta and user meta
 * row but its own — and then, source by source, previews, imports and
 * undoes, comparing after each.
 *
 * Prints one JSON line: per source what was made and what moved, and whether
 * the plugin's own tree came back to what it was. Removes what it made.
 */

if (!defined('FF_SECURITY_RIG') || !FF_SECURITY_RIG) {
    WP_CLI::error('Not the security rig.');
}

global $wpdb;

$p = $wpdb->prefix;
$media = array_map('intval', get_posts(['post_type' => 'attachment', 'post_status' => 'inherit', 'numberposts' => 3, 'fields' => 'ids']));

$wpdb->query("CREATE TABLE IF NOT EXISTS {$p}fbv (id int(11) unsigned NOT NULL AUTO_INCREMENT, name varchar(250) NOT NULL, parent int(11) NOT NULL DEFAULT '0', type int(2) NOT NULL DEFAULT '0', ord int(11) DEFAULT '0', created_by int(11) DEFAULT '0', PRIMARY KEY (id))");
$wpdb->query("CREATE TABLE IF NOT EXISTS {$p}fbv_attachment_folder (folder_id int(11) unsigned NOT NULL, attachment_id bigint(20) unsigned NOT NULL, PRIMARY KEY (folder_id, attachment_id))");
$wpdb->query("CREATE TABLE IF NOT EXISTS {$p}catfolders (id int(11) unsigned NOT NULL AUTO_INCREMENT, title varchar(250) NOT NULL, parent int(11) unsigned NOT NULL DEFAULT '0', type varchar(20) NOT NULL DEFAULT 'attachment', ord int(11) unsigned DEFAULT '0', created_by bigint(20) NOT NULL DEFAULT '0', PRIMARY KEY (id))");
$wpdb->query("CREATE TABLE IF NOT EXISTS {$p}catfolders_posts (folder_id int(11) unsigned NOT NULL, post_id bigint(20) unsigned NOT NULL, UNIQUE KEY folder_post (folder_id, post_id))");
$wpdb->query("CREATE TABLE IF NOT EXISTS {$p}realmedialibrary (id mediumint(9) NOT NULL AUTO_INCREMENT, parent mediumint(9) NOT NULL DEFAULT '-1', name tinytext NOT NULL, slug text NOT NULL, absolute text NOT NULL, owner bigint(20) NOT NULL, ord mediumint(10) NOT NULL DEFAULT '0', oldCustomOrder mediumint(10) DEFAULT NULL, contentCustomOrder tinyint(1) NOT NULL DEFAULT '0', type varchar(10) NOT NULL DEFAULT '0', restrictions varchar(255) NOT NULL DEFAULT '', cnt mediumint(10) DEFAULT NULL, importId bigint(20) DEFAULT NULL, PRIMARY KEY (id))");
$wpdb->query("CREATE TABLE IF NOT EXISTS {$p}realmedialibrary_posts (attachment bigint(20) NOT NULL, fid mediumint(9) NOT NULL DEFAULT '-1', isShortcut bigint(20) NOT NULL DEFAULT '0', nr bigint(20) DEFAULT NULL, oldCustomNr bigint(20) DEFAULT NULL, importData text, PRIMARY KEY (attachment, isShortcut))");

$rival = ['fbv', 'fbv_attachment_folder', 'catfolders', 'catfolders_posts', 'realmedialibrary', 'realmedialibrary_posts'];

foreach ($rival as $table) {
    $wpdb->query("DELETE FROM {$p}{$table}");
}

$names = ['P8 read one', 'P8 read two', 'P8 read three', 'P8 read four'];

foreach ($names as $i => $name) {
    $id = $i + 1;
    $inside = 3 === $id ? 2 : 0;

    $wpdb->insert("{$p}fbv", ['id' => $id, 'name' => $name, 'parent' => $inside, 'type' => 0, 'ord' => $id]);
    $wpdb->insert("{$p}catfolders", ['id' => $id, 'title' => $name, 'parent' => $inside, 'type' => 'attachment', 'ord' => $id]);
    $wpdb->insert("{$p}realmedialibrary", ['id' => $id, 'parent' => $inside ?: -1, 'name' => $name, 'slug' => sanitize_title($name), 'absolute' => $name, 'owner' => 1, 'ord' => $id, 'type' => '0']);

    foreach ($media as $file) {
        $wpdb->replace("{$p}fbv_attachment_folder", ['folder_id' => $id, 'attachment_id' => $file]);
        $wpdb->replace("{$p}catfolders_posts", ['folder_id' => $id, 'post_id' => $file]);
    }

    if (isset($media[0])) {
        $wpdb->replace("{$p}realmedialibrary_posts", ['attachment' => $media[0], 'fid' => $id, 'isShortcut' => 0]);
    }
}

$taxonomies = ['media_folder', 'wf_attachment_folders', 'media_category', 'attachment_category', 'wpmf-category', 'happyfiles_category'];
$terms = [];

foreach ($taxonomies as $taxonomy) {
    $previous = 0;

    foreach ($names as $i => $name) {
        $wpdb->insert($wpdb->terms, ['name' => $name, 'slug' => 'p8-read-' . wp_generate_password(8, false), 'term_group' => 0]);
        $term = (int) $wpdb->insert_id;
        $wpdb->insert($wpdb->term_taxonomy, ['term_id' => $term, 'taxonomy' => $taxonomy, 'description' => '', 'parent' => 2 === $i ? $previous : 0, 'count' => count($media)]);
        $tt = (int) $wpdb->insert_id;
        $terms[] = [$term, $tt];
        $previous = $term;

        foreach ($media as $file) {
            $wpdb->replace($wpdb->term_relationships, ['object_id' => $file, 'term_taxonomy_id' => $tt, 'term_order' => 0]);
        }
    }
}

wp_cache_flush();

$ours = ["{$p}folderfolio_folders", "{$p}folderfolio_attachment_folders", "{$p}folderfolio_folder_meta"];

// Everything that is not the plugin's own, table by table.
$others = static function () use ($wpdb, $ours): array {
    $out = [];

    foreach ($wpdb->get_col('SHOW TABLES') as $table) {
        if (in_array($table, $ours, true)) {
            continue;
        }

        $where = match ($table) {
            // The plugin's own options and transients, WordPress's own
            // transients and its cron, which move by themselves.
            $wpdb->options => " WHERE option_name NOT LIKE 'folderfolio%' AND option_name NOT LIKE '\\_transient%' AND option_name NOT LIKE '\\_site\\_transient%' AND option_name <> 'cron'",
            $wpdb->postmeta => " WHERE meta_key NOT LIKE '\\_folderfolio%'",
            $wpdb->usermeta => " WHERE meta_key NOT LIKE '%folderfolio%' AND meta_key <> 'session_tokens'",
            default => '',
        };

        $rows = $wpdb->get_results("SELECT * FROM `{$table}`{$where}", ARRAY_N);
        $out[$table] = count($rows) . ':' . md5(serialize($rows));
    }

    return $out;
};

$tree = static function () use ($wpdb, $ours): string {
    $all = [];

    foreach ($ours as $table) {
        $all[] = $wpdb->get_results("SELECT * FROM `{$table}`", ARRAY_N);
    }

    return md5(serialize($all));
};

$before = $others();
$treeBefore = $tree();

// The comparison has to be able to see a change: one rival row renamed,
// looked at, and put back.
$wpdb->update("{$p}fbv", ['name' => 'P8 read one, touched'], ['id' => 1]);
$touched = $others();
$wpdb->update("{$p}fbv", ['name' => 'P8 read one'], ['id' => 1]);
$control = $touched["{$p}fbv"] !== $before["{$p}fbv"] && $others() === $before;

$foldersBefore = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$ours[0]}");
$report = [];

foreach (['filebird', 'real-media-library', 'catfolders', 'folders', 'wicked-folders', 'enhanced-media-library', 'media-library-assistant', 'wp-media-folder', 'happyfiles'] as $key) {
    WP_CLI::runcommand("folderfolio import preview {$key} --user=sec_admin", ['launch' => false, 'return' => 'all', 'exit_error' => false]);
    $run = WP_CLI::runcommand("folderfolio import run {$key} --user=sec_admin --yes", ['launch' => false, 'return' => 'all', 'exit_error' => false]);
    wp_cache_flush();

    $made = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$ours[0]}") - $foldersBefore;
    $filed = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$ours[1]}");
    $afterRun = $others();

    $undo = WP_CLI::runcommand('folderfolio import undo --user=sec_admin --yes', ['launch' => false, 'return' => 'all', 'exit_error' => false]);
    wp_cache_flush();

    $afterUndo = $others();
    $moved = [];

    foreach ($before as $table => $sum) {
        if (($afterRun[$table] ?? '') !== $sum) {
            $moved[] = "{$table} (after the import)";
        }

        if (($afterUndo[$table] ?? '') !== $sum) {
            $moved[] = "{$table} (after the undo)";
        }
    }

    foreach (array_diff(array_keys($afterUndo), array_keys($before)) as $new) {
        $moved[] = "{$new} (a new table)";
    }

    $report[$key] = [
        'ran' => 0 === $run->return_code,
        'folders made' => $made,
        'moved outside the plugin' => $moved,
        'folders left after undo' => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$ours[0]}") - $foldersBefore,
        'undone' => 0 === $undo->return_code,
        // The run record and its stop flag are options of the plugin's own;
        // the three tables must be what they were, id for id.
        'the tree is what it was' => $tree() === $treeBefore,
    ];
}

// ---- take the rival data away again ----------------------------------------
foreach ($rival as $table) {
    $wpdb->query("DROP TABLE IF EXISTS {$p}{$table}");
}

foreach ($terms as [$term, $tt]) {
    $wpdb->delete($wpdb->term_relationships, ['term_taxonomy_id' => $tt]);
    $wpdb->delete($wpdb->term_taxonomy, ['term_taxonomy_id' => $tt]);
    $wpdb->delete($wpdb->terms, ['term_id' => $term]);
}

wp_cache_flush();

echo wp_json_encode(['tables compared' => count($before), 'a renamed rival row is seen' => $control, 'sources' => $report]), "\n";
