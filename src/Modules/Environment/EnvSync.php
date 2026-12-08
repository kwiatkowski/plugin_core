<?php

namespace Core\Modules\Environment;

/**
 * „↓ importuj” / „↑ eksportuj” in the environment menu – the database and the uploads between the environments. Never to
 * production – here, in panel-sync.sh and in the stage's runner.
 *
 *  - the local copy: production → local, stage → local, local → stage, run by the host's bedrock-sync.sh (srv-local:
 *    panel-sync.sh, the systemd service www-panel-sync) – the scripts and the SSH keys are there. The panel writes
 *    <project>/.sync/request.json, the service runs it;
 *  - stage: production → stage, when production lives on the same server and account (hostido: public_html and
 *    public_html/stage) – found through wp-cli.yml's @production path. The panel starts the run itself (proc_open, as
 *    the updates): WP-CLI's db export / import / search-replace and rsync, as bedrock-sync.sh does. Before the import
 *    the stage's database goes to ~/backup-sync/<stage host>/ (the last 5, outside the web root) and comes back when
 *    the import fails.
 *
 * Either writes .sync/job.json (the state) and job.log (the steps, „⋯ …” before a step, „✓ …” after it). The progress is
 * read without the session – after a sync to this copy everyone here is logged out – by the token given with the request.
 */
final class EnvSync
{
    /** the directions offered on the local copy: the environment of the row → [from, to] in bedrock-sync.sh's names */
    public const DIRECTIONS = [
        'production' => ['pull' => ['prod', 'local']],
        'staging'    => ['pull' => ['stage', 'local'], 'push' => ['local', 'stage']],
    ];

    /** the plugins switched off on stage after the import (as bedrock-sync.sh's DEV_DEACTIVATE) – no real mail, no WAF */
    private const DEV_DEACTIVATE = ['wp-mail-smtp', 'wp-mail-smtp-pro', 'wordfence', 'mainwp-child'];

    /** the stage's database copies kept in ~/backup-sync/<host>/ */
    private const BACKUPS = 5;

    /** this copy in bedrock-sync.sh's names: local (the development copy), stage – or '' (production: no sync) */
    public static function here(): string
    {
        $env = defined('WP_ENV') ? (string) WP_ENV : '';

        return ['development' => 'local', 'local' => 'local', 'staging' => 'stage', 'stage' => 'stage'][$env] ?? '';
    }

    /** a job without a new line for so long – the service has stopped; shown as broken */
    private const STALE = 900;

    /** the project's root (Bedrock: web/app → ../..) */
    private static function root(): string
    {
        return dirname(WP_CONTENT_DIR, 2);
    }

    private static function dir(): string
    {
        return self::root() . '/.sync';
    }

    /**
     * the local copy: the service has made .sync/ (panel-sync.sh --watch); stage: production on this server, PHP CLI and
     * WP-CLI to run with – .sync/ made here (closed to the browser)
     */
    public static function available(): bool
    {
        if (self::here() === 'stage') {
            if (self::source() === null || !function_exists('proc_open') || \Core\Modules\Update\SiteUpdate::php() === null || \Core\Modules\Update\SiteUpdate::wpCli() === null) {
                return false;
            }

            if (!is_dir(self::dir()) && !wp_mkdir_p(self::dir())) {
                return false;
            }

            if (!file_exists(self::dir() . '/.htaccess')) {
                @file_put_contents(self::dir() . '/.htaccess', "Require all denied\nDeny from all\n");
            }
        }

        return is_dir(self::dir()) && is_writable(self::dir());
    }

    /**
     * production's root on this server – for stage: wp-cli.yml's @production (or @prod) path, relative to the home
     * directory (as the ssh alias has it) or absolute; it has to be another Bedrock project with WP_ENV production
     */
    public static function source(): ?string
    {
        $file = self::root() . '/wp-cli.yml';
        $yml = is_readable($file) ? (string) file_get_contents($file) : '';

        if (!preg_match('/^@(?:production|prod):\s*\n((?:[ \t]+.*\n?)*)/mi', $yml, $alias) || !preg_match('/^\s+path:\s*[\'"]?([^\s\'"#]+)/m', $alias[1], $path)) {
            return null;
        }

        $path = (string) preg_replace('#/web/wp/?$#', '', rtrim($path[1], '/'));
        $root = realpath(str_starts_with($path, '/') ? $path : rtrim(\Core\Modules\Update\SiteUpdate::home(), '/') . '/' . $path);

        if (!$root || $root === realpath(self::root()) || !is_file("$root/.env") || !is_dir("$root/web/wp")) {
            return null;
        }

        return in_array(strtolower(self::envValue("$root/.env", 'WP_ENV')), ['production', 'prod', ''], true) ? $root : null;
    }

    /** a value of a .env file (KEY='value', KEY="value" or KEY=value) – '' when not there */
    private static function envValue(string $file, string $key): string
    {
        $text = is_readable($file) ? (string) file_get_contents($file) : '';

        return preg_match('/^\s*(?:export\s+)?' . preg_quote($key, '/') . '\s*=\s*(?:\'([^\']*)\'|"([^"]*)"|([^\s#]*))/m', $text, $m)
            ? (string) ($m[1] !== '' ? $m[1] : (($m[2] ?? '') !== '' ? $m[2] : ($m[3] ?? '')))
            : '';
    }

    /**
     * the directions this project has: wp-cli.yml's aliases with ssh (@production / @prod, @stage / @staging)
     *
     * @return array<string, array<string, array{0: string, 1: string}>> env → [pull|push → [from, to]]
     */
    public static function directions(): array
    {
        if (self::here() === 'stage') {
            return self::source() !== null ? ['production' => ['pull' => ['prod', 'stage']]] : [];
        }

        if (self::here() !== 'local') {
            return [];
        }

        $file = self::root() . '/wp-cli.yml';
        $yml = is_readable($file) ? (string) file_get_contents($file) : '';
        $has = [];

        if (preg_match_all('/^@([A-Za-z0-9_-]+):\s*\n((?:[ \t]+.*\n?)*)/m', $yml, $found, PREG_SET_ORDER)) {
            foreach ($found as $alias) {
                if (preg_match('/^\s+ssh:\s*\S/m', $alias[2])) {
                    $has[['production' => 'prod', 'prod' => 'prod', 'staging' => 'stage', 'stage' => 'stage'][strtolower($alias[1])] ?? ''] = true;
                }
            }
        }

        $list = [];

        foreach (self::DIRECTIONS as $env => $ways) {
            foreach ($ways as $way => $pair) {
                $remote = $pair[0] === 'local' ? $pair[1] : $pair[0];

                if (!empty($has[$remote]) && $pair[1] !== 'prod') {
                    $list[$env][$way] = $pair;
                }
            }
        }

        return $list;
    }

    /** @return array<string, mixed>|null job.json */
    private static function job(): ?array
    {
        $file = self::dir() . '/job.json';
        $job = is_readable($file) ? json_decode((string) file_get_contents($file), true) : null;

        return is_array($job) ? $job : null;
    }

    /** a job being run – or waiting for the service */
    public static function busy(): bool
    {
        $job = self::job();

        return file_exists(self::dir() . '/request.json')
            || ($job && ($job['state'] ?? '') === 'running' && !self::stale());
    }

    private static function stale(): bool
    {
        $log = self::dir() . '/job.log';

        return !file_exists($log) || time() - (int) filemtime($log) > self::STALE;
    }

    /** the running job for the page (its token, so the menu shows the progress again) – null when none */
    public static function running(): ?array
    {
        $job = self::job();

        if (file_exists(self::dir() . '/request.json')) {
            $request = json_decode((string) file_get_contents(self::dir() . '/request.json'), true);

            return is_array($request) ? ['from' => $request['from'] ?? '', 'to' => $request['to'] ?? '', 'token' => $request['token'] ?? ''] : null;
        }

        if ($job && ($job['state'] ?? '') === 'running' && !self::stale()) {
            return ['from' => $job['from'], 'to' => $job['to'], 'token' => $job['token']];
        }

        return null;
    }

    /** the request for the service: [from, to] of an offered direction, what (db, uploads) → the token, or an error */
    public static function start(string $env, string $way, array $only): array
    {
        $pair = self::directions()[$env][$way] ?? null;
        $only = array_values(array_intersect(['db', 'uploads'], $only));

        if (!$pair || $pair[1] === 'prod') {
            return ['error' => __('Takiej synchronizacji tu nie ma.', 'core')];
        }

        if (!$only) {
            return ['error' => __('Zaznacz bazę albo pliki.', 'core')];
        }

        if (self::busy()) {
            return ['error' => __('Synchronizacja już trwa – poczekaj na jej koniec.', 'core')];
        }

        if (self::here() === 'stage') {
            return self::run($pair, $only);
        }

        $request = [
            'id'    => wp_generate_password(16, false, false),
            'token' => wp_generate_password(32, false, false),
            'from'  => $pair[0],
            'to'    => $pair[1],
            'only'  => $only,
            'user'  => wp_get_current_user()->user_login,
            'time'  => time(),
        ];

        // atomically: the service never reads half a file
        $tmp = self::dir() . '/request.tmp';

        if (file_put_contents($tmp, (string) wp_json_encode($request)) === false || !rename($tmp, self::dir() . '/request.json')) {
            return ['error' => __('Nie mogę zapisać zlecenia w .sync/.', 'core')];
        }

        return ['token' => $request['token']];
    }

    /** stage: production → stage started here, in the background (the answer goes back at once) */
    private static function run(array $pair, array $only): array
    {
        $source = self::source();
        $root = (string) realpath(self::root());
        $sync = self::dir();
        $php = \Core\Modules\Update\SiteUpdate::php();
        $wp = \Core\Modules\Update\SiteUpdate::wpCli();
        $from = rtrim(self::envValue("$source/.env", 'WP_HOME'), '/');
        $to = rtrim((string) (defined('WP_HOME') ? WP_HOME : home_url()), '/');

        if ($source === null || $php === null || $wp === null || $pair !== ['prod', 'stage']) {
            return ['error' => __('Takiej synchronizacji tu nie ma.', 'core')];
        }

        if (in_array('db', $only, true)) {
            if ($from === '' || $to === '' || $from === $to) {
                return ['error' => __('Brak WP_HOME w .env produkcji albo tej kopii – nie wiem, jakie adresy podmienić.', 'core')];
            }

            if ((self::envValue("$source/.env", 'DB_PREFIX') ?: 'wp_') !== (self::envValue("$root/.env", 'DB_PREFIX') ?: 'wp_')) {
                return ['error' => __('Różne prefiksy tabel (DB_PREFIX) na produkcji i tutaj.', 'core')];
            }

            if (self::envValue("$source/.env", 'DB_NAME') === self::envValue("$root/.env", 'DB_NAME')) {
                return ['error' => __('Produkcja i ta kopia mają tę samą bazę (DB_NAME) – przerwane.', 'core')];
            }
        }

        $job = [
            'id'       => wp_generate_password(16, false, false),
            'token'    => wp_generate_password(32, false, false),
            'from'     => 'prod',
            'to'       => 'stage',
            'only'     => $only,
            'state'    => 'running',
            'started'  => time(),
            'finished' => 0,
            'code'     => null,
        ];

        file_put_contents("$sync/job.log", '');
        file_put_contents("$sync/job.json", (string) wp_json_encode($job));
        file_put_contents("$sync/run.sh", self::script($source, $root, $sync, $php, $wp, $from, $to, $only, $job));

        $home = \Core\Modules\Update\SiteUpdate::home();
        $process = proc_open(
            ['/bin/sh', '-c', 'nohup /bin/sh ' . escapeshellarg("$sync/run.sh") . ' > /dev/null 2>&1 &'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            $root,
            // a clean environment – this request's (and the putenv'd .env) would point WP-CLI at the wrong database
            ['HOME' => $home, 'PATH' => dirname($php) . ':/usr/local/bin:/usr/bin:/bin', 'LANG' => 'C.UTF-8'],
        );

        if (!is_resource($process)) {
            $job['state'] = 'error';
            file_put_contents("$sync/job.json", (string) wp_json_encode($job));

            return ['error' => __('Nie udało się uruchomić synchronizacji (proc_open).', 'core')];
        }

        proc_close($process);

        return ['token' => $job['token']];
    }

    /** the stage's run as a shell script – the steps and their lines as bedrock-sync.sh's, for status() */
    private static function script(string $source, string $root, string $sync, string $php, string $wp, string $from, string $to, array $only, array $job): string
    {
        $q = static fn (string $value): string => escapeshellarg($value);
        $host = (string) wp_parse_url($to, PHP_URL_HOST) ?: 'stage';
        $backups = rtrim(\Core\Modules\Update\SiteUpdate::home(), '/') . '/backup-sync/' . sanitize_file_name($host);
        $db = in_array('db', $only, true) ? 1 : 0;
        $uploads = in_array('uploads', $only, true) ? 1 : 0;
        $onlyJson = implode(',', array_map(static fn (string $item): string => '"' . $item . '"', $only));
        $deactivate = implode(' ', self::DEV_DEACTIVATE);
        $keep = self::BACKUPS + 1;
        $fromEscaped = str_replace('/', '\\/', $from);
        $toEscaped = str_replace('/', '\\/', $to);
        $recaptcha = '$o = get_option("wpcf7"); if (is_array($o) && isset($o["recaptcha"])) { unset($o["recaptcha"]); update_option("wpcf7", $o); echo "recaptcha"; }';
        $payu = 'global $wpdb; foreach ($wpdb->get_col("SELECT option_name FROM $wpdb->options WHERE option_name LIKE \'woocommerce\\_payu%\\_settings\'") as $n) { $o = get_option($n); if (is_array($o) && ($o["sandbox"] ?? "") !== "yes") { $o["sandbox"] = "yes"; update_option($n, $o); echo "payu"; } }';
        $sessions = 'global $wpdb; $wpdb->query("DELETE FROM {$wpdb->usermeta} WHERE meta_key = \'session_tokens\'");';

        return <<<SH
#!/bin/sh
# production → stage, started from the environment menu (_Core EnvSync) – the steps in job.log, the state in job.json
umask 022
SRC={$q($source)}
DST={$q($root)}
SYNC={$q($sync)}
BK={$q($backups)}
LOG="\$SYNC/job.log"
ERR="\$SYNC/error.log"
DUMP="\$BK/.production-\$\$.sql"
: > "\$ERR"

wp_at() { (cd "\$1" && shift && {$q($php)} -d display_errors=stderr -d "error_reporting=E_ALL & ~E_DEPRECATED" -d memory_limit=512M {$q($wp)} --path=web/wp "\$@") 2>> "\$ERR"; }
say() { printf '%s' "\$*" >> "\$LOG"; echo >> "\$LOG"; }
job() {
  printf '{"id":"%s","token":"%s","from":"prod","to":"stage","only":[%s],"state":"%s","started":%s,"finished":%s,"code":%s}' \
    {$q($job['id'])} {$q($job['token'])} {$q($onlyJson)} "\$1" {$job['started']} "\$(date +%s)" "\$2" > "\$SYNC/job.json.tmp" \
    && mv -f "\$SYNC/job.json.tmp" "\$SYNC/job.json"
}
die() { say "✗ \$*"; tail -n 5 "\$ERR" | sed 's/^/✗ /' >> "\$LOG"; rm -f "\$DUMP"; job error 1; exit 1; }
trap 'rm -f "\$DUMP"' EXIT

if [ {$db} = 1 ]; then
  say "⋯ Kopia bazy STAGING…"
  mkdir -p "\$BK" || die "Nie mogę utworzyć \$BK."
  BACKUP="\$BK/\$(date +%Y-%m-%d_%H%M%S)_staging.sql.gz"
  wp_at "\$DST" db export - --single-transaction --quick | gzip > "\$BACKUP"
  chmod 600 "\$BACKUP"
  gunzip -c "\$BACKUP" 2> /dev/null | tail -n 1 | grep -q 'Dump completed' || { rm -f "\$BACKUP"; die "Nie udało się zrobić kopii bazy STAGING – nic nie zmieniłem."; }
  ls -1t "\$BK"/*_staging.sql.gz 2> /dev/null | tail -n +{$keep} | while read -r old; do rm -f "\$old"; done
  say "✓ Kopia celu  ~/backup-sync/{$host}/\$(basename "\$BACKUP") · \$(du -h "\$BACKUP" | cut -f1)"

  say "⋯ Eksport z PRODUCTION…"
  wp_at "\$SRC" db export "\$DUMP" --single-transaction --quick > /dev/null || die "Eksport nie powiódł się – nic nie zmieniłem."
  sed -i '1{/enable the sandbox mode/d}' "\$DUMP"
  tail -n 1 "\$DUMP" | grep -q 'Dump completed' || die "Zrzut bazy produkcji jest niepełny – nic nie zmieniłem."
  say "✓ Eksport  \$(du -h "\$DUMP" | cut -f1)"

  say "⋯ Import do STAGING…"
  if ! { wp_at "\$DST" db reset --yes > /dev/null && wp_at "\$DST" db import "\$DUMP" > /dev/null; }; then
    say "! Import nie powiódł się – przywracam poprzednią bazę"
    if gunzip -c "\$BACKUP" | wp_at "\$DST" db import - > /dev/null; then
      die "Baza STAGING wróciła do stanu sprzed synchronizacji."
    fi
    die "Baza STAGING może być niekompletna – kopia: \$BACKUP"
  fi
  rm -f "\$DUMP"
  say "✓ Import"

  # right after the import: the next WP-CLI call may run WP-Cron with production's settings
  say "⋯ Ustawienia deweloperskie…"
  off=''
  for plugin in {$deactivate}; do
    if wp_at "\$DST" plugin is-active "\$plugin" --skip-plugins --skip-themes > /dev/null 2>&1; then
      wp_at "\$DST" plugin deactivate "\$plugin" --skip-plugins --skip-themes > /dev/null && off="\$off \$plugin"
    fi
  done
  dev=\$(wp_at "\$DST" eval {$q($recaptcha)} --skip-plugins --skip-themes)
  dev="\$dev\$(wp_at "\$DST" eval {$q($payu)} --skip-plugins --skip-themes)"
  note=''
  [ -n "\$off" ] && note="wyłączone:\$off"
  case "\$dev" in *recaptcha*) note="\${note:+\$note · }bez reCAPTCHA w CF7" ;; esac
  case "\$dev" in *payu*) note="\${note:+\$note · }PayU w sandbox" ;; esac
  say "✓ Dev  \${note:-bez zmian}"

  say "⋯ Podmieniam adresy…"
  total=0
  prefix=\$(wp_at "\$DST" db prefix 2> /dev/null || echo wp_)
  stored=\$(wp_at "\$DST" db query "SELECT option_value FROM \${prefix}options WHERE option_name = 'home'" --skip-column-names 2> /dev/null | tr -d '[:cntrl:]' | head -n 1)
  stored=\${stored%/}
  replace() {
    n=\$(wp_at "\$DST" search-replace "\$1" "\$2" --all-tables-with-prefix --recurse-objects --precise --skip-columns=guid --format=count --skip-plugins --skip-themes) || return 1
    n=\$(printf '%s' "\$n" | tr -cd '0-9')
    total=\$((total + \${n:-0}))
  }
  for old in {$q($from)} "\$stored"; do
    case "\$old" in http*) ;; *) continue ;; esac
    [ "\$old" = {$q($to)} ] && continue
    replace "\$old" {$q($to)} || die "Podmiana adresów nie powiodła się."
    replace "\$(printf '%s' "\$old" | sed 's#/#\\\\/#g')" {$q($toEscaped)} || die "Podmiana adresów nie powiodła się."
    if [ -f "\$DST/config/search-replace.php" ]; then
      wp_at "\$DST" eval-file config/search-replace.php "\$old" {$q($to)} > /dev/null || die "Podmiana adresów (config/search-replace.php) nie powiodła się."
    fi
    [ "\$old" = "\$stored" ] && break
    [ "\$stored" = {$q($from)} ] && break
  done
  say "✓ Adresy  \$total zmian · {$from} → {$to}"

  say "⋯ Sesje i cache…"
  wp_at "\$DST" eval {$q($sessions)} --skip-plugins --skip-themes > /dev/null
  wp_at "\$DST" transient delete --all > /dev/null
  wp_at "\$DST" rewrite flush --hard > /dev/null
  wp_at "\$DST" cache flush > /dev/null
  say "✓ Sesje, cache  wylogowani wszyscy, cache i reguły adresów odświeżone"
fi

if [ {$uploads} = 1 ]; then
  say "⋯ Uploads…"
  mkdir -p "\$DST/web/app/uploads"
  rsync -a --stats "\$SRC/web/app/uploads/" "\$DST/web/app/uploads/" > "\$SYNC/rsync" 2>> "\$ERR" || die "Synchronizacja uploads nie powiodła się."
  files=\$(sed -n 's/^Number of regular files transferred: *//p' "\$SYNC/rsync" | tr -d ',')
  say "✓ Uploads  \${files:-0} plików przesłanych"
fi

say "✓ Gotowe  PRODUCTION → STAGING"
job done 0
SH;
    }

    /**
     * the progress for the token: the state and the steps from job.log – „⋯ step” is running until the next line,
     * „✓ …” done, „!” a warning, „✗” an error; the summary lines of the script are left out
     *
     * @return array{state: string, steps: list<array{kind: string, text: string}>, seconds: int}|null
     */
    public static function status(string $token): ?array
    {
        $request = self::dir() . '/request.json';

        if (file_exists($request)) {
            $waiting = json_decode((string) file_get_contents($request), true);

            if (is_array($waiting) && hash_equals((string) ($waiting['token'] ?? ''), $token)) {
                return ['state' => 'waiting', 'steps' => [], 'seconds' => 0];
            }
        }

        $job = self::job();

        if (!$job || $token === '' || !hash_equals((string) ($job['token'] ?? ''), $token)) {
            return null;
        }

        $state = (string) ($job['state'] ?? 'error');

        if ($state === 'running' && self::stale()) {
            $state = 'error';
        }

        $steps = [];
        $log = is_readable(self::dir() . '/job.log') ? (array) file(self::dir() . '/job.log', FILE_IGNORE_NEW_LINES) : [];

        foreach ($log as $line) {
            $line = trim(preg_replace('/\e\[[0-9;]*m/', '', (string) $line));
            $mark = mb_substr($line, 0, 1);
            $text = trim(preg_replace('/\s{2,}/', ' · ', trim(mb_substr($line, 1))));
            $last = count($steps) - 1;

            if ($mark === '⋯') {
                // the step before it had no line of its own (a check) – done, since this one started
                if ($last >= 0 && $steps[$last]['kind'] === 'run') {
                    array_pop($steps);
                }

                $steps[] = ['kind' => 'run', 'text' => $text];
            } elseif ($mark === '✓') {
                if ($last >= 0 && $steps[$last]['kind'] === 'run') {
                    array_pop($steps);
                }

                $steps[] = ['kind' => 'ok', 'text' => $text];
            } elseif ($mark === '!' || $mark === '✗') {
                $steps[] = ['kind' => $mark === '!' ? 'warn' : 'error', 'text' => $text];
            }
        }

        // over: a step still „running” was the end of it
        if ($state !== 'running') {
            $steps = array_values(array_filter($steps, fn (array $step): bool => $step['kind'] !== 'run' || $state === 'error'));

            foreach ($steps as &$step) {
                $step['kind'] = $step['kind'] === 'run' ? 'error' : $step['kind'];
            }
            unset($step);
        }

        $end = $state === 'running' ? time() : (int) ($job['finished'] ?: time());

        return ['state' => $state, 'steps' => $steps, 'seconds' => max(0, $end - (int) ($job['started'] ?? $end)), 'to' => (string) ($job['to'] ?? ''), 'only' => (array) ($job['only'] ?? [])];
    }
}
