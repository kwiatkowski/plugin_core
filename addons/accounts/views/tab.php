<?php
/**
 * Settings → _Core → Użytkownicy: the accounts (Core\Addons\Accounts\Accounts::renderTab). The rows come as JSON
 * and addons/accounts/assets/accounts.js draws them: sorting by any column (admins first, then the last active – by
 * default), 15 a page with a pager, per account – a new password (a dialog, with a generator) and logging it out.
 *
 * @var list<array<string, mixed>> $rows
 * @var int $total
 * @var bool $more – more accounts than the list holds
 */

if (!defined('ABSPATH')) {
    exit;
}

$filters = [
    '' => __('Wszystkie', 'core'),
    'online' => __('Online', 'core'),
    'admins' => __('Administratorzy', 'core'),
    'blocked' => __('Zablokowane', 'core'),
    'inactive' => __('Nieaktywne', 'core'),
    'temporary' => __('Tymczasowe', 'core'),
    'force' => __('Do zmiany hasła', 'core'),
    'no2fa' => __('Bez 2FA', 'core'),
];

$columns = [
    'login' => __('Użytkownik', 'core'),
    'email' => __('E-mail', 'core'),
    'role' => __('Rola', 'core'),
    'registered' => __('Rejestracja', 'core'),
    'seen' => __('Ostatnio aktywny', 'core'),
    'sessions' => __('Sesje', 'core'),
    'twofa' => __('2FA', 'core'),
];
?>

<section class="core-set__card core-accounts">
    <header class="core-set__head">
        <h3><?php esc_html_e('Konta', 'core'); ?> <code><?php echo esc_html(number_format_i18n($total)); ?></code></h3>
        <?php if ($more): ?>
            <a href="<?php echo esc_url(admin_url('users.php')); ?>">
                <?php
                /* translators: %d: how many accounts are listed */
                echo esc_html(sprintf(__('tu %d – wszystkie w Użytkownikach', 'core'), count($rows)));
                ?>
            </a>
        <?php endif; ?>

        <!-- its form is under the settings' form (Accounts::renderTabForms) – forms can't be nested -->
        <button type="submit" form="core-logout-all" class="button core-set__danger" data-confirm="<?php esc_attr_e('Wylogować wszystkich użytkowników? Twoja bieżąca sesja zostaje.', 'core'); ?>" data-confirm-ok="<?php esc_attr_e('Wyloguj wszystkich', 'core'); ?>" data-confirm-danger><span class="dashicons dashicons-exit" aria-hidden="true"></span><?php esc_html_e('Wyloguj wszystkich', 'core'); ?></button>
    </header>

    <!-- search and filter – the list follows as you type (assets/accounts.js) -->
    <div class="core-accounts__toolbar">
        <label class="core-accounts__search-box">
            <span class="dashicons dashicons-search" aria-hidden="true"></span>
            <span class="screen-reader-text"><?php esc_html_e('Szukaj kont', 'core'); ?></span>
            <input type="search" class="core-accounts__search" placeholder="<?php esc_attr_e('Szukaj: login, nazwa, e-mail', 'core'); ?>" autocomplete="off" spellcheck="false">
        </label>
        <label class="core-accounts__filter-box">
            <span class="screen-reader-text"><?php esc_html_e('Pokaż', 'core'); ?></span>
            <select class="core-accounts__filter">
                <?php foreach ($filters as $value => $label): ?>
                    <option value="<?php echo esc_attr($value); ?>"><?php echo esc_html($label); ?></option>
                <?php endforeach; ?>
            </select>
        </label>
    </div>

    <div class="core-accounts__scroll">
        <table class="core-set__table core-accounts__table">
            <thead>
                <tr>
                    <th scope="col" class="core-accounts__check-head">
                        <label class="core-accounts__check"><input type="checkbox" class="core-accounts__all" aria-label="<?php esc_attr_e('Zaznacz wszystkich na tej stronie', 'core'); ?>"><span aria-hidden="true"></span></label>
                    </th>
                    <?php foreach ($columns as $key => $label): ?>
                        <th scope="col" aria-sort="none">
                            <button type="button" class="core-accounts__sort" data-sort="<?php echo esc_attr($key); ?>">
                                <?php echo esc_html($label); ?><span class="core-accounts__arrow" aria-hidden="true"></span>
                            </button>
                        </th>
                    <?php endforeach; ?>
                    <th scope="col" class="core-accounts__actions-head"><span class="screen-reader-text"><?php esc_html_e('Akcje', 'core'); ?></span></th>
                </tr>
            </thead>
            <tbody class="core-accounts__rows">
                <tr><td colspan="9" class="core-set__muted"><?php esc_html_e('Wczytuję…', 'core'); ?></td></tr>
            </tbody>
        </table>
    </div>

    <!-- the ticked accounts: how many, and what to do with them (assets/accounts.js) -->
    <div class="core-accounts__bulk" hidden>
        <span class="core-accounts__bulk-count"></span>
        <span class="core-accounts__menu">
            <button type="button" class="core-accounts__menu-toggle" aria-haspopup="menu" aria-expanded="false">
                <span class="dashicons dashicons-admin-generic" aria-hidden="true"></span><?php esc_html_e('Akcje', 'core'); ?>
                <span class="dashicons dashicons-arrow-down-alt2 core-accounts__caret" aria-hidden="true"></span>
            </button>
            <span class="core-accounts__menu-list" role="menu" hidden>
                <button type="button" role="menuitem" class="core-accounts__bulk-do" data-bulk="logout"><span class="dashicons dashicons-exit" aria-hidden="true"></span><?php esc_html_e('Wyloguj', 'core'); ?></button>
                <button type="button" role="menuitem" class="core-accounts__bulk-do" data-bulk="block"><span class="dashicons dashicons-lock" aria-hidden="true"></span><?php esc_html_e('Zablokuj logowanie', 'core'); ?></button>
                <button type="button" role="menuitem" class="core-accounts__bulk-do" data-bulk="unblock"><span class="dashicons dashicons-unlock" aria-hidden="true"></span><?php esc_html_e('Odblokuj logowanie', 'core'); ?></button>
                <button type="button" role="menuitem" class="core-accounts__bulk-do" data-bulk="force"><span class="dashicons dashicons-admin-network" aria-hidden="true"></span><?php esc_html_e('Wymuś zmianę hasła', 'core'); ?></button>
                <button type="button" role="menuitem" class="core-accounts__bulk-do" data-bulk="activate"><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span><?php esc_html_e('Aktywuj', 'core'); ?></button>
                <button type="button" role="menuitem" class="core-accounts__bulk-do" data-bulk="role"><span class="dashicons dashicons-groups" aria-hidden="true"></span><?php esc_html_e('Zmień rolę…', 'core'); ?></button>
            </span>
        </span>
        <button type="button" class="core-accounts__bulk-clear"><?php esc_html_e('Odznacz', 'core'); ?></button>
    </div>

    <!-- 15 a page – the pager always (one page: its arrows off) -->
    <nav class="core-accounts__pager core-pager" aria-label="<?php esc_attr_e('Strony listy kont', 'core'); ?>" hidden></nav>

    <script type="application/json" id="core-accounts-data"><?php echo wp_json_encode($rows, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?></script>
</section>
