<?php

declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Console\Command;

use KramKit\AutomaticRelatedProducts\Model\Signals\Ranking;
use KramKit\AutomaticRelatedProducts\Model\Signals\Rebuild;
use KramKit\AutomaticRelatedProducts\Model\Signals\RebuildFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Api\StoreRepositoryInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class BuildSignals extends Command
{
    /**
     * @param StoreRepositoryInterface $stores
     * @param RebuildFactory $rebuilds
     * @param Ranking $ranking
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly StoreRepositoryInterface $stores,
        private readonly RebuildFactory $rebuilds,
        private readonly Ranking $ranking,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct();
    }

    /**
     * Define the rebuild and read-only status options.
     *
     * @return void
     */
    protected function configure(): void
    {
        $this->setName('kramkit:related:signals')
            ->setDescription('Refresh local related product purchase signals for one store view.')
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Active storefront code')
            ->addOption('status', null, InputOption::VALUE_NONE, 'Show the current snapshot status');
    }

    /**
     * Execute the requested operation for the explicitly selected storefront.
     *
     * @param InputInterface $input
     * @param OutputInterface $output
     * @return int
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $code = (string) $input->getOption('store');
        if ($code === '') {
            $output->writeln('Specify an active storefront with --store=CODE.');
            return self::INVALID;
        }

        try {
            $storeId = (int) $this->stores->getActiveStoreByCode($code)->getId();
            if ($storeId <= 0) {
                $output->writeln('Specify an active storefront with --store=CODE.');
                return self::INVALID;
            }
        } catch (LocalizedException $error) {
            $output->writeln($error->getMessage(), OutputInterface::OUTPUT_RAW);
            return self::INVALID;
        }

        try {
            if ($input->getOption('status')) {
                $report = $this->ranking->status($storeId);
                $result = self::SUCCESS;
            } else {
                $report = ['state' => $this->rebuilds->create()->run($storeId)];
                $result = $report['state'] === Rebuild::BUSY ? self::FAILURE : self::SUCCESS;
            }

            $output->writeln(
                json_encode(['store' => $code] + $report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT),
                OutputInterface::OUTPUT_RAW
            );
            return $result;
        } catch (\Throwable $error) {
            $this->logger->error('Related product signals command failed.', [
                'store_id' => $storeId,
                'error_type' => $error::class,
            ]);
            $output->writeln('The signals command failed. Check the Magento application log.');
            return self::FAILURE;
        }
    }
}
