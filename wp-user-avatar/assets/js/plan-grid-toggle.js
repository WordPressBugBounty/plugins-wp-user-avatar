/**
 * The pricing table's Monthly/Yearly toggle ([profilepress-plans toggle="true"]).
 *
 * Without this script the toggle stays hidden and every plan shows. With it, the toggle shows and the table shows the
 * plans billed in the chosen period, plus the plans billed otherwise (free, one-time and the like) under both. Group
 * cards show only their options for the chosen period, and hide when none is left. The chosen period is kept in the
 * ?billing= query string, so a shared link and the back button keep it.
 */
(function () {
    'use strict';

    var PARAM = 'billing';

    function periodFromUrl(buttons) {
        var value = new URLSearchParams(window.location.search).get(PARAM);

        for (var i = 0; i < buttons.length; i++) {
            if (buttons[i].value === value) return value;
        }

        return '';
    }

    function rememberInUrl(period) {
        // inside the block editor's preview frame the address belongs to the editor, so it's left alone.
        if (!window.history || !window.history.pushState || window.self !== window.top) return;

        var url = new URL(window.location.href);
        url.searchParams.set(PARAM, period);

        window.history.pushState(window.history.state, '', url.toString());
    }

    function init(grid) {
        var toggle = grid.querySelector('.ppress-plan-grid__toggle');

        if (!toggle || grid.hasAttribute('data-ppress-billing-shown')) return;

        var buttons = toggle.querySelectorAll('.ppress-plan-grid__toggle-button');
        var status  = grid.querySelector('.ppress-plan-grid__status');
        var message = toggle.getAttribute('data-ppress-announce') || '%s';
        var groups  = grid.querySelectorAll('.ppress-plan-grid__card.is-group');

        function filterGroup(card, period) {
            var options = card.querySelectorAll('.ppress-plan-grid__option');
            var visible = [];

            for (var i = 0; i < options.length; i++) {
                var billing = options[i].getAttribute('data-ppress-billing');

                if (!billing || billing === period) visible.push(options[i]);
            }

            if (!visible.length) {
                card.classList.add('is-billing-empty');
                return;
            }

            card.classList.remove('is-billing-empty');

            // a radio hidden by the filter would still be submitted, so the first visible option takes its place.
            var checked = card.querySelector('input[type="radio"]:checked');

            if (checked && checked.parentNode.classList.contains('ppress-plan-grid__option') && visible.indexOf(checked.parentNode) === -1) {
                checked.checked = false;
                visible[0].querySelector('input[type="radio"]').checked = true;
            }
        }

        function show(period, announce) {
            grid.setAttribute('data-ppress-billing-shown', period);

            var label = '';

            for (var i = 0; i < buttons.length; i++) {
                var pressed = buttons[i].value === period;

                buttons[i].setAttribute('aria-pressed', pressed ? 'true' : 'false');
                buttons[i].setAttribute('tabindex', pressed ? '0' : '-1');

                if (pressed) label = buttons[i].textContent.trim();
            }

            for (var j = 0; j < groups.length; j++) {
                filterGroup(groups[j], period);
            }

            // announced only when the visitor switches, not on load.
            if (announce && status) status.textContent = message.replace('%s', label);
        }

        function periodIndex(period) {
            for (var i = 0; i < buttons.length; i++) {
                if (buttons[i].value === period) return i;
            }

            return 0;
        }

        for (var i = 0; i < buttons.length; i++) {
            buttons[i].addEventListener('click', function () {
                show(this.value, true);
                rememberInUrl(this.value);
            });

            buttons[i].addEventListener('keydown', function (event) {
                var index = periodIndex(this.value);
                var next;

                if (event.key === 'ArrowRight' || event.key === 'ArrowDown') {
                    next = (index + 1) % buttons.length;
                } else if (event.key === 'ArrowLeft' || event.key === 'ArrowUp') {
                    next = (index - 1 + buttons.length) % buttons.length;
                } else if (event.key === 'Home') {
                    next = 0;
                } else if (event.key === 'End') {
                    next = buttons.length - 1;
                } else {
                    return;
                }

                event.preventDefault();
                buttons[next].focus();
                buttons[next].click();
            });
        }

        // back and forward move between the periods the visitor chose.
        window.addEventListener('popstate', function () {
            show(periodFromUrl(buttons) || buttons[0].value, false);
        });

        var pressed = toggle.querySelector('[aria-pressed="true"]');

        show(periodFromUrl(buttons) || (pressed ? pressed.value : buttons[0].value), false);
        toggle.hidden = false;
    }

    function initAll() {
        var grids = document.querySelectorAll('.ppress-plan-grid[data-ppress-billing-toggle]');

        for (var i = 0; i < grids.length; i++) init(grids[i]);
    }

    // the block editor's preview inserts and replaces its grids after load, so set up the grids that get added. The
    // whole document is watched as the editor canvas runs this script before its body exists.
    function watch() {
        if (!window.MutationObserver) return;

        new MutationObserver(function (records) {
            for (var i = 0; i < records.length; i++) {
                for (var j = 0; j < records[i].addedNodes.length; j++) {
                    var node = records[i].addedNodes[j];

                    if (node.nodeType !== 1) continue;

                    if (node.matches && node.matches('.ppress-plan-grid[data-ppress-billing-toggle]')) init(node);

                    var grids = node.querySelectorAll('.ppress-plan-grid[data-ppress-billing-toggle]');

                    for (var k = 0; k < grids.length; k++) init(grids[k]);
                }
            }
        }).observe(document.documentElement, {childList: true, subtree: true});
    }

    function start() {
        initAll();
        watch();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
})();
