/**
 * Sure As Ship - product edit screen.
 *
 * Shows the U.S. customs notice under "Is this product any of these?" while any
 * category other than "None of these" is ticked. The notice sits in a status region,
 * so a screen reader announces it when it appears. It never blocks anything.
 */
(function () {
    'use strict';

    var group = document.querySelector('._sureasship_regulated_field');
    var region = document.getElementById('sureasship-regulated-notice');
    if (!group || !region) {
        return;
    }

    function update() {
        var ticked = Array.prototype.some.call(
            group.querySelectorAll('input[type="checkbox"]'),
            function (box) { return box.checked && box.value !== 'none'; }
        );
        var shown = region.firstElementChild !== null;
        if (ticked && !shown) {
            // Same markup as SureAsShip_WooCommerce::regulated_notice_html().
            var notice = document.createElement('p');
            notice.className = 'notice notice-warning inline sureasship-regulated-warning';
            notice.textContent = region.getAttribute('data-notice') || '';
            region.appendChild(notice);
        } else if (!ticked && shown) {
            region.textContent = '';
        }
    }

    group.addEventListener('change', update);
    update();
}());
