/**
 * WAL-49: suspend the Walley iframe while a coupon is applied or cancelled, and resume it afterwards.
 * resume() makes Walley load the updated checkout (cart, and with the custom delivery adapter, the delivery
 * methods and their fees), so a coupon that only changes shipping is shown in the iframe too.
 */
define([
    'mage/utils/wrapper',
    'Webbhuset_CollectorCheckout/js/iframe'
], function (wrapper, collectorIframe) {
    'use strict';

    return function (couponAction) {
        var wrapped = wrapper.wrap(couponAction, function (originalAction) {
            var args = Array.prototype.slice.call(arguments, 1),
                result;

            if (!window.collector || !window.collector.checkout || !window.collector.checkout.api) {
                return originalAction.apply(this, args);
            }

            collectorIframe.suspend();
            try {
                result = originalAction.apply(this, args);
            } catch (e) {
                collectorIframe.forceResume();
                throw e;
            }

            // forceResume: a totals estimate that finishes first must not use up this action's resume
            if (result && typeof result.always === 'function') {
                result.always(function () {
                    collectorIframe.forceResume();
                });
            } else {
                collectorIframe.forceResume();
            }

            return result;
        });

        // Keep Magento's hooks (registerDataModifier, registerSuccessCallback, registerFailCallback, ...)
        Object.keys(couponAction).forEach(function (key) {
            if (!Object.prototype.hasOwnProperty.call(wrapped, key)) {
                wrapped[key] = couponAction[key];
            }
        });

        return wrapped;
    };
});
