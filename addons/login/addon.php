<?php
/**
 * Addon Name: Logowanie
 * Description: Własny adres logowania zamiast wp-login.php i wygląd strony logowania (logo, kolory).
 * Icon: lock
 * Auto: mk_core/login/slug
 */

if (!defined('ABSPATH')) {
    exit;
}

add_action('mk_core/register', static function (\MKCore\Plugin $core): void {
    $core->register(new \MKCore\Addons\Login\Login());
});
