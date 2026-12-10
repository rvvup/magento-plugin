define([
    'ko',
    'Magento_Checkout/js/model/full-screen-loader',
    'Magento_Checkout/js/action/set-shipping-information',
    'Magento_Checkout/js/model/quote',
    'Magento_Customer/js/model/customer',
    'Magento_Checkout/js/model/error-processor',
    'Rvvup_Payments/js/action/checkout/payment/create-payment-session',
    'Magento_Checkout/js/model/payment/additional-validators',
    'Rvvup_Payments/js/view/payment/methods/place-order-helpers',
    'Rvvup_Payments/js/model/checkout/payment/card-appearance',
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
    additionalValidators,
    placeOrderHelpers,
    cardAppearance,
    $t
) {
    'use strict';

    /**
     * The Rvvup card SDK instance and its lifecycle handlers, shared by the card renderer and the
     * saved card (vault) renderer. RequireJS evaluates this module once, so the instance and the
     * handlers below exist exactly once however many renderers use them.
     */

    // Without the SDK (blocked or failed script) or a checkout token, don't offer card.
    if (!window.rvvup_sdk || !rvvup_parameters.checkout || !rvvup_parameters.checkout.token) {
        console.error("Card not loaded as the Rvvup SDK or the checkout token is missing.");
        return {supported: false};
    }

    const DECLINED_CODE = 'declined';
    const SAVED_TOKEN_NOT_FOUND_CODE = 'saved_token_not_found';
    const SAVED_CARDS_UNAVAILABLE_CODE = 'saved_cards_unavailable';
    const BANK_SWITCHER_SELECT = 'select';
    const BANK_SWITCHER_CANCEL = 'cancel';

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
     * Whether the shopper chose a bank in the card form's bank switcher, so the payment is a pay by bank one.
     * Like the SDK element, it is kept here, not in a renderer, as Magento re-creates the renderer.
     */
    let payByBankSelected = ko.observable(false);

    /**
     * Retry before hiding the method so a transient failure at page load does not
     * take card away from the shopper for the whole checkout session.
     */
    function createCardPaymentMethod(remainingRetries) {
        return window.rvvup_sdk.createPaymentMethod("CARD", {
            checkoutSessionKey: rvvup_parameters.checkout.token,
            total: getQuoteTotal(),
            appearance: cardAppearance(),
        }).catch(e => {
            if (remainingRetries > 0) {
                return new Promise(resolve => setTimeout(resolve, 2000))
                    .then(() => createCardPaymentMethod(remainingRetries - 1));
            }
            available(false);
            console.error("Error creating Card payment method", e);
        });
    }

    let cardPromise = createCardPaymentMethod(2);

    /**
     * The SDK accumulates event listeners and fires "ready" only once, while Magento can
     * re-create the renderer whenever the payment list re-renders. Handlers are therefore
     * registered exactly once here and delegate to the active component instance, and the
     * one-shot ready event is captured in a promise so every render can await it and mount.
     *
     * The active component is whichever renderer the shopper last submitted from (or mounted the
     * card form in), as only that one can show the outcome.
     */
    let activeComponent = null;

    /**
     * The shopper waits on the payment from the moment they submit the card until they are
     * redirected, but the create payment session call takes the loader down again as soon as it
     * returns and the SDK then spends several seconds on the 3DS device check before it shows a
     * challenge, leaving the checkout looking idle. The loader is therefore held from here for
     * the whole journey and only taken down while the challenge is asking for shopper input.
     *
     * Magento's loader is reference counted, so it is held through a single outstanding
     * start/stop pair, which lets the create payment session call raise and drop its own count
     * underneath without the loader ever disappearing.
     */
    let paymentInProgress = false;
    let loaderHeld = false;

    function holdLoader() {
        if (loaderHeld) {
            return;
        }
        loaderHeld = true;
        loader.startLoader();
    }

    function releaseLoader() {
        if (!loaderHeld) {
            return;
        }
        loaderHeld = false;
        loader.stopLoader(true);
    }

    function startPayment() {
        paymentInProgress = true;
        holdLoader();
    }

    function endPayment() {
        paymentInProgress = false;
        releaseLoader();
    }

    /**
     * The SDK renders the 3DS challenge into #challengeFrameContainer and emits no event for
     * it, so the container is watched directly.
     */
    function isChallengeOpen() {
        return document.getElementById('challengeIframe') !== null;
    }

    let challengeOpen = false;

    new MutationObserver(function () {
        if (isChallengeOpen() === challengeOpen) {
            return;
        }
        challengeOpen = !challengeOpen;
        if (challengeOpen) {
            releaseLoader();
            return;
        }
        if (paymentInProgress) {
            holdLoader();
        }
    }).observe(document.body, {childList: true, subtree: true});

    let cardReadyPromise = cardPromise.then(function (card) {
        return new Promise(function (resolve) {
            if (!card) {
                return;
            }
            card.on("ready", () => resolve(card));
        });
    });

    function getFailureMessage(code) {
        switch (code) {
            case DECLINED_CODE:
                return $t('Your payment was declined. Please try again or use a different card.');
            case SAVED_TOKEN_NOT_FOUND_CODE:
                return $t('This saved card can no longer be used. Please use a different card.');
            case SAVED_CARDS_UNAVAILABLE_CODE:
                return $t('Saved cards are currently unavailable. Please use a different card.');
            default:
                return $t('Payment %1').replace('%1', code || $t('failed'));
        }
    }

    cardPromise.then(function (card) {
        if (!card) {
            return;
        }
        card.on("validate", async () => {
            let valid = placeOrderHelpers.validate(activeComponent, additionalValidators);
            if (!valid) {
                endPayment();
                activeComponent.formReady(true);
            }
            return valid;
        });
        card.on("beforePaymentAuth", async () => {
            return await beforePayment(activeComponent);
        });
        card.on("paymentAuthorized", () => {
            paymentAuthorized();
        });
        card.on("paymentCaptured", () => {
            paymentAuthorized();
        });
        card.on("paymentFailed", (data) => {
            endPayment();
            activeComponent.formReady(true);
            errorProcessor.process({
                    responseText: JSON.stringify({message: getFailureMessage(data && data.code)})
                },
                activeComponent.messageContainer);
        });
        card.on("bankSwitcherClick", (data) => {
            if (data && data.action === BANK_SWITCHER_SELECT) {
                payByBankSelected(true);
            } else if (data && data.action === BANK_SWITCHER_CANCEL) {
                payByBankSelected(false);
            }
        });
        card.on("error", (err) => {
            console.error("Card payment error", err);
            endPayment();
            activeComponent.formReady(true);
            errorProcessor.process({
                    responseText:
                        JSON.stringify({message: $t('Something went wrong processing the card payment.')})
                },
                activeComponent.messageContainer);
        });
    });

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
            endPayment();
            component.formReady(true);
            return false;
        }
    }

    function paymentAuthorized() {
        loader.startLoader();
        window.location.href = $redirectUrl;
    }

    return {
        supported: true,
        available: available,
        payByBankSelected: payByBankSelected,
        cardPromise: cardPromise,
        cardReadyPromise: cardReadyPromise,
        getQuoteTotal: getQuoteTotal,
        startPayment: startPayment,
        endPayment: endPayment,
        populateGuestEmail: populateGuestEmail,
        setActiveComponent: function (component) {
            activeComponent = component;
        }
    };
});
