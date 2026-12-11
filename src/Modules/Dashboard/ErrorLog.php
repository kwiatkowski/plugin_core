<?php

namespace Core\Modules\Dashboard;

use Core\Support\UserAgent;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * „Błędy” on „Pulpit”: what goes wrong on the site, collected as it happens –
 *  - 404: a page not found (the address, where the visitor came from); the scanners' guesses (.php, .env, wp-admin …)
 *    left out;
 *  - PHP: warnings and fatal errors (the message, the file and line);
 *  - maile: a mail WordPress could not send (wp_mail_failed – the forms' too).
 * One row per error (the same address, message or mail – a counter), with its count per day for the last 8 days;
 * written once at the end of the request. Rows not seen for 30 days go. The cron's late jobs are read live (cronLate).
 */
final class ErrorLog
{
    private const VERSION = 2;

    private const VERSION_OPTION = 'core_errors_db';

    /** rows not seen for this long are deleted */
    public const KEEP_DAYS = 30;

    /** the list: errors seen in the last 7 days, a page of 10 */
    public const PER_PAGE = 10;

    /** the kinds, in the chips' order */
    public const KINDS = ['404', 'php', 'mail'];

    /** an administrator's word about an error – as „Historia”'s marks; it stays when the error comes again */
    public const MARKS = ['ok', 'suspicious', 'unclear'];

    /** a scanner's guess, not a broken link: scripts, configs, backups, WordPress' own folders */
    private const SCANNER = '#(\.(php\d?|env|ini|sql|bak|old|log|ya?ml|cgi|asp|aspx|jsp|git|svn|DS_Store)$)|(^/(wp-admin|wp-includes|cgi-bin|vendor/|node_modules/|\.well-known/(?!assetlinks|apple))|/\.)|((^|/)(error_log|readme\.html|license\.txt|composer\.(json|lock)|package(-lock)?\.json)$)|(^/wp-content(/(uploads|plugins|themes))?/?$)|xmlrpc|wlwmanifest|phpmyadmin#i';

    /** @var array<string, array{kind: string, title: string, detail: string}> what this request saw */
    private static array $buffer = [];

    /** @var callable|null the error handler before ours – asked too */
    private static $previous = null;

    private static bool $writing = false;

    public static function table(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'core_errors';
    }

    public static function boot(): void
    {
        add_action('template_redirect', [self::class, 'notFound'], 999);
        add_action('wp_mail_failed', [self::class, 'mailFailed']);

        self::$previous = set_error_handler([self::class, 'phpError'], E_WARNING | E_USER_WARNING | E_USER_ERROR | E_RECOVERABLE_ERROR);
        register_shutdown_function([self::class, 'shutdown']);
    }

    /** the table – once per version */
    public static function install(): void
    {
        if ((int) get_option(self::VERSION_OPTION) === self::VERSION) {
            return;
        }

        global $wpdb;

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        dbDelta('CREATE TABLE ' . self::table() . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  hash char(32) NOT NULL DEFAULT '',
  kind varchar(10) NOT NULL DEFAULT '',
  title varchar(255) NOT NULL DEFAULT '',
  detail varchar(255) NOT NULL DEFAULT '',
  count int(10) unsigned NOT NULL DEFAULT 0,
  first int(10) unsigned NOT NULL DEFAULT 0,
  last int(10) unsigned NOT NULL DEFAULT 0,
  days text NULL,
  mark varchar(20) NOT NULL DEFAULT '',
  marked varchar(255) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  UNIQUE KEY hash (hash),
  KEY last (last),
  KEY kind_last (kind,last)
) " . $wpdb->get_charset_collate() . ';');

        update_option(self::VERSION_OPTION, self::VERSION, true);
    }

    // ---- collecting

    public static function notFound(): void
    {
        if (!is_404() || is_admin() || wp_doing_ajax() || (defined('REST_REQUEST') && REST_REQUEST)) {
            return;
        }

        $path = (string) wp_parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);

        if ($path === '' || preg_match(self::SCANNER, $path)) {
            return;
        }

        $referer = (string) wp_parse_url((string) ($_SERVER['HTTP_REFERER'] ?? ''), PHP_URL_HOST);
        $own = (string) wp_parse_url(home_url(), PHP_URL_HOST);
        $from = $referer === '' ? __('bez odsyłacza', 'core') : ($referer === $own ? __('link na stronie', 'core') : sprintf(__('z %s', 'core'), preg_replace('/^www\./', '', $referer)));
        $agent = UserAgent::label((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));

        self::add('404', rawurldecode($path), implode(' · ', array_filter([$from, $agent])), $path);
    }

    /** @param \WP_Error $error */
    public static function mailFailed($error): void
    {
        $data = is_wp_error($error) ? (array) $error->get_error_data() : [];
        $subject = (string) ($data['subject'] ?? '');
        $message = is_wp_error($error) ? $error->get_error_message() : '';
        $to = implode(', ', array_map('strval', (array) ($data['to'] ?? [])));

        self::add('mail', $subject !== '' ? sprintf(__('Nie wysłano maila: %s', 'core'), $subject) : __('Nie wysłano maila', 'core'), implode(' · ', array_filter([$message, $to])), $subject . '|' . $message);
    }

    /** a warning (and the user errors) – noted; the error goes on as before (the previous handler, PHP's own) */
    public static function phpError(int $type, string $message, string $file = '', int $line = 0): bool
    {
        if ((error_reporting() & $type) && !self::$writing && $file !== __FILE__) {
            self::php($type, $message, $file, $line);
        }

        return self::$previous ? (bool) call_user_func(self::$previous, $type, $message, $file, $line) : false;
    }

    /** the end of the request: a fatal error noted, then everything written at once */
    public static function shutdown(): void
    {
        $last = error_get_last();

        if ($last && in_array($last['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
            self::php($last['type'], (string) $last['message'], (string) $last['file'], (int) $last['line']);
        }

        if (!self::$buffer || !isset($GLOBALS['wpdb']) || !function_exists('get_option')) {
            return;
        }

        self::$writing = true;

        try {
            self::write();
        } catch (\Throwable $e) {
            // never a second error out of the first
        }

        self::$writing = false;
    }

    private static function php(int $type, string $message, string $file, int $line): void
    {
        $names = [E_WARNING => 'Warning', E_USER_WARNING => 'Warning', E_USER_ERROR => 'Error', E_RECOVERABLE_ERROR => 'Error', E_ERROR => 'Fatal error', E_PARSE => 'Parse error', E_CORE_ERROR => 'Fatal error', E_COMPILE_ERROR => 'Fatal error'];
        // a fatal error's message carries its trace – the first line is enough
        $message = trim(strtok($message, "\n") ?: $message);
        $where = self::shortPath($file) . ($line ? ':' . $line : '');

        self::add('php', ($names[$type] ?? 'Error') . ': ' . $message, $where, $message . '|' . $where);
    }

    /** the file from the site's root – not the server's folders */
    private static function shortPath(string $file): string
    {
        $root = defined('WP_CONTENT_DIR') ? dirname(WP_CONTENT_DIR, 2) : ABSPATH;

        return ltrim(str_replace(wp_normalize_path($root), '', wp_normalize_path($file)), '/');
    }

    private static function add(string $kind, string $title, string $detail, string $key): void
    {
        $hash = md5($kind . '|' . $key);

        self::$buffer[$hash] ??= ['kind' => $kind, 'title' => mb_substr($title, 0, 255), 'detail' => mb_substr($detail, 0, 255), 'count' => 0];
        self::$buffer[$hash]['count']++;
        self::$buffer[$hash]['detail'] = mb_substr($detail, 0, 255);
    }

    private static function write(): void
    {
        global $wpdb;

        self::install();

        $now = time();
        $today = wp_date('Y-m-d', $now);
        $table = self::table();

        foreach (self::$buffer as $hash => $error) {
            $row = $wpdb->get_row($wpdb->prepare("SELECT id, days FROM {$table} WHERE hash = %s", $hash));
            $days = $row ? (array) json_decode((string) $row->days, true) : [];
            $days[$today] = (int) ($days[$today] ?? 0) + $error['count'];
            krsort($days);
            $days = array_slice($days, 0, 8, true);

            if ($row) {
                $wpdb->query($wpdb->prepare(
                    "UPDATE {$table} SET count = count + %d, last = %d, detail = %s, days = %s WHERE id = %d",
                    $error['count'], $now, $error['detail'], wp_json_encode($days), $row->id
                ));
            } else {
                $wpdb->insert($table, ['hash' => $hash, 'kind' => $error['kind'], 'title' => $error['title'], 'detail' => $error['detail'], 'count' => $error['count'], 'first' => $now, 'last' => $now, 'days' => wp_json_encode($days)]);
            }
        }

        self::$buffer = [];

        // now and then: the old ones out
        if (mt_rand(1, 50) === 1) {
            $wpdb->query($wpdb->prepare("DELETE FROM {$table} WHERE last < %d", $now - self::KEEP_DAYS * DAY_IN_SECONDS));
        }
    }

    // ---- reading

    /**
     * The numbers for the header (today, 7 days – per kind), a page of the errors seen in the last 7 days (a kind
     * chosen or all), each kind's count, the last mail error.
     *
     * @return array{
     *   periods: array{today: array<string, int>, week: array<string, int>},
     *   items: list<array{kind: string, title: string, detail: string, count: int, last: int}>,
     *   kinds: array<string, int>, page: int, pages: int, total: int, per: int, mail: ?array{last: int, detail: string}
     * }
     */
    public static function overview(int $page = 1, string $kind = 'all', string $mark = ''): array
    {
        global $wpdb;

        $periods = ['today' => array_fill_keys(self::KINDS, 0), 'week' => array_fill_keys(self::KINDS, 0)];
        $kinds = ['all' => 0] + array_fill_keys(self::KINDS, 0);
        $out = ['periods' => $periods, 'items' => [], 'kinds' => $kinds, 'marks' => ['any' => 0, 'none' => 0] + array_fill_keys(self::MARKS, 0), 'page' => 1, 'pages' => 1, 'total' => 0, 'per' => self::PER_PAGE, 'mail' => null];

        // no table yet (nothing went wrong so far); an older one – its new columns added first
        if (!get_option(self::VERSION_OPTION)) {
            return $out;
        }

        self::install();

        $table = self::table();
        $since = (new \DateTimeImmutable('today', wp_timezone()))->modify('-6 days');
        $rows = $wpdb->get_results($wpdb->prepare("SELECT id, kind, title, detail, last, days, mark, marked FROM {$table} WHERE last >= %d ORDER BY last DESC LIMIT 1000", $since->getTimestamp()));
        $today = wp_date('Y-m-d');
        $from = $since->format('Y-m-d');
        $all = [];

        foreach ($rows as $row) {
            if (!isset($kinds[$row->kind])) {
                continue;
            }

            $days = (array) json_decode((string) $row->days, true);
            $week = 0;

            foreach ($days as $day => $n) {
                if ($day >= $from) {
                    $week += (int) $n;
                }
            }

            $periods['today'][$row->kind] += (int) ($days[$today] ?? 0);
            $periods['week'][$row->kind] += $week;
            $all[] = ['id' => (int) $row->id, 'kind' => (string) $row->kind, 'title' => (string) $row->title, 'detail' => (string) $row->detail, 'count' => $week, 'last' => (int) $row->last, 'mark' => (string) $row->mark, 'marked' => (string) $row->marked];

            if ($row->kind === 'mail' && $out['mail'] === null) {
                $out['mail'] = ['last' => (int) $row->last, 'detail' => (string) $row->detail];
            }
        }

        // the mark filter: one of them, any (Oznaczone), none (Bez oznaczenia) – as „Historia”'s
        $marked = static fn (array $item): bool => $mark === ''
            || ($mark === 'any' ? $item['mark'] !== '' : ($mark === 'none' ? $item['mark'] === '' : $item['mark'] === $mark));
        $ofKind = static fn (array $item): bool => $kind === 'all' || $item['kind'] === $kind;

        // the kinds' counts with the mark chosen; the marks' with the kind chosen
        $marks = $out['marks'];

        foreach ($all as $item) {
            if ($marked($item)) {
                $kinds['all']++;
                $kinds[$item['kind']]++;
            }

            if ($ofKind($item)) {
                $marks[$item['mark'] !== '' && isset($marks[$item['mark']]) ? $item['mark'] : 'none']++;
                $marks['any'] += $item['mark'] !== '' ? 1 : 0;
            }
        }

        $found = array_values(array_filter($all, static fn (array $item): bool => $ofKind($item) && $marked($item)));
        $total = count($found);
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min(max(1, $page), $pages);

        return ['periods' => $periods, 'items' => array_slice($found, ($page - 1) * self::PER_PAGE, self::PER_PAGE), 'kinds' => $kinds, 'marks' => $marks, 'page' => $page, 'pages' => $pages, 'total' => $total, 'per' => self::PER_PAGE, 'mail' => $out['mail']];
    }

    /** An error marked (one of MARKS) or its mark taken off (''): who and when noted; false – no such error. */
    public static function setMark(int $id, string $mark): bool
    {
        global $wpdb;

        if ($id <= 0 || ($mark !== '' && !in_array($mark, self::MARKS, true)) || !get_option(self::VERSION_OPTION)) {
            return false;
        }

        self::install();

        $user = wp_get_current_user();
        $marked = $mark === '' ? '' : trim($user->display_name . ' · ' . wp_date('d.m.Y H:i'));

        return $wpdb->update(self::table(), ['mark' => $mark, 'marked' => $marked], ['id' => $id]) !== false;
    }

    /** @return array{count: int, oldest: int} the cron's jobs more than 10 minutes late – how many, since when */
    public static function cronLate(): array
    {
        $late = 0;
        $oldest = 0;
        $limit = time() - 10 * MINUTE_IN_SECONDS;

        foreach ((array) _get_cron_array() as $time => $hooks) {
            if ((int) $time >= $limit) {
                continue;
            }

            foreach ((array) $hooks as $events) {
                $late += count((array) $events);
            }

            $oldest = $oldest ? min($oldest, (int) $time) : (int) $time;
        }

        return ['count' => $late, 'oldest' => $oldest];
    }
}
