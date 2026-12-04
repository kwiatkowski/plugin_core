/* _Core – Settings → _Core → Raport: „Wyślij teraz” – the report goes to the projects list without a reload; the
   „Ostatnio wysłany” line follows. */
(function () {
    var card = document.querySelector('.core-report__send');

    if (!card || !window.coreReport) {
        return;
    }

    var button = card.querySelector('.core-report__now');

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
