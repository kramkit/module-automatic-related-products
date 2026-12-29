<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Console\Command;

use KramKit\AutomaticRelatedProducts\Console\StandardInput;
use KramKit\AutomaticRelatedProducts\Model\Audit\Comparison;
use KramKit\AutomaticRelatedProducts\Model\Check\CasesInput;
use KramKit\AutomaticRelatedProducts\Model\Check\ReportFactory;
use Magento\Framework\Exception\LocalizedException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class Check extends Command
{
    private const EXPECTATIONS_FAILED = 2;

    /**
     * @param ReportFactory $reports
     * @param CasesInput $cases
     * @param StandardInput $stdin
     */
    public function __construct(
        private readonly ReportFactory $reports,
        private readonly CasesInput $cases,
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
        $this->setName('kramkit:related:check')
            ->setDescription('Check recommendation expectations from JSON on standard input.')
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Active store view code', 'default')
            ->addOption('revision', null, InputOption::VALUE_REQUIRED, 'Saved revision ID for this store view');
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
            $revisionId = $this->revisionId($input->getOption('revision'));
            $cases = $this->cases->decode($this->stdin->read(CasesInput::MAX_INPUT_BYTES));
            $report = $this->reports->create()->run((string) $input->getOption('store'), $revisionId, $cases);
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

    /**
     * Validate the optional unsigned revision ID without accepting coerced numbers.
     *
     * @param mixed $value
     * @return int|null
     * @throws LocalizedException
     */
    private function revisionId(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value) || preg_match('/\A[1-9][0-9]{0,9}\z/', $value) !== 1
            || (int) $value > Comparison::MAX_CATALOG_ID
        ) {
            throw new LocalizedException(__('Enter a valid positive revision ID.'));
        }
        return (int) $value;
    }
}
