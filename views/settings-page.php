<?php
/**
 * Settings → _Core: the title, the tabs and every tab's content – the one asked for shown, the others hidden until
 * their tab is clicked (assets/js/tabs.js) (Core\Modules\Settings\SettingsPage::render).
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
    'saved' => __('Zapisano.', 'core'),
    'reset' => __('Przywrócono ustawienia domyślne.', 'core'),
    'logged-out' => __('Wylogowano wszystkich użytkowników – poza Twoją bieżącą sesją.', 'core'),
    'imported' => __('Wczytano ustawienia.', 'core'),
];
?>

<div class="wrap core-set">
    <h1><?php echo esc_html(CORE_NAME); ?> <span class="core-set__version">v<?php echo esc_html(CORE_VERSION); ?></span></h1>

    <?php if (isset($notices[$notice])): ?>
        <!-- a toast on the right (assets/css/settings.css) – it doesn't push the page down -->
        <div class="core-toast is-shown" role="status"><?php echo esc_html($notices[$notice]); ?></div>
    <?php endif; ?>

    <div class="core-set__bar">
    <nav class="nav-tab-wrapper core-set__tabs">
        <?php foreach ($tabs as $id => $item):
            $icon = '<span class="dashicons dashicons-' . esc_attr($item['icon']) . '" aria-hidden="true"></span>';
            ?>
            <a href="<?php echo esc_url(\Core\Modules\Settings\SettingsPage::url($id)); ?>"
               class="nav-tab<?php echo $id === $tab ? ' nav-tab-active' : ''; ?><?php echo $item['enabled'] ? '' : ' core-set__tab--off'; ?>"
               data-core-tab="<?php echo esc_attr($id); ?>"
               <?php echo $id === $tab ? 'aria-current="page"' : ''; ?>
               <?php echo $item['addon'] ? 'data-core-addon="' . esc_attr($id) . '"' : ''; ?>
               <?php echo $item['enabled'] ? '' : 'aria-disabled="true" tabindex="-1" title="' . esc_attr__('Moduł wyłączony – włącz go w Przeglądzie', 'core') . '"'; ?>><?php echo $icon . esc_html($item['label']); ?></a>
        <?php endforeach; ?>
    </nav>

    <?php include __DIR__ . '/settings-transfer.php'; ?>
    </div>

    <?php foreach ($panels as $id => $panel): ?>
        <div class="core-set__panel" data-core-panel="<?php echo esc_attr($id); ?>" data-scope="<?php echo esc_attr($panel['scope']); ?>" data-scope-name="<?php echo esc_attr($panel['scopeName']); ?>" data-scope-label="<?php echo esc_attr($panel['label']); ?>"<?php echo $id === $tab ? '' : ' hidden'; ?>>
            <?php $this->panel($id); ?>
        </div>
    <?php endforeach; ?>
</div>
