<?php
/**
 * Settings → _Core → Przegląd → Moduły: every module one tile, two in a row (SettingsPage::cards) – its icon and
 * name, the switch on the right (the required ones have none), what it does and Otwórz for its tab. Included by settings-overview.php ($rows).
 *
 * @var list<array<string, mixed>> $cards
 * @var bool $fromEnv
 * @var callable $rows
 */

if (!defined('ABSPATH')) {
    exit;
}
?>

<div class="core-set__intro" id="core-addons">
    <p><?php esc_html_e('Wspólne moduły każdej strony – przełącznik włącza i wyłącza moduł, „Otwórz” prowadzi do jego ustawień.', 'core'); ?></p>
    <?php if ($fromEnv): ?>
        <p class="core-set__note">
            <span class="dashicons dashicons-lock" aria-hidden="true"></span>
            <?php esc_html_e('Moduły z katalogu addons/ są wybrane w .env (CORE_ADDONS) – ich przełączniki zmienia się na serwerze.', 'core'); ?>
        </p>
    <?php endif; ?>
</div>

<!-- with JS (assets/js/addons.js) a switch saves at once and the tabs follow; the button is the fallback -->
<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="core-set__addons">
    <input type="hidden" name="action" value="core_save">
    <input type="hidden" name="tab" value="addons">
    <?php wp_nonce_field('core_save_addons'); ?>

    <?php foreach ($cards as $card): ?>
        <section class="core-set__card core-set__addon" id="core-<?php echo esc_attr($card['id']); ?>">
            <!-- a tile: the icon, the name, the switch on the right (the required ones: a lock) -->
            <div class="core-set__addon-head">
                <span class="core-set__addon-icon" aria-hidden="true"><span class="dashicons dashicons-<?php echo esc_attr($card['icon']); ?>"></span></span>
                <div class="core-set__addon-title">
                    <h3><?php echo esc_html($card['name']); ?> <code><?php echo esc_html($card['id']); ?></code></h3>
                </div>
                <?php if ($card['required']): ?>
                    <span class="core-set__always" title="<?php esc_attr_e('zawsze włączony', 'core'); ?>">
                        <span class="dashicons dashicons-lock" aria-hidden="true"></span>
                    </span>
                <?php else: ?>
                    <label class="core-set__switch" title="<?php echo esc_attr($card['on'] ? __('wyłącz', 'core') : __('włącz', 'core')); ?>">
                        <input type="checkbox" name="addons[]" value="<?php echo esc_attr($card['id']); ?>" <?php checked($card['on']); ?> <?php disabled($card['locked']); ?> aria-label="<?php echo esc_attr($card['name']); ?>">
                        <span class="core-set__switch-track" aria-hidden="true"></span>
                    </label>
                <?php endif; ?>
            </div>

            <p class="core-set__addon-text"><?php echo esc_html($card['description']); ?></p>

            <?php if ($card['tab'] !== ''): ?>
                <!-- at the bottom of the tile: the way to its tab (hidden while off) -->
                <div class="core-set__addon-foot">
                    <a class="button core-set__open" href="<?php echo esc_url($card['tab']); ?>"<?php echo $card['on'] ? '' : ' hidden'; ?>><?php esc_html_e('Otwórz', 'core'); ?></a>
                </div>
            <?php endif; ?>
        </section>
    <?php endforeach; ?>

    <div class="core-set__addons-submit"><?php submit_button(__('Zapisz', 'core')); ?></div>
</form>
