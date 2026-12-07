<?php
/**
 * Settings → _Core → Historia: the events (Core\Addons\History\History::renderTab) – the list itself is drawn by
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
    '1' => __('Dziś', 'core'),
    '7' => __('Ostatnie 7 dni', 'core'),
    '30' => __('Ostatnie 30 dni', 'core'),
    '90' => __('Ostatnie 90 dni', 'core'),
    '0' => __('Cała historia', 'core'),
    'custom' => __('Własne daty', 'core'),
];

$choices = static function (string $name, array $options, string $none): void {
    ?>
    <div class="core-set__choices core-history__choices" data-filter="<?php echo esc_attr($name); ?>" data-none="<?php echo esc_attr($none); ?>" data-all="<?php echo esc_attr($none); ?>">
        <button type="button" class="core-set__choices-toggle" aria-haspopup="listbox" aria-expanded="false">
            <span class="core-set__choices-text"><?php echo esc_html($none); ?></span>
            <span class="core-set__choices-count"></span>
            <span class="dashicons dashicons-arrow-down-alt2 core-accounts__caret" aria-hidden="true"></span>
        </button>
        <div class="core-set__choices-list" role="listbox" aria-multiselectable="true" hidden>
            <?php foreach ($options as $value => $label): ?>
                <label class="core-set__choice">
                    <input type="checkbox" value="<?php echo esc_attr((string) $value); ?>">
                    <span class="core-set__choice-box" aria-hidden="true"></span>
                    <span class="core-set__choice-label"><?php echo esc_html((string) $label); ?></span>
                </label>
            <?php endforeach; ?>
        </div>
    </div>
    <?php
};
?>

<section class="core-set__card core-history" data-mode="tab">
    <header class="core-set__head">
        <h3><?php esc_html_e('Zdarzenia', 'core'); ?></h3>
    </header>
    <p class="core-set__section-about"><?php esc_html_e('Kto, co i kiedy zmienił na stronie. Nowe zdarzenia wskakują na górę same (co 30 s, podświetlone); filtry i strony – bez przeładowania.', 'core'); ?></p>

    <div class="core-history__filters">
        <label class="core-accounts__search-box core-history__search-box">
            <span class="dashicons dashicons-search" aria-hidden="true"></span>
            <span class="screen-reader-text"><?php esc_html_e('Szukaj w historii', 'core'); ?></span>
            <input type="search" class="core-accounts__search core-history__search" placeholder="<?php echo esc_attr($admin ? __('Szukaj: tytuł, login, adres IP…', 'core') : __('Szukaj: tytuł, login…', 'core')); ?>" autocomplete="off" spellcheck="false">
        </label>

        <label class="core-accounts__filter-box core-history__period-box">
            <span class="screen-reader-text"><?php esc_html_e('Okres', 'core'); ?></span>
            <select class="core-accounts__filter core-history__period">
                <?php foreach ($periods as $value => $label): ?>
                    <option value="<?php echo esc_attr((string) $value); ?>"<?php selected((string) $value, '7'); ?>><?php echo esc_html($label); ?></option>
                <?php endforeach; ?>
            </select>
        </label>

        <?php if ($admin): ?>
            <button type="button" class="core-history__toggle" aria-expanded="false" aria-controls="core-history-panel">
                <span class="dashicons dashicons-filter" aria-hidden="true"></span><?php esc_html_e('Filtry', 'core'); ?>
                <span class="core-history__badge-count" hidden></span>
                <span class="dashicons dashicons-arrow-down-alt2 core-accounts__caret" aria-hidden="true"></span>
            </button>

            <a class="core-history__csv" href="<?php echo esc_url($csv); ?>" data-base="<?php echo esc_url($csv); ?>">
                <span class="dashicons dashicons-download" aria-hidden="true"></span><?php esc_html_e('Eksport CSV', 'core'); ?>
            </a>

            <!-- „Filtry”: a dropdown over the list, as wide as the card, in the graphite of _Core's dropdowns -->
            <div class="core-history__panel" id="core-history-panel" hidden>
                <div class="core-history__row">
                    <span class="core-history__label"><?php esc_html_e('Użytkownicy', 'core'); ?></span>
                    <div>
                        <?php $choices('users', array_combine($logins, $logins) ?: [], __('Wszyscy użytkownicy', 'core')); ?>
                        <label class="core-set__choice core-history__check">
                            <input type="checkbox" class="core-history__hide-me">
                            <span class="core-set__choice-box" aria-hidden="true"></span>
                            <?php esc_html_e('Ukryj moje zdarzenia', 'core'); ?>
                        </label>
                    </div>
                </div>

                <div class="core-history__row">
                    <span class="core-history__label"><?php esc_html_e('Role', 'core'); ?></span>
                    <div>
                        <?php $choices('roles', $roles, __('Wszystkie role', 'core')); ?>
                        <p class="core-history__hint"><?php esc_html_e('rola w chwili zdarzenia', 'core'); ?></p>
                    </div>
                </div>

                <div class="core-history__row">
                    <span class="core-history__label"><?php esc_html_e('Poziom', 'core'); ?></span>
                    <div class="core-history__seg" role="radiogroup" aria-label="<?php esc_attr_e('Poziom', 'core'); ?>">
                        <?php foreach (['' => __('Wszystkie', 'core'), 'info' => __('Informacje', 'core'), 'warning' => __('Ostrzeżenia', 'core'), 'error' => __('Błędy', 'core')] as $value => $label): ?>
                            <button type="button" role="radio" aria-checked="<?php echo $value === '' ? 'true' : 'false'; ?>" data-level="<?php echo esc_attr($value); ?>"<?php echo $value === '' ? ' class="is-on"' : ''; ?>><?php echo esc_html($label); ?></button>
                        <?php endforeach; ?>
                    </div>
                </div>

                <div class="core-history__row">
                    <span class="core-history__label"><?php esc_html_e('Oznaczenie', 'core'); ?></span>
                    <div class="core-history__seg" role="radiogroup" aria-label="<?php esc_attr_e('Oznaczenie', 'core'); ?>">
                        <?php foreach (['' => __('Wszystkie', 'core'), 'any' => __('Oznaczone', 'core'), 'ok' => __('OK', 'core'), 'suspicious' => __('Podejrzane', 'core'), 'unclear' => __('Do wyjaśnienia', 'core'), 'none' => __('Bez oznaczenia', 'core')] as $value => $label): ?>
                            <button type="button" role="radio" aria-checked="<?php echo $value === '' ? 'true' : 'false'; ?>" data-mark="<?php echo esc_attr($value); ?>"<?php echo $value === '' ? ' class="is-on"' : ''; ?>><?php echo esc_html($label); ?></button>
                        <?php endforeach; ?>
                    </div>
                </div>

                <div class="core-history__row">
                    <label class="core-history__label" for="core-history-source"><?php esc_html_e('Źródło', 'core'); ?></label>
                    <div>
                        <select id="core-history-source" class="core-history__source">
                            <option value=""><?php esc_html_e('Wszystkie źródła', 'core'); ?></option>
                            <?php foreach ($sources as $value => $label): ?>
                                <option value="<?php echo esc_attr($value); ?>"><?php echo esc_html($label); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="core-history__row">
                    <label class="core-history__label" for="core-history-ip"><?php esc_html_e('Adres IP', 'core'); ?></label>
                    <div>
                        <input type="text" id="core-history-ip" class="core-history__input core-history__ip" placeholder="<?php esc_attr_e('adres albo zakres, np. 83.24.0.0/16', 'core'); ?>" autocomplete="off" spellcheck="false">
                    </div>
                </div>

                <div class="core-history__row">
                    <label class="core-history__label" for="core-history-object"><?php esc_html_e('Obiekt', 'core'); ?></label>
                    <div>
                        <input type="text" id="core-history-object" class="core-history__input core-history__object" placeholder="<?php esc_attr_e('tytuł, nazwa pliku albo ID', 'core'); ?>" autocomplete="off" spellcheck="false">
                    </div>
                </div>

                <div class="core-history__row">
                    <span class="core-history__label"><?php esc_html_e('Własne daty', 'core'); ?></span>
                    <div class="core-history__dates">
                        <input type="date" class="core-history__input core-history__from" aria-label="<?php esc_attr_e('od', 'core'); ?>">
                        <span>–</span>
                        <input type="date" class="core-history__input core-history__to" aria-label="<?php esc_attr_e('do', 'core'); ?>">
                    </div>
                </div>

                <div class="core-history__panel-foot">
                    <span class="core-history__hint"><?php esc_html_e('filtry działają od razu, bez przycisku „Zastosuj”', 'core'); ?></span>
                    <button type="button" class="core-history__clear"><?php esc_html_e('Wyczyść filtry', 'core'); ?></button>
                </div>
            </div>
        <?php endif; ?>
    </div>

    <div class="core-history__chips" role="tablist" aria-label="<?php esc_attr_e('Rodzaj zdarzeń', 'core'); ?>"></div>
    <button type="button" class="core-history__fresh" hidden></button>
    <div class="core-history__list" aria-live="polite">
        <p class="core-history__empty"><?php esc_html_e('Wczytuję…', 'core'); ?></p>
    </div>
    <nav class="core-history__pager core-pager" aria-label="<?php esc_attr_e('Strony historii', 'core'); ?>" hidden></nav>
</section>
