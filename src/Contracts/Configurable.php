<?php

namespace MKCore\Contracts;

/**
 * A module with settings edited in the panel (Settings → MK Core → its tab). It only describes its fields; MK Core
 * draws them, checks and saves them (option `mk_core_{id}`) and gives the values back through
 * \MKCore\Support\Settings::get($module, 'key').
 *
 * A field: [
 *     'key'     => 'slug',                 // required
 *     'label'   => 'Adres logowania',
 *     'type'    => 'text',                 // text, slug, url, image, color, checkbox, textarea, number (0 or more), roles (a list), code (CSS in a code editor), tags (chips – one per line), choices (a dropdown with checkboxes – `options`), select (one of `options`), datetime (a date and a time), action (no field – only its `cli` / `run`)
 *     'default' => '',
 *     'env'     => 'CORE_SOMETHING',         // optional: set in .env (or as a constant) it wins and the field is locked
 *     'hint'    => 'pusto – wp-login.php',
 *     'prefix'  => 'https://example.com/', // optional: shown in front of the field
 *     'section' => 'Adres logowania',     // optional: fields with the same section share a card with this title
 *     'caption' => 'pokazuj',             // optional, checkbox: the text by the switch (default „włączone”)
 *     'caption_off' => 'wyłączone',       // optional, checkbox: the text while off (włączone/y/a → wyłączone/y/a by itself)
 *     'off_when' => 'other_key',          // optional, checkbox: locked and off while that checkbox is on
 *     'needs'   => 'other_key',           // optional: greyed out (its value kept) while that checkbox is off
 *     'placeholder' => 'bez limitu',      // optional: shown while empty (a number: by default its default value)
 *     'copy'    => true,                  // optional, with a prefix: an icon copies the whole address (prefix + value)
 *     'preview' => 'logo',                // optional, number: the width (px) of that image field's preview – live
 *     'row'     => 'Kolory',              // optional: fields one after another with the same `row` share a line, as columns –
 *                                         //   `row` is the line's label on the left
 *     'column'  => 'przycisk',            // optional, with `row` or `parent`: the field's short caption (default: label;
 *                                         //   false in a `row` – none, the line's label says it)
 *     'all'     => 'Wszyscy zalogowani',  // optional, roles: a button that ticks them all
 *     'cli'     => 'wp slack-test', // optional: a command at the line's right end (click – copied); 'cli_env' => true – a .env line
 *     'blocked' => 'brak SLACK_HOOK w .env', // optional: locked and off – why (the lock's tooltip)
 *     'run'     => 'slack-test',          // optional: a ▶ by the command – SettingsPage::run()
 *     // 'needs' => 'mode=maintenance'     – greyed unless that select is on that value (a|b – one of them; 'mode' alone: on anything)
 *     'max'     => 360,                   // optional, number: the most it may be (the field and the save keep it)
 *     'min'     => 8,                     // optional, number: the least it may be (default 0)
 *     'slider'  => true,                  // optional, number with a max: a slider from min to max instead of a field
 *     'unit'    => ['znak', 'znaki', 'znaków', 'bez wymogu'], // optional, slider: its value said – 1 / 2-4 / 5+ / at 0
 *     'parent'  => 'Kolory',              // optional: fields one after another with the same `parent` hang under a row with
 *                                         //   only that name, as its children
 *
 * Optional `public function sections(): array` – [section title => what it does, a sentence] – the description in each
 * card; the tab then leaves out the list from Describes::about() (the overview still shows it).
 * ]
 */
interface Configurable extends Module
{
    /** @return list<array<string, mixed>> */
    public function fields(): array;
}
