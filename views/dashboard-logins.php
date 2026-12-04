<?php
/**
 * Dashboard widget „Próby logowania” (MKCore\Addons\Login\Limit::renderWidget) – in the look of „Informacje o serwisie”.
 * Everybody: today's numbers and the 7 days; administrators also the addresses, „Odblokuj” and the settings.
 *
 * @var array{since: int, fails: int, lockouts: int, days: array} $stats
 * @var array<string, array{f: int, t: int, l: int, u: int, n: int, long: bool, who: string[]}> $recent – shown: all the locked, at least 5
 * @var array<string, array> $hidden – the rest of the last day, under „Pokaż wszystkie”
 * @var array<string, array> $locked
 * @var array{0: int, 1: int} $today – failures, of them on existing accounts
 * @var list<array{label: string, ok: int, count: int}> $days – successful and failed
 * @var array{today: array{0: int, 1: int, 2: int}, week: array{0: int, 1: int, 2: int}} $periods – successful, failed, lockouts
 * @var list<array{l: string, i: string, t: int}> $logins – the latest successful ones (administrators)
 * @var bool $admin
 * @var string $settings
 * @var \MKCore\Addons\Login\Limit $limit
 * @var int $now
 */

if (!defined('ABSPATH')) {
    exit;
}

$max = max(1, ...array_column($days, 'count'), ...array_column($days, 'ok'));
$when = static function (int $time) use ($now): string {
    return wp_date('Y-m-d', $time) === wp_date('Y-m-d', $now)
        ? sprintf(__('dziś %s', 'mk-core'), wp_date('H:i', $time))
        : wp_date('d.m H:i', $time);
};
$until = static function (int $time) use ($now): string {
    return wp_date('Y-m-d', $time) === wp_date('Y-m-d', $now)
        ? sprintf(__('do %s', 'mk-core'), wp_date('H:i', $time))
        : sprintf(__('do %s', 'mk-core'), wp_date('d.m H:i', $time));
};
?>

<div class="mk-core-info core-logins">
    <!-- today and the 7 days side by side, as in „Historia” -->
    <div class="mk-core-info__header core-logins__hero">
        <?php foreach (['today' => __('Dziś', 'mk-core'), '7' => __('7 dni', 'mk-core')] as $key => $label):
            [$ok, $fails, $lockouts] = $periods[$key === 'today' ? 'today' : 'week'];
            ?>
            <?php if ($key !== 'today'): ?><span class="core-logins__sep" aria-hidden="true"></span><?php endif; ?>
            <div class="core-logins__period">
                <span class="mk-core-info__eyebrow"><?php echo esc_html($label); ?></span>
                <div class="core-logins__stats">
                    <?php foreach ([
                        [$ok, [__('udane', 'mk-core'), __('udane', 'mk-core'), __('udanych', 'mk-core')], __('udane logowania', 'mk-core'), false],
                        [$fails, [__('nieudana', 'mk-core'), __('nieudane', 'mk-core'), __('nieudanych', 'mk-core')], __('nieudane próby logowania', 'mk-core'), $fails > 0],
                        [$lockouts, [__('blokada', 'mk-core'), __('blokady', 'mk-core'), __('blokad', 'mk-core')], __('blokady adresów IP', 'mk-core'), $lockouts > 0],
                    ] as [$value, $forms, $title, $warn]):
                        $word = $value === 1 ? $forms[0] : (($value % 10 >= 2 && $value % 10 <= 4 && ($value % 100 < 12 || $value % 100 > 14)) ? $forms[1] : $forms[2]);
                        ?>
                        <div class="core-logins__stat<?php echo $warn ? ' core-logins__stat--warn' : ''; ?><?php echo $forms[0] === __('blokada', 'mk-core') ? ' core-logins__stat--lockouts' : ''; ?>" title="<?php echo esc_attr($title); ?>">
                            <b><?php echo esc_html(number_format_i18n($value)); ?></b>
                            <span><?php echo esc_html($word); ?></span>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endforeach; ?>
    </div>

    <div class="mk-core-info__section">
        <div class="mk-core-info__section-head">
            <span class="mk-core-info__heading"><?php esc_html_e('7 dni', 'mk-core'); ?></span>
            <span class="core-logins__legend">
                <span class="core-logins__key core-logins__key--ok"><?php esc_html_e('udane', 'mk-core'); ?></span>
                <span class="core-logins__key core-logins__key--fail"><?php esc_html_e('nieudane', 'mk-core'); ?></span>
            </span>
        </div>

        <div class="core-logins__chart" role="img" aria-label="<?php esc_attr_e('Udane i nieudane logowania w ostatnich 7 dniach', 'mk-core'); ?>">
            <?php foreach ($days as $i => $day): ?>
                <div class="core-logins__day<?php echo $i === 6 ? ' core-logins__day--today' : ''; ?>" title="<?php echo esc_attr(sprintf(__('%1$s: udane %2$s, nieudane %3$s', 'mk-core'), $day['label'], number_format_i18n($day['ok']), number_format_i18n($day['count']))); ?>">
                    <span class="core-logins__pair">
                        <?php foreach (['ok' => $day['ok'], 'fail' => $day['count']] as $kind => $value): ?>
                            <span class="core-logins__col">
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

    <?php if ($admin): ?>
        <div class="mk-core-info__section">
            <div class="mk-core-info__section-head">
                <span class="mk-core-info__heading"><?php esc_html_e('Ostatnie logowania', 'mk-core'); ?></span>
            </div>

            <?php if (!$logins): ?>
                <p class="core-logins__faint"><?php esc_html_e('Jeszcze nikt się nie zalogował.', 'mk-core'); ?></p>
            <?php else: ?>
                <ul class="core-logins__list">
                    <?php foreach ($logins as $entry):
                        $user = get_user_by('login', (string) $entry['l']);
                        ?>
                        <li class="core-logins__item core-logins__item--ok">
                            <span class="core-logins__face"><?php echo $user ? get_avatar($user, 28, 'mystery', '') : ''; ?></span>
                            <span class="core-logins__who">
                                <b><?php echo esc_html($user ? $user->display_name : (string) $entry['l']); ?></b>
                                <span class="core-logins__faint"><?php echo esc_html(implode(' · ', array_filter([$user && $user->display_name !== $user->user_login ? $user->user_login : '', (string) $entry['i']]))); ?></span>
                            </span>
                            <span class="core-logins__time"><?php echo esc_html($when((int) $entry['t'])); ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>

        <div class="mk-core-info__section">
            <div class="mk-core-info__section-head">
                <span class="mk-core-info__heading"><?php esc_html_e('Nieudane – zablokowane i ostatnie', 'mk-core'); ?></span>
                <?php if ($recent): ?>
                    <span class="core-logins__faint"><?php
                        $total = count($recent) + count($hidden);
                        /* translators: %s: number of addresses */
                        echo esc_html(sprintf($total === 1 ? __('%s adres z ostatniej doby', 'mk-core') : __('adresów z ostatniej doby: %s', 'mk-core'), number_format_i18n($total)));
                    ?></span>
                <?php endif; ?>
            </div>

            <?php if (!$recent): ?>
                <p class="core-logins__faint"><?php esc_html_e('Brak nieudanych prób z ostatniej doby.', 'mk-core'); ?></p>
            <?php else: ?>
                <?php $list = static function (array $rows) use ($now, $limit, $until): void { ?>
                    <?php foreach ($rows as $ip => $entry):
                        $isLocked = (int) $entry['u'] > $now;
                        $who = implode(', ', (array) $entry['who']);
                        $details = array_filter([
                            $who,
                            $isLocked && !empty($entry['long']) ? __('długa blokada', 'mk-core') : '',
                        ]);
                        ?>
                        <li class="core-logins__item">
                            <span class="core-logins__who">
                                <code><?php echo esc_html((string) $ip); ?></code>
                                <span class="core-logins__faint"><?php echo esc_html(implode(' · ', $details) ?: '—'); ?></span>
                            </span>

                            <?php if ($limit->isTrusted((string) $ip)): ?>
                                <span class="mk-core-info__pill mk-core-info__pill--on"><?php esc_html_e('zaufany', 'mk-core'); ?></span>
                            <?php elseif ($isLocked): ?>
                                <span class="mk-core-info__pill mk-core-info__pill--off"><?php echo esc_html($until((int) $entry['u'])); ?></span>
                            <?php else: ?>
                                <span class="mk-core-info__pill"><?php echo esc_html(sprintf(__('%1$d z %2$d', 'mk-core'), (int) $entry['f'], $limit->retries())); ?></span>
                            <?php endif; ?>

                            <?php if ($isLocked): ?>
                                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="core-logins__unlock">
                                    <input type="hidden" name="action" value="mk_core_login_unlock">
                                    <input type="hidden" name="ip" value="<?php echo esc_attr((string) $ip); ?>">
                                    <?php wp_nonce_field('mk_core_login_unlock'); ?>
                                    <button type="submit" class="mk-core-info__button"><?php esc_html_e('Odblokuj', 'mk-core'); ?></button>
                                </form>
                            <?php else: ?>
                                <span></span>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                <?php }; ?>

                <ul class="core-logins__list"><?php $list($recent); ?></ul>

                <?php if ($hidden): ?>
                    <!-- the rest – opened in place -->
                    <details class="core-logins__more">
                        <summary><?php /* translators: %s: number */ echo esc_html(sprintf(__('Pokaż wszystkie (%s)', 'mk-core'), number_format_i18n(count($recent) + count($hidden)))); ?></summary>
                        <ul class="core-logins__list"><?php $list($hidden); ?></ul>
                    </details>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <div class="mk-core-info__footer core-logins__footer">
        <span class="mk-core-info__note"><?php
            echo $stats['since']
                /* translators: 1: date, 2: attempts, 3: lockouts */
                ? esc_html(sprintf(__('razem od %1$s: %2$s prób, %3$s blokad', 'mk-core'), wp_date('d.m.Y', $stats['since']), number_format_i18n($stats['fails']), number_format_i18n($stats['lockouts'])))
                : esc_html__('jeszcze bez nieudanych prób', 'mk-core');
        ?></span>

        <?php if ($settings): ?>
            <a class="mk-core-info__button mk-core-info__settings" href="<?php echo esc_url($settings); ?>">
                <span class="dashicons dashicons-admin-generic" aria-hidden="true"></span><?php esc_html_e('Ustawienia logowania', 'mk-core'); ?>
            </a>
        <?php endif; ?>
    </div>
</div>
