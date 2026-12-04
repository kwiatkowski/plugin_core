<?php

namespace MKCore\Addons\History;

use MKCore\Contracts\Configurable;
use MKCore\Plugin;
use MKCore\Support\Settings;

/**
 * Historia: what WordPress does, as events (Log::add) – only the types switched on (Historia → Zapisuj).
 *
 *  content  – a post, a page or any other post type with a screen: made, published, changed (what – before / after),
 *             unpublished, to the bin and back, deleted
 *  media    – a file added, changed, deleted
 *  login    – logged in / out, a failed login (one event per address and 10 minutes), an address locked (Limit prób)
 *  users    – an account made, its profile, role or password changed, deleted; a password reset asked for
 *  plugins  – plugins (also mu-plugins) and themes: on, off, installed, updated, removed – also those changed on the
 *             server (composer), found by comparing their versions; WordPress itself
 *  settings – WordPress' main settings and every _Core module's – one event per save, the fields changed in it
 *  forms    – a Contact Form 7 form sent or not (never its content)
 */
final class Events
{
    /** the versions last seen – plugins, mu-plugins, themes, WordPress */
    private const VERSIONS = 'mk_core_history_versions';

    /** WordPress' own settings worth a line – with their names */
    private const OPTIONS = [
        'blogname' => 'Nazwa witryny',
        'blogdescription' => 'Opis witryny',
        'siteurl' => 'Adres WordPressa',
        'home' => 'Adres witryny',
        'admin_email' => 'E-mail administratora',
        'users_can_register' => 'Rejestracja kont',
        'default_role' => 'Domyślna rola',
        'WPLANG' => 'Język witryny',
        'timezone_string' => 'Strefa czasowa',
        'date_format' => 'Format daty',
        'time_format' => 'Format czasu',
        'start_of_week' => 'Początek tygodnia',
        'blog_public' => 'Widoczność dla wyszukiwarek',
        'permalink_structure' => 'Bezpośrednie odnośniki',
        'show_on_front' => 'Strona główna wyświetla',
        'page_on_front' => 'Strona główna',
        'page_for_posts' => 'Strona wpisów',
        'posts_per_page' => 'Wpisów na stronę',
        'default_comment_status' => 'Komentarze',
    ];

    /** a post's fields compared on a save */
    private const POST_FIELDS = [
        'post_title' => 'Tytuł',
        'post_status' => 'Status',
        'post_name' => 'Adres (slug)',
        'post_content' => 'Treść',
        'post_excerpt' => 'Zajawka',
        'post_date' => 'Data',
        'post_author' => 'Autor',
        'post_parent' => 'Rodzic',
        'menu_order' => 'Kolejność',
    ];

    /** settings changed in this request – written once, at its end */
    private array $settings = [];

    /** posts already written in this request (the block editor saves twice) */
    private array $saved = [];

    public function __construct(private History $history)
    {
    }

    public function register(): void
    {
        $on = fn (string $type): bool => $this->history->logs($type);

        if ($on('content') || $on('media')) {
            add_action('transition_post_status', [$this, 'postStatus'], 10, 3);
            add_action('post_updated', [$this, 'postUpdated'], 10, 3);
            add_action('before_delete_post', [$this, 'postDeleted'], 10, 2);
        }

        if ($on('media')) {
            add_action('add_attachment', [$this, 'mediaAdded']);
            add_action('delete_attachment', [$this, 'mediaDeleted'], 10, 2);
        }

        if ($on('login')) {
            add_action('wp_login', [$this, 'loggedIn'], 10, 2);
            add_action('wp_logout', [$this, 'loggedOut']);
            add_action('wp_login_failed', [$this, 'loginFailed'], 10, 2);
            add_action('mk_core/login/locked', [$this, 'locked'], 10, 3);
        }

        if ($on('users')) {
            add_action('user_register', [$this, 'userCreated']);
            add_action('profile_update', [$this, 'profileUpdated'], 10, 3);
            add_action('set_user_role', [$this, 'roleChanged'], 10, 3);
            add_action('delete_user', [$this, 'userDeleted'], 10, 3);
            add_action('retrieve_password', [$this, 'resetAsked']);
            add_action('after_password_reset', [$this, 'passwordReset']);
        }

        if ($on('plugins')) {
            add_action('activated_plugin', [$this, 'pluginOn']);
            add_action('deactivated_plugin', [$this, 'pluginOff']);
            add_action('switch_theme', [$this, 'themeSwitched'], 10, 3);
            // updates, installs, removals – in the panel and on the server (composer): by the versions
            add_action('upgrader_process_complete', [$this, 'versions'], 20);
            add_action('deleted_plugin', [$this, 'versions'], 20);
            add_action('deleted_theme', [$this, 'versions'], 20);
            add_action('admin_init', [$this, 'versionsNow']);
            add_action(History::CRON, [$this, 'versions']);
        }

        if ($on('settings')) {
            add_action('updated_option', [$this, 'optionChanged'], 10, 3);
            add_action('added_option', [$this, 'optionAdded'], 10, 2);
            add_action('shutdown', [$this, 'writeSettings']);
        }

        if ($on('forms')) {
            add_action('wpcf7_mail_sent', [$this, 'formSent']);
            add_action('wpcf7_mail_failed', [$this, 'formFailed']);
        }
    }

    // ---- content and media

    /** a post type with a screen, not menus or revisions – its singular name; null – not ours */
    private function postType(\WP_Post $post): ?string
    {
        if (in_array($post->post_type, ['revision', 'nav_menu_item', 'customize_changeset', 'oembed_cache', 'user_request', 'wp_global_styles', 'acf-field', 'acf-field-group'], true)) {
            return null;
        }

        // Contact Form 7: no post screen of its own (show_ui off), edited under „Kontakt”
        if ($post->post_type === 'wpcf7_contact_form') {
            return __('formularz', 'mk-core');
        }

        $object = get_post_type_object($post->post_type);

        if (!$object || !$object->show_ui) {
            return null;
        }

        return mb_strtolower((string) $object->labels->singular_name);
    }

    private function postStatusName(string $status): string
    {
        $object = get_post_status_object($status);

        return $object ? mb_strtolower((string) $object->label) : $status;
    }

    /** made: a new post saved for the first time (not an empty draft) */
    public function postStatus(string $new, string $old, \WP_Post $post): void
    {
        if (!in_array($old, ['new', 'auto-draft'], true) || in_array($new, ['auto-draft', 'inherit', 'trash'], true) || $post->post_type === 'attachment') {
            return;
        }

        $type = $this->postType($post);

        if ($type === null || !$this->history->logs('content')) {
            return;
        }

        $this->saved[$post->ID] = true;

        Log::add([
            'type' => 'content',
            'action' => $new === 'publish' ? 'post_published' : 'post_created',
            'message' => $new === 'publish' ? __('Opublikowano {object}', 'mk-core') : __('Utworzono {object}', 'mk-core'),
            'object' => $this->title($post),
            'object_id' => $post->ID,
            'data' => ['note' => $type . ($new !== 'publish' ? ' · ' . $this->postStatusName($new) : '')],
        ]);
    }

    private function title(\WP_Post $post): string
    {
        return $post->post_title !== '' ? $post->post_title : sprintf(__('(bez tytułu, #%d)', 'mk-core'), $post->ID);
    }

    /** changed – what, before and after; published, unpublished, to the bin and back */
    public function postUpdated(int $id, \WP_Post $after, \WP_Post $before): void
    {
        if (wp_is_post_autosave($id) || wp_is_post_revision($id) || in_array($before->post_status, ['new', 'auto-draft'], true)) {
            return;
        }

        $media = $after->post_type === 'attachment';
        $type = $this->postType($after);

        if ($type === null || !$this->history->logs($media ? 'media' : 'content')) {
            return;
        }

        $diff = [];

        foreach (self::POST_FIELDS as $field => $label) {
            $old = (string) $before->$field;
            $new = (string) $after->$field;

            if ($old === $new || ($field === 'post_status' && $media)) {
                continue;
            }

            $line = match ($field) {
                'post_status' => [$label, $this->postStatusName($old), $this->postStatusName($new)],
                'post_content', 'post_excerpt' => [$label, ...self::changedText($old, $new)],
                'post_author' => [$label, (string) (get_userdata((int) $old)->user_login ?? $old), (string) (get_userdata((int) $new)->user_login ?? $new)],
                'post_parent' => [$label, $old ? get_the_title((int) $old) : '—', $new ? get_the_title((int) $new) : '—'],
                'post_date' => [$label, wp_date('d.m.Y H:i', (int) strtotime($old)), wp_date('d.m.Y H:i', (int) strtotime($new))],
                default => [$label, $old, $new],
            };

            // the same in words (a date moved by seconds) – nothing to show
            if ($line[1] !== $line[2]) {
                $diff[] = $line;
            }
        }

        $statusChanged = $before->post_status !== $after->post_status && !$media;

        // the block editor's second save (the boxes under it) – with nothing new, once is enough
        if (!$diff && (isset($this->saved[$id]) || $this->recently($id))) {
            return;
        }

        $this->saved[$id] = true;

        [$action, $message, $level] = match (true) {
            $media => ['media_updated', __('Zmieniono plik {object}', 'mk-core'), 'info'],
            $statusChanged && $after->post_status === 'trash' => ['post_trashed', __('Przeniesiono do kosza {object}', 'mk-core'), 'warning'],
            $statusChanged && $before->post_status === 'trash' => ['post_restored', __('Przywrócono z kosza {object}', 'mk-core'), 'info'],
            $statusChanged && $after->post_status === 'publish' => ['post_published', __('Opublikowano {object}', 'mk-core'), 'info'],
            $statusChanged && $before->post_status === 'publish' => ['post_unpublished', __('Wycofano z publikacji {object}', 'mk-core'), 'warning'],
            default => ['post_updated', __('Zaktualizowano {object}', 'mk-core'), 'info'],
        };

        // the bin: the status line says it all
        if (in_array($action, ['post_trashed', 'post_restored'], true)) {
            $diff = [];
        }

        Log::add([
            'type' => $media ? 'media' : 'content',
            'action' => $action,
            'message' => $message,
            'level' => $level,
            'object' => $this->title($after),
            'object_id' => $id,
            'data' => array_filter(['note' => $type . ($after->post_status !== 'publish' && !$media ? ' · ' . $this->postStatusName($after->post_status) : ''), 'diff' => $diff]),
        ]);
    }

    /** the same post changed by the same person within a minute – the editor's second save */
    private function recently(int $id): bool
    {
        global $wpdb;

        return (bool) $wpdb->get_var($wpdb->prepare('SELECT id FROM ' . Log::table() . ' WHERE object_id = %d AND user_id = %d AND type IN (%s, %s) AND time >= %d LIMIT 1', $id, get_current_user_id(), 'content', 'media', time() - 60));
    }

    /** a long text: only where it changed – a few words before and after, the rest „…” */
    private static function changedText(string $old, string $new): array
    {
        $old = trim((string) preg_replace('/\s+/u', ' ', wp_strip_all_tags(strip_shortcodes($old))));
        $new = trim((string) preg_replace('/\s+/u', ' ', wp_strip_all_tags(strip_shortcodes($new))));

        if ($old === $new) {
            return ['', __('zmieniony kod lub układ bloków', 'mk-core')];
        }

        $a = mb_str_split($old);
        $b = mb_str_split($new);
        $start = 0;

        while ($start < count($a) && $start < count($b) && $a[$start] === $b[$start]) {
            $start++;
        }

        $endA = count($a);
        $endB = count($b);

        while ($endA > $start && $endB > $start && $a[$endA - 1] === $b[$endB - 1]) {
            $endA--;
            $endB--;
        }

        $cut = static function (array $chars, int $from, int $to) use ($start): string {
            $from = max(0, $from - 30);
            $to = min(count($chars), max($to, $start) + 30);
            $text = implode('', array_slice($chars, $from, min($to - $from, 160)));

            return ($from > 0 ? '…' : '') . $text . ($to < count($chars) ? '…' : '');
        };

        return [$old === '' ? '—' : $cut($a, $start, $endA), $new === '' ? '—' : $cut($b, $start, $endB)];
    }

    /** deleted for good (files – mediaDeleted) */
    public function postDeleted(int $id, ?\WP_Post $post = null): void
    {
        $post ??= get_post($id);

        if (!$post || $post->post_type === 'attachment' || in_array($post->post_status, ['auto-draft', 'inherit'], true)) {
            return;
        }

        $type = $this->postType($post);

        if ($type === null || !$this->history->logs('content')) {
            return;
        }

        Log::add([
            'type' => 'content',
            'action' => 'post_deleted',
            'message' => __('Usunięto na stałe {object}', 'mk-core'),
            'level' => 'warning',
            'object' => $this->title($post),
            'object_id' => $id,
            'data' => ['note' => $type],
        ]);
    }

    /** „2560 × 1707 · 412 KB” */
    private static function fileNote(int $id): string
    {
        $file = (string) get_attached_file($id);
        $size = is_file($file) ? (int) filesize($file) : 0;
        $image = $size && wp_attachment_is_image($id) ? @getimagesize($file) : false;

        return implode(' · ', array_filter([
            $image ? $image[0] . ' × ' . $image[1] : '',
            $size ? size_format($size, $size >= MB_IN_BYTES ? 1 : 0) : '',
        ]));
    }

    public function mediaAdded(int $id): void
    {
        $this->saved[$id] = true;

        Log::add([
            'type' => 'media',
            'action' => 'media_added',
            'message' => __('Dodano plik {object}', 'mk-core'),
            'object' => wp_basename((string) get_attached_file($id)) ?: get_the_title($id),
            'object_id' => $id,
            'data' => ['note' => self::fileNote($id)],
        ]);
    }

    public function mediaDeleted(int $id, ?\WP_Post $post = null): void
    {
        Log::add([
            'type' => 'media',
            'action' => 'media_deleted',
            'message' => __('Usunięto plik {object}', 'mk-core'),
            'level' => 'warning',
            'object' => wp_basename((string) get_attached_file($id)) ?: (string) ($post->post_title ?? $id),
            'object_id' => $id,
        ]);
    }

    // ---- logging in

    public function loggedIn(string $login, \WP_User $user): void
    {
        Log::add(['type' => 'login', 'action' => 'login', 'message' => __('Zalogowano', 'mk-core'), 'user' => $user]);
    }

    public function loggedOut(int $id = 0): void
    {
        if ($id) {
            Log::add(['type' => 'login', 'action' => 'logout', 'message' => __('Wylogowano', 'mk-core'), 'user' => $id]);
        }
    }

    public function loginFailed(string $login, ?\WP_Error $error = null): void
    {
        $user = get_user_by('login', $login) ?: (is_email($login) ? get_user_by('email', $login) : false);
        $code = $error ? (string) $error->get_error_code() : '';

        // Limit prób already refused it – its own event says so (locked)
        if (in_array($code, ['core_locked', 'mk_core_locked'], true)) {
            return;
        }

        Log::add([
            'type' => 'login',
            'action' => 'login_failed',
            'message' => __('Nieudane logowanie na {object}', 'mk-core'),
            'level' => 'warning',
            'object' => $login !== '' ? $login : '—',
            'user' => 0,
            'data' => ['note' => $user ? __('złe hasło', 'mk-core') : __('nie ma takiego konta', 'mk-core')],
        ]);
    }

    /** Limit prób locked an address */
    public function locked(string $ip, array $entry = [], bool $long = false): void
    {
        $until = (int) ($entry['u'] ?? 0);

        Log::add([
            'type' => 'login',
            'action' => 'login_locked',
            'message' => $long ? __('Zablokowano adres {object} na dłużej', 'mk-core') : __('Zablokowano adres {object}', 'mk-core'),
            'level' => 'error',
            'object' => $ip,
            'user' => 0,
            'data' => ['note' => $until ? sprintf(__('do %s', 'mk-core'), wp_date(wp_date('Y-m-d', $until) === wp_date('Y-m-d') ? 'H:i' : 'd.m H:i', $until)) : ''],
        ]);
    }

    // ---- accounts

    private static function roleName(string $role): string
    {
        $names = wp_roles()->get_names();

        return $role === '' ? '—' : translate_user_role($names[$role] ?? $role);
    }

    public function userCreated(int $id): void
    {
        $user = get_userdata($id);

        if (!$user) {
            return;
        }

        Log::add([
            'type' => 'users',
            'action' => 'user_created',
            'message' => __('Utworzono konto {object}', 'mk-core'),
            'object' => $user->user_login,
            'object_id' => $id,
            'data' => ['note' => self::roleName((string) (array_values($user->roles)[0] ?? ''))],
        ]);
    }

    public function profileUpdated(int $id, \WP_User $old, array $data = []): void
    {
        $user = get_userdata($id);

        if (!$user) {
            return;
        }

        $diff = [];

        foreach (['user_email' => __('E-mail', 'mk-core'), 'display_name' => __('Wyświetlana nazwa', 'mk-core'), 'user_url' => __('Strona', 'mk-core'), 'user_nicename' => __('Nazwa w adresie', 'mk-core')] as $field => $label) {
            if ((string) $old->$field !== (string) $user->$field) {
                $diff[] = [$label, (string) $old->$field, (string) $user->$field];
            }
        }

        if ($old->user_pass !== $user->user_pass) {
            $diff[] = [__('Hasło', 'mk-core'), '', __('zmienione', 'mk-core')];
        }

        if (!$diff) {
            return;
        }

        Log::add([
            'type' => 'users',
            'action' => 'user_updated',
            'message' => __('Zmieniono konto {object}', 'mk-core'),
            'object' => $user->user_login,
            'object_id' => $id,
            'data' => ['diff' => $diff],
        ]);
    }

    /** @param string[] $old */
    public function roleChanged(int $id, string $role, array $old = []): void
    {
        $user = get_userdata($id);

        // a new account gets its first role – user_created says it
        if (!$user || !$old || $old === [$role]) {
            return;
        }

        Log::add([
            'type' => 'users',
            'action' => 'user_role',
            'message' => __('Zmieniono rolę konta {object}', 'mk-core'),
            'level' => $role === 'administrator' ? 'warning' : 'info',
            'object' => $user->user_login,
            'object_id' => $id,
            'data' => ['diff' => [[__('Rola', 'mk-core'), implode(', ', array_map([self::class, 'roleName'], $old)), self::roleName($role)]]],
        ]);
    }

    public function userDeleted(int $id, ?int $reassign = null, ?\WP_User $user = null): void
    {
        $user ??= get_userdata($id) ?: null;

        Log::add([
            'type' => 'users',
            'action' => 'user_deleted',
            'message' => __('Usunięto konto {object}', 'mk-core'),
            'level' => 'warning',
            'object' => $user ? $user->user_login : '#' . $id,
            'object_id' => $id,
            'data' => array_filter(['note' => $reassign ? sprintf(__('treści przejmuje %s', 'mk-core'), (string) (get_userdata($reassign)->user_login ?? $reassign)) : '']),
        ]);
    }

    public function resetAsked(string $login): void
    {
        $user = get_user_by('login', $login);

        Log::add([
            'type' => 'users',
            'action' => 'password_reset_asked',
            'message' => __('Poproszono o reset hasła {object}', 'mk-core'),
            'object' => $login,
            'object_id' => $user ? $user->ID : 0,
            'user' => is_user_logged_in() ? null : 0,
        ]);
    }

    public function passwordReset(\WP_User $user): void
    {
        Log::add([
            'type' => 'users',
            'action' => 'password_reset',
            'message' => __('Ustawiono nowe hasło {object}', 'mk-core'),
            'object' => $user->user_login,
            'object_id' => $user->ID,
            'user' => $user,
        ]);
    }

    // ---- plugins, themes, WordPress

    private static function pluginName(string $file): string
    {
        $path = WP_PLUGIN_DIR . '/' . $file;
        $data = is_file($path) ? get_file_data($path, ['name' => 'Plugin Name']) : [];

        return (string) ($data['name'] ?? '') !== '' ? (string) $data['name'] : $file;
    }

    public function pluginOn(string $file): void
    {
        Log::add(['type' => 'plugins', 'action' => 'plugin_on', 'message' => __('Włączono wtyczkę {object}', 'mk-core'), 'object' => self::pluginName($file)]);
    }

    public function pluginOff(string $file): void
    {
        Log::add(['type' => 'plugins', 'action' => 'plugin_off', 'message' => __('Wyłączono wtyczkę {object}', 'mk-core'), 'level' => 'warning', 'object' => self::pluginName($file)]);
    }

    public function themeSwitched(string $name, \WP_Theme $theme, ?\WP_Theme $old = null): void
    {
        Log::add([
            'type' => 'plugins',
            'action' => 'theme_switched',
            'message' => __('Zmieniono motyw na {object}', 'mk-core'),
            'level' => 'warning',
            'object' => $name,
            'data' => $old ? ['diff' => [[__('Motyw', 'mk-core'), $old->get('Name'), $name]]] : [],
        ]);
    }

    /**
     * What is installed now: plugins, mu-plugins (also the folders Bedrock loads), themes and WordPress – name and version.
     *
     * @return array<string, array{0: string, 1: string, 2: string}> key => [name, version, kind]
     */
    private static function installed(): array
    {
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        $all = ['core' => ['WordPress', (string) get_bloginfo('version'), 'core']];

        foreach (get_plugins() as $file => $data) {
            $all['p:' . $file] = [(string) $data['Name'], (string) $data['Version'], 'plugin'];
        }

        foreach (get_mu_plugins() as $file => $data) {
            $all['m:' . $file] = [(string) $data['Name'], (string) $data['Version'], 'mu'];
        }

        // Bedrock's mu-plugins in folders – read from their files, its list of them may be older
        $cache = get_option('bedrock_autoloader');

        foreach (is_array($cache) && is_array($cache['plugins'] ?? null) ? array_keys($cache['plugins']) : [] as $file) {
            $path = WPMU_PLUGIN_DIR . '/' . $file;

            if (is_file($path)) {
                $data = get_file_data($path, ['name' => 'Plugin Name', 'version' => 'Version']);
                $all['m:' . $file] = [$data['name'] !== '' ? $data['name'] : (string) $file, (string) $data['version'], 'mu'];
            }
        }

        foreach (wp_get_themes() as $slug => $theme) {
            $all['t:' . $slug] = [(string) $theme->get('Name'), (string) $theme->get('Version'), 'theme'];
        }

        return $all;
    }

    /** in the panel – at most once a minute */
    public function versionsNow(): void
    {
        if (!get_transient('mk_core_history_versions_seen')) {
            set_transient('mk_core_history_versions_seen', 1, MINUTE_IN_SECONDS);
            $this->versions();
        }
    }

    /** what changed since the last look: installed, updated, removed */
    public function versions(): void
    {
        $now = self::installed();
        $before = get_option(self::VERSIONS);
        update_option(self::VERSIONS, $now, false);

        // the first look – nothing to compare with
        if (!is_array($before)) {
            return;
        }

        $kinds = ['plugin' => __('wtyczka', 'mk-core'), 'mu' => __('wtyczka wymuszona', 'mk-core'), 'theme' => __('motyw', 'mk-core'), 'core' => 'WordPress'];
        // a change found outside an upgrade in the panel – composer, a deploy, files copied
        $source = doing_action('upgrader_process_complete') || doing_action('deleted_plugin') || doing_action('deleted_theme') ? null : 'server';

        foreach ($now as $key => [$name, $version, $kind]) {
            if (!isset($before[$key])) {
                Log::add(array_filter([
                    'type' => 'plugins',
                    'action' => 'installed',
                    'message' => __('Zainstalowano {object}', 'mk-core'),
                    'object' => trim($name . ' ' . $version),
                    'data' => ['note' => $kinds[$kind] ?? ''],
                    'source' => $source,
                ]) + ($source ? ['user' => 0] : []));
            } elseif ((string) $before[$key][1] !== $version) {
                $up = version_compare($version, (string) $before[$key][1], '>');

                Log::add(array_filter([
                    'type' => 'plugins',
                    'action' => $up ? 'updated' : 'downgraded',
                    'message' => $up ? __('Zaktualizowano {object}', 'mk-core') : __('Cofnięto wersję {object}', 'mk-core'),
                    'level' => $up ? 'info' : 'warning',
                    'object' => $name,
                    'data' => ['note' => $kinds[$kind] ?? '', 'diff' => [[__('Wersja', 'mk-core'), (string) $before[$key][1], $version]]],
                    'source' => $source,
                ]) + ($source ? ['user' => 0] : []));
            }
        }

        foreach (array_diff_key($before, $now) as [$name, $version, $kind]) {
            Log::add(array_filter([
                'type' => 'plugins',
                'action' => 'removed',
                'message' => __('Usunięto {object}', 'mk-core'),
                'level' => 'warning',
                'object' => trim($name . ' ' . $version),
                'data' => ['note' => $kinds[$kind] ?? ''],
                'source' => $source,
            ]) + ($source ? ['user' => 0] : []));
        }
    }

    // ---- settings

    /** the modules' options – mk_core_{id} => the module */
    private function modules(): array
    {
        static $modules = null;

        if ($modules === null) {
            $modules = [];

            foreach (array_merge(Plugin::instance()->modules(), Plugin::instance()->switchedOff()) as $module) {
                if ($module instanceof Configurable) {
                    $modules[Settings::option($module->id())] = $module;
                }
            }
        }

        return $modules;
    }

    public function optionAdded(string $option, mixed $value): void
    {
        $this->optionChanged($option, null, $value);
    }

    public function optionChanged(string $option, mixed $old, mixed $new): void
    {
        if ($old === $new) {
            return;
        }

        if (isset(self::OPTIONS[$option])) {
            $this->settings['wp'][$option] = [__(self::OPTIONS[$option], 'mk-core'), self::value($old), self::value($new)];

            return;
        }

        if ($option === \MKCore\Support\Addons::OPTION || $option === \MKCore\Support\Addons::OFF_OPTION) {
            $this->settings['modules'][$option] = [$option === \MKCore\Support\Addons::OPTION ? __('Dodatki', 'mk-core') : __('Wyłączone moduły', 'mk-core'), self::value($old), self::value($new)];

            return;
        }

        $module = $this->modules()[$option] ?? null;

        if (!$module) {
            return;
        }

        $fields = Settings::fields($module);
        $old = is_array($old) ? $old : [];
        $new = is_array($new) ? $new : [];

        foreach (array_unique(array_merge(array_keys($old), array_keys($new))) as $key) {
            $field = $fields[$key] ?? null;
            $a = array_key_exists($key, $old) ? $old[$key] : ($field['default'] ?? null);
            $b = array_key_exists($key, $new) ? $new[$key] : ($field['default'] ?? null);

            if ($field === null || $field['type'] === 'action' || self::value($a, $field) === self::value($b, $field)) {
                continue;
            }

            $this->settings[$option][$key] = [(string) $field['label'], self::value($a, $field), self::value($b, $field)];
        }
    }

    /** a setting's value in words */
    private static function value(mixed $value, ?array $field = null): string
    {
        if (($field['type'] ?? '') === 'checkbox' || is_bool($value)) {
            return $value ? __('włączone', 'mk-core') : __('wyłączone', 'mk-core');
        }

        if (is_array($value)) {
            $options = (array) ($field['options'] ?? []);

            return implode(', ', array_map(static fn ($item): string => is_scalar($item) ? (string) ($options[$item] ?? $item) : '…', $value)) ?: '—';
        }

        if (($field['type'] ?? '') === 'select') {
            $value = (string) (((array) $field['options'])[(string) $value] ?? $value);
        }

        $value = is_scalar($value) || $value === null ? trim((string) $value) : '…';

        return $value === '' ? '—' : mb_strimwidth($value, 0, 160, '…');
    }

    /** the settings changed in this request – one event per module */
    public function writeSettings(): void
    {
        foreach ($this->settings as $option => $rows) {
            if (!$rows) {
                continue;
            }

            $module = $this->modules()[$option] ?? null;
            $name = match (true) {
                $option === 'wp' => __('WordPress', 'mk-core'),
                $option === 'modules' => CORE_NAME . ' → ' . __('Przegląd', 'mk-core'),
                $module instanceof \MKCore\Contracts\Describes => CORE_NAME . ' → ' . $module->name(),
                default => CORE_NAME . ' → ' . ($module ? $this->moduleName($module) : $option),
            };

            Log::add([
                'type' => 'settings',
                'action' => 'settings',
                'message' => __('Zmieniono ustawienia {object}', 'mk-core'),
                'object' => $name,
                'data' => ['diff' => array_values($rows)],
            ]);
        }

        $this->settings = [];
    }

    private function moduleName(Configurable $module): string
    {
        return match ($module->id()) {
            'general' => __('Ustawienia ogólne', 'mk-core'),
            'report' => __('Raport', 'mk-core'),
            default => ucfirst($module->id()),
        };
    }

    // ---- forms

    public function formSent(object $form): void
    {
        Log::add(['type' => 'forms', 'action' => 'form_sent', 'message' => __('Wysłano formularz {object}', 'mk-core'), 'object' => method_exists($form, 'title') ? $form->title() : '', 'user' => is_user_logged_in() ? null : 0]);
    }

    public function formFailed(object $form): void
    {
        Log::add(['type' => 'forms', 'action' => 'form_failed', 'message' => __('Nie wysłano formularza {object}', 'mk-core'), 'level' => 'error', 'object' => method_exists($form, 'title') ? $form->title() : '', 'user' => is_user_logged_in() ? null : 0]);
    }
}
