<?php

namespace MKCore\Modules\Slack;

use MKCore\Modules\Report\SiteReport;

if (!defined('ABSPATH')) exit;

/**
 * Sends messages to a Slack incoming webhook.
 *
 * Configuration (wp-config / Bedrock config): SLACK_HOOK (required), SLACK_CHANNEL,
 * SLACK_RECIPIENT (Slack user ID mentioned when a form fails).
 *
 * Messages are queued and sent on "shutdown" after the response has been flushed
 * to the browser, so a slow Slack does not slow down the form.
 */
final class Notifier {
    // Slack truncates a section text above 3000 characters
    private const MAX_TEXT_LENGTH = 2900;

    private static array $queue = [];

    public function __construct(
        private string $hook,
        private string $channel = '',
        private string $recipient = '',
    ) {}

    /**
     * Notifier configured from the SLACK_* constants, or null when SLACK_HOOK is not set.
     */
    public static function fromConfig(): ?self {
        $hook = SiteReport::config('SLACK_HOOK');

        if ($hook === '') return null;

        return new self($hook, SiteReport::config('SLACK_CHANNEL'), SiteReport::config('SLACK_RECIPIENT'));
    }

    /**
     * @param string $message plain text, shown as it is (escaped) – used when no $blocks are given
     * @param array $blocks ready Slack blocks (mrkdwn already escaped) in place of $message
     * @param string $fallback the line of the push notification; the message's first line when empty
     */
    public function notify(string $status, string $message, string $url = '', array $blocks = [], string $fallback = '', bool $bare = false): void {
        if (!self::$queue) {
            add_action('shutdown', [self::class, 'flush'], 20);
        }

        // built when sent – after the visitor has the response, as finding the site's icon may take a request
        self::$queue[] = [$this, [$status, $message, $url, $blocks, $fallback, $bare]];
    }

    /** Sends at once – a test from WP-CLI; true when Slack took it. */
    public function sendNow(string $status, string $message, string $url = '', array $blocks = [], string $fallback = '', bool $bare = false): bool {
        return $this->send($this->payload($status, $message, $url, $blocks, $fallback, $bare));
    }

    /**
     * Sends the queued messages. Runs on "shutdown", after WordPress has flushed its output buffers.
     */
    public static function flush(): void {
        if (!self::$queue) return;

        // Hand the response to the visitor first, then talk to Slack
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } elseif (function_exists('litespeed_finish_request')) {
            litespeed_finish_request();
        }

        foreach (self::$queue as [$notifier, $args]) {
            $notifier->send($notifier->payload(...$args));
        }

        self::$queue = [];
    }

    /**
     * Slack text of a value: its control characters escaped, cut to what a section takes.
     */
    public static function text(string $text, int $max = self::MAX_TEXT_LENGTH): string {
        $text = str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $text);

        return mb_strlen($text) > $max ? mb_substr($text, 0, $max) . '…' : $text;
    }

    /** @param bool $bare no head (the icon, the project, the page) – the message says the domain itself */
    public function payload(string $status, string $message, string $url, array $blocks = [], string $fallback = '', bool $bare = false): array {
        $site = home_url('/');

        if (!$blocks) {
            $blocks = [[
                'type' => 'section',
                'text' => ['type' => 'mrkdwn', 'text' => self::text(trim($message))],
            ]];
        }

        // a failed one calls the person in charge – above everything else
        if ($status === 'failed' && $this->recipient !== '') {
            array_unshift($blocks, [
                'type' => 'section',
                'text' => ['type' => 'mrkdwn', 'text' => "<@{$this->recipient}>"],
            ]);
        }

        // first of all: which project (its icon and name), then the page the form is on
        $where = [sprintf('*<%s|%s>*', esc_url_raw($site), self::text(self::host($site)))];

        if ($url !== '' && untrailingslashit($url) !== untrailingslashit($site)) {
            $where[] = sprintf('<%s|%s>', esc_url_raw($url), self::text(self::host($url) . (wp_parse_url($url, PHP_URL_PATH) ?: '')));
        }

        // the icon on top (a large one only fits as its own block), under it the project, then the page
        $head = [['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => implode("\n", $where)]]];
        $icon = self::icon();

        if ($icon !== '') {
            array_unshift($head, ['type' => 'image', 'image_url' => $icon, 'alt_text' => self::host($site)]);
        }

        if (!$bare) {
            array_unshift($blocks, ...$head);
        }

        if ($fallback === '') {
            $fallback = strtok(trim($message), "\n") ?: self::host($site);
        }

        // blocks of the message itself, not of an attachment: Slack folds a long attachment as a whole
        // ("Show more" under the consents); "text" is then only the push notification's line
        $payload = [
            'username' => 'WordPress Monitor',
            'text' => $fallback,
            'blocks' => $blocks,
        ];

        // Only legacy webhooks honour these; webhooks of Slack apps post to their own channel
        if ($this->channel !== '') {
            $payload['channel'] = $this->channel;
        }

        if ($icon !== '') {
            $payload['icon_url'] = $icon;
        }

        return $payload;
    }

    /**
     * The site's icon as Slack can show it (PNG/JPG/GIF by an https address): the Site Icon from the settings,
     * else the one the theme puts in the home page's <head> – looked for once a day.
     */
    public static function icon(): string {
        $icon = (string) get_site_icon_url(64);

        if ($icon !== '') return $icon;

        $cached = get_transient('mk_core_slack_icon');

        if (is_string($cached)) return $cached;

        $home = wp_remote_get(home_url('/'), ['timeout' => 3, 'redirection' => 2]);
        $html = is_wp_error($home) ? '' : (string) wp_remote_retrieve_body($home);
        $found = [];

        if (preg_match_all('/<link\b[^>]*>/i', $html, $links)) {
            foreach ($links[0] as $link) {
                if (!preg_match('/\brel=["\']([^"\']*icon[^"\']*)["\']/i', $link, $rel)) continue;
                if (!preg_match('/\bhref=["\']([^"\']+)["\']/i', $link, $href)) continue;

                $src = html_entity_decode($href[1]);

                // an .ico or .svg Slack doesn't show
                if (!preg_match('/\.(png|jpe?g|gif)(\?|$)/i', $src)) continue;

                $src = str_starts_with($src, '//') ? 'https:' . $src : $src;
                $src = str_starts_with($src, '/') ? untrailingslashit(home_url()) . $src : $src;

                if (!str_starts_with($src, 'https://')) continue;

                // the one nearest 64 px (Slack shows an image block at about its own size), rel="icon" before apple-touch-icon
                $size = preg_match('/\bsizes=["\'](\d+)x/i', $link, $sizes) ? (int) $sizes[1] : 64;
                $found[] = [abs($size - 64), stripos($rel[1], 'apple') === false ? 0 : 1, count($found), $src];
            }
        }

        sort($found);
        $icon = $found[0][3] ?? '';

        set_transient('mk_core_slack_icon', $icon, DAY_IN_SECONDS);

        return $icon;
    }

    private static function host(string $url): string {
        return preg_replace('/^www\./', '', (string) (wp_parse_url($url, PHP_URL_HOST) ?: $url));
    }

    private function send(array $payload, bool $retry = true): bool {
        $response = wp_remote_post($this->hook, [
            'timeout' => 5,
            'headers' => ['Content-Type' => 'application/json; charset=utf-8'],
            'body' => wp_json_encode($payload),
        ]);

        if (is_wp_error($response)) {
            error_log('[mk-core] Slack: ' . $response->get_error_message());
            return false;
        }

        $code = wp_remote_retrieve_response_code($response);

        if ($code === 200) return true;

        // Slack refuses the whole message when it can't fetch an image (a site behind a password, an icon gone) –
        // once more without the images, the ticks as emoji
        if ($retry && $code === 400 && isset($payload['blocks'])) {
            $payload['blocks'] = self::withoutImages($payload['blocks']);
            unset($payload['icon_url']);
            return $this->send($payload, false);
        }

        error_log('[mk-core] Slack HTTP ' . $code . ': ' . wp_remote_retrieve_body($response));

        return false;
    }

    private static function withoutImages(array $blocks): array {
        $blocks = array_values(array_filter($blocks, fn($block) => ($block['type'] ?? '') !== 'image'));

        foreach ($blocks as &$block) {
            unset($block['accessory']);

            if (($block['type'] ?? '') !== 'context') continue;

            $block['elements'] = array_map(
                fn($element) => ($element['type'] ?? '') === 'image'
                    ? ['type' => 'mrkdwn', 'text' => ($element['alt_text'] ?? '') === 'tak' ? ':white_check_mark:' : ':x:']
                    : $element,
                $block['elements'] ?? [],
            );
        }

        return $blocks;
    }
}
