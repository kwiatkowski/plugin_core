<?php

namespace Core\Modules\Report;

/**
 * The plugins' state for Raport's tab – as the projects list tells it: current (green), a newer version (orange), and
 * red when it can't go on: closed on wordpress.org, paused after a fatal error (WordPress' recovery mode), or an update
 * WordPress can't install (no package – a licence missing).
 *
 * What wordpress.org says (the newest version, closed) is asked in the background – WP-Cron, `core/report/plugin_states`
 * – and kept for 12 hours; the tab only reads it (the first time, before the answer: no colour where it's needed).
 * The forced plugins (mu, Bedrock's autoloader) aren't in WordPress' own update check – for them only wordpress.org.
 * Not on wordpress.org: ACF PRO – its own public API; a Composer package from Packagist (roots/bedrock-*) – the newest
 * stable on Packagist against the version in composer.lock (their headers lag behind: Disallow Indexing says 2.0.1, is 2.1.0).
 */
final class PluginStates
{
    public const HOOK = 'core/report/plugin_states';

    private const OPTION = 'core_plugin_states';

    private const FRESH = 12 * HOUR_IN_SECONDS;

    public static function register(): void
    {
        add_action(self::HOOK, [self::class, 'warm']);
    }

    /** a plugin's directory name on wordpress.org: its folder, or a single file's name */
    public static function slug(string $file): string
    {
        return str_contains($file, '/') ? dirname($file) : basename($file, '.php');
    }

    /**
     * Each plugin of the report (SiteReport::plugins) – its state: current, outdated, closed, paused, blocked or ''
     * (nobody knows – not on wordpress.org), with the newer version and a word for the tooltip.
     *
     * @param list<array<string, mixed>> $plugins
     * @return array<string, array{installed: string, state: string, latest: ?string, note: string}> by the plugin's file
     */
    public static function of(array $plugins): array
    {
        $saved = get_option(self::OPTION, []);
        $known = is_array($saved['slugs'] ?? null) ? $saved['slugs'] : [];

        // old or never asked – asked again in the background
        if ((int) ($saved['time'] ?? 0) < time() - self::FRESH && !wp_next_scheduled(self::HOOK)) {
            wp_schedule_single_event(time(), self::HOOK);
        }

        $updates = get_site_transient('update_plugins');
        $pending = is_object($updates) && !empty($updates->response) ? (array) $updates->response : [];
        $checked = is_object($updates) && !empty($updates->no_update) ? (array) $updates->no_update : [];
        $paused = function_exists('wp_paused_plugins') ? (array) wp_paused_plugins()->get_all() : [];
        $states = [];

        foreach ($plugins as $plugin) {
            $file = (string) $plugin['file'];
            $slug = self::slug($file);
            $wporg = $known[$slug] ?? null;
            $mu = !empty($plugin['mu']);
            $offer = !$mu ? ($pending[$file] ?? null) : null;
            // the version installed: composer.lock's where Packagist was asked (the header may lag behind)
            $installed = is_array($wporg) && !empty($wporg['installed']) ? (string) $wporg['installed'] : (string) $plugin['version'];
            $newer = is_array($wporg) && !empty($wporg['version']) && version_compare((string) $wporg['version'], $installed, '>') ? (string) $wporg['version'] : null;

            $states[$file] = ['installed' => $installed] + match (true) {
                !$mu && isset($paused[$slug]) => ['state' => 'paused', 'latest' => null, 'note' => __('wstrzymana po błędzie krytycznym', 'core')],
                is_array($wporg) && !empty($wporg['closed']) => ['state' => 'closed', 'latest' => null, 'note' => __('wycofana z wordpress.org', 'core')],
                $offer !== null && empty($offer->package) => ['state' => 'blocked', 'latest' => (string) ($offer->new_version ?? ''), 'note' => __('nowa wersja, ale WordPress jej nie zainstaluje (brak licencji?)', 'core')],
                $offer !== null => ['state' => 'outdated', 'latest' => (string) ($offer->new_version ?? ''), 'note' => __('dostępna nowa wersja', 'core')],
                $newer !== null => ['state' => 'outdated', 'latest' => $newer, 'note' => __('dostępna nowa wersja', 'core')],
                isset($checked[$file]) || is_array($wporg) && !empty($wporg['version']) => ['state' => 'current', 'latest' => null, 'note' => __('aktualna', 'core')],
                default => ['state' => '', 'latest' => null, 'note' => __('spoza wordpress.org – bez sprawdzania wersji', 'core')],
            };
        }

        return $states;
    }

    /** WP-Cron: every plugin (the regular, the mu, Bedrock's autoloaded) asked at wordpress.org – the newest version, closed */
    public static function warm(): void
    {
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        $files = array_merge(array_keys(get_plugins()), array_keys(get_mu_plugins()));
        $autoloader = get_site_option('bedrock_autoloader');
        $files = array_merge($files, array_keys(is_array($autoloader) ? (array) ($autoloader['plugins'] ?? []) : []));
        $slugs = [];

        foreach (array_unique(array_map([self::class, 'slug'], $files)) as $slug) {
            $answer = wp_remote_get(add_query_arg([
                'action' => 'plugin_information',
                'request[slug]' => $slug,
                'request[fields][sections]' => 0,
                'request[fields][description]' => 0,
            ], 'https://api.wordpress.org/plugins/info/1.2/'), ['timeout' => 5]);

            if (is_wp_error($answer)) {
                continue;
            }

            $body = json_decode((string) wp_remote_retrieve_body($answer), true);

            if (!is_array($body)) {
                continue;
            }

            // closed – {"error":"closed", …}; not in the directory – {"error":"Plugin not found."}: left out (no colour)
            if (($body['error'] ?? null) === 'closed' || !empty($body['closed'])) {
                $slugs[$slug] = ['closed' => true, 'version' => null];
            } elseif (!isset($body['error']) && !empty($body['version'])) {
                $slugs[$slug] = ['closed' => false, 'version' => (string) $body['version']];
            }
        }

        // ACF PRO – its own API, no licence needed for the version
        if (in_array('advanced-custom-fields-pro', array_map([self::class, 'slug'], $files), true)) {
            $acf = self::json('https://connect.advancedcustomfields.com/v2/plugins/get-info?p=pro');

            if (!empty($acf['version'])) {
                $slugs['advanced-custom-fields-pro'] = ['closed' => false, 'version' => (string) $acf['version']];
            }
        }

        // the project's Composer packages that are plugins but not from wordpress.org: Packagist's newest stable
        foreach (self::locked() as $slug => $package) {
            if (isset($slugs[$slug]) || str_starts_with($package['name'], 'wpackagist-') || !in_array($slug, array_map([self::class, 'slug'], $files), true)) {
                continue;
            }

            $data = self::json('https://repo.packagist.org/p2/' . $package['name'] . '.json');
            $stable = array_values(array_filter(array_map(static fn (array $release): string => ltrim((string) ($release['version'] ?? ''), 'v'), (array) ($data['packages'][$package['name']] ?? [])), static fn (string $version): bool => (bool) preg_match('/^\d+(\.\d+)*$/', $version)));

            if ($stable) {
                usort($stable, static fn (string $a, string $b): int => version_compare($b, $a));
                $slugs[$slug] = ['closed' => false, 'version' => $stable[0], 'installed' => $package['version']];
            }
        }

        update_option(self::OPTION, ['time' => time(), 'slugs' => $slugs], false);
    }

    /** @return array<string, mixed>|null a JSON answer, null – none */
    private static function json(string $url): ?array
    {
        $answer = wp_remote_get($url, ['timeout' => 5]);
        $data = is_wp_error($answer) || wp_remote_retrieve_response_code($answer) !== 200 ? null : json_decode((string) wp_remote_retrieve_body($answer), true);

        return is_array($data) ? $data : null;
    }

    /**
     * The project's composer.lock: each package by its short name (roots/bedrock-autoloader → bedrock-autoloader) – the
     * plugin's folder or file has that name
     *
     * @return array<string, array{name: string, version: string}>
     */
    private static function locked(): array
    {
        $lock = dirname(ABSPATH, 2) . '/composer.lock';
        $data = is_readable($lock) ? json_decode((string) file_get_contents($lock), true) : null;
        $packages = [];

        foreach (is_array($data) ? (array) ($data['packages'] ?? []) : [] as $package) {
            $name = (string) ($package['name'] ?? '');

            if ($name !== '' && str_contains($name, '/')) {
                $packages[substr($name, strpos($name, '/') + 1)] = ['name' => $name, 'version' => ltrim((string) ($package['version'] ?? ''), 'v')];
            }
        }

        return $packages;
    }
}
