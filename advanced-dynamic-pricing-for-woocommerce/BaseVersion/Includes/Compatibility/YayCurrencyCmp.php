<?php

namespace ADP\BaseVersion\Includes\Compatibility;

use ADP\BaseVersion\Includes\Context;
use ADP\BaseVersion\Includes\Context\Currency;
use ADP\BaseVersion\Includes\Context\CurrencyController;
use ADP\BaseVersion\Includes\WC\WcShippingRateFacade;
use Yay_Currency\Helpers\YayCurrencyHelper;

defined('ABSPATH') or exit;

/**
 * Plugin Name: YayCurrency
 * Author: YayCommerce
 *
 * @see https://wordpress.org/plugins/yaycurrency
 */
class YayCurrencyCmp
{

    /**
     * @var Context
     */
    protected $context;

    /**
     * @var array
     */
    private $convertedCurrency = array();

    /**
     * @var array
     */
    private $applyCurrency = array();

    public function __construct($deprecated = null)
    {
        $this->loadRequirements();
    }

    public function loadRequirements()
    {
        if (! did_action('plugins_loaded')) {
            _doing_it_wrong(
                __FUNCTION__, sprintf(
                    /* translators: Message about the load order*/
                esc_html__(
                        '%1$s should not be called earlier the %2$s action.',
                        'advanced-dynamic-pricing-for-woocommerce'
                    ), 'load_requirements', 'plugins_loaded'
                ), esc_html(WC_ADP_VERSION)
            );
        }

        if(!$this->isActive()) {
            return;
        }

        $this->convertedCurrency = YayCurrencyHelper::converted_currency();

        if(method_exists('\Yay_Currency\Helpers\YayCurrencyHelper', 'detect_current_currency')) {
            $this->applyCurrency     = YayCurrencyHelper::detect_current_currency();
        } else if(method_exists('\Yay_Currency\Helpers\YayCurrencyHelper', 'get_apply_currency')) {
            $this->applyCurrency = YayCurrencyHelper::get_apply_currency($this->convertedCurrency);
        }
    }

    public function isActive()
    {
        return function_exists('Yay_Currency\\plugin_init');
    }

    public function prepareHooks()
    {
        if ($this->isActive()) {
            $this->removeShippingCostConversion();

            if (!did_action('wp_loaded')) {
                add_action('wp_loaded', array($this, 'removeShippingCostConversion'));
            }

            add_action('wp', function () {
                if (is_cart()) {
                    $yayCurrency = \Yay_Currency\Engine\FEPages\WooCommerceCurrency::get_instance();

                    $hooks = \Yay_Currency\Helpers\YayCurrencyHelper::get_product_price_hooks();

                    if (method_exists(\Yay_Currency\Helpers\SupportHelper::class, 'get_filters_priority'))
                        $price_priority = \Yay_Currency\Helpers\SupportHelper::get_filters_priority();
                    else
                        $price_priority = \Yay_Currency\Helpers\SupportHelper::get_product_prices_filters_priority();

                    foreach ($hooks as $hook) {
                        remove_filter($hook, [$yayCurrency, 'custom_raw_price'], $price_priority, 2);
                    }
                }
            }, 999);

            add_filter('wc_price_args', array($this, 'filterAjaxPriceArgs'), 90);
            add_filter('adp_converted_shipping_rate', array($this, 'roundShippingRate'), 10, 2);
            add_filter(
                'yay_currency_is_original_product_price',
                array($this, 'skipConvertedProductPrice'),
                PHP_INT_MAX,
                3
            );

        }
    }

    /**
     *
     * @param \WC_Shipping_Rate $rate
     * @param CurrencyController $controller
     * @return \WC_Shipping_Rate
     */
    public function roundShippingRate($rate, CurrencyController $controller)
    {
        if (!$rate instanceof \WC_Shipping_Rate
            || $controller->getCurrentCurrency()->getCode() === $controller->getDefaultCurrency()->getCode()
            || !is_callable([YayCurrencyHelper::class, 'round_price_by_currency'])
            || apply_filters('yay_currency_will_not_round_shipping_cost', false)
        ) {
            return $rate;
        }

        $currencyData = $this->getCurrencyData($controller->getCurrentCurrency()->getCode());
        $cost = (float) $rate->get_cost();

        if (!$currencyData || $cost <= 0) {
            return $rate;
        }

        $roundedCost = max(0.0, (float) YayCurrencyHelper::round_price_by_currency($cost, $currencyData));
        if ($roundedCost === $cost) {
            return $rate;
        }

        $wrapper = new WcShippingRateFacade($rate);
        $wrapper->setNewCost($roundedCost);

        return $wrapper->getRate();
    }

    public function removeShippingCostConversion()
    {
        $yayCurrency = \Yay_Currency\Engine\FEPages\WooCommerceCurrency::get_instance();

        foreach (array('change_shipping_cost', 'woocommerce_package_rates') as $method) {
            $callback = array($yayCurrency, $method);
            $priority = has_filter('woocommerce_package_rates', $callback);
            if ($priority !== false) {
                remove_filter('woocommerce_package_rates', $callback, $priority);
            }
        }
    }


    public function getCurrencyData($currencyCode)
    {
        if(method_exists('\Yay_Currency\Helpers\YayCurrencyHelper', 'filtered_by_currency_code')) {
            $applyCurrency = YayCurrencyHelper::filtered_by_currency_code($currencyCode, $this->convertedCurrency);
        } else if(method_exists('\Yay_Currency\Helpers\YayCurrencyHelper', 'get_currency_by_currency_code')) {
            $applyCurrency = YayCurrencyHelper::get_currency_by_currency_code($currencyCode, $this->convertedCurrency);
        }
        return $applyCurrency;
    }

    protected function getDefaultCurrency()
    {
        $defaultCurrency = get_option('woocommerce_currency');
        return $this->getCurrency($defaultCurrency);
    }

    protected function getCurrency($code)
    {
        $applyCurrency = $this->getCurrencyData($code);
        $rate = YayCurrencyHelper::get_rate_fee($applyCurrency);
        return new Currency($code, get_woocommerce_currency_symbol($code), $rate);
    }

    protected function getCurrentCurrency()
    {
        $currentCurrency = $this->applyCurrency['currency'];
        return $this->getCurrency($currentCurrency);
    }

    public function modifyContext(Context $context)
    {
        $this->context = $context;
        $this->context->currencyController = new CurrencyController($this->context, $this->getDefaultCurrency());

        $is_checkout = $this->isCheckoutPage();
        $is_checkout_different_currency = (int) get_option( 'yay_currency_checkout_different_currency', 0 );

        if (!$is_checkout || $is_checkout_different_currency === 1) {
            $this->context->currencyController->setCurrentCurrency($this->getCurrentCurrency());
        }

        $controller = $this->context->currencyController;
        $roundConvertedPrice = function ($price, $product, Currency $currency) use ($controller) {
            if ($price === '' || $price === null) {
                return $price;
            }

            if ($currency->getCode() === $controller->getDefaultCurrency()->getCode()) {
                return $price;
            }

            $currencyData = $this->getCurrencyData($currency->getCode());

            if (!$currencyData || !isset($currencyData['roundingType']) || $currencyData['roundingType'] === 'disabled') {
                return $price;
            }

            return YayCurrencyHelper::round_price_by_currency(
                (float) $price,
                $currencyData
            );
        };

        $controller->setCustomProductPriceCallback($roundConvertedPrice);
        $controller->setCustomProductRegularPriceCallback($roundConvertedPrice);

        $controller->setCustomProductSalePriceCallback(
            function ($price, $product, Currency $currency) use ($controller, $roundConvertedPrice) {
                if ($price === '' || $price === null) {
                    return null;
                }

                if ($currency->getCode() === $controller->getDefaultCurrency()->getCode()) {
                    return (float) $price;
                }

                $convertedPrice = (float) $price * $controller->getRate();

                return $roundConvertedPrice($convertedPrice, $product, $currency);
            }
        );
    }

    protected function isCheckoutPage() {
        if (function_exists('is_checkout') && is_checkout()) {
            return true;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only check of which WooCommerce internal ajax action is running, no data is processed
        if (isset($_GET['wc-ajax']) && sanitize_text_field(wp_unslash($_GET['wc-ajax'])) === 'update_order_review') {
            return true;
        }

        $checkout_page_id = wc_get_page_id('checkout');
        $request_uri = isset($_SERVER['REQUEST_URI']) ? esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'])) : '';
        if ($checkout_page_id && strpos($request_uri, get_page_uri($checkout_page_id)) !== false) {
            return true;
        }

        return false;
    }

    public function skipConvertedProductPrice($skip, $price, $product)
    {
        if ($product instanceof \WC_Product && $product->get_meta('adp_price_converted')) {
            return true;
        }

        return $skip;
    }

    public function filterAjaxPriceArgs($args)
    {
        if (!wp_doing_ajax()) {
            return $args;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $action = isset($_REQUEST['action']) && is_string($_REQUEST['action'])
            ? sanitize_text_field(wp_unslash($_REQUEST['action']))
            : '';

        if (!in_array($action, array('get_price_product_with_bulk_table', 'adp_calculate_several_products',), true)) {
            return $args;
        }

        if (!$this->context || !isset($this->context->currencyController)) {
            return $args;
        }

        $currency = $this->context->currencyController->getCurrentCurrency();

        if ($currency) {
            $args['currency'] = $currency->getCode();
        }

        return $args;
    }
}
