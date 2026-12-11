<?php
/**
 * „Błędy” on „Pulpit” (Core\Modules\Dashboard\DashboardWidget::renderErrors) – in the look of „Próby logowania”: today
 * and 7 days (404, PHP, maile), what to look at (the cron's late jobs, the last mail error), the errors of the last
 * 7 days – a kind chosen, a page.
 *
 * @var array $errors – ErrorLog::overview()
 * @var array{count: int, oldest: int} $cron – ErrorLog::cronLate()
 * @var string $kind – all, 404, php, mail
 */

if (!defined('ABSPATH')) {
    exit;
}

$plural = static function (int $n, array $forms): string {
    return $n === 1 ? $forms[0] : (($n % 10 >= 2 && $n % 10 <= 4 && ($n % 100 < 12 || $n % 100 > 14)) ? $forms[1] : $forms[2]);
};
$names = ['all' => __('Wszystkie', 'core'), '404' => '404', 'php' => 'PHP', 'mail' => __('Maile', 'core')];
$icons = ['404' => 'admin-links', 'php' => 'editor-code', 'mail' => 'email-alt'];
$ago = static function (int $time): string {
    return wp_date('Y-m-d', $time) === wp_date('Y-m-d') ? wp_date('H:i', $time) : \Core\Support\Dates::dayLabel($time);
};
$mail = $errors['mail'];
// the marks – as „Historia”'s (assets/css/flag.css)
$marks = ['ok' => __('OK', 'core'), 'suspicious' => __('Podejrzane', 'core'), 'unclear' => __('Do wyjaśnienia', 'core')];
$markIcons = ['ok' => 'yes', 'suspicious' => 'warning', 'unclear' => 'editor-help', '' => 'dismiss', 'any' => 'flag', 'none' => 'marker'];
$markNames = ['any' => __('Oznaczone', 'core')] + $marks + ['none' => __('Bez oznaczenia', 'core')];
$pickedMark ??= '';
?>

<div class="core-info core-logins core-errors">
    <div class="core-info__header core-logins__hero">
        <?php foreach (['today' => __('Dziś', 'core'), 'week' => __('7 dni', 'core')] as $key => $label): ?>
            <?php if ($key === 'week'): ?><span class="core-logins__sep" aria-hidden="true"></span><?php endif; ?>
            <div class="core-logins__period">
                <span class="core-info__eyebrow"><?php echo esc_html($label); ?></span>
                <div class="core-logins__stats">
                    <?php foreach ([
                        ['404', '404', __('strony nie znalezione', 'core')],
                        ['php', 'PHP', __('błędy i ostrzeżenia PHP', 'core')],
                        ['mail', $plural($errors['periods'][$key]['mail'], [__('mail', 'core'), __('maile', 'core'), __('maili', 'core')]), __('niewysłane maile', 'core')],
                    ] as [$name, $word, $title]):
                        $value = $errors['periods'][$key][$name];
                        ?>
                        <div class="core-logins__stat<?php echo $value > 0 ? ' core-logins__stat--warn' : ''; ?>" title="<?php echo esc_attr($title); ?>">
                            <b><?php echo esc_html(number_format_i18n($value)); ?></b>
                            <span><?php echo esc_html($word); ?></span>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endforeach; ?>
    </div>

    <!-- what to look at: the cron and the mail – always the same two rows -->
    <div class="core-info__section">
        <span class="core-info__heading"><?php esc_html_e('Do sprawdzenia', 'core'); ?></span>

        <div class="core-info__row">
            <span class="core-info__label"><?php esc_html_e('Cron', 'core'); ?></span>
            <span class="core-info__value"><?php
                echo esc_html($cron['count']
                    ? sprintf(_n('%s zadanie po terminie', '%s zadań po terminie', $cron['count'], 'core'), number_format_i18n($cron['count']))
                    : __('zadania na czas', 'core'));
            ?></span>
            <span class="core-info__pill core-info__pill--<?php echo $cron['count'] ? 'off' : 'on'; ?>"><?php
                echo esc_html($cron['count'] ? sprintf(__('od %s', 'core'), human_time_diff($cron['oldest'])) : __('w porządku', 'core'));
            ?></span>
        </div>

        <div class="core-info__row">
            <span class="core-info__label"><?php esc_html_e('Wysyłka maili', 'core'); ?></span>
            <span class="core-info__value"><?php echo esc_html($mail ? $mail['detail'] : __('bez błędów w 7 dniach', 'core')); ?></span>
            <span class="core-info__pill core-info__pill--<?php echo $mail ? 'off' : 'on'; ?>"><?php echo esc_html($mail ? $ago($mail['last']) : __('w porządku', 'core')); ?></span>
        </div>
    </div>

    <!-- the errors of the last 7 days: a chip or a page – only this part reloads (dashboard.js) -->
    <div class="core-info__section core-logins__attempts" data-core-part="errors">
        <?php if ($errors['kinds']['all'] || $pickedMark !== ''): ?>
            <div class="core-logins__filters core-filterbar">
                <div class="core-logins__chips core-filterbar__chips" role="tablist" aria-label="<?php esc_attr_e('Rodzaj błędów', 'core'); ?>">
                    <?php foreach ($names as $value => $label): ?>
                        <button type="button" class="core-chip<?php echo $kind === $value ? ' is-on' : ''; ?>" role="tab" aria-selected="<?php echo $kind === $value ? 'true' : 'false'; ?>" data-core-kind="<?php echo esc_attr($value); ?>">
                            <?php echo esc_html($label); ?> <b><?php echo esc_html(number_format_i18n($errors['kinds'][$value])); ?></b>
                        </button>
                    <?php endforeach; ?>
                </div>

                <!-- a narrow tile: the kinds in a dropdown instead of the chips -->
                <div class="core-dropdown core-filterbar__kind<?php echo $kind !== 'all' ? ' is-chosen' : ''; ?>">
                    <button type="button" class="core-dropdown__toggle" aria-haspopup="listbox" aria-expanded="false" title="<?php echo esc_attr($names[$kind] ?? $names['all']); ?>">
                        <span class="core-dropdown__name"><?php echo esc_html($names[$kind] ?? $names['all']); ?></span>
                        <b class="core-filterbar__count"><?php echo esc_html(number_format_i18n($errors['kinds'][$kind] ?? $errors['kinds']['all'])); ?></b>
                        <span class="dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span>
                    </button>
                    <div class="core-dropdown__list" role="listbox" hidden>
                        <?php foreach ($names as $value => $label): ?>
                            <button type="button" class="core-dropdown__item<?php echo $kind === $value ? ' is-on' : ''; ?>" role="option" aria-selected="<?php echo $kind === $value ? 'true' : 'false'; ?>" data-core-kind="<?php echo esc_attr($value); ?>">
                                <span class="dashicons dashicons-<?php echo esc_attr($icons[$value] ?? 'list-view'); ?>" aria-hidden="true"></span><span class="core-dropdown__name"><?php echo esc_html($label); ?></span><b><?php echo esc_html(number_format_i18n($errors['kinds'][$value])); ?></b>
                            </button>
                        <?php endforeach; ?>
                    </div>
                </div>

                <?php if ($errors['marks']['any'] || $pickedMark !== '' || $kind !== 'all'): ?>
                    <!-- „Oznaczenia ▾” – as „Historia”'s: the marked ones, each mark, the unmarked; × clears the filters -->
                    <div class="core-dropdowns">
                        <?php if ($errors['marks']['any'] || $pickedMark !== ''): ?>
                            <div class="core-dropdown core-history__marks<?php echo $pickedMark !== '' ? ' is-chosen core-history__marks--' . esc_attr($pickedMark) : ''; ?>">
                                <button type="button" class="core-dropdown__toggle" aria-haspopup="listbox" aria-expanded="false" title="<?php echo esc_attr($pickedMark !== '' ? $markNames[$pickedMark] : __('Oznaczenia', 'core')); ?>">
                                    <span class="dashicons dashicons-<?php echo esc_attr($pickedMark !== '' ? $markIcons[$pickedMark] : 'flag'); ?>" aria-hidden="true"></span>
                                    <span class="core-dropdown__name"><?php echo esc_html($pickedMark !== '' ? $markNames[$pickedMark] : __('Oznaczenia', 'core')); ?></span>
                                    <span class="dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span>
                                </button>
                                <div class="core-dropdown__list" role="listbox" hidden>
                                    <?php foreach ($markNames as $value => $label): ?>
                                        <button type="button" class="core-dropdown__item core-history__flag-item--<?php echo esc_attr($value); ?><?php echo $pickedMark === $value ? ' is-on' : ''; ?>" role="option" aria-selected="<?php echo $pickedMark === $value ? 'true' : 'false'; ?>" data-core-markfilter="<?php echo esc_attr($value); ?>">
                                            <span class="dashicons dashicons-<?php echo esc_attr($markIcons[$value]); ?>" aria-hidden="true"></span><span class="core-dropdown__name"><?php echo esc_html($label); ?></span><b><?php echo esc_html(number_format_i18n($errors['marks'][$value])); ?></b>
                                        </button>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        <?php endif; ?>

                        <?php if ($pickedMark !== '' || $kind !== 'all'): ?>
                            <button type="button" class="core-dropdowns__clear" data-core-clear title="<?php esc_attr_e('Wyczyść filtry', 'core'); ?>" aria-label="<?php esc_attr_e('Wyczyść filtry', 'core'); ?>"><span class="dashicons dashicons-no-alt" aria-hidden="true"></span></button>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <?php if (!$errors['items']): ?>
            <p class="core-logins__faint"><?php echo esc_html($errors['kinds']['all'] ? __('Brak błędów spełniających warunki.', 'core') : __('Bez błędów w ostatnich 7 dniach.', 'core')); ?></p>
        <?php else: ?>
            <ul class="core-logins__list">
                <?php $day = '';
                foreach ($errors['items'] as $item): ?>
                    <?php if (wp_date('Y-m-d', $item['last']) !== $day):
                        $day = wp_date('Y-m-d', $item['last']); ?>
                        <li class="core-day"><?php echo esc_html(\Core\Support\Dates::dayLabel($item['last'])); ?></li>
                    <?php endif; ?>
                    <li class="core-logins__item core-logins__item--attempt core-logins__item--fail<?php echo isset($marks[$item['mark']]) ? ' is-marked core-errors__item--mark-' . esc_attr($item['mark']) : ''; ?>">
                        <span class="core-logins__face" title="<?php echo esc_attr($names[$item['kind']]); ?>">
                            <span class="core-logins__blank dashicons dashicons-<?php echo esc_attr($icons[$item['kind']]); ?>" aria-hidden="true"></span>
                            <span class="core-logins__badge dashicons dashicons-warning" aria-hidden="true"></span>
                        </span>
                        <span class="core-logins__who">
                            <b class="core-errors__title" title="<?php echo esc_attr($item['title']); ?>"><?php echo esc_html($item['title']); ?></b>
                            <span class="core-logins__faint"><?php echo esc_html(implode(' · ', array_filter([$names[$item['kind']], $item['detail']]))); ?></span>
                        </span>
                        <span class="core-logins__time"><?php if ($item['count'] > 1): ?><b class="core-errors__count">×<?php echo esc_html(number_format_i18n($item['count'])); ?></b> · <?php endif; ?><?php echo esc_html(wp_date('H:i', $item['last'])); ?></span>
                        <?php
                        $mark = isset($marks[$item['mark']]) ? $item['mark'] : '';
                        $flagTitle = $mark !== '' ? $marks[$mark] . ($item['marked'] !== '' ? ' – ' . $item['marked'] : '') : __('Oznacz', 'core');
                        ?>
                        <div class="core-dropdown core-history__flag<?php echo $mark !== '' ? ' core-history__flag--' . esc_attr($mark) : ''; ?>">
                            <button type="button" class="core-history__flag-toggle" aria-haspopup="listbox" aria-expanded="false" title="<?php echo esc_attr($flagTitle); ?>" aria-label="<?php echo esc_attr($flagTitle); ?>">
                                <span class="dashicons dashicons-<?php echo esc_attr($mark !== '' ? $markIcons[$mark] : 'flag'); ?>" aria-hidden="true"></span>
                            </button>
                            <div class="core-dropdown__list" role="listbox" hidden>
                                <?php foreach ([...array_keys($marks), ''] as $value): ?>
                                    <button type="button" class="core-dropdown__item core-history__flag-item--<?php echo esc_attr($value !== '' ? $value : 'none'); ?><?php echo $value === $mark ? ' is-on' : ''; ?>" role="option" aria-selected="<?php echo $value === $mark ? 'true' : 'false'; ?>" data-core-mark="<?php echo esc_attr($value); ?>" data-core-error="<?php echo esc_attr((string) $item['id']); ?>">
                                        <span class="dashicons dashicons-<?php echo esc_attr($markIcons[$value]); ?>" aria-hidden="true"></span><span class="core-dropdown__name"><?php echo esc_html($value !== '' ? $marks[$value] : __('Bez oznaczenia', 'core')); ?></span>
                                    </button>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </li>
                <?php endforeach; ?>
            </ul>

            <?php
            [$page, $pages, $per, $total] = [$errors['page'], $errors['pages'], $errors['per'], $errors['total']];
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
            <nav class="core-pager core-logins__pager" aria-label="<?php esc_attr_e('Strony błędów', 'core'); ?>">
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
