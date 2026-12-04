/* MK Core – a module's tab in Settings → MK Core: colour pickers, the media library for image fields, the switches that
   depend on others, saving without a reload – and the unsaved changes: Zapisz only when something changed, the changed
   rows marked, their list by Zapisz, a dot on the tab, a question before leaving the page. */
(function ($) {
    var forms = $('.mk-core-set__module-form');

    // ---- the unsaved changes

    // a field's key from its name: mk[slug] / mk[sliding_roles][]
    function keyOf(input) {
        var match = /^mk\[([^\]]+)\]/.exec(input.name || '');

        return match ? match[1] : null;
    }

    // the fields of a form, by key – the inputs that carry a value (not the hidden fallbacks of the switches and lists)
    function fields(form) {
        var found = {};

        $(form).find('input[name^="mk["], textarea[name^="mk["], select[name^="mk["]').each(function () {
            var key = keyOf(this);

            if (!key || (this.type === 'hidden' && $(form).find('[name="' + this.name + '"]').not('[type="hidden"]').length)) {
                return;
            }

            (found[key] = found[key] || []).push(this);
        });

        return found;
    }

    // what a field holds now – to compare – and how to say it in the list
    function read(inputs) {
        var first = inputs[0];

        if (first.type === 'checkbox' && /\[\]$/.test(first.name)) {
            var ticked = inputs.filter(function (box) { return box.checked; });

            return {
                value: ticked.map(function (box) { return box.value; }).sort().join(','),
                text: ticked.map(function (box) { return $(box).closest('label').text().trim(); }).join(', ') || '—',
            };
        }

        if (first.type === 'checkbox') {
            return { value: first.checked ? '1' : '0', text: first.checked ? 'tak' : 'nie' };
        }

        var value = String(first.value).trim();

        if (first.hasAttribute('data-tags')) {
            return { value: value, text: value.split('\n').filter(Boolean).join(', ') || '—' };
        }

        return { value: value, text: value || (first.placeholder ? first.placeholder + ' (domyślnie)' : '—') };
    }

    function snapshot(form) {
        var saved = {};

        $.each(fields(form), function (key, inputs) {
            saved[key] = read(inputs);
        });

        $(form).data('mkSaved', saved);
    }

    function plural(count) {
        if (count === 1) {
            return '1 niezapisana zmiana';
        }

        var tens = count % 100;
        var ones = count % 10;

        return count + (ones >= 2 && ones <= 4 && (tens < 12 || tens > 14) ? ' niezapisane zmiany' : ' niezapisanych zmian');
    }

    function check(form) {
        var saved = $(form).data('mkSaved') || {};
        var changes = [];

        $(form).find('.mk-core-set__row').removeClass('is-dirty');

        $.each(fields(form), function (key, inputs) {
            var now = read(inputs);
            var before = saved[key];

            if (!before || before.value === now.value) {
                return;
            }

            var row = $(inputs[0]).closest('.mk-core-set__row');

            row.addClass('is-dirty');
            var label = row.find('label.mk-core-set__label').first();

            changes.push({ label: label.attr('data-full') || label.text().trim(), before: before.text, now: now.text });
        });

        var pending = $(form).find('.mk-core-set__pending');
        var list = pending.find('.mk-core-set__pending-list').empty();

        changes.forEach(function (change) {
            $('<span class="mk-core-set__pending-item">')
                .append($('<strong>').text(change.label + ': '))
                .append($('<span class="mk-core-set__was">').text(change.before))
                .append(' → ')
                .append($('<span>').text(change.now))
                .appendTo(list);
        });

        pending.prop('hidden', !changes.length).find('.mk-core-set__pending-count').text(plural(changes.length));

        if (!$(form).hasClass('is-saving')) {
            // nothing to save – or a field that's wrong (its bubble says why)
            $(form).find('.mk-core-set__save').prop('disabled', !changes.length || $(form).find('.is-invalid').length > 0);
        }

        // the dot on the tab of this form
        var panel = $(form).closest('.mk-core-set__panel').attr('data-mk-panel');

        $('.mk-core-set__tabs [data-mk-tab="' + panel + '"]').toggleClass('is-dirty', changes.length > 0);

        return changes.length;
    }

    // a number over its max (or below 0): a red border and a red bubble under it, at once
    function validate(field) {
        var control = $(field).closest('.mk-core-set__control');
        var bubble = control.find('.mk-core-set__invalid');
        var raw = String(field.value).trim().replace(',', '.');
        var value = parseFloat(raw);
        var max = parseFloat(field.getAttribute('max'));
        var message = '';

        if ((field.validity && field.validity.badInput) || (raw !== '' && isNaN(value))) {
            message = 'To nie jest liczba.';
        } else if (raw !== '' && value < (parseFloat(field.getAttribute('min')) || 0)) {
            message = 'Najmniej ' + String(parseFloat(field.getAttribute('min')) || 0).replace('.', ',') + '.';
        } else if (raw !== '' && !isNaN(max) && value > max) {
            message = 'Najwyżej ' + String(max).replace('.', ',') + '.';
        }

        $(field).toggleClass('is-invalid', message !== '').attr('aria-invalid', message ? 'true' : null);

        if (!message) {
            bubble.remove();
            return;
        }

        if (!bubble.length) {
            bubble = $('<span class="mk-core-set__invalid" role="alert">').appendTo(control);
        }

        bubble.text(message);
    }

    $(document).on('input change', '.mk-core-set__module-form input[type="number"]', function () {
        validate(this);
        checkAll();
    });

    function checkAll() {
        forms.each(function () { check(this); });
    }

    // the hex by a colour field, and its copy icon
    function hexes() {
        $('.mk-core-set__hex').each(function () {
            var value = String(document.getElementById(this.getAttribute('data-for')).value).trim();

            $(this).find('.mk-core-set__hex-value').text(value || '—');
            $(this).find('.mk-core-set__hex-copy, .mk-core-set__hex-clear').prop('disabled', !value);
            // no colour: the swatch shows a red ✕
            $('#' + this.getAttribute('data-for')).closest('.wp-picker-container').toggleClass('is-empty', !value);
        });
    }

    // „Usuń kolor”: the picker's own clear – it empties the field and the swatch and tells colourChanged
    $(document).on('click', '.mk-core-set__hex-clear', function () {
        var field = $('#' + $(this).closest('.mk-core-set__hex').attr('data-for'));
        var clear = field.closest('.wp-picker-container').find('.wp-picker-clear, .wp-picker-default').first();

        if (clear.length) {
            clear.trigger('click');
        } else {
            field.val('').trigger('change');
        }

        hexes();
    });

    // a colour picker changes its field without an input event – it tells us itself
    var colourTimer;

    function colourChanged() {
        clearTimeout(colourTimer);
        colourTimer = setTimeout(function () { checkAll(); hexes(); }, 30);
    }

    $('.mk-core-color').wpColorPicker({ change: colourChanged, clear: colourChanged });

    // a copy icon in the colour's box, before ✕ (the hex chip with its own copy is hidden in the module forms)
    $('.mk-core-color').each(function () {
        var wrap = $(this).closest('.wp-picker-container');
        var clear = wrap.find('.wp-picker-clear, .wp-picker-default').first();

        if (!wrap.find('.mk-core-set__pick-copy').length) {
            var copy = $('<button type="button" class="mk-core-set__pick-copy" title="Kopiuj kolor" aria-label="Kopiuj kolor"><span class="dashicons dashicons-admin-page" aria-hidden="true"></span></button>');
            clear.length ? copy.insertBefore(clear) : wrap.append(copy);
        }
    });

    $(document).on('click', '.mk-core-set__pick-copy', function (event) {
        var button = this;
        var value = String($(button).closest('.wp-picker-container').find('.mk-core-color').val() || '').trim();

        event.preventDefault();
        event.stopPropagation();

        if (!value) {
            return;
        }

        copyText(value).then(function () {
            var icon = $(button).find('.dashicons');

            icon.removeClass('dashicons-admin-page').addClass('dashicons-yes');
            setTimeout(function () { icon.removeClass('dashicons-yes').addClass('dashicons-admin-page'); }, 1500);
            window.mkCoreNotice('Skopiowano: ' + value);
        }).catch(function () {
            window.mkCoreNotice('Nie udało się skopiować.', true);
        });
    });

    // Iris shows itself the first time the hex field gets focus – behind WordPress's back (its „open” state stays off, so
    // nothing could close it); the field is always in sight now, so that happened on the first click into it. Instead a
    // click into the field opens the picker the WordPress way
    $('.mk-core-color').off('focus');

    // on the field itself – WordPress stops a click inside the picker from going further up
    $('.mk-core-color').on('click', function () {
        var toggle = $(this).closest('.wp-picker-container').find('.wp-color-result')[0];

        if (toggle && !toggle.classList.contains('wp-picker-open')) {
            toggle.click();
        }
    });

    // an open colour picker closes on a click outside it, on scrolling and on Esc – like the other dropdowns
    function closeColours(except) {
        // closed the way a click on its swatch closes it – WordPress's own path (its open/close state stays right)
        // every picker in sight or open – also one Iris showed by itself
        Array.prototype.filter.call(document.querySelectorAll('.wp-picker-container'), function (wrap) {
            var iris = wrap.querySelector('.iris-picker');

            return wrap.classList.contains('wp-picker-active') || (iris && iris.offsetParent !== null);
        }).forEach(function (el) {
            var wrap = el.closest('.wp-picker-container');

            if (wrap === except) {
                return;
            }

            var toggle = wrap.querySelector('.wp-color-result');

            if (toggle && toggle.classList.contains('wp-picker-open')) {
                toggle.click();
            }

            // whatever WordPress did – the picker out of sight and the state closed
            $(wrap).find('.iris-picker').hide();
            wrap.classList.remove('wp-picker-active');

            if (toggle) {
                toggle.classList.remove('wp-picker-open');
                toggle.setAttribute('aria-expanded', 'false');
            }
        });
    }

    // the press of a pointer outside (not the click – a click needs the press and the release on one element, a moved
    // mouse or a selection never makes one; and WordPress „clicks” the body itself when it opens a picker)
    // on the window, before anything else on the page can stop the event (other scripts of the panel do)
    function pressedOutside(event) {
        var inside = event.target && event.target.closest ? event.target.closest('.wp-picker-container') : null;

        closeColours(inside);
    }

    window.addEventListener('pointerdown', pressedOutside, true);
    window.addEventListener('mousedown', pressedOutside, true);

    window.addEventListener('scroll', function () { closeColours(null); }, { passive: true });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') {
            closeColours(null);
        }
    });

    // CSS fields: WordPress' code editor – it writes back to the field on every change (the unsaved changes see it)
    var editors = {};

    if (window.wp && wp.codeEditor && window.mkCoreSettings && mkCoreSettings.codeEditor) {
        $('.mk-core-set__code').each(function () {
            var editor = wp.codeEditor.initialize(this, mkCoreSettings.codeEditor);
            var field = this;

            editors[field.id] = editor.codemirror;
            editor.codemirror.on('change', function () {
                editor.codemirror.save();
                $(field).trigger('input');
            });
        });
    }

    $(document).on('click', '.mk-core-media', function (event) {
        event.preventDefault();

        var target = document.getElementById(this.getAttribute('data-target'));
        var preview = document.getElementById(this.getAttribute('data-target') + '-preview');
        var frame = wp.media({ title: this.textContent, library: { type: 'image' }, multiple: false });

        frame.on('select', function () {
            var url = frame.state().get('selection').first().get('url');

            target.value = url;
            imageClearState();

            if (preview) {
                preview.src = url;
                preview.hidden = false;
            }

            checkAll();
        });

        frame.open();
    });

    // the copy icon of a field with a prefix: the whole address (prefix + value + „/” after a slug)
    function copyText(text) {
        if (navigator.clipboard && window.isSecureContext) {
            return navigator.clipboard.writeText(text);
        }

        return new Promise(function (resolve, reject) {
            var field = $('<textarea readonly>').val(text).css({ position: 'fixed', opacity: 0 }).appendTo('body')[0];

            field.select();
            var ok = document.execCommand('copy');
            $(field).remove();
            (ok ? resolve : reject)(new Error());
        });
    }

    function copyState() {
        $('.mk-core-set__copy').each(function () {
            this.disabled = !String(document.getElementById(this.getAttribute('data-target')).value).trim();
        });

        // „open in a new tab”: the address as typed – nothing typed, nothing to open
        $('.mk-core-set__visit').each(function () {
            var value = String(document.getElementById(this.getAttribute('data-target')).value).trim().replace(/^\/+|\/+$/g, '');

            this.href = this.getAttribute('data-prefix') + value + (value ? this.getAttribute('data-suffix') : '');
            this.classList.toggle('is-disabled', !value);
            this.setAttribute('aria-disabled', value ? 'false' : 'true');
        });
    }

    // „Usuń obrazek”: the field emptied, its preview hidden – and the icon gone until there's an image again
    function imageClearState() {
        $('.mk-core-set__image-clear').each(function () {
            this.disabled = !String(document.getElementById(this.getAttribute('data-target')).value).trim();
        });
    }

    $(document).on('click', '.mk-core-set__image-clear', function () {
        var field = document.getElementById(this.getAttribute('data-target'));
        var preview = document.getElementById(field.id + '-preview');

        field.value = '';

        if (preview) {
            preview.hidden = true;
            preview.removeAttribute('src');
        }

        $(field).trigger('input');
        imageClearState();
        checkAll();
        field.focus();
    });

    $(document).on('input change', '.mk-core-set__control input[type="url"]', imageClearState);
    imageClearState();

    $(document).on('click', '.mk-core-set__visit.is-disabled', function (event) {
        event.preventDefault();
    });

    $(document).on('click', '.mk-core-set__copy', function () {
        var button = this;
        var value = String(document.getElementById(button.getAttribute('data-target')).value).trim();
        var address = button.getAttribute('data-prefix') + value.replace(/^\/+|\/+$/g, '') + button.getAttribute('data-suffix');

        copyText(address).then(function () {
            var icon = $(button).find('.dashicons');

            icon.removeClass('dashicons-admin-page').addClass('dashicons-yes');
            setTimeout(function () { icon.removeClass('dashicons-yes').addClass('dashicons-admin-page'); }, 1500);
            window.mkCoreNotice('Skopiowano: ' + address);
        }).catch(function () {
            window.mkCoreNotice('Nie udało się skopiować.', true);
        });
    });

    $(document).on('input', '.mk-core-set__module-form input', copyState);
    copyState();

    // the copy icon by a colour's hex
    $(document).on('click', '.mk-core-set__hex-copy', function () {
        var button = this;
        var value = $(button).closest('.mk-core-set__hex').find('.mk-core-set__hex-value').text();

        copyText(value).then(function () {
            var icon = $(button).find('.dashicons');

            icon.removeClass('dashicons-admin-page').addClass('dashicons-yes');
            setTimeout(function () { icon.removeClass('dashicons-yes').addClass('dashicons-admin-page'); }, 1500);
            window.mkCoreNotice('Skopiowano: ' + value);
        }).catch(function () {
            window.mkCoreNotice('Nie udało się skopiować.', true);
        });
    });

    $(document).on('input change', '.mk-core-color', hexes);
    hexes();

    // an image's width (data-preview-width): its preview follows as you type – empty: the default (the placeholder)
    function previewWidth(field) {
        var preview = document.getElementById(field.getAttribute('data-preview-width'));
        var width = parseFloat(field.value || field.getAttribute('placeholder'));

        if (preview) {
            preview.style.width = width > 0 ? width + 'px' : '';
        }
    }

    $(document).on('input change', '[data-preview-width]', function () { previewWidth(this); });
    $('[data-preview-width]').each(function () { previewWidth(this); });

    // an address typed by hand – the preview follows
    $(document).on('change', '.mk-core-set__control input[type="url"]', function () {
        var preview = document.getElementById(this.id + '-preview');

        if (preview) {
            preview.src = this.value;
            preview.hidden = this.value === '';
        }
    });

    // a switch that another one turns off (data-off-when): locked and off while that one is on
    function follow() {
        $('[data-off-when]').each(function () {
            var master = document.getElementById(this.getAttribute('data-off-when'));
            var off = !!(master && master.checked);

            if (off) {
                this.checked = false;
            }

            this.disabled = off;
            $(this).closest('.mk-core-set__row').toggleClass('is-off', off);
        });

        // data-needs – a switch: greyed out while it's off; a select: hidden while it's on another value (nothing
        // chosen, for a plain key). Neither disabled – the value is still sent and kept. Under a hidden or greyed
        // master the same (they come later in the page)
        $('[data-needs]').each(function () {
            var need = this.getAttribute('data-needs').split('=');
            var master = document.getElementById(need[0]);
            var masterRow = $(master).closest('.mk-core-set__row');
            var select = !!master && master.tagName === 'SELECT';
            var on = !!master && (select ? (need.length > 1 ? need[1].split('|').indexOf(master.value) !== -1 : master.value !== '') : master.checked);
            var hidden = (select && !on) || masterRow.hasClass('is-hidden');
            var off = !hidden && (!on || masterRow.hasClass('is-off'));

            $(this).closest('.mk-core-set__field').find('input, textarea, select, button').attr('tabindex', off || hidden ? '-1' : null);
            $(this).closest('.mk-core-set__row').toggleClass('is-off', off).toggleClass('is-hidden', hidden);
        });

        tidy();
    }

    // with rows hidden: a line of columns, a group's name, a card – hidden too when nothing of theirs is left
    function tidy() {
        $('.mk-core-set__module-form .mk-core-set__row--split').each(function () {
            var rows = $(this).children('.mk-core-set__row');

            $(this).toggleClass('is-hidden', rows.length > 0 && rows.filter(':not(.is-hidden)').length === 0);
        });

        $('.mk-core-set__module-form .mk-core-set__row--parent').each(function () {
            var shown = false;
            var next = this.nextElementSibling;

            while (next && next.classList.contains('mk-core-set__row--child') && !next.classList.contains('mk-core-set__row--parent')) {
                shown = shown || !next.classList.contains('is-hidden');
                next = next.nextElementSibling;
            }

            $(this).toggleClass('is-hidden', !shown);
        });

        $('.mk-core-set__module-form .mk-core-set__card').each(function () {
            var rows = $(this).find('.mk-core-set__rows').children('.mk-core-set__row');

            $(this).toggleClass('is-hidden', rows.length > 0 && rows.filter(':not(.is-hidden)').length === 0);
        });
    }

    $(document).on('change', '.mk-core-set__module-form input[type="checkbox"], .mk-core-set__module-form select', follow);
    follow();

    // the state as the page came – then every change is compared with it
    forms.each(function () { snapshot(this); });
    // ---- tags: chips from the hidden field (one per line); Enter / comma adds, ✕ or Backspace in an empty box removes

    function tagsOf(hidden) {
        return String(hidden.value).split('\n').map(function (tag) { return tag.trim(); }).filter(Boolean);
    }

    function drawTags(hidden) {
        var box = document.querySelector('[data-tags-for="' + hidden.id + '"]');
        var typing = box ? box.querySelector('.mk-core-set__tags-input') : null;

        if (!box) {
            return;
        }

        box.querySelectorAll('.mk-core-set__tag').forEach(function (chip) { chip.remove(); });

        tagsOf(hidden).forEach(function (tag) {
            var chip = document.createElement('span');
            var text = document.createElement('span');

            chip.className = 'mk-core-set__tag';
            text.className = 'mk-core-set__tag-text';
            text.textContent = tag;
            chip.appendChild(text);

            if (typing) {
                var remove = document.createElement('button');

                remove.type = 'button';
                remove.className = 'mk-core-set__tag-remove';
                remove.setAttribute('aria-label', 'Usuń ' + tag);
                remove.innerHTML = '<span class="dashicons dashicons-no-alt" aria-hidden="true"></span>';
                chip.appendChild(remove);
            }

            box.insertBefore(chip, typing);
        });
    }

    function setTags(hidden, tags) {
        var seen = {};

        hidden.value = tags.filter(function (tag) {
            var key = tag.toLowerCase();

            return tag && !seen[key] && (seen[key] = true);
        }).join('\n');
        drawTags(hidden);
        $(hidden).trigger('change');
    }

    function addTyped(typing) {
        var hidden = document.getElementById(typing.closest('[data-tags-for]').getAttribute('data-tags-for'));
        var added = typing.value.split(/[\n,;]+/).map(function (tag) { return tag.trim(); }).filter(Boolean);

        if (added.length) {
            setTags(hidden, tagsOf(hidden).concat(added));
        }

        typing.value = '';
    }

    $(document).on('keydown', '.mk-core-set__tags-input', function (event) {
        var hidden = document.getElementById(this.closest('[data-tags-for]').getAttribute('data-tags-for'));

        if (event.key === 'Enter' || event.key === ',' || event.key === ';') {
            event.preventDefault();
            addTyped(this);
        } else if (event.key === 'Backspace' && this.value === '') {
            setTags(hidden, tagsOf(hidden).slice(0, -1));
        }
    });

    // a pasted list, or what was typed when leaving the box
    $(document).on('blur', '.mk-core-set__tags-input', function () { addTyped(this); });
    $(document).on('paste', '.mk-core-set__tags-input', function () {
        var typing = this;

        setTimeout(function () { if (/[\n,;]/.test(typing.value)) { addTyped(typing); } }, 0);
    });

    $(document).on('click', '.mk-core-set__tag-remove', function () {
        var box = this.closest('[data-tags-for]');
        var hidden = document.getElementById(box.getAttribute('data-tags-for'));
        var tag = this.closest('.mk-core-set__tag').querySelector('.mk-core-set__tag-text').textContent;

        setTags(hidden, tagsOf(hidden).filter(function (one) { return one !== tag; }));
        box.querySelector('.mk-core-set__tags-input').focus();
    });

    // a click on the box – type
    $(document).on('click', '.mk-core-set__tags', function (event) {
        if (event.target === this) {
            $(this).find('.mk-core-set__tags-input').trigger('focus');
        }
    });

    // the value came back (a save, a reset) – the chips follow
    $(document).on('change', 'input[data-tags]', function () { drawTags(this); });

    // ---- a slider: its value said beside it – „12 znaków”, „bez wymogu” at 0

    function sayRange(range) {
        var units = JSON.parse(range.getAttribute('data-units') || '[]');
        var value = parseInt(range.value, 10) || 0;
        var tens = value % 100;
        var ones = value % 10;
        var unit = value === 1 ? units[0] : (ones >= 2 && ones <= 4 && (tens < 12 || tens > 14) ? units[1] : units[2]);
        var out = range.parentNode.querySelector('.mk-core-set__slider-value');

        out.textContent = value === 0 && units[3] ? units[3] : value + (unit ? ' ' + unit : '');
        out.classList.toggle('is-zero', value === 0);
        // the filled part of the track
        var low = parseFloat(range.min) || 0;

        range.style.setProperty('--mk-core-range', ((value - low) / ((parseFloat(range.max) || 1) - low) * 100) + '%');
    }

    $(document).on('input change', '.mk-core-set__slider input[type="range"]', function () { sayRange(this); });
    $('.mk-core-set__slider input[type="range"]').each(function () { sayRange(this); });

    // ---- choices: a dropdown with checkboxes – its button says what's chosen
    function sayChoices(box) {
        var ticked = Array.prototype.slice.call(box.querySelectorAll('.mk-core-set__choice input')).filter(function (input) { return input.checked; });
        var all = box.querySelectorAll('.mk-core-set__choice input').length;
        var names = ticked.map(function (input) { return input.parentNode.querySelector('.mk-core-set__choice-label').textContent.trim(); });

        box.querySelector('.mk-core-set__choices-text').textContent = !ticked.length ? box.getAttribute('data-none')
            : (ticked.length === all ? box.getAttribute('data-all') : names.slice(0, 2).join(', ') + (names.length > 2 ? ' …' : ''));
        box.querySelector('.mk-core-set__choices-count').textContent = ticked.length + ' / ' + all;
    }

    function openChoices(box, open) {
        var list = box.querySelector('.mk-core-set__choices-list');

        list.hidden = !open;
        box.classList.toggle('is-open', open);
        box.querySelector('.mk-core-set__choices-toggle').setAttribute('aria-expanded', open ? 'true' : 'false');
    }

    $('.mk-core-set__choices').each(function () { sayChoices(this); });

    $(document).on('click', '.mk-core-set__choices-toggle', function () {
        var box = this.closest('.mk-core-set__choices');

        $('.mk-core-set__choices.is-open').not(box).each(function () { openChoices(this, false); });
        openChoices(box, box.querySelector('.mk-core-set__choices-list').hidden);
    });

    $(document).on('change', '.mk-core-set__choice input', function () { sayChoices(this.closest('.mk-core-set__choices')); });

    $(document).on('click', function (event) {
        if (!$(event.target).closest('.mk-core-set__choices').length) {
            $('.mk-core-set__choices.is-open').each(function () { openChoices(this, false); });
        }
    });

    $(document).on('keydown', function (event) {
        if (event.key === 'Escape') {
            $('.mk-core-set__choices.is-open').each(function () {
                openChoices(this, false);
                this.querySelector('.mk-core-set__choices-toggle').focus();
            });
        }
    });


    // ---- a select: MK Core's dropdown over it (the choices field's look) – one option, a tick by it; the select
    // stays hidden and keeps the value, a pick sets it and sends `change` (dirty, the fields that need it)
    function sayDropdown(select) {
        var box = select.nextElementSibling;
        var chosen = select.options[select.selectedIndex];

        if (!box || !box.classList.contains('mk-core-set__dropdown')) {
            return;
        }

        box.querySelector('.mk-core-set__choices-text').textContent = chosen ? chosen.textContent : '';
        $(box).find('.mk-core-set__option').each(function () {
            var on = this.getAttribute('data-value') === select.value;

            this.classList.toggle('is-chosen', on);
            this.setAttribute('aria-selected', on ? 'true' : 'false');
        });
        box.querySelector('.mk-core-set__choices-toggle').disabled = select.disabled;
    }

    var dropdowns = '.mk-core-set__module-form select.mk-core-set__select, .mk-core-set select.mk-core-accounts__filter';

    function dropdown(select) {
        if (select.classList.contains('is-enhanced')) {
            return;
        }

        var box = document.createElement('div');
        var toggle = document.createElement('button');
        var list = document.createElement('div');

        box.className = 'mk-core-set__choices mk-core-set__dropdown';
        toggle.type = 'button';
        toggle.className = 'mk-core-set__choices-toggle';
        toggle.setAttribute('aria-haspopup', 'listbox');
        toggle.setAttribute('aria-expanded', 'false');
        toggle.innerHTML = '<span class="mk-core-set__choices-text"></span><span class="dashicons dashicons-arrow-down-alt2 mk-core-accounts__caret" aria-hidden="true"></span>';
        list.className = 'mk-core-set__choices-list';
        list.setAttribute('role', 'listbox');
        list.hidden = true;

        Array.prototype.forEach.call(select.options, function (option) {
            var item = document.createElement('button');

            item.type = 'button';
            item.className = 'mk-core-set__choice mk-core-set__option';
            item.setAttribute('role', 'option');
            item.setAttribute('data-value', option.value);
            item.innerHTML = '<span class="mk-core-set__option-label"></span><span class="dashicons dashicons-yes mk-core-set__option-tick" aria-hidden="true"></span>';
            item.firstChild.textContent = option.textContent;
            list.appendChild(item);
        });

        box.appendChild(toggle);
        box.appendChild(list);
        select.classList.add('is-enhanced');
        select.setAttribute('tabindex', '-1');
        select.parentNode.insertBefore(box, select.nextSibling);
        // its label points at the select – the dropdown's button instead
        select.addEventListener('focus', function () { toggle.focus(); });
        sayDropdown(select);
    }

    $(dropdowns).each(function () { dropdown(this); });
    // for the other scripts' selects (Użytkownicy: the role in its dialog)
    window.mkCoreDropdown = dropdown;

    // the value came back (a save, a reset) or was set elsewhere
    $(document).on('change', 'select.is-enhanced', function () { sayDropdown(this); });
    // another script may set a value quietly (Użytkownicy: the remembered filter) – said again once all have run
    $(window).on('load', function () { $(dropdowns).each(function () { sayDropdown(this); }); });

    $(document).on('click', '.mk-core-set__option', function () {
        var box = this.closest('.mk-core-set__dropdown');
        var select = box.previousElementSibling;

        if (select.value !== this.getAttribute('data-value')) {
            select.value = this.getAttribute('data-value');
            // a real event – heard by jQuery and by addEventListener alike
            select.dispatchEvent(new Event('change', { bubbles: true }));
            sayDropdown(select);
        }

        openChoices(box, false);
        box.querySelector('.mk-core-set__choices-toggle').focus();
    });

    // the keys: ↓ / ↑ open it at the chosen one and move through the list, Home / End, Esc closes (above)
    $(document).on('keydown', '.mk-core-set__dropdown', function (event) {
        var box = this;
        var items = $(box).find('.mk-core-set__option').get();
        var at = items.indexOf(document.activeElement);

        if (['ArrowDown', 'ArrowUp', 'Home', 'End'].indexOf(event.key) === -1) {
            return;
        }

        event.preventDefault();

        if (box.querySelector('.mk-core-set__choices-list').hidden) {
            $('.mk-core-set__choices.is-open').not(box).each(function () { openChoices(this, false); });
            openChoices(box, true);
            (box.querySelector('.mk-core-set__option.is-chosen') || items[0]).focus();
            return;
        }

        var next = event.key === 'Home' ? 0 : event.key === 'End' ? items.length - 1
            : at === -1 ? 0 : Math.max(0, Math.min(items.length - 1, at + (event.key === 'ArrowDown' ? 1 : -1)));

        items[next].focus();
    });

    // opened with the mouse: the chosen one in focus, so the keys go on from it
    $(document).on('click', '.mk-core-set__dropdown .mk-core-set__choices-toggle', function () {
        var box = this.closest('.mk-core-set__dropdown');

        sayDropdown(box.previousElementSibling);

        if (!box.querySelector('.mk-core-set__choices-list').hidden) {
            var chosen = box.querySelector('.mk-core-set__option.is-chosen');

            if (chosen) {
                chosen.focus();
            }
        }
    });


    // ---- a date and a time: MK Core's own picker over the datetime-local field (the value stays Y-m-dTH:i)
    var MONTHS = ['styczeń', 'luty', 'marzec', 'kwiecień', 'maj', 'czerwiec', 'lipiec', 'sierpień', 'wrzesień', 'październik', 'listopad', 'grudzień'];
    var DAYS = ['pon', 'wto', 'śro', 'czw', 'pią', 'sob', 'nie'];

    function pad2(n) { return (n < 10 ? '0' : '') + n; }

    function picker(input) {
        var wrap = document.createElement('span');
        var toggle = document.createElement('button');
        var text = document.createElement('span');
        var pop = document.createElement('div');
        var view;
        var picked = null;
        // a date without a time (type=date: Y-m-d) – its min (Y-m-d) greys the days before it
        var dateOnly = input.type === 'date';
        var min = dateOnly && input.min ? input.min : '';

        wrap.className = 'mk-core-set__dt';
        toggle.type = 'button';
        toggle.className = 'mk-core-set__dt-toggle';
        toggle.setAttribute('aria-haspopup', 'dialog');
        toggle.setAttribute('aria-expanded', 'false');
        toggle.innerHTML = '<span class="dashicons dashicons-calendar-alt" aria-hidden="true"></span>';
        text.className = 'mk-core-set__dt-text';
        toggle.appendChild(text);
        toggle.insertAdjacentHTML('beforeend', '<span class="mk-core-accounts__caret" aria-hidden="true"></span>');
        pop.className = 'mk-core-set__dt-pop';
        pop.hidden = true;

        input.parentNode.insertBefore(wrap, input);
        wrap.appendChild(input);
        wrap.appendChild(toggle);
        wrap.appendChild(pop);
        input.type = 'hidden';
        toggle.disabled = input.disabled;

        function read() {
            var m = /^(\d{4})-(\d{2})-(\d{2})(?:T(\d{2}):(\d{2}))?$/.exec(input.value);

            picked = m ? { y: +m[1], mo: +m[2] - 1, d: +m[3], h: +(m[4] || 0), mi: +(m[5] || 0) } : null;
        }

        function say() {
            text.textContent = picked ? pad2(picked.d) + '.' + pad2(picked.mo + 1) + '.' + picked.y + (dateOnly ? '' : ', ' + pad2(picked.h) + ':' + pad2(picked.mi)) : 'nie ustawiono';
            wrap.classList.toggle('is-empty', !picked);
        }

        function write() {
            input.value = picked ? picked.y + '-' + pad2(picked.mo + 1) + '-' + pad2(picked.d) + (dateOnly ? '' : 'T' + pad2(picked.h) + ':' + pad2(picked.mi)) : '';
            $(input).trigger('input').trigger('change');
            say();
        }

        function select(cls, from, to, step, value, label) {
            var s = '<label class="mk-core-set__dt-time-part"><span class="screen-reader-text">' + label + '</span><select class="' + cls + '">';

            for (var i = from; i <= to; i += step) {
                s += '<option value="' + i + '"' + (i === value ? ' selected' : '') + '>' + pad2(i) + '</option>';
            }

            // a minute off the 5-minute steps (typed elsewhere) stays
            if (value % step && cls.indexOf('min') !== -1) {
                s += '<option value="' + value + '" selected>' + pad2(value) + '</option>';
            }

            return s + '</select></label>';
        }

        function draw() {
            var first = new Date(view.y, view.mo, 1);
            var lead = (first.getDay() + 6) % 7;
            var count = new Date(view.y, view.mo + 1, 0).getDate();
            var today = new Date();
            var h = picked ? picked.h : 12;
            var mi = picked ? picked.mi : 0;
            var html = '<div class="mk-core-set__dt-head"><button type="button" class="mk-core-set__dt-nav" data-step="-1" aria-label="Poprzedni miesiąc"><span class="dashicons dashicons-arrow-left-alt2"></span></button>'
                + '<strong>' + MONTHS[view.mo] + ' ' + view.y + '</strong>'
                + '<button type="button" class="mk-core-set__dt-nav" data-step="1" aria-label="Następny miesiąc"><span class="dashicons dashicons-arrow-right-alt2"></span></button></div>'
                + '<div class="mk-core-set__dt-grid">' + DAYS.map(function (d) { return '<span class="mk-core-set__dt-dow">' + d + '</span>'; }).join('');

            for (var i = 0; i < lead; i++) {
                html += '<span></span>';
            }

            for (var d = 1; d <= count; d++) {
                var on = picked && picked.y === view.y && picked.mo === view.mo && picked.d === d;
                var now = today.getFullYear() === view.y && today.getMonth() === view.mo && today.getDate() === d;

                var before = min !== '' && view.y + '-' + pad2(view.mo + 1) + '-' + pad2(d) < min;

                html += '<button type="button" class="mk-core-set__dt-day' + (on ? ' is-on' : '') + (now ? ' is-today' : '') + '" data-day="' + d + '"' + (before ? ' disabled' : '') + '>' + d + '</button>';
            }

            var todayAllowed = min === '' || today.getFullYear() + '-' + pad2(today.getMonth() + 1) + '-' + pad2(today.getDate()) >= min;

            html += '</div>' + (dateOnly ? '' : '<div class="mk-core-set__dt-time"><span class="mk-core-set__dt-time-label">Godzina</span>'
                + select('mk-core-set__dt-hour', 0, 23, 1, h, 'godzina') + '<span class="mk-core-set__dt-colon">:</span>' + select('mk-core-set__dt-min', 0, 55, 5, mi, 'minuty') + '</div>')
                + '<div class="mk-core-set__dt-foot"><button type="button" class="mk-core-set__dt-link" data-do="clear">Wyczyść</button>'
                + (todayAllowed ? '<button type="button" class="mk-core-set__dt-link" data-do="today">Dzisiaj</button>' : '')
                + '<button type="button" class="mk-core-set__dt-done" data-do="done">Gotowe</button></div>';

            pop.innerHTML = html;
            // the hour and the minutes: MK Core's dropdowns too
            Array.prototype.forEach.call(pop.querySelectorAll('select'), dropdown);
        }

        function open(on) {
            if (on) {
                read();
                var base = picked ? new Date(picked.y, picked.mo, 1) : new Date();

                view = { y: base.getFullYear(), mo: base.getMonth() };
                draw();
            }

            pop.hidden = !on;
            wrap.classList.toggle('is-open', on);
            toggle.setAttribute('aria-expanded', on ? 'true' : 'false');
        }

        toggle.addEventListener('click', function () { open(pop.hidden); });

        pop.addEventListener('click', function (event) {
            var nav = event.target.closest('[data-step]');
            var day = event.target.closest('[data-day]');
            var act = event.target.closest('[data-do]');

            if (nav) {
                view.mo += +nav.getAttribute('data-step');
                view.y += view.mo < 0 ? -1 : (view.mo > 11 ? 1 : 0);
                view.mo = (view.mo + 12) % 12;
                draw();
            } else if (day) {
                var hour = dateOnly ? 0 : +pop.querySelector('.mk-core-set__dt-hour').value;
                var minute = dateOnly ? 0 : +pop.querySelector('.mk-core-set__dt-min').value;

                picked = { y: view.y, mo: view.mo, d: +day.getAttribute('data-day'), h: hour, mi: minute };
                write();
                draw();
            } else if (act && act.getAttribute('data-do') === 'clear') {
                picked = null;
                write();
                open(false);
                toggle.focus();
            } else if (act && act.getAttribute('data-do') === 'today') {
                var t = new Date();

                view = { y: t.getFullYear(), mo: t.getMonth() };
                picked = { y: t.getFullYear(), mo: t.getMonth(), d: t.getDate(), h: picked ? picked.h : t.getHours() + 1 > 23 ? 23 : t.getHours() + 1, mi: picked ? picked.mi : 0 };
                write();
                draw();
            } else if (act && act.getAttribute('data-do') === 'done') {
                open(false);
                toggle.focus();
            }
        });

        // the hour or the minutes: the picked day keeps, the time changes (no day yet – today)
        pop.addEventListener('change', function (event) {
            if (!event.target.matches('select')) {
                return;
            }

            event.stopPropagation();

            if (!picked) {
                var t = new Date();

                picked = { y: view.y, mo: view.mo, d: view.y === t.getFullYear() && view.mo === t.getMonth() ? t.getDate() : 1, h: 0, mi: 0 };
            }

            picked.h = +pop.querySelector('.mk-core-set__dt-hour').value;
            picked.mi = +pop.querySelector('.mk-core-set__dt-min').value;
            write();
            draw();
        });

        document.addEventListener('click', function (event) {
            if (!pop.hidden && event.composedPath().indexOf(wrap) === -1) {
                open(false);
            }
        });

        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && !pop.hidden) {
                open(false);
                toggle.focus();
            }
        });

        // the value came back from the server (a save, a reset)
        $(input).on('change.mkdt', function () { read(); say(); });

        read();
        say();
    }

    $('.mk-core-set__datetime').each(function () { picker(this); });
    // for the other scripts' dates (Użytkownicy: valid until)
    window.mkCorePicker = picker;

    // „Wszyscy zalogowani” by a roles field: ticks them all (all ticked – unticks); lit while all are ticked
    function sayAll(box) {
        var boxes = box.querySelectorAll('.mk-core-set__chip input');
        var all = Array.prototype.every.call(boxes, function (input) { return input.checked; });
        var button = box.querySelector('.mk-core-set__chip--all');

        if (button) {
            button.classList.toggle('is-on', all);
            button.setAttribute('aria-pressed', all ? 'true' : 'false');
        }
    }

    $('.mk-core-set__roles').each(function () { sayAll(this); });

    $(document).on('click', '.mk-core-set__chip--all', function () {
        var box = this.closest('.mk-core-set__roles');
        var boxes = box.querySelectorAll('.mk-core-set__chip input');
        var all = Array.prototype.every.call(boxes, function (input) { return input.checked; });

        Array.prototype.forEach.call(boxes, function (input) { input.checked = !all; });
        $(boxes).first().trigger('change');
        sayAll(box);
    });

    $(document).on('change', '.mk-core-set__roles .mk-core-set__chip input', function () { sayAll(this.closest('.mk-core-set__roles')); });

    forms.on('input change', checkAll);
    checkAll();

    // leaving the page with unsaved changes – the browser asks
    window.addEventListener('beforeunload', function (event) {
        if ($('.mk-core-set__row.is-dirty').length) {
            event.preventDefault();
            event.returnValue = '';
        }
    });

    // the form without a reload: Zapisz / Przywróć domyślne → admin-ajax, then the fields show what the server keeps
    // a command chip: a click copies it
    $(document).on('click', '.mk-core-cli', function () {
        var text = this.getAttribute('data-copy') || '';
        var done = function () { window.mkCoreNotice('Skopiowano: ' + text); };

        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(text).then(done);
        } else {
            var area = document.createElement('textarea');

            area.value = text;
            area.style.position = 'fixed';
            area.style.opacity = '0';
            document.body.appendChild(area);
            area.select();
            document.execCommand('copy');
            area.remove();
            done();
        }
    });

    // a command's ▶: the same run from the panel – a spinner meanwhile, the result in the toast
    $(document).on('click', '.mk-core-cli-run', function () {
        var button = this;
        var ask = button.getAttribute('data-confirm');

        if (button.classList.contains('is-running')) {
            return;
        }

        (ask ? window.mkCoreConfirm(ask, { ok: 'Uruchom' }) : Promise.resolve(true)).then(function (yes) {
            if (!yes) {
                return;
            }

            var data = new FormData();

            data.set('action', 'mk_core_run');
            data.set('op', button.getAttribute('data-run'));
            data.set('_wpnonce', button.getAttribute('data-nonce'));
            button.classList.add('is-running');

            fetch(window.mkCoreSettings.ajaxUrl, { method: 'POST', body: data, credentials: 'same-origin' })
                .then(function (response) { return response.json(); })
                .then(function (json) {
                    var message = (json && json.data && json.data.message) || window.mkCoreSettings.error;

                    window.mkCoreNotice(message, !(json && json.success));

                    // Raport: the time of the last send
                    if (json && json.success && json.data.sent) {
                        $('.mk-core-report__sent').text(json.data.sent);
                    }
                })
                .catch(function () { window.mkCoreNotice(window.mkCoreSettings.error, true); })
                .finally(function () { button.classList.remove('is-running'); });
        });
    });

    // the reset menu: closed by a click elsewhere or Esc
    $(document).on('click', function (event) {
        $('.mk-core-set__reset-menu[open]').each(function () {
            if (!this.contains(event.target)) {
                this.removeAttribute('open');
            }
        });
    }).on('keydown', function (event) {
        if (event.key === 'Escape') {
            $('.mk-core-set__reset-menu[open]').removeAttr('open');
        }
    });

    forms.on('submit', function (event) {
        var form = this;
        var submitter = event.originalEvent && event.originalEvent.submitter;
        var data = new FormData(form);
        var buttons = $(form).find('[type="submit"]');

        event.preventDefault();

        // the code editors write their text back first
        $.each(editors, function (id, codemirror) { codemirror.save(); data.set(document.getElementById(id).name, codemirror.getValue()); });
        data.set('action', 'mk_core_save_module');

        if (submitter && submitter.name === 'reset') {
            data.set('reset', submitter.value || 'tab');
            $(submitter).closest('details').removeAttr('open');
        }

        $(form).addClass('is-saving');
        buttons.prop('disabled', true);

        fetch(window.mkCoreSettings.ajaxUrl, { method: 'POST', body: data, credentials: 'same-origin' })
            .then(function (response) { return response.json(); })
            .then(function (json) {
                if (!json || !json.success) {
                    throw new Error(json && json.data && json.data.message);
                }

                var module = form.querySelector('[name="tab"]').value;

                // „Całość”: every tab changed – the page again, with the message after it
                if (json.data.all) {
                    $('.mk-core-set__row.is-dirty').removeClass('is-dirty');
                    var url = new URL(window.location.href);
                    url.hash = '';
                    url.searchParams.set('mk-notice', 'reset');
                    window.location.href = url.toString();
                    return;
                }

                $.each(json.data.values, function (key, value) {
                    var field = document.getElementById('mk-' + module + '-' + key);

                    if (!field) {
                        return;
                    }

                    if ($(field).hasClass('mk-core-set__roles')) {
                        $(field).find('input[type="checkbox"]').each(function () {
                            this.checked = (value || []).indexOf(this.value) !== -1;
                        });
                    } else if (field.type === 'checkbox') {
                        field.checked = !!value;
                    } else if ($(field).hasClass('mk-core-color')) {
                        if (value) {
                            $(field).wpColorPicker('color', value);
                        } else {
                            field.value = '';
                            $(field).closest('.wp-picker-container').find('.wp-color-result').css('background-color', '');
                        }
                    } else if (editors[field.id]) {
                        editors[field.id].setValue(value || '');
                        editors[field.id].save();
                    } else {
                        field.value = value === null ? '' : value;
                        $(field).trigger('change');
                    }
                });

                follow();
                // what the server keeps now is the new starting point
                snapshot(form);
                window.mkCoreNotice(json.data.message);
            })
            .catch(function (error) {
                window.mkCoreNotice((error && error.message) || window.mkCoreSettings.error, true);
            })
            .finally(function () {
                $(form).removeClass('is-saving');
                buttons.prop('disabled', false);
                // the colour picker sets its value a moment later
                setTimeout(function () { checkAll(); hexes(); }, 60);
            });
    });
}(jQuery));
