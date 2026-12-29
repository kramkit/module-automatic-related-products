<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Console\Command;

use KramKit\AutomaticRelatedProducts\Console\StandardInput;
use KramKit\AutomaticRelatedProducts\Model\Check\ImportInput;
use KramKit\AutomaticRelatedProducts\Model\Check\ImportReportFactory;
use Magento\Framework\Exception\LocalizedException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class ImportCheck extends Command
{
    private const EXPECTATIONS_FAILED = 2;

    /**
     * @param ImportReportFactory $reports
     * @param ImportInput $cases
     * @param StandardInput $stdin
     */
    public function __construct(
        private readonly ImportReportFactory $reports,
        private readonly ImportInput $cases,
        private readonly StandardInput $stdin
    ) {
        parent::__construct();
    }

    /**
     * Define the read-only merchant acceptance command.
     *
     * @return void
     */
    protected function configure(): void
    {
        $this->setName('kramkit:related:import-check')
            ->setDescription('Verify inventory imports across stores and website stocks using JSON on standard input.');
    }

    /**
     * Write JSON as raw output so labels and SKUs cannot introduce Symfony console markup.
     *
     * @param InputInterface $input
     * @param OutputInterface $output
     * @return int
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $cases = $this->cases->decode($this->stdin->read(ImportInput::MAX_INPUT_BYTES));
            $report = $this->reports->create()->run($cases);
        } catch (LocalizedException $exception) {
            $errors = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
            $errors->writeln($exception->getMessage(), OutputInterface::OUTPUT_RAW);
            return self::FAILURE;
        }

        $output->writeln(
            json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE),
            OutputInterface::OUTPUT_RAW
        );
        return $report['passed'] ? self::SUCCESS : self::EXPECTATIONS_FAILED;
    }
}
