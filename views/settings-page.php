<?php
/**
 * Settings → MK Core: the title, the tabs and every tab's content – the one asked for shown, the others hidden until
 * their tab is clicked (assets/js/tabs.js) (MKCore\Modules\Settings\SettingsPage::render).
 *
 * @var string $tab
 * @var array<string, array{label: string, icon: string, enabled: bool, addon: bool}> $tabs
 * @var array<string, array{scope: string, scopeName: string, label: string}> $panels
 * @var string $notice
 */

if (!defined('ABSPATH')) {
    exit;
}

$notices = [
    'saved' => __('Zapisano.', 'mk-core'),
    'reset' => __('Przywrócono ustawienia domyślne.', 'mk-core'),
    'logged-out' => __('Wylogowano wszystkich użytkowników – poza Twoją bieżącą sesją.', 'mk-core'),
    'imported' => __('Wczytano ustawienia.', 'mk-core'),
];
?>

<div class="wrap mk-core-set">
    <h1><?php echo esc_html(CORE_NAME); ?> <span class="mk-core-set__version">v<?php echo esc_html(CORE_VERSION); ?></span></h1>

    <?php if (isset($notices[$notice])): ?>
        <!-- a toast on the right (assets/css/settings.css) – it doesn't push the page down -->
        <div class="mk-core-toast is-shown" role="status"><?php echo esc_html($notices[$notice]); ?></div>
    <?php endif; ?>

    <div class="mk-core-set__bar">
    <nav class="nav-tab-wrapper mk-core-set__tabs">
        <?php foreach ($tabs as $id => $item):
            $icon = '<span class="dashicons dashicons-' . esc_attr($item['icon']) . '" aria-hidden="true"></span>';
            ?>
            <a href="<?php echo esc_url(\MKCore\Modules\Settings\SettingsPage::url($id)); ?>"
               class="nav-tab<?php echo $id === $tab ? ' nav-tab-active' : ''; ?><?php echo $item['enabled'] ? '' : ' mk-core-set__tab--off'; ?>"
               data-mk-tab="<?php echo esc_attr($id); ?>"
               <?php echo $id === $tab ? 'aria-current="page"' : ''; ?>
               <?php echo $item['addon'] ? 'data-mk-addon="' . esc_attr($id) . '"' : ''; ?>
               <?php echo $item['enabled'] ? '' : 'aria-disabled="true" tabindex="-1" title="' . esc_attr__('Moduł wyłączony – włącz go w Przeglądzie', 'mk-core') . '"'; ?>><?php echo $icon . esc_html($item['label']); ?></a>
        <?php endforeach; ?>
    </nav>

    <?php include __DIR__ . '/settings-transfer.php'; ?>
    </div>

    <?php foreach ($panels as $id => $panel): ?>
        <div class="mk-core-set__panel" data-mk-panel="<?php echo esc_attr($id); ?>" data-scope="<?php echo esc_attr($panel['scope']); ?>" data-scope-name="<?php echo esc_attr($panel['scopeName']); ?>" data-scope-label="<?php echo esc_attr($panel['label']); ?>"<?php echo $id === $tab ? '' : ' hidden'; ?>>
            <?php $this->panel($id); ?>
        </div>
    <?php endforeach; ?>
</div>
