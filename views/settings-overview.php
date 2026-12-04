<?php
/**
 * Settings → _Core (Core\Modules\Settings\SettingsPage::render) – read-only.
 *
 * @var list<array<string, mixed>> $cards – every module (SettingsPage::cards), for settings-addons.php
 * @var list<array{0: string, 1: string, 2: string}> $hooks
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

    <div class="core-set__intro">
        <p>
            <?php esc_html_e('Rdzeń projektów – wspólne moduły każdej strony: widget w kokpicie, raport i aktualizacje z listy projektów, zabezpieczenia, ochrona kont administratorów, własny adres logowania, powiadomienia z formularzy na Slacka i przełącznik środowisk. Moduły włącza się i wyłącza niżej; moduł z ustawieniami ma własną zakładkę.', 'core'); ?>
        </p>
        <p class="core-set__note">
            <span class="dashicons dashicons-lock" aria-hidden="true"></span>
            <?php esc_html_e('Tylko podgląd. Ustawienia rdzenia pochodzą z pliku .env (Bedrock) albo ze stałych w config/ – zmienia się je na serwerze; moduły mają swoje zakładki. Sekrety (webhook, token) są pokazane częściowo.', 'core'); ?>
        </p>
    </div>

    <h2 class="core-set__heading" id="core-addons"><?php esc_html_e('Moduły', 'core'); ?></h2>
    <?php include __DIR__ . '/settings-addons.php'; ?>

    <h2 class="core-set__heading"><?php esc_html_e('Hooki', 'core'); ?></h2>
    <section class="core-set__card">
        <table class="core-set__hooks">
            <tbody>
                <?php foreach ($hooks as [$hook, $type, $what]): ?>
                    <tr>
                        <td><code><?php echo esc_html($hook); ?></code></td>
                        <td class="core-set__type"><?php echo esc_html($type); ?></td>
                        <td><?php echo esc_html($what); ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </section>
