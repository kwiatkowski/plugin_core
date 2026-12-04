<?php

namespace MKCore\Addons\Maintenance;

use MKCore\Contracts\Configurable;
use MKCore\Contracts\Describes;
use MKCore\Modules\Settings\SettingsPage;
use MKCore\Support\Settings;

/**
 * Add-on „Tryb strony” (addons/maintenance): one mode at a time – the mourning (the whole site black and white, any
 * theme) or the placeholder: the site hidden from guests behind one of two pages of the THEME –
 *
 *  - coming-soon.php – „wkrótce”: HTTP 200 with noindex (a site before its launch);
 *  - maintenance.php – „prace serwisowe”: HTTP 503 with Retry-After (search engines keep the pages).
 *
 * This add-on only decides when and for whom; how the page looks is the theme's (a full WordPress template – the theme's
 * styles, ACF, anything). No template in the theme: a minimal page of its own, and a warning in the panel.
 *
 * The site is seen by: logged-in users with the chosen roles, whoever opened the preview link (/?access=… – a cookie
 * for 30 days), the trusted IPs. Always open: the login (also under Logowanie's own address), the panel, AJAX, REST,
 * cron, robots.txt. The theme may read the date set here: mk_core_maintenance_until(), the mode: mk_core_maintenance_mode().
 */
final class Maintenance implements Describes, Configurable
{
    public const TEMPLATES = ['coming-soon' => 'coming-soon.php', 'maintenance' => 'maintenance.php'];

    private const COOKIE = 'mk_core_preview';

    public function id(): string
    {
        return 'maintenance';
    }

    public function name(): string
    {
        return __('Tryb strony', 'mk-core');
    }

    public function about(): array
    {
        return [
            __('Dla niezalogowanych strona „wkrótce” (200, noindex) albo „prace serwisowe” (503, Retry-After) – szablony coming-soon.php i maintenance.php z motywu.', 'mk-core'),
            __('Stronę widzą zalogowani z wybranymi rolami, kto otworzył link podglądu i zaufane IP; logowanie, panel, AJAX, REST i cron działają zawsze.', 'mk-core'),
            __('Albo żałoba: cała strona w czerni i bieli do wybranej daty, czarna wstążka w rogu, pasek z tekstem.', 'mk-core'),
        ];
    }

    public function state(): array
    {
        if ($this->mourning()) {
            return ['on', __('żałoba włączona', 'mk-core')];
        }

        return match ($this->mode()) {
            'coming-soon' => ['on', __('zaślepka „wkrótce” włączona', 'mk-core')],
            'maintenance' => ['on', __('prace serwisowe włączone', 'mk-core')],
            default => ['on', (string) Settings::get($this, 'mode') === 'mourning'
                ? __('żałoba zakończona – strona normalna', 'mk-core')
                : __('normalna strona dla wszystkich', 'mk-core')],
        };
    }

    public function sections(): array
    {
        return [
            __('Tryb', 'mk-core') => __('Co widzą goście: normalną stronę, zaślepkę z motywu (coming-soon.php, maintenance.php) albo stronę w żałobie. Poniżej tylko ustawienia wybranego trybu.', 'mk-core'),
            __('Treść', 'mk-core') => __('Tytuł i tekst strony wybranej wyżej oraz kontakt pod nimi. Puste pole – tekst domyślny (wyszarzony w polu), pasujący do każdej strony, z datą i bez. Nowa linia w tekście to nowa linia na stronie.', 'mk-core'),
            __('Kto widzi stronę', 'mk-core') => __('Przy zaślepce: oni widzą normalną stronę.', 'mk-core'),
            __('Żałoba', 'mk-core') => __('Cała strona w czerni i bieli, w każdym motywie. Koniec – data wyżej; pusta: do zmiany trybu.', 'mk-core'),
        ];
    }

    public function fields(): array
    {
        $mode = __('Tryb', 'mk-core');
        $who = __('Kto widzi stronę', 'mk-core');
        $mourning = __('Żałoba', 'mk-core');

        return [
            [
                'key' => 'mode',
                'label' => __('Dla gości', 'mk-core'),
                'type' => 'select',
                'default' => '',
                'options' => [
                    '' => __('normalna strona', 'mk-core'),
                    'coming-soon' => __('zaślepka „wkrótce”', 'mk-core'),
                    'maintenance' => __('prace serwisowe', 'mk-core'),
                    'mourning' => __('żałoba – strona w czerni i bieli', 'mk-core'),
                ],
                'hint' => $this->templatesHint(),
                'section' => $mode,
            ],
            [
                'key' => 'until',
                'needs' => 'mode',
                'label' => __('Data', 'mk-core'),
                'type' => 'datetime',
                'default' => '',
                'hint' => __('„wkrótce” – start strony (odliczanie); prace serwisowe – koniec prac (też nagłówek Retry-After); żałoba – jej koniec, potem strona sama wraca do normalnej', 'mk-core'),
                'section' => $mode,
            ],
            [
                'key' => 'soon_title',
                'needs' => 'mode=coming-soon',
                'label' => __('Zaślepka „wkrótce” – tytuł', 'mk-core'),
                'type' => 'text',
                'placeholder' => self::themeTexts()['soon_title'] ?? '',
                'parent' => __('Zaślepka „wkrótce”', 'mk-core'),
                'column' => __('Tytuł', 'mk-core'),
                'section' => __('Treść', 'mk-core'),
            ],
            [
                'key' => 'soon_text',
                'needs' => 'mode=coming-soon',
                'label' => __('Zaślepka „wkrótce” – tekst', 'mk-core'),
                'type' => 'textarea',
                'placeholder' => self::themeTexts()['soon_text'] ?? '',
                'parent' => __('Zaślepka „wkrótce”', 'mk-core'),
                'column' => __('Tekst', 'mk-core'),
                'section' => __('Treść', 'mk-core'),
            ],
            [
                'key' => 'maint_title',
                'needs' => 'mode=maintenance',
                'label' => __('Prace serwisowe – tytuł', 'mk-core'),
                'type' => 'text',
                'placeholder' => self::themeTexts()['maint_title'] ?? '',
                'parent' => __('Prace serwisowe', 'mk-core'),
                'column' => __('Tytuł', 'mk-core'),
                'section' => __('Treść', 'mk-core'),
            ],
            [
                'key' => 'maint_text',
                'needs' => 'mode=maintenance',
                'label' => __('Prace serwisowe – tekst', 'mk-core'),
                'type' => 'textarea',
                'placeholder' => self::themeTexts()['maint_text'] ?? '',
                'parent' => __('Prace serwisowe', 'mk-core'),
                'column' => __('Tekst', 'mk-core'),
                'section' => __('Treść', 'mk-core'),
            ],
            [
                'key' => 'show_phone',
                'needs' => 'mode=coming-soon|maintenance',
                'label' => __('Kontakt – telefon', 'mk-core'),
                'type' => 'checkbox',
                'default' => true,
                'caption' => __('pokaż numer', 'mk-core'),
                'parent' => __('Kontakt', 'mk-core'),
                'column' => __('Telefon', 'mk-core'),
                'section' => __('Treść', 'mk-core'),
            ],
            [
                'key' => 'phone',
                'needs' => 'show_phone',
                'label' => __('Kontakt – numer telefonu', 'mk-core'),
                'type' => 'text',
                'placeholder' => __('np. +48 600 100 200', 'mk-core'),
                'parent' => __('Kontakt', 'mk-core'),
                'column' => __('Numer', 'mk-core'),
                'section' => __('Treść', 'mk-core'),
            ],
            [
                'key' => 'show_email',
                'needs' => 'mode=coming-soon|maintenance',
                'label' => __('Kontakt – przycisk e-mail', 'mk-core'),
                'type' => 'checkbox',
                'default' => true,
                'caption' => __('pokaż przycisk', 'mk-core'),
                'parent' => __('Kontakt', 'mk-core'),
                'column' => __('Przycisk e-mail', 'mk-core'),
                'section' => __('Treść', 'mk-core'),
            ],
            [
                'key' => 'button',
                'needs' => 'show_email',
                'label' => __('Kontakt – tekst przycisku', 'mk-core'),
                'type' => 'text',
                'placeholder' => self::themeTexts()['button'] ?? '',
                'parent' => __('Kontakt', 'mk-core'),
                'column' => __('Tekst', 'mk-core'),
                'section' => __('Treść', 'mk-core'),
            ],
            [
                'key' => 'email',
                'needs' => 'show_email',
                'label' => __('Kontakt – adres e-mail', 'mk-core'),
                'type' => 'email',
                'placeholder' => __('puste – adres administratora strony', 'mk-core'),
                'parent' => __('Kontakt', 'mk-core'),
                'column' => __('Adres e-mail', 'mk-core'),
                'section' => __('Treść', 'mk-core'),
            ],
            [
                'key' => 'roles',
                'needs' => 'mode=coming-soon|maintenance',
                'label' => __('Zalogowani z rolą', 'mk-core'),
                'type' => 'roles',
                // every role – the logged-in see the site; it's narrowed here when needed
                'default' => array_keys(wp_roles()->roles),
                'all' => __('Wszyscy zalogowani', 'mk-core'),
                'section' => $who,
            ],
            [
                'key' => 'preview',
                'needs' => 'mode=coming-soon|maintenance',
                'label' => __('Link podglądu', 'mk-core'),
                'type' => 'slug',
                'default' => '',
                'prefix' => home_url('/?access='),
                'copy' => true,
                'hint' => __('dla klienta – przeglądarka pamięta go 30 dni; zmiana unieważnia wysłane linki', 'mk-core'),
                'section' => $who,
            ],
            [
                'key' => 'ips',
                'needs' => 'mode=coming-soon|maintenance',
                'label' => __('Zaufane IP', 'mk-core'),
                'type' => 'tags',
                'default' => '',
                'hint' => __('te adresy widzą stronę bez logowania (np. biuro)', 'mk-core'),
                'section' => $who,
            ],
            [
                'key' => 'mourning_who',
                'needs' => 'mode=mourning',
                'label' => __('Dla kogo', 'mk-core'),
                'type' => 'select',
                'default' => 'all',
                'options' => [
                    'all' => __('wszyscy – także zalogowani', 'mk-core'),
                    'guests' => __('tylko goście', 'mk-core'),
                ],
                'section' => $mourning,
            ],
            [
                'key' => 'mourning_ribbon',
                'needs' => 'mode=mourning',
                'label' => __('Wstążka', 'mk-core'),
                'type' => 'checkbox',
                'default' => true,
                'caption' => __('czarna wstążka w lewym górnym rogu', 'mk-core'),
                'section' => $mourning,
            ],
            [
                'key' => 'mourning_bar',
                'needs' => 'mode=mourning',
                'label' => __('Pasek u góry', 'mk-core'),
                'type' => 'text',
                'placeholder' => __('puste – bez paska; np. „Z głębokim żalem żegnamy…”', 'mk-core'),
                'section' => $mourning,
            ],
        ];
    }

    /** which of the theme's two templates are there – said by the mode */
    private function templatesHint(): string
    {
        $parts = [];

        foreach (self::TEMPLATES as $file) {
            $parts[] = $file . (locate_template($file) !== '' ? ' ✓' : ' ✗');
        }

        /* translators: %s: the templates and whether the theme has them */
        return sprintf(__('szablony w motywie: %s – brakujący zastąpi prosta strona', 'mk-core'), implode(', ', $parts));
    }

    /**
     * The pages' words when the panel leaves them empty: universal ones – they fit any site, with a date and without;
     * a theme may give its own (the filter mk_core/maintenance/texts).
     */
    public static function themeTexts(): array
    {
        return (array) apply_filters('mk_core/maintenance/texts', [
            'soon_title' => __('Nowa strona już wkrótce', 'mk-core'),
            'soon_text' => __("Trwają ostatnie prace nad stroną.\nZapraszamy już niedługo.", 'mk-core'),
            'maint_title' => __('Trwają prace serwisowe', 'mk-core'),
            'maint_text' => __("Strona jest właśnie aktualizowana.\nPrzepraszamy za utrudnienia i zapraszamy ponownie.", 'mk-core'),
            'button' => __('Napisz wiadomość', 'mk-core'),
            'contact_lead' => __('Masz pytania? Skontaktuj się', 'mk-core'),
            'email' => (string) get_option('admin_email'),
            'phone' => '',
        ]);
    }

    public function mode(): string
    {
        $mode = (string) Settings::get($this, 'mode');

        return isset(self::TEMPLATES[$mode]) ? $mode : '';
    }

    /** the date from the panel (the site's time zone) – null: none */
    public function until(): ?int
    {
        return $this->date('until');
    }

    /** a date field (the site's time zone) as a timestamp – null: empty */
    private function date(string $key): ?int
    {
        $raw = (string) Settings::get($this, $key);
        $date = $raw !== '' ? \DateTimeImmutable::createFromFormat('Y-m-d\TH:i', $raw, wp_timezone()) : false;

        return $date ? $date->getTimestamp() : null;
    }

    /** the mourning: the chosen mode, until its date (none – until the mode is changed) */
    public function mourning(): bool
    {
        if ((string) Settings::get($this, 'mode') !== 'mourning') {
            return false;
        }

        $until = $this->until();

        return $until === null || time() < $until;
    }

    public function boot(): void
    {
        // a preview link of its own from the start – changed in the panel to cancel the old ones
        if ((string) Settings::get($this, 'preview') === '') {
            $stored = Settings::stored($this->id());
            $stored['preview'] = strtolower(wp_generate_password(12, false));
            update_option(Settings::option($this->id()), $stored);
        }

        if ($this->mourning()) {
            // before the gate – so the placeholder pages turn black and white too
            add_action('template_redirect', [$this, 'mourn'], -1);
            add_action('admin_bar_menu', [$this, 'mourningBadge'], 3);
        }

        if ($this->mode() !== '' || $this->mourning()) {
            add_action('wp_head', [$this, 'barStyle']);
            add_action('admin_head', [$this, 'barStyle']);
        }

        if ($this->mode() === '') {
            return;
        }

        add_action('template_redirect', [$this, 'gate'], 0);
        add_action('admin_bar_menu', [$this, 'badge'], 4);
    }

    /** the mourning: the page's HTML gets the grey filter, the sash and the bar – any theme, no template of its own */
    public function mourn(): void
    {
        if (is_feed() || is_robots() || is_trackback() || (Settings::get($this, 'mourning_who') === 'guests' && is_user_logged_in())) {
            return;
        }

        ob_start(function (string $html): string {
            if (stripos($html, '</head>') === false || !preg_match('/<body[^>]*>/i', $html, $body, PREG_OFFSET_CAPTURE)) {
                return $html;
            }

            $ribbon = (bool) Settings::get($this, 'mourning_ribbon');
            $text = trim((string) Settings::get($this, 'mourning_bar'));

            // the filter on the root keeps fixed headers in place; the sash above everything, not clickable
            $style = '<style id="mk-core-mourning">html{filter:grayscale(1)}'
                . '.mk-mourning-bar{position:relative;z-index:99998;box-sizing:border-box;flex:none;align-self:stretch;width:100%;max-width:none;margin:0;padding:9px 16px;font:500 14px/1.4 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;text-align:center;color:#fff;background:#111}'
                . '.mk-mourning-sash{position:fixed;top:0;left:0;z-index:99999;width:120px;height:120px;overflow:hidden;pointer-events:none}'
                . '.mk-mourning-sash::before{content:"";position:absolute;top:30px;left:-42px;width:180px;height:18px;background:#111;transform:rotate(-45deg);box-shadow:0 1px 3px rgba(0,0,0,.3)}'
                . 'body.admin-bar .mk-mourning-sash{top:32px}@media (max-width:782px){body.admin-bar .mk-mourning-sash{top:46px}}'
                . '</style>';
            $top = ($text !== '' ? '<p class="mk-mourning-bar" role="note">' . esc_html($text) . '</p>' : '')
                . ($ribbon ? '<div class="mk-mourning-sash" aria-hidden="true"></div>' : '');

            $at = $body[0][1] + strlen($body[0][0]);
            $html = substr($html, 0, $at) . $top . substr($html, $at);

            return (string) preg_replace('~</head>~i', $style . '</head>', $html, 1);
        });
    }

    /**
     * the badges' measures – level with the environment's (EnvSwitcher): the item 32px, its content under the 3px colour
     * line, a 23px box (3px above and below)
     */
    public function barStyle(): void
    {
        if (!is_admin_bar_showing()) {
            return;
        }

        echo '<style id="mk-core-bar-badge">'
            . '@media screen and (min-width:783px){'
            . '#wpadminbar li#wp-admin-bar-mk-core-maintenance>.ab-item,#wpadminbar li#wp-admin-bar-mk-core-mourning>.ab-item{display:flex!important;align-items:center;box-sizing:border-box;height:32px!important;padding:3px 3px 0!important}'
            . '}'
            . '#wpadminbar .mk-core-bar-badge{display:inline-flex;align-items:center;gap:6px;height:23px;padding:0 9px;border-radius:4px;color:#fff;font-size:12px;font-weight:600;line-height:1}'
            . '#wpadminbar .mk-core-bar-badge__icon{display:block;flex:none;width:14px;height:14px;fill:none;stroke:#fff;stroke-width:2.2;stroke-linecap:round;stroke-linejoin:round}'
            . '</style>';
    }

    /** the admin bar: the mourning is on – a black badge leading here */
    public function mourningBadge(\WP_Admin_Bar $bar): void
    {
        if (!current_user_can(SettingsPage::capability())) {
            return;
        }

        $bar->add_node([
            'parent' => 'top-secondary',
            'id' => 'mk-core-mourning',
            'title' => '<span class="mk-core-bar-badge" style="background:#111;box-shadow:inset 0 0 0 1px rgba(255,255,255,.25)">' . esc_html__('Żałoba', 'mk-core') . '</span>',
            'href' => SettingsPage::url('maintenance'),
            'meta' => ['title' => __('Strona w czerni i bieli', 'mk-core')],
        ]);
    }

    /** a guest gets the theme's page instead of the site */
    public function gate(): void
    {
        // „Zobacz jak gość” (the badge): the placeholder for this one request, whoever asks
        $asGuest = isset($_GET['guest-view']);

        if (is_robots() || (!$asGuest && ($this->previewed() || $this->allowed()))) {
            if (!is_robots() && !is_admin_bar_showing()) {
                add_action('wp_footer', [$this, 'pill']);
            }

            return;
        }

        $mode = $this->mode();
        $until = $this->until();

        nocache_headers();
        header('X-Robots-Tag: noindex, nofollow', true);

        if ($mode === 'maintenance') {
            status_header(503);
            header('Retry-After: ' . ($until && $until > time() ? $until - time() : HOUR_IN_SECONDS));
        } else {
            status_header(200);
        }

        $template = locate_template(self::TEMPLATES[$mode]);

        // other modules (Przewiń do góry) know they are on the placeholder
        if (!defined('CORE_PLACEHOLDER')) {
            define('CORE_PLACEHOLDER', $mode);
        }

        if ($template !== '') {
            include $template;
        } else {
            $this->fallback($mode, $until);
        }

        exit;
    }

    /** the logged-in with a chosen role, or a trusted IP */
    private function allowed(): bool
    {
        $user = wp_get_current_user();

        if ($user->exists() && array_intersect($user->roles, (array) Settings::get($this, 'roles'))) {
            return true;
        }

        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        $trusted = array_filter(array_map('trim', preg_split('/\R/', (string) Settings::get($this, 'ips')) ?: []));

        return $ip !== '' && in_array($ip, $trusted, true);
    }

    /** the preview link: ?access=… sets a cookie for 30 days (and leaves the address clean); the cookie lets in */
    private function previewed(): bool
    {
        $key = (string) Settings::get($this, 'preview');
        $token = hash_hmac('sha256', $key, wp_salt('auth'));

        if ($key !== '' && isset($_GET['access']) && hash_equals($key, (string) $_GET['access'])) {
            setcookie(self::COOKIE, $token, ['expires' => time() + 30 * DAY_IN_SECONDS, 'path' => COOKIEPATH ?: '/', 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax']);
            wp_safe_redirect(remove_query_arg('access'));
            exit;
        }

        return $key !== '' && hash_equals($token, (string) ($_COOKIE[self::COOKIE] ?? ''));
    }

    /** no template in the theme: a plain page of its own – the site's name and one sentence */
    private function fallback(string $mode, ?int $until): void
    {
        $title = $mode === 'maintenance' ? __('Trwają prace serwisowe', 'mk-core') : __('Strona już wkrótce', 'mk-core');
        $text = $mode === 'maintenance'
            /* translators: %s: date and time */
            ? ($until ? sprintf(__('Wracamy %s.', 'mk-core'), wp_date('d.m.Y, H:i', $until)) : __('Wracamy niedługo.', 'mk-core'))
            : __('Zapraszamy wkrótce.', 'mk-core');

        printf(
            '<!doctype html><html lang="pl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>%1$s – %2$s</title><style>body{margin:0;min-height:100vh;display:grid;place-items:center;font:16px/1.5 system-ui,sans-serif;color:#1d2327;background:#f6f7f2;text-align:center;padding:24px}h1{margin:0 0 8px;font-size:28px}p{margin:0;color:#646970}.mk-core-contact{margin-top:28px;padding-top:20px;border-top:1px solid rgba(0,0,0,.08)}.mk-core-contact__lead{margin:0 0 12px;font-size:14px;font-weight:600}.mk-core-contact__links{display:flex;flex-wrap:wrap;justify-content:center;gap:10px}.mk-core-contact__button{display:inline-block;padding:10px 18px;border:1px solid #1d2327;border-radius:4px;color:#1d2327;font-weight:600;text-decoration:none}.mk-core-contact__button--main{background:#1d2327;color:#fff}</style></head><body><main><h1>%1$s</h1><p>%3$s</p><p><small>%2$s</small></p>%4$s</main></body></html>',
            esc_html($title),
            esc_html(get_bloginfo('name')),
            esc_html($text),
            mk_core_maintenance_contact_html()
        );
    }

    /** the admin bar: the site is hidden from guests now – a badge leading here */
    public function badge(\WP_Admin_Bar $bar): void
    {
        if (!is_user_logged_in()) {
            return;
        }

        $label = $this->mode() === 'maintenance' ? __('Prace serwisowe', 'mk-core') : __('Zaślepka', 'mk-core');
        $manage = current_user_can(SettingsPage::capability());

        $bar->add_node([
            'parent' => 'top-secondary',
            'id' => 'mk-core-maintenance',
            'title' => '<span class="mk-core-bar-badge" style="background:#d63638"><svg class="mk-core-bar-badge__icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M10.7 5.1A10.4 10.4 0 0 1 12 5c6.5 0 10 7 10 7a17.6 17.6 0 0 1-2.2 3.2M6.6 6.6A17.3 17.3 0 0 0 2 12s3.5 7 10 7a9.7 9.7 0 0 0 5.4-1.6M9.9 9.9a3 3 0 0 0 4.2 4.2M2 2l20 20"/></svg>' . esc_html($label) . '</span>',
            'href' => $manage ? SettingsPage::url('maintenance') : false,
            'meta' => ['title' => $this->mode() === 'maintenance' ? __('Goście widzą stronę prac serwisowych – Ty widzisz normalną stronę', 'mk-core') : __('Goście widzą zaślepkę „wkrótce” – Ty widzisz normalną stronę', 'mk-core')],
        ]);

        $bar->add_node([
            'parent' => 'mk-core-maintenance',
            'id' => 'mk-core-maintenance-guest',
            'title' => esc_html__('Zobacz jak gość', 'mk-core'),
            'href' => add_query_arg('guest-view', '1', home_url('/')),
        ]);

        if ($manage) {
            $bar->add_node([
                'parent' => 'mk-core-maintenance',
                'id' => 'mk-core-maintenance-settings',
                'title' => esc_html__('Ustawienia trybu strony', 'mk-core'),
                'href' => SettingsPage::url('maintenance'),
            ]);
        }
    }

    /** let in without the admin bar (the preview link, a trusted IP): a small pill – the guests get the placeholder */
    public function pill(): void
    {
        $text = $this->mode() === 'maintenance' ? __('Podgląd – goście widzą prace serwisowe', 'mk-core') : __('Podgląd – goście widzą zaślepkę „wkrótce”', 'mk-core');

        printf(
            '<div style="position:fixed;left:16px;bottom:16px;z-index:99999;display:inline-flex;align-items:center;gap:8px;padding:8px 14px;border-radius:999px;font:600 13px/1.2 system-ui,-apple-system,\'Segoe UI\',Roboto,sans-serif;color:#fff;background:#d63638;box-shadow:0 2px 8px rgba(0,0,0,.2)" role="status"><span aria-hidden="true" style="width:8px;height:8px;border-radius:50%%;background:#fff"></span>%s</div>',
            esc_html($text)
        );
    }
}
