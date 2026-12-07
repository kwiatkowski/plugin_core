/* _Core – Settings → _Core: a message as a toast on the right, over the page (nothing below it moves).
   window.coreNotice(text, isError) – the add-ons' switches and the modules' forms use it. */
(function () {
    window.coreNotice = function (text, isError) {
        var toast = document.querySelector('.core-toast');

        if (!toast) {
            toast = document.createElement('div');
            toast.className = 'core-toast';
            toast.setAttribute('role', 'status');
            document.body.appendChild(toast);
        }

        toast.textContent = text;
        toast.classList.toggle('core-toast--error', !!isError);

        // the animation again from the start
        toast.classList.remove('is-shown');
        void toast.offsetWidth;
        toast.classList.add('is-shown');
    };
})();

/* _Core – a question in the plugin's own dialog instead of the browser's confirm():
   window.coreConfirm(text, {ok: 'Wczytaj', danger: false}) → Promise<boolean>. Esc / Anuluj / a click beside it – no,
   Enter / the button – yes. A submit button with data-confirm="…" asks before its form is sent.
   More (the environment menu's sync): body – an element under the question (options, later the progress); hold – on
   „yes” the dialog stays, without buttons and closing, and the promise gives {body, text(t), done(label)}: done() shows one
   button, the dialog goes on its click (or Esc) – its promise resolves then. holding – the same at once, without asking
   (a sync already running). Styles: assets/css/dialog.css. */
(function () {
    var dialog;

    function build() {
        dialog = document.createElement('div');
        dialog.className = 'core-dialog';
        dialog.hidden = true;
        dialog.innerHTML = '<div class="core-dialog__box" role="alertdialog" aria-modal="true" aria-labelledby="core-dialog-text">'
            + '<p class="core-dialog__text" id="core-dialog-text"></p>'
            + '<div class="core-dialog__body" hidden></div>'
            + '<div class="core-dialog__actions">'
            + '<button type="button" class="core-dialog__cancel">Anuluj</button>'
            + '<button type="button" class="core-dialog__ok"></button>'
            + '</div></div>';
        document.body.appendChild(dialog);
    }

    window.coreConfirm = function (text, options) {
        options = options || {};

        if (!dialog) {
            build();
        }

        var ok = dialog.querySelector('.core-dialog__ok');
        var cancel = dialog.querySelector('.core-dialog__cancel');
        var body = dialog.querySelector('.core-dialog__body');
        var back = document.activeElement;

        dialog.querySelector('.core-dialog__text').textContent = text;
        body.innerHTML = '';
        body.hidden = !options.body;

        if (options.body) {
            body.appendChild(options.body);
        }

        ok.textContent = options.ok || 'OK';
        ok.classList.toggle('core-dialog__ok--danger', !!options.danger);
        ok.hidden = cancel.hidden = false;
        ok.disabled = false;
        dialog.hidden = false;
        // the next frame – the fade in starts from hidden
        requestAnimationFrame(function () { dialog.classList.add('is-open'); });
        ok.focus();

        return new Promise(function (resolve) {
            // ask → hold (no buttons, no closing: the caller's progress) → done (one button, closes)
            var phase = 'ask';
            var finished = null;

            function close(answer) {
                dialog.classList.remove('is-open');
                dialog.hidden = true;
                document.removeEventListener('keydown', keys, true);
                dialog.removeEventListener('click', clicks);

                if (back && back.focus) {
                    back.focus();
                }

                if (phase === 'done') {
                    finished();
                } else {
                    resolve(answer);
                }
            }

            function hold() {
                phase = 'hold';
                ok.hidden = cancel.hidden = true;
                resolve({
                    body: body,
                    text: function (value) { dialog.querySelector('.core-dialog__text').textContent = value; },
                    done: function (label) {
                        phase = 'done';
                        ok.textContent = label || 'OK';
                        ok.classList.remove('core-dialog__ok--danger');
                        ok.hidden = false;
                        ok.focus();

                        return new Promise(function (next) { finished = next; });
                    },
                });
            }

            function keys(event) {
                if (phase === 'hold') {
                    if (event.key === 'Escape' || event.key === 'Tab') {
                        event.preventDefault();
                    }

                    return;
                }

                if (event.key === 'Escape') {
                    event.preventDefault();
                    close(false);
                } else if (event.key === 'Tab') {
                    // the focus stays in the dialog: its buttons and fields
                    var all = Array.prototype.filter.call(dialog.querySelectorAll('button, input, select, textarea, a[href]'), function (node) {
                        return !node.hidden && !node.disabled && node.offsetParent !== null;
                    });
                    var at = all.indexOf(document.activeElement);

                    event.preventDefault();

                    if (all.length) {
                        all[(at + (event.shiftKey ? all.length - 1 : 1)) % all.length].focus();
                    }
                }
            }

            function clicks(event) {
                if (phase === 'hold') {
                    return;
                }

                if (event.target === ok) {
                    if (phase === 'ask' && options.hold) {
                        hold();
                    } else {
                        close(true);
                    }
                } else if (phase === 'ask' && (event.target === cancel || event.target === dialog)) {
                    close(false);
                } else if (phase === 'done' && event.target === dialog) {
                    close(true);
                }
            }

            if (options.holding) {
                hold();
            }

            document.addEventListener('keydown', keys, true);
            dialog.addEventListener('click', clicks);
        });
    };

    // <button type="submit" data-confirm="…" data-confirm-ok="…">: asked first, then the form goes with this button
    document.addEventListener('click', function (event) {
        var button = event.target.closest && event.target.closest('[data-confirm]');

        if (!button || button.form === null || button.hasAttribute('data-confirmed')) {
            return;
        }

        event.preventDefault();

        window.coreConfirm(button.getAttribute('data-confirm'), {
            ok: button.getAttribute('data-confirm-ok') || '',
            danger: button.hasAttribute('data-confirm-danger'),
        }).then(function (yes) {
            if (!yes) {
                return;
            }

            button.setAttribute('data-confirmed', '');

            if (button.form.requestSubmit) {
                button.form.requestSubmit(button);
            } else {
                button.click();
            }

            button.removeAttribute('data-confirmed');
        });
    }, true);
})();
