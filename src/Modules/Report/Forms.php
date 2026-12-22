<?php

namespace Core\Modules\Report;

if (!defined('ABSPATH')) exit;

/**
 * The site's forms for the list of projects (SiteReport's `forms` – as plugin_meden's Meden\Forms). Contact Form 7: each form – its fields and recipient,
 * where it is used (the pages and posts – also ACF fields – with its shortcode or block, and the addresses it was
 * really shown on or sent from: a form put in the theme's template or a widget too), the mistakes CF7 itself finds
 * in its setup, and the last 30 days: sent, failed (with the last error), spam – counted here from this version on;
 * `total` – the same three since counting began (the 30 days only a window; started from what they held then); no
 * test message is ever sent. Besides: reCAPTCHA, Flamingo, how mail goes out (WP Mail SMTP); other form plugins only
 * named. On a multisite every site's forms, each with its site.
 *
 * Failures can be marked as fixed: they move from `failed` / `lastError` to `resolved` (still shown, no longer an
 * error) and leave the report with the 30 days. A form marks itself fixed when it sends after a failure; by hand:
 *   wp projects-report --resolve-forms[=<id>,<id>]
 *   POST /wp-json/projects-report/v1/forms/resolve  { form?: id | [ids], site?: home URL on a multisite }
 *     – the same token as the report; answers { resolved: [{ id, site }], forms: <the forms' report> }
 */
final class Forms {
    private const OPTION = 'core_forms_stats';
    private const DAYS = 30;
    /** the addresses each form was shown on or sent from: form id => [url => last seen, unix time] */
    private const SEEN = 'core_forms_seen';
    /** an address not seen for this many days drops out */
    private const SEEN_DAYS = 90;
    /** at most this many addresses a form */
    private const SEEN_MAX = 20;
    /** the places found with the forms, kept for half an hour */
    private const PLACES = 'core_forms_places';
    /** other form plugins – named only, when active */
    private const OTHERS = [
        'wpforms-lite/wpforms.php' => 'WPForms',
        'wpforms/wpforms.php' => 'WPForms',
        'gravityforms/gravityforms.php' => 'Gravity Forms',
        'ninja-forms/ninja-forms.php' => 'Ninja Forms',
        'formidable/formidable.php' => 'Formidable Forms',
        'fluentform/fluentform.php' => 'Fluent Forms',
        'forminator/forminator.php' => 'Forminator',
    ];

    /** wp_mail's error while a form is being sent – kept for the failure's count */
    private static ?string $mailError = null;

    public static function register(): void {
        add_action('wp_mail_failed', [self::class, 'onMailFailed']);
        // after ContactForm's own handler (Slack) – the outcome is the same
        add_action('wpcf7_submit', [self::class, 'count'], 20, 2);
        // CF7 builds the form's HTML – wherever it comes from (content, the theme's template, a widget)
        add_filter('wpcf7_form_elements', [self::class, 'shown']);
    }

    /** The form being shown – its page's address noted (the filter changes nothing). */
    public static function shown($html) {
        if (!is_admin() && !wp_doing_ajax() && !(defined('REST_REQUEST') && REST_REQUEST) && !is_feed() && !is_preview()
            && class_exists(\WPCF7_ContactForm::class) && ($form = \WPCF7_ContactForm::get_current())) {
            $url = is_singular() ? (string) get_permalink((int) get_queried_object_id()) : home_url((string) wp_parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH));
            self::see((int) $form->id(), $url);
        }

        return $html;
    }

    /** A form's address noted – written at most once in six hours for the same one. */
    private static function see(int $id, string $url): void {
        $url = (string) strtok($url, '?#');

        if ($id <= 0 || $url === '' || !str_starts_with($url, 'http')) {
            return;
        }

        $seen = get_option(self::SEEN, []);
        $seen = is_array($seen) ? $seen : [];
        $last = (int) ($seen[$id][$url] ?? 0);

        if ($last > time() - 6 * HOUR_IN_SECONDS) {
            return;
        }

        $seen[$id][$url] = time();
        arsort($seen[$id]);
        $seen[$id] = array_slice($seen[$id], 0, self::SEEN_MAX, true);
        update_option(self::SEEN, $seen, false);
    }

    /**
     * The addresses a form was shown on or sent from lately, as the pages found in the content: title and address.
     *
     * @return array<int, array{title: string, url: string}>
     */
    private static function seenPages(int $id): array {
        $seen = get_option(self::SEEN, []);
        $cut = time() - self::SEEN_DAYS * DAY_IN_SECONDS;
        $pages = [];
        $hosts = self::siteHosts();

        foreach ((array) ($seen[$id] ?? []) as $url => $time) {
            // another host – noted on the local or stage copy and brought here with its database
            if ((int) $time < $cut || !in_array(self::host((string) $url), $hosts, true)) {
                continue;
            }

            $post = url_to_postid((string) $url);
            $title = $post ? html_entity_decode(get_the_title($post), ENT_QUOTES, 'UTF-8') : '';
            $pages[] = ['title' => $title !== '' ? $title : (string) wp_parse_url((string) $url, PHP_URL_PATH), 'url' => (string) $url];
        }

        return $pages;
    }

    /**
     * Marks the forms' failures so far as fixed – all forms, or the given ids; on a multisite every site's, or the one
     * at $site (its home URL).
     *
     * @param int[]|null $ids
     * @return array<int, array{id: int, site: string|null}>|\WP_Error the forms that had failures to mark
     */
    public static function resolve(?array $ids = null, string $by = 'manual', ?string $site = null): array|\WP_Error {
        $sites = [0];

        if (is_multisite()) {
            $sites = get_sites(['number' => 50, 'fields' => 'ids', 'deleted' => 0, 'archived' => 0]);

            if ($site !== null) {
                $sites = array_values(array_filter($sites, static fn ($blog): bool => untrailingslashit(get_home_url((int) $blog)) === untrailingslashit($site)));

                if (!$sites) {
                    return new \WP_Error('core_forms_site', 'Nie ma takiej strony w sieci.', ['status' => 404]);
                }
            }
        }

        $done = [];

        foreach ($sites as $blog) {
            if ($blog) {
                switch_to_blog((int) $blog);
            }

            try {
                $stats = self::stats();
                $changed = false;

                foreach (array_keys($stats) as $id) {
                    if ($ids !== null && !in_array((int) $id, $ids, true)) {
                        continue;
                    }

                    if (self::resolveEntry($stats[$id], $by)) {
                        $changed = true;
                        $done[] = ['id' => (int) $id, 'site' => is_multisite() ? untrailingslashit(home_url()) : null];
                    }
                }

                if ($changed) {
                    update_option(self::OPTION, $stats, false);
                }
            } finally {
                if ($blog) {
                    restore_current_blog();
                }
            }
        }

        return $done;
    }

    /**
     * One form's failures so far → fixed: each day's `failed` moves to `failedResolved` (so they still expire with
     * their day), the last error goes under `resolved`. False when there was nothing to mark.
     */
    private static function resolveEntry(array &$entry, string $by): bool {
        $moved = 0;

        foreach ((array) ($entry['days'] ?? []) as $day => $counts) {
            $failed = (int) ($counts['failed'] ?? 0);

            if ($failed) {
                $entry['days'][$day]['failedResolved'] = (int) ($counts['failedResolved'] ?? 0) + $failed;
                unset($entry['days'][$day]['failed']);
                $moved += $failed;
            }
        }

        if (!$moved && empty($entry['lastError'])) {
            return false;
        }

        $entry['resolved'] = [
            'at' => gmdate(DATE_ATOM),
            'by' => $by,
            'lastError' => $entry['lastError'] ?? ($entry['resolved']['lastError'] ?? null),
        ];
        unset($entry['lastError']);

        return true;
    }

    /** @return array<string, array<string, mixed>> */
    private static function stats(): array {
        $stats = get_option(self::OPTION, []);

        return is_array($stats) ? $stats : [];
    }

    /**
     * The submissions of all forms lately – sent in 24 hours and in 7 days, spam and failed in 7 days.
     *
     * @return array{day: int, week: int, spam: int, failed: int}
     */
    public static function recent(): array {
        $now = time();
        $out = ['day' => 0, 'week' => 0, 'spam' => 0, 'failed' => 0];

        foreach (self::stats() as $entry) {
            foreach ((array) ($entry['recent'] ?? []) as $hit) {
                [$time, $status] = [(int) ($hit[0] ?? 0), (string) ($hit[1] ?? '')];

                if ($time < $now - WEEK_IN_SECONDS) {
                    continue;
                }

                if ($status === 'sent') {
                    $out['week']++;
                    $out['day'] += $time >= $now - DAY_IN_SECONDS ? 1 : 0;
                } elseif (isset($out[$status])) {
                    $out[$status]++;
                }
            }
        }

        return $out;
    }

    /** @param mixed $error */
    public static function onMailFailed($error): void {
        if ($error instanceof \WP_Error) {
            self::$mailError = $error->get_error_message();
        }
    }

    /**
     * A submission counted for its form and day: sent, failed (with the error), spam.
     *
     * @param mixed $form \WPCF7_ContactForm
     * @param mixed $result
     */
    public static function count($form, $result): void {
        $status = ['mail_sent' => 'sent', 'mail_failed' => 'failed', 'spam' => 'spam'][(string) ($result['status'] ?? '')] ?? null;

        if (!$status || !is_object($form) || !method_exists($form, 'id')) {
            return;
        }

        $stats = self::stats();
        $id = (string) $form->id();
        $day = gmdate('Y-m-d');

        // where it was sent from – also a page the form is on
        if (class_exists(\WPCF7_Submission::class) && ($submission = \WPCF7_Submission::get_instance())) {
            self::see((int) $id, (string) $submission->get_meta('url'));
        }

        // a form that sends after failing is fixed – the earlier failures stop counting as errors
        if ($status === 'sent' && isset($stats[$id])) {
            self::resolveEntry($stats[$id], 'auto');
        }

        // the totals since counting began – the first time from what the 30 days still hold (fixed failures too)
        if (!isset($stats[$id]['total'])) {
            $held = (array) ($stats[$id]['days'] ?? []);
            $stats[$id]['total'] = ['since' => $held ? (string) min(array_keys($held)) : $day];

            foreach (['sent', 'failed', 'spam'] as $kind) {
                $stats[$id]['total'][$kind] = array_sum(array_map(static fn ($counts): int => (int) ($counts[$kind] ?? 0) + ($kind === 'failed' ? (int) ($counts['failedResolved'] ?? 0) : 0), $held));
            }
        }

        $stats[$id]['total'][$status] = (int) ($stats[$id]['total'][$status] ?? 0) + 1;
        $stats[$id]['days'][$day][$status] = (int) ($stats[$id]['days'][$day][$status] ?? 0) + 1;

        // each submission's time and outcome for the last 7 days („Pulpit” → Treści: 24 h and 7 days exactly)
        $weekAgo = time() - WEEK_IN_SECONDS;
        $stats[$id]['recent'] = array_slice(array_values(array_filter((array) ($stats[$id]['recent'] ?? []), static fn ($hit): bool => (int) ($hit[0] ?? 0) >= $weekAgo)), -500);
        $stats[$id]['recent'][] = [time(), $status];

        if ($status === 'failed') {
            $stats[$id]['lastError'] = [
                'at' => gmdate(DATE_ATOM),
                'message' => self::$mailError ?: wp_strip_all_tags((string) ($result['message'] ?? 'nie udało się wysłać')),
            ];
        }

        // only the last 30 days are kept
        $cut = gmdate('Y-m-d', time() - self::DAYS * DAY_IN_SECONDS);

        foreach ($stats as $key => $entry) {
            $stats[$key]['days'] = array_filter((array) ($entry['days'] ?? []), static fn ($date): bool => (string) $date >= $cut, ARRAY_FILTER_USE_KEY);
        }

        update_option(self::OPTION, $stats, false);
        self::$mailError = null;
    }

    /**
     * What the list shows about the forms; null – the site has no form plugin at all.
     *
     * @return array<string, mixed>|null
     */
    public static function report(): ?array {
        $active = (array) get_option('active_plugins', []);

        if (is_multisite()) {
            $active = array_merge($active, array_keys((array) get_site_option('active_sitewide_plugins', [])));
        }

        $others = array_values(array_unique(array_values(array_intersect_key(self::OTHERS, array_flip($active)))));
        $cf7 = class_exists(\WPCF7_ContactForm::class);

        if (!$cf7 && !$others) {
            return null;
        }

        $items = [];

        if ($cf7) {
            $sites = is_multisite() ? get_sites(['number' => 50, 'fields' => 'ids', 'deleted' => 0, 'archived' => 0]) : [0];

            foreach ($sites as $site) {
                if ($site) {
                    switch_to_blog((int) $site);
                }

                try {
                    array_push($items, ...self::forms(is_multisite() ? untrailingslashit(home_url()) : null));
                } finally {
                    if ($site) {
                        restore_current_blog();
                    }
                }
            }
        }

        return [
            'cf7' => $cf7 && defined('WPCF7_VERSION') ? (string) WPCF7_VERSION : null,
            'recaptcha' => $cf7 && class_exists(\WPCF7_RECAPTCHA::class) && \WPCF7_RECAPTCHA::get_instance()->is_active(),
            'flamingo' => defined('FLAMINGO_VERSION'),
            'mailer' => self::mailer(),
            'mailerPro' => self::mailerPro(),
            'others' => $others,
            'items' => $items,
        ];
    }

    /**
     * This site's CF7 forms.
     *
     * @return array<int, array<string, mixed>>
     */
    private static function forms(?string $site): array {
        $stats = self::stats();
        $pages = self::pages();
        $cut = gmdate('Y-m-d', time() - self::DAYS * DAY_IN_SECONDS);
        $items = [];

        foreach (\WPCF7_ContactForm::find(['posts_per_page' => 100]) as $form) {
            $id = (int) $form->id();
            $hash = method_exists($form, 'hash') ? (string) $form->hash() : '';
            $days = array_filter((array) ($stats[(string) $id]['days'] ?? []), static fn ($date): bool => (string) $date >= $cut, ARRAY_FILTER_USE_KEY);
            $sum = static fn (string $status): int => array_sum(array_map(static fn ($day): int => (int) ($day[$status] ?? 0), $days));
            // the last $count days (1 – today): sent, failed (the fixed ones too – what happened), spam
            $span = static function (int $count) use ($days): array {
                $from = gmdate('Y-m-d', time() - ($count - 1) * DAY_IN_SECONDS);
                $held = array_filter($days, static fn ($date): bool => (string) $date >= $from, ARRAY_FILTER_USE_KEY);
                $add = static fn (string $status): int => array_sum(array_map(static fn ($day): int => (int) ($day[$status] ?? 0), $held));

                return ['sent' => $add('sent'), 'failed' => $add('failed') + $add('failedResolved'), 'spam' => $add('spam')];
            };
            $lastError = $stats[(string) $id]['lastError'] ?? null;
            $resolved = $stats[(string) $id]['resolved'] ?? null;
            $resolvedError = is_array($resolved) ? ($resolved['lastError'] ?? null) : null;
            $config = self::configErrors($form);
            $mail = (array) $form->prop('mail');

            // the places that use it – by its id or (CF7 5.8+) its hash
            $used = [];

            // every place, and every address it was really shown on or sent from – each once (by its address, or its
            // name when it has none: a widget, a theme's file)
            $known = [];

            foreach ($pages as $page) {
                if (in_array((string) $id, $page['refs'], true) || ($hash !== '' && array_filter($page['refs'], static fn (string $ref): bool => strlen($ref) >= 7 && str_starts_with($hash, $ref)))) {
                    $key = $page['url'] !== null ? untrailingslashit($page['url']) : $page['title'];

                    if (!isset($known[$key])) {
                        $known[$key] = true;
                        $used[] = ['title' => $page['title'], 'url' => $page['url'], 'live' => $page['live']];
                    }
                }
            }

            foreach (self::seenPages($id) as $page) {
                if (!isset($known[untrailingslashit($page['url'])])) {
                    $known[untrailingslashit($page['url'])] = true;
                    $used[] = $page + ['live' => true];
                }
            }

            // the live ones first
            usort($used, static fn (array $a, array $b): int => (int) $b['live'] <=> (int) $a['live']);

            $items[] = [
                'id' => $id,
                'title' => (string) $form->title(),
                'site' => $site,
                'fields' => count(array_filter(
                    $form->scan_form_tags(),
                    static fn ($tag): bool => $tag->name !== '' && !in_array($tag->basetype, ['submit', 'recaptcha', 'acceptance'], true),
                )),
                'recipient' => isset($mail['recipient']) ? (string) $mail['recipient'] : null,
                'pages' => $used,
                'configErrors' => $config,
                'sent' => $sum('sent'),
                'failed' => $sum('failed'),
                // all failures of the 30 days – the fixed ones too (the report's filter counts what happened)
                'failedAll' => $sum('failed') + $sum('failedResolved'),
                'spam' => $sum('spam'),
                'today' => $span(1),
                'week' => $span(7),
                'total' => [
                    'sent' => (int) ($stats[(string) $id]['total']['sent'] ?? $sum('sent')),
                    'failed' => (int) ($stats[(string) $id]['total']['failed'] ?? $sum('failed') + $sum('failedResolved')),
                    'spam' => (int) ($stats[(string) $id]['total']['spam'] ?? $sum('spam')),
                    'since' => (string) ($stats[(string) $id]['total']['since'] ?? ($days ? min(array_keys($days)) : '')),
                ],
                'lastError' => is_array($lastError) && (string) ($lastError['at'] ?? '') >= $cut ? $lastError : null,
                // failures marked as fixed (by hand, or the form sent afterwards) – shown until they leave the 30 days
                'resolved' => $sum('failedResolved') > 0 ? [
                    'at' => (string) ($resolved['at'] ?? ''),
                    'by' => (string) ($resolved['by'] ?? 'manual'),
                    'failed' => $sum('failedResolved'),
                    'lastError' => is_array($resolvedError) && (string) ($resolvedError['at'] ?? '') >= $cut ? $resolvedError : null,
                ] : null,
            ];
        }

        return $items;
    }

    /**
     * Everywhere a CF7 form can be put, without waiting for a visit – each place with the forms it refers to (an id, or
     * the start of a hash):
     *  - posts of any type – their content and fields (ACF, page builders), drafts and private ones marked not live;
     *  - ACF fields that pick a form (a post object / relationship to CF7, the CF7 field types) – in posts, terms, options;
     *  - options: widgets, ACF options pages, the theme's settings;
     *  - terms (their description and fields);
     *  - the theme's (and its parent's) and the mu-plugins' PHP files – a page template with a form leads to the pages
     *    that use it, a page-{slug}.php to its page; anything else (header, footer, sidebar) is named by its file.
     * Kept for 30 minutes.
     *
     * @return array<int, array{title: string, url: ?string, live: bool, refs: string[]}>
     */
    private static function pages(): array {
        $cached = get_transient(self::PLACES);

        if (is_array($cached)) {
            return $cached;
        }

        global $wpdb;

        $places = [];
        $add = static function (string $title, ?string $url, bool $live, array $refs) use (&$places): void {
            $refs = array_values(array_unique(array_filter(array_map('strval', $refs))));

            if ($refs) {
                $places[] = ['title' => $title, 'url' => $url, 'live' => $live, 'refs' => $refs];
            }
        };
        $statuses = "('publish', 'private', 'draft', 'pending', 'future')";
        $skip = "('revision', 'wpcf7_contact_form', 'nav_menu_item', 'acf-field', 'acf-field-group', 'customize_changeset', 'oembed_cache', 'flamingo_inbound', 'flamingo_outbound')";
        $post = static function (int $id) use ($add): ?array {
            $status = (string) get_post_status($id);
            $labels = ['draft' => 'szkic', 'pending' => 'do przeglądu', 'private' => 'prywatna', 'future' => 'zaplanowana'];
            $title = html_entity_decode(get_the_title($id), ENT_QUOTES, 'UTF-8');

            return [$title !== '' ? $title : '#' . $id, isset($labels[$status]) ? $labels[$status] : null, $status === 'publish'];
        };

        // posts: the content and every field holding a shortcode or a block
        $ids = array_merge(
            $wpdb->get_col("SELECT ID FROM {$wpdb->posts} WHERE post_status IN $statuses AND post_type NOT IN $skip AND post_content LIKE '%contact-form-7%' LIMIT 1000"),
            $wpdb->get_col("SELECT DISTINCT m.post_id FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE p.post_status IN $statuses AND p.post_type NOT IN $skip AND m.meta_value LIKE '%contact-form-7%' LIMIT 1000"),
        );
        $text = [];

        foreach (array_unique(array_map('intval', $ids)) as $id) {
            $text[$id] = (string) get_post_field('post_content', $id);

            foreach (get_post_meta($id) ?: [] as $values) {
                foreach ((array) $values as $value) {
                    if (is_string($value) && str_contains($value, 'contact-form-7')) {
                        $text[$id] .= "\n" . $value;
                    }
                }
            }
        }

        // ACF fields that pick a form: their values (an id or a list of ids) in posts, terms and options pages
        $pickers = self::formFields();

        if ($pickers) {
            $names = [];

            foreach ($pickers as $name) {
                $names[] = $wpdb->prepare('meta_key = %s OR meta_key LIKE %s', $name, '%\\_' . $wpdb->esc_like($name));
            }

            $where = implode(' OR ', $names);
            $refs = static fn (string $value): array => array_map('strval', array_filter((array) maybe_unserialize($value), static fn ($item): bool => is_numeric($item)));

            foreach ($wpdb->get_results("SELECT m.post_id, m.meta_value FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE p.post_status IN $statuses AND p.post_type NOT IN $skip AND ($where) LIMIT 2000") as $row) {
                foreach ($refs((string) $row->meta_value) as $ref) {
                    $text[(int) $row->post_id] = ($text[(int) $row->post_id] ?? '') . "\n[contact-form-7 id=\"$ref\"]";
                }
            }

            foreach ($wpdb->get_results("SELECT m.term_id, m.meta_value FROM {$wpdb->termmeta} m WHERE $where LIMIT 500") as $row) {
                $term = get_term((int) $row->term_id);

                if ($term instanceof \WP_Term) {
                    $link = get_term_link($term);
                    $add('Kategoria: ' . $term->name, is_string($link) ? $link : null, true, $refs((string) $row->meta_value));
                }
            }

            $optionWhere = str_replace('meta_key', 'option_name', $where);

            foreach ($wpdb->get_results("SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE 'options\\_%' AND ($optionWhere) LIMIT 200") as $row) {
                $add('ACF – strona opcji (' . $row->option_name . ')', null, true, $refs((string) $row->option_value));
            }
        }

        foreach ($text as $id => $content) {
            [$title, $state, $live] = $post((int) $id);
            $add($title . ($state ? " ($state)" : ''), (string) get_permalink((int) $id), $live, self::refs($content));
        }

        // terms: the description and the fields
        $terms = array_merge(
            $wpdb->get_col("SELECT term_id FROM {$wpdb->term_taxonomy} WHERE description LIKE '%contact-form-7%' LIMIT 200"),
            $wpdb->get_col("SELECT DISTINCT term_id FROM {$wpdb->termmeta} WHERE meta_value LIKE '%contact-form-7%' LIMIT 200"),
        );

        foreach (array_unique(array_map('intval', $terms)) as $termId) {
            $term = get_term($termId);

            if (!$term instanceof \WP_Term) {
                continue;
            }

            $content = $term->description;

            foreach (get_term_meta($termId) ?: [] as $values) {
                foreach ((array) $values as $value) {
                    $content .= is_string($value) ? "\n" . $value : '';
                }
            }

            $link = get_term_link($term);
            $add('Kategoria: ' . $term->name, is_string($link) ? $link : null, true, self::refs($content));
        }

        // options: widgets, ACF options pages, the theme's settings – not this plugin's own records
        $rows = $wpdb->get_results("SELECT option_name, option_value FROM {$wpdb->options} WHERE option_value LIKE '%contact-form-7%' AND option_name NOT LIKE '\\_%transient\\_%' AND option_name NOT IN ('" . self::OPTION . "', '" . self::SEEN . "', '" . self::PLACES . "') LIMIT 200");

        foreach ($rows as $row) {
            $name = (string) $row->option_name;
            $title = match (true) {
                str_starts_with($name, 'widget_') => 'Widżet: ' . substr($name, 7),
                str_starts_with($name, 'options_') => 'ACF – strona opcji (' . substr($name, 8) . ')',
                str_starts_with($name, 'theme_mods_') => 'Ustawienia motywu',
                default => 'Ustawienie: ' . $name,
            };
            $add($title, null, true, self::refs((string) $row->option_value));
        }

        // the theme's and the mu-plugins' files
        foreach (self::files() as $file => $content) {
            $refs = self::refs($content);

            if (!$refs) {
                continue;
            }

            $template = $file['template'];
            $pages = $template !== null
                ? get_posts(['post_type' => 'any', 'post_status' => ['publish', 'private', 'draft', 'pending', 'future'], 'numberposts' => 50, 'fields' => 'ids', 'meta_key' => '_wp_page_template', 'meta_value' => $template])
                : [];

            if (!$pages && preg_match('/^page-([\w-]+)\.php$/', basename($file['path']), $slug)) {
                $page = get_page_by_path($slug[1]);
                $pages = $page ? [$page->ID] : [];
            }

            foreach ($pages as $id) {
                [$title, $state, $live] = $post((int) $id);
                $add($title . ($state ? " ($state)" : ''), (string) get_permalink((int) $id), $live, $refs);
            }

            if (!$pages) {
                $add(($template !== null ? 'Szablon strony (nieużyty): ' : 'Plik: ') . $file['label'], null, $template === null, $refs);
            }
        }

        set_transient(self::PLACES, $places, 30 * MINUTE_IN_SECONDS);

        return $places;
    }

    /**
     * The forms a text refers to: the shortcode (also escaped, as page builders keep it in JSON), the block (its id and
     * hash), do_shortcode() with the shortcode in PHP.
     *
     * @return string[]
     */
    private static function refs(string $text): array {
        if (!str_contains($text, 'contact-form-7')) {
            return [];
        }

        preg_match_all('/\[contact-form-7\b[^\]]*?\bid=\\\\?["\']?([0-9a-f]+)/i', $text, $shortcodes);
        preg_match_all('/wp:contact-form-7\/contact-form-selector\s+(\{[^}]*\})/i', $text, $blocks);
        $refs = $shortcodes[1];

        foreach ($blocks[1] as $json) {
            $data = json_decode($json, true);

            foreach (['id', 'hash'] as $key) {
                if (is_array($data) && isset($data[$key]) && $data[$key] !== '') {
                    $refs[] = (string) $data[$key];
                }
            }
        }

        return array_values(array_unique($refs));
    }

    /**
     * The ACF fields that pick a CF7 form (a post object / relationship limited to the forms, or a CF7 field type) –
     * their names, also as sub fields of a repeater or flexible content.
     *
     * @return string[]
     */
    private static function formFields(): array {
        if (!function_exists('acf_get_field_groups') || !function_exists('acf_get_fields')) {
            return [];
        }

        $names = [];
        $walk = static function (array $fields) use (&$walk, &$names): void {
            foreach ($fields as $field) {
                $types = (array) ($field['post_type'] ?? []);

                if ((in_array($field['type'] ?? '', ['post_object', 'relationship'], true) && in_array('wpcf7_contact_form', $types, true))
                    || preg_match('/cf7|contact_form|contact-form/i', (string) ($field['type'] ?? ''))) {
                    $names[] = (string) $field['name'];
                }

                foreach (['sub_fields', 'layouts'] as $key) {
                    foreach ((array) ($field[$key] ?? []) as $child) {
                        $walk(isset($child['sub_fields']) && !isset($child['type']) ? (array) $child['sub_fields'] : [$child]);
                    }
                }
            }
        };

        foreach (acf_get_field_groups() as $group) {
            $walk((array) acf_get_fields($group));
        }

        return array_values(array_unique(array_filter($names)));
    }

    /**
     * The PHP files of the theme (and its parent) and the mu-plugins – those mentioning a CF7 form; a page template
     * with its template name for _wp_page_template.
     *
     * @return \Generator<array{path: string, label: string, template: ?string}, string>
     */
    private static function files(): \Generator {
        $roots = [];

        foreach (array_unique([get_stylesheet_directory(), get_template_directory()]) as $dir) {
            $roots[$dir] = 'theme';
        }

        if (defined('WPMU_PLUGIN_DIR') && is_dir(WPMU_PLUGIN_DIR)) {
            $roots[WPMU_PLUGIN_DIR] = 'mu';
        }

        $own = ['core', 'plugin_meden', 'advanced-custom-fields-pro'];
        $count = 0;

        foreach ($roots as $root => $kind) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
                static fn (\SplFileInfo $item): bool => $item->isDir()
                    ? !in_array($item->getFilename(), array_merge(['node_modules', 'vendor', '.git', 'languages', 'acf-json'], $kind === 'mu' ? $own : []), true)
                    : strtolower($item->getExtension()) === 'php' && $item->getSize() < 512 * 1024,
            ));

            foreach ($iterator as $item) {
                if (++$count > 4000) {
                    return;
                }

                $content = (string) file_get_contents($item->getPathname());

                if (!str_contains($content, 'contact-form-7')) {
                    continue;
                }

                $relative = ltrim(str_replace('\\', '/', substr($item->getPathname(), strlen($root))), '/');
                $template = $kind === 'theme' && preg_match('/Template Name:/i', substr($content, 0, 4096)) ? $relative : null;

                yield ['path' => $relative, 'label' => ($kind === 'mu' ? 'mu-plugins/' : '') . $relative, 'template' => $template] => $content;
            }
        }
    }

    /** the address's host without "www." */
    private static function host(string $url): string {
        return (string) preg_replace('/^www\./', '', strtolower((string) wp_parse_url($url, PHP_URL_HOST)));
    }

    /**
     * The hosts the site is shown on: its own and, with Polylang, its languages' domains.
     *
     * @return string[]
     */
    private static function siteHosts(): array {
        $urls = [home_url(), site_url()];

        if (function_exists('pll_languages_list') && function_exists('pll_home_url')) {
            foreach ((array) pll_languages_list() as $language) {
                $urls[] = (string) pll_home_url((string) $language);
            }
        }

        return array_values(array_unique(array_filter(array_map([self::class, 'host'], $urls))));
    }

    /**
     * CF7's check puts "example" for [_site_domain], so "wordpress@[_site_domain]" looks like a wrong address to it –
     * true when the address is right with the site's real domain in its place.
     *
     * @param \WPCF7_ContactForm $form
     * @param \WPCF7_ConfigValidator $validator
     * @param array<string, mixed> $error
     */
    private static function falseMailboxError($form, $validator, string $section, array $error): bool {
        if (!str_ends_with(untrailingslashit((string) ($error['link'] ?? '')), '/invalid-mailbox-syntax')
            || !preg_match('/^(mail(?:_2)?)\.(sender|recipient)$/', $section, $match)) {
            return false;
        }

        $mailbox = (string) (((array) $form->prop($match[1]))[$match[2]] ?? '');

        if (!str_contains($mailbox, '[_site_domain]')) {
            return false;
        }

        $mailbox = str_replace('[_site_domain]', self::host(home_url()), $mailbox);

        return (bool) wpcf7_is_mailbox_list(wpcf7_strip_newline($validator->replace_mail_tags($mailbox)));
    }

    /**
     * CF7's own check of the form's setup (the sender, the recipient, the tags) – its messages; [] when fine.
     *
     * @param \WPCF7_ContactForm $form
     * @return string[]
     */
    private static function configErrors($form): array {
        if (!class_exists(\WPCF7_ConfigValidator::class)) {
            return [];
        }

        try {
            $validator = new \WPCF7_ConfigValidator($form);
            $validator->validate();
            $messages = [];

            foreach ((array) $validator->collect_error_messages() as $section => $errors) {
                foreach ((array) $errors as $error) {
                    if (self::falseMailboxError($form, $validator, (string) $section, (array) $error)) {
                        continue;
                    }

                    $messages[] = wp_strip_all_tags((string) ($error['message'] ?? ''));
                }
            }

            return array_values(array_unique(array_filter($messages)));
        } catch (\Throwable) {
            return [];
        }
    }

    /** WP Mail SMTP sends the mail: true – Pro, false – the free (Lite) one; null – another way */
    private static function mailerPro(): ?bool {
        $mailer = self::mailer();

        if ($mailer === null || $mailer === 'graph' || !function_exists('wp_mail_smtp')) {
            return null;
        }

        return (bool) wp_mail_smtp()->is_pro();
    }

    /** how the site sends mail: WP Mail SMTP's mailer (smtp, gmail …); null – PHP's own mail() */
    private static function mailer(): ?string {
        if (!defined('WPMS_PLUGIN_VER')) {
            return null;
        }

        // the mailer set in wp-config / .env wins over the plugin's settings
        $options = (array) get_option('wp_mail_smtp', []);
        $mailer = defined('WPMS_ON') && WPMS_ON && defined('WPMS_MAILER') ? (string) WPMS_MAILER : (string) ($options['mail']['mailer'] ?? 'mail');

        return $mailer !== '' && $mailer !== 'mail' ? $mailer : null;
    }
}
