<?php

namespace FolderFolio\Tests\Integration\Blocks;

use FolderFolio\Blocks\ElementorGallery;
use FolderFolio\Blocks\ElementorGalleryWidget;
use FolderFolio\Blocks\Gallery;
use FolderFolio\Database\Schema;
use FolderFolio\Domain\FolderKinds;
use FolderFolio\Domain\FolderService;
use WP_UnitTestCase;

/**
 * The Elementor widget is the gallery block with another settings panel.
 *
 * So most of what is asserted here is sameness, read from the block's own
 * files rather than restated: the defaults are block.json's, the orders and
 * ranges are the inspector's, and the markup is what `do_blocks()` makes of
 * the block with the same settings. Change the block and these fail until
 * the widget follows.
 *
 * Elementor itself is a stub (tests/fixtures/elementor-stub.php); the real
 * one is tests/e2e/elementor.spec.ts.
 */
class ElementorGalleryTest extends WP_UnitTestCase
{
    private static bool $loadedBeforeElementor = true;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        // Before the stub: the plugin booted without Elementor and never
        // touched the widget's class, which extends one of Elementor's.
        self::$loadedBeforeElementor = class_exists(ElementorGalleryWidget::class, false);

        if (!class_exists('\Elementor\Widget_Base')) {
            require_once dirname(__DIR__, 2) . '/fixtures/elementor-stub.php';
        }
    }

    public function setUp(): void
    {
        parent::setUp();

        (new Schema())->migrate();

        global $wpdb;
        $wpdb->query("DELETE FROM {$wpdb->prefix}folderfolio_attachment_folders");
        $wpdb->query("DELETE FROM {$wpdb->prefix}folderfolio_folders");
        $wpdb->query("DELETE FROM {$wpdb->prefix}folderfolio_folder_meta");

        wp_set_current_user($this->factory->user->create(['role' => 'administrator']));

        \Elementor\Plugin::$instance = new \Elementor\Plugin();
        \Elementor\Plugin::$instance->experiments = new class {
            public function is_feature_active(string $name): bool
            {
                return 'e_optimized_markup' === $name;
            }
        };
        $this->editing(false);
    }

    public function tearDown(): void
    {
        \Elementor\Plugin::$instance = null;
        set_current_screen('front');

        parent::tearDown();
    }

    private function editing(bool $on): void
    {
        \Elementor\Plugin::$instance->editor = new class ($on) {
            public function __construct(private bool $on)
            {
            }

            public function is_edit_mode(): bool
            {
                return $this->on;
            }
        };
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function widget(array $settings = []): ElementorGalleryWidget
    {
        return new ElementorGalleryWidget(['settings' => $settings]);
    }

    private function image(string $title = 'A photograph'): int
    {
        $id = $this->factory->post->create([
            'post_type' => 'attachment',
            'post_status' => 'inherit',
            'post_title' => $title,
            'post_parent' => $this->factory->post->create(['post_status' => 'publish']),
            'post_mime_type' => 'image/jpeg',
        ]);

        update_post_meta($id, '_wp_attached_file', 'folderfolio-test.jpg');
        wp_update_attachment_metadata($id, ['width' => 600, 'height' => 400, 'file' => 'folderfolio-test.jpg', 'sizes' => []]);

        return $id;
    }

    /**
     * @return array<string, mixed>
     */
    private function blockJson(): array
    {
        $json = json_decode((string) file_get_contents(FOLDERFOLIO_PLUGIN_DIR . 'blocks/gallery/block.json'), true);
        $this->assertIsArray($json);

        return $json;
    }

    private function inspector(): string
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/assets/src/apps/gallery/Inspector.tsx');
        $this->assertNotSame('', $source, 'The block inspector is where the widget reads its ranges from.');

        return $source;
    }

    /**
     * @test
     */
    public function the_plugin_boots_without_elementor_and_never_loads_the_widget(): void
    {
        $this->assertFalse(
            self::$loadedBeforeElementor,
            'The widget class extends Elementor; anything that loads it without Elementor is a fatal on every site without Elementor.'
        );
        $this->assertNotFalse(has_action('elementor/widgets/register'));
    }

    /**
     * @test
     */
    public function elementors_register_action_gets_the_widget(): void
    {
        $manager = new class {
            /** @var list<object> */
            public array $registered = [];

            public function register(object $widget): void
            {
                $this->registered[] = $widget;
            }
        };

        do_action('elementor/widgets/register', $manager);

        $widgets = array_values(array_filter(
            $manager->registered,
            static fn(object $w): bool => $w instanceof ElementorGalleryWidget
        ));

        $this->assertCount(1, $widgets);
        $this->assertSame('folderfolio-gallery', $widgets[0]->get_name());
        $this->assertSame('Folder gallery', $widgets[0]->get_title());
    }

    /**
     * @test
     */
    public function its_defaults_are_the_blocks(): void
    {
        $expected = [];

        foreach ($this->blockJson()['attributes'] as $name => $attribute) {
            $expected[$name] = $attribute['default'];
        }

        $this->assertSame(
            $expected,
            ElementorGallery::attributes($this->widget()->get_settings_for_display()),
            "An untouched widget must be an untouched block."
        );
    }

    /**
     * @test
     */
    public function its_orders_and_ranges_are_the_inspectors(): void
    {
        $inspector = $this->inspector();

        preg_match_all("/value: '([a-z_]+:(?:asc|desc))'/", $inspector, $orders);
        $this->assertSame($orders[1], ElementorGallery::ORDERS, 'The same six, in the same order.');
        $this->assertSame(
            $orders[1],
            array_keys($this->widget()->controls['order']['options']),
            'And the control offers them in that order.'
        );

        foreach (['columns' => ElementorGallery::COLUMNS, 'gap' => ElementorGallery::GAP, 'limit' => ElementorGallery::LIMIT] as $name => $range) {
            $this->assertSame(
                1,
                preg_match("/label=\\{t\\('{$name}'.*?min=\\{(\\d+)\\}\\s*max=\\{(\\d+)\\}/s", $inspector, $m),
                "The inspector's {$name} range"
            );
            $this->assertSame([(int) $m[1], (int) $m[2]], $range, $name);
        }

        $enum = $this->blockJson()['attributes'];
        $this->assertSame($enum['linkTo']['enum'], array_keys($this->widget()->controls['link_to']['options']));
        $this->assertSame($enum['layout']['enum'], array_keys($this->widget()->controls['layout']['options']));
    }

    /**
     * @test
     */
    public function hostile_settings_come_out_as_the_block_would_save_them(): void
    {
        $a = ElementorGallery::attributes([
            'folder' => 'folder-0',
            'include_subfolders' => 'no',
            'layout' => '<script>',
            'columns' => 99,
            'gap' => ['unit' => 'px', 'size' => -5],
            'order' => 'post_title; DROP TABLE',
            'limit' => '500',
            'link_to' => 'javascript:alert(1)',
            'lightbox' => 'yes',
        ]);

        $this->assertSame([], $a['folderIds']);
        $this->assertFalse($a['includeDescendants']);
        $this->assertSame('grid', $a['layout']);
        $this->assertSame(8, $a['columns']);
        $this->assertSame(0, $a['gap']);
        $this->assertSame(['date', 'desc'], [$a['orderBy'], $a['order']]);
        $this->assertSame(100, $a['limit']);
        $this->assertSame('none', $a['linkTo']);
        $this->assertTrue($a['lightbox'], 'No link, so the lightbox may stay.');

        $this->assertFalse(
            ElementorGallery::attributes(['link_to' => 'media', 'lightbox' => 'yes'])['lightbox'],
            'An image that links somewhere cannot also open in place — the block only offers the lightbox with no link.'
        );

        foreach (['folder-12' => 12, '12' => 12, 'folder-x' => null, '-3' => null, 'folder-' => null, '1e3' => null] as $in => $out) {
            $this->assertSame($out, ElementorGallery::folderId((string) $in), (string) $in);
        }

        $this->assertSame(7, ElementorGallery::folderId(7));
        $this->assertNull(ElementorGallery::folderId(['folder-7']));
    }

    /**
     * @test
     */
    public function it_renders_exactly_what_the_block_renders(): void
    {
        $folder = \FolderFolio::createFolder('Holidays');
        \FolderFolio::assign([$this->image('One'), $this->image('Two')], $folder->id);

        $html = $this->widget([
            'folder' => ElementorGallery::KEY_PREFIX . $folder->id,
            'layout' => 'masonry',
            'columns' => 4,
            'gap' => ['unit' => 'px', 'size' => 8],
            'order' => 'title:asc',
            'link_to' => 'media',
        ])->content();

        $block = do_blocks(sprintf(
            '<!-- wp:folderfolio/gallery {"folderIds":[%d],"layout":"masonry","columns":4,"gap":8,"orderBy":"title","order":"asc","linkTo":"media"} /-->',
            $folder->id
        ));

        $this->assertSame(2, substr_count($html, '<li'));
        // WordPress 7.x writes the style without its closing `;`; 6.x keeps it.
        $this->assertMatchesRegularExpression('/style="--ff-gallery-columns:4;--ff-gallery-gap:8px;?"/', $html);
        $this->assertSame(trim($block), trim($html), 'The widget is the block — the same markup, byte for byte.');
        $this->assertTrue(wp_style_is('folderfolio-gallery', 'enqueued'), "And the block's stylesheet came with it.");
    }

    /**
     * @test
     */
    public function a_visitor_gets_nothing_and_the_editor_gets_a_prompt(): void
    {
        $this->assertSame('', $this->widget()->content(), 'Unconfigured, on the page: nothing at all.');

        $empty = \FolderFolio::createFolder('Empty');
        $this->assertSame('', $this->widget(['folder' => 'folder-' . $empty->id])->content());

        $this->editing(true);

        $this->assertStringContainsString(
            'Pick a folder and every image in it becomes this gallery.',
            $this->widget()->content()
        );
        $this->assertStringContainsString(
            'This folder has no images yet.',
            $this->widget(['folder' => 'folder-' . $empty->id])->content()
        );

        \Elementor\Plugin::$instance->editor = null;
        \Elementor\Plugin::$instance->preview = new class {
            public function is_preview_mode(): bool
            {
                return true;
            }
        };
        $this->assertStringContainsString('folderfolio-elementor-placeholder', $this->widget()->content(), "And in Elementor's preview frame.");
    }

    /**
     * @test
     */
    public function the_folder_list_puts_galleries_first_by_path(): void
    {
        $brand = \FolderFolio::createFolder('Brand');
        $logos = \FolderFolio::createFolder('Logos', $brand->id);
        $alpha = \FolderFolio::createFolder('alpha');
        $shoot = \FolderFolio::createFolder('Shoot 10');
        $shoot2 = \FolderFolio::createFolder('Shoot 9');
        (new FolderService())->setKind($logos->id, FolderKinds::GALLERY);

        $options = ElementorGallery::folderOptions();

        $this->assertSame(
            [
                'folder-' . $logos->id => 'Brand / Logos (gallery)',
                'folder-' . $alpha->id => 'alpha',
                'folder-' . $brand->id => 'Brand',
                'folder-' . $shoot2->id => 'Shoot 9',
                'folder-' . $shoot->id => 'Shoot 10',
            ],
            $options
        );

        // Every key a string key, so the editor's JavaScript keeps this order.
        foreach (array_keys($options) as $key) {
            $this->assertIsString($key);
            $this->assertFalse(is_numeric($key), $key);
        }

        wp_set_current_user($this->factory->user->create(['role' => 'contributor']));
        $this->assertSame([], ElementorGallery::folderOptions(), 'A contributor cannot see the library\'s folders, so the editor page does not carry them.');
    }

    /**
     * @test
     */
    public function the_folder_list_is_only_built_where_a_panel_can_open(): void
    {
        $folder = \FolderFolio::createFolder('Holidays');

        $this->assertSame(['' => ''], $this->widget()->controls['folder']['options'], 'On the front end: no tree walk.');

        set_current_screen('dashboard');

        $this->assertArrayHasKey('folder-' . $folder->id, $this->widget()->controls['folder']['options']);
    }

    /**
     * @test
     */
    public function what_elementor_keeps_in_the_post_is_the_shortcode(): void
    {
        $folder = \FolderFolio::createFolder('Holidays');
        \FolderFolio::assign([$this->image()], $folder->id);

        $widget = $this->widget(['folder' => 'folder-' . $folder->id, 'columns' => 2, 'lightbox' => 'yes']);
        $plain = $widget->plainContent();

        $this->assertSame(
            sprintf('[folderfolio_gallery id="%d" subfolders="no" layout="grid" columns="2" gap="16" orderby="date" order="desc" limit="0" link="none" lightbox="yes"]', $folder->id),
            $plain
        );

        // Core's lightbox mints ids per render (the gallery's, its own
        // `uniqid()` per image, and on WordPress 7.x a `data-wp-key` per
        // figure); everything else is the same.
        $strip = static fn(string $h): string => (string) preg_replace(
            ['/folderfolio-gallery-\d+/', '/&quot;imageId&quot;:&quot;[0-9a-f]+&quot;/', '/ data-wp-key="[^"]*"/'],
            ['G', 'I', ''],
            $h
        );
        $this->assertSame($strip(trim($widget->content())), $strip(trim(do_shortcode($plain))), 'With Elementor gone, the page still shows the same gallery.');

        $this->assertSame('', $this->widget()->plainContent());
    }

    /**
     * @test
     */
    public function it_is_never_cached_and_brings_the_blocks_stylesheet(): void
    {
        $widget = $this->widget();

        $this->assertTrue($widget->dynamic(), "Elementor's element cache would freeze a folder that is meant to change.");
        $this->assertSame('folderfolio-gallery', $widget->get_style_depends()[0]);
        $this->assertSame(
            wp_style_is('wp-block-image', 'registered'),
            in_array('wp-block-image', $widget->get_style_depends(), true),
            "Core's image styles come along exactly where core registers them one block at a time."
        );
        $this->assertTrue(wp_style_is('folderfolio-gallery', 'registered'));
        $this->assertFalse($widget->has_widget_inner_wrapper(), 'Optimised markup on: no inner wrapper, as Elementor\'s own widgets.');
    }
}
