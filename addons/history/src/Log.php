<?php

namespace Core\Addons\History;

/**
 * Historia: the events' table ({prefix}core_history) – writing an event, the list with its filters, the numbers for
 * the widget and a row as the list's script draws it (assets/history.js).
 *
 * An event: when, who (the account, its role then, the address), what (type – a chip, action – a key, message – the
 * sentence with {object} in bold), how important (level: info, warning, error) and from where (source: admin, front,
 * cli, cron, rest, server, import). `data` (JSON): note – a short word after the meta (a post type, a status),
 * ua – the browser, diff – [label, before, after] rows, details – [label, value] rows, marked – who set the mark, when.
 *
 * mark: an administrator's word about the event – ok, suspicious (podejrzane), unclear (do wyjaśnienia); one per event,
 * seen by everyone who sees the event.
 */
final class Log
{
    /** the table's shape – a new number, dbDelta() brings the table up to it */
    private const VERSION = 2;

    private const VERSION_OPTION = 'core_history_db';

    /** an event's marks, in the menu's order */
    public const MARKS = ['ok', 'suspicious', 'unclear'];

    /** bumped with every mark set or taken off – an open list elsewhere (the tablet) draws itself again */
    public const MARKED_OPTION = 'core_history_marked';

    /** the types a non-administrator sees (the widget, the tab if they could open it) */
    public const PUBLIC_TYPES = ['content', 'media'];

    /** failed logins from one address within this many seconds – one event with a counter */
    private const GROUP_FAILED = 600;

    public static function table(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'core_history';
    }

    /** the table, made or brought up to date – once per version */
    public static function install(): void
    {
        $from = (int) get_option(self::VERSION_OPTION);

        if ($from === self::VERSION) {
            return;
        }

        global $wpdb;

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        dbDelta('CREATE TABLE ' . self::table() . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  time int(10) unsigned NOT NULL DEFAULT 0,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  login varchar(60) NOT NULL DEFAULT '',
  role varchar(64) NOT NULL DEFAULT '',
  ip varchar(45) NOT NULL DEFAULT '',
  level varchar(10) NOT NULL DEFAULT 'info',
  source varchar(10) NOT NULL DEFAULT '',
  type varchar(20) NOT NULL DEFAULT '',
  action varchar(40) NOT NULL DEFAULT '',
  message varchar(255) NOT NULL DEFAULT '',
  object varchar(255) NOT NULL DEFAULT '',
  object_id bigint(20) unsigned NOT NULL DEFAULT 0,
  count int(10) unsigned NOT NULL DEFAULT 1,
  data longtext NULL,
  mark varchar(20) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  KEY time (time),
  KEY type_time (type,time),
  KEY user_id (user_id),
  KEY ip (ip)
) " . $wpdb->get_charset_collate() . ';');

        // 2: the rows brought from Simple History about posts of a type now gone – their type, so they say what they were
        if ($from > 0 && $from < 2) {
            self::rememberTypes();
        }

        update_option(self::VERSION_OPTION, self::VERSION, true);
    }

    /** the post type of the imported content rows without one – from Simple History's tables, while they are there */
    private static function rememberTypes(): void
    {
        global $wpdb;

        $contexts = $wpdb->prefix . 'simple_history_contexts';

        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $contexts)) !== $contexts) {
            return;
        }

        $rows = $wpdb->get_results(
            'SELECT h.id, h.data, MAX(t.value) AS post_type FROM ' . self::table() . ' h'
            . ' JOIN ' . $contexts . " p ON p.`key` = 'post_id' AND p.value = h.object_id"
            . ' JOIN ' . $contexts . " t ON t.history_id = p.history_id AND t.`key` = 'post_type'"
            . " WHERE h.type = 'content' AND h.source = 'import' AND h.object_id > 0 GROUP BY h.id, h.data"
        );

        foreach ($rows as $row) {
            $data = json_decode((string) $row->data, true) ?: [];

            if (($data['note'] ?? '') !== '' || ($data['post_type'] ?? '') !== '' || (string) $row->post_type === '') {
                continue;
            }

            $data['post_type'] = (string) $row->post_type;
            $wpdb->update(self::table(), ['data' => (string) wp_json_encode($data, JSON_UNESCAPED_UNICODE)], ['id' => (int) $row->id]);
        }
    }

    /** the table and its version gone (wp history-drop) */
    public static function drop(): void
    {
        global $wpdb;

        $wpdb->query('DROP TABLE IF EXISTS ' . self::table());
        delete_option(self::VERSION_OPTION);
    }

    /**
     * An event written. $event: type, action, message (required); object, object_id, level, data, count, time, source,
     * ip, user (WP_User|int|null – default: whoever is logged in), login (when there is no account).
     *
     * @param array<string, mixed> $event
     */
    public static function add(array $event): int
    {
        global $wpdb;

        $user = $event['user'] ?? wp_get_current_user();
        $user = is_int($user) ? get_userdata($user) : $user;
        $user = $user instanceof \WP_User && $user->exists() ? $user : null;
        $data = (array) ($event['data'] ?? []);
        $time = (int) ($event['time'] ?? time());
        $ip = (string) ($event['ip'] ?? self::ip());

        if (!isset($data['ua']) && !isset($event['source']) && !empty($_SERVER['HTTP_USER_AGENT']) && self::source() !== 'cli') {
            $data['ua'] = substr(sanitize_text_field(wp_unslash((string) $_SERVER['HTTP_USER_AGENT'])), 0, 300);
        }

        $row = [
            'time' => $time,
            'user_id' => $user ? $user->ID : 0,
            'login' => substr($user ? $user->user_login : (string) ($event['login'] ?? ''), 0, 60),
            'role' => substr($user ? (string) (array_values($user->roles)[0] ?? '') : '', 0, 64),
            'ip' => substr($ip, 0, 45),
            'level' => in_array($event['level'] ?? '', ['info', 'warning', 'error'], true) ? $event['level'] : 'info',
            'source' => substr((string) ($event['source'] ?? self::source()), 0, 10),
            'type' => substr((string) $event['type'], 0, 20),
            'action' => substr((string) $event['action'], 0, 40),
            'message' => mb_substr((string) $event['message'], 0, 255),
            'object' => mb_substr(wp_strip_all_tags((string) ($event['object'] ?? '')), 0, 255),
            'object_id' => max(0, (int) ($event['object_id'] ?? 0)),
            'count' => max(1, (int) ($event['count'] ?? 1)),
            'data' => $data ? (string) wp_json_encode($data, JSON_UNESCAPED_UNICODE) : null,
        ];

        // a bot's failed logins: one event per address, the logins tried in its details
        if ($row['action'] === 'login_failed' && $row['ip'] !== '') {
            $last = $wpdb->get_row($wpdb->prepare('SELECT id, count, object, data FROM ' . self::table() . ' WHERE action = %s AND ip = %s AND time >= %d ORDER BY id DESC LIMIT 1', 'login_failed', $row['ip'], $time - self::GROUP_FAILED));

            if ($last) {
                $old = json_decode((string) $last->data, true) ?: [];
                $tried = array_values(array_unique(array_merge((array) ($old['tried'] ?? [$last->object]), [$row['object']])));
                $old['tried'] = array_slice($tried, -20);
                /* translators: %d: how many different logins */
                $old['note'] = count($tried) > 1 ? sprintf(__('różne loginy: %d', 'core'), count($tried)) : ($data['note'] ?? ($old['note'] ?? ''));

                $wpdb->update(self::table(), [
                    'time' => $time,
                    'count' => (int) $last->count + 1,
                    'object' => $row['object'],
                    'data' => (string) wp_json_encode($old, JSON_UNESCAPED_UNICODE),
                ], ['id' => (int) $last->id]);

                return (int) $last->id;
            }
        }

        $wpdb->insert(self::table(), $row);

        return (int) $wpdb->insert_id;
    }

    /** the address – as Logowanie → Limit prób sees it: REMOTE_ADDR, behind our own proxy the forwarded one */
    public static function ip(): string
    {
        if (defined('WP_CLI') && WP_CLI) {
            return '';
        }

        if (class_exists(\Core\Addons\Login\Limit::class)) {
            return \Core\Addons\Login\Limit::ip();
        }

        $public = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
        $remote = (string) filter_var((string) ($_SERVER['REMOTE_ADDR'] ?? ''), FILTER_VALIDATE_IP);

        if ($remote !== '' && filter_var($remote, FILTER_VALIDATE_IP, $public)) {
            return $remote;
        }

        $chain = array_reverse(array_map('trim', explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''))));
        $valid = array_values(array_filter($chain, static fn (string $item): bool => (bool) filter_var($item, FILTER_VALIDATE_IP)));
        $outside = array_values(array_filter($valid, static fn (string $item): bool => (bool) filter_var($item, FILTER_VALIDATE_IP, $public)));

        return $outside[0] ?? $valid[0] ?? $remote;
    }

    /** where the change came from */
    public static function source(): string
    {
        return match (true) {
            defined('WP_CLI') && WP_CLI => 'cli',
            wp_doing_cron() => 'cron',
            (defined('REST_REQUEST') && REST_REQUEST) || (defined('XMLRPC_REQUEST') && XMLRPC_REQUEST) => 'rest',
            is_admin() || wp_doing_ajax() => 'admin',
            default => 'front',
        };
    }

    /** the events older than so many days – gone */
    public static function purge(int $days): int
    {
        global $wpdb;

        return (int) $wpdb->query($wpdb->prepare('DELETE FROM ' . self::table() . ' WHERE time < %d', time() - max(1, $days) * DAY_IN_SECONDS));
    }

    /**
     * The filters as SQL. $skipType – without the chip (its counts).
     *
     * @param array<string, mixed> $filters
     * @return array{0: string, 1: list<mixed>}
     */
    private static function where(array $filters, bool $admin, bool $skipType = false): array
    {
        $sql = ['1=1'];
        $args = [];
        $in = static function (string $column, array $values) use (&$sql, &$args): void {
            $values = array_values(array_filter(array_map('strval', $values), 'strlen'));

            if ($values) {
                $sql[] = $column . ' IN (' . implode(',', array_fill(0, count($values), '%s')) . ')';
                array_push($args, ...$values);
            }
        };

        if (!$admin) {
            $in('type', self::PUBLIC_TYPES);
        }

        if (!$skipType && !empty($filters['type'])) {
            $in('type', [(string) $filters['type']]);
        }

        // the period: so many days back (today counts as one), or the dates from – to
        $zone = wp_timezone();
        $from = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) ($filters['from'] ?? ''), $zone);
        $to = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) ($filters['to'] ?? ''), $zone);

        if ($from || $to) {
            if ($from) {
                $sql[] = 'time >= %d';
                $args[] = $from->getTimestamp();
            }

            if ($to) {
                $sql[] = 'time < %d';
                $args[] = $to->modify('+1 day')->getTimestamp();
            }
        } elseif (($days = (int) ($filters['days'] ?? 0)) > 0) {
            $sql[] = 'time >= %d';
            $args[] = (new \DateTimeImmutable('today', $zone))->modify('-' . ($days - 1) . ' days')->getTimestamp();
        }

        if (($since = (int) ($filters['since'] ?? 0)) > 0) {
            $sql[] = 'id > %d';
            $args[] = $since;
        }

        if (($q = trim((string) ($filters['q'] ?? ''))) !== '') {
            global $wpdb;

            $like = '%' . $wpdb->esc_like($q) . '%';
            $sql[] = $admin ? '(object LIKE %s OR login LIKE %s OR message LIKE %s OR ip LIKE %s)' : '(object LIKE %s OR login LIKE %s OR message LIKE %s)';
            array_push($args, $like, $like, $like);

            if ($admin) {
                $args[] = $like;
            }
        }

        $in('login', (array) ($filters['users'] ?? []));
        $in('role', (array) ($filters['roles'] ?? []));

        if (!empty($filters['hide_me']) && get_current_user_id()) {
            $sql[] = 'user_id <> %d';
            $args[] = get_current_user_id();
        }

        if (in_array($filters['level'] ?? '', ['info', 'warning', 'error'], true)) {
            $sql[] = 'level = %s';
            $args[] = $filters['level'];
        } elseif (($filters['level'] ?? '') === 'problems') {
            // the header's „ostrzeżenia”: warnings and errors
            $sql[] = "level <> 'info'";
        }

        // the mark: one of them, any (Oznaczone), none (Bez oznaczenia)
        $mark = (string) ($filters['mark'] ?? '');

        if (in_array($mark, self::MARKS, true)) {
            $sql[] = 'mark = %s';
            $args[] = $mark;
        } elseif ($mark === 'any') {
            $sql[] = "mark <> ''";
        } elseif ($mark === 'none') {
            $sql[] = "mark = ''";
        }

        if (!empty($filters['source']) && is_string($filters['source'])) {
            $sql[] = 'source = %s';
            $args[] = sanitize_key($filters['source']);
        }

        // an address: exact, a beginning (83.24.) or an IPv4 range (83.24.0.0/16)
        if ($admin && ($ip = trim((string) ($filters['ip'] ?? ''))) !== '') {
            if (preg_match('#^(\d{1,3}(?:\.\d{1,3}){3})/(\d{1,2})$#', $ip, $match)) {
                $bits = max(0, min(32, (int) $match[2]));
                $start = (int) ip2long($match[1]) & ($bits ? (-1 << (32 - $bits)) & 0xFFFFFFFF : 0);
                $sql[] = 'INET_ATON(ip) BETWEEN %d AND %d';
                array_push($args, $start, $start + (2 ** (32 - $bits)) - 1);
            } elseif (filter_var($ip, FILTER_VALIDATE_IP)) {
                $sql[] = 'ip = %s';
                $args[] = $ip;
            } else {
                global $wpdb;

                $sql[] = 'ip LIKE %s';
                $args[] = $wpdb->esc_like(rtrim($ip, '*')) . '%';
            }
        }

        // an object: its id, or a part of its name
        if (($object = trim((string) ($filters['object'] ?? ''))) !== '') {
            global $wpdb;

            if (ctype_digit($object)) {
                $sql[] = '(object_id = %d OR object LIKE %s)';
                array_push($args, (int) $object, '%' . $wpdb->esc_like($object) . '%');
            } else {
                $sql[] = 'object LIKE %s';
                $args[] = '%' . $wpdb->esc_like($object) . '%';
            }
        }

        return [implode(' AND ', $sql), $args];
    }

    /**
     * A page of the list – newest first – with how many there are and the chips' counts.
     *
     * @param array<string, mixed> $filters
     * @return array{rows: list<object>, total: int, counts: array<string, int>}
     */
    public static function query(array $filters, int $page, int $per, bool $admin): array
    {
        global $wpdb;

        [$where, $args] = self::where($filters, $admin);
        $prepare = static fn (string $sql, array $args): string => $args ? (string) $wpdb->prepare($sql, ...$args) : $sql;

        $total = (int) $wpdb->get_var($prepare('SELECT COUNT(*) FROM ' . self::table() . ' WHERE ' . $where, $args));
        $rows = $wpdb->get_results($prepare('SELECT * FROM ' . self::table() . ' WHERE ' . $where . ' ORDER BY time DESC, id DESC LIMIT %d OFFSET %d', [...$args, $per, max(0, $page - 1) * $per])) ?: [];

        [$all, $allArgs] = self::where($filters, $admin, true);
        $counts = [];

        foreach ($wpdb->get_results($prepare('SELECT type, COUNT(*) AS n FROM ' . self::table() . ' WHERE ' . $all . ' GROUP BY type', $allArgs)) ?: [] as $count) {
            $counts[(string) $count->type] = (int) $count->n;
        }

        return ['rows' => $rows, 'total' => $total, 'counts' => $counts];
    }

    /**
     * Who is on the list – everybody the other filters let through (the person filter itself left out), the most
     * active first: the widget's „Wszyscy” dropdown.
     *
     * @return list<array{login: string, name: string, count: int, avatar: string, initials: string, hue: int}>
     */
    public static function people(array $filters, bool $admin): array
    {
        global $wpdb;

        unset($filters['users'], $filters['hide_me']);
        [$where, $args] = self::where($filters, $admin);
        $sql = 'SELECT login, MAX(user_id) AS user_id, COUNT(*) AS n FROM ' . self::table() . ' WHERE ' . $where . " AND login <> '' GROUP BY login ORDER BY n DESC, login LIMIT 30";
        $people = [];

        foreach ($wpdb->get_results($args ? (string) $wpdb->prepare($sql, ...$args) : $sql) ?: [] as $row) {
            $user = (int) $row->user_id ? get_userdata((int) $row->user_id) : false;
            $login = (string) $row->login;

            $people[] = [
                'login' => $login,
                'name' => $user ? (string) $user->display_name : $login,
                'count' => (int) $row->n,
                'avatar' => $user ? (string) get_avatar_url($user->ID, ['size' => 48, 'default' => '404']) : '',
                'initials' => self::initials($user ? $user->display_name : $login),
                'hue' => (int) (crc32($login) % 6),
            ];
        }

        return $people;
    }

    /**
     * The widget's date filter: the days of the list (the other filters as they are, the date itself not), newest first.
     *
     * @return list<array{day: string, label: string, count: int}>
     */
    public static function days(array $filters, bool $admin): array
    {
        global $wpdb;

        unset($filters['from'], $filters['to']);
        [$where, $args] = self::where($filters, $admin);
        $sql = 'SELECT time FROM ' . self::table() . ' WHERE ' . $where . ' ORDER BY time DESC LIMIT 5000';
        $days = [];

        foreach ($wpdb->get_col($args ? (string) $wpdb->prepare($sql, ...$args) : $sql) ?: [] as $time) {
            $day = wp_date('Y-m-d', (int) $time);
            $days[$day] ??= ['day' => $day, 'label' => \Core\Support\Dates::dayLabel((int) $time), 'count' => 0];
            $days[$day]['count']++;
        }

        return array_values($days);
    }

    /**
     * The widget's „Oznaczenia ▾”: how many of each mark on the list (the other filters as they are, the mark itself not).
     *
     * @return array<string, int> mark → count, plus any and none
     */
    public static function marks(array $filters, bool $admin): array
    {
        global $wpdb;

        unset($filters['mark']);
        [$where, $args] = self::where($filters, $admin);
        $sql = 'SELECT mark, COUNT(*) AS n FROM ' . self::table() . ' WHERE ' . $where . ' GROUP BY mark';
        $counts = array_fill_keys(self::MARKS, 0) + ['any' => 0, 'none' => 0];

        foreach ($wpdb->get_results($args ? (string) $wpdb->prepare($sql, ...$args) : $sql) ?: [] as $row) {
            $mark = (string) $row->mark;

            if ($mark === '') {
                $counts['none'] += (int) $row->n;
            } elseif (isset($counts[$mark])) {
                $counts[$mark] += (int) $row->n;
                $counts['any'] += (int) $row->n;
            }
        }

        return $counts;
    }

    /** an event marked (or its mark taken off: '') – who and when kept with it; the row as it is now, null when none */
    public static function setMark(int $id, string $mark): ?object
    {
        global $wpdb;

        if ($mark !== '' && !in_array($mark, self::MARKS, true)) {
            return null;
        }

        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table() . ' WHERE id = %d', $id));

        if (!$row) {
            return null;
        }

        $data = json_decode((string) $row->data, true) ?: [];

        if ($mark === '') {
            unset($data['marked']);
        } else {
            $data['marked'] = ['by' => wp_get_current_user()->user_login, 'at' => time()];
        }

        $wpdb->update(self::table(), ['mark' => $mark, 'data' => $data ? (string) wp_json_encode($data, JSON_UNESCAPED_UNICODE) : null], ['id' => $id]);
        update_option(self::MARKED_OPTION, (int) get_option(self::MARKED_OPTION, 0) + 1, false);

        return $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table() . ' WHERE id = %d', $id));
    }

    /** @return iterable<object> every row the filters let through, newest first – the CSV, in batches */
    public static function each(array $filters, bool $admin): iterable
    {
        global $wpdb;

        [$where, $args] = self::where($filters, $admin);

        for ($offset = 0; ; $offset += 500) {
            $batch = $wpdb->get_results((string) $wpdb->prepare('SELECT * FROM ' . self::table() . ' WHERE ' . $where . ' ORDER BY time DESC, id DESC LIMIT %d OFFSET %d', ...[...$args, 500, $offset])) ?: [];

            yield from $batch;

            if (count($batch) < 500) {
                return;
            }
        }
    }

    /**
     * The header's numbers: today and the last 7 days (today one of them) – events, people, warnings and errors.
     *
     * @return array{today: array{events: int, people: int, warnings: int}, week: array{events: int, people: int, warnings: int}}
     */
    public static function stats(bool $admin): array
    {
        global $wpdb;

        $today = (new \DateTimeImmutable('today', wp_timezone()))->getTimestamp();
        $types = $admin ? '' : " AND type IN ('" . implode("','", self::PUBLIC_TYPES) . "')";
        $stats = [];

        foreach (['today' => $today, 'week' => $today - 6 * DAY_IN_SECONDS] as $key => $since) {
            $row = $wpdb->get_row($wpdb->prepare('SELECT COUNT(*) AS events, COUNT(DISTINCT NULLIF(user_id, 0)) AS people, SUM(level <> %s) AS warnings FROM ' . self::table() . ' WHERE time >= %d' . $types, 'info', $since));
            $stats[$key] = ['events' => (int) ($row->events ?? 0), 'people' => (int) ($row->people ?? 0), 'warnings' => (int) ($row->warnings ?? 0)];
        }

        return $stats;
    }

    /** @return list<string> the accounts with events, the latest first – the filter's list */
    public static function logins(): array
    {
        global $wpdb;

        return array_map('strval', $wpdb->get_col('SELECT login FROM ' . self::table() . " WHERE login <> '' GROUP BY login ORDER BY MAX(time) DESC LIMIT 200") ?: []);
    }

    /** the newest event's id – where the list's „new ones” start */
    public static function lastId(): int
    {
        global $wpdb;

        return (int) $wpdb->get_var('SELECT MAX(id) FROM ' . self::table());
    }

    /**
     * A row as the list's script draws it. An administrator gets the address, the browser and the details too.
     *
     * @return array<string, mixed>
     */
    /** post types no longer registered (the old Todo / Projects) – what they were, for the rows about them */
    private const GONE_TYPES = ['mk_project' => 'projekt', 'todo_task' => 'zadanie'];

    /**
     * What it is always goes into the sentence – „Zaktualizowano stronę {object}”, „Usunięto na stałe formularz {object}”,
     * „Zaktualizowano wtyczkę wymuszoną {object}”, „Zaktualizowano motyw {object}” – and leaves the note (kept there as
     * „strona · szkic”, „wtyczka wymuszona”, so the old rows read the same way).
     *
     * @return array{0: string, 1: string} the sentence (with {object}) and the note
     */
    public static function wording(object $row, ?array $data = null): array
    {
        $data ??= json_decode((string) $row->data, true) ?: [];
        $message = (string) $row->message;
        $note = (string) ($data['note'] ?? '');

        if (!in_array($row->type, ['content', 'plugins'], true) || !str_ends_with($message, '{object}')) {
            return [$message, $note];
        }

        $parts = $note !== '' ? explode(' · ', $note) : [];
        $kind = (string) array_shift($parts);

        if ($row->type === 'plugins') {
            // WordPress is WordPress; „Włączono wtyczkę {object}” says it already
            if (!in_array($kind, ['wtyczka', 'wtyczka wymuszona', 'motyw'], true) || preg_match('/(wtyczkę|motyw) \{object\}$/u', $message)) {
                return [$message, $kind === 'WordPress' ? implode(' · ', $parts) : $note];
            }

            // „Cofnięto wersję …” – the genitive
            if (str_starts_with($message, 'Cofnięto wersję ')) {
                $whose = ['wtyczka' => 'wtyczki', 'wtyczka wymuszona' => 'wtyczki wymuszonej', 'motyw' => 'motywu'][$kind];

                return [substr($message, 0, -strlen('{object}')) . $whose . ' {object}', implode(' · ', $parts)];
            }
        } elseif ($kind === '') {
            // no note (some brought from Simple History): the post, if it's still there, or its type kept with the row
            $post = (int) $row->object_id ? get_post((int) $row->object_id) : null;
            $type = $post ? $post->post_type : (string) ($data['post_type'] ?? '');
            $object = $type !== '' ? get_post_type_object($type) : null;

            $kind = $object && $object->show_ui
                ? mb_strtolower((string) $object->labels->singular_name)
                : (self::GONE_TYPES[$type] ?? __('wpis', 'core'));
        }

        // Contact Form 7's „formularz kontaktowy” (the older rows, the import) – its name says the rest
        if ($kind === 'formularz kontaktowy') {
            $kind = 'formularz';
        }

        // the accusative: the first word in -a takes -ę, the words after it in -a take -ą (strona główna → stronę główną,
        // wtyczka wymuszona → wtyczkę wymuszoną); the rest as they are
        $words = explode(' ', $kind);
        $noun = false;

        foreach ($words as $i => $word) {
            if (mb_substr($word, -1) === 'a') {
                $words[$i] = mb_substr($word, 0, -1) . ($noun ? 'ą' : 'ę');
                $noun = true;
            }
        }

        return [substr($message, 0, -strlen('{object}')) . implode(' ', $words) . ' {object}', implode(' · ', $parts)];
    }

    public static function present(object $row, bool $admin): array
    {
        static $roles = null;
        $roles ??= wp_roles()->get_names();

        $time = (int) $row->time;
        $data = json_decode((string) $row->data, true) ?: [];
        $user = (int) $row->user_id ? get_userdata((int) $row->user_id) : false;
        $login = (string) $row->login;
        $zone = wp_timezone();
        $day = wp_date('Y-m-d', $time);
        $today = wp_date('Y-m-d');
        $yesterday = (new \DateTimeImmutable('yesterday', $zone))->format('Y-m-d');
        $label = $day === $today ? __('Dziś', 'core') : ($day === $yesterday ? __('Wczoraj', 'core') : wp_date('l', $time));
        $ago = time() - $time < 60 ? __('przed chwilą', 'core') : sprintf(__('%s temu', 'core'), human_time_diff($time));
        [$sentence, $note] = self::wording($row, $data);
        $message = str_replace(
            ['{object}', '{count}'],
            ['<b>' . esc_html((string) $row->object) . '</b>', esc_html(number_format_i18n((int) $row->count))],
            esc_html($sentence)
        );

        $item = [
            'id' => (int) $row->id,
            'type' => (string) $row->type,
            'action' => (string) $row->action,
            'level' => (string) $row->level,
            'source' => (string) $row->source,
            'message' => $message,
            'login' => $login,
            'me' => $user && $user->ID === get_current_user_id(),
            'avatar' => $user ? (string) get_avatar_url($user->ID, ['size' => 64, 'default' => '404']) : '',
            'initials' => self::initials($user ? $user->display_name : $login),
            'hue' => $login !== '' ? (int) (crc32($login) % 6) : -1,
            'role' => $row->role !== '' ? translate_user_role($roles[$row->role] ?? $row->role) : '',
            'note' => $note,
            'count' => (int) $row->count,
            'time' => $time,
            'date' => wp_date('d.m.Y, H:i', $time),
            'ago' => $ago,
            'day' => $day,
            'dayLabel' => mb_strtoupper(\Core\Support\Dates::dayLabel($time)),
            'link' => self::link($row),
            'diff' => array_values(array_filter((array) ($data['diff'] ?? []), 'is_array')),
            // the mark – everybody who sees the event sees it; who set it and when in its tooltip
            'mark' => in_array((string) ($row->mark ?? ''), self::MARKS, true) ? (string) $row->mark : '',
            'markedBy' => !empty($row->mark) && !empty($data['marked']['by'])
                ? (string) $data['marked']['by'] . ', ' . wp_date('d.m.Y, H:i', (int) ($data['marked']['at'] ?? 0))
                : '',
        ];

        if ($admin) {
            $item['ip'] = (string) $row->ip;
            $item['client'] = self::client((string) ($data['ua'] ?? ''));
            $item['details'] = array_values(array_filter((array) ($data['details'] ?? []), 'is_array'));

            if (!empty($data['tried']) && count((array) $data['tried']) > 1) {
                $item['details'][] = [__('Loginy', 'core'), implode(', ', (array) $data['tried'])];
            }
        }

        return $item;
    }

    /** where the object is edited – while it is there and you may */
    private static function link(object $row): string
    {
        $id = (int) $row->object_id;

        if (!$id) {
            return '';
        }

        if (in_array($row->type, ['content', 'media'], true) && get_post($id) && current_user_can('edit_post', $id) && get_post_status($id) !== 'trash') {
            // Contact Form 7's forms have no post screen – their own
            if (get_post_type($id) === 'wpcf7_contact_form') {
                return admin_url('admin.php?page=wpcf7&post=' . $id . '&action=edit');
            }

            return (string) get_edit_post_link($id, 'raw');
        }

        if ($row->type === 'users' && get_userdata($id) && current_user_can('edit_user', $id)) {
            return (string) get_edit_user_link($id);
        }

        return '';
    }

    /** Polish: 1 zdarzenie, 2–4 zdarzenia, 5+ zdarzeń (12–14 too) – $forms: [one, few, many] */
    public static function plural(int $count, array $forms): string
    {
        $tens = $count % 100;
        $ones = $count % 10;

        return match (true) {
            $count === 1 => $forms[0],
            $ones >= 2 && $ones <= 4 && ($tens < 12 || $tens > 14) => $forms[1],
            default => $forms[2],
        };
    }

    /** „JK” – the first letters of two words */
    private static function initials(string $name): string
    {
        $words = array_values(array_filter(preg_split('/[\s._\-@]+/u', trim($name)) ?: []));

        if (!$words) {
            return '?';
        }

        return mb_strtoupper(mb_substr($words[0], 0, 1) . (isset($words[1]) ? mb_substr($words[1], 0, 1) : mb_substr($words[0], 1, 1)));
    }

    /** „Windows · Chrome” from the browser's own words (Support\UserAgent) – not recognised: its beginning */
    public static function client(string $agent): string
    {
        return $agent === '' ? '' : (\Core\Support\UserAgent::label($agent) ?: mb_substr($agent, 0, 40));
    }
}
