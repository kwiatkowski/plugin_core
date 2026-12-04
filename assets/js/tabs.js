/* MK Core – Settings → MK Core: the tabs without a reload. Every tab's content is on the page already
   (.mk-core-set__panel[data-mk-panel]); a click shows its panel, moves the white indicator over to the tab (it slides),
   and puts the tab's address in the bar – Back / Forward work. A tab without a panel (an add-on switched on a moment
   ago – its code wasn't loaded yet) opens the normal way; a tab that is off can't be opened.
   Fires `mk-core:tab` on document ({id, scope, scopeName, scopeLabel}) – the „Synchronizacja” menu follows it. */
(function () {
    var nav = document.querySelector('.mk-core-set__tabs');

    if (!nav) {
        return;
    }

    var indicator = document.createElement('span');

    indicator.className = 'mk-core-set__tabs-indicator is-instant';
    indicator.setAttribute('aria-hidden', 'true');
    nav.insertBefore(indicator, nav.firstChild);
    nav.classList.add('mk-core-set__tabs--js');

    function tabs() {
        return Array.prototype.slice.call(nav.querySelectorAll('[data-mk-tab]'));
    }

    function panel(id) {
        return document.querySelector('.mk-core-set__panel[data-mk-panel="' + id + '"]');
    }

    // the indicator under the active tab; instant – no slide (the first paint, a resize)
    function place(instant) {
        var active = nav.querySelector('.nav-tab-active');

        indicator.classList.toggle('is-instant', !!instant);

        if (!active) {
            indicator.style.opacity = '0';
            return;
        }

        indicator.style.opacity = '1';
        indicator.style.width = active.offsetWidth + 'px';
        indicator.style.height = active.offsetHeight + 'px';
        indicator.style.transform = 'translate(' + active.offsetLeft + 'px, ' + active.offsetTop + 'px)';

        if (instant) {
            // back to sliding after this frame
            void indicator.offsetWidth;
            indicator.classList.remove('is-instant');
        }
    }

    function activate(id, push) {
        var target = panel(id);
        var link = nav.querySelector('[data-mk-tab="' + id + '"]');

        if (!target || !link) {
            return false;
        }

        tabs().forEach(function (tab) {
            var on = tab === link;

            tab.classList.toggle('nav-tab-active', on);

            if (on) {
                tab.setAttribute('aria-current', 'page');
            } else {
                tab.removeAttribute('aria-current');
            }
        });

        document.querySelectorAll('.mk-core-set__panel').forEach(function (other) {
            var on = other === target;

            if (on && other.hidden) {
                other.classList.remove('is-entering');
                void other.offsetWidth;
                other.classList.add('is-entering');
            }

            other.hidden = !on;
        });

        place(false);

        if (push) {
            // the address – an error here (e.g. another origin) must not undo the switch
            try {
                history.pushState({ mkTab: id }, '', link.href);
            } catch (error) {
                // the tab is shown anyway
            }
        }

        document.dispatchEvent(new CustomEvent('mk-core:tab', {
            detail: { id: id, scope: target.getAttribute('data-scope') || '', scopeName: target.getAttribute('data-scope-name') || '', scopeLabel: target.getAttribute('data-scope-label') || '' }
        }));

        return true;
    }

    nav.addEventListener('click', function (event) {
        var link = event.target.closest('[data-mk-tab]');

        if (!link || event.metaKey || event.ctrlKey || event.shiftKey || event.button !== 0) {
            return;
        }

        if (link.classList.contains('mk-core-set__tab--off')) {
            event.preventDefault();
            return;
        }

        if (link.classList.contains('nav-tab-active')) {
            event.preventDefault();
            return;
        }

        // a tab with its content here: no navigation – stopped before anything else can fail
        if (panel(link.getAttribute('data-mk-tab'))) {
            event.preventDefault();
            activate(link.getAttribute('data-mk-tab'), true);
        }
    });

    // Back / Forward: the tab from the address
    window.addEventListener('popstate', function () {
        // no tab in the address – the first one (Przegląd)
        var first = nav.querySelector('[data-mk-tab]');
        var id = new URL(window.location.href).searchParams.get('tab') || (first ? first.getAttribute('data-mk-tab') : 'overview');

        if (!activate(id, false)) {
            window.location.reload();
        }
    });

    window.addEventListener('resize', function () { place(true); });

    // the fonts may change the tabs' width after the first paint
    place(true);

    if (document.fonts && document.fonts.ready) {
        document.fonts.ready.then(function () { place(true); });
    }
})();
