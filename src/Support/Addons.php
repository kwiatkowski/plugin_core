<?php

namespace MKCore\Support;

/**
 * Add-ons shipped with MK Core – `addons/{id}/addon.php`, each with a header:
 *
 *     Addon Name: Logowanie
 *     Description: …
 *     Icon: lock                   (optional: a dashicon, without "dashicons-", for its tab)
 *     Auto: mk_core/login/slug     (optional: on while nothing was chosen, when this hook has a callback)
 *
 * Only the switched-on ones are loaded (their addon.php registers the module on `mk_core/register`); the others' code
 * doesn't even run. Which ones: CORE_ADDONS in .env (comma separated – locks the choice), else Settings → MK Core
 * → Przegląd → Dodatki (option `mk_core_addons`), else – until anything was chosen – those whose `Auto` hook is used.
 *
 * Classes MKCore\Addons\{Name}\… load from addons/{name}/src/… (src/autoload.php).
 */
final class Addons
{
    public const OPTION = 'mk_core_addons';

    /** the core modules switched off in the panel (all are on until then) */
    public const OFF_OPTION = 'mk_core_off';

    /** modules that can't be switched off – the settings page */
    public const REQUIRED = ['settings'];

    /** the core modules with a switch on Przegląd (the add-ons have theirs); the rest is switched in Ustawienia ogólne */
    public const SWITCHES = ['general', 'report'];

    /** @return array<string, array{id: string, name: string, description: string, icon: string, auto: string, file: string}> */
    public static function available(): array
    {
        $addons = [];

        foreach (glob(CORE_DIR . '/addons/*/addon.php') ?: [] as $file) {
            $id = basename(dirname($file));
            $data = get_file_data($file, ['name' => 'Addon Name', 'description' => 'Description', 'icon' => 'Icon', 'auto' => 'Auto']);
            $data['icon'] = sanitize_html_class($data['icon']) ?: 'admin-plugins';
            $addons[$id] = ['id' => $id, 'name' => $data['name'] ?: $id] + $data + ['file' => $file];
        }

        // by name, as the tabs show them
        uasort($addons, static fn (array $a, array $b): int => strcasecmp(remove_accents($a['name']), remove_accents($b['name'])));

        return $addons;
    }

    /** @return string[]|null the add-ons set in .env – null when the panel decides */
    public static function fromEnv(): ?array
    {
        $raw = Settings::external('CORE_ADDONS');

        return $raw === null ? null : array_values(array_filter(array_map('trim', explode(',', $raw))));
    }

    /** @return string[] */
    public static function enabled(): array
    {
        $env = self::fromEnv();

        if ($env !== null) {
            return $env;
        }

        $chosen = get_option(self::OPTION, null);

        if (is_array($chosen)) {
            return array_values(array_map('strval', $chosen));
        }

        return array_keys(array_filter(self::available(), static fn (array $addon): bool => $addon['auto'] !== '' && has_filter($addon['auto'])));
    }

    public static function load(): void
    {
        $available = self::available();

        foreach (self::enabled() as $id) {
            if (isset($available[$id])) {
                require_once $available[$id]['file'];
            }
        }
    }

    /** @return string[] the core modules switched off */
    public static function off(): array
    {
        $off = get_option(self::OFF_OPTION, []);

        return is_array($off) ? array_values(array_intersect(array_map('strval', $off), self::SWITCHES)) : [];
    }

    /**
     * One list of switches for all the modules (Przegląd → Moduły): the ids switched on, out of $core – the core modules
     * with a switch. Those from addons/ are saved as before (not when .env decides), the rest of $core goes off.
     *
     * @param string[] $on
     * @param string[] $core
     */
    public static function switches(array $on, array $core): void
    {
        $available = array_keys(self::available());

        if (self::fromEnv() === null) {
            self::save(array_intersect($on, $available));
        }

        $core = array_intersect($core, self::SWITCHES);
        update_option(self::OFF_OPTION, array_values(array_diff($core, $on)));
    }

    /** @param string[] $ids */
    public static function save(array $ids): void
    {
        update_option(self::OPTION, array_values(array_intersect(array_map('strval', $ids), array_keys(self::available()))));
    }
}
