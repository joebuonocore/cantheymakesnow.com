/* Resort page, after "Should I go?": nearby, and the good-day email. (site.js runs first and gives the helpers in CTMS.kit; each part starts with CTMS.ready.)
   The good-day form is sent by site.js like every alert form (initAlerts). */
(function () {
    'use strict';
    var CTMS = window.CTMS;
    var kit = CTMS.kit;

    // With a starting point saved, each hill's drive or distance from there, at the end of the line that says how
    // far it is from this resort. That line never wraps, so nothing moves.
    var asked = 0;
    function fromYou() {
        var ask = ++asked; // only the newest answer counts
        kit.driveMinutes().then(function (drive) {
            if (ask !== asked) {
                return;
            }
            document.querySelectorAll('.next-near__table tr[data-slug]').forEach(function (row) {
                var far = kit.resortDistance({ slug: row.getAttribute('data-slug'), lat: Number(row.getAttribute('data-lat')), lon: Number(row.getAttribute('data-lon')) }, drive);
                row.querySelector('[data-from-you]').textContent = far ? ' · ' + (far.minutes === undefined ? kit.distanceText(far.miles) : kit.driveText(far.minutes)) + ' from you' : '';
            });
        });
    }

    CTMS.ready(function () {
        function start() {
            if (document.querySelector('.next-near__table')) {
                fromYou();
            }
        }
        start();
        ['ctms:near', 'ctms:units', 'ctms:result'].forEach(function (name) { document.addEventListener(name, start); });
    });
})();
