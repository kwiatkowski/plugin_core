<?php

namespace Core\Modules\Dashboard;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * „Maile” on „Pulpit”: every mail WordPress sends (wp_mail – the forms', the password resets', the plugins'), as it
 * goes – sent (wp_mail_succeeded) or not (wp_mail_failed, with the error): when, to whom, the subject, a form's name
 * when Contact Form 7 sent it. Kept for 30 days.
 */
final class MailLog
{
    private const VERSION = 1;

    private const VERSION_OPTION = 'core_mails_db';

    public const KEEP_DAYS = 30;

    public const PER_PAGE = 10;

    /** the kinds on the list, in the chips' order */
    public const KINDS = ['all', 'sent', 'failed'];

    public static function table(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'core_mails';
    }

    public static function boot(): void
    {
        add_action('wp_mail_succeeded', [self::class, 'sent']);
        add_action('wp_mail_failed', [self::class, 'failed']);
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
  time int(10) unsigned NOT NULL DEFAULT 0,
  ok tinyint(1) unsigned NOT NULL DEFAULT 0,
  recipient varchar(255) NOT NULL DEFAULT '',
  subject varchar(255) NOT NULL DEFAULT '',
  source varchar(100) NOT NULL DEFAULT '',
  error varchar(255) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  KEY time (time)
) " . $wpdb->get_charset_collate() . ';');

        update_option(self::VERSION_OPTION, self::VERSION, true);
    }

    // ---- collecting

    /** @param mixed $mail wp_mail's data: to, subject, message, headers, attachments */
    public static function sent($mail): void
    {
        self::write(true, is_array($mail) ? $mail : [], '');
    }

    /** @param mixed $error \WP_Error – its data: wp_mail's data */
    public static function failed($error): void
    {
        if (!$error instanceof \WP_Error) {
            return;
        }

        $data = $error->get_error_data();

        self::write(false, is_array($data) ? $data : [], (string) $error->get_error_message());
    }

    /** @param array<string, mixed> $mail */
    private static function write(bool $ok, array $mail, string $error): void
    {
        try {
            global $wpdb;

            self::install();

            $to = $mail['to'] ?? [];
            $to = is_array($to) ? $to : explode(',', (string) $to);
            $to = array_values(array_filter(array_map(static fn ($address): string => trim((string) $address), $to)));
            $now = time();

            $wpdb->insert(self::table(), [
                'time' => $now,
                'ok' => $ok ? 1 : 0,
                'recipient' => mb_substr(implode(', ', $to), 0, 255),
                'subject' => mb_substr(wp_strip_all_tags((string) ($mail['subject'] ?? '')), 0, 255),
                'source' => mb_substr(self::source(), 0, 100),
                'error' => mb_substr(trim(wp_strip_all_tags($error)), 0, 255),
            ]);

            // now and then: the old ones out
            if (mt_rand(1, 50) === 1) {
                $wpdb->query($wpdb->prepare('DELETE FROM ' . self::table() . ' WHERE time < %d', $now - self::KEEP_DAYS * DAY_IN_SECONDS));
            }
        } catch (\Throwable $e) {
            // a mail's log never breaks the mail
        }
    }

    /** who sends it: a Contact Form 7 form (its title), else '' */
    private static function source(): string
    {
        if (class_exists(\WPCF7_Submission::class) && ($submission = \WPCF7_Submission::get_instance()) && method_exists($submission, 'get_contact_form')) {
            $form = $submission->get_contact_form();

            if ($form && method_exists($form, 'title')) {
                return sprintf(__('formularz „%s”', 'core'), (string) $form->title());
            }
        }

        return '';
    }

    // ---- reading

    /**
     * The numbers for the header (7 days, 30 days: sent, failed), the 7 days' chart, a page of the last 30 days' mails
     * (a kind and a day chosen or all), each kind's count.
     *
     * @return array{
     *   periods: array{week: array{0: int, 1: int}, month: array{0: int, 1: int}},
     *   days: list<array{day: string, label: string, ok: int, count: int}>,
     *   items: list<array{time: int, ok: bool, recipient: string, subject: string, source: string, error: string}>,
     *   kinds: array{all: int, sent: int, failed: int}, page: int, pages: int, total: int, per: int
     * }
     */
    public static function overview(int $page = 1, string $kind = 'all', string $day = ''): array
    {
        global $wpdb;

        $now = time();
        $today = new \DateTimeImmutable('today', wp_timezone());
        $weekFrom = $today->modify('-6 days')->getTimestamp();
        $monthFrom = $today->modify('-29 days')->getTimestamp();
        $rows = [];

        if ((int) get_option(self::VERSION_OPTION) === self::VERSION) {
            $rows = $wpdb->get_results($wpdb->prepare('SELECT time, ok, recipient, subject, source, error FROM ' . self::table() . ' WHERE time >= %d ORDER BY time DESC, id DESC LIMIT 5000', $monthFrom));
        }

        $periods = ['week' => [0, 0], 'month' => [0, 0]];
        $perDay = [];
        $all = [];

        foreach ($rows as $row) {
            $time = (int) $row->time;
            $ok = (bool) $row->ok;
            $date = wp_date('Y-m-d', $time);

            $periods['month'][$ok ? 0 : 1]++;

            if ($time >= $weekFrom) {
                $periods['week'][$ok ? 0 : 1]++;
                $perDay[$date][$ok ? 0 : 1] = ($perDay[$date][$ok ? 0 : 1] ?? 0) + 1;
            }

            $all[] = ['time' => $time, 'ok' => $ok, 'recipient' => (string) $row->recipient, 'subject' => (string) $row->subject, 'source' => (string) $row->source, 'error' => (string) $row->error, 'date' => $date];
        }

        // the chart: 7 days, the oldest first
        $days = [];

        for ($i = 6; $i >= 0; $i--) {
            $time = $now - $i * DAY_IN_SECONDS;
            $key = wp_date('Y-m-d', $time);
            $days[] = ['day' => $key, 'label' => $i === 0 ? __('dziś', 'core') : wp_date('D', $time), 'ok' => (int) ($perDay[$key][0] ?? 0), 'count' => (int) ($perDay[$key][1] ?? 0)];
        }

        // the list: the day chosen first, then the kinds counted on it
        $onDay = $day !== '' ? array_values(array_filter($all, static fn (array $item): bool => $item['date'] === $day)) : $all;
        $kinds = ['all' => count($onDay), 'sent' => 0, 'failed' => 0];

        foreach ($onDay as $item) {
            $kinds[$item['ok'] ? 'sent' : 'failed']++;
        }

        $found = array_values(array_filter($onDay, static fn (array $item): bool => $kind === 'all' || ($kind === 'sent') === $item['ok']));
        $total = count($found);
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min(max(1, $page), $pages);

        return ['periods' => $periods, 'days' => $days, 'items' => array_slice($found, ($page - 1) * self::PER_PAGE, self::PER_PAGE), 'kinds' => $kinds, 'page' => $page, 'pages' => $pages, 'total' => $total, 'per' => self::PER_PAGE];
    }
}
