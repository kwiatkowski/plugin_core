<?php

namespace Core\Addons\Login;

use Core\Contracts\Configurable;
use Core\Contracts\Describes;
use Core\Support\Settings;

/**
 * Add-on "Logowanie" (addons/login):
 *  - login under its own address (e.g. /panel/) instead of wp-login.php: /{slug}/ runs wp-login.php; wp-login.php and
 *    wp-admin/ for logged-out visitors → the theme's 404; every link WordPress builds to wp-login.php points to /{slug}/
 *  - the login page's look: logo, page and form background, button colour
 *  - the login page's language: the best match of the browser's Accept-Language among the installed languages; the
 *    language list is hidden then
 *  - Limit prób (Limit): after a few wrong passwords from one IP its logins wait – in place of Limit Login Attempts
 *    Reloaded; the dashboard widget „Próby logowania” shows it
 *  - the session: how many days with and without „Zapamiętaj mnie”, and whether every page load (logged in) pushes the
 *    end of the session forward – once a minute at most, not on AJAX (the admin's heartbeat would keep it alive)
 *
 * Settings → _Core → Logowanie – only there (not in .env: one place to look). Until it's saved in the panel the address
 * comes from the older filter `core/login/slug` (the project plugin).
 */
final class Login implements Configurable, Describes
{
    /** wp-admin entry points that must keep working for logged-out visitors */
    private const PUBLIC_ADMIN = ['admin-ajax.php', 'admin-post.php'];

    private string $slug = '';

    private bool $isLogin = false;

    private bool $isBlocked = false;

    /** „Wygląd formularza: nowoczesny” – fields, button, checkbox and card on the login page in the panel's look */
    private const MODERN_STYLE = '#login{width:360px;padding-top:6vh;}body.login #login h1 a{margin-bottom:28px;}body.login #login form{margin-top:0;padding:32px;border:1px solid #ececec;border-radius:10px;background:#fff;box-shadow:0 1px 2px rgba(0,0,0,.04),0 6px 18px rgba(29,35,39,.06);}body.login #login form p{margin-bottom:18px;}body.login #login label{margin-bottom:6px;font-size:13px;font-weight:600;color:#1d2327;cursor:pointer;}body.login #login .forgetmenot .wp-tooltip{display:none;}body.login #login form .input,body.login #login input[type=text],body.login #login input[type=password],body.login #login input[type=email]{min-height:44px;margin:6px 0 0;padding:0 14px;border:1px solid #c9ccc2;border-radius:4px;background:#fff;box-shadow:none;font-size:15px;color:#1d2327;transition:border-color .15s,box-shadow .15s;}body.login #login form .input:hover,body.login #login input[type=text]:hover,body.login #login input[type=password]:hover{border-color:#a7aaad;}body.login #login form .input:focus,body.login #login input[type=text]:focus,body.login #login input[type=password]:focus,body.login #login input[type=email]:focus{border-color:#50575e;box-shadow:0 0 0 3px rgba(29,35,39,.1);outline:none;}body.login #login .wp-pwd .button.wp-hide-pw{top:6px;height:44px;min-height:44px;width:44px;color:#8c8f94;background:transparent;border:0;box-shadow:none;}body.login #login .wp-pwd .button.wp-hide-pw:hover{color:#1d2327;}body.login #login .wp-pwd .button.wp-hide-pw:focus{color:#1d2327;box-shadow:none;outline:2px solid #50575e;outline-offset:-4px;}body.login #login .forgetmenot{float:none;display:flex;align-items:center;margin:4px 0 22px;}body.login #login .forgetmenot label{margin:0;font-weight:400;font-size:13px;color:#50575e;}body.login #login input[type=checkbox]{appearance:none;width:16px;height:16px;min-width:0;margin:0 8px 0 0;border:1px solid #c9ccc2;border-radius:3px;background:#fff no-repeat center/12px 12px;box-shadow:none;vertical-align:-3px;cursor:pointer;transition:background-color .15s,border-color .15s;}body.login #login input[type=checkbox]::before{content:none;}body.login #login input[type=checkbox]:checked{border-color:#1d2327;background-color:#1d2327;background-image:url("data:image/svg+xml,%3Csvg xmlns=%27http://www.w3.org/2000/svg%27 viewBox=%270 0 12 12%27%3E%3Cpath d=%27M2.5 6.2 5 8.6 9.6 3.6%27 fill=%27none%27 stroke=%27%23fff%27 stroke-width=%271.8%27 stroke-linecap=%27round%27 stroke-linejoin=%27round%27/%3E%3C/svg%3E");}body.login #login input[type=checkbox]:focus-visible{outline:2px solid #50575e;outline-offset:2px;}body.login #login p.submit{float:none;margin:0;}body.login #login .button-primary{float:none;width:100%;min-height:44px;padding:0 16px;border:0;border-radius:4px;background:#1d2327;color:#fff;box-shadow:0 1px 2px rgba(0,0,0,.12);text-shadow:none;font-size:14px;font-weight:600;transition:background-color .15s,filter .15s;}body.login #login .button-primary:hover,body.login #login .button-primary:focus{background:#2c3338;filter:none;}body.login #login .button-primary:focus-visible{outline:2px solid #50575e;outline-offset:2px;box-shadow:none;}body.login #login #login_error,body.login #login .message,body.login #login .notice,body.login #login .success{position:relative;margin:0 0 16px;padding:12px 14px 12px 44px;border:0;border-radius:10px;box-shadow:none;font-size:13px;line-height:1.5;color:#1d2327;background:#f0f0f1;}body.login #login #login_error p,body.login #login .message p,body.login #login .notice p{margin:0;}body.login #login #login_error::before,body.login #login .message::before,body.login #login .notice::before,body.login #login .success::before{content:"i";position:absolute;top:12px;left:14px;display:flex;align-items:center;justify-content:center;width:20px;height:20px;border-radius:50%;font:700 12px/1 Georgia,serif;color:#fff;background:#50575e;}body.login #login #login_error,body.login #login .notice-error{color:#8a2424;background:#fcf0f1;}body.login #login #login_error::before,body.login #login .notice-error::before{content:"!";font-family:inherit;background:#d63638;}body.login #login .notice-success,body.login #login .success{color:#1e4620;background:#edf7ee;}body.login #login .notice-success::before,body.login #login .success::before{content:"\\2713";font-family:inherit;background:#3c8b3c;}body.login #login #login_error a,body.login #login .message a{color:inherit;text-decoration:underline;}body.login #login #nav,body.login #login #backtoblog{margin:16px 0 0;padding:0;text-align:center;font-size:13px;}body.login #login #nav a,body.login #login #backtoblog a{color:#646970;text-decoration:none;}body.login #login #nav a:hover,body.login #login #backtoblog a:hover{color:#1d2327;text-decoration:underline;}body.login .language-switcher{margin-top:20px;}body.login .language-switcher select{min-height:36px;padding:0 28px 0 10px;border:1px solid #c9ccc2;border-radius:4px;}body.login .language-switcher .button{min-height:36px;border:1px solid #c9ccc2;border-radius:4px;color:#1d2327;background:#fff;}';

    /** „Zapamiętaj mnie” of the cookie being set right now – remembered in the session it creates */
    private ?bool $remember = null;

    private ?Limit $limit = null;

    public function id(): string
    {
        return 'login';
    }

    public function name(): string
    {
        return __('Logowanie', 'core');
    }

    public function about(): array
    {
        return [
            __('Logowanie pod własnym adresem (np. /panel/) zamiast wp-login.php; wp-login.php i wp-admin dla niezalogowanych dają stronę 404, linki WordPressa (wylogowanie, reset hasła, maile) prowadzą na nowy adres.', 'core'),
            __('Wygląd strony logowania: logo, kolor tła strony i formularza, kolor przycisku, nowoczesny wygląd formularza zamiast WordPressa, dodatkowe style.', 'core'),
            __('Elementy pod formularzem do ukrycia: przypominanie hasła, link powrotu do strony, link do polityki prywatności, wybór języka.', 'core'),
            __('Długość sesji z „Zapamiętaj mnie” i bez, przedłużanie sesji przy każdym odświeżeniu.', 'core'),
        ];
    }

    /**
     * The tab's own part, above the fields: „Próby logowania” – all the attempts kept (the dashboard's widget: 7 days),
     * the same widget, its filters and pager (assets/js/dashboard.js, the key logins_all)
     */
    public function renderTab(): void
    {
        if (!$this->limit || !current_user_can('manage_options')) {
            return;
        }

        echo '<section id="' . esc_attr(\Core\Modules\Dashboard\DashboardWidget::LOGINS_ALL_ID) . '" class="core-set__card core-logins-all">';
        echo '<header class="core-set__head"><h3>' . esc_html__('Próby logowania', 'core') . '</h3></header>';
        echo '<p class="core-set__section-about">' . esc_html__('Udane i nieudane logowania – wszystkie zapamiętane (ostatnie 100), nowe dochodzą same. Ostatnie 7 dni i wykres – kafel „Próby logowania” na Pulpicie.', 'core') . '</p>';
        echo '<div class="inside">';
        $this->limit->renderWidget(1, 'all', '', '', 'all');
        echo '</div></section>';
    }

    /** the tab's cards: their descriptions (the fields say which card they go to) */
    public function sections(): array
    {
        return [
            __('Ochrona logowania', 'core') => __('Formularz logowania pod własnym adresem zamiast wp-login.php – niezalogowani dostają 404 pod wp-login.php i wp-admin, linki WordPressa prowadzą na nowy adres. Jeden wspólny komunikat błędu nie zdradza, czy login istnieje.', 'core'),
            __('Limit prób', 'core') => __('Po kilku złych hasłach z jednego adresu IP logowanie z niego czeka – formularz, XML-RPC i hasła aplikacji (REST). Zablokowany adres nie wejdzie nawet z dobrym hasłem. Próby i blokady – widget „Próby logowania” w kokpicie, odblokowanie tam albo wp login-unlock.', 'core'),
            __('Pod formularzem', 'core') => __('Co widać pod formularzem logowania. Ukrycie przypominania hasła chowa tylko link „Nie pamiętasz hasła?” – reset hasła nadal działa.', 'core'),
            __('Wygląd strony logowania', 'core') => __('Logo, kolory i formularz strony logowania – puste pole zostawia wygląd WordPressa.', 'core'),
            __('Sesja', 'core') => __('Jak długo trwa sesja po zalogowaniu i dla kogo przedłuża się przy aktywności. Przechwycone ciasteczko omija hasło i 2FA – przy przedłużaniu warto ustawić maksymalny czas. Zmiana działa od następnego logowania albo od najbliższego odświeżenia. Wylogowanie wszystkich – zakładka Użytkownicy.', 'core'),
        ];
    }

    public function state(): array
    {
        return $this->slug !== ''
            ? ['on', sprintf(__('działa – /%s/', 'core'), $this->slug)]
            : ['idle', __('adres logowania niezmieniony (wp-login.php)', 'core')];
    }

    public function fields(): array
    {
        $look = __('Wygląd strony logowania', 'core');
        $below = __('Pod formularzem', 'core');
        $show = __('pokazuj', 'core');
        $session = __('Sesja', 'core');

        return [
            [
                'key' => 'slug',
                'label' => __('Adres', 'core'),
                'type' => 'slug',
                // the older way – the project plugin's filter – until the panel saves its own
                'default' => trim(sanitize_title((string) apply_filters('core/login/slug', '')), '/'),
                'prefix' => home_url('/'),
                // the icon copies the whole address – https://…/panel/
                'copy' => true,
                'section' => __('Ochrona logowania', 'core'),
            ],
            ['key' => 'generic_errors', 'label' => __('Błędy logowania', 'core'), 'type' => 'checkbox', 'default' => true, 'caption' => __('jeden wspólny komunikat', 'core'), 'hint' => __('„nieprawidłowy login lub hasło” – bez zdradzania, czy konto istnieje; ile prób zostało i blokada – z Limitu prób', 'core'), 'section' => __('Ochrona logowania', 'core')],
            ['key' => 'limit', 'label' => __('Limit prób', 'core'), 'type' => 'checkbox', 'default' => true, 'caption' => __('włączony', 'core'), 'hint' => __('wyłączony – dowolnie wiele prób', 'core'), 'section' => __('Limit prób', 'core')],
            ['key' => 'limit_retries', 'label' => __('Próby przed blokadą', 'core'), 'type' => 'number', 'default' => 3, 'min' => 1, 'max' => 50, 'needs' => 'limit', 'hint' => __('złe hasła z jednego adresu IP; licznik zeruje się po 12 h i po udanym logowaniu', 'core'), 'section' => __('Limit prób', 'core')],
            ['key' => 'limit_minutes', 'label' => __('Blokada', 'core'), 'type' => 'number', 'default' => 60, 'min' => 1, 'max' => 1440, 'needs' => 'limit', 'hint' => __('min', 'core'), 'section' => __('Limit prób', 'core')],
            ['key' => 'limit_lockouts', 'label' => __('Dłuższa blokada po', 'core'), 'type' => 'number', 'default' => 2, 'min' => 1, 'max' => 50, 'needs' => 'limit', 'hint' => __('blokadach w ciągu 24 h', 'core'), 'section' => __('Limit prób', 'core')],
            ['key' => 'limit_hours', 'label' => __('Dłuższa blokada', 'core'), 'type' => 'number', 'default' => 24, 'min' => 1, 'max' => 720, 'needs' => 'limit', 'hint' => __('h', 'core'), 'section' => __('Limit prób', 'core')],
            ['key' => 'limit_left', 'label' => __('Zostało prób', 'core'), 'type' => 'checkbox', 'default' => true, 'caption' => __('pokazuj', 'core'), 'caption_off' => __('nie pokazuj', 'core'), 'needs' => 'limit', 'hint' => __('„Zostały 2 próby.” pod błędem logowania', 'core'), 'section' => __('Limit prób', 'core')],
            ['key' => 'limit_trusted', 'label' => __('Zaufane adresy IP', 'core'), 'type' => 'tags', 'default' => '', 'needs' => 'limit', 'placeholder' => '192.168.1.0/24', 'hint' => __('nigdy nie blokowane', 'core'), 'section' => __('Limit prób', 'core')],
            ['key' => 'remember_days', 'label' => __('Z „Zapamiętaj mnie”', 'core'), 'type' => 'number', 'default' => 14, 'max' => 99, 'hint' => __('dni – WordPress: 14; zostaje po zamknięciu przeglądarki', 'core'), 'section' => $session, 'row' => __('„Zapamiętaj mnie”', 'core'), 'column' => __('zaznaczone', 'core')],
            ['key' => 'session_days', 'label' => __('Bez „Zapamiętaj mnie”', 'core'), 'type' => 'number', 'default' => 2, 'max' => 99, 'hint' => __('dni – WordPress: 2; znika po zamknięciu przeglądarki (0,5 = 12 h)', 'core'), 'section' => $session, 'row' => __('„Zapamiętaj mnie”', 'core'), 'column' => __('niezaznaczone', 'core')],
            ['key' => 'sliding', 'label' => __('Przedłużanie sesji', 'core'), 'type' => 'checkbox', 'default' => false, 'caption' => __('każde odświeżenie strony przedłuża sesję', 'core'), 'hint' => __('o tyle dni co przy logowaniu – z „Zapamiętaj mnie” albo bez (to się pamięta)', 'core'), 'section' => $session],
            ['key' => 'sliding_roles', 'label' => __('Dla ról', 'core'), 'type' => 'roles', 'default' => ['administrator'], 'needs' => 'sliding', 'section' => $session],
            ['key' => 'max_days', 'label' => __('Maksymalny czas', 'core'), 'type' => 'number', 'max' => 365, 'placeholder' => __('bez limitu', 'core'), 'needs' => 'sliding', 'hint' => __('dni od zalogowania – potem logowanie od nowa, nawet przy aktywności', 'core'), 'section' => $session],
            ['key' => 'show_lost_password', 'label' => __('Przypominanie hasła', 'core'), 'type' => 'checkbox', 'default' => true, 'caption' => $show, 'section' => $below],
            ['key' => 'show_back_to_site', 'label' => __('Link powrotu do strony', 'core'), 'type' => 'checkbox', 'default' => true, 'caption' => $show, 'section' => $below],
            ['key' => 'show_privacy', 'label' => __('Link do polityki prywatności', 'core'), 'type' => 'checkbox', 'default' => true, 'caption' => $show, 'hint' => __('WordPress pokazuje go, gdy w Ustawieniach → Prywatność jest strona polityki', 'core'), 'section' => $below],
            // the list hidden – the browser's language (of the installed ones), else the site's
            ['key' => 'show_language', 'label' => __('Wybór języka', 'core'), 'type' => 'checkbox', 'default' => false, 'caption' => $show, 'hint' => __('lista języków pod formularzem (gdy zainstalowano więcej niż jeden); ukryta – język przeglądarki, a gdy go nie ma wśród zainstalowanych – język strony', 'core'), 'section' => $below],
            ['key' => 'logo', 'label' => __('Logo', 'core'), 'type' => 'image', 'placeholder' => __('logo WordPressa', 'core'), 'section' => $look, 'row' => __('Logo', 'core'), 'column' => false],
            ['key' => 'logo_width', 'label' => __('Maksymalna szerokość', 'core'), 'type' => 'number', 'default' => 240, 'max' => 360, 'preview' => 'logo', 'hint' => __('px, najwyżej 360; wysokość z proporcji', 'core'), 'section' => $look, 'row' => __('Logo', 'core'), 'column' => __('Maksymalna szerokość', 'core')],
            ['key' => 'background', 'label' => __('Kolor tła strony', 'core'), 'type' => 'color', 'section' => $look, 'parent' => __('Kolory', 'core'), 'column' => __('Tło strony', 'core')],
            ['key' => 'form_background', 'label' => __('Kolor tła formularza', 'core'), 'type' => 'color', 'section' => $look, 'parent' => __('Kolory', 'core'), 'column' => __('Tło formularza', 'core')],
            ['key' => 'button', 'label' => __('Kolor przycisku', 'core'), 'type' => 'color', 'section' => $look, 'parent' => __('Kolory', 'core'), 'column' => __('Przycisk', 'core')],
            ['key' => 'core_style', 'label' => __('Wygląd formularza', 'core'), 'type' => 'checkbox', 'default' => false, 'caption' => __('nowoczesny', 'core'), 'hint' => __('szare pola jak w panelu, przycisk na całą szerokość, karta z cieniem, komunikaty z ikoną – zamiast wyglądu WordPressa; kolory z tej karty mają pierwszeństwo', 'core'), 'section' => $look],
            ['key' => 'custom_css', 'label' => __('Dodatkowe style', 'core'), 'type' => 'code', 'placeholder' => '#login h1 a { width: 200px; }', 'hint' => __('nadpisują wszystko powyżej', 'core'), 'section' => $look],
        ];
    }

    public function boot(): void
    {
        $this->slug = (string) Settings::get($this, 'slug');

        add_action('login_enqueue_scripts', [$this, 'style']);
        add_filter('login_headerurl', static fn (): string => home_url('/'));
        add_filter('login_headertext', static fn (): string => get_bloginfo('name'));

        // the logo as an image – its height from its proportions (a background would need a fixed one); after the
        // theme's own text (a theme filters it too)
        if (Settings::get($this, 'logo') !== '') {
            add_filter('login_headertext', fn (): string => sprintf('<img class="core-login-logo" src="%s" alt="%s">', esc_url((string) Settings::get($this, 'logo')), esc_attr(get_bloginfo('name'))), 99);
        }

        // one common error – last, after the other plugins (attempts left, lockouts) added theirs
        if (Settings::get($this, 'generic_errors')) {
            add_filter('login_errors', [$this, 'genericError'], PHP_INT_MAX);
        }

        // after the one message above – the limit's own (the lockout, the attempts left) goes on top of it
        if (Settings::get($this, 'limit')) {
            $this->limit = new Limit($this);
            $this->limit->register();
        }
        // the language list – only when switched on
        add_filter('login_display_language_dropdown', fn (bool $show): bool => $show && Settings::get($this, 'show_language'));

        // the browser's language only while the list is hidden – with the list the visitor chooses
        if (!Settings::get($this, 'show_language')) {
            add_filter('determine_locale', [$this, 'browserLocale'], 20);
        }

        // the session's length – also for WP-CLI, which can log in too
        add_filter('auth_cookie_expiration', [$this, 'expiration'], 20, 3);
        add_filter('attach_session_information', [$this, 'tagSession']);

        // the session's time left in the admin bar, next to the environment badge
        add_action('admin_bar_menu', [$this, 'sessionNode'], 6);
        add_action('admin_enqueue_scripts', [$this, 'sessionAssets']);
        add_action('wp_enqueue_scripts', [$this, 'sessionAssets']);

        if (Settings::get($this, 'sliding') && !(defined('WP_CLI') && WP_CLI)) {
            add_action('init', [$this, 'extend'], 20);
        }

        if ($this->slug === '' || (defined('WP_CLI') && WP_CLI)) {
            return;
        }

        $this->detect();

        add_action('wp_loaded', [$this, 'route'], 1);

        foreach (['site_url', 'network_site_url', 'wp_redirect'] as $filter) {
            add_filter($filter, [$this, 'filterUrl'], 10);
        }

        // WordPress redirects /login and /wp-login.php to the real login page – that would give the address away
        remove_action('template_redirect', 'wp_redirect_admin_locations', 1000);
        add_action('template_redirect', [$this, 'adminLocations'], 1000);
    }

    /** the limit of attempts – null while switched off */
    public function limit(): ?Limit
    {
        return $this->limit;
    }

    public function slug(): string
    {
        return $this->slug;
    }

    public function url(string $query = ''): string
    {
        return home_url('/' . $this->slug . '/') . ($query !== '' ? '?' . $query : '');
    }

    /** seconds a session lasts – with or without „Zapamiętaj mnie” */
    private function length(bool $remember, int $fallback): int
    {
        $days = (float) Settings::get($this, $remember ? 'remember_days' : 'session_days');

        return $days > 0 ? (int) round($days * DAY_IN_SECONDS) : $fallback;
    }

    public function expiration(int $length, int $userId, bool $remember): int
    {
        $this->remember = $remember;

        // „Maksymalny czas” – never longer than that from the login
        $max = $this->maxLength();

        return $max ? min($this->length($remember, $length), $max) : $this->length($remember, $length);
    }

    /** „Maksymalny czas” in seconds – 0: no limit; only with the sliding session (without it a session ends by its length anyway) */
    private function maxLength(): int
    {
        if (!Settings::get($this, 'sliding')) {
            return 0;
        }

        $days = (float) Settings::get($this, 'max_days');

        return $days > 0 ? (int) round($days * DAY_IN_SECONDS) : 0;
    }

    /** the session keeps whether it was „Zapamiętaj mnie” – extend() needs it */
    public function tagSession(array $session): array
    {
        if ($this->remember !== null) {
            $session['core_remember'] = $this->remember;
        }

        return $session;
    }

    /** a page load of a logged-in user: the session (and its cookie) ends a full length from now */
    public function extend(): void
    {
        if (!is_user_logged_in() || wp_doing_ajax() || wp_doing_cron() || headers_sent()) {
            return;
        }

        $cookie = wp_parse_auth_cookie('', 'logged_in');

        if (!$cookie || empty($cookie['token'])) {
            return;
        }

        $userId = get_current_user_id();

        // only the roles chosen for it (default: administrator)
        if (!array_intersect(wp_get_current_user()->roles, (array) Settings::get($this, 'sliding_roles'))) {
            return;
        }

        $manager = \WP_Session_Tokens::get_instance($userId);
        $session = $manager->get($cookie['token']);

        if (!is_array($session) || empty($session['expiration'])) {
            return;
        }

        // sessions from before this add-on: longer than the short one – it was „Zapamiętaj mnie”
        $remember = (bool) ($session['core_remember'] ?? ((int) $session['expiration'] - (int) ($session['login'] ?? 0) > $this->length(false, 2 * DAY_IN_SECONDS) + HOUR_IN_SECONDS));
        $expiration = time() + $this->length($remember, $remember ? 14 * DAY_IN_SECONDS : 2 * DAY_IN_SECONDS);

        // „Maksymalny czas”: not past that from the login, however active
        if ($this->maxLength() && !empty($session['login'])) {
            $expiration = min($expiration, (int) $session['login'] + $this->maxLength());
        }

        // once a minute is enough
        if ($expiration - (int) $session['expiration'] < MINUTE_IN_SECONDS) {
            return;
        }

        $session['expiration'] = $expiration;
        $manager->update($cookie['token'], $session);
        wp_set_auth_cookie($userId, $remember, is_ssl(), $cookie['token']);
    }

    /** the login page without a language picked from its list: the browser's, when it's installed */
    public function browserLocale(string $locale): string
    {
        global $pagenow;

        if (!$this->isLogin && $pagenow !== 'wp-login.php') {
            return $locale;
        }

        // the list is hidden then, so an old pick (the wp_lang cookie) doesn't count – only one in this very request
        if (!empty($_GET['wp_lang']) || empty($_SERVER['HTTP_ACCEPT_LANGUAGE'])) {
            return $locale;
        }

        $installed = array_unique(array_merge(['en_US'], get_available_languages()));
        $wanted = [];

        // "pl-PL,pl;q=0.9,en;q=0.8" → pl_PL, pl, en – by q, then by order
        foreach (explode(',', (string) $_SERVER['HTTP_ACCEPT_LANGUAGE']) as $i => $part) {
            $bits = explode(';q=', trim($part));
            $tag = str_replace('-', '_', trim($bits[0]));

            if ($tag !== '' && $tag !== '*') {
                $wanted[] = [isset($bits[1]) ? (float) $bits[1] : 1.0, -$i, $tag];
            }
        }

        rsort($wanted);

        foreach ($wanted as [, , $tag]) {
            foreach ($installed as $code) {
                // pl_PL = pl_PL; pl → pl_PL; en_GB → en_GB, else nothing here – a later, wider tag (en) finds en_US
                if (strcasecmp($code, $tag) === 0 || (!str_contains($tag, '_') && stripos($code, $tag . '_') === 0)) {
                    return $code;
                }
            }
        }

        return $locale;
    }

    /** when this user's session ends (timestamp) – 0: no session of WordPress here */
    private static function sessionEnd(): int
    {
        $token = wp_get_session_token();
        $session = $token !== '' ? \WP_Session_Tokens::get_instance(get_current_user_id())->get($token) : null;

        return (int) ($session['expiration'] ?? 0);
    }

    /** „29 d 23:59:59”, under a day „23:59:59” */
    private static function timeLeft(int $seconds): string
    {
        $seconds = max(0, $seconds);
        $days = intdiv($seconds, DAY_IN_SECONDS);
        $hours = intdiv($seconds % DAY_IN_SECONDS, HOUR_IN_SECONDS);
        $minutes = intdiv($seconds % HOUR_IN_SECONDS, MINUTE_IN_SECONDS);

        $clock = sprintf('%02d:%02d:%02d', $hours, $minutes, $seconds % MINUTE_IN_SECONDS);

        return $days > 0 ? sprintf('%d d %s', $days, $clock) : $clock;
    }

    /** the admin bar, right part: a clock and the time left of this session – administrators only */
    public function sessionNode(\WP_Admin_Bar $bar): void
    {
        $end = current_user_can('manage_options') ? self::sessionEnd() : 0;

        if (!$end) {
            return;
        }

        $sliding = (bool) Settings::get($this, 'sliding') && array_intersect(wp_get_current_user()->roles, (array) Settings::get($this, 'sliding_roles'));

        $bar->add_node([
            'id' => 'core-session',
            'parent' => 'top-secondary',
            'title' => sprintf('<span class="ab-icon" aria-hidden="true"></span><span class="core-session__left" data-ends="%d">%s</span>', $end, esc_html(self::timeLeft($end - time()))),
            'href' => current_user_can('manage_options') ? \Core\Modules\Settings\SettingsPage::url($this->id()) : false,
            'meta' => [
                'class' => 'core-session' . ($end - time() < HOUR_IN_SECONDS ? ' is-ending' : ''),
                'title' => sprintf(
                    /* translators: %s: date and time */
                    __('Sesja wygasa %s', 'core'),
                    wp_date('d.m.Y H:i', $end)
                ) . ($sliding ? ' – ' . __('przedłuża się przy aktywności', 'core') : ''),
            ],
        ]);
    }

    /** the clock's look and its countdown (once a minute) – on the admin bar's own files, only where the bar is */
    public function sessionAssets(): void
    {
        if (!is_admin_bar_showing() || !current_user_can('manage_options')) {
            return;
        }

        wp_add_inline_style('admin-bar', '#wpadminbar #wp-admin-bar-core-session > .ab-item{display:flex;align-items:center;gap:2px}'
            . '#wpadminbar #wp-admin-bar-core-session .ab-icon:before{content:"\\f469";top:0;color:#a7aaad}'
            . '#wpadminbar #wp-admin-bar-core-session .core-session__left{font-variant-numeric:tabular-nums}'
            // „Witaj, …”: the account's own box puts it 1px lower than the rest of the bar
            . '#wpadminbar #wp-admin-bar-my-account .display-name{position:relative;top:-1px}'
            . '#wpadminbar #wp-admin-bar-core-session.is-ending .ab-icon:before,#wpadminbar #wp-admin-bar-core-session.is-ending .core-session__left{color:#f0b849}');

        wp_add_inline_script('admin-bar', '(function(){function tick(){var el=document.querySelector("#wp-admin-bar-core-session .core-session__left");if(!el){return;}'
            . 'var s=Math.max(0,parseInt(el.getAttribute("data-ends"),10)-Math.floor(Date.now()/1000)),d=Math.floor(s/86400),p=function(n){return (n<10?"0":"")+n;},c=p(Math.floor(s%86400/3600))+":"+p(Math.floor(s%3600/60))+":"+p(s%60);'
            . 'el.textContent=d>0?d+" d "+c:c;'
            . 'document.getElementById("wp-admin-bar-core-session").classList.toggle("is-ending",s<3600);}'
            . 'document.addEventListener("DOMContentLoaded",tick);setInterval(tick,1000);})();');
    }

    /**
     * Whatever went wrong – one message, so nobody learns whether the login exists or only the password was wrong.
     * „Nie pamiętasz hasła?” for an account that isn't there: as if the e-mail had gone.
     */
    public function genericError(string $html): string
    {
        if (trim(wp_strip_all_tags($html)) === '') {
            return $html;
        }

        $action = sanitize_key((string) ($_REQUEST['action'] ?? 'login'));

        // inactive or expired – said only after a correct password (Accounts\Security), so it tells strangers nothing
        global $errors;

        if ($errors instanceof \WP_Error && array_intersect($errors->get_error_codes(), ['core_inactive', 'core_expired', 'core_locked'])) {
            return $html;
        }

        // a reset link that is wrong or too old says so – it tells nothing about an account
        if (in_array(sanitize_key((string) ($_GET['error'] ?? '')), ['invalidkey', 'expiredkey'], true)) {
            return $html;
        }

        if (in_array($action, ['lostpassword', 'retrievepassword'], true)) {
            return esc_html__('Jeśli takie konto istnieje, wysłaliśmy e-mail z linkiem do zmiany hasła.', 'core');
        }

        return '<strong>' . esc_html__('Błąd:', 'core') . '</strong> ' . esc_html__('nieprawidłowy login lub hasło.', 'core');
    }

    /** which kind of request this is – decided early, from the URL alone */
    private function detect(): void
    {
        $path = (string) wp_parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
        $home = rtrim((string) wp_parse_url(home_url(), PHP_URL_PATH), '/');

        if (untrailingslashit($path) === $home . '/' . $this->slug) {
            $this->isLogin = true;

            return;
        }

        if (preg_match('#/(wp-login|wp-register|wp-signup|wp-activate)\.php$#', $path)) {
            $this->isBlocked = true;
        }
    }

    public function route(): void
    {
        global $pagenow;

        if ($this->isLogin) {
            $path = (string) wp_parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);

            // /panel (no slash) → /panel/, keeping the query
            if (!str_ends_with($path, '/')) {
                wp_safe_redirect($this->url((string) ($_SERVER['QUERY_STRING'] ?? '')), 301);
                exit;
            }

            $pagenow = 'wp-login.php';
            $this->runLogin();
        }

        if ($this->isBlocked || $this->isBlockedAdmin()) {
            $this->notFound();
        }
    }

    private function isBlockedAdmin(): bool
    {
        global $pagenow;

        return is_admin()
            && !is_user_logged_in()
            && !wp_doing_ajax()
            && !wp_doing_cron()
            && !in_array($pagenow, self::PUBLIC_ADMIN, true);
    }

    /** wp-login.php expects these as globals (login_header() reads them with `global`) */
    private function runLogin(): never
    {
        // and $errors – as when wp-login.php runs on its own (login_errors filters read it)
        global $error, $errors, $interim_login, $action, $user_login, $user, $redirect_to;

        require_once ABSPATH . 'wp-login.php';
        exit;
    }

    private function notFound(): never
    {
        nocache_headers();
        wp_safe_redirect(home_url('/404/'), 302);
        exit;
    }

    /** wp-login.php in any URL WordPress builds → /{slug}/ with the same query */
    public function filterUrl(string $url): string
    {
        if (!str_contains($url, 'wp-login.php')) {
            return $url;
        }

        return $this->url((string) wp_parse_url($url, PHP_URL_QUERY));
    }

    /** /admin, /dashboard → wp-admin only for logged-in users; /login stays a 404 */
    public function adminLocations(): void
    {
        if (is_user_logged_in()) {
            wp_redirect_admin_locations();
        }
    }

    /** the login page's own look – only what is set; inline after login.css, so it wins over its rules of the same weight */
    public function style(): void
    {
        $logo = (string) Settings::get($this, 'logo');
        $background = (string) Settings::get($this, 'background');
        $form = (string) Settings::get($this, 'form_background');
        $button = (string) Settings::get($this, 'button');
        // the _Core look first (the form's card: corners, border, shadow) – the colours below win over it (the same weight, later)
        $css = Settings::get($this, 'core_style') ? self::MODERN_STYLE : '';

        if (!Settings::get($this, 'show_lost_password')) {
            $css .= '#login #nav{display:none;}';
        }

        if (!Settings::get($this, 'show_back_to_site')) {
            $css .= '#login #backtoblog{display:none;}';
        }

        if (!Settings::get($this, 'show_privacy')) {
            $css .= '.login .privacy-policy-page-link{display:none;}';
        }

        if ($logo !== '') {
            // WordPress' logo gone, the <img> shown – centred, as wide as set (never wider than the screen)
            $css .= sprintf(
                '#login h1 a{display:flex;justify-content:center;width:auto;height:auto;background:none;text-indent:0;overflow:visible;}#login h1 a img{display:block;width:%dpx;max-width:calc(100vw - 40px);height:auto;}',
                min(360, max(1, (int) Settings::get($this, 'logo_width')))
            );
        }

        if ($background !== '') {
            $css .= sprintf('body.login{background:%s;}', $background);
        }

        if ($form !== '') {
            $css .= sprintf('body.login #login form{background:%s;}', $form);
        }

        if ($button !== '') {
            $css .= sprintf('body.login #login .button-primary{background:%1$s;border-color:%1$s;}body.login #login .button-primary:hover,body.login #login .button-primary:focus{background:%1$s;border-color:%1$s;filter:brightness(.92);}.login a:focus,.login input:focus{border-color:%1$s;box-shadow:0 0 0 1px %1$s;}', $button);
        }

        // the own CSS last – it may change anything above (no „<” in it: Settings cleans it)
        $css .= (string) Settings::get($this, 'custom_css');

        if (trim($css) !== '') {
            wp_add_inline_style('login', $css); // colours went through sanitize_hex_color, the logo through esc_url
        }
    }
}
