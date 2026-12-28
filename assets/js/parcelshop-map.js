/**
 * MyGLS Parcelshop Selector using Official GLS Map Widget
 * Documentation: https://map.gls-hungary.com/widget/
 */
(function($) {
    'use strict';

    const WIDGET_TAG = 'gls-dpm-dialog';
    const WIDGET_IDS = ['mygls-parcelshop-widget', 'mygls-parcelshop-widget-classic', 'mygls-checkout-widget'];
    const OPEN_TIMEOUT = 10000;

    let selectedParcelshop = null;
    let widgetScript = null;
    let widgetScriptAttempts = 0;
    let openTimer = null;

    $(document).ready(function() {
        connectWidget();
        initShippingAddressToggle();

        // The parcelshop section is redrawn by WooCommerce AJAX
        $(document.body).on('updated_checkout', connectWidget);

        $(document).on('click', '.mygls-select-parcelshop', function(e) {
            e.preventDefault();
            openWidget();
        });
    });

    /**
     * Shared reference, so attaching it again to the same element has no effect.
     * @param {CustomEvent} event
     */
    function handleWidgetChange(event) {
        handleParcelshopSelection(event.detail);
    }

    /**
     * Locate the GLS widget element in the current DOM.
     * @returns {HTMLElement|null}
     */
    function findWidgetElement() {
        for (const id of WIDGET_IDS) {
            const element = document.getElementById(id);
            if (element) {
                return element;
            }
        }

        return document.querySelector(WIDGET_TAG);
    }

    /**
     * Start loading the map if the page has a GLS parcelshop selector.
     * With home delivery there is none, so nothing is downloaded.
     */
    function connectWidget() {
        const element = findWidgetElement();

        if (!element) {
            return;
        }

        element.addEventListener('change', handleWidgetChange);
        loadWidgetScript();
    }

    /**
     * Load the official GLS widget once
     */
    function loadWidgetScript() {
        if (widgetScript || customElements.get(WIDGET_TAG)) {
            return;
        }

        widgetScriptAttempts++;

        const script = document.createElement('script');
        script.type = 'module';
        // Browsers may remember a failed module, so a retry needs a different URL
        script.src = myglsCheckout.widgetUrl + (widgetScriptAttempts > 1 ? '?retry=' + widgetScriptAttempts : '');
        script.onerror = function() {
            console.error('GLS map widget could not be loaded');
            script.remove();
            widgetScript = null;

            if (openTimer) {
                failOpening();
            }
        };

        widgetScript = script;
        document.head.appendChild(script);
    }

    /**
     * Open the map, waiting for the widget if it is still loading
     */
    function openWidget() {
        if (openTimer) {
            return;
        }

        if (customElements.get(WIDGET_TAG)) {
            showMap();
            return;
        }

        showMessage(myglsCheckout.i18n.mapLoading, false);
        openTimer = window.setTimeout(failOpening, OPEN_TIMEOUT);
        connectWidget();

        customElements.whenDefined(WIDGET_TAG).then(function() {
            // Not waiting any more: the customer has already got the error message
            if (openTimer) {
                stopWaiting();
                showMap();
            }
        });
    }

    function showMap() {
        try {
            findWidgetElement().showModal();
            showMessage('', false);
        } catch (error) {
            console.error('Error opening GLS widget:', error);
            showMessage(myglsCheckout.i18n.mapError, true);
        }
    }

    function stopWaiting() {
        window.clearTimeout(openTimer);
        openTimer = null;
    }

    function failOpening() {
        stopWaiting();
        showMessage(myglsCheckout.i18n.mapError, true);
    }

    /**
     * Show a status message under the parcelshop button; empty text removes it
     */
    function showMessage(text, isError) {
        $('.mygls-parcelshop-message').remove();

        if (text) {
            $('<p class="mygls-parcelshop-message" role="status"></p>')
                .toggleClass('mygls-parcelshop-message--error', isError)
                .text(text)
                .insertAfter('.mygls-select-parcelshop');
        }
    }

    /**
     * Handle parcelshop selection from widget
     * @param {Object} detail - Selected parcelshop data from event.detail
     *
     * Expected structure based on GLS documentation:
     * {
     *   "id": "1011-ALPHAZOOKF",
     *   "name": "Alpha Zoo Batthyány tér",
     *   "contact": {
     *     "countryCode": "HU",
     *     "postalCode": "1011",
     *     "city": "Budapest I. kerület",
     *     "address": "Batthyány tér 5-6.",
     *     "name": "Ügyfélszolgálat",
     *     "email": "ugyfelszolgalat@alphazoo.hu"
     *   }
     * }
     */
    function handleParcelshopSelection(detail) {
        if (!detail || !detail.id) {
            console.error('Invalid parcelshop data received');
            return;
        }

        // Transform GLS widget data format to our internal format
        selectedParcelshop = {
            id: detail.id,
            name: detail.name,
            address: formatAddress(detail.contact),
            city: detail.contact.city || '',
            zip: detail.contact.postalCode || '',
            countryCode: detail.contact.countryCode || '',
            contactName: detail.contact.name || '',
            contactEmail: detail.contact.email || ''
        };

        // Update hidden fields (both specific ID and class-based for multiple instances)
        $('#mygls_parcelshop_id, .mygls-parcelshop-id-field').val(selectedParcelshop.id);
        $('#mygls_parcelshop_data, .mygls-parcelshop-data-field').val(JSON.stringify(selectedParcelshop));

        // Update display
        updateSelectedDisplay(selectedParcelshop);

        // Save to session, then refresh the checkout
        saveToSession(selectedParcelshop);
    }

    /**
     * Format address from contact object
     * @param {Object} contact - Contact information from GLS widget
     * @returns {string} Formatted address
     */
    function formatAddress(contact) {
        const parts = [];

        if (contact.address) {
            parts.push(contact.address);
        }
        if (contact.postalCode && contact.city) {
            parts.push(contact.postalCode + ' ' + contact.city);
        } else if (contact.city) {
            parts.push(contact.city);
        } else if (contact.postalCode) {
            parts.push(contact.postalCode);
        }

        return parts.join(', ');
    }

    /**
     * Update the selected parcelshop display
     * @param {Object} parcelshop - Selected parcelshop data
     */
    function updateSelectedDisplay(parcelshop) {
        const $selector = $('.mygls-parcelshop-selector');
        let $display = $selector.find('.mygls-selected-parcelshop');
        let $helpText = $selector.find('.mygls-help-text');

        // Remove help text if present
        if ($helpText.length > 0) {
            $helpText.fadeOut(200, function() {
                $(this).remove();
            });
        }

        if ($display.length === 0) {
            const displayHtml =
                '<div class="mygls-selected-parcelshop mygls-slide-in">' +
                    '<div class="mygls-selected-icon">' +
                        '<svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' +
                            '<polyline points="20 6 9 17 4 12"></polyline>' +
                        '</svg>' +
                    '</div>' +
                    '<div class="mygls-selected-info">' +
                        '<strong>' + escapeHtml(parcelshop.name) + '</strong>' +
                        '<small>' + escapeHtml(parcelshop.address) + '</small>' +
                    '</div>' +
                '</div>';

            $selector.find('.mygls-parcelshop-trigger').append(displayHtml);
        } else {
            // Update existing display with animation
            $display.fadeOut(150, function() {
                $display.find('.mygls-selected-info strong').text(parcelshop.name);
                $display.find('.mygls-selected-info small').text(parcelshop.address);
                $display.addClass('mygls-slide-in').fadeIn(200);

                setTimeout(function() {
                    $display.removeClass('mygls-slide-in');
                }, 400);
            });
        }
    }

    /**
     * Save selected parcelshop to session
     * @param {Object} parcelshop - Parcelshop data
     */
    function saveToSession(parcelshop) {
        $.ajax({
            url: myglsCheckout.ajaxUrl,
            type: 'POST',
            data: {
                action: 'mygls_save_parcelshop',
                nonce: myglsCheckout.nonce,
                parcelshop: JSON.stringify(parcelshop)
            },
            success: function(response) {
                if (response.success) {
                    $(document.body).trigger('update_checkout');
                } else {
                    console.error('Failed to save parcelshop to session');
                }
            },
            error: function() {
                console.error('AJAX error saving parcelshop');
            }
        });
    }

    /**
     * Escape HTML to prevent XSS
     * @param {string} text - Text to escape
     * @returns {string} Escaped text
     */
    function escapeHtml(text) {
        if (!text) return '';

        const map = {
            '&': '&amp;',
            '<': '&lt;',
            '>': '&gt;',
            '"': '&quot;',
            "'": '&#039;'
        };
        return String(text).replace(/[&<>"']/g, function(m) {
            return map[m];
        });
    }

    /**
     * Initialize shipping address toggle
     * Hides shipping address fields when parcelshop delivery is selected
     */
    function initShippingAddressToggle() {
        // For classic checkout
        $(document.body).on('change', 'input[name^="shipping_method"]', function() {
            toggleShippingAddress();
        });

        // Also check on page load
        $(document.body).on('updated_checkout', function() {
            toggleShippingAddress();
        });

        // Initial check
        toggleShippingAddress();
    }

    /**
     * Toggle shipping address visibility based on selected shipping method
     */
    function toggleShippingAddress() {
        // Get enabled parcelshop methods from localized data
        const enabledMethods = myglsCheckout.enabledMethods || [];

        if (!enabledMethods || enabledMethods.length === 0) {
            return;
        }

        // Check if a parcelshop-enabled method is selected
        let isParcelshopSelected = false;
        $('input[name^="shipping_method"]:checked').each(function() {
            const selectedMethod = $(this).val();

            enabledMethods.forEach(function(method) {
                if (selectedMethod.indexOf(method) !== -1) {
                    isParcelshopSelected = true;
                }
            });
        });

        // Hide/show shipping address fields
        const $shippingAddressFields = $('.woocommerce-shipping-fields, .shipping_address, #ship-to-different-address-checkbox');

        if (isParcelshopSelected) {
            // Hide shipping address fields for parcelshop delivery
            $shippingAddressFields.slideUp(300);

            // Uncheck "ship to different address" if applicable
            $('#ship-to-different-address-checkbox input').prop('checked', false).trigger('change');

            // Add a notice explaining why fields are hidden
            if ($('.mygls-shipping-notice').length === 0) {
                $('.woocommerce-shipping-fields').before(
                    '<div class="mygls-shipping-notice woocommerce-info">' +
                    '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align: middle; margin-right: 5px;">' +
                    '<circle cx="12" cy="12" r="10"></circle>' +
                    '<line x1="12" y1="16" x2="12" y2="12"></line>' +
                    '<line x1="12" y1="8" x2="12.01" y2="8"></line>' +
                    '</svg>' +
                    'A rendelését a kiválasztott GLS csomagpontba szállítjuk. Szállítási cím megadása nem szükséges.' +
                    '</div>'
                );
            }
        } else {
            // Show shipping address fields for normal delivery
            $shippingAddressFields.slideDown(300);

            // Remove notice
            $('.mygls-shipping-notice').remove();
        }
    }

})(jQuery);
