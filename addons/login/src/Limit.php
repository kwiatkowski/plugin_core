<?php

namespace Core\Addons\Login;

use Core\Modules\Settings\SettingsPage;
use Core\Support\Settings;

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
 *  - a lockout: action `core/login/locked` (ip, entry, long) – Użytkownicy → Powiadomienia sends it;
 *  - unlocking: the widget (administrators) or `wp login-unlock <ip>` / `--all` / `--list`.
 */
final class Limit
{
    public const OPTION = 'core_login_limit';

    public const STATS = 'core_login_stats';

    /** failures count this long */
    private const VALID = 12 * HOUR_IN_SECONDS;

    /** lockouts this long apart lead to the longer one */
    private const LOCKOUTS_WITHIN = DAY_IN_SECONDS;

    /** the attempts kept for the widget's list – 10 pages */
    private const ATTEMPTS = 100;

    /** the widget's list – a page */
    public const PER_PAGE = 10;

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

        add_action('admin_post_core_login_unlock', [$this, 'unlockAction']);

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

        return (string) apply_filters('core/login/ip', $ip !== '' ? $ip : '0.0.0.0');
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
     * days: [failures, of them on existing accounts, lockouts, successful logins]; logins: the latest attempts, newest
     * first – k: ok (logged in), fail (a wrong password or login), lock (the address locked); without k – ok (before)
     *
     * @return array{since: int, fails: int, lockouts: int, days: array<string, array<int, int>>, logins: list<array{l: string, i: string, t: int, k?: string}>, seeded: int, seededAll: int}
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
            'seededAll' => (int) ($stats['seededAll'] ?? 0),
            'seededAgents' => (int) ($stats['seededAgents'] ?? 0),
            'seededCounts' => (int) ($stats['seededCounts'] ?? 0),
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
            return self::seedAll($stats);
        }

        $stats['seeded'] = time();

        if (class_exists(\Core\Addons\History\Log::class)) {
            $table = \Core\Addons\History\Log::table();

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

        return self::seedAll($stats);
    }

    /**
     * The failed ones weren't in the list before – once, the last 30 days of attempts from Historia (when it's on),
     * merged with what's kept.
     */
    private static function seedAll(array $stats): array
    {
        global $wpdb;

        if ($stats['seededAll']) {
            return self::seedAgents($stats);
        }

        $stats['seededAll'] = time();

        if (class_exists(\Core\Addons\History\Log::class)) {
            $table = \Core\Addons\History\Log::table();

            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) === $table) {
                $rows = $wpdb->get_results($wpdb->prepare('SELECT action, login, object, ip, time FROM ' . $table . " WHERE type = 'login' AND action IN ('login', 'login_failed', 'login_locked') AND time >= %d ORDER BY time DESC LIMIT %d", time() - 30 * DAY_IN_SECONDS, self::ATTEMPTS)) ?: [];
                $kinds = ['login' => 'ok', 'login_failed' => 'fail', 'login_locked' => 'lock'];
                $all = $stats['logins'];

                foreach ($rows as $row) {
                    $all[] = [
                        'l' => (string) ($row->action === 'login' ? $row->login : ($row->action === 'login_failed' && $row->object !== '—' ? $row->object : '')),
                        'i' => (string) $row->ip,
                        't' => (int) $row->time,
                        'k' => $kinds[$row->action],
                    ];
                }

                // the same attempt kept and in Historia – once
                $seen = [];
                $all = array_values(array_filter($all, static function (array $entry) use (&$seen): bool {
                    $key = ($entry['k'] ?? 'ok') . '|' . $entry['t'] . '|' . $entry['l'];

                    return !isset($seen[$key]) && ($seen[$key] = true);
                }));
                usort($all, static fn (array $a, array $b): int => (int) $b['t'] <=> (int) $a['t']);
                $stats['logins'] = array_slice($all, 0, self::ATTEMPTS);
            }
        }

        update_option(self::STATS, $stats, false);

        return $stats;
    }

    /** the browsers weren't kept before – once, those of the listed attempts from Historia (when it's on) */
    private static function seedAgents(array $stats): array
    {
        global $wpdb;

        if ($stats['seededAgents']) {
            return self::seedCounts($stats);
        }

        $stats['seededAgents'] = time();
        $times = array_map(static fn (array $entry): int => (int) $entry['t'], $stats['logins']);

        if ($times && class_exists(\Core\Addons\History\Log::class)) {
            $table = \Core\Addons\History\Log::table();

            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) === $table) {
                $rows = $wpdb->get_results($wpdb->prepare('SELECT action, time, data FROM ' . $table . " WHERE type = 'login' AND action IN ('login', 'login_failed', 'login_locked') AND time BETWEEN %d AND %d", min($times) - 5, max($times) + 5)) ?: [];
                $kinds = ['login' => 'ok', 'login_failed' => 'fail', 'login_locked' => 'lock'];
                $agents = [];

                foreach ($rows as $row) {
                    $data = json_decode((string) $row->data, true);

                    if (is_array($data) && !empty($data['ua'])) {
                        $agents[$kinds[$row->action] . '|' . $row->time] = (string) $data['ua'];
                    }
                }

                foreach ($stats['logins'] as &$entry) {
                    if (empty($entry['a'])) {
                        // the same attempt – its kind, the same second or one off (Historia and the count apart)
                        foreach ([0, -1, 1] as $off) {
                            $found = $agents[($entry['k'] ?? 'ok') . '|' . ((int) $entry['t'] + $off)] ?? '';

                            if ($found !== '') {
                                $entry['a'] = $found;
                                break;
                            }
                        }
                    }
                }

                unset($entry);
            }
        }

        update_option(self::STATS, $stats, false);

        return $stats;
    }

    /**
     * The chart and the header count by the day; the list got attempts from Historia the count never saw – once, each
     * of the last 8 days counts at least what the list has of it (successful, failed, lockouts), so both say the same.
     */
    private static function seedCounts(array $stats): array
    {
        if ($stats['seededCounts']) {
            return $stats;
        }

        $stats['seededCounts'] = time();
        $since = (new \DateTimeImmutable('today', wp_timezone()))->modify('-7 days')->getTimestamp();
        $listed = [];

        foreach ($stats['logins'] as $entry) {
            if ((int) $entry['t'] < $since) {
                continue;
            }

            $key = wp_date('Y-m-d', (int) $entry['t']);
            // a day: [failures, of them on existing accounts, lockouts, successful logins]
            $slot = ['fail' => 0, 'lock' => 2][$entry['k'] ?? 'ok'] ?? 3;
            $listed[$key] ??= [0, 0, 0, 0];
            $listed[$key][$slot]++;
        }

        foreach ($listed as $key => $numbers) {
            $day = self::day($stats, $key);

            foreach ([0, 2, 3] as $slot) {
                $day[$slot] = max($day[$slot], $numbers[$slot]);
            }

            $stats['days'][$key] = $day;
        }

        ksort($stats['days']);
        $stats['days'] = array_slice($stats['days'], -8, null, true);
        update_option(self::STATS, $stats, false);

        return $stats;
    }

    /** an attempt to the widget's list, newest first */
    private static function remember(array $stats, string $login, string $kind): array
    {
        $agent = substr(sanitize_text_field(wp_unslash((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''))), 0, 300);
        array_unshift($stats['logins'], ['l' => $login, 'i' => self::ip(), 't' => time(), 'k' => $kind, 'a' => $agent]);
        $stats['logins'] = array_slice($stats['logins'], 0, self::ATTEMPTS);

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
        $stats = self::remember($stats, $login, 'ok');

        update_option(self::STATS, $stats, false);
    }

    private static function count(bool $known, bool $lockout, string $login = ''): void
    {
        $stats = self::seed(self::stats());
        $stats = self::remember($stats, $login, $lockout ? 'lock' : 'fail');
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

        if (array_intersect($codes, ['core_locked', 'core_inactive', 'core_expired'])) {
            return;
        }

        $ip = self::ip();

        if ($this->isTrusted($ip)) {
            return;
        }

        $known = $login !== '' && (get_user_by('login', $login) || get_user_by('email', $login));
        self::count($known, false, sanitize_user($login));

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
            self::count($known, true, sanitize_user($login));
            $data[$ip] = $entry;
            self::save($data);

            do_action('core/login/locked', $ip, $entry, (bool) $entry['long']);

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
            return '<strong>' . esc_html__('Za dużo nieudanych prób.', 'core') . '</strong> ' . esc_html(self::lockedText($until ?: self::lockedUntil(self::ip()), false));
        }

        if ($this->left !== null && $this->left > 0 && Settings::get($this->login, 'limit_left') && trim(wp_strip_all_tags($html)) !== '') {
            return $html . '<br>' . esc_html(self::leftText($this->left));
        }

        return $html;
    }

    private static function lockedText(int $until, bool $lead = true): string
    {
        $wait = $until > time() ? human_time_diff(time(), $until) : __('chwilę', 'core');

        /* translators: %s: how long – „20 minut” */
        return ($lead ? __('Za dużo nieudanych prób.', 'core') . ' ' : '') . sprintf(__('Spróbuj ponownie za %s.', 'core'), $wait);
    }

    /** „Została 1 próba.”, „Zostały 2 próby.”, „Zostało 5 prób.” */
    public static function leftText(int $left): string
    {
        $tens = $left % 100;

        return match (true) {
            $left === 1 => __('Została 1 próba.', 'core'),
            $left % 10 >= 2 && $left % 10 <= 4 && ($tens < 12 || $tens > 14) => sprintf(__('Zostały %d próby.', 'core'), $left),
            default => sprintf(__('Zostało %d prób.', 'core'), $left),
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
            wp_die(esc_html__('Brak uprawnień.', 'core'), 403);
        }

        check_admin_referer('core_login_unlock');
        self::unlock(sanitize_text_field(wp_unslash((string) ($_POST['ip'] ?? ''))));

        wp_safe_redirect(\Core\Plugin::instance()->module('dashboard') !== null ? \Core\Modules\Dashboard\DashboardWidget::deskUrl() . '#core_login_attempts' : admin_url());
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
            \WP_CLI::success(__('Odblokowano wszystkie adresy.', 'core'));

            return;
        }

        $ip = (string) ($args[0] ?? '');

        if ($ip === '') {
            \WP_CLI::error(__('Podaj adres IP, --all albo --list.', 'core'));
        }

        self::unlock($ip)
            ? \WP_CLI::success(sprintf(__('Odblokowano %s.', 'core'), $ip))
            : \WP_CLI::warning(sprintf(__('%s nie był na liście.', 'core'), $ip));
    }

    // --- the dashboard widget „Próby logowania” ---------------------------------------------------------------

    /**
     * @param mixed $page the list's page – WordPress calls it with its own arguments (the dashboard: '', the box)
     * @param string $kind the list's filter: all, ok (logged in), fail (failed and the lockouts)
     * @param string $day the day (Y-m-d), '' – all
     * @param string $who the login, '' – everybody
     * @param string $range week – the dashboard: the attempts of the last 7 days; all – Logowanie's tab: all kept (ATTEMPTS)
     */
    public function renderWidget($page = 1, $kind = 'all', $day = '', $who = '', $range = 'week'): void
    {
        $full = $range === 'all';
        $page = is_int($page) ? $page : 1;
        $kind = in_array($kind, ['ok', 'fail'], true) ? $kind : 'all';
        $wantDay = is_string($day) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) ? $day : '';
        $wantWho = is_string($who) ? $who : '';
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
            $days[] = ['label' => $i === 0 ? __('dziś', 'core') : wp_date('D', $time), 'ok' => $day[3], 'count' => $day[0], 'day' => $key];

            foreach ($numbers as $n => $value) {
                $periods['week'][$n] += $value;
                $periods['today'][$n] += $i === 0 ? $value : 0;
            }
        }

        // the locked addresses, the longest lockout first – „Odblokuj”
        uasort($locked, static fn (array $a, array $b): int => (int) $b['u'] <=> (int) $a['u']);

        // the attempts – successful and failed in one list, a page of it (administrators)
        $all = $admin ? $stats['logins'] : [];

        // the dashboard: only the last 7 days (as the chart) – the older ones in Logowanie's tab
        if (!$full) {
            $from = (new \DateTimeImmutable('today', wp_timezone()))->modify('-6 days')->getTimestamp();
            $all = array_values(array_filter($all, static fn (array $entry): bool => (int) $entry['t'] >= $from));
        }
        $isOk = static fn (array $entry): bool => ($entry['k'] ?? 'ok') === 'ok';
        $byKind = static fn (array $entry): bool => $kind === 'all' || $isOk($entry) === ($kind === 'ok');
        $byDay = static fn (array $entry): bool => $wantDay === '' || wp_date('Y-m-d', (int) $entry['t']) === $wantDay;
        $byWho = static fn (array $entry): bool => $wantWho === '' || (string) $entry['l'] === $wantWho;

        // each filter's choices: what the other two leave – only what is on the list
        $chipped = array_filter($all, static fn (array $entry): bool => $byDay($entry) && $byWho($entry));
        $counts = ['all' => count($chipped), 'ok' => count(array_filter($chipped, $isOk))];
        $counts['fail'] = $counts['all'] - $counts['ok'];
        $dayList = [];
        $people = [];

        foreach ($all as $entry) {
            if ($byKind($entry) && $byWho($entry)) {
                $key = wp_date('Y-m-d', (int) $entry['t']);
                $dayList[$key] ??= ['day' => $key, 'label' => \Core\Support\Dates::dayLabel((int) $entry['t']), 'count' => 0];
                $dayList[$key]['count']++;
            }

            if ($byKind($entry) && $byDay($entry) && (string) $entry['l'] !== '') {
                $login = (string) $entry['l'];
                $people[$login] ??= ['login' => $login, 'count' => 0];
                $people[$login]['count']++;
            }
        }

        uasort($people, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);
        $all = array_values(array_filter($all, static fn (array $entry): bool => $byKind($entry) && $byDay($entry) && $byWho($entry)));
        $filter = $kind;
        $pickedDay = $wantDay;
        $pickedWho = $wantWho;
        $pages = max(1, (int) ceil(count($all) / self::PER_PAGE));
        $page = min(max(1, $page), $pages);
        $logins = array_slice($all, ($page - 1) * self::PER_PAGE, self::PER_PAGE);
        $total = count($all);
        $per = self::PER_PAGE;
        $limit = $this;
        $settings = $admin && !$full ? SettingsPage::url('login') . '#core_login_attempts_all' : '';

        include \Core\Plugin::instance()->path('views/dashboard-logins.php');
    }
}
