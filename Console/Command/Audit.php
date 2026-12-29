<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Console\Command;

use KramKit\AutomaticRelatedProducts\Model\Audit\Comparison;
use KramKit\AutomaticRelatedProducts\Model\Audit\Output;
use KramKit\AutomaticRelatedProducts\Model\Audit\QualityGates;
use KramKit\AutomaticRelatedProducts\Model\Audit\Report;
use KramKit\AutomaticRelatedProducts\Model\Audit\ReportFactory;
use Magento\Framework\Exception\LocalizedException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class Audit extends Command
{
    private const GATE_FAILED = 2;

    /**
     * @param ReportFactory $reports
     * @param Output $reportOutput
     * @param QualityGates $qualityGates
     */
    public function __construct(
        private readonly ReportFactory $reports,
        private readonly Output $reportOutput,
        private readonly QualityGates $qualityGates
    ) {
        parent::__construct();
    }

    /**
     * Define the read-only category audit.
     *
     * @return void
     */
    protected function configure(): void
    {
        $this->setName('kramkit:related:audit')
            ->setDescription('Measure category recommendation coverage and compare an optional saved policy revision.')
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Active store view code')
            ->addOption('category', null, InputOption::VALUE_REQUIRED, 'Active source category ID')
            ->addOption('revision', null, InputOption::VALUE_REQUIRED, 'Saved revision ID for this store view')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'Output format (json or csv)', 'json')
            ->addOption('all-summary', null, InputOption::VALUE_NONE, 'Report totals across all eligible sources')
            ->addOption('after', null, InputOption::VALUE_REQUIRED, 'Exclusive source product ID cursor', '0')
            ->addOption(
                'limit',
                null,
                InputOption::VALUE_REQUIRED,
                'Maximum sources to evaluate (1 to ' . Report::MAX_LIMIT . ')',
                (string) Report::DEFAULT_LIMIT
            )
            ->addOption('min-coverage', null, InputOption::VALUE_REQUIRED, 'Minimum after coverage percent (0 to 100)')
            ->addOption(
                'min-fill-rate',
                null,
                InputOption::VALUE_REQUIRED,
                'Minimum percentage of filled recommendation slots with --all-summary (0 to 100)'
            )
            ->addOption('max-lost', null, InputOption::VALUE_REQUIRED, 'Maximum lost recommendations')
            ->addOption(
                'max-newly-empty',
                null,
                InputOption::VALUE_REQUIRED,
                'Maximum previously covered sources left empty by a revision with --all-summary'
            )
            ->addOption(
                'require-complete',
                null,
                InputOption::VALUE_NONE,
                'Require the report to cover the entire category'
            );
    }

    /**
     * Emit data without Symfony output formatting or diagnostics mixed into stdout.
     *
     * @param InputInterface $input
     * @param OutputInterface $output
     * @return int
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $format = $input->getOption('format');
            if (!in_array($format, ['json', 'csv'], true)) {
                throw new LocalizedException(__('Choose json or csv as the output format.'));
            }
            $allSummary = (bool) $input->getOption('all-summary');
            if ($allSummary && $input->hasParameterOption(['--after', '--limit'], true)) {
                throw new LocalizedException(__('Use --all-summary without --after or --limit.'));
            }
            $categoryId = $this->integerOption($input, 'category', 1, Comparison::MAX_CATALOG_ID);
            $afterId = $this->integerOption($input, 'after', 0, Comparison::MAX_CATALOG_ID);
            $limit = $this->integerOption($input, 'limit', 1, Report::MAX_LIMIT);
            $revisionId = $input->getOption('revision') === null
                ? null
                : $this->integerOption($input, 'revision', 1, Comparison::MAX_CATALOG_ID);
            $minCoverage = $this->percentageOption($input, 'min-coverage');
            $minFillRate = $this->percentageOption($input, 'min-fill-rate');
            if ($minFillRate !== null && !$allSummary) {
                throw new LocalizedException(__('Use --min-fill-rate with --all-summary.'));
            }
            $maxLost = $input->getOption('max-lost') === null
                ? null
                : $this->integerOption($input, 'max-lost', 0, PHP_INT_MAX);
            $maxNewlyEmpty = $input->getOption('max-newly-empty') === null
                ? null
                : $this->integerOption($input, 'max-newly-empty', 0, PHP_INT_MAX);
            if ($maxNewlyEmpty !== null && (!$allSummary || !$revisionId)) {
                throw new LocalizedException(__('Use --max-newly-empty with --revision and --all-summary.'));
            }
            $requireComplete = (bool) $input->getOption('require-complete');
            $audit = $this->reports->create();
            $storeCode = (string) $input->getOption('store');
            $report = $allSummary
                ? $audit->runAllSummary($storeCode, $categoryId, $revisionId)
                : $audit->run($storeCode, $categoryId, $revisionId, $afterId, $limit);
            if ($minCoverage !== null || $maxLost !== null || $requireComplete
                || $minFillRate !== null || $maxNewlyEmpty !== null
            ) {
                $report['quality_gates'] = $this->qualityGates->evaluate(
                    $report,
                    $minCoverage,
                    $maxLost,
                    $requireComplete,
                    $minFillRate,
                    $maxNewlyEmpty
                );
            }
            if ($format === 'csv') {
                $output->write($this->reportOutput->csv($report), false, OutputInterface::OUTPUT_RAW);
            } else {
                $output->writeln($this->reportOutput->json($report, true), OutputInterface::OUTPUT_RAW);
            }
            return ($report['quality_gates']['passed'] ?? true) ? self::SUCCESS : self::GATE_FAILED;
        } catch (LocalizedException $exception) {
            $errors = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
            $errors->writeln($exception->getMessage(), OutputInterface::OUTPUT_RAW);
            return self::FAILURE;
        }
    }

    /**
     * Accept a whole or decimal percentage threshold.
     *
     * @param InputInterface $input
     * @param string $name
     * @return float|null
     * @throws LocalizedException
     */
    private function percentageOption(InputInterface $input, string $name): ?float
    {
        $value = $input->getOption($name);
        if ($value === null) {
            return null;
        }
        if (!is_string($value) || preg_match('/\A(?:[0-9]{1,2}(?:\.[0-9]+)?|100(?:\.0+)?)\z/', $value) !== 1) {
            throw new LocalizedException(__('Enter a percentage from 0 to 100 for --%1.', $name));
        }
        return (float) $value;
    }

    /**
     * Reject malformed values and integers outside the option’s supported range.
     *
     * @param InputInterface $input
     * @param string $name
     * @param int $min
     * @param int $max
     * @return int
     * @throws LocalizedException
     */
    private function integerOption(InputInterface $input, string $name, int $min, int $max): int
    {
        $value = $input->getOption($name);
        if (!is_string($value) || preg_match('/\A[0-9]+\z/', $value) !== 1) {
            throw new LocalizedException(__('Enter an integer from %1 to %2 for --%3.', $min, $max, $name));
        }
        $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);
        if ($number === false) {
            throw new LocalizedException(__('Enter an integer from %1 to %2 for --%3.', $min, $max, $name));
        }
        return $number;
    }
}
