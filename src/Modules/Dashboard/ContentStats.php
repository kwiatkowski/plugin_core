<?php

namespace Core\Modules\Dashboard;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * „Serwis” on „Pulpit” → Treści (views/dashboard-content-table.php): the site's content in numbers – pages, posts, the
 * other types with a screen in the panel, the media (images, other files), the comments (when there are any). Each: how
 * many there are, how many changed or added in the last 24 hours and 7 days; the drafts, the scheduled, the trash.
 */
final class ContentStats
{
    /** not content – WordPress' own and ACF's settings kept as posts */
    private const SKIP = ['attachment', 'wp_block', 'wp_navigation', 'wp_template', 'wp_template_part', 'wp_global_styles', 'wp_font_family', 'wp_font_face'];

    /** the statuses worth a word under the type's name */
    private const STATES = ['draft', 'pending', 'future', 'private', 'trash'];

    /** @return array<string, \WP_Post_Type> the types counted – pages, posts, the rest by their name */
    public static function types(): array
    {
        $types = [];

        foreach (get_post_types(['show_ui' => true], 'objects') as $name => $type) {
            if (in_array($name, self::SKIP, true) || str_starts_with($name, 'acf-') || !current_user_can($type->cap->edit_posts)) {
                continue;
            }

            $types[$name] = $type;
        }

        $first = ['page' => 0, 'post' => 1];
        uasort($types, static fn (\WP_Post_Type $a, \WP_Post_Type $b): int => [$first[$a->name] ?? 9, $a->label] <=> [$first[$b->name] ?? 9, $b->label]);

        return $types;
    }

    /**
     * @return array{
     *   rows: list<array{key: string, label: string, icon: string, url: string, total: int, day: int, week: int, states: array<string, int>}>,
     *   periods: array{day: array{changes: int, files: int, comments: int}, week: array{changes: int, files: int, comments: int}},
     *   comments: bool,
     *   recent: list<array{title: string, type: string, url: string, time: int, who: string, status: string}>
     * }
     */
    public static function collect(?int $online = null): array
    {
        global $wpdb;

        $now = time();
        $day = gmdate('Y-m-d H:i:s', $now - DAY_IN_SECONDS);
        $week = gmdate('Y-m-d H:i:s', $now - WEEK_IN_SECONDS);
        $types = self::types();
        $rows = [];
        $periods = ['day' => ['changes' => 0, 'files' => 0, 'comments' => 0], 'week' => ['changes' => 0, 'files' => 0, 'comments' => 0]];

        // changed (or added) in the last 24 hours and 7 days, by type – one query
        $changed = [];

        if ($types) {
            $in = implode(',', array_fill(0, count($types), '%s'));
            $found = $wpdb->get_results($wpdb->prepare(
                "SELECT post_type, SUM(post_modified_gmt >= %s) AS d, COUNT(*) AS w FROM {$wpdb->posts}
                 WHERE post_type IN ($in) AND post_status NOT IN ('auto-draft', 'inherit') AND post_modified_gmt >= %s GROUP BY post_type",
                $day, ...array_merge(array_keys($types), [$week])
            ));

            foreach ($found as $row) {
                $changed[$row->post_type] = [(int) $row->d, (int) $row->w];
            }
        }

        foreach ($types as $name => $type) {
            $counts = wp_count_posts($name);
            [$d, $w] = $changed[$name] ?? [0, 0];
            $states = [];

            foreach (self::STATES as $state) {
                $n = (int) ($counts->$state ?? 0);

                if ($n > 0) {
                    $states[$state] = $n;
                }
            }

            $rows[] = [
                'key' => $name,
                'label' => (string) $type->label,
                'icon' => self::icon($type),
                'url' => $name === 'post' ? admin_url('edit.php') : admin_url('edit.php?post_type=' . $name),
                'total' => (int) ($counts->publish ?? 0),
                'day' => $d,
                'week' => $w,
                'states' => $states,
            ];
            $periods['day']['changes'] += $d;
            $periods['week']['changes'] += $w;
        }

        // the media: images and the other files – added in the last 24 hours and 7 days
        if (current_user_can('upload_files')) {
            $media = $wpdb->get_row($wpdb->prepare(
                "SELECT SUM(post_mime_type LIKE 'image/%%') AS images, COUNT(*) AS total,
                        SUM(post_mime_type LIKE 'image/%%' AND post_date_gmt >= %s) AS image_day, SUM(post_mime_type LIKE 'image/%%' AND post_date_gmt >= %s) AS image_week,
                        SUM(post_date_gmt >= %s) AS day, SUM(post_date_gmt >= %s) AS week
                 FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_status = 'inherit'",
                $day, $week, $day, $week
            ));
            $images = (int) ($media->images ?? 0);
            $files = (int) ($media->total ?? 0) - $images;
            $imageDay = (int) ($media->image_day ?? 0);
            $imageWeek = (int) ($media->image_week ?? 0);

            $rows[] = ['key' => 'images', 'label' => __('Obrazy', 'core'), 'icon' => 'format-image', 'url' => admin_url('upload.php?post_mime_type=image'), 'total' => $images, 'day' => $imageDay, 'week' => $imageWeek, 'states' => []];

            if ($files > 0) {
                $rows[] = ['key' => 'files', 'label' => __('Inne pliki', 'core'), 'icon' => 'media-document', 'url' => admin_url('upload.php'), 'total' => $files, 'day' => (int) ($media->day ?? 0) - $imageDay, 'week' => (int) ($media->week ?? 0) - $imageWeek, 'states' => []];
            }

            $periods['day']['files'] = (int) ($media->day ?? 0);
            $periods['week']['files'] = (int) ($media->week ?? 0);
        }

        // the comments – only when there are some
        $comments = wp_count_comments();
        $hasComments = (int) $comments->total_comments + (int) $comments->spam > 0;

        if ($hasComments && current_user_can('moderate_comments')) {
            $new = $wpdb->get_row($wpdb->prepare(
                "SELECT SUM(comment_date_gmt >= %s) AS d, COUNT(*) AS w FROM {$wpdb->comments} WHERE comment_approved IN ('0', '1') AND comment_date_gmt >= %s",
                $day, $week
            ));
            $states = array_filter(['moderated' => (int) $comments->moderated, 'spam' => (int) $comments->spam]);

            $rows[] = ['key' => 'comments', 'label' => __('Komentarze', 'core'), 'icon' => 'admin-comments', 'url' => admin_url('edit-comments.php'), 'total' => (int) $comments->approved, 'day' => (int) ($new->d ?? 0), 'week' => (int) ($new->w ?? 0), 'states' => $states];
            $periods['day']['comments'] = (int) ($new->d ?? 0);
            $periods['week']['comments'] = (int) ($new->w ?? 0);
        }

        // the forms (Contact Form 7) – how many; sent in 24 hours and 7 days, spam and failed under the name
        if (class_exists(\WPCF7_ContactForm::class) && current_user_can('wpcf7_read_contact_forms')) {
            $forms = (int) (wp_count_posts('wpcf7_contact_form')->publish ?? 0);

            if ($forms > 0) {
                $sent = \Core\Modules\Report\Forms::recent();

                $rows[] = [
                    'key' => 'forms',
                    'label' => __('Formularze', 'core'),
                    'icon' => 'email',
                    'url' => admin_url('admin.php?page=wpcf7'),
                    'total' => $forms,
                    'day' => $sent['day'],
                    'week' => $sent['week'],
                    'states' => array_filter(['spam' => $sent['spam'], 'failed' => $sent['failed']]),
                    'hint' => __('wysłane wiadomości', 'core'),
                ];
            }
        }

        // the users – how many, registered in the last 24 hours and 7 days; online (UserActivity) under the name
        if (current_user_can('list_users')) {
            $new = $wpdb->get_row($wpdb->prepare(
                "SELECT COUNT(*) AS total, SUM(user_registered >= %s) AS d, SUM(user_registered >= %s) AS w FROM {$wpdb->users}",
                $day, $week
            ));

            $rows[] = [
                'key' => 'users',
                'label' => __('Użytkownicy', 'core'),
                'icon' => 'admin-users',
                'url' => admin_url('users.php'),
                'total' => (int) ($new->total ?? 0),
                'day' => (int) ($new->d ?? 0),
                'week' => (int) ($new->w ?? 0),
                'states' => $online ? ['online' => $online] : [],
            ];
        }

        return ['rows' => $rows, 'periods' => $periods, 'comments' => $hasComments];
    }

    /** the type's dashicon – its own (dashicons-…), else a post's */
    public static function icon(\WP_Post_Type $type): string
    {
        $icon = is_string($type->menu_icon) ? $type->menu_icon : '';

        if ($type->name === 'page') {
            return 'admin-page';
        }

        return str_starts_with($icon, 'dashicons-') ? substr($icon, 10) : 'admin-post';
    }
}
