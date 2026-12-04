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

$row = static function (string $label, string $html): void {
    echo '<div class="core-report__row"><span class="core-report__key">' . esc_html($label) . '</span><span class="core-report__value">' . $html . '</span></div>'; // $html is built from escaped parts
};

$plugins = (array) ($report['plugins'] ?? []);
$outdated = array_filter($plugins, static fn (array $plugin): bool => $plugin['update'] !== null);
$forms = (array) ($report['forms'] ?? []);
$users = (array) ($report['users'] ?? []);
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

<section class="core-set__card core-report__send" data-nonce="<?php echo esc_attr(wp_create_nonce('core_report')); ?>">
    <header class="core-set__head">
        <h3><?php esc_html_e('Wysyłka do listy projektów', 'core'); ?></h3>
        <?php echo $pill($status, $state); ?>
    </header>
    <p class="core-set__section-about"><?php esc_html_e('Raz dziennie, minutę po aktualizacji WordPressa, wtyczek albo motywu i na życzenie. Lista na kwiatkowski.co pokazuje z tego stan strony.', 'core'); ?></p>

    <div class="core-report__rows">
        <?php
        $row(__('Dokąd', 'core'), '<code>' . esc_html($url) . '</code>');
        $row(__('Ostatnio wysłany', 'core'), '<span class="core-report__sent">' . esc_html($when($sent)) . '</span>');
        $row(__('Następny', 'core'), esc_html($next ? wp_date('d.m.Y H:i', $next) : '—'));
        $row(__('Wysyła', 'core'), '<code>' . esc_html((string) preg_replace('/^core/', CORE_NAME, (string) ($report['reporter'] ?? ''))) . '</code>');
        ?>
    </div>

    <p class="core-set__actions core-report__actions">
        <button type="button" class="button button-primary core-report__now"<?php disabled(!$enabled); ?>><?php esc_html_e('Wyślij teraz', 'core'); ?></button>
        <?php if (!$enabled): ?>
            <span class="core-set__hint core-set__hint--inline"><?php esc_html_e('poza produkcją raport tylko do podglądu – nie nadpisze danych projektu', 'core'); ?></span>
        <?php endif; ?>
        <span class="core-cli-box">
            <button type="button" class="core-cli" data-copy="wp projects-report" title="<?php esc_attr_e('Kliknij, aby skopiować', 'core'); ?>">wp projects-report<span class="dashicons dashicons-admin-page" aria-hidden="true"></span></button>
            <button type="button" class="core-cli-run" data-run="report" data-nonce="<?php echo esc_attr(wp_create_nonce('core_run')); ?>"<?php disabled(!$enabled); ?> title="<?php esc_attr_e('Uruchom', 'core'); ?>" aria-label="<?php esc_attr_e('Uruchom: wp projects-report', 'core'); ?>"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7 4.5v15l13-7.5z"/></svg></button>
        </span>
    </p>
</section>

<div class="core-report__grid">
    <section class="core-set__card">
        <header class="core-set__head"><h3><span class="dashicons dashicons-admin-site-alt3" aria-hidden="true"></span><?php esc_html_e('Strona', 'core'); ?></h3></header>
        <div class="core-report__rows">
            <?php
            $row(__('Adres', 'core'), '<code>' . esc_html((string) ($report['home'] ?? '')) . '</code>');
            $row(__('Środowisko', 'core'), esc_html((string) ($report['environment'] ?? '')));
            $row('WordPress', esc_html((string) ($report['version'] ?? '')));
            $row('PHP', esc_html((string) ($report['phpVersion'] ?? $report['php'] ?? '—')) . (isset($report['phpIni']['memory_limit']) ? ' <span class="core-set__muted">' . esc_html(sprintf(__('pamięć %s', 'core'), $report['phpIni']['memory_limit'])) . '</span>' : ''));
            $row(__('Motyw', 'core'), esc_html((string) ($report['theme'] ?? '')) . (!empty($theme['version']) ? ' ' . $pill('v' . $theme['version']) : ''));
            $row('Bedrock', $yesNo((bool) ($report['bedrock'] ?? false)));
            $row(__('Repozytorium', 'core'), !empty($report['repo']) ? '<code>' . esc_html((string) $report['repo']) . '</code>' : '<span class="core-set__muted">—</span>');
            $row('ACF', $yesNo((bool) ($report['acf'] ?? false)));
            ?>
        </div>
    </section>

    <section class="core-set__card">
        <header class="core-set__head">
            <h3><span class="dashicons dashicons-admin-plugins" aria-hidden="true"></span><?php esc_html_e('Wtyczki', 'core'); ?> <code><?php echo esc_html(number_format_i18n(count($plugins))); ?></code></h3>
            <?php echo $outdated
                /* translators: %d: plugins waiting for an update */
                ? $pill(sprintf(_n('%d do aktualizacji', '%d do aktualizacji', count($outdated), 'core'), count($outdated)), 'off')
                : $pill(__('aktualne', 'core'), 'on'); ?>
        </header>
        <table class="core-set__table">
            <tbody>
                <?php foreach ($plugins as $plugin): ?>
                    <tr>
                        <td>
                            <?php echo esc_html($plugin['name']); ?>
                            <?php if (!empty($plugin['mu'])): ?>
                                <span class="core-set__muted">mu</span>
                            <?php elseif (empty($plugin['active'])): ?>
                                <span class="core-set__muted"><?php esc_html_e('nieaktywna', 'core'); ?></span>
                            <?php endif; ?>
                        </td>
                        <td class="core-report__num"><?php echo esc_html((string) $plugin['version']); ?></td>
                        <td class="core-report__num"><?php echo $plugin['update'] !== null ? $pill('→ ' . $plugin['update'], 'off') : ''; ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </section>

    <section class="core-set__card">
        <header class="core-set__head"><h3><span class="dashicons dashicons-shield" aria-hidden="true"></span><?php esc_html_e('Zabezpieczenia', 'core'); ?></h3></header>
        <div class="core-report__rows">
            <?php
            $row('Wordfence', $hardening['firewall'] !== null ? esc_html((string) $hardening['firewall']) : '<span class="core-set__muted">' . esc_html__('brak', 'core') . '</span>');
            $row(__('Ostatni skan', 'core'), $hardening['lastScan'] ? esc_html($when((string) $hardening['lastScan'])) : '<span class="core-set__muted">—</span>');
            $row(__('2FA administratorów', 'core'), $yesNo($hardening['twoFactorAdmins'] ?? null));
            $row(__('Blokada administratorów', 'core'), $yesNo($hardening['adminLock'] ?? null));
            $row(__('Rejestracja otwarta', 'core'), $yesNo($hardening['registration'] ?? null, false));
            $row(__('Domyślna rola', 'core'), esc_html((string) ($hardening['defaultRole'] ?? '—')));
            $row(__('Edycja plików w panelu', 'core'), $yesNo($hardening['fileEdit'] ?? null, false));
            $row(__('Błędy PHP widoczne', 'core'), $yesNo($hardening['debugDisplay'] ?? null, false));
            $row(__('PHP w uploads', 'core'), match ($hardening['uploadsPhp'] ?? null) {
                'blocked' => $pill(__('zablokowane', 'core'), 'on'),
                'executes' => $pill(__('uruchamia się', 'core'), 'off'),
                default => '<span class="core-set__muted">' . esc_html__('jeszcze nie sprawdzone', 'core') . '</span>',
            });
            $row(__('Hasło bazy dostępne z WWW', 'core'), $yesNo($hardening['secretsInDocroot'] ?? null, false));
            $row(__('Pingbacki zamknięte', 'core'), $yesNo($hardening['pingbacks'] ?? null));
            $row(__('Adres logowania', 'core'), !empty($hardening['loginSlug']) ? '<code>/' . esc_html((string) $hardening['loginSlug']) . '/</code>' : $pill('wp-login.php', 'off'));

            foreach ((array) ($hardening['configFiles'] ?? []) as $file) {
                $bad = !empty($file['worldWritable']) || !empty($file['groupWritable']);
                $row((string) $file['file'], '<code>' . esc_html((string) $file['mode']) . '</code> ' . ($bad ? $pill(__('zapis dla grupy / wszystkich', 'core'), 'off') : ''));
            }
            ?>
        </div>
    </section>

    <section class="core-set__card">
        <header class="core-set__head">
            <h3><span class="dashicons dashicons-email-alt" aria-hidden="true"></span><?php esc_html_e('Formularze', 'core'); ?></h3>
            <?php if (!empty($forms['cf7'])): ?>
                <?php echo $pill('Contact Form 7 ' . $forms['cf7']); ?>
            <?php endif; ?>
        </header>

        <?php if (array_filter(array_map(static fn ($form): int => (int) ($form['failed'] ?? 0), (array) ($forms['items'] ?? [])))): ?>
            <!-- failures dealt with: marked fixed from the server -->
            <p class="core-report__cli"><span class="core-set__muted"><?php esc_html_e('błędy naprawione – oznacz je', 'core'); ?></span><span class="core-cli-box"><button type="button" class="core-cli" data-copy="wp projects-report --resolve-forms" title="<?php esc_attr_e('Kliknij, aby skopiować', 'core'); ?>">wp projects-report --resolve-forms<span class="dashicons dashicons-admin-page" aria-hidden="true"></span></button><button type="button" class="core-cli-run" data-run="resolve-forms" data-nonce="<?php echo esc_attr(wp_create_nonce('core_run')); ?>" data-confirm="<?php esc_attr_e('Oznaczyć błędy wszystkich formularzy jako naprawione?', 'core'); ?>" title="<?php esc_attr_e('Uruchom', 'core'); ?>" aria-label="<?php esc_attr_e('Uruchom: wp projects-report --resolve-forms', 'core'); ?>"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7 4.5v15l13-7.5z"/></svg></button></span></p>
        <?php endif; ?>

        <?php if (empty($forms['items'])): ?>
            <p class="core-set__muted"><?php esc_html_e('Brak formularzy Contact Form 7.', 'core'); ?></p>
        <?php else: ?>
            <?php foreach ((array) $forms['items'] as $form): ?>
                <div class="core-report__form">
                    <div class="core-report__form-head">
                        <strong><?php echo esc_html((string) $form['title']); ?></strong>
                        <span>
                            <?php
                            /* translators: %d: sent in 30 days */
                            echo $pill(sprintf(__('wysłane %d', 'core'), (int) $form['sent']), 'on');
                            echo ' ' . $pill(sprintf(__('błędy %d', 'core'), (int) $form['failed']), (int) $form['failed'] ? 'off' : '');
                            echo ' ' . $pill(sprintf(__('spam %d', 'core'), (int) $form['spam']));
                            ?>
                        </span>
                    </div>
                    <span class="core-set__muted"><?php echo esc_html(sprintf(__('do: %s · 30 dni', 'core'), (string) $form['recipient'])); ?></span>
                    <?php if (!empty($form['configErrors'])): ?>
                        <ul class="core-report__errors">
                            <?php foreach ((array) $form['configErrors'] as $error): ?>
                                <li><?php echo esc_html((string) $error); ?></li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
        <div class="core-report__rows">
            <?php $row('reCAPTCHA', $yesNo((bool) ($forms['recaptcha'] ?? false))); ?>
        </div>
    </section>

    <section class="core-set__card">
        <header class="core-set__head">
            <h3><span class="dashicons dashicons-groups" aria-hidden="true"></span><?php esc_html_e('Użytkownicy', 'core'); ?> <code><?php echo esc_html(number_format_i18n((int) ($users['total'] ?? 0))); ?></code></h3>
            <?php echo $pill(sprintf(__('online: %s', 'core'), number_format_i18n((int) ($users['online'] ?? 0))), (int) ($users['online'] ?? 0) ? 'on' : ''); ?>
        </header>
        <div class="core-report__rows">
            <?php foreach ((array) ($users['roles'] ?? []) as $role) {
                $row((string) $role['name'], esc_html(number_format_i18n((int) $role['count'])));
            } ?>
        </div>
    </section>

    <section class="core-set__card">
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
            <div class="core-report__rows">
                <?php foreach ($missing as $item) {
                    $row((string) $item['name'], '<span class="core-set__muted">' . esc_html($item['type'] === 'theme' ? __('motyw', 'core') : __('wtyczka', 'core')) . '</span>');
                } ?>
            </div>
        <?php else: ?>
            <p class="core-set__muted"><?php esc_html_e('Wszystko przetłumaczone.', 'core'); ?></p>
        <?php endif; ?>
    </section>
</div>

<details class="core-set__card core-report__raw">
    <summary><?php esc_html_e('Cały raport (JSON)', 'core'); ?></summary>
    <pre><?php echo esc_html((string) wp_json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)); ?></pre>
</details>
