<?php
/**
 * Settings → MK Core → a module's tab: what it does, its own part (renderTab) and its fields (when it has any).
 * A module with `renderTabLast(): true` has its own part under the fields, above their buttons – inside their form, so
 * its own forms go after it (`renderTabForms()`), their buttons point there with form="…".
 *
 * @var \MKCore\Contracts\Module $module
 * @var array<string, array<string, mixed>> $fields
 */

use MKCore\Support\Settings;

if (!defined('ABSPATH')) {
    exit;
}

// a card for every section (the field's `section`), in the order they first appear; no section – „Ustawienia”
$sections = [];

foreach ($fields as $key => $field) {
    $sections[$field['section'] !== '' ? $field['section'] : __('Ustawienia', 'mk-core')][$key] = $field;
}
?>

<?php
$descriptions = method_exists($module, 'sections') ? (array) $module->sections() : [];

if ($module instanceof \MKCore\Contracts\Describes && !$descriptions): ?>
    <div class="mk-core-set__intro">
        <ul class="mk-core-set__about">
            <?php foreach ($module->about() as $line): ?>
                <li><?php echo esc_html($line); ?></li>
            <?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>

<?php
$own = method_exists($module, 'renderTab');
$ownLast = $own && $fields && method_exists($module, 'renderTabLast') && $module->renderTabLast();

if ($own && !$ownLast) {
    $module->renderTab();
}

if (!$fields) {
    return;
} ?>

<!-- with JS (assets/js/settings.js) saved without a reload; the post to admin-post.php is the fallback -->
<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="mk-core-set__module-form">
    <input type="hidden" name="action" value="mk_core_save">
    <input type="hidden" name="tab" value="<?php echo esc_attr($module->id()); ?>">
    <?php wp_nonce_field('mk_core_save_' . $module->id()); ?>

    <?php foreach ($sections as $title => $sectionFields): ?>
    <section class="mk-core-set__card">
        <header class="mk-core-set__head">
            <h3><?php echo esc_html($title); ?></h3>
        </header>
        <?php if (!empty($descriptions[$title])): ?>
            <p class="mk-core-set__section-about"><?php echo esc_html($descriptions[$title]); ?></p>
        <?php endif; ?>

        <div class="mk-core-set__rows">
            <?php
            $openRow = '';
            $openParent = '';
            // how many fields share each line (`row`) – the line's columns
            $rowCounts = array_count_values(array_filter(array_column($sectionFields, 'row')));

            // a grandchild: under a parent, needing a switch of the same parent (Kontakt → Telefon → Numer); a
            // grandchild before another child carries that child's line on (`through`), a child with only grandchildren
            // after it ends its line at its label (`last`)
            $grand = [];
            foreach ($sectionFields as $key => $field) {
                $needsKey = explode('=', (string) $field['needs'], 2)[0];
                $grand[$key] = $field['parent'] !== '' && $needsKey !== '' && ($sectionFields[$needsKey]['parent'] ?? '') === $field['parent'];
            }
            $branchEnds = [];
            $order = array_keys($sectionFields);
            foreach ($order as $i => $key) {
                if ($sectionFields[$key]['parent'] === '') {
                    continue;
                }
                $more = false;
                foreach (array_slice($order, $i + 1) as $next) {
                    if ($sectionFields[$next]['parent'] !== $sectionFields[$key]['parent']) {
                        break;
                    }
                    if (!$grand[$next]) {
                        $more = true;
                        break;
                    }
                }
                $branchEnds[$key] = $grand[$key] ? ($more ? ' mk-core-set__row--through' : '') : ($more ? '' : ' mk-core-set__row--last');
            }
            ?>
            <?php foreach ($sectionFields as $key => $field):
                $locked = Settings::locked($module, $key);
                $value = Settings::get($module, $key);
                // a number at its default: empty, the default shown as a placeholder
                $empty = Settings::shownEmpty($module, $key);
                $id = 'mk-' . $module->id() . '-' . $key;
                // locked and off while another switch is on (`off_when`) – the JS follows that switch live
                $offBy = $field['off_when'] !== '' && isset($fields[$field['off_when']]) ? 'mk-' . $module->id() . '-' . $field['off_when'] : '';
                // greyed out while another switch is off (`needs`; `key=value` – while that select isn't on the value) – its value stays
                [$needsKey, $needsValue] = array_pad(explode('=', (string) $field['needs'], 2), 2, '');
                $needs = $needsKey !== '' && isset($fields[$needsKey]) ? 'mk-' . $module->id() . '-' . $needsKey . ($needsValue !== '' ? '=' . $needsValue : '') : '';
                // the width of an image's preview (`preview`) – under that image, live
                $previewOf = $field['preview'] !== '' && isset($fields[$field['preview']]) ? 'mk-' . $module->id() . '-' . $field['preview'] . '-preview' : '';
                $off = $offBy !== '' && Settings::get($module, $field['off_when']);
                $name = 'mk[' . $key . ']';

                // fields sharing a line (`row`): a line of columns opens with the first, closes after the last
                if ($openRow !== '' && $field['row'] !== $openRow) {
                    echo '</div>';
                    $openRow = '';
                }

                // fields under a parent (`parent`): a row with only its name first
                if ($field['parent'] !== $openParent) {
                    $openParent = $field['parent'];

                    if ($openParent !== '') {
                        echo '<div class="mk-core-set__row mk-core-set__row--form mk-core-set__row--parent"><div class="mk-core-set__name"><span class="mk-core-set__label">' . esc_html($openParent) . '</span></div></div>';
                    }
                }

                if ($field['row'] !== '' && $openRow === '') {
                    // the line: its label on the left, then a caption and a field per column
                    // a line of fields that need a switch: the switch's child, as a single field would be
                    echo '<div class="mk-core-set__row mk-core-set__row--form mk-core-set__row--split' . ($needs !== '' || $field['parent'] !== '' ? ' mk-core-set__row--child' : '') . '" style="--mk-columns: ' . (int) $rowCounts[$field['row']] . '">';
                    echo '<div class="mk-core-set__name mk-core-set__name--row"><span class="mk-core-set__label">' . esc_html($field['row']) . '</span></div>';
                    $openRow = $field['row'];
                }
                ?>
                <!-- a row that depends on a switch (`needs`, `off_when`) is drawn as its child: indented, a line from the switch -->
                <div class="mk-core-set__row mk-core-set__row--form<?php echo $needs !== '' || $offBy !== '' || $previewOf !== '' || $field['parent'] !== '' ? ' mk-core-set__row--child' : ''; ?><?php echo $grand[$key] ? ' mk-core-set__row--grandchild' : ''; ?><?php echo $branchEnds[$key] ?? ''; ?>">
                    <div class="mk-core-set__name<?php echo $openRow !== '' && $field['column'] === false ? ' mk-core-set__name--hidden' : ''; ?>">
                        <!-- in a line of columns: the short caption; the full name for the list of unsaved changes -->
                        <?php $short = ($openRow !== '' || $field['parent'] !== '') && is_string($field['column']) && $field['column'] !== ''; ?>
                        <label class="mk-core-set__label<?php echo $openRow !== '' && $field['column'] === false ? ' screen-reader-text' : ''; ?>" for="<?php echo esc_attr($id); ?>" data-full="<?php echo esc_attr($field['label']); ?>"><?php echo esc_html($short ? $field['column'] : $field['label']); ?></label>
                        <?php if ((string) $field['blocked'] !== ''): ?>
                            <span class="mk-core-set__help mk-core-set__help--locked" tabindex="0" role="img" aria-label="<?php echo esc_attr((string) $field['blocked']); ?>" data-tip="<?php echo esc_attr((string) $field['blocked']); ?>">
                                <span class="dashicons dashicons-lock" aria-hidden="true"></span>
                            </span>
                        <?php endif; ?>
                        <?php if ($field['env'] !== ''):
                            $help = $locked
                                /* translators: %s: the variable, e.g. CORE_SOMETHING */
                                ? sprintf(__('Ustawione na serwerze (%s w .env albo stała w config/) – tu nie da się tego zmienić.', 'mk-core'), $field['env'])
                                /* translators: %s: the variable, e.g. CORE_SOMETHING */
                                : sprintf(__('Można też ustawić na serwerze: %s w .env – wtedy pole tutaj się zablokuje.', 'mk-core'), $field['env']);
                            ?>
                            <span class="mk-core-set__help<?php echo $locked ? ' mk-core-set__help--locked' : ''; ?>" tabindex="0" role="img" aria-label="<?php echo esc_attr($help); ?>" data-tip="<?php echo esc_attr($help); ?>">
                                <span class="dashicons dashicons-<?php echo $locked ? 'lock' : 'editor-help'; ?>" aria-hidden="true"></span>
                            </span>
                        <?php endif; ?>
                    </div>

                    <div class="mk-core-set__field">
                        <?php if ($field['type'] === 'checkbox'): ?>
                            <input type="hidden" name="<?php echo esc_attr($name); ?>" value="0">
                            <label class="mk-core-set__toggle">
                                <span class="mk-core-set__switch">
                                    <input type="checkbox" id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr($name); ?>" value="1" <?php checked((bool) $value && !$off && (string) $field['blocked'] === ''); ?> <?php disabled($locked || $off); ?><?php echo $offBy !== '' ? ' data-off-when="' . esc_attr($offBy) . '"' : ''; ?><?php echo $needs !== '' ? ' data-needs="' . esc_attr($needs) . '"' : ''; ?>>
                                    <span class="mk-core-set__switch-track" aria-hidden="true"></span>
                                </span>
                                <!-- one text – the caption and its hint wrap together, not as two columns -->
                                <span class="mk-core-set__toggle-text">
                                    <?php
                                    // the caption says the state: „włączony” on, „wyłączony” off (caption_off, else from the caption);
                                    // a caption saying what the switch does („pokaż numer”) stays as it is
                                    $caption = $field['caption'] !== '' ? (string) $field['caption'] : __('włączone', 'mk-core');
                                    $captionOff = (string) ($field['caption_off'] ?? '') !== '' ? (string) $field['caption_off'] : ([
                                        __('włączone', 'mk-core') => __('wyłączone', 'mk-core'),
                                        __('włączony', 'mk-core') => __('wyłączony', 'mk-core'),
                                        __('włączona', 'mk-core') => __('wyłączona', 'mk-core'),
                                    ][$caption] ?? '');
                                    ?>
                                    <?php if ($captionOff !== ''): ?>
                                        <span class="mk-core-set__caption mk-core-set__caption--on"><?php echo esc_html($caption); ?></span><span class="mk-core-set__caption mk-core-set__caption--off"><?php echo esc_html($captionOff); ?></span>
                                    <?php else: ?>
                                        <?php echo esc_html($caption); ?>
                                    <?php endif; ?>
                                    <?php if ($field['hint'] !== ''): ?>
                                        <span class="mk-core-set__hint mk-core-set__hint--inline"><?php echo esc_html($field['hint']); ?></span>
                                    <?php endif; ?>
                                </span>
                            </label>
                        <?php elseif ($field['type'] === 'roles'): ?>
                            <!-- nothing ticked still sends the field (an empty list) -->
                            <input type="hidden" name="<?php echo esc_attr($name); ?>[]" value="">
                            <div class="mk-core-set__roles" id="<?php echo esc_attr($id); ?>"<?php echo $needs !== '' ? ' data-needs="' . esc_attr($needs) . '"' : ''; ?>>
                                <?php if ($field['all'] !== '' && !$locked): ?>
                                    <!-- ticks every role (assets/js/settings.js) -->
                                    <button type="button" class="mk-core-set__chip mk-core-set__chip--all" aria-pressed="false"><span class="dashicons dashicons-groups" aria-hidden="true"></span><?php echo esc_html((string) $field['all']); ?></button>
                                <?php endif; ?>
                                <?php foreach (wp_roles()->get_names() as $role => $roleName): ?>
                                    <label class="mk-core-set__chip">
                                        <input type="checkbox" name="<?php echo esc_attr($name); ?>[]" value="<?php echo esc_attr($role); ?>" <?php checked(in_array($role, (array) $value, true)); ?> <?php disabled($locked); ?>>
                                        <?php echo esc_html(translate_user_role($roleName)); ?>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        <?php elseif ($field['type'] === 'choices'):
                            $chosen = array_map('strval', (array) $value); ?>
                            <!-- a dropdown with checkboxes: the chosen ones in its button, the list under it (assets/js/settings.js) -->
                            <input type="hidden" name="<?php echo esc_attr($name); ?>[]" value="">
                            <div class="mk-core-set__choices" id="<?php echo esc_attr($id); ?>"<?php echo $needs !== '' ? ' data-needs="' . esc_attr($needs) . '"' : ''; ?> data-none="<?php esc_attr_e('nic', 'mk-core'); ?>" data-all="<?php esc_attr_e('wszystko', 'mk-core'); ?>">
                                <button type="button" class="mk-core-set__choices-toggle" aria-haspopup="listbox" aria-expanded="false"<?php disabled($locked); ?>>
                                    <span class="mk-core-set__choices-text"></span>
                                    <span class="mk-core-set__choices-count"></span>
                                    <span class="dashicons dashicons-arrow-down-alt2 mk-core-accounts__caret" aria-hidden="true"></span>
                                </button>
                                <div class="mk-core-set__choices-list" role="listbox" aria-multiselectable="true" hidden>
                                    <?php foreach ((array) $field['options'] as $optionKey => $optionLabel): ?>
                                        <label class="mk-core-set__choice">
                                            <input type="checkbox" name="<?php echo esc_attr($name); ?>[]" value="<?php echo esc_attr((string) $optionKey); ?>" <?php checked(in_array((string) $optionKey, $chosen, true)); ?> <?php disabled($locked); ?>>
                                            <span class="mk-core-set__choice-box" aria-hidden="true"></span>
                                            <span class="mk-core-set__choice-label"><?php echo esc_html((string) $optionLabel); ?></span>
                                        </label>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        <?php elseif ($field['type'] === 'code'): ?>
                            <!-- CSS – a code editor once assets/js/settings.js starts it (WordPress' CodeMirror), a plain field without it -->
                            <textarea id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr($name); ?>" class="mk-core-set__input mk-core-set__code" rows="8" spellcheck="false" placeholder="<?php echo esc_attr((string) $field['placeholder']); ?>" <?php disabled($locked); ?>><?php echo esc_textarea((string) $value); ?></textarea>
                        <?php elseif ($field['type'] === 'tags'): ?>
                            <!-- tags: chips with ✕, a box to type a new one (Enter, comma) – the value is the hidden field, one per line (assets/js/settings.js) -->
                            <div class="mk-core-set__tags<?php echo $locked ? ' is-locked' : ''; ?>" data-tags-for="<?php echo esc_attr($id); ?>"<?php echo $needs !== '' ? ' data-needs="' . esc_attr($needs) . '"' : ''; ?>>
                                <?php foreach (array_filter(array_map('trim', preg_split('/\R/', (string) $value) ?: [])) as $tag): ?>
                                    <span class="mk-core-set__tag"><span class="mk-core-set__tag-text"><?php echo esc_html($tag); ?></span><?php if (!$locked): ?><button type="button" class="mk-core-set__tag-remove" aria-label="<?php echo esc_attr(sprintf(__('Usuń %s', 'mk-core'), $tag)); ?>"><span class="dashicons dashicons-no-alt" aria-hidden="true"></span></button><?php endif; ?></span>
                                <?php endforeach; ?>
                                <?php if (!$locked): ?>
                                    <input type="text" class="mk-core-set__tags-input" id="<?php echo esc_attr($id); ?>-new" placeholder="<?php esc_attr_e('dopisz i Enter', 'mk-core'); ?>" aria-label="<?php echo esc_attr(sprintf(__('%s – dopisz', 'mk-core'), $field['label'])); ?>" autocomplete="off" spellcheck="false">
                                <?php endif; ?>
                            </div>
                            <input type="hidden" id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr($name); ?>" value="<?php echo esc_attr((string) $value); ?>" data-tags>
                        <?php elseif ($field['type'] === 'select'): ?>
                            <select id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr($name); ?>" class="mk-core-set__input mk-core-set__select" <?php disabled($locked); ?><?php echo $needs !== '' ? ' data-needs="' . esc_attr($needs) . '"' : ''; ?>>
                                <?php foreach ((array) $field['options'] as $optionKey => $optionLabel): ?>
                                    <option value="<?php echo esc_attr((string) $optionKey); ?>" <?php selected((string) $value, (string) $optionKey); ?>><?php echo esc_html((string) $optionLabel); ?></option>
                                <?php endforeach; ?>
                            </select>
                        <?php elseif ($field['type'] === 'datetime'): ?>
                            <input type="datetime-local" id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr($name); ?>" class="mk-core-set__input mk-core-set__datetime" value="<?php echo esc_attr((string) $value); ?>" <?php disabled($locked); ?><?php echo $needs !== '' ? ' data-needs="' . esc_attr($needs) . '"' : ''; ?>>
                        <?php elseif ($field['type'] === 'textarea'): ?>
                            <textarea id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr($name); ?>" class="mk-core-set__input" rows="3" placeholder="<?php echo esc_attr((string) $field['placeholder']); ?>" <?php disabled($locked); ?><?php echo $needs !== '' ? ' data-needs="' . esc_attr($needs) . '"' : ''; ?>><?php echo esc_textarea((string) $value); ?></textarea>
                        <?php elseif ($field['type'] === 'action'): ?>
                            <!-- only the command at the line's end (`cli`, `run`) and its hint – nothing to save -->
                        <?php elseif ($field['type'] === 'color'): ?>
                            <?php if ($locked): ?>
                                <input type="text" id="<?php echo esc_attr($id); ?>" class="mk-core-set__input" value="<?php echo esc_attr((string) $value); ?>" disabled>
                            <?php else: ?>
                                <input type="text" id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr($name); ?>" class="mk-core-color" value="<?php echo esc_attr((string) $value); ?>" data-default-color="<?php echo esc_attr((string) $field['default']); ?>"<?php echo $needs !== '' ? ' data-needs="' . esc_attr($needs) . '"' : ''; ?>>
                                <!-- the colour as hex, and a copy of it (assets/js/settings.js keeps it current) -->
                                <span class="mk-core-set__hex" data-for="<?php echo esc_attr($id); ?>">
                                    <code class="mk-core-set__hex-value"><?php echo esc_html((string) $value !== '' ? (string) $value : '—'); ?></code>
                                    <button type="button" class="mk-core-set__hex-copy" title="<?php esc_attr_e('Kopiuj kolor', 'mk-core'); ?>" aria-label="<?php esc_attr_e('Kopiuj kolor', 'mk-core'); ?>"<?php disabled((string) $value === ''); ?>>
                                        <span class="dashicons dashicons-admin-page" aria-hidden="true"></span>
                                    </button>
                                    <!-- no colour: WordPress' look for this one (the picker's own „Wyczyść”) -->
                                    <button type="button" class="mk-core-set__hex-clear" title="<?php esc_attr_e('Usuń kolor', 'mk-core'); ?>" aria-label="<?php esc_attr_e('Usuń kolor', 'mk-core'); ?>"<?php disabled((string) $value === ''); ?>>
                                        <span class="dashicons dashicons-no-alt" aria-hidden="true"></span>
                                    </button>
                                </span>
                            <?php endif; ?>
                        <?php else: ?>
                            <?php if ($field['type'] === 'image'):
                                // its width: the number field that points at it (`preview`), as on the login page
                                $width = 0;

                                foreach ($fields as $widthKey => $widthField) {
                                    if ($widthField['preview'] === $key) {
                                        $width = (int) Settings::get($module, $widthKey);
                                    }
                                } ?>
                                <!-- the image as it will look – above its field -->
                                <div class="mk-core-set__preview-box"><img class="mk-core-set__preview" id="<?php echo esc_attr($id); ?>-preview" src="<?php echo esc_url((string) $value); ?>" alt=""<?php echo $width > 0 ? ' style="width: ' . $width . 'px"' : ''; ?><?php echo $value === '' ? ' hidden' : ''; ?>></div>
                            <?php endif; ?>
                            <?php if ($field['type'] === 'number' && $field['slider'] && $field['max'] !== null && !$locked):
                                $current = (int) round((float) Settings::get($module, $key));
                                $unit = array_values((array) $field['unit']) + ['', '', '', '']; ?>
                                <!-- a slider from 0 to max; its value said beside it (assets/js/settings.js) -->
                                <span class="mk-core-set__slider">
                                    <input type="range" id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr($name); ?>" min="<?php echo esc_attr((string) $field['min']); ?>" max="<?php echo esc_attr((string) $field['max']); ?>" step="1" value="<?php echo esc_attr((string) $current); ?>"<?php echo $needs !== '' ? ' data-needs="' . esc_attr($needs) . '"' : ''; ?> data-units="<?php echo esc_attr((string) wp_json_encode($unit)); ?>">
                                    <output class="mk-core-set__slider-value" for="<?php echo esc_attr($id); ?>"></output>
                                </span>
                            <?php else: ?>
                            <div class="mk-core-set__control<?php echo $field['prefix'] !== '' ? ' mk-core-set__control--prefix' : ''; ?>">
                                <?php if ($field['prefix'] !== ''): ?>
                                    <span class="mk-core-set__prefix"><?php echo esc_html($field['prefix']); ?></span>
                                <?php endif; ?>
                                <?php if ($field['type'] === 'image'): ?><span class="mk-core-set__input-wrap"><?php endif; ?>
                                <input type="<?php echo match ($field['type']) { 'url', 'image' => 'url', 'number' => 'number', 'email' => 'email', default => 'text' }; ?>"<?php echo $field['type'] === 'email' ? ' autocomplete="off"' : ''; ?><?php echo $field['type'] === 'number' && $field['max'] !== null ? ' max="' . esc_attr((string) $field['max']) . '"' : ''; ?><?php echo $field['type'] === 'number' ? ' min="' . esc_attr((string) $field['min']) . '" step="any" placeholder="' . esc_attr($field['placeholder'] !== '' ? $field['placeholder'] : (string) $field['default']) . '"' : ($field['placeholder'] !== '' ? ' placeholder="' . esc_attr($field['placeholder']) . '"' : ''); ?> id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr($name); ?>" class="mk-core-set__input" value="<?php echo esc_attr($empty ? '' : (string) $value); ?>" <?php disabled($locked); ?><?php echo $needs !== '' ? ' data-needs="' . esc_attr($needs) . '"' : ''; ?><?php echo $previewOf !== '' ? ' data-preview-width="' . esc_attr($previewOf) . '"' : ''; ?>>
                                <?php if ($field['type'] === 'image'): ?>
                                    <!-- no image: the field and its preview emptied (saved with Zapisz) -->
                                    <?php if (!$locked): ?>
                                    <button type="button" class="mk-core-set__image-clear" data-target="<?php echo esc_attr($id); ?>" title="<?php esc_attr_e('Usuń obrazek', 'mk-core'); ?>" aria-label="<?php esc_attr_e('Usuń obrazek', 'mk-core'); ?>"<?php disabled((string) $value === ''); ?>><span class="dashicons dashicons-no-alt" aria-hidden="true"></span></button>
                                    <?php endif; ?>
                                </span><?php endif; ?>
                                <?php if ($field['copy'] && $field['prefix'] !== ''):
                                    $address = $field['prefix'] . trim((string) $value, '/') . ($field['type'] === 'slug' ? '/' : ''); ?>
                                    <!-- the whole address: prefix + value (+ „/” after a slug) – opened in a new tab, or copied -->
                                    <a class="mk-core-set__visit" href="<?php echo esc_url($address); ?>" target="_blank" rel="noopener" data-target="<?php echo esc_attr($id); ?>" data-prefix="<?php echo esc_attr($field['prefix']); ?>" data-suffix="<?php echo $field['type'] === 'slug' ? '/' : ''; ?>" title="<?php esc_attr_e('Otwórz w nowej karcie', 'mk-core'); ?>" aria-label="<?php esc_attr_e('Otwórz w nowej karcie', 'mk-core'); ?>">
                                        <span class="dashicons dashicons-external" aria-hidden="true"></span>
                                    </a>
                                    <button type="button" class="mk-core-set__copy" data-target="<?php echo esc_attr($id); ?>" data-prefix="<?php echo esc_attr($field['prefix']); ?>" data-suffix="<?php echo $field['type'] === 'slug' ? '/' : ''; ?>" title="<?php esc_attr_e('Kopiuj pełny adres', 'mk-core'); ?>" aria-label="<?php esc_attr_e('Kopiuj pełny adres', 'mk-core'); ?>">
                                        <span class="dashicons dashicons-admin-page" aria-hidden="true"></span>
                                    </button>
                                <?php endif; ?>
                                <?php if ($field['type'] === 'image' && !$locked): ?>
                                    <button type="button" class="button mk-core-media" data-target="<?php echo esc_attr($id); ?>"><span class="dashicons dashicons-format-image" aria-hidden="true"></span><?php esc_html_e('Wybierz', 'mk-core'); ?></button>
                                <?php endif; ?>
                            </div>
                            <?php endif; ?>
                        <?php endif; ?>

                        <?php if ($field['hint'] !== '' && $field['type'] !== 'checkbox'): ?>
                            <span class="mk-core-set__hint"><?php echo esc_html($field['hint']); ?></span>
                        <?php endif; ?>
                        <?php if ((string) $field['cli'] !== ''): ?>
                            <!-- a command at the line's right end – a click copies it (assets/js/settings.js) -->
                            <span class="mk-core-cli-box">
                                <button type="button" class="mk-core-cli<?php echo $field['cli_env'] ? ' mk-core-cli--env' : ''; ?>" data-copy="<?php echo esc_attr((string) $field['cli']); ?>" title="<?php esc_attr_e('Kliknij, aby skopiować', 'mk-core'); ?>"><?php echo esc_html((string) $field['cli']); ?><span class="dashicons dashicons-admin-page" aria-hidden="true"></span></button>
                                <?php if ((string) $field['run'] !== ''): ?>
                                    <!-- ▶ the same, run from here (SettingsPage::run) -->
                                    <button type="button" class="mk-core-cli-run" data-run="<?php echo esc_attr((string) $field['run']); ?>" data-nonce="<?php echo esc_attr(wp_create_nonce('mk_core_run')); ?>" title="<?php esc_attr_e('Uruchom', 'mk-core'); ?>" aria-label="<?php echo esc_attr(__('Uruchom', 'mk-core') . ': ' . (string) $field['cli']); ?>"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7 4.5v15l13-7.5z"/></svg></button>
                                <?php endif; ?>
                            </span>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
            <?php echo $openRow !== '' ? '</div>' : ''; ?>
        </div>
    </section>
    <?php endforeach; ?>

    <?php if ($ownLast) {
        $module->renderTab();
    } ?>

    <!-- a div, not p: the reset menu (details) may not sit in a p -->
    <div class="submit mk-core-set__actions">
        <button type="submit" name="submit" class="button button-primary mk-core-set__save">
            <span class="dashicons dashicons-saved" aria-hidden="true"></span><?php esc_html_e('Zapisz', 'mk-core'); ?>
        </button>
        <!-- Przywróć domyślne: this tab or everything – a menu like Synchronizacja; each one asks first -->
        <details class="mk-core-set__reset-menu">
            <summary class="button mk-core-set__reset">
                <span class="dashicons dashicons-undo" aria-hidden="true"></span><?php esc_html_e('Przywróć domyślne', 'mk-core'); ?>
                <span class="dashicons dashicons-arrow-down-alt2 mk-core-set__reset-caret" aria-hidden="true"></span>
            </summary>
            <div class="mk-core-set__reset-list">
                <button type="submit" name="reset" value="tab" class="mk-core-set__reset-item" data-confirm="<?php echo esc_attr(sprintf(/* translators: %s: the tab's name */ __('Usunąć ustawienia zakładki %s zapisane w panelu i wrócić do domyślnych?', 'mk-core'), $module instanceof \MKCore\Contracts\Describes ? $module->name() : $module->id())); ?>" data-confirm-ok="<?php esc_attr_e('Przywróć domyślne', 'mk-core'); ?>" data-confirm-danger>
                    <span class="dashicons dashicons-index-card" aria-hidden="true"></span>
                    <span><?php echo esc_html($module instanceof \MKCore\Contracts\Describes ? $module->name() : $module->id()); ?><small><?php esc_html_e('tylko ta zakładka', 'mk-core'); ?></small></span>
                </button>
                <button type="submit" name="reset" value="all" class="mk-core-set__reset-item" data-confirm="<?php esc_attr_e('Usunąć ustawienia wszystkich zakładek zapisane w panelu i wrócić do domyślnych? Włączone moduły zostają.', 'mk-core'); ?>" data-confirm-ok="<?php esc_attr_e('Przywróć wszystko', 'mk-core'); ?>" data-confirm-danger>
                    <span class="dashicons dashicons-admin-site-alt3" aria-hidden="true"></span>
                    <span><?php esc_html_e('Całość', 'mk-core'); ?><small><?php esc_html_e('wszystkie zakładki – moduły zostają włączone', 'mk-core'); ?></small></span>
                </button>
            </div>
        </details>
        <!-- the unsaved changes – their count, the list on hover (assets/js/settings.js) -->
        <span class="mk-core-set__pending" tabindex="0" hidden>
            <span class="mk-core-set__pending-dot" aria-hidden="true"></span>
            <span class="mk-core-set__pending-count"></span>
            <span class="mk-core-set__pending-tip" role="tooltip">
                <span class="mk-core-set__pending-head"><?php esc_html_e('Niezapisane zmiany', 'mk-core'); ?></span>
                <!-- spans, not a list: a <ul> may not stand in the buttons' <p> -->
                <span class="mk-core-set__pending-list"></span>
            </span>
        </span>
    </div>
</form>

<?php if ($ownLast && method_exists($module, 'renderTabForms')) {
    $module->renderTabForms();
} ?>
