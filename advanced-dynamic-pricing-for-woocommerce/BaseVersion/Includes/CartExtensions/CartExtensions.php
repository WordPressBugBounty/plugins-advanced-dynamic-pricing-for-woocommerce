<?php


namespace ADP\BaseVersion\Includes\CartExtensions;

use ADP\BaseVersion\Includes\Compatibility\Wpml\WpmlCmp;
use ADP\BaseVersion\Includes\Context;
use ADP\BaseVersion\Includes\Database\Repository\RuleRepository;
use ADP\BaseVersion\Includes\Database\Repository\RuleRepositoryInterface;
use ADP\BaseVersion\Includes\WC\WcAdpMergedCouponHelper;
use ADP\BaseVersion\Includes\WC\WcCartItemFacade;
use WC_Coupon;

defined('ABSPATH') or exit;

class CartExtensions
{
    /**
     * @var Context
     */
    protected $context;

    /**
     * @var RuleRepositoryInterface
     */
    protected $ruleRepository;

    private $couponNamesByCode;

    /**
     * @param null $deprecated
     */
    public function __construct($deprecated = null)
    {
        $this->context        = adp_context();
        $this->ruleRepository = new RuleRepository();
    }

    public function withContext(Context $context)
    {
        $this->context = $context;
    }

    public function withRuleRepository(RuleRepositoryInterface $repository)
    {
        $this->ruleRepository = $repository;
        $this->couponNamesByCode = null;
    }

    public function hideCouponWordInTotals()
    {
        add_filter('woocommerce_cart_totals_coupon_label', [$this, 'translateDiscountCouponLabel'], 10, 2);

        if ($this->context->getOption('hide_coupon_word_in_totals')) {
            /**
             * Same hook is added by Settings::__construct().
             * In this case hook is fired during http/https requests.
             */
            add_filter(
                'woocommerce_cart_totals_coupon_label',
                array($this, 'hookWoocommerceCartTotalsCouponLabel'),
                5,
                2
            );
        }
    }

    /**
     * @param string $html
     * @param WC_Coupon $wcCoupon
     *
     * @return string
     */
    public function hookWoocommerceCartTotalsCouponLabel($html, $wcCoupon)
    {
        if ($this->context->isUseMergedCoupons()) {
            $mergedCoupon = WcAdpMergedCouponHelper::loadOfCoupon($wcCoupon);

            if ($mergedCoupon->hasAdpPart()) {
                $html = $mergedCoupon->getCode();
            }
        } else {
            if ($wcCoupon->get_virtual() && ($adpMeta = $wcCoupon->get_meta('adp', true))) {
                if (!empty($adpMeta['parts']) && count($adpMeta['parts']) < 2) {
                    $adp_coupon = array_pop($adpMeta['parts']);
                    $html = $adp_coupon->getLabel();
                } else {
                    $html = $wcCoupon->get_code();
                }
            }
        }

        return $html;
    }

    public function translateDiscountCouponLabel($html, $wcCoupon)
    {
        $translation = $this->getTranslatedCouponLabel($wcCoupon);
        if ($translation === null) {
            return $html;
        }

        $code = $wcCoupon->get_code('edit');
        $displayLabel = $this->hookWoocommerceCartTotalsCouponLabel($code, $wcCoupon);
        foreach (array_unique([$displayLabel, $code, esc_html($displayLabel), esc_html($code)]) as $source) {
            $length = strlen($source);
            if ($length && substr($html, -$length) === $source) {
                return substr($html, 0, -$length) . esc_html($translation);
            }
        }

        return $html;
    }

    public function getTranslatedCouponLabel(WC_Coupon $coupon, $language = null): ?string
    {
        if (!WpmlCmp::canTranslateRuleStrings() || $coupon->get_id()) {
            return null;
        }

        $code = wc_format_coupon_code($coupon->get_code('edit'));
        if ($code === '' || (!$coupon->get_virtual() && (
            !WC()->cart || !in_array($code, WC()->cart->get_applied_coupons(), true)
        ))) {
            return null;
        }

        $namesByCode = $this->getCouponNamesByCode();
        $names = $namesByCode[$code] ?? [];
        $suffix = '';
        if (!$names && !$this->context->isUseMergedCoupons() && preg_match('/^(.+)_(\d+)$/', $code, $match)) {
            $names = $namesByCode[$match[1]] ?? [];
            $suffix = ' #' . ((int)$match[2] + 1);
        }

        $translations = [];
        foreach ($names as [$ruleId, $field, $name]) {
            $translation = WpmlCmp::translateRuleString($ruleId, $field, $name, $language);
            if ($translation === $name) {
                return null;
            }
            $translations[$translation] = true;
        }

        return count($translations) === 1 ? (string)key($translations) . $suffix : null;
    }

    private function getCouponNamesByCode(): array
    {
        if ($this->couponNamesByCode === null) {
            $this->couponNamesByCode = [];
            foreach ($this->ruleRepository->getRules(['active_only' => true]) as $rule) {
                foreach (WpmlCmp::getRuleCouponNames($rule) as $field => $name) {
                    $this->couponNamesByCode[wc_format_coupon_code($name)][] = [$rule->id, $field, $name];
                }
            }
        }
        return $this->couponNamesByCode;
    }

    public function getFrontendCouponLabels($language): array
    {
        if (!WpmlCmp::canTranslateRuleStrings()) {
            return [];
        }

        $labels = [];
        foreach (array_keys($this->getCouponNamesByCode()) as $code) {
            $coupon = new WC_Coupon();
            $coupon->set_code((string)$code);
            $coupon->set_virtual(true);
            $translation = $this->getTranslatedCouponLabel($coupon, $language);
            if ($translation !== null) {
                $labels[] = ['code' => (string)$code, 'label' => wp_specialchars_decode(wp_strip_all_tags($translation))];
            }
        }
        return $labels;
    }

    public function installCouponLabelBlocks()
    {
        woocommerce_store_api_register_endpoint_data([
            'endpoint' => \Automattic\WooCommerce\StoreApi\Schemas\V1\CartSchema::IDENTIFIER,
            'namespace' => 'adp',
            'data_callback' => [$this, 'getBlockCouponLabels'],
            'schema_callback' => static function () {
                return [
                    'coupon_labels' => [
                        'type' => 'array',
                        'readonly' => true,
                        'items' => [
                            'type' => 'object',
                            'properties' => ['code' => ['type' => 'string'], 'label' => ['type' => 'string']],
                        ],
                    ],
                ];
            },
        ]);

        add_action('wp_enqueue_scripts', function () {
            if (!WpmlCmp::canTranslateRuleStrings()) {
                return;
            }

            if (is_cart() || is_checkout() || has_block('woocommerce/cart') || has_block('woocommerce/checkout')) {
                wp_enqueue_script(
                    'adp-wpml-coupon-labels',
                    WC_ADP_PLUGIN_URL . '/BaseVersion/assets/js/wpml-coupon-labels.js',
                    ['wc-blocks-checkout', 'wp-api-fetch'],
                    WC_ADP_VERSION . '.' . filemtime(WC_ADP_PLUGIN_PATH . 'BaseVersion/assets/js/wpml-coupon-labels.js'),
                    true
                );
                $language = apply_filters('wpml_current_language', null);
                wp_localize_script('adp-wpml-coupon-labels', 'adpWpmlCouponLabels', [
                    'language' => $language,
                    'coupon_labels' => $this->getFrontendCouponLabels($language),
                ]);
            }
        }, 20);
    }

    public function getBlockCouponLabels(): array
    {
        $labels = [];
        $language = null;
        if (isset($_SERVER['HTTP_X_ADP_WPML_LANGUAGE'])) {
            $requestedLanguage = sanitize_text_field(wp_unslash($_SERVER['HTTP_X_ADP_WPML_LANGUAGE']));
            if (preg_match('/^[a-zA-Z0-9_-]{1,35}$/', $requestedLanguage)) {
                $language = $requestedLanguage;
            }
        }
        if (WC()->cart) {
            foreach (WC()->cart->get_applied_coupons() as $code) {
                $translation = $this->getTranslatedCouponLabel(new WC_Coupon($code), $language);
                if ($translation !== null) {
                    $labels[] = ['code' => (string)$code, 'label' => wp_specialchars_decode(wp_strip_all_tags($translation))];
                }
            }
        }
        return ['coupon_labels' => $labels];
    }

    public function removeDeleteLinkForAdpCoupons()
    {
        add_filter('woocommerce_cart_totals_coupon_html', array($this, 'hookWoocommerceCartTotalsCouponHtml'), 10, 3);
    }

    /**
     * @param string $couponHtml
     * @param WC_Coupon $wcCoupon
     * @param string $discountAmountHtml
     *
     * @return string
     */
    public function hookWoocommerceCartTotalsCouponHtml($couponHtml, $wcCoupon, $discountAmountHtml)
    {
        /** @var WC_Coupon $wcCoupon */
        if ($this->context->isUseMergedCoupons()) {
            $mergedCoupon = WcAdpMergedCouponHelper::loadOfCoupon($wcCoupon);

            if ($mergedCoupon->hasAdpPart() && !$mergedCoupon->hasRuleTriggerPart()) {
                $couponHtml = preg_replace('#<a(.*?)class="woocommerce-remove-coupon"(.*?)</a>#', '', $couponHtml);
            }
        } else {
            if ($wcCoupon->get_virtual() && $wcCoupon->get_meta('adp', true)) {
                $couponHtml = preg_replace('#<a(.*?)class="woocommerce-remove-coupon"(.*?)</a>#', '', $couponHtml);
            }
        }

        return $couponHtml;
    }

    /**
     * Additional css class for free item line
     */
    public function attachCssClassToGiftedCartItems()
    {
        add_filter('woocommerce_cart_item_class', array($this, 'hookWoocommerceCartItemClass'), 10, 3);
    }

    /**
     * @param string $strClasses
     * @param array $cartItem
     * @param string $cartItemKey
     *
     * @return string
     */
    public function hookWoocommerceCartItemClass($strClasses, $cartItem, $cartItemKey)
    {
        $classes = explode(' ', $strClasses);
        if ( ! empty($cartItem['wdp_gifted'])) {
            $classes[] = 'wdp_free_product';
        }

        if ( ! empty($cartItem['wdp_rules']) && (float)$cartItem['data']->get_price() == 0) {
            $classes[] = 'wdp_zero_cost_product';
        }

        return implode(' ', $classes);
    }

    public function fillCartItemWhenOrderAgain()
    {
        add_filter(
            'woocommerce_order_again_cart_item_data',
            array($this, 'hookWoocommerceOrderAgainCartItemData'),
            10,
            3
        );
    }

    /**
     * @param array $cartItem
     * @param \WC_Order_Item $item
     * @param \WC_Order $order
     *
     * @return array mixed
     */
    public function hookWoocommerceOrderAgainCartItemData($cartItem, $item, $order)
    {
        if (
            apply_filters(
                'wdp_order_again_cart_item_load_with_order_deals',
                false,
                $cartItem,
                $item,
                $order)
        ) {
            $rules = $item->get_meta('_wdp_rules');
            if ( ! empty($rules)) {
                $cartItem['wdp_rules']     = $rules;
                $cartItem['wdp_immutable'] = true;
            }
        }

        return $cartItem;
    }

    /**
     * To enqueue script which forcing the cart update after calculating shipping in the cart or the checkout page.
     */
    public function forceCartUpdateForShipping()
    {
        add_action('wp_print_styles', array($this, 'hookWpPrintStylesForCartUpdate'));
    }

    public function hookWpPrintStylesForCartUpdate()
    {
        $baseVersionUrl = WC_ADP_PLUGIN_URL . "/BaseVersion/";

        if(!$this->context->is($this->context::WC_CHECKOUT_PAGE) && !$this->context->is($this->context::WC_CART_PAGE)) {
            return;
        }

        if ($this->ruleRepository->hasActiveRulesDependOnShipping()) {
            wp_enqueue_script(
                'wdp_update_cart',
                $baseVersionUrl . 'assets/js/update-cart.js',
                array('wc-cart'),
                WC_ADP_VERSION, true
            );
        }
    }

    public function readOnlyPriceForFreeProducts()
    {
        if ($this->context->getOption('readonly_price_for_free_products')) {
            add_filter('woocommerce_cart_item_quantity', function ($productQuantity, $cartItemKey, $cartItem) {
                $wcCartItem = new WcCartItemFacade($this->context, $cartItem, $cartItemKey);

                if ($wcCartItem->isFreeItem()) {
                    $productQuantity = sprintf(
                        '%1$s <input type="hidden" name="cart[%2$s][qty]" value="%1$s" />',
                        $cartItem['quantity'],
                        $cartItemKey
                    );
                }

                return $productQuantity;
            }, 10, 3);
        }
    }
}
