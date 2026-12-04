<?php
/**
 * Addon Name: Użytkownicy
 * Description: Konta strony i ich aktywność: rola, rejestracja, ostatnia aktywność, kto jest online, logowanie dwuetapowe (2FA).
 * Icon: groups
 */

if (!defined('ABSPATH')) {
    exit;
}

add_action('core/register', static function (\Core\Plugin $core): void {
    $core->register(new \Core\Addons\Accounts\Accounts());
    // the activity (last seen, online) – the widget, the report and this tab read it
    $core->register(new \Core\Modules\Users\UserActivity());
    // Ochrona kont – switched in this tab
    $core->register(new \Core\Modules\Users\AccountGuard());
});
