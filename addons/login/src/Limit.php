<?php

namespace MKCore\Addons\Login;

use MKCore\Modules\Settings\SettingsPage;
use MKCore\Support\Settings;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Logowanie → Limit prób – in place of Limit Login Attempts Reloaded:
 *  - a wrong password from one IP counts – the form, XML-RPC and application passwords (REST); after `limit_retries`
 *    of them (within 12 h) that IP can't log in for `limit_minutes`, after `limit_lockouts` lockouts within 24 h for
 *    `limit_hours` (by default: 3 – 60 min, 2 – 24 h);
 *  - checked after the password (`authenticate` at 99): a locked IP is refused with the right password too, and a
 *    stranger can't tell a lockout from an account;
 *  - trusted addresses (limit_trusted: an address or a range – 192.168.1.0/24, IPv6 too) never count;
 *  - the IP: REMOTE_ADDR; behind a proxy of the own network (a private REMOTE_ADDR – the local Docker) the last public
 *    address of X-Forwarded-For. A header alone is never believed – anybody can send one;
 *  - kept in two options, not autoloaded: per IP its failures and lockouts (self::OPTION), per day the failures
 *    (self::STATS, 8 days) – the dashboard widget „Próby logowania” reads them;
 *  - a lockout: action `mk_core/login/locked` (ip, entry, long) – Użytkownicy → Powiadomienia sends it;
 *  - unlocking: the widget (administrators) or `wp login-unlock <ip>` / `--all` / `--list`.
 */
final class Limit
{
    public const OPTION = 'mk_core_login_limit';

    public const STATS = 'mk_core_login_stats';

    /** failures count this long */
    private const VALID = 12 * HOUR_IN_SECONDS;

    /** lockouts this long apart lead to the longer one */
    private const LOCKOUTS_WITHIN = DAY_IN_SECONDS;

    /** what the login page tells after this request's failure: attempts left, -1 – locked just now */
    private ?int $left = null;

    public function __construct(private Login $login)
    {
    }

    public function register(): void
    {
        add_filter('authenticate', [$this, 'refuse'], 99);
        add_action('wp_login_failed', [$this, 'failed'], 5, 2);
        add_action('wp_authenticate_application_password_errors', [$this, 'refuseApp'], 5);
        add_action('application_password_failed_authentication', [$this, 'failedApp']);
        add_action('wp_login', [$this, 'succeeded'], 5, 2);

        // after Login's one message (added before this, the same priority)
        add_filter('login_errors', [$this, 'message'], PHP_INT_MAX);
        add_filter('shake_error_codes', static fn (array $codes): array => [...$codes, 'core_locked']);

        add_action('admin_post_mk_core_login_unlock', [$this, 'unlockAction']);

        if (defined('WP_CLI') && WP_CLI) {
            \WP_CLI::add_command('login-unlock', [$this, 'cli']);
        }
    }

    // --- settings -------------------------------------------------------------------------------------------------

    private function number(string $key, int $min, int $fallback): int
    {
        $value = (int) Settings::get($this->login, $key);

        return $value >= $min ? $value : $fallback;
    }

    public function retries(): int
    {
        return $this->number('limit_retries', 1, 3);
    }

    private function minutes(): int
    {
        return $this->number('limit_minutes', 1, 60);
    }

    private function lockouts(): int
    {
        return $this->number('limit_lockouts', 1, 2);
    }

    private function hours(): int
    {
        return $this->number('limit_hours', 1, 24);
    }

    /** @return string[] the trusted addresses and ranges */
    private function trusted(): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/[\s,]+/', (string) Settings::get($this->login, 'limit_trusted')) ?: [])));
    }

    // --- the visitor's address ----------------------------------------------------------------------------------

    public static function ip(): string
    {
        $public = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
        $remote = (string) filter_var((string) ($_SERVER['REMOTE_ADDR'] ?? ''), FILTER_VALIDATE_IP);
        $ip = $remote;

        // a private REMOTE_ADDR – a proxy of our own network: the address it was asked by
        if ($remote === '' || !filter_var($remote, FILTER_VALIDATE_IP, $public)) {
            $chain = array_reverse(array_map('trim', explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''))));
            $valid = array_values(array_filter($chain, static fn (string $item): bool => (bool) filter_var($item, FILTER_VALIDATE_IP)));
            $outside = array_values(array_filter($valid, static fn (string $item): bool => (bool) filter_var($item, FILTER_VALIDATE_IP, $public)));
            $ip = $outside[0] ?? $valid[0] ?? $remote;
        }

        return (string) apply_filters('mk_core/login/ip', $ip !== '' ? $ip : '0.0.0.0');
    }

    public function isTrusted(string $ip): bool
    {
        foreach ($this->trusted() as $range) {
            if (self::inRange($ip, $range)) {
                return true;
            }
        }

        return false;
    }

    /** 1.2.3.4 in 1.2.3.0/24 (or the same address); IPv6 too */
    private static function inRange(string $ip, string $range): bool
    {
        [$net, $bits] = array_pad(explode('/', $range, 2), 2, null);
        $a = @inet_pton($ip);
        $b = @inet_pton((string) $net);

        if ($a === false || $b === false || strlen($a) !== strlen($b)) {
            return false;
        }

        $bits = $bits === null ? strlen($a) * 8 : max(0, min(strlen($a) * 8, (int) $bits));
        $bytes = intdiv($bits, 8);

        if (substr($a, 0, $bytes) !== substr($b, 0, $bytes)) {
            return false;
        }

        $rest = $bits % 8;

        if ($rest === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $rest)) & 0xFF;

        return (ord($a[$bytes]) & $mask) === (ord($b[$bytes]) & $mask);
    }

    // --- the data ----------------------------------------------------------------------------------------------

    /** @return array<string, array{f: int, t: int, l: int, u: int, n: int, long: bool, who: string[]}> */
    public static function entries(): array
    {
        $data = get_option(self::OPTION, []);

        return is_array($data) ? $data : [];
    }

    /** @param array<string, array<string, mixed>> $data */
    private static function save(array $data): void
    {
        $now = time();

        // forgotten: nothing locked and nothing for twice the counting time; and at most 500, the latest
        $data = array_filter($data, static fn (array $entry): bool => (int) $entry['u'] > $now || $now - (int) $entry['n'] < max(2 * self::VALID, self::LOCKOUTS_WITHIN));
        uasort($data, static fn (array $a, array $b): int => (int) $b['n'] <=> (int) $a['n']);

        update_option(self::OPTION, array_slice($data, 0, 500, true), false);
    }

    /**
     * days: [failures, of them on existing accounts, lockouts, successful logins]; logins: the latest successful ones
     *
     * @return array{since: int, fails: int, lockouts: int, days: array<string, array<int, int>>, logins: list<array{l: string, i: string, t: int}>, seeded: int}
     */
    public static function stats(): array
    {
        $stats = get_option(self::STATS, []);
        $stats = is_array($stats) ? $stats : [];

        return [
            'since' => (int) ($stats['since'] ?? 0),
            'fails' => (int) ($stats['fails'] ?? 0),
            'lockouts' => (int) ($stats['lockouts'] ?? 0),
            'days' => is_array($stats['days'] ?? null) ? $stats['days'] : [],
            'logins' => is_array($stats['logins'] ?? null) ? array_values($stats['logins']) : [],
            'seeded' => (int) ($stats['seeded'] ?? 0),
        ];
    }

    /** a day as four numbers – the older ones had three */
    private static function day(array $stats, string $day): array
    {
        $numbers = (array) ($stats['days'][$day] ?? []);

        return [(int) ($numbers[0] ?? 0), (int) ($numbers[1] ?? 0), (int) ($numbers[2] ?? 0), (int) ($numbers[3] ?? 0)];
    }

    /**
     * The successful logins weren't counted before – once, the last 8 days of them from Historia (when it's on), so
     * the widget doesn't start empty.
     */
    private static function seed(array $stats): array
    {
        global $wpdb;

        if ($stats['seeded']) {
            return $stats;
        }

        $stats['seeded'] = time();

        if (class_exists(\MKCore\Addons\History\Log::class)) {
            $table = \MKCore\Addons\History\Log::table();

            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) === $table) {
                $rows = $wpdb->get_results($wpdb->prepare('SELECT login, ip, time FROM ' . $table . " WHERE type = 'login' AND action = 'login' AND time >= %d ORDER BY time DESC", time() - 8 * DAY_IN_SECONDS)) ?: [];

                foreach ($rows as $row) {
                    $key = wp_date('Y-m-d', (int) $row->time);
                    $day = self::day($stats, $key);
                    $day[3]++;
                    $stats['days'][$key] = $day;
                }

                $stats['logins'] = array_map(static fn (object $row): array => ['l' => (string) $row->login, 'i' => (string) $row->ip, 't' => (int) $row->time], array_slice($rows, 0, 20));
                ksort($stats['days']);
                $stats['days'] = array_slice($stats['days'], -8, null, true);
            }
        }

        update_option(self::STATS, $stats, false);

        return $stats;
    }

    private static function countLogin(string $login): void
    {
        $stats = self::seed(self::stats());
        $key = wp_date('Y-m-d');
        $day = self::day($stats, $key);
        $day[3]++;
        $stats['days'][$key] = $day;
        ksort($stats['days']);
        $stats['days'] = array_slice($stats['days'], -8, null, true);
        array_unshift($stats['logins'], ['l' => $login, 'i' => self::ip(), 't' => time()]);
        $stats['logins'] = array_slice($stats['logins'], 0, 20);

        update_option(self::STATS, $stats, false);
    }

    private static function count(bool $known, bool $lockout): void
    {
        $stats = self::stats();
        $day = wp_date('Y-m-d');
        $stats['since'] = $stats['since'] ?: time();

        // a day: [failures, of them on existing accounts, lockouts, successful logins]
        $today = self::day($stats, $day);

        if ($lockout) {
            $stats['lockouts']++;
            $today[2]++;
        } else {
            $stats['fails']++;
            $today[0]++;
            $today[1] += $known ? 1 : 0;
        }

        $stats['days'][$day] = $today;
        ksort($stats['days']);
        $stats['days'] = array_slice($stats['days'], -8, null, true);

        update_option(self::STATS, $stats, false);
    }

    /** the lockout of this IP, or 0 */
    public static function lockedUntil(string $ip): int
    {
        $until = (int) (self::entries()[$ip]['u'] ?? 0);

        return $until > time() ? $until : 0;
    }

    // --- the login ---------------------------------------------------------------------------------------------

    /** a locked IP: refused, whatever the password */
    public function refuse($user)
    {
        $ip = self::ip();

        if ($this->isTrusted($ip) || !($until = self::lockedUntil($ip))) {
            return $user;
        }

        $this->left = -1;

        return new \WP_Error('core_locked', self::lockedText($until));
    }

    public function refuseApp(\WP_Error $error): void
    {
        $ip = self::ip();

        if (!$this->isTrusted($ip) && ($until = self::lockedUntil($ip))) {
            $error->add('core_locked', self::lockedText($until));
        }
    }

    public function failedApp($error = null): void
    {
        $this->failed('', $error instanceof \WP_Error ? $error : null);
    }

    /** a wrong password (not: the lockout itself, an account refused after the right one) */
    public function failed(string $login, ?\WP_Error $error = null): void
    {
        $codes = $error ? $error->get_error_codes() : [];

        if (array_intersect($codes, ['core_locked', 'mk_core_inactive', 'mk_core_expired'])) {
            return;
        }

        $ip = self::ip();

        if ($this->isTrusted($ip)) {
            return;
        }

        $known = $login !== '' && (get_user_by('login', $login) || get_user_by('email', $login));
        self::count($known, false);

        $data = self::entries();
        $now = time();
        $entry = ($data[$ip] ?? []) + ['f' => 0, 't' => $now, 'l' => 0, 'u' => 0, 'n' => $now, 'long' => false, 'who' => []];

        if ($now - (int) $entry['t'] > self::VALID) {
            $entry['f'] = 0;
            $entry['t'] = $now;
        }

        // the last lockout over 24 h ago – the earlier ones forgotten
        if ($now - (int) ($entry['lt'] ?? 0) > self::LOCKOUTS_WITHIN) {
            $entry['l'] = 0;
        }

        $entry['f']++;
        $entry['n'] = $now;

        if ($login !== '') {
            $who = array_values(array_unique([sanitize_user($login), ...(array) $entry['who']]));
            $entry['who'] = array_slice($who, 0, 5);
        }

        if ($entry['f'] >= $this->retries()) {
            $entry['l']++;
            $entry['lt'] = $now;
            $entry['long'] = $entry['l'] >= $this->lockouts();
            $entry['u'] = $now + ($entry['long'] ? $this->hours() * HOUR_IN_SECONDS : $this->minutes() * MINUTE_IN_SECONDS);
            $entry['f'] = 0;
            $entry['t'] = $now;

            if ($entry['long']) {
                $entry['l'] = 0;
            }

            $this->left = -1;
            self::count($known, true);
            $data[$ip] = $entry;
            self::save($data);

            do_action('mk_core/login/locked', $ip, $entry, (bool) $entry['long']);

            return;
        }

        $this->left = $this->retries() - (int) $entry['f'];
        $data[$ip] = $entry;
        self::save($data);
    }

    /** logged in – counted (the widget), the failures of this IP forgotten (its lockouts not) */
    public function succeeded(string $login = '', $user = null): void
    {
        self::countLogin($user instanceof \WP_User ? $user->user_login : $login);

        $ip = self::ip();
        $data = self::entries();

        if (isset($data[$ip]) && (int) $data[$ip]['f'] > 0) {
            $data[$ip]['f'] = 0;
            self::save($data);
        }
    }

    /** the login page: the lockout, or how many attempts are left */
    public function message(string $html): string
    {
        global $errors;

        $until = $errors instanceof \WP_Error && in_array('core_locked', $errors->get_error_codes(), true) ? self::lockedUntil(self::ip()) : 0;

        if ($this->left === -1 || $until) {
            return '<strong>' . esc_html__('Za dużo nieudanych prób.', 'mk-core') . '</strong> ' . esc_html(self::lockedText($until ?: self::lockedUntil(self::ip()), false));
        }

        if ($this->left !== null && $this->left > 0 && Settings::get($this->login, 'limit_left') && trim(wp_strip_all_tags($html)) !== '') {
            return $html . '<br>' . esc_html(self::leftText($this->left));
        }

        return $html;
    }

    private static function lockedText(int $until, bool $lead = true): string
    {
        $wait = $until > time() ? human_time_diff(time(), $until) : __('chwilę', 'mk-core');

        /* translators: %s: how long – „20 minut” */
        return ($lead ? __('Za dużo nieudanych prób.', 'mk-core') . ' ' : '') . sprintf(__('Spróbuj ponownie za %s.', 'mk-core'), $wait);
    }

    /** „Została 1 próba.”, „Zostały 2 próby.”, „Zostało 5 prób.” */
    public static function leftText(int $left): string
    {
        $tens = $left % 100;

        return match (true) {
            $left === 1 => __('Została 1 próba.', 'mk-core'),
            $left % 10 >= 2 && $left % 10 <= 4 && ($tens < 12 || $tens > 14) => sprintf(__('Zostały %d próby.', 'mk-core'), $left),
            default => sprintf(__('Zostało %d prób.', 'mk-core'), $left),
        };
    }

    // --- unlocking ---------------------------------------------------------------------------------------------

    public static function unlock(string $ip): bool
    {
        $data = self::entries();

        if (!isset($data[$ip])) {
            return false;
        }

        unset($data[$ip]);
        update_option(self::OPTION, $data, false);

        return true;
    }

    /** the widget's „Odblokuj” */
    public function unlockAction(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Brak uprawnień.', 'mk-core'), 403);
        }

        check_admin_referer('mk_core_login_unlock');
        self::unlock(sanitize_text_field(wp_unslash((string) ($_POST['ip'] ?? ''))));

        wp_safe_redirect(admin_url('index.php#core_login_attempts'));
        exit;
    }

    /**
     * Unlock an address blocked by Logowanie → Limit prób.
     *
     * ## OPTIONS
     *
     * [<ip>]
     * : The address to unlock.
     *
     * [--all]
     * : Unlock every address.
     *
     * [--list]
     * : Show the addresses locked now.
     *
     * @param string[] $args
     * @param array<string, mixed> $assoc
     */
    public function cli(array $args, array $assoc): void
    {
        if (!empty($assoc['list'])) {
            $now = time();

            foreach (self::entries() as $ip => $entry) {
                if ((int) $entry['u'] > $now) {
                    \WP_CLI::line(sprintf('%s  do %s  %s', $ip, wp_date('d.m.Y H:i', (int) $entry['u']), implode(', ', (array) $entry['who'])));
                }
            }

            return;
        }

        if (!empty($assoc['all'])) {
            update_option(self::OPTION, [], false);
            \WP_CLI::success(__('Odblokowano wszystkie adresy.', 'mk-core'));

            return;
        }

        $ip = (string) ($args[0] ?? '');

        if ($ip === '') {
            \WP_CLI::error(__('Podaj adres IP, --all albo --list.', 'mk-core'));
        }

        self::unlock($ip)
            ? \WP_CLI::success(sprintf(__('Odblokowano %s.', 'mk-core'), $ip))
            : \WP_CLI::warning(sprintf(__('%s nie był na liście.', 'mk-core'), $ip));
    }

    // --- the dashboard widget „Próby logowania” ---------------------------------------------------------------

    public function renderWidget(): void
    {
        $stats = self::seed(self::stats());
        $entries = self::entries();
        $now = time();
        $admin = current_user_can('manage_options');
        $today = $stats['days'][wp_date('Y-m-d')] ?? [0, 0];
        $locked = array_filter($entries, static fn (array $entry): bool => (int) $entry['u'] > $now);

        // 7 days, oldest first; the header's numbers – today and the 7 days: successful, failed, lockouts
        $days = [];
        $periods = ['today' => [0, 0, 0], 'week' => [0, 0, 0]];

        for ($i = 6; $i >= 0; $i--) {
            $time = $now - $i * DAY_IN_SECONDS;
            $key = wp_date('Y-m-d', $time);
            $day = self::day($stats, $key);
            $numbers = [$day[3], $day[0], $day[2]];
            $days[] = ['label' => $i === 0 ? __('dziś', 'mk-core') : wp_date('D', $time), 'ok' => $day[3], 'count' => $day[0]];

            foreach ($numbers as $n => $value) {
                $periods['week'][$n] += $value;
                $periods['today'][$n] += $i === 0 ? $value : 0;
            }
        }

        // the last day's addresses: the locked ones first, then the latest; all of them locked in sight, at least five
        $entries = array_filter($entries, static fn (array $entry): bool => (int) $entry['u'] > $now || $now - (int) $entry['n'] < DAY_IN_SECONDS);
        uasort($entries, static fn (array $a, array $b): int => [(int) ($b['u'] > $now), (int) $b['n']] <=> [(int) ($a['u'] > $now), (int) $a['n']]);
        $shown = max(5, count($locked));
        $recent = array_slice($entries, 0, $shown, true);
        $hidden = array_slice($entries, $shown, null, true);

        // who logged in lately – administrators
        $logins = $admin ? array_slice($stats['logins'], 0, 5) : [];
        $limit = $this;
        $settings = $admin ? SettingsPage::url('login') . '#limit' : '';

        include \MKCore\Plugin::instance()->path('views/dashboard-logins.php');
    }
}
