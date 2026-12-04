<?php

namespace Core\Support;

if (!defined('ABSPATH')) {
    exit;
}

/** Dates as the lists say them – one wording for Historia and Próby logowania. */
final class Dates
{
    /** „Dziś · 4 grudnia”, „Wczoraj · 3 grudnia”, „środa · 2 grudnia” – the site's timezone */
    public static function dayLabel(int $time): string
    {
        $day = wp_date('Y-m-d', $time);
        $name = match ($day) {
            wp_date('Y-m-d') => __('Dziś', 'core'),
            (new \DateTimeImmutable('yesterday', wp_timezone()))->format('Y-m-d') => __('Wczoraj', 'core'),
            default => wp_date('l', $time),
        };

        return $name . ' · ' . wp_date('j F', $time);
    }
}
