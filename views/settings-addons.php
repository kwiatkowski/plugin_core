<?php
/**
 * Settings → _Core → Przegląd → Moduły: every module one card (SettingsPage::cards) – its switch (the required ones
 * have none), what it does, its state, Otwórz for its tab and the details. Included by settings-overview.php ($rows).
 *
 * @var list<array<string, mixed>> $cards
 * @var bool $fromEnv
 * @var callable $rows
 */

if (!defined('ABSPATH')) {
    exit;
}
?>

<div class="core-set__intro">
    <p><?php esc_html_e('Wyłączony moduł nic nie robi, a jego zakładka u góry jest nieaktywna. Funkcje działające w tle (widget, przełącznik środowisk, formularze na Slacka…) włącza się w Ustawieniach ogólnych.', 'core'); ?></p>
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

            <div class="core-set__addon-body">
                <h3>
                    <span class="dashicons dashicons-<?php echo esc_attr($card['icon']); ?>" aria-hidden="true"></span><?php echo esc_html($card['name']); ?>
                    <code><?php echo esc_html($card['id']); ?></code>
                    <span class="core-set__state core-set__state--<?php echo esc_attr($card['state']); ?>">
                        <span class="core-set__dot" aria-hidden="true"></span><?php echo esc_html($card['status']); ?>
                    </span>
                </h3>
                <p><?php echo esc_html($card['description']); ?></p>

                <?php if ($card['about'] || $card['settings']): ?>
                    <details class="core-set__more">
                        <summary><?php esc_html_e('Szczegóły', 'core'); ?></summary>

                        <?php if ($card['about']): ?>
                            <ul class="core-set__about">
                                <?php foreach ($card['about'] as $line): ?>
                                    <li><?php echo esc_html($line); ?></li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>

                        <?php if ($card['settings']): ?>
                            <div class="core-set__rows"><?php $rows($card['settings']); ?></div>
                        <?php endif; ?>
                    </details>
                <?php endif; ?>
            </div>

            <!-- a module with a tab: the way there; hidden while it's off – the switch shows it -->
            <?php if ($card['tab'] !== ''): ?>
                <a class="button core-set__open" href="<?php echo esc_url($card['tab']); ?>"<?php echo $card['on'] ? '' : ' hidden'; ?>><?php esc_html_e('Otwórz', 'core'); ?></a>
            <?php endif; ?>
        </section>
    <?php endforeach; ?>

    <div class="core-set__addons-submit"><?php submit_button(__('Zapisz', 'core')); ?></div>
</form>
