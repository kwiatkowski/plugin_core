<?php
/**
 * Dashboard widget „Historia” (MKCore\Addons\History\History::renderWidget) – in the look of „Informacje o serwisie”:
 * today and the last 7 days in the header, the latest events under it (10 a page, a pager), new ones coming in by
 * themselves (addons/history/assets/history.js). Administrators: everything, with addresses; the others – content
 * and media only.
 *
 * @var bool $admin
 * @var array{today: array{events: int, people: int, warnings: int}, week: array{events: int, people: int, warnings: int}} $stats
 * @var string $all – the tab, for administrators
 */

if (!defined('ABSPATH')) {
    exit;
}

$period = static function (string $label, array $numbers) use ($admin): void {
    $plural = [\MKCore\Addons\History\Log::class, 'plural'];
    $events = $admin
        ? $plural($numbers['events'], [__('zdarzenie', 'mk-core'), __('zdarzenia', 'mk-core'), __('zdarzeń', 'mk-core')])
        : $plural($numbers['events'], [__('zmiana w treści', 'mk-core'), __('zmiany w treści', 'mk-core'), __('zmian w treści', 'mk-core')]);
    ?>
    <div class="core-history__period">
        <span class="mk-core-info__eyebrow"><?php echo esc_html($label); ?></span>
        <div class="core-history__stats">
            <span><b data-stat="events"><?php echo esc_html(number_format_i18n($numbers['events'])); ?></b> <span data-word="events"><?php echo esc_html($events); ?></span></span>
            <span class="core-history__stat--people"><b data-stat="people"><?php echo esc_html(number_format_i18n($numbers['people'])); ?></b> <span data-word="people"><?php echo esc_html($plural($numbers['people'], [__('osoba', 'mk-core'), __('osoby', 'mk-core'), __('osób', 'mk-core')])); ?></span></span>
            <?php if ($admin): ?>
                <span class="core-history__stat-warnings<?php echo $numbers['warnings'] ? ' core-history__stat--warn' : ''; ?>" role="button" tabindex="0" title="<?php esc_attr_e('Ostrzeżenia i błędy: nieudane logowania, blokady, kosz i usunięcia, wyłączone wtyczki, zmiany ról – kliknij, by pokazać tylko je', 'mk-core'); ?>"><b data-stat="warnings"><?php echo esc_html(number_format_i18n($numbers['warnings'])); ?></b> <span data-word="warnings"><?php echo esc_html($plural($numbers['warnings'], [__('ostrzeżenie', 'mk-core'), __('ostrzeżenia', 'mk-core'), __('ostrzeżeń', 'mk-core')])); ?></span></span>
            <?php endif; ?>
        </div>
    </div>
    <?php
};
?>

<div class="mk-core-info core-history core-history--widget" data-mode="widget">
    <div class="mk-core-info__header core-history__hero">
        <div class="core-history__periods" data-period="today"><?php $period(__('Dziś', 'mk-core'), $stats['today']); ?></div>
        <span class="core-history__sep" aria-hidden="true"></span>
        <div class="core-history__periods" data-period="week"><?php $period(__('7 dni', 'mk-core'), $stats['week']); ?></div>
    </div>

    <div class="core-history__main">
        <?php if ($admin): ?>
            <!-- the kinds on the left, the person on the right (only those on the list) -->
            <div class="core-history__bar">
                <div class="core-history__chips" role="tablist" aria-label="<?php esc_attr_e('Rodzaj zdarzeń', 'mk-core'); ?>"></div>
                <div class="core-history__person" hidden>
                    <button type="button" class="core-history__person-toggle" aria-haspopup="listbox" aria-expanded="false"></button>
                    <div class="core-history__person-list" role="listbox" hidden></div>
                </div>
            </div>
        <?php endif; ?>
        <button type="button" class="core-history__fresh" hidden></button>
        <div class="core-history__list" aria-live="polite">
            <p class="core-history__empty"><?php esc_html_e('Wczytuję…', 'mk-core'); ?></p>
        </div>
        <nav class="core-history__pager" aria-label="<?php esc_attr_e('Strony historii', 'mk-core'); ?>" hidden></nav>
    </div>

    <div class="mk-core-info__footer">
        <?php if (!$admin): ?>
            <span class="mk-core-info__note"><?php esc_html_e('tylko treści i media – bez logowań, adresów IP, wtyczek i ustawień', 'mk-core'); ?></span>
        <?php endif; ?>

        <?php if ($all): ?>
            <a class="mk-core-info__button mk-core-info__settings" href="<?php echo esc_url($all); ?>">
                <span class="dashicons dashicons-backup" aria-hidden="true"></span><?php esc_html_e('Historia', 'mk-core'); ?>
            </a>
        <?php endif; ?>
    </div>
</div>
