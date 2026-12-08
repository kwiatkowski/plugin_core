<?php
/**
 * Dashboard widget „Próby logowania” (Core\Addons\Login\Limit::renderWidget) – in the look of „Informacje o serwisie”.
 * Everybody: today's numbers and the 7 days; administrators also the addresses, „Odblokuj” and the settings.
 *
 * @var array{since: int, fails: int, lockouts: int, days: array} $stats
 * @var array<string, array{f: int, t: int, l: int, u: int, n: int, long: bool, who: string[]}> $locked – the locked addresses
 * @var array{0: int, 1: int} $today – failures, of them on existing accounts
 * @var list<array{label: string, ok: int, count: int}> $days – successful and failed
 * @var array{today: array{0: int, 1: int, 2: int}, week: array{0: int, 1: int, 2: int}} $periods – successful, failed, lockouts
 * @var list<array{l: string, i: string, t: int, k?: string}> $logins – a page of the attempts, successful and failed (administrators)
 * @var int $page
 * @var int $pages
 * @var int $total – all the attempts kept
 * @var int $per – a page
 * @var string $filter – the filter: all, ok, fail
 * @var array{all: int, ok: int, fail: int} $counts
 * @var list<array{day: string, label: string, count: int}>|array<string, array> $dayList – the days on the list
 * @var array<string, array{login: string, count: int}> $people – who is on the list
 * @var string $pickedDay – the chosen day, '' – all
 * @var string $pickedWho – the chosen login, '' – everybody
 * @var bool $admin
 * @var string $settings
 * @var \Core\Addons\Login\Limit $limit
 * @var int $now
 */

if (!defined('ABSPATH')) {
    exit;
}

$max = max(1, ...array_column($days, 'count'), ...array_column($days, 'ok'));
// the row: the hour – its day is on the line above (assets/css/day.css)
$when = static fn (int $time): string => wp_date('H:i', $time);
$until = static function (int $time) use ($now): string {
    return wp_date('Y-m-d', $time) === wp_date('Y-m-d', $now)
        ? sprintf(__('do %s', 'core'), wp_date('H:i', $time))
        : sprintf(__('do %s', 'core'), wp_date('d.m H:i', $time));
};
?>

<div class="core-info core-logins">
    <?php if (empty($full)): ?>
    <!-- today and the 7 days side by side, as in „Historia” -->
    <div class="core-info__header core-logins__hero">
        <?php foreach (['today' => __('Dziś', 'core'), '7' => __('7 dni', 'core')] as $key => $label):
            [$ok, $fails, $lockouts] = $periods[$key === 'today' ? 'today' : 'week'];
            ?>
            <?php if ($key !== 'today'): ?><span class="core-logins__sep" aria-hidden="true"></span><?php endif; ?>
            <div class="core-logins__period">
                <span class="core-info__eyebrow"><?php echo esc_html($label); ?></span>
                <div class="core-logins__stats">
                    <?php foreach ([
                        [$ok, [__('udane', 'core'), __('udane', 'core'), __('udanych', 'core')], __('udane logowania', 'core'), false],
                        [$fails, [__('nieudana', 'core'), __('nieudane', 'core'), __('nieudanych', 'core')], __('nieudane próby logowania', 'core'), $fails > 0],
                        [$lockouts, [__('blokada', 'core'), __('blokady', 'core'), __('blokad', 'core')], __('blokady adresów IP', 'core'), $lockouts > 0],
                    ] as [$value, $forms, $title, $warn]):
                        $word = $value === 1 ? $forms[0] : (($value % 10 >= 2 && $value % 10 <= 4 && ($value % 100 < 12 || $value % 100 > 14)) ? $forms[1] : $forms[2]);
                        ?>
                        <div class="core-logins__stat<?php echo $warn ? ' core-logins__stat--warn' : ''; ?><?php echo $forms[0] === __('blokada', 'core') ? ' core-logins__stat--lockouts' : ''; ?>" title="<?php echo esc_attr($title); ?>">
                            <b><?php echo esc_html(number_format_i18n($value)); ?></b>
                            <span><?php echo esc_html($word); ?></span>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endforeach; ?>
    </div>

    <div class="core-info__section">
        <div class="core-info__section-head">
            <span class="core-info__heading"><?php esc_html_e('7 dni', 'core'); ?></span>
            <span class="core-logins__legend">
                <span class="core-logins__key core-logins__key--ok"><?php esc_html_e('udane', 'core'); ?></span>
                <span class="core-logins__key core-logins__key--fail"><?php esc_html_e('nieudane', 'core'); ?></span>
            </span>
        </div>

        <!-- a click on a day: the list of that day; on a bar – also its kind (dashboard.js) -->
        <div class="core-logins__chart<?php echo $admin && $pickedDay !== '' ? ' has-pick' : ''; ?>" role="img" aria-label="<?php esc_attr_e('Udane i nieudane logowania w ostatnich 7 dniach', 'core'); ?>">
            <?php foreach ($days as $i => $day): ?>
                <div class="core-logins__day<?php echo $i === 6 ? ' core-logins__day--today' : ''; ?><?php echo $admin && $pickedDay === $day['day'] ? ' is-picked' : ''; ?>"<?php echo $admin ? ' data-core-chart-day="' . esc_attr($day['day']) . '" role="button" tabindex="0"' : ''; ?> title="<?php echo esc_attr(sprintf(__('%1$s: udane %2$s, nieudane %3$s', 'core'), $day['label'], number_format_i18n($day['ok']), number_format_i18n($day['count']))); ?>">
                    <span class="core-logins__pair">
                        <?php foreach (['ok' => $day['ok'], 'fail' => $day['count']] as $kind => $value): ?>
                            <span class="core-logins__col"<?php echo $admin ? ' data-core-chart-kind="' . esc_attr($kind) . '"' : ''; ?>>
                                <span class="core-logins__count"><?php echo $value ? esc_html(number_format_i18n($value)) : ''; ?></span>
                                <i class="core-logins__bar core-logins__bar--<?php echo esc_attr($kind); ?>" style="height: <?php echo esc_attr((string) max(2, (int) round($value / $max * 56))); ?>px"></i>
                            </span>
                        <?php endforeach; ?>
                    </span>
                    <span class="core-logins__label"><?php echo esc_html($day['label']); ?></span>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>

    <?php if ($admin): ?>
        <?php if ($locked): ?>
            <div class="core-info__section">
                <div class="core-info__section-head">
                    <span class="core-info__heading"><?php esc_html_e('Zablokowane adresy', 'core'); ?></span>
                </div>

                <ul class="core-logins__list">
                    <?php foreach ($locked as $ip => $entry): ?>
                        <li class="core-logins__item">
                            <span class="core-logins__who">
                                <code><?php echo esc_html((string) $ip); ?></code>
                                <span class="core-logins__faint"><?php echo esc_html(implode(' · ', array_filter([implode(', ', (array) $entry['who']), !empty($entry['long']) ? __('długa blokada', 'core') : ''])) ?: '—'); ?></span>
                            </span>
                            <span class="core-info__pill core-info__pill--off"><?php echo esc_html($until((int) $entry['u'])); ?></span>
                            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="core-logins__unlock">
                                <input type="hidden" name="action" value="core_login_unlock">
                                <input type="hidden" name="ip" value="<?php echo esc_attr((string) $ip); ?>">
                                <?php wp_nonce_field('core_login_unlock'); ?>
                                <button type="submit" class="core-info__button"><?php esc_html_e('Odblokuj', 'core'); ?></button>
                            </form>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <!-- a page asked: only this part reloads (dashboard.js) -->
        <div class="core-info__section core-logins__attempts" data-core-part="attempts">
            <?php if ($counts['all'] || $pickedDay !== '' || $pickedWho !== ''): ?>
                <!-- the kinds on the left, the day and the person on the right – as in „Historia”; dashboard.js asks for the list -->
                <?php $kinds = ['all' => __('Wszystkie', 'core'), 'ok' => __('Udane', 'core'), 'fail' => __('Nieudane', 'core')]; ?>
                <div class="core-logins__filters core-filterbar">
                    <div class="core-logins__chips core-filterbar__chips" role="tablist" aria-label="<?php esc_attr_e('Rodzaj logowań', 'core'); ?>">
                        <?php foreach ($kinds as $value => $label): ?>
                            <button type="button" class="core-chip<?php echo $filter === $value ? ' is-on' : ''; ?>" role="tab" aria-selected="<?php echo $filter === $value ? 'true' : 'false'; ?>" data-core-kind="<?php echo esc_attr($value); ?>">
                                <?php echo esc_html($label); ?> <b><?php echo esc_html(number_format_i18n($counts[$value])); ?></b>
                            </button>
                        <?php endforeach; ?>
                    </div>

                    <!-- a narrow widget: the kinds in a dropdown instead of the chips (.core-filterbar, assets/css/dropdown.css) -->
                    <div class="core-dropdown core-filterbar__kind<?php echo $filter !== 'all' ? ' is-chosen' : ''; ?>">
                        <button type="button" class="core-dropdown__toggle" aria-haspopup="listbox" aria-expanded="false" title="<?php echo esc_attr($kinds[$filter] ?? $kinds['all']); ?>">
                            <span class="core-dropdown__name"><?php echo esc_html($kinds[$filter] ?? $kinds['all']); ?></span>
                            <b class="core-filterbar__count"><?php echo esc_html(number_format_i18n($counts[$filter] ?? $counts['all'])); ?></b>
                            <span class="dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span>
                        </button>
                        <div class="core-dropdown__list" role="listbox" hidden>
                            <?php foreach ($kinds as $value => $label): ?>
                                <button type="button" class="core-dropdown__item<?php echo $filter === $value ? ' is-on' : ''; ?>" role="option" aria-selected="<?php echo $filter === $value ? 'true' : 'false'; ?>" data-core-kind="<?php echo esc_attr($value); ?>">
                                    <span class="dashicons dashicons-<?php echo esc_attr(['all' => 'list-view', 'ok' => 'yes', 'fail' => 'no-alt'][$value]); ?>" aria-hidden="true"></span><span class="core-dropdown__name"><?php echo esc_html($label); ?></span><b><?php echo esc_html(number_format_i18n($counts[$value])); ?></b>
                                </button>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <?php
                    // the chosen day even when the other filters leave nothing on it – its name, not the date
                    $chosenDay = $dayList[$pickedDay]['label'] ?? ($pickedDay !== '' ? \Core\Support\Dates::dayLabel((int) (new \DateTimeImmutable($pickedDay . ' 12:00', wp_timezone()))->getTimestamp()) : '');
                    $whoUser = static fn (string $login) => get_user_by('login', $login) ?: (is_email($login) ? get_user_by('email', $login) : false);
                    $pickedUser = $pickedWho !== '' ? $whoUser($pickedWho) : false;
                    ?>
                    <div class="core-dropdowns">
                    <div class="core-dropdown<?php echo $pickedDay !== '' ? ' is-chosen' : ''; ?>">
                        <button type="button" class="core-dropdown__toggle" aria-haspopup="listbox" aria-expanded="false" title="<?php echo esc_attr($pickedDay !== '' ? $chosenDay : __('Wszystkie dni', 'core')); ?>">
                            <span class="dashicons dashicons-calendar-alt" aria-hidden="true"></span>
                            <span class="core-dropdown__name"><?php echo esc_html($pickedDay !== '' ? $chosenDay : __('Wszystkie dni', 'core')); ?></span>
                            <span class="dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span>
                        </button>
                        <div class="core-dropdown__list" role="listbox" hidden>
                            <button type="button" class="core-dropdown__item<?php echo $pickedDay === '' ? ' is-on' : ''; ?>" role="option" data-core-day="">
                                <span class="dashicons dashicons-calendar-alt" aria-hidden="true"></span><span class="core-dropdown__name"><?php esc_html_e('Wszystkie dni', 'core'); ?></span>
                            </button>
                            <?php foreach ($dayList as $option): ?>
                                <button type="button" class="core-dropdown__item<?php echo $pickedDay === $option['day'] ? ' is-on' : ''; ?>" role="option" data-core-day="<?php echo esc_attr($option['day']); ?>">
                                    <span class="dashicons dashicons-calendar" aria-hidden="true"></span><span class="core-dropdown__name"><?php echo esc_html($option['label']); ?></span><b><?php echo esc_html(number_format_i18n($option['count'])); ?></b>
                                </button>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <div class="core-dropdown<?php echo $pickedWho !== '' ? ' is-chosen' : ''; ?>">
                        <button type="button" class="core-dropdown__toggle" aria-haspopup="listbox" aria-expanded="false" title="<?php echo esc_attr($pickedWho !== '' ? ($pickedUser ? $pickedUser->display_name : $pickedWho) : __('Wszyscy', 'core')); ?>">
                            <?php echo $pickedUser ? get_avatar($pickedUser, 20, 'mystery', '', ['class' => 'core-dropdown__face']) : '<span class="dashicons dashicons-groups" aria-hidden="true"></span>'; ?>
                            <span class="core-dropdown__name"><?php echo esc_html($pickedWho !== '' ? ($pickedUser ? $pickedUser->display_name : $pickedWho) : __('Wszyscy', 'core')); ?></span>
                            <span class="dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span>
                        </button>
                        <div class="core-dropdown__list" role="listbox" hidden>
                            <button type="button" class="core-dropdown__item<?php echo $pickedWho === '' ? ' is-on' : ''; ?>" role="option" data-core-who="">
                                <span class="dashicons dashicons-groups" aria-hidden="true"></span><span class="core-dropdown__name"><?php esc_html_e('Wszyscy', 'core'); ?></span>
                            </button>
                            <?php foreach ($people as $option):
                                $optionUser = $whoUser($option['login']);
                                ?>
                                <button type="button" class="core-dropdown__item<?php echo $pickedWho === $option['login'] ? ' is-on' : ''; ?>" role="option" data-core-who="<?php echo esc_attr($option['login']); ?>" title="<?php echo esc_attr($option['login']); ?>">
                                    <?php echo $optionUser ? get_avatar($optionUser, 20, 'mystery', '', ['class' => 'core-dropdown__face']) : '<span class="dashicons dashicons-admin-users" aria-hidden="true"></span>'; ?><span class="core-dropdown__name"><?php echo esc_html($optionUser ? $optionUser->display_name : $option['login']); ?></span><b><?php echo esc_html(number_format_i18n($option['count'])); ?></b>
                                </button>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <?php if ($filter !== 'all' || $pickedDay !== '' || $pickedWho !== ''): ?>
                        <button type="button" class="core-dropdowns__clear" data-core-clear title="<?php esc_attr_e('Wyczyść filtry', 'core'); ?>" aria-label="<?php esc_attr_e('Wyczyść filtry', 'core'); ?>"><span class="dashicons dashicons-no-alt" aria-hidden="true"></span></button>
                    <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>

            <?php if (!$logins): ?>
                <p class="core-logins__faint"><?php echo esc_html($counts['all'] || $pickedDay !== '' || $pickedWho !== '' || $filter !== 'all' ? __('Brak logowań spełniających warunki.', 'core') : __('Jeszcze nikt się nie logował.', 'core')); ?></p>
            <?php else: ?>
                <ul class="core-logins__list">
                    <?php $day = '';
                    foreach ($logins as $entry):
                        $kind = in_array($entry['k'] ?? 'ok', ['ok', 'fail', 'lock'], true) ? ($entry['k'] ?? 'ok') : 'ok';
                        $login = (string) $entry['l'];
                        $user = $login === '' ? false : (get_user_by('login', $login) ?: (is_email($login) ? get_user_by('email', $login) : false));
                        $name = $user ? $user->display_name : ($login !== '' ? $login : ($kind === 'lock' ? __('Blokada adresu', 'core') : '—'));
                        $what = [
                            'ok' => __('zalogowano', 'core'),
                            'fail' => $user ? __('nieudane – złe hasło', 'core') : __('nieudane – nie ma takiego konta', 'core'),
                            'lock' => __('zablokowano adres', 'core'),
                        ][$kind];
                        $details = array_filter([
                            $kind !== 'ok' ? $what : '',
                            $user && $user->display_name !== $user->user_login ? $user->user_login : '',
                            (string) $entry['i'],
                            \Core\Support\UserAgent::label((string) ($entry['a'] ?? '')),
                        ]);
                        ?>
                        <?php if (wp_date('Y-m-d', (int) $entry['t']) !== $day):
                            $day = wp_date('Y-m-d', (int) $entry['t']); ?>
                            <li class="core-day"><?php echo esc_html(\Core\Support\Dates::dayLabel((int) $entry['t'])); ?></li>
                        <?php endif; ?>
                        <li class="core-logins__item core-logins__item--attempt core-logins__item--<?php echo esc_attr($kind); ?>">
                            <span class="core-logins__face" title="<?php echo esc_attr($what); ?>">
                                <?php echo $user ? get_avatar($user, 28, 'mystery', '') : '<span class="core-logins__blank dashicons dashicons-admin-users" aria-hidden="true"></span>'; ?>
                                <span class="core-logins__badge dashicons dashicons-admin-network" aria-hidden="true"></span>
                            </span>
                            <span class="core-logins__who">
                                <b><?php echo esc_html($name); ?></b>
                                <span class="core-logins__faint"><?php echo esc_html(implode(' · ', $details)); ?></span>
                            </span>
                            <span class="core-logins__time"><?php echo esc_html($when((int) $entry['t'])); ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>

                <?php
                // the pager as in „Historia” (assets/css/pager.css): 1–10 z 23, ‹ 1 … 4 5 6 … 12 › – dashboard.js asks for the page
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
                <nav class="core-pager core-logins__pager" aria-label="<?php esc_attr_e('Strony logowań', 'core'); ?>">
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
    <?php endif; ?>

    <?php if ($stats['since'] || $settings): ?>
    <div class="core-info__footer core-logins__footer">
        <?php if ($stats['since']): ?>
            <span class="core-info__note"><?php
                /* translators: 1: date, 2: attempts, 3: lockouts */
                echo esc_html(sprintf(__('razem od %1$s: %2$s prób, %3$s blokad', 'core'), wp_date('d.m.Y', $stats['since']), number_format_i18n($stats['fails']), number_format_i18n($stats['lockouts'])));
            ?></span>
        <?php endif; ?>

        <?php if ($settings): ?>
            <!-- as „Historia”'s button: the settings tab's name and icon (addons/login/addon.php) -->
            <a class="core-info__button core-info__settings" href="<?php echo esc_url($settings); ?>">
                <span class="dashicons dashicons-lock" aria-hidden="true"></span><?php esc_html_e('Logowanie', 'core'); ?>
            </a>
        <?php endif; ?>
    </div>
    <?php endif; ?>
</div>
