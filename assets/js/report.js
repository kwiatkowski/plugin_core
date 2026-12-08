/* _Core – Settings → _Core → Raport: „Wyślij teraz” – the report goes to the projects list without a reload; the
   „Ostatnio wysłany” line follows. */
// Formularze: Dziś / 7 dni / 30 dni / Wszystkie in our dropdown – each count holds its values (no reload)
(function () {
    var menu = document.querySelector('.core-report__range');

    if (!menu) {
        return;
    }

    var toggle = menu.querySelector('.core-dropdown__toggle');
    var list = menu.querySelector('.core-dropdown__list');

    var open = function (on) {
        list.hidden = !on;
        menu.classList.toggle('is-open', on);
        toggle.setAttribute('aria-expanded', on ? 'true' : 'false');
    };

    var show = function (range) {
        menu.querySelectorAll('.core-dropdown__item').forEach(function (item) {
            var on = item.getAttribute('data-core-range') === range;

            item.classList.toggle('is-on', on);
            item.setAttribute('aria-selected', on ? 'true' : 'false');

            if (on) {
                toggle.querySelector('.core-dropdown__name').textContent = item.querySelector('.core-dropdown__name').textContent;
                toggle.querySelector('.core-filterbar__count').textContent = item.querySelector('b').textContent;
                toggle.querySelector('.dashicons').className = item.querySelector('.dashicons').className;
            }
        });

        menu.classList.toggle('is-chosen', range !== 'all');

        document.querySelectorAll('.core-report__count').forEach(function (count) {
            var value = count.getAttribute('data-range-' + range) || '0';

            count.textContent = value;
            count.toggleAttribute('data-zero', value === '0');
        });
    };

    document.addEventListener('click', function (event) {
        var item = event.target.closest('.core-report__range .core-dropdown__item');

        if (item) {
            show(item.getAttribute('data-core-range'));
            open(false);
            toggle.focus();
        } else if (event.target.closest('.core-report__range .core-dropdown__toggle')) {
            open(list.hidden);
        } else if (!menu.contains(event.target)) {
            open(false);
        }
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && !list.hidden) {
            open(false);
            toggle.focus();
        }
    });

    show('all');
})();

(function () {
    var card = document.querySelector('.core-report__send');

    if (!card || !window.coreReport) {
        return;
    }

    var button = card.querySelector('.core-report__now');

    if (!button) {
        return;
    }

    button.addEventListener('click', function () {
        var data = new FormData();

        data.append('action', 'core_report_send');
        data.append('_wpnonce', card.getAttribute('data-nonce'));
        button.disabled = true;

        fetch(window.coreReport.ajaxUrl, { method: 'POST', body: data, credentials: 'same-origin' })
            .then(function (response) { return response.json(); })
            .then(function (json) {
                if (!json || !json.success) {
                    throw new Error(json && json.data && json.data.message);
                }

                card.querySelector('.core-report__sent').textContent = json.data.sent;
                window.coreNotice(json.data.message);
            })
            .catch(function (error) {
                window.coreNotice((error && error.message) || window.coreReport.error, true);
            })
            .finally(function () {
                button.disabled = false;
            });
    });
})();
