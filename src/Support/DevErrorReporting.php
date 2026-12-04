<?php

namespace MKCore\Support;

/**
 * Locally (WP_ENV=development) PHP "Deprecated" notices are not shown – they come from the code of plugins we can't
 * fix, and on PHP 8.5 they cover whole pages. Errors and warnings stay visible; production is untouched.
 *
 * Called straight from mk-core.php, not as a module: WordPress sets E_ALL for WP_DEBUG before the mu-plugins load,
 * and the deprecations are raised while PHP compiles the regular plugins – modules boot only after that.
 *
 * To see them anyway: define('CORE_SHOW_DEPRECATED', true) (e.g. in config/environments/development.php).
 */
final class DevErrorReporting
{
    public static function apply(): void
    {
        if (!defined('WP_ENV') || WP_ENV !== 'development') {
            return;
        }

        // filters can't be relied on this early (no plugin has added any yet), so the constant is the switch
        if (defined('CORE_SHOW_DEPRECATED') && CORE_SHOW_DEPRECATED) {
            return;
        }

        error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);
    }
}
