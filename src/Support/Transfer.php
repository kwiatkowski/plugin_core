<?php

namespace MKCore\Support;

use MKCore\Contracts\Configurable;
use MKCore\Modules\Environment\EnvSwitcher;
use MKCore\Plugin;

/**
 * Settings → MK Core: export / import of what the panel saved – the whole plugin (the add-ons switched on and every
 * module's fields) or one module (e.g. "login") – as a code to copy and paste (another environment, another project),
 * or straight to / from another environment.
 *
 * The code: "MKCORE1-" + base64url(gzdeflate(JSON)); the JSON:
 *     {"format": "mk-core-settings", "version": 1, "mk_core": "2026.11.26.13", "site": "https://…", "env": "production",
 *      "scope": "all", "exported": "2026-11-26T10:00:00+00:00", "addons": ["login"], "modules": {"login": {…}}}
 * Only what the panel saved travels – a value set in .env stays a matter of that server.
 *
 * Between environments (ENV_URLS of the switcher): this site calls the other one's admin-ajax.php (action
 * mk_core_sync – admin-ajax, because a stage behind Basic Auth lets it through), signed with HMAC-SHA256 of the shared
 * CORE_SYNC_KEY (.env, the same on every environment of the project) and a timestamp – valid 5 minutes.
 */
final class Transfer
{
    public const FORMAT = 'mk-core-settings';

    private const WINDOW = 300;

    private const CODE_PREFIX = 'MKCORE1-';

    /** the scope's settings as one line to copy */
    public static function encode(array $data): string
    {
        $json = (string) wp_json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return self::CODE_PREFIX . rtrim(strtr(base64_encode((string) gzdeflate($json, 9)), '+/', '-_'), '=');
    }

    /** a pasted code – or plain JSON, just in case */
    public static function decode(string $code): array
    {
        $code = trim($code);

        if (str_starts_with($code, self::CODE_PREFIX)) {
            $raw = base64_decode(strtr(preg_replace('/\s+/', '', substr($code, strlen(self::CODE_PREFIX))), '-_', '+/'), true);
            $code = $raw === false ? '' : (string) @gzinflate($raw);
        }

        $data = json_decode($code, true);

        if (!is_array($data) || ($data['format'] ?? '') !== self::FORMAT) {
            throw new \RuntimeException(__('To nie jest kod ustawień – skopiuj go jeszcze raz w całości.', 'mk-core'));
        }

        return $data;
    }

    public static function key(): string
    {
        return (string) Settings::external('CORE_SYNC_KEY');
    }

    /** @return array<string, Configurable> the modules with fields, by id */
    private static function configurable(): array
    {
        return array_filter(Plugin::instance()->modules(), static fn ($module): bool => $module instanceof Configurable);
    }

    /** the ids a scope covers: "all" – every module with fields and every add-on (also switched off), else just the one */
    private static function ids(string $scope): array
    {
        $ids = array_unique(array_merge(array_keys(self::configurable()), array_keys(Addons::available())));

        return $scope === 'all' ? array_values($ids) : (in_array($scope, $ids, true) ? [$scope] : []);
    }

    public static function valid(string $scope): bool
    {
        return $scope === 'all' || self::ids($scope) !== [];
    }

    /** @return array<string, mixed> */
    public static function export(string $scope): array
    {
        $data = [
            'format' => self::FORMAT,
            'version' => 1,
            'mk_core' => CORE_VERSION,
            'site' => home_url(),
            'env' => self::current(),
            'scope' => $scope,
            'exported' => gmdate('c'),
        ];

        if ($scope === 'all') {
            $data['addons'] = Addons::enabled();
            $data['off'] = Addons::off();
        }

        $data['modules'] = [];

        foreach (self::ids($scope) as $id) {
            $stored = Settings::stored($id);

            if ($stored !== []) {
                $data['modules'][$id] = $stored;
            }
        }

        return $data;
    }

    /**
     * What a file / another environment sent – only the part the scope covers.
     *
     * @return string[] what was imported, for the message
     */
    public static function import(array $data, string $scope): array
    {
        if (($data['format'] ?? '') !== self::FORMAT || !is_array($data['modules'] ?? null)) {
            throw new \RuntimeException(__('To nie jest plik ustawień.', 'mk-core'));
        }

        $done = [];
        $modules = self::configurable();

        // the add-ons only with the whole plugin – and not when .env decides
        if ($scope === 'all' && isset($data['addons']) && is_array($data['addons']) && Addons::fromEnv() === null) {
            Addons::save(array_map('sanitize_key', $data['addons']));
            $done[] = __('moduły', 'mk-core');
        }

        if ($scope === 'all' && isset($data['off']) && is_array($data['off'])) {
            update_option(Addons::OFF_OPTION, array_values(array_diff(array_map('sanitize_key', $data['off']), Addons::REQUIRED)));
        }

        foreach (self::ids($scope) as $id) {
            if (!array_key_exists($id, $data['modules'])) {
                // the module saved nothing there – back to its defaults here too, so both sides match
                if ($scope === $id || $scope === 'all') {
                    delete_option(Settings::option($id));
                }

                continue;
            }

            $values = is_array($data['modules'][$id]) ? $data['modules'][$id] : [];

            if (isset($modules[$id])) {
                Settings::import($modules[$id], $values);
            } else {
                // an add-on switched off here: its code isn't loaded, so its fields aren't known – the plain values
                update_option(Settings::option($id), array_filter($values, static fn ($value): bool => is_scalar($value) || is_array($value)));
            }

            $done[] = $id;
        }

        return $done;
    }

    // ---- between environments

    public static function current(): string
    {
        $switcher = Plugin::instance()->module('env-switcher');

        return $switcher instanceof EnvSwitcher && $switcher->environment() !== '' ? $switcher->environment() : wp_get_environment_type();
    }

    /**
     * The other environments this one can reach: [env => base URL]. Development (a local machine) only from itself –
     * a server can't reach it.
     *
     * @return array<string, string>
     */
    public static function targets(): array
    {
        $switcher = Plugin::instance()->module('env-switcher');
        $urls = $switcher instanceof EnvSwitcher ? $switcher->environments() : [];
        $current = self::current();

        unset($urls[$current]);

        if ($current !== 'development') {
            unset($urls['development']);
        }

        return $urls;
    }

    private static function signature(string $op, string $scope, int $time, string $payload): string
    {
        return hash_hmac('sha256', implode('|', [$op, $scope, $time, $payload]), self::key());
    }

    /** a call to another environment: op export (answers with its settings) or import (takes ours) */
    public static function call(string $env, string $op, string $scope, array $payload = []): array
    {
        $base = self::targets()[$env] ?? null;

        if ($base === null) {
            throw new \RuntimeException(__('Nieznane środowisko.', 'mk-core'));
        }

        if (self::key() === '') {
            throw new \RuntimeException(__('Brak CORE_SYNC_KEY w .env – ten sam klucz na każdym środowisku.', 'mk-core'));
        }

        // the same path as here (Bedrock: /wp/wp-admin/admin-ajax.php)
        $path = (string) wp_parse_url(admin_url('admin-ajax.php'), PHP_URL_PATH);
        $body = $payload === [] ? '' : (string) wp_json_encode($payload);
        $time = time();

        $response = wp_remote_post($base . $path, [
            'timeout' => 20,
            'body' => [
                'action' => 'mk_core_sync',
                'op' => $op,
                'scope' => $scope,
                't' => $time,
                'payload' => $body,
                'sig' => self::signature($op, $scope, $time, $body),
            ],
        ]);

        if (is_wp_error($response)) {
            throw new \RuntimeException($response->get_error_message());
        }

        $json = json_decode((string) wp_remote_retrieve_body($response), true);

        if (!is_array($json) || empty($json['success'])) {
            /* translators: 1: environment, 2: HTTP code */
            $fallback = sprintf(__('%1$s odpowiada kodem %2$d.', 'mk-core'), $env, (int) wp_remote_retrieve_response_code($response));

            throw new \RuntimeException(is_array($json) && isset($json['data']['message']) ? (string) $json['data']['message'] : $fallback);
        }

        return (array) ($json['data'] ?? []);
    }

    /** admin-ajax mk_core_sync – another environment asks; no cookies, only the signature counts */
    public static function serve(): void
    {
        $op = sanitize_key((string) ($_POST['op'] ?? ''));
        $scope = sanitize_key((string) ($_POST['scope'] ?? ''));
        $time = (int) ($_POST['t'] ?? 0);
        $payload = (string) wp_unslash($_POST['payload'] ?? '');
        $sig = (string) ($_POST['sig'] ?? '');

        if (self::key() === '' || abs(time() - $time) > self::WINDOW || !hash_equals(self::signature($op, $scope, $time, $payload), $sig)) {
            wp_send_json_error(['message' => __('Zły podpis – sprawdź CORE_SYNC_KEY i zegar serwerów.', 'mk-core')], 403);
        }

        // a signature works once – a caught request can't be sent again within its window
        $used = 'mk_core_sync_' . substr(hash('sha256', $sig), 0, 32);

        if (get_transient($used)) {
            wp_send_json_error(['message' => __('Ten podpis został już użyty.', 'mk-core')], 403);
        }

        set_transient($used, 1, self::WINDOW * 2);

        if (!self::valid($scope)) {
            wp_send_json_error(['message' => __('Nieznany zakres.', 'mk-core')], 400);
        }

        try {
            if ($op === 'export') {
                wp_send_json_success(self::export($scope));
            }

            if ($op === 'import') {
                wp_send_json_success(['imported' => self::import((array) json_decode($payload, true), $scope)]);
            }
        } catch (\RuntimeException $e) {
            wp_send_json_error(['message' => $e->getMessage()], 400);
        }

        wp_send_json_error(['message' => __('Nieznana operacja.', 'mk-core')], 400);
    }
}
