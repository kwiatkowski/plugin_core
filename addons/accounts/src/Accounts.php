<?php

namespace Core\Addons\Accounts;

use Core\Contracts\Configurable;
use Core\Contracts\Describes;
use Core\Modules\Settings\SettingsPage;
use Core\Modules\Users\UserActivity;
use Core\Plugin;
use Core\Support\Settings;

/**
 * Add-on "Użytkownicy" (addons/accounts) – for now its tab lists the site's accounts: role, registration, last active
 * (core module `users`), active sessions and two-step login (Wordfence or Two Factor). Administrators first.
 * „Wyloguj wszystkich” ends every session but the current one of whoever clicks it.
 *
 * The id isn't "users" – that is the activity module (Core\Modules\Users\UserActivity), registered with this add-on.
 */
final class Accounts implements Describes, Configurable
{
    /** user meta: this account can't log in (set here, on the list) */
    public const BLOCKED_META = 'core_blocked';

    /** the names no account may get – the first ones a bot tries */
    public const BLOCKED = "admin\nadministrator\nadmin1\nroot\nsysadmin\nwebmaster\nwordpress\nwp\ntest\ndemo\nuser\nguest";

    /** Ochrona kont (Core\Modules\Users\AccountGuard) – a switch here; off: Plugin::boot() leaves it unbooted */
    public const PARTS = ['account-guard' => 'guard'];

    private ?Security $security = null;

    /** more accounts than this (a shop) – only the first ones, with a link to Users */
    private const LIMIT = 200;

    public function id(): string
    {
        return 'accounts';
    }

    public function name(): string
    {
        return __('Użytkownicy', 'core');
    }

    public function about(): array
    {
        return [
            __('Lista kont strony: rola, data rejestracji, ostatnia aktywność, aktywne sesje i logowanie dwuetapowe (2FA – Wordfence albo Two Factor). Administratorzy na górze.', 'core'),
            __('Przycisk „Wyloguj wszystkich” kończy sesje wszystkich użytkowników – poza Twoją bieżącą.', 'core'),
        ];
    }

    public function state(): array
    {
        $total = (int) (count_users()['total_users'] ?? 0);

        /* translators: %d: number of accounts */
        return ['on', sprintf(_n('%d konto', '%d kont', $total, 'core'), $total)];
    }

    /** the tab's cards: their descriptions */
    public function sections(): array
    {
        return [
            __('Konta', 'core') => __('Jakie konta mogą powstać, co widać o nich z zewnątrz i kiedy konto przestaje działać.', 'core'),
            __('Hasła', 'core') => __('Wymóg działa przy zmianie hasła w profilu, dodawaniu konta i resetowaniu – istniejące hasła zostają, jakie są.', 'core'),
            __('Powiadomienia', 'core') => __('O czym i dokąd wtyczka daje znać, gdy coś dzieje się z kontami.', 'core'),
            __('Dostęp z zewnątrz', 'core') => __('Logowanie programów spoza strony – bez przeglądarki i bez 2FA. Panel i strona działają niezależnie od tych przełączników.', 'core'),
        ];
    }

    public function fields(): array
    {
        return [
            [
                'key' => 'guard',
                'label' => __('Ochrona kont', 'core'),
                'type' => 'checkbox',
                'default' => true,
                'caption' => __('włączona', 'core'),
                'hint' => __('nowe konta z najniższą rolą; administrator tylko z serwera', 'core'),
                'section' => __('Konta', 'core'),
            ],
            [
                'key' => 'blocked_names',
                'label' => __('Zablokowane nazwy kont', 'core'),
                'type' => 'tags',
                'default' => self::BLOCKED,
                'needs' => 'guard',
                'hint' => __('bez względu na wielkość liter – nikt nie założy konta o takiej nazwie (panel, rejestracja, REST, WP-CLI); istniejących kont nie zmienia', 'core'),
                'section' => __('Konta', 'core'),
            ],
            [
                'key' => 'hide_logins',
                'label' => __('Loginy przed obcymi', 'core'),
                'type' => 'checkbox',
                'default' => true,
                'caption' => __('ukrywaj', 'core'),
                'hint' => __('bez ?author=1, listy użytkowników w REST API i autorów w mapie strony – dla niezalogowanych', 'core'),
                'section' => __('Konta', 'core'),
            ],
            [
                'key' => 'inactive_days',
                'label' => __('Blokada nieaktywnych', 'core'),
                'type' => 'number',
                'default' => 180,
                'min' => 0,
                'max' => 365,
                'slider' => true,
                'unit' => [__('dzień', 'core'), __('dni', 'core'), __('dni', 'core'), __('wyłączona', 'core')],
                'hint' => __('bez logowania tyle dni – konto (poza administratorami) nie zaloguje się; dostanie komunikat, a administrator strony e-mail; „Aktywuj” na liście', 'core'),
                'section' => __('Konta', 'core'),
            ],
            [
                'key' => 'max_sessions',
                'label' => __('Limit sesji – administratorzy', 'core'),
                'type' => 'number',
                'default' => 2,
                'min' => 0,
                'max' => 10,
                'slider' => true,
                'unit' => [__('sesja', 'core'), __('sesje', 'core'), __('sesji', 'core'), __('bez limitu', 'core')],
                'hint' => __('na konto administratora – logowanie na kolejnym urządzeniu kończy najstarszą sesję', 'core'),
                'section' => __('Konta', 'core'),
            ],
            [
                'key' => 'max_sessions_others',
                'label' => __('Limit sesji – pozostali', 'core'),
                'type' => 'number',
                'default' => 1,
                'min' => 0,
                'max' => 10,
                'slider' => true,
                'unit' => [__('sesja', 'core'), __('sesje', 'core'), __('sesji', 'core'), __('bez limitu', 'core')],
                'hint' => __('na konto bez roli administratora – zalogowanie na innym urządzeniu wylogowuje z poprzedniego', 'core'),
                'section' => __('Konta', 'core'),
            ],
            [
                'key' => 'min_password',
                'label' => __('Minimalna długość hasła', 'core'),
                'type' => 'number',
                'default' => 12,
                'min' => 8,
                'max' => 32,
                'slider' => true,
                'unit' => [__('znak', 'core'), __('znaki', 'core'), __('znaków', 'core')],
                'hint' => __('informacja o tym pod polem hasła w edycji użytkownika i przy resecie', 'core'),
                'section' => __('Hasła', 'core'),
            ],
            [
                'key' => 'notify',
                'label' => __('Powiadomienia o kontach', 'core'),
                'type' => 'checkbox',
                'default' => true,
                'caption' => __('wysyłaj', 'core'),
                'hint' => __('o czym – wybierz niżej; dokąd – e-mail i Slack', 'core'),
                'section' => __('Powiadomienia', 'core'),
            ],
            [
                'key' => 'notify_events',
                'label' => __('Zdarzenia', 'core'),
                'type' => 'choices',
                'default' => Security::EVENTS_DEFAULT,
                'options' => Security::events(),
                'hint' => __('logowanie każdego konta może przysyłać sporo wiadomości', 'core'),
                'needs' => 'notify',
                'section' => __('Powiadomienia', 'core'),
            ],
            // where they go – also the e-mail about an inactive account trying to log in
            [
                'key' => 'notify_email',
                'label' => __('E-mail', 'core'),
                'type' => 'checkbox',
                'default' => true,
                'caption' => __('wysyłaj', 'core'),
                /* translators: %s: the site's admin e-mail */
                'hint' => sprintf(__('do administratora strony: %s (Ustawienia → Ogólne)', 'core'), (string) get_option('admin_email')),
                'needs' => 'notify',
                'section' => __('Powiadomienia', 'core'),
            ],
            [
                'key' => 'notify_slack',
                'label' => __('Slack', 'core'),
                'type' => 'checkbox',
                'default' => true,
                'caption' => __('wysyłaj', 'core'),
                'hint' => class_exists(\Core\Modules\Slack\Notifier::class) && \Core\Modules\Slack\Notifier::fromConfig() ? __('na kanał ze SLACK_HOOK w .env', 'core') : __('brak SLACK_HOOK w .env – nic nie wyśle', 'core'),
                'needs' => 'notify',
                'section' => __('Powiadomienia', 'core'),
            ],
            [
                'key' => 'app_passwords',
                'label' => __('Hasła aplikacji (REST API)', 'core'),
                'type' => 'checkbox',
                'default' => true,
                'caption' => __('pozwalaj', 'core'),
                'hint' => __('osobne hasła dla programów (aplikacja WordPress, n8n, Zapier) logujących się przez REST API; wyłączone – nikt ich nie użyje ani nie utworzy', 'core'),
                'section' => __('Dostęp z zewnątrz', 'core'),
            ],
            [
                'key' => 'xmlrpc',
                'label' => __('XML-RPC', 'core'),
                'type' => 'checkbox',
                'default' => true,
                'caption' => __('pozwalaj', 'core'),
                'hint' => __('stary interfejs xmlrpc.php (stare aplikacje, Jetpack), częsty cel zgadywania haseł; wyłączony – nie przyjmuje poleceń', 'core'),
                'section' => __('Dostęp z zewnątrz', 'core'),
            ],
        ];
    }

    /** the minimum password length – 8 at least */
    public function minPassword(): int
    {
        return max(8, (int) Settings::get($this, 'min_password'));
    }

    /** „Hasło musi mieć co najmniej 12 znaków.” */
    private function passwordRule(): string
    {
        $min = $this->minPassword();

        /* translators: %d: the minimum number of characters */
        return sprintf(_n('Hasło musi mieć co najmniej %d znak.', 'Hasło musi mieć co najmniej %d znaków.', $min, 'core'), $min);
    }

    /** a password too short: in a profile save or a new account (edit_user) */
    public function checkProfilePassword(\WP_Error $errors, bool $update, \stdClass $user): void
    {
        if (!empty($user->user_pass) && mb_strlen((string) $user->user_pass) < $this->minPassword()) {
            $errors->add('pass', '<strong>' . esc_html__('Błąd:', 'core') . '</strong> ' . esc_html($this->passwordRule()), ['form-field' => 'pass1']);
        }
    }

    /** a password too short: the reset form (wp-login.php?action=rp) */
    public function checkResetPassword(\WP_Error $errors): void
    {
        $pass = (string) wp_unslash($_POST['pass1'] ?? '');

        if ($pass !== '' && mb_strlen($pass) < $this->minPassword()) {
            $errors->add('password_too_short', esc_html($this->passwordRule()));
        }
    }

    /** the rule under the password field: the profile, a user's edit, a new user (it moves there with JS) */
    public function passwordNote(): void
    {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;

        if (!$screen || !in_array($screen->id, ['profile', 'user-edit', 'user'], true)) {
            return;
        }

        printf(
            '<script>(function(){var t=%s;document.querySelectorAll(".wp-pwd").forEach(function(w){if(w.parentNode.querySelector(".core-password-rule")){return;}var p=document.createElement("p");p.className="description core-password-rule";p.textContent=t;w.parentNode.insertBefore(p,w.nextSibling);});})();</script>',
            wp_json_encode($this->passwordRule())
        );
    }

    /** the rule on the reset form, above its button */
    public function resetNote(): void
    {
        echo '<p class="description core-password-rule">' . esc_html($this->passwordRule()) . '</p>';
    }

    /** @return string[] the blocked names, lower case */
    public function blockedNames(): array
    {
        $names = preg_split('/[\s,;]+/', strtolower((string) Settings::get($this, 'blocked_names'))) ?: [];

        return array_values(array_unique(array_filter(array_map('sanitize_user', $names))));
    }

    public function boot(): void
    {
        add_action('admin_post_core_logout_all', [$this, 'logoutAll']);
        add_action('wp_ajax_core_logout_user', [$this, 'logoutUser']);
        add_action('wp_ajax_core_set_password', [$this, 'setPassword']);
        add_action('wp_ajax_core_block_user', [$this, 'blockUser']);

        add_action('wp_ajax_core_end_session', [$this, 'endSession']);
        add_action('wp_ajax_core_force_password', [$this, 'forcePasswordAjax']);
        add_action('wp_ajax_core_activate', [$this, 'activate']);
        add_action('wp_ajax_core_set_expiry', [$this, 'setExpiry']);
        add_action('wp_ajax_core_set_role', [$this, 'setRole']);

        // blocked / expired / inactive accounts, a forced password change, hidden logins, notifications, app passwords
        $this->security = new Security($this);
        $this->security->register();
        add_action('admin_enqueue_scripts', [$this, 'assets']);

        // a minimum password length – checked on the server, said by the field
        if ($this->minPassword() > 0) {
            add_action('user_profile_update_errors', [$this, 'checkProfilePassword'], 10, 3);
            add_action('validate_password_reset', [$this, 'checkResetPassword']);
            add_action('admin_print_footer_scripts', [$this, 'passwordNote']);
            add_action('resetpass_form', [$this, 'resetNote']);
        }

        // with Ochrona kont: WordPress refuses these names wherever an account is made (wp_insert_user)
        if (Settings::get($this, 'guard')) {
            add_filter('illegal_user_logins', fn (array $logins): array => array_values(array_unique(array_merge($logins, $this->blockedNames()))));
        }
    }

    /** a role's icon (a dashicon) – the known ones, else a person */
    private static function roleIcon(string $role): string
    {
        return [
            'administrator' => 'shield-alt',
            'editor' => 'edit',
            'author' => 'welcome-write-blog',
            'contributor' => 'format-aside',
            'subscriber' => 'id',
            'shop_manager' => 'store',
            'customer' => 'cart',
            'wpseo_manager' => 'chart-line',
            'wpseo_editor' => 'chart-bar',
        ][$role] ?? 'admin-users';
    }

    /** the list's script, on the settings page only */
    public function assets(string $hook): void
    {
        if ($hook !== 'settings_page_' . SettingsPage::SLUG) {
            return;
        }

        $file = 'addons/accounts/assets/accounts.js';

        wp_enqueue_script('core-accounts', Plugin::instance()->url($file), ['core-notice'], Plugin::instance()->assetVersion($file), true);
        wp_localize_script('core-accounts', 'coreAccounts', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('core_accounts'),
            'min' => $this->minPassword(),
            /* translators: %d: the minimum number of characters */
            'minText' => sprintf(__('najmniej %d', 'core'), $this->minPassword()),
            'you' => __('Ty', 'core'),
            'on' => __('włączone', 'core'),
            'off' => __('brak', 'core'),
            'of' => __('z', 'core'),
            'prev' => __('Poprzednia strona', 'core'),
            'next' => __('Następna strona', 'core'),
            /* translators: %d: a page number */
            'pageLabel' => __('Strona %d', 'core'),
            /* translators: %s: a login */
            'passwordFor' => __('Nowe hasło – %s', 'core'),
            /* translators: %s: a login */
            'logoutUser' => __('Wyloguj %s', 'core'),
            'logoutOthers' => __('Wyloguj Cię z innych urządzeń', 'core'),
            /* translators: %s: a login */
            'confirmLogout' => __('Wylogować %s ze wszystkich urządzeń?', 'core'),
            'confirmOthers' => __('Wylogować Cię ze wszystkich innych urządzeń? Ta przeglądarka zostaje zalogowana.', 'core'),
            'logoutOk' => __('Wyloguj', 'core'),
            /* translators: %s: a login */
            'blockUser' => __('Zablokuj logowanie: %s', 'core'),
            /* translators: %s: a login */
            'unblockUser' => __('Odblokuj logowanie: %s', 'core'),
            'blockSelf' => __('Własnego konta nie zablokujesz', 'core'),
            /* translators: %s: a login */
            'confirmBlock' => __('Zablokować logowanie %s? Konto zostanie wylogowane ze wszystkich urządzeń i nie zaloguje się, dopóki go nie odblokujesz.', 'core'),
            'blockOk' => __('Zablokuj', 'core'),
            'blocked' => __('zablokowane', 'core'),
            'inactive' => __('nieaktywne', 'core'),
            'expired' => __('wygasło', 'core'),
            /* translators: %s: date */
            'until' => __('do %s', 'core'),
            'force' => __('zmiana hasła', 'core'),
            'roles' => array_values(array_filter(array_map(fn (string $slug, string $name): ?array => $slug === 'administrator' && Settings::get($this, 'guard') ? null : ['slug' => $slug, 'name' => translate_user_role($name)], array_keys(wp_roles()->get_names()), wp_roles()->get_names()))),
            'search' => __('Szukaj: login, nazwa, e-mail', 'core'),
            'filters' => [
                '' => __('Wszystkie', 'core'),
                'online' => __('Online', 'core'),
                'admins' => __('Administratorzy', 'core'),
                'blocked' => __('Zablokowane', 'core'),
                'inactive' => __('Nieaktywne', 'core'),
                'temporary' => __('Tymczasowe', 'core'),
                'force' => __('Do zmiany hasła', 'core'),
                'no2fa' => __('Bez 2FA', 'core'),
            ],
            'nothing' => __('Brak kont spełniających warunki.', 'core'),
            'more' => __('Więcej', 'core'),
            'activate' => __('Aktywuj konto', 'core'),
            'forceOn' => __('Wymuś zmianę hasła przy logowaniu', 'core'),
            'forceOff' => __('Nie wymagaj zmiany hasła', 'core'),
            'expiry' => __('Ważne do…', 'core'),
            'changeRole' => __('Zmień rolę…', 'core'),
            /* translators: %s: login */
            'confirmForce' => __('Wymusić zmianę hasła dla %s? Konto zostanie wylogowane, a przy logowaniu ustawi nowe hasło.', 'core'),
            'forceOk' => __('Wymuś', 'core'),
            /* translators: %d: how many accounts */
            'confirmBulkForce' => __('Wymusić zmianę hasła dla zaznaczonych kont (%d)? Zostaną wylogowane. Twojego konta to nie dotyczy.', 'core'),
            /* translators: %d: how many accounts */
            'confirmBulkActivate' => __('Aktywować zaznaczone konta (%d)?', 'core'),
            'activateOk' => __('Aktywuj', 'core'),
            /* translators: %s: login, or how many */
            'roleTitle' => __('Rola – %s', 'core'),
            /* translators: %d: how many accounts */
            'roleMany' => __('zaznaczone konta (%d)', 'core'),
            'roleNote' => __('Własnej roli nie zmienisz. Administratora nadaje się tylko z serwera, gdy Ochrona kont jest włączona.', 'core'),
            'roleOk' => __('Zmień rolę', 'core'),
            /* translators: %s: login */
            'expiryTitle' => __('Ważność konta – %s', 'core'),
            'expiryNote' => __('Po tym dniu konto się wyloguje i nie zaloguje – z komunikatem, że wygasło. Puste pole – konto bez daty ważności.', 'core'),
            'expiryOk' => __('Zapisz', 'core'),
            'expiryClear' => __('Bez daty', 'core'),
            'sessionsTitle' => __('Sesje', 'core'),
            'thisBrowser' => __('ta przeglądarka', 'core'),
            'loggedIn' => __('zalogowano', 'core'),
            'validTo' => __('ważna do', 'core'),
            'endSession' => __('Zakończ sesję', 'core'),
            'apps' => __('Hasła aplikacji', 'core'),
            'noSessions' => __('Brak aktywnych sesji.', 'core'),
            /* translators: %d: how many accounts are ticked */
            'ticked' => __('Zaznaczone: %d', 'core'),
            /* translators: %d: how many accounts */
            'confirmBulkLogout' => __('Wylogować zaznaczone konta (%d) ze wszystkich urządzeń? Twoja bieżąca sesja zostaje.', 'core'),
            /* translators: %d: how many accounts */
            'confirmBulkBlock' => __('Zablokować logowanie zaznaczonych kont (%d)? Zostaną wylogowane. Twojego konta to nie dotyczy.', 'core'),
            /* translators: %d: how many accounts */
            'confirmBulkUnblock' => __('Odblokować logowanie zaznaczonych kont (%d)?', 'core'),
            'unblockOk' => __('Odblokuj', 'core'),
            /* translators: 1: done, 2: all */
            'bulkDone' => __('Gotowe: %1$d z %2$d.', 'core'),
            'tick' => __('Zaznacz %s', 'core'),
            'newPassword' => __('Nowe hasło', 'core'),
            'showHide' => __('Pokaż / ukryj hasło', 'core'),
            'copy' => __('Kopiuj hasło', 'core'),
            'copied' => __('Skopiowano hasło.', 'core'),
            'copyError' => __('Nie udało się skopiować – hasło jest zaznaczone, skopiuj je ręcznie.', 'core'),
            'generate' => __('Generuj', 'core'),
            'note' => __('Konto zostanie wylogowane ze wszystkich urządzeń, a użytkownik dostanie e-mail o zmianie hasła. Przekaż mu hasło bezpiecznym kanałem.', 'core'),
            'cancel' => __('Anuluj', 'core'),
            'save' => __('Zapisz hasło', 'core'),
            'error' => __('Coś poszło nie tak – spróbuj jeszcze raz.', 'core'),
        ]);
    }

    /** the account an AJAX call is about – after the rights (this page's and to edit that user) and the nonce */
    private function target(): \WP_User
    {
        $user = get_userdata((int) ($_POST['user'] ?? 0));

        if (!current_user_can(SettingsPage::capability()) || !check_ajax_referer('core_accounts', '_wpnonce', false) || !$user || !current_user_can('edit_user', $user->ID)) {
            wp_send_json_error(['message' => __('Brak uprawnień.', 'core')], 403);
        }

        return $user;
    }



    /** AJAX: an account blocked (logged out everywhere, no login) or unblocked – never your own */
    public function blockUser(): void
    {
        $user = $this->target();
        $block = !empty($_POST['block']);

        if ($user->ID === get_current_user_id()) {
            wp_send_json_error(['message' => __('Nie możesz zablokować własnego konta.', 'core')], 400);
        }

        if ($block) {
            update_user_meta($user->ID, self::BLOCKED_META, 1);
            \WP_Session_Tokens::get_instance($user->ID)->destroy_all();
            /* translators: %s: a login */
            $message = sprintf(__('Zablokowano logowanie: %s (wylogowano ze wszystkich urządzeń).', 'core'), $user->user_login);
        } else {
            delete_user_meta($user->ID, self::BLOCKED_META);
            /* translators: %s: a login */
            $message = sprintf(__('Odblokowano logowanie: %s.', 'core'), $user->user_login);
        }

        wp_send_json_success([
            'blocked' => $block,
            'sessions' => count(\WP_Session_Tokens::get_instance($user->ID)->get_all()),
            'message' => $message,
        ]);
    }

    /** AJAX: one session of an account ended (its id – the hash WordPress keeps it under) */
    public function endSession(): void
    {
        $user = $this->target();
        $id = sanitize_text_field((string) ($_POST['session'] ?? ''));
        $stored = get_user_meta($user->ID, 'session_tokens', true);

        if (!is_array($stored) || !isset($stored[$id])) {
            wp_send_json_error(['message' => __('Tej sesji już nie ma.', 'core')], 404);
        }

        unset($stored[$id]);
        $stored ? update_user_meta($user->ID, 'session_tokens', $stored) : delete_user_meta($user->ID, 'session_tokens');

        wp_send_json_success(['sessionList' => Security::sessions($user), 'message' => __('Zakończono sesję.', 'core')]);
    }

    /** AJAX: „zmień hasło przy następnym logowaniu” on / off – on logs the account out, so the next login is soon */
    public function forcePasswordAjax(): void
    {
        $user = $this->target();
        $on = !empty($_POST['on']);

        if ($user->ID === get_current_user_id()) {
            wp_send_json_error(['message' => __('Własne hasło zmień w profilu.', 'core')], 400);
        }

        if ($on) {
            update_user_meta($user->ID, Security::FORCE_PASSWORD, 1);
            \WP_Session_Tokens::get_instance($user->ID)->destroy_all();
        } else {
            delete_user_meta($user->ID, Security::FORCE_PASSWORD);
        }

        wp_send_json_success([
            'force' => $on,
            'sessionList' => Security::sessions($user),
            /* translators: %s: login */
            'message' => sprintf($on ? __('%s zmieni hasło przy następnym logowaniu (wylogowano).', 'core') : __('%s nie musi zmieniać hasła.', 'core'), $user->user_login),
        ]);
    }

    /** AJAX: an inactive account active again – its inactivity counts from now */
    public function activate(): void
    {
        $user = $this->target();

        update_user_meta($user->ID, Security::ACTIVATED, time());

        /* translators: %s: login */
        wp_send_json_success(['inactive' => false, 'message' => sprintf(__('Aktywowano konto %s.', 'core'), $user->user_login)]);
    }

    /** AJAX: a temporary account – valid until the end of a day (Y-m-d), '' – for good */
    public function setExpiry(): void
    {
        $user = $this->target();
        $date = sanitize_text_field((string) ($_POST['date'] ?? ''));

        if ($user->ID === get_current_user_id()) {
            wp_send_json_error(['message' => __('Własnemu kontu nie ustawisz daty ważności.', 'core')], 400);
        }

        if ($date === '') {
            delete_user_meta($user->ID, Security::EXPIRES);
        } else {
            $end = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, wp_timezone());

            if (!$end) {
                wp_send_json_error(['message' => __('Nieprawidłowa data.', 'core')], 400);
            }

            update_user_meta($user->ID, Security::EXPIRES, $end->setTime(23, 59, 59)->getTimestamp());
        }

        $until = Security::expires($user);

        wp_send_json_success([
            'expires' => $until,
            'expiresText' => $until ? wp_date('d.m.Y', $until) : '',
            'expiresDate' => $until ? wp_date('Y-m-d', $until) : '',
            'expired' => Security::expired($user),
            /* translators: 1: login, 2: date */
            'message' => $until ? sprintf(__('Konto %1$s ważne do %2$s.', 'core'), $user->user_login, wp_date('d.m.Y', $until)) : sprintf(__('Konto %s bez daty ważności.', 'core'), $user->user_login),
        ]);
    }

    /** AJAX: another role – an existing one, not administrator while Ochrona kont is on, never your own */
    public function setRole(): void
    {
        $user = $this->target();
        $role = sanitize_key((string) ($_POST['role'] ?? ''));
        $names = wp_roles()->get_names();

        if ($user->ID === get_current_user_id()) {
            wp_send_json_error(['message' => __('Własnej roli nie zmienisz.', 'core')], 400);
        }

        if (!isset($names[$role]) || ($role === 'administrator' && Settings::get($this, 'guard'))) {
            wp_send_json_error(['message' => __('Tej roli nie można nadać – administratora nadaje się tylko z serwera.', 'core')], 400);
        }

        $user->set_role($role);

        wp_send_json_success([
            'roles' => [['slug' => sanitize_html_class($role), 'name' => translate_user_role($names[$role]), 'icon' => self::roleIcon($role)]],
            'admin' => $role === 'administrator' ? 1 : 0,
            /* translators: 1: login, 2: role */
            'message' => sprintf(__('%1$s: rola %2$s.', 'core'), $user->user_login, translate_user_role($names[$role])),
        ]);
    }

    /** AJAX: one account logged out everywhere – or, for yourself, everywhere but here */
    public function logoutUser(): void
    {
        $user = $this->target();
        $manager = \WP_Session_Tokens::get_instance($user->ID);

        if ($user->ID === get_current_user_id()) {
            $manager->destroy_others(wp_get_session_token());
            $message = __('Wylogowano Cię z innych urządzeń.', 'core');
        } else {
            $manager->destroy_all();
            /* translators: %s: a login */
            $message = sprintf(__('Wylogowano %s ze wszystkich urządzeń.', 'core'), $user->user_login);
        }

        wp_send_json_success(['sessions' => count($manager->get_all()), 'message' => $message]);
    }

    /** AJAX: a new password for an account – the length rule, WordPress' own update (its e-mail, the cookie of yours) */
    public function setPassword(): void
    {
        $user = $this->target();
        $password = (string) wp_unslash($_POST['password'] ?? '');

        if (mb_strlen($password) < $this->minPassword()) {
            wp_send_json_error(['message' => $this->passwordRule()], 400);
        }

        if (str_contains($password, '\\')) {
            wp_send_json_error(['message' => __('Hasło nie może zawierać znaku „\\”.', 'core')], 400);
        }

        $result = wp_update_user(['ID' => $user->ID, 'user_pass' => $password]);
        delete_user_meta($user->ID, Security::FORCE_PASSWORD);

        if (is_wp_error($result)) {
            wp_send_json_error(['message' => $result->get_error_message()], 400);
        }

        // the old cookies are dead with the old password – their sessions out of the count too (yours stays)
        $manager = \WP_Session_Tokens::get_instance($user->ID);

        if ($user->ID === get_current_user_id()) {
            $manager->destroy_others(wp_get_session_token());
        } else {
            $manager->destroy_all();
        }

        /* translators: %s: a login */
        wp_send_json_success(['sessions' => count($manager->get_all()), 'message' => sprintf(__('Zmieniono hasło: %s.', 'core'), $user->user_login)]);
    }

    /** every session of every user ends – but the current one of whoever asked */
    public function logoutAll(): void
    {
        if (!current_user_can(SettingsPage::capability()) || !check_admin_referer('core_logout_all')) {
            wp_die(esc_html__('Brak uprawnień.', 'core'), 403);
        }

        $me = get_current_user_id();

        foreach (get_users(['fields' => 'ID']) as $id) {
            $manager = \WP_Session_Tokens::get_instance((int) $id);

            if ((int) $id === $me) {
                $manager->destroy_others(wp_get_session_token());
            } else {
                $manager->destroy_all();
            }
        }

        wp_safe_redirect(add_query_arg('core-notice', 'logged-out', SettingsPage::url($this->id())));
        exit;
    }

    /** two-step login of a user: true / false, null – no plugin that knows */
    private static function twoFactor(\WP_User $user): ?bool
    {
        if (class_exists(\WordfenceLS\Controller_Users::class)) {
            return (bool) \WordfenceLS\Controller_Users::shared()->has_2fa_active($user);
        }

        if (class_exists(\Two_Factor_Core::class)) {
            return (bool) \Two_Factor_Core::is_user_using_two_factor($user->ID);
        }

        return null;
    }

    /** @return string[] the user's roles by their display names */
    private static function roles(\WP_User $user): array
    {
        $names = wp_roles()->get_names();

        return array_map(static fn (string $role): string => translate_user_role($names[$role] ?? $role), $user->roles);
    }

    /** the tab: the accounts */
    /** Ochrona kont first, the accounts under it, the buttons at the bottom */
    public function renderTabLast(): bool
    {
        return true;
    }

    /** „Wyloguj wszystkich” – its form, outside the settings' one */
    public function renderTabForms(): void
    {
        echo '<form id="core-logout-all" method="post" action="' . esc_url(admin_url('admin-post.php')) . '" hidden>';
        echo '<input type="hidden" name="action" value="core_logout_all">';
        wp_nonce_field('core_logout_all', '_wpnonce', false);
        echo '</form>';
    }

    public function renderTab(): void
    {
        $window = (int) apply_filters('core/users/online_window', 300);
        $total = (int) (count_users()['total_users'] ?? 0);
        $users = get_users(['orderby' => 'registered', 'order' => 'DESC', 'number' => self::LIMIT]);
        $more = $total > count($users);
        $names = wp_roles()->get_names();
        $me = get_current_user_id();
        $rows = [];

        foreach ($users as $user) {
            $seen = (int) get_user_meta($user->ID, UserActivity::META_KEY, true);
            $registered = (int) strtotime($user->user_registered . ' UTC');

            $rows[] = [
                'id' => $user->ID,
                'login' => $user->user_login,
                'name' => $user->display_name !== $user->user_login ? $user->display_name : '',
                'email' => $user->user_email,
                'edit' => (string) get_edit_user_link($user->ID),
                'admin' => in_array('administrator', $user->roles, true) ? 1 : 0,
                'roles' => array_map(static fn (string $role): array => [
                    'slug' => sanitize_html_class($role),
                    'name' => translate_user_role($names[$role] ?? $role),
                    'icon' => self::roleIcon($role),
                ], array_values($user->roles)),
                'registered' => $registered,
                'registeredText' => $registered ? wp_date('d.m.Y', $registered) : '',
                'seen' => $seen,
                'seenText' => $seen ? wp_date('d.m.Y H:i', $seen) : '',
                /* translators: %s: time since, e.g. "2 dni" */
                'ago' => $seen ? sprintf(__('%s temu', 'core'), human_time_diff($seen)) : '',
                'online' => $seen && $seen >= time() - $window,
                'sessions' => count($sessionList = Security::sessions($user)),
                'sessionList' => $sessionList,
                'apps' => class_exists(\WP_Application_Passwords::class) ? count(\WP_Application_Passwords::get_user_application_passwords($user->ID)) : 0,
                'twofa' => self::twoFactor($user),
                'blocked' => (bool) get_user_meta($user->ID, self::BLOCKED_META, true),
                'inactive' => $this->security->inactive($user),
                'expires' => Security::expires($user),
                'expiresText' => Security::expires($user) ? wp_date('d.m.Y', Security::expires($user)) : '',
                'expiresDate' => Security::expires($user) ? wp_date('Y-m-d', Security::expires($user)) : '',
                'expired' => Security::expired($user),
                'force' => (bool) get_user_meta($user->ID, Security::FORCE_PASSWORD, true),
                'me' => $user->ID === $me,
            ];
        }

        include __DIR__ . '/../views/tab.php';
    }
}
