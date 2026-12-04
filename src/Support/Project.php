<?php

namespace MKCore\Support;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The project plugin – the must-use plugin with `Core Role: project` in its header (_Theme): the site's fields
 * (acf-json/), its mail logo (assets/mail/logo.png) and what only this project does. Looked up once per request.
 *
 * Filter `mk_core/dashboard/project_plugin_prefix` – the older way: a plugin whose name starts with it (_THEME).
 */
final class Project
{
    private static string|false|null $file = null;

    /** the plugin's main file, null when there is none */
    public static function file(): ?string
    {
        if (self::$file === null) {
            self::$file = self::find() ?? false;
        }

        return self::$file === false ? null : self::$file;
    }

    /** the plugin's folder (no trailing slash), null when there is none */
    public static function dir(): ?string
    {
        $file = self::file();

        return $file === null ? null : dirname($file);
    }

    /** a path inside the plugin's folder when it exists there */
    public static function path(string $relative): ?string
    {
        $dir = self::dir();
        $path = $dir === null ? '' : $dir . '/' . ltrim($relative, '/');

        return $path !== '' && file_exists($path) ? $path : null;
    }

    /** the URL of a file inside the plugin's folder when it exists there */
    public static function url(string $relative): ?string
    {
        $path = self::path($relative);

        return $path === null ? null : plugins_url(ltrim($relative, '/'), (string) self::file());
    }

    private static function find(): ?string
    {
        if (!defined('WPMU_PLUGIN_DIR') || !function_exists('get_file_data')) {
            return null;
        }

        $prefix = (string) apply_filters('mk_core/dashboard/project_plugin_prefix', '_THEME');
        $fallback = null;

        foreach (glob(WPMU_PLUGIN_DIR . '/*/*.php') ?: [] as $file) {
            $data = get_file_data($file, ['name' => 'Plugin Name', 'role' => 'Core Role']);

            if ($data['name'] === '') {
                continue;
            }

            if (strtolower(trim($data['role'])) === 'project') {
                return $file;
            }

            if ($fallback === null && $prefix !== '' && str_starts_with($data['name'], $prefix)) {
                $fallback = $file;
            }
        }

        return $fallback;
    }
}
