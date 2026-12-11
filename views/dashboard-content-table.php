<?php
/**
 * „Serwis” on „Pulpit” → Treści (views/dashboard-widget.php): pages, posts, the other types, the media, the comments –
 * published | changed or added in 24 h | in 7 days (ContentStats::collect).
 *
 * @var array $content – ContentStats::collect()
 */

if (!defined('ABSPATH')) {
    exit;
}

$plural ??= static function (int $n, array $forms): string {
    return $n === 1 ? $forms[0] : (($n % 10 >= 2 && $n % 10 <= 4 && ($n % 100 < 12 || $n % 100 > 14)) ? $forms[1] : $forms[2]);
};
$states = [
    'draft' => [__('szkic', 'core'), __('szkice', 'core'), __('szkiców', 'core')],
    'pending' => [__('oczekujący', 'core'), __('oczekujące', 'core'), __('oczekujących', 'core')],
    'future' => [__('zaplanowany', 'core'), __('zaplanowane', 'core'), __('zaplanowanych', 'core')],
    'private' => [__('prywatny', 'core'), __('prywatne', 'core'), __('prywatnych', 'core')],
    'trash' => [__('w koszu', 'core'), __('w koszu', 'core'), __('w koszu', 'core')],
    'moderated' => [__('do moderacji', 'core'), __('do moderacji', 'core'), __('do moderacji', 'core')],
    'spam' => [__('spam', 'core'), __('spam', 'core'), __('spam', 'core')],
    'online' => [__('online', 'core'), __('online', 'core'), __('online', 'core')],
    'failed' => [__('niewysłana', 'core'), __('niewysłane', 'core'), __('niewysłanych', 'core')],
];
?>

    <div class="core-info__section">
        <table class="core-content__table">
            <thead>
                <tr>
                    <th scope="col"><span class="core-info__heading"><?php esc_html_e('Treści', 'core'); ?></span></th>
                    <th scope="col" title="<?php esc_attr_e('opublikowane', 'core'); ?>"><?php esc_html_e('Wszystkie', 'core'); ?></th>
                    <th scope="col" title="<?php esc_attr_e('zmienione lub dodane w ostatnich 24 godzinach', 'core'); ?>"><?php esc_html_e('24 h', 'core'); ?></th>
                    <th scope="col" title="<?php esc_attr_e('zmienione lub dodane w ostatnich 7 dniach', 'core'); ?>"><?php esc_html_e('7 dni', 'core'); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($content['rows'] as $row): ?>
                    <tr>
                        <th scope="row">
                            <span class="core-content__name">
                                <span class="dashicons dashicons-<?php echo esc_attr($row['icon']); ?>" aria-hidden="true"></span>
                                <a href="<?php echo esc_url($row['url']); ?>"><?php echo esc_html($row['label']); ?></a>
                            <?php if ($row['states']): ?>
                                <span class="core-content__states"><?php
                                    echo esc_html(implode(' · ', array_map(
                                        static fn (string $state, int $n): string => number_format_i18n($n) . ' ' . $plural($n, $states[$state]),
                                        array_keys($row['states']),
                                        $row['states']
                                    )));
                                ?></span>
                            <?php endif; ?>
                            </span>
                        </th>
                        <td><?php echo esc_html(number_format_i18n($row['total'])); ?></td>
                        <?php foreach (['day', 'week'] as $key): ?>
                            <td class="<?php echo $row[$key] > 0 ? 'core-content__new' : 'core-content__none'; ?>"<?php echo isset($row['hint']) ? ' title="' . esc_attr($row['hint']) . '"' : ''; ?>><?php echo $row[$key] > 0 ? esc_html('+' . number_format_i18n($row[$key])) : '–'; ?></td>
                        <?php endforeach; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
