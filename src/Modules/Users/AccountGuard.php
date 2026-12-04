<?php

namespace MKCore\Modules\Users;

use MKCore\Contracts\Module;
use MKCore\Modules\Slack\Notifier;

/**
 * Who may get which account:
 *  - a new account (registration, WooCommerce, the panel) gets the lowest role – the default role is always
 *    "subscriber" (or "customer", WooCommerce's), whatever the setting says; registration itself stays as the site
 *    has it
 *  - nobody becomes an administrator from the panel or the REST API – not a new account, not a promotion, not even by
 *    another administrator. A new administrator only from the server: WP-CLI, or CORE_ADMIN_LOCK=false in .env for
 *    the time of it. Every attempt is undone and goes to Slack.
 * The lock is on unless CORE_ADMIN_LOCK (a constant or .env) says false / 0 / off / no.
 */
final class AccountGuard implements Module
{
    private const LOWEST = ['subscriber', 'customer'];

    public function id(): string
    {
        return 'account-guard';
    }

    public function boot(): void
    {
        self::register();
    }

    public static function register(): void {
        add_filter('option_default_role', [self::class, 'lowestDefaultRole']);
        add_filter('editable_roles', [self::class, 'withoutAdministrator']);
        add_action('set_user_role', [self::class, 'guardSetRole'], 0, 3);
        add_action('add_user_role', [self::class, 'guardAddRole'], 0, 2);
    }

    /** the lock: on unless CORE_ADMIN_LOCK says otherwise */
    public static function locked(): bool {
        $value = defined('CORE_ADMIN_LOCK') ? CORE_ADMIN_LOCK : ($_ENV['CORE_ADMIN_LOCK'] ?? $_SERVER['CORE_ADMIN_LOCK'] ?? getenv('CORE_ADMIN_LOCK'));

        if ($value === false || $value === null || $value === '') {
            return true;
        }

        if (is_bool($value)) {
            return $value;
        }

        return !in_array(strtolower(trim((string) $value)), ['false', '0', 'off', 'no'], true);
    }

    /** an administrator may be made now – the lock off, or the server's WP-CLI */
    public static function adminAllowed(): bool {
        return !self::locked() || (defined('WP_CLI') && WP_CLI);
    }

    public static function lowestDefaultRole(mixed $role): string {
        return in_array($role, self::LOWEST, true) ? (string) $role : 'subscriber';
    }

    /** the role pickers in the panel (new user, profile, bulk "change role to") without "Administrator" */
    public static function withoutAdministrator(array $roles): array {
        if (!self::adminAllowed()) {
            unset($roles['administrator']);
        }

        return $roles;
    }

    /** set_role(): someone made an administrator who wasn't one – back to the role before (or the lowest) */
    public static function guardSetRole(int $userId, string $role, array $oldRoles): void {
        if ($role !== 'administrator' || self::adminAllowed() || in_array('administrator', $oldRoles, true)) {
            return;
        }

        $back = array_values(array_diff($oldRoles, ['administrator']))[0] ?? 'subscriber';
        $user = new \WP_User($userId);

        remove_action('set_user_role', [self::class, 'guardSetRole'], 0);
        $user->set_role($back);
        add_action('set_user_role', [self::class, 'guardSetRole'], 0, 3);

        self::report($user, $back);
    }

    /** add_role(): the administrator's role added to someone – taken away again */
    public static function guardAddRole(int $userId, string $role): void {
        if ($role !== 'administrator' || self::adminAllowed()) {
            return;
        }

        $user = new \WP_User($userId);

        remove_action('set_user_role', [self::class, 'guardSetRole'], 0);
        $user->remove_role('administrator');

        if (!$user->roles) {
            $user->set_role('subscriber');
        }

        add_action('set_user_role', [self::class, 'guardSetRole'], 0, 3);

        self::report($user, $user->roles ? implode(', ', $user->roles) : 'subscriber');
    }

    private static function report(\WP_User $user, string $role): void {
        $by = wp_get_current_user();
        $who = $by->exists() ? $by->user_login : 'bez logowania';
        $message = sprintf('Zablokowano nadanie roli administratora kontu „%s” (zostaje: %s) – próba: %s, %s. Nowego administratora tylko z serwera (WP-CLI) albo z CORE_ADMIN_LOCK=false w .env.', $user->user_login, $role, $who, $_SERVER['REMOTE_ADDR'] ?? 'CLI');

        error_log('[mk-core] ' . $message);
        Notifier::fromConfig()?->notify('failed', $message, admin_url('users.php'));
    }

    /** for the report: the lock, the default role as it is used, registration open */
    public static function state(): array {
        return [
            'adminLock' => self::locked(),
            'defaultRole' => (string) get_option('default_role'),
            'registration' => (bool) get_option('users_can_register'),
        ];
    }
}
