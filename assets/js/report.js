/* MK Core – Settings → MK Core → Raport: „Wyślij teraz” – the report goes to the projects list without a reload; the
   „Ostatnio wysłany” line follows. */
(function () {
    var card = document.querySelector('.mk-core-report__send');

    if (!card || !window.mkCoreReport) {
        return;
    }

    var button = card.querySelector('.mk-core-report__now');

    button.addEventListener('click', function () {
        var data = new FormData();

        data.append('action', 'mk_core_report_send');
        data.append('_wpnonce', card.getAttribute('data-nonce'));
        button.disabled = true;

        fetch(window.mkCoreReport.ajaxUrl, { method: 'POST', body: data, credentials: 'same-origin' })
            .then(function (response) { return response.json(); })
            .then(function (json) {
                if (!json || !json.success) {
                    throw new Error(json && json.data && json.data.message);
                }

                card.querySelector('.mk-core-report__sent').textContent = json.data.sent;
                window.mkCoreNotice(json.data.message);
            })
            .catch(function (error) {
                window.mkCoreNotice((error && error.message) || window.mkCoreReport.error, true);
            })
            .finally(function () {
                button.disabled = false;
            });
    });
})();
