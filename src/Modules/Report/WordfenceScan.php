<?php

namespace MKCore\Modules\Report;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * A Wordfence scan started by the report when the one there is says little:
 *  - never  – Wordfence never finished a scan here
 *  - stale  – the last one is older than 3 days
 *  - changed – it found problems and the site changed since (WordPress, a plugin or the theme in another version –
 *              compared at every report, so an update through Composer counts too) – a new scan closes what the change
 *              fixed (a plugin with a hole, updated); problems with nothing changed are left – the same scan would find
 *              them again
 * At most one a day, never while one runs, only on production, never for a project suspended on the list (the list says so
 * in its answer to the report – option mk_core_project_suspended). Wordfence starts a scan by asking the site itself and
 * waiting for it, so the report only puts it into WP-Cron (mk_core/wordfence/scan) – the scan runs right after, apart.
 */
final class WordfenceScan {
    public const HOOK = 'mk_core/wordfence/scan';

    /** when the report last asked for a scan */
    private const STARTED = 'mk_core_wordfence_scan_started';

    /** the versions of WordPress, the plugins and the themes at the last report, and since when they are so */
    private const CHANGED = 'mk_core_site_versions';

    private const STALE = 3 * DAY_IN_SECONDS;

    private const GAP = DAY_IN_SECONDS;

    public static function register(): void {
        add_action(self::HOOK, [self::class, 'run']);
    }

    /** Bedrock's WP_ENV first – older configs don't set WP_ENVIRONMENT_TYPE (as SiteReport::environment()) */
    private static function production(): bool {
        return (defined('WP_ENV') ? (string) WP_ENV : wp_get_environment_type()) === 'production';
    }

    /**
     * When WordPress, a plugin or the theme last changed – seen at the reports: the versions now against those of the last
     * report (also what Composer put in, which WordPress' upgrader hooks never hear of).
     */
    public static function changed(): int {
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        $versions = ['wordpress' => get_bloginfo('version')];

        foreach (get_plugins() + get_mu_plugins() as $file => $plugin) {
            $versions[$file] = (string) ($plugin['Version'] ?? '');
        }

        foreach (wp_get_themes() as $slug => $theme) {
            $versions['theme:' . $slug] = (string) $theme->get('Version');
        }

        ksort($versions);
        $hash = md5((string) wp_json_encode($versions));
        $known = get_option(self::CHANGED, []);

        if (!is_array($known) || ($known['hash'] ?? '') !== $hash) {
            // the first look has nothing to compare with – it doesn't count as a change
            $known = ['hash' => $hash, 'since' => is_array($known) && isset($known['hash']) ? time() : 0];
            update_option(self::CHANGED, $known, false);
        }

        return (int) ($known['since'] ?? 0);
    }

    /** when Wordfence last finished a scan – 0: never */
    public static function lastScan(): int {
        if (!class_exists(\wfConfig::class)) {
            return 0;
        }

        $time = (int) \wfConfig::get('scanTime', 0);

        return $time ?: (int) \wfConfig::get('scanMonitorLastSuccess', 0);
    }

    /**
     * Why a scan is due now – never, stale, changed – or null.
     *
     * @param int|null $issues the problems of the last scan that nobody dealt with (Hardening::state()["scanIssues"])
     */
    public static function due(?int $issues): ?string {
        if (!class_exists(\wfScanEngine::class) || !class_exists(\wfScanner::class) || !self::production()) {
            return null;
        }

        try {
            if (\wfScanner::shared()->isRunning()) {
                return null;
            }
        } catch (\Throwable) {
            return null;
        }

        // suspended on the list – left alone
        if (get_option('mk_core_project_suspended')) {
            return null;
        }

        // every report looks at the versions – also when no scan can start now, so a change is never missed
        $changed = self::changed();
        $now = time();

        if ($now - (int) get_option(self::STARTED, 0) < self::GAP) {
            return null;
        }

        $last = self::lastScan();

        return match (true) {
            $last === 0 => 'never',
            $now - $last > self::STALE => 'stale',
            (int) $issues > 0 && $changed > $last => 'changed',
            default => null,
        };
    }

    /** from the report: a scan into WP-Cron when one is due; answers why (null – none) */
    public static function maybe(?int $issues): ?string {
        $why = self::due($issues);

        if ($why !== null && !wp_next_scheduled(self::HOOK)) {
            update_option(self::STARTED, time(), false);
            wp_schedule_single_event(time(), self::HOOK);
        }

        return $why;
    }

    /** WP-Cron: Wordfence's own start, the one of its "Start New Scan" button */
    public static function run(): void {
        if (!class_exists(\wfScanEngine::class) || !class_exists(\wfScanner::class)) {
            return;
        }

        try {
            if (!\wfScanner::shared()->isRunning()) {
                \wfScanEngine::startScan();
            }
        } catch (\Throwable) {
            // Wordfence notes a start that failed itself (lastScanCompleted) – the next report shows it
        }
    }
}
