<?php

namespace Core\Addons\History;

use Core\Contracts\Configurable;
use Core\Contracts\Describes;
use Core\Modules\Settings\SettingsPage;
use Core\Plugin;
use Core\Support\Settings;

/**
 * Add-on "Historia" (addons/history) – who changed what and when: Events writes it (Log), the tab lists it with its
 * filters, the dashboard widget shows the latest – both drawn by assets/history.js over AJAX (core_history),
 * new events coming in by themselves every 30 s. Administrators see everything; the others – only content and media,
 * without addresses. In place of Simple History – Import brings its events over once.
 *
 * WP-CLI: wp history-import (from Simple History), wp history-purge (older than the days kept, now).
 */
final class History implements Describes, Configurable
{
    /** once a day: the old events out, the versions compared */
    public const CRON = 'core/history/daily';

    public const NONCE = 'core_history';

    /** the widget's events per page; the tab's */
    public const WIDGET_PER = 10;

    public const TAB_PER = 30;

    public function id(): string
    {
        return 'history';
    }

    public function name(): string
    {
        return __('Historia', 'core');
    }

    public function about(): array
    {
        return [
            __('Kto, co i kiedy zmienił na stronie: treści, media, logowania, konta, wtyczki i ustawienia – z adresem IP, przeglądarką i tym, co było przed zmianą.', 'core'),
            __('Lista z filtrami w tej zakładce i widget „Historia” w kokpicie; nowe zdarzenia pojawiają się same.', 'core'),
        ];
    }

    public function state(): array
    {
        $week = Log::stats(true)['week']['events'];

        return ['on', $week . ' ' . Log::plural($week, [__('zdarzenie w 7 dni', 'core'), __('zdarzenia w 7 dni', 'core'), __('zdarzeń w 7 dni', 'core')])];
    }

    /** @return array<string, string> the types – the chips, Zapisuj */
    public static function types(): array
    {
        return [
            'content' => __('Treści', 'core'),
            'media' => __('Media', 'core'),
            'login' => __('Logowanie', 'core'),
            'users' => __('Użytkownicy', 'core'),
            'plugins' => __('Wtyczki i aktualizacje', 'core'),
            'settings' => __('Ustawienia', 'core'),
            'forms' => __('Formularze', 'core'),
        ];
    }

    /** @return array<string, string> */
    public static function sources(): array
    {
        return [
            'admin' => __('Panel', 'core'),
            'front' => __('Strona', 'core'),
            'cli' => 'WP-CLI',
            'cron' => 'Cron',
            'rest' => 'REST',
            'server' => __('Serwer (composer)', 'core'),
            'import' => 'Simple History',
        ];
    }

    public function sections(): array
    {
        return [
            __('Ustawienia historii', 'core') => __('Co zapisywać i jak długo. Starsze zdarzenia znikają same raz dziennie.', 'core'),
        ];
    }

    public function fields(): array
    {
        $section = __('Ustawienia historii', 'core');
        $types = self::types();
        $types['forms'] = __('Formularze (bez treści wiadomości)', 'core');

        $fields = [
            [
                'key' => 'retention',
                'label' => __('Przechowuj', 'core'),
                'type' => 'number',
                'default' => 60,
                'min' => 7,
                'max' => 365,
                'slider' => true,
                'unit' => [__('dzień', 'core'), __('dni', 'core'), __('dni', 'core')],
                'hint' => __('starsze zdarzenia znikają same raz dziennie', 'core'),
                'section' => $section,
            ],
            [
                'key' => 'types',
                'label' => __('Zapisuj', 'core'),
                'type' => 'choices',
                'default' => array_values(array_diff(array_keys($types), ['forms'])),
                'options' => $types,
                'hint' => __('formularze: tylko że wysłano, który i skąd – nigdy treść', 'core'),
                'section' => $section,
            ],
        ];

        if (Import::available()) {
            // the saved number straight – Settings::get() would ask for these fields again
            $days = max(7, (int) (Settings::stored($this->id())['retention'] ?? 60));
            $fields[] = [
                'key' => 'import',
                'label' => __('Z Simple History', 'core'),
                'type' => 'action',
                /* translators: %d: days */
                'hint' => sprintf(__('przenosi zdarzenia z ostatnich %d dni (ponowne uruchomienie je podmienia); potem wtyczkę można usunąć', 'core'), $days),
                'cli' => 'wp history-import',
                'run' => 'history-import',
                'section' => $section,
            ];
        }

        return $fields;
    }

    public function retention(): int
    {
        return max(7, (int) Settings::get($this, 'retention'));
    }

    /** whether events of this type are written */
    public function logs(string $type): bool
    {
        return in_array($type, (array) Settings::get($this, 'types'), true);
    }

    public static function admin(): bool
    {
        return current_user_can(SettingsPage::capability());
    }

    public function boot(): void
    {
        Log::install();
        (new Events($this))->register();

        add_action('init', static function (): void {
            if (!wp_next_scheduled(self::CRON)) {
                wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', self::CRON);
            }
        });
        add_action(self::CRON, fn () => Log::purge($this->retention()));

        add_action('wp_ajax_core_history', [$this, 'ajaxList']);
        add_action('wp_ajax_core_history_csv', [$this, 'csv']);
        add_action('core/run', [$this, 'run']);
        add_action('admin_enqueue_scripts', [$this, 'assets']);

        if (defined('WP_CLI') && WP_CLI) {
            \WP_CLI::add_command('history-import', [$this, 'cliImport']);
            \WP_CLI::add_command('history-purge', [$this, 'cliPurge']);
        }
    }

    // ---- the list

    /** the filters a request carries – only known values */
    private static function filters(array $input, bool $admin): array
    {
        $list = static fn (string $key): array => array_values(array_filter(array_map(static fn ($item): string => sanitize_text_field((string) $item), (array) ($input[$key] ?? [])), 'strlen'));
        $text = static fn (string $key): string => sanitize_text_field(wp_unslash((string) ($input[$key] ?? '')));

        $filters = [
            'type' => array_key_exists($type = sanitize_key((string) ($input['type'] ?? '')), self::types()) ? $type : '',
            'days' => max(0, (int) ($input['days'] ?? 0)),
            'from' => $text('from'),
            'to' => $text('to'),
            'q' => $text('q'),
            'since' => max(0, (int) ($input['since'] ?? 0)),
        ];

        if ($admin) {
            $filters += [
                'users' => $list('users'),
                'roles' => $list('roles'),
                'hide_me' => !empty($input['hide_me']),
                'level' => sanitize_key((string) ($input['level'] ?? '')),
                'source' => sanitize_key((string) ($input['source'] ?? '')),
                'ip' => $text('ip'),
                'object' => $text('object'),
            ];
        } else {
            // not an administrator: only the content and media
            $filters['type'] = in_array($filters['type'], Log::PUBLIC_TYPES, true) ? $filters['type'] : '';
        }

        return $filters;
    }

    /** AJAX: a page of events (with the chips' counts, the header's numbers) – or only the new ones (since) */
    public function ajaxList(): void
    {
        if (!current_user_can('read') || !check_ajax_referer(self::NONCE, '_wpnonce', false)) {
            wp_send_json_error(['message' => __('Brak uprawnień.', 'core')], 403);
        }

        wp_send_json_success(self::listData(wp_unslash($_POST), self::admin()));
    }

    /**
     * A page of the list as the script draws it – asked over AJAX (ajaxList), or the widget's first page sent with the
     * dashboard (renderWidget), so it doesn't start with the loader.
     *
     * @param array<string, mixed> $input
     */
    private static function listData(array $input, bool $admin): array
    {
        $filters = self::filters($input, $admin);

        // the widget's „ostrzeżenia” clicked
        if ($admin && ($input['level'] ?? '') === 'problems') {
            $filters['level'] = 'problems';
        }

        // the widget: never more than the last 7 days
        if (!empty($input['widget'])) {
            $filters['days'] = 7;
            $filters['from'] = '';
            $filters['to'] = '';
        }

        $per = max(5, min(100, (int) ($input['per'] ?? self::TAB_PER)));
        $page = max(1, (int) ($input['page'] ?? 1));
        $result = Log::query($filters, $page, $per, $admin);

        return [
            'rows' => array_map(static fn (object $row): array => Log::present($row, $admin), $result['rows']),
            'total' => $result['total'],
            'counts' => $result['counts'],
            'stats' => !empty($input['stats']) ? Log::stats($admin) : null,
            // the widget's „Wszyscy”: the people on this list
            'people' => $admin && !empty($input['widget']) ? Log::people($filters, $admin) : null,
            // and its date filter: the days on this list
            'dayList' => $admin && !empty($input['widget']) ? Log::days($filters, $admin) : null,
            'last' => Log::lastId(),
            'page' => $page,
            'pages' => max(1, (int) ceil($result['total'] / $per)),
        ];
    }

    /** CSV: what the filters show – every page; administrators only */
    public function csv(): void
    {
        if (!self::admin() || !check_ajax_referer(self::NONCE, '_wpnonce', false)) {
            wp_die(esc_html__('Brak uprawnień.', 'core'), 403);
        }

        $filters = self::filters(wp_unslash($_GET), true);
        $types = self::types();
        $sources = self::sources();
        $names = wp_roles()->get_names();
        $out = fopen('php://output', 'w');

        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="historia-' . sanitize_file_name((string) wp_parse_url(home_url(), PHP_URL_HOST)) . '-' . wp_date('Y-m-d') . '.csv"');
        // Excel reads UTF-8 with this mark
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['Data', 'Użytkownik', 'Rola', 'Adres IP', 'Typ', 'Zdarzenie', 'Szczegóły', 'Zmiany', 'Poziom', 'Źródło', 'Przeglądarka'], ';');

        foreach (Log::each($filters, true) as $row) {
            $data = json_decode((string) $row->data, true) ?: [];
            $changes = array_map(static fn (array $line): string => implode(': ', [(string) ($line[0] ?? ''), trim((string) ($line[1] ?? '') . ' → ' . (string) ($line[2] ?? ''), ' →')]), array_filter((array) ($data['diff'] ?? []), 'is_array'));

            fputcsv($out, [
                wp_date('Y-m-d H:i:s', (int) $row->time),
                $row->login,
                $row->role !== '' ? translate_user_role($names[$row->role] ?? $row->role) : '',
                $row->ip,
                $types[$row->type] ?? $row->type,
                str_replace(['{object}', '{count}'], [(string) $row->object, (string) $row->count], Log::wording($row)[0]) . ((int) $row->count > 1 ? ' (' . (int) $row->count . '×)' : ''),
                (string) ($data['note'] ?? ''),
                implode(' | ', $changes),
                $row->level,
                $sources[$row->source] ?? $row->source,
                Log::client((string) ($data['ua'] ?? '')),
            ], ';');
        }

        fclose($out);
        exit;
    }

    // ---- the tab and the widget

    public function assets(string $hook): void
    {
        $settings = $hook === 'settings_page_' . SettingsPage::SLUG;

        if (!$settings && $hook !== 'index.php') {
            return;
        }

        $core = Plugin::instance();

        // the shared pager (assets/css/pager.css)
        wp_register_style('core-pager', \Core\Plugin::instance()->url('assets/css/pager.css'), [], \Core\Plugin::instance()->assetVersion('assets/css/pager.css'));
        // the shared chips (assets/css/chips.css)
        wp_register_style('core-chips', \Core\Plugin::instance()->url('assets/css/chips.css'), [], \Core\Plugin::instance()->assetVersion('assets/css/chips.css'));
        // the shared day divider (assets/css/day.css)
        wp_register_style('core-day', \Core\Plugin::instance()->url('assets/css/day.css'), [], \Core\Plugin::instance()->assetVersion('assets/css/day.css'));
        // the shared dropdown (assets/css/dropdown.css)
        wp_register_style('core-dropdown', \Core\Plugin::instance()->url('assets/css/dropdown.css'), [], \Core\Plugin::instance()->assetVersion('assets/css/dropdown.css'));
        wp_enqueue_style('core-history', $core->url('addons/history/assets/history.css'), ['core-pager', 'core-chips', 'core-day', 'core-dropdown'], $core->assetVersion('addons/history/assets/history.css'));
        // in the head: the widget draws its first page right after its markup (views/widget.php), not after the page
        wp_enqueue_script('core-history', $core->url('addons/history/assets/history.js'), [], $core->assetVersion('addons/history/assets/history.js'), false);
        wp_localize_script('core-history', 'coreHistory', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce(self::NONCE),
            'admin' => self::admin(),
            'types' => self::types(),
            'short' => ['plugins' => __('Wtyczki', 'core'), 'users' => __('Konta', 'core')],
            'sources' => self::sources(),
            'tabPer' => self::TAB_PER,
            'widgetPer' => self::WIDGET_PER,
            'poll' => 30,
            'words' => [
                'all' => __('Wszystko', 'core'),
                'everybody' => __('Wszyscy', 'core'),
                'allDays' => __('Wszystkie dni', 'core'),
                'problemsOnly' => __('Tylko ostrzeżenia', 'core'),
                'problemsOff' => __('Pokaż wszystkie zdarzenia', 'core'),
                'new' => __('nowe', 'core'),
                'nothing' => __('Brak zdarzeń spełniających warunki.', 'core'),
                'loading' => __('Wczytuję…', 'core'),
                'error' => __('Nie udało się wczytać historii.', 'core'),
                'details' => __('Szczegóły', 'core'),
                'changes' => __('co zmieniono', 'core'),
                'edit' => __('otwórz', 'core'),
                'field' => __('Pole', 'core'),
                'before' => __('Było', 'core'),
                'after' => __('Jest', 'core'),
                'of' => __('z', 'core'),
                'prev' => __('Poprzednia strona', 'core'),
                'next' => __('Następna strona', 'core'),
                /* translators: %d: how many */
                'newOnes' => __('Nowe zdarzenia: %d – pokaż', 'core'),
                'attempts' => [__('próba', 'core'), __('próby', 'core'), __('prób', 'core')],
                'eventsWord' => [__('zdarzenie', 'core'), __('zdarzenia', 'core'), __('zdarzeń', 'core')],
                'contentWord' => [__('zmiana w treści', 'core'), __('zmiany w treści', 'core'), __('zmian w treści', 'core')],
                'peopleWord' => [__('osoba', 'core'), __('osoby', 'core'), __('osób', 'core')],
                'warningsWord' => [__('ostrzeżenie', 'core'), __('ostrzeżenia', 'core'), __('ostrzeżeń', 'core')],
                'you' => __('Ty', 'core'),
            ],
        ]);
    }

    /** Historia's tab: the events (its fields under them) */
    public function renderTab(): void
    {
        $admin = self::admin();
        $names = wp_roles()->get_names();
        $roles = array_combine(array_keys($names), array_map('translate_user_role', $names));
        $logins = Log::logins();
        $types = self::types();
        $sources = self::sources();
        $csv = add_query_arg(['action' => 'core_history_csv', '_wpnonce' => wp_create_nonce(self::NONCE)], admin_url('admin-ajax.php'));

        include __DIR__ . '/../views/tab.php';
    }

    /** the dashboard widget „Historia” */
    public function renderWidget(): void
    {
        $admin = self::admin();
        $stats = Log::stats($admin);
        $all = $admin && Plugin::instance()->module('settings') !== null ? SettingsPage::url($this->id()) : '';
        // the first page with the dashboard – drawn at once, the next ones asked
        $initial = self::listData(['widget' => 1, 'days' => 7, 'page' => 1, 'per' => self::WIDGET_PER, 'stats' => 1], $admin);

        include __DIR__ . '/../views/widget.php';
    }

    // ---- Simple History, the old ones

    /** ▶ by „wp history-import” in the tab */
    public function run(string $op): void
    {
        if ($op !== 'history-import') {
            return;
        }

        if (!Import::available()) {
            wp_send_json_error(['message' => __('Nie ma tabel Simple History.', 'core')], 404);
        }

        $count = Import::run($this->retention());

        wp_send_json_success(['message' => sprintf(__('Przeniesiono z Simple History: %d.', 'core'), $count)]);
    }

    /**
     * Brings Simple History's events over – the days Historia keeps. Run again: replaces those imported before.
     *
     * ## OPTIONS
     *
     * [--days=<days>]
     * : how many days back (default: Historia → Przechowuj)
     */
    public function cliImport(array $args, array $assoc): void
    {
        if (!Import::available()) {
            \WP_CLI::error('Nie ma tabel Simple History.');
        }

        $count = Import::run((int) ($assoc['days'] ?? $this->retention()));
        \WP_CLI::success(sprintf('Przeniesiono %d zdarzeń z Simple History.', $count));
    }

    /** Removes the events older than Historia → Przechowuj, now (the daily cron does it by itself). */
    public function cliPurge(): void
    {
        \WP_CLI::success(sprintf('Usunięto %d zdarzeń starszych niż %d dni.', Log::purge($this->retention()), $this->retention()));
    }
}
