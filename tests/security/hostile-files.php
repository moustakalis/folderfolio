<?php
/**
 * More traps for the ZIP — security audit, phase 4.
 *
 *   wp --path=<rig> --user=sec_admin eval-file tests/security/hostile-files.php
 *
 * **The rig only** (it refuses a site without the rig's constant). The
 * fixtures already hold an attachment whose file is `../../wp-config.php` and
 * one that is a symlink out of uploads. This adds, all filed under *Traps*:
 *
 *  - paths that leave uploads other ways: an absolute path, a `php://`
 *    wrapper, a `phar://` one, a file reached through a symlinked
 *    **directory**, an image whose `original_image` climbs out;
 *  - files in uploads whose own names are hostile: a backslash path, a
 *    newline, a colon, a reserved device name, 240 characters, two that
 *    differ only by case, a trailing dot, a leading dash;
 *  - folders whose names are: `..`, a path, a drive, a device name, dots and
 *    spaces, 191 characters — written past the sanitisers.
 *
 * Prints the ids as JSON. tests/security/zip-read.py reads the ZIP that
 * comes out.
 */

if (!defined('FF_SECURITY_RIG') || !FF_SECURITY_RIG) {
    WP_CLI::error('Not the security rig.');
}

global $wpdb;

$uploads = wp_get_upload_dir();
$dir = trailingslashit($uploads['basedir']) . 'ff-traps';
wp_mkdir_p($dir);

$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=');
$traps = (int) $wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE name = %s', $wpdb->prefix . 'folderfolio_folders', 'Traps'));
$now = current_time('mysql', true);
$out = ['traps' => $traps, 'files' => [], 'folders' => []];

$attach = static function (string $attached, string $title, int $folder) use ($wpdb, $now): int {
    $id = wp_insert_attachment(['post_title' => $title, 'post_mime_type' => 'image/png', 'post_status' => 'inherit']);
    // Straight in: update_attached_file() would make the path relative.
    update_post_meta($id, '_wp_attached_file', wp_slash($attached));
    $wpdb->replace($wpdb->prefix . 'folderfolio_attachment_folders', ['folder_id' => $folder, 'attachment_id' => $id, 'sort_order' => 0, 'assigned_at' => $now]);

    return $id;
};

// ---- paths that leave uploads ------------------------------------------------
$outsideDir = dirname(ABSPATH) . '/' . basename(untrailingslashit(ABSPATH)) . '-outside-dir';
wp_mkdir_p($outsideDir);
file_put_contents($outsideDir . '/secret.png', "FF-SEC-CANARY-OUTSIDE-DIR\n" . $png);
@symlink($outsideDir, $dir . '/linked-dir');

$out['files']['absolute'] = $attach('/etc/passwd', 'absolute', $traps);
$out['files']['absolute_config'] = $attach(ABSPATH . 'wp-config.php', 'absolute config', $traps);
$out['files']['wrapper'] = $attach('php://filter/read=convert.base64-encode/resource=' . ABSPATH . 'wp-config.php', 'wrapper', $traps);
$out['files']['phar'] = $attach('phar://' . ABSPATH . 'wp-config.php/x', 'phar', $traps);
$out['files']['file_scheme'] = $attach('file://' . ABSPATH . 'wp-config.php', 'file scheme', $traps);
$out['files']['dotdot_inside'] = $attach('ff-traps/../../../wp-config.php', 'dot dot', $traps);
$out['files']['linked_dir'] = $attach('ff-traps/linked-dir/secret.png', 'through a linked directory', $traps);
$out['files']['missing'] = $attach('ff-traps/never-was.png', 'missing', $traps);

file_put_contents($dir . '/has-original.png', $png);
$original = $attach('ff-traps/has-original.png', 'original climbs out', $traps);
update_post_meta($original, '_wp_attachment_metadata', ['width' => 1, 'height' => 1, 'file' => 'ff-traps/has-original.png', 'original_image' => '../../../wp-config.php', 'sizes' => []]);
$out['files']['original'] = $original;

// ---- names that are hostile, on real files -------------------------------------
$names = [
    'backslash' => "evil\\..\\..\\x.png",
    'newline' => "new\nline.png",
    'colon' => 'C:evil.png',
    'device' => 'CON.png',
    'device_bare' => 'nul',
    'long' => str_repeat('L', 236) . '.png',
    'case_a' => 'Same.png',
    'case_b' => 'same.PNG',
    'trailing_dot' => 'trailing.png.',
    'dash' => '-rf.png',
    'dots' => '...',
    'star' => 'a*b?c<d>e|f".png',
    'unicode_nfc' => "caf\u{00E9}.png",
    'unicode_nfd' => "cafe\u{0301}.png",
    'rtl' => "photo\u{202E}gnp.exe.png",
];

foreach ($names as $key => $name) {
    $path = $dir . '/' . $name;

    if (false === @file_put_contents($path, $png)) {
        $out['files'][$key] = 'not creatable here';
        continue;
    }

    $out['files'][$key] = $attach('ff-traps/' . $name, "named {$key}", $traps);
}

// ---- folders named past the sanitisers ------------------------------------------
$table = $wpdb->prefix . 'folderfolio_folders';
$parentPath = (string) $wpdb->get_var($wpdb->prepare('SELECT path FROM %i WHERE id = %d', $table, $traps));

file_put_contents($dir . '/inside.png', $png);

foreach ([
    'dotdot' => '..',
    'path' => '../../../etc',
    'drive' => 'C:\\Windows\\System32',
    'device' => 'con',
    'dots' => '. . .',
    'slash' => 'a/b/c',
    'long' => str_repeat('F', 191),
    'empty' => ' ',
    'same_1' => 'Twin',
    'same_2' => 'twin',
    'newline' => "two\r\nlines",
] as $key => $name) {
    $wpdb->insert($table, ['parent_id' => $traps, 'path' => '', 'depth' => 2, 'object_type' => 'attachment', 'name' => $name, 'sort_order' => 50, 'created_at' => $now, 'updated_at' => $now]);
    $folder = (int) $wpdb->insert_id;

    if ($folder <= 0) {
        $out['folders'][$key] = 'not storable';
        continue;
    }

    $wpdb->update($table, ['path' => "{$parentPath}{$folder}/"], ['id' => $folder]);
    $out['folders'][$key] = $folder;
    $attach('ff-traps/inside.png', "in {$key}", $folder);
}

wp_cache_set_last_changed('folderfolio');
wp_cache_flush();

WP_CLI::line((string) wp_json_encode($out));
