<?php
/**
 * Addon Name: Użytkownicy
 * Description: Konta strony i ich aktywność: rola, rejestracja, ostatnia aktywność, kto jest online, logowanie dwuetapowe (2FA).
 * Icon: groups
 */

if (!defined('ABSPATH')) {
    exit;
}

add_action('mk_core/register', static function (\MKCore\Plugin $core): void {
    $core->register(new \MKCore\Addons\Accounts\Accounts());
    // the activity (last seen, online) – the widget, the report and this tab read it
    $core->register(new \MKCore\Modules\Users\UserActivity());
    // Ochrona kont – switched in this tab
    $core->register(new \MKCore\Modules\Users\AccountGuard());
});
