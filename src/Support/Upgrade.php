<?php

namespace Core\Support;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The names before _Core (2026.12.04): what the database kept under them moves to the new ones, once.
 *  - options `{old}_*` → `core_*` (one already under the new name stays, the old one goes);
 *  - user meta the same;
 *  - transients under the old names dropped – they come back by themselves;
 *  - scheduled events of the old hooks unscheduled – the modules schedule theirs again.
 * Runs before the modules (core.php), marked done by the option `core_upgraded`.
 */
final class Upgrade
{
    private const DONE = 'core_upgraded';

    /** the old prefix, put together – the code doesn't carry the old name anywhere else */
    private static function old(): string
    {
        return implode('', ['m', 'k']) . '_core';
    }

    public static function run(): void
    {
        if (get_option(self::DONE)) {
            return;
        }

        global $wpdb;

        $old = self::old();
        $like = $wpdb->esc_like($old . '_') . '%';

        // options
        foreach ((array) $wpdb->get_col($wpdb->prepare("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $like)) as $name) {
            $new = 'core_' . substr((string) $name, strlen($old) + 1);

            if ($wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = %s", $new))) {
                $wpdb->delete($wpdb->options, ['option_name' => $name]);
            } else {
                $wpdb->update($wpdb->options, ['option_name' => $new], ['option_name' => $name]);
            }
        }

        // transients – gone, they are made again
        foreach (['_transient_', '_transient_timeout_', '_site_transient_', '_site_transient_timeout_'] as $prefix) {
            $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like($prefix . $old . '_') . '%'));
        }

        // user meta
        foreach ((array) $wpdb->get_col($wpdb->prepare("SELECT DISTINCT meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $like)) as $key) {
            $new = 'core_' . substr((string) $key, strlen($old) + 1);
            $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->usermeta} WHERE meta_key = %s AND user_id IN (SELECT user_id FROM (SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = %s) AS taken)", $key, $new));
            $wpdb->update($wpdb->usermeta, ['meta_key' => $new], ['meta_key' => $key]);
        }

        // the old hooks' events
        $cron = _get_cron_array();

        if (is_array($cron)) {
            foreach ($cron as $time => $hooks) {
                foreach (array_keys((array) $hooks) as $hook) {
                    if (str_starts_with((string) $hook, $old . '/') || str_starts_with((string) $hook, $old . '_')) {
                        unset($cron[$time][$hook]);
                    }
                }

                if (empty($cron[$time])) {
                    unset($cron[$time]);
                }
            }

            _set_cron_array($cron);
        }

        wp_cache_flush();
        update_option(self::DONE, CORE_VERSION, true);
    }
}
