<?php

namespace ADP\BaseVersion\Includes\StatsCollector;

use ADP\BaseVersion\Includes\Database\Models\Order;
use ADP\BaseVersion\Includes\Database\Repository\RuleRepository;

defined('ABSPATH') or exit;

/**
 * Atomically checks max_usage and records the usage.
 */
class RuleUsageReservation
{
    const LOCK_TIMEOUT = 10;

    /**
     * @param int[] $ruleIds
     *
     * @return array<int, int> rule id => max_usage, only for limited rules
     */
    public function getLimits(array $ruleIds)
    {
        $limits = array();
        if (empty($ruleIds)) {
            return $limits;
        }

        $rules = (new RuleRepository())->getRules(array('id' => $ruleIds, 'include_deleted' => true));
        foreach ($rules as $rule) {
            foreach ((array)$rule->limits as $limit) {
                if (($limit['type'] ?? '') === 'max_usage' && (int)$limit['options'] > 0) {
                    $limits[(int)$rule->id] = (int)$limit['options'];
                }
            }
        }

        return $limits;
    }

    public function hasUsage($orderId, $ruleId)
    {
        global $wpdb;
        $table = $wpdb->prefix . Order::TABLE_NAME;

        return (bool)$wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$table} WHERE order_id = %d AND rule_id = %d",
            $orderId,
            $ruleId
        ));
    }

    /**
     * All or nothing: if any rule is exhausted, nothing is recorded.
     *
     * @return bool
     */
    public function reserve($orderId, array $ruleIds)
    {
        global $wpdb;

        $limits = $this->getLimits($ruleIds);
        if (empty($limits)) {
            return true;
        }

        $table = $wpdb->prefix . Order::TABLE_NAME;
        // GET_LOCK names are server-wide, so include the database and prefix
        $lock = 'adp_usage_' . md5(DB_NAME . $wpdb->prefix);

        $locked = $wpdb->get_var($wpdb->prepare("SELECT GET_LOCK(%s, %d)", $lock, self::LOCK_TIMEOUT));
        if ((string)$locked !== '1') {
            return false;
        }

        try {
            foreach ($limits as $ruleId => $max) {
                $used = $wpdb->get_var($wpdb->prepare(
                    "SELECT COUNT(*) FROM {$table} WHERE rule_id = %d AND order_id <> %d",
                    $ruleId,
                    $orderId
                ));
                // COUNT(*) must return a value even for zero rows. Never treat a failed query as zero usage.
                if ($used === null || $wpdb->last_error !== '') {
                    return false;
                }

                if ((int)$used >= $max) {
                    return false;
                }
            }

            foreach (array_keys($limits) as $ruleId) {
                $inserted = $wpdb->query($wpdb->prepare(
                    "INSERT IGNORE INTO {$table} (order_id, rule_id, date) VALUES (%d, %d, %s)",
                    $orderId,
                    $ruleId,
                    current_time('mysql')
                ));
                if ($inserted === false) {
                    return false;
                }
            }

            return true;
        } finally {
            $wpdb->query($wpdb->prepare("SELECT RELEASE_LOCK(%s)", $lock));
        }
    }
}
