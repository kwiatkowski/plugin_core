<?php
/**
 * Dashboard widget „Historia” (Core\Addons\History\History::renderWidget) – in the look of „Informacje o serwisie”:
 * today and the last 7 days in the header, the latest events under it (10 a page, a pager), new ones coming in by
 * themselves (addons/history/assets/history.js). Administrators: everything, with addresses; the others – content
 * and media only.
 *
 * @var bool $admin
 * @var array{today: array{events: int, people: int, warnings: int}, week: array{events: int, people: int, warnings: int}} $stats
 * @var string $all – the tab, for administrators
 * @var array $initial – the first page (History::listData), drawn by the script without asking
 */

if (!defined('ABSPATH')) {
    exit;
}

$period = static function (string $label, array $numbers) use ($admin): void {
    $plural = [\Core\Addons\History\Log::class, 'plural'];
    $events = $admin
        ? $plural($numbers['events'], [__('zdarzenie', 'core'), __('zdarzenia', 'core'), __('zdarzeń', 'core')])
        : $plural($numbers['events'], [__('zmiana w treści', 'core'), __('zmiany w treści', 'core'), __('zmian w treści', 'core')]);
    ?>
    <div class="core-history__period">
        <span class="core-info__eyebrow"><?php echo esc_html($label); ?></span>
        <div class="core-history__stats">
            <span><b data-stat="events"><?php echo esc_html(number_format_i18n($numbers['events'])); ?></b> <span data-word="events"><?php echo esc_html($events); ?></span></span>
            <span class="core-history__stat--people"><b data-stat="people"><?php echo esc_html(number_format_i18n($numbers['people'])); ?></b> <span data-word="people"><?php echo esc_html($plural($numbers['people'], [__('osoba', 'core'), __('osoby', 'core'), __('osób', 'core')])); ?></span></span>
            <?php if ($admin): ?>
                <span class="core-history__stat-warnings<?php echo $numbers['warnings'] ? ' core-history__stat--warn' : ''; ?>" role="button" tabindex="0" title="<?php esc_attr_e('Ostrzeżenia i błędy: nieudane logowania, blokady, kosz i usunięcia, wyłączone wtyczki, zmiany ról – kliknij, by pokazać tylko je', 'core'); ?>"><b data-stat="warnings"><?php echo esc_html(number_format_i18n($numbers['warnings'])); ?></b> <span data-word="warnings"><?php echo esc_html($plural($numbers['warnings'], [__('ostrzeżenie', 'core'), __('ostrzeżenia', 'core'), __('ostrzeżeń', 'core')])); ?></span></span>
            <?php endif; ?>
        </div>
    </div>
    <?php
};
?>

<div class="core-info core-history core-history--widget" data-mode="widget">
    <script type="application/json" class="core-history__initial"><?php echo wp_json_encode($initial, JSON_HEX_TAG | JSON_HEX_AMP); ?></script>
    <div class="core-info__header core-history__hero">
        <div class="core-history__periods" data-period="today"><?php $period(__('Dziś', 'core'), $stats['today']); ?></div>
        <span class="core-history__sep" aria-hidden="true"></span>
        <div class="core-history__periods" data-period="week"><?php $period(__('7 dni', 'core'), $stats['week']); ?></div>
    </div>

    <div class="core-history__main">
        <?php if ($admin): ?>
            <!-- the kinds on the left, the day and the person on the right (only those on the list) -->
            <div class="core-history__bar core-filterbar">
                <div class="core-history__chips core-filterbar__chips" role="tablist" aria-label="<?php esc_attr_e('Rodzaj zdarzeń', 'core'); ?>"></div>
                <!-- a narrow widget: the kinds in a dropdown instead of the chips (.core-filterbar, assets/css/dropdown.css) -->
                <div class="core-dropdown core-history__kind core-filterbar__kind">
                    <button type="button" class="core-dropdown__toggle" aria-haspopup="listbox" aria-expanded="false"></button>
                    <div class="core-dropdown__list" role="listbox" hidden></div>
                </div>
                <div class="core-dropdowns">
                <div class="core-dropdown core-history__date" hidden>
                    <button type="button" class="core-dropdown__toggle" aria-haspopup="listbox" aria-expanded="false"></button>
                    <div class="core-dropdown__list" role="listbox" hidden></div>
                </div>
                <div class="core-dropdown core-history__who" hidden>
                    <button type="button" class="core-dropdown__toggle" aria-haspopup="listbox" aria-expanded="false"></button>
                    <div class="core-dropdown__list" role="listbox" hidden></div>
                </div>
                <div class="core-dropdown core-history__marks" hidden>
                    <button type="button" class="core-dropdown__toggle" aria-haspopup="listbox" aria-expanded="false"></button>
                    <div class="core-dropdown__list" role="listbox" hidden></div>
                </div>
                <button type="button" class="core-dropdowns__clear" title="<?php esc_attr_e('Wyczyść filtry', 'core'); ?>" aria-label="<?php esc_attr_e('Wyczyść filtry', 'core'); ?>" hidden><span class="dashicons dashicons-no-alt" aria-hidden="true"></span></button>
                </div>
            </div>
        <?php endif; ?>
        <button type="button" class="core-history__fresh" hidden></button>
        <div class="core-history__list" aria-live="polite">
        </div>
        <nav class="core-history__pager core-pager" aria-label="<?php esc_attr_e('Strony historii', 'core'); ?>" hidden></nav>
    </div>

    <div class="core-info__footer">
        <?php if (!$admin): ?>
            <span class="core-info__note"><?php esc_html_e('tylko treści i media – bez logowań, adresów IP, wtyczek i ustawień', 'core'); ?></span>
        <?php endif; ?>

        <?php if ($all): ?>
            <a class="core-info__button core-info__settings" href="<?php echo esc_url($all); ?>">
                <span class="dashicons dashicons-backup" aria-hidden="true"></span><?php esc_html_e('Historia', 'core'); ?>
            </a>
        <?php endif; ?>
    </div>
</div>
<script>window.coreHistoryStart && window.coreHistoryStart(document.currentScript.previousElementSibling);</script>
