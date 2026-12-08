<?php

namespace Core\Modules\General;

use Core\Contracts\Configurable;
use Core\Support\Settings;

/**
 * Settings → _Core → Ustawienia ogólne (the second tab, after Przegląd): the plugin's global settings.
 *
 *  - the parts that run in the background (self::PARTS) – each switched on or off here; Plugin::boot() leaves the
 *    switched-off ones (and all of them while this module is off on Przegląd) unbooted.
 *  - WordPress: the block editor – off by default, the classic one in posts, pages and widgets; WordPress' emoji – off by default
 *    (no script, styles nor s.w.org; the browser shows emoji itself) – in place of the Classic Editor and
 *    Disable Emojis plugins;
 *  - comments – off by default: none on the site, in the panel, the REST API nor the feeds (the saved ones stay);
 *  - off by default, what most sites don't use: the tags WordPress adds to <head> (generator, RSD, WLW, shortlink,
 *    REST links), the block styles on the site, oEmbed (others embedding this site's posts), jQuery Migrate on the site;
 *  - on by default, switchable: the RSS feeds and the search (off – their addresses are a 404);
 *  - file names without Polish letters and spaces (always); large photos scaled down to image_max, their original deleted;
 *  - HTML and JS uploads – off by default (html_js): nobody, administrators too; allowed – WordPress's own rule (administrators);
 *  - SVG uploads – for administrators only; every file is cleaned on upload: no <script>, no <foreignObject>, no on…
 *    attributes, no javascript: links; a file with entity declarations (XXE) or that isn't valid XML is refused. The
 *    media library shows SVGs instead of an empty tile.
 */
final class GeneralSettings implements Configurable
{
    /** the parts switched in this tab – module ids */
    // not Zabezpieczenia (hardening) nor Aktualizacja z listy projektów (update) – they always run, no switch (an update
    // is allowed or held in the projects list)
    public const PARTS = ['dashboard', 'env-switcher', 'scroll-top', 'forms-slack', 'forms-mail', 'site'];

    /** @return array<string, array{0: string, 1: string}> the parts: id => [name, what it does] */
    public static function parts(): array
    {
        return [
            'dashboard' => [__('Widgety w kokpicie', 'core'), __('dla wszystkich zalogowanych; akcje i szczegóły tylko dla administratora', 'core')],
            'env-switcher' => [__('Przełącznik środowisk', 'core'), __('plakietka i menu środowisk w pasku administratora', 'core')],
            'scroll-top' => [__('Przewiń do góry', 'core'), __('okrągły przycisk w prawym dolnym rogu strony: podczas przewijania postęp w procentach, potem strzałka do góry', 'core')],
            'forms-slack' => [__('Formularze na Slacka', 'core'), __('wysłane formularze Contact Form 7 na kanał Slacka strony', 'core')],
            'forms-mail' => [__('Wygląd maili z formularzy', 'core'), __('maile Contact Form 7 w ramce z logo projektu i stopką', 'core')],
            'site' => [__('Pola strony (ACF)', 'core'), __('pola ACF w acf-json/ pluginu projektu, strona opcji „Witryna”, układ pól w panelu', 'core')],
        ];
    }

    /** @return string[] the parts switched off in this tab – read before anything boots, without the fields */
    public static function partsOff(): array
    {
        $stored = Settings::stored('general');

        return array_values(array_filter(self::PARTS, static fn (string $id): bool => array_key_exists($id, $stored) && !$stored[$id]));
    }

    public function id(): string
    {
        return 'general';
    }

    /** the tab's cards: their descriptions */
    public function sections(): array
    {
        return [
            __('WordPress', 'core') => __('Części WordPressa, których strona zwykle nie potrzebuje.', 'core'),
            __('Funkcje', 'core') => __('Co ta wtyczka robi w panelu i na stronie. Każdą funkcję możesz wyłączyć osobno – wyłączona przestaje działać, jej ustawienia zostają.', 'core'),
            __('Przewiń do góry', 'core') => __('Okrągły przycisk w prawym dolnym rogu strony: podczas przewijania postęp w procentach, potem strzałka do góry.', 'core'),
            __('Pliki', 'core') => __('Co można wgrywać do biblioteki mediów. Nazwy plików zawsze bez polskich znaków i spacji (zdjęcie ąę.jpg → zdjecie-ae.jpg).', 'core'),
        ];
    }

    public function fields(): array
    {
        $fields = [];

        foreach (self::parts() as $id => [$name, $what]) {
            $fields[] = ['key' => $id, 'label' => $name, 'type' => 'checkbox', 'default' => true, 'caption' => __('włączone', 'core'), 'hint' => $what, 'section' => __('Funkcje', 'core')];
        }

        // Formularze na Slacka: where it goes; without SLACK_HOOK nothing to send with – blocked, the line to add
        $hook = \Core\Modules\Report\SiteReport::config('SLACK_HOOK');
        $channel = \Core\Modules\Report\SiteReport::config('SLACK_CHANNEL');

        // Przewiń do góry: switched in its own card, its colour under the switch
        foreach ($fields as &$field) {
            if ($field['key'] === 'forms-slack') {
                if ($hook === '') {
                    $field['blocked'] = __('Brak SLACK_HOOK w .env – bez niego nie ma dokąd wysyłać.', 'core');
                    $field['hint'] = __('dodaj do .env', 'core');
                    $field['cli'] = 'SLACK_HOOK=https://hooks.slack.com/services/…';
                    $field['cli_env'] = true;
                } elseif (!defined('WPCF7_VERSION')) {
                    $field['hint'] = __('brak Contact Form 7, nie ma czego wysyłać', 'core');
                } else {
                    /* translators: %s: the Slack channel */
                    $field['hint'] = sprintf(__('formularze Contact Form 7 → %s', 'core'), $channel !== '' ? $channel : __('kanał webhooka', 'core'));
                    $field['cli'] = 'wp slack-test';
                    $field['run'] = 'slack-test';
                }
            }

            if ($field['key'] === 'forms-mail' && !defined('WPCF7_VERSION')) {
                $field['hint'] = __('brak Contact Form 7, nie ma czego obramować', 'core');
            }

            if ($field['key'] === 'site' && !function_exists('acf_add_options_page')) {
                $field['hint'] = __('brak ACF Pro – moduł nic nie robi', 'core');
            }

            if ($field['key'] === 'scroll-top') {
                $field['label'] = __('Przycisk', 'core');
                $field['hint'] = '';
                $field['caption'] = __('włączony', 'core');
                $field['section'] = __('Przewiń do góry', 'core');
            }
        }
        unset($field);

        // the widgets one by one – right under „Widgety w kokpicie”
        $at = array_search('dashboard', array_column($fields, 'key'), true);
        $login = \Core\Plugin::instance()->module('login');
        $widgets = [
            [
                'key' => 'widget_info',
                'label' => __('Informacje o serwisie', 'core'),
                'type' => 'checkbox',
                'default' => true,
                'caption' => __('włączony', 'core'),
                'hint' => __('wersje, środowisko, aktualizacje; administrator – też moduły i ustawienia', 'core'),
                'needs' => 'dashboard',
                'section' => __('Funkcje', 'core'),
            ],
            [
                'key' => 'widget_logins',
                'label' => __('Próby logowania', 'core'),
                'type' => 'checkbox',
                'default' => true,
                'caption' => __('włączony', 'core'),
                'hint' => __('nieudane próby dziś i przez 7 dni; administrator – też adresy IP i odblokowanie', 'core'),
                'needs' => 'dashboard',
                'section' => __('Funkcje', 'core'),
            ] + (!$login instanceof \Core\Addons\Login\Login || !Settings::get($login, 'limit') ? ['blocked' => __('Włącz moduł Logowanie i w nim Limit prób – bez niego nie ma czego liczyć.', 'core')] : []),
            [
                'key' => 'widget_history',
                'label' => __('Historia', 'core'),
                'type' => 'checkbox',
                'default' => true,
                'caption' => __('włączony', 'core'),
                'hint' => __('ostatnie zdarzenia, dziś i 7 dni; inni niż administrator – tylko treści i media, bez adresów IP', 'core'),
                'needs' => 'dashboard',
                'section' => __('Funkcje', 'core'),
            ] + (!\Core\Plugin::instance()->module('history') instanceof \Core\Addons\History\History ? ['blocked' => __('Włącz moduł Historia – bez niego nie ma czego pokazać.', 'core')] : []),
        ];
        array_splice($fields, $at === false ? count($fields) : $at + 1, 0, $widgets);

        $fields = [
            ...$fields,
            [
                'key' => 'scroll_top_percent',
                'label' => __('Procenty', 'core'),
                'type' => 'checkbox',
                'default' => true,
                'caption' => __('pokazuj podczas przewijania', 'core'),
                'hint' => __('po wyłączeniu zawsze strzałka', 'core'),
                'needs' => 'scroll-top',
                'section' => __('Przewiń do góry', 'core'),
            ],
            [
                'key' => 'scroll_top_color',
                'label' => __('Kolor', 'core'),
                'type' => 'color',
                'default' => '',
                'hint' => __('pierścień, procenty i strzałka; pusto – kolor linków motywu', 'core'),
                'needs' => 'scroll-top',
                'section' => __('Przewiń do góry', 'core'),
            ],
            [
                'key' => 'block_editor',
                'label' => __('Edytor blokowy', 'core'),
                'type' => 'checkbox',
                'default' => false,
                'caption' => __('włączony', 'core'),
                'hint' => __('we wpisach, stronach i widżetach; wyłączony – edytor klasyczny', 'core'),
                'section' => __('WordPress', 'core'),
            ],
            [
                'key' => 'emoji',
                'label' => __('Emoji WordPressa', 'core'),
                'type' => 'checkbox',
                'default' => false,
                'caption' => __('włączone', 'core'),
                'hint' => __('jego skrypt, style i połączenie z WordPress.org na każdej stronie; wyłączone – emoji w treści dalej widać, pokazuje je przeglądarka', 'core'),
                'section' => __('WordPress', 'core'),
            ],
            [
                'key' => 'comments',
                'label' => __('Komentarze', 'core'),
                'type' => 'checkbox',
                'default' => false,
                'caption' => __('włączone', 'core'),
                'hint' => __('pod wpisami i stronami; wyłączone – bez formularzy na stronie, bez menu i licznika w panelu, zapisane komentarze zostają w bazie', 'core'),
                'section' => __('WordPress', 'core'),
            ],
            [
                'key' => 'search',
                'label' => __('Wyszukiwarka', 'core'),
                'type' => 'checkbox',
                'default' => true,
                'caption' => __('włączona', 'core'),
                'hint' => __('wyniki pod adresem ?s=…; wyłączona – ten adres to błąd 404, formularz wyszukiwania znika', 'core'),
                'section' => __('WordPress', 'core'),
            ],
            [
                'key' => 'feeds',
                'label' => __('Kanały RSS', 'core'),
                'type' => 'checkbox',
                'default' => true,
                'caption' => __('włączone', 'core'),
                'hint' => __('nowe wpisy pod /feed/ dla czytników; wyłączone – błąd 404 i bez linków w nagłówku strony', 'core'),
                'section' => __('WordPress', 'core'),
            ],
            [
                'key' => 'embeds',
                'label' => __('Osadzanie wpisów (oEmbed)', 'core'),
                'type' => 'checkbox',
                'default' => false,
                'caption' => __('włączone', 'core'),
                'hint' => __('inne strony mogą wstawić wpis z tej strony jako kartę; wyłączone – filmy z YouTube itp. w treści działają dalej', 'core'),
                'section' => __('WordPress', 'core'),
            ],
            [
                'key' => 'block_styles',
                'label' => __('Style bloków', 'core'),
                'type' => 'checkbox',
                'default' => false,
                'caption' => __('włączone', 'core'),
                'hint' => __('CSS edytora blokowego na każdej stronie; potrzebne tylko, gdy treść jest układana z bloków', 'core'),
                'section' => __('WordPress', 'core'),
            ],
            [
                'key' => 'jquery_migrate',
                'label' => __('jQuery Migrate', 'core'),
                'type' => 'checkbox',
                'default' => false,
                'caption' => __('włączony', 'core'),
                'hint' => __('na stronie – dla starych skryptów pisanych pod dawne jQuery; w panelu jest zawsze', 'core'),
                'section' => __('WordPress', 'core'),
            ],
            [
                'key' => 'head_tags',
                'label' => __('Znaczniki WordPressa', 'core'),
                'type' => 'checkbox',
                'default' => false,
                'caption' => __('włączone', 'core'),
                'hint' => __('wersja WordPressa, linki RSD, WLW, krótki adres i REST API w nagłówku strony; wyłączone – strona działa tak samo, mniej o sobie zdradza', 'core'),
                'section' => __('WordPress', 'core'),
            ],
            [
                'key' => 'recaptcha_badge',
                'label' => __('Znaczek reCAPTCHA', 'core'),
                'type' => 'checkbox',
                'default' => false,
                'caption' => __('widoczny', 'core'),
                'caption_off' => __('ukryty', 'core'),
                'hint' => __('pływający znaczek Google w rogu strony i logowania; ukryty – reCAPTCHA działa dalej, przy formularzu warto zostawić dopisek o reCAPTCHA i zasadach Google', 'core'),
                'section' => __('Funkcje', 'core'),
            ],
            [
                'key' => 'image_max',
                'label' => __('Duże zdjęcia', 'core'),
                'type' => 'number',
                'default' => 2560,
                'min' => 0,
                'max' => 10000,
                'hint' => __('px – dłuższy bok zmniejszany przy wgrywaniu, oryginał usuwany; 0 – bez zmniejszania', 'core'),
                'section' => __('Pliki', 'core'),
            ],
            [
                'key' => 'svg',
                'label' => __('Pliki SVG', 'core'),
                'type' => 'checkbox',
                'default' => false,
                'caption' => __('zezwalaj na dodawanie', 'core'),
                'hint' => __('tylko administratorzy; każdy plik jest czyszczony ze skryptów przy wgrywaniu', 'core'),
                'section' => __('Pliki', 'core'),
            ],
            [
                'key' => 'html_js',
                'label' => __('Pliki HTML i JS', 'core'),
                'type' => 'checkbox',
                'default' => false,
                'caption' => __('zezwalaj na dodawanie', 'core'),
                'hint' => __('tylko administratorzy; taki plik może uruchomić kod na stronie', 'core'),
                'section' => __('Pliki', 'core'),
            ],
        ];

        // the cards in the order of sections() – WordPress first; the fields keep their order inside a card
        $order = array_flip(array_keys($this->sections()));
        usort($fields, static fn (array $a, array $b): int => ($order[$a['section'] ?? ''] ?? 99) <=> ($order[$b['section'] ?? ''] ?? 99));

        return $fields;
    }

    public function boot(): void
    {
        // file names: no Polish letters, no spaces, lower case – always
        add_filter('sanitize_file_name', [$this, 'fileName'], 20);

        // large photos: scaled down to image_max on upload (0 – not), the original not kept
        add_filter('big_image_size_threshold', [$this, 'imageMax'], 20);
        add_filter('wp_generate_attachment_metadata', [$this, 'dropOriginal'], 20, 2);

        // the block editor: off unless switched on here – the classic one instead (in place of the Classic Editor plugin)
        if (!self::blockEditor($this)) {
            add_filter('use_block_editor_for_post', '__return_false', 100);
            add_filter('use_block_editor_for_post_type', '__return_false', 100);
            add_filter('use_widgets_block_editor', '__return_false', 100);
        }

        // WordPress' emoji script: off unless switched back on here (in place of the Disable Emojis plugin)
        if (!Settings::get($this, 'emoji')) {
            add_action('init', [self::class, 'noEmoji']);
        }

        // comments: off unless switched back on here
        if (!Settings::get($this, 'comments')) {
            self::noComments();
        }

        // what most sites don't use: off unless switched back on here
        if (!Settings::get($this, 'head_tags')) {
            self::noHeadTags();
        }

        if (!Settings::get($this, 'block_styles')) {
            self::noBlockStyles();
        }

        if (!Settings::get($this, 'embeds')) {
            self::noEmbeds();
        }

        if (!Settings::get($this, 'jquery_migrate')) {
            add_action('wp_default_scripts', [self::class, 'noJqueryMigrate']);
        }

        // on unless switched off here
        if (!Settings::get($this, 'feeds')) {
            self::noFeeds();
        }

        if (!Settings::get($this, 'search')) {
            self::noSearch();
        }

        // reCAPTCHA's floating badge (CF7, Wordfence's login): hidden unless switched on – it keeps working
        if (!Settings::get($this, 'recaptcha_badge')) {
            add_action('wp_head', [self::class, 'hideRecaptchaBadge'], 99);
            add_action('login_head', [self::class, 'hideRecaptchaBadge'], 99);
        }

        // HTML and JS out of the media library unless allowed here (WordPress lets administrators upload them)
        if (!Settings::get($this, 'html_js')) {
            add_filter('upload_mimes', [$this, 'withoutCode'], 99);
        }

        if (!Settings::get($this, 'svg')) {
            return;
        }

        add_filter('upload_mimes', [$this, 'mimes']);
        add_filter('wp_check_filetype_and_ext', [$this, 'filetype'], 10, 4);
        add_filter('wp_handle_upload_prefilter', [$this, 'clean']);
        add_filter('wp_handle_sideload_prefilter', [$this, 'clean']);
        add_filter('wp_prepare_attachment_for_js', [$this, 'preview'], 10, 2);
        add_action('admin_head', [$this, 'previewStyle']);
    }

    /** the block editor on – the switch, else the earlier „Edytor klasyczny” switched off */
    private static function blockEditor(self $general): bool
    {
        $stored = Settings::stored('general');

        if (!array_key_exists('block_editor', $stored) && array_key_exists('classic_editor', $stored)) {
            return !$stored['classic_editor'];
        }

        return (bool) Settings::get($general, 'block_editor');
    }

    /** zdjęcie ąę Nowe.JPG → zdjecie-ae-nowe.jpg */
    public function fileName(string $name): string
    {
        $dot = strrpos($name, '.');
        $base = $dot === false ? $name : substr($name, 0, $dot);
        $ext = $dot === false ? '' : strtolower(substr($name, $dot + 1));
        $base = strtolower(remove_accents($base));
        $base = trim((string) preg_replace('/[^a-z0-9._-]+/', '-', $base), '-.');
        $base = (string) preg_replace('/-{2,}/', '-', $base);

        return ($base !== '' ? $base : 'plik') . ($ext !== '' ? '.' . $ext : '');
    }

    /** the longer side large photos are scaled to – false: not scaled */
    public function imageMax(int|bool $threshold): int|bool
    {
        $max = (int) Settings::get($this, 'image_max');

        return $max > 0 ? $max : false;
    }

    /** a photo scaled down: its original deleted (a phone's 8 MB with GPS) – the scaled one is the attachment's file */
    public function dropOriginal(array $meta, int $id): array
    {
        if (empty($meta['original_image']) || (int) Settings::get($this, 'image_max') <= 0) {
            return $meta;
        }

        // next to the scaled file (the meta is saved by WordPress after this filter)
        $original = trailingslashit(dirname((string) get_attached_file($id))) . wp_basename((string) $meta['original_image']);

        if (is_file($original) && $original !== get_attached_file($id)) {
            wp_delete_file($original);
        }

        unset($meta['original_image']);

        return $meta;
    }

    /** no emoji script nor styles (site, panel, feeds, e-mails, the editor) and no s.w.org prefetch */
    public static function noEmoji(): void
    {
        remove_action('wp_head', 'print_emoji_detection_script', 7);
        remove_action('wp_enqueue_scripts', 'wp_enqueue_emoji_styles');
        remove_action('wp_print_styles', 'print_emoji_styles');
        remove_action('embed_head', 'print_emoji_detection_script');
        remove_action('enqueue_embed_scripts', 'wp_enqueue_emoji_styles');

        // the panel's hooks are added after init (wp-admin/includes/admin-filters.php)
        add_action('admin_init', static function (): void {
            remove_action('admin_print_scripts', 'print_emoji_detection_script');
            remove_action('admin_enqueue_scripts', 'wp_enqueue_emoji_styles');
            remove_action('admin_print_styles', 'print_emoji_styles');
        });
        remove_filter('the_content_feed', 'wp_staticize_emoji');
        remove_filter('comment_text_rss', 'wp_staticize_emoji');
        remove_filter('wp_mail', 'wp_staticize_emoji_for_email');
        add_filter('tiny_mce_plugins', static fn ($plugins): array => array_diff((array) $plugins, ['wpemoji']));
        add_filter('wp_resource_hints', static function ($urls, $type): array {
            return $type === 'dns-prefetch'
                ? array_values(array_filter((array) $urls, static fn ($url): bool => !str_contains(is_array($url) ? (string) ($url['href'] ?? '') : (string) $url, 's.w.org/images/core/emoji')))
                : (array) $urls;
        }, 10, 2);
    }

    /** no comments anywhere: closed, not shown, not in the panel (the saved ones stay in the database) */
    private static function noComments(): void
    {
        add_filter('comments_open', '__return_false', 20);
        add_filter('pings_open', '__return_false', 20);
        add_filter('comments_array', '__return_empty_array', 20);
        add_filter('feed_links_show_comments_feed', '__return_false');
        add_filter('feed_links_extra_show_post_comments_feed', '__return_false');
        add_filter('rest_allow_anonymous_comments', '__return_false');

        // the saved ones not out by other doors: the REST API (/wp-json/wp/v2/comments) has no comments route …
        add_filter('rest_endpoints', static function (array $endpoints): array {
            foreach (array_keys($endpoints) as $route) {
                if (str_starts_with((string) $route, '/wp/v2/comments')) {
                    unset($endpoints[$route]);
                }
            }

            return $endpoints;
        });

        // … and the comment feeds (/comments/feed/, /some-post/feed/) are a 404
        add_action('template_redirect', static function (): void {
            global $wp_query;

            if (is_comment_feed()) {
                $wp_query->set_404();
                $wp_query->is_feed = false;
                $wp_query->is_comment_feed = false;
                status_header(404);
                nocache_headers();
            }
        }, 1);

        add_action('init', static function (): void {
            foreach (get_post_types() as $type) {
                if (post_type_supports($type, 'comments')) {
                    remove_post_type_support($type, 'comments');
                    remove_post_type_support($type, 'trackbacks');
                }
            }
        }, 100);

        add_action('admin_menu', static function (): void {
            remove_menu_page('edit-comments.php');
        }, 999);

        add_action('admin_init', static function (): void {
            global $pagenow;

            if ($pagenow === 'edit-comments.php' || $pagenow === 'comment.php') {
                wp_safe_redirect(admin_url());
                exit;
            }

            remove_meta_box('dashboard_recent_comments', 'dashboard', 'normal');
        });

        add_action('wp_before_admin_bar_render', static function (): void {
            global $wp_admin_bar;

            if ($wp_admin_bar instanceof \WP_Admin_Bar) {
                $wp_admin_bar->remove_node('comments');
            }
        });
    }

    /** <head> and the HTTP headers without what only says „this is WordPress” – the version, RSD, WLW, shortlink, REST links */
    private static function noHeadTags(): void
    {
        remove_action('wp_head', 'wp_generator');
        remove_action('wp_head', 'rsd_link');
        remove_action('wp_head', 'wlwmanifest_link');
        remove_action('wp_head', 'wp_shortlink_wp_head', 10);
        remove_action('wp_head', 'rest_output_link_wp_head', 10);
        remove_action('template_redirect', 'rest_output_link_header', 11);
        remove_action('template_redirect', 'wp_shortlink_header', 11);
        add_filter('the_generator', '__return_empty_string');
    }

    /** the site without the block editor's CSS (the panel keeps it) */
    private static function noBlockStyles(): void
    {
        // the global styles (theme.json's variables): added in the head and again in the footer – from where WordPress
        // moves them up into <head>, so a dequeue alone doesn't get them all
        remove_action('wp_enqueue_scripts', 'wp_enqueue_global_styles');
        remove_action('wp_footer', 'wp_enqueue_global_styles', 1);

        add_action('wp_enqueue_scripts', static function (): void {
            foreach (['wp-block-library', 'wp-block-library-theme', 'classic-theme-styles', 'global-styles'] as $handle) {
                wp_dequeue_style($handle);
            }
        }, 100);

        // added while the blocks are drawn – out before the footer prints them
        add_action('wp_footer', static function (): void {
            wp_dequeue_style('core-block-supports');
            wp_dequeue_style('core-block-supports-duotone');
        }, 1);
    }

    /** others can't embed this site's posts: no discovery links, no wp-embed, /embed/ and the oEmbed endpoint gone;
     *  embedding YouTube and the like into the content works (the editor's proxy stays) */
    private static function noEmbeds(): void
    {
        remove_action('wp_head', 'wp_oembed_add_discovery_links');
        remove_action('wp_head', 'wp_oembed_add_host_js');
        add_action('wp_enqueue_scripts', static fn () => wp_deregister_script('wp-embed'), 100);
        add_action('wp_footer', static fn () => wp_deregister_script('wp-embed'), 1);

        add_filter('rest_endpoints', static function (array $endpoints): array {
            unset($endpoints['/oembed/1.0/embed']);

            return $endpoints;
        });

        add_action('template_redirect', [self::class, 'notFoundIf'], 1);
    }

    /** jQuery on the site without jQuery Migrate (the panel keeps it) */
    public static function noJqueryMigrate(\WP_Scripts $scripts): void
    {
        if (is_admin() || !isset($scripts->registered['jquery'])) {
            return;
        }

        $scripts->registered['jquery']->deps = array_values(array_diff($scripts->registered['jquery']->deps, ['jquery-migrate']));
    }

    /** no RSS: no links in <head>, the feeds a 404 */
    private static function noFeeds(): void
    {
        remove_action('wp_head', 'feed_links', 2);
        remove_action('wp_head', 'feed_links_extra', 3);
        add_action('template_redirect', [self::class, 'notFoundIf'], 1);
    }

    /** no search: ?s=… a 404, no search form */
    private static function noSearch(): void
    {
        add_filter('get_search_form', '__return_empty_string', 99);
        add_action('template_redirect', [self::class, 'notFoundIf'], 1);
    }

    /** the switched-off addresses (an embed, a feed, the search results) – a 404 */
    public static function notFoundIf(): void
    {
        global $wp_query;

        $general = new self();
        $off = (is_embed() && !Settings::get($general, 'embeds'))
            || (is_feed() && !Settings::get($general, 'feeds'))
            || (is_search() && !Settings::get($general, 'search'));

        if ($off && !is_404()) {
            // set_404() keeps is_feed – the template loader would still print the feed
            $wp_query->set_404();
            $wp_query->is_feed = false;
            $wp_query->is_comment_feed = false;
            status_header(404);
            nocache_headers();
        }
    }

    /** hidden, not display:none – Google's script still needs it laid out */
    public static function hideRecaptchaBadge(): void
    {
        echo '<style id="core-recaptcha-badge">.grecaptcha-badge{visibility:hidden!important;}</style>' . "\n";
    }

    /** @param array<string, string> $mimes the allowed types without html / htm / xhtml / js / mjs */
    public function withoutCode(array $mimes): array
    {
        foreach (array_keys($mimes) as $exts) {
            if (array_intersect(explode('|', $exts), ['htm', 'html', 'xhtml', 'shtml', 'js', 'mjs'])) {
                unset($mimes[$exts]);
            }
        }

        return $mimes;
    }

    private static function allowed(): bool
    {
        return current_user_can('manage_options');
    }

    /** @param array<string, string> $mimes */
    public function mimes(array $mimes): array
    {
        if (self::allowed()) {
            $mimes['svg'] = 'image/svg+xml';
        }

        return $mimes;
    }

    /** WordPress checks the real type of an image – an SVG isn't a bitmap, so it would be refused */
    public function filetype(array $data, string $file, string $filename, $mimes): array
    {
        if (self::allowed() && strtolower((string) pathinfo($filename, PATHINFO_EXTENSION)) === 'svg') {
            $data['ext'] = 'svg';
            $data['type'] = 'image/svg+xml';
        }

        return $data;
    }

    /** an uploaded SVG: cleaned in place – or refused */
    public function clean(array $file): array
    {
        $isSvg = strtolower((string) pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION)) === 'svg';

        if (!$isSvg || !empty($file['error'])) {
            return $file;
        }

        if (!self::allowed()) {
            $file['error'] = __('Pliki SVG mogą dodawać tylko administratorzy.', 'core');

            return $file;
        }

        $clean = self::sanitize((string) file_get_contents((string) $file['tmp_name']));

        if ($clean === null) {
            $file['error'] = __('Ten plik SVG jest uszkodzony albo niebezpieczny – nie został dodany.', 'core');

            return $file;
        }

        file_put_contents((string) $file['tmp_name'], $clean);

        return $file;
    }

    /** the SVG without anything that runs – null: not valid XML, not an <svg>, or with entity declarations */
    public static function sanitize(string $svg): ?string
    {
        // entities (and with them XXE / billion laughs) – an SVG doesn't need them
        if ($svg === '' || preg_match('/<!ENTITY/i', $svg)) {
            return null;
        }

        $internal = libxml_use_internal_errors(true);
        $doc = new \DOMDocument();
        $loaded = $doc->loadXML($svg, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($internal);

        if (!$loaded || !$doc->documentElement || strtolower($doc->documentElement->localName) !== 'svg') {
            return null;
        }

        $xpath = new \DOMXPath($doc);

        // the elements that can run something
        foreach (['script', 'foreignObject', 'iframe', 'embed', 'object', 'handler', 'listener'] as $name) {
            foreach (iterator_to_array($xpath->query('//*[local-name()="' . $name . '"]')) as $node) {
                $node->parentNode?->removeChild($node);
            }
        }

        // an animation that rewrites a link (<animate attributeName="href" values="javascript:…">) – out whole
        foreach (iterator_to_array($xpath->query('//*[local-name()="animate" or local-name()="set" or local-name()="animateMotion" or local-name()="animateTransform"]')) as $node) {
            $target = strtolower(trim((string) $node->getAttribute('attributeName')));

            if ($target === '' || str_ends_with($target, 'href')) {
                $node->parentNode?->removeChild($node);
            }
        }

        // on… attributes; any value that runs code (javascript:, vbscript:, an HTML data: URL) – whatever the attribute;
        // a link or source to anything but an image or a fragment of this file
        foreach (iterator_to_array($xpath->query('//@*')) as $attribute) {
            $name = strtolower($attribute->nodeName);
            $value = strtolower((string) preg_replace('/[\s\x00-\x1f]+/', '', (string) $attribute->nodeValue));
            $runs = str_contains($value, 'javascript:') || str_contains($value, 'vbscript:') || str_contains($value, 'data:text/html')
                || str_contains($value, 'data:application/') || str_contains($value, 'data:image/svg');
            $link = in_array($name, ['href', 'xlink:href', 'src'], true) && str_starts_with($value, 'data:') && !preg_match('#^data:image/(png|jpe?g|gif|webp);#', $value);

            if (str_starts_with($name, 'on') || $runs || $link) {
                $attribute->ownerElement?->removeAttributeNode($attribute);
            }
        }

        return (string) $doc->saveXML($doc->documentElement);
    }

    /** the media library: an SVG has no sizes – the file itself as its preview */
    public function preview(array $response, \WP_Post $attachment): array
    {
        if (($response['mime'] ?? '') === 'image/svg+xml' && empty($response['sizes'])) {
            $response['sizes'] = [
                'full' => ['url' => $response['url'], 'width' => 300, 'height' => 300, 'orientation' => 'landscape'],
            ];
        }

        return $response;
    }

    public function previewStyle(): void
    {
        echo '<style id="core-svg">.attachment-preview img[src$=".svg"],.media-modal img[src$=".svg"],.media-frame img[src$=".svg"]{width:100%;height:auto;max-height:100%;}</style>';
    }
}
