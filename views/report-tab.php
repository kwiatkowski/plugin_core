<?php
/**
 * Settings → _Core → Raport: what this site sends the projects list – the sending's state (where, when, the next one,
 * „Wyślij teraz” on production) and the report itself in cards, plus the raw JSON
 * (Core\Modules\Report\SiteReport::renderTab).
 *
 * @var array<string, mixed> $report     SiteReport::report(false) – without asking the home page
 * @var string $url                      where it goes
 * @var string $sent                     the last send (ATOM, UTC) or ''
 * @var int|false $next                  the next one (timestamp) – WP-Cron
 * @var bool $configured                 PROJECTS_REPORT_TOKEN is set
 * @var bool $enabled                    this site sends (production)
 */

if (!defined('ABSPATH')) {
    exit;
}

// a pill: on – good, off – a problem, '' – neutral
$pill = static function (string $text, string $state = ''): string {
    return '<span class="core-set__pill' . ($state !== '' ? ' core-set__pill--' . esc_attr($state) : '') . '">' . esc_html($text) . '</span>';
};

// yes / no where one of them is the good answer; null – nobody knows (e.g. no Wordfence)
$yesNo = static function (?bool $value, bool $goodWhen = true, string $unknown = '—') use ($pill): string {
    if ($value === null) {
        return '<span class="core-set__muted">' . esc_html($unknown) . '</span>';
    }

    return $pill($value ? __('tak', 'core') : __('nie', 'core'), $value === $goodWhen ? 'on' : 'off');
};

$when = static function (string $atom): string {
    $time = $atom !== '' ? strtotime($atom) : false;

    /* translators: 1: date and time, 2: time since, e.g. "2 godziny" */
    return $time ? sprintf(__('%1$s (%2$s temu)', 'core'), wp_date('d.m.Y H:i', $time), human_time_diff($time)) : '—';
};

$row = static function (string $label, string $html, bool $labelHtml = false): void {
    echo '<div class="core-report__row"><span class="core-report__key">' . ($labelHtml ? $label : esc_html($label)) . '</span><span class="core-report__value">' . $html . '</span></div>'; // $html (and a $labelHtml label) is built from escaped parts
};

// PHP's support (php.net/supported-versions): until the end of this year – after it red, in its last half year grey
$phpEnds = ['7.4' => '2022-11-28', '8.0' => '2023-11-26', '8.1' => '2025-12-31', '8.2' => '2026-12-31', '8.3' => '2027-12-31', '8.4' => '2028-12-31', '8.5' => '2029-12-31'];
$phpEnd = isset($phpEnds[PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION]) ? strtotime($phpEnds[PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION] . ' 12:00:00') : 0;
$phpPill = match (true) {
    !$phpEnd => '',
    /* translators: %s: month.year */
    $phpEnd < time() => $pill(sprintf(__('bez wsparcia od %s', 'core'), wp_date('m.Y', $phpEnd)), 'off'),
    $phpEnd < time() + 183 * DAY_IN_SECONDS => $pill(sprintf(__('wsparcie do %s', 'core'), wp_date('m.Y', $phpEnd))),
    default => $pill(sprintf(__('wspierana do %s', 'core'), wp_date('m.Y', $phpEnd)), 'on'),
};
// WordPress: as in the widget „Informacje o serwisie”
$wpState = \Core\Modules\Dashboard\DashboardWidget::coreUpdate();
$environment = (string) ($report['environment'] ?? '');
$environments = ['production' => __('Produkcja', 'core'), 'staging' => __('Staging', 'core'), 'development' => __('Development', 'core'), 'local' => __('Lokalnie', 'core')];

// the repository: its address and its state – green: nothing on the server outside it; yellow: changes not committed or
// commits not pushed; a submodule whose git lies outside (the local container) – said so
$git = is_array($report['git'] ?? null) ? $report['git'] : null;
$repoState = match (true) {
    $git === null => '',
    /* translators: %d: files changed */
    (int) $git['changes'] > 0 => str_replace('<span class', '<span title="' . esc_attr(sprintf(_n('%d plik zmieniony', '%d plików zmienionych', (int) $git['changes'], 'core'), (int) $git['changes'])) . '" class', $pill(sprintf(__('zmiany lokalne · %d', 'core'), (int) $git['changes']), 'warn')),
    (int) ($git['ahead'] ?? 0) > 0 => $pill(sprintf(_n('%d niewypchnięty', '%d niewypchniętych', (int) $git['ahead'], 'core'), (int) $git['ahead']), 'warn'),
    default => $pill(__('aktualne', 'core'), 'on'),
};
$repoHtml = match (true) {
    !empty($report['repo']) => '<span class="core-report__repo">' . ($repoState !== '' ? $repoState : '')
        . '<a class="core-set__visit core-report__icon" href="' . esc_url((string) $report['repo']) . '" target="_blank" rel="noopener" title="' . esc_attr__('Otwórz w nowej karcie', 'core') . '" aria-label="' . esc_attr__('Otwórz w nowej karcie', 'core') . '"><span class="dashicons dashicons-external" aria-hidden="true"></span></a>'
        . '<button type="button" class="core-set__copy core-report__icon" data-text="' . esc_attr((string) $report['repo']) . '" title="' . esc_attr__('Kopiuj adres', 'core') . '" aria-label="' . esc_attr__('Kopiuj adres', 'core') . '"><span class="dashicons dashicons-admin-page" aria-hidden="true"></span></button></span>',
    is_file(dirname(ABSPATH, 2) . '/.git') || is_file(dirname(ABSPATH) . '/.git') => '<span class="core-set__muted">' . esc_html__('submoduł – git poza kontenerem (usługa www-panel-sync nie działa?)', 'core') . '</span>',
    default => '<span class="core-set__muted">—</span>',
};

$plugins = (array) ($report['plugins'] ?? []);
// each plugin's state – current / outdated / closed, paused, blocked (Core\Modules\Report\PluginStates)
$pluginStates = \Core\Modules\Report\PluginStates::of($plugins);

// our own two aren't on wordpress.org – their repositories tell: _Core – its own (the newest tag, DashboardWidget::coreBehind);
// the project's plugin (_Theme) – the project's repository: its folder with changes not committed – yellow
$coreNewer = \Core\Modules\Dashboard\DashboardWidget::coreBehind();
$projectDir = ($projectFile = \Core\Support\Project::file()) ? basename(dirname($projectFile)) : '';
$projectGit = is_array($report['git'] ?? null) ? $report['git'] : null;

foreach ($plugins as $plugin) {
    $folder = strtok((string) $plugin['file'], '/');

    if ($folder === 'core') {
        $pluginStates[$plugin['file']] = $coreNewer !== ''
            ? ['state' => 'outdated', 'latest' => $coreNewer, 'note' => __('w repozytorium _Core jest nowsza wersja', 'core')]
            : ['state' => 'current', 'latest' => null, 'note' => __('najnowsza wersja z repozytorium _Core', 'core')];
    } elseif (str_contains((string) $plugin['file'], '/') && is_dir(($own = (!empty($plugin['mu']) ? WPMU_PLUGIN_DIR : WP_PLUGIN_DIR) . '/' . $folder) . '/.git')) {
        $ownGit = \Core\Modules\Report\SiteReport::gitStatus($own);
        $pluginStates[$plugin['file']] = match (true) {
            $ownGit === null => ['state' => '', 'latest' => null, 'note' => __('własne repozytorium – nie da się sprawdzić', 'core')],
            /* translators: %d: files changed */
            $ownGit['changes'] > 0 => ['state' => 'changed', 'latest' => null, 'note' => sprintf(_n('%d plik zmieniony poza swoim repozytorium', '%d plików zmienionych poza swoim repozytorium', $ownGit['changes'], 'core'), $ownGit['changes'])],
            /* translators: %d: commits not pushed */
            (int) $ownGit['ahead'] > 0 => ['state' => 'changed', 'latest' => null, 'note' => sprintf(_n('%d commit niewypchnięty', '%d commitów niewypchniętych', (int) $ownGit['ahead'], 'core'), (int) $ownGit['ahead'])],
            default => ['state' => 'current', 'latest' => null, 'note' => __('zgodna ze swoim repozytorium', 'core')],
        };
    } elseif ($projectGit !== null && (($projectDir !== '' && $folder === $projectDir) || str_starts_with((string) $plugin['name'], '_'))) {
        $path = (!empty($plugin['mu']) ? '/mu-plugins/' : '/plugins/') . (str_contains((string) $plugin['file'], '/') ? $folder . '/' : $plugin['file']);
        $changed = count(array_filter((array) ($projectGit['files'] ?? []), static fn (string $line): bool => str_contains($line, $path)));
        $pluginStates[$plugin['file']] = $changed
            /* translators: %d: files changed */
            ? ['state' => 'changed', 'latest' => null, 'note' => sprintf(_n('%d plik zmieniony poza repozytorium projektu', '%d plików zmienionych poza repozytorium projektu', $changed, 'core'), $changed)]
            : ['state' => 'current', 'latest' => null, 'note' => __('zgodna z repozytorium projektu', 'core')];
    }
}

// a version pill by the project's repository: green – its folder as committed, yellow – files changed there (the
// tooltip: how many); no git known – plain
$repoPill = static function (string $version, string $folder) use ($pill, $projectGit): string {
    if ($projectGit === null || $folder === '') {
        return str_replace('class="core-set__pill', 'class="core-set__pill core-report__ver', $pill($version));
    }

    $changed = count(array_filter((array) ($projectGit['files'] ?? []), static fn (string $line): bool => str_contains($line, $folder)));

    $version = $changed ? $version : '✓ ' . $version;

    return str_replace('<span class="core-set__pill', '<span title="' . esc_attr($changed
        /* translators: %d: files changed */
        ? sprintf(_n('%d plik zmieniony poza repozytorium projektu', '%d plików zmienionych poza repozytorium projektu', $changed, 'core'), $changed)
        : __('zgodny z repozytorium projektu', 'core')) . '" class="core-set__pill core-report__ver', $pill($version, $changed ? 'warn' : 'on'));
};

$problems = count(array_filter($pluginStates, static fn (array $info): bool => in_array($info['state'], ['closed', 'paused', 'blocked'], true)));
$outdatedCount = count(array_filter($pluginStates, static fn (array $info): bool => $info['state'] === 'outdated'));
$changedCount = count(array_filter($pluginStates, static fn (array $info): bool => $info['state'] === 'changed'));


$forms = (array) ($report['forms'] ?? []);
$hardening = (array) ($report['hardening'] ?? []);
$theme = (array) ($report['themeDetails'] ?? []);
$missing = (array) ($report['missingTranslations']['items'] ?? []);

[$state, $status] = match (true) {
    !$enabled && !$production => ['', __('wyłączony – raport wysyła tylko produkcja', 'core')],
    !$configured => ['off', __('wyłączony – brak PROJECTS_REPORT_TOKEN', 'core')],
    !$enabled => ['', __('raportuje tylko produkcja', 'core')],
    default => ['on', __('działa', 'core')],
};
?>



<div class="core-report__grid">
    <section class="core-set__card">
        <header class="core-set__head"><h3><span class="dashicons dashicons-admin-site-alt3" aria-hidden="true"></span><?php esc_html_e('Strona', 'core'); ?></h3></header>
        <!-- three columns: WordPress | where and on what it runs | PHP's settings (.htaccess / php.ini) -->
        <div class="core-report__cols">
            <div class="core-report__plugin-group">
                <h4 class="core-report__sub"><span class="dashicons dashicons-wordpress" aria-hidden="true"></span><?php echo esc_html('WordPress'); ?></h4>
                <div class="core-report__rows core-report__rows--list">
                    <?php
                $row(__('Wersja', 'core'), esc_html((string) ($report['version'] ?? '')) . ' ' . $pill($wpState['label'], ['current' => 'on', 'outdated' => 'off'][$wpState['status']] ?? ''));
                $row(__('Motyw', 'core'), esc_html((string) ($report['theme'] ?? '')) . (!empty($theme['version']) ? ' ' . $repoPill((string) $theme['version'], '/themes/' . get_stylesheet() . '/') : ''));
                // as the widget „Informacje o serwisie”: the project's plugin and _Core (✓ the newest, red – a newer one in its repository)
                if ($projectFile = \Core\Support\Project::file()) {
                    $project = \Core\Support\Package::fromPluginFile($projectFile, __('Plugin projektu', 'core'));

                    if ($project) {
                        $row(__('Plugin projektu', 'core'), esc_html($project->name) . ($project->version !== '' ? ' ' . $repoPill($project->version, '/mu-plugins/' . basename(dirname($projectFile)) . '/') : ''));
                    }
                }

                $coreNewer = \Core\Modules\Dashboard\DashboardWidget::coreBehind();
                $row(__('Rdzeń', 'core'), esc_html(CORE_NAME) . ' ' . ($coreNewer !== ''
                    /* translators: %s: the newest version */
                    ? str_replace('class="core-set__pill', 'class="core-set__pill core-report__ver', $pill(CORE_VERSION . ' → ' . $coreNewer, 'warn'))
                    : str_replace('class="core-set__pill', 'class="core-set__pill core-report__ver', $pill('✓ ' . CORE_VERSION, 'on'))));
                    ?>
                </div>
            </div>
            <div class="core-report__plugin-group">
                <h4 class="core-report__sub"><span class="dashicons dashicons-cloud" aria-hidden="true"></span><?php echo esc_html(__('Serwer', 'core')); ?></h4>
                <div class="core-report__rows core-report__rows--list">
                    <?php
                $row(__('Adres', 'core'), '<code>' . esc_html((string) ($report['home'] ?? '')) . '</code>');
                // the environment in the colour of the widget's badge and the switcher (assets/css/dashboard.css)
                $row(__('Środowisko', 'core'), '<span class="core-info__env core-info__env--' . esc_attr(sanitize_html_class($environment)) . '">' . esc_html($environments[$environment] ?? $environment) . '</span>');
                // this site's PHP as it runs here (the report from the command line has none)
                $row('PHP', esc_html(PHP_VERSION) . ' ' . $phpPill);
                $row(__('Repozytorium', 'core'), $repoHtml);
                    ?>
                </div>
            </div>
            <div class="core-report__plugin-group">
                <h4 class="core-report__sub"><span class="dashicons dashicons-performance" aria-hidden="true"></span><?php echo esc_html(__('Konfiguracja PHP', 'core')); ?></h4>
                <div class="core-report__rows core-report__rows--list">
                    <?php
                // the limits the site runs with – from the web (a report from the command line has the CLI's own)
                // the least the sites need (ACF's big field groups – max_input_vars; uploads – the sizes); 0 / -1 – no limit
                $least = ['memory_limit' => '256M', 'post_max_size' => '64M', 'upload_max_filesize' => '64M', 'max_execution_time' => '120', 'max_input_time' => '120', 'max_input_vars' => '3000'];

                foreach ($least as $limit => $minimum) {
                    $value = (string) ini_get($limit);
                    $shown = in_array($limit, ['max_execution_time', 'max_input_time'], true) && is_numeric($value) ? $value . ' s' : $value;
                    $low = !in_array($value, ['0', '-1', ''], true) && wp_convert_hr_to_bytes($value) < wp_convert_hr_to_bytes($minimum);
                    $row('<code>' . esc_html($limit) . '</code>', $low
                        /* translators: %s: the least value */
                        ? str_replace('<span class', '<span title="' . esc_attr(sprintf(__('zalecane co najmniej %s', 'core'), $minimum)) . '" class', $pill($shown, 'warn'))
                        : esc_html($shown), true);
                }
                    ?>
                </div>
            </div>
        </div>
    </section>

    <section class="core-set__card core-report__plugins-card">
        <header class="core-set__head">
            <h3><span class="dashicons dashicons-admin-plugins" aria-hidden="true"></span><?php esc_html_e('Wtyczki', 'core'); ?> <code><?php echo esc_html(number_format_i18n(count($plugins))); ?></code></h3>
            <?php
            // each state its own pill (problems, updates, local changes); none of them – „aktualne”
            $heads = array_filter([
                /* translators: %d: plugins that can't go on (closed, paused, no update possible) */
                $problems > 0 ? $pill(sprintf(_n('%d z problemem', '%d z problemem', $problems, 'core'), $problems), 'off') : '',
                /* translators: %d: plugins waiting for an update */
                $outdatedCount > 0 ? $pill(sprintf(_n('%d do aktualizacji', '%d do aktualizacji', $outdatedCount, 'core'), $outdatedCount), 'warn') : '',
                /* translators: %d: plugins with changes not committed to the project's repository */
                $changedCount > 0 ? $pill(sprintf(__('zmiany lokalne · %d', 'core'), $changedCount), 'warn') : '',
            ]);
            echo $heads ? '<span>' . implode(' ', $heads) . '</span>' : $pill(__('aktualne', 'core'), 'on'); ?>
        </header>

        <!-- the forced (mu, Bedrock's autoloader) and the regular side by side; the version's colour – its state (PluginStates) -->
        <div class="core-report__plugins">
            <?php foreach (['mu' => __('Wymuszone', 'core'), 'regular' => __('Zwykłe', 'core')] as $group => $heading):
                $list = array_values(array_filter($plugins, static fn (array $plugin): bool => !empty($plugin['mu']) === ($group === 'mu')));
                // our own (_Core, _Theme – the name with „_”) on top, the rest in the order they came (usort keeps it)
                usort($list, static fn (array $a, array $b): int => str_starts_with((string) $a['name'], '_') && str_starts_with((string) $b['name'], '_')
                    ? strcmp((string) $a['name'], (string) $b['name'])
                    : (int) !str_starts_with((string) $a['name'], '_') <=> (int) !str_starts_with((string) $b['name'], '_'));
                ?>
                <div class="core-report__plugin-group">
                    <!-- a sub-heading: an icon, the name, the count – as the card's own heading, smaller -->
                    <h4 class="core-report__sub"><span class="dashicons dashicons-<?php echo $group === 'mu' ? 'lock' : 'admin-plugins'; ?>" aria-hidden="true"></span><?php echo esc_html($heading); ?> <code><?php echo esc_html(number_format_i18n(count($list))); ?></code></h4>
                    <?php if (!$list): ?>
                        <p class="core-set__muted"><?php esc_html_e('brak', 'core'); ?></p>
                    <?php else: ?>
                        <div class="core-report__rows core-report__rows--list">
                            <?php foreach ($list as $plugin):
                                $info = $pluginStates[$plugin['file']] ?? ['state' => '', 'latest' => null, 'note' => ''];
                                $version = (string) ($info['installed'] ?? $plugin['version']) !== '' ? (string) ($info['installed'] ?? $plugin['version']) : '—';
                                $text = in_array($info['state'], ['outdated', 'blocked'], true) && $info['latest'] ? $version . ' → ' . $info['latest'] : $version;
                                $text = $version === '—' && in_array($info['state'], ['current', 'changed'], true)
                                    ? ($info['state'] === 'current' ? '✓ ' . __('aktualne', 'core') : __('zmiany lokalne', 'core'))
                                    : ($info['state'] === 'current' ? '✓ ' : '') . $text;
                                $tone = ['current' => 'on', 'outdated' => 'warn', 'changed' => 'warn', 'blocked' => 'off', 'closed' => 'off', 'paused' => 'off'][$info['state']] ?? '';
                                $label = esc_html($plugin['name']) . (empty($plugin['mu']) && empty($plugin['active']) ? ' <span class="core-set__muted">' . esc_html__('nieaktywna', 'core') . '</span>' : '');
                                $row($label, '<span class="core-set__pill core-report__ver' . ($tone !== '' ? ' core-set__pill--' . $tone : '') . '" title="' . esc_attr($info['note']) . '">' . esc_html($text) . '</span>' . (in_array($info['state'], ['closed', 'paused', 'blocked'], true) ? ' <span class="core-report__why">' . esc_html($info['note']) . '</span>' : ''), true);
                            endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
    </section>

    <section class="core-set__card">
        <header class="core-set__head"><h3><span class="dashicons dashicons-shield" aria-hidden="true"></span><?php esc_html_e('Zabezpieczenia', 'core'); ?></h3></header>
        <!-- three groups, as the card Strona: what WordPress allows, who gets in, the files on the server -->
        <div class="core-report__cols">
            <?php
            // Wordfence switched off on this environment (MU_PLUGINS_OFF, mu-plugins/00-env-plugins.php) – not missing
            $wordfenceOff = in_array('wordfence', array_map('trim', explode(',', (string) ($_ENV['MU_PLUGINS_OFF'] ?? $_SERVER['MU_PLUGINS_OFF'] ?? getenv('MU_PLUGINS_OFF') ?: ''))), true);
            $muted = static fn (string $text): string => '<span class="core-set__muted">' . esc_html($text) . '</span>';
            $groups = [
                ['wordpress', 'WordPress', static function () use ($row, $yesNo, $pill, $hardening, $when, $wordfenceOff, $muted): void {
                    $row('Wordfence', match (true) {
                        $hardening['firewall'] !== null => esc_html((string) $hardening['firewall']),
                        $wordfenceOff => $pill(__('wyłączony w tym środowisku', 'core')),
                        default => $pill(__('brak', 'core'), 'off'),
                    });
                    $row(__('Ostatni skan', 'core'), match (true) {
                        (bool) $hardening['lastScan'] => esc_html($when((string) $hardening['lastScan'])),
                        $hardening['firewall'] === null => $muted(__('bez Wordfence', 'core')),
                        default => $muted(__('jeszcze nie było', 'core')),
                    });
                    $row(__('Edycja plików w panelu', 'core'), $yesNo($hardening['fileEdit'] ?? null, false));
                    $row(__('Błędy PHP widoczne', 'core'), $yesNo($hardening['debugDisplay'] ?? null, false));
                    $row(__('Pingbacki zamknięte', 'core'), $yesNo($hardening['pingbacks'] ?? null));
                }],
                ['lock', __('Logowanie', 'core'), static function () use ($row, $yesNo, $pill, $hardening): void {
                    $row(__('Adres logowania', 'core'), !empty($hardening['loginSlug']) ? '<code>/' . esc_html((string) $hardening['loginSlug']) . '/</code>' : $pill('wp-login.php', 'off'));
                    $row(__('2FA administratorów', 'core'), $yesNo($hardening['twoFactorAdmins'] ?? null, true, $hardening['firewall'] === null ? __('bez Wordfence', 'core') : '—'));
                    $row(__('Blokada administratorów', 'core'), $yesNo($hardening['adminLock'] ?? null));
                    $row(__('Rejestracja otwarta', 'core'), $yesNo($hardening['registration'] ?? null, false));
                    $row(__('Domyślna rola', 'core'), esc_html((string) ($hardening['defaultRole'] ?? '—')));
                }],
                ['media-default', __('Pliki', 'core'), static function () use ($row, $yesNo, $pill, $hardening): void {
                    $row(__('PHP w uploads', 'core'), match ($hardening['uploadsPhp'] ?? null) {
                        'blocked' => $pill(__('zablokowane', 'core'), 'on'),
                        'executes' => $pill(__('uruchamia się', 'core'), 'off'),
                        default => '<span class="core-set__muted">' . esc_html__('jeszcze nie sprawdzone', 'core') . '</span>',
                    });
                    $row(__('Hasło bazy dostępne z WWW', 'core'), $yesNo($hardening['secretsInDocroot'] ?? null, false));

                    foreach ((array) ($hardening['configFiles'] ?? []) as $file) {
                        $bad = !empty($file['worldWritable']) || !empty($file['groupWritable']);
                        $row((string) $file['file'], '<code>' . esc_html((string) $file['mode']) . '</code> ' . ($bad ? $pill(__('zapis dla grupy / wszystkich', 'core'), 'off') : ''));
                    }
                }],
            ];

            foreach ($groups as [$icon, $heading, $rows]): ?>
                <div class="core-report__plugin-group">
                    <h4 class="core-report__sub"><span class="dashicons dashicons-<?php echo esc_attr($icon); ?>" aria-hidden="true"></span><?php echo esc_html($heading); ?></h4>
                    <div class="core-report__rows core-report__rows--list"><?php $rows(); ?></div>
                </div>
            <?php endforeach; ?>
        </div>
    </section>

    <section class="core-set__card">
        <header class="core-set__head">
            <h3><span class="dashicons dashicons-email-alt" aria-hidden="true"></span><?php esc_html_e('Formularze', 'core'); ?></h3>
        </header>

        <?php
        // each form's counts in the ranges: today, the 7 days, the 30 days, all since counting began
        $formItems = (array) ($forms['items'] ?? []);
        $ranges = static fn (array $form): array => [
            'today' => (array) ($form['today'] ?? []),
            '7' => (array) ($form['week'] ?? []),
            '30' => ['sent' => (int) ($form['sent'] ?? 0), 'failed' => (int) ($form['failedAll'] ?? $form['failed'] ?? 0), 'spam' => (int) ($form['spam'] ?? 0)],
            'all' => (array) ($form['total'] ?? []),
        ];
        $sinceDates = array_filter(array_map(static fn (array $form): string => (string) ($form['total']['since'] ?? ''), $formItems));
        ?>
        <?php ob_start(); ?>
        <?php if ($formItems): ?>
            <div class="core-report__filters">
                <?php
                // the ranges in our dropdown (as the widgets' day): the name and how many came in
                $rangeNames = ['today' => __('Dziś', 'core'), '7' => __('Ostatnie 7 dni', 'core'), '30' => __('Ostatnie 30 dni', 'core'), 'all' => __('Wszystkie', 'core')];
                $rangeIcons = ['today' => 'clock', '7' => 'calendar', '30' => 'calendar', 'all' => 'calendar-alt'];
                $rangeSums = array_map(static fn (string $range): int => array_sum(array_map(static fn (array $form): int => array_sum(array_map('intval', array_intersect_key($ranges($form)[$range], array_flip(['sent', 'failed', 'spam'])))), $formItems)), array_combine(array_keys($rangeNames), array_keys($rangeNames)));
                ?>
                <div class="core-dropdown core-report__range">
                    <button type="button" class="core-dropdown__toggle" aria-haspopup="listbox" aria-expanded="false">
                        <span class="dashicons dashicons-<?php echo esc_attr($rangeIcons['all']); ?>" aria-hidden="true"></span>
                        <span class="core-dropdown__name"><?php echo esc_html($rangeNames['all']); ?></span>
                        <b class="core-filterbar__count"><?php echo esc_html(number_format_i18n($rangeSums['all'])); ?></b>
                        <span class="dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span>
                    </button>
                    <div class="core-dropdown__list" role="listbox" aria-label="<?php esc_attr_e('Okres', 'core'); ?>" hidden>
                        <?php foreach ($rangeNames as $range => $label): ?>
                            <button type="button" class="core-dropdown__item<?php echo $range === 'all' ? ' is-on' : ''; ?>" role="option" aria-selected="<?php echo $range === 'all' ? 'true' : 'false'; ?>" data-core-range="<?php echo esc_attr($range); ?>">
                                <span class="dashicons dashicons-<?php echo esc_attr($rangeIcons[$range]); ?>" aria-hidden="true"></span><span class="core-dropdown__name"><?php echo esc_html($label); ?></span><b><?php echo esc_html(number_format_i18n($rangeSums[$range])); ?></b>
                            </button>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        <?php endif; ?>
        <?php $filtersHtml = (string) ob_get_clean(); // over the counts of the first form – level with its name ?>
        <?php ob_start(); // since when – under the first form's counts ?>
                <?php if ($sinceDates): ?>
                    <p class="core-set__muted core-report__since"><?php echo esc_html(sprintf(__('liczone od %s', 'core'), wp_date('d.m.Y', (int) strtotime(min($sinceDates) . ' 12:00:00')))); ?></p>
                <?php endif; ?>
        <?php $sinceHtml = (string) ob_get_clean(); ?>
        <?php
        // the site's reCAPTCHA – in the first form's left column, under its messages
        ob_start();
        echo '<div class="core-report__rows core-report__rows--list core-report__recaptcha">';
        $row('reCAPTCHA', $yesNo((bool) ($forms['recaptcha'] ?? false)));
        echo '</div>';
        $recaptchaHtml = (string) ob_get_clean();
        ?>

        <?php if (array_filter(array_map(static fn ($form): int => (int) ($form['failed'] ?? 0), (array) ($forms['items'] ?? [])))): ?>
            <!-- failures dealt with: marked fixed from the server -->
            <p class="core-report__cli"><span class="core-set__muted"><?php esc_html_e('błędy naprawione – oznacz je', 'core'); ?></span><span class="core-cli-box"><button type="button" class="core-cli" data-copy="wp projects-report --resolve-forms" title="<?php esc_attr_e('Kliknij, aby skopiować', 'core'); ?>">wp projects-report --resolve-forms<span class="dashicons dashicons-admin-page" aria-hidden="true"></span></button><button type="button" class="core-cli-run" data-run="resolve-forms" data-nonce="<?php echo esc_attr(wp_create_nonce('core_run')); ?>" data-confirm="<?php esc_attr_e('Oznaczyć błędy wszystkich formularzy jako naprawione?', 'core'); ?>" title="<?php esc_attr_e('Uruchom', 'core'); ?>" aria-label="<?php esc_attr_e('Uruchom: wp projects-report --resolve-forms', 'core'); ?>"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7 4.5v15l13-7.5z"/></svg></button></span></p>
        <?php endif; ?>

        <?php if (empty($forms['items'])): ?>
            <p class="core-set__muted"><?php esc_html_e('Brak formularzy Contact Form 7.', 'core'); ?></p>
        <?php else: ?>
            <?php foreach ((array) $forms['items'] as $form): ?>
                <div class="core-report__form core-report__plugins">
                    <div>
                    <strong><?php echo esc_html((string) $form['title']); ?></strong><br>
                    <span class="core-set__muted"><?php echo esc_html(sprintf(__('do: %s', 'core'), (string) $form['recipient'])); ?></span>
                    <?php if (!empty($form['configErrors'])): ?>
                        <ul class="core-report__errors">
                            <?php foreach ((array) $form['configErrors'] as $error): ?>
                                <li><span class="dashicons dashicons-warning" aria-hidden="true"></span><?php echo esc_html((string) $error); ?></li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                    <?php echo $recaptchaHtml; $recaptchaHtml = ''; // built from escaped parts ?>
                    </div>
                    <div>
                    <?php echo $filtersHtml; $filtersHtml = ''; // built from escaped parts ?>
                    <div class="core-report__rows core-report__rows--list core-report__counts">
                        <?php
                        // shown: since counting began (the chip „Wszystkie”); failures red while some of the 30 days aren't fixed
                        $values = $ranges($form);
                        $key = static fn (string $icon, string $text): string => '<span class="dashicons dashicons-' . $icon . '" aria-hidden="true"></span>' . esc_html($text);
                        $count = static function (string $status, string $state) use ($values): string {
                            $data = '';

                            foreach ($values as $range => $numbers) {
                                $data .= ' data-range-' . $range . '="' . (int) ($numbers[$status] ?? 0) . '"';
                            }

                            return '<span class="core-set__pill core-report__count' . ($state !== '' ? ' core-set__pill--' . $state : '') . '"' . $data . '>' . (int) ($values['all'][$status] ?? 0) . '</span>';
                        };
                        $row($key('yes-alt', __('Wysłane', 'core')), $count('sent', 'on'), true);
                        $row($key('warning', __('Błędy', 'core')), $count('failed', (int) $form['failed'] ? 'off' : ''), true);
                        $row($key('shield-alt', __('Spam', 'core')), $count('spam', ''), true);
                        ?>
                    </div>
                    <?php echo $sinceHtml; $sinceHtml = ''; // built from escaped parts ?>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
        <?php if ($recaptchaHtml !== ''): ?>
            <div class="core-report__plugins"><?php echo $recaptchaHtml; // built from escaped parts ?></div>
        <?php endif; ?>
    </section>
    <section class="core-set__card core-report__narrow">
        <header class="core-set__head">
            <h3><span class="dashicons dashicons-translation" aria-hidden="true"></span><?php esc_html_e('Tłumaczenia', 'core'); ?></h3>
            <?php echo count((array) ($report['translationUpdates'] ?? []))
                ? $pill(sprintf(__('%d do aktualizacji', 'core'), count((array) $report['translationUpdates'])), 'off')
                : $pill(__('aktualne', 'core'), 'on'); ?>
        </header>
        <?php if ($missing): ?>
            <p class="core-set__section-about">
                <?php
                /* translators: %s: locale, e.g. pl_PL */
                echo esc_html(sprintf(__('Bez tłumaczenia %s:', 'core'), (string) ($report['missingTranslations']['locale'] ?? '')));
                ?>
            </p>
            <div class="core-report__rows core-report__rows--list">
                <?php foreach ($missing as $item) {
                    $row((string) $item['name'], '<span class="core-set__muted">' . esc_html($item['type'] === 'theme' ? __('motyw', 'core') : __('wtyczka', 'core')) . '</span>');
                } ?>
            </div>
        <?php else: ?>
            <p class="core-set__muted"><?php esc_html_e('Wszystko przetłumaczone.', 'core'); ?></p>
        <?php endif; ?>
    </section>
    <section class="core-set__card core-report__send core-report__narrow" data-nonce="<?php echo esc_attr(wp_create_nonce('core_report')); ?>">
        <header class="core-set__head">
            <h3><span class="dashicons dashicons-cloud-upload" aria-hidden="true"></span><?php esc_html_e('Wysyłka do listy projektów', 'core'); ?></h3>
            <?php echo $pill($status, $state); ?>
        </header>
        <p class="core-set__section-about"><?php esc_html_e('Raport wysyła się raz dziennie, minutę po każdej aktualizacji WordPressa, wtyczek lub motywu oraz po kliknięciu „Wyślij teraz”. Na jego podstawie lista projektów pokazuje stan strony.', 'core'); ?></p>
    
        <div class="core-report__rows core-report__rows--list">
            <?php
            $row(__('Dokąd', 'core'), '<code>' . esc_html($url) . '</code>');
            $row(__('Ostatnio wysłany', 'core'), '<span class="core-report__sent">' . esc_html($when($sent)) . '</span>');
            $row(__('Następny', 'core'), esc_html($next ? wp_date('d.m.Y H:i', $next) : '—'));
            ?>
        </div>
    
        <?php if ($enabled): ?>
        <p class="core-set__actions core-report__actions">
            <button type="button" class="button button-primary core-report__now"><?php esc_html_e('Wyślij teraz', 'core'); ?></button>
            <span class="core-cli-box">
                <button type="button" class="core-cli" data-copy="wp projects-report" title="<?php esc_attr_e('Kliknij, aby skopiować', 'core'); ?>">wp projects-report<span class="dashicons dashicons-admin-page" aria-hidden="true"></span></button>
                <button type="button" class="core-cli-run" data-run="report" data-nonce="<?php echo esc_attr(wp_create_nonce('core_run')); ?>" title="<?php esc_attr_e('Uruchom', 'core'); ?>" aria-label="<?php esc_attr_e('Uruchom: wp projects-report', 'core'); ?>"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7 4.5v15l13-7.5z"/></svg></button>
            </span>
        </p>
        <?php endif; ?>
    </section>
</div>

<details class="core-set__card core-report__raw">
    <summary><?php esc_html_e('Cały raport (JSON)', 'core'); ?></summary>
    <pre><?php echo esc_html((string) wp_json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)); ?></pre>
</details>
