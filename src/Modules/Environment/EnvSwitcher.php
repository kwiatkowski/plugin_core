<?php

namespace Core\Modules\Environment;

use Core\Contracts\Module;

/**
 * Environment switcher in the admin bar: a coloured badge (PRODUCTION red, STAGING orange, DEVELOPMENT green – the same
 * colours in the dashboard widget) – the
 * names of WP_ENV, the same as everywhere else in the panel – with a menu that opens
 * the same address on the other environments – the same page on the front, the same screen in the panel – plus a jump
 * between the page and its editor. The tab title gets [STAGING] / [DEVELOPMENT] and the favicon a dot in the colour, so tabs
 * of different environments can't be mixed up. Each environment's address has a copy button next to it.
 *
 * Shortcuts (not while typing): Alt+1 production, Alt+2 staging, Alt+3 development, Alt+0 page ↔ panel; with Shift
 * (Alt+Shift+1 …) the same in a new tab.
 *
 * On the local copy, when the host's service is there (EnvSync): „↓ importuj” at production and stage, „↑ eksportuj” at stage;
 * on stage, when production is on the same server: „↓ importuj” at production – the database and the uploads, asked in
 * the plugin's dialog, the progress in it. Never to production.
 *
 * Off until the environments are listed – constant or environment variable (in Bedrock .env), any order:
 *
 *     ENV_URLS='production=https://example.com,staging=https://stage.example.com,development=https://example.local'
 *
 * The older short names (prod, stage, local) are still accepted. The menu is always in the order production, staging,
 * development.
 *
 * Who sees it (the badge, the menu, [STAGING]/[DEVELOPMENT] in the tab title): only administrators whose login is listed –
 * constant or environment variable, comma separated; nobody when it's empty:
 *
 *     ENV_SWITCHER_USERS='login1,login2'
 *
 * Filters:
 *  - `core/env/urls` (array env => base URL) – change the list
 *  - `core/env/current` (string) – the environment of this site (found from the address, else from WP_ENV)
 *  - `core/env/users` (string[] logins) – change who sees the switcher
 */
final class EnvSwitcher implements Module
{
    /** fixed order of the menu – and of the Alt+1/2/3 shortcuts */
    public const ENVIRONMENTS = [
        'production'  => ['label' => 'PRODUCTION', 'color' => '#d63638', 'key' => '1'],
        'staging'     => ['label' => 'STAGING', 'color' => '#e08a1e', 'key' => '2'],
        'development' => ['label' => 'DEVELOPMENT', 'color' => '#3c8b3c', 'key' => '3'],
    ];

    /** the older short names in ENV_URLS */
    private const ALIASES = ['prod' => 'production', 'stage' => 'staging', 'local' => 'development'];

    /** @var array<string, string> env => base URL (no trailing slash), in the fixed order */
    private array $urls = [];

    private string $current = '';

    /** @var array<int, bool> user ID => may see the switcher */
    private array $allowed = [];

    public function id(): string
    {
        return 'env-switcher';
    }

    public function boot(): void
    {
        $this->urls = $this->urls();

        if (count($this->urls) < 2) {
            return;
        }

        $this->current = $this->current();

        // „↓ importuj” / „↑ eksportuj” – on the local copy and on stage (EnvSync); the progress also logged out (after a sync here)
        if (EnvSync::here() !== '') {
            add_action('wp_ajax_core_env_sync', [$this, 'ajaxSync']);
            add_action('wp_ajax_core_env_sync_status', [self::class, 'ajaxSyncStatus']);
            add_action('wp_ajax_nopriv_core_env_sync_status', [self::class, 'ajaxSyncStatus']);
            add_action('wp_enqueue_scripts', [$this, 'syncAssets']);
            add_action('admin_enqueue_scripts', [$this, 'syncAssets']);
        }

        // the right part of the bar, just left of „Witaj, …” (added at 0 – the right part fills from the right)
        add_action('admin_bar_menu', [$this, 'menu'], 5);
        add_action('wp_head', [$this, 'assets'], 99);
        add_action('admin_head', [$this, 'assets'], 99);

        add_filter('document_title_parts', [$this, 'frontTitle'], 99);
        add_filter('admin_title', [$this, 'adminTitle'], 99);

        // Bedrock's „Search engine indexing has been discouraged…” – whoever sees the badge knows the environment
        add_filter('roots/bedrock/disallow_indexing_admin_notice', fn (bool $show): bool => $show && !$this->visible());

        // the jump from the panel opens the other environment's login with redirect_to – logged in there: straight on
        add_action('login_init', [self::class, 'alreadyIn'], 1);

        // … and lands on a plugin's page this environment hasn't got (Wordfence only on production): the dashboard
        add_action('admin_page_access_denied', [self::class, 'missingPage']);
    }

    /**
     * admin.php?page=… of a plugin that isn't loaded here – WordPress says „Sorry, you are not allowed…”; when no such
     * page is registered at all (not: a page this account may not open), the dashboard instead.
     */
    public static function missingPage(): void
    {
        global $_registered_pages;

        $page = isset($_GET['page']) ? plugin_basename(wp_unslash((string) $_GET['page'])) : '';

        if ($page === '' || !is_user_logged_in()) {
            return;
        }

        foreach (array_keys((array) $_registered_pages) as $hook) {
            if (str_ends_with((string) $hook, '_page_' . $page)) {
                return;
            }
        }

        wp_safe_redirect(admin_url());
        exit;
    }

    /**
     * The login page with redirect_to, for someone already logged in: on to that address instead of the form. WordPress
     * doesn't do it itself – the login page doesn't get the panel's cookie (its path is /wp/wp-admin), only the
     * logged-in one. Not with reauth=1: that's the panel asking for the password again.
     */
    public static function alreadyIn(): void
    {
        $action = isset($_REQUEST['action']) ? (string) $_REQUEST['action'] : 'login';

        if ($action !== 'login' || !empty($_REQUEST['reauth']) || empty($_GET['redirect_to']) || ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET' || !is_user_logged_in()) {
            return;
        }

        $to = wp_validate_redirect(wp_unslash((string) $_GET['redirect_to']), '');

        if ($to !== '') {
            wp_safe_redirect($to);
            exit;
        }
    }

    /** the sync buttons: the local copy or stage, a developer, the sync ready there (EnvSync::available) */
    private function syncOn(): bool
    {
        return in_array($this->current, ['development', 'staging'], true) && EnvSync::here() !== '' && $this->allowed() && EnvSync::available();
    }

    /** the plugin's dialog (window.coreConfirm, assets/js/notice.js) for the sync's question and progress */
    public function syncAssets(): void
    {
        if (!$this->syncOn() || !is_admin_bar_showing()) {
            return;
        }

        $plugin = \Core\Plugin::instance();

        wp_enqueue_style('core-dialog', $plugin->url('assets/css/dialog.css'), [], $plugin->assetVersion('assets/css/dialog.css'));
        wp_enqueue_script('core-notice', $plugin->url('assets/js/notice.js'), [], $plugin->assetVersion('assets/js/notice.js'), true);
    }

    /** the sync for the menu's script: null when off */
    private function syncConfig(): ?array
    {
        if (!$this->syncOn()) {
            return null;
        }

        return [
            'ajax'    => admin_url('admin-ajax.php'),
            'nonce'   => wp_create_nonce('core_env_sync'),
            'login'   => wp_login_url(),
            'running' => EnvSync::running(),
            // this copy in the sync's names (local, stage)
            'here'    => EnvSync::here(),
        ];
    }

    /** „Synchronizuj” in the dialog: the request for the host's service */
    public function ajaxSync(): void
    {
        check_ajax_referer('core_env_sync');

        if (!$this->syncOn()) {
            wp_send_json_error(['message' => __('Synchronizacja jest tylko na lokalnej kopii i na stage.', 'core')], 403);
        }

        $only = array_map('sanitize_key', array_map('strval', (array) wp_unslash($_POST['only'] ?? [])));
        $result = EnvSync::start(sanitize_key((string) wp_unslash($_POST['env'] ?? '')), sanitize_key((string) wp_unslash($_POST['way'] ?? '')), $only);

        if (isset($result['error'])) {
            wp_send_json_error(['message' => $result['error']]);
        }

        wp_send_json_success($result);
    }

    /** the progress – by the request's token, also logged out (a sync here logs everyone out) */
    public static function ajaxSyncStatus(): void
    {
        $status = EnvSync::status((string) preg_replace('/[^A-Za-z0-9]/', '', (string) wp_unslash($_REQUEST['token'] ?? '')));

        if (!$status) {
            wp_send_json_error(null, 404);
        }

        nocache_headers();
        wp_send_json_success($status);
    }

    /** @return array<string, string> the environments [env => base URL] – empty while the switcher is off */
    public function environments(): array
    {
        return $this->urls;
    }

    /** this site's environment ('' while the switcher is off) */
    public function environment(): string
    {
        return $this->current;
    }

    /** ENV_URLS → [env => base URL] in the order production, staging, development; unknown names are skipped */
    private function urls(): array
    {
        $raw = defined('ENV_URLS') ? (string) ENV_URLS : (string) ($_ENV['ENV_URLS'] ?? $_SERVER['ENV_URLS'] ?? getenv('ENV_URLS') ?: '');
        $parsed = [];

        foreach (array_filter(array_map('trim', explode(',', $raw))) as $pair) {
            [$env, $url] = array_map('trim', explode('=', $pair, 2)) + [1 => ''];
            $env = strtolower($env);
            $env = self::ALIASES[$env] ?? $env;

            // only the form of the address – not wp_http_validate_url(), which resolves the host on this server:
            // stage and production can't resolve the local address (*.local), and it's the browser that opens the link
            $scheme = strtolower((string) wp_parse_url($url, PHP_URL_SCHEME));

            if (isset(self::ENVIRONMENTS[$env]) && in_array($scheme, ['http', 'https'], true) && wp_parse_url($url, PHP_URL_HOST)) {
                $parsed[$env] = untrailingslashit($url);
            }
        }

        $parsed = (array) apply_filters('core/env/urls', $parsed);

        // fixed order, whatever the order in .env
        return array_intersect_key(array_merge(array_fill_keys(array_keys(self::ENVIRONMENTS), null), $parsed), $parsed);
    }

    /** this site's environment: the one whose address matches home_url(), else from WP_ENV */
    private function current(): string
    {
        $host = wp_parse_url(home_url(), PHP_URL_HOST);
        $current = '';

        foreach ($this->urls as $env => $url) {
            if (wp_parse_url($url, PHP_URL_HOST) === $host) {
                $current = $env;
                break;
            }
        }

        if ($current === '' && defined('WP_ENV')) {
            $current = isset(self::ENVIRONMENTS[WP_ENV]) ? WP_ENV : '';
        }

        return (string) apply_filters('core/env/current', $current);
    }

    /** a developer: an administrator whose login is in ENV_SWITCHER_USERS (nobody when the list is empty) */
    private function allowed(): bool
    {
        $user = wp_get_current_user();

        // remembered per user (several checks per page: the bar, the title, the styles)
        if (array_key_exists($user->ID, $this->allowed)) {
            return $this->allowed[$user->ID];
        }

        if (!$user->exists() || !user_can($user, 'manage_options')) {
            return $this->allowed[$user->ID] = false;
        }

        $raw = defined('ENV_SWITCHER_USERS') ? (string) ENV_SWITCHER_USERS : (string) ($_ENV['ENV_SWITCHER_USERS'] ?? $_SERVER['ENV_SWITCHER_USERS'] ?? getenv('ENV_SWITCHER_USERS') ?: '');
        $logins = (array) apply_filters('core/env/users', array_values(array_filter(array_map('trim', explode(',', $raw)))));

        return $this->allowed[$user->ID] = in_array($user->user_login, $logins, true);
    }

    private function visible(): bool
    {
        return $this->allowed() && is_admin_bar_showing();
    }

    /** the current address without this site's base – appended to the other environments' base */
    private function path(): string
    {
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $home_path = untrailingslashit((string) wp_parse_url(home_url(), PHP_URL_PATH));

        if ($home_path !== '' && str_starts_with($uri, $home_path)) {
            $uri = substr($uri, strlen($home_path));
        }

        return '/' . ltrim($uri, '/');
    }

    /** the login page's path (without the site's base) – /panel/ with Logowanie's own address, else wp-login.php */
    private function loginPath(): string
    {
        $url = (string) strtok(wp_login_url(), '?');
        $home = untrailingslashit((string) home_url());

        return str_starts_with($url, $home) ? '/' . ltrim(substr($url, strlen($home)), '/') : '';
    }

    /** page ↔ panel: the editor of the page being viewed, or the page of the post being edited */
    private function toggle(): ?array
    {
        if (is_admin()) {
            $screen = function_exists('get_current_screen') ? get_current_screen() : null;
            $post = ($screen && $screen->base === 'post') ? get_post() : null;

            if ($post && $post->post_status === 'publish' && is_post_type_viewable($post->post_type)) {
                return ['title' => __('Strona: zobacz tę stronę', 'core'), 'href' => get_permalink($post)];
            }

            return ['title' => __('Strona: strona główna', 'core'), 'href' => home_url('/')];
        }

        $object = get_queried_object();

        if ($object instanceof \WP_Post && ($edit = get_edit_post_link($object->ID, 'raw'))) {
            return ['title' => __('Panel: edytuj tę stronę', 'core'), 'href' => $edit];
        }

        return current_user_can('read') ? ['title' => __('Panel: kokpit', 'core'), 'href' => admin_url()] : null;
    }

    public function menu(\WP_Admin_Bar $bar): void
    {
        if (!$this->visible()) {
            return;
        }

        $env = self::ENVIRONMENTS[$this->current] ?? null;

        $bar->add_node([
            'id'    => 'core-env',
            'parent' => 'top-secondary',
            'title' => sprintf(
                '<span class="core-env__badge"><span class="core-env__dot"></span><span class="core-env__label">%s</span><svg class="core-env__caret" viewBox="0 0 10 6" aria-hidden="true"><path d="M1 1l4 4 4-4"/></svg></span>',
                esc_html($env['label'] ?? '?')
            ),
            'href'  => false,
            'meta'  => ['class' => 'core-env', 'title' => __('Środowisko – przełącz', 'core')],
        ]);

        $path = $this->path();
        $login = is_admin() ? $this->loginPath() : '';
        $sync = $this->syncOn() ? EnvSync::directions() : [];

        foreach ($this->urls as $name => $base) {
            $info = self::ENVIRONMENTS[$name];
            $here = $name === $this->current;
            $host = (string) wp_parse_url($base, PHP_URL_HOST);
            $ways = '';

            // spans, not buttons – the row is a link; the script makes them buttons (like the copy one)
            foreach ($here ? [] : ($sync[$name] ?? []) as $way => $pair) {
                $ways .= sprintf(
                    '<span class="core-env__sync" role="button" tabindex="0" data-sync-env="%1$s" data-sync-way="%2$s" data-sync-label="%3$s" title="%4$s">%5$s</span>',
                    esc_attr($name),
                    esc_attr($way),
                    esc_attr($info['label']),
                    esc_attr($way === 'pull'
                        ? sprintf(__('Importuj bazę i pliki z %s na tę kopię', 'core'), $info['label'])
                        : sprintf(__('Eksportuj bazę i pliki z tej kopii na %s', 'core'), $info['label'])),
                    '<span class="dashicons dashicons-' . ($way === 'pull' ? 'download' : 'upload') . '" aria-hidden="true"></span>'
                        . ($way === 'pull' ? esc_html__('importuj', 'core') : esc_html__('eksportuj', 'core'))
                );
            }

            $bar->add_node([
                'parent' => 'core-env',
                'id'     => 'core-env-' . $name,
                'title'  => sprintf(
                    '<span class="core-env__item"><span class="core-env__dot" style="background:%s"></span><b>%s</b><span class="core-env__host">%s%s</span><span class="core-env__aside">%s</span></span>',
                    esc_attr($info['color']),
                    esc_html($info['label']),
                    esc_html($host),
                    // a span, not a button – the whole row is a link (no button inside <a>); the script makes it one
                    sprintf(
                        '<span class="core-env__copy" role="button" tabindex="0" data-copy="%1$s" title="%2$s" aria-label="%2$s"><svg viewBox="0 0 16 16" aria-hidden="true"><path d="M7 5.5h5a1.5 1.5 0 0 1 1.5 1.5v5a1.5 1.5 0 0 1-1.5 1.5H7A1.5 1.5 0 0 1 5.5 12V7A1.5 1.5 0 0 1 7 5.5z"/><path d="M10.5 3.5v-.5a1 1 0 0 0-1-1h-6a1 1 0 0 0-1 1v6a1 1 0 0 0 1 1h.5"/></svg></span>',
                        esc_attr($base),
                        esc_attr(sprintf(__('Kopiuj adres %s', 'core'), $base))
                    ),
                    $here
                        ? '<svg class="core-env__check" viewBox="0 0 16 16" role="img" aria-label="' . esc_attr__('tu jesteś', 'core') . '"><path d="M3 8.5l3.2 3.2L13 4.5"/></svg>'
                        : '<kbd title="' . esc_attr__('tutaj', 'core') . '">Alt+' . esc_html($info['key']) . '</kbd><kbd class="core-env__newtab" title="' . esc_attr__('w nowej karcie', 'core') . '">Alt+Shift+' . esc_html($info['key']) . ' ↗</kbd>' . $ways
                ),
                // from the panel: through the other environment's login – logged out there, the panel itself would be
                // hidden (Logowanie: 404); logged in, WordPress sends straight on to the same panel page
                'href'   => $here ? false : ($login !== '' ? $base . $login . '?redirect_to=' . rawurlencode($base . $path) : $base . $path),
                'meta'   => ['class' => 'core-env-key-' . $info['key'] . ($here ? ' core-env__current' : '')],
            ]);
        }

        if ($toggle = $this->toggle()) {
            $bar->add_node([
                'parent' => 'core-env',
                'id'     => 'core-env-toggle',
                'title'  => sprintf('<span class="core-env__item"><span class="core-env__swap">⇄</span><span class="core-env__host">%s</span><span class="core-env__aside"><kbd title="%s">Alt+0</kbd><kbd class="core-env__newtab" title="%s">Alt+Shift+0 ↗</kbd></span></span>', esc_html($toggle['title']), esc_attr__('tutaj', 'core'), esc_attr__('w nowej karcie', 'core')),
                'href'   => $toggle['href'],
                'meta'   => ['class' => 'core-env__toggle'],
            ]);
        }

    }

    /** @return array<string, array{label: string, color: string}> every environment by its shortcut (1, 2, 3) – also the ones this site doesn't have */
    private function shortcuts(): array
    {
        $list = [];

        foreach (self::ENVIRONMENTS as $info) {
            $list[$info['key']] = ['label' => $info['label'], 'color' => $info['color']];
        }

        return $list;
    }

    /** colours of the bar, the favicon dot and the shortcuts – inline, only while the admin bar is shown */
    public function assets(): void
    {
        if (!$this->visible() || !isset(self::ENVIRONMENTS[$this->current])) {
            return;
        }

        $color = self::ENVIRONMENTS[$this->current]['color'];
        ?>
<style id="core-env-css">
/* the colour line along the top – over the items (a hovered item's background can't cut it), clicks go through */
#wpadminbar::after { content: ""; position: absolute; z-index: 100000; top: 0; right: 0; left: 0; height: 3px; background: <?php echo esc_attr($color); ?>; pointer-events: none; }
/* every top item centred in the part under the 3px colour line – the badge with the same space above and below, the
   rest level with it (desktop; on phones the bar is 46px and the line hardly matters) */
@media screen and (min-width: 783px) {
    #wpadminbar .quicklinks > ul > li > .ab-item, #wpadminbar .quicklinks > ul > li > .ab-empty-item { box-sizing: border-box; height: 32px; padding-top: 3px; line-height: 29px; }
    /* stronger than the badge's own padding below */
    #wpadminbar li#wp-admin-bar-core-env > .ab-item { padding-top: 3px !important; }
}
/* 3px at the sides too – the same as above and below the badge */
#wpadminbar .core-env > .ab-item { display: flex !important; align-items: center; height: 32px !important; padding: 0 3px !important; box-sizing: border-box; }
@media screen and (max-width: 782px) {
    /* WordPress hides the bar's items on phones except its own – keep the badge, in the taller (46px) bar */
    #wpadminbar li#wp-admin-bar-core-env { display: block; }
    #wpadminbar .core-env > .ab-item { height: 46px !important; }
    #wpadminbar .core-env__badge { height: 26px; font-size: 12px; }
    #wpadminbar .core-env .ab-sub-wrapper { min-width: min(400px, calc(100vw - 20px)) !important; }
    #wpadminbar .core-env .ab-submenu .ab-item { padding: 12px !important; }
}
/* narrow phones: WordPress's items plus the badge and the avatar don't fit in one row (the bar wraps and spills over the
   page) – the badge shrinks to its dot (the colour line still says which copy this is) and "Customize" goes */
@media screen and (max-width: 480px) {
    #wpadminbar .core-env__badge { gap: 5px; padding: 0 8px; }
    #wpadminbar .core-env__label { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }
    #wpadminbar li#wp-admin-bar-customize { display: none; }
}
/* 23px: the 29px under the colour line minus 23 = 3px above and below – whole pixels, no rounding at 125/150% scaling */
#wpadminbar .core-env__badge { display: inline-flex; align-items: center; gap: 7px; height: 23px; padding: 0 9px 0 10px; border-radius: 4px; background: <?php echo esc_attr($color); ?>; color: #fff; font-weight: 700; font-size: 11px; line-height: 1; letter-spacing: .07em; }
/* capitals only: the box is as tall as the letters, so the flex centre puts them level with the dot */
/* set on the label itself – the admin bar gives every element inside it 13px (#wpadminbar *) */
#wpadminbar .core-env__label { display: block; height: .72em; overflow: visible; color: #fff; font-size: 11px; font-weight: 700; line-height: .72em; letter-spacing: .07em; }
#wpadminbar .core-env__caret { display: block; width: 9px; height: 6px; fill: none; stroke: #fff; stroke-width: 1.8; stroke-linecap: round; stroke-linejoin: round; opacity: .9; }
#wpadminbar .core-env__badge .core-env__dot { background: #fff; }
/* the badge opens the menu – a pointer, as the links in it */
#wpadminbar li#wp-admin-bar-core-env > .ab-item, #wpadminbar .core-env__badge { cursor: pointer; }
#wpadminbar .core-env__dot { display: inline-block; flex: none; width: 8px; height: 8px; border-radius: 50%; }
/* as wide as the longest row – an address and the sync buttons on one line */
#wpadminbar .core-env .ab-sub-wrapper { min-width: 400px; width: max-content; }
#wpadminbar .core-env__host { white-space: nowrap; }
#wpadminbar .core-env .ab-submenu .ab-item { height: auto !important; padding: 7px 12px !important; }
#wpadminbar .core-env__item { display: flex; align-items: center; gap: 10px; line-height: 1.4; }
#wpadminbar .core-env__item b { flex: none; width: 96px; font-size: 12px; letter-spacing: .06em; }
#wpadminbar .core-env__host { flex: 1; color: #c3c4c7; }
#wpadminbar .core-env__aside { display: flex; align-items: center; margin-left: 12px; color: #72aee6; font-size: 11px; }
#wpadminbar .core-env__check { display: block; width: 16px; height: 16px; fill: none; stroke: #3c8b3c; stroke-width: 2.2; stroke-linecap: round; stroke-linejoin: round; }
/* „importuj” / „eksportuj” (EnvSync) – at the far right, after the shortcut; a pill with an icon like the widgets' buttons */
#wpadminbar .core-env__sync { display: inline-flex; align-items: center; gap: 4px; height: 24px; margin-left: 8px; padding: 0 10px 0 7px; border: 1px solid #50575e; border-radius: 12px; color: #dcdcde !important; font-size: 12px; line-height: 22px; white-space: nowrap; cursor: pointer; }
#wpadminbar .core-env__sync .dashicons { width: 14px; height: 14px; margin: 0; padding: 0; font: normal 14px/1 dashicons !important; color: inherit !important; }
#wpadminbar .core-env__sync .dashicons::before { font-family: dashicons !important; font-size: 14px; line-height: 1; padding: 0; top: 0; color: inherit !important; }
#wpadminbar .core-env .ab-submenu .core-env__sync:hover,
#wpadminbar .core-env .ab-submenu .core-env__sync:focus-visible { border-color: #8c8f94; background: #3c434a; color: #fff !important; outline: none; }
#wpadminbar .core-env__aside .core-env__newtab { margin-left: 6px; cursor: pointer; }
#wpadminbar .core-env__aside .core-env__newtab:hover { border-color: #a7aaad; color: #fff; }
#wpadminbar .core-env__aside kbd { padding: 0 5px; border: 1px solid #50575e; border-radius: 3px; background: none; color: #a7aaad; font: 11px/16px Consolas, monospace; }
/* hover/focus = the same dark background as the current environment, white text instead of WordPress' blue */
#wpadminbar .core-env .ab-submenu > li > .ab-item:hover,
#wpadminbar .core-env .ab-submenu > li > .ab-item:focus,
#wpadminbar .core-env__current > .ab-item { background: #1d2327 !important; }
#wpadminbar .core-env .ab-submenu > li > .ab-item:hover *,
#wpadminbar .core-env .ab-submenu > li > .ab-item:focus *,
#wpadminbar .core-env__current .core-env__item b,
#wpadminbar .core-env__current .core-env__host { color: #fff !important; }
#wpadminbar .core-env__current > .ab-item { cursor: default; }
#wpadminbar .core-env__toggle { border-top: 1px solid #3c434a; }
#wpadminbar .core-env__toggle .core-env__host { color: #f0f0f1; }
#wpadminbar .core-env__swap { width: 8px; text-align: center; }
/* copy the environment's address – right after it */
#wpadminbar .core-env__copy { display: inline-flex; align-items: center; justify-content: center; width: 22px; height: 22px; margin: -3px 0 -3px 6px; border-radius: 3px; vertical-align: middle; color: #a7aaad !important; cursor: pointer; }
#wpadminbar .core-env__copy svg { display: block; width: 14px; height: 14px; fill: none; stroke: currentColor; stroke-width: 1.4; stroke-linecap: round; stroke-linejoin: round; }
#wpadminbar .core-env .ab-submenu .core-env__copy:hover,
#wpadminbar .core-env .ab-submenu .core-env__copy:focus-visible { background: #3c434a; color: #fff !important; outline: none; }
/* paths only – the bar's reset (#wpadminbar * { width/height: auto }) would flatten a <rect> */
#wpadminbar .core-env .ab-submenu > li > .ab-item .core-env__copy.is-copied,
#wpadminbar .core-env .ab-submenu > li > .ab-item .core-env__copy.is-copied * { color: #68de7c !important; }
/* the jump to another environment: the whole window greyed, a card with a spinner in the target's colour */
#core-env-go { position: fixed; inset: 0; z-index: 999999; display: flex; align-items: center; justify-content: center; background: rgba(29, 35, 39, 0); backdrop-filter: blur(0); transition: background-color .2s, backdrop-filter .2s; }
#core-env-go.is-on { background: rgba(29, 35, 39, .45); backdrop-filter: blur(2px) grayscale(.6); }
#core-env-go .core-env-go__card { display: flex; align-items: center; gap: 14px; padding: 18px 22px; border: 1px solid #e6e9dc; border-radius: 12px; background: #fff; box-shadow: 0 18px 50px rgba(0, 0, 0, .25); font: 600 14px/1.4 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; color: #1d2327; opacity: 0; transform: translateY(6px) scale(.98); transition: opacity .2s, transform .2s; }
#core-env-go.is-on .core-env-go__card { opacity: 1; transform: none; }
#core-env-go .core-env-go__icon { flex: none; width: 22px; height: 22px; border: 3px solid #e6e9dc; border-top-color: var(--core-env-go, #3c8b3c); border-radius: 50%; animation: core-env-spin .7s linear infinite; }
#core-env-go.is-info .core-env-go__icon { display: flex; align-items: center; justify-content: center; width: 26px; height: 26px; border: 0; background: var(--core-env-go, #3c8b3c); color: #fff; font-weight: 700; font-size: 15px; line-height: 1; animation: none; }
#core-env-go.is-info { cursor: pointer; }
#core-env-go:not(.is-on) { pointer-events: none; }
#core-env-go .core-env-go__body { display: flex; flex-direction: column; gap: 3px; }
#core-env-go .core-env-go__note { font-weight: 400; font-size: 12px; color: #646970; }
#core-env-go .core-env-go__note:empty { display: none; }
#core-env-go .core-env-go__badge { display: inline-block; margin-left: 4px; padding: 3px 8px; border-radius: 4px; background: var(--core-env-go, #3c8b3c); color: #fff; font-size: 11px; letter-spacing: .07em; }
@keyframes core-env-spin { to { transform: rotate(360deg); } }
/* the sync's dialog (window.coreConfirm): what to take, then the steps of bedrock-sync.sh */
.core-env-sync__what { display: flex; flex-wrap: wrap; gap: 6px 18px; margin-top: 12px; color: #1d2327; }
.core-env-sync__what label { display: inline-flex; align-items: center; gap: 6px; cursor: pointer; }
.core-env-sync__what input { margin: 0; }
.core-env-sync__steps { margin: 0; padding: 0; list-style: none; }
.core-env-sync__steps li { position: relative; margin: 0; padding: 3px 0 3px 22px; color: #50575e; }
.core-env-sync__steps li::before { position: absolute; top: 3px; left: 0; width: 16px; font-weight: 700; text-align: center; }
.core-env-sync__steps .is-ok::before { content: "✓"; color: #3c8b3c; }
.core-env-sync__steps .is-warn::before { content: "!"; color: #dba617; }
.core-env-sync__steps .is-error { color: #d63638; }
.core-env-sync__steps .is-error::before { content: "✗"; color: #d63638; }
.core-env-sync__steps .is-run { color: #1d2327; font-weight: 600; }
.core-env-sync__steps .is-run::before { content: ""; top: 7px; left: 2px; width: 8px; height: 8px; border: 2px solid #e6e9dc; border-top-color: #3c8b3c; border-radius: 50%; animation: core-env-spin .7s linear infinite; }
.core-env-sync__time { margin: 10px 0 0; color: #8c8f94; font-size: 12px; }
@media (prefers-reduced-motion: reduce) { #core-env-go .core-env-go__icon { animation-duration: 2s; } #core-env-go, #core-env-go .core-env-go__card { transition: none; } }
</style>
<script id="core-env-js">
(function () {
    // the environments by their shortcut – the jump's card, the messages
    var envs = <?php echo wp_json_encode($this->shortcuts()); ?>;
    // the address the links were made for (without the site's own path) – the page may have changed it since (tabs)
    var place = <?php echo wp_json_encode(['path' => $this->path(), 'home' => untrailingslashit((string) wp_parse_url(home_url(), PHP_URL_PATH))]); ?>;
    // „↓ importuj” / „↑ eksportuj” (EnvSync) – null when off
    var sync = <?php echo wp_json_encode($this->syncConfig()); ?>;

    // an environment's link for the address as it is now: its base + this page's current path, query and hash
    function now(href) {
        var tail = place.path;

        try {
            tail = new URL(place.path, window.location.origin).pathname + new URL(place.path, window.location.origin).search;
        } catch (e) {}

        if (href.slice(-tail.length) !== tail) {
            return href;
        }

        var uri = window.location.pathname + window.location.search + window.location.hash;

        if (place.home && uri.indexOf(place.home) === 0) {
            uri = uri.slice(place.home.length);
        }

        return href.slice(0, href.length - tail.length) + '/' + uri.replace(/^\/+/, '');
    }

    // the cover: the whole window greyed, a card in the middle – a spinner (the jump) or an „!” (a message)
    var hideTimer;

    function cover(kind, before, badge, note, color) {
        var box = document.getElementById('core-env-go');

        if (!box) {
            box = document.createElement('div');
            box.id = 'core-env-go';
            box.innerHTML = '<div class="core-env-go__card" role="status" aria-live="assertive"><span class="core-env-go__icon" aria-hidden="true"></span><span class="core-env-go__body"><span class="core-env-go__text"></span><span class="core-env-go__note"></span></span></div>';
            document.body.appendChild(box);
            // a message goes on a click anywhere
            box.addEventListener('click', function () {
                if (box.classList.contains('is-info')) {
                    uncover();
                }
            });
        }

        var text = box.querySelector('.core-env-go__text');

        clearTimeout(hideTimer);
        box.classList.toggle('is-info', kind === 'info');
        box.style.setProperty('--core-env-go', color || '#3c8b3c');
        box.querySelector('.core-env-go__icon').textContent = kind === 'info' ? '!' : '';
        text.textContent = before;

        if (badge) {
            var tag = document.createElement('span');

            tag.className = 'core-env-go__badge';
            tag.textContent = badge;
            text.appendChild(tag);
        }

        box.querySelector('.core-env-go__note').textContent = note || '';
        requestAnimationFrame(function () { box.classList.add('is-on'); });

        return box;
    }

    function uncover() {
        var box = document.getElementById('core-env-go');

        clearTimeout(hideTimer);

        if (box) {
            box.classList.remove('is-on');
        }
    }

    // a message in the switch's look – gone after 2 s (or a click / Esc)
    function info(before, badge, note, color) {
        cover('info', before, badge, note, color);
        hideTimer = setTimeout(uncover, 2000);
    }

    // half a second of the greyed window with a loader – then the jump
    function go(href, label, color) {
        cover('spin', label.badge ? 'Przechodzę na ' : label.text, label.badge || '', '', color);
        setTimeout(function () { window.location.href = href; }, 500);
    }

    // Back after a jump: the page from the cache still has the cover – off with it
    window.addEventListener('pageshow', function (event) {
        var cover = document.getElementById('core-env-go');

        if (event.persisted && cover) {
            cover.remove();
        }
    });

    // a click on an environment or on page ↔ panel in the menu (not with Ctrl / the middle button – a new tab as before)
    function clicks(event) {
        var link = event.target.closest && event.target.closest('#wp-admin-bar-core-env .ab-submenu a.ab-item');
        var key = link ? (/core-env-key-(\d)/.exec(link.parentNode.className) || [])[1] : '';

        // „Alt+Shift+… ↗” clicked: the same in a new tab, this one stays
        if (link && !event.defaultPrevented && event.button === 0 && event.target.closest('.core-env__newtab')) {
            event.preventDefault();
            window.open(key && envs[key] ? now(link.href) : link.href, '_blank');
            return;
        }

        if (!link || event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || event.target.closest('.core-env__copy')) {
            return;
        }

        event.preventDefault();
        go(key && envs[key] ? now(link.href) : link.href, key && envs[key] ? { badge: envs[key].label } : { text: link.textContent.replace(/Alt\+(Shift\+)?\d( ↗)?/g, '').replace('⇄', '').trim() + '…' }, key && envs[key] ? envs[key].color : null);
    }
    // favicon: the site's own icon with a dot in the environment's colour
    function dot() {
        var links = document.querySelectorAll('link[rel~="icon"]');
        var source = links.length ? links[links.length - 1].href : '/favicon.ico';
        var image = new Image();

        image.onload = function () {
            var canvas = document.createElement('canvas');
            canvas.width = canvas.height = 64;
            var ctx = canvas.getContext('2d');
            ctx.drawImage(image, 0, 0, 64, 64);
            ctx.beginPath();
            ctx.arc(48, 48, 15, 0, Math.PI * 2);
            ctx.fillStyle = '#fff';
            ctx.fill();
            ctx.beginPath();
            ctx.arc(48, 48, 11, 0, Math.PI * 2);
            ctx.fillStyle = <?php echo wp_json_encode($color); ?>;
            ctx.fill();

            links.forEach(function (link) { link.parentNode.removeChild(link); });
            var icon = document.createElement('link');
            icon.rel = 'icon';
            icon.href = canvas.toDataURL('image/png');
            document.head.appendChild(icon);
        };

        image.src = source;
    }

    // Alt+1/2/3 – production/staging/development, Alt+0 – page ↔ panel (not while typing in a field);
    // Alt+Shift+… – the same in a new tab, this one stays
    function keys(event) {
        if (event.key === 'Escape' && document.querySelector('#core-env-go.is-info.is-on')) {
            uncover();
            return;
        }

        if (!event.altKey || event.ctrlKey || event.metaKey) {
            return;
        }

        var target = event.target;
        if (target && (target.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(target.tagName))) {
            return;
        }

        // the digit key itself – with Shift event.key is „!”, „@”…
        var digit = (/^Digit([0-3])$/.exec(event.code || '') || [])[1] || (/^[0-3]$/.test(event.key) ? event.key : '');

        if (!digit) {
            return;
        }

        var tab = event.shiftKey;

        event.preventDefault();

        if (digit === '0') {
            var toggle = document.querySelector('#wp-admin-bar-core-env-toggle > a');

            if (toggle && toggle.href) {
                if (tab) {
                    window.open(toggle.href, '_blank');
                } else {
                    go(toggle.href, { text: toggle.textContent.replace(/Alt\+(Shift\+)?0( ↗)?/g, '').replace('⇄', '').trim() + '…' }, null);
                }
            }

            return;
        }

        var env = envs[digit];
        var item = document.querySelector('#wpadminbar .core-env-key-' + digit);
        var link = item ? item.querySelector('a.ab-item') : null;

        if (link && link.href && tab) {
            window.open(now(link.href), '_blank');
        } else if (link && link.href) {
            go(now(link.href), { badge: env.label }, env.color);
        } else if (item) {
            info('Jesteś już na ', env.label, '', env.color);
        } else {
            info('Ten projekt nie ma środowiska ', env.label, '', env.color);
        }
    }

    // the copy button inside a link: copies the address instead of opening it
    function copy(event) {
        var button = event.target.closest && event.target.closest('#wpadminbar .core-env__copy');

        if (!button || (event.type === 'keydown' && event.key !== 'Enter' && event.key !== ' ')) {
            return;
        }

        event.preventDefault();
        event.stopPropagation();

        var text = button.getAttribute('data-copy');
        var done = function () {
            var icon = button.innerHTML;
            button.classList.add('is-copied');
            button.innerHTML = '<svg viewBox="0 0 16 16" aria-hidden="true"><path d="M3 8.5l3.2 3.2L13 4.5"/></svg>';
            setTimeout(function () { button.classList.remove('is-copied'); button.innerHTML = icon; }, 1200);
        };
        var fallback = function () {
            var field = document.createElement('textarea');
            field.value = text;
            field.style.position = 'fixed';
            field.style.opacity = '0';
            document.body.appendChild(field);
            field.select();
            try { document.execCommand('copy'); done(); } catch (e) {}
            document.body.removeChild(field);
        };

        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(text).then(done, fallback);
        } else {
            fallback();
        }
    }

    // ---- the sync: the question in the plugin's dialog, then the steps until the end
    var names = { prod: 'PRODUCTION', stage: 'STAGING', local: 'DEVELOPMENT' };

    function el(tag, className, text) {
        var node = document.createElement(tag);

        if (className) {
            node.className = className;
        }

        if (text) {
            node.textContent = text;
        }

        return node;
    }

    function duration(seconds) {
        return seconds < 60 ? seconds + ' s' : Math.floor(seconds / 60) + ' min ' + ('0' + (seconds % 60)).slice(-2) + ' s';
    }

    // the dialog held open: the steps every second; at the end one button – log in again (after the database came here) or close
    function progress(dialog, token, from, to) {
        var list = el('ol', 'core-env-sync__steps');
        var time = el('p', 'core-env-sync__time');
        var misses = 0;
        var waited = 0;

        dialog.body.innerHTML = '';
        dialog.body.hidden = false;
        dialog.body.appendChild(list);
        dialog.body.appendChild(time);
        dialog.text('Synchronizuję ' + names[from] + ' → ' + names[to] + '…');

        function draw(data) {
            list.innerHTML = '';

            if (data.state === 'waiting') {
                waited++;
                list.appendChild(el('li', 'is-run', waited > 10 ? 'Czekam na usługę www-panel-sync na serwerze… (czy działa?)' : 'Czekam na serwer…'));
            }

            data.steps.forEach(function (step) {
                list.appendChild(el('li', 'is-' + step.kind, step.text));
            });

            time.textContent = data.seconds ? duration(data.seconds) : '';
        }

        function end(data) {
            var ok = data && data.state === 'done';
            var relog = ok && to === (sync.here || 'local') && (data.only || []).indexOf('db') !== -1;

            dialog.text(ok ? 'Gotowe: ' + names[from] + ' → ' + names[to] : 'Synchronizacja nie powiodła się');
            dialog.done(relog ? 'Zaloguj się ponownie' : 'Zamknij').then(function () {
                if (relog) {
                    window.location.href = sync.login + (sync.login.indexOf('?') === -1 ? '?' : '&') + 'redirect_to=' + encodeURIComponent(window.location.href);
                }
            });
        }

        function poll() {
            // the importing database may answer with anything for a moment – asked again
            fetch(sync.ajax + '?action=core_env_sync_status&token=' + encodeURIComponent(token), { credentials: 'same-origin', cache: 'no-store' })
                .then(function (response) { return response.json(); })
                .then(function (answer) {
                    if (!answer || !answer.success) {
                        throw new Error('no status');
                    }

                    misses = 0;
                    draw(answer.data);

                    if (answer.data.state === 'running' || answer.data.state === 'waiting') {
                        setTimeout(poll, 1000);
                    } else {
                        end(answer.data);
                    }
                })
                .catch(function () {
                    if (++misses > 120) {
                        list.appendChild(el('li', 'is-error', 'Brak odpowiedzi strony – sprawdź .sync/job.log w projekcie.'));
                        end(null);
                    } else {
                        setTimeout(poll, 1000);
                    }
                });
        }

        poll();
    }

    function syncAsk(button) {
        var env = button.getAttribute('data-sync-env');
        var way = button.getAttribute('data-sync-way');
        var label = button.getAttribute('data-sync-label');
        var pull = way === 'pull';
        var body = el('div');
        var what = el('div', 'core-env-sync__what');

        body.appendChild(el('div', '', pull
            ? 'Baza tej kopii zostanie zastąpiona w całości (wcześniej jej kopia w backup/), a Ty wylogowany. Pliki tylko dochodzą i są nadpisywane – nic nie znika.'
            : 'Baza ' + label + ' zostanie zastąpiona w całości (wcześniej jej kopia w backup/), wszyscy tam wylogowani. Pliki tylko dochodzą i są nadpisywane – nic nie znika.'));
        [['db', 'Baza danych'], ['uploads', 'Pliki (uploads)']].forEach(function (item) {
            var box = el('label');
            var input = el('input');

            input.type = 'checkbox';
            input.value = item[0];
            input.checked = true;
            box.appendChild(input);
            box.appendChild(document.createTextNode(item[1]));
            what.appendChild(box);
        });
        body.appendChild(what);

        // nothing ticked – nothing to start
        what.addEventListener('change', function () {
            var ok = document.querySelector('.core-dialog__ok');

            if (ok) {
                ok.disabled = !what.querySelector('input:checked');
            }
        });

        // the menu goes – the dialog in front
        if (document.activeElement && document.activeElement.blur) {
            document.activeElement.blur();
        }

        var here = sync.here || 'local';

        window.coreConfirm(pull ? 'Zaimportować z ' + label + ' na ' + names[here] + '?' : 'Wyeksportować z ' + names[here] + ' na ' + label + '?', {
            ok: 'Synchronizuj',
            danger: !pull,
            body: body,
            hold: true,
        }).then(function (dialog) {
            if (!dialog) {
                return;
            }

            var only = Array.prototype.map.call(what.querySelectorAll('input:checked'), function (input) { return input.value; });
            var data = new FormData();

            data.append('action', 'core_env_sync');
            data.append('_ajax_nonce', sync.nonce);
            data.append('env', env);
            data.append('way', way);
            only.forEach(function (item) { data.append('only[]', item); });

            fetch(sync.ajax, { method: 'POST', body: data, credentials: 'same-origin' })
                .then(function (response) { return response.json(); })
                .then(function (answer) {
                    if (!answer || !answer.success) {
                        throw new Error(answer && answer.data && answer.data.message ? answer.data.message : 'Nie udało się zlecić synchronizacji.');
                    }

                    progress(dialog, answer.data.token, pull ? (env === 'production' ? 'prod' : 'stage') : here, pull ? here : 'stage');
                })
                .catch(function (error) {
                    dialog.body.innerHTML = '';
                    dialog.body.appendChild(el('div', '', error.message));
                    dialog.text('Synchronizacja nie ruszyła');
                    dialog.done('Zamknij');
                });
        });
    }

    function syncClick(event) {
        var button = event.target.closest && event.target.closest('#wpadminbar .core-env__sync');

        if (!button || !sync || !window.coreConfirm || (event.type === 'keydown' && event.key !== 'Enter' && event.key !== ' ')) {
            return;
        }

        event.preventDefault();
        event.stopPropagation();
        syncAsk(button);
    }

    // a sync still running (a page opened meanwhile): its progress at once
    function syncResume() {
        if (sync && sync.running && sync.running.token && window.coreConfirm) {
            window.coreConfirm('', { holding: true }).then(function (dialog) {
                progress(dialog, sync.running.token, sync.running.from, sync.running.to);
            });
        }
    }

    document.addEventListener('click', syncClick, true);
    document.addEventListener('keydown', syncClick, true);

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', syncResume);
    } else {
        window.addEventListener('load', syncResume);
    }

    document.addEventListener('keydown', keys);
    document.addEventListener('click', clicks);
    document.addEventListener('click', copy, true);
    document.addEventListener('keydown', copy, true);

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', dot);
    } else {
        dot();
    }
}());
</script>
        <?php
    }

    /** [STAGING] / [DEVELOPMENT] in front of the page title – production stays clean */
    public function frontTitle(array $parts): array
    {
        if ($this->visible() && $this->current !== 'production' && isset(self::ENVIRONMENTS[$this->current])) {
            $parts['title'] = '[' . self::ENVIRONMENTS[$this->current]['label'] . '] ' . ($parts['title'] ?? '');
        }

        return $parts;
    }

    public function adminTitle(string $title): string
    {
        if ($this->allowed() && $this->current !== 'production' && isset(self::ENVIRONMENTS[$this->current])) {
            $title = '[' . self::ENVIRONMENTS[$this->current]['label'] . '] ' . $title;
        }

        return $title;
    }
}
