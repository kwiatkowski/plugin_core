/* MK Core – Settings → MK Core: a message as a toast on the right, over the page (nothing below it moves).
   window.mkCoreNotice(text, isError) – the add-ons' switches and the modules' forms use it. */
(function () {
    window.mkCoreNotice = function (text, isError) {
        var toast = document.querySelector('.mk-core-toast');

        if (!toast) {
            toast = document.createElement('div');
            toast.className = 'mk-core-toast';
            toast.setAttribute('role', 'status');
            document.body.appendChild(toast);
        }

        toast.textContent = text;
        toast.classList.toggle('mk-core-toast--error', !!isError);

        // the animation again from the start
        toast.classList.remove('is-shown');
        void toast.offsetWidth;
        toast.classList.add('is-shown');
    };
})();

/* MK Core – a question in the plugin's own dialog instead of the browser's confirm():
   window.mkCoreConfirm(text, {ok: 'Wczytaj', danger: false}) → Promise<boolean>. Esc / Anuluj / a click beside it – no,
   Enter / the button – yes. A submit button with data-confirm="…" asks before its form is sent. */
(function () {
    var dialog;

    function build() {
        dialog = document.createElement('div');
        dialog.className = 'mk-core-dialog';
        dialog.hidden = true;
        dialog.innerHTML = '<div class="mk-core-dialog__box" role="alertdialog" aria-modal="true" aria-labelledby="mk-core-dialog-text">'
            + '<p class="mk-core-dialog__text" id="mk-core-dialog-text"></p>'
            + '<div class="mk-core-dialog__actions">'
            + '<button type="button" class="mk-core-dialog__cancel">Anuluj</button>'
            + '<button type="button" class="mk-core-dialog__ok"></button>'
            + '</div></div>';
        document.body.appendChild(dialog);
    }

    window.mkCoreConfirm = function (text, options) {
        options = options || {};

        if (!dialog) {
            build();
        }

        var ok = dialog.querySelector('.mk-core-dialog__ok');
        var cancel = dialog.querySelector('.mk-core-dialog__cancel');
        var back = document.activeElement;

        dialog.querySelector('.mk-core-dialog__text').textContent = text;
        ok.textContent = options.ok || 'OK';
        ok.classList.toggle('mk-core-dialog__ok--danger', !!options.danger);
        dialog.hidden = false;
        // the next frame – the fade in starts from hidden
        requestAnimationFrame(function () { dialog.classList.add('is-open'); });
        ok.focus();

        return new Promise(function (resolve) {
            function close(answer) {
                dialog.classList.remove('is-open');
                dialog.hidden = true;
                document.removeEventListener('keydown', keys, true);
                dialog.removeEventListener('click', clicks);

                if (back && back.focus) {
                    back.focus();
                }

                resolve(answer);
            }

            function keys(event) {
                if (event.key === 'Escape') {
                    event.preventDefault();
                    close(false);
                } else if (event.key === 'Tab') {
                    // the focus stays in the dialog: two buttons
                    event.preventDefault();
                    (document.activeElement === ok ? cancel : ok).focus();
                }
            }

            function clicks(event) {
                if (event.target === ok) {
                    close(true);
                } else if (event.target === cancel || event.target === dialog) {
                    close(false);
                }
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

        window.mkCoreConfirm(button.getAttribute('data-confirm'), {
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
