<?php

namespace MKCore\Modules\Update;

use MKCore\Contracts\Module;
use MKCore\Modules\Report\SiteReport;
use MKCore\Plugin;

/**
 * Updates the site when the projects list asks (kwiatkowski.co), in the background, then sends a new report:
 *   composer  – a Bedrock project with git: git pull, composer update, the database upgrade, a commit of composer.lock
 *               and git push; the other environments get the same versions with git pull and composer install
 *   wordpress – a plain WordPress: WordPress itself, the plugins and the translations waiting for an update through
 *               WordPress's own upgraders (as in the panel), the database, the cache – after the answer has gone to the list; no
 *               process, no WP-CLI
 *
 *   POST /wp-json/projects-report/v1/update – starts it (unless it runs already); answers the state;
 *                                              ?scope=translations – only the translations (no composer update, no plugins)
 *   GET  /wp-json/projects-report/v1/update – the state: { available, reason?, state: idle|running|done|nothing|failed,
 *                                              startedAt, finishedAt, log }
 *
 * The same token as the report (SiteReport::authorized) – inert without it. The same as plugin_meden's Meden\Updater,
 * for the sites MK Core reports for (kwiatkowski.co).
 *
 * Constants (optional): CORE_PHP_CLI – the PHP binary for Composer and WP-CLI, CORE_COMPOSER – Composer (a phar),
 * CORE_WP_CLI – WP-CLI (a phar). Filter `mk_core/update/author` – [name, email] of the commit.
 *
 * Always on – no switch in the panel: whether a project may be updated (or is held) is decided in the projects list.
 */
final class SiteUpdate implements Module
{
    /** a run older than this without an end is taken as dead – a new one may start */
    private const STALE = 3600;

    public function id(): string
    {
        return 'update';
    }

    public function boot(): void
    {
        add_action('rest_api_init', [$this, 'routes']);
    }

    /** the report module – its token guards these routes, it sends the new report */
    private static function report(): ?SiteReport
    {
        $report = Plugin::instance()->module('report');

        return $report instanceof SiteReport ? $report : null;
    }

    public function routes(): void
    {
        $report = self::report();

        if ($report === null) {
            return;
        }

        register_rest_route('projects-report/v1', '/update', [
            [
                'methods' => 'GET',
                'callback' => static fn (): array => self::state(),
                'permission_callback' => [$report, 'authorized'],
            ],
            [
                'methods' => 'POST',
                'callback' => static fn (\WP_REST_Request $request): array|\WP_Error => self::start($request->get_param('scope') === 'translations' ? 'translations' : 'all'),
                'permission_callback' => [$report, 'authorized'],
            ],
        ]);
    }

    /**
     * For the settings page: the mode, why it can't run (null – it can) and the tools it found.
     *
     * @return array{mode: string, unavailable: ?string, php: ?string, composer: ?string, wpCli: ?string}
     */
    public static function diagnostics(): array
    {
        $root = self::root();

        return [
            'mode' => self::mode(),
            'unavailable' => self::unavailable(),
            'php' => self::php(),
            'composer' => $root !== null ? self::composer($root) : null,
            'wpCli' => self::wpCli(),
        ];
    }

    /** composer – Bedrock with git; wordpress – the rest (the plugins through WP-CLI) */
    private static function mode(): string
    {
        return class_exists(\Roots\WPConfig\Config::class) ? 'composer' : 'wordpress';
    }

    /** Why the site can't update itself, or null when it can. */
    private static function unavailable(): ?string
    {
        $root = self::root();
        $composer = self::mode() === 'composer';

        return match (true) {
            !wp_is_writable(dirname(self::dir())) => 'Katalog tymczasowy nie jest zapisywalny.',
            !$composer && !wp_is_writable(WP_PLUGIN_DIR) => 'Katalog wtyczek nie jest zapisywalny.',
            !$composer => null,
            $root === null => 'Brak repozytorium git z composer.json w katalogu projektu.',
            !function_exists('proc_open') => 'PHP nie może uruchomić procesu (proc_open wyłączone).',
            self::php() === null => 'Nie znaleziono PHP CLI (stała CORE_PHP_CLI).',
            self::composer((string) $root) === null => 'Nie znaleziono Composera (stała CORE_COMPOSER).',
            default => null,
        };
    }

    /** Bedrock's root: the directory with .git and composer.json over web/wp */
    private static function root(): ?string
    {
        $dir = dirname(ABSPATH, 2);

        return is_dir("$dir/.git") && is_file("$dir/composer.json") ? $dir : null;
    }

    private static function php(): ?string
    {
        $candidates = [
            defined('CORE_PHP_CLI') ? (string) CORE_PHP_CLI : '',
            PHP_BINDIR . '/php',
            (string) preg_replace('#/sbin/php-fpm[^/]*$#', '/bin/php', PHP_BINARY),
            '/usr/local/bin/php',
            '/usr/bin/php',
        ];

        foreach ($candidates as $php) {
            if ($php !== '' && @is_executable($php) && !str_contains(basename($php), 'fpm')) {
                return $php;
            }
        }

        return null;
    }

    /** a phar run with php(): composer.phar in the project (as the repository keeps it), else the system's */
    private static function composer(string $root): ?string
    {
        foreach ([defined('CORE_COMPOSER') ? (string) CORE_COMPOSER : '', "$root/composer.phar", '/usr/local/bin/composer', '/usr/bin/composer'] as $composer) {
            if ($composer !== '' && @is_file($composer)) {
                return $composer;
            }
        }

        return null;
    }

    private static function wpCli(): ?string
    {
        foreach ([defined('CORE_WP_CLI') ? (string) CORE_WP_CLI : '', '/usr/local/bin/wp', '/usr/bin/wp'] as $wp) {
            if ($wp !== '' && @is_file($wp)) {
                return $wp;
            }
        }

        return null;
    }

    /** where the run keeps its script, log and exit code – outside the web root */
    private static function dir(): string
    {
        return rtrim(sys_get_temp_dir(), '/') . '/mk-core-update-' . substr(md5(ABSPATH), 0, 12);
    }

    /** the user's home – Composer's cache and the git SSH key; PHP-FPM may run without $HOME */
    private static function home(): string
    {
        if (function_exists('posix_getpwuid') && function_exists('posix_geteuid')) {
            $user = posix_getpwuid(posix_geteuid());

            if (!empty($user['dir'])) {
                return (string) $user['dir'];
            }
        }

        return getenv('HOME') ?: (preg_match('#^(/home/[^/]+)#', ABSPATH, $match) ? $match[1] : '/tmp');
    }

    /** @return array<string, mixed> */
    public static function state(): array
    {
        $reason = self::unavailable();
        $dir = self::dir();
        $meta = is_readable("$dir/state.json") ? (array) json_decode((string) file_get_contents("$dir/state.json"), true) : [];
        $exit = is_readable("$dir/exit") ? trim((string) file_get_contents("$dir/exit")) : null;
        $started = (int) ($meta['started'] ?? 0);

        $state = match (true) {
            $started === 0 => 'idle',
            $exit === null && time() - $started < self::STALE => 'running',
            $exit === null => 'failed',
            $exit === '0' => is_readable("$dir/log") && str_contains((string) file_get_contents("$dir/log"), '== Bez zmian') ? 'nothing' : 'done',
            default => 'failed',
        };

        $log = is_readable("$dir/log") ? (string) file_get_contents("$dir/log") : '';

        return [
            'available' => $reason === null,
            'mode' => self::mode(),
            'reason' => $reason,
            'state' => $state,
            'scope' => (string) ($meta['scope'] ?? 'all'),
            'startedAt' => $started ? gmdate(DATE_ATOM, $started) : null,
            'finishedAt' => $exit !== null && is_readable("$dir/exit") ? gmdate(DATE_ATOM, (int) filemtime("$dir/exit")) : null,
            // the end of it – Composer is chatty
            'log' => implode("\n", array_slice(preg_split('/\R/', trim($log)) ?: [], -60)),
        ];
    }

    public static function start(string $scope = 'all'): array|\WP_Error
    {
        $reason = self::unavailable();

        if ($reason !== null) {
            return new \WP_Error('mk_core_update_unavailable', $reason, ['status' => 409]);
        }

        if (self::state()['state'] === 'running') {
            return self::state();
        }

        $dir = self::dir();
        wp_mkdir_p($dir);
        @unlink("$dir/exit");
        file_put_contents("$dir/log", '');
        file_put_contents("$dir/state.json", (string) wp_json_encode(['started' => time(), 'scope' => $scope]));

        if (self::mode() === 'wordpress') {
            // the answer goes to the list first, the upgrade runs after it (PHP's shutdown, the connection closed)
            register_shutdown_function([self::class, 'upgradePlugins'], $dir, $scope);

            return self::state();
        }

        $root = (string) self::root();
        file_put_contents("$dir/run.sh", self::script($root, $dir, $scope));

        $process = proc_open(
            ['/bin/sh', '-c', 'nohup /bin/sh ' . escapeshellarg("$dir/run.sh") . ' > /dev/null 2>&1 &'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            $root,
            // a clean environment: PHP-FPM's has this request's (and Bedrock's putenv'd .env) in it – WP-CLI would read
            // those instead of the project's .env and fail to reach the database
            ['HOME' => self::home(), 'PATH' => dirname((string) self::php()) . ':/usr/local/bin:/usr/bin:/bin', 'LANG' => 'C.UTF-8'],
        );

        if (!is_resource($process)) {
            return new \WP_Error('mk_core_update_failed', 'Nie udało się uruchomić aktualizacji.', ['status' => 500]);
        }

        proc_close($process);

        return self::state();
    }

    /**
     * The run: the steps one after another, its output in the log, the exit code in `exit` (0 – done). As www_update
     * (envdev, bedrock-update.sh): composer update, then WordPress – the database, the translations of every site
     * language, the cache – and a commit of every file the two changed (composer.lock, tracked translations …).
     * Uncommitted changes on production stop it before anything happens – they would go into that commit.
     */
    private static function script(string $root, string $dir, string $scope = 'all'): string
    {
        $php = escapeshellarg((string) self::php()) . ' -d memory_limit=512M';
        $composer = $php . ' ' . escapeshellarg((string) self::composer($root));
        $wp = self::wpCli();
        [$name, $email] = (array) apply_filters('mk_core/update/author', ['Lista projektów', 'projekty@kwiatkowski.co']);
        $translationsOnly = $scope === 'translations';
        $message = ($translationsOnly ? 'Tłumaczenia ' : 'Aktualizacja ') . wp_date('Y.m.d') . ' (z listy projektów)';
        $composerStep = $translationsOnly
            ? 'echo "== composer update – pominięty (tylko tłumaczenia)"'
            : "echo \"== composer update\"\n  $composer update --no-dev --no-progress || return 1";
        $q = static fn (string $value): string => escapeshellarg($value);

        $wpRun = $wp === null ? 'wp_run() { return 127; }' : "wp_run() { $php -d display_errors=stderr {$q($wp)} --path=web/wp \"\$@\"; }";

        return <<<SH
#!/bin/sh
export HOME={$q(self::home())}
export PATH={$q(dirname((string) self::php()))}:/usr/local/bin:/usr/bin:/bin
export COMPOSER_MEMORY_LIMIT=-1 COMPOSER_NO_INTERACTION=1 GIT_TERMINAL_PROMPT=0
export GIT_SSH_COMMAND="ssh -o BatchMode=yes"
cd {$q($root)} || { echo 1 > {$q("$dir/exit")}; exit 1; }
$wpRun

wordpress() {
  # WordPress has to answer (the database) – otherwise nothing below would happen, and the run would say "no changes"
  wp_run core is-installed > /dev/null || { echo "== WordPress nie odpowiada (baza danych) – przerwane"; return 1; }
  if wp_run core is-installed --network > /dev/null 2>&1; then wp_run core update-db --network; else wp_run core update-db; fi
  langs=\$(wp_run language core list --fields=language,status --format=csv | awk -F, '\$2 == "active" || \$2 == "installed" { print \$1 }' | grep -v '^en_US\$')
  for l in \$langs; do
    wp_run language core install "\$l" > /dev/null 2>&1
    wp_run language plugin install --all "\$l" > /dev/null 2>&1
    wp_run language theme install --all "\$l" > /dev/null 2>&1
  done
  wp_run language core update > /dev/null 2>&1
  wp_run language plugin update --all > /dev/null 2>&1
  wp_run language theme update --all > /dev/null 2>&1
  # what WordPress itself still offers – WP-CLI goes by the plugins' own slugs, so a pack under another one
  # (wp-mail-smtp for wp-mail-smtp-pro) is left; "Update translations" in the panel takes it, so does this
  wp_run eval 'require_once ABSPATH . "wp-admin/includes/class-wp-upgrader.php"; wp_clean_update_cache(); wp_version_check(); wp_update_plugins(); wp_update_themes(); \$packs = wp_get_translation_updates(); if (\$packs) { (new Language_Pack_Upgrader(new Automatic_Upgrader_Skin()))->bulk_upgrade(\$packs); } echo "tłumaczenia z WordPressa: " . count(\$packs) . ", pozostało: " . count(wp_get_translation_updates()) . PHP_EOL;' 2> /dev/null
  wp_run cache flush > /dev/null 2>&1
  echo "języki: \${langs:-tylko en_US}"
}

run() {
  if [ -n "\$(git status --porcelain --untracked-files=no)" ]; then
    echo "== Na produkcji są niezacommitowane zmiany – najpierw je zacommituj albo odrzuć:"
    git status --short --untracked-files=no
    return 1
  fi

  # the files that lay there before, in a file – a site with thousands of them is too long for one argument
  git ls-files --others --exclude-standard | sort > {$q("$dir/untracked")}

  echo "== git pull"
  git pull --ff-only || return 1

  $composerStep

  echo "== WordPress: baza, tłumaczenia, cache"
  wordpress || return 1

  # new files the update brought (tracked translations …) – not the ones that lay there before
  added=\$(git ls-files --others --exclude-standard | sort | comm -13 {$q("$dir/untracked")} -)

  if git diff --quiet && [ -z "\$added" ]; then
    # translations outside the repository (.gitignore) change nothing in it – the run itself went fine
    echo "== Repozytorium bez zmian – nic do commita"
  else
    echo "== Zmienione pliki"
    git status --short --untracked-files=no
    [ -n "\$added" ] && echo "\$added" | sed 's/^/?? /'

    echo "== Commit i push"
    git add -u || return 1
    [ -n "\$added" ] && { echo "\$added" | while IFS= read -r f; do git add -- "\$f"; done; }
    git -c user.name={$q((string) $name)} -c user.email={$q((string) $email)} commit -m {$q($message)} || return 1
    git push || return 1
  fi

  echo "== Raport dla listy projektów"
  wp_run projects-report > /dev/null 2>&1 || true
  echo "== Gotowe"
}

run >> {$q("$dir/log")} 2>&1
echo \$? > {$q("$dir/exit")}

SH;
    }

    /**
     * A plain WordPress: the plugins waiting for an update through WordPress's upgrader (as "Update" in the panel),
     * then a new report. Runs at PHP's shutdown, after the list got its answer; the log and the exit code as the
     * Composer run leaves them.
     */
    public static function upgradePlugins(string $dir, string $scope = 'all'): void
    {
        // the REST answer still sits in the output buffers – out with it, then close the connection
        while (ob_get_level() > 0) {
            ob_end_flush();
        }

        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } elseif (function_exists('litespeed_finish_request')) {
            litespeed_finish_request();
        }

        ignore_user_abort(true);
        @set_time_limit(0);

        $log = static fn (string $line) => file_put_contents("$dir/log", $line . "\n", FILE_APPEND);
        $code = 1;

        try {
            require_once ABSPATH . 'wp-admin/includes/file.php';
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
            require_once ABSPATH . 'wp-admin/includes/misc.php';
            require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
            require_once ABSPATH . 'wp-admin/includes/translation-install.php';
            require_once ABSPATH . 'wp-admin/includes/update.php';

            // WordPress itself first, as "Update now" in the panel – the plugins' updates may need the new one
            $core = null;

            if ($scope !== 'translations') {
                wp_version_check([], true);
                $offer = get_preferred_from_update_core();
                $core = is_object($offer) && ($offer->response ?? '') === 'upgrade' ? $offer : null;
            }

            if ($core) {
                $log(sprintf('== WordPress %s → %s', get_bloginfo('version'), $core->current));
                $result = (new \Core_Upgrader(new \Automatic_Upgrader_Skin()))->upgrade($core);

                if (is_wp_error($result)) {
                    throw new \RuntimeException('WordPress: ' . $result->get_error_message());
                }

                // the new version's numbers – the database check below and the report go by them
                include ABSPATH . WPINC . '/version.php';
                $GLOBALS['wp_version'] = $wp_version;
                $GLOBALS['wp_db_version'] = $wp_db_version;
                $log('WordPress: OK');
            }

            $log($scope === 'translations' ? '== Wtyczki – pominięte (tylko tłumaczenia)' : '== Wtyczki');
            wp_update_plugins();
            $waiting = $scope === 'translations' ? [] : (array) (get_site_transient('update_plugins')->response ?? []);
            $plugins = get_plugins();

            $missing = self::missingTranslations();
            $translations = wp_get_translation_updates();

            if (!$core && !$waiting && !$translations && !$missing) {
                $log('== Bez zmian – wszystko aktualne');
            }

            if ($waiting) {
                $skin = new \Automatic_Upgrader_Skin();
                $results = (new \Plugin_Upgrader($skin))->bulk_upgrade(array_keys($waiting));
                $failed = 0;

                foreach ((array) $results as $file => $result) {
                    $name = $plugins[$file]['Name'] ?? $file;
                    $from = $plugins[$file]['Version'] ?? '?';
                    $to = $waiting[$file]->new_version ?? '?';
                    $ok = $result && !is_wp_error($result);
                    $failed += $ok ? 0 : 1;
                    $log(sprintf('%s %s → %s: %s', $name, $from, $to, $ok ? 'OK' : 'błąd' . (is_wp_error($result) ? ' – ' . $result->get_error_message() : '')));
                }

                foreach ($skin->get_upgrade_messages() as $message) {
                    $log('   ' . wp_strip_all_tags((string) $message));
                }

                if ($failed) {
                    throw new \RuntimeException("Nie udało się zaktualizować: $failed");
                }
            }

            // as `wp language … install --all` and "Update translations" in the panel: the missing packs, then the newer ones
            if ($missing) {
                $log('== Tłumaczenia – brakujące: ' . implode(', ', array_map(static fn (object $pack): string => "$pack->slug ($pack->language)", $missing)));
                (new \Language_Pack_Upgrader(new \Automatic_Upgrader_Skin()))->bulk_upgrade($missing);
                wp_clean_update_cache();
                wp_update_plugins();
                wp_update_themes();
                $translations = wp_get_translation_updates();
            }

            if ($translations) {
                $log('== Tłumaczenia – nowsze: ' . count($translations));
                (new \Language_Pack_Upgrader(new \Automatic_Upgrader_Skin()))->bulk_upgrade($translations);
            }

            $log('== Baza danych i cache');
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';

            if ((int) get_option('db_version') !== (int) $GLOBALS['wp_db_version']) {
                wp_upgrade();
            }

            wp_cache_flush();

            $log('== Raport dla listy projektów');
            self::report()?->send();
            $log('== Gotowe');
            $code = 0;
        } catch (\Throwable $error) {
            $log('== Błąd: ' . $error->getMessage());
        }

        file_put_contents("$dir/exit", (string) $code);
    }

    /**
     * The translation packs wordpress.org has, but the site doesn't – core, every plugin and theme in every language the
     * site uses (its locale and the installed ones, without en_US). What `wp language core|plugin|theme install --all`
     * would add; a plugin from outside wordpress.org has none and is skipped.
     *
     * @return object[] packs for Language_Pack_Upgrader: type, slug, language, version, package
     */
    private static function missingTranslations(): array
    {
        $locales = array_values(array_diff(array_unique([get_locale(), ...get_available_languages()]), ['en_US']));
        $packs = [];

        foreach ($locales as $locale) {
            if (!in_array($locale, get_available_languages(), true)) {
                wp_download_language_pack($locale);
            }
        }

        $items = [];

        foreach (get_plugins() as $file => $plugin) {
            $slug = str_contains($file, '/') ? dirname($file) : basename($file, '.php');
            $items[] = ['plugins', 'plugin', $slug, (string) ($plugin['Version'] ?? '')];
        }

        foreach (wp_get_themes() as $theme) {
            $items[] = ['themes', 'theme', $theme->get_stylesheet(), (string) $theme->get('Version')];
        }

        $installed = ['plugins' => wp_get_installed_translations('plugins'), 'themes' => wp_get_installed_translations('themes')];

        foreach ($items as [$group, $type, $slug, $version]) {
            $wanted = array_filter($locales, static fn (string $locale): bool => !isset($installed[$group][$slug][$locale]));

            if (!$wanted) {
                continue;
            }

            $api = translations_api($group, ['slug' => $slug, 'version' => $version]);

            foreach (is_wp_error($api) ? [] : (array) ($api['translations'] ?? []) as $translation) {
                if (in_array($translation['language'] ?? '', $wanted, true)) {
                    $packs[] = (object) [
                        'type' => $type,
                        'slug' => $slug,
                        'language' => $translation['language'],
                        'version' => $translation['version'] ?? $version,
                        'package' => $translation['package'],
                        'autoupdate' => true,
                    ];
                }
            }
        }

        return $packs;
    }
}
