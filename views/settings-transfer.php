<?php
/**
 * Settings → _Core: the „Synchronizacja” menu next to the tabs – the scope chosen up top (Całość – the whole plugin, or
 * the tab shown, when it has settings; that one by default) as a code to copy and paste into _Core on another environment or another project, or straight to / from the
 * other environments (Core\Support\Transfer). assets/js/transfer.js does the work.
 *
 * @var string $scope            the tab's: "all" (Przegląd), a module's id, '' (a tab without settings – only Całość)
 * @var string $scopeName        what the tab's scope is called
 * @var string $scopeLabel       the tab's name
 * @var string $allName          what Całość is
 * @var array<string, string> $targets env => base URL
 * @var bool $syncKey            CORE_SYNC_KEY is set
 */

use Core\Modules\Environment\EnvSwitcher;

if (!defined('ABSPATH')) {
    exit;
}

$label = static fn (string $env): string => strtolower(EnvSwitcher::ENVIRONMENTS[$env]['label'] ?? $env);
$color = static fn (string $env): string => EnvSwitcher::ENVIRONMENTS[$env]['color'] ?? '#8c8f94';
?>

<?php $tabScope = $scope !== 'all' ? $scope : ''; ?>
<details class="core-transfer" data-scope="<?php echo esc_attr($tabScope ?: 'all'); ?>" data-all-name="<?php echo esc_attr($allName); ?>" data-nonce="<?php echo esc_attr(wp_create_nonce('core_transfer')); ?>">
    <summary class="core-transfer__toggle">
        <span class="dashicons dashicons-update" aria-hidden="true"></span><?php esc_html_e('Synchronizacja', 'core'); ?>
        <span class="dashicons dashicons-arrow-down-alt2 core-transfer__caret" aria-hidden="true"></span>
    </summary>

    <div class="core-transfer__menu">
        <!-- the scope: everything, or the tab shown (when it has settings) – what Eksportuj, Importuj, Wyślij and Pobierz move -->
        <div class="core-transfer__scopes" role="radiogroup" aria-label="<?php esc_attr_e('Zakres', 'core'); ?>">
            <label class="core-transfer__scope-option">
                <input type="radio" name="core-transfer-scope" value="all" <?php checked($tabScope === ''); ?>>
                <span><span class="dashicons dashicons-admin-site-alt3" aria-hidden="true"></span><?php esc_html_e('Całość', 'core'); ?></span>
            </label>
            <label class="core-transfer__scope-option" data-tab-scope<?php echo $tabScope === '' ? ' hidden' : ''; ?>>
                <input type="radio" name="core-transfer-scope" value="<?php echo esc_attr($tabScope); ?>" <?php checked($tabScope !== ''); ?>>
                <span><span class="dashicons dashicons-index-card" aria-hidden="true"></span><span class="core-transfer__scope-label"><?php echo esc_html($scopeLabel); ?></span></span>
            </label>
        </div>
        <p class="core-transfer__scope"><?php echo esc_html($tabScope !== '' ? $scopeName : $allName); ?></p>

        <div class="core-transfer__group">
            <span class="core-transfer__heading"><span class="dashicons dashicons-editor-code" aria-hidden="true"></span><?php esc_html_e('Kod', 'core'); ?></span>
            <button type="button" class="core-transfer__item" data-op="export" aria-expanded="false">
                <span class="dashicons dashicons-upload" aria-hidden="true"></span><?php esc_html_e('Eksportuj', 'core'); ?>
            </button>
            <!-- the exported code – the icon in its corner copies it -->
            <div class="core-transfer__copied" hidden>
                <div class="core-transfer__box">
                    <label class="screen-reader-text" for="core-transfer-copied"><?php esc_html_e('Kod do przeniesienia', 'core'); ?></label>
                    <textarea id="core-transfer-copied" class="core-transfer__code" rows="8" readonly spellcheck="false"></textarea>
                    <button type="button" class="core-transfer__copy" data-op="copy" title="<?php esc_attr_e('Kopiuj', 'core'); ?>" aria-label="<?php esc_attr_e('Kopiuj kod', 'core'); ?>">
                        <span class="dashicons dashicons-admin-page" aria-hidden="true"></span>
                    </button>
                </div>
                <span class="core-transfer__done" hidden><span class="dashicons dashicons-yes" aria-hidden="true"></span><?php esc_html_e('Skopiowano – wklej go w ustawieniach na innej stronie (Synchronizacja → Importuj).', 'core'); ?></span>
            </div>

            <button type="button" class="core-transfer__item" data-op="paste" aria-expanded="false">
                <span class="dashicons dashicons-download" aria-hidden="true"></span><?php esc_html_e('Importuj…', 'core'); ?>
            </button>

            <!-- the code from another environment / project – shown by „Wklej kod…” -->
            <div class="core-transfer__paste" hidden>
                <label class="screen-reader-text" for="core-transfer-code"><?php esc_html_e('Kod ustawień', 'core'); ?></label>
                <textarea id="core-transfer-code" class="core-transfer__code" rows="8" spellcheck="false" placeholder="CORE1-…"></textarea>
                <div class="core-transfer__paste-actions">
                    <button type="button" class="core-transfer__cancel" data-op="cancel"><span class="dashicons dashicons-no-alt" aria-hidden="true"></span><?php esc_html_e('Anuluj', 'core'); ?></button>
                    <button type="button" class="core-transfer__load" data-op="load"><span class="dashicons dashicons-download" aria-hidden="true"></span><?php esc_html_e('Wczytaj', 'core'); ?></button>
                </div>
            </div>
        </div>

        <?php if ($targets): ?>
            <?php if (!$syncKey): ?>
                <p class="core-transfer__note"><?php esc_html_e('Przesyłanie między środowiskami wymaga CORE_SYNC_KEY w .env – tego samego na każdym.', 'core'); ?></p>
            <?php else: ?>
                <div class="core-transfer__group">
                    <span class="core-transfer__heading"><span class="dashicons dashicons-upload" aria-hidden="true"></span><?php esc_html_e('Eksportuj na', 'core'); ?></span>
                    <?php foreach (array_keys($targets) as $env): ?>
                        <button type="button" class="core-transfer__item" data-op="push" data-env="<?php echo esc_attr($env); ?>">
                            <span class="core-transfer__dot" style="--dot: <?php echo esc_attr($color($env)); ?>"></span><?php echo esc_html($label($env)); ?>
                        </button>
                    <?php endforeach; ?>
                    <?php if (count($targets) > 1): ?>
                        <button type="button" class="core-transfer__item" data-op="push" data-env="<?php echo esc_attr(implode(',', array_keys($targets))); ?>">
                            <span class="dashicons dashicons-networking" aria-hidden="true"></span><?php esc_html_e('wszystkie naraz', 'core'); ?>
                        </button>
                    <?php endif; ?>
                </div>

                <div class="core-transfer__group">
                    <span class="core-transfer__heading"><span class="dashicons dashicons-download" aria-hidden="true"></span><?php esc_html_e('Importuj z', 'core'); ?></span>
                    <?php foreach (array_keys($targets) as $env): ?>
                        <button type="button" class="core-transfer__item" data-op="pull" data-env="<?php echo esc_attr($env); ?>">
                            <span class="core-transfer__dot" style="--dot: <?php echo esc_attr($color($env)); ?>"></span><?php echo esc_html($label($env)); ?>
                        </button>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</details>
