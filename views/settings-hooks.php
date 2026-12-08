<?php
/**
 * Settings → _Core → Hooki (Core\Modules\Settings\SettingsPage::panel): the filters and actions the project's code
 * (the project plugin, the theme) can use to change _Core – read-only.
 *
 * @var list<array{0: string, 1: string, 2: string}> $hooks
 */

if (!defined('ABSPATH')) {
    exit;
}
?>

<div class="core-set__intro">
    <p><?php esc_html_e('Filtry i akcje, którymi plugin projektu albo motyw zmienia działanie _Core – bez zmian w samym _Core. Filtr zwraca nową wartość, akcja reaguje na zdarzenie.', 'core'); ?></p>
    <p><code>add_filter('core/users/online_window', fn () => 600);</code></p>
</div>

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
