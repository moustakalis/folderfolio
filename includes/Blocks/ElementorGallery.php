<?php

declare(strict_types=1);

namespace FolderFolio\Blocks;

use FolderFolio\Domain\FolderKinds;
use FolderFolio\Domain\FolderService;
use FolderFolio\Support\Capabilities;
use FolderFolio\Support\PostTypes;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The gallery block, as an Elementor widget — everything but the widget class.
 *
 * **Elementor is never a dependency.** The only thing this plugin does about
 * Elementor unconditionally is add a callback to `elementor/widgets/register`,
 * an action only Elementor fires. The widget class, which extends Elementor's
 * `Widget_Base`, is loaded by that callback and nowhere else — so on a site
 * without Elementor it is never autoloaded and never parsed.
 *
 * **The widget is the block with a different settings panel.** Its settings
 * are mapped to the block's attributes here and rendered by
 * Gallery::render(), which is `render_block()` on the block itself: the same
 * query (GalleryQuery — readable, public, capped), the same markup, the same
 * stylesheet and the same core lightbox. Nothing about what a visitor sees is
 * written twice.
 *
 * What lives here rather than in the widget is everything that can be tested
 * without Elementor loaded: the mapping, the folder list and the labels.
 */
final class ElementorGallery
{
    /** The widget's name in Elementor — its type in `_elementor_data`. */
    public const WIDGET = 'folderfolio-gallery';

    /**
     * How a folder is spelled in the widget's folder control.
     *
     * Not the bare id, because Elementor's control hands its options to the
     * editor as a JavaScript object, and a JavaScript object iterates
     * integer-like keys in ascending numeric order before any other — so the
     * list would come out sorted by folder id, galleries-first and
     * alphabetical both lost. A prefix makes every key a string key, and
     * string keys keep the order they were written in.
     */
    public const KEY_PREFIX = 'folder-';

    /**
     * The block editor's orders, as its inspector offers them: one control,
     * both halves. Folder order first, as there.
     */
    public const ORDERS = ['folder:asc', 'date:desc', 'date:asc', 'title:asc', 'menu_order:asc', 'rand:desc'];

    public const LINKS = ['none', 'media', 'attachment'];

    /** The block inspector's ranges, which are the widget's. */
    public const COLUMNS = [1, 8];

    public const GAP = [0, 48];

    public const LIMIT = [0, 100];

    public function register(): void
    {
        add_action('elementor/widgets/register', [$this, 'registerWidget']);
    }

    /**
     * @param object $manager Elementor's `Widgets_Manager`.
     */
    public function registerWidget($manager): void
    {
        if (!is_object($manager) || !method_exists($manager, 'register')) {
            return;
        }

        $manager->register(new ElementorGalleryWidget());
    }

    /**
     * The widget's settings, as the block's attributes.
     *
     * Every value is checked, because `_elementor_data` is JSON in post meta
     * that anything can write — an import, another plugin, a person with a
     * database client. What comes out is what the block would have saved.
     *
     * @param array<string, mixed> $settings
     *
     * @return array{folderIds: list<int>, includeDescendants: bool, layout: string, columns: int, gap: int, orderBy: string, order: string, limit: int, linkTo: string, lightbox: bool}
     */
    public static function attributes(array $settings): array
    {
        $folderId = self::folderId($settings['folder'] ?? null);

        $order = is_string($settings['order'] ?? null) && in_array($settings['order'], self::ORDERS, true)
            ? $settings['order']
            : 'date:desc';
        [$orderBy, $direction] = explode(':', $order);

        $linkTo = is_string($settings['link_to'] ?? null) && in_array($settings['link_to'], self::LINKS, true)
            ? $settings['link_to']
            : 'none';

        return [
            'folderIds' => null === $folderId ? [] : [$folderId],
            'includeDescendants' => self::on($settings['include_subfolders'] ?? null),
            'layout' => 'masonry' === ($settings['layout'] ?? null) ? 'masonry' : 'grid',
            'columns' => self::size($settings['columns'] ?? null, 3, self::COLUMNS),
            'gap' => self::size($settings['gap'] ?? null, 16, self::GAP),
            'orderBy' => $orderBy,
            'order' => $direction,
            'limit' => self::size($settings['limit'] ?? null, 0, self::LIMIT),
            'linkTo' => $linkTo,
            // Only with no link, as in the block: an image that links
            // somewhere cannot also open in place.
            'lightbox' => 'none' === $linkTo && self::on($settings['lightbox'] ?? null),
        ];
    }

    /**
     * `folder-12` → 12. A bare number is taken too, for anyone writing the
     * widget's data in code.
     */
    public static function folderId(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        if (!is_string($value)) {
            return null;
        }

        if (1 === preg_match('/^(?:' . preg_quote(self::KEY_PREFIX, '/') . ')?([1-9][0-9]*)$/', trim($value), $match)) {
            return (int) $match[1];
        }

        return null;
    }

    /**
     * What the folder control lists: galleries first, then every other
     * folder, each by its full path.
     *
     * The block's picker is a tree with a *Galleries* group above it; this is
     * a searchable list — Elementor's select2 — so the path is the label,
     * because typing "logos" should find "Brand / Logos", and the galleries
     * come first as they do there. Each folder is listed once: a key can only
     * be in the list once.
     *
     * **Empty for anyone who cannot see the library's folders.** The list is
     * written into the editor's page, and an Elementor editor can be a
     * contributor who has never been allowed to see the media library — the
     * same rule the block's tree meets at the REST API.
     *
     * @return array<string, string>
     */
    public static function folderOptions(?FolderService $folders = null): array
    {
        if (!Capabilities::canUseFolders(PostTypes::MEDIA)) {
            return [];
        }

        $galleries = [];
        $others = [];

        self::walk(($folders ?? new FolderService())->tree(PostTypes::MEDIA, 'none'), '', $galleries, $others);

        $byPath = static fn(string $a, string $b): int => strnatcasecmp($a, $b);
        uasort($galleries, $byPath);
        uasort($others, $byPath);

        $options = [];

        foreach ($galleries as $key => $path) {
            /* translators: %s is a folder's path, e.g. "Brand / Logos". */
            $options[$key] = sprintf(__('%s (gallery)', 'folderfolio'), $path);
        }

        return $options + $others;
    }

    /**
     * @param list<array<string, mixed>> $nodes
     * @param array<string, string>      $galleries
     * @param array<string, string>      $others
     */
    private static function walk(array $nodes, string $parentPath, array &$galleries, array &$others): void
    {
        foreach ($nodes as $node) {
            $name = is_string($node['name'] ?? null) ? $node['name'] : '';
            $path = '' === $parentPath ? $name : $parentPath . ' / ' . $name;
            $key = self::KEY_PREFIX . (int) ($node['id'] ?? 0);

            if (FolderKinds::GALLERY === ($node['kind'] ?? null)) {
                $galleries[$key] = $path;
            } else {
                $others[$key] = $path;
            }

            $children = $node['children'] ?? [];

            if (is_array($children) && [] !== $children) {
                /** @var list<array<string, mixed>> $children */
                self::walk($children, $path, $galleries, $others);
            }
        }
    }

    /**
     * Is this render for Elementor's editor rather than for a visitor?
     *
     * The editor needs something to click on where the gallery will be; a
     * visitor needs nothing at all (render.php's rule). Elementor answers
     * this in two places — its preview frame, and the AJAX render it does on
     * every setting change — and both are asked.
     */
    public static function isEditing(): bool
    {
        if (!class_exists('\Elementor\Plugin', false)) {
            return false;
        }

        $elementor = \Elementor\Plugin::$instance;

        if (!is_object($elementor)) {
            return false;
        }

        $editing = isset($elementor->editor) && is_object($elementor->editor)
            && method_exists($elementor->editor, 'is_edit_mode')
            && (bool) $elementor->editor->is_edit_mode();

        $previewing = isset($elementor->preview) && is_object($elementor->preview)
            && method_exists($elementor->preview, 'is_preview_mode')
            && (bool) $elementor->preview->is_preview_mode();

        return $editing || $previewing;
    }

    /**
     * The editor's stand-in for a gallery that would render as nothing.
     *
     * Only ever in Elementor's editor. Inline styles, because this is the
     * only rule it would need and the gallery's stylesheet is the one
     * visitors download.
     */
    public static function placeholder(bool $hasFolder): string
    {
        $text = $hasFolder
            ? __('This folder has no images yet. Add some in the media library and they will appear here.', 'folderfolio')
            : __('Pick a folder and every image in it becomes this gallery.', 'folderfolio');

        return '<div class="folderfolio-elementor-placeholder" style="padding:24px;border:1px dashed currentColor;text-align:center;opacity:.7">'
            . esc_html($text)
            . '</div>';
    }

    /**
     * Elementor's switcher saves `yes` or an empty string.
     */
    private static function on(mixed $value): bool
    {
        return true === $value || 'yes' === $value;
    }

    /**
     * Elementor's slider saves `['unit' => 'px', 'size' => 3]`; code that
     * writes the data by hand may save the number.
     *
     * @param array{0: int, 1: int} $range
     */
    private static function size(mixed $value, int $default, array $range): int
    {
        if (is_array($value)) {
            $value = $value['size'] ?? null;
        }

        if (!is_numeric($value)) {
            return $default;
        }

        return max($range[0], min($range[1], (int) $value));
    }
}
