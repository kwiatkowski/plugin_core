<?php

namespace Core\Modules\Forms;

use Core\Contracts\Describes;
use Core\Support\Project;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The frame of the Contact Form 7 mails (those with „Use HTML content type” on): a card with the logo on top, the
 * content, a note under the card with the copyright. Only the frame lives here – what the mail says stays in the
 * form's settings (Kontakt → Formularz → Wiadomość), so it can be edited in the panel.
 *
 * Tables and inline styles – what mail clients (Gmail, Outlook) render reliably. The logo: the project plugin's
 * assets/mail/logo.png (a PNG at twice its shown size – sharp on dense screens), else none.
 *
 * Filter `core/forms/mail` (array|false) – the look, false: CF7's own mails. Keys (all optional):
 *   logo (URL), logo_width (px), logo_alt, copyright (HTML), accent (the line under the logo, the button), link,
 *   quote (the quote's left line), quote_bg, line (between the fields), label, text, muted (the note), background,
 *   radius (the card), button_radius, shadow.
 */
final class ContactFormMail implements Describes
{
    /** @var array<string, string|int>|null */
    private static ?array $style = null;

    public function id(): string
    {
        return 'forms-mail';
    }

    public function name(): string
    {
        return __('Wygląd maili z formularzy', 'core');
    }

    public function about(): array
    {
        return [
            __('Maile z Contact Form 7 (z „Use HTML content type”) w ramce: logo projektu na górze, treść, stopka z copyright.', 'core'),
            __('Logo: assets/mail/logo.png pluginu projektu; wygląd zmienia filtr core/forms/mail.', 'core'),
        ];
    }

    public function state(): array
    {
        if (!defined('WPCF7_VERSION')) {
            return ['idle', __('brak Contact Form 7', 'core')];
        }

        return self::style() === null ? ['idle', __('wyłączony filtrem', 'core')] : ['on', __('działa', 'core')];
    }

    public function boot(): void
    {
        add_filter('wpcf7_mail_html_header', [self::class, 'header'], 10, 2);
        add_filter('wpcf7_mail_html_footer', [self::class, 'footer'], 10, 2);
    }

    /** @return array<string, string|int>|null the look, null: CF7's own */
    public static function style(): ?array
    {
        if (self::$style !== null) {
            return self::$style ?: null;
        }

        $site = wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);
        $logo = Project::path('assets/mail/logo.png');
        $size = $logo ? @getimagesize($logo) : false;

        $defaults = [
            'logo' => (string) Project::url('assets/mail/logo.png'),
            // drawn at half its pixels, at most 300
            'logo_width' => $size ? min(300, (int) round($size[0] / 2)) : 200,
            'logo_alt' => $site,
            'copyright' => '&copy; ' . esc_html(wp_date('Y')) . ' ' . esc_html($site),
            'accent' => '#1d2327',
            'link' => '#1d2327',
            'quote' => '#1d2327',
            'quote_bg' => '#f6f7f7',
            'line' => '#ececec',
            'label' => '#787c82',
            'text' => '#1d2327',
            'muted' => '#a7aaad',
            'background' => '#f4f4f4',
            'radius' => 8,
            'button_radius' => 4,
            'shadow' => 'rgba(0,0,0,.06)',
        ];

        $style = apply_filters('core/forms/mail', $defaults);
        self::$style = is_array($style) ? array_merge($defaults, $style) : [];

        return self::$style ?: null;
    }

    public static function header(string $header, $mail): string
    {
        $s = self::style();

        if ($s === null) {
            return $header;
        }

        $e = static fn (string $key): string => esc_attr((string) $s[$key]);
        $home = esc_url(home_url('/'));
        $title = esc_html(is_object($mail) && method_exists($mail, 'get') ? (string) $mail->get('subject', true) : '');
        $width = (int) $s['logo_width'];
        $logo = (string) $s['logo'] !== ''
            ? '<tr><td class="mail-pad" style="padding:24px 36px 20px; border-bottom:3px solid ' . $e('accent') . ';">'
                . '<a href="' . $home . '" style="text-decoration:none;"><img src="' . esc_url((string) $s['logo']) . '" width="' . $width . '" alt="' . $e('logo_alt') . '" style="display:block; border:0; width:' . $width . 'px; height:auto;"></a>'
                . '</td></tr>'
            : '<tr><td style="height:0; border-bottom:3px solid ' . $e('accent') . ';"></td></tr>';

        return '<!doctype html>
<html lang="pl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light">
<meta name="supported-color-schemes" content="light">
<title>' . $title . '</title>
<style>
  .mail-body p { margin: 0 0 16px; }
  .mail-body a { color: ' . $e('link') . '; }
  .mail-fields td { padding: 10px 0; border-bottom: 1px solid ' . $e('line') . '; vertical-align: top; }
  .mail-fields tr:last-child td { border-bottom: 0; }
  .mail-fields p { margin: 0; }
  .mail-label { width: 130px; color: ' . $e('label') . '; font-size: 13px; }
  .mail-quote { margin: 8px 0 24px; padding: 16px 18px; background: ' . $e('quote_bg') . '; border-left: 3px solid ' . $e('quote') . '; border-radius: 6px; }
  .mail-quote p:last-child { margin-bottom: 0; }
  .mail-button { display: inline-block; padding: 12px 22px; border-radius: ' . (int) $s['button_radius'] . 'px; background: ' . $e('accent') . '; color: #ffffff !important; text-decoration: none; font-weight: 600; }
  @media (max-width: 600px) {
    .mail-pad { padding-left: 20px !important; padding-right: 20px !important; }
    .mail-label { width: 100px; }
  }
</style>
</head>
<body style="margin:0; padding:0; background:' . $e('background') . '; -webkit-text-size-adjust:100%;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:' . $e('background') . ';">
<tr><td align="center" style="padding:32px 12px;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px; background:#ffffff; border-radius:' . (int) $s['radius'] . 'px; overflow:hidden; box-shadow:0 4px 24px ' . $e('shadow') . ';">

' . $logo . '

<tr><td class="mail-pad mail-body" style="padding:32px 36px; font-family:Arial,Helvetica,sans-serif; font-size:15px; line-height:1.6; color:' . $e('text') . ';">

';
    }

    public static function footer(string $footer, $mail): string
    {
        $s = self::style();

        if ($s === null) {
            return $footer;
        }

        $home = esc_url(home_url('/'));
        $host = esc_html((string) wp_parse_url(home_url(), PHP_URL_HOST));
        $note = is_object($mail) && method_exists($mail, 'name') && $mail->name() === 'mail_2'
            ? __('To automatyczne potwierdzenie formularza kontaktowego wysłanego na stronie', 'core')
            : __('Wiadomość wysłana z formularza kontaktowego na stronie', 'core');

        return '

</td></tr>

</table>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;">
<tr><td align="center" style="padding:18px 12px 0; font-family:Arial,Helvetica,sans-serif; font-size:12px; line-height:1.6; color:' . esc_attr((string) $s['muted']) . ';">
  ' . esc_html($note) . ' <a href="' . $home . '" style="color:' . esc_attr((string) $s['label']) . '; text-decoration:underline;">' . $host . '</a>.<br>
  ' . wp_kses_post((string) $s['copyright']) . '
</td></tr>
</table>
</td></tr>
</table>
</body>
</html>';
    }
}
