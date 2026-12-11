/* _Core – „Pulpit”: the columns and the tiles' order chosen in this browser (localStorage – the tablet its own, the
   computer its own). „Auto” – the page's own layout by the screen's width (assets/css/dashboard.css); 2, 3, 4 – that many
   columns, the tiles in them as arranged: „Ułóż kafle” – arrows on each tile (also by touch), or dragged by the header
   with the mouse. Each number of columns keeps its own arrangement. Under 960 px always one column. */
(function () {
    var grid = document.querySelector('.core-desk__grid');
    var bar = document.querySelector('.core-desk__layout');

    if (!grid || !bar) {
        return;
    }

    var KEY = 'coreDeskLayout';
    var tiles = Array.prototype.slice.call(grid.querySelectorAll(':scope > .core-desk__tile'));
    var ids = tiles.map(function (tile) { return tile.id; });
    var byId = {};

    tiles.forEach(function (tile) { byId[tile.id] = tile; });

    // as the page lays them out itself – the start of an arrangement not made yet
    var DEFAULTS = {
        2: [['core_dashboard', 'core_errors'], ['core_login_attempts', 'core_mails', 'core_history']],
        3: [['core_dashboard', 'core_errors'], ['core_login_attempts', 'core_mails'], ['core_history']],
        4: [['core_dashboard'], ['core_errors'], ['core_login_attempts', 'core_mails'], ['core_history']]
    };

    function load() {
        try {
            var saved = JSON.parse(window.localStorage.getItem(KEY) || '{}');

            return saved && typeof saved === 'object' ? saved : {};
        } catch (e) {
            return {};
        }
    }

    function save() {
        try {
            window.localStorage.setItem(KEY, JSON.stringify(state));
        } catch (e) {
            // private mode – the choice lasts until the page is left
        }
    }

    var state = load();

    state.columns = state.columns && typeof state.columns === 'object' ? state.columns : {};
    state.cols = [2, 3, 4].indexOf(state.cols) !== -1 ? state.cols : 0;

    // the arrangement for n columns: the saved one (or the default), only the tiles on this page, the new ones added
    // to the shortest column
    function arrangement(n) {
        var base = state.columns[n] || DEFAULTS[n];
        var used = {};
        var columns = [];

        for (var i = 0; i < n; i++) {
            columns.push((base[i] || []).filter(function (id) {
                if (byId[id] && !used[id]) {
                    used[id] = true;

                    return true;
                }

                return false;
            }));
        }

        ids.forEach(function (id) {
            if (!used[id]) {
                columns.reduce(function (a, b) { return b.length < a.length ? b : a; }).push(id);
            }
        });

        return columns;
    }

    // what is on the screen now, column by column
    function current() {
        return Array.prototype.map.call(grid.querySelectorAll('.core-desk__col'), function (column) {
            return Array.prototype.map.call(column.querySelectorAll(':scope > .core-desk__tile'), function (tile) { return tile.id; });
        });
    }

    function render() {
        var n = state.cols;

        // the tiles back on the grid, the columns away
        ids.forEach(function (id) { grid.appendChild(byId[id]); });
        Array.prototype.forEach.call(grid.querySelectorAll('.core-desk__col'), function (column) { column.remove(); });

        grid.classList.toggle('is-custom', !!n);

        if (n) {
            arrangement(n).forEach(function (column) {
                var node = document.createElement('div');

                node.className = 'core-desk__col';
                column.forEach(function (id) { node.appendChild(byId[id]); });
                grid.appendChild(node);
            });
        }

        Array.prototype.forEach.call(bar.querySelectorAll('[data-core-cols]'), function (chip) {
            var on = parseInt(chip.getAttribute('data-core-cols'), 10) === n;

            chip.classList.toggle('is-on', on);
            chip.setAttribute('aria-pressed', on ? 'true' : 'false');
        });

        arrange(arranging);
    }

    // „Ułóż kafle”: the arrows and the dragging on; „Auto” – first the columns the screen has now
    var arranging = false;
    var toggle = bar.querySelector('[data-core-arrange]');

    function arrange(on) {
        arranging = on && !!state.cols;
        grid.classList.toggle('is-arranging', arranging);
        toggle.classList.toggle('is-on', arranging);
        toggle.setAttribute('aria-pressed', arranging ? 'true' : 'false');
        toggle.querySelector('.core-desk__arrange-name').textContent = arranging ? toggle.getAttribute('data-done') : toggle.getAttribute('data-label');
        tiles.forEach(function (tile) {
            tile.querySelector('.postbox-header').draggable = arranging;
        });
    }

    function remember() {
        state.columns[state.cols] = current();
        save();
    }

    bar.addEventListener('click', function (event) {
        var chip = event.target.closest('[data-core-cols]');

        if (chip) {
            state.cols = parseInt(chip.getAttribute('data-core-cols'), 10) || 0;
            save();
            render();

            return;
        }

        if (event.target.closest('[data-core-arrange]')) {
            if (!state.cols) {
                state.cols = window.innerWidth >= 1800 ? 4 : (window.innerWidth >= 1500 ? 3 : 2);
                save();
                render();
            }

            arrange(!arranging);

            return;
        }

        if (event.target.closest('[data-core-reset]')) {
            delete state.columns[state.cols];
            save();
            render();
        }
    });

    // the arrows in each tile's header
    tiles.forEach(function (tile) {
        var actions = tile.querySelector('.core-desk__move');

        if (!actions) {
            return;
        }

        actions.addEventListener('click', function (event) {
            var button = event.target.closest('[data-core-move]');

            if (!button) {
                return;
            }

            var columns = current();
            var col = columns.findIndex(function (column) { return column.indexOf(tile.id) !== -1; });
            var row = columns[col].indexOf(tile.id);
            var way = button.getAttribute('data-core-move');

            columns[col].splice(row, 1);

            if (way === 'up') {
                columns[col].splice(Math.max(0, row - 1), 0, tile.id);
            } else if (way === 'down') {
                columns[col].splice(Math.min(columns[col].length, row + 1), 0, tile.id);
            } else {
                var to = Math.min(columns.length - 1, Math.max(0, col + (way === 'left' ? -1 : 1)));

                columns[to].splice(Math.min(columns[to].length, row), 0, tile.id);
            }

            state.columns[state.cols] = columns;
            save();
            render();

            var moved = byId[tile.id].querySelector('[data-core-move="' + way + '"]');

            if (moved) {
                moved.focus();
            }
        });
    });

    // the mouse: a tile dragged by its header into a column, before the tile under the pointer
    var dragged = null;

    grid.addEventListener('dragstart', function (event) {
        var tile = arranging && event.target.closest ? event.target.closest('.core-desk__tile') : null;

        if (!tile) {
            return;
        }

        dragged = tile;
        tile.classList.add('is-dragged');
        event.dataTransfer.effectAllowed = 'move';
        event.dataTransfer.setData('text/plain', tile.id);
    });

    grid.addEventListener('dragover', function (event) {
        var column = dragged ? event.target.closest('.core-desk__col') : null;

        if (!column) {
            return;
        }

        event.preventDefault();

        var after = Array.prototype.find.call(column.querySelectorAll(':scope > .core-desk__tile:not(.is-dragged)'), function (tile) {
            var box = tile.getBoundingClientRect();

            return event.clientY < box.top + box.height / 2;
        });

        if (after) {
            column.insertBefore(dragged, after);
        } else {
            column.appendChild(dragged);
        }
    });

    grid.addEventListener('dragend', function () {
        if (dragged) {
            dragged.classList.remove('is-dragged');
            dragged = null;
            remember();
        }
    });

    render();
    bar.hidden = false;
})();
