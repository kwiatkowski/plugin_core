<?php

namespace MKCore\Addons\History;

use MKCore\Contracts\Configurable;
use MKCore\Contracts\Describes;
use MKCore\Modules\Settings\SettingsPage;
use MKCore\Plugin;
use MKCore\Support\Settings;

/**
 * Add-on "Historia" (addons/history) – who changed what and when: Events writes it (Log), the tab lists it with its
 * filters, the dashboard widget shows the latest – both drawn by assets/history.js over AJAX (mk_core_history),
 * new events coming in by themselves every 30 s. Administrators see everything; the others – only content and media,
 * without addresses. In place of Simple History – Import brings its events over once.
 *
 * WP-CLI: wp history-import (from Simple History), wp history-purge (older than the days kept, now).
 */
final class History implements Describes, Configurable
{
    /** once a day: the old events out, the versions compared */
    public const CRON = 'mk_core/history/daily';

    public const NONCE = 'mk_core_history';

    /** the widget's events per page; the tab's */
    public const WIDGET_PER = 10;

    public const TAB_PER = 30;

    public function id(): string
    {
        return 'history';
    }

    public function name(): string
    {
        return __('Historia', 'mk-core');
    }

    public function about(): array
    {
        return [
            __('Kto, co i kiedy zmienił na stronie: treści, media, logowania, konta, wtyczki i ustawienia – z adresem IP, przeglądarką i tym, co było przed zmianą.', 'mk-core'),
            __('Lista z filtrami w tej zakładce i widget „Historia” w kokpicie; nowe zdarzenia pojawiają się same.', 'mk-core'),
        ];
    }

    public function state(): array
    {
        $week = Log::stats(true)['week']['events'];

        return ['on', $week . ' ' . Log::plural($week, [__('zdarzenie w 7 dni', 'mk-core'), __('zdarzenia w 7 dni', 'mk-core'), __('zdarzeń w 7 dni', 'mk-core')])];
    }

    /** @return array<string, string> the types – the chips, Zapisuj */
    public static function types(): array
    {
        return [
            'content' => __('Treści', 'mk-core'),
            'media' => __('Media', 'mk-core'),
            'login' => __('Logowanie', 'mk-core'),
            'users' => __('Użytkownicy', 'mk-core'),
            'plugins' => __('Wtyczki i aktualizacje', 'mk-core'),
            'settings' => __('Ustawienia', 'mk-core'),
            'forms' => __('Formularze', 'mk-core'),
        ];
    }

    /** @return array<string, string> */
    public static function sources(): array
    {
        return [
            'admin' => __('Panel', 'mk-core'),
            'front' => __('Strona', 'mk-core'),
            'cli' => 'WP-CLI',
            'cron' => 'Cron',
            'rest' => 'REST',
            'server' => __('Serwer (composer)', 'mk-core'),
            'import' => 'Simple History',
        ];
    }

    public function sections(): array
    {
        return [
            __('Ustawienia historii', 'mk-core') => __('Co zapisywać i jak długo. Starsze zdarzenia znikają same raz dziennie.', 'mk-core'),
        ];
    }

    public function fields(): array
    {
        $section = __('Ustawienia historii', 'mk-core');
        $types = self::types();
        $types['forms'] = __('Formularze (bez treści wiadomości)', 'mk-core');

        $fields = [
            [
                'key' => 'retention',
                'label' => __('Przechowuj', 'mk-core'),
                'type' => 'number',
                'default' => 60,
                'min' => 7,
                'max' => 365,
                'slider' => true,
                'unit' => [__('dzień', 'mk-core'), __('dni', 'mk-core'), __('dni', 'mk-core')],
                'hint' => __('starsze zdarzenia znikają same raz dziennie', 'mk-core'),
                'section' => $section,
            ],
            [
                'key' => 'types',
                'label' => __('Zapisuj', 'mk-core'),
                'type' => 'choices',
                'default' => array_values(array_diff(array_keys($types), ['forms'])),
                'options' => $types,
                'hint' => __('formularze: tylko że wysłano, który i skąd – nigdy treść', 'mk-core'),
                'section' => $section,
            ],
        ];

        if (Import::available()) {
            // the saved number straight – Settings::get() would ask for these fields again
            $days = max(7, (int) (Settings::stored($this->id())['retention'] ?? 60));
            $fields[] = [
                'key' => 'import',
                'label' => __('Z Simple History', 'mk-core'),
                'type' => 'action',
                /* translators: %d: days */
                'hint' => sprintf(__('przenosi zdarzenia z ostatnich %d dni (ponowne uruchomienie je podmienia); potem wtyczkę można usunąć', 'mk-core'), $days),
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

        add_action('wp_ajax_mk_core_history', [$this, 'ajaxList']);
        add_action('wp_ajax_mk_core_history_csv', [$this, 'csv']);
        add_action('mk_core/run', [$this, 'run']);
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
            wp_send_json_error(['message' => __('Brak uprawnień.', 'mk-core')], 403);
        }

        $admin = self::admin();
        $input = wp_unslash($_POST);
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

        wp_send_json_success([
            'rows' => array_map(static fn (object $row): array => Log::present($row, $admin), $result['rows']),
            'total' => $result['total'],
            'counts' => $result['counts'],
            'stats' => !empty($input['stats']) ? Log::stats($admin) : null,
            // the widget's „Wszyscy”: the people on this list
            'people' => $admin && !empty($input['widget']) ? Log::people($filters, $admin) : null,
            'last' => Log::lastId(),
            'page' => $page,
            'pages' => max(1, (int) ceil($result['total'] / $per)),
        ]);
    }

    /** CSV: what the filters show – every page; administrators only */
    public function csv(): void
    {
        if (!self::admin() || !check_ajax_referer(self::NONCE, '_wpnonce', false)) {
            wp_die(esc_html__('Brak uprawnień.', 'mk-core'), 403);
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

        wp_enqueue_style('mk-core-history', $core->url('addons/history/assets/history.css'), [], $core->assetVersion('addons/history/assets/history.css'));
        wp_enqueue_script('mk-core-history', $core->url('addons/history/assets/history.js'), [], $core->assetVersion('addons/history/assets/history.js'), true);
        wp_localize_script('mk-core-history', 'mkCoreHistory', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce(self::NONCE),
            'admin' => self::admin(),
            'types' => self::types(),
            'short' => ['plugins' => __('Wtyczki', 'mk-core'), 'users' => __('Konta', 'mk-core')],
            'sources' => self::sources(),
            'tabPer' => self::TAB_PER,
            'widgetPer' => self::WIDGET_PER,
            'poll' => 30,
            'words' => [
                'all' => __('Wszystko', 'mk-core'),
                'everybody' => __('Wszyscy', 'mk-core'),
                'problemsOnly' => __('Tylko ostrzeżenia', 'mk-core'),
                'problemsOff' => __('Pokaż wszystkie zdarzenia', 'mk-core'),
                'new' => __('nowe', 'mk-core'),
                'nothing' => __('Brak zdarzeń spełniających warunki.', 'mk-core'),
                'loading' => __('Wczytuję…', 'mk-core'),
                'error' => __('Nie udało się wczytać historii.', 'mk-core'),
                'details' => __('Szczegóły', 'mk-core'),
                'changes' => __('co zmieniono', 'mk-core'),
                'edit' => __('otwórz', 'mk-core'),
                'field' => __('Pole', 'mk-core'),
                'before' => __('Było', 'mk-core'),
                'after' => __('Jest', 'mk-core'),
                'of' => __('z', 'mk-core'),
                'prev' => __('Poprzednia strona', 'mk-core'),
                'next' => __('Następna strona', 'mk-core'),
                /* translators: %d: how many */
                'newOnes' => __('Nowe zdarzenia: %d – pokaż', 'mk-core'),
                'attempts' => [__('próba', 'mk-core'), __('próby', 'mk-core'), __('prób', 'mk-core')],
                'eventsWord' => [__('zdarzenie', 'mk-core'), __('zdarzenia', 'mk-core'), __('zdarzeń', 'mk-core')],
                'contentWord' => [__('zmiana w treści', 'mk-core'), __('zmiany w treści', 'mk-core'), __('zmian w treści', 'mk-core')],
                'peopleWord' => [__('osoba', 'mk-core'), __('osoby', 'mk-core'), __('osób', 'mk-core')],
                'warningsWord' => [__('ostrzeżenie', 'mk-core'), __('ostrzeżenia', 'mk-core'), __('ostrzeżeń', 'mk-core')],
                'you' => __('Ty', 'mk-core'),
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
        $csv = add_query_arg(['action' => 'mk_core_history_csv', '_wpnonce' => wp_create_nonce(self::NONCE)], admin_url('admin-ajax.php'));

        include __DIR__ . '/../views/tab.php';
    }

    /** the dashboard widget „Historia” */
    public function renderWidget(): void
    {
        $admin = self::admin();
        $stats = Log::stats($admin);
        $all = $admin && Plugin::instance()->module('settings') !== null ? SettingsPage::url($this->id()) : '';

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
            wp_send_json_error(['message' => __('Nie ma tabel Simple History.', 'mk-core')], 404);
        }

        $count = Import::run($this->retention());

        wp_send_json_success(['message' => sprintf(__('Przeniesiono z Simple History: %d.', 'mk-core'), $count)]);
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
