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

    window.addEventListener('afterprint', function () {
        document.documentElement.classList.remove('termine-print');
    });
})();
