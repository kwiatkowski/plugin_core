<?php

namespace Core\Modules\Report;

use Core\Contracts\Module;
use Core\Modules\Settings\SettingsPage;
use Core\Modules\Users\UserActivity;
use Core\Plugin;
use WP_Error;

/**
 * Sends the projects list (wp-plugin-projects, POST /projects/v1/report) what this site is: whether its home page answers
 * without an error (homeCode – the list sets online / offline), PHP, WordPress, theme,
 * Bedrock, Wordfence, ACF, MI Modal, users (roles, online) and plugins (active, waiting for an update).
 * Daily through WP-Cron, a minute after updates, and whenever the system cron runs `wp projects-report`.
 * Forms' failures fixed: `wp projects-report --resolve-forms[=<ids>]` or POST /wp-json/projects-report/v1/forms/resolve.
 *
 * Configuration – constant or .env / environment:
 *   PROJECTS_REPORT_TOKEN  token of this site's project (the projects app → project → Raport)
 *   PROJECTS_REPORT_URL    optional: where to send it – a path (/wp-json/projects/v1/report, the default) on the list's
 *                          site (filter `core/report/base`, https://kwiatkowski.co), or a whole address
 * Inert until the token is set. Only production (WP_ENV, without it wp_get_environment_type()) reports.
 * A copy holding the list itself (kwiatkowski.local) runs `wp projects-report` as production would: production's report
 * and token (wp-cli alias @production) go into this site's list – no HTTP, nothing on production changes.
 *
 * Filters:
 *  - `core/report/enabled` (bool) – whether this site sends the report, default: production
 *  - `core/report/base` (string) – the list's site a path in PROJECTS_REPORT_URL goes to, default https://kwiatkowski.co
 */
final class SiteReport implements Module
{
    public const HOOK = 'core/report/send';

    /** the token the report went with – production's on a copy (fromProduction); the list skips it when fetching */
    private string $ownToken = '';

    /** the list's colours (vue-projects: --positive, --danger) – ✓ updated, ✗ not */
    private const POSITIVE = [122, 154, 58];
    private const DANGER = [194, 65, 45];

    public function id(): string
    {
        return 'report';
    }

    public function boot(): void
    {
        // the forms' sends counted for the report
        Forms::register();
        // the plugins' state at wordpress.org for Raport's tab – asked in the background
        PluginStates::register();
        add_action(self::HOOK, [$this, 'send']);
        add_action('init', [$this, 'schedule']);

        // something that changes the report – send it a minute later (once, however many changes come)
        foreach (['upgrader_process_complete', 'switch_theme', 'activated_plugin', 'deactivated_plugin', 'deleted_plugin', 'deleted_theme', '_core_updated_successfully'] as $hook) {
            add_action($hook, [$this, 'soon']);
        }

        add_action('rest_api_init', [$this, 'routes']);

        // Settings → _Core → Raport: „Wyślij teraz”
        add_action('wp_ajax_core_report_send', [$this, 'sendNow']);

        if (defined('WP_CLI') && WP_CLI) {
            \WP_CLI::add_command('projects-report', [$this, 'cli']);
        }
    }

    /** The list fetches the report itself: GET /wp-json/projects-report/v1/report with this site's token */
    public function routes(): void
    {
        register_rest_route('projects-report/v1', '/report', [
            'methods' => 'GET',
            'callback' => fn (): array => $this->report(false),
            'permission_callback' => [$this, 'authorized'],
        ]);

        // the forms' failures marked as fixed (Forms::resolve) – { form?: id | [ids], site?: home URL on a multisite }
        register_rest_route('projects-report/v1', '/forms/resolve', [
            'methods' => 'POST',
            'callback' => function (\WP_REST_Request $request): array|WP_Error {
                $form = $request->get_param('form');
                $site = $request->get_param('site');
                $resolved = Forms::resolve(
                    $form === null || $form === '' ? null : array_map('intval', (array) $form),
                    'manual',
                    is_string($site) && $site !== '' ? $site : null,
                );

                if ($resolved instanceof WP_Error) {
                    return $resolved;
                }

                $this->soon();

                return ['resolved' => $resolved, 'forms' => Forms::report()];
            },
            'permission_callback' => [$this, 'authorized'],
        ]);
    }

    /**
     * The request carries this site's token: X-Projects-Token, or Authorization: Bearer (some hosts strip Authorization,
     * and a site behind Basic Auth gets the login there)
     */
    public function authorized(\WP_REST_Request $request): bool
    {
        $bearer = preg_match('/^Bearer\s+(\S+)/i', (string) $request->get_header('authorization'), $match) ? $match[1] : '';
        $token = trim((string) ($request->get_header('x_projects_token') ?: $bearer));

        return $this->configured() && $token !== '' && hash_equals(self::config('PROJECTS_REPORT_TOKEN'), $token);
    }

    public static function config(string $name): string
    {
        if (defined($name)) {
            return (string) constant($name);
        }

        return (string) ($_ENV[$name] ?? $_SERVER[$name] ?? getenv($name) ?: '');
    }

    public function configured(): bool
    {
        return self::config('PROJECTS_REPORT_TOKEN') !== '';
    }

    /** Where the report goes: PROJECTS_REPORT_URL as a whole address, or a path (the default one) on the list's site. */
    public function url(): string
    {
        $url = self::config('PROJECTS_REPORT_URL') ?: '/wp-json/projects/v1/report';

        if (preg_match('#^https?://#i', $url)) {
            return $url;
        }

        return rtrim((string) apply_filters('core/report/base', 'https://kwiatkowski.co'), '/') . '/' . ltrim($url, '/');
    }

    /** Bedrock's WP_ENV first – older Bedrock configs don't set WP_ENVIRONMENT_TYPE, which then says "production" everywhere. */
    public function environment(): string
    {
        return defined('WP_ENV') ? (string) WP_ENV : wp_get_environment_type();
    }

    public function enabled(): bool
    {
        return $this->configured() && $this->production();
    }

    /** the environment that sends – production (filter core/report/enabled); elsewhere the module shows as off, locked */
    public function production(): bool
    {
        return (bool) apply_filters('core/report/enabled', $this->environment() === 'production');
    }

    public function schedule(): void
    {
        if (!$this->enabled()) {
            wp_clear_scheduled_hook(self::HOOK);

            return;
        }

        if (!wp_next_scheduled(self::HOOK)) {
            // a random hour, so the sites don't all knock at the same moment
            wp_schedule_event(time() + wp_rand(60, DAY_IN_SECONDS), 'daily', self::HOOK);
        }
    }

    public function soon(): void
    {
        if ($this->enabled() && !wp_next_scheduled(self::HOOK, ['soon'])) {
            wp_schedule_single_event(time() + MINUTE_IN_SECONDS, self::HOOK, ['soon']);
        }
    }

    /**
     * @return array<string, mixed>|WP_Error the list's answer: { project, list, reportedAt, previousReportAt, changes }
     */
    public function send(): array|WP_Error
    {
        if (!$this->configured()) {
            return new WP_Error('core_report_not_configured', 'Brak PROJECTS_REPORT_TOKEN.');
        }

        $token = self::config('PROJECTS_REPORT_TOKEN');
        $response = wp_remote_post($this->url(), [
            'timeout' => 15,
            'headers' => [
                'Content-Type' => 'application/json',
                // some hosts strip Authorization before PHP – the list reads X-Projects-Token then
                'Authorization' => 'Bearer ' . $token,
                'X-Projects-Token' => $token,
            ],
            'body' => wp_json_encode($this->report(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ]);

        if (is_wp_error($response)) {
            return $response;
        }

        $code = wp_remote_retrieve_response_code($response);
        $body = json_decode(wp_remote_retrieve_body($response), true);

        if ($code !== 200) {
            return new WP_Error('core_report_failed', sprintf('HTTP %d: %s', $code, $body['message'] ?? wp_remote_retrieve_response_message($response)));
        }

        update_option('core_report_sent', gmdate(DATE_ATOM), false);
        // a project suspended on the list – its site starts no Wordfence scans (WordfenceScan)
        update_option('core_project_suspended', !empty($body['suspended']), false);

        return is_array($body) ? $body : [];
    }

    /** Settings → _Core → Raport: the sending's state and the report – without asking the home page */
    public function renderTab(): void
    {
        $report = $this->report(false);
        $url = $this->url();
        $sent = (string) get_option('core_report_sent', '');
        $next = wp_next_scheduled(self::HOOK);
        $configured = $this->configured();
        $enabled = $this->enabled();
        $production = $this->production();

        include Plugin::instance()->path('views/report-tab.php');
    }

    /** „Wyślij teraz” – only where the site reports (production): elsewhere it would overwrite the project's data */
    public function sendNow(): void
    {
        if (!current_user_can(SettingsPage::capability()) || !check_ajax_referer('core_report', '_wpnonce', false)) {
            wp_send_json_error(['message' => __('Brak uprawnień.', 'core')], 403);
        }

        if (!$this->enabled()) {
            wp_send_json_error(['message' => __('Ta strona nie raportuje – tylko produkcja z PROJECTS_REPORT_TOKEN.', 'core')], 400);
        }

        $answer = $this->send();

        if (is_wp_error($answer)) {
            wp_send_json_error(['message' => $answer->get_error_message()], 502);
        }

        wp_send_json_success([
            'message' => __('Wysłano raport do listy projektów.', 'core'),
            /* translators: %s: date and time */
            'sent' => sprintf(__('%s (przed chwilą)', 'core'), wp_date('d.m.Y H:i')),
        ]);
    }

    /** @return array<string, mixed> */
    public function report(bool $checkHome = true): array
    {
        $theme = wp_get_theme();
        $plugins = $this->plugins();

        return [
            'home' => home_url('/'),
            // fetched by the list, which looks at the home page itself
            'homeCode' => $checkHome ? $this->homeCode() : null,
            'environment' => $this->environment(),
            // PHP as the site runs it – not from the command line (WP-CLI: its own version and limits); the list asks
            // over HTTP, so a report from the command line leaves the last values as they are
            ...(PHP_SAPI === 'cli' ? [] : [
                'php' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
                // the full version (the list tells an unpatched one) and the limits the site runs with
                'phpVersion' => PHP_VERSION,
                'phpSapi' => PHP_SAPI,
                'phpIni' => array_combine(
                    ['memory_limit', 'post_max_size', 'upload_max_filesize', 'max_execution_time', 'max_input_time'],
                    array_map(static fn (string $key): string => (string) ini_get($key), ['memory_limit', 'post_max_size', 'upload_max_filesize', 'max_execution_time', 'max_input_time']),
                ),
            ]),
            'engine' => 'wordpress',
            'version' => get_bloginfo('version'),
            'theme' => $theme->get('Name'),
            'repo' => $this->repo(),
            // what on the server isn't in the repository – the list's Security column
            'git' => $this->git(),
            // the forms: where they are, their setup, how they did over 30 days (Forms)
            'forms' => Forms::report(),
            'path' => $this->path(),
            'parentTheme' => $theme->parent() ? $theme->parent()->get('Name') : null,
            'themeDetails' => $this->themeDetails($theme),
            'bedrock' => class_exists(\Roots\WPConfig\Config::class),
            'security' => defined('WORDFENCE_VERSION'),
            'acf' => class_exists('ACF'),
            'miModal' => defined('MEDEN_MODAL_VERSION'),
            'multisite' => is_multisite(),
            'users' => $this->users(),
            'plugins' => $plugins,
            'pluginUpdates' => count(array_filter($plugins, static fn (array $plugin): bool => $plugin['update'] !== null)),
            // every installed theme – the list tells the unused ones and the ones waiting for an update
            'themes' => $this->themes(),
            'translationUpdates' => $this->translationUpdates(),
            'missingTranslations' => $this->missingTranslations(),
            'recaptcha' => $this->recaptcha(),
            // the hardening the list's "Security" column checks (as plugin_meden 1.25.0)
            'hardening' => $this->hardening(),
            'reporter' => '_Core ' . CORE_VERSION,
        ];
    }

    /**
     * The theme's version, author and author's address – and its parent's – for the list (its tooltip on the theme,
     * and a tick for the themes made in-house).
     *
     * @return array{version: string|null, author: string|null, authorUri: string|null, parentVersion: string|null, parentAuthor: string|null, parentAuthorUri: string|null}
     */
    private function themeDetails(\WP_Theme $theme): array
    {
        $parent = $theme->parent();
        $text = static fn (\WP_Theme|false $theme, string $header): ?string => $theme ? (trim(wp_strip_all_tags((string) $theme->get($header))) ?: null) : null;

        return [
            'version' => $text($theme, 'Version'),
            'author' => $text($theme, 'Author'),
            'authorUri' => $text($theme, 'AuthorURI'),
            'parentVersion' => $text($parent, 'Version'),
            'parentAuthor' => $text($parent, 'Author'),
            'parentAuthorUri' => $text($parent, 'AuthorURI'),
        ];
    }

    /**
     * The translations WordPress offers an update for ("Update translations" in the panel): core, plugins, themes –
     * from the update transients, as the panel shows them.
     *
     * @return array<int, array{type: string, slug: string, language: string}>
     */
    private function translationUpdates(): array
    {
        return array_map(
            static fn (object $pack): array => ['type' => (string) $pack->type, 'slug' => (string) $pack->slug, 'language' => (string) $pack->language],
            function_exists('wp_get_translation_updates') ? wp_get_translation_updates() : [],
        );
    }

    /**
     * What has no translation installed for the site's language: WordPress itself, the active plugins, the theme and its
     * parent – neither a language pack (wp-content/languages) nor one of their own (.mo / .l10n.php). An English site –
     * nothing to look for.
     *
     * @return array{locale: string, items: array<int, array{type: string, slug: string, name: string}>}
     */
    private function missingTranslations(): array
    {
        $locale = get_locale();

        if (str_starts_with($locale, 'en_')) {
            return ['locale' => $locale, 'items' => []];
        }

        $has = static function (array $dirs, array $names): bool {
            foreach ($dirs as $dir) {
                foreach ($names as $name) {
                    if (is_file("$dir/$name.mo") || is_file("$dir/$name.l10n.php")) {
                        return true;
                    }
                }
            }

            return false;
        };
        $items = [];

        if (!$has([WP_LANG_DIR], [$locale])) {
            $items[] = ['type' => 'core', 'slug' => 'default', 'name' => 'WordPress'];
        }

        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        foreach (get_plugins() as $file => $plugin) {
            if (!is_plugin_active($file)) {
                continue;
            }

            $slug = str_contains($file, '/') ? dirname($file) : basename($file, '.php');
            $domain = (string) ($plugin['TextDomain'] ?? '') ?: $slug;
            $dirs = [WP_LANG_DIR . '/plugins'];

            // its own translations – where it says (Domain Path), or the usual folders
            if (str_contains($file, '/')) {
                $own = WP_PLUGIN_DIR . '/' . $slug;
                array_push($dirs, $own . '/' . trim((string) ($plugin['DomainPath'] ?? ''), '/'), "$own/languages", "$own/lang", "$own/i18n/languages");
            }

            if (!$has($dirs, ["$domain-$locale", $locale])) {
                $items[] = ['type' => 'plugin', 'slug' => $slug, 'name' => (string) $plugin['Name']];
            }
        }

        foreach (array_filter([wp_get_theme(), wp_get_theme()->parent()]) as $theme) {
            $domain = (string) $theme->get('TextDomain') ?: $theme->get_stylesheet();
            $own = $theme->get_stylesheet_directory();
            $dirs = [WP_LANG_DIR . '/themes', $own . '/' . trim((string) $theme->get('DomainPath'), '/'), "$own/languages", "$own/lang"];

            if (!$has($dirs, ["$domain-$locale", $locale])) {
                $items[] = ['type' => 'theme', 'slug' => $theme->get_stylesheet(), 'name' => (string) $theme->get('Name')];
            }
        }

        return ['locale' => $locale, 'items' => $items];
    }

    /**
     * The login address the Login module really uses – saved in its panel (the old filter `core/login/slug` is only
     * the field's default); null while the module is off or has no address (wp-login.php).
     */
    private function loginSlug(): ?string
    {
        $login = Plugin::instance()->module('login');

        return $login instanceof \Core\Addons\Login\Login && $login->slug() !== '' ? $login->slug() : null;
    }

    /** the Login module's limit of attempts on (Limit prób) – false while the module or the limit is off */
    private function loginLimit(): bool
    {
        $login = Plugin::instance()->module('login');

        return $login instanceof \Core\Addons\Login\Login && $login->limit() !== null;
    }

    /**
     * What the list's "Security" column checks beyond the plugins: Wordfence's firewall (enabled / learning-mode /
     * disabled) and its last scan, whether Wordfence's 2FA is required of the administrators, whether the dashboard can
     * edit code (DISALLOW_FILE_EDIT / _MODS), a login called "admin" or "administrator", the login moved to its own
     * address by the Login module (saved in its panel, e.g. "panel").
     *
     * @return array{firewall: string|null, firewallLearningUntil: string|null, lastScan: string|null, scanOk: bool|null, twoFactorAdmins: bool|null, fileEdit: bool, adminUser: string|null, loginSlug: string|null, loginLimit: bool, activityLog: bool}
     */
    private function hardening(): array
    {
        $firewall = $lastScan = $scanOk = $twoFactor = $admin = null;

        if (class_exists(\wfFirewall::class)) {
            try {
                $firewall = (string) (new \wfFirewall())->firewallMode();
            } catch (\Throwable) {
                $firewall = null;
            }
        }

        // learning mode ends by itself – when (Wordfence's grace period), so the list can say so; null – no end set
        $learningUntil = null;

        if ($firewall === 'learning-mode' && class_exists(\wfWAF::class)) {
            try {
                $storage = \wfWAF::getInstance()->getStorageEngine();
                $until = (int) $storage->getConfig('learningModeGracePeriod');
                $learningUntil = $until > 0 && $storage->getConfig('learningModeGracePeriodEnabled') ? gmdate(DATE_ATOM, $until) : null;
            } catch (\Throwable) {
                $learningUntil = null;
            }
        }

        if (class_exists(\wfConfig::class)) {
            $time = (int) \wfConfig::get('scanTime', 0);
            $time = $time ?: (class_exists(\wfIssues::class) ? (int) \wfIssues::lastScanStatusUpdate() : 0);
            $lastScan = $time > 0 ? gmdate(DATE_ATOM, $time) : null;
            $completed = \wfConfig::get('lastScanCompleted', false);
            $scanOk = $completed === false || $completed === '' ? null : $completed === 'ok';
        }

        if (class_exists(\WordfenceLS\Controller_Settings::class)) {
            $settings = \WordfenceLS\Controller_Settings::shared();
            $since = $settings->get_required_2fa_role_activation_time(is_multisite() ? 'super-admin' : 'administrator');
            $twoFactor = $since !== false && (int) $since <= time() && (!method_exists($settings, 'is_2fa_enabled') || $settings->is_2fa_enabled());
        }

        foreach (['admin', 'administrator'] as $login) {
            if (username_exists($login)) {
                $admin = $login;
                break;
            }
        }

        $state = Hardening::state();
        // a Wordfence scan when the last one says little – none, old, or problems from before an update (WordfenceScan)
        WordfenceScan::maybe($state['scanIssues']);

        return [
            'firewall' => $firewall,
            'firewallLearningUntil' => $learningUntil,
            'lastScan' => $lastScan,
            'scanOk' => $scanOk,
            'twoFactorAdmins' => $twoFactor,
            'fileEdit' => !((defined('DISALLOW_FILE_EDIT') && DISALLOW_FILE_EDIT) || (defined('DISALLOW_FILE_MODS') && DISALLOW_FILE_MODS)),
            'adminUser' => $admin,
            // the lowest role for new accounts, no new administrators from the panel (Users\AccountGuard)
            ...\Core\Modules\Users\AccountGuard::state(),
            // the scan's findings, errors shown, PHP in uploads, the password file's place, pingbacks
            ...$state,
            'loginSlug' => $this->loginSlug(),
            // _Core's own in place of Limit Login Attempts Reloaded and Simple History – the list counts them as those plugins
            'loginLimit' => $this->loginLimit(),
            'activityLog' => Plugin::instance()->module('history') !== null,
            'configFiles' => $this->configFiles(),
        ];
    }

    /**
     * Permissions of the files with the database password and the keys (as plugin_meden 1.26.0) – Bedrock's .env and
     * web/wp-config.php; without Bedrock wp-config.php in WordPress's folder or one above it. On a shared server other
     * accounts must not read them.
     *
     * @return array<int, array{file: string, path: string, mode: string, worldReadable: bool, groupWritable: bool, worldWritable: bool}>
     */
    private function configFiles(): array
    {
        $root = $this->path();
        $candidates = class_exists(\Roots\WPConfig\Config::class)
            ? [$root . '/.env', dirname(untrailingslashit(ABSPATH)) . '/wp-config.php']
            : [untrailingslashit(ABSPATH) . '/wp-config.php', dirname(untrailingslashit(ABSPATH)) . '/wp-config.php'];
        $files = [];

        foreach (array_unique($candidates) as $file) {
            clearstatcache(true, $file);
            $perms = is_file($file) ? @fileperms($file) : false;

            if ($perms === false) {
                continue;
            }

            $real = realpath($file) ?: $file;
            $files[] = [
                'file' => basename($file),
                'path' => str_starts_with($real, $root . '/') ? substr($real, strlen($root) + 1) : $real,
                'mode' => sprintf('%04o', $perms & 0777),
                'worldReadable' => (bool) ($perms & 0004),
                'groupWritable' => (bool) ($perms & 0020),
                'worldWritable' => (bool) ($perms & 0002),
            ];
        }

        return $files;
    }

    /**
     * Where the site uses reCAPTCHA – Contact Form 7's integration, Wordfence's login – with which keys: the site key
     * itself (it is public anyway), the secret only as its SHA-256, so the list can tell whether it is the project's
     * without ever getting it. Only the plugins that are active.
     *
     * @return array<int, array{place: string, enabled: bool, siteKey: string|null, secretHash: string|null}>
     */
    private function recaptcha(): array
    {
        $places = [];
        $entry = static fn (string $place, bool $enabled, string $siteKey, string $secret): array => [
            'place' => $place,
            'enabled' => $enabled && $siteKey !== '',
            'siteKey' => $siteKey !== '' ? $siteKey : null,
            'secretHash' => $secret !== '' ? hash('sha256', $secret) : null,
        ];

        if (class_exists(\WPCF7_RECAPTCHA::class)) {
            // CF7's own service – its integration's keys, or the WPCF7_RECAPTCHA_* constants, through its filters
            $cf7 = \WPCF7_RECAPTCHA::get_instance();
            $siteKey = (string) $cf7->get_sitekey();
            $places[] = $entry('cf7', $cf7->is_active(), $siteKey, $siteKey !== '' ? (string) $cf7->get_secret($siteKey) : '');
        }

        if (class_exists(\WordfenceLS\Controller_Settings::class)) {
            $settings = \WordfenceLS\Controller_Settings::shared();
            $places[] = $entry(
                'wordfence',
                (bool) $settings->get_bool('enable-auth-captcha'),
                (string) $settings->get('recaptcha-site-key'),
                (string) $settings->get('recaptcha-secret'),
            );
        }

        return $places;
    }

    /**
     * The project's folder on the server – Bedrock's root (composer.json, over web/wp), else WordPress's own; the list
     * shows it in the project's "Serwer" tab.
     */
    private function path(): string
    {
        $root = class_exists(\Roots\WPConfig\Config::class) ? dirname(ABSPATH, 2) : ABSPATH;

        return untrailingslashit(realpath($root) ?: $root);
    }

    /**
     * The git working tree as the server has it – what isn't in the repository: files changed, added or removed and
     * not committed (`changes`, the first 20 as `git status --porcelain` lines in `files`) and commits not pushed
     * (`ahead`; null without an upstream branch). The same shape as plugin_meden's; null – no git, or PHP may not
     * start it (proc_open off).
     *
     * @return array{changes: int, files: string[], ahead: int|null, branch: string|null, checkedAt: string, source: string}|null
     */
    private function git(): ?array
    {
        $dir = null;

        foreach ([dirname(ABSPATH, 2), dirname(ABSPATH), ABSPATH] as $candidate) {
            if (is_dir(rtrim($candidate, '/') . '/.git')) {
                $dir = rtrim($candidate, '/');
                break;
            }
        }

        if ($dir === null) {
            $host = $this->hostGit();

            return $host ? array_diff_key($host, ['url' => true]) : null;
        }

        return self::gitStatus($dir);
    }

    /**
     * `git status` of a working tree – the shape of git() (a plugin with its own repository asks it too); null – no git
     * or PHP may not start it
     *
     * @return array{changes: int, files: string[], ahead: int|null, branch: string|null, checkedAt: string, source: string}|null
     */
    public static function gitStatus(string $dir): ?array
    {
        if (!function_exists('proc_open') || !function_exists('proc_close')) {
            return null;
        }

        $home = function_exists('posix_getpwuid') && function_exists('posix_geteuid') ? (string) (posix_getpwuid(posix_geteuid())['dir'] ?? '') : '';
        $process = @proc_open(
            ['git', '--no-optional-locks', '-c', 'core.fileMode=false', '-c', 'safe.directory=*', '-C', $dir, 'status', '--porcelain=v1', '-b', '--untracked-files=normal'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            ['HOME' => $home ?: (getenv('HOME') ?: '/tmp'), 'PATH' => '/usr/local/bin:/usr/bin:/bin', 'LANG' => 'C.UTF-8'],
        );

        if (!is_resource($process)) {
            return null;
        }

        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        if (proc_close($process) !== 0) {
            return null;
        }

        $lines = array_values(array_filter(explode("\n", str_replace("\r", '', $output)), static fn (string $line): bool => $line !== ''));
        $head = isset($lines[0]) && str_starts_with($lines[0], '## ') ? (string) array_shift($lines) : '';

        return [
            'changes' => count($lines),
            'files' => array_slice($lines, 0, 20),
            'ahead' => str_contains($head, '...') ? (preg_match('/\bahead (\d+)/', $head, $match) ? (int) $match[1] : 0) : null,
            'branch' => preg_match('/^## (?:No commits yet on )?([^.\s]+)/', $head, $match) ? $match[1] : null,
            'checkedAt' => gmdate(DATE_ATOM),
            'source' => 'php',
        ];
    }

    /**
     * The site's git repository (origin in .git/config of the project – Bedrock's root, or WordPress's) as a web
     * address: git@github.com:owner/name.git → https://github.com/owner/name; null without git
     */
    private function repo(): ?string
    {
        foreach ([dirname(ABSPATH, 2), dirname(ABSPATH), ABSPATH] as $dir) {
            $config = rtrim($dir, '/') . '/.git/config';

            if (is_readable($config) && preg_match('/\[remote "origin"\][^\[]*?url\s*=\s*(\S+)/', (string) file_get_contents($config), $match)) {
                return self::webUrl($match[1]);
            }
        }

        $host = $this->hostGit();

        return !empty($host['url']) ? self::webUrl((string) $host['url']) : null;
    }

    /** git@github.com:owner/name.git (ssh://…, https://user@…) → https://github.com/owner/name; null – not a web address */
    private static function webUrl(string $remote): ?string
    {
        $url = preg_replace(['#^git@([^:]+):#', '#^ssh://git@([^/:]+)(:\d+)?/#', '#//[^/@]+@#', '#\.git$#', '#//ssh\.bitbucket\.org/#'], ['https://$1/', 'https://$1/', '//', '', '//bitbucket.org/'], $remote);

        return str_starts_with((string) $url, 'https://') ? (string) $url : null;
    }

    /**
     * The project's git as the host sees it – the local copy, where the project is a submodule and its git lies outside
     * the container: the host's www-panel-sync writes it every minute (scripts/panel-sync.sh → .sync/git.json); older
     * than 10 minutes (the service stopped) – not trusted.
     *
     * @return array<string, mixed>|null
     */
    private function hostGit(): ?array
    {
        $file = $this->path() . '/.sync/git.json';
        $data = is_readable($file) ? json_decode((string) file_get_contents($file), true) : null;

        if (!is_array($data) || strtotime((string) ($data['checkedAt'] ?? '')) < time() - 10 * MINUTE_IN_SECONDS) {
            return null;
        }

        return $data;
    }

    /** HTTP code of the home page as a visitor gets it (redirects followed), 0 when it doesn't answer – the list sets online / offline */
    private function homeCode(): int
    {
        $response = wp_remote_get(home_url('/'), ['timeout' => 15, 'redirection' => 5]);

        return is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);
    }

    /**
     * How many users, by role, and how many are online (the `users` module; null when it is switched off).
     *
     * @return array{total: int, online: int|null, roles: array<int, array{role: string, name: string, count: int}>}
     */
    private function users(): array
    {
        $counts = count_users();
        $names = wp_roles()->get_names();
        $roles = [];

        foreach ((array) ($counts['avail_roles'] ?? []) as $role => $count) {
            if ($role !== 'none' && $count > 0) {
                $roles[] = ['role' => (string) $role, 'name' => translate_user_role($names[$role] ?? (string) $role), 'count' => (int) $count];
            }
        }

        usort($roles, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);

        $activity = Plugin::instance()->module('users');

        return [
            'total' => (int) ($counts['total_users'] ?? 0),
            'online' => $activity instanceof UserActivity ? $activity->online() : null,
            'roles' => $roles,
        ];
    }

    /**
     * Every installed theme – its version, whether a site uses it (active) or a used theme builds on it (parent), and the
     * version waiting for it (WordPress's own update check, the `update_themes` transient), null when it is up to date.
     * On a multisite every site of the network counts – a theme one of them uses isn't unused.
     *
     * @return array<int, array{name: string, slug: string, version: string, active: bool, parent: bool, update: string|null}>
     */
    private function themes(): array
    {
        $updates = get_site_transient('update_themes');
        $pending = is_object($updates) && !empty($updates->response) ? (array) $updates->response : [];
        $used = [get_stylesheet()];
        $parents = [get_template()];

        foreach (is_multisite() ? get_sites(['number' => 100, 'archived' => 0, 'spam' => 0, 'deleted' => 0]) : [] as $site) {
            $used[] = (string) get_blog_option((int) $site->blog_id, 'stylesheet');
            $parents[] = (string) get_blog_option((int) $site->blog_id, 'template');
        }

        $themes = [];

        foreach (wp_get_themes() as $slug => $theme) {
            $active = in_array((string) $slug, $used, true);
            $themes[] = [
                'name' => (string) $theme->get('Name'),
                'slug' => (string) $slug,
                'version' => (string) $theme->get('Version'),
                'active' => $active,
                'parent' => !$active && in_array((string) $slug, $parents, true),
                'update' => isset($pending[$slug]['new_version']) ? (string) $pending[$slug]['new_version'] : null,
            ];
        }

        return $themes;
    }

    /**
     * Every installed plugin – active or not, must-use – and the version waiting for it (WordPress's own update check,
     * the `update_plugins` transient), null when it is up to date.
     *
     * @return array<int, array{name: string, version: string, file: string, active: bool, update: string|null, mu?: bool}>
     */
    private function plugins(): array
    {
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        $updates = get_site_transient('update_plugins');
        $pending = is_object($updates) && !empty($updates->response) ? (array) $updates->response : [];
        $plugins = [];

        foreach (get_plugins() as $file => $plugin) {
            $plugins[] = [
                'name' => $plugin['Name'],
                'version' => $plugin['Version'],
                'file' => $file,
                'active' => is_plugin_active($file),
                'update' => isset($pending[$file]->new_version) ? (string) $pending[$file]->new_version : null,
            ];
        }

        foreach (get_mu_plugins() as $file => $plugin) {
            $plugins[] = ['name' => $plugin['Name'], 'version' => $plugin['Version'], 'file' => $file, 'active' => true, 'update' => null, 'mu' => true];
        }

        // Bedrock loads the plugins in mu-plugin directories through its autoloader – get_mu_plugins() doesn't see them
        $autoloader = get_site_option('bedrock_autoloader');

        foreach (is_array($autoloader) ? (array) ($autoloader['plugins'] ?? []) : [] as $file => $plugin) {
            // the autoloader keeps the headers from when it first saw the plugin – a Composer update doesn't refresh
            // them; the version (and the name) from the file itself
            $path = WPMU_PLUGIN_DIR . '/' . $file;
            $header = is_readable($path) ? get_file_data($path, ['Name' => 'Plugin Name', 'Version' => 'Version']) : [];
            $plugins[] = [
                'name' => ($header['Name'] ?? '') ?: ($plugin['Name'] ?? $file),
                'version' => ($header['Version'] ?? '') ?: ($plugin['Version'] ?? ''),
                'file' => $file,
                'active' => true,
                'update' => null,
                'mu' => true,
            ];
        }

        return $plugins;
    }

    /**
     * Sends the report now and prints the list of projects as a table – ✓ the one updated, ✗ the others – the system
     * cron runs this every few minutes (with --quiet). On the list's site it then fetches every other site's report
     * (wp-plugin-projects, filter `core/report/pull`): ✓ the sites whose report came, ✗ with why not.
     * There the cron does it every 15 minutes (filter `core/report/full_due`); the runs in between only check whether
     * the sites answer (filter `core/report/check`) – nothing sent, no report asked for.
     *
     * [--dry-run]
     * : Only print the report (JSON).
     *
     * [--full]
     * : On the list's site: send and fetch every report now, whenever the last time was.
     *
     * [--status]
     * : On the list's site: only check whether the sites answer (their home pages, the stagings).
     *
     * [--force]
     * : Send this site's own report also outside production.
     *
     * [--resolve-forms[=<ids>]]
     * : First mark the forms' failures as fixed – all forms, or the given ids (comma separated).
     *
     * @param string[] $args
     * @param array<string, bool> $assoc
     */
    public function cli(array $args, array $assoc): void
    {
        if (isset($assoc['resolve-forms'])) {
            $value = $assoc['resolve-forms'];
            $ids = $value === true || $value === '' ? null : array_map('intval', array_filter(array_map('trim', explode(',', (string) $value))));
            $resolved = Forms::resolve($ids);

            if (is_wp_error($resolved)) {
                \WP_CLI::error($resolved->get_error_message());
            }

            \WP_CLI::line($resolved
                ? 'Naprawione: ' . implode(', ', array_map(static fn (array $form): string => ($form['site'] ? $form['site'] . ' ' : '') . '#' . $form['id'], $resolved))
                : 'Żaden formularz nie miał błędów do oznaczenia.');

            if (!$this->enabled() && empty($assoc['force'])) {
                return;
            }
        }

        if (!empty($assoc['dry-run'])) {
            \WP_CLI::line((string) wp_json_encode($this->report(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return;
        }

        // the list's site between the hourly full runs: whether the sites answer, nothing more
        if ($this->listHere() && empty($assoc['full']) && (!empty($assoc['status']) || !apply_filters('core/report/full_due', true))) {
            $this->cliStatus();

            return;
        }

        if (!$this->enabled() && empty($assoc['force'])) {
            if (!$this->listHere()) {
                \WP_CLI::error($this->configured() ? 'Raport wysyła tylko produkcja – dodaj --force.' : 'Brak PROJECTS_REPORT_TOKEN.');
            }

            \WP_CLI::log('Raport produkcji (@production) → lista na tej stronie');
            $result = $this->fromProduction();
        } else {
            $result = $this->send();
        }

        if (is_wp_error($result)) {
            \WP_CLI::error($result->get_error_message());
        }

        $pulled = $this->listHere() ? apply_filters('core/report/pull', null, $this->ownToken ?: self::config('PROJECTS_REPORT_TOKEN')) : null;
        $rows = $this->rows($result, is_array($pulled) ? $pulled : null);

        if ($rows) {
            \WP_CLI::line('Lista projektów' . (!empty($result['list']) ? ' – ' . $result['list'] : ''));

            foreach ($this->table($rows) as $line) {
                \WP_CLI::line($line);
            }
        }

        \WP_CLI::success('Raport wysłany.');
    }

    /** wp-plugin-projects runs on this site – the list's copy (kwiatkowski.local) */
    /** The status check on the list's site: each site answers or not, what that changed (online / offline). */
    private function cliStatus(): void
    {
        $checked = apply_filters('core/report/check', null);

        if (!is_array($checked)) {
            \WP_CLI::error('Lista nie sprawdza stron (wp-plugin-projects).');
        }

        $rows = array_map(fn (array $project): array => [
            'ok' => ($project['error'] ?? null) === null,
            'Projekt' => (string) $project['name'],
            'Stan' => ($project['error'] ?? null) === null ? '✓ odpowiada' : '✗ ' . $project['error'],
            'Zmiany' => empty($project['changes']) ? 'bez zmian' : implode(', ', array_map(fn (mixed $change): string => $this->describe((array) $change), (array) $project['changes'])),
        ], $checked);

        if ($rows) {
            foreach ($this->table($rows) as $line) {
                \WP_CLI::line($line);
            }
        }

        \WP_CLI::success('Sprawdzono, czy strony odpowiadają – pełne raporty co 15 minut (teraz: --full).');
    }

    private function listHere(): bool
    {
        return isset(rest_get_server()->get_routes()['/projects/v1/report']);
    }

    /**
     * What production's cron does, on a copy: production's report and token (over the wp-cli alias @production) handed
     * to this site's list through an internal REST request.
     *
     * @return array<string, mixed>|WP_Error
     */
    private function fromProduction(): array|WP_Error
    {
        $marker = 'CORE_REPORT:';
        $code = sprintf(
            'echo %s . wp_json_encode(["token" => \\Core\\Modules\\Report\\SiteReport::config("PROJECTS_REPORT_TOKEN"), "report" => \\Core\\Plugin::instance()->module("report")->report()]);',
            var_export($marker, true)
        );
        $run = \WP_CLI::runcommand('@production eval ' . escapeshellarg($code), ['return' => 'all', 'launch' => true, 'exit_error' => false]);
        $at = strrpos((string) $run->stdout, $marker);
        $data = $at === false ? null : json_decode(substr((string) $run->stdout, $at + strlen($marker)), true);

        if (!is_array($data) || empty($data['token']) || !is_array($data['report'] ?? null)) {
            $why = trim((string) $run->stderr) ?: 'brak PROJECTS_REPORT_TOKEN w .env produkcji albo _Core bez modułu report';

            return new WP_Error('core_report_production', 'Nie udało się pobrać raportu z @production: ' . $why);
        }

        $this->ownToken = (string) $data['token'];
        $request = new \WP_REST_Request('POST', '/projects/v1/report');
        $request->set_header('Content-Type', 'application/json');
        $request->set_header('X-Projects-Token', (string) $data['token']);
        $request->set_body((string) wp_json_encode($data['report'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $response = rest_do_request($request);

        if ($response->is_error()) {
            return $response->as_error();
        }

        return (array) $response->get_data();
    }

    /**
     * Rows for the terminal's table: every project in the list's order – ✓ for the one this report updated and, on the
     * list's site, the ones whose report was fetched (with what it changed), ✗ for the others, with how long ago they
     * last reported and why the report didn't come. `ok` says which colour the state gets.
     *
     * @param array<string, mixed> $answer
     * @param array<int, array<string, mixed>>|null $pulled the list's fetch: name, reportedAt, ok, error, changes
     * @return array<int, array{ok: bool, Projekt: string, Stan: string, 'Ostatni raport': string, Zmiany: string}>
     */
    private function rows(array $answer, ?array $pulled = null): array
    {
        $describe = fn (array $changes): string => $changes ? implode(', ', array_map(fn (mixed $change): string => $this->describe((array) $change), $changes)) : 'bez zmian';
        $own = array_column(array_filter((array) ($answer['projects'] ?? []), static fn (array $project): bool => !empty($project['current'])), 'name');
        $rows = [];

        foreach ($pulled ?? (array) ($answer['projects'] ?? []) as $project) {
            $name = (string) $project['name'];
            $current = in_array($name, $own, true) || ($project['ok'] ?? null) === true;
            $time = !empty($project['reportedAt']) ? strtotime((string) $project['reportedAt']) : false;
            $note = trim(($project['error'] ?? '') . (empty($project['changes']) ? '' : ' · ' . $describe((array) $project['changes'])), ' ·');

            $rows[] = [
                'ok' => $current,
                'Projekt' => $name,
                'Stan' => $current ? '✓ zaktualizowany' : '✗ nie zaktualizowany',
                'Ostatni raport' => $current ? 'teraz' : ($time ? human_time_diff($time) . ' temu' : 'nigdy'),
                'Zmiany' => match (true) {
                    in_array($name, $own, true) => $describe((array) ($answer['changes'] ?? [])),
                    $current => $describe((array) ($project['changes'] ?? [])),
                    default => $note,
                },
            ];
        }

        return $rows;
    }

    /**
     * The rows as a box table. Drawn here, not with WP-CLI's table: that one counts the RGB colour codes as characters
     * and its columns drift – widths are measured on the plain text, the colour goes on after the padding.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return string[]
     */
    private function table(array $rows): array
    {
        $columns = array_values(array_diff(array_keys($rows[0]), ['ok']));
        $widths = [];

        foreach ($columns as $column) {
            $widths[$column] = max(mb_strwidth($column), ...array_map(static fn (array $row): int => mb_strwidth((string) $row[$column]), $rows));
        }

        $pad = static fn (string $text, string $column): string => $text . str_repeat(' ', $widths[$column] - mb_strwidth($text));
        $rule = '+' . implode('+', array_map(static fn (int $width): string => str_repeat('-', $width + 2), $widths)) . '+';
        $line = static fn (array $cells): string => '| ' . implode(' | ', $cells) . ' |';

        $lines = [$rule, $line(array_map(static fn (string $column): string => $pad($column, $column), $columns)), $rule];

        foreach ($rows as $row) {
            $lines[] = $line(array_map(fn (string $column): string => $column === 'Stan'
                ? $this->paint($pad($row[$column], $column), $row['ok'] ? self::POSITIVE : self::DANGER)
                : $pad((string) $row[$column], $column), $columns));
        }

        $lines[] = $rule;

        return $lines;
    }

    /** `text` in an RGB colour (24-bit escape) – plain when the output isn't coloured (pipe, --no-color, --quiet …). */
    private function paint(string $text, array $rgb): string
    {
        return \cli\Colors::shouldColorize() ? sprintf("\033[38;2;%d;%d;%dm%s\033[0m", ...[...$rgb, $text]) : $text;
    }

    /** "PHP: 8.2 → 8.3", "Contact Form 7: 6.2.3 → 6.2.4", "Pastacode: nowa (3.0.1)" … */
    private function describe(array $change): string
    {
        $labels = [
            'php' => 'PHP', 'engine' => 'Silnik', 'version' => 'WordPress', 'theme' => 'Motyw', 'bedrock' => 'Bedrock',
            'security' => 'Wordfence', 'acf' => 'ACF', 'miModal' => 'MI Modal', 'users' => 'Użytkownicy', 'online' => 'Online',
            'status' => 'Status', 'repo' => 'Repozytorium', 'deploy' => 'Deploy (git na produkcji)',
        ];
        $value = static fn (mixed $value): string => match (true) {
            $value === null => '–',
            is_bool($value) => $value ? 'tak' : 'nie',
            default => (string) $value,
        };
        $what = (string) ($change['what'] ?? '');

        if ($what === 'plugin') {
            $name = (string) ($change['name'] ?? '');

            return match (true) {
                $change['from'] === null => sprintf('%s: nowa (%s)', $name, $change['to']),
                $change['to'] === null => sprintf('%s: usunięta', $name),
                default => sprintf('%s: %s → %s', $name, $change['from'], $change['to']),
            };
        }

        return sprintf('%s: %s → %s', $labels[$what] ?? $what, $value($change['from'] ?? null), $value($change['to'] ?? null));
    }
}
