<?php

namespace MKCore\Addons\Accounts;

use MKCore\Modules\Settings\SettingsPage;
use MKCore\Modules\Slack\Notifier;
use MKCore\Modules\Users\UserActivity;
use MKCore\Support\Settings;

/**
 * Użytkownicy – what guards the accounts (the settings in Accounts, Ochrona kont):
 *
 *  - an account that may not log in: blocked, expired (a temporary one), inactive too long (not administrators) – checked
 *    only after a correct password, so a stranger learns nothing; an inactive one is told to contact the administrator,
 *    who gets an e-mail (once a day per account);
 *  - a logged-in account that got blocked or expired – logged out on its next request;
 *  - „zmień hasło przy następnym logowaniu” – the login goes straight to WordPress' reset form;
 *  - logins hidden from strangers: no ?author=N, no users in the REST API, no authors' sitemap;
 *  - e-mails (and Slack) about accounts: a new one, an administrator's role, a changed e-mail;
 *  - application passwords (REST API) and XML-RPC – each off, when switched off.
 */
final class Security
{
    public const BLOCKED = 'mk_core_blocked';
    public const EXPIRES = 'mk_core_expires';
    public const FORCE_PASSWORD = 'mk_core_force_password';
    public const ACTIVATED = 'mk_core_activated';

    /** the events watched by default */
    public const EVENTS_DEFAULT = ['new', 'admin', 'email', 'password', 'login_admin', 'inactive', 'locked'];

    /** @return array<string, string> what Powiadomienia o kontach can watch */
    public static function events(): array
    {
        return [
            'new' => __('Nowe konto', 'mk-core'),
            'admin' => __('Rola administratora', 'mk-core'),
            'email' => __('Zmiana e-maila', 'mk-core'),
            'password' => __('Zmiana hasła', 'mk-core'),
            'login_admin' => __('Logowanie administratora', 'mk-core'),
            'login' => __('Logowanie każdego konta', 'mk-core'),
            'failed' => __('Nieudane logowanie na istniejące konto', 'mk-core'),
            'inactive' => __('Próba logowania nieaktywnego konta', 'mk-core'),
            'locked' => __('Blokada adresu IP (Logowanie → Limit prób)', 'mk-core'),
        ];
    }

    /** this event is told about: notifications on and the event ticked */
    private function watched(string $event): bool
    {
        return (bool) Settings::get($this->accounts, 'notify') && in_array($event, (array) Settings::get($this->accounts, 'notify_events'), true);
    }

    /** since when inactivity counts – accounts older than the feature don't fall inactive at once */
    public const SINCE_OPTION = 'mk_core_inactive_since';

    public function __construct(private Accounts $accounts)
    {
    }

    public function register(): void
    {
        // after WordPress checked the password (20) – a stranger can't tell a blocked account from a wrong password
        add_filter('authenticate', [$this, 'refuse'], 100);
        add_action('wp_authenticate_application_password_errors', [$this, 'refuseApp'], 10, 2);
        add_action('init', [$this, 'endRefused'], 1);

        add_action('wp_login', [$this, 'forcePassword'], 10, 2);
        add_action('wp_login', [$this, 'limitSessions'], 30, 2);
        add_action('resetpass_form', [$this, 'forceNote'], 5);
        add_action('password_reset', [$this, 'passwordChanged']);
        add_action('profile_update', [$this, 'profileChanged'], 10, 2);

        if ($this->days() > 0 && !get_option(self::SINCE_OPTION)) {
            add_option(self::SINCE_OPTION, time(), '', false);
        }

        if (Settings::get($this->accounts, 'hide_logins')) {
            add_action('template_redirect', [$this, 'noAuthorQuery'], 1);
            add_filter('rest_endpoints', [$this, 'noRestUsers']);
            add_filter('wp_sitemaps_add_provider', static fn ($provider, string $name) => $name === 'users' ? false : $provider, 10, 2);
        }

        if ($this->watched('new')) {
            add_action('user_register', [$this, 'notifyNew']);
        }

        if ($this->watched('admin')) {
            add_action('set_user_role', [$this, 'notifyRole'], 10, 3);
            add_action('add_user_role', [$this, 'notifyAddedRole'], 10, 2);
        }

        if ($this->watched('login') || $this->watched('login_admin')) {
            add_action('wp_login', [$this, 'notifyLogin'], 20, 2);
        }

        if ($this->watched('failed')) {
            add_action('wp_login_failed', [$this, 'notifyFailed'], 10, 2);
        }

        if ($this->watched('password')) {
            add_action('after_password_reset', [$this, 'notifyPasswordReset']);
        }

        if ($this->watched('locked')) {
            add_action('mk_core/login/locked', [$this, 'notifyLocked'], 10, 3);
        }

        if (!Settings::get($this->accounts, 'app_passwords')) {
            add_filter('wp_is_application_passwords_available', '__return_false');
        }

        // XML-RPC off: no method at all (not only the logged-in ones), no hints of it in the page or the headers
        if (!Settings::get($this->accounts, 'xmlrpc')) {
            add_filter('xmlrpc_enabled', '__return_false');
            add_filter('xmlrpc_methods', static fn (): array => []);
            remove_action('wp_head', 'rsd_link');
            add_filter('wp_headers', static function (array $headers): array {
                unset($headers['X-Pingback']);

                return $headers;
            });
        }
    }

    // ---- the state of an account

    /** inactivity limit in days – 0: off */
    public function days(): int
    {
        return max(0, (int) Settings::get($this->accounts, 'inactive_days'));
    }

    /** the last sign of life: activity, an activation by an administrator, the registration – never before the feature */
    public static function lastActive(\WP_User $user): int
    {
        return max(
            (int) get_user_meta($user->ID, UserActivity::META_KEY, true),
            (int) get_user_meta($user->ID, self::ACTIVATED, true),
            (int) strtotime($user->user_registered . ' UTC'),
            (int) get_option(self::SINCE_OPTION, 0)
        );
    }

    /** too long without logging in – administrators never */
    public function inactive(\WP_User $user): bool
    {
        $days = $this->days();

        return $days > 0 && !in_array('administrator', $user->roles, true) && self::lastActive($user) < time() - $days * DAY_IN_SECONDS;
    }

    public static function expires(\WP_User $user): int
    {
        return (int) get_user_meta($user->ID, self::EXPIRES, true);
    }

    public static function expired(\WP_User $user): bool
    {
        $until = self::expires($user);

        return $until > 0 && $until < time();
    }

    // ---- the login

    /** the reason an account may not log in – null: it may */
    public function refusal(\WP_User $user): ?\WP_Error
    {
        if (get_user_meta($user->ID, self::BLOCKED, true)) {
            return new \WP_Error('mk_core_blocked', __('<strong>Błąd:</strong> to konto jest zablokowane.', 'mk-core'));
        }

        if (self::expired($user)) {
            return new \WP_Error('mk_core_expired', __('<strong>Konto wygasło.</strong> Aby je przedłużyć, skontaktuj się z administratorem strony.', 'mk-core'));
        }

        if ($this->inactive($user)) {
            if ($this->watched('inactive')) {
                $this->tellAdmin($user);
            }

            return new \WP_Error('mk_core_inactive', __('<strong>Twoje konto jest nieaktywne.</strong> Aby je aktywować, skontaktuj się z administratorem strony – właśnie dostał wiadomość o Twojej próbie logowania.', 'mk-core'));
        }

        return null;
    }

    /** authenticate: a correct password of an account that may not log in – refused with the reason */
    public function refuse($user)
    {
        return $user instanceof \WP_User ? ($this->refusal($user) ?? $user) : $user;
    }

    public function refuseApp(\WP_Error $errors, \WP_User $user): void
    {
        $refusal = $this->refusal($user);

        if ($refusal) {
            $errors->add($refusal->get_error_code(), wp_strip_all_tags($refusal->get_error_message()));
        }
    }

    /** already logged in, then blocked or expired: out on the next request */
    public function endRefused(): void
    {
        $user = wp_get_current_user();

        if (!$user->exists() || !(get_user_meta($user->ID, self::BLOCKED, true) || self::expired($user))) {
            return;
        }

        \WP_Session_Tokens::get_instance($user->ID)->destroy_all();
        wp_clear_auth_cookie();
        wp_set_current_user(0);
    }

    /** an inactive account tried to log in: the site's administrator learns it – once a day for an account */
    private function tellAdmin(\WP_User $user): void
    {
        $key = 'mk_core_inactive_told_' . $user->ID;

        if (get_transient($key)) {
            return;
        }

        set_transient($key, 1, DAY_IN_SECONDS);

        $days = (int) floor((time() - self::lastActive($user)) / DAY_IN_SECONDS);

        $this->tell(
            /* translators: %s: login */
            sprintf(__('Nieaktywne konto chce się zalogować: %s', 'mk-core'), $user->user_login),
            [
                __('Konto', 'mk-core') => $user->user_login,
                __('E-mail', 'mk-core') => $user->user_email,
                /* translators: %d: days */
                __('Nieaktywne', 'mk-core') => sprintf(_n('od %d dnia', 'od %d dni', $days, 'mk-core'), $days),
                __('Co zrobić', 'mk-core') => __('Aktywuj przy koncie w Użytkownikach', 'mk-core'),
                __('Adres IP', 'mk-core') => self::ip(),
            ],
            false
        );
    }

    // ---- a password to change at the next login

    /** the login of an account marked „zmień hasło”: no session – straight to WordPress' reset form */
    public function forcePassword(string $login, \WP_User $user): void
    {
        if (!get_user_meta($user->ID, self::FORCE_PASSWORD, true)) {
            return;
        }

        $key = get_password_reset_key($user);

        if (is_wp_error($key)) {
            return;
        }

        \WP_Session_Tokens::get_instance($user->ID)->destroy_all();
        wp_clear_auth_cookie();
        wp_safe_redirect(network_site_url('wp-login.php?action=rp&key=' . $key . '&login=' . rawurlencode($user->user_login), 'login'));
        exit;
    }

    /** a login over the limit of sessions: the oldest ones end – the one just made stays */
    public function limitSessions(string $login, \WP_User $user): void
    {
        $limit = max(0, (int) Settings::get($this->accounts, 'max_sessions'));
        $stored = get_user_meta($user->ID, 'session_tokens', true);

        if ($limit < 1 || !is_array($stored) || count($stored) <= $limit) {
            return;
        }

        // the newest first by their login time; the rest past the limit go
        uasort($stored, static fn ($a, $b): int => (int) ($b['login'] ?? 0) <=> (int) ($a['login'] ?? 0));
        update_user_meta($user->ID, 'session_tokens', array_slice($stored, 0, $limit, true));
    }

    /** on the reset form: why */
    public function forceNote($user): void
    {
        if ($user instanceof \WP_User && get_user_meta($user->ID, self::FORCE_PASSWORD, true)) {
            echo '<p class="message mk-core-force-note">' . esc_html__('Administrator poprosił o zmianę hasła – ustaw nowe, aby się zalogować.', 'mk-core') . '</p>';
        }
    }

    public function passwordChanged(\WP_User $user): void
    {
        delete_user_meta($user->ID, self::FORCE_PASSWORD);
    }

    /** the profile: a new password ends „zmień hasło”, a new e-mail is told */
    public function profileChanged(int $id, \WP_User $old): void
    {
        $user = get_userdata($id);

        if (!$user) {
            return;
        }

        if ($user->user_pass !== $old->user_pass) {
            delete_user_meta($id, self::FORCE_PASSWORD);

            if ($this->watched('password')) {
                $this->tell(
                    /* translators: %s: login */
                    sprintf(__('Zmiana hasła: %s', 'mk-core'), $user->user_login),
                    [
                        __('Konto', 'mk-core') => $user->user_login,
                        __('Sposób', 'mk-core') => __('profil w panelu', 'mk-core'),
                    ]
                );
            }
        }

        if ($this->watched('email') && strtolower($user->user_email) !== strtolower($old->user_email)) {
            $this->tell(
                /* translators: %s: login */
                sprintf(__('Zmiana e-maila: %s', 'mk-core'), $user->user_login),
                [
                    __('Konto', 'mk-core') => $user->user_login,
                    __('Poprzedni e-mail', 'mk-core') => $old->user_email,
                    __('Nowy e-mail', 'mk-core') => $user->user_email,
                ]
            );
        }
    }

    // ---- logins hidden from strangers

    /** ?author=1 reveals the login (WordPress redirects to /author/login/) – a 404 for strangers */
    public function noAuthorQuery(): void
    {
        if (is_user_logged_in() || !isset($_GET['author'])) {
            return;
        }

        global $wp_query;

        // no canonical redirect either – it would lead to /author/login/
        remove_action('template_redirect', 'redirect_canonical');
        $wp_query->set_404();
        status_header(404);
        nocache_headers();
    }

    /** /wp-json/wp/v2/users lists the authors with their slugs – not for strangers */
    public function noRestUsers(array $endpoints): array
    {
        if (is_user_logged_in()) {
            return $endpoints;
        }

        foreach (array_keys($endpoints) as $route) {
            if (str_starts_with($route, '/wp/v2/users')) {
                unset($endpoints[$route]);
            }
        }

        return $endpoints;
    }

    // ---- told about accounts

    public function notifyNew(int $id): void
    {
        $user = get_userdata($id);

        if ($user) {
            $this->tell(
                /* translators: %s: login */
                sprintf(__('Nowe konto: %s', 'mk-core'), $user->user_login),
                [
                    __('Konto', 'mk-core') => $user->user_login,
                    __('E-mail', 'mk-core') => $user->user_email,
                    __('Rola', 'mk-core') => implode(', ', $user->roles) ?: '—',
                ]
            );
        }
    }

    public function notifyRole(int $id, string $role, array $old): void
    {
        if ($role === 'administrator' && !in_array('administrator', $old, true) && !did_action('user_register')) {
            $this->notifyAdmin($id);
        }
    }

    public function notifyAddedRole(int $id, string $role): void
    {
        if ($role === 'administrator') {
            $this->notifyAdmin($id);
        }
    }

    /** a login: every account's, or only administrators' – where from and on what */
    public function notifyLogin(string $login, \WP_User $user): void
    {
        $admin = in_array('administrator', $user->roles, true);

        if (!$this->watched('login') && !($admin && $this->watched('login_admin'))) {
            return;
        }

        $this->tell(
            /* translators: %s: login */
            sprintf(__('Logowanie: %s', 'mk-core'), $user->user_login),
            [
                __('Konto', 'mk-core') => $user->user_login,
                __('Adres IP', 'mk-core') => self::ip(),
                __('Urządzenie', 'mk-core') => self::device((string) ($_SERVER['HTTP_USER_AGENT'] ?? '')),
            ],
            false
        );
    }

    /**
     * An IP locked by Logowanie → Limit prób – once a day per address (a bot gets locked again and again).
     *
     * @param array{who?: string[], u?: int} $entry
     */
    public function notifyLocked(string $ip, array $entry, bool $long): void
    {
        $key = 'mk_core_locked_told_' . md5($ip);

        if (get_transient($key)) {
            return;
        }

        set_transient($key, 1, DAY_IN_SECONDS);

        $who = implode(', ', (array) ($entry['who'] ?? []));

        $this->tell(
            /* translators: %s: IP */
            sprintf(__('Blokada IP: %s', 'mk-core'), $ip),
            array_filter([
                __('Próbowane loginy', 'mk-core') => $who,
                __('Urządzenie', 'mk-core') => self::device((string) ($_SERVER['HTTP_USER_AGENT'] ?? '')),
                __('Blokada', 'mk-core') => wp_date('d.m.Y, H:i', (int) ($entry['u'] ?? time())) . ($long ? ' ' . __('(dłuższa)', 'mk-core') : ''),
                __('Uwaga', 'mk-core') => __('kolejne blokady tego adresu przez dobę – bez wiadomości; odblokowanie – widget „Próby logowania” w kokpicie', 'mk-core'),
            ]),
            false
        );
    }

    /** a failed login on an existing account (a wrong password) – a guessed name means nothing */
    public function notifyFailed(string $login, ?\WP_Error $error = null): void
    {
        $user = get_user_by('login', $login) ?: get_user_by('email', $login);

        if (!$user) {
            return;
        }

        // once an hour per account – a bot trying passwords would flood the inbox
        $key = 'mk_core_failed_told_' . $user->ID;

        if (get_transient($key)) {
            return;
        }

        set_transient($key, 1, HOUR_IN_SECONDS);

        $this->tell(
            /* translators: %s: login */
            sprintf(__('Nieudane logowanie: %s', 'mk-core'), $user->user_login),
            [
                __('Konto', 'mk-core') => $user->user_login,
                __('Adres IP', 'mk-core') => self::ip(),
                __('Urządzenie', 'mk-core') => self::device((string) ($_SERVER['HTTP_USER_AGENT'] ?? '')),
                __('Uwaga', 'mk-core') => __('kolejne próby w ciągu godziny – bez wiadomości', 'mk-core'),
            ],
            false
        );
    }

    public function notifyPasswordReset(\WP_User $user): void
    {
        $this->tell(
            /* translators: %s: login */
            sprintf(__('Zmiana hasła: %s', 'mk-core'), $user->user_login),
            [
                __('Konto', 'mk-core') => $user->user_login,
                __('Sposób', 'mk-core') => __('formularz resetu hasła', 'mk-core'),
            ],
            false
        );
    }

    private static function ip(): string
    {
        return (string) filter_var((string) ($_SERVER['REMOTE_ADDR'] ?? ''), FILTER_VALIDATE_IP) ?: '?';
    }

    private function notifyAdmin(int $id): void
    {
        $user = get_userdata($id);

        if ($user) {
            $this->tell(
                /* translators: %s: login */
                sprintf(__('Rola administratora: %s', 'mk-core'), $user->user_login),
                [
                    __('Konto', 'mk-core') => $user->user_login,
                    __('Nowa rola', 'mk-core') => __('administrator', 'mk-core'),
                ]
            );
        }
    }

    /**
     * An e-mail to the site's administrator and a Slack message: a short subject (what and whose), the details in the
     * e-mail's table – when, and who did it (unless $who is false: a login is done by the account itself).
     *
     * @param array<string, string> $details label => value
     */
    private function tell(string $what, array $details, bool $who = true): void
    {
        $details[__('Kiedy', 'mk-core')] = wp_date('d.m.Y, H:i');

        if ($who) {
            $by = wp_get_current_user();
            $details[__('Kto', 'mk-core')] = $by->exists() ? $by->user_login : __('bez zalogowania (rejestracja, WP-CLI albo wtyczka)', 'mk-core');
        }

        $site = wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);
        $subject = self::subject($what, $details);

        $this->mail((string) get_option('admin_email'), $subject, self::emailHtml($site, $what, $details, SettingsPage::url('accounts')));

        // Slack: one channel can take several sites – the domain in front of the notification's text
        $this->slackCard(self::domain() . ' - ' . $subject, $what, $details, SettingsPage::url('accounts'));
    }

    /** „Logowanie: kwiatkowski.marcin (Administrator)” – what happened, the account's role (the domain is the sender) */
    public static function subject(string $what, array $details): string
    {
        $user = get_user_by('login', (string) ($details[__('Konto', 'mk-core')] ?? ''));
        $roles = $user ? array_map(static fn (string $role): string => translate_user_role((string) (wp_roles()->roles[$role]['name'] ?? $role)), $user->roles) : [];

        return $what . ($roles ? ' (' . implode(', ', $roles) . ')' : '');
    }

    private static function domain(): string
    {
        return (string) preg_replace('/^www\./', '', (string) wp_parse_url(home_url(), PHP_URL_HOST));
    }

    /**
     * What the e-mail's table and the Slack message show, in order: the domain, what happened („Logowanie: login” →
     * Logowanie | login), then the details – no „Konto” row (what happened names the account).
     *
     * @param array<string, string> $details label => value
     * @return array<string, string>
     */
    public static function rows(string $what, array $details): array
    {
        [$event, $whose] = array_pad(explode(': ', $what, 2), 2, '');

        return [__('Domena', 'mk-core') => self::domain()]
            + ($whose !== '' ? [$event => $whose] : [__('Zdarzenie', 'mk-core') => $what])
            + array_diff_key($details, [__('Konto', 'mk-core') => true]);
    }

    /**
     * The e-mail: a white card on a light background – the site's name, what happened, a table of the details and a
     * button to Użytkownicy. Inline styles only (mail programs drop <style>).
     *
     * @param array<string, string> $details label => value
     */
    public static function emailHtml(string $site, string $what, array $details, string $url): string
    {
        $domain = self::domain();
        $details = self::rows($what, $details);
        $rows = '';

        foreach ($details as $label => $value) {
            // a zero-width space before the dot: mail programs don't turn the domain into a blue link
            $shown = $value === $domain ? str_replace('.', '&#8203;.', esc_html($value)) : esc_html($value);
            $rows .= '<tr>'
                . '<td style="padding:9px 0;border-top:1px solid #eef0e8;color:#646970;font-size:13px;width:120px;vertical-align:top">' . esc_html($label) . '</td>'
                . '<td style="padding:9px 0;border-top:1px solid #eef0e8;color:#1d2327;font-size:14px;font-weight:600">' . $shown . '</td>'
                . '</tr>';
        }

        // on top: the site's logo, centred – a wide one (the filter mk_core/mail/logo, the Customizer's logo) at most 50% of
        // the card, else the site's icon (Site Icon, the theme's favicon) small
        $logo = (string) apply_filters('mk_core/mail/logo', ($id = (int) get_theme_mod('custom_logo')) ? (string) wp_get_attachment_image_url($id, 'medium') : '');
        $image = $logo !== ''
            ? '<img src="' . esc_url($logo) . '" alt="' . esc_attr($domain) . '" width="234" style="display:block;width:50%;max-width:234px;height:auto;margin:0 auto;border:0">'
            : ((($icon = Notifier::icon()) !== '') ? '<img src="' . esc_url($icon) . '" alt="' . esc_attr($domain) . '" width="56" height="56" style="display:block;width:56px;height:56px;margin:0 auto;border:0;border-radius:10px">' : '');
        $head = $image !== '' ? '<tr><td align="center" style="padding:26px 26px 20px">' . $image . '</td></tr>' : '';
        $font = 'font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,Arial,sans-serif';

        return '<!doctype html><html lang="pl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . esc_html($what) . '</title></head>'
            . '<body style="margin:0;padding:0;background:#f0f0ea">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f0f0ea"><tr><td align="center" style="padding:28px 14px">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:520px;background:#ffffff;border-radius:10px;' . $font . '">'
            . $head
            . '<tr><td style="padding:' . ($image !== '' ? '0' : '20px') . ' 26px 18px"><table role="presentation" width="100%" cellpadding="0" cellspacing="0">' . $rows . '</table></td></tr>'
            . '</table>'
            . '<p style="margin:14px 0 0;color:#8c8f94;font-size:12px;line-height:1.5;' . $font . '">'
            /* translators: %s: the site's domain */
            . str_replace(esc_html($domain), str_replace('.', '&#8203;.', esc_html($domain)), esc_html(sprintf(__('Wiadomość wysłana automatycznie ze strony %s.', 'mk-core'), $domain)))
            . ' <a href="' . esc_url($url) . '" style="color:#8c8f94;text-decoration:underline">' . esc_html__('Ustawienia powiadomień', 'mk-core') . '</a>'
            . '</p>'
            . '</td></tr></table></body></html>';
    }

    /** an e-mail to the site's administrator – when „E-mail” is on; HTML, from the domain („kwiatkowski.co”) */
    private function mail(string $to, string $subject, string $body): void
    {
        if (!Settings::get($this->accounts, 'notify_email')) {
            return;
        }

        $host = (string) preg_replace('/^www\./', '', (string) wp_parse_url(home_url(), PHP_URL_HOST));
        $headers = [
            'Content-Type: text/html; charset=UTF-8',
            'From: ' . $host . ' <wordpress@' . $host . '>',
        ];

        wp_mail($to, $subject, $body, $headers);
    }

    /** a Slack message – when „Slack” is on and SLACK_HOOK is set */
    /**
     * Slack: an emoji and the title, the details in two columns (the account is in the title, the time Slack shows),
     * a link to Użytkownicy – no „the page you were on” line.
     *
     * @param array<string, string> $details label => value
     */
    private function slackCard(string $subject, string $what, array $details, string $url): void
    {
        if (!Settings::get($this->accounts, 'notify_slack') || !class_exists(Notifier::class) || !($notifier = Notifier::fromConfig())) {
            return;
        }

        $notifier->notify('info', $subject, '', self::slackBlocks($what, $details, $url), $subject, true);
    }

    /** @param array<string, string> $details label => value */
    public static function slackBlocks(string $what, array $details, string $url): array
    {
        $emoji = '';

        foreach ([
            __('Logowanie', 'mk-core') => '',
            __('Nieudane logowanie', 'mk-core') => ':warning:',
            __('Nowe konto', 'mk-core') => ':new:',
            __('Rola administratora', 'mk-core') => ':crown:',
            __('Zmiana hasła', 'mk-core') => ':key:',
            __('Zmiana e-maila', 'mk-core') => ':envelope:',
            __('Nieaktywne konto', 'mk-core') => ':zzz:',
        ] as $start => $icon) {
            if (str_starts_with($what, $start . ':') || str_starts_with($what, $start . ' ')) {
                $emoji = $icon;
            }
        }

        // the same rows as the e-mail's table, one block; the emoji in front of what happened
        $rows = self::rows($what, $details);
        $event = array_keys($rows)[1] ?? '';
        $lines = [];

        foreach ($rows as $label => $value) {
            $lines[] = ($label === $event && $emoji !== '' ? $emoji . ' ' : '') . sprintf('%s: *%s*', Notifier::text((string) $label, 60), Notifier::text((string) $value, 300));
        }

        $blocks = [['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => implode("\n", $lines)]]];

        return $blocks;
    }

    // ---- the list: what it shows about an account's sessions

    /**
     * The account's sessions (WordPress keeps them in the user meta „session_tokens”, by a hash of the token): where
     * from, which browser, since when, until when; the current one marked.
     *
     * @return list<array{id: string, ip: string, device: string, login: string, expires: string, current: bool}>
     */
    public static function sessions(\WP_User $user): array
    {
        $stored = get_user_meta($user->ID, 'session_tokens', true);
        $current = $user->ID === get_current_user_id() ? hash('sha256', wp_get_session_token()) : '';
        $list = [];

        foreach (is_array($stored) ? $stored : [] as $id => $session) {
            if (!is_array($session) || (int) ($session['expiration'] ?? 0) < time()) {
                continue;
            }

            $list[] = [
                'id' => (string) $id,
                'ip' => (string) ($session['ip'] ?? ''),
                'device' => self::device((string) ($session['ua'] ?? '')),
                'login' => !empty($session['login']) ? wp_date('d.m.Y H:i', (int) $session['login']) : '',
                'loginAt' => (int) ($session['login'] ?? 0),
                'expires' => wp_date('d.m.Y H:i', (int) $session['expiration']),
                'current' => $current !== '' && hash_equals($current, (string) $id),
            ];
        }

        usort($list, static fn (array $a, array $b): int => [$b['current'], $b['loginAt']] <=> [$a['current'], $a['loginAt']]);

        return $list;
    }

    /** „Chrome · Windows” from a user agent – enough to tell the devices apart */
    public static function device(string $agent): string
    {
        $browser = match (true) {
            str_contains($agent, 'Edg/') => 'Edge',
            str_contains($agent, 'OPR/') || str_contains($agent, 'Opera') => 'Opera',
            str_contains($agent, 'Firefox/') => 'Firefox',
            str_contains($agent, 'Chrome/') => 'Chrome',
            str_contains($agent, 'Safari/') => 'Safari',
            str_contains($agent, 'curl') || str_contains($agent, 'WP-CLI') || str_contains($agent, 'WP CLI') => 'WP-CLI',
            default => $agent === '' ? __('nieznane urządzenie', 'mk-core') : __('przeglądarka', 'mk-core'),
        };
        $system = match (true) {
            str_contains($agent, 'iPhone') => 'iPhone',
            str_contains($agent, 'iPad') => 'iPad',
            str_contains($agent, 'Android') => 'Android',
            str_contains($agent, 'Windows') => 'Windows',
            str_contains($agent, 'Mac OS') => 'macOS',
            str_contains($agent, 'Linux') => 'Linux',
            default => '',
        };

        return $system !== '' ? $system . ' · ' . $browser : $browser;
    }
}
