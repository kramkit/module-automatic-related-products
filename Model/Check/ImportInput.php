<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model\Check;

use JsonException;
use Magento\Framework\Exception\LocalizedException;
use stdClass;

class ImportInput
{
    public const MAX_INPUT_BYTES = CasesInput::MAX_INPUT_BYTES;
    private const MAX_STORES = 8;

    /**
     * @param CasesInput $cases
     */
    public function __construct(private readonly CasesInput $cases)
    {
    }

    /**
     * Validate the complete manifest before resolving any store or reading index state.
     *
     * @param string $json
     * @return list<array{store:string,stock_id:int,cases:array}>
     * @throws LocalizedException
     */
    public function decode(string $json): array
    {
        if (strlen($json) > self::MAX_INPUT_BYTES) {
            throw new LocalizedException(__('Check input exceeds the %1 byte limit.', self::MAX_INPUT_BYTES));
        }
        try {
            $data = json_decode($json, false, 7, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new LocalizedException(__('Provide valid UTF-8 JSON on standard input.'));
        }
        if (!$data instanceof stdClass || count(get_object_vars($data)) !== 1 || !is_array($data->stores ?? null)
            || !$data->stores || count($data->stores) > self::MAX_STORES
        ) {
            throw new LocalizedException(__('Provide a stores array of 1 to %1 store views.', self::MAX_STORES));
        }
        $members = 1;
        $stores = [];
        foreach ($data->stores as $entry) {
            if (!$entry instanceof stdClass || count(get_object_vars($entry)) !== 3
                || !is_string($entry->store ?? null) || !preg_match('/\A[a-zA-Z][a-zA-Z0-9_]{0,31}\z/', $entry->store)
                || isset($stores[$entry->store]) || !is_int($entry->stock_id ?? null) || $entry->stock_id < 1
                || !is_array($entry->cases ?? null)
            ) {
                throw new LocalizedException(__('Each entry needs a unique store code, positive stock_id and cases.'));
            }
            [$cases, $caseMembers] = $this->cases->parseCases($entry->cases);
            $members += 3 + $caseMembers;
            $stores[$entry->store] = ['store' => $entry->store, 'stock_id' => $entry->stock_id, 'cases' => $cases];
        }
        $this->cases->checkMemberCount($json, $members);
        return array_values($stores);
    }
}
