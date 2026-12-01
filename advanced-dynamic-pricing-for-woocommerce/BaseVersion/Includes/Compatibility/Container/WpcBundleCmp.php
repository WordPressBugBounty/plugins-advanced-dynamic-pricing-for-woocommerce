<?php

namespace ADP\BaseVersion\Includes\Compatibility\Container;

use ADP\BaseVersion\Includes\Cache\CacheHelper;
use ADP\BaseVersion\Includes\CartProcessor\CartProcessor;
use ADP\BaseVersion\Includes\Context;
use ADP\BaseVersion\Includes\Core\Cart\CartItem\Type\Container\ContainerCartItem;
use ADP\BaseVersion\Includes\Core\Cart\CartItem\Type\Container\ContainerPartCartItem;
use ADP\BaseVersion\Includes\Core\Cart\CartItem\Type\Container\ContainerPriceTypeEnum;
use ADP\BaseVersion\Includes\WC\WcCartItemFacade;

use WPCleverWoosb;
use WPCleverWoosb_Helper;

defined('ABSPATH') or exit;

/**
 * Plugin Name: WPC Product Bundles for WooCommerce
 * Author: WPClever
 *
 * @see https://wpclever.net/downloads/product-bundles/
 */
class WpcBundleCmp extends AbstractContainerCompatibility
{
    /**
     * @var Context
     */
    protected $context;

    protected $settings;

    public function __construct(Context $context)
    {
        $this->context = $context;
        $this->settings = (array) get_option( 'woosb_settings', [] );
    }

    protected function getContext(): Context
    {
        return $this->context;
    }

    public function addFilters()
    {
        if (class_exists('WPCleverWoosb') && !is_admin()) {
            remove_filter(
                'woocommerce_product_price_class',
                [ WPCleverWoosb::instance(), 'product_price_class' ]
            );
        }
    }

    public function isActive(): bool
    {
        return class_exists("WPCleverWoosb") || class_exists("WC_Product_Woosb");
    }

    public function isFacadeAPartOfContainer(WcCartItemFacade $facade): bool
    {
        $trdPartyData = $facade->getThirdPartyData();

        return isset($trdPartyData['woosb_parent_id']);
    }

    /**
     * @param WcCartItemFacade $facade
     *
     * @return bool
     */
    public function isSmartBundle(WcCartItemFacade $facade)
    {
        $trdPartyData = $facade->getThirdPartyData();

        return isset($trdPartyData['woosb_key']) && !isset($trdPartyData['woosb_parent_id']);
    }

    public function isContainerFacade(WcCartItemFacade $facade): bool
    {
        return $this->isSmartBundle($facade);
    }

    public function isContainerProduct(\WC_Product $wcProduct): bool
    {
        return $wcProduct instanceof \WC_Product_Woosb;
    }

    public function canAddGiftBundleChildren(\WC_Cart $cart, \WC_Product $product): bool
    {
        return $cart === WC()->cart
            && $this->isContainerProduct($product)
            && class_exists('WPCleverWoosb')
            && is_callable([WPCleverWoosb::instance(), 'add_to_cart_items']);
    }

    public function addGiftBundleChildren(\WC_Cart $cart, string $key, float $qty): void
    {
        $parent = &$cart->cart_contents[$key];
        if (empty($parent['woosb_ids'])) {
            return;
        }

        $parent['woosb_group_key'] = $key;
        if (isset($parent['woosb_bundle'])) {
            $parent['woosb_bundle']['bundle_id'] = 'woosb_' . $key;
        }

        $parent['woosb_keys'] = array_values(array_filter($parent['woosb_keys'] ?? [], static function ($childKey) use ($cart, $key) {
            return ($cart->cart_contents[$childKey]['woosb_parent_key'] ?? null) === $key;
        }));

        $parent['data']->build_items($parent['woosb_ids']);
        $calculateTotals = [$cart, 'calculate_totals'];
        $priority = has_action('woocommerce_cart_item_removed', $calculateTotals);
        if ($priority !== false) {
            remove_action('woocommerce_cart_item_removed', $calculateTotals, $priority);
        }

        try {
            WPCleverWoosb::instance()->add_to_cart_items(
                $parent['data']->get_items(),
                $key,
                $parent['product_id'],
                $qty
            );
        } finally {
            if ($priority !== false) {
                add_action('woocommerce_cart_item_removed', $calculateTotals, $priority, 0);
            }
        }

        foreach ($cart->cart_contents[$key]['woosb_keys'] ?? [] as $childKey) {
            if (isset($cart->cart_contents[$childKey])) {
                $child = new WcCartItemFacade($this->context, $cart->cart_contents[$childKey], $childKey);
                $child->setNewPrice(0.0);
                $cart->cart_contents[$childKey] = $child->getData();
            }
        }

        if (isset($cart->cart_contents[$key])) {
            $facade = new WcCartItemFacade($this->context, $cart->cart_contents[$key], $key);
            $facade->setContainerChildrenHashes($cart->cart_contents[$key]['woosb_keys']);
            $cart->cart_contents[$key] = $facade->getData();
        }
    }

    public function isFacadeAPartOfContainerFacade(WcCartItemFacade $partOfContainerFacade, WcCartItemFacade $bundle): bool
    {
        $thirdPartyData = $bundle->getThirdPartyData();

        return in_array($partOfContainerFacade->getKey(), $thirdPartyData['woosb_keys'] ?? [], true);
    }

    public function calculatePartOfContainerPrice(WcCartItemFacade $facade): float
    {
        $product = $facade->getProduct();
        $reflection = new \ReflectionClass($product);
        $property = $reflection->getProperty('data');
        if (\PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }

        if(isset($this->settings['bundled_price_from']) && $this->settings['bundled_price_from'] === 'regular_price') {
            $basePrice = (float)$property->getValue($product)['regular_price'];
        } else {
            $basePrice = (float)$property->getValue($product)['price'];
        }

        return floatval($basePrice);
    }

    /**
     * @param WcCartItemFacade $facade
     * @param array<int, WcCartItemFacade> $children
     * @return float
     */
    public function calculateContainerPrice(WcCartItemFacade $facade, array $children): float
    {
        $thirdPartyData = $facade->getThirdPartyData();

        if (isset($thirdPartyData['woosb_price'])) {
            return floatval($thirdPartyData['woosb_price']);
        }

        return $this->calculateContainerBasePrice($facade, $children);
    }

    /**
     * @param WcCartItemFacade $facade
     * @param array<int, WcCartItemFacade> $children
     * @return float
     */
    public function calculateContainerBasePrice(WcCartItemFacade $facade, array $children): float
    {
        $thirdPartyData = $facade->getThirdPartyData();
        $parentProduct = $facade->getProduct();
        if (!empty($thirdPartyData['woosb_discount'])) {
            $_price = floatval(CartProcessor::getProductPriceDependsOnPriceMode($parentProduct));
            $_price = round($_price * (float) $thirdPartyData['woosb_discount'] / 100, wc_get_price_decimals());
            return -$_price;
        }

        if (!empty($thirdPartyData['woosb_discount_amount'])) {
            return -floatval($thirdPartyData['woosb_discount_amount']);
        }

        if (!empty($thirdPartyData['woosb_price'])) {
            return 0.0;
        }

        if ($parentProduct instanceof \WC_Product_Woosb && !$parentProduct->is_fixed_price()) {
            if (WPCleverWoosb_Helper()->get_setting( 'bundled_price_from', 'sale_price' ) === 'regular_price') {
                $childrenAmount = 0;
                foreach ($children as $child) {
                    $childrenAmount += (float)$child->getProduct()->get_regular_price('edit');
                }
                return $childrenAmount - (float)$parentProduct->get_regular_price('edit');
            }
            return 0.0;
        }

        return floatval(CartProcessor::getProductPriceDependsOnPriceMode($facade->getProduct()));
    }

    public function getListOfPartsOfContainerFromContainerProduct(\WC_Product $product): array
    {
        if (!($product instanceof \WC_Product_Woosb)) {
            return [];
        }

        return array_filter(array_map(
            function ($bundleItem) use ($product) {
                $bundledProduct = CacheHelper::getWcProduct($bundleItem['id']);

                if(!($bundledProduct instanceof \WC_Product)) {
                    return false;
                }

                $price = $bundledProduct->get_price('edit');

                return ContainerPartProduct::of(
                    $product,
                    $bundledProduct,
                    (float)$price,
                    (float)$bundleItem['qty'],
                    !$product->is_fixed_price()
                );
            },
            $product->get_items()
        ));
    }

    public function getContainerPriceTypeByParentFacade(WcCartItemFacade $facade): ?ContainerPriceTypeEnum
    {
        $product = $facade->getProduct();

        if (!($product instanceof \WC_Product_Woosb)) {
            return null;
        }

        if ($product->is_fixed_price()) {
            return ContainerPriceTypeEnum::FIXED();
        } else {
            return ContainerPriceTypeEnum::BASE_PLUS_SUM_OF_SUB_ITEMS();
        }
    }

    public function isPartOfContainerFacadePricedIndividually(WcCartItemFacade $facade): ?bool
    {
        $thirdPartyData = $facade->getThirdPartyData();

        return !($thirdPartyData['woosb_fixed_price'] ?? null);
    }

    public function overrideContainerReferenceForPartOfContainerFacadeAfterPossibleDuplicates(
        WcCartItemFacade $partOfContainerFacade,
        WcCartItemFacade $containerFacade
    ) {
        $partOfContainerFacade->setThirdPartyData('woosb_parent_key', $containerFacade->getKey());

        $parentFacadeThirdPartyData = $containerFacade->getThirdPartyData();
        $bundledItems = $parentFacadeThirdPartyData['woosb_keys'] ?? null;
        if ($bundledItems === null) {
            return;
        }

        $i = array_search($partOfContainerFacade->getOriginalKey(), $bundledItems);
        if ($i !== false) {
            $bundledItems = array_replace(
                $bundledItems,
                [$i => $partOfContainerFacade->getKey()]
            );

            $containerFacade->setThirdPartyData('woosb_keys', $bundledItems);
        }
    }

    public function adaptContainerCartItem(
        WcCartItemFacade $facade,
        array $children,
        int $pos
    ): ContainerCartItem {
        $containerItem = parent::adaptContainerCartItem($facade, $children, $pos);

        return $containerItem->setItems(
            array_map(
                function ($subContainerItem) use ($facade) {
                    /** @var ContainerPartCartItem $subContainerItem */
                    return $this->modifyPartOfContainerItemQty($subContainerItem, $facade);
                },
                array_map([$this, 'adaptContainerPartCartItem'], $children)
            )
        );
    }

    /**
     * Children are stored in the WC_Cart with total qty from ALL bundles.
     * Change to qty of a single container.
     * To get total qty in the future we will multiply it to qty of parent (container).
     *
     * @param ContainerPartCartItem $subContainerItem
     * @param WcCartItemFacade $parentFacade
     * @return ContainerPartCartItem
     */
    protected function modifyPartOfContainerItemQty(
        ContainerPartCartItem $subContainerItem,
        WcCartItemFacade $parentFacade
    ): ContainerPartCartItem {
        if (!$parentFacade->getProduct()->is_fixed_price()) {
            $subContainerItem->setQty($subContainerItem->getQty() / $parentFacade->getQty());
        }

        return $subContainerItem;
    }

    public function getContainerBasePriceForDiscountRegular( ContainerCartItem $item, float $salePrice): float {

        if ($item->getContainerPriceTypeEnum()->equals(ContainerPriceTypeEnum::BASE_PLUS_SUM_OF_SUB_ITEMS())) {
            return $item->getBasePrice();
        }
        return $salePrice;
    }
}
