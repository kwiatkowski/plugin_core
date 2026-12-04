<?php
/**
 * Settings → MK Core (MKCore\Modules\Settings\SettingsPage::render) – read-only.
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
    '.env' => __('ustawione w pliku .env na serwerze – pole zablokowane', 'mk-core'),
    'stała' => __('ustawione stałą w config/ – pole zablokowane', 'mk-core'),
    'panel' => __('zapisane w tym panelu (opcja w bazie)', 'mk-core'),
    'domyślnie' => __('nic nie zapisano – wartość domyślna', 'mk-core'),
    'filtr' => __('ustawione filtrem w kodzie (np. plugin projektu)', 'mk-core'),
    'wykryte' => __('wykryte na serwerze', 'mk-core'),
    'wtyczka' => __('z samej wtyczki', 'mk-core'),
    'brak' => __('nie ustawiono', 'mk-core'),
];

$rows = static function (array $settings) use ($sources, $titles): void {
    foreach ($settings as $setting): ?>
        <div class="mk-core-set__row">
            <div class="mk-core-set__name">
                <span class="mk-core-set__label"><?php echo esc_html($setting['label']); ?></span>
                <?php if ($setting['key'] !== ''): ?>
                    <code><?php echo esc_html($setting['key']); ?></code>
                <?php endif; ?>
            </div>
            <div class="mk-core-set__field">
                <input type="text" class="mk-core-set__input" value="<?php echo esc_attr($setting['value']); ?>" placeholder="<?php esc_attr_e('nie ustawiono', 'mk-core'); ?>" disabled aria-label="<?php echo esc_attr($setting['label']); ?>">
                <?php if ($setting['hint'] !== ''): ?>
                    <span class="mk-core-set__hint"><?php echo esc_html($setting['hint']); ?></span>
                <?php endif; ?>
            </div>
            <span class="mk-core-set__source mk-core-set__source--<?php echo esc_attr($sources[$setting['source']] ?? 'found'); ?>" title="<?php echo esc_attr($titles[$setting['source']] ?? ''); ?>"><?php echo esc_html($setting['source']); ?></span>
        </div>
    <?php endforeach;
};
?>

    <div class="mk-core-set__intro">
        <p>
            <?php esc_html_e('Rdzeń projektów – wspólne moduły każdej strony: widget w kokpicie, raport i aktualizacje z listy projektów, zabezpieczenia, ochrona kont administratorów, własny adres logowania, powiadomienia z formularzy na Slacka i przełącznik środowisk. Moduły włącza się i wyłącza niżej; moduł z ustawieniami ma własną zakładkę.', 'mk-core'); ?>
        </p>
        <p class="mk-core-set__note">
            <span class="dashicons dashicons-lock" aria-hidden="true"></span>
            <?php esc_html_e('Tylko podgląd. Ustawienia rdzenia pochodzą z pliku .env (Bedrock) albo ze stałych w config/ – zmienia się je na serwerze; moduły mają swoje zakładki. Sekrety (webhook, token) są pokazane częściowo.', 'mk-core'); ?>
        </p>
    </div>

    <h2 class="mk-core-set__heading" id="mk-core-addons"><?php esc_html_e('Moduły', 'mk-core'); ?></h2>
    <?php include __DIR__ . '/settings-addons.php'; ?>

    <h2 class="mk-core-set__heading"><?php esc_html_e('Hooki', 'mk-core'); ?></h2>
    <section class="mk-core-set__card">
        <table class="mk-core-set__hooks">
            <tbody>
                <?php foreach ($hooks as [$hook, $type, $what]): ?>
                    <tr>
                        <td><code><?php echo esc_html($hook); ?></code></td>
                        <td class="mk-core-set__type"><?php echo esc_html($type); ?></td>
                        <td><?php echo esc_html($what); ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </section>
