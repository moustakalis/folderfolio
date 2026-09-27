<?php

/**
 * Minimal Elementor stubs, for static analysis only.
 *
 * Never loaded at runtime and never shipped, like wp-cli-stubs.php beside it.
 * Only what includes/Blocks/ElementorGallery*.php touches, with the
 * signatures Elementor 4.2.4 declares — read from its source, not guessed:
 * includes/base/{controls-stack,element-base,widget-base}.php,
 * includes/managers/controls.php and includes/plugin.php. If the widget
 * starts calling something that is not here, PHPStan says so.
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
        /** @return string */
        abstract public function get_name();

        /**
         * @param array<string, mixed> $args
         */
        public function start_controls_section($section_id, array $args = []) {}

        public function end_controls_section() {}

        /**
         * @param array<string, mixed> $args
         * @param array<string, mixed> $options
         * @return bool
         */
        public function add_control($id, array $args, $options = []) {}

        /**
         * @return array<string, mixed>
         */
        public function get_settings_for_display($setting_key = null) {}

        protected function register_controls() {}
    }

    abstract class Element_Base extends Controls_Stack
    {
        /**
         * @return list<string>
         */
        public function get_style_depends() {}

        protected function is_dynamic_content(): bool {}

        public function has_widget_inner_wrapper(): bool {}

        protected function render() {}
    }

    abstract class Widget_Base extends Element_Base
    {
        /**
         * @param array<string, mixed> $data
         * @param array<string, mixed>|null $args
         */
        public function __construct($data = [], $args = null) {}

        /** @return string */
        public function get_title() {}

        /** @return string */
        public function get_icon() {}

        /** @return list<string> */
        public function get_categories() {}

        /** @return list<string> */
        public function get_keywords() {}

        public function render_plain_content() {}
    }

    class Plugin
    {
        /** @var Plugin */
        public static $instance;

        /** @var Core\Experiments\Manager */
        public $experiments;

        /**
         * Elementor documents both as always set; they are null until its
         * `init_components()` runs on `init`.
         *
         * @var \Elementor\Core\Editor\Editor|null
         */
        public $editor;

        /** @var Preview|null */
        public $preview;
    }

    class Preview
    {
        /** @return bool */
        public function is_preview_mode($post_id = 0) {}
    }
}

namespace Elementor\Core\Experiments {
    class Manager
    {
        /** @return bool */
        public function is_feature_active($feature_name, $check_dependencies = false) {}
    }
}

namespace Elementor\Core\Editor {
    class Editor
    {
        /** @return bool */
        public function is_edit_mode($post_id = null) {}
    }
}
