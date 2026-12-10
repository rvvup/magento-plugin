define([
    'Rvvup_Payments/js/view/payment/method-renderer/rvvup-method',
    'ko',
    'Magento_Checkout/js/model/payment/additional-validators',
    'Rvvup_Payments/js/view/payment/methods/place-order-helpers',
    'Rvvup_Payments/js/model/checkout/payment/pay-by-bank-sdk',
    'domReady!'
], function (
    Component,
    ko,
    additionalValidators,
    placeOrderHelpers,
    payByBankSdk
) {
    'use strict';

    if (!payByBankSdk.supported) {
        return Component.extend({
            canRender: function () {
                return false;
            },
        });
    }

    return Component.extend({
        defaults: {
            templates: {
                // The SDK registers <rvvup-widget> and renders the pay by bank info page itself.
                rvvupIframeSrcTemplate: 'Rvvup_Payments/payment/method/pay-by-bank/widget',
                rvvupPlaceOrderTemplate: 'Rvvup_Payments/payment/method/pay-by-bank/place-order',
            },
        },

        initialize: function () {
            this._super();
            let self = this;
            this.formReady = ko.observable(false);
            // The SDK element is created before Place Order, which is only offered once it is ready to submit.
            payByBankSdk.payByBankPromise.then(function (payByBank) {
                self.formReady(!!payByBank);
            });
            return this;
        },

        canRender: function () {
            return payByBankSdk.available;
        },

        getSubmitPayByBankId: function () {
            return 'submit-pay-by-bank';
        },

        submitPayByBank: function () {
            if (!this.formReady() || !placeOrderHelpers.validate(this, additionalValidators)) {
                return;
            }
            this.formReady(false);
            payByBankSdk.submit(this);
        }
    });
});
