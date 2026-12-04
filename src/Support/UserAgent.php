<?php

namespace Core\Support;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The system and the browser from a user agent – „Windows · Chrome”, enough to tell the devices apart. One for the
 * whole plugin: Historia, Użytkownicy (sessions), Próby logowania.
 */
final class UserAgent
{
    /** @return array{0: string, 1: string} the system and the browser, '' – not recognised */
    public static function parts(string $agent): array
    {
        $system = match (true) {
            str_contains($agent, 'iPhone') => 'iPhone',
            str_contains($agent, 'iPad') => 'iPad',
            str_contains($agent, 'Android') => 'Android',
            str_contains($agent, 'Windows') => 'Windows',
            str_contains($agent, 'Mac OS') => 'macOS',
            str_contains($agent, 'CrOS') => 'ChromeOS',
            str_contains($agent, 'Linux') => 'Linux',
            default => '',
        };

        $browser = match (true) {
            str_contains($agent, 'Edg/') => 'Edge',
            str_contains($agent, 'OPR/') || str_contains($agent, 'Opera') => 'Opera',
            str_contains($agent, 'Firefox/') => 'Firefox',
            str_contains($agent, 'Chrome/') => 'Chrome',
            str_contains($agent, 'Safari/') => 'Safari',
            str_contains($agent, 'WP-CLI') || str_contains($agent, 'WP CLI') => 'WP-CLI',
            str_starts_with($agent, 'curl/') => 'curl',
            str_starts_with($agent, 'WordPress/') => 'WordPress',
            default => '',
        };

        return [$system, $browser];
    }

    /** „Windows · Chrome”; not recognised – '' */
    public static function label(string $agent): string
    {
        return $agent === '' ? '' : implode(' · ', array_filter(self::parts($agent)));
    }
}
