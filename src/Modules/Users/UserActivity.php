<?php

namespace MKCore\Modules\Users;

use MKCore\Contracts\Module;

/**
 * Tracks when logged-in users were last active (user meta `mk_core_last_seen`), so the panel can show
 * who is online – WordPress itself doesn't keep that.
 *
 * Filters:
 *  - `mk_core/users/online_window` (int) – seconds since last activity to count as online, default 300
 */
final class UserActivity implements Module
{
    public const META_KEY = 'mk_core_last_seen';

    /** Don't write the meta on every request – once a minute is precise enough. */
    private const THROTTLE = 60;

    public function id(): string
    {
        return 'users';
    }

    public function boot(): void
    {
        add_action('init', [$this, 'touch']);
        add_action('wp_logout', [$this, 'forget']);
    }

    public function touch(): void
    {
        $userId = get_current_user_id();

        if (!$userId) {
            return;
        }

        $lastSeen = (int) get_user_meta($userId, self::META_KEY, true);

        if (time() - $lastSeen >= self::THROTTLE) {
            update_user_meta($userId, self::META_KEY, time());
        }
    }

    public function forget(int $userId): void
    {
        delete_user_meta($userId, self::META_KEY);
    }

    public function total(): int
    {
        return (int) (count_users()['total_users'] ?? 0);
    }

    public function online(): int
    {
        $window = (int) apply_filters('mk_core/users/online_window', 300);

        $query = new \WP_User_Query([
            'fields' => 'ID',
            'number' => 1,
            'count_total' => true,
            'meta_query' => [[
                'key' => self::META_KEY,
                'value' => time() - $window,
                'compare' => '>=',
                'type' => 'NUMERIC',
            ]],
        ]);

        return $query->get_total();
    }
}
