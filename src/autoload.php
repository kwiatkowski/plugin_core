<?php
/**
 * PSR-4 autoloader for the MKCore\ namespace (src/) – keeps the plugin self-contained, no Composer needed.
 */

if (!defined('ABSPATH')) {
    exit;
}

spl_autoload_register(static function (string $class): void {
    $prefix = 'MKCore\\';

    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }

    $parts = explode('\\', substr($class, strlen($prefix)));

    // MKCore\Addons\{Name}\… → addons/{name}/src/… (LoginGuard → login-guard)
    if ($parts[0] === 'Addons' && count($parts) > 2) {
        $dir = strtolower((string) preg_replace('/(?<!^)[A-Z]/', '-$0', $parts[1]));
        $file = dirname(__DIR__) . '/addons/' . $dir . '/src/' . implode('/', array_slice($parts, 2)) . '.php';
    } else {
        $file = __DIR__ . '/' . implode('/', $parts) . '.php';
    }

    if (is_file($file)) {
        require $file;
    }
});
