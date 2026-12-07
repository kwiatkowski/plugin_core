<?php

namespace Core\Modules\Environment;

/**
 * „↓ pobierz” / „↑ wyślij” in the environment menu – the database and the uploads between the local copy and production /
 * stage, run by the host's bedrock-sync.sh (srv-local: panel-sync.sh, the systemd service www-panel-sync). Only on the
 * local copy: the scripts and the SSH keys are there. Never to production – here and in panel-sync.sh.
 *
 * The panel writes <project>/.sync/request.json; the service runs the sync and writes .sync/job.json (the state) and
 * job.log (the steps, „⋯ …” before a step, „✓ …” after it). The progress is read without the session – after a sync to
 * the local copy everyone there is logged out – by the token given with the request.
 */
final class EnvSync
{
    /** the directions offered: the environment of the row → [from, to] in bedrock-sync.sh's names */
    public const DIRECTIONS = [
        'production' => ['pull' => ['prod', 'local']],
        'staging'    => ['pull' => ['stage', 'local'], 'push' => ['local', 'stage']],
    ];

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

    /** the service has made .sync/ (panel-sync.sh --watch) and the project knows its remote environments */
    public static function available(): bool
    {
        return is_dir(self::dir()) && is_writable(self::dir());
    }

    /**
     * the directions this project has: wp-cli.yml's aliases with ssh (@production / @prod, @stage / @staging)
     *
     * @return array<string, array<string, array{0: string, 1: string}>> env → [pull|push → [from, to]]
     */
    public static function directions(): array
    {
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
