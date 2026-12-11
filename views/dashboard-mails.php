<?php
/**
 * „Maile” on „Pulpit” (Core\Modules\Dashboard\DashboardWidget::renderMails) – in the look of „Próby logowania”: the
 * 7 and 30 days (sent, failed), the 7 days' chart (a day – its list; a bar – also its kind), the last 30 days' mails –
 * a kind chosen, a page.
 *
 * @var array $mails – MailLog::overview()
 * @var string $kind – all, sent, failed
 * @var string $pickedDay – Y-m-d, '' – all
 */

if (!defined('ABSPATH')) {
    exit;
}

$plural = static function (int $n, array $forms): string {
    return $n === 1 ? $forms[0] : (($n % 10 >= 2 && $n % 10 <= 4 && ($n % 100 < 12 || $n % 100 > 14)) ? $forms[1] : $forms[2]);
};
$names = ['all' => __('Wszystkie', 'core'), 'sent' => __('Wysłane', 'core'), 'failed' => __('Niewysłane', 'core')];
$icons = ['all' => 'list-view', 'sent' => 'yes', 'failed' => 'no-alt'];
$days = $mails['days'];
$max = max(1, ...array_column($days, 'count'), ...array_column($days, 'ok'));
?>

<div class="core-info core-logins core-mails">
    <div class="core-info__header core-logins__hero">
        <?php foreach (['week' => __('7 dni', 'core'), 'month' => __('30 dni', 'core')] as $key => $label):
            [$sent, $failed] = $mails['periods'][$key];
            ?>
            <?php if ($key === 'month'): ?><span class="core-logins__sep" aria-hidden="true"></span><?php endif; ?>
            <div class="core-logins__period">
                <span class="core-info__eyebrow"><?php echo esc_html($label); ?></span>
                <div class="core-logins__stats">
                    <div class="core-logins__stat" title="<?php esc_attr_e('wysłane maile', 'core'); ?>">
                        <b><?php echo esc_html(number_format_i18n($sent)); ?></b>
                        <span><?php echo esc_html($plural($sent, [__('wysłany', 'core'), __('wysłane', 'core'), __('wysłanych', 'core')])); ?></span>
                    </div>
                    <div class="core-logins__stat<?php echo $failed > 0 ? ' core-logins__stat--warn' : ''; ?>" title="<?php esc_attr_e('maile, których nie udało się wysłać', 'core'); ?>">
                        <b><?php echo esc_html(number_format_i18n($failed)); ?></b>
                        <span><?php echo esc_html($plural($failed, [__('niewysłany', 'core'), __('niewysłane', 'core'), __('niewysłanych', 'core')])); ?></span>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>

    <div class="core-info__section">
        <div class="core-info__section-head">
            <span class="core-info__heading"><?php esc_html_e('7 dni', 'core'); ?></span>
            <span class="core-logins__legend">
                <span class="core-logins__key core-logins__key--ok"><?php esc_html_e('wysłane', 'core'); ?></span>
                <span class="core-logins__key core-logins__key--fail"><?php esc_html_e('niewysłane', 'core'); ?></span>
            </span>
        </div>

        <!-- a click on a day: the list of that day; on a bar – also its kind (dashboard.js) -->
        <div class="core-logins__chart<?php echo $pickedDay !== '' ? ' has-pick' : ''; ?>" role="img" aria-label="<?php esc_attr_e('Wysłane i niewysłane maile w ostatnich 7 dniach', 'core'); ?>">
            <?php foreach ($days as $i => $day): ?>
                <div class="core-logins__day<?php echo $i === 6 ? ' core-logins__day--today' : ''; ?><?php echo $pickedDay === $day['day'] ? ' is-picked' : ''; ?>" data-core-chart-day="<?php echo esc_attr($day['day']); ?>" role="button" tabindex="0" title="<?php echo esc_attr(sprintf(__('%1$s: wysłane %2$s, niewysłane %3$s', 'core'), $day['label'], number_format_i18n($day['ok']), number_format_i18n($day['count']))); ?>">
                    <span class="core-logins__pair">
                        <?php foreach (['ok' => ['sent', $day['ok']], 'fail' => ['failed', $day['count']]] as $look => [$value, $n]): ?>
                            <span class="core-logins__col" data-core-chart-kind="<?php echo esc_attr($value); ?>">
                                <span class="core-logins__count"><?php echo $n ? esc_html(number_format_i18n($n)) : ''; ?></span>
                                <i class="core-logins__bar core-logins__bar--<?php echo esc_attr($look); ?>" style="height: <?php echo esc_attr((string) max(2, (int) round($n / $max * 56))); ?>px"></i>
                            </span>
                        <?php endforeach; ?>
                    </span>
                    <span class="core-logins__label"><?php echo esc_html($day['label']); ?></span>
                </div>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- the last 30 days' mails: a chip, a day or a page – only this part reloads (dashboard.js) -->
    <div class="core-info__section core-logins__attempts" data-core-part="attempts">
        <?php if ($mails['kinds']['all'] || $pickedDay !== ''): ?>
            <div class="core-logins__filters core-filterbar">
                <div class="core-logins__chips core-filterbar__chips" role="tablist" aria-label="<?php esc_attr_e('Rodzaj maili', 'core'); ?>">
                    <?php foreach ($names as $value => $label): ?>
                        <button type="button" class="core-chip<?php echo $kind === $value ? ' is-on' : ''; ?>" role="tab" aria-selected="<?php echo $kind === $value ? 'true' : 'false'; ?>" data-core-kind="<?php echo esc_attr($value); ?>">
                            <?php echo esc_html($label); ?> <b><?php echo esc_html(number_format_i18n($mails['kinds'][$value])); ?></b>
                        </button>
                    <?php endforeach; ?>
                </div>

                <!-- a narrow tile: the kinds in a dropdown instead of the chips -->
                <div class="core-dropdown core-filterbar__kind<?php echo $kind !== 'all' ? ' is-chosen' : ''; ?>">
                    <button type="button" class="core-dropdown__toggle" aria-haspopup="listbox" aria-expanded="false" title="<?php echo esc_attr($names[$kind]); ?>">
                        <span class="core-dropdown__name"><?php echo esc_html($names[$kind]); ?></span>
                        <b class="core-filterbar__count"><?php echo esc_html(number_format_i18n($mails['kinds'][$kind])); ?></b>
                        <span class="dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span>
                    </button>
                    <div class="core-dropdown__list" role="listbox" hidden>
                        <?php foreach ($names as $value => $label): ?>
                            <button type="button" class="core-dropdown__item<?php echo $kind === $value ? ' is-on' : ''; ?>" role="option" aria-selected="<?php echo $kind === $value ? 'true' : 'false'; ?>" data-core-kind="<?php echo esc_attr($value); ?>">
                                <span class="dashicons dashicons-<?php echo esc_attr($icons[$value]); ?>" aria-hidden="true"></span><span class="core-dropdown__name"><?php echo esc_html($label); ?></span><b><?php echo esc_html(number_format_i18n($mails['kinds'][$value])); ?></b>
                            </button>
                        <?php endforeach; ?>
                    </div>
                </div>

                <?php if ($pickedDay !== '' || $kind !== 'all'): ?>
                    <div class="core-dropdowns">
                        <?php if ($pickedDay !== ''): ?>
                            <span class="core-mails__day"><span class="dashicons dashicons-calendar-alt" aria-hidden="true"></span><?php echo esc_html(\Core\Support\Dates::dayLabel((int) (new \DateTimeImmutable($pickedDay . ' 12:00', wp_timezone()))->getTimestamp())); ?></span>
                        <?php endif; ?>
                        <button type="button" class="core-dropdowns__clear" data-core-clear title="<?php esc_attr_e('Wyczyść filtry', 'core'); ?>" aria-label="<?php esc_attr_e('Wyczyść filtry', 'core'); ?>"><span class="dashicons dashicons-no-alt" aria-hidden="true"></span></button>
                    </div>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <?php if (!$mails['items']): ?>
            <p class="core-logins__faint"><?php echo esc_html($mails['kinds']['all'] || $pickedDay !== '' ? __('Brak maili spełniających warunki.', 'core') : __('Żaden mail nie został jeszcze wysłany w ostatnich 30 dniach.', 'core')); ?></p>
        <?php else: ?>
            <ul class="core-logins__list">
                <?php $day = '';
                foreach ($mails['items'] as $item):
                    $details = array_filter([$item['ok'] ? '' : ($item['error'] !== '' ? $item['error'] : __('nie wysłano', 'core')), $item['recipient'], $item['source']]);
                    ?>
                    <?php if (wp_date('Y-m-d', $item['time']) !== $day):
                        $day = wp_date('Y-m-d', $item['time']); ?>
                        <li class="core-day"><?php echo esc_html(\Core\Support\Dates::dayLabel($item['time'])); ?></li>
                    <?php endif; ?>
                    <li class="core-logins__item core-logins__item--attempt core-logins__item--<?php echo $item['ok'] ? 'ok' : 'fail'; ?>">
                        <span class="core-logins__face" title="<?php echo esc_attr($item['ok'] ? __('wysłany', 'core') : __('niewysłany', 'core')); ?>">
                            <span class="core-logins__blank dashicons dashicons-email-alt" aria-hidden="true"></span>
                            <span class="core-logins__badge dashicons dashicons-<?php echo $item['ok'] ? 'yes' : 'warning'; ?>" aria-hidden="true"></span>
                        </span>
                        <span class="core-logins__who">
                            <b class="core-errors__title" title="<?php echo esc_attr($item['subject']); ?>"><?php echo esc_html($item['subject'] !== '' ? $item['subject'] : __('(bez tematu)', 'core')); ?></b>
                            <span class="core-logins__faint"><?php echo esc_html(implode(' · ', $details)); ?></span>
                        </span>
                        <span class="core-logins__time"><?php echo esc_html(wp_date('H:i', $item['time'])); ?></span>
                    </li>
                <?php endforeach; ?>
            </ul>

            <?php
            [$page, $pages, $per, $total] = [$mails['page'], $mails['pages'], $mails['per'], $mails['total']];
            $shown = array_values(array_filter(range(1, $pages), static fn (int $n): bool => $n === 1 || $n === $pages || abs($n - $page) <= 1));
            $go = static function (int $target, string $content, string $label = '', bool $current = false) use ($pages): void {
                printf(
                    '<button type="button" class="core-pager__page%1$s" data-core-page="%2$d"%3$s%4$s%5$s>%6$s</button>',
                    $current ? ' is-current' : '',
                    $target,
                    $label !== '' ? ' title="' . esc_attr($label) . '" aria-label="' . esc_attr($label) . '"' : '',
                    $current ? ' aria-current="page"' : '',
                    $current || $target < 1 || $target > $pages ? ' disabled' : '',
                    $content
                );
            };
            ?>
            <nav class="core-pager core-logins__pager" aria-label="<?php esc_attr_e('Strony maili', 'core'); ?>">
                <span class="core-pager__range"><?php echo esc_html(sprintf('%s–%s %s %s', number_format_i18n(($page - 1) * $per + 1), number_format_i18n(min($total, $page * $per)), __('z', 'core'), number_format_i18n($total))); ?></span>
                <span class="core-pager__pages<?php echo $pages <= 1 ? ' is-single' : ''; ?>">
                    <?php
                    $go($page - 1, '<span class="dashicons dashicons-arrow-left-alt2" aria-hidden="true"></span>', __('Poprzednia strona', 'core'));

                    foreach ($shown as $i => $n) {
                        if ($i && $n - $shown[$i - 1] > 1) {
                            echo '<span class="core-pager__gap">…</span>';
                        }

                        $go($n, esc_html(number_format_i18n($n)), '', $n === $page);
                    }

                    $go($page + 1, '<span class="dashicons dashicons-arrow-right-alt2" aria-hidden="true"></span>', __('Następna strona', 'core'));
                    ?>
                </span>
            </nav>
        <?php endif; ?>
    </div>
</div>
