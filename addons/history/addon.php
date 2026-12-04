<?php
/**
 * Addon Name: Historia
 * Description: Kto, co i kiedy zmienił na stronie – treści, media, logowania, konta, wtyczki i ustawienia. Lista z filtrami w zakładce i widget w kokpicie; zastępuje Simple History.
 * Icon: backup
 */

if (!defined('ABSPATH')) {
    exit;
}

add_action('mk_core/register', static function (\MKCore\Plugin $core): void {
    $core->register(new \MKCore\Addons\History\History());
});
