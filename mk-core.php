<?php
/*
 * Plugin Name: _Core
 * Description: Rdzeń strony – wspólne funkcje panelu i witryny: konta, logowanie, zaślepka, bezpieczeństwo. Rozszerzany przez dodatki.
 * Author: Marcin Kwiatkowski
 * Author URI: https://kwiatkowski.co
 * Text Domain: mk-core
 * Version: 2026.12.04.5
 * Requires PHP: 8.1
 */

if (!defined('ABSPATH')) {
    exit;
}

// the name the panel shows (menu, headings) – the plugin's header above says the same
define('CORE_NAME', '_Core');
define('CORE_VERSION', '2026.12.04.5');
define('CORE_FILE', __FILE__);
define('CORE_DIR', __DIR__);
define('CORE_URL', plugins_url('', __FILE__));

require CORE_DIR . '/src/autoload.php';

// now, before the regular plugins load – their files raise the deprecations when PHP compiles them
\MKCore\Support\DevErrorReporting::apply();

// the plugins list: „Ustawienia” for MK Core, Yoast SEO without its ads
\MKCore\Support\PluginList::apply();

// boot after all plugins are loaded, so add-ons (mu-plugins or regular plugins) can register their modules first
add_action('plugins_loaded', [\MKCore\Plugin::instance(), 'boot'], 5);
