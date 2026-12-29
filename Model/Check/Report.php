<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model\Check;

use KramKit\AutomaticRelatedProducts\Model\Audit\PageCache;
use KramKit\AutomaticRelatedProducts\Model\Config\Settings;
use KramKit\AutomaticRelatedProducts\Model\Policy\Repository;
use KramKit\AutomaticRelatedProducts\Model\Recommender;
use KramKit\AutomaticRelatedProducts\Model\StorefrontProducts;
use Magento\Catalog\Model\Product;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\App\Emulation;
use Magento\Store\Model\StoreManagerInterface;

class Report
{
    private const BATCH_SIZE = 8;

    /**
     * @param State $state
     * @param StoreManagerInterface $stores
     * @param Emulation $emulation
     * @param Settings $settings
     * @param Repository $policies
     * @param StorefrontProducts $sources
     * @param Recommender $recommender
     */
    public function __construct(
        private readonly State $state,
        private readonly StoreManagerInterface $stores,
        private readonly Emulation $emulation,
        private readonly Settings $settings,
        private readonly Repository $policies,
        private readonly StorefrontProducts $sources,
        private readonly Recommender $recommender
    ) {
    }

    /**
     * Evaluate validated cases in their original order under the chosen store and policy.
     *
     * @param string $storeCode
     * @param int|null $revisionId
     * @param array $cases Validated cases from CasesInput
     * @return array
     * @throws LocalizedException
     */
    public function run(string $storeCode, ?int $revisionId, array $cases): array
    {
        if ($storeCode === '') {
            throw new LocalizedException(__('Choose an active store view by code.'));
        }
        $store = $this->stores->getStore($storeCode);
        if (!$store->getId() || !$store->getIsActive() || $store->getCode() !== $storeCode) {
            throw new LocalizedException(__('Choose an active store view by code.'));
        }
        $storeId = (int) $store->getId();
        $policy = $revisionId === null
            ? $this->settings->policy($storeId)
            : $this->policies->get($storeId, $revisionId)['policy'];
        $requests = [];
        $caseKeys = [];
        foreach ($cases as $index => $case) {
            $selected = $case['selected_sku'] ?? null;
            $key = json_encode([$case['source_sku'], $selected], JSON_THROW_ON_ERROR);
            $caseKeys[$index] = $key;
            $requests[$key] ??= ['sku' => $case['source_sku'], 'selected_sku' => $selected];
        }
        $selections = $this->state->emulateAreaCode(
            Area::AREA_FRONTEND,
            function () use ($storeId, $policy, $requests): array {
                $this->emulation->startEnvironmentEmulation($storeId, Area::AREA_FRONTEND, true);
                try {
                    return $this->select($storeId, $policy, $requests);
                } finally {
                    $this->emulation->stopEnvironmentEmulation();
                }
            }
        );

        $results = [];
        $passed = 0;
        foreach ($cases as $index => $case) {
            $skus = $selections[$caseKeys[$index]] ?? null;
            $failures = $skus === null ? [['code' => 'source_ineligible']] : $this->failures($case, $skus);
            $result = [
                'label' => $case['label'],
                'source_sku' => $case['source_sku'],
                'passed' => !$failures,
                'selected_skus' => $skus,
                'failures' => $failures
            ];
            if (isset($case['selected_sku'])) {
                $result['selected_sku'] = $case['selected_sku'];
            }
            $results[] = $result;
            $passed += (int) !$failures;
        }
        $failed = count($cases) - $passed;
        return [
            'store' => $storeCode,
            'revision_id' => $revisionId,
            'live_display_enabled' => $this->settings->isEnabled($storeId),
            'passed' => $failed === 0,
            'summary' => ['total' => count($cases), 'passed' => $passed, 'failed' => $failed],
            'cases' => $results
        ];
    }

    /**
     * Share loaded attributes, native exclusions and selection work within each small batch.
     *
     * @param int $storeId
     * @param array $policy
     * @param array $requests Source SKUs and optional selected child SKUs keyed by request
     * @return array<string, list<string>>
     */
    private function select(int $storeId, array $policy, array $requests): array
    {
        $selections = [];
        foreach (array_chunk($requests, self::BATCH_SIZE, true) as $batch) {
            $skus = [];
            $pairs = [];
            foreach ($batch as $key => $request) {
                if ($request['selected_sku'] === null) {
                    $skus[$key] = $request['sku'];
                } else {
                    $pairs[$key] = $request;
                }
            }
            $products = !$pairs ? $this->sources->bySkus($storeId, array_values($skus), $policy['rules']) : [];
            $variants = $pairs ? $this->sources->bySelections($storeId, $pairs, $policy['rules'], $skus) : [];
            $page = count($products) + count($variants) > 1 ? new PageCache() : null;
            foreach ($batch as $key => $request) {
                $product = $pairs ? ($variants[$key] ?? null) : ($products[$request['sku']] ?? null);
                if ($product === null) {
                    continue;
                }
                $items = $this->recommender->select($product, preview: true, policy: $policy, page: $page)->items;
                $selections[$key] = array_values(
                    array_map(static fn (Product $item): string => (string) $item->getSku(), $items)
                );
            }
        }
        return $selections;
    }

    /**
     * Describe every unmet expectation for an eligible source.
     *
     * @param array $case
     * @param list<string> $skus
     * @return list<array>
     */
    private function failures(array $case, array $skus): array
    {
        $failures = [];
        $missing = array_values(array_diff($case['required_skus'], $skus));
        $forbidden = array_values(array_intersect($case['forbidden_skus'], $skus));
        if ($missing) {
            $failures[] = ['code' => 'required_skus_missing', 'skus' => $missing];
        }
        if ($forbidden) {
            $failures[] = ['code' => 'forbidden_skus_selected', 'skus' => $forbidden];
        }
        $first = $skus[0] ?? null;
        if ($case['first_sku'] !== null && $case['first_sku'] !== $first) {
            $failures[] = ['code' => 'first_sku_mismatch', 'expected' => $case['first_sku'], 'actual' => $first];
        }
        $count = count($skus);
        if ($case['min_count'] !== null && $count < $case['min_count']) {
            $failures[] = ['code' => 'min_count_not_met', 'expected' => $case['min_count'], 'actual' => $count];
        }
        if ($case['expect_empty'] && $count) {
            $failures[] = ['code' => 'expected_empty', 'actual' => $count];
        }
        return $failures;
    }
}
