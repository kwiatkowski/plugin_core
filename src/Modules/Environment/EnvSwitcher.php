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

        foreach ($this->urls as $name => $base) {
            $info = self::ENVIRONMENTS[$name];
            $here = $name === $this->current;
            $host = (string) wp_parse_url($base, PHP_URL_HOST);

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
                        : '<kbd>Alt+' . esc_html($info['key']) . '</kbd>'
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
                'title'  => sprintf('<span class="core-env__item"><span class="core-env__swap">⇄</span><span class="core-env__host">%s</span><span class="core-env__aside"><kbd>Alt+0</kbd></span></span>', esc_html($toggle['title'])),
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
/* 23px: the 29px under the colour line minus 23 = 3px above and below – whole pixels, no rounding at 125/150% scaling */
#wpadminbar .core-env__badge { display: inline-flex; align-items: center; gap: 7px; height: 23px; padding: 0 9px 0 10px; border-radius: 4px; background: <?php echo esc_attr($color); ?>; color: #fff; font-weight: 700; font-size: 11px; line-height: 1; letter-spacing: .07em; }
/* capitals only: the box is as tall as the letters, so the flex centre puts them level with the dot */
/* set on the label itself – the admin bar gives every element inside it 13px (#wpadminbar *) */
#wpadminbar .core-env__label { display: block; height: .72em; overflow: visible; color: #fff; font-size: 11px; font-weight: 700; line-height: .72em; letter-spacing: .07em; }
#wpadminbar .core-env__caret { display: block; width: 9px; height: 6px; fill: none; stroke: #fff; stroke-width: 1.8; stroke-linecap: round; stroke-linejoin: round; opacity: .9; }
#wpadminbar .core-env__badge .core-env__dot { background: #fff; }
#wpadminbar .core-env__dot { display: inline-block; flex: none; width: 8px; height: 8px; border-radius: 50%; }
#wpadminbar .core-env .ab-sub-wrapper { min-width: 400px; }
#wpadminbar .core-env .ab-submenu .ab-item { height: auto !important; padding: 7px 12px !important; }
#wpadminbar .core-env__item { display: flex; align-items: center; gap: 10px; line-height: 1.4; }
#wpadminbar .core-env__item b { flex: none; width: 96px; font-size: 12px; letter-spacing: .06em; }
#wpadminbar .core-env__host { flex: 1; color: #c3c4c7; }
#wpadminbar .core-env__aside { display: flex; align-items: center; margin-left: 12px; color: #72aee6; font-size: 11px; }
#wpadminbar .core-env__check { display: block; width: 16px; height: 16px; fill: none; stroke: #3c8b3c; stroke-width: 2.2; stroke-linecap: round; stroke-linejoin: round; }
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
@media (prefers-reduced-motion: reduce) { #core-env-go .core-env-go__icon { animation-duration: 2s; } #core-env-go, #core-env-go .core-env-go__card { transition: none; } }
</style>
<script id="core-env-js">
(function () {
    // the environments by their shortcut – the jump's card, the messages
    var envs = <?php echo wp_json_encode($this->shortcuts()); ?>;
    // the address the links were made for (without the site's own path) – the page may have changed it since (tabs)
    var place = <?php echo wp_json_encode(['path' => $this->path(), 'home' => untrailingslashit((string) wp_parse_url(home_url(), PHP_URL_PATH))]); ?>;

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

        if (!link || event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || event.target.closest('.core-env__copy')) {
            return;
        }

        var item = link.parentNode;
        var key = (/core-env-key-(\d)/.exec(item.className) || [])[1];

        event.preventDefault();
        go(key && envs[key] ? now(link.href) : link.href, key && envs[key] ? { badge: envs[key].label } : { text: link.textContent.replace(/Alt\+\d/, '').replace('⇄', '').trim() + '…' }, key && envs[key] ? envs[key].color : null);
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
                    go(toggle.href, { text: toggle.textContent.replace(/Alt\+0/, '').replace('⇄', '').trim() + '…' }, null);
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
