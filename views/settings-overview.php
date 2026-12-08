<?php
/**
 * Settings → _Core (Core\Modules\Settings\SettingsPage::render) – read-only.
 *
 * @var list<array<string, mixed>> $cards – every module (SettingsPage::cards), for settings-addons.php
 * @var bool $fromEnv – CORE_ADDONS in .env locks the switches of the modules from addons/
 */

if (!defined('ABSPATH')) {
    exit;
}

$sources = [
    '.env' => 'env',
    'stała' => 'constant',
    'filtr' => 'filter',
    'wykryte' => 'found',
    'wtyczka' => 'found',
    'domyślnie' => 'default',
    'panel' => 'panel',
    'brak' => 'none',
];

$titles = [
    '.env' => __('ustawione w pliku .env na serwerze – pole zablokowane', 'core'),
    'stała' => __('ustawione stałą w config/ – pole zablokowane', 'core'),
    'panel' => __('zapisane w tym panelu (opcja w bazie)', 'core'),
    'domyślnie' => __('nic nie zapisano – wartość domyślna', 'core'),
    'filtr' => __('ustawione filtrem w kodzie (np. plugin projektu)', 'core'),
    'wykryte' => __('wykryte na serwerze', 'core'),
    'wtyczka' => __('z samej wtyczki', 'core'),
    'brak' => __('nie ustawiono', 'core'),
];

$rows = static function (array $settings) use ($sources, $titles): void {
    foreach ($settings as $setting): ?>
        <div class="core-set__row">
            <div class="core-set__name">
                <span class="core-set__label"><?php echo esc_html($setting['label']); ?></span>
                <?php if ($setting['key'] !== ''): ?>
                    <code><?php echo esc_html($setting['key']); ?></code>
                <?php endif; ?>
            </div>
            <div class="core-set__field">
                <input type="text" class="core-set__input" value="<?php echo esc_attr($setting['value']); ?>" placeholder="<?php esc_attr_e('nie ustawiono', 'core'); ?>" disabled aria-label="<?php echo esc_attr($setting['label']); ?>">
                <?php if ($setting['hint'] !== ''): ?>
                    <span class="core-set__hint"><?php echo esc_html($setting['hint']); ?></span>
                <?php endif; ?>
            </div>
            <span class="core-set__source core-set__source--<?php echo esc_attr($sources[$setting['source']] ?? 'found'); ?>" title="<?php echo esc_attr($titles[$setting['source']] ?? ''); ?>"><?php echo esc_html($setting['source']); ?></span>
        </div>
    <?php endforeach;
};
?>

    <?php include __DIR__ . '/settings-addons.php'; ?>
