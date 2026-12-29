<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model\Audit;

use KramKit\AutomaticRelatedProducts\Model\Config\Settings;
use KramKit\AutomaticRelatedProducts\Model\Policy\Repository;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\App\Emulation;
use Magento\Store\Model\StoreManagerInterface;

class Report
{
    public const DEFAULT_LIMIT = 100;
    public const MAX_LIMIT = 500;

    /**
     * @param State $state
     * @param StoreManagerInterface $stores
     * @param Emulation $emulation
     * @param Settings $settings
     * @param Repository $policies
     * @param Comparison $comparison
     */
    public function __construct(
        private readonly State $state,
        private readonly StoreManagerInterface $stores,
        private readonly Emulation $emulation,
        private readonly Settings $settings,
        private readonly Repository $policies,
        private readonly Comparison $comparison
    ) {
    }

    /**
     * Audit the requested category in storefront context, including disabled display configurations.
     *
     * @param string $storeCode
     * @param int $categoryId
     * @param int|null $revisionId
     * @param int $afterId
     * @param int $limit
     * @return array
     * @throws LocalizedException
     */
    public function run(string $storeCode, int $categoryId, ?int $revisionId, int $afterId, int $limit): array
    {
        return $this->build($storeCode, $categoryId, $revisionId, $afterId, $limit);
    }

    /**
     * Audit the entire category while retaining only summary counts.
     *
     * @param string $storeCode
     * @param int $categoryId
     * @param int|null $revisionId
     * @return array
     * @throws LocalizedException
     */
    public function runAllSummary(string $storeCode, int $categoryId, ?int $revisionId): array
    {
        return $this->build($storeCode, $categoryId, $revisionId, 0, null);
    }

    /**
     * Resolve the audit scope and scan under storefront emulation.
     *
     * @param string $storeCode
     * @param int $categoryId
     * @param int|null $revisionId
     * @param int $afterId
     * @param int|null $limit A null limit requests the whole-category summary.
     * @return array
     * @throws LocalizedException
     */
    private function build(string $storeCode, int $categoryId, ?int $revisionId, int $afterId, ?int $limit): array
    {
        if ($storeCode === '') {
            throw new LocalizedException(__('Choose an active store view by code.'));
        }
        $store = $this->stores->getStore($storeCode);
        if (!$store->getId() || !$store->getIsActive() || $store->getCode() !== $storeCode) {
            throw new LocalizedException(__('Choose an active store view by code.'));
        }
        if ($limit !== null && ($limit < 1 || $limit > self::MAX_LIMIT)) {
            throw new LocalizedException(__('Choose an audit limit from 1 to %1.', self::MAX_LIMIT));
        }
        $storeId = (int) $store->getId();
        $policy = $revisionId === null ? null : $this->policies->get($storeId, $revisionId)['policy'];
        $data = $this->state->emulateAreaCode(
            Area::AREA_FRONTEND,
            function () use ($storeId, $categoryId, $policy, $afterId, $limit): array {
                $this->emulation->startEnvironmentEmulation($storeId, Area::AREA_FRONTEND, true);
                try {
                    return $this->scan($storeId, $categoryId, $policy, $afterId, $limit);
                } finally {
                    $this->emulation->stopEnvironmentEmulation();
                }
            }
        );

        $report = [
            'store' => $storeCode,
            'category_id' => $categoryId,
            'revision_id' => $revisionId,
            'live_display_enabled' => $this->settings->isEnabled($storeId),
            'after' => $afterId,
            'limit' => $limit,
            'next_after' => $data['next'],
            'complete' => $afterId === 0 && $data['next'] === null,
            'summary' => $data['summary'],
            'rows' => $data['rows']
        ];
        if ($limit === null) {
            $report['summary_only'] = true;
        }
        return $report;
    }

    /**
     * Summarize each bounded source page as it is loaded.
     *
     * @param int $storeId
     * @param int $categoryId
     * @param array|null $policy
     * @param int $afterId
     * @param int|null $limit
     * @return array
     */
    private function scan(int $storeId, int $categoryId, ?array $policy, int $afterId, ?int $limit): array
    {
        $beforeLimit = $limit === null ? $this->settings->limit($storeId) : null;
        $rows = [];
        $cursor = $afterId;
        $sources = 0;
        $coverage = new Coverage();
        do {
            $page = $this->comparison->page(
                $storeId,
                $categoryId,
                $policy,
                $cursor,
                $limit === null ? Comparison::MAX_PAGE_SIZE : min(Comparison::MAX_PAGE_SIZE, $limit - $sources)
            );
            $next = $page['next'];
            if ($next !== null && ($next <= $cursor || $page['rows'] === [])) {
                throw new LocalizedException(__('The category audit could not advance past product ID %1.', $cursor));
            }
            $coverage->add($page['rows']);
            $sources += count($page['rows']);
            if ($limit !== null) {
                $rows = array_merge($rows, $page['rows']);
            }
            $cursor = $next;
            unset($page);
        } while ($cursor !== null && ($limit === null || $sources < $limit));

        $summary = $coverage->summary($beforeLimit, $policy['limit'] ?? null);
        return ['rows' => $rows, 'summary' => $summary, 'next' => $cursor];
    }
}
