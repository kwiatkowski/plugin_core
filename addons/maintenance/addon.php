<?php
/**
 * Addon Name: Tryb strony
 * Description: Zaślepka i żałoba. Strona „wkrótce” albo „prace serwisowe” dla niezalogowanych – szablony z motywu (coming-soon.php, maintenance.php), link podglądu dla klienta, zaufane IP.
 * Icon: hidden
 */

if (!defined('ABSPATH')) {
    exit;
}

add_action('core/register', static function (\Core\Plugin $core): void {
    $core->register(new \Core\Addons\Maintenance\Maintenance());
});

/** for the theme's templates: '' (off), 'coming-soon' or 'maintenance' */
function core_maintenance_mode(): string
{
    $module = \Core\Plugin::instance()->module('maintenance');

    return $module instanceof \Core\Addons\Maintenance\Maintenance ? $module->mode() : '';
}

/**
 * for the theme's templates: a text from the panel (Tryb strony → Treść) – soon_title, soon_text, maint_title, maint_text,
 * phone, button (the button's words), email (where the button writes; the site's admin e-mail if empty);
 * empty in the panel: $default, else the theme's own words (the filter core/maintenance/texts)
 */
function core_maintenance_text(string $key, string $default = ''): string
{
    $module = \Core\Plugin::instance()->module('maintenance');
    $text = $module instanceof \Core\Addons\Maintenance\Maintenance ? trim((string) \Core\Support\Settings::get($module, $key)) : '';

    if ($text !== '') {
        return $text;
    }

    return $default !== '' ? $default : (string) (\Core\Addons\Maintenance\Maintenance::themeTexts()[$key] ?? '');
}

/** for the theme's templates: the date set in the panel (the launch, the end of the works) as a timestamp – null: none */
function core_maintenance_until(): ?int
{
    $module = \Core\Plugin::instance()->module('maintenance');

    return $module instanceof \Core\Addons\Maintenance\Maintenance ? $module->until() : null;
}

/**
 * for the theme's templates: the contact under the words (Tryb strony → Treść → Kontakt) – what to show, ready to print;
 * [] when both are off or empty. The theme draws its own HTML from it (or calls core_maintenance_contact_html()):
 *   lead   – „Masz pytania? Skontaktuj się”
 *   email, mailto – the button's address and its href (hidden from address-collecting bots); '' – no button
 *   button – the button's words
 *   phone, tel – the number as typed and its href (tel:+48…); '' – no number
 *
 * @return array{lead: string, email: string, mailto: string, button: string, phone: string, tel: string}|array{}
 */
function core_maintenance_contact(): array
{
    $phone = core_maintenance_text('show_phone') !== '' ? core_maintenance_text('phone') : '';
    $digits = (string) preg_replace('/[^\d+]/', '', $phone);
    $email = core_maintenance_text('show_email') !== '' ? (string) sanitize_email(core_maintenance_text('email')) : '';

    if ($digits === '') {
        $phone = '';
    }

    if ($phone === '' && $email === '') {
        return [];
    }

    return [
        'lead' => core_maintenance_text('contact_lead'),
        'email' => $email,
        'mailto' => $email !== '' ? 'mailto:' . antispambot($email) : '',
        'button' => core_maintenance_text('button'),
        'phone' => $phone,
        'tel' => $digits !== '' ? 'tel:' . $digits : '',
    ];
}

/** a plain contact box (the page without a template of the theme, or a theme with no look of its own) – its HTML */
function core_maintenance_contact_html(): string
{
    $contact = core_maintenance_contact();

    if (!$contact) {
        return '';
    }

    $links = '';

    if ($contact['mailto'] !== '') {
        $links .= '<a class="core-contact__button core-contact__button--main" href="' . esc_attr($contact['mailto']) . '">' . esc_html($contact['button']) . '</a>';
    }

    if ($contact['tel'] !== '') {
        $links .= '<a class="core-contact__button" href="' . esc_attr($contact['tel']) . '">' . esc_html($contact['phone']) . '</a>';
    }

    return '<div class="core-contact"><p class="core-contact__lead">' . esc_html($contact['lead']) . '</p><div class="core-contact__links">' . $links . '</div></div>';
}
