<?php

namespace ADP\BaseVersion\Includes\Compatibility;

use WPDesk\FlexibleSubscriptions\HookProvider\Cart\RecurrentCartAdder;

defined('ABSPATH') or exit;

/**
 * Plugin Name: Flexible Subscriptions
 * Author: WP Desk
 *
 * @see https://wpdesk.net/products/flexible-subscriptions-recurring-shipping/
 */
class FlexibleSubscriptionsCmp
{
    protected static $calculatingRecurring = false;

    /**
     * @var bool
     */
    protected $isActive;

    protected $cartAdder;

    public function __construct()
    {
        $this->loadRequirements();
    }

    public function loadRequirements()
    {
        if (!did_action('plugins_loaded')) {
            /* translators: Message about the load order */
            _doing_it_wrong(__FUNCTION__, sprintf(esc_html__('%1$s should not be called earlier the %2$s action.',
                'advanced-dynamic-pricing-for-woocommerce'), 'loadRequirements', 'plugins_loaded'), esc_html(WC_ADP_VERSION));
        }

        $this->isActive = class_exists(RecurrentCartAdder::class) && did_action('fsub/initialized') > 0;
        if ($this->isActive) {
            $this->cartAdder = $this->getCartAdder();
        }
    }

    public function isActive(): bool
    {
        return $this->isActive;
    }

    /**
     * @return RecurrentCartAdder|null
     */
    protected function getCartAdder()
    {
        global $wp_filter;

        if ($this->cartAdder) {
            return $this->cartAdder;
        }

        if (!isset($wp_filter['woocommerce_calculate_totals'])) {
            return null;
        }

        foreach ($wp_filter['woocommerce_calculate_totals']->callbacks as $callbacks) {
            foreach ($callbacks as $callback) {
                $fn = $callback['function'];
                if (is_array($fn) && $fn[0] instanceof RecurrentCartAdder && $fn[1] === 'add_recurrent_items_to_cart') {
                    return $fn[0];
                }
            }
        }

        return null;
    }

    public function isRecurringCartCalculation(): bool
    {
        return self::$calculatingRecurring
            || ($this->getCartAdder() !== null && doing_action('woocommerce_calculate_totals'));
    }

    public function addCalculationPriceFilters(): array
    {
        $adder = $this->getCartAdder();
        $added = [];
        if (!$adder) {
            return $added;
        }

        $callback = [$adder, 'set_subscription_prices_for_calculation'];
        foreach (['woocommerce_product_get_price', 'woocommerce_product_variation_get_price'] as $tag) {
            if (has_filter($tag, $callback) === false) {
                add_filter($tag, $callback, 100, 2);
                $added[] = [$tag, $callback];
            }
        }

        return $added;
    }

    public function updateRecurringTotals(\WC_Cart $cart)
    {
        $adder = $this->getCartAdder();
        if (!$adder || self::$calculatingRecurring || $this->isRecurringCartCalculation()) {
            return;
        }

        $items = $cart->get_cart_contents();
        $copyPrices = static function ($recurringCart) use ($cart, $items) {
            if ($recurringCart === $cart) {
                return;
            }

            foreach ($recurringCart->cart_contents as $index => $item) {
                $key = $item['key'] ?? null;
                if ($key !== null && isset($items[$key]['data'])) {
                    $recurringCart->cart_contents[$index]['data'] = clone $items[$key]['data'];
                }
            }
        };

        self::$calculatingRecurring = true;
        add_action('woocommerce_before_calculate_totals', $copyPrices, PHP_INT_MAX);
        try {
            $adder->add_recurrent_items_to_cart($cart);
        } finally {
            remove_action('woocommerce_before_calculate_totals', $copyPrices, PHP_INT_MAX);
            self::$calculatingRecurring = false;
        }
    }
}
