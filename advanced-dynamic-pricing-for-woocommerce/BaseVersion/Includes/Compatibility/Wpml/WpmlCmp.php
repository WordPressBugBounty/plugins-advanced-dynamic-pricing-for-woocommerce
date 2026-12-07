<?php

namespace ADP\BaseVersion\Includes\Compatibility\Wpml;

use ADP\BaseVersion\Includes\Context;
use ADP\BaseVersion\Includes\Context\Currency;
use ADP\BaseVersion\Includes\Context\CurrencyController;
use ADP\BaseVersion\Includes\Core\Rule\Internationalization\RuleTranslator;
use ADP\BaseVersion\Includes\Core\Rule\Rule;
use ADP\BaseVersion\Includes\Database\Models\Rule as StoredRule;

defined('ABSPATH') or exit;

/**
 * Plugin Name: WPML - WooCommerce Multilingual
 * Author: OnTheGoSystems
 *
 * @see http://wpml.org/documentation/related-projects/woocommerce-multilingual/
 */
class WpmlCmp
{
    const RULE_STRING_DOMAIN = 'advanced-dynamic-pricing-for-woocommerce';

    public static function registerRuleStrings($ruleId, StoredRule $rule)
    {
        if (!$ruleId || !has_action('wpml_register_single_string')) {
            return;
        }

        foreach (self::getRuleCouponNames($rule) as $field => $name) {
            self::registerRuleString($ruleId, $field, $name);
        }

        self::mapRuleMessages($rule, static function ($field, $value) use ($ruleId) {
            self::registerRuleString($ruleId, $field, $value);
            return $value;
        });
    }

    public static function getRuleCouponNames(StoredRule $rule): array
    {
        $names = [];
        if (($rule->additional['is_replace'] ?? '') === 'on') {
            $names['discount-coupon'] = $rule->additional['replace_name'] ?? '';
        }
        if (($rule->additional['is_replace_free_products_with_discount'] ?? '') === 'on') {
            $names['gift-coupon'] = $rule->additional['free_products_replace_name'] ?? '';
        }
        foreach ((array)$rule->cartAdjustments as $index => $adjustment) {
            if (strpos($adjustment['type'] ?? '', 'discount__') === 0
                || strpos($adjustment['type'] ?? '', 'discount_repeatable') === 0) {
                $names["cart-coupon-$index"] = $adjustment['options'][1] ?? $adjustment['options']['coupon_code'] ?? '';
            }
        }
        return array_filter($names, static function ($name) {
            return is_string($name) && trim($name) !== '';
        });
    }

    public static function translateRuleMessages(StoredRule $rule): StoredRule
    {
        if (!self::canTranslateRuleStrings()) {
            return $rule;
        }
        return self::mapRuleMessages($rule, static function ($field, $value) use ($rule) {
            return self::translateRuleString($rule->id, $field, $value);
        });
    }

    private static function mapRuleMessages(StoredRule $rule, callable $map): StoredRule
    {
        $rule = clone $rule;
        $fields = [
            'bulkAdjustments' => ['table_message'],
            'advertising' => ['timer_message', 'discount_message', 'discount_message_cart_item',
                'long_discount_message', 'sale_badge', 'message_notice_discount', 'message_notice_coupon_not_apply'],
            'conditionMessage' => ['beginning_message', 'end_message'],
        ];
        foreach ($fields as $property => $keys) {
            foreach ($keys as $key) {
                if (isset($rule->{$property}[$key])) {
                    $rule->{$property}[$key] = $map("$property-$key", $rule->{$property}[$key]);
                }
            }
        }
        if (isset($rule->conditionMessage['total']['message'])) {
            $rule->conditionMessage['total']['message'] = $map('conditionMessage-total', $rule->conditionMessage['total']['message']);
        }
        foreach ($rule->conditionMessage['split'] ?? [] as $index => $entry) {
            if (isset($entry['message'])) {
                $rule->conditionMessage['split'][$index]['message'] = $map("conditionMessage-split-$index", $entry['message']);
            }
        }
        return $rule;
    }

    public static function registerRuleString($ruleId, $field, $value)
    {
        if ($ruleId && is_string($value) && $value !== '' && has_action('wpml_register_single_string')) {
            do_action('wpml_register_single_string', self::RULE_STRING_DOMAIN, "rule-$ruleId-$field", $value);
        }
    }

    public static function canTranslateRuleStrings(): bool
    {
        return has_filter('wpml_translate_single_string');
    }

    public static function translateRuleString($ruleId, $field, $value, $language = null)
    {
        if (!$ruleId || !is_string($value) || $value === '') {
            return $value;
        }

        return apply_filters('wpml_translate_single_string', $value, self::RULE_STRING_DOMAIN, "rule-$ruleId-$field", $language);
    }

    /**
     * @var \woocommerce_wpml|null
     */
    protected $wcWpml;

    /**
     * @var \SitePress|null
     */
    protected $sitepress;

    /**
     * @var WpmlObjectInternationalization
     */
    private $oi;

    public function __construct()
    {
        $this->loadRequirements();
    }

    public function replaceVariationDataStore() {
        if ( ! has_action('adp_replace_variation_data_store', '__return_false')) {
            add_filter('adp_replace_variation_data_store', '__return_false');
        }
    }

    public function modifyContext(Context $context)
    {
        if($this->sitepress) {
            $locale = $this->sitepress->get_locale($this->sitepress->get_this_lang());
            $context->setLanguage(new Context\Language($locale));

            $this->setCurrency($context);
        }

    }

    public function setCurrency(Context $context) {
        if (isset($this->wcWpml->multi_currency)) {
            $context->currencyController = new CurrencyController(
                $context,
                $this->getDefaultCurrency()
            );
            $context->currencyController->setCurrentCurrency($this->getCurrentCurrency());
        }
    }

    public function addFilterPreloadedListLanguages()
    {
        if ( ! has_action('wdp_preloaded_list_languages', [$this, 'preloadedListLanguages'])) {
            add_filter('wdp_preloaded_list_languages', [$this, 'preloadedListLanguages'], 10, 1);
        }
    }

    public function preloadedListLanguages($list)
    {
        if($this->sitepress) {
            $list = [];
            $languages = $this->sitepress->get_languages();
            foreach ($languages as $lang) {
                $list[] = [
                    'id'   => $lang['default_locale'],
                    'text' => $lang['english_name'],
                ];
            }
        }
        return $list;
    }

    public function isActiveWcWpml()
    {
        return ! is_null($this->wcWpml) && ($this->wcWpml instanceof \woocommerce_wpml);
    }

    public function isActiveSitepress()
    {
        return ! is_null($this->sitepress) && ($this->sitepress instanceof \SitePress);
    }

    /**
     * @param int $productId Product or variation ID.
     * @return int[]
     */
    public function getAllProductLanguageIds($productId): array
    {
        $productId = (int)$productId;
        if ($productId <= 0) {
            return [];
        }

        $productIds = [$productId];
        if (!$this->isActiveSitepress()) {
            return $productIds;
        }

        $postType = get_post_type($productId);
        if (!in_array($postType, ['product', 'product_variation'], true)) {
            return $productIds;
        }

        $elementType = apply_filters('wpml_element_type', $postType);
        $trid = apply_filters('wpml_element_trid', null, $productId, $elementType);
        if (!$trid) {
            return $productIds;
        }

        $translations = apply_filters('wpml_get_element_translations', null, $trid, $elementType);
        foreach (is_array($translations) ? $translations : [] as $translation) {
            $translatedId = is_object($translation) && isset($translation->element_id) ? (int)$translation->element_id : 0;
            if ($translatedId > 0 && get_post_type($translatedId) === $postType && get_post_status($translatedId) === 'publish') {
                $productIds[] = $translatedId;
            }
        }

        return wp_parse_id_list($productIds);
    }

    public function loadRequirements()
    {
        if (!did_action('plugins_loaded')) {
            /* translators: Message about the load order*/
            _doing_it_wrong(__FUNCTION__, sprintf(esc_html__('%1$s should not be called earlier the %2$s action.',
                'advanced-dynamic-pricing-for-woocommerce'), 'load_requirements', 'plugins_loaded'), esc_html(WC_ADP_VERSION));
        }

        $this->sitepress = isset($GLOBALS['sitepress']) ? $GLOBALS['sitepress'] : null;
        $this->wcWpml = isset($GLOBALS['woocommerce_wpml']) ? $GLOBALS['woocommerce_wpml'] : null;

        if ($this->sitepress) {
            $this->oi = new WpmlObjectInternationalization($this->sitepress->get_current_language());
        } else {
            $this->oi = null;
        }

        add_filter( 'wcml_load_multi_currency_in_ajax', "__return_true");
    }

    public function shouldTranslate()
    {
        return boolval(apply_filters('adp_should_translate_wpml', true));
    }

    /**
     * @return WpmlObjectInternationalization|null
     */
    public function getObjectInternationalization()
    {
        return $this->oi;
    }

    /**
     * @param Rule $rule
     *
     * @return Rule
     */
    public function changeRuleCurrency($rule): Rule
    {
        if (isset($this->wcWpml->multi_currency)) {
            $currency = $this->wcWpml->multi_currency->get_client_currency();
//            $rate     = $this->wcWpml->multi_currency->exchange_rate_services->get_currency_rate($currency);

            $rates = $this->wcWpml->multi_currency->get_exchange_rates();
            if (!isset($rates[$currency])) {
                return $rule;
            }
            $rate = floatval($rates[$currency]);

            if ($rate) {
                $rule = RuleTranslator::setCurrency($rule, $rate);
            }
        }

        return $rule;
    }

    /**
     * @return Currency|null
     * @throws \Exception
     */
    protected function getDefaultCurrency()
    {
        $symbols      = CurrencyController::getDefaultCurrencySymbols();

        return new Currency(
            $this->wcWpml->multi_currency->get_default_currency(),
            $symbols[$this->wcWpml->multi_currency->get_default_currency()] ?? '',
        1.0
        );
    }

    /**
     * @return Currency|null
     * @throws \Exception
     */
    protected function getCurrentCurrency()
    {
        $symbols      = CurrencyController::getDefaultCurrencySymbols();

        if ( $this->wcWpml->multi_currency->get_client_currency() === $this->wcWpml->multi_currency->get_default_currency() ) {
            return $this->getDefaultCurrency();
        }

        // sometimes the "rate" property of default currency contains non "1" value

        return new Currency(
            $this->wcWpml->multi_currency->get_client_currency(),
            $symbols[$this->wcWpml->multi_currency->get_client_currency()] ?? '',
            1.0
        );
    }
}
