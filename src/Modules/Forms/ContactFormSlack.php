<?php

namespace MKCore\Modules\Forms;

use MKCore\Contracts\Module;
use MKCore\Modules\Slack\Notifier;

if (!defined('ABSPATH')) exit;

/**
 * Contact Form 7 submissions → action `mk_core/form_submitted` → Slack (the site's channel, SLACK_HOOK).
 *
 * Other code can listen to `mk_core/form_submitted` too, or unhook the Slack message:
 *   remove_action('mk_core/form_submitted', [\MKCore\Modules\Forms\ContactFormSlack::class, 'notifySlack']);
 *
 * Spam is not sent to Slack (the action still fires for it). To get it:
 *   add_filter('mk_core/slack/notify_spam', '__return_true');
 *
 * WP-CLI: `wp slack-test` – a sample form message to the channel.
 */
final class ContactFormSlack implements Module {
    // CF7 submission statuses we report => status in the notification
    private const STATUSES = [
        'mail_sent' => 'sent',
        'mail_failed' => 'failed',
        'spam' => 'spam',
    ];

    // the status as the notification says it: its icon (the mails' green tick / red cross) and words
    private const STATUS_TEXT = [
        'sent' => ['yes', 'wysłany'],
        'failed' => ['no', 'mail nie wyszedł'],
        'spam' => ['no', 'spam'],
    ];

    // the usual field names => what the notification calls them; the others are named after the field
    private const LABELS = [
        '/^(your-?)?(full-?)?name$|^imie(-?nazwisko)?$|^name-?surname$/i' => 'Imię i nazwisko',
        '/^(your-?)?e-?mail$/i' => 'E-mail',
        '/^(your-?)?(phone|tel|telefon)$/i' => 'Telefon',
        '/^(your-?)?(subject|temat)$/i' => 'Temat',
        '/^(your-?)?(message|wiadomosc|tresc)$/i' => 'Wiadomość',
        '/^(your-?)?(company|firma)$/i' => 'Firma',
        '/^(your-?)?(city|miasto)$/i' => 'Miasto',
        '/comments?$|uwagi$/i' => 'Uwagi',
    ];

    // a consent's channel – from the field's name, then from its text
    private const CONSENTS = [
        'e-mail' => '/e-?mail|elektroniczn/i',
        'SMS' => '/sms/i',
        'telefon' => '/phone|tel/i',
        'regulamin' => '/regulamin|terms/i',
        'dane osobowe' => '/rodo|gdpr|przetwarza|privacy|prywatno/i',
    ];

    // a value longer than this (or with lines) gets its own block instead of a column
    private const SHORT = 80;

    public function id(): string {
        return 'forms-slack';
    }

    public function boot(): void {
        // wpcf7_submit runs for every outcome, also spam (when no mail is sent at all)
        add_action('wpcf7_submit', [self::class, 'onSubmit'], 10, 2);
        add_action('mk_core/form_submitted', [self::class, 'notifySlack'], 10, 2);

        if (defined('WP_CLI') && WP_CLI) {
            \WP_CLI::add_command('slack-test', [self::class, 'cliTest']);
        }
    }

    /**
     * @param \WPCF7_ContactForm $contact_form
     * @param array $result Submission result, "status" is e.g. mail_sent, mail_failed, spam, validation_failed
     */
    public static function onSubmit($contact_form, $result): void {
        $status = self::STATUSES[$result['status'] ?? ''] ?? null;

        if (!$status || !class_exists('WPCF7_Submission')) return;

        $submission = \WPCF7_Submission::get_instance();

        if (!$submission) return;

        $url = $submission->get_meta('url') ?: home_url('/');
        $title = is_object($contact_form) && method_exists($contact_form, 'title')
            ? $contact_form->title()
            : 'Nieznany formularz';
        $fields = self::fields($contact_form, $submission);

        do_action('mk_core/form_submitted', $status, [
            'url' => $url,
            'title' => $title,
            'fields' => $fields,
            'message' => self::message($status, $title, $url, $fields),
        ]);
    }

    public static function notifySlack(string $status, array $payload): void {
        if ($status === 'spam' && !apply_filters('mk_core/slack/notify_spam', false, $payload)) return;

        $notifier = Notifier::fromConfig();

        if (!$notifier) return;

        $title = (string) ($payload['title'] ?? 'Formularz');
        $fields = $payload['fields'] ?? null;

        // a listener that changed the payload without the fields – its message as it is
        if (!is_array($fields)) {
            $notifier->notify($status, (string) ($payload['message'] ?? ''), (string) ($payload['url'] ?? ''));
            return;
        }

        $notifier->notify(
            $status,
            (string) ($payload['message'] ?? ''),
            (string) ($payload['url'] ?? ''),
            self::blocks($status, $title, $fields),
            self::fallback($title, $fields),
        );
    }

    /**
     * The submitted fields in the form's order: ['name', 'label', 'value', 'kind' => short|long|consent, 'agreed'].
     */
    public static function fields($contact_form, \WPCF7_Submission $submission): array {
        $tags = [];

        if (is_object($contact_form) && method_exists($contact_form, 'scan_form_tags')) {
            foreach ($contact_form->scan_form_tags() as $tag) {
                if ($tag->name !== '') $tags[$tag->name] = $tag;
            }
        }

        // CF7 >= 5.4 returns a list of paths per field, older versions a single path
        $uploaded = array_map(
            fn($paths) => implode(', ', array_map('basename', (array) $paths)),
            (array) $submission->uploaded_files()
        );

        $posted = $submission->get_posted_data() + array_fill_keys(array_keys($uploaded), '');
        $fields = [];

        foreach ($posted as $key => $value) {
            $key = (string) $key;

            if (self::isInternalField($key)) continue;

            $tag = $tags[$key] ?? null;

            if (isset($uploaded[$key])) {
                $value = $uploaded[$key];
            } elseif (is_array($value)) {
                $value = implode(', ', array_filter(array_map('strval', $value), 'strlen'));
            }

            $value = trim((string) $value);

            if ($tag && $tag->basetype === 'acceptance') {
                $fields[] = [
                    'name' => $key,
                    'label' => self::consentLabel($key, (string) $tag->content),
                    'value' => $value,
                    'kind' => 'consent',
                    'agreed' => $value !== '' && $value !== '0',
                ];
                continue;
            }

            $long = ($tag && $tag->basetype === 'textarea') || str_contains($value, "\n") || mb_strlen($value) > self::SHORT;

            $fields[] = [
                'name' => $key,
                'label' => isset($uploaded[$key]) ? 'Załączniki' : self::label($key),
                'value' => $value,
                'kind' => $long ? 'long' : 'short',
            ];
        }

        return $fields;
    }

    /**
     * The Slack blocks: the form (its title in Contact Form 7) and its status, the short fields one under another,
     * the long ones quoted, the consents on one line.
     */
    public static function blocks(string $status, string $title, array $fields): array {
        [$icon, $said] = self::STATUS_TEXT[$status] ?? ['no', $status];
        // the form, its status's tick and the status on one line – an image fits only in a context line
        $blocks = [[
            'type' => 'context',
            'elements' => [
                ['type' => 'mrkdwn', 'text' => sprintf('Formularz: *%s*', Notifier::text($title, 200))],
                self::mark($icon),
                ['type' => 'mrkdwn', 'text' => $said],
            ],
        ]];

        $short = array_values(array_filter($fields, fn($field) => $field['kind'] === 'short' && $field['value'] !== ''));

        // "Label: value" a line each; 4 lines a section – Slack folds a longer one ("Show more")
        foreach (array_chunk($short, 4) as $chunk) {
            $blocks[] = [
                'type' => 'section',
                'text' => ['type' => 'mrkdwn', 'text' => implode("\n", array_map(
                    fn($field) => sprintf('*%s:* %s', Notifier::text($field['label'], 60), Notifier::text($field['value'], 100)),
                    $chunk,
                ))],
            ];
        }

        foreach ($fields as $field) {
            if ($field['kind'] !== 'long' || $field['value'] === '') continue;

            // the label apart, so the text's own first lines are what shows before Slack's "Show more"
            $text = preg_replace(["/\R/u", "/\n{3,}/"], ["\n", "\n\n"], $field['value']);
            $blocks[] = [
                'type' => 'section',
                'text' => ['type' => 'mrkdwn', 'text' => sprintf('*%s*', Notifier::text($field['label'], 100))],
            ];
            $blocks[] = [
                'type' => 'section',
                'text' => ['type' => 'mrkdwn', 'text' => '>' . str_replace("\n", "\n>", Notifier::text($text, 2700))],
            ];
        }

        $consents = array_filter($fields, fn($field) => $field['kind'] === 'consent');

        // a context line takes 10 elements: "Zgody:" and 4 consents (a tick or cross and the name), the rest below
        foreach (array_chunk($consents, 4) as $i => $chunk) {
            $elements = $i === 0 ? [['type' => 'mrkdwn', 'text' => 'Zgody:']] : [];

            foreach ($chunk as $field) {
                $elements[] = self::mark($field['agreed'] ? 'yes' : 'no');
                $elements[] = ['type' => 'mrkdwn', 'text' => Notifier::text($field['label'], 60)];
            }

            $blocks[] = ['type' => 'context', 'elements' => $elements];
        }

        return $blocks;
    }

    /**
     * The green tick / red cross of the consent mails, as a small Slack image (the site's own copy of the plugin's icon).
     */
    private static function mark(string $name): array {
        $url = set_url_scheme(CORE_URL . '/assets/img/mail/' . $name . '.png', wp_parse_url(home_url(), PHP_URL_SCHEME) ?: null);

        return ['type' => 'image', 'image_url' => $url, 'alt_text' => $name === 'yes' ? 'tak' : 'nie'];
    }

    /**
     * The push notification's line: the form and who wrote.
     */
    private static function fallback(string $title, array $fields): string {
        $who = '';

        foreach ($fields as $field) {
            if ($field['kind'] === 'short' && $field['value'] !== '' && in_array($field['label'], ['Imię i nazwisko', 'E-mail'], true)) {
                $who = $field['value'];
                break;
            }
        }

        return $who !== '' ? "{$title}: {$who}" : $title;
    }

    /**
     * Plain text of the submission – for the other listeners of `mk_core/form_submitted`.
     */
    private static function message(string $status, string $title, string $url, array $fields): string {
        $message = [
            "Status: {$status}",
            "Formularz: {$title}",
            "URL: {$url}",
            '',
        ];

        foreach ($fields as $field) {
            $value = $field['kind'] === 'consent' ? ($field['agreed'] ? 'tak' : 'nie') : $field['value'];
            $message[] = "{$field['name']}: {$value}";
        }

        return implode("\n", $message);
    }

    private static function label(string $name): string {
        foreach (self::LABELS as $pattern => $label) {
            if (preg_match($pattern, $name)) return $label;
        }

        // e.g. "your-message-comments" → "Message comments"
        $name = trim(str_replace(['-', '_'], ' ', preg_replace('/^your[-_]/i', '', $name)));

        return $name === '' ? '?' : mb_strtoupper(mb_substr($name, 0, 1)) . mb_substr($name, 1);
    }

    private static function consentLabel(string $name, string $content): string {
        foreach ([$name, wp_strip_all_tags($content)] as $source) {
            foreach (self::CONSENTS as $label => $pattern) {
                if (preg_match($pattern, $source)) return $label;
            }
        }

        return 'zgoda';
    }

    /** `wp slack-test` – a sample message, as a sent form would make it */
    public static function cliTest(): void {
        $sent = self::test();
        $sent === true ? \WP_CLI::success('Wysłane na Slack.') : \WP_CLI::error($sent);
    }

    /** a sample form message to the channel – true, or why not (wp slack-test, the panel's ▶) */
    public static function test(): bool|string {
        $notifier = Notifier::fromConfig();

        if (!$notifier) {
            return 'SLACK_HOOK nie jest ustawiony.';
        }

        $fields = [
            ['name' => 'your-name', 'label' => 'Imię i nazwisko', 'value' => 'Test Claude', 'kind' => 'short'],
            ['name' => 'your-email', 'label' => 'E-mail', 'value' => 'test@example.com', 'kind' => 'short'],
            ['name' => 'your-message', 'label' => 'Wiadomość', 'value' => "To jest wiadomość testowa.\nTak będą wyglądać zgłoszenia z formularza.", 'kind' => 'long'],
            ['name' => 'acceptance', 'label' => 'dane osobowe', 'value' => '1', 'kind' => 'consent', 'agreed' => true],
        ];
        $title = 'Formularz kontaktowy (test)';
        $url = home_url('/kontakt/');

        $sent = $notifier->sendNow('sent', self::message('sent', $title, $url, $fields), $url, self::blocks('sent', $title, $fields), self::fallback($title, $fields));

        return $sent ? true : 'Slack nie przyjął wiadomości (szczegóły w logu PHP).';
    }

    /**
     * Technical CF7 fields that mean nothing in a notification.
     */
    private static function isInternalField(string $key): bool {
        return str_starts_with($key, '_') || $key === 'g-recaptcha-response';
    }
}
