jQuery(function ($) {

    // The SDK copies .hostedfield rules from these stylesheets into the card field
    // iframes. The plugin's CSS is the inline style WordPress prints for the
    // blink-pg-hostedfields handle; the rest is the SDK's own default selector.
    const HOSTEDFIELD_STYLESHEET = '#blink-pg-hostedfields-inline-css, link.hostedfield[rel=stylesheet], style.hostedfield';

    const targetDiv = '.payment_box.payment_method_blink';
    const creditContainer = '[data-blink-credit]';
    const orderForm = 'form[id="order_review"]';

    const getCreditContainer = () => jQuery(targetDiv).find(creditContainer).first();

    const getHostedFormInstance = () => {
        if (!jQuery.fn.hostedForm || !jQuery(orderForm).length) {
            return null;
        }

        try {
            return jQuery(orderForm).hostedForm('instance') || null;
        } catch (error) {
            return null;
        }
    };

    const hostedFieldsMounted = () => {
        return getCreditContainer().find('iframe').length > 0;
    };

    const serializedDataHasValue = (serializedData, fieldName) => {
        const pairs = serializedData ? serializedData.split('&') : [];

        for (let i = 0; i < pairs.length; i++) {
            const pair = pairs[i].split('=');
            const name = decodeURIComponent((pair.shift() || '').replace(/\+/g, ' '));
            const value = decodeURIComponent(pair.join('=').replace(/\+/g, ' '));

            if (name === fieldName && value) {
                return true;
            }
        }

        return false;
    };

    const collectCreditCardData = () => {
        const $orderForm = jQuery(orderForm);
        const $creditContainer = getCreditContainer();
        const requiredFormFields = [
            'paymentToken',
            'paymenttoken',
            'type',
            'merchantID',
            'customer_name',
            'customer_email',
            'customer_address',
            'customer_postcode',
            'device_timezone',
            'device_capabilities',
            'device_accept_language',
            'device_screen_resolution',
            'remote_address',
            'device_ip_address',
            'payment_by',
            'intent_id',
            'intent_expiry_date'
        ];
        const fields = [];

        const addField = function () {
            if (!this.name || this.disabled || fields.indexOf(this) !== -1) {
                return;
            }

            fields.push(this);
        };

        $creditContainer.find(':input[name]').each(addField);
        $orderForm.find(':input[name]').filter(function () {
            return requiredFormFields.indexOf(this.name) !== -1;
        }).each(addField);

        return $(fields).serialize();
    };

    const ensureCreditCardDataField = () => {
        const $orderForm = jQuery(orderForm);
        if ($orderForm.find('input[name="credit-card-data"]').length) {
            return;
        }

        const $paymentBox = jQuery(targetDiv);
        ($paymentBox.length ? $paymentBox : $orderForm).append($('<input>', {
            type: 'hidden',
            name: 'credit-card-data',
            id: 'credit-card-data',
            value: ''
        }));
    };

    const initialiseHostedFields = () => {
        const $creditContainer = getCreditContainer();
        const $orderForm = jQuery(orderForm);
        if (!$creditContainer.length || !$orderForm.length || !jQuery.fn.hostedForm || hostedFieldsMounted() || $creditContainer.data('blink-hosted-form-initialising')) {
            return;
        }

        $creditContainer.data('blink-hosted-form-initialising', true);

        const auto = {
            autoSetup: true,
            autoSubmit: false,
            stylesheet: HOSTEDFIELD_STYLESHEET,
            classes: {
                invalid: 'error'
            }
        };

        try {
            const hostedForm = getHostedFormInstance();
            if (hostedForm && typeof hostedForm.autoSetup === 'function') {
                hostedForm.autoSetup();
            } else {
                $orderForm.hostedForm(auto);
            }
        } catch (error) {
            console.error("An error occurred:", error);
        }

        window.setTimeout(function () {
            if (!hostedFieldsMounted()) {
                $creditContainer.removeData('blink-hosted-form-initialising');
            }
        }, 1000);
    };

    $(window).on('load', function() {

        var selectedMethod = $('input[name="payment_method"]:checked').val();

        if (selectedMethod === 'blink') {
            getFields(selectedMethod, '');
        }

    });

    // Listen to the change event of payment method selection
    $('form#order_review').on('change', 'input[name="payment_method"]', function() {
        var selectedMethod = $('input[name="payment_method"]:checked').val();
        getFields(selectedMethod, '');
        
    });

    $(document).on('change', 'input[name="switchPayment"]', function() {
        var paymentBy = '';
        var selectedMethod = $('input[name="payment_method"]:checked').val();

        if ($('input#credit-card').is(':checked')) {
            paymentBy = 'credit-card';
        }
        if ($('input#direct-debit').is(':checked')) {
            paymentBy = 'direct-debit';
        }
        if ($('input#open-banking').is(':checked')) {
            paymentBy = 'open-banking';
        } 

        getFields(selectedMethod, paymentBy);

    });

    const getFields = (selectedMethod = '', paymentBy = '') => {
        // Only Blink loads fields here, and only that load unblocks the form, so
        // blocking for another gateway would leave its Pay for order button stuck.
        if (selectedMethod !== 'blink') {
            $(orderForm).unblock();
            return;
        }

        $(orderForm).block({
            message: null,
            overlayCSS: {
                background: '#fff',
                opacity: 0.6
            }
        });

        if (selectedMethod === 'blink') {
            // Prepare AJAX request
            $.ajax({
                url: blink_pg_order_params.ajaxurl,
                type: 'POST',
                data: {
                    action: 'blink_pg_payment_fields',
                    security: blink_pg_order_params.security,
                    payment_method: selectedMethod,
                    order: blink_pg_order_params.order_id,
                    payment_by: paymentBy
                },
                success: function(response) {
                    if (response.success) {
                        $.when( effect(response.data.html) ).done(function() {
                            jQuery(document.body).trigger('update');
                        });
                    } else {
                        $(orderForm).unblock();
                        console.error('Failed to load payment fields.');
                    }
                },
                error: function(error) {
                    $(orderForm).unblock();
                    console.error('AJAX error:', error);
                }

            });
        }

    }

    $(document.body).on('update', function() {

        document.querySelectorAll('#gpay-button-online-api-id').forEach(el => el.remove());
        
        var paymentBy = $(this).find('input[name=payment_by]').val();
        window.blinkWalletSubmit.install(document.querySelector(orderForm));

        var screen_width = (window && window.screen ? window.screen.width : '0');
        var screen_height = (window && window.screen ? window.screen.height : '0');
        var screen_depth = (window && window.screen ? window.screen.colorDepth : '0');
        var language = (window && window.navigator ? (window.navigator.language ? window.navigator
            .language : window.navigator.browserLanguage) : '');
        var java = (window && window.navigator ? navigator.javaEnabled() : false);
        var timezone = (new Date()).getTimezoneOffset();

         $(this).find('input[name=customer_name]').val(blink_pg_order_params.billing_first_name + ' ' + blink_pg_order_params.billing_last_name );
         $(this).find('input[name=customer_email]').val(blink_pg_order_params.billing_email );
         $(this).find('input[name=customer_address]').val(blink_pg_order_params.billing_address_1  + ', ' + blink_pg_order_params.billing_address_2 );
         $(this).find('input[name=customer_postcode]').val(blink_pg_order_params.billing_postcode );
         $(this).find('input[name=device_timezone]').val(timezone);
         $(this).find('input[name=device_capabilities]').val('javascript' + (java ? ',java' : ''));
         $(this).find('input[name=device_accept_language]').val(language);
         $(this).find('input[name=device_screen_resolution]').val(screen_width + 'x' + screen_height + 'x' +
            screen_depth);
         $(this).find('input[name=remote_address]').val(blink_pg_order_params.remoteAddress);
         $(this).find('input[name=device_ip_address]').val(blink_pg_order_params.remoteAddress);

        setupApplePayButtonObserver();
        setupWalletLayoutObserver();

        if (paymentBy == 'credit-card') {
            var $creditContainer = getCreditContainer();
            if (!$creditContainer.length) {
                jQuery(orderForm).unblock();
                return;
            }

            window.blinkCardFormFields.concealBillingFields($creditContainer);
            initialiseHostedFields();
            
        }

        if($(this).find('[id="blinkGooglePay"]').length){
            var scriptElement = document.querySelector('#blinkGooglePay script[src="https://pay.google.com/gp/p/js/pay.js"]');
                
                if (scriptElement) {   
                    // Extract the onload attribute value
                    var onloadValue = scriptElement.getAttribute('onload');                        
                    // Execute the onload function call
                    setTimeout(function() {
                        try{
                            eval(onloadValue);
                        }catch(err){

                        }
                    }, 1000);
                } else {
                    console.error('Script element not found.');
                }
        }

        $(orderForm).unblock(); 

    });

    $(document).on('click', '#place_order', async function(e) {
        // Leave the click alone for other gateways. Some, like Klarna, take over
        // the pay-for-order button themselves.
        if ($(orderForm).find('input[name="payment_method"]:checked').val() !== 'blink') {
            return;
        }

        e.preventDefault();
        $(orderForm).block({ 
            message: null,
            overlayCSS: {
                background: '#fff',
                opacity: 0.6
            }
        });
        
        var paymentBy = $(orderForm).find('input[name=payment_by]').val();
        if(paymentBy === 'google-pay' || paymentBy === 'apple-pay') {
            paymentBy = $('input[name="switchPayment"]:checked').val();
            $(orderForm).find('input[name=payment_by]').val(paymentBy);
        }

        if(paymentBy === 'credit-card'){

            try {
                if (!getCreditContainer().length) {
                    $(orderForm).unblock();
                    alert('There was an issue processing the payment. Please try again.');
                    return false;
                }

                initialiseHostedFields();
                const hostedForm = getHostedFormInstance();
                if (!hostedForm) {
                    $(orderForm).unblock();
                    alert('There was an issue processing the payment. Please try again.');
                    return false;
                }
          
                // Retrieve the payment details
                const paymentDetails = await hostedForm.getPaymentDetails();
                console.log('Payment details:', paymentDetails);
          
                if (paymentDetails) {
                  // Check if the payment was successful
                  if (paymentDetails.success) {
                    const paymentToken = paymentDetails.paymentToken;
                    console.log('Payment token:', paymentToken);
                    if (!paymentToken) {
                        $(orderForm).unblock();
                        alert('There was an issue processing the payment. Please try again.');
                        return false;
                    }

                    // Set the payment token in a hidden input field (or another required field)
                    window.blinkWalletSubmit.prepareCardPaymentToken(document.querySelector(orderForm));
                    hostedForm.addPaymentToken(paymentToken);

                    ensureCreditCardDataField();
                    const $paymentData = collectCreditCardData();

                    if (!serializedDataHasValue($paymentData, 'paymentToken') && !serializedDataHasValue($paymentData, 'paymenttoken')) {
                        $(orderForm).unblock();
                        alert('There was an issue processing the payment. Please try again.');
                        return false;
                    }

                    $('#credit-card-data').val($paymentData);
    
                    // Submit the main form
                    document.querySelector(orderForm).submit();
                  } else {
    
                    $(orderForm).unblock(); 
    
                    // Show an alert if payment was unsuccessful
                    alert(paymentDetails.message);
                  }
                }
              } catch (error) {
                $(orderForm).unblock(); 
    
                console.error('Error retrieving payment details:', error);
                alert('There was an issue processing the payment. Please try again.');
              }

        } else {
            document.querySelector(orderForm).submit();
        }

        
    });


    var effect = function(html) {
        return $(targetDiv).empty().html(html);;
    };
    
    jQuery(document).on('click', '#gpay-button-online-api-id', function() {
        const form = document.querySelector(orderForm);
        window.blinkWalletSubmit.install(form);
        window.blinkWalletSubmit.setActiveWallet(form, 'google');
    });
    
        // Define a function to set up the observer and check for the Apple Pay button
    function setupApplePayButtonObserver() {
        window.blinkWalletSubmit.observeApplePayButton(function () {
            return document.querySelector(orderForm);
        });
    }

    // Remove WooCommerce's Apple Pay column after Blink removes its ineligible button.
    function setupWalletLayoutObserver() {
        document.querySelectorAll('[data-blink-wallet="apple"]').forEach(function(appleWallet) {
            if (appleWallet.dataset.blinkWalletObserved === 'true') {
                return;
            }

            appleWallet.dataset.blinkWalletObserved = 'true';

            window.blinkWalletSubmit.observeApplePayButtonRemoval(appleWallet, function() {
                const walletRow = appleWallet.closest('[data-blink-wallet-row]');
                appleWallet.remove();
                if (walletRow && !walletRow.querySelector('[data-blink-wallet]')) {
                    walletRow.remove();
                }
            });
        });
    }
    

});
