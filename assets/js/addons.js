/* MK Core – Settings → MK Core → Przegląd → Dodatki: a switch saves at once (wp_ajax_mk_core_addons) and its tab and
   "Otwórz" button follow, without a reload; on an error the switch goes back. The form's button stays for no JS. */
(function () {
    var form = document.querySelector('.mk-core-set__addons');

    if (!form || !window.mkCoreAddons) {
        return;
    }

    var config = window.mkCoreAddons;

    form.classList.add('mk-core-set__addons--live');

    function say(text, isError) {
        window.mkCoreNotice(text, isError);
    }

    // the tab up top and the "Otwórz" button of one add-on
    function show(id, on) {
        var tab = document.querySelector('.mk-core-set__tabs [data-mk-addon="' + id + '"]');
        var input = form.querySelector('input[name="addons[]"][value="' + id + '"]');
        var open = input && input.closest('.mk-core-set__addon').querySelector('.mk-core-set__open');

        if (tab) {
            tab.classList.toggle('mk-core-set__tab--off', !on);

            if (on) {
                tab.removeAttribute('aria-disabled');
                tab.removeAttribute('tabindex');
                tab.removeAttribute('title');
            } else {
                tab.setAttribute('aria-disabled', 'true');
                tab.setAttribute('tabindex', '-1');
                tab.setAttribute('title', config.offTitle);
            }
        }

        if (open) {
            open.hidden = !on;
        }
    }

    form.addEventListener('change', function (event) {
        var input = event.target;

        if (input.name !== 'addons[]') {
            return;
        }

        var data = new FormData();

        data.append('action', 'mk_core_addons');
        data.append('_wpnonce', form.querySelector('[name="_wpnonce"]').value);
        form.querySelectorAll('input[name="addons[]"]:checked').forEach(function (box) {
            data.append('addons[]', box.value);
        });

        input.disabled = true;

        fetch(config.ajaxUrl, { method: 'POST', body: data, credentials: 'same-origin' })
            .then(function (response) { return response.json(); })
            .then(function (json) {
                if (!json || !json.success) {
                    throw new Error(json && json.data && json.data.message);
                }

                form.querySelectorAll('input[name="addons[]"]').forEach(function (box) {
                    var on = json.data.enabled.indexOf(box.value) !== -1;

                    box.checked = on;
                    show(box.value, on);
                });

                say(config.saved);
            })
            .catch(function (error) {
                input.checked = !input.checked;
                say((error && error.message) || config.error, true);
            })
            .finally(function () {
                input.disabled = false;
                input.focus();
            });
    });

    // a locked tab can't be followed – also by keyboard or a stray click
    document.addEventListener('click', function (event) {
        var tab = event.target.closest && event.target.closest('.mk-core-set__tab--off');

        if (tab) {
            event.preventDefault();
        }
    });
})();
