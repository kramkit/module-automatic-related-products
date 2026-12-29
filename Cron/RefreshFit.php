<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Cron;

use KramKit\AutomaticRelatedProducts\Model\FitIndex\Manager;

class RefreshFit
{
    /**
     * @param Manager $manager
     */
    public function __construct(private readonly Manager $manager)
    {
    }

    /**
     * Advance the optional fit index without subscribing stores automatically.
     *
     * @return void
     */
    public function execute(): void
    {
        $this->manager->run('refresh');
    }
}
