<?php
/**
 * The nine importers against hostile data — security audit, phase 3.
 *
 *   wp --path=<rig> --user=sec_admin eval-file tests/security/hostile-import.php
 *
 * **The rig only.** It creates three rival plugins' tables (as their own
 * `CREATE TABLE`s make them) and six taxonomies' terms, every name in them
 * hostile, then for each source previews, imports and undoes — reading every
 * query that runs with `tests/Integration/Security/SqlText.php`, and every
 * name that was stored. It removes what it made. Refuses a site that is not
 * the rig (the `FF_SECURITY_RIG` constant its setup writes).
 *
 * What it proves, per source:
 *  - no text from a rival's table is ever SQL (bound, or not in the query);
 *  - nothing is stored that `sanitize_text_field()` would not have stored —
 *    no tag survives the import, however the rival held it;
 *  - the run ends, and undo takes everything back.
 */

if (!defined('FF_SECURITY_RIG') || !FF_SECURITY_RIG) {
    WP_CLI::error('Not the security rig.');
}

require_once dirname(__DIR__) . '/Integration/Security/SqlText.php';

use FolderFolio\Tests\Integration\Security\SqlText;

global $wpdb;

$names = [
    'sql' => SqlText::HOSTILE,
    'img' => 'zqa <img src=x onerror="__ffx(\'img\')"> zqc',
    'script' => 'zqa </script><script>__ffx(1)</script> zqc',
    'entity' => 'zqa &lt;img src=x onerror=__ffx(1)&gt; zqc',
    'entity2' => 'zqa &amp;lt;img src=x onerror=__ffx(1)&amp;gt; zqc',
    'dq' => 'zqa " onmouseover="__ffx(1)" x=" zqc',
    'format' => 'zqa %s %1$s %d 100% zqc',
    'control' => "zqa \x1b[2J\x07 bell \u{202E}gnp.exe zqc",
    'long' => 'zqa ' . str_repeat('W', 240) . ' zqc',
    'empty' => '   ',
    'slash' => 'zqa a/b\\c ../../etc/passwd zqc',
];

$media = array_map('intval', get_posts(['post_type' => 'attachment', 'post_status' => 'inherit', 'numberposts' => 3, 'fields' => 'ids']));
$p = $wpdb->prefix;

// ---- the three table plugins, as their own installers make them ----------
$wpdb->query("CREATE TABLE IF NOT EXISTS {$p}fbv (id int(11) unsigned NOT NULL AUTO_INCREMENT, name varchar(250) NOT NULL, parent int(11) NOT NULL DEFAULT '0', type int(2) NOT NULL DEFAULT '0', ord int(11) DEFAULT '0', created_by int(11) DEFAULT '0', PRIMARY KEY (id))");
$wpdb->query("CREATE TABLE IF NOT EXISTS {$p}fbv_attachment_folder (folder_id int(11) unsigned NOT NULL, attachment_id bigint(20) unsigned NOT NULL, PRIMARY KEY (folder_id, attachment_id))");
$wpdb->query("CREATE TABLE IF NOT EXISTS {$p}catfolders (id int(11) unsigned NOT NULL AUTO_INCREMENT, title varchar(250) NOT NULL, parent int(11) unsigned NOT NULL DEFAULT '0', type varchar(20) NOT NULL DEFAULT 'attachment', ord int(11) unsigned DEFAULT '0', created_by bigint(20) NOT NULL DEFAULT '0', PRIMARY KEY (id))");
$wpdb->query("CREATE TABLE IF NOT EXISTS {$p}catfolders_posts (folder_id int(11) unsigned NOT NULL, post_id bigint(20) unsigned NOT NULL, UNIQUE KEY folder_post (folder_id, post_id))");
$wpdb->query("CREATE TABLE IF NOT EXISTS {$p}realmedialibrary (id mediumint(9) NOT NULL AUTO_INCREMENT, parent mediumint(9) NOT NULL DEFAULT '-1', name tinytext NOT NULL, slug text NOT NULL, absolute text NOT NULL, owner bigint(20) NOT NULL, ord mediumint(10) NOT NULL DEFAULT '0', oldCustomOrder mediumint(10) DEFAULT NULL, contentCustomOrder tinyint(1) NOT NULL DEFAULT '0', type varchar(10) NOT NULL DEFAULT '0', restrictions varchar(255) NOT NULL DEFAULT '', cnt mediumint(10) DEFAULT NULL, importId bigint(20) DEFAULT NULL, PRIMARY KEY (id))");
$wpdb->query("CREATE TABLE IF NOT EXISTS {$p}realmedialibrary_posts (attachment bigint(20) NOT NULL, fid mediumint(9) NOT NULL DEFAULT '-1', isShortcut bigint(20) NOT NULL DEFAULT '0', nr bigint(20) DEFAULT NULL, oldCustomNr bigint(20) DEFAULT NULL, importData text, PRIMARY KEY (attachment, isShortcut))");

foreach (['fbv', 'fbv_attachment_folder', 'catfolders', 'catfolders_posts', 'realmedialibrary', 'realmedialibrary_posts'] as $table) {
    $wpdb->query("DELETE FROM {$p}{$table}");
}

$i = 0;

foreach ($names as $name) {
    $i++;
    $inside = 0 === $i % 3 ? $i - 1 : 0;

    $wpdb->insert("{$p}fbv", ['id' => $i, 'name' => mb_substr($name, 0, 250), 'parent' => $inside, 'type' => 0, 'ord' => $i]);
    $wpdb->insert("{$p}catfolders", ['id' => $i, 'title' => mb_substr($name, 0, 250), 'parent' => $inside, 'type' => 'attachment', 'ord' => $i]);
    $wpdb->insert("{$p}realmedialibrary", ['id' => $i, 'parent' => $inside ?: -1, 'name' => mb_substr($name, 0, 250), 'slug' => $name, 'absolute' => $name, 'owner' => 1, 'ord' => $i, 'type' => '0']);

    foreach ($media as $file) {
        $wpdb->replace("{$p}fbv_attachment_folder", ['folder_id' => $i, 'attachment_id' => $file]);
        $wpdb->replace("{$p}catfolders_posts", ['folder_id' => $i, 'post_id' => $file]);
    }

    if (isset($media[0])) {
        $wpdb->replace("{$p}realmedialibrary_posts", ['attachment' => $media[0], 'fid' => $i, 'isShortcut' => 0]);
    }
}

// ---- the six taxonomy plugins: rows, since their taxonomies are not here --
$taxonomies = ['media_folder', 'wf_attachment_folders', 'media_category', 'attachment_category', 'wpmf-category', 'happyfiles_category'];
$terms = [];

foreach ($taxonomies as $taxonomy) {
    $previous = 0;
    $n = 0;

    foreach ($names as $name) {
        $n++;
        $wpdb->insert($wpdb->terms, ['name' => mb_substr($name, 0, 200), 'slug' => 'ff-hostile-' . wp_generate_password(8, false), 'term_group' => 0]);
        $term = (int) $wpdb->insert_id;
        $wpdb->insert($wpdb->term_taxonomy, ['term_id' => $term, 'taxonomy' => $taxonomy, 'description' => $name, 'parent' => 0 === $n % 3 ? $previous : 0, 'count' => 0]);
        $tt = (int) $wpdb->insert_id;
        $terms[] = [$term, $tt];
        $previous = $term;

        foreach ($media as $file) {
            $wpdb->replace($wpdb->term_relationships, ['object_id' => $file, 'term_taxonomy_id' => $tt, 'term_order' => 0]);
        }
    }
}

wp_cache_flush();

// ---- every query, read ------------------------------------------------------
$faults = [];
$seen = 0;
$current = '';

add_filter('query', static function (string $sql) use (&$faults, &$seen, &$current): string {
    if (SqlText::mentions($sql) && 0 !== stripos(ltrim($sql), 'INSERT INTO `' . $GLOBALS['wpdb']->terms)) {
        $seen++;

        foreach (SqlText::faults($sql) as $fault) {
            $faults[] = "{$current}: {$fault}";
        }
    }

    return $sql;
}, 99);

$folders = $p . 'folderfolio_folders';
$before = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$folders}");
$report = [];
$stored = [];

$sources = ['filebird', 'real-media-library', 'catfolders', 'folders', 'wicked-folders', 'enhanced-media-library', 'media-library-assistant', 'wp-media-folder', 'happyfiles'];

foreach ($sources as $key) {
    $current = $key;
    $wpdb->last_error = '';

    $preview = WP_CLI::runcommand("folderfolio import preview {$key} --user=sec_admin", ['launch' => false, 'return' => 'all', 'exit_error' => false]);
    $run = WP_CLI::runcommand("folderfolio import run {$key} --user=sec_admin --yes", ['launch' => false, 'return' => 'all', 'exit_error' => false]);

    $made = $wpdb->get_col($wpdb->prepare('SELECT name FROM %i WHERE id > %d ORDER BY id', $folders, 0));
    $new = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$folders}") - $before;

    foreach ($wpdb->get_results("SELECT id, name, slug, color, icon FROM {$folders}", ARRAY_A) as $row) {
        foreach (['name', 'slug', 'color', 'icon'] as $column) {
            $value = (string) $row[$column];

            if ($value !== wp_strip_all_tags($value) || 1 === preg_match('/[\x00-\x1F\x7F]/', $value) || mb_strlen($value) > 191) {
                $stored[] = "{$key}: {$column} of folder {$row['id']} = " . wp_json_encode($value);
            }
        }
    }

    $undo = WP_CLI::runcommand('folderfolio import undo --user=sec_admin --yes', ['launch' => false, 'return' => 'all', 'exit_error' => false]);
    $left = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$folders}") - $before;

    $report[] = sprintf(
        '%-24s preview %d · run %d · folders made %d · left after undo %d%s',
        $key,
        $preview->return_code,
        $run->return_code,
        $new,
        $left,
        '' !== $wpdb->last_error ? " · DB ERROR: {$wpdb->last_error}" : ''
    );

    if (0 !== $run->return_code) {
        $report[] = '    ' . trim(substr($run->stderr . $run->stdout, 0, 300));
    }
}

// ---- and out again ------------------------------------------------------------
foreach (['fbv', 'fbv_attachment_folder', 'catfolders', 'catfolders_posts', 'realmedialibrary', 'realmedialibrary_posts'] as $table) {
    $wpdb->query("DROP TABLE IF EXISTS {$p}{$table}");
}

foreach ($terms as [$term, $tt]) {
    $wpdb->delete($wpdb->term_relationships, ['term_taxonomy_id' => $tt]);
    $wpdb->delete($wpdb->term_taxonomy, ['term_taxonomy_id' => $tt]);
    $wpdb->delete($wpdb->terms, ['term_id' => $term]);
}

wp_cache_flush();

WP_CLI::line(implode("\n", $report));
WP_CLI::line("queries that carried a rival's text: {$seen}");
WP_CLI::line('SQL faults: ' . (count($faults) ?: 'none'));

foreach (array_slice(array_unique($faults), 0, 20) as $fault) {
    WP_CLI::line("  {$fault}");
}

WP_CLI::line('stored unclean: ' . (count($stored) ?: 'none'));

foreach (array_slice(array_unique($stored), 0, 20) as $line) {
    WP_CLI::line("  {$line}");
}

if ([] !== $faults || [] !== $stored) {
    WP_CLI::halt(1);
}
