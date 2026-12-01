(function () {
    var language = window.adpWpmlCouponLabels && window.adpWpmlCouponLabels.language;
    if (language && window.wp && window.wp.apiFetch) {
        window.wp.apiFetch.use(function (options, next) {
            var path = options.path || options.url || '';
            if (/(^|\/)wc\/store\//.test(path)) {
                options = Object.assign({}, options, {
                    headers: Object.assign({}, options.headers, { 'X-ADP-WPML-Language': language })
                });
            }
            return next(options);
        });
    }

    if (!window.wc || !window.wc.blocksCheckout ||
        typeof window.wc.blocksCheckout.registerCheckoutFilters !== 'function') {
        return;
    }

    window.wc.blocksCheckout.registerCheckoutFilters('adp-wpml', {
        coupons: function (coupons, extensions) {
            var labels = extensions && extensions.adp && extensions.adp.coupon_labels;
            var pageLabels = window.adpWpmlCouponLabels && window.adpWpmlCouponLabels.coupon_labels;
            labels = Array.isArray(labels) ? labels : [];
            pageLabels = Array.isArray(pageLabels) ? pageLabels : [];
            if (!labels.length && !pageLabels.length) {
                return coupons;
            }

            return coupons.map(function (coupon) {
                var translated = labels.find(function (entry) {
                    return entry.code === coupon.code;
                });
                var isAdpCoupon = ['adp_discount', 'adp_fixed_cart_item', 'wdp_percent_limit_coupon']
                    .indexOf(coupon.discount_type) !== -1;
                if (!translated && isAdpCoupon) {
                    translated = pageLabels.find(function (entry) {
                        return entry.code === coupon.code;
                    });
                }
                return translated ? Object.assign({}, coupon, { label: translated.label }) : coupon;
            });
        }
    });
})();
