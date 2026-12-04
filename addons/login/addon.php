<?php
/**
 * Addon Name: Logowanie
 * Description: Własny adres logowania zamiast wp-login.php i wygląd strony logowania (logo, kolory).
 * Icon: lock
 * Auto: core/login/slug
 */

if (!defined('ABSPATH')) {
    exit;
}

add_action('core/register', static function (\Core\Plugin $core): void {
    $core->register(new \Core\Addons\Login\Login());
});
