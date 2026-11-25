/**
 * Sure As Ship - product edit screen.
 *
 * Shows the U.S. customs notice under "Is this product any of these?" while any
 * category other than "None of these" is ticked. The notice sits in a status region,
 * so a screen reader announces it when it appears. It never blocks anything.
 *
 * "Ships in its own boxes" (the product's Shipping tab and each variation): "Add a box"
 * shows the next blank row and moves to its first box; "Remove box N" empties that row,
 * hides it and moves to "Add a box". Variations load after the page, so both listen on
 * the document. A blank row is not saved.
 */
(function () {
    'use strict';

    function list(el) {
        return el.closest('.sureasship-own-boxes');
    }

    // WooCommerce marks a variation for saving when one of its inputs changes.
    function changed(input) {
        input.dispatchEvent(new Event('change', { bubbles: true }));
    }

    document.addEventListener('click', function (event) {
        var add = event.target.closest('.sureasship-own-box-add');
        var remove = event.target.closest('.sureasship-own-box-remove');
        if (add && list(add)) {
            event.preventDefault();
            var next = list(add).querySelector('tr.sureasship-own-box[hidden]');
            if (next) {
                next.hidden = false;
                var first = next.querySelector('input');
                if (first) {
                    first.focus();
                }
            }
            if (!list(add).querySelector('tr.sureasship-own-box[hidden]')) {
                add.hidden = true;
            }
        } else if (remove && list(remove)) {
            event.preventDefault();
            var box = list(remove);
            var row = remove.closest('tr');
            var inputs = row.querySelectorAll('input');
            Array.prototype.forEach.call(inputs, function (input) { input.value = ''; });
            if (inputs.length) {
                changed(inputs[0]);
            }
            row.hidden = true;
            var button = box.querySelector('.sureasship-own-box-add');
            if (button) {
                button.hidden = false;
                button.focus();
            }
        }
    });
}());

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
