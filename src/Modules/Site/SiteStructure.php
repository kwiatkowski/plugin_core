<?php

namespace Core\Modules\Site;

use Core\Contracts\Describes;
use Core\Plugin;
use Core\Support\Project;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * What every project's plugin (_Theme) used to repeat – with ACF on:
 *  - the field groups as JSON in the project plugin's acf-json/ (versioned with the site, not the theme) – when that
 *    folder is there;
 *  - the options page „Witryna” (the site's own settings: contact, footer …) and „Ustawienia” → it on the project
 *    plugin's row in Wtyczki;
 *  - the fields' layout helpers in the panel (assets/css/acf.css: col-1-2 … col-3-4, box-important, acf-hidden-field).
 *
 * Filter `core/site/options_page` (array|false) – the options page's arguments (acf_add_options_page), false: none.
 */
final class SiteStructure implements Describes
{
    public const PAGE = 'theme-website';

    public function id(): string
    {
        return 'site';
    }

    public function name(): string
    {
        return __('Pola strony (ACF)', 'core');
    }

    public function about(): array
    {
        return [
            __('Grupy pól ACF zapisywane w acf-json/ pluginu projektu – razem ze stroną, nie z motywem.', 'core'),
            __('Strona opcji „Witryna” (kontakt, stopka…) i pomocnicze klasy układu pól w panelu.', 'core'),
        ];
    }

    public function state(): array
    {
        return function_exists('acf_add_options_page') ? ['on', __('działa', 'core')] : ['idle', __('brak ACF Pro', 'core')];
    }

    public function boot(): void
    {
        if (Project::path('acf-json') !== null) {
            add_filter('acf/settings/save_json', [self::class, 'jsonPath']);
            add_filter('acf/settings/load_json', [self::class, 'jsonPaths']);
        }

        add_action('acf/init', [self::class, 'optionsPage']);
        add_action('admin_enqueue_scripts', [self::class, 'style'], 500);
        add_filter('plugin_action_links', [self::class, 'link'], 20, 2);
    }

    public static function jsonPath(): string
    {
        return (string) Project::path('acf-json');
    }

    /** @param array<int|string, string> $paths the theme's acf-json/ out, the project plugin's in */
    public static function jsonPaths(array $paths): array
    {
        unset($paths[0]);
        $paths[] = self::jsonPath();

        return $paths;
    }

    public static function optionsPage(): void
    {
        $args = apply_filters('core/site/options_page', [
            'page_title' => __('Ustawienia witryny', 'core'),
            'menu_title' => __('Witryna', 'core'),
            'menu_slug' => self::PAGE,
            'capability' => 'edit_posts',
            'icon_url' => 'dashicons-editor-paste-word',
            'position' => 999,
            'redirect' => false,
        ]);

        if (is_array($args) && function_exists('acf_add_options_page')) {
            acf_add_options_page($args);
        }
    }

    public static function style(): void
    {
        if (!class_exists('ACF')) {
            return;
        }

        $core = Plugin::instance();
        wp_enqueue_style('core-acf', $core->url('assets/css/acf.css'), [], $core->assetVersion('assets/css/acf.css'));
    }

    /**
     * @param array<int|string, string> $links
     * @return array<int|string, string>
     */
    public static function link(array $links, string $file): array
    {
        $project = Project::file();

        if ($project === null || $file !== plugin_basename($project) || !current_user_can('edit_posts') || !function_exists('acf_add_options_page')) {
            return $links;
        }

        return ['settings' => '<a href="' . esc_url(admin_url('admin.php?page=' . self::PAGE)) . '">' . esc_html__('Ustawienia', 'core') . '</a>'] + $links;
    }
}
