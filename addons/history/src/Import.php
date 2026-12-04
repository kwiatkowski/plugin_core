<?php

namespace MKCore\Addons\History;

/**
 * Historia: Simple History's events moved over, once (wp history-import, or ▶ in the tab) – the last days that
 * Historia keeps. Only what Historia writes itself (posts, media, logins and accounts, plugins, WordPress' settings),
 * in its words; the rest (translations, terms, „an update is out”, Site Health) is left. Run again – the imported ones
 * are replaced, nothing doubles.
 */
final class Import
{
    public static function table(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'simple_history';
    }

    public static function available(): bool
    {
        global $wpdb;

        return (string) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like(self::table()))) === self::table();
    }

    /** @return int how many were imported */
    public static function run(int $days): int
    {
        global $wpdb;

        if (!self::available()) {
            return 0;
        }

        $wpdb->delete(Log::table(), ['source' => 'import']);

        $since = gmdate('Y-m-d H:i:s', time() - max(1, $days) * DAY_IN_SECONDS);
        $done = 0;
        $last = 0;

        while (true) {
            $rows = $wpdb->get_results($wpdb->prepare('SELECT id, logger, level, date FROM ' . self::table() . ' WHERE date >= %s AND id > %d ORDER BY id ASC LIMIT 500', $since, $last)) ?: [];

            if (!$rows) {
                break;
            }

            $ids = array_map(static fn (object $row): int => (int) $row->id, $rows);
            $contexts = [];

            foreach ($wpdb->get_results('SELECT history_id, `key`, value FROM ' . self::table() . '_contexts WHERE history_id IN (' . implode(',', $ids) . ')') ?: [] as $context) {
                $contexts[(int) $context->history_id][(string) $context->key] = (string) $context->value;
            }

            foreach ($rows as $row) {
                $last = (int) $row->id;
                $event = self::event((string) $row->logger, $contexts[$last] ?? []);

                if ($event === null) {
                    continue;
                }

                $c = $contexts[$last] ?? [];
                $user = (int) ($c['_user_id'] ?? 0);
                $level = (string) $row->level;

                Log::add($event + [
                    'time' => (int) strtotime($row->date . ' UTC'),
                    'source' => 'import',
                    'user' => $user && get_userdata($user) ? $user : 0,
                    'login' => (string) ($c['_user_login'] ?? ''),
                    'ip' => (string) ($c['_server_http_x_forwarded_for_0'] ?? $c['_server_remote_addr'] ?? ''),
                    'level' => $event['level'] ?? (in_array($level, ['error', 'critical', 'alert', 'emergency'], true) ? 'error' : ($level === 'warning' ? 'warning' : 'info')),
                ]);

                $done++;
            }
        }

        return $done;
    }

    /** a Simple History event in Historia's words – null: not one of ours */
    private static function event(string $logger, array $c): ?array
    {
        $key = (string) ($c['_message_key'] ?? '');
        $data = array_filter(['ua' => (string) ($c['server_http_user_agent'] ?? '')]);
        $diff = static function (array $pairs) use ($c): array {
            $rows = [];

            foreach ($pairs as $label => [$old, $new]) {
                if (isset($c[$old], $c[$new]) && $c[$old] !== $c[$new]) {
                    $rows[] = [$label, (string) $c[$old], (string) $c[$new]];
                }
            }

            return $rows;
        };

        switch ($logger . ':' . $key) {
            case 'SimplePostLogger:post_created':
            case 'SimplePostLogger:post_updated':
            case 'SimplePostLogger:post_trashed':
            case 'SimplePostLogger:post_restored':
            case 'SimplePostLogger:post_deleted':
                $type = get_post_type_object((string) ($c['post_type'] ?? ''));
                $rows = $diff([__('Tytuł', 'mk-core') => ['post_prev_post_title', 'post_new_post_title'], __('Status', 'mk-core') => ['post_prev_status', 'post_new_status'], __('Adres (slug)', 'mk-core') => ['post_prev_post_name', 'post_new_post_name']]);

                if (!empty($c['post_content_diff']) || !empty($c['post_new_post_content'])) {
                    $rows[] = [__('Treść', 'mk-core'), '', __('zmieniona', 'mk-core')];
                }

                return [
                    'type' => 'content',
                    'action' => ['post_created' => 'post_created', 'post_updated' => 'post_updated', 'post_trashed' => 'post_trashed', 'post_restored' => 'post_restored', 'post_deleted' => 'post_deleted'][$key],
                    'message' => [
                        'post_created' => __('Utworzono {object}', 'mk-core'),
                        'post_updated' => __('Zaktualizowano {object}', 'mk-core'),
                        'post_trashed' => __('Przeniesiono do kosza {object}', 'mk-core'),
                        'post_restored' => __('Przywrócono z kosza {object}', 'mk-core'),
                        'post_deleted' => __('Usunięto na stałe {object}', 'mk-core'),
                    ][$key],
                    'level' => in_array($key, ['post_trashed', 'post_deleted'], true) ? 'warning' : 'info',
                    'object' => (string) ($c['post_title'] ?? ''),
                    'object_id' => (int) ($c['post_id'] ?? 0),
                    'data' => $data + array_filter(['note' => $type ? mb_strtolower((string) $type->labels->singular_name) : '', 'diff' => $rows]),
                ];

            case 'SimpleMediaLogger:attachment_created':
            case 'SimpleMediaLogger:attachment_updated':
            case 'SimpleMediaLogger:attachment_deleted':
                $size = (int) ($c['attachment_filesize'] ?? 0);

                return [
                    'type' => 'media',
                    'action' => ['attachment_created' => 'media_added', 'attachment_updated' => 'media_updated', 'attachment_deleted' => 'media_deleted'][$key],
                    'message' => ['attachment_created' => __('Dodano plik {object}', 'mk-core'), 'attachment_updated' => __('Zmieniono plik {object}', 'mk-core'), 'attachment_deleted' => __('Usunięto plik {object}', 'mk-core')][$key],
                    'level' => $key === 'attachment_deleted' ? 'warning' : 'info',
                    'object' => (string) ($c['attachment_filename'] ?? $c['attachment_title'] ?? ''),
                    'object_id' => (int) ($c['attachment_id'] ?? 0),
                    'data' => $data + array_filter(['note' => $size ? size_format($size, $size >= MB_IN_BYTES ? 1 : 0) : '']),
                ];

            case 'SimpleUserLogger:user_logged_in':
                return ['type' => 'login', 'action' => 'login', 'message' => __('Zalogowano', 'mk-core'), 'data' => $data];

            case 'SimpleUserLogger:user_logged_out':
                return ['type' => 'login', 'action' => 'logout', 'message' => __('Wylogowano', 'mk-core'), 'data' => $data];

            case 'SimpleUserLogger:user_login_failed':
            case 'SimpleUserLogger:user_unknown_login_failed':
                return [
                    'type' => 'login',
                    'action' => 'login_failed',
                    'message' => __('Nieudane logowanie na {object}', 'mk-core'),
                    'level' => 'warning',
                    'object' => (string) ($c['login'] ?? $c['failed_username'] ?? '—'),
                    'data' => $data + ['note' => $key === 'user_login_failed' ? __('złe hasło', 'mk-core') : __('nie ma takiego konta', 'mk-core')],
                ];

            case 'SimpleUserLogger:user_created':
                return ['type' => 'users', 'action' => 'user_created', 'message' => __('Utworzono konto {object}', 'mk-core'), 'object' => (string) ($c['created_user_login'] ?? ''), 'object_id' => (int) ($c['created_user_id'] ?? 0), 'data' => $data];

            case 'SimpleUserLogger:user_deleted':
                return ['type' => 'users', 'action' => 'user_deleted', 'message' => __('Usunięto konto {object}', 'mk-core'), 'level' => 'warning', 'object' => (string) ($c['deleted_user_login'] ?? ''), 'object_id' => (int) ($c['deleted_user_id'] ?? 0), 'data' => $data];

            case 'SimpleUserLogger:user_updated_profile':
                $rows = $diff([__('E-mail', 'mk-core') => ['user_prev_user_email', 'user_new_user_email'], __('Wyświetlana nazwa', 'mk-core') => ['user_prev_display_name', 'user_new_display_name']]);

                if (!empty($c['edited_user_password_changed'])) {
                    $rows[] = [__('Hasło', 'mk-core'), '', __('zmienione', 'mk-core')];
                }

                return ['type' => 'users', 'action' => 'user_updated', 'message' => __('Zmieniono konto {object}', 'mk-core'), 'object' => (string) ($c['edited_user_login'] ?? ''), 'object_id' => (int) ($c['edited_user_id'] ?? 0), 'data' => $data + array_filter(['diff' => $rows])];

            case 'SimpleUserLogger:user_role_updated':
                return ['type' => 'users', 'action' => 'user_role', 'message' => __('Zmieniono rolę konta {object}', 'mk-core'), 'object' => (string) ($c['edited_user_login'] ?? ''), 'object_id' => (int) ($c['edited_user_id'] ?? 0), 'data' => $data + array_filter(['diff' => $diff([__('Rola', 'mk-core') => ['old_role', 'new_role']])])];

            case 'SimpleUserLogger:user_requested_password_reset_link':
                return ['type' => 'users', 'action' => 'password_reset_asked', 'message' => __('Poproszono o reset hasła {object}', 'mk-core'), 'object' => (string) ($c['user_login'] ?? ''), 'data' => $data];

            case 'SimpleUserLogger:user_password_reseted':
                return ['type' => 'users', 'action' => 'password_reset', 'message' => __('Ustawiono nowe hasło {object}', 'mk-core'), 'object' => (string) ($c['user_login'] ?? $c['_user_login'] ?? ''), 'data' => $data];

            case 'SimplePluginLogger:plugin_activated':
                return ['type' => 'plugins', 'action' => 'plugin_on', 'message' => __('Włączono wtyczkę {object}', 'mk-core'), 'object' => (string) ($c['plugin_name'] ?? ''), 'data' => $data];

            case 'SimplePluginLogger:plugin_deactivated':
                return ['type' => 'plugins', 'action' => 'plugin_off', 'message' => __('Wyłączono wtyczkę {object}', 'mk-core'), 'level' => 'warning', 'object' => (string) ($c['plugin_name'] ?? ''), 'data' => $data];

            case 'SimplePluginLogger:plugin_installed':
                return ['type' => 'plugins', 'action' => 'installed', 'message' => __('Zainstalowano {object}', 'mk-core'), 'object' => trim(($c['plugin_name'] ?? '') . ' ' . ($c['plugin_version'] ?? '')), 'data' => $data + ['note' => __('wtyczka', 'mk-core')]];

            case 'SimplePluginLogger:plugin_deleted':
                return ['type' => 'plugins', 'action' => 'removed', 'message' => __('Usunięto {object}', 'mk-core'), 'level' => 'warning', 'object' => (string) ($c['plugin_name'] ?? ''), 'data' => $data + ['note' => __('wtyczka', 'mk-core')]];

            case 'SimplePluginLogger:plugin_updated':
            case 'SimplePluginLogger:plugin_bulk_updated':
                return ['type' => 'plugins', 'action' => 'updated', 'message' => __('Zaktualizowano {object}', 'mk-core'), 'object' => (string) ($c['plugin_name'] ?? ''), 'data' => $data + array_filter(['note' => __('wtyczka', 'mk-core'), 'diff' => $diff([__('Wersja', 'mk-core') => ['plugin_prev_version', 'plugin_version']])])];

            case 'SimpleThemeLogger:theme_switched':
                return ['type' => 'plugins', 'action' => 'theme_switched', 'message' => __('Zmieniono motyw na {object}', 'mk-core'), 'level' => 'warning', 'object' => (string) ($c['theme_name'] ?? ''), 'data' => $data];

            case 'SimpleCoreUpdatesLogger:core_updated':
            case 'SimpleCoreUpdatesLogger:core_auto_updated':
                return ['type' => 'plugins', 'action' => 'updated', 'message' => __('Zaktualizowano {object}', 'mk-core'), 'object' => 'WordPress', 'data' => $data + array_filter(['note' => 'WordPress', 'diff' => $diff([__('Wersja', 'mk-core') => ['prev_version', 'new_version']])])];

            case 'SimpleOptionsLogger:option_updated':
                $option = (string) ($c['option'] ?? '');

                return ['type' => 'settings', 'action' => 'settings', 'message' => __('Zmieniono ustawienia {object}', 'mk-core'), 'object' => 'WordPress', 'data' => $data + ['diff' => [[$option, (string) ($c['old_value'] ?? ''), (string) ($c['new_value'] ?? '')]]]];
        }

        return null;
    }
}
