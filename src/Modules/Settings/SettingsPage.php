<?php

namespace MKCore\Modules\Settings;

use MKCore\Contracts\Configurable;
use MKCore\Contracts\Describes;
use MKCore\Contracts\Module;
use MKCore\Modules\Dashboard\DashboardWidget;
use MKCore\Modules\Environment\EnvSwitcher;
use MKCore\Modules\General\GeneralSettings;
use MKCore\Modules\Report\Hardening;
use MKCore\Modules\Report\SiteReport;
use MKCore\Modules\Update\SiteUpdate;
use MKCore\Plugin;
use MKCore\Support\Addons;
use MKCore\Support\Settings;
use MKCore\Support\Transfer;

/**
 * Settings → MK Core, in tabs:
 *  - Przegląd – what the plugin does and how this site has it set: every module with its state and every setting it
 *    reads, read-only, with where each comes from (.env, a constant, a filter, the panel, found on the server, the
 *    default); secrets (the Slack webhook, the report's token) only partly. On top: the add-ons (addons/*) switched
 *    on and off; CORE_ADDONS in .env locks the choice
 *  - one tab for every add-on (with its icon) – greyed out and not clickable while the add-on is off – and for every
 *    other module with fields (Contracts\Configurable) or its own part (renderTab); a field set in .env is locked
 *
 * Filter `mk_core/settings/capability` (string) – who sees the page, default "manage_options".
 */
final class SettingsPage implements Module
{
    public const SLUG = 'mk-core';

    /** the tab the page opens on – Przegląd */
    public const HOME = 'overview';

    /** Ustawienia ogólne – the second tab, the global settings */
    public const GENERAL = 'general';

    public function id(): string
    {
        return 'settings';
    }

    public function boot(): void
    {
        add_action('admin_menu', [$this, 'menu']);
        add_action('admin_enqueue_scripts', [$this, 'enqueueAssets']);
        add_action('admin_post_mk_core_save', [$this, 'save']);
        add_action('wp_ajax_mk_core_addons', [$this, 'saveAddons']);
        add_action('wp_ajax_mk_core_save_module', [$this, 'saveModule']);
        add_action('wp_ajax_mk_core_run', [$this, 'run']);

        // „Synchronizacja”: a code to copy and paste, other environments (Support\Transfer)
        add_action('wp_ajax_mk_core_code', [$this, 'exportCode']);
        add_action('wp_ajax_mk_core_import', [$this, 'importCode']);
        add_action('wp_ajax_mk_core_push', [$this, 'push']);
        add_action('wp_ajax_mk_core_pull', [$this, 'pull']);
        add_action('wp_ajax_mk_core_sync', [Transfer::class, 'serve']);
        add_action('wp_ajax_nopriv_mk_core_sync', [Transfer::class, 'serve']);
    }

    /** the scope of a „Synchronizacja” call – after the rights and the nonce */
    private static function transferScope(): string
    {
        if (!current_user_can(self::capability()) || !check_ajax_referer('mk_core_transfer', '_wpnonce', false)) {
            wp_send_json_error(['message' => __('Brak uprawnień.', 'mk-core')], 403);
        }

        $scope = sanitize_key((string) ($_POST['scope'] ?? ''));

        if (!Transfer::valid($scope)) {
            wp_send_json_error(['message' => __('Nieznany zakres.', 'mk-core')], 400);
        }

        return $scope;
    }

    /** the scope's settings as a code to copy */
    public function exportCode(): void
    {
        wp_send_json_success(['code' => Transfer::encode(Transfer::export(self::transferScope()))]);
    }

    /**
     * A pasted code. On Przegląd the code decides what it covers (one tab's code changes only that tab – it mustn't
     * clear the others); on a tab only that tab is taken – a code of another tab is refused.
     */
    public function importCode(): void
    {
        $scope = self::transferScope();

        try {
            $data = Transfer::decode((string) wp_unslash($_POST['payload'] ?? ''));
            $from = sanitize_key((string) ($data['scope'] ?? 'all'));

            if ($scope === 'all') {
                $scope = Transfer::valid($from) ? $from : 'all';
            } elseif ($from !== 'all' && $from !== $scope) {
                /* translators: 1: the code's tab, 2: this tab */
                throw new \RuntimeException(sprintf(__('To kod zakładki „%1$s”, a nie „%2$s” – wklej go tam albo wybierz zakres „Całość”.', 'mk-core'), $from, $scope));
            } elseif (!array_key_exists($scope, (array) ($data['modules'] ?? [])) && $from === 'all') {
                throw new \RuntimeException(__('W tym kodzie nie ma ustawień tej zakładki.', 'mk-core'));
            }

            wp_send_json_success(['imported' => Transfer::import($data, $scope)]);
        } catch (\RuntimeException $e) {
            wp_send_json_error(['message' => $e->getMessage()], 400);
        }
    }

    /** this site's settings to one or more environments – each answers on its own */
    public function push(): void
    {
        $scope = self::transferScope();
        $export = Transfer::export($scope);
        $sent = [];
        $failed = [];

        foreach (array_filter(array_map('sanitize_key', explode(',', (string) ($_POST['envs'] ?? '')))) as $env) {
            try {
                Transfer::call($env, 'import', $scope, $export);
                $sent[] = $env;
            } catch (\RuntimeException $e) {
                $failed[] = $env . ': ' . $e->getMessage();
            }
        }

        $message = $sent ? sprintf(__('Wyeksportowano na: %s.', 'mk-core'), implode(', ', $sent)) : '';

        if ($failed) {
            $message = trim($message . ' ' . sprintf(__('Nie udało się – %s', 'mk-core'), implode('; ', $failed)));
        }

        wp_send_json_success(['ok' => !$failed, 'message' => $message]);
    }

    /** another environment's settings here */
    public function pull(): void
    {
        $scope = self::transferScope();

        try {
            $data = Transfer::call(sanitize_key((string) ($_POST['env'] ?? '')), 'export', $scope);
            wp_send_json_success(['imported' => Transfer::import($data, $scope)]);
        } catch (\RuntimeException $e) {
            wp_send_json_error(['message' => $e->getMessage()], 400);
        }
    }

    /**
     * A command's ▶ in the panel (assets/js/settings.js): the same as the command, run by WordPress for an administrator –
     * slack-test (wp slack-test), report (wp projects-report), resolve-forms (wp projects-report --resolve-forms).
     */
    public function run(): void
    {
        if (!current_user_can(self::capability()) || !check_ajax_referer('mk_core_run', '_wpnonce', false)) {
            wp_send_json_error(['message' => __('Brak uprawnień.', 'mk-core')], 403);
        }

        $report = Plugin::instance()->module('report');

        $op = sanitize_key((string) ($_POST['op'] ?? ''));

        switch ($op) {
            case 'slack-test':
                $sent = \MKCore\Modules\Forms\ContactFormSlack::test();
                $sent === true
                    ? wp_send_json_success(['message' => __('Przykładowa wiadomość wysłana na Slacka.', 'mk-core')])
                    : wp_send_json_error(['message' => $sent], 502);
                break;

            case 'report':
                if (!$report instanceof \MKCore\Modules\Report\SiteReport || !$report->enabled()) {
                    wp_send_json_error(['message' => __('Ta strona nie raportuje – tylko produkcja z PROJECTS_REPORT_TOKEN.', 'mk-core')], 400);
                }

                $answer = $report->send();
                is_wp_error($answer)
                    ? wp_send_json_error(['message' => $answer->get_error_message()], 502)
                    : wp_send_json_success(['message' => __('Wysłano raport do listy projektów.', 'mk-core'), 'sent' => sprintf(__('%s (przed chwilą)', 'mk-core'), wp_date('d.m.Y H:i'))]);
                break;

            case 'resolve-forms':
                $resolved = \MKCore\Modules\Report\Forms::resolve();

                if (is_wp_error($resolved)) {
                    wp_send_json_error(['message' => $resolved->get_error_message()], 400);
                }

                wp_send_json_success(['message' => $resolved ? __('Błędy formularzy oznaczone jako naprawione.', 'mk-core') : __('Żaden formularz nie miał błędów do oznaczenia.', 'mk-core')]);
                break;
        }

        // an add-on's own command (Historia: history-import) – it answers by itself
        do_action('mk_core/run', $op);

        wp_send_json_error(['message' => __('Nieznana komenda.', 'mk-core')], 400);
    }

    /** a module's form saved without a reload (assets/js/settings.js); answers with the values now in force */
    public function saveModule(): void
    {
        $tab = sanitize_key((string) ($_POST['tab'] ?? ''));

        if (!current_user_can(self::capability()) || !check_ajax_referer('mk_core_save_' . $tab, '_wpnonce', false)) {
            wp_send_json_error(['message' => __('Brak uprawnień.', 'mk-core')], 403);
        }

        $module = self::configurable()[$tab] ?? null;

        if ($module === null) {
            wp_send_json_error(['message' => __('Nie ma takiego modułu.', 'mk-core')], 404);
        }

        $reset = !empty($_POST['reset']);
        $all = $reset && $_POST['reset'] === 'all';

        if ($reset) {
            // „Całość” – every tab's settings; the modules' switches stay
            foreach ($all ? self::configurable() : [$module] as $each) {
                Settings::reset($each);
            }
        } else {
            try {
                Settings::save($module, (array) ($_POST['mk'] ?? []));
            } catch (\InvalidArgumentException $e) {
                wp_send_json_error(['message' => __('Nie zapisano – ', 'mk-core') . $e->getMessage()], 400);
            }
        }

        $values = [];

        foreach (array_keys(Settings::fields($module)) as $key) {
            // a number at its default goes back empty – the placeholder shows the default
            $values[$key] = Settings::shownEmpty($module, $key) ? '' : Settings::get($module, $key);
        }

        wp_send_json_success([
            'values' => $values,
            'all' => $all,
            'message' => $all ? __('Przywrócono ustawienia domyślne wszystkich zakładek.', 'mk-core') : ($reset ? __('Przywrócono ustawienia domyślne.', 'mk-core') : __('Zapisano.', 'mk-core')),
        ]);
    }

    /** a switch on Przegląd → Moduły – saved at once (assets/js/addons.js); answers with the modules now on */
    public function saveAddons(): void
    {
        if (!current_user_can(self::capability()) || !check_ajax_referer('mk_core_save_addons', '_wpnonce', false)) {
            wp_send_json_error(['message' => __('Brak uprawnień.', 'mk-core')], 403);
        }

        self::applySwitches((array) ($_POST['addons'] ?? []));

        wp_send_json_success(['enabled' => self::switchedOn()]);
    }

    /** @return string[] the core modules with a switch – booted or switched off */
    private static function coreSwitchable(): array
    {
        $plugin = Plugin::instance();
        $ids = array_keys($plugin->modules() + $plugin->switchedOff());

        return array_values(array_intersect(Addons::SWITCHES, $ids));
    }

    /** @param array<int, mixed> $ids the switches on, from the form */
    private static function applySwitches(array $ids): void
    {
        // Raport off production: its switch is locked (not sent) – it keeps what was saved, a synced database too
        $report = Plugin::instance()->module('report');

        if ($report instanceof SiteReport && !$report->production() && !in_array('report', Addons::off(), true)) {
            $ids[] = 'report';
        }

        Addons::switches(array_map('sanitize_key', array_map('strval', $ids)), self::coreSwitchable());
    }

    /** @return string[] every module switched on: the add-ons and the core ones */
    private static function switchedOn(): array
    {
        return array_values(array_merge(Addons::enabled(), array_diff(self::coreSwitchable(), Addons::off())));
    }

    public static function capability(): string
    {
        return (string) apply_filters('mk_core/settings/capability', 'manage_options');
    }

    public static function url(string $tab = ''): string
    {
        return admin_url('options-general.php?page=' . self::SLUG . ($tab !== '' && $tab !== self::HOME ? '&tab=' . rawurlencode($tab) : ''));
    }

    /** a module gets a tab of its own when it has fields or draws something there */
    public static function hasTab(Module $module): bool
    {
        return $module instanceof Configurable || method_exists($module, 'renderTab');
    }

    /** @return array<string, Configurable> the modules with fields, by id */
    private static function configurable(): array
    {
        return array_filter(Plugin::instance()->modules(), static fn (Module $module): bool => $module instanceof Configurable);
    }

    /** @return array<string, Module> the modules with a tab of their own, by id */
    private static function tabbed(): array
    {
        return array_filter(Plugin::instance()->modules(), [self::class, 'hasTab']);
    }

    private static function tab(): string
    {
        $tab = sanitize_key((string) ($_GET['tab'] ?? self::HOME));

        return $tab === self::HOME || isset(self::tabbed()[$tab]) ? $tab : self::HOME;
    }

    /**
     * The tabs: Przegląd, every add-on (off – disabled), then other modules with a tab (mk-core-* plugins).
     *
     * @return array<string, array{label: string, icon: string, enabled: bool, addon: bool}>
     */
    private static function tabs(): array
    {
        $tabbed = self::tabbed();
        $tabs = [self::HOME => ['label' => __('Przegląd', 'mk-core'), 'icon' => 'dashboard', 'enabled' => true, 'addon' => false]];

        // Ustawienia ogólne second – the global settings; switched off – inactive, as the others
        if (isset($tabbed[self::GENERAL]) || isset(Plugin::instance()->switchedOff()[self::GENERAL])) {
            $tabs[self::GENERAL] = ['label' => __('Ustawienia ogólne', 'mk-core'), 'icon' => 'admin-settings', 'enabled' => isset($tabbed[self::GENERAL]), 'addon' => true];
        }

        // the add-ons in the order of MAIN (not by name – a renamed one keeps its place), the rest after them
        $addons = Addons::available();
        $order = array_flip(self::MAIN);
        uksort($addons, static fn (string $a, string $b): int => [$order[$a] ?? 99, $addons[$a]['name']] <=> [$order[$b] ?? 99, $addons[$b]['name']]);

        foreach ($addons as $id => $addon) {
            $tabs[$id] = ['label' => $addon['name'], 'icon' => $addon['icon'], 'enabled' => isset($tabbed[$id]), 'addon' => true];
        }

        // the core's own tabs (at the end) – their names here; other modules: their own name. A module with a switch
        // switched off keeps its tab, inactive – as the add-ons
        $core = ['report' => [__('Raport', 'mk-core'), 'chart-bar']];
        $off = array_filter(Plugin::instance()->switchedOff(), [self::class, 'hasTab']);

        foreach (array_diff_key($tabbed + $off, $tabs) as $id => $module) {
            [$label, $icon] = $core[$id] ?? [$module instanceof Describes ? $module->name() : $id, 'admin-generic'];
            $tabs[$id] = ['label' => $label, 'icon' => $icon, 'enabled' => isset($tabbed[$id]), 'addon' => !in_array($id, Addons::REQUIRED, true)];
        }

        return $tabs;
    }

    /** the form of a tab: the add-ons (on Przegląd) or a module's fields */
    public function save(): void
    {
        $tab = sanitize_key((string) ($_POST['tab'] ?? ''));

        if (!current_user_can(self::capability()) || !check_admin_referer('mk_core_save_' . $tab)) {
            wp_die(esc_html__('Brak uprawnień.', 'mk-core'), 403);
        }

        $notice = 'saved';

        if ($tab === 'addons') {
            self::applySwitches((array) ($_POST['addons'] ?? []));

            wp_safe_redirect(add_query_arg('mk-notice', $notice, self::url('overview')) . '#mk-core-addons');
            exit;
        } elseif (($module = self::configurable()[$tab] ?? null) !== null) {
            if (isset($_POST['reset'])) {
                foreach ($_POST['reset'] === 'all' ? self::configurable() : [$module] as $each) {
                    Settings::reset($each);
                }
                $notice = 'reset';
            } else {
                try {
                    Settings::save($module, (array) ($_POST['mk'] ?? []));
                } catch (\InvalidArgumentException $e) {
                    wp_die(esc_html(__('Nie zapisano – ', 'mk-core') . $e->getMessage()), esc_html(CORE_NAME), ['response' => 400, 'back_link' => true]);
                }
            }
        }

        wp_safe_redirect(add_query_arg('mk-notice', $notice, self::url($tab)));
        exit;
    }

    public function menu(): void
    {
        add_options_page(CORE_NAME, CORE_NAME, self::capability(), self::SLUG, [$this, 'render']);
    }

    public function enqueueAssets(string $hook): void
    {
        if ($hook !== 'settings_page_' . self::SLUG) {
            return;
        }

        wp_enqueue_style('mk-core-settings', Plugin::instance()->url('assets/css/settings.css'), [], Plugin::instance()->assetVersion('assets/css/settings.css'));

        // the toast on the right – every message of the page
        wp_enqueue_script('mk-core-notice', Plugin::instance()->url('assets/js/notice.js'), [], Plugin::instance()->assetVersion('assets/js/notice.js'), true);

        // Raport: „Wyślij teraz”
        wp_enqueue_script('mk-core-report', Plugin::instance()->url('assets/js/report.js'), ['mk-core-notice'], Plugin::instance()->assetVersion('assets/js/report.js'), true);
        wp_localize_script('mk-core-report', 'mkCoreReport', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'error' => __('Nie udało się wysłać raportu.', 'mk-core'),
        ]);

        // the tabs without a reload
        wp_enqueue_script('mk-core-tabs', Plugin::instance()->url('assets/js/tabs.js'), [], Plugin::instance()->assetVersion('assets/js/tabs.js'), true);

        // „Synchronizacja” – Przegląd (everything) and every tab with fields (that module) are on the page
        {
            $envs = [];

            foreach (array_keys(Transfer::targets()) as $env) {
                $envs[$env] = strtolower(\MKCore\Modules\Environment\EnvSwitcher::ENVIRONMENTS[$env]['label'] ?? $env);
            }

            wp_enqueue_script('mk-core-transfer', Plugin::instance()->url('assets/js/transfer.js'), ['mk-core-notice'], Plugin::instance()->assetVersion('assets/js/transfer.js'), true);
            wp_localize_script('mk-core-transfer', 'mkCoreTransfer', [
                'ajaxUrl' => admin_url('admin-ajax.php'),
                'envs' => $envs,
                'error' => __('Nie udało się – spróbuj jeszcze raz.', 'mk-core'),
                /* translators: %s: environments, e.g. production, staging */
                'confirmPush' => __('Nadpisać te ustawienia na: %s?', 'mk-core'),
                /* translators: %s: environment */
                'confirmPull' => __('Zastąpić te ustawienia tutaj ustawieniami z: %s?', 'mk-core'),
                'confirmImport' => __('Zastąpić te ustawienia tutaj tymi z kodu?', 'mk-core'),
                'okImport' => __('Wczytaj', 'mk-core'),
                'okPush' => __('Eksportuj', 'mk-core'),
                'okPull' => __('Importuj', 'mk-core'),
                'copied' => __('Skopiowano kod – wklej go w ustawieniach na innym środowisku albo w innym projekcie (Synchronizacja → Importuj).', 'mk-core'),
                'copyError' => __('Nie udało się skopiować kodu.', 'mk-core'),
            ]);
        }

        // Przegląd: the module switches save at once and unlock / lock the tabs (some to save – .env locks only addons/)
        if (self::coreSwitchable() || Addons::fromEnv() === null) {
            wp_enqueue_script('mk-core-addons', Plugin::instance()->url('assets/js/addons.js'), ['mk-core-notice'], Plugin::instance()->assetVersion('assets/js/addons.js'), true);
            wp_localize_script('mk-core-addons', 'mkCoreAddons', [
                'ajaxUrl' => admin_url('admin-ajax.php'),
                'saved' => __('Zapisano.', 'mk-core'),
                'error' => __('Nie udało się zapisać – spróbuj jeszcze raz.', 'mk-core'),
                'offTitle' => __('Moduł wyłączony – włącz go w Przeglądzie', 'mk-core'),
            ]);
        }

        // the modules' tabs: the colour picker and the media library for their fields
        if (self::configurable()) {
            wp_enqueue_media();

            // a CSS field somewhere – WordPress' code editor (false when the user turned syntax highlighting off)
            $code = false;

            foreach (self::configurable() as $module) {
                if (in_array('code', array_column(Settings::fields($module), 'type'), true)) {
                    $code = wp_enqueue_code_editor(['type' => 'text/css']);
                    break;
                }
            }
            wp_enqueue_style('wp-color-picker');
            wp_enqueue_script('mk-core-settings', Plugin::instance()->url('assets/js/settings.js'), ['jquery', 'wp-color-picker', 'mk-core-notice'], Plugin::instance()->assetVersion('assets/js/settings.js'), true);
            wp_localize_script('mk-core-settings', 'mkCoreSettings', [
                'codeEditor' => $code,
                'ajaxUrl' => admin_url('admin-ajax.php'),
                'error' => __('Nie udało się zapisać – spróbuj jeszcze raz.', 'mk-core'),
            ]);
        }
    }

    public function render(): void
    {
        if (!current_user_can(self::capability())) {
            return;
        }

        $tab = self::tab();
        $tabs = self::tabs();
        $notice = sanitize_key((string) ($_GET['mk-notice'] ?? ''));

        // every tab's content is on the page – the tabs switch without a reload (assets/js/tabs.js)
        $panels = [];

        foreach (array_merge(['overview'], array_keys(self::tabbed())) as $id) {
            $panels[$id] = ['scope' => self::scopeOf($id), 'scopeName' => self::scopeName($id, $tabs), 'label' => $tabs[$id]['label'] ?? $id];
        }

        // „Synchronizacja”: what it moves on the tab shown first
        $scope = $panels[$tab]['scope'];
        $scopeName = $panels[$tab]['scopeName'];
        $scopeLabel = $panels[$tab]['label'];
        $allName = self::scopeName('overview', $tabs);
        $targets = Transfer::targets();
        $syncKey = Transfer::key() !== '';

        include Plugin::instance()->path('views/settings-page.php');
    }

    /** what „Synchronizacja” moves on a tab: everything on Przegląd, the module on a tab with fields, nothing elsewhere */
    private static function scopeOf(string $tab): string
    {
        return $tab === 'overview' ? 'all' : (isset(self::configurable()[$tab]) ? $tab : '');
    }

    private static function scopeName(string $tab, array $tabs): string
    {
        return $tab === 'overview'
            ? __('Wszystkie ustawienia – moduły i zakładki', 'mk-core')
            /* translators: %s: the tab, e.g. Logowanie */
            : sprintf(__('Ustawienia zakładki %s', 'mk-core'), $tabs[$tab]['label'] ?? $tab);
    }

    /** one tab's content (views/settings-page.php calls it for every tab) – the variables its view reads */
    private function panel(string $tab): void
    {
        if ($tab === 'overview') {
            $cards = $this->cards();
            $hooks = self::HOOKS;
            $fromEnv = Addons::fromEnv() !== null;

            include Plugin::instance()->path('views/settings-overview.php');

            return;
        }

        $module = self::tabbed()[$tab];
        $fields = $module instanceof Configurable ? Settings::fields($module) : [];

        include Plugin::instance()->path('views/settings-module.php');
    }

    /**
     * A setting read from .env / the environment or a constant: its value and where it comes from.
     *
     * @return array{key: string, label: string, value: string, source: string, hint: string}
     */
    private static function setting(string $key, string $label, string $hint = '', bool $secret = false, string $default = ''): array
    {
        $env = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);

        if ($env !== false && $env !== null && $env !== '') {
            [$value, $source] = [(string) $env, '.env'];
        } elseif (defined($key)) {
            [$value, $source] = [self::scalar(constant($key)), 'stała'];
        } else {
            [$value, $source] = [$default, $default !== '' ? 'domyślnie' : 'brak'];
        }

        return [
            'key' => $key,
            'label' => $label,
            'value' => $secret && $source !== 'brak' && $source !== 'domyślnie' ? self::mask($value) : $value,
            'source' => $source,
            'hint' => $hint,
        ];
    }

    /** A value the site works out itself (a filter, the server) – shown the same way, with its own source. */
    private static function derived(string $label, string $value, string $source, string $hint = '', string $key = ''): array
    {
        return ['key' => $key, 'label' => $label, 'value' => $value, 'source' => $source, 'hint' => $hint];
    }

    private static function scalar(mixed $value): string
    {
        return match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            is_scalar($value) => (string) $value,
            default => (string) wp_json_encode($value),
        };
    }

    /** the beginning and the end only – enough to tell which one it is */
    private static function mask(string $value): string
    {
        if (preg_match('#^(https?://[^/]+/)#i', $value, $match)) {
            return $match[1] . '…' . substr($value, -4);
        }

        return strlen($value) <= 10 ? str_repeat('•', 8) : substr($value, 0, 4) . str_repeat('•', 8) . substr($value, -4);
    }

    private static function yes(bool $value): string
    {
        return $value ? __('tak', 'mk-core') : __('nie', 'mk-core');
    }

    /** Przegląd → Moduły: these, in this order */
    public const MAIN = ['general', 'login', 'accounts', 'maintenance', 'report'];

    /** the core modules' icon and one line about them, for Przegląd → Moduły */
    private const CORE = [
        'general' => ['admin-settings', 'Globalne ustawienia: pliki SVG i funkcje w tle – widget, przełącznik środowisk, przewiń do góry, formularze na Slacka, ochrona kont. Zabezpieczenia i aktualizacja z listy projektów działają zawsze.'],
        'dashboard' => ['dashboard', 'Informacje o serwisie w kokpicie: wersje, środowisko, aktualizacje, użytkownicy.'],
        'users' => ['admin-users', 'Zapisuje ostatnią aktywność zalogowanych – z tego liczba online.'],
        'account-guard' => ['shield', 'Nowe konta z najniższą rolą; administrator tylko z serwera.'],
        'hardening' => ['shield-alt', 'Zawsze włączone: zamknięte pingbacki, PHP zablokowane w uploads, kontrola bezpieczeństwa do raportu.'],
        'report' => ['chart-bar', 'Raport strony do listy projektów: wersje, wtyczki, formularze, bezpieczeństwo.'],
        'update' => ['update', 'Zawsze włączona: aktualizacja strony zlecana z listy projektów (wstrzymanie – w liście projektów).'],
        'forms-slack' => ['format-chat', 'Wysłane formularze Contact Form 7 na kanał Slacka strony.'],
        'env-switcher' => ['randomize', 'Przełącznik środowisk w pasku administratora.'],
        'scroll-top' => ['arrow-up-alt', 'Przycisk „Przewiń do góry” z postępem przewijania na stronie.'],
        'settings' => ['admin-generic', 'Ta strona: przegląd modułów i ich zakładki z ustawieniami.'],
    ];

    /**
     * Przegląd → Moduły: every module one card – the switch (none for the required ones), what it does, its state, the
     * way to its tab and the details (what it does in full, its settings). The global settings first, the add-ons
     * (addons/*) last.
     *
     * @return list<array<string, mixed>>
     */
    private function cards(): array
    {
        $available = Addons::available();
        $fromEnv = Addons::fromEnv() !== null;
        $plugin = Plugin::instance();
        $all = $plugin->modules() + $plugin->switchedOff();
        $cards = [];

        foreach ($this->modules() as $module) {
            $id = $module['id'];
            $addon = $available[$id] ?? null;
            $off = !isset($plugin->modules()[$id]);
            [$icon, $line] = self::CORE[$id] ?? [$addon['icon'] ?? 'admin-generic', $addon['description'] ?? ($module['about'][0] ?? '')];

            $cards[$id] = [
                'id' => $id,
                'name' => $addon['name'] ?? $module['name'],
                'icon' => $addon['icon'] ?? $icon,
                'description' => $addon['description'] ?? $line,
                'on' => !$off,
                'required' => in_array($id, Addons::REQUIRED, true),
                'locked' => $addon !== null && $fromEnv,
                'state' => $off ? 'off' : $module['state'],
                'status' => $off ? __('wyłączony', 'mk-core') : $module['status'],
                'tab' => isset($all[$id]) && self::hasTab($all[$id]) ? self::url($id) : '',
                'about' => $off ? [] : $module['about'],
                'settings' => $off ? [] : $module['settings'],
                'addon' => $addon !== null,
            ];

            // Raport off production: off and locked – it doesn't send from here (its tab still shows the report)
            $report = $all[$id] ?? null;

            if ($id === 'report' && $report instanceof SiteReport && !$report->production()) {
                $cards[$id] = ['on' => false, 'locked' => true, 'state' => 'idle', 'status' => __('wyłączony – raport wysyła tylko produkcja', 'mk-core')] + $cards[$id];
            }
        }

        // add-ons switched off – nothing of theirs is loaded, only their header is known
        foreach (array_diff_key($available, $cards) as $id => $addon) {
            $cards[$id] = [
                'id' => $id,
                'name' => $addon['name'],
                'icon' => $addon['icon'],
                'description' => $addon['description'],
                'on' => false,
                'required' => false,
                'locked' => $fromEnv,
                'state' => 'off',
                'status' => __('wyłączony', 'mk-core'),
                'tab' => self::url($id),
                'about' => [],
                'settings' => [],
                'addon' => true,
            ];
        }

        // Ustawienia ogólne gathers the parts switched in its tab, Użytkownicy the activity – their details go there
        // Zabezpieczenia has no switch (always on) – its line still goes into Ustawienia ogólne's details
        $fold = ['general' => [...GeneralSettings::PARTS, 'hardening', 'update'], 'accounts' => ['users', 'account-guard']];

        foreach ($fold as $into => $ids) {
            foreach ($ids as $id) {
                $part = $cards[$id] ?? null;
                unset($cards[$id]);

                if ($part === null || !isset($cards[$into]) || !$cards[$into]['on']) {
                    continue;
                }

                $cards[$into]['about'] = array_merge($cards[$into]['about'], $into === 'general' ? [$part['name'] . ' – ' . $part['status']] : $part['about']);
                $cards[$into]['settings'] = array_merge($cards[$into]['settings'], $part['settings']);
            }
        }

        // this page has no switch – not a card
        unset($cards['settings']);

        // the four in their order, anything else (mk-core-* plugins) after them
        $order = array_flip(self::MAIN);
        uasort($cards, static fn (array $a, array $b): int => ($order[$a['id']] ?? 99) <=> ($order[$b['id']] ?? 99));

        return array_values($cards);
    }

    /**
     * Every module: what it does, whether it works here (and why not) and its settings.
     *
     * @return list<array{id: string, name: string, state: string, status: string, about: string[], settings: array[]}>
     */
    private function modules(): array
    {
        $core = Plugin::instance();
        $report = $core->module('report');
        $report = $report instanceof SiteReport ? $report : null;
        $env = $core->module('env-switcher');
        $dashboard = $core->module('dashboard');

        $list = [];

        // dashboard
        $project = $dashboard instanceof DashboardWidget ? $dashboard->projectPluginFile() : null;
        $list['dashboard'] = [
            'name' => __('Widget w kokpicie', 'mk-core'),
            'state' => 'on',
            'status' => __('działa', 'mk-core'),
            'about' => [
                /* translators: %s: the plugin's name */
                sprintf(__('„Informacje o serwisie” na górze kokpitu: motyw, plugin projektu i %s z wersjami.', 'mk-core'), CORE_NAME),
                __('Środowisko (WP_ENV) w kolorze przełącznika: production czerwone, staging pomarańczowe, development zielone.', 'mk-core'),
                __('Status WordPressa i wtyczek (aktualne / do aktualizacji), liczba użytkowników i online, wersja PHP.', 'mk-core'),
            ],
            'settings' => [
                self::derived(__('Kto widzi widget', 'mk-core'), (string) apply_filters('mk_core/dashboard/capability', 'manage_options'), 'filtr', __('uprawnienie', 'mk-core'), 'mk_core/dashboard/capability'),
                self::derived(__('Plugin projektu', 'mk-core'), $project ? str_replace(WPMU_PLUGIN_DIR . '/', 'mu-plugins/', $project) : __('nie znaleziono', 'mk-core'), 'wykryte', __('mu-plugin z „Core Role: project” w nagłówku', 'mk-core')),
            ],
        ];

        // users
        $list['users'] = [
            'name' => __('Aktywność użytkowników', 'mk-core'),
            'state' => 'on',
            'status' => __('działa', 'mk-core'),
            'about' => [
                __('Zapisuje, kiedy zalogowany użytkownik był ostatnio aktywny (najwyżej raz na minutę) – z tego liczba online w widgecie i w raporcie.', 'mk-core'),
            ],
            'settings' => [
                self::derived(__('Online przez', 'mk-core'), sprintf(__('%d s', 'mk-core'), (int) apply_filters('mk_core/users/online_window', 300)), 'filtr', __('od ostatniej aktywności', 'mk-core'), 'mk_core/users/online_window'),
            ],
        ];

        // account-guard
        $list['account-guard'] = [
            'name' => __('Ochrona kont', 'mk-core'),
            'state' => 'on',
            'status' => \MKCore\Modules\Users\AccountGuard::locked() ? __('blokada administratorów włączona', 'mk-core') : __('blokada administratorów WYŁĄCZONA', 'mk-core'),
            'about' => [
                __('Nowe konto dostaje zawsze najniższą rolę (subscriber, w WooCommerce customer), cokolwiek mówią ustawienia.', 'mk-core'),
                __('Nikt nie zostaje administratorem z panelu ani przez REST API – ani nowe konto, ani awans, nawet nadany przez innego administratora. Próba jest cofana i trafia na Slacka.', 'mk-core'),
                __('Nowy administrator tylko z serwera: WP-CLI albo na chwilę CORE_ADMIN_LOCK=false w .env.', 'mk-core'),
            ],
            'settings' => [
                self::setting('CORE_ADMIN_LOCK', __('Blokada administratorów', 'mk-core'), __('false / 0 / off / no – wyłączona; inaczej włączona', 'mk-core'), false, 'true'),
            ],
        ];

        // hardening
        $hardening = Hardening::state();
        $list['hardening'] = [
            'name' => __('Zabezpieczenia', 'mk-core'),
            'state' => 'on',
            'status' => __('działa', 'mk-core'),
            'about' => [
                __('Zamyka pingbacki i trackbacki – dla nowych i starych wpisów.', 'mk-core'),
                __('Trzyma w uploads .htaccess, który nie pozwala uruchomić tam pliku .php (sprawdzane raz dziennie).', 'mk-core'),
                __('Sprawdza do kolumny „Security” listy projektów: ostatni skan Wordfence, błędy PHP widoczne dla odwiedzających, PHP w uploads, wp-config.php w katalogu dostępnym z przeglądarki.', 'mk-core'),
            ],
            'settings' => [
                self::derived(__('Problemy ze skanu Wordfence', 'mk-core'), $hardening['scanIssues'] === null ? __('brak Wordfence', 'mk-core') : (string) $hardening['scanIssues'], 'wykryte'),
                self::derived(__('Błędy PHP widoczne', 'mk-core'), self::yes($hardening['debugDisplay']), 'wykryte'),
                self::derived(__('PHP w uploads', 'mk-core'), match ($hardening['uploadsPhp']) { 'blocked' => __('zablokowane', 'mk-core'), 'executes' => __('URUCHAMIA SIĘ', 'mk-core'), default => __('jeszcze nie sprawdzone', 'mk-core') }, 'wykryte'),
                self::derived(__('Hasło bazy dostępne z WWW', 'mk-core'), self::yes($hardening['secretsInDocroot']), 'wykryte'),
                self::derived(__('Pingbacki zamknięte', 'mk-core'), self::yes($hardening['pingbacks']), 'wykryte', '', 'mk_core/security/pingbacks'),
            ],
        ];

        // report
        $reportState = match (true) {
            $report === null => ['off', __('moduł wyłączony', 'mk-core')],
            !$report->production() => ['idle', __('wyłączony – raport wysyła tylko produkcja', 'mk-core')],
            !$report->configured() => ['off', __('wyłączony – brak PROJECTS_REPORT_TOKEN', 'mk-core')],
            !$report->enabled() => ['idle', __('skonfigurowany – raportuje tylko produkcja', 'mk-core')],
            default => ['on', __('działa', 'mk-core')],
        };
        $next = wp_next_scheduled(SiteReport::HOOK);
        $list['report'] = [
            'name' => __('Raport do listy projektów', 'mk-core'),
            'state' => $reportState[0],
            'status' => $reportState[1],
            'about' => [
                __('Wysyła do listy projektów (kwiatkowski.co), czym jest strona: PHP, WordPress, motyw, Bedrock, Wordfence, ACF, MI Modal, użytkownicy, wtyczki z wersjami czekającymi na aktualizację, formularze.', 'mk-core'),
                __('Raz dziennie przez WP-Cron, minutę po aktualizacji WordPressa, wtyczek i zmianie motywu, i przy każdym wp projects-report.', 'mk-core'),
            ],
            'settings' => [
                self::setting('PROJECTS_REPORT_TOKEN', __('Token', 'mk-core'), __('lista projektów → projekt → Raport', 'mk-core'), true),
                self::setting('PROJECTS_REPORT_URL', __('Adres raportu', 'mk-core'), __('ścieżka na stronie listy albo pełny adres', 'mk-core'), false, '/wp-json/projects/v1/report'),
                self::derived(__('Wysyła na', 'mk-core'), $report ? $report->url() : '', 'wykryte', '', 'mk_core/report/base'),
                self::derived(__('Następny raport', 'mk-core'), $next ? wp_date('d.m.Y H:i', $next) : '—', 'wykryte', __('WP-Cron', 'mk-core')),
            ],
        ];

        // update
        $update = SiteUpdate::diagnostics();
        $list['update'] = [
            'name' => __('Aktualizacja z listy projektów', 'mk-core'),
            'state' => $report === null || !$report->configured() ? 'off' : ($update['unavailable'] === null ? 'on' : 'off'),
            'status' => $report === null || !$report->configured()
                ? __('wyłączony – bez tokenu raportu', 'mk-core')
                : ($update['unavailable'] ?? __('gotowy', 'mk-core')),
            'about' => [
                __('Lista projektów może zlecić aktualizację strony; idzie w tle, potem leci nowy raport.', 'mk-core'),
                __('Bedrock z gitem: git pull, composer update, aktualizacja bazy, commit composer.lock i push. Zwykły WordPress: aktualizacje przez wbudowane mechanizmy WordPressa.', 'mk-core'),
            ],
            'settings' => [
                self::derived(__('Tryb', 'mk-core'), $update['mode'], 'wykryte'),
                self::setting('CORE_PHP_CLI', __('PHP CLI', 'mk-core'), sprintf(__('używany: %s', 'mk-core'), $update['php'] ?? __('nie znaleziono', 'mk-core'))),
                self::setting('CORE_COMPOSER', __('Composer', 'mk-core'), sprintf(__('używany: %s', 'mk-core'), $update['composer'] ?? __('nie znaleziono', 'mk-core'))),
                self::setting('CORE_WP_CLI', __('WP-CLI', 'mk-core'), sprintf(__('używany: %s', 'mk-core'), $update['wpCli'] ?? __('nie znaleziono', 'mk-core'))),
            ],
        ];

        // forms-slack
        $hook = SiteReport::config('SLACK_HOOK') !== '';
        $list['forms-slack'] = [
            'name' => __('Formularze na Slacka', 'mk-core'),
            'state' => $hook ? 'on' : 'off',
            'status' => $hook ? (defined('WPCF7_VERSION') ? __('działa', 'mk-core') : __('gotowy – brak Contact Form 7', 'mk-core')) : __('wyłączony – brak SLACK_HOOK', 'mk-core'),
            'about' => [
                __('Każde wysłanie formularza Contact Form 7 (wysłany, błąd) trafia na kanał strony: adres formularza, status, pola z polskimi nazwami, wiadomość.', 'mk-core'),
                __('Na ten sam kanał idą próby nadania roli administratora (Ochrona kont). Test: wp slack-test.', 'mk-core'),
            ],
            'settings' => [
                self::setting('SLACK_HOOK', __('Webhook', 'mk-core'), __('osobny dla każdego środowiska', 'mk-core'), true),
                self::setting('SLACK_CHANNEL', __('Kanał', 'mk-core')),
                self::setting('SLACK_RECIPIENT', __('Oznaczana osoba', 'mk-core'), __('ID użytkownika Slacka oznaczanego przy błędzie formularza', 'mk-core')),
            ],
        ];

        // env-switcher
        $urls = $env instanceof EnvSwitcher ? $env->environments() : [];
        $list['env-switcher'] = [
            'name' => __('Przełącznik środowisk', 'mk-core'),
            'state' => count($urls) >= 2 ? 'on' : 'off',
            'status' => count($urls) >= 2 ? __('działa', 'mk-core') : __('wyłączony – ENV_URLS potrzebuje co najmniej dwóch środowisk', 'mk-core'),
            'about' => [
                __('Kolorowa plakietka w pasku administratora (PRODUCTION, STAGING, DEVELOPMENT) z menu: ten sam adres na innym środowisku, przejście strona ↔ panel, kopiowanie adresu środowiska.', 'mk-core'),
                __('[STAGING] / [DEVELOPMENT] w tytule karty i kropka na faviconie; skróty Alt+1/2/3 i Alt+0.', 'mk-core'),
                __('Widzą go tylko administratorzy z ENV_SWITCHER_USERS.', 'mk-core'),
            ],
            'settings' => [
                self::setting('ENV_URLS', __('Środowiska', 'mk-core'), __('production=…,staging=…,development=…', 'mk-core')),
                self::setting('ENV_SWITCHER_USERS', __('Kto widzi', 'mk-core'), __('loginy po przecinku; pusto – nikt', 'mk-core')),
                self::derived(__('To środowisko', 'mk-core'), $env instanceof EnvSwitcher ? $env->environment() : '', 'wykryte', __('z adresu strony, inaczej z WP_ENV', 'mk-core'), 'mk_core/env/current'),
            ],
        ];

        // scroll-top
        $general = $core->module('general');
        $scrollColor = $general instanceof Configurable ? (string) Settings::get($general, 'scroll_top_color') : '';
        $list['scroll-top'] = [
            'name' => __('Przewiń do góry', 'mk-core'),
            'state' => 'on',
            'status' => __('działa', 'mk-core'),
            'about' => [
                __('Okrągły przycisk w prawym dolnym rogu strony, widoczny po przewinięciu 200 px.', 'mk-core'),
                __('Podczas przewijania pierścień i procenty pokazują, ile strony przeczytano; chwilę po zatrzymaniu wraca strzałka – kliknięcie przewija do góry.', 'mk-core'),
                __('Nie pojawia się w panelu ani na zaślepce Trybu strony.', 'mk-core'),
            ],
            'settings' => [self::derived(__('Kolor', 'mk-core'), $scrollColor !== '' ? $scrollColor : __('kolor linków motywu', 'mk-core'), 'panel')],
        ];

        // the global settings – the second tab
        $list['general'] = [
            'name' => __('Ustawienia ogólne', 'mk-core'),
            'state' => 'on',
            'status' => __('działa', 'mk-core'),
            'about' => [
                __('Pliki SVG (tylko administratorzy, czyszczone ze skryptów przy wgrywaniu) i włączanie funkcji działających w tle. Wyłączony moduł wyłącza je wszystkie:', 'mk-core'),
            ],
            'settings' => $general instanceof Configurable ? [self::derived(__('Pliki SVG', 'mk-core'), self::yes((bool) Settings::get($general, 'svg')), Settings::source($general, 'svg'), __('zezwalaj na dodawanie', 'mk-core'))] : [],
            'tab' => self::url(self::GENERAL),
        ];

        // this page
        $list['settings'] = [
            'name' => __('Ta strona', 'mk-core'),
            'state' => 'on',
            'status' => __('działa', 'mk-core'),
            'about' => [__('Ten przegląd z włączaniem modułów i zakładki modułów (wyłączony moduł – zakładka nieaktywna); wartości z .env albo config/ blokują pola.', 'mk-core')],
            'settings' => [
                self::derived(__('Kto widzi', 'mk-core'), self::capability(), 'filtr', __('uprawnienie', 'mk-core'), 'mk_core/settings/capability'),
                self::derived(__('Moduły z addons/', 'mk-core'), implode(', ', Addons::enabled()) ?: '—', Addons::fromEnv() !== null ? '.env' : 'panel', __('włączane na górze tej zakładki', 'mk-core'), 'CORE_ADDONS'),
                self::derived(__('Wyłączone moduły', 'mk-core'), implode(', ', Addons::off()) ?: '—', 'panel', __('włączane na górze tej zakładki', 'mk-core'), Addons::OFF_OPTION),
            ],
        ];

        $registered = $core->modules();
        $out = [];

        foreach ($list as $id => $module) {
            if (!isset($registered[$id])) {
                $module['state'] = 'off';
                $module['status'] = isset($core->switchedOff()[$id]) ? __('wyłączony', 'mk-core') : __('usunięty filtrem mk_core/modules', 'mk-core');
            }

            $out[] = ['id' => $id] + $module;
        }

        // add-ons (addons/* and mk-core-* plugins) – what they say about themselves, their fields
        foreach (array_diff_key($registered, $list) as $id => $module) {
            [$state, $status] = $module instanceof Describes ? $module->state() : ['on', __('działa', 'mk-core')];
            $settings = [];

            if ($module instanceof Configurable) {
                foreach (Settings::fields($module) as $key => $field) {
                    $value = Settings::get($module, $key);
                    $settings[] = self::derived(
                        (string) $field['label'],
                        match (true) { is_bool($value) => self::yes($value), is_array($value) => implode(', ', $value) ?: '—', default => (string) $value },
                        Settings::source($module, $key),
                        (string) $field['hint'],
                        (string) ($field['env'] ?: $key)
                    );
                }
            }

            $out[] = [
                'id' => (string) $id,
                'name' => $module instanceof Describes ? $module->name() : __('Moduł', 'mk-core'),
                'state' => $state,
                'status' => $status,
                'about' => $module instanceof Describes ? $module->about() : [get_class($module)],
                'settings' => $settings,
                'tab' => self::hasTab($module) ? self::url((string) $id) : '',
            ];
        }

        return $out;
    }

    /** the hooks other code can use – [hook, type, what for] */
    private const HOOKS = [
        ['mk_core/register', 'akcja', 'rejestracja modułów'],
        ['mk_core/modules', 'filtr', 'wyłączenie lub podmiana modułów przed startem'],
        ['mk_core/booted', 'akcja', 'wszystkie moduły wystartowały'],
        ['mk_core/dashboard/packages', 'filtr', 'karty w widgecie – moduł może dołożyć swoją'],
        ['mk_core/dashboard/capability', 'filtr', 'kto widzi widget (domyślnie manage_options)'],
        ['mk_core/dashboard/project_plugin_prefix', 'filtr', 'zapasowe wykrywanie pluginu projektu po początku nazwy'],
        ['mk_core/settings/capability', 'filtr', 'kto widzi tę stronę (domyślnie manage_options)'],
        ['mk_core/login/slug', 'filtr', 'moduł Logowanie: adres logowania, dopóki nie zapisano go w panelu'],
        ['mk_core/report/enabled', 'filtr', 'czy strona wysyła raport (domyślnie tylko produkcja)'],
        ['mk_core/report/base', 'filtr', 'strona listy, do której idzie ścieżka z PROJECTS_REPORT_URL'],
        ['mk_core/update/author', 'filtr', '[nazwa, e-mail] autora commita aktualizacji'],
        ['mk_core/env/urls', 'filtr', 'środowiska [env => adres] przełącznika'],
        ['mk_core/env/current', 'filtr', 'środowisko tej strony'],
        ['mk_core/env/users', 'filtr', 'loginy, które widzą przełącznik'],
        ['mk_core/users/online_window', 'filtr', 'ile sekund od aktywności liczy się jako online (300)'],
        ['mk_core/security/pingbacks', 'filtr', 'czy zamykać pingbacki (true)'],
        ['mk_core/form_submitted', 'akcja', 'wysłany formularz CF7: status i dane (url, title, fields, message)'],
        ['mk_core/slack/notify_spam', 'filtr', 'czy spam z formularzy też idzie na Slacka (false)'],
    ];
}
