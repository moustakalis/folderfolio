<?php

/**
 * Just enough of Elementor to construct and render a widget in PHPUnit.
 *
 * The integration suite runs without Elementor — CI installs none, and the
 * plugin must boot without it, which the whole suite passing already shows.
 * The widget class extends Elementor's Widget_Base, so testing it needs one.
 * This is that, and no more: controls are recorded as added, settings are the
 * controls' defaults under whatever the test saved, and `render()` is reached
 * through `content()`, a test-only door.
 *
 * The widget against the real Elementor 4.2.4 is tests/e2e/elementor.spec.ts,
 * which runs where Elementor is installed.
 *
 * Loaded only by ElementorGalleryTest, and only if Elementor is not already
 * there.
 *
 * @phpcs:disable
 */

namespace Elementor {
    class Controls_Manager
    {
        public const TAB_CONTENT = 'content';
        public const SELECT = 'select';
        public const SELECT2 = 'select2';
        public const SWITCHER = 'switcher';
        public const SLIDER = 'slider';
        public const NUMBER = 'number';
    }

    abstract class Controls_Stack
    {
        /** @var array<string, array<string, mixed>> */
        public array $controls = [];

        /** @var array<string, array<string, mixed>> */
        public array $sections = [];

        private ?string $section = null;

        /** @var array<string, mixed> */
        protected array $saved = [];

        abstract public function get_name();

        public function start_controls_section($section_id, array $args = [])
        {
            $this->section = $section_id;
            $this->sections[$section_id] = $args;
        }

        public function end_controls_section()
        {
            $this->section = null;
        }

        public function add_control($id, array $args, $options = [])
        {
            $this->controls[$id] = $args + ['section' => $this->section];

            return true;
        }

        public function get_settings_for_display($setting_key = null)
        {
            $settings = [];

            foreach ($this->controls as $id => $control) {
                $settings[$id] = array_key_exists($id, $this->saved) ? $this->saved[$id] : ($control['default'] ?? null);
            }

            return null === $setting_key ? $settings : ($settings[$setting_key] ?? null);
        }

        protected function register_controls() {}

        protected function render() {}
    }

    abstract class Element_Base extends Controls_Stack
    {
        public function get_style_depends()
        {
            return [];
        }

        // False here, though Elementor's own default is true: what the test
        // asserts is that the widget says so itself, not that a default does.
        protected function is_dynamic_content(): bool
        {
            return false;
        }

        public function has_widget_inner_wrapper(): bool
        {
            return true;
        }

        public function dynamic(): bool
        {
            return $this->is_dynamic_content();
        }
    }

    abstract class Widget_Base extends Element_Base
    {
        public function __construct($data = [], $args = null)
        {
            $this->saved = is_array($data['settings'] ?? null) ? $data['settings'] : [];
            $this->register_controls();
        }

        public function get_title()
        {
            return '';
        }

        public function get_icon()
        {
            return '';
        }

        public function get_categories()
        {
            return ['general'];
        }

        public function get_keywords()
        {
            return [];
        }

        public function render_plain_content()
        {
            $this->render();
        }

        /** Test-only: what render() prints. */
        public function content(): string
        {
            ob_start();
            $this->render();

            return (string) ob_get_clean();
        }

        /** Test-only: what render_plain_content() prints. */
        public function plainContent(): string
        {
            ob_start();
            $this->render_plain_content();

            return (string) ob_get_clean();
        }
    }

    class Plugin
    {
        /** @var Plugin|null */
        public static $instance;

        /** @var object|null */
        public $experiments;

        /** @var object|null */
        public $editor;

        /** @var object|null */
        public $preview;
    }
}
