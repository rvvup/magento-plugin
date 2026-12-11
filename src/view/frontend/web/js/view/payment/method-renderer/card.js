define([
        'Rvvup_Payments/js/view/payment/method-renderer/rvvup-method',
    'ko',
    'Magento_Customer/js/model/customer',
    'Magento_Checkout/js/model/payment/additional-validators',
    'Rvvup_Payments/js/view/payment/methods/place-order-helpers',
    'Rvvup_Payments/js/model/checkout/payment/card-sdk',
    'Rvvup_Payments/js/model/checkout/payment/pay-by-bank-sdk',

    'domReady!'
    ], function (
        Component,
        ko,
        customer,
        additionalValidators,
        placeOrderHelpers,
        cardSdk,
        payByBankSdk
    ) {
        'use strict';

    if (!cardSdk.supported) {
        return Component.extend({
            canRender: function () {
                return false;
            },
        });
    }

        return Component.extend({
            defaults: {
                templates: {
                    rvvupPlaceOrderTemplate: 'Rvvup_Payments/payment/method/card/place-order',
                },
            },

            initialize: function () {
                this._super();
                this.formReady = ko.observable(false);
                this.savePaymentMethod = ko.observable(false);
                return this;
            },

            showSaveCard: function () {
                return !this.isPayByBankSelected() && customer.isLoggedIn() &&
                    !!(rvvup_parameters.settings &&
                        rvvup_parameters.settings.card &&
                        rvvup_parameters.settings.card.savedCardsEnabled);
            },

            getData: function () {
                return {
                    method: this.getCode(),
                    additional_data: {
                        save_payment_method: this.savePaymentMethod()
                    }
                };
            },

            canRender: function () {
                return cardSdk.available;
            },

            /**
             * The shopper chose a bank in the card form's bank switcher, and pay by bank can take the payment.
             * Then Place Order is pay by bank's own button, in place of the card one.
             */
            isPayByBankSelected: function () {
                return cardSdk.payByBankSelected() && payByBankSdk.supported && payByBankSdk.available();
            },

            getSubmitPayByBankId: function () {
                return 'submit-card-pay-by-bank';
            },

            /**
             * Submits the pay by bank element with this renderer's message container and button state, but the
             * pay by bank payment method, so the payment session is a pay by bank one and so is the order. The
             * SDK carries the bank chosen in the switcher over to the pay by bank element.
             */
            submitPayByBank: function () {
                if (!this.formReady() || !placeOrderHelpers.validate(this, additionalValidators)) {
                    return;
                }
                this.formReady(false);
                payByBankSdk.submit({
                    messageContainer: this.messageContainer,
                    formReady: this.formReady,
                    getData: function () {
                        return {method: payByBankSdk.paymentMethodCode, additional_data: null};
                    }
                });
            },

            mountCardForm: function () {
                let self = this;
                cardSdk.setActiveComponent(this);
                cardSdk.cardReadyPromise.then(async function (card) {
                    card.update({paymentRequest: {total: cardSdk.getQuoteTotal()}});
                    await card.mount({selector: "#rvvup-card-form-container"});
                    self.formReady(true);
                });
            },

            submitCard: function () {
                if (!this.formReady() || !placeOrderHelpers.validate(this, additionalValidators)) {
                    return;
                }
                this.formReady(false);
                cardSdk.setActiveComponent(this);
                cardSdk.startPayment();
                cardSdk.cardPromise.then(function (card) {
                    card.update({paymentRequest: {total: cardSdk.getQuoteTotal()}});
                    card.submit();
                });
            }
        });


    }
);
