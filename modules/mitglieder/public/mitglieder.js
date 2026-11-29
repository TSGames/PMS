/**
 * Members module: filter the cards of #mitglieder# by choir and voice.
 *
 * The filter bar starts hidden; without JavaScript all cards show.
 */
(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('.mitglieder-filter').forEach(function (bar) {
            var list = bar.nextElementSibling;
            if (!list || !list.classList.contains('mod-mitglieder')) {
                return;
            }
            var cards = list.querySelectorAll('.mitglied');
            var count = bar.querySelector('.mitglieder-anzahl');
            var chosen = { chor: '', stimme: '' };

            function apply() {
                var shown = 0;
                cards.forEach(function (card) {
                    var match = (chosen.chor === '' || card.dataset.chor === chosen.chor)
                        && (chosen.stimme === '' || card.dataset.stimme === chosen.stimme);
                    card.hidden = !match;
                    shown += match ? 1 : 0;
                });
                if (count) {
                    count.textContent = shown === 1 ? '1 Sänger' : shown + ' Sänger';
                }
            }

            bar.querySelectorAll('.mitglieder-filtergruppe').forEach(function (group) {
                group.addEventListener('click', function (event) {
                    var button = event.target.closest('button');
                    if (!button) {
                        return;
                    }
                    group.querySelectorAll('button').forEach(function (other) {
                        other.setAttribute('aria-pressed', other === button ? 'true' : 'false');
                    });
                    chosen[group.dataset.filter] = button.dataset.wert;
                    apply();
                });
            });

            bar.hidden = false;
            apply();
        });
    });
})();
