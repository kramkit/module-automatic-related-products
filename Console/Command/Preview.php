<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Console\Command;

use KramKit\AutomaticRelatedProducts\Model\PreviewFactory;
use Magento\Framework\Exception\LocalizedException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Preview extends Command
{
    /**
     * @param PreviewFactory $previews
     */
    public function __construct(private readonly PreviewFactory $previews)
    {
        parent::__construct();
    }

    /**
     * Define the read-only catalog diagnostic.
     *
     * @return void
     */
    protected function configure(): void
    {
        $this->setName('kramkit:related:preview')
            ->setDescription('Explain related product selection for a storefront, even while disabled.')
            ->addArgument('sku', InputArgument::REQUIRED, 'Source product SKU')
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Active store view code', 'default')
            ->addOption('why', null, InputOption::VALUE_REQUIRED, 'Inspect a specific candidate SKU')
            ->addOption('revision', null, InputOption::VALUE_REQUIRED, 'Preview a saved revision in this store');
    }

    /**
     * Write unformatted JSON so product SKUs cannot introduce console markup.
     *
     * @param InputInterface $input
     * @param OutputInterface $output
     * @return int
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $revision = $input->getOption('revision');
            if ($revision !== null && !preg_match('/^[1-9][0-9]{0,9}$/D', $revision)) {
                throw new LocalizedException(__('Check the revision ID.'));
            }
            $report = $this->previews->create()->run(
                (string) $input->getOption('store'),
                (string) $input->getArgument('sku'),
                $input->getOption('why'),
                (int) $revision
            );
            $output->writeln(
                json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE),
                OutputInterface::OUTPUT_RAW
            );
            return self::SUCCESS;
        } catch (LocalizedException $exception) {
            $output->writeln($exception->getMessage(), OutputInterface::OUTPUT_RAW);
            return self::FAILURE;
        }
    }
}
