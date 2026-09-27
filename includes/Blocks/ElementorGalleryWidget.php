<?php

declare(strict_types=1);

namespace FolderFolio\Blocks;

use Elementor\Controls_Manager;
use Elementor\Widget_Base;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * *Folder gallery*, in Elementor.
 *
 * **Loaded only by ElementorGallery::registerWidget()**, which only Elementor
 * calls — this file extends a class that exists only when Elementor is
 * active, so nothing else may name it.
 *
 * The settings panel is the block inspector's, control for control: the same
 * labels, ranges, defaults and order of options. The render is the block's
 * (ElementorGallery has the why). What is Elementor's own is the panel's
 * shape — a searchable folder list rather than the tree — and the plain
 * content Elementor keeps in the post, which is the shortcode.
 */
final class ElementorGalleryWidget extends Widget_Base
{
    public function get_name(): string
    {
        return ElementorGallery::WIDGET;
    }

    public function get_title(): string
    {
        return __('Folder gallery', 'folderfolio');
    }

    public function get_icon(): string
    {
        return 'eicon-gallery-grid';
    }

    /**
     * @return list<string>
     */
    public function get_categories(): array
    {
        return ['general'];
    }

    /**
     * block.json's, plus "folderfolio" for someone who knows the plugin by
     * name.
     *
     * @return list<string>
     */
    public function get_keywords(): array
    {
        return ['gallery', 'folder', 'images', 'media', 'folderfolio'];
    }

    /**
     * The block's stylesheet, registered by Gallery on `init` — and core's
     * image block's, where core loads block styles one block at a time.
     *
     * Named here so Elementor enqueues them in its preview frame as well as on
     * the page; `render_block()` enqueues them too, but the editor's AJAX
     * render happens where nothing enqueued can be printed. Core's image
     * styles are what hide the lightbox's trigger button until an image is
     * hovered: without them Elementor's preview drew an empty box under every
     * image once *Expand on click* was on (manual test, 27 Sep). Where core
     * loads its whole block library instead, `wp-block-image` is not
     * registered and there is nothing to add.
     *
     * @return list<string>
     */
    public function get_style_depends(): array
    {
        $handles = ['folderfolio-gallery'];

        if (wp_style_is('wp-block-image', 'registered')) {
            $handles[] = 'wp-block-image';
        }

        return $handles;
    }

    /**
     * Never cached. Adding a file to the folder is supposed to change the
     * page, and Random is supposed to be random — Elementor's element cache
     * would freeze both.
     */
    protected function is_dynamic_content(): bool
    {
        return true;
    }

    /**
     * Without the extra `<div>` where Elementor's own widgets go without it.
     */
    public function has_widget_inner_wrapper(): bool
    {
        return !\Elementor\Plugin::$instance->experiments->is_feature_active('e_optimized_markup');
    }

    protected function register_controls(): void
    {
        $this->start_controls_section('section_gallery', [
            'label' => __('Gallery', 'folderfolio'),
            'tab' => Controls_Manager::TAB_CONTENT,
        ]);

        // The list is built only where somebody can open the panel. Elementor
        // registers every widget's controls on the front end as well, to read
        // defaults — a tree walk per page view for a list nobody sees.
        $options = is_admin() ? ElementorGallery::folderOptions() : [];

        $this->add_control('folder', [
            'label' => __('Folder', 'folderfolio'),
            'type' => Controls_Manager::SELECT2,
            'label_block' => true,
            'multiple' => false,
            'options' => ['' => ''] + $options,
            'default' => '',
            'select2options' => [
                'placeholder' => __('Choose folder', 'folderfolio'),
                'allowClear' => true,
            ],
            'description' => is_admin() && [] === $options
                ? __('No folder you can see yet. Folders are made in the media library.', 'folderfolio')
                : '',
        ]);

        $this->add_control('include_subfolders', [
            'label' => __('Include subfolders', 'folderfolio'),
            'type' => Controls_Manager::SWITCHER,
            'default' => '',
        ]);

        $this->add_control('order', [
            'label' => __('Order by', 'folderfolio'),
            'type' => Controls_Manager::SELECT,
            'default' => 'date:desc',
            'options' => [
                'folder:asc' => __('Folder order', 'folderfolio'),
                'date:desc' => __('Newest first', 'folderfolio'),
                'date:asc' => __('Oldest first', 'folderfolio'),
                'title:asc' => __('Title, A to Z', 'folderfolio'),
                'menu_order:asc' => __('Media library order', 'folderfolio'),
                'rand:desc' => __('Random', 'folderfolio'),
            ],
        ]);

        $this->add_control('limit', [
            'label' => __('Maximum images', 'folderfolio'),
            // A number, not a slider: a slider labels its value in pixels.
            'type' => Controls_Manager::NUMBER,
            'min' => ElementorGallery::LIMIT[0],
            'max' => ElementorGallery::LIMIT[1],
            'step' => 1,
            'default' => 0,
            'description' => __('0 shows all of them.', 'folderfolio'),
        ]);

        $this->add_control('link_to', [
            'label' => __('Link to', 'folderfolio'),
            'type' => Controls_Manager::SELECT,
            'default' => 'none',
            'options' => [
                'none' => __('Nothing', 'folderfolio'),
                'media' => __('The image file', 'folderfolio'),
                'attachment' => __('The attachment page', 'folderfolio'),
            ],
        ]);

        $this->add_control('lightbox', [
            'label' => __('Expand on click', 'folderfolio'),
            'type' => Controls_Manager::SWITCHER,
            'default' => '',
            'description' => __(
                'Uses the lightbox WordPress already ships, so the page stays free of extra scripts until someone clicks.',
                'folderfolio'
            ),
            'condition' => ['link_to' => 'none'],
        ]);

        $this->end_controls_section();

        $this->start_controls_section('section_layout', [
            'label' => __('Layout', 'folderfolio'),
            'tab' => Controls_Manager::TAB_CONTENT,
        ]);

        $this->add_control('layout', [
            'label' => __('Layout', 'folderfolio'),
            'type' => Controls_Manager::SELECT,
            'default' => 'grid',
            'options' => [
                'grid' => __('Grid', 'folderfolio'),
                'masonry' => __('Masonry', 'folderfolio'),
            ],
        ]);

        $this->add_control('columns', [
            'label' => __('Columns', 'folderfolio'),
            'type' => Controls_Manager::NUMBER,
            'min' => ElementorGallery::COLUMNS[0],
            'max' => ElementorGallery::COLUMNS[1],
            'step' => 1,
            'default' => 3,
        ]);

        $this->add_control('gap', [
            'label' => __('Gap', 'folderfolio'),
            'type' => Controls_Manager::SLIDER,
            'size_units' => ['px'],
            'range' => ['px' => ['min' => ElementorGallery::GAP[0], 'max' => ElementorGallery::GAP[1], 'step' => 1]],
            'default' => ['unit' => 'px', 'size' => 16],
        ]);

        $this->end_controls_section();
    }

    protected function render(): void
    {
        /** @var array<string, mixed> $settings */
        $settings = $this->get_settings_for_display();
        $attributes = ElementorGallery::attributes($settings);

        $html = [] === $attributes['folderIds'] ? '' : Gallery::render($attributes);

        if ('' === trim($html)) {
            if (ElementorGallery::isEditing()) {
                // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in placeholder().
                echo ElementorGallery::placeholder([] !== $attributes['folderIds']);
            }

            return;
        }

        // The block's own markup — escaped as render.php built it, and
        // escaping it again would strip the srcset core wrote.
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        echo $html;
    }

    /**
     * What Elementor keeps in `post_content`, for when it is not there to
     * render the page — deactivated, or a feed, or a search index.
     *
     * The shortcode, not a snapshot of the markup: with Elementor gone the
     * page still shows the folder as it is now, not as it was on the day the
     * page was last saved.
     */
    public function render_plain_content(): void
    {
        /** @var array<string, mixed> $settings */
        $settings = $this->get_settings_for_display();
        $a = ElementorGallery::attributes($settings);

        if ([] === $a['folderIds']) {
            return;
        }

        $shortcode = sprintf(
            '[%s id="%d" subfolders="%s" layout="%s" columns="%d" gap="%d" orderby="%s" order="%s" limit="%d" link="%s" lightbox="%s"]',
            GalleryShortcode::TAG,
            $a['folderIds'][0],
            $a['includeDescendants'] ? 'yes' : 'no',
            $a['layout'],
            $a['columns'],
            $a['gap'],
            $a['orderBy'],
            $a['order'],
            $a['limit'],
            $a['linkTo'],
            $a['lightbox'] ? 'yes' : 'no'
        );

        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every value above is an int or one of a fixed list.
        echo $shortcode;
    }
}
