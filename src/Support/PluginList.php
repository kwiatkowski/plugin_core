<?php

namespace MKCore\Support;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Wtyczki in the panel: MK Core's row gets „Ustawienia”; Yoast SEO's row loses its ads (Get Premium, FAQ, Finish your
 * first-time configuration) – its own „Ustawienia” stays. Off production Yoast doesn't warn that search engines are
 * blocked – there they are on purpose.
 */
final class PluginList
{
    public static function apply(): void
    {
        add_filter('plugin_action_links', [self::class, 'links'], 99, 2);
        // Yoast adds its links with the filter of its own file – run after it
        add_filter('plugin_action_links_wordpress-seo/wp-seo.php', [self::class, 'links'], 99, 2);

        // Bedrock's WP_ENV (older configs don't set WP_ENVIRONMENT_TYPE from it)
        $env = defined('WP_ENV') ? (string) WP_ENV : (function_exists('wp_get_environment_type') ? wp_get_environment_type() : 'production');

        if ($env !== 'production') {
            add_filter('option_wpseo', [self::class, 'quietYoast']);
        }
    }

    /**
     * @param array<int|string, string> $links
     * @return array<int|string, string>
     */
    public static function links(array $links, string $file): array
    {
        if ($file === plugin_basename(CORE_FILE) && current_user_can('manage_options')) {
            return ['settings' => '<a href="' . esc_url(admin_url('options-general.php?page=mk-core')) . '">' . esc_html__('Ustawienia', 'mk-core') . '</a>'] + $links;
        }

        if (str_starts_with($file, 'wordpress-seo/')) {
            $links = array_filter($links, static fn ($link): bool => !preg_match('~yoa\.st|first-time-configuration~', (string) $link));
        }

        return $links;
    }

    /** Yoast's own „ignore” of the blocked search engines notice – on, while not on production */
    public static function quietYoast(mixed $options): mixed
    {
        if (is_array($options)) {
            $options['ignore_search_engines_discouraged_notice'] = true;
        }

        return $options;
    }
}
