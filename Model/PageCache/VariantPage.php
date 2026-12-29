<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model\PageCache;

use KramKit\AutomaticRelatedProducts\Model\Config\Settings;
use Magento\Csp\Model\Collector\DynamicCollector;
use Magento\Csp\Model\Policy\FetchPolicy;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\PageCache\Kernel;
use Magento\Framework\App\Request\Http as Request;
use Magento\Framework\App\Response\Http;
use Magento\Framework\Module\Manager;
use Magento\Framework\ObjectManager\ResetAfterRequestInterface;
use Magento\Framework\Serialize\SerializerInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

/** Preserve script approvals inside the built-in cache entry for a Hyvä variant product page. */
class VariantPage implements SerializerInterface, ResetAfterRequestInterface
{
    private const KEY = 'kramkit_variant_scripts_v1';
    private const ACTION = 'catalog_product_view';

    /** @var array<string,string> */
    private array $pending = [];

    /**
     * @param SerializerInterface $serializer
     * @param Request $request
     * @param StoreManagerInterface $stores
     * @param Manager $modules
     * @param ScopeConfigInterface $config
     * @param Settings $settings
     * @param DynamicCollector $collector
     * @param ScriptHashes $scripts
     */
    public function __construct(
        private readonly SerializerInterface $serializer,
        private readonly Request $request,
        private readonly StoreManagerInterface $stores,
        private readonly Manager $modules,
        private readonly ScopeConfigInterface $config,
        private readonly Settings $settings,
        private readonly DynamicCollector $collector,
        private readonly ScriptHashes $scripts
    ) {
    }

    /**
     * @inheritDoc
     */
    public function serialize($data)
    {
        if ($this->isVariantPage($data) && $this->request->getFullActionName() === self::ACTION
            && $this->modules->isEnabled('Magento_Csp')
        ) {
            $storeId = (int) $this->stores->getStore()->getId();
            if ($this->settings->variantsEnabled($storeId)) {
                $data[self::KEY] = [
                    'store' => $storeId,
                    'body' => hash('sha256', $data['content']),
                    'hashes' => $this->scripts->capture($this->collector->collect(), $data['content'])
                ];
            }
        }
        return $this->serializer->serialize($data);
    }

    /**
     * @inheritDoc
     */
    public function unserialize($string)
    {
        $this->pending = [];
        $data = $this->serializer->unserialize($string);
        if (!$this->isVariantPage($data) || !$this->modules->isEnabled('Magento_Csp')) {
            return $data;
        }
        $storeId = (int) $this->stores->getStore()->getId();
        $entry = $data[self::KEY] ?? null;
        // An unrouted cache hit cannot reproduce a controller-specific policy. Ask Magento to render it.
        if (!is_array($entry) || ($entry['store'] ?? null) !== $storeId
            || !$this->settings->variantsEnabled($storeId) || $this->hasActionPolicy($storeId)
            || !is_array($entry['hashes'] ?? null) || !$this->scripts->valid($entry['hashes'])
            || ($entry['body'] ?? null) !== hash('sha256', $data['content'])
        ) {
            return false;
        }
        $this->pending = $entry['hashes'];
        unset($data[self::KEY]);
        return $data;
    }

    /**
     * Add only dynamic script hashes on a successful hit. Magento renders its current policy normally.
     *
     * @param Kernel $subject
     * @param Http|false $result
     * @return Http|false
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function afterLoad(Kernel $subject, $result)
    {
        $hashes = $this->pending;
        $this->pending = [];
        if ($result instanceof Http && $hashes) {
            $this->collector->add(new FetchPolicy('script-src', false, hashValues: $hashes));
        }
        return $result;
    }

    /**
     * Recognize the module's cacheable Hyvä placeholder, never a fragment or an arbitrary script.
     *
     * @param mixed $data
     * @return bool
     */
    private function isVariantPage(mixed $data): bool
    {
        return is_array($data) && ($data['status_code'] ?? null) === 200 && is_string($data['content'] ?? null)
            && str_contains($data['content'], 'class="kramkit-variant-shelf"')
            && str_contains($data['content'], 'data-variant-parent-id=');
    }

    /**
     * @inheritDoc
     */
    public function _resetState(): void
    {
        $this->pending = [];
    }

    /**
     * Check for product-specific policy or enforcement overrides.
     *
     * @param int $storeId
     * @return bool
     */
    private function hasActionPolicy(int $storeId): bool
    {
        foreach (['mode', 'policies'] as $area) {
            $path = 'csp/' . $area . '/storefront_' . self::ACTION;
            if ($this->config->getValue($path, ScopeInterface::SCOPE_STORE, $storeId)) {
                return true;
            }
        }
        return false;
    }
}
