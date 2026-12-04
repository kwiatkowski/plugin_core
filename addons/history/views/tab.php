<?php
/**
 * Settings → _Core → Historia: the events (MKCore\Addons\History\History::renderTab) – the list itself is drawn by
 * addons/history/assets/history.js: search, the period, „Filtry” (a dropdown over the list), the chips, pages, new
 * events every 30 s.
 *
 * @var bool $admin
 * @var array<string, string> $roles
 * @var list<string> $logins
 * @var array<string, string> $types
 * @var array<string, string> $sources
 * @var string $csv
 */

if (!defined('ABSPATH')) {
    exit;
}

$periods = [
    '1' => __('Dziś', 'mk-core'),
    '7' => __('Ostatnie 7 dni', 'mk-core'),
    '30' => __('Ostatnie 30 dni', 'mk-core'),
    '90' => __('Ostatnie 90 dni', 'mk-core'),
    '0' => __('Cała historia', 'mk-core'),
    'custom' => __('Własne daty', 'mk-core'),
];

$choices = static function (string $name, array $options, string $none): void {
    ?>
    <div class="mk-core-set__choices core-history__choices" data-filter="<?php echo esc_attr($name); ?>" data-none="<?php echo esc_attr($none); ?>" data-all="<?php echo esc_attr($none); ?>">
        <button type="button" class="mk-core-set__choices-toggle" aria-haspopup="listbox" aria-expanded="false">
            <span class="mk-core-set__choices-text"><?php echo esc_html($none); ?></span>
            <span class="mk-core-set__choices-count"></span>
            <span class="dashicons dashicons-arrow-down-alt2 mk-core-accounts__caret" aria-hidden="true"></span>
        </button>
        <div class="mk-core-set__choices-list" role="listbox" aria-multiselectable="true" hidden>
            <?php foreach ($options as $value => $label): ?>
                <label class="mk-core-set__choice">
                    <input type="checkbox" value="<?php echo esc_attr((string) $value); ?>">
                    <span class="mk-core-set__choice-box" aria-hidden="true"></span>
                    <span class="mk-core-set__choice-label"><?php echo esc_html((string) $label); ?></span>
                </label>
            <?php endforeach; ?>
        </div>
    </div>
    <?php
};
?>

<section class="mk-core-set__card core-history" data-mode="tab">
    <header class="mk-core-set__head">
        <h3><?php esc_html_e('Zdarzenia', 'mk-core'); ?></h3>
    </header>
    <p class="mk-core-set__section-about"><?php esc_html_e('Kto, co i kiedy zmienił na stronie. Nowe zdarzenia wskakują na górę same (co 30 s, podświetlone); filtry i strony – bez przeładowania.', 'mk-core'); ?></p>

    <div class="core-history__filters">
        <label class="mk-core-accounts__search-box core-history__search-box">
            <span class="dashicons dashicons-search" aria-hidden="true"></span>
            <span class="screen-reader-text"><?php esc_html_e('Szukaj w historii', 'mk-core'); ?></span>
            <input type="search" class="mk-core-accounts__search core-history__search" placeholder="<?php echo esc_attr($admin ? __('Szukaj: tytuł, login, adres IP…', 'mk-core') : __('Szukaj: tytuł, login…', 'mk-core')); ?>" autocomplete="off" spellcheck="false">
        </label>

        <label class="mk-core-accounts__filter-box core-history__period-box">
            <span class="screen-reader-text"><?php esc_html_e('Okres', 'mk-core'); ?></span>
            <select class="mk-core-accounts__filter core-history__period">
                <?php foreach ($periods as $value => $label): ?>
                    <option value="<?php echo esc_attr((string) $value); ?>"<?php selected((string) $value, '7'); ?>><?php echo esc_html($label); ?></option>
                <?php endforeach; ?>
            </select>
        </label>

        <?php if ($admin): ?>
            <button type="button" class="core-history__toggle" aria-expanded="false" aria-controls="core-history-panel">
                <span class="dashicons dashicons-filter" aria-hidden="true"></span><?php esc_html_e('Filtry', 'mk-core'); ?>
                <span class="core-history__badge-count" hidden></span>
                <span class="dashicons dashicons-arrow-down-alt2 mk-core-accounts__caret" aria-hidden="true"></span>
            </button>

            <a class="core-history__csv" href="<?php echo esc_url($csv); ?>" data-base="<?php echo esc_url($csv); ?>">
                <span class="dashicons dashicons-download" aria-hidden="true"></span><?php esc_html_e('Eksport CSV', 'mk-core'); ?>
            </a>

            <!-- „Filtry”: a dropdown over the list, as wide as the card, in the graphite of _Core's dropdowns -->
            <div class="core-history__panel" id="core-history-panel" hidden>
                <div class="core-history__row">
                    <span class="core-history__label"><?php esc_html_e('Użytkownicy', 'mk-core'); ?></span>
                    <div>
                        <?php $choices('users', array_combine($logins, $logins) ?: [], __('Wszyscy użytkownicy', 'mk-core')); ?>
                        <label class="mk-core-set__choice core-history__check">
                            <input type="checkbox" class="core-history__hide-me">
                            <span class="mk-core-set__choice-box" aria-hidden="true"></span>
                            <?php esc_html_e('Ukryj moje zdarzenia', 'mk-core'); ?>
                        </label>
                    </div>
                </div>

                <div class="core-history__row">
                    <span class="core-history__label"><?php esc_html_e('Role', 'mk-core'); ?></span>
                    <div>
                        <?php $choices('roles', $roles, __('Wszystkie role', 'mk-core')); ?>
                        <p class="core-history__hint"><?php esc_html_e('rola w chwili zdarzenia', 'mk-core'); ?></p>
                    </div>
                </div>

                <div class="core-history__row">
                    <span class="core-history__label"><?php esc_html_e('Poziom', 'mk-core'); ?></span>
                    <div class="core-history__seg" role="radiogroup" aria-label="<?php esc_attr_e('Poziom', 'mk-core'); ?>">
                        <?php foreach (['' => __('Wszystkie', 'mk-core'), 'info' => __('Informacje', 'mk-core'), 'warning' => __('Ostrzeżenia', 'mk-core'), 'error' => __('Błędy', 'mk-core')] as $value => $label): ?>
                            <button type="button" role="radio" aria-checked="<?php echo $value === '' ? 'true' : 'false'; ?>" data-level="<?php echo esc_attr($value); ?>"<?php echo $value === '' ? ' class="is-on"' : ''; ?>><?php echo esc_html($label); ?></button>
                        <?php endforeach; ?>
                    </div>
                </div>

                <div class="core-history__row">
                    <label class="core-history__label" for="core-history-source"><?php esc_html_e('Źródło', 'mk-core'); ?></label>
                    <div>
                        <select id="core-history-source" class="core-history__source">
                            <option value=""><?php esc_html_e('Wszystkie źródła', 'mk-core'); ?></option>
                            <?php foreach ($sources as $value => $label): ?>
                                <option value="<?php echo esc_attr($value); ?>"><?php echo esc_html($label); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="core-history__row">
                    <label class="core-history__label" for="core-history-ip"><?php esc_html_e('Adres IP', 'mk-core'); ?></label>
                    <div>
                        <input type="text" id="core-history-ip" class="core-history__input core-history__ip" placeholder="<?php esc_attr_e('adres albo zakres, np. 83.24.0.0/16', 'mk-core'); ?>" autocomplete="off" spellcheck="false">
                    </div>
                </div>

                <div class="core-history__row">
                    <label class="core-history__label" for="core-history-object"><?php esc_html_e('Obiekt', 'mk-core'); ?></label>
                    <div>
                        <input type="text" id="core-history-object" class="core-history__input core-history__object" placeholder="<?php esc_attr_e('tytuł, nazwa pliku albo ID', 'mk-core'); ?>" autocomplete="off" spellcheck="false">
                    </div>
                </div>

                <div class="core-history__row">
                    <span class="core-history__label"><?php esc_html_e('Własne daty', 'mk-core'); ?></span>
                    <div class="core-history__dates">
                        <input type="date" class="core-history__input core-history__from" aria-label="<?php esc_attr_e('od', 'mk-core'); ?>">
                        <span>–</span>
                        <input type="date" class="core-history__input core-history__to" aria-label="<?php esc_attr_e('do', 'mk-core'); ?>">
                    </div>
                </div>

                <div class="core-history__panel-foot">
                    <span class="core-history__hint"><?php esc_html_e('filtry działają od razu, bez przycisku „Zastosuj”', 'mk-core'); ?></span>
                    <button type="button" class="core-history__clear"><?php esc_html_e('Wyczyść filtry', 'mk-core'); ?></button>
                </div>
            </div>
        <?php endif; ?>
    </div>

    <div class="core-history__chips" role="tablist" aria-label="<?php esc_attr_e('Rodzaj zdarzeń', 'mk-core'); ?>"></div>
    <button type="button" class="core-history__fresh" hidden></button>
    <div class="core-history__list" aria-live="polite">
        <p class="core-history__empty"><?php esc_html_e('Wczytuję…', 'mk-core'); ?></p>
    </div>
    <nav class="core-history__pager" aria-label="<?php esc_attr_e('Strony historii', 'mk-core'); ?>" hidden></nav>
</section>
