define([
    'ko',
    'Magento_Checkout/js/model/full-screen-loader',
    'Magento_Checkout/js/action/set-shipping-information',
    'Magento_Checkout/js/model/quote',
    'Magento_Customer/js/model/customer',
    'Magento_Checkout/js/model/error-processor',
    'Rvvup_Payments/js/action/checkout/payment/create-payment-session',
    'Rvvup_Payments/js/view/payment/methods/place-order-helpers',
    'mage/translate',
    'domReady!'
], function (
    ko,
    loader,
    setShippingInformation,
    quote,
    customer,
    errorProcessor,
    createPaymentSession,
    placeOrderHelpers,
    $t
) {
    'use strict';

    /**
     * The Rvvup pay by bank SDK element and its lifecycle handlers, shared by every renderer of the method.
     * RequireJS evaluates this module once, so the element and the handlers below exist exactly once however
     * many times Magento re-creates the renderer.
     */

    // Without the SDK (blocked or failed script) or a checkout token, don't offer pay by bank. There is no
    // fallback flow, an offered method that cannot start would only dead-end the shopper.
    if (!window.rvvup_sdk || !rvvup_parameters.checkout || !rvvup_parameters.checkout.token) {
        console.error("Pay by bank not loaded as the Rvvup SDK or the checkout token is missing.");
        return {supported: false};
    }

    const SDK_METHOD_NAME = 'PAY_BY_BANK';
    const PAYMENT_METHOD_CODE = 'rvvup_YAPILY';
    const CANCELED_CODE = 'canceled';
    const DECLINED_CODE = 'declined';
    const AMOUNT_OUT_OF_LIMIT_CODE = 'amount_out_of_limit';

    function getQuoteTotal()
    {
        let quoteTotals = quote.totals();
        let total = {amount: "0", currency: "GBP"};
        if (!quoteTotals) {
            return total;
        }
        if (quoteTotals.grand_total) {
            total.amount = quoteTotals.grand_total.toString();
        }
        if (quoteTotals.quote_currency_code) {
            total.currency = quoteTotals.quote_currency_code;
        }
        return total;
    }

    let available = ko.observable(true);

    /**
     * Retry before hiding the method so a transient failure at page load does not
     * take pay by bank away from the shopper for the whole checkout session.
     */
    function createPayByBankPaymentMethod(remainingRetries) {
        return window.rvvup_sdk.createPaymentMethod(SDK_METHOD_NAME, {
            checkoutSessionKey: rvvup_parameters.checkout.token,
            paymentRequest: {total: getQuoteTotal()},
        }).catch(e => {
            if (remainingRetries > 0) {
                return new Promise(resolve => setTimeout(resolve, 2000))
                    .then(() => createPayByBankPaymentMethod(remainingRetries - 1));
            }
            available(false);
            console.error("Error creating Pay by Bank payment method", e);
        });
    }

    /**
     * The element is created when the checkout renders, well before Place Order, as the SDK throws from
     * submit() when it is not ready. A method that is not enabled for the SDK is hidden.
     */
    let payByBankPromise = createPayByBankPaymentMethod(2).then(function (payByBank) {
        if (!payByBank) {
            return null;
        }
        return payByBank.canMakePayment().then(function (canMakePayment) {
            if (!canMakePayment) {
                available(false);
                console.error("The Pay by Bank payment method is not enabled.");
                return null;
            }
            return payByBank;
        }).catch(function (e) {
            available(false);
            console.error("Error checking the Pay by Bank payment method", e);
            return null;
        });
    });

    /**
     * The SDK accumulates event listeners while Magento can re-create the renderer whenever the payment list
     * re-renders. Handlers are therefore registered exactly once here and delegate to the active component
     * instance, which is whichever renderer the shopper last submitted from.
     */
    let activeComponent = null;

    function getFailureMessage(code) {
        switch (code) {
            case CANCELED_CODE:
                return $t('Payment canceled');
            case DECLINED_CODE:
                return $t('Your payment was declined. Please try again or use a different payment method.');
            case AMOUNT_OUT_OF_LIMIT_CODE:
                return $t('Pay by Bank is not available for this order amount. Please use a different payment method.');
            default:
                return $t('Payment %1').replace('%1', code || $t('failed'));
        }
    }

    function showError(message) {
        loader.stopLoader(true);
        // The SDK can report an error before the shopper has submitted from any renderer.
        if (!activeComponent) {
            console.error("Pay by Bank error before any submit: " + message);
            return;
        }
        activeComponent.formReady(true);
        errorProcessor.process({responseText: JSON.stringify({message: message})}, activeComponent.messageContainer);
    }

    payByBankPromise.then(function (payByBank) {
        if (!payByBank) {
            return;
        }
        payByBank.on("beforePaymentAuth", async () => {
            return await beforePayment(activeComponent);
        });
        payByBank.on("paymentAuthorized", () => {
            paymentAuthorized();
        });
        payByBank.on("paymentCaptured", () => {
            paymentAuthorized();
        });
        payByBank.on("paymentFailed", (data) => {
            showError(getFailureMessage(data && data.code));
        });
        payByBank.on("error", (err) => {
            console.error("Pay by Bank payment error", err);
            showError($t('Something went wrong processing the Pay by Bank payment.'));
        });
    });

    /**
     * Keep the element's total in step with the quote, as the SDK checks the order amount against the method's
     * limits when the payment is submitted.
     */
    quote.totals.subscribe(function () {
        payByBankPromise.then(function (payByBank) {
            if (payByBank) {
                updateTotal(payByBank);
            }
        });
    });

    function updateTotal(payByBank) {
        try {
            payByBank.update({paymentRequest: {total: getQuoteTotal()}});
        } catch (e) {
            console.error("Error updating the Pay by Bank total", e);
        }
    }

    let $redirectUrl = null;

    function populateGuestEmail() {
        if (customer.isLoggedIn() || quote.guestEmail) {
            return;
        }
        let email = document.getElementById('customer-email');
        if (email) {
            quote.guestEmail = email.value;
        }
    }

    /**
     * Creates the Rvvup payment session for the component's payment data and hands its id to the SDK.
     */
    async function beforePayment(component) {
        try {
            populateGuestEmail();
            if (placeOrderHelpers.shouldSaveShippingInformation()) {
                await setShippingInformation();
            }
            const response = await createPaymentSession(
                component.messageContainer,
                rvvup_parameters.checkout.id,
                component.getData()
            );

            $redirectUrl = response.redirect_url;
            return {paymentSessionId: response.payment_session_id};
        } catch (e) {
            errorProcessor.process({
                    responseText:
                        JSON.stringify({message: $t('Error creating payment, %1').replace('%1', e)})
                },
                component.messageContainer);
            console.error("Error creating payment", e);
            loader.stopLoader(true);
            component.formReady(true);
            return false;
        }
    }

    function paymentAuthorized() {
        loader.startLoader();
        window.location.href = $redirectUrl;
    }

    /**
     * Opens the Pay by Bank overlay for the component. The SDK calls beforePaymentAuth to create the payment
     * session first, and reports the outcome through its events.
     */
    function submit(component) {
        activeComponent = component;
        return payByBankPromise.then(function (payByBank) {
            updateTotal(payByBank);
            return payByBank.submit();
        }).catch(function (e) {
            console.error("Error submitting the Pay by Bank payment", e);
            showError($t('Something went wrong processing the Pay by Bank payment.'));
        });
    }

    return {
        supported: true,
        paymentMethodCode: PAYMENT_METHOD_CODE,
        available: available,
        payByBankPromise: payByBankPromise,
        submit: submit
    };
});
