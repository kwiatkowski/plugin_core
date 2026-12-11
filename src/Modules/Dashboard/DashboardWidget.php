<?php

namespace Core\Modules\Dashboard;

use Core\Contracts\Describes;
use Core\Contracts\Module;
use Core\Modules\General\GeneralSettings;
use Core\Modules\Report\SiteReport;
use Core\Modules\Settings\SettingsPage;
use Core\Modules\Users\UserActivity;
use Core\Plugin;
use Core\Support\Package;

/**
 * „Pulpit” (Kokpit → Pulpit, the panel's start): the tiles „Serwis” (theme, the project plugin, _Core, the environment,
 * the content in numbers), „Błędy” (ErrorLog), „Próby logowania” and „Historia” – no widgets on WordPress' own dashboard.
 *
 * The project plugin is the must-use plugin with `Core Role: project` in its header
 * (or, for older projects, the one whose name starts with the `project_plugin_prefix`).
 *
 * Filters:
 *  - `core/dashboard/capability` (string)          – who sees the widget, default "manage_options"
 *  - `core/dashboard/packages` (Package[])          – cards shown in the widget; add-ons append their own
 *  - `core/dashboard/project_plugin_prefix` (string) – fallback name prefix of the project plugin, default "_THEME"
 */
final class DashboardWidget implements Module
{
    private const WIDGET_ID = 'core_dashboard';

    /** „Próby logowania” – Logowanie → Limit prób (Addons\Login\Limit::renderWidget) */
    public const LOGINS_ID = 'core_login_attempts';

    /** the same, all the attempts kept – Settings → _Core → Logowanie (Addons\Login\Login::renderTab) */
    public const LOGINS_ALL_ID = 'core_login_attempts_all';

    /** „Historia” – the add-on Historia (Addons\History\History::renderWidget) */
    public const HISTORY_ID = 'core_history';

    /** _Core's repository – its newest tag is the newest version (coreBehind) */
    public const CORE_REPO = 'git@github.com:kwiatkowski/plugin_core.git';

    private const CORE_LATEST = 'core_latest_version';

    /** „Błędy” – only on „Pulpit” (renderErrors), administrators */
    public const ERRORS_ID = 'core_errors';

    /** „Maile” – only on „Pulpit” (renderMails), administrators */
    public const MAILS_ID = 'core_mails';

    /** „Pulpit” – the same widgets as fixed columns, a page of its own (Kokpit stays as it is) */
    public const DESK = 'core-desk';

    public function id(): string
    {
        return 'dashboard';
    }

    public function boot(): void
    {
        add_action('admin_enqueue_scripts', [$this, 'enqueueAssets']);
        add_action('wp_ajax_core_widget', [$this, 'ajaxWidget']);
        add_action('wp_ajax_core_errors_mark', [$this, 'ajaxMark']);
        add_action('admin_menu', [$this, 'deskMenu']);
        ErrorLog::boot();
        MailLog::boot();
        add_filter('submenu_file', [$this, 'deskCurrent']);
        add_action('admin_head', [$this, 'deskMenuColour']);
        add_filter('login_redirect', [$this, 'deskAfterLogin'], 20, 3);
    }

    /** the page hook of „Pulpit” – its scripts and styles as on Kokpit */
    public static function deskHook(): string
    {
        return 'dashboard_page_' . self::DESK;
    }

    /** the address of „Pulpit” */
    public static function deskUrl(): string
    {
        return admin_url('index.php?page=' . self::DESK);
    }

    /**
     * „Pulpit” the first under Kokpit – WordPress sends Kokpit's own link to its first item, so Kokpit opens it; the
     * dashboard of widgets is the second
     */
    public function deskMenu(): void
    {
        if (!$this->deskWidgets()) {
            return;
        }

        add_submenu_page('index.php', __('Pulpit', 'core'), __('Pulpit', 'core'), (string) apply_filters('core/dashboard/capability', 'read'), self::DESK, [$this, 'renderDesk'], 0);

        // WordPress' own dashboard (its item reads „Home” / „Strona główna”) under its old name – „Kokpit”, beside „Pulpit”
        global $submenu;

        foreach ($submenu['index.php'] ?? [] as $key => $item) {
            if (($item[2] ?? '') === 'index.php') {
                $submenu['index.php'][$key][0] = __('Kokpit', 'core');
            }
        }

        // and the site itself – „Strona główna” right after them
        $items = [];

        foreach ($submenu['index.php'] ?? [] as $item) {
            $items[] = $item;

            if (($item[2] ?? '') === 'index.php') {
                $items[] = [__('Strona główna', 'core'), 'read', home_url('/')];
            }
        }

        $submenu['index.php'] = $items;
    }

    /** Kokpit (it opens „Pulpit”) in _Core's green in the menu – while not open nor under the pointer, WordPress' own then */
    public function deskMenuColour(): void
    {
        if (!$this->deskWidgets()) {
            return;
        }

        $off = '#adminmenu #menu-dashboard:not(.wp-has-current-submenu):not(:hover) > a';

        echo '<style>' . $off . ',' . $off . ' .wp-menu-image,' . $off . ' .wp-menu-image::before{color:#94ab4c}</style>' . "\n";
    }

    /** on „Pulpit” its item under Kokpit marked as the current one (WordPress doesn't mark a page under index.php itself) */
    public function deskCurrent(?string $file): ?string
    {
        global $plugin_page;

        return $plugin_page === self::DESK ? self::DESK : $file;
    }

    /** after logging in to the panel's start – „Pulpit”; a page asked for (redirect_to) – that one */
    public function deskAfterLogin(string $to, string $requested, $user): string
    {
        if (!$user instanceof \WP_User || !user_can($user, (string) apply_filters('core/dashboard/capability', 'read'))) {
            return $to;
        }

        $start = [admin_url(), admin_url('index.php'), untrailingslashit(admin_url())];

        return in_array($to, $start, true) && ($requested === '' || in_array($requested, $start, true)) ? self::deskUrl() : $to;
    }

    /** @return array<string, array{0: string, 1: callable}> the widgets switched on: id => [title, what draws it] */
    private function deskWidgets(): array
    {
        $login = Plugin::instance()->module('login');
        $limit = $login instanceof \Core\Addons\Login\Login ? $login->limit() : null;
        $history = Plugin::instance()->module('history');
        $widgets = [];

        $widgets[self::WIDGET_ID] = [__('Serwis', 'core'), [$this, 'render']];

        if (current_user_can('manage_options')) {
            $widgets[self::ERRORS_ID] = [__('Błędy', 'core'), [$this, 'renderErrors']];
        }

        if ($limit) {
            $widgets[self::LOGINS_ID] = [__('Próby logowania', 'core'), [$limit, 'renderWidget']];
        }

        if (current_user_can('manage_options')) {
            $widgets[self::MAILS_ID] = [__('Maile', 'core'), [$this, 'renderMails']];
        }

        if ($history instanceof \Core\Addons\History\History) {
            $widgets[self::HISTORY_ID] = [__('Historia', 'core'), [$history, 'renderWidget']];
        }

        return $widgets;
    }

    /** „Błędy”: 404, PHP, the mails – today, 7 days, the list (ErrorLog); the cron's late jobs */
    public function renderErrors($page = 1, $kind = 'all', $mark = ''): void
    {
        $kind = in_array($kind, ['all', ...ErrorLog::KINDS], true) ? $kind : 'all';
        $pickedMark = in_array($mark, [...ErrorLog::MARKS, 'any', 'none'], true) ? $mark : '';
        $errors = ErrorLog::overview(is_int($page) ? $page : 1, $kind, $pickedMark);
        $cron = ErrorLog::cronLate();

        include Plugin::instance()->path('views/dashboard-errors.php');
    }

    /** „Maile”: sent and failed – 7 and 30 days, the 7 days' chart, the list (MailLog) */
    public function renderMails($page = 1, $kind = 'all', $day = ''): void
    {
        $kind = in_array($kind, MailLog::KINDS, true) ? $kind : 'all';
        $pickedDay = is_string($day) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) ? $day : '';
        $mails = MailLog::overview(is_int($page) ? $page : 1, $kind, $pickedDay);

        include Plugin::instance()->path('views/dashboard-mails.php');
    }

    /**
     * a tile's buttons in its header – where its settings are (administrators); „Informacje o serwisie” also the
     * updates while something is behind
     *
     * @return list<array{0: string, 1: string, 2: string, 3: bool}> [url, dashicon, label, primary]
     */
    private function deskActions(string $id): array
    {
        $settings = Plugin::instance()->module('settings') !== null && current_user_can(SettingsPage::capability());
        $admin = $settings && current_user_can('manage_options');
        $actions = [];

        if ($id === self::WIDGET_ID) {
            $updates = $this->updates();

            if (!$updates['composer'] && $updates['url'] && ($updates['core']['status'] === 'outdated' || $updates['plugins']['status'] === 'outdated')) {
                $actions[] = [$updates['url'], 'update', __('Aktualizacje', 'core'), true];
            }

            if ($settings) {
                $actions[] = [SettingsPage::url(), 'admin-generic', CORE_NAME, false];
            }
        } elseif ($id === self::LOGINS_ID && $admin) {
            $actions[] = [SettingsPage::url('login') . '#core_login_attempts_all', 'lock', __('Logowanie', 'core'), false];
        } elseif ($id === self::HISTORY_ID && $admin) {
            $actions[] = [SettingsPage::url('history'), 'backup', __('Historia', 'core'), false];
        }

        return $actions;
    }

    /**
     * „Pulpit”: the widgets as columns – the same markup as on Kokpit (a postbox: the header, the inside), so their
     * styles and scripts work as there; no folding, no moving (no postbox.js, no buttons)
     */
    public function renderDesk(): void
    {
        echo '<div class="wrap core-desk"><div class="core-desk__head"><h1>' . esc_html__('Pulpit', 'core') . '</h1>';

        // the columns and the tiles' order – this browser's own (assets/js/desk.js shows it)
        echo '<div class="core-desk__layout" hidden><span class="core-desk__layout-label">' . esc_html__('Kolumny', 'core') . '</span>';

        foreach ([0 => __('Auto', 'core'), 2 => '2', 3 => '3', 4 => '4'] as $cols => $label) {
            printf('<button type="button" class="core-chip" data-core-cols="%d" aria-pressed="false"%s>%s</button>', $cols, $cols ? '' : ' title="' . esc_attr__('Układ zależny od szerokości ekranu', 'core') . '"', esc_html($label));
        }

        printf(
            '<button type="button" class="core-chip core-desk__arrange" data-core-arrange aria-pressed="false" data-label="%1$s" data-done="%2$s"><span class="dashicons dashicons-move" aria-hidden="true"></span><span class="core-desk__arrange-name">%1$s</span></button>',
            esc_attr__('Ułóż kafle', 'core'),
            esc_attr__('Gotowe', 'core')
        );
        printf('<button type="button" class="core-desk__reset" data-core-reset title="%1$s">%2$s</button>', esc_attr__('Kolejność kafli jak na początku – dla tej liczby kolumn', 'core'), esc_html__('Przywróć', 'core'));
        echo '</div></div><div class="core-desk__grid">';

        foreach ($this->deskWidgets() as $id => [$title, $draw]) {
            echo '<div id="' . esc_attr($id) . '" class="postbox core-desk__tile">';
            echo '<div class="postbox-header"><h2 class="hndle">' . esc_html($title) . '</h2>';

            if ($actions = $this->deskActions($id)) {
                echo '<div class="core-desk__actions">';

                foreach ($actions as [$url, $icon, $label, $primary]) {
                    printf(
                        '<a class="core-desk__action%s" href="%s"><span class="dashicons dashicons-%s" aria-hidden="true"></span>%s</a>',
                        $primary ? ' core-desk__action--primary' : '',
                        esc_url($url),
                        esc_attr($icon),
                        esc_html($label)
                    );
                }

                echo '</div>';
            }

            // „Ułóż kafle”: the tile moved between the columns and within its own (assets/js/desk.js)
            echo '<div class="core-desk__move">';

            foreach (['left' => [__('W lewo', 'core'), 'arrow-left-alt2'], 'up' => [__('W górę', 'core'), 'arrow-up-alt2'], 'down' => [__('W dół', 'core'), 'arrow-down-alt2'], 'right' => [__('W prawo', 'core'), 'arrow-right-alt2']] as $way => [$label, $icon]) {
                printf('<button type="button" class="core-desk__action" data-core-move="%1$s" title="%2$s" aria-label="%2$s"><span class="dashicons dashicons-%3$s" aria-hidden="true"></span></button>', esc_attr($way), esc_attr($label), esc_attr($icon));
            }

            echo '</div>';
            echo '</div>';
            echo '<div class="inside">';
            $draw();
            echo '</div></div>';
        }

        echo '</div></div>';
    }

    /**
     * The newest _Core, when this site's is older – else ''. The repository's tags (`git ls-remote`, the server's SSH
     * key; filter `core/dashboard/core_repo`), asked once in 6 hours; no answer – not asked again for an hour,
     * nothing shown.
     */
    public static function coreBehind(): string
    {
        [$latest, $hash] = self::coreNewest();

        if ($latest === '') {
            return '';
        }

        // the version is the date (2026.12.04) – the day's later changes have the same one: then the commit tells
        $mine = implode('.', array_slice(explode('.', CORE_VERSION), 0, 3));
        $order = version_compare($mine, $latest);

        if ($order === 0) {
            $head = self::coreHead();

            return $head !== '' && $hash !== '' && $head !== $hash ? $latest : '';
        }

        return $order < 0 ? $latest : '';
    }

    /** the repository's newest _Core version, '' – not known (no git, no access) */
    public static function coreLatest(): string
    {
        return self::coreNewest()[0];
    }

    /** @return array{0: string, 1: string} the newest tag and its commit, cached */
    private static function coreNewest(): array
    {
        // kept with the commit _Core was at then: an update since (also to a tag moved the same day) – asked again,
        // not „newer” from the old answer for hours
        $cached = get_transient(self::CORE_LATEST);
        $head = self::coreHead();
        $parts = is_string($cached) ? explode('|', $cached) : [];

        if (count($parts) !== 3 || $parts[2] !== $head) {
            [$tag, $hash] = self::newestTag((string) apply_filters('core/dashboard/core_repo', self::CORE_REPO));
            $parts = [$tag, $hash, $head];
            set_transient(self::CORE_LATEST, implode('|', $parts), $tag !== '' ? 6 * HOUR_IN_SECONDS : HOUR_IN_SECONDS);
        }

        [$tag, $hash] = $parts;

        return [$tag, $hash];
    }

    /** the commit this _Core is at – composer installs it as a clone; '' – not a clone */
    private static function coreHead(): string
    {
        $git = Plugin::instance()->path('.git');
        $head = is_file($git . '/HEAD') ? trim((string) file_get_contents($git . '/HEAD')) : '';

        if (str_starts_with($head, 'ref: ')) {
            $ref = substr($head, 5);
            $head = is_file($git . '/' . $ref) ? trim((string) file_get_contents($git . '/' . $ref)) : '';
        }

        return preg_match('/^[0-9a-f]{40}$/', $head) ? $head : '';
    }

    /**
     * The newest version tag (2026.12.04) of a git repository and its commit; ['', ''] – no git, no access, no tags.
     * The tags with a fourth number (2026.12.04.6) were before the versions became the date alone – not counted.
     *
     * @return array{0: string, 1: string}
     */
    private static function newestTag(string $repo): array
    {
        if ($repo === '' || !function_exists('proc_open')) {
            return ['', ''];
        }

        $process = @proc_open(
            ['git', 'ls-remote', '--tags', '--refs', $repo],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            sys_get_temp_dir(),
            ['GIT_SSH_COMMAND' => 'ssh -o BatchMode=yes -o ConnectTimeout=5 -o StrictHostKeyChecking=accept-new', 'GIT_TERMINAL_PROMPT' => '0', 'HOME' => (string) (getenv('HOME') ?: (function_exists('posix_getpwuid') ? (posix_getpwuid(posix_geteuid())['dir'] ?? '') : '')), 'PATH' => (string) (getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin')]
        );

        if (!is_resource($process)) {
            return ['', ''];
        }

        stream_set_timeout($pipes[1], 10);
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        preg_match_all('#^([0-9a-f]{40})\s+refs/tags/v?(\d{4}\.\d{2}\.\d{2})$#m', $output, $match, PREG_SET_ORDER);
        usort($match, static fn (array $a, array $b): int => version_compare($a[2], $b[2]));
        $newest = end($match);

        return $newest ? [$newest[2], $newest[1]] : ['', ''];
    }

    public function enqueueAssets(string $hook): void
    {
        // the dashboard – and Settings → _Core (all its tabs are on one page, switched without reloading: Logowanie's tab
        // shows all the attempts, Addons\Login\Login::renderTab)
        $loginTab = $hook === 'settings_page_' . \Core\Modules\Settings\SettingsPage::SLUG;

        if ($hook !== self::deskHook() && !$loginTab) {
            return;
        }

        // the shared pager (assets/css/pager.css)
        wp_register_style('core-pager', \Core\Plugin::instance()->url('assets/css/pager.css'), [], \Core\Plugin::instance()->assetVersion('assets/css/pager.css'));
        // the shared chips (assets/css/chips.css)
        wp_register_style('core-chips', \Core\Plugin::instance()->url('assets/css/chips.css'), [], \Core\Plugin::instance()->assetVersion('assets/css/chips.css'));
        // the shared day divider (assets/css/day.css)
        wp_register_style('core-day', \Core\Plugin::instance()->url('assets/css/day.css'), [], \Core\Plugin::instance()->assetVersion('assets/css/day.css'));
        // the shared dropdown (assets/css/dropdown.css)
        wp_register_style('core-dropdown', \Core\Plugin::instance()->url('assets/css/dropdown.css'), [], \Core\Plugin::instance()->assetVersion('assets/css/dropdown.css'));
        // the shared flag button (assets/css/flag.css) – „Błędy”
        wp_register_style('core-flag', \Core\Plugin::instance()->url('assets/css/flag.css'), [], \Core\Plugin::instance()->assetVersion('assets/css/flag.css'));
        wp_enqueue_style('core-dashboard', Plugin::instance()->url('assets/css/dashboard.css'), ['core-pager', 'core-chips', 'core-day', 'core-dropdown', 'core-flag'], Plugin::instance()->assetVersion('assets/css/dashboard.css'));

        // „Informacje o serwisie” and „Próby logowania” asked again every 30 s – „Historia” has its own (history.js)
        wp_enqueue_script('core-dashboard', Plugin::instance()->url('assets/js/dashboard.js'), [], Plugin::instance()->assetVersion('assets/js/dashboard.js'), true);
        // „Pulpit”: the columns and the order chosen in this browser
        if ($hook === self::deskHook()) {
            wp_enqueue_script('core-desk', Plugin::instance()->url('assets/js/desk.js'), [], Plugin::instance()->assetVersion('assets/js/desk.js'), true);
        }

        wp_localize_script('core-dashboard', 'coreDashboard', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('core_widget'),
            'poll' => 10,
            'marks' => ['ok' => __('OK', 'core'), 'suspicious' => __('Podejrzane', 'core'), 'unclear' => __('Do wyjaśnienia', 'core')],
            'markError' => __('Nie udało się oznaczyć błędu.', 'core'),
            'widgets' => ['info' => self::WIDGET_ID, 'logins' => self::LOGINS_ID, 'logins_all' => self::LOGINS_ALL_ID, 'errors' => self::ERRORS_ID, 'mails' => self::MAILS_ID],
        ]);
    }

    /** a widget's inside drawn again – the dashboard's script swaps it in when it changed */
    /**
     * a tile's inside drawn again – the page's script swaps in what changed. One tile (a click: a page, a filter) or
     * several in one request (widget=batch, the refresh every 10 s): one WordPress start instead of one per tile.
     */
    public function ajaxWidget(): void
    {
        if (!check_ajax_referer('core_widget', '_wpnonce', false) || !current_user_can(apply_filters('core/dashboard/capability', 'read'))) {
            wp_send_json_error(null, 403);
        }

        $id = sanitize_key((string) ($_POST['widget'] ?? ''));

        if ($id === 'batch') {
            $out = [];
            $states = is_array($_POST['state'] ?? null) ? wp_unslash($_POST['state']) : [];

            foreach ((array) ($_POST['widgets'] ?? []) as $key) {
                $key = sanitize_key((string) $key);
                $html = $this->drawTile($key, is_array($states[$key] ?? null) ? $states[$key] : []);

                if ($html !== null) {
                    $out[$key] = $html;
                }
            }

            wp_send_json_success(['html' => $out]);
        }

        $html = $this->drawTile($id, wp_unslash($_POST));

        if ($html === null) {
            wp_send_json_error(null, 404);
        }

        wp_send_json_success(['html' => $html]);
    }

    /** AJAX: „Błędy” – an error marked (ok, suspicious, unclear) or its mark taken off – administrators */
    public function ajaxMark(): void
    {
        if (!check_ajax_referer('core_widget', '_wpnonce', false) || !current_user_can('manage_options')) {
            wp_send_json_error(null, 403);
        }

        $done = ErrorLog::setMark((int) ($_POST['id'] ?? 0), sanitize_key((string) wp_unslash($_POST['mark'] ?? '')));

        $done ? wp_send_json_success() : wp_send_json_error(null, 400);
    }

    /** @param array<string, mixed> $state page, kind, day, who – null: no such tile */
    private function drawTile(string $id, array $state): ?string
    {
        $login = Plugin::instance()->module('login');
        $limit = $login instanceof \Core\Addons\Login\Login ? $login->limit() : null;
        $page = max(1, (int) ($state['page'] ?? 1));
        $kind = sanitize_key((string) ($state['kind'] ?? 'all'));
        $day = sanitize_text_field((string) ($state['day'] ?? ''));
        $who = sanitize_user((string) ($state['who'] ?? ''));

        ob_start();

        if ($id === 'info') {
            $this->render();
        } elseif ($id === 'errors' && current_user_can('manage_options')) {
            $this->renderErrors($page, $kind, sanitize_key((string) ($state['mark'] ?? '')));
        } elseif ($id === 'mails' && current_user_can('manage_options')) {
            $this->renderMails($page, $kind, $day);
        } elseif (($id === 'logins' || $id === 'logins_all') && $limit) {
            $limit->renderWidget($page, $kind, $day, $who, $id === 'logins_all' ? 'all' : 'week');
        } else {
            ob_end_clean();

            return null;
        }

        return (string) ob_get_clean();
    }

    public function render(): void
    {
        $packages = apply_filters('core/dashboard/packages', $this->packages());
        $environment = $this->environment();
        $updates = $this->updates();
        $users = $this->users();
        $modules = $this->modules();
        $addons = $this->addons();
        $content = ContentStats::collect($users['online'] ?? null);
        $settings = Plugin::instance()->module('settings') !== null && current_user_can(SettingsPage::capability());
        // the domain, not the site title – this environment address tells which copy it is
        $site = (string) wp_parse_url(home_url(), PHP_URL_HOST);

        include Plugin::instance()->path('views/dashboard-widget.php');
    }

    /** @return Package[] */
    private function packages(): array
    {
        $packages = [Package::fromTheme(wp_get_theme(), __('Motyw', 'core'))];

        $projectPlugin = $this->projectPluginFile();

        if ($projectPlugin && ($package = Package::fromPluginFile($projectPlugin, __('Plugin projektu', 'core'), 'dashicons-admin-generic'))) {
            $packages[] = $package;
        }

        if ($package = Package::fromPluginFile(CORE_FILE, __('Rdzeń', 'core'), 'dashicons-superhero-alt')) {
            $packages[] = $package;
        }

        return $packages;
    }

    /** Main file of the project plugin – header `Core Role: project`, or the legacy name prefix. */
    public function projectPluginFile(): ?string
    {
        return \Core\Support\Project::file();
    }

    /**
     * The core modules with their own tab – Ustawienia ogólne and Raport – as chips like the add-ons.
     *
     * @return list<array{name: string, state: string, status: string, url: string}>
     */
    private function modules(): array
    {
        $core = Plugin::instance();
        $modules = [];

        $general = $core->module(SettingsPage::GENERAL);

        if ($general instanceof GeneralSettings) {
            $modules[] = [
                'id' => SettingsPage::GENERAL,
                'name' => __('Ustawienia ogólne', 'core'),
                'state' => 'on',
                'status' => __('działa', 'core'),
                'url' => SettingsPage::url(SettingsPage::GENERAL),
            ];
        }

        $report = $core->module('report');

        if ($report instanceof SiteReport) {
            [$state, $status] = match (true) {
                !$report->production() => ['idle', __('wyłączony – raport wysyła tylko produkcja', 'core')],
                !$report->configured() => ['off', __('wyłączony – brak PROJECTS_REPORT_TOKEN', 'core')],
                !$report->enabled() => ['idle', __('skonfigurowany – raportuje tylko produkcja', 'core')],
                default => ['on', __('działa', 'core')],
            };
            $modules[] = ['id' => 'report', 'name' => __('Raport', 'core'), 'state' => $state, 'status' => $status, 'url' => SettingsPage::url('report')];
        }

        return $modules;
    }

    /**
     * The add-ons switched on – modules that describe themselves (Contracts\Describes) – with their state and where
     * their settings are.
     *
     * @return list<array{name: string, state: string, status: string, url: string}>
     */
    private function addons(): array
    {
        $addons = [];

        foreach (Plugin::instance()->modules() as $id => $module) {
            // the parts switched in Ustawienia ogólne → Funkcje (Pola strony, Wygląd maili …) – inside its chip, not their own
            if (!$module instanceof Describes || in_array((string) $id, [...GeneralSettings::PARTS, 'hardening', 'update'], true)) {
                continue;
            }

            [$state, $status] = $module->state();
            $addons[] = [
                'id' => (string) $id,
                'name' => $module->name(),
                'state' => $state,
                'status' => $status,
                'url' => SettingsPage::hasTab($module) ? SettingsPage::url((string) $id) : SettingsPage::url() . '#core-' . $id,
            ];
        }

        return $addons;
    }

    /** @return array{total: int, online: int}|null – null when the `users` module is switched off */
    private function users(): ?array
    {
        $activity = Plugin::instance()->module('users');

        if (!$activity instanceof UserActivity) {
            return null;
        }

        return ['total' => $activity->total(), 'online' => $activity->online()];
    }

    /** @return array{key: string, label: string, wordpress: string, php: string} */
    private function environment(): array
    {
        $key = defined('WP_ENV') ? (string) WP_ENV : wp_get_environment_type();

        $labels = [
            'production' => __('Produkcja', 'core'),
            'staging' => __('Staging', 'core'),
            'development' => __('Development', 'core'),
            'local' => __('Lokalnie', 'core'),
        ];

        return [
            'key' => sanitize_html_class($key),
            'label' => $labels[$key] ?? ucfirst($key),
            'wordpress' => get_bloginfo('version'),
            'php' => PHP_VERSION,
        ];
    }

    /**
     * Update status from what WordPress already cached (update_core / update_plugins transients,
     * refreshed by WP-Cron) – no remote requests while the dashboard renders.
     *
     * @return array{
     *     core: array{status: string, label: string},
     *     plugins: array{status: string, label: string, names: string[], installed: int},
     *     url: string,
     *     composer: bool
     * }
     */
    /**
     * WordPress itself: current / outdated (with the newest version) / unknown – from WordPress' cached check (the widget,
     * Raport's tab)
     *
     * @return array{status: string, label: string}
     */
    public static function coreUpdate(): array
    {
        $core = get_site_transient('update_core');
        $offer = $core->updates[0] ?? null;

        // WordPress' own check is remembered for hours – a newer WordPress put in since (composer) isn't an update any more
        if ($offer && $offer->response === 'upgrade' && version_compare(get_bloginfo('version'), (string) $offer->current, '>=')) {
            $offer->response = 'latest';
        }

        if ($offer && $offer->response === 'upgrade') {
            /* translators: %s: newest WordPress version */
            $coreUpdate = ['status' => 'outdated', 'label' => sprintf(__('dostępna wersja %s', 'core'), $offer->current)];
        } elseif ($offer && $offer->response === 'latest') {
            $coreUpdate = ['status' => 'current', 'label' => __('najnowsza wersja', 'core')];
        } else {
            $coreUpdate = ['status' => 'unknown', 'label' => __('brak danych o aktualizacjach', 'core')];
        }

        return $coreUpdate;
    }

    private function updates(): array
    {
        $coreUpdate = self::coreUpdate();
        $pluginsTransient = get_site_transient('update_plugins');
        $pending = $pluginsTransient && !empty($pluginsTransient->response) ? (array) $pluginsTransient->response : [];
        $installed = function_exists('get_plugins') ? get_plugins() : [];
        $names = [];

        // the same for plugins: what was waiting at the last check but is installed by now (composer install,
        // an update elsewhere) – compared with the versions on disk, live
        $pending = array_filter($pending, static fn ($update, string $file): bool => !isset($installed[$file])
            || version_compare((string) ($installed[$file]['Version'] ?? '0'), (string) ($update->new_version ?? '0'), '<'), ARRAY_FILTER_USE_BOTH);

        foreach ($pending as $file => $update) {
            $names[] = ($installed[$file]['Name'] ?? $file) . ' → ' . ($update->new_version ?? '?');
        }

        $count = count($pending);

        if (!$pluginsTransient) {
            $pluginUpdate = ['status' => 'unknown', 'label' => __('brak danych o aktualizacjach', 'core')];
        } elseif ($count === 0) {
            $pluginUpdate = ['status' => 'current', 'label' => __('wszystkie aktualne', 'core')];
        } else {
            $pluginUpdate = ['status' => 'outdated', 'label' => $this->pluginsLabel($count)];
        }

        $pluginUpdate['names'] = $names;
        $pluginUpdate['installed'] = count($installed);
        $pluginUpdate['forced'] = self::forcedCount();

        return [
            'core' => $coreUpdate,
            'plugins' => $pluginUpdate,
            'url' => current_user_can('update_core') || current_user_can('update_plugins') ? admin_url('update-core.php') : '',
            'composer' => defined('DISALLOW_FILE_MODS') && DISALLOW_FILE_MODS,
        ];
    }

    /**
     * The must-use plugins – as many as Wtyczki → Wymuszone lists: the files in mu-plugins/ and the folders Bedrock's
     * autoloader loads (without those switched off in .env, MU_PLUGINS_OFF).
     */
    private static function forcedCount(): int
    {
        $files = function_exists('get_mu_plugins') ? count(get_mu_plugins()) : 0;
        $cache = get_option('bedrock_autoloader');
        $folders = is_array($cache) && isset($cache['plugins']) && is_array($cache['plugins']) ? array_keys($cache['plugins']) : [];

        return $files + count((array) apply_filters('bedrock_autoloader_load_plugins', $folders, $cache['plugins'] ?? []));
    }

    /** "1 wymaga", "2 wymagają", "5 wymaga" aktualizacji – Polish plural forms. */
    private function pluginsLabel(int $count): string
    {
        $lastTwo = $count % 100;
        $last = $count % 10;

        if ($count === 1) {
            return __('1 wymaga aktualizacji', 'core');
        }

        if ($last >= 2 && $last <= 4 && ($lastTwo < 12 || $lastTwo > 14)) {
            /* translators: %d: number of plugins (2–4, 22–24 …) */
            return sprintf(__('%d wymagają aktualizacji', 'core'), $count);
        }

        /* translators: %d: number of plugins (5+, 11–14 …) */
        return sprintf(__('%d wymaga aktualizacji', 'core'), $count);
    }
}
