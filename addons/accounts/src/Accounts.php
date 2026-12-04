<?php

namespace MKCore\Addons\Accounts;

use MKCore\Contracts\Configurable;
use MKCore\Contracts\Describes;
use MKCore\Modules\Settings\SettingsPage;
use MKCore\Modules\Users\UserActivity;
use MKCore\Plugin;
use MKCore\Support\Settings;

/**
 * Add-on "Użytkownicy" (addons/accounts) – for now its tab lists the site's accounts: role, registration, last active
 * (core module `users`), active sessions and two-step login (Wordfence or Two Factor). Administrators first.
 * „Wyloguj wszystkich” ends every session but the current one of whoever clicks it.
 *
 * The id isn't "users" – that is the activity module (MKCore\Modules\Users\UserActivity), registered with this add-on.
 */
final class Accounts implements Describes, Configurable
{
    /** user meta: this account can't log in (set here, on the list) */
    public const BLOCKED_META = 'mk_core_blocked';

    /** the names no account may get – the first ones a bot tries */
    public const BLOCKED = "admin\nadministrator\nadmin1\nroot\nsysadmin\nwebmaster\nwordpress\nwp\ntest\ndemo\nuser\nguest";

    /** Ochrona kont (MKCore\Modules\Users\AccountGuard) – a switch here; off: Plugin::boot() leaves it unbooted */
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
        return __('Użytkownicy', 'mk-core');
    }

    public function about(): array
    {
        return [
            __('Lista kont strony: rola, data rejestracji, ostatnia aktywność, aktywne sesje i logowanie dwuetapowe (2FA – Wordfence albo Two Factor). Administratorzy na górze.', 'mk-core'),
            __('Przycisk „Wyloguj wszystkich” kończy sesje wszystkich użytkowników – poza Twoją bieżącą.', 'mk-core'),
        ];
    }

    public function state(): array
    {
        $total = (int) (count_users()['total_users'] ?? 0);

        /* translators: %d: number of accounts */
        return ['on', sprintf(_n('%d konto', '%d kont', $total, 'mk-core'), $total)];
    }

    /** the tab's cards: their descriptions */
    public function sections(): array
    {
        return [
            __('Konta', 'mk-core') => __('Jakie konta mogą powstać, co widać o nich z zewnątrz i kiedy konto przestaje działać.', 'mk-core'),
            __('Hasła', 'mk-core') => __('Wymóg działa przy zmianie hasła w profilu, dodawaniu konta i resetowaniu – istniejące hasła zostają, jakie są.', 'mk-core'),
            __('Powiadomienia', 'mk-core') => __('O czym i dokąd wtyczka daje znać, gdy coś dzieje się z kontami.', 'mk-core'),
            __('Dostęp z zewnątrz', 'mk-core') => __('Logowanie programów spoza strony – bez przeglądarki i bez 2FA. Panel i strona działają niezależnie od tych przełączników.', 'mk-core'),
        ];
    }

    public function fields(): array
    {
        return [
            [
                'key' => 'guard',
                'label' => __('Ochrona kont', 'mk-core'),
                'type' => 'checkbox',
                'default' => true,
                'caption' => __('włączona', 'mk-core'),
                'hint' => __('nowe konta z najniższą rolą; administrator tylko z serwera', 'mk-core'),
                'section' => __('Konta', 'mk-core'),
            ],
            [
                'key' => 'blocked_names',
                'label' => __('Zablokowane nazwy kont', 'mk-core'),
                'type' => 'tags',
                'default' => self::BLOCKED,
                'needs' => 'guard',
                'hint' => __('bez względu na wielkość liter – nikt nie założy konta o takiej nazwie (panel, rejestracja, REST, WP-CLI); istniejących kont nie zmienia', 'mk-core'),
                'section' => __('Konta', 'mk-core'),
            ],
            [
                'key' => 'hide_logins',
                'label' => __('Loginy przed obcymi', 'mk-core'),
                'type' => 'checkbox',
                'default' => true,
                'caption' => __('ukrywaj', 'mk-core'),
                'hint' => __('bez ?author=1, listy użytkowników w REST API i autorów w mapie strony – dla niezalogowanych', 'mk-core'),
                'section' => __('Konta', 'mk-core'),
            ],
            [
                'key' => 'inactive_days',
                'label' => __('Blokada nieaktywnych', 'mk-core'),
                'type' => 'number',
                'default' => 180,
                'min' => 0,
                'max' => 365,
                'slider' => true,
                'unit' => [__('dzień', 'mk-core'), __('dni', 'mk-core'), __('dni', 'mk-core'), __('wyłączona', 'mk-core')],
                'hint' => __('bez logowania tyle dni – konto (poza administratorami) nie zaloguje się; dostanie komunikat, a administrator strony e-mail; „Aktywuj” na liście', 'mk-core'),
                'section' => __('Konta', 'mk-core'),
            ],
            [
                'key' => 'max_sessions',
                'label' => __('Limit sesji', 'mk-core'),
                'type' => 'number',
                'default' => 2,
                'min' => 0,
                'max' => 10,
                'slider' => true,
                'unit' => [__('sesja', 'mk-core'), __('sesje', 'mk-core'), __('sesji', 'mk-core'), __('bez limitu', 'mk-core')],
                'hint' => __('na konto – logowanie na kolejnym urządzeniu kończy najstarszą sesję', 'mk-core'),
                'section' => __('Konta', 'mk-core'),
            ],
            [
                'key' => 'min_password',
                'label' => __('Minimalna długość hasła', 'mk-core'),
                'type' => 'number',
                'default' => 12,
                'min' => 8,
                'max' => 32,
                'slider' => true,
                'unit' => [__('znak', 'mk-core'), __('znaki', 'mk-core'), __('znaków', 'mk-core')],
                'hint' => __('informacja o tym pod polem hasła w edycji użytkownika i przy resecie', 'mk-core'),
                'section' => __('Hasła', 'mk-core'),
            ],
            [
                'key' => 'notify',
                'label' => __('Powiadomienia o kontach', 'mk-core'),
                'type' => 'checkbox',
                'default' => true,
                'caption' => __('wysyłaj', 'mk-core'),
                'hint' => __('o czym – wybierz niżej; dokąd – e-mail i Slack', 'mk-core'),
                'section' => __('Powiadomienia', 'mk-core'),
            ],
            [
                'key' => 'notify_events',
                'label' => __('Zdarzenia', 'mk-core'),
                'type' => 'choices',
                'default' => Security::EVENTS_DEFAULT,
                'options' => Security::events(),
                'hint' => __('logowanie każdego konta może przysyłać sporo wiadomości', 'mk-core'),
                'needs' => 'notify',
                'section' => __('Powiadomienia', 'mk-core'),
            ],
            // where they go – also the e-mail about an inactive account trying to log in
            [
                'key' => 'notify_email',
                'label' => __('E-mail', 'mk-core'),
                'type' => 'checkbox',
                'default' => true,
                'caption' => __('wysyłaj', 'mk-core'),
                /* translators: %s: the site's admin e-mail */
                'hint' => sprintf(__('do administratora strony: %s (Ustawienia → Ogólne)', 'mk-core'), (string) get_option('admin_email')),
                'needs' => 'notify',
                'section' => __('Powiadomienia', 'mk-core'),
            ],
            [
                'key' => 'notify_slack',
                'label' => __('Slack', 'mk-core'),
                'type' => 'checkbox',
                'default' => true,
                'caption' => __('wysyłaj', 'mk-core'),
                'hint' => class_exists(\MKCore\Modules\Slack\Notifier::class) && \MKCore\Modules\Slack\Notifier::fromConfig() ? __('na kanał ze SLACK_HOOK w .env', 'mk-core') : __('brak SLACK_HOOK w .env – nic nie wyśle', 'mk-core'),
                'needs' => 'notify',
                'section' => __('Powiadomienia', 'mk-core'),
            ],
            [
                'key' => 'app_passwords',
                'label' => __('Hasła aplikacji (REST API)', 'mk-core'),
                'type' => 'checkbox',
                'default' => true,
                'caption' => __('pozwalaj', 'mk-core'),
                'hint' => __('osobne hasła dla programów (aplikacja WordPress, n8n, Zapier) logujących się przez REST API; wyłączone – nikt ich nie użyje ani nie utworzy', 'mk-core'),
                'section' => __('Dostęp z zewnątrz', 'mk-core'),
            ],
            [
                'key' => 'xmlrpc',
                'label' => __('XML-RPC', 'mk-core'),
                'type' => 'checkbox',
                'default' => true,
                'caption' => __('pozwalaj', 'mk-core'),
                'hint' => __('stary interfejs xmlrpc.php (stare aplikacje, Jetpack), częsty cel zgadywania haseł; wyłączony – nie przyjmuje poleceń', 'mk-core'),
                'section' => __('Dostęp z zewnątrz', 'mk-core'),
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
        return sprintf(_n('Hasło musi mieć co najmniej %d znak.', 'Hasło musi mieć co najmniej %d znaków.', $min, 'mk-core'), $min);
    }

    /** a password too short: in a profile save or a new account (edit_user) */
    public function checkProfilePassword(\WP_Error $errors, bool $update, \stdClass $user): void
    {
        if (!empty($user->user_pass) && mb_strlen((string) $user->user_pass) < $this->minPassword()) {
            $errors->add('pass', '<strong>' . esc_html__('Błąd:', 'mk-core') . '</strong> ' . esc_html($this->passwordRule()), ['form-field' => 'pass1']);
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
            '<script>(function(){var t=%s;document.querySelectorAll(".wp-pwd").forEach(function(w){if(w.parentNode.querySelector(".mk-core-password-rule")){return;}var p=document.createElement("p");p.className="description mk-core-password-rule";p.textContent=t;w.parentNode.insertBefore(p,w.nextSibling);});})();</script>',
            wp_json_encode($this->passwordRule())
        );
    }

    /** the rule on the reset form, above its button */
    public function resetNote(): void
    {
        echo '<p class="description mk-core-password-rule">' . esc_html($this->passwordRule()) . '</p>';
    }

    /** @return string[] the blocked names, lower case */
    public function blockedNames(): array
    {
        $names = preg_split('/[\s,;]+/', strtolower((string) Settings::get($this, 'blocked_names'))) ?: [];

        return array_values(array_unique(array_filter(array_map('sanitize_user', $names))));
    }

    public function boot(): void
    {
        add_action('admin_post_mk_core_logout_all', [$this, 'logoutAll']);
        add_action('wp_ajax_mk_core_logout_user', [$this, 'logoutUser']);
        add_action('wp_ajax_mk_core_set_password', [$this, 'setPassword']);
        add_action('wp_ajax_mk_core_block_user', [$this, 'blockUser']);

        add_action('wp_ajax_mk_core_end_session', [$this, 'endSession']);
        add_action('wp_ajax_mk_core_force_password', [$this, 'forcePasswordAjax']);
        add_action('wp_ajax_mk_core_activate', [$this, 'activate']);
        add_action('wp_ajax_mk_core_set_expiry', [$this, 'setExpiry']);
        add_action('wp_ajax_mk_core_set_role', [$this, 'setRole']);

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

        wp_enqueue_script('mk-core-accounts', Plugin::instance()->url($file), ['mk-core-notice'], Plugin::instance()->assetVersion($file), true);
        wp_localize_script('mk-core-accounts', 'mkCoreAccounts', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('mk_core_accounts'),
            'min' => $this->minPassword(),
            /* translators: %d: the minimum number of characters */
            'minText' => sprintf(__('najmniej %d', 'mk-core'), $this->minPassword()),
            'you' => __('Ty', 'mk-core'),
            'on' => __('włączone', 'mk-core'),
            'off' => __('brak', 'mk-core'),
            'of' => __('z', 'mk-core'),
            'prev' => __('Poprzednia strona', 'mk-core'),
            'next' => __('Następna strona', 'mk-core'),
            /* translators: %d: a page number */
            'pageLabel' => __('Strona %d', 'mk-core'),
            /* translators: %s: a login */
            'passwordFor' => __('Nowe hasło – %s', 'mk-core'),
            /* translators: %s: a login */
            'logoutUser' => __('Wyloguj %s', 'mk-core'),
            'logoutOthers' => __('Wyloguj Cię z innych urządzeń', 'mk-core'),
            /* translators: %s: a login */
            'confirmLogout' => __('Wylogować %s ze wszystkich urządzeń?', 'mk-core'),
            'confirmOthers' => __('Wylogować Cię ze wszystkich innych urządzeń? Ta przeglądarka zostaje zalogowana.', 'mk-core'),
            'logoutOk' => __('Wyloguj', 'mk-core'),
            /* translators: %s: a login */
            'blockUser' => __('Zablokuj logowanie: %s', 'mk-core'),
            /* translators: %s: a login */
            'unblockUser' => __('Odblokuj logowanie: %s', 'mk-core'),
            'blockSelf' => __('Własnego konta nie zablokujesz', 'mk-core'),
            /* translators: %s: a login */
            'confirmBlock' => __('Zablokować logowanie %s? Konto zostanie wylogowane ze wszystkich urządzeń i nie zaloguje się, dopóki go nie odblokujesz.', 'mk-core'),
            'blockOk' => __('Zablokuj', 'mk-core'),
            'blocked' => __('zablokowane', 'mk-core'),
            'inactive' => __('nieaktywne', 'mk-core'),
            'expired' => __('wygasło', 'mk-core'),
            /* translators: %s: date */
            'until' => __('do %s', 'mk-core'),
            'force' => __('zmiana hasła', 'mk-core'),
            'roles' => array_values(array_filter(array_map(fn (string $slug, string $name): ?array => $slug === 'administrator' && Settings::get($this, 'guard') ? null : ['slug' => $slug, 'name' => translate_user_role($name)], array_keys(wp_roles()->get_names()), wp_roles()->get_names()))),
            'search' => __('Szukaj: login, nazwa, e-mail', 'mk-core'),
            'filters' => [
                '' => __('Wszystkie', 'mk-core'),
                'online' => __('Online', 'mk-core'),
                'admins' => __('Administratorzy', 'mk-core'),
                'blocked' => __('Zablokowane', 'mk-core'),
                'inactive' => __('Nieaktywne', 'mk-core'),
                'temporary' => __('Tymczasowe', 'mk-core'),
                'force' => __('Do zmiany hasła', 'mk-core'),
                'no2fa' => __('Bez 2FA', 'mk-core'),
            ],
            'nothing' => __('Brak kont spełniających warunki.', 'mk-core'),
            'more' => __('Więcej', 'mk-core'),
            'activate' => __('Aktywuj konto', 'mk-core'),
            'forceOn' => __('Wymuś zmianę hasła przy logowaniu', 'mk-core'),
            'forceOff' => __('Nie wymagaj zmiany hasła', 'mk-core'),
            'expiry' => __('Ważne do…', 'mk-core'),
            'changeRole' => __('Zmień rolę…', 'mk-core'),
            /* translators: %s: login */
            'confirmForce' => __('Wymusić zmianę hasła dla %s? Konto zostanie wylogowane, a przy logowaniu ustawi nowe hasło.', 'mk-core'),
            'forceOk' => __('Wymuś', 'mk-core'),
            /* translators: %d: how many accounts */
            'confirmBulkForce' => __('Wymusić zmianę hasła dla zaznaczonych kont (%d)? Zostaną wylogowane. Twojego konta to nie dotyczy.', 'mk-core'),
            /* translators: %d: how many accounts */
            'confirmBulkActivate' => __('Aktywować zaznaczone konta (%d)?', 'mk-core'),
            'activateOk' => __('Aktywuj', 'mk-core'),
            /* translators: %s: login, or how many */
            'roleTitle' => __('Rola – %s', 'mk-core'),
            /* translators: %d: how many accounts */
            'roleMany' => __('zaznaczone konta (%d)', 'mk-core'),
            'roleNote' => __('Własnej roli nie zmienisz. Administratora nadaje się tylko z serwera, gdy Ochrona kont jest włączona.', 'mk-core'),
            'roleOk' => __('Zmień rolę', 'mk-core'),
            /* translators: %s: login */
            'expiryTitle' => __('Ważność konta – %s', 'mk-core'),
            'expiryNote' => __('Po tym dniu konto się wyloguje i nie zaloguje – z komunikatem, że wygasło. Puste pole – konto bez daty ważności.', 'mk-core'),
            'expiryOk' => __('Zapisz', 'mk-core'),
            'expiryClear' => __('Bez daty', 'mk-core'),
            'sessionsTitle' => __('Sesje', 'mk-core'),
            'thisBrowser' => __('ta przeglądarka', 'mk-core'),
            'loggedIn' => __('zalogowano', 'mk-core'),
            'validTo' => __('ważna do', 'mk-core'),
            'endSession' => __('Zakończ sesję', 'mk-core'),
            'apps' => __('Hasła aplikacji', 'mk-core'),
            'noSessions' => __('Brak aktywnych sesji.', 'mk-core'),
            /* translators: %d: how many accounts are ticked */
            'ticked' => __('Zaznaczone: %d', 'mk-core'),
            /* translators: %d: how many accounts */
            'confirmBulkLogout' => __('Wylogować zaznaczone konta (%d) ze wszystkich urządzeń? Twoja bieżąca sesja zostaje.', 'mk-core'),
            /* translators: %d: how many accounts */
            'confirmBulkBlock' => __('Zablokować logowanie zaznaczonych kont (%d)? Zostaną wylogowane. Twojego konta to nie dotyczy.', 'mk-core'),
            /* translators: %d: how many accounts */
            'confirmBulkUnblock' => __('Odblokować logowanie zaznaczonych kont (%d)?', 'mk-core'),
            'unblockOk' => __('Odblokuj', 'mk-core'),
            /* translators: 1: done, 2: all */
            'bulkDone' => __('Gotowe: %1$d z %2$d.', 'mk-core'),
            'tick' => __('Zaznacz %s', 'mk-core'),
            'newPassword' => __('Nowe hasło', 'mk-core'),
            'showHide' => __('Pokaż / ukryj hasło', 'mk-core'),
            'copy' => __('Kopiuj hasło', 'mk-core'),
            'copied' => __('Skopiowano hasło.', 'mk-core'),
            'copyError' => __('Nie udało się skopiować – hasło jest zaznaczone, skopiuj je ręcznie.', 'mk-core'),
            'generate' => __('Generuj', 'mk-core'),
            'note' => __('Konto zostanie wylogowane ze wszystkich urządzeń, a użytkownik dostanie e-mail o zmianie hasła. Przekaż mu hasło bezpiecznym kanałem.', 'mk-core'),
            'cancel' => __('Anuluj', 'mk-core'),
            'save' => __('Zapisz hasło', 'mk-core'),
            'error' => __('Coś poszło nie tak – spróbuj jeszcze raz.', 'mk-core'),
        ]);
    }

    /** the account an AJAX call is about – after the rights (this page's and to edit that user) and the nonce */
    private function target(): \WP_User
    {
        $user = get_userdata((int) ($_POST['user'] ?? 0));

        if (!current_user_can(SettingsPage::capability()) || !check_ajax_referer('mk_core_accounts', '_wpnonce', false) || !$user || !current_user_can('edit_user', $user->ID)) {
            wp_send_json_error(['message' => __('Brak uprawnień.', 'mk-core')], 403);
        }

        return $user;
    }



    /** AJAX: an account blocked (logged out everywhere, no login) or unblocked – never your own */
    public function blockUser(): void
    {
        $user = $this->target();
        $block = !empty($_POST['block']);

        if ($user->ID === get_current_user_id()) {
            wp_send_json_error(['message' => __('Nie możesz zablokować własnego konta.', 'mk-core')], 400);
        }

        if ($block) {
            update_user_meta($user->ID, self::BLOCKED_META, 1);
            \WP_Session_Tokens::get_instance($user->ID)->destroy_all();
            /* translators: %s: a login */
            $message = sprintf(__('Zablokowano logowanie: %s (wylogowano ze wszystkich urządzeń).', 'mk-core'), $user->user_login);
        } else {
            delete_user_meta($user->ID, self::BLOCKED_META);
            /* translators: %s: a login */
            $message = sprintf(__('Odblokowano logowanie: %s.', 'mk-core'), $user->user_login);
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
            wp_send_json_error(['message' => __('Tej sesji już nie ma.', 'mk-core')], 404);
        }

        unset($stored[$id]);
        $stored ? update_user_meta($user->ID, 'session_tokens', $stored) : delete_user_meta($user->ID, 'session_tokens');

        wp_send_json_success(['sessionList' => Security::sessions($user), 'message' => __('Zakończono sesję.', 'mk-core')]);
    }

    /** AJAX: „zmień hasło przy następnym logowaniu” on / off – on logs the account out, so the next login is soon */
    public function forcePasswordAjax(): void
    {
        $user = $this->target();
        $on = !empty($_POST['on']);

        if ($user->ID === get_current_user_id()) {
            wp_send_json_error(['message' => __('Własne hasło zmień w profilu.', 'mk-core')], 400);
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
            'message' => sprintf($on ? __('%s zmieni hasło przy następnym logowaniu (wylogowano).', 'mk-core') : __('%s nie musi zmieniać hasła.', 'mk-core'), $user->user_login),
        ]);
    }

    /** AJAX: an inactive account active again – its inactivity counts from now */
    public function activate(): void
    {
        $user = $this->target();

        update_user_meta($user->ID, Security::ACTIVATED, time());

        /* translators: %s: login */
        wp_send_json_success(['inactive' => false, 'message' => sprintf(__('Aktywowano konto %s.', 'mk-core'), $user->user_login)]);
    }

    /** AJAX: a temporary account – valid until the end of a day (Y-m-d), '' – for good */
    public function setExpiry(): void
    {
        $user = $this->target();
        $date = sanitize_text_field((string) ($_POST['date'] ?? ''));

        if ($user->ID === get_current_user_id()) {
            wp_send_json_error(['message' => __('Własnemu kontu nie ustawisz daty ważności.', 'mk-core')], 400);
        }

        if ($date === '') {
            delete_user_meta($user->ID, Security::EXPIRES);
        } else {
            $end = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, wp_timezone());

            if (!$end) {
                wp_send_json_error(['message' => __('Nieprawidłowa data.', 'mk-core')], 400);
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
            'message' => $until ? sprintf(__('Konto %1$s ważne do %2$s.', 'mk-core'), $user->user_login, wp_date('d.m.Y', $until)) : sprintf(__('Konto %s bez daty ważności.', 'mk-core'), $user->user_login),
        ]);
    }

    /** AJAX: another role – an existing one, not administrator while Ochrona kont is on, never your own */
    public function setRole(): void
    {
        $user = $this->target();
        $role = sanitize_key((string) ($_POST['role'] ?? ''));
        $names = wp_roles()->get_names();

        if ($user->ID === get_current_user_id()) {
            wp_send_json_error(['message' => __('Własnej roli nie zmienisz.', 'mk-core')], 400);
        }

        if (!isset($names[$role]) || ($role === 'administrator' && Settings::get($this, 'guard'))) {
            wp_send_json_error(['message' => __('Tej roli nie można nadać – administratora nadaje się tylko z serwera.', 'mk-core')], 400);
        }

        $user->set_role($role);

        wp_send_json_success([
            'roles' => [['slug' => sanitize_html_class($role), 'name' => translate_user_role($names[$role]), 'icon' => self::roleIcon($role)]],
            'admin' => $role === 'administrator' ? 1 : 0,
            /* translators: 1: login, 2: role */
            'message' => sprintf(__('%1$s: rola %2$s.', 'mk-core'), $user->user_login, translate_user_role($names[$role])),
        ]);
    }

    /** AJAX: one account logged out everywhere – or, for yourself, everywhere but here */
    public function logoutUser(): void
    {
        $user = $this->target();
        $manager = \WP_Session_Tokens::get_instance($user->ID);

        if ($user->ID === get_current_user_id()) {
            $manager->destroy_others(wp_get_session_token());
            $message = __('Wylogowano Cię z innych urządzeń.', 'mk-core');
        } else {
            $manager->destroy_all();
            /* translators: %s: a login */
            $message = sprintf(__('Wylogowano %s ze wszystkich urządzeń.', 'mk-core'), $user->user_login);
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
            wp_send_json_error(['message' => __('Hasło nie może zawierać znaku „\\”.', 'mk-core')], 400);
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
        wp_send_json_success(['sessions' => count($manager->get_all()), 'message' => sprintf(__('Zmieniono hasło: %s.', 'mk-core'), $user->user_login)]);
    }

    /** every session of every user ends – but the current one of whoever asked */
    public function logoutAll(): void
    {
        if (!current_user_can(SettingsPage::capability()) || !check_admin_referer('mk_core_logout_all')) {
            wp_die(esc_html__('Brak uprawnień.', 'mk-core'), 403);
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

        wp_safe_redirect(add_query_arg('mk-notice', 'logged-out', SettingsPage::url($this->id())));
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
        echo '<form id="mk-core-logout-all" method="post" action="' . esc_url(admin_url('admin-post.php')) . '" hidden>';
        echo '<input type="hidden" name="action" value="mk_core_logout_all">';
        wp_nonce_field('mk_core_logout_all', '_wpnonce', false);
        echo '</form>';
    }

    public function renderTab(): void
    {
        $window = (int) apply_filters('mk_core/users/online_window', 300);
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
                'ago' => $seen ? sprintf(__('%s temu', 'mk-core'), human_time_diff($seen)) : '',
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
