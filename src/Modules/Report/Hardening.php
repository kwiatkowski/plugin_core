<?php

namespace MKCore\Modules\Report;

use MKCore\Contracts\Module;

/**
 * What the site checks about itself for the list's "Security" column (beyond SiteReport::hardening()), and the pingbacks
 * kept off:
 *  - scanIssues      – Wordfence's last scan: how many problems (medium severity and up) it found and nobody dealt
 *                      with (null – no Wordfence)
 *  - debugDisplay    – PHP errors shown to visitors (WP_DEBUG with WP_DEBUG_DISPLAY, or display_errors)
 *  - uploadsPhp      – a .php file put into uploads runs ("executes") or not ("blocked"); asked once a day, null – unknown
 *  - secretsInDocroot – the file with the database password lies where the browser reaches (wp-config.php in WordPress's
 *                       folder); Bedrock's .env and a wp-config.php one folder up don't
 *  - pingbacks       – pingbacks and trackbacks closed for new posts (kept so below, whatever the settings say)
 * and keeps a .htaccess in uploads that stops a .php from running there (guardUploads, once a day); e-mails sent by the
 * server's mail() get the From address as their envelope sender (SPF and DMARC pass – not in spam).
 *
 * Always on – no switch in the panel (Ustawienia ogólne), not stopped with it either; the pingbacks only by the filter
 * `mk_core/security/pingbacks` (code, for a site that really needs them).
 */
final class Hardening implements Module
{
    private const UPLOADS_GUARD = 'mk_core_uploads_guard';

    private const UPLOADS_MARKER = 'mk-core: no PHP in uploads';

    private const UPLOADS_CHECK = 'mk_core_uploads_php';

    public function id(): string
    {
        return 'hardening';
    }

    public function boot(): void
    {
        self::register();
        // e-mails sent by the server's own mail(): the envelope sender = From – else the host's own address is the
        // envelope, SPF doesn't match the site's domain, DMARC fails and Gmail puts the mail into spam
        add_action('phpmailer_init', [self::class, 'envelope'], 99);
        // a Wordfence scan started by the report when the last one says little
        WordfenceScan::register();
    }

    /** the envelope sender as the From address – only for mail() (an SMTP plugin sets its own) and only when none is set */
    public static function envelope($mailer): void {
        if ($mailer instanceof \PHPMailer\PHPMailer\PHPMailer && $mailer->Mailer === 'mail' && $mailer->Sender === '' && is_email($mailer->From)) {
            $mailer->Sender = $mailer->From;
        }
    }

    public static function register(): void {
        // pingbacks and trackbacks: closed for new posts and on the old ones (XML-RPC is off anyway – Security)
        if (apply_filters('mk_core/security/pingbacks', true)) {
            add_filter('option_default_ping_status', static fn (): string => 'closed');
            add_filter('option_default_pingback_flag', static fn (): string => '0');
            add_filter('pings_open', '__return_false', 20);
        }

        // PHP in uploads: a .htaccess there that doesn't let a .php run – checked once a day, written when missing
        add_action('init', [self::class, 'guardUploads']);
    }

    /** the rules in uploads/.htaccess (between the markers – the rest of the file stays as it is) */
    public static function guardUploads(): void {
        if (get_transient(self::UPLOADS_GUARD)) {
            return;
        }

        set_transient(self::UPLOADS_GUARD, 1, DAY_IN_SECONDS);
        $uploads = wp_upload_dir();

        if (!empty($uploads['error']) || !is_dir($uploads['basedir']) || !is_writable($uploads['basedir'])) {
            return;
        }

        $file = trailingslashit($uploads['basedir']) . '.htaccess';
        $now = is_readable($file) ? (string) file_get_contents($file) : '';

        if (str_contains($now, '# BEGIN ' . self::UPLOADS_MARKER)) {
            return;
        }

        require_once ABSPATH . 'wp-admin/includes/misc.php';

        $written = insert_with_markers($file, self::UPLOADS_MARKER, [
            '<FilesMatch "\\.(?i:php\\d*|phtml|phar|pht|phps)$">',
            '  <IfModule mod_authz_core.c>',
            '    Require all denied',
            '  </IfModule>',
            '  <IfModule !mod_authz_core.c>',
            '    Order allow,deny',
            '    Deny from all',
            '  </IfModule>',
            '</FilesMatch>',
        ]);

        // the next report asks anew whether a .php still runs there
        if ($written) {
            delete_transient(self::UPLOADS_CHECK);
        }
    }

    /** @return array{scanIssues: int|null, debugDisplay: bool, uploadsPhp: string|null, secretsInDocroot: bool, pingbacks: bool} */
    public static function state(): array {
        return [
            'scanIssues' => self::scanIssues(),
            'debugDisplay' => self::debugDisplay(),
            'uploadsPhp' => self::uploadsPhp(),
            'secretsInDocroot' => self::secretsInDocroot(),
            'pingbacks' => get_option('default_ping_status') === 'closed' && !get_option('default_pingback_flag'),
        ];
    }

    private static function scanIssues(): ?int {
        if (!class_exists(\wfIssues::class)) {
            return null;
        }

        // the problems that matter: medium severity and up (a "paths skipped" note is low – 25)
        try {
            $issues = new \wfIssues();

            if (method_exists($issues, 'getIssues')) {
                $all = $issues->getIssues(0, 500);
                $new = is_array($all['new'] ?? null) ? $all['new'] : [];

                return count(array_filter($new, static fn (mixed $issue): bool => is_array($issue) && (int) ($issue['severity'] ?? 0) >= 50));
            }

            $counts = $issues->getIssueCounts();

            return is_array($counts) ? (int) ($counts['new'] ?? 0) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private static function debugDisplay(): bool {
        $wp = defined('WP_DEBUG') && WP_DEBUG && (!defined('WP_DEBUG_DISPLAY') || WP_DEBUG_DISPLAY);
        // the command line shows errors by itself – only the site's own PHP counts
        $ini = PHP_SAPI !== 'cli' && filter_var(ini_get('display_errors'), FILTER_VALIDATE_BOOLEAN);

        return $wp || $ini;
    }

    /** a tiny .php in uploads, asked over HTTP and removed at once – the answer kept for a day */
    private static function uploadsPhp(): ?string {
        $kept = get_transient(self::UPLOADS_CHECK);

        if (is_string($kept)) {
            return $kept === 'unknown' ? null : $kept;
        }

        $uploads = wp_upload_dir();

        if (!empty($uploads['error']) || !is_writable($uploads['basedir'])) {
            return null;
        }

        $name = 'mk-php-check-' . wp_generate_password(12, false) . '.php';
        $file = trailingslashit($uploads['basedir']) . $name;

        if (@file_put_contents($file, '<?php echo "mk-php-" . (40 + 2);') === false) {
            return null;
        }

        $response = wp_remote_get(trailingslashit($uploads['baseurl']) . $name, ['timeout' => 10, 'redirection' => 0, 'sslverify' => false]);
        @unlink($file);

        if (is_wp_error($response)) {
            set_transient(self::UPLOADS_CHECK, 'unknown', HOUR_IN_SECONDS);

            return null;
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $body = (string) wp_remote_retrieve_body($response);
        $result = str_contains($body, 'mk-php-42') ? 'executes' : (in_array($code, [403, 404, 500], true) || ($code === 200 && !str_contains($body, 'mk-php-42')) ? 'blocked' : 'unknown');

        set_transient(self::UPLOADS_CHECK, $result, $result === 'unknown' ? HOUR_IN_SECONDS : DAY_IN_SECONDS);

        return $result === 'unknown' ? null : $result;
    }

    private static function secretsInDocroot(): bool {
        if (class_exists(\Roots\WPConfig\Config::class)) {
            return false;
        }

        // WordPress reads wp-config.php from its own folder (the web root) or one above it
        return is_file(untrailingslashit(ABSPATH) . '/wp-config.php');
    }
}
