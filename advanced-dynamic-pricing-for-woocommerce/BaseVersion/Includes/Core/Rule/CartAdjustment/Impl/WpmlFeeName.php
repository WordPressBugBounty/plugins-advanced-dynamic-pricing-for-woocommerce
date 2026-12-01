<?php

namespace ADP\BaseVersion\Includes\Core\Rule\CartAdjustment\Impl;

use ADP\BaseVersion\Includes\Compatibility\Wpml\WpmlCmp;

defined('ABSPATH') or exit;

trait WpmlFeeName
{
    private $wpmlFeeIndex;
    private $wpmlFeeSource;

    public function setWpmlFeeIndex($index)
    {
        $this->wpmlFeeIndex = $index;
        $this->wpmlFeeSource = $this->getFeeName();
    }

    protected function getTranslatedFeeName($ruleId)
    {
        $name = $this->getFeeName();
        if ($this->wpmlFeeIndex === null) {
            return $name;
        }

        $field = 'fee-' . $this->wpmlFeeIndex;
        $source = $this->wpmlFeeSource;
        WpmlCmp::registerRuleString($ruleId, $field, $source);
        if (!WpmlCmp::canTranslateRuleStrings()) {
            return $name;
        }

        $translated = WpmlCmp::translateRuleString($ruleId, $field, $source);
        return $translated === $source ? $name : $translated;
    }
}
