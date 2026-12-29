<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model\Trial;

use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;

class Settlement
{
    public const MAX_INPUT_BYTES = 2048;

    public const MONEY_FIELDS = [
        'revenue_ex_tax', 'refunds_ex_tax', 'item_cost', 'fulfillment_cost', 'payment_cost', 'returns_cost'
    ];

    /**
     * @param Assignment $assignment
     * @param OrderRepositoryInterface $orders
     */
    public function __construct(
        private readonly Assignment $assignment,
        private readonly OrderRepositoryInterface $orders
    ) {
    }

    /**
     * Validate a complete settlement snapshot and calculate its signed contribution.
     *
     * @param string $json
     * @return array
     */
    public function decode(string $json): array
    {
        if (strlen($json) > self::MAX_INPUT_BYTES) {
            throw new LocalizedException(__('Settlement JSON exceeds the 2048 byte limit.'));
        }
        $data = json_decode($json, true, 4);
        $fields = array_merge(['attribution_token', 'order_id', 'event_version'], self::MONEY_FIELDS);
        if (!is_array($data) || array_diff($fields, array_keys($data))
            || array_diff(array_keys($data), [...$fields, 'return_occurred'])
        ) {
            throw new LocalizedException(__('Provide the documented settlement JSON fields.'));
        }
        if (array_key_exists('return_occurred', $data) && !is_bool($data['return_occurred'])) {
            throw new LocalizedException(__('Use true or false for return_occurred, or omit it if unknown.'));
        }
        foreach (['order_id', 'event_version'] as $field) {
            if (!is_int($data[$field]) || $data[$field] < 1 || $data[$field] > 4294967295) {
                throw new LocalizedException(__('Enter a positive unsigned integer for %1.', $field));
            }
        }
        if (!$this->assignment->isOpaqueKey($data['attribution_token'])) {
            throw new LocalizedException(__('Provide a valid trial attribution token.'));
        }

        $units = [];
        foreach (self::MONEY_FIELDS as $field) {
            $units[$field] = $this->money($data[$field], $field);
        }
        $net = $units['revenue_ex_tax'] - array_sum(array_diff_key($units, ['revenue_ex_tax' => true]));
        $returned = $data['return_occurred'] ?? null;
        $payload = implode('|', $units);
        if ($returned !== null) {
            $payload .= $returned ? '|return:yes' : '|return:no';
        }
        return [
            'attribution_token' => $data['attribution_token'],
            'order_id' => $data['order_id'],
            'event_version' => $data['event_version'],
            'net_contribution' => $this->decimal($net),
            'payload_hash' => hash('sha256', $payload),
            'return_occurred' => $returned === null ? null : (int) $returned
        ] + array_map($this->decimal(...), $units);
    }

    /**
     * Verify that Magento has a settled order in the trial store and currency.
     *
     * @param int $orderId
     * @param array $trial
     * @return OrderInterface
     */
    public function order(int $orderId, array $trial): OrderInterface
    {
        $order = $this->orders->get($orderId);
        if ((int) $order->getStoreId() !== (int) $trial['store_id']
            || $order->getBaseCurrencyCode() !== $trial['currency']
            || !in_array($order->getState(), [Order::STATE_COMPLETE, Order::STATE_CLOSED], true)
        ) {
            throw new LocalizedException(__('Use a completed or closed order in the trial store and base currency.'));
        }
        return $order;
    }

    /**
     * Parse a nonnegative amount into units of one ten-thousandth.
     *
     * @param mixed $amount
     * @param string $field
     * @return int
     */
    private function money(mixed $amount, string $field): int
    {
        if (!is_string($amount) || preg_match('/\A(0|[1-9][0-9]{0,7})(?:\.([0-9]{1,4}))?\z/', $amount, $parts) !== 1) {
            throw new LocalizedException(__('Use a nonnegative decimal string with up to four places for %1.', $field));
        }
        return (int) $parts[1] * 10000 + (int) str_pad($parts[2] ?? '', 4, '0');
    }

    /**
     * Format signed units for the exact database decimal column.
     *
     * @param int $units
     * @return string
     */
    private function decimal(int $units): string
    {
        return ($units < 0 ? '-' : '') . sprintf('%d.%04d', intdiv(abs($units), 10000), abs($units) % 10000);
    }
}
