/**
 * Schedule module: the print button.
 *
 * Printing shows only the list of upcoming entries. The print rules in
 * termine.css apply while <html> carries the class "termine-print", so
 * printing any other page of the site is not affected.
 */
(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('[data-termine-print]').forEach(function (button) {
            // The button only makes sense with JavaScript, so it starts hidden
            button.hidden = false;
            button.addEventListener('click', function () {
                document.documentElement.classList.add('termine-print');
                window.print();
            });
        });
    });

    // Calendar entries: only one open at a time; a tap elsewhere or Escape closes it
    function closeEntries(except) {
        document.querySelectorAll('.termine-eintrag[open]').forEach(function (entry) {
            if (entry !== except) {
                entry.removeAttribute('open');
            }
        });
    }
    document.addEventListener('toggle', function (event) {
        var entry = event.target;
        if (entry.classList && entry.classList.contains('termine-eintrag') && entry.open) {
            closeEntries(entry);
        }
    }, true);
    document.addEventListener('click', function (event) {
        if (!event.target.closest || !event.target.closest('.termine-eintrag')) {
            closeEntries(null);
        }
    });
    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') {
            closeEntries(null);
        }
    });

    window.addEventListener('afterprint', function () {
        document.documentElement.classList.remove('termine-print');
    });
})();
