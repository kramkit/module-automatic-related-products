<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Observer;

use KramKit\AutomaticRelatedProducts\Block\Recommendations;
use Magento\Framework\DataObject\IdentityInterface;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

/** Admin settings can affect inherited store views, including previously disabled blocks. */
class RefreshPages implements ObserverInterface, IdentityInterface
{
    /**
     * @param ManagerInterface $events
     */
    public function __construct(private readonly ManagerInterface $events)
    {
    }

    /**
     * Invalidate pages through the configured Magento cache backend after an Admin change.
     *
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer): void
    {
        if ($observer->getEvent()->getData('changed_paths')) {
            $this->events->dispatch('clean_cache_by_tags', ['object' => $this]);
        }
    }

    /**
     * Identify all pages carrying the automatic shelf.
     *
     * @return string[]
     */
    public function getIdentities(): array
    {
        return [Recommendations::CACHE_TAG];
    }
}
