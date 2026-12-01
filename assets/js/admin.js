/**
 * Sure As Ship for WooCommerce — admin scripts.
 *
 * Every value that came from the API or from the merchant is inserted with
 * .text() / .val() / .attr(), never concatenated into HTML.
 */
(function ($) {
    'use strict';

    var i18n = (window.sureasship && window.sureasship.i18n) || {};

    function t(key, fallback) {
        return i18n[key] || fallback || '';
    }

    function format(template) {
        var args = Array.prototype.slice.call(arguments, 1);
        var auto = 0;
        return String(template).replace(/%(?:(\d+)\$)?[sd]/g, function (match, position) {
            var index = position ? parseInt(position, 10) - 1 : auto++;
            return args[index] !== undefined ? String(args[index]) : '';
        });
    }

    function errorMessage(response) {
        return (response && response.data && response.data.message) || t('error', 'An error occurred. Please try again.');
    }

    var EXPORT_DECLARATION_FIELD = 'customs.export_declaration_number';

    // Booking request data plus the export declaration number, when the order
    // screen shows that field (a missing key leaves the saved number alone).
    function withExportDeclaration(data) {
        var $field = $('#sureasship_export_declaration_number');
        if ($field.length) {
            data.export_declaration_number = String($field.val() || '');
        }
        return data;
    }

    // Tell the merchant why the booking failed; when the API named the export
    // declaration number, mark that field and put focus on it.
    // A booking that went through can still carry Sure As Ship's warnings (US customs
    // may hold a regulated product): say them before the page reloads, after which they
    // stay in the Sure As Ship box.
    function showBookingWarnings(response) {
        var warnings = (response && response.data && response.data.warnings) || [];
        if (warnings.length) {
            window.alert(warnings.join('\n\n'));
        }
    }

    function showBookingError(response) {
        window.alert(errorMessage(response));
        var $field = $('#sureasship_export_declaration_number');
        if (response && response.data && response.data.field === EXPORT_DECLARATION_FIELD && $field.length) {
            SureAsShip.closeModal();
            $field.attr('aria-invalid', 'true').trigger('focus');
        }
    }

    var SureAsShip = {
        selectedRate: null,
        currentOrderId: null,
        currentOriginId: null,
        lastFocus: null,
        // The Book dialog's fields: the products asked for, the parcels as Sure As Ship packed
        // them, and what the prices on show were asked with ('' before any).
        factItems: [],
        packedParcels: [],
        pricedWith: '',
        packedKey: '',
        quoteSeq: 0,

        init: function () {
            this.bindEvents();
            this.addApiKeyToggle();
            // Show the per-carrier counts or the maximum, whichever the saved choice uses: on
            // the settings page now, and in a zone's popup when WooCommerce opens it.
            this.redrawRateExample();
            this.lockServices();
            // A save changed the boxes or packing settings: check every product against the
            // boxes now ticked, without waiting to be asked.
            $('.sureasship-box-check[data-auto="1"] .sureasship-check-boxes').first().trigger('click');
            $(document.body).on('wc_backbone_modal_loaded', this.redrawRateExample.bind(this));
            $(document.body).on('wc_backbone_modal_loaded', this.lockServices.bind(this));
        },

        bindEvents: function () {
            $(document).on('click', '.sureasship-test-connection', this.testConnection.bind(this));
            $(document).on('click', '.sureasship-export-products', this.exportProducts.bind(this, 'all'));
            $(document).on('click', '.sureasship-export-recheck', this.exportProducts.bind(this, 'ids'));
            $(document).on('click', '.sureasship-check-boxes', this.checkBoxes.bind(this));
            $(document).on('click', '.sureasship-book-shipment', this.bookShipment.bind(this));
            $(document).on('click', '.sureasship-void-shipment', this.voidShipment.bind(this));
            $(document).on('click', '.sureasship-void-return', this.voidReturn.bind(this));
            $(document).on('click', '.sureasship-refresh-tracking', this.refreshTracking.bind(this));
            $(document).on('click', '.sureasship-get-quote', this.getQuote.bind(this));

            $(document).on('click', '.sureasship-modal-close, .sureasship-modal-cancel', this.closeModal.bind(this));
            $(document).on('click', '.sureasship-modal', this.handleModalBackdropClick.bind(this));
            $(document).on('keydown', this.handleModalKeydown.bind(this));
            $(document).on('change', 'input[name="sureasship_rate"]', this.selectRate.bind(this));
            $(document).on('click', '.sureasship-confirm-booking', this.confirmBooking.bind(this));
            // How this order ships: weights and sizes typed for products, or the parcels.
            $(document).on('change', 'input[name="sureasship_ships_as"]', this.changeShipsAs.bind(this));
            $(document).on('click', '.sureasship-add-parcel', this.addParcel.bind(this));
            $(document).on('click', '.sureasship-remove-parcel', this.removeParcel.bind(this));
            $(document).on('click', '.sureasship-update-prices', this.updatePrices.bind(this, false));
            // Enter in a field asks for the prices; it never books (WCAG 3.3.4).
            $(document).on('keydown', '.sureasship-ships-as input[type="number"]', function (e) {
                if (e.key === 'Enter') {
                    e.preventDefault();
                    SureAsShip.updatePrices(false);
                }
            });
            $(document).on('input', '.sureasship-ships-as input[type="number"]', this.showUpdateButton.bind(this));
            // "For this shipment": a changed box re-quotes, so the prices shown include it.
            $(document).on('change', '#sureasship-quote-modal .sureasship-insure, #sureasship-quote-modal .sureasship-signature', this.changeForShipment.bind(this));

            $(document).on('click', '.sureasship-add-box', this.addBox.bind(this));
            $(document).on('click', '.sureasship-delete-box', this.deleteBox.bind(this));
            $(document).on('click', '.sureasship-reset-boxes', this.addCarrierBoxes.bind(this));
            $(document).on('change', '.sureasship-check-all', this.toggleAllBoxes.bind(this));

            $(document).on('click', '.sureasship-add-origin', this.addOrigin.bind(this));
            $(document).on('click', '.sureasship-delete-origin', this.deleteOrigin.bind(this));
            $(document).on('click', '.sureasship-toggle-origin', this.toggleOrigin.bind(this));
            $(document).on('input', '.sureasship-origin-name-input', this.updateOriginTitle.bind(this));
            $(document).on('change', '.sureasship-set-default-origin', this.setDefaultOrigin.bind(this));

            $(document).on('change', '#sureasship_origin_id', this.onOriginChange.bind(this));
            $(document).on('input', '#sureasship_export_declaration_number', function () {
                $(this).removeAttr('aria-invalid');
            });

            $(document).on('click', '.sureasship-create-return-label', this.createReturn.bind(this, 'label'));
            $(document).on('click', '.sureasship-create-return-qr', this.createReturn.bind(this, 'qr'));

            $(document).on('click', '.sureasship-toggle-breakdown', this.toggleBreakdown.bind(this));

            $(document).on('change input', '.sureasship-rate-choice input, .sureasship-carrier-counts input, input[id$="sureasship_max_rates"], input[id$="sureasship_zone_max_rates"], input[id$="sureasship_hide_slower"], input[id$="sureasship_zone_hide_slower"]', this.redrawRateExample.bind(this));
            $(document).on('click', '.sureasship-services-tick', this.tickServices.bind(this));
            $(document).on('change', '.sureasship-carriers input, input[id$="sureasship_hide_untracked"], input[id$="sureasship_zone_hide_untracked"]', this.lockServices.bind(this));
        },

        // Tick all or untick all of one carrier's services (a locked one stays as it is).
        tickServices: function (e) {
            var $button = $(e.currentTarget);
            $button.closest('.sureasship-service-group')
                .find('input[type="checkbox"]:not(:disabled)')
                .prop('checked', String($button.data('tick')) === '1')
                .trigger('change');
        },

        // Grey out, unticked and with the reason, each service a choice above already rules
        // out (Blaine, 2026-11-17): its carrier is not quoted, it has no tracking and those
        // are hidden, or in a zone it does not go to the zone's regions. The merchant's own
        // tick is kept: a disabled box is never posted, so a hidden copy posts it, and it
        // comes back when the choice changes. In a zone that ticks no carriers, the settings
        // page's carriers count; on the settings page, none ticked is every carrier, and a
        // carrier a zone quotes as its own counts too (its zone still uses this page's list).
        lockServices: function () {
            $('.sureasship-services').each(function () {
                var $list = $(this);
                var words = $list.data('lock-words') || {};
                var names = $list.data('carrier-names') || {};
                var carriers = $('input[name="' + $list.data('carriers-field') + '"]:checked').map(function () {
                    return this.value;
                }).get();
                var fromStore = false;
                if (!carriers.length) {
                    carriers = $list.data('default-carriers') || [];
                    fromStore = carriers.length > 0;
                } else {
                    carriers = carriers.concat($list.data('zone-carriers') || []);
                }
                var untracked = $('#' + $list.data('untracked-id')).is(':checked') || String($list.data('default-untracked')) === '1';
                var zoneLanes = $list.data('zone-lanes');
                zoneLanes = Array.isArray(zoneLanes) ? zoneLanes : null;

                $list.find('input.sureasship-service-offer').each(function () {
                    var $box = $(this);
                    var carrier = String($box.data('carrier') || '');
                    var lanes = String($box.data('lanes') || '').trim().split(/\s+/);
                    var reaches = !zoneLanes || lanes[0] === '' || $.grep(lanes, function (lane) {
                        return zoneLanes.indexOf(lane) !== -1;
                    }).length > 0;
                    var reason = '';
                    if (carriers.length && carriers.indexOf(carrier) === -1) {
                        reason = format(fromStore ? words.carrier_store : words.carrier, names[carrier] || carrier);
                    } else if (!reaches) {
                        reason = words.lane;
                    } else if (untracked && String($box.data('tracked')) === '0') {
                        reason = words.untracked;
                    }

                    var $item = $box.closest('li');
                    var $kept = $item.find('input.sureasship-service-kept');
                    if (reason) {
                        if (!$box.prop('disabled')) {
                            $box.data('own', $box.prop('checked'));
                        }
                        $box.prop({ checked: false, disabled: true });
                        if ($box.data('own') && !$kept.length) {
                            $('<input type="hidden" class="sureasship-service-kept">')
                                .attr({ name: $box.attr('name'), value: $box.val() })
                                .appendTo($item);
                        }
                        $item.addClass('is-locked').find('.sureasship-service-why').text(reason);
                    } else if ($box.prop('disabled')) {
                        $box.prop({ checked: !!$box.data('own'), disabled: false });
                        $kept.remove();
                        $item.removeClass('is-locked').find('.sureasship-service-why').text('');
                    }
                });

                // A carrier whose every service is greyed out has nothing to tick.
                $list.find('.sureasship-service-group').each(function () {
                    var $group = $(this);
                    $group.find('.sureasship-services-tick').prop('disabled', $group.find('input[type="checkbox"]:not(:disabled)').length === 0);
                });
            });
        },

        // ==================
        // Settings: which options shoppers see
        // ==================

        // A setting's whole row, title included: its table row on the settings page; in a zone's
        // popup (WooCommerce 10.4 and later draw no table there), the field's own box and the
        // title just before it.
        fieldBlock: function ($input) {
            var $row = $input.closest('tr');
            if ($row.length) {
                return $row;
            }
            var $box = $input.closest('.wc-shipping-zone-method-fields > *');
            return $box.add($box.prev('label, span'));
        },

        // Redraw each worked example from the table the server worked out with checkout's
        // own rules (drop_slower, select_rates), for what is now on the page. In a zone, a
        // blank choice, maximum or count, and an unticked "Hide Slower Options", are the
        // settings page's (data-default-*). "Choose for each carrier" shows its counts and
        // hides the maximum, which it does not use; any other choice the reverse.
        redrawRateExample: function () {
            $('.sureasship-rate-example').each(function () {
                var $example = $(this);
                var table = $example.data('table') || {};
                var words = $example.data('words') || {};
                var choice = $('input[name="' + $example.data('choice-name') + '"]:checked').val();
                if (!choice) {
                    choice = String($example.data('default-choice') || '');
                }
                var $max = $('#' + $example.data('max-id'));
                var countsKey = String($example.data('counts-key') || '');
                var $counts = $('.sureasship-carrier-counts input[id^="' + countsKey + '_"]');
                var perCarrier = choice === 'per_carrier';
                SureAsShip.fieldBlock($max).toggle(!perCarrier);
                SureAsShip.fieldBlock($counts.first()).toggle(perCarrier);

                var hide = $('#' + $example.data('hide-id')).is(':checked') || String($example.data('default-hide')) === '1';
                var state = table[hide ? 'on' : 'off'] || {};
                var shown;
                if (perCarrier) {
                    var defaults = $example.data('default-counts') || {};
                    var perTable = state.per_carrier || {};
                    shown = [];
                    $.each(perTable, function (carrier, byCheapest) {
                        var count = function (kind) {
                            var raw = String($('#' + countsKey + '_' + carrier + '_' + kind).val() || '').trim();
                            var fallback = (defaults[carrier] || {})[kind];
                            var n = parseInt(raw === '' && fallback !== undefined ? fallback : raw, 10);
                            return isNaN(n) || n < 0 ? 0 : Math.min(n, 5);
                        };
                        $.each((byCheapest[count('cheapest')] || {})[count('fastest')] || [], function (i, position) {
                            if (shown.indexOf(position) === -1) {
                                shown.push(position);
                            }
                        });
                    });
                } else {
                    var raw = String($max.val() || '').trim();
                    var fallback = String($example.data('default-max'));
                    var max = parseInt(raw === '' && fallback !== '' && fallback !== 'undefined' ? fallback : raw, 10);
                    max = isNaN(max) || max < 0 ? 0 : Math.min(max, 20);
                    shown = (state[choice] || {})[max];
                }
                if (!shown) {
                    return;
                }
                var lines = words.lines || [];
                var seen = [];
                var hidden = [];
                $.each(lines, function (index, line) {
                    (shown.indexOf(index) !== -1 ? seen : hidden).push(line);
                });
                var text = format(words.seen, seen.length, lines.length) + ' ' + seen.join(', ') + '.';
                if (hidden.length) {
                    text += ' ' + words.hidden + ' ' + hidden.join(', ') + '.';
                }
                if ($example.text() !== text) {
                    $example.text(text);
                }
            });
        },

        post: function (action, data) {
            return $.ajax({
                url: window.sureasship.ajax_url,
                type: 'POST',
                data: $.extend({ action: action, nonce: window.sureasship.nonce }, data || {})
            });
        },

        setBusy: function ($button, label) {
            $button.prop('disabled', true).attr('aria-busy', 'true').text(label);
        },

        clearBusy: function ($button, label) {
            $button.prop('disabled', false).removeAttr('aria-busy').text(label);
        },

        // ==================
        // Settings: connection
        // ==================

        testConnection: function (e) {
            e.preventDefault();

            var $button = $(e.currentTarget);
            var $result = $button.siblings('.sureasship-connection-result');
            var apiKey = $('input[id$="sureasship_api_key"]').val() || '';

            this.setBusy($button, t('testing', 'Testing...'));
            $result.removeClass('success error').empty();
            $button.siblings('.sureasship-connection-warning').remove();

            this.post('sureasship_test_connection', { api_key: apiKey })
                .done(function (response) {
                    if (response.success) {
                        $result.addClass('success').text(response.data.message);
                        var warnings = response.data.warnings || (response.data.warning ? [response.data.warning] : []);
                        var $after = $result;
                        $.each(warnings, function (i, warning) {
                            var $warning = $('<div class="sureasship-connection-warning" role="status"></div>');
                            $warning.append(document.createTextNode(warning.message + ' '));
                            if (warning.url) {
                                $('<a target="_blank" rel="noopener noreferrer"></a>')
                                    .attr('href', warning.url)
                                    .text(warning.link_text)
                                    .appendTo($warning);
                            }
                            $after.after($warning);
                            $after = $warning;
                        });
                    } else {
                        $result.addClass('error').text(errorMessage(response));
                    }
                })
                .fail(function () {
                    $result.addClass('error').text(t('error'));
                })
                .always(function () {
                    SureAsShip.clearBusy($button, t('test_connection', 'Test Connection'));
                });
        },

        // ==================
        // Settings: Send all products to Sure As Ship
        // ==================

        // Sends the catalog 200 products per request ("all": page by page; "ids": the
        // listed products again), then shows the panel the server rendered (escaped there).
        exportProducts: function (mode, e) {
            e.preventDefault();

            var $panel = $(e.currentTarget).closest('.sureasship-catalog-export');
            var $status = $panel.find('.sureasship-export-status');
            var $results = $panel.find('.sureasship-export-results');
            var $buttons = $panel.find('button');
            var ids = mode === 'ids'
                ? String($(e.currentTarget).data('ids') || '').split(',').filter(function (id) { return id !== ''; })
                : [];
            var chunk = 200;
            var run = '';

            $buttons.prop('disabled', true).attr('aria-busy', 'true');
            $status.removeClass('error').text(t('exporting', 'Sending products to Sure As Ship...'));

            function finish(response) {
                $buttons.prop('disabled', false).removeAttr('aria-busy');
                var data = (response && response.data) || {};
                if (data.html !== undefined && data.html !== '') {
                    $results.html(data.html);
                }
                if (response && response.success) {
                    $status.text(data.summary || '');
                    $results.find('.sureasship-export-heading').trigger('focus');
                } else {
                    $status.addClass('error').text(errorMessage(response));
                }
            }

            function step(page, offset) {
                var data = mode === 'ids'
                    ? { mode: 'ids', ids: ids.slice(offset, offset + chunk) }
                    : { mode: 'all', page: page, run: run };
                SureAsShip.post('sureasship_export_products', data)
                    .done(function (response) {
                        if (!response || !response.success) {
                            finish(response);
                            return;
                        }
                        var d = response.data || {};
                        run = d.run || run;
                        if (mode === 'all' && d.next_page) {
                            $status.text(format(t('export_progress', 'Sent %1$d of %2$d products and variations...'), d.checked, d.total));
                            step(d.next_page, 0);
                        } else if (mode === 'ids' && offset + chunk < ids.length) {
                            $status.text(format(t('recheck_progress', 'Sent %1$d of %2$d products...'), offset + chunk, ids.length));
                            step(0, offset + chunk);
                        } else {
                            finish(response);
                        }
                    })
                    .fail(function () {
                        finish(null);
                    });
            }

            step(1, 0);
        },

        // ==================
        // Settings: products that fit none of the ticked boxes
        // ==================

        // Checks the catalog 200 products per request against the boxes ticked as last
        // saved, then shows the list the server rendered (escaped there).
        checkBoxes: function (e) {
            e.preventDefault();

            var $panel = $(e.currentTarget).closest('.sureasship-box-check');
            var $status = $panel.find('.sureasship-box-check-status');
            var $results = $panel.find('.sureasship-box-check-results');
            var $button = $panel.find('.sureasship-check-boxes');
            var run = '';

            $panel.attr('data-auto', '0');
            $button.prop('disabled', true).attr('aria-busy', 'true');
            $status.removeClass('error').text(t('checking_boxes', 'Checking products against your ticked boxes...'));

            function finish(response) {
                $button.prop('disabled', false).removeAttr('aria-busy');
                var data = (response && response.data) || {};
                if (data.html !== undefined && data.html !== '') {
                    $results.html(data.html);
                }
                if (response && response.success) {
                    $status.text(data.summary || '');
                } else {
                    $status.addClass('error').text(errorMessage(response));
                }
            }

            function step(page) {
                SureAsShip.post('sureasship_check_boxes', { page: page, run: run })
                    .done(function (response) {
                        if (!response || !response.success) {
                            finish(response);
                            return;
                        }
                        var d = response.data || {};
                        run = d.run || run;
                        if (d.next_page) {
                            $status.text(format(t('box_check_progress', 'Checked %1$d of %2$d products and variations...'), d.checked, d.total));
                            step(d.next_page);
                        } else {
                            finish(response);
                        }
                    })
                    .fail(function () {
                        finish(null);
                    });
            }

            step(1);
        },

        addApiKeyToggle: function () {
            var $field = $('input[id$="sureasship_api_key"]').filter('[type="password"]');
            if (!$field.length) {
                return;
            }

            var $btn = $('<button type="button" class="button button-small sureasship-toggle-key"></button>')
                .text(t('show', 'Show'))
                .attr('aria-label', t('show_key', 'Show API key'))
                .attr('aria-pressed', 'false');

            $btn.on('click', function () {
                var showing = $field.attr('type') === 'text';
                $field.attr('type', showing ? 'password' : 'text');
                $btn.text(showing ? t('show', 'Show') : t('hide', 'Hide')).attr('aria-pressed', showing ? 'false' : 'true');
            });

            $field.after($btn);
        },

        // ==================
        // Order screen: booking
        // ==================

        bookShipment: function (e) {
            e.preventDefault();

            var $button = $(e.currentTarget);
            var orderId = $button.data('order-id');
            var originId = $('#sureasship_origin_id').val() || '';

            if (!orderId) {
                window.alert(t('error'));
                return;
            }

            this.confirmOriginChange(orderId, originId, function () {
                SureAsShip.setBusy($button, t('booking', 'Booking shipment...'));
                $button.closest('.sureasship-meta-box').addClass('sureasship-loading');

                SureAsShip.post('sureasship_book_shipment', withExportDeclaration({ order_id: orderId, origin_id: originId }))
                    .done(function (response) {
                        if (response.success) {
                            showBookingWarnings(response);
                            window.location.reload();
                            return;
                        }
                        SureAsShip.clearBusy($button, t('book_shipment', 'Book Shipment'));
                        $button.closest('.sureasship-meta-box').removeClass('sureasship-loading');
                        // A product lost its weight or size since the page loaded: ask for it.
                        if (response.data && response.data.code === 'product_details_missing') {
                            SureAsShip.openDialog($button);
                            return;
                        }
                        showBookingError(response);
                    })
                    .fail(function () {
                        window.alert(t('error'));
                        SureAsShip.clearBusy($button, t('book_shipment', 'Book Shipment'));
                        $button.closest('.sureasship-meta-box').removeClass('sureasship-loading');
                    });
            });
        },

        voidShipment: function (e) {
            e.preventDefault();

            if (!window.confirm(t('confirm_void', 'Void this shipment?'))) {
                return;
            }

            var $button = $(e.currentTarget);
            var orderId = $button.data('order-id');

            this.setBusy($button, t('voiding', 'Voiding shipment...'));

            this.post('sureasship_void_shipment', { order_id: orderId })
                .done(function (response) {
                    if (response.success) {
                        // The carrier has not confirmed (the label may still be live) or would
                        // not cancel the pickup (a driver may come). Say so (in the API's words)
                        // before the page reloads; it is also an order note.
                        if (response.data && (response.data.carrier_unconfirmed || response.data.pickup_still_scheduled)) {
                            window.alert(response.data.message);
                        }
                        window.location.reload();
                        return;
                    }
                    window.alert(errorMessage(response));
                    SureAsShip.clearBusy($button, t('void_shipment', 'Void Shipment'));
                })
                .fail(function () {
                    window.alert(t('error'));
                    SureAsShip.clearBusy($button, t('void_shipment', 'Void Shipment'));
                });
        },

        // Ask the carrier now and show the server's own sentence in the status region,
        // with the new pill and scans; the page is not reloaded.
        refreshTracking: function (e) {
            e.preventDefault();

            var $button = $(e.currentTarget);
            var index = String($button.data('shipment-index'));
            var $message = $button.siblings('.sureasship-tracking-message');

            this.setBusy($button, t('refreshing_tracking', 'Refreshing tracking...'));
            $message.removeClass('is-error').text('');

            this.post('sureasship_refresh_tracking', { order_id: $button.data('order-id'), shipment_index: index })
                .done(function (response) {
                    if (!response.success) {
                        $message.addClass('is-error').text(errorMessage(response));
                        return;
                    }
                    var status = response.data.display_status || {};
                    $('.sureasship-status[data-shipment-index="' + index + '"]')
                        .attr('class', 'sureasship-status status-' + String(status.key || 'booked').replace(/[^a-z_]/g, ''))
                        .text(status.label || '');
                    // Built and escaped by PHP (tracking_events_html), the same markup the page renders.
                    $('.sureasship-tracking-events[data-shipment-index="' + index + '"]').html(response.data.events_html || '');
                    $message.text(response.data.message || '');
                })
                .fail(function () {
                    $message.addClass('is-error').text(t('error'));
                })
                .always(function () {
                    SureAsShip.clearBusy($button, t('refresh_tracking', 'Refresh tracking'));
                });
        },

        getQuote: function (e) {
            e.preventDefault();
            this.openDialog($(e.currentTarget));
        },

        /**
         * Open the Book dialog for the button's order and ask for its prices, or for what they need.
         */
        openDialog: function ($button) {
            var self = this;
            var label = $button.text();

            self.currentOrderId = $button.data('order-id');
            self.selectedRate = null;
            // The store's insurance and signature until the merchant changes a box.
            self.forShipment = {};
            self.currentOriginId = $('#sureasship_origin_id').val() || '';
            self.lastFocus = $button;
            self.factItems = [];
            self.packedParcels = [];
            self.pricedWith = '';
            self.packedKey = '';

            var $modal = $('#sureasship-quote-modal');
            $modal.removeClass('sureasship-hidden');
            $modal.find('.sureasship-facts-list, .sureasship-typed-parcels-list').empty();
            $modal.find('input[name="sureasship_ships_as"][value="products"]').prop('checked', true);
            $modal.find('.sureasship-save-facts').prop('checked', true);
            $modal.find('.sureasship-facts, .sureasship-typed-parcels, .sureasship-update-prices').addClass('sureasship-hidden');
            $modal.find('.sureasship-modal-close').trigger('focus');

            self.setBusy($button, t('getting_quote', 'Getting rates...'));
            self.reloadQuote('', { facts: [], parcels: [] }).always(function () {
                SureAsShip.clearBusy($button, label);
            });
        },

        /**
         * Fetch the order's prices into the open dialog, with what is typed (entered; else what
         * the prices on show were asked with), and select keepKey.
         */
        reloadQuote: function (keepKey, entered) {
            var self = this;
            var $modal = $('#sureasship-quote-modal');
            var asked = entered || JSON.parse(self.pricedWith || '{"facts":[],"parcels":[]}');
            var seq = ++self.quoteSeq;
            self.selectedRate = null;
            self.dialogError('');
            $modal.find('.sureasship-dialog-status').text('');
            $modal.find('.sureasship-confirm-booking').prop('disabled', true);
            $modal.find('.sureasship-loading-state').removeClass('sureasship-hidden');
            $modal.find('.sureasship-quote-result, .sureasship-error-state').addClass('sureasship-hidden');
            return self.post('sureasship_get_quote', $.extend({
                order_id: self.currentOrderId,
                origin_id: self.currentOriginId || '',
                item_facts: JSON.stringify(asked.facts),
                parcels: JSON.stringify(asked.parcels)
            }, self.forShipment || {}))
                .done(function (response) {
                    if (seq !== self.quoteSeq) {
                        return; // the dialog was closed or asked again
                    }
                    if (response.success) {
                        self.pricedWith = response.data.needs_facts ? '' : JSON.stringify(asked);
                        self.packedKey = response.data.packed_key || '';
                        self.displayQuoteResult($.extend({}, response.data, keepKey ? { selected_key: keepKey, kept: true } : {}), asked);
                    } else {
                        self.displayQuoteError(errorMessage(response), response && response.data, asked);
                    }
                })
                .fail(function () {
                    if (seq === self.quoteSeq) {
                        self.displayQuoteError(t('error'), null, asked);
                    }
                });
        },

        /**
         * A "For this shipment" box changed: keep the choice and quote again with it, keeping the
         * service the merchant had picked.
         */
        changeForShipment: function (e) {
            var $modal = $('#sureasship-quote-modal');
            // Focus comes back to the box that changed, not the services, once the prices are in.
            this.refocus = $(e.currentTarget).hasClass('sureasship-insure') ? '.sureasship-insure' : '.sureasship-signature';
            var forShipment = { signature: $modal.find('.sureasship-signature').is(':checked') ? '1' : '0' };
            // Off because the parcels were typed, not because the merchant chose so: not sent as a choice.
            if (!$modal.find('.sureasship-insure').prop('disabled')) {
                forShipment.insure = $modal.find('.sureasship-insure').is(':checked') ? '1' : '0';
            } else if (this.forShipment && this.forShipment.insure) {
                forShipment.insure = this.forShipment.insure;
            }
            this.forShipment = forShipment;
            this.reloadQuote(this.selectedRate ? this.selectedRate.key : '');
        },

        // ==================
        // Book dialog: weights, sizes and parcels typed for this booking
        // ==================

        typesParcels: function () {
            return $('input[name="sureasship_ships_as"]:checked').val() === 'parcels';
        },

        /** The number fields now in use: the products' or the parcels'. */
        entryInputs: function () {
            return $('#sureasship-quote-modal').find(this.typesParcels() ? '.sureasship-typed-parcels-list' : '.sureasship-facts-list').find('input[type="number"]');
        },

        /**
         * One row of number fields: [{name, what, label}]. Every text goes in with .text() or .attr().
         */
        entryRow: function (id, fields, values) {
            var $row = $('<div class="sureasship-entry-row"></div>');
            fields.forEach(function (field) {
                var fieldId = id + '-' + field.name;
                var $input = $('<input type="number" inputmode="decimal" step="any" min="0">')
                    .attr('id', fieldId).attr('data-name', field.name).attr('data-what', field.what || field.name)
                    .val(values && values[field.name] !== undefined ? values[field.name] : '');
                $('<div class="sureasship-entry-cell"></div>')
                    .append($('<label></label>').attr('for', fieldId).text(field.label), $input)
                    .appendTo($row);
            });
            return $row;
        },

        entrySet: function (legend, $row, id) {
            return $('<fieldset class="sureasship-entry"></fieldset>').append(
                $('<legend></legend>').text(legend),
                $row,
                $('<p class="sureasship-entry-error sureasship-hidden"></p>').attr('id', id + '-error')
            );
        },

        /**
         * The products' fields. The same products keep theirs as typed; should the order answer
         * others (a weight added meanwhile), what was typed for the rest is kept.
         */
        drawFacts: function (items) {
            var self = this;
            var $modal = $('#sureasship-quote-modal');
            var $list = $modal.find('.sureasship-facts-list');
            var same = JSON.stringify(items) === JSON.stringify(self.factItems) && $list.children().length === items.length;
            self.factItems = items;
            if (!same) {
                var typed = {};
                $list.children().each(function () {
                    var key = String($(this).data('key'));
                    typed[key] = {};
                    $(this).find('input').each(function () {
                        typed[key][$(this).attr('data-name')] = $(this).val();
                    });
                });
                $list.empty();
                items.forEach(function (item, i) {
                    var id = 'sureasship-fact-' + i;
                    var $set = self.entrySet(item.name, self.entryRow(id, item.fields, typed[item.key]), id).attr('data-key', item.key).data('key', item.key);
                    var described = ['sureasship-facts-help'];
                    if (item.note) {
                        $('<p class="description"></p>').attr('id', id + '-note').text(item.note).insertAfter($set.find('.sureasship-entry-row'));
                        described.push(id + '-note');
                    }
                    $set.attr('aria-describedby', described.join(' ')).appendTo($list);
                });
            }
            $modal.find('.sureasship-save-facts-label').toggleClass('sureasship-hidden', !items.some(function (item) { return item.can_save; }));
            self.showEntry();
        },

        /** Show the fields of the way chosen, and the button while there is something to price. */
        showEntry: function () {
            var $modal = $('#sureasship-quote-modal');
            var parcels = this.typesParcels();
            $modal.find('.sureasship-facts').toggleClass('sureasship-hidden', parcels || !this.factItems.length);
            $modal.find('.sureasship-typed-parcels').toggleClass('sureasship-hidden', !parcels);
            this.showUpdateButton();
        },

        showUpdateButton: function () {
            var show = this.typesParcels() || this.factItems.length > 0 || this.entryChanged();
            $('.sureasship-update-prices').toggleClass('sureasship-hidden', !show)
                .text(this.pricedWith ? t('update_prices', 'Update prices') : t('get_prices', 'Get prices'));
        },

        changeShipsAs: function () {
            var $list = $('#sureasship-quote-modal .sureasship-typed-parcels-list');
            if (this.typesParcels() && !$list.children().length) {
                // Start from the parcels as packed, when they are known; else one blank parcel.
                var start = this.packedParcels.length ? this.packedParcels : [{}];
                start.forEach(this.appendParcel.bind(this));
            }
            this.showEntry();
            if (this.typesParcels()) {
                $list.find('input').first().trigger('focus');
            }
        },

        appendParcel: function (values) {
            var $list = $('#sureasship-quote-modal .sureasship-typed-parcels-list');
            var self = this;
            self.parcelId = (self.parcelId || 0) + 1;
            var id = 'sureasship-parcel-' + self.parcelId;
            self.entrySet('', self.entryRow(id, i18n.parcel_fields || [], values || {}), id)
                .append($('<button type="button" class="button-link sureasship-remove-parcel"></button>'))
                .appendTo($list);
            self.numberParcels();
        },

        numberParcels: function () {
            var $sets = $('#sureasship-quote-modal .sureasship-typed-parcels-list').children();
            $sets.each(function (i) {
                $(this).find('legend').text(format(t('parcel_number', 'Parcel %d'), i + 1));
                $(this).find('.sureasship-remove-parcel').text(format(t('remove_parcel', 'Remove parcel %d'), i + 1)).toggleClass('sureasship-hidden', $sets.length < 2);
            });
            $('.sureasship-add-parcel').prop('disabled', $sets.length >= (parseInt(i18n.max_parcels, 10) || 20));
        },

        addParcel: function (e) {
            e.preventDefault();
            this.appendParcel({});
            $('#sureasship-quote-modal .sureasship-typed-parcels-list').children().last().find('input').first().trigger('focus');
        },

        removeParcel: function (e) {
            e.preventDefault();
            var $set = $(e.currentTarget).closest('.sureasship-entry');
            var number = $set.index() + 1;
            $set.remove();
            this.numberParcels();
            var left = $('#sureasship-quote-modal .sureasship-typed-parcels-list').children().length;
            $('#sureasship-quote-modal .sureasship-dialog-status').text(format(left === 1 ? t('parcel_removed_one') : t('parcel_removed'), number, left));
            $('.sureasship-add-parcel').trigger('focus');
        },

        /** What is typed, as it is sent: the products' weights and sizes, or the parcels. */
        readEntry: function () {
            var rows = [];
            var parcels = this.typesParcels();
            $('#sureasship-quote-modal').find(parcels ? '.sureasship-typed-parcels-list' : '.sureasship-facts-list').children().each(function () {
                var row = parcels ? {} : { key: String($(this).data('key')) };
                var typed = false;
                $(this).find('input[type="number"]').each(function () {
                    // A number field holding text that is no number reads as empty: sent as such, refused as such.
                    var value = this.validity && this.validity.badInput ? 'x' : String($(this).val() || '').trim();
                    row[$(this).attr('data-name')] = value;
                    typed = typed || value !== '';
                });
                if (parcels || typed) {
                    rows.push(row);
                }
            });
            return parcels ? { facts: [], parcels: rows } : { facts: rows, parcels: [] };
        },

        entryChanged: function () {
            return this.pricedWith !== '' && JSON.stringify(this.readEntry()) !== this.pricedWith;
        },

        /**
         * The prices again, with what is typed. fromBook: Book was chosen with a field changed
         * since the prices on show, so the new ones are shown and nothing is booked.
         */
        updatePrices: function (fromBook) {
            this.refocus = null;
            this.announce = fromBook === true ? 'book' : 'update';
            // Said by name if it is no longer offered.
            this.keptName = this.selectedRate ? this.selectedRate.courier_name + ' ' + this.selectedRate.service_name : '';
            this.reloadQuote(this.selectedRate ? this.selectedRate.key : '', this.readEntry());
        },

        /** Say an error over the services, keeping the fields on show. */
        dialogError: function (message) {
            var $modal = $('#sureasship-quote-modal');
            var $error = $modal.find('.sureasship-dialog-error').empty();
            if (message) {
                $('<div class="notice notice-error inline"></div>').append($('<p></p>').text(message)).appendTo($error);
            }
            $modal.find('.sureasship-entry-error').addClass('sureasship-hidden').text('');
            $modal.find('.sureasship-ships-as input[type="number"]').removeAttr('aria-invalid');
            $modal.find('.sureasship-ships-as input[type="number"]').removeAttr('aria-describedby');
        },

        /**
         * Say what is wrong at the field it is about, and go there. False when it names none.
         * item_facts: {item, field: weight|size}; parcels: parcels.N.weight (checked here) or
         * parcels.N.weight_lb (Sure As Ship's own).
         */
        fieldError: function (data, message) {
            var $set = $();
            var what = '';
            if (data && data.code === 'item_facts') {
                $set = $('.sureasship-facts-list').children().filter(function () { return String($(this).data('key')) === String(data.item); });
                what = data.field;
            } else if (data && /^parcels(\.\d+)?/.test(data.field || '')) {
                var parts = String(data.field).split('.');
                $set = $('.sureasship-typed-parcels-list').children().eq(parts.length > 1 ? parseInt(parts[1], 10) : 0);
                what = (parts[2] || '').replace(/_(lb|in)$/, '');
            }
            if (!$set.length) {
                return false;
            }
            var $inputs = $set.find('input[type="number"]');
            var $about = what ? $inputs.filter(function () { return $(this).attr('data-what') === what; }) : $inputs;
            $about = $about.length ? $about : $inputs;
            var $error = $set.find('.sureasship-entry-error').text(message).removeClass('sureasship-hidden');
            $about.attr('aria-invalid', 'true').attr('aria-describedby', $error.attr('id'));
            var $blank = $about.filter(function () { return String($(this).val() || '') === ''; });
            ($blank.length ? $blank : $about).first().trigger('focus');
            return true;
        },

        /**
         * "For this shipment": "Insure for $X" (only when the order can be insured) and
         * "Signature required", as this quote was asked, and each carrier left out for the value.
         */
        displayForShipment: function (info) {
            var $modal = $('#sureasship-quote-modal');
            var $group = $modal.find('.sureasship-for-shipment');
            if (!info) {
                $group.addClass('sureasship-hidden');
                return;
            }
            $group.removeClass('sureasship-hidden');
            $modal.find('.sureasship-insure-label').toggleClass('sureasship-hidden', !info.insure_offered);
            // Several typed parcels can't be insured: the box is off, and the reason is below.
            $modal.find('.sureasship-insure').prop('checked', !!info.insure_checked).prop('disabled', !!info.insure_blocked);
            $modal.find('.sureasship-insure-text').text(info.insure_text || '');
            $modal.find('.sureasship-signature').prop('checked', !!info.signature_checked);
            var $refusals = $modal.find('.sureasship-insurance-refusals').empty();
            (info.refusals || []).forEach(function (refusal) {
                $('<p></p>').text(refusal).appendTo($refusals);
            });
            $refusals.toggleClass('sureasship-hidden', !(info.refusals || []).length);
        },

        displayQuoteResult: function (data, asked) {
            var $modal = $('#sureasship-quote-modal');
            var $ratesList = $modal.find('.sureasship-rates').empty();
            var announce = this.announce;
            this.announce = null;
            this.displayForShipment(data.for_this_shipment);

            $modal.find('.sureasship-loading-state').addClass('sureasship-hidden');
            $modal.find('.sureasship-quote-result').removeClass('sureasship-hidden');
            // Kept to start from when the merchant corrects the parcels.
            if (data.parcel_values && !(asked && asked.parcels.length)) {
                this.packedParcels = data.parcel_values;
            }
            this.drawFacts(data.items_to_fill || []);
            $modal.find('.sureasship-rates-list').toggleClass('sureasship-hidden', !!data.needs_facts);
            $modal.find('.sureasship-package-summary').text(data.package_summary || '');

            // The parcels as Sure As Ship packed them for the quote, one line each.
            var $parcels = $modal.find('.sureasship-parcels-list').empty();
            var parcels = data.parcels || [];
            parcels.forEach(function (parcel) {
                $('<li></li>').text(parcel).appendTo($parcels);
            });
            $modal.find('.sureasship-parcels').toggleClass('sureasship-hidden', !parcels.length);

            // What is guessed, and a product that fits none of the ticked boxes: said beside the
            // parcels, and read with the services, since focus goes straight to them.
            var $packing = $modal.find('.sureasship-packing-warnings').empty();
            var packingWarnings = data.packing_warnings || [];
            packingWarnings.forEach(function (warning) {
                $('<p></p>').text(warning).appendTo($packing);
            });
            $packing.toggleClass('sureasship-hidden', !packingWarnings.length);
            $modal.find('.sureasship-rates-list').attr('aria-describedby', packingWarnings.length ? 'sureasship-packing-warnings' : null);

            // Something is still unknown: no prices, so go to the first field.
            if (data.needs_facts) {
                $modal.find('.sureasship-dialog-status').text(data.needs_text || '');
                var $empty = this.entryInputs().filter(function () { return String($(this).val() || '') === ''; });
                ($empty.length ? $empty : this.entryInputs()).first().trigger('focus');
                return;
            }

            if (!data.rates || !data.rates.length) {
                $('<p class="sureasship-no-rates"></p>').text(t('no_rates')).appendTo($ratesList);
                return;
            }

            data.rates.forEach(function (rate, index) {
                var id = 'sureasship-rate-' + index;
                var $option = $('<div class="sureasship-rate-option"></div>');
                var $radio = $('<input type="radio" name="sureasship_rate">')
                    .attr('id', id)
                    .val(String(index))
                    .data('rate', rate);
                var $label = $('<label class="sureasship-rate-details"></label>').attr('for', id);
                var service = rate.courier_name + ' - ' + rate.service_name + (rate.delivery_text ? ' (' + rate.delivery_text + ')' : '');

                $('<span class="sureasship-rate-service"></span>').text(service).appendTo($label);
                $('<span class="sureasship-rate-price"></span>').text(rate.price_text).appendTo($label);
                // Whose account the line is on, only when our line and the merchant's own are both listed.
                if (rate.source_text) {
                    $('<span class="sureasship-rate-source"></span>').text(rate.source_text).appendTo($label);
                }
                // The customer's choice, the cheapest tracked one, or no tracking.
                if (rate.about_text) {
                    $('<span class="sureasship-rate-note"></span>').text(rate.about_text).appendTo($label);
                }
                // The duty inside the price, or that none could be estimated.
                if (rate.duty_text) {
                    $('<span class="sureasship-rate-note"></span>').text(rate.duty_text).appendTo($label);
                }
                // The Service fee inside the price.
                if (rate.service_fee_text) {
                    $('<span class="sureasship-rate-note"></span>').text(rate.service_fee_text).appendTo($label);
                }
                // A service that needs the customer's phone number, on an order with none.
                if (rate.phone_text) {
                    $('<span class="sureasship-rate-note"></span>').text(rate.phone_text).appendTo($label);
                }

                $option.append($radio, $label).appendTo($ratesList);
            });

            // Open on the customer's pick, else the cheapest tracked service.
            var $preselected = $ratesList.find('input').filter(function () {
                var rate = $(this).data('rate');
                return !!data.selected_key && rate.key === data.selected_key;
            }).first();
            if ($preselected.length) {
                $preselected.prop('checked', true).trigger('change').trigger('focus');
            } else {
                $ratesList.find('input').first().trigger('focus');
            }
            if (this.refocus) {
                $modal.find(this.refocus).trigger('focus');
                this.refocus = null;
            }
            // Asked for by Get prices, or by Book with a field changed since: say how many services
            // there are and the new price, or that the one picked is no longer offered.
            if (announce) {
                var rate = this.selectedRate;
                var said = [t('prices_updated'), format(data.rates.length === 1 ? t('services_one') : t('services'), data.rates.length)];
                if (rate) {
                    said.push(format(t('selected_price', '%1$s is %2$s.'), rate.courier_name + ' ' + rate.service_name, rate.price_text));
                } else if (data.kept && this.keptName) {
                    said.push(format(t('service_gone'), this.keptName));
                }
                if (announce === 'book') {
                    said.push(t('nothing_booked'));
                }
                $modal.find('.sureasship-dialog-status').text(said.join(' '));
            }
        },

        displayQuoteError: function (message, data, asked) {
            var $modal = $('#sureasship-quote-modal');
            $modal.find('.sureasship-loading-state').addClass('sureasship-hidden');
            this.announce = null;
            // Something was typed, or the parcels can still be (the packing was too large, or no
            // carrier took it): keep the fields on show, with the error at the one it names.
            var offersParcels = !!data && (data.code === 'parcels_too_large' || data.code === 'no_rates');
            if ((asked && (asked.facts.length || asked.parcels.length)) || offersParcels) {
                this.pricedWith = '';
                $modal.find('.sureasship-quote-result').removeClass('sureasship-hidden');
                $modal.find('.sureasship-rates').empty();
                $modal.find('.sureasship-rates-list').addClass('sureasship-hidden');
                this.showEntry();
                if (!this.fieldError(data, message)) {
                    this.dialogError(message);
                    $modal.find('input[name="sureasship_ships_as"]:checked').trigger('focus');
                }
                return;
            }
            $modal.find('.sureasship-error-state').removeClass('sureasship-hidden');
            $modal.find('.sureasship-error-message').text(message);
        },

        selectRate: function (e) {
            var $radio = $(e.currentTarget);
            $('.sureasship-rate-option').removeClass('selected');
            $radio.closest('.sureasship-rate-option').addClass('selected');
            this.selectedRate = $radio.data('rate');
            $('.sureasship-confirm-booking').prop('disabled', false);
        },

        confirmBooking: function (e) {
            e.preventDefault();

            if (!this.selectedRate || !this.currentOrderId) {
                window.alert(t('error'));
                return;
            }

            // Never booked on prices from before a field changed: the new ones first.
            if (this.entryChanged()) {
                this.updatePrices(true);
                return;
            }

            var self = this;
            var $button = $(e.currentTarget);
            var $content = $('#sureasship-quote-modal .sureasship-modal-content');
            var asked = JSON.parse(self.pricedWith || '{"facts":[],"parcels":[]}');

            self.setBusy($button, t('booking', 'Booking shipment...'));
            $content.addClass('sureasship-loading');

            var booked = self.selectedRate;
            // With the "For this shipment" boxes, once changed (else the store's settings).
            self.post('sureasship_book_with_service', withExportDeclaration($.extend({
                order_id: self.currentOrderId,
                courier_code: booked.courier_code,
                service_code: booked.service_code,
                service_name: booked.service_name,
                // Our line or the merchant's own: booked on the account shown.
                rate_source: booked.rate_source || '',
                // Never charged above the price shown here (the API answers PRICE_CHANGED).
                expected_price_cents: typeof booked.price_cents === 'number' ? String(booked.price_cents) : '',
                origin_id: self.currentOriginId || '',
                // What these prices were asked with, and whether to keep it with the products.
                item_facts: JSON.stringify(asked.facts),
                parcels: JSON.stringify(asked.parcels),
                packed_key: self.packedKey,
                save_facts: asked.facts.length && $('.sureasship-save-facts').is(':checked') && !$('.sureasship-save-facts-label').hasClass('sureasship-hidden') ? '1' : '0'
            }, self.forShipment || {})))
                .done(function (response) {
                    if (response.success) {
                        showBookingWarnings(response);
                        window.location.reload();
                        return;
                    }
                    SureAsShip.clearBusy($button, t('book_shipment', 'Book Shipment'));
                    $content.removeClass('sureasship-loading');
                    showBookingError(response);
                    self.fieldError(response.data, errorMessage(response));
                    // The price went up and nothing was booked: show today's prices, on the
                    // same service, so Book accepts the new price.
                    // Or a product's weight or size went missing or changed meanwhile: ask for it, or
                    // show the prices for it.
                    if (response.data && (['PRICE_CHANGED', 'product_details_missing', 'facts_changed'].indexOf(response.data.code) !== -1)) {
                        self.reloadQuote(booked.key);
                    }
                })
                .fail(function () {
                    window.alert(t('error'));
                    SureAsShip.clearBusy($button, t('book_shipment', 'Book Shipment'));
                    $content.removeClass('sureasship-loading');
                });
        },

        closeModal: function () {
            $('#sureasship-quote-modal').addClass('sureasship-hidden');
            // The dialog sits in the order's own form: a half-typed number left in it would stop
            // the order from being saved, on a field nobody can see.
            $('#sureasship-quote-modal').find('.sureasship-facts-list, .sureasship-typed-parcels-list').empty();
            this.factItems = [];
            this.quoteSeq++;
            this.selectedRate = null;
            this.currentOrderId = null;
            this.currentOriginId = null;
            if (this.lastFocus) {
                this.lastFocus.trigger('focus');
                this.lastFocus = null;
            }
        },

        handleModalBackdropClick: function (e) {
            if ($(e.target).hasClass('sureasship-modal')) {
                this.closeModal();
            }
        },

        handleModalKeydown: function (e) {
            var $modal = $('#sureasship-quote-modal');
            if (!$modal.length || $modal.hasClass('sureasship-hidden')) {
                return;
            }
            if (e.key === 'Escape') {
                this.closeModal();
                return;
            }
            if (e.key !== 'Tab') {
                return;
            }
            var $focusable = $modal.find('button:not(:disabled), input:not(:disabled), a[href]').filter(':visible');
            if (!$focusable.length) {
                return;
            }
            var first = $focusable.get(0);
            var last = $focusable.get($focusable.length - 1);
            if (e.shiftKey && document.activeElement === first) {
                e.preventDefault();
                last.focus();
            } else if (!e.shiftKey && document.activeElement === last) {
                e.preventDefault();
                first.focus();
            }
        },

        // ==================
        // Order screen: origin change
        // ==================

        onOriginChange: function (e) {
            var $select = $(e.currentTarget);
            var $warning = $('.sureasship-origin-warning');

            if ($select.val() !== String($select.data('default-origin'))) {
                if (!$warning.length) {
                    $('<p class="sureasship-origin-warning" role="status"></p>')
                        .text(t('origin_warning'))
                        .insertAfter($select.closest('.sureasship-origin-selector'));
                }
            } else {
                $warning.remove();
            }
        },

        confirmOriginChange: function (orderId, originId, callback) {
            var $select = $('#sureasship_origin_id');
            var defaultId = $select.length ? String($select.data('default-origin')) : '';

            if (!$select.length || !originId || originId === defaultId) {
                callback();
                return;
            }

            this.post('sureasship_compare_origin_rates', {
                order_id: orderId,
                new_origin_id: originId,
                default_origin_id: defaultId
            })
                .done(function (response) {
                    if (!response.success) {
                        if (window.confirm(t('origin_changed_simple'))) {
                            callback();
                        }
                        return;
                    }
                    var data = response.data;
                    var lines = [format(t('origin_changed'), data.default_origin_name, data.new_origin_name)];
                    if (data.default_rate && data.new_rate) {
                        lines.push(data.rate_changed ? format(t('rate_changed'), data.default_rate, data.new_rate) : t('rate_same'));
                    } else if (data.rate_changed) {
                        lines.push(t('origin_changed_simple'));
                    }
                    lines.push(format(t('proceed_from'), data.new_origin_name));
                    if (window.confirm(lines.join('\n\n'))) {
                        callback();
                    }
                })
                .fail(function () {
                    if (window.confirm(t('origin_changed_simple'))) {
                        callback();
                    }
                });
        },

        // ==================
        // Order screen: returns
        // ==================

        createReturn: function (type, e) {
            e.preventDefault();

            if (!window.confirm(t('confirm_return'))) {
                return;
            }

            var $button = $(e.currentTarget);
            var label = $button.text();

            this.setBusy($button, t('creating', 'Creating...'));

            this.post(type === 'qr' ? 'sureasship_create_return_qr' : 'sureasship_create_return_label', {
                order_id: $button.data('order-id'),
                shipment_id: $button.data('shipment-id')
            })
                .done(function (response) {
                    if (response.success) {
                        window.location.reload();
                        return;
                    }
                    window.alert(errorMessage(response));
                    SureAsShip.clearBusy($button, label);
                })
                .fail(function () {
                    window.alert(t('error'));
                    SureAsShip.clearBusy($button, label);
                });
        },

        // The question names the return (data-confirm). What came back is an order note; a
        // label the carrier has not confirmed voided is said before the page reloads.
        voidReturn: function (e) {
            e.preventDefault();

            var $button = $(e.currentTarget);
            if (!window.confirm($button.data('confirm'))) {
                return;
            }

            this.setBusy($button, t('voiding_return', 'Voiding return...'));

            this.post('sureasship_void_return', {
                order_id: $button.data('order-id'),
                return_id: String($button.data('return-id'))
            })
                .done(function (response) {
                    if (response.success) {
                        if (response.data && response.data.carrier_unconfirmed) {
                            window.alert(response.data.message);
                        }
                        window.location.reload();
                        return;
                    }
                    window.alert(errorMessage(response));
                    SureAsShip.clearBusy($button, t('void_return', 'Void Return'));
                })
                .fail(function () {
                    window.alert(t('error'));
                    SureAsShip.clearBusy($button, t('void_return', 'Void Return'));
                });
        },

        toggleBreakdown: function (e) {
            e.preventDefault();

            var $toggle = $(e.currentTarget);
            var $details = $toggle.siblings('.sureasship-breakdown-details');
            var expanded = $toggle.attr('aria-expanded') === 'true';

            $details.toggleClass('sureasship-hidden', expanded);
            $toggle.attr('aria-expanded', expanded ? 'false' : 'true');
            $toggle.find('.dashicons')
                .toggleClass('dashicons-arrow-down-alt2', expanded)
                .toggleClass('dashicons-arrow-up-alt2', !expanded);
        },

        // ==================
        // Settings: boxes
        // ==================

        newBoxRow: function () {
            var $table = $('#sureasship-boxes-list');
            var index = $table.find('tr').length;
            var template = $('#sureasship-box-row-template').html();
            return $(template.replace(/\{\{INDEX\}\}/g, index));
        },

        addBox: function (e) {
            e.preventDefault();
            var $row = this.newBoxRow();
            $('#sureasship-boxes-list').append($row);
            $row.find('input[type="text"]').first().trigger('focus');
        },

        deleteBox: function (e) {
            e.preventDefault();

            var $row = $(e.currentTarget).closest('tr');
            var boxName = $row.find('input[name*="[name]"]').val() || t('this_box', 'this box');

            if (window.confirm(format(t('confirm_delete_box', 'Delete "%s"?'), boxName))) {
                $row.remove();
                SureAsShip.reindex('#sureasship-boxes-list tr', /woocommerce_sureasship_boxes\[\d+\]/, 'woocommerce_sureasship_boxes');
                $('.sureasship-add-box').trigger('focus');
            }
        },

        addCarrierBoxes: function (e) {
            e.preventDefault();

            var self = this;
            var carrierBoxes = [];
            try {
                carrierBoxes = JSON.parse($('#sureasship-default-boxes').text());
            } catch (err) {
                window.alert(t('error'));
                return;
            }

            var existing = {};
            $('#sureasship-boxes-list input[name*="[id]"]').each(function () {
                existing[$(this).val()] = true;
            });

            carrierBoxes.forEach(function (box) {
                if (existing[box.id]) {
                    return;
                }
                var $row = self.newBoxRow();
                $row.find('input[name*="[name]"]').val(box.name);
                $row.find('input[name*="[id]"]').val(box.id);
                $row.find('input[name*="[length]"]').val(box.length);
                $row.find('input[name*="[width]"]').val(box.width);
                $row.find('input[name*="[height]"]').val(box.height);
                $row.find('input[name*="[max_weight]"]').val(box.max_weight);
                // Offered, not chosen: the merchant ticks the boxes they really have.
                $row.find('input[name*="[enabled]"]').prop('checked', false);
                $('#sureasship-boxes-list').append($row);
            });

            window.alert(t('boxes_added'));
        },

        toggleAllBoxes: function (e) {
            $('#sureasship-boxes-list input[type="checkbox"]').prop('checked', $(e.currentTarget).prop('checked'));
        },

        reindex: function (rowSelector, pattern, base) {
            $(rowSelector).each(function (index) {
                $(this).attr('data-index', index);
                $(this).find('input, select').each(function () {
                    var name = $(this).attr('name');
                    if (name) {
                        $(this).attr('name', name.replace(pattern, base + '[' + index + ']'));
                    }
                });
            });
        },

        // ==================
        // Settings: origin locations
        // ==================

        addOrigin: function (e) {
            e.preventDefault();

            var $list = $('#sureasship-origins-list');
            var index = $list.find('.sureasship-origin-card').length;
            var template = $('#sureasship-origin-template').html();
            var $card = $(template.replace(/\{\{INDEX\}\}/g, index));

            $list.append($card);
            $card.find('.sureasship-origin-name-input').trigger('focus');
        },

        deleteOrigin: function (e) {
            e.preventDefault();

            var $card = $(e.currentTarget).closest('.sureasship-origin-card');

            if ($('#sureasship-origins-list .sureasship-origin-card').length <= 1) {
                window.alert(t('need_one_location'));
                return;
            }
            if ($card.hasClass('is-default')) {
                window.alert(t('cannot_delete_default'));
                return;
            }

            var name = $card.find('.sureasship-origin-name-input').val() || t('this_location', 'this location');
            if (window.confirm(format(t('confirm_delete_location', 'Delete "%s"?'), name))) {
                $card.remove();
                SureAsShip.reindex('#sureasship-origins-list .sureasship-origin-card', /sureasship_origins\[\d+\]/, 'sureasship_origins');
                $('.sureasship-add-origin').trigger('focus');
            }
        },

        toggleOrigin: function (e) {
            e.preventDefault();

            var $toggle = $(e.currentTarget);
            var $body = $toggle.closest('.sureasship-origin-card').find('.sureasship-origin-body');
            var expanded = $toggle.attr('aria-expanded') === 'true';

            $body.toggleClass('sureasship-hidden', expanded);
            $toggle.attr('aria-expanded', expanded ? 'false' : 'true');
            $toggle.find('.dashicons')
                .toggleClass('dashicons-arrow-down-alt2', expanded)
                .toggleClass('dashicons-arrow-up-alt2', !expanded);
        },

        updateOriginTitle: function (e) {
            var $input = $(e.currentTarget);
            $input.closest('.sureasship-origin-card').find('.sureasship-origin-name').text($input.val() || t('location', 'Location'));
        },

        setDefaultOrigin: function (e) {
            var $checkbox = $(e.currentTarget);
            if (!$checkbox.prop('checked')) {
                return;
            }

            var $card = $checkbox.closest('.sureasship-origin-card');

            $('#sureasship-origins-list .sureasship-origin-card').each(function () {
                $(this).removeClass('is-default');
                $(this).find('input[name*="[is_default]"]').val('0');
                $(this).find('.sureasship-default-badge').remove();
                $(this).find('.sureasship-set-default-origin').not($checkbox).prop('checked', false).closest('.form-field').removeClass('sureasship-hidden');
            });

            $card.addClass('is-default');
            $card.find('input[name*="[is_default]"]').val('1');
            $('<span class="sureasship-default-badge"></span>').text(t('default', 'Default')).prependTo($card.find('.sureasship-origin-title'));
            $checkbox.closest('.form-field').addClass('sureasship-hidden');
        }
    };

    $(function () {
        SureAsShip.init();
    });

})(jQuery);
