<?php
/**
 * Dashboard widget "Informacje o serwisie" (MKCore\Modules\Dashboard\DashboardWidget::render) – the dark header stays,
 * the rest speaks the language of Settings → MK Core: rows with dashed lines, the state as pills, 4px corners.
 *
 * @var \MKCore\Support\Package[] $packages
 * @var array{key: string, label: string, wordpress: string, php: string} $environment
 * @var array{core: array, plugins: array, url: string, composer: bool} $updates – plugins: installed (regular), forced (must-use)
 * @var array{total: int, online: int}|null $users
 * @var string $site
 * @var list<array{name: string, state: string, status: string, url: string}> $modules – the core modules with a tab
 * @var list<array{name: string, state: string, status: string, url: string}> $addons
 * @var bool $settings – the settings page is there and this user may see it
 */

if (!defined('ABSPATH')) {
    exit;
}

// current – green, outdated – red, unknown – grey (the same pills as on the settings page)
$pillState = static fn (string $status): string => ['current' => 'on', 'outdated' => 'off'][$status] ?? '';
?>

<div class="mk-core-info">
    <div class="mk-core-info__header">
        <div>
            <span class="mk-core-info__eyebrow"><?php esc_html_e('Serwis', 'mk-core'); ?></span>
            <strong class="mk-core-info__site"><?php echo esc_html($site); ?></strong>
        </div>

        <span class="mk-core-info__env mk-core-info__env--<?php echo esc_attr($environment['key']); ?>">
            <?php echo esc_html($environment['label']); ?>
        </span>
    </div>

    <ul class="mk-core-info__packages">
        <?php foreach ($packages as $package): ?>
            <li class="mk-core-package">
                <?php if ($package->image): ?>
                    <img class="mk-core-package__image" src="<?php echo esc_url($package->image); ?>" alt="" loading="lazy">
                <?php else: ?>
                    <span class="mk-core-package__icon dashicons <?php echo esc_attr($package->icon); ?>" aria-hidden="true"></span>
                <?php endif; ?>

                <div class="mk-core-package__body">
                    <span class="mk-core-package__type"><?php echo esc_html($package->type); ?></span>

                    <div class="mk-core-package__title">
                        <strong><?php echo esc_html($package->name); ?></strong>

                        <?php if ($package->version):
                            // _Core older than the repository's newest tag – grey, the newest in its tooltip
                            $newer = $package->name === CORE_NAME ? \MKCore\Modules\Dashboard\DashboardWidget::coreBehind() : '';
                            ?>
                            <span class="mk-core-package__version<?php echo $newer ? ' mk-core-package__version--old' : ''; ?>"<?php echo $newer ? ' title="' . esc_attr(sprintf(__('Najnowsza wersja: %s', 'mk-core'), $newer)) . '"' : ''; ?>>v<?php echo esc_html($package->version); ?></span>
                        <?php endif; ?>
                    </div>

                    <?php if ($package->author): ?>
                        <span class="mk-core-package__author">
                            <?php esc_html_e('Autor:', 'mk-core'); ?>
                            <?php if ($package->authorUri): ?>
                                <a href="<?php echo esc_url($package->authorUri); ?>" target="_blank" rel="noopener"><?php echo esc_html($package->author); ?></a>
                            <?php else: ?>
                                <?php echo esc_html($package->author); ?>
                            <?php endif; ?>
                        </span>
                    <?php endif; ?>
                </div>
            </li>
        <?php endforeach; ?>
    </ul>

    <div class="mk-core-info__section">
        <span class="mk-core-info__heading"><?php esc_html_e('Stan', 'mk-core'); ?></span>

        <div class="mk-core-info__row">
            <span class="mk-core-info__label">PHP</span>
            <span class="mk-core-info__value"><?php echo esc_html($environment['php']); ?></span>
        </div>

        <div class="mk-core-info__row">
            <span class="mk-core-info__label">WordPress</span>
            <span class="mk-core-info__value"><?php echo esc_html($environment['wordpress']); ?></span>
            <span class="mk-core-info__pill mk-core-info__pill--<?php echo esc_attr($pillState($updates['core']['status'])); ?>"><?php echo esc_html($updates['core']['label']); ?></span>
        </div>

        <div class="mk-core-info__row">
            <span class="mk-core-info__label">
                <?php if (current_user_can('activate_plugins')): ?>
                    <a href="<?php echo esc_url(admin_url('plugins.php')); ?>"><?php esc_html_e('Wtyczki', 'mk-core'); ?></a>
                <?php else: ?>
                    <?php esc_html_e('Wtyczki', 'mk-core'); ?>
                <?php endif; ?>
            </span>
            <span class="mk-core-info__value"><?php
                /* translators: 1: must-use plugins, 2: regular plugins */
                echo esc_html(sprintf(__('wymuszone: %1$s · zwykłe: %2$s', 'mk-core'), number_format_i18n($updates['plugins']['forced']), number_format_i18n($updates['plugins']['installed'])));
            ?></span>
            <span class="mk-core-info__pill mk-core-info__pill--<?php echo esc_attr($pillState($updates['plugins']['status'])); ?>"><?php echo esc_html($updates['plugins']['label']); ?></span>

            <?php if ($updates['plugins']['names']): ?>
                <ul class="mk-core-info__names">
                    <?php foreach ($updates['plugins']['names'] as $name): ?>
                        <li><?php echo esc_html($name); ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>

        <?php if ($users): ?>
            <div class="mk-core-info__row">
                <span class="mk-core-info__label">
                    <?php if (current_user_can('list_users')): ?>
                        <a href="<?php echo esc_url(admin_url('users.php')); ?>"><?php esc_html_e('Użytkownicy', 'mk-core'); ?></a>
                    <?php else: ?>
                        <?php esc_html_e('Użytkownicy', 'mk-core'); ?>
                    <?php endif; ?>
                </span>
                <span class="mk-core-info__value"><?php echo esc_html(number_format_i18n($users['total'])); ?></span>
                <span class="mk-core-info__pill mk-core-info__pill--<?php echo $users['online'] ? 'on' : ''; ?>">
                    <?php
                    /* translators: %s: number of users active in the last minutes */
                    echo esc_html(sprintf(__('online: %s', 'mk-core'), number_format_i18n($users['online'])));
                    ?>
                </span>
            </div>
        <?php endif; ?>

    </div>

    <?php if ($settings): ?>
        <?php
        // as on Przegląd: Ustawienia ogólne, Logowanie, Użytkownicy, Raport
        $order = array_flip(\MKCore\Modules\Settings\SettingsPage::MAIN);
        $chips = array_merge($modules, $addons);
        usort($chips, static fn (array $a, array $b): int => ($order[$a['id']] ?? 99) <=> ($order[$b['id']] ?? 99));
        ?>
        <div class="mk-core-info__section">
            <div class="mk-core-info__section-head">
                <span class="mk-core-info__heading"><?php esc_html_e('Moduły', 'mk-core'); ?></span>
                <a class="mk-core-info__manage" href="<?php echo esc_url(\MKCore\Modules\Settings\SettingsPage::url('overview') . '#mk-core-addons'); ?>"><?php esc_html_e('Zarządzaj', 'mk-core'); ?></a>
            </div>

            <?php if ($chips): ?>
                <!-- a module with a tab a chip: the link to it; the dot – its state, what it means on hover -->
                <ul class="mk-core-info__addons">
                    <?php foreach ($chips as $chip): ?>
                        <li>
                            <a class="mk-core-addon mk-core-addon--<?php echo esc_attr($chip['state']); ?>" href="<?php echo esc_url($chip['url']); ?>" title="<?php echo esc_attr($chip['status']); ?>">
                                <span class="mk-core-addon__dot" aria-hidden="true"></span><?php echo esc_html($chip['name']); ?>
                            </a>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <div class="mk-core-info__footer">
        <?php if ($updates['composer']): ?>
            <span class="mk-core-info__note"><?php esc_html_e('Aktualizacje przez Composer', 'mk-core'); ?></span>
        <?php elseif ($updates['url'] && ($updates['core']['status'] === 'outdated' || $updates['plugins']['status'] === 'outdated')): ?>
            <a class="mk-core-info__button mk-core-info__button--primary" href="<?php echo esc_url($updates['url']); ?>"><?php esc_html_e('Przejdź do aktualizacji', 'mk-core'); ?></a>
        <?php endif; ?>

        <?php if ($settings): ?>
            <a class="mk-core-info__button mk-core-info__settings" href="<?php echo esc_url(\MKCore\Modules\Settings\SettingsPage::url()); ?>">
                <span class="dashicons dashicons-admin-generic" aria-hidden="true"></span><?php /* translators: %s: the plugin's name */ echo esc_html(sprintf(__('Ustawienia %s', 'mk-core'), CORE_NAME)); ?>
            </a>
        <?php endif; ?>
    </div>
</div>
