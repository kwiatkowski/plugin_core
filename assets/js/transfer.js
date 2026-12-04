/* MK Core – Settings → MK Core → „Synchronizacja” (views/settings-transfer.php): copy the settings as a code, paste a code
   from another environment or project, send the settings to other environments, take them from one. A paste or a pull
   changes this page's values – it reloads with a toast; a copy or a send – only a toast. The scope is chosen up top:
   Całość, or the tab shown when it has settings (the default there – assets/js/tabs.js tells which tab). */
(function () {
    var menu = document.querySelector('.mk-core-transfer');

    if (!menu || !window.mkCoreTransfer) {
        return;
    }

    var config = window.mkCoreTransfer;
    var paste = menu.querySelector('.mk-core-transfer__paste');
    // the paste field by its id – the exported code's field has the same class (and comes first)
    var code = document.getElementById('mk-core-transfer-code');
    var pasteToggle = menu.querySelector('[data-op="paste"]');
    var copied = menu.querySelector('.mk-core-transfer__copied');
    var copiedCode = copied.querySelector('textarea');
    var copyToggle = menu.querySelector('[data-op="export"]');
    var copyIcon = menu.querySelector('.mk-core-transfer__copy .dashicons');
    var done = copied.querySelector('.mk-core-transfer__done');

    // the copied code under „Kopiuj kod” – one field open at a time
    function showCopied(text) {
        copied.hidden = text === null;
        copyToggle.setAttribute('aria-expanded', text === null ? 'false' : 'true');
        copiedCode.value = text || '';
        done.hidden = true;
        copyIcon.className = 'dashicons dashicons-admin-page';

        if (text !== null) {
            showPaste(false);
        }
    }

    function showPaste(on) {
        if (on) {
            showCopied(null);
        }

        paste.hidden = !on;
        pasteToggle.setAttribute('aria-expanded', on ? 'true' : 'false');

        if (on) {
            code.focus();
        } else {
            code.value = '';
        }
    }

    function close() {
        menu.open = false;
        showPaste(false);
        showCopied(null);
    }

    // the scope: Całość or the tab's – its line under the options says what it moves
    var tabOption = menu.querySelector('[data-tab-scope]');
    var tabRadio = tabOption.querySelector('input');
    var allRadio = menu.querySelector('input[name="mk-core-transfer-scope"][value="all"]');
    var tabName = '';

    function setScope(scope) {
        var all = scope === 'all';

        (all ? allRadio : tabRadio).checked = true;
        menu.setAttribute('data-scope', scope);
        menu.querySelector('.mk-core-transfer__scope').textContent = all ? menu.getAttribute('data-all-name') : tabName;
        showCopied(null);
    }

    tabName = menu.querySelector('.mk-core-transfer__scope').textContent;

    menu.addEventListener('change', function (event) {
        if (event.target.name === 'mk-core-transfer-scope') {
            setScope(event.target.value);
        }
    });

    // another tab: its scope offered (and chosen), or only Całość – Przegląd, a tab without settings
    document.addEventListener('mk-core:tab', function (event) {
        var scope = event.detail.scope;
        var own = scope !== '' && scope !== 'all';

        close();
        tabOption.hidden = !own;

        if (own) {
            tabRadio.value = scope;
            tabOption.querySelector('.mk-core-transfer__scope-label').textContent = event.detail.scopeLabel;
            tabName = event.detail.scopeName;
        }

        setScope(own ? scope : 'all');
    });

    function post(fields) {
        var data = new FormData();

        data.append('_wpnonce', menu.getAttribute('data-nonce'));
        data.append('scope', menu.getAttribute('data-scope'));
        Object.keys(fields).forEach(function (key) {
            data.append(key, fields[key]);
        });

        menu.classList.add('is-busy');

        return fetch(config.ajaxUrl, { method: 'POST', body: data, credentials: 'same-origin' })
            .then(function (response) { return response.json(); })
            .then(function (json) {
                if (!json || !json.success) {
                    throw new Error(json && json.data && json.data.message);
                }

                return json.data;
            })
            .finally(function () { menu.classList.remove('is-busy'); });
    }

    function fail(error) {
        window.mkCoreNotice((error && error.message) || config.error, true);
    }

    // the page again, with the message the server shows as a toast
    function reload() {
        var url = new URL(window.location.href);

        url.searchParams.set('mk-notice', 'imported');
        url.hash = '';
        window.location.href = url.toString();
    }

    // the clipboard API needs https or localhost – otherwise the old way, through a selected field
    function copy(text) {
        if (navigator.clipboard && window.isSecureContext) {
            return navigator.clipboard.writeText(text);
        }

        return new Promise(function (resolve, reject) {
            var field = document.createElement('textarea');

            field.value = text;
            field.setAttribute('readonly', '');
            field.style.position = 'fixed';
            field.style.opacity = '0';
            document.body.appendChild(field);
            field.select();

            var ok = document.execCommand('copy');

            document.body.removeChild(field);
            (ok ? resolve : reject)(new Error(config.copyError));
        });
    }

    menu.addEventListener('click', function (event) {
        var item = event.target.closest('[data-op]');

        if (!item) {
            return;
        }

        var op = item.getAttribute('data-op');
        var env = item.getAttribute('data-env') || '';
        var names = env.split(',').map(function (name) { return config.envs[name] || name; }).join(', ');

        if (op === 'paste') {
            showPaste(paste.hidden);
            return;
        }

        // Anuluj: the field closed and emptied, the focus back on „Importuj…”
        if (op === 'cancel') {
            showPaste(false);
            pasteToggle.focus();
            return;
        }

        if (op === 'copy') {
            // the icon in the code's corner: now it goes to the clipboard
            copy(copiedCode.value)
                .then(function () {
                    done.hidden = false;
                    copyIcon.className = 'dashicons dashicons-yes';
                    copiedCode.select();
                })
                .catch(fail);
            return;
        }

        if (op === 'export') {
            // the code shown in the menu – copied only with the icon
            if (!copied.hidden) {
                showCopied(null);
                return;
            }

            post({ action: 'mk_core_code' })
                .then(function (data) { showCopied(data.code); })
                .catch(fail);
            return;
        }

        if (op === 'load') {
            if (!code.value.trim()) {
                code.focus();
                return;
            }

            window.mkCoreConfirm(config.confirmImport, { ok: config.okImport }).then(function (yes) {
                if (yes) {
                    post({ action: 'mk_core_import', payload: code.value.trim() }).then(reload).catch(fail);
                }
            });
            return;
        }

        window.mkCoreConfirm((op === 'push' ? config.confirmPush : config.confirmPull).replace('%s', names), { ok: op === 'push' ? config.okPush : config.okPull }).then(function (yes) {
            if (!yes) {
                return;
            }

            close();

            if (op === 'push') {
                post({ action: 'mk_core_push', envs: env })
                    .then(function (data) { window.mkCoreNotice(data.message, !data.ok); })
                    .catch(fail);
            } else {
                post({ action: 'mk_core_pull', env: env }).then(reload).catch(fail);
            }
        });
    });

    // Ctrl+Enter in the code field = Wczytaj
    code.addEventListener('keydown', function (event) {
        if (event.key === 'Enter' && (event.ctrlKey || event.metaKey)) {
            event.preventDefault();
            menu.querySelector('[data-op="load"]').click();
        }
    });

    // a click elsewhere or Esc closes the menu
    document.addEventListener('click', function (event) {
        if (menu.open && !menu.contains(event.target)) {
            close();
        }
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && menu.open) {
            close();
            menu.querySelector('summary').focus();
        }
    });
})();
