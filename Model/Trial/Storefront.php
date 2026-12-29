<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model\Trial;

use KramKit\AutomaticRelatedProducts\Model\Config\Settings;
use KramKit\AutomaticRelatedProducts\Model\Policy\Repository as Policies;
use KramKit\AutomaticRelatedProducts\Model\Recommender;
use KramKit\AutomaticRelatedProducts\Model\StorefrontProducts;
use Magento\Catalog\Model\Product;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Exception\InputException;
use Magento\Store\Model\StoreManagerInterface;

class Storefront
{
    private const INACTIVE = ['active' => false, 'items' => []];

    /**
     * @param Assignment $assignment
     * @param Repository $trials
     * @param StoreManagerInterface $stores
     * @param Settings $settings
     * @param Policies $policies
     * @param StorefrontProducts $sources
     * @param Recommender $recommender
     */
    public function __construct(
        private readonly Assignment $assignment,
        private readonly Repository $trials,
        private readonly StoreManagerInterface $stores,
        private readonly Settings $settings,
        private readonly Policies $policies,
        private readonly StorefrontProducts $sources,
        private readonly Recommender $recommender
    ) {
    }

    /**
     * Require consent and a credential for the resolved store before serving or recording exposure.
     *
     * @param array $request
     * @param string $key
     * @return array
     */
    public function respond(array $request, string $key): array
    {
        if (($request['consent'] ?? null) === false) {
            return self::INACTIVE;
        }
        $trialId = $request['trial_id'] ?? null;
        $action = $request['action'] ?? null;
        if (($request['consent'] ?? null) !== true || !is_int($trialId) || $trialId < 1 || $trialId > 4294967295
            || !in_array($action, ['serve', 'expose'], true)
        ) {
            throw new InputException(__('Provide a trial ID, action and Boolean consent.'));
        }
        if (!$this->assignment->isOpaqueKey($key)) {
            throw new AuthorizationException(__('The trial credential is invalid.'));
        }

        $storeId = (int) $this->stores->getStore()->getId();
        $trial = $this->trials->find($trialId);
        if (!$trial || (int) $trial['store_id'] !== $storeId
            || !hash_equals($trial['credential_hash'], hash('sha256', $key))
        ) {
            throw new AuthorizationException(__('The trial credential is invalid.'));
        }
        if (!$this->trials->isEnrolling($trial) || !$this->settings->isEnabled($storeId)) {
            return self::INACTIVE;
        }

        if ($action === 'expose') {
            $token = $request['attribution_token'] ?? null;
            if (!$this->assignment->isOpaqueKey($token)) {
                throw new InputException(__('Provide a valid trial attribution token.'));
            }
            return ['active' => true, 'exposed' => $this->trials->expose($trialId, $token)];
        }
        return $this->serve($storeId, $trial, $request);
    }

    /**
     * Select recommendations for an eligible source and enroll the visitor once.
     *
     * @param int $storeId
     * @param array $trial
     * @param array $request
     * @return array
     */
    private function serve(int $storeId, array $trial, array $request): array
    {
        $visitor = $request['visitor_key'] ?? null;
        $sku = $request['sku'] ?? null;
        if (!$this->assignment->isOpaqueKey($visitor) || !is_string($sku) || strlen($sku) > 256
            || trim($sku) === '' || preg_match('/\A[^\p{Cc}]{1,64}\z/u', $sku) !== 1
        ) {
            throw new InputException(__('Provide a random 64-character hexadecimal visitor key and a source SKU.'));
        }

        $control = $this->policies->get($storeId, (int) $trial['control_revision'])['policy'];
        $treatment = $this->policies->get($storeId, (int) $trial['treatment_revision'])['policy'];
        $rules = array_merge($control['rules'], $treatment['rules']);
        $source = $this->sources->bySkus($storeId, [$sku], $rules)[$sku] ?? null;
        if (!$source) {
            return self::INACTIVE;
        }

        // Select before writing so catalog errors do not add incomplete assignments.
        $token = $this->assignment->token($visitor, $trial['assignment_salt']);
        $arm = $this->assignment->arm($token, (int) $trial['treatment_bps']);
        $policy = $arm === 'treatment' ? $treatment : $control;
        $selection = $this->recommender->select(
            $source,
            policy: $policy,
            withExplanation: false,
            allowEmptyCache: true,
            selectionOnly: true
        );
        if (!$this->trials->enroll((int) $trial['trial_id'], $token, $arm)) {
            return self::INACTIVE;
        }
        return [
            'active' => true,
            'items' => array_map(static fn (Product $item): string => (string) $item->getSku(), $selection->items),
            'attribution_token' => $token
        ];
    }
}
