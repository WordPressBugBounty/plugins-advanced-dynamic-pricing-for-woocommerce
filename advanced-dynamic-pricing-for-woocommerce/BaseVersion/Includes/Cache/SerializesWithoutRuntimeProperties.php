<?php

namespace ADP\BaseVersion\Includes\Cache;

use WC_Product;

defined('ABSPATH') or exit;

/**
 * For objects stored in a persistent object cache (Redis, Memcached).
 *
 * The using class must define the constant NOT_CACHED_PROPERTIES (names of the properties which must not be stored,
 * e.g. the context) and implement restoreNotCachedProperties() which gives them back after the object is read.
 *
 * WC_Product is stored as its id only and __wakeup() reloads the whole product on every read.
 * The properties returned by lazyWcProductProperties() are stored as the product id
 * and the product is loaded on the first call of lazyWcProduct().
 */
trait SerializesWithoutRuntimeProperties
{
    /**
     * @var array<string, int> property name => id of the product which is not loaded yet
     */
    private $lazyWcProductIds = array();

    abstract protected function restoreNotCachedProperties(): void;

    /**
     * @return string[] names of the properties which keep WC_Product
     */
    protected function lazyWcProductProperties(): array
    {
        return array();
    }

    /**
     * @param string $property
     *
     * @return WC_Product|null
     */
    protected function lazyWcProduct(string $property)
    {
        if ($this->$property === null && isset($this->lazyWcProductIds[$property])) {
            $product         = wc_get_product($this->lazyWcProductIds[$property]);
            $this->$property = $product ? $product : new WC_Product();

            unset($this->lazyWcProductIds[$property]);
        }

        return $this->$property;
    }

    /**
     * @return array
     */
    public function __serialize()
    {
        $data = array_diff_key(
            get_object_vars($this),
            array_flip(self::NOT_CACHED_PROPERTIES),
            array('lazyWcProductIds' => true)
        );

        foreach ($this->lazyWcProductProperties() as $property) {
            if ($this->$property instanceof WC_Product) {
                $data[$property] = $this->$property->get_id();
            } elseif (isset($this->lazyWcProductIds[$property])) {
                $data[$property] = $this->lazyWcProductIds[$property];
            }
        }

        return $data;
    }

    /**
     * @param array $data
     */
    public function __unserialize($data)
    {
        foreach ($data as $property => $value) {
            // payloads written before __serialize existed keep protected/private names as "\0Class\0name"
            $pos      = strrpos($property, "\0");
            $property = $pos === false ? $property : substr($property, $pos + 1);

            if (in_array($property, self::NOT_CACHED_PROPERTIES, true) || $property === 'lazyWcProductIds') {
                continue;
            }

            // payloads written before the lazy loading keep the product object itself
            if (is_int($value) && in_array($property, $this->lazyWcProductProperties(), true)) {
                $this->lazyWcProductIds[$property] = $value;
                $this->$property                   = null;
                continue;
            }

            $this->$property = $value;
        }

        $this->restoreNotCachedProperties();
    }
}
