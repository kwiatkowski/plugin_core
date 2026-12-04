<?php

namespace MKCore\Support;

use MKCore\Contracts\Configurable;

/**
 * Values of the modules' fields (Contracts\Configurable): .env / the environment first, then a constant – both lock the
 * field in the panel – then what was saved in the panel (option `mk_core_{id}`), then the field's default.
 */
final class Settings
{
    public const OPTION_PREFIX = 'mk_core_';

    private const TYPES = ['text', 'slug', 'url', 'image', 'color', 'checkbox', 'textarea', 'number', 'roles', 'code', 'tags', 'choices', 'select', 'datetime'];

    /** @return array<string, array<string, mixed>> the module's fields by key, every part filled in */
    public static function fields(Configurable $module): array
    {
        $fields = [];

        foreach ($module->fields() as $field) {
            $field += ['label' => $field['key'], 'type' => 'text', 'default' => '', 'env' => '', 'hint' => '', 'prefix' => '', 'section' => '', 'caption' => '', 'off_when' => '', 'needs' => '', 'placeholder' => '', 'copy' => false, 'preview' => '', 'row' => '', 'column' => '', 'parent' => '', 'options' => [], 'all' => '', 'cli' => '', 'cli_env' => false, 'run' => '', 'blocked' => '', 'min' => 0, 'max' => null, 'slider' => false, 'unit' => []];
            $field['type'] = in_array($field['type'], self::TYPES, true) ? $field['type'] : 'text';
            $fields[(string) $field['key']] = $field;
        }

        return $fields;
    }

    /** a value from .env / the environment or a constant – null when it's in neither */
    public static function external(string $name): ?string
    {
        if ($name === '') {
            return null;
        }

        $env = $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);

        if ($env !== false && $env !== null && $env !== '') {
            return (string) $env;
        }

        if (defined($name)) {
            $value = constant($name);

            return is_bool($value) ? ($value ? 'true' : 'false') : (is_scalar($value) ? (string) $value : null);
        }

        return null;
    }

    /** where a field's value comes from: .env, stała (a constant), panel, domyślnie */
    public static function source(Configurable $module, string $key): string
    {
        $field = self::fields($module)[$key] ?? null;

        if ($field === null) {
            return 'brak';
        }

        $env = $field['env'] !== '' ? ($_ENV[$field['env']] ?? $_SERVER[$field['env']] ?? getenv($field['env'])) : false;

        return match (true) {
            $env !== false && $env !== null && $env !== '' => '.env',
            $field['env'] !== '' && defined($field['env']) => 'stała',
            array_key_exists($key, self::stored($module->id())) => 'panel',
            default => 'domyślnie',
        };
    }

    /** a number field at its default (nothing saved, nothing in .env) – the form shows it empty, the default as a placeholder */
    public static function shownEmpty(Configurable $module, string $key): bool
    {
        $field = self::fields($module)[$key] ?? null;

        return $field !== null && $field['type'] === 'number' && !self::locked($module, $key) && !array_key_exists($key, self::stored($module->id()));
    }

    public static function locked(Configurable $module, string $key): bool
    {
        $field = self::fields($module)[$key] ?? null;

        // set on the server (env), or blocked for now – something it needs is missing (`blocked` says what)
        return $field !== null && (self::external((string) $field['env']) !== null || (string) $field['blocked'] !== '');
    }

    public static function option(string $id): string
    {
        return self::OPTION_PREFIX . sanitize_key(str_replace('/', '_', $id));
    }

    /** @return array<string, mixed> what was saved in the panel */
    public static function stored(string $id): array
    {
        $stored = get_option(self::option($id), []);

        return is_array($stored) ? $stored : [];
    }

    public static function get(Configurable $module, string $key): mixed
    {
        $field = self::fields($module)[$key] ?? null;

        if ($field === null) {
            return null;
        }

        $external = self::external((string) $field['env']);

        if ($external !== null) {
            return self::clean($field, $external);
        }

        $stored = self::stored($module->id());

        // cleaned again on the way out – whatever reached the option (an import, another plugin) is used only as it may be
        return array_key_exists($key, $stored) ? self::clean($field, $stored[$key], false) : $field['default'];
    }

    /**
     * The panel's form – locked fields are left as they are. A number that isn't one (or is below 0 / over its max)
     * stops the whole save: \InvalidArgumentException with what's wrong, nothing written.
     */
    public static function save(Configurable $module, array $input): void
    {
        $errors = [];

        foreach (self::fields($module) as $key => $field) {
            if ($field['type'] !== 'number' || self::locked($module, $key)) {
                continue;
            }

            $raw = str_replace(',', '.', trim((string) wp_unslash(is_scalar($input[$key] ?? '') ? ($input[$key] ?? '') : 'x')));

            if ($raw === '') {
                continue;
            }

            $message = match (true) {
                !is_numeric($raw) => __('to nie jest liczba', 'mk-core'),
                (float) $raw < (float) $field['min'] => sprintf(__('najmniej %s', 'mk-core'), $field['min']),
                $field['max'] !== null && (float) $raw > (float) $field['max'] => sprintf(__('najwyżej %s', 'mk-core'), $field['max']),
                default => '',
            };

            if ($message !== '') {
                $errors[] = $field['label'] . ': ' . $message . '.';
            }
        }

        if ($errors) {
            throw new \InvalidArgumentException(implode(' ', $errors));
        }

        $stored = self::stored($module->id());

        foreach (self::fields($module) as $key => $field) {
            if (self::locked($module, $key)) {
                continue;
            }

            // a number left empty or set to its default stays „default” – the field shows it as a placeholder
            if ($field['type'] === 'number') {
                $raw = trim((string) wp_unslash($input[$key] ?? ''));
                $number = $raw === '' ? null : self::clean($field, $raw);

                if ($number === null || (float) $number === (float) $field['default']) {
                    unset($stored[$key]);
                } else {
                    $stored[$key] = $number;
                }

                continue;
            }

            $stored[$key] = self::clean($field, $input[$key] ?? ($field['type'] === 'checkbox' ? false : ''));
        }

        update_option(self::option($module->id()), $stored);
    }

    /**
     * What an export carried (Support\Transfer) – it replaces what the panel saved; only known fields, cleaned like the
     * form's; a locked field keeps what it had.
     */
    public static function import(Configurable $module, array $values): void
    {
        $before = self::stored($module->id());
        $stored = [];

        foreach (self::fields($module) as $key => $field) {
            if (self::locked($module, $key)) {
                if (array_key_exists($key, $before)) {
                    $stored[$key] = $before[$key];
                }

                continue;
            }

            if (array_key_exists($key, $values) && in_array($field['type'], ['roles', 'choices'], true)) {
                $stored[$key] = self::clean($field, $values[$key], false);
            } elseif (array_key_exists($key, $values) && (is_scalar($values[$key]) || $values[$key] === null)) {
                $stored[$key] = self::clean($field, $values[$key] === false ? '' : (string) $values[$key], false);
            }
        }

        update_option(self::option($module->id()), $stored);
    }

    /** forget what was saved – back to the defaults (and .env) */
    public static function reset(Configurable $module): void
    {
        delete_option(self::option($module->id()));
    }

    /** a value as it may be kept: $unslash – it comes from a form ($_POST is slashed), not from JSON or the option */
    private static function clean(array $field, mixed $value, bool $unslash = true): mixed
    {
        // roles: the ones that exist, by their slug
        // choices: the known keys only
        if ($field['type'] === 'choices') {
            return array_values(array_intersect(array_map('sanitize_key', array_filter((array) $value, 'is_scalar')), array_map('strval', array_keys((array) $field['options']))));
        }

        if ($field['type'] === 'roles') {
            return array_values(array_intersect(array_map('sanitize_key', array_filter((array) $value, 'is_scalar')), array_keys(wp_roles()->roles)));
        }

        $value = is_scalar($value) ? (string) $value : '';
        $value = $unslash ? wp_unslash($value) : $value;

        return match ($field['type']) {
            'checkbox' => in_array(strtolower($value), ['1', 'true', 'on', 'yes'], true),
            'slug' => trim(sanitize_title($value), '/'),
            'url', 'image' => esc_url_raw(trim($value)),
            'email' => sanitize_email(trim($value)),
            'color' => (string) sanitize_hex_color(trim($value)),
            'textarea' => sanitize_textarea_field($value),
            // one of the options – else the default
            'select' => array_key_exists($value, (array) $field['options']) ? $value : (string) $field['default'],
            // a date and a time as the datetime-local field gives it (2026-12-01T14:00) – else empty
            'datetime' => preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', trim($value)) ? trim($value) : '',
            // tags: one per line, plain text, no repeats (whatever the case)
            'tags' => implode("\n", array_values(array_intersect_key($tags = array_values(array_filter(array_map('sanitize_text_field', preg_split('/[\r\n,;]+/', $value) ?: []))), array_unique(array_map('strtolower', $tags))))),
            // CSS: kept as written, only no tags – no „<” at all, so it can't close its <style>
            'code' => trim(str_replace('<', '', (string) preg_replace('#</?\s*style[^>]*>#i', '', $value))),
            // a number only (a comma works as the decimal point), 0 or more, not over `max`; empty or not a number – the default
            'number' => is_numeric($number = str_replace(',', '.', trim($value))) ? min($field['max'] ?? INF, max((float) $field['min'], (float) $number)) : $field['default'],
            default => sanitize_text_field($value),
        };
    }
}
