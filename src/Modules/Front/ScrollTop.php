<?php

namespace MKCore\Modules\Front;

use MKCore\Contracts\Module;
use MKCore\Plugin;
use MKCore\Support\Settings;

/**
 * „Przewiń do góry” on the site (not in the panel): a round button in the bottom right corner, shown after the first
 * 200px. While the page scrolls a ring fills with the reading progress and the percentage shows in the middle; a moment
 * after it stops the arrow comes back – a click takes the page to the top (smoothly, unless "reduce motion").
 *
 * Switched on or off in Ustawienia ogólne → Funkcje; the colour there too (empty – the colour of the theme's links).
 * Not on the placeholder pages of Tryb strony. Any theme: the colours are custom properties on .mk-scroll-top
 * (--mk-scroll-top-color, --mk-scroll-top-bg, --mk-scroll-top-offset) – a theme may set them in its CSS.
 *
 * Filter `mk_core/scroll_top/show` (bool) – hide it on chosen pages.
 */
final class ScrollTop implements Module
{
    public function id(): string
    {
        return 'scroll-top';
    }

    public function boot(): void
    {
        if (is_admin()) {
            return;
        }

        add_action('wp_enqueue_scripts', [$this, 'assets']);
        add_action('wp_footer', [$this, 'render'], 5);
    }

    private function show(): bool
    {
        // the placeholder pages of Tryb strony – a short page with no scrolling
        if (defined('CORE_PLACEHOLDER')) {
            return false;
        }

        return (bool) apply_filters('mk_core/scroll_top/show', !is_embed() && !is_customize_preview());
    }

    public function assets(): void
    {
        if (!$this->show()) {
            return;
        }

        $core = Plugin::instance();
        wp_enqueue_style('mk-core-scroll-top', $core->url('assets/css/scroll-top.css'), [], $core->assetVersion('assets/css/scroll-top.css'));
        wp_enqueue_script('mk-core-scroll-top', $core->url('assets/js/scroll-top.js'), [], $core->assetVersion('assets/js/scroll-top.js'), ['in_footer' => true, 'strategy' => 'defer']);

        $color = $this->color();

        if ($color !== '') {
            wp_add_inline_style('mk-core-scroll-top', '.mk-scroll-top{--mk-scroll-top-color:' . $color . '}');
        }
    }

    /** the percentage while scrolling (Ustawienia ogólne → Przewiń do góry → Procenty) – off: the arrow all the time */
    private function percent(): bool
    {
        $general = Plugin::instance()->module('general');

        return !$general || (bool) Settings::get($general, 'scroll_top_percent');
    }

    /** the colour from Ustawienia ogólne – '' when not set (the script takes the colour of the theme's links) */
    private function color(): string
    {
        $general = Plugin::instance()->module('general');

        return $general ? (string) sanitize_hex_color((string) Settings::get($general, 'scroll_top_color')) : '';
    }

    public function render(): void
    {
        if (!$this->show()) {
            return;
        }

        printf(
            '<a class="mk-scroll-top" href="#top" aria-label="%s" data-mk-scroll-top data-show-after="200"%s>'
            . '<svg class="mk-scroll-top__ring" viewBox="0 0 48 48" aria-hidden="true"><g transform="rotate(-90 24 24)"><circle class="mk-scroll-top__track" cx="24" cy="24" r="22"/><circle class="mk-scroll-top__bar" cx="24" cy="24" r="22"/></g></svg>'
            . ($this->percent() ? '<span class="mk-scroll-top__percent" aria-hidden="true">0%%</span>' : '')
            . '<svg class="mk-scroll-top__arrow" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M6 4h12"/><path d="M12 20V9"/><path d="M7 13.5l5-5 5 5"/></svg>'
            . '</a>' . "\n",
            esc_attr__('Przewiń do góry', 'mk-core'),
            $this->color() === '' ? ' data-auto-color' : ''
        );
    }
}
