<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Console\Command;

use KramKit\AutomaticRelatedProducts\Model\FitIndex\ManagerFactory;
use Magento\Framework\Exception\LocalizedException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class FitIndex extends Command
{
    /**
     * @param ManagerFactory $managers
     */
    public function __construct(private readonly ManagerFactory $managers)
    {
        parent::__construct();
    }

    /**
     * @inheritDoc
     */
    protected function configure(): void
    {
        $this->setName('kramkit:related:fit-index')
            ->setDescription('Manage the optional index of possible category and global dropdown combinations.')
            ->addOption('build', null, InputOption::VALUE_REQUIRED, 'Subscribe and index comma-separated codes')
            ->addOption('refresh', null, InputOption::VALUE_NONE, 'Process up to 20,000 pending catalog changes')
            ->addOption('status', null, InputOption::VALUE_NONE, 'Show coverage and pending state')
            ->addOption('disable', null, InputOption::VALUE_NONE, 'Clear coverage and unsubscribe the fit index');
    }

    /**
     * @inheritDoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $operations = array_filter(
            ['build', 'refresh', 'status', 'disable'],
            static fn (string $key): bool => $input->getOption($key) !== null && $input->getOption($key) !== false
        );
        if (count($operations) !== 1) {
            $output->writeln('Specify one of --build=CODES, --refresh, --status or --disable.');
            return self::INVALID;
        }
        try {
            $operation = reset($operations);
            $codes = $operation === 'build' ? explode(',', (string) $input->getOption('build')) : [];
            $report = $this->managers->create()->run($operation, $codes);
            $output->writeln(json_encode($report, JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
            return $report['state'] === 'busy' ? self::FAILURE : self::SUCCESS;
        } catch (LocalizedException $error) {
            $output->writeln($error->getMessage(), OutputInterface::OUTPUT_RAW);
            return self::INVALID;
        }
    }
}
