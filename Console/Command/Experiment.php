<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Console\Command;

use InvalidArgumentException;
use KramKit\AutomaticRelatedProducts\Console\StandardInput;
use KramKit\AutomaticRelatedProducts\Model\Experiment\Aggregates;
use KramKit\AutomaticRelatedProducts\Model\Experiment\Report;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class Experiment extends Command
{
    /**
     * @param Report $report
     * @param StandardInput $stdin
     */
    public function __construct(private readonly Report $report, private readonly StandardInput $stdin)
    {
        parent::__construct();
    }

    /**
     * Define the offline holdout evaluation command.
     *
     * @return void
     */
    protected function configure(): void
    {
        $this->setName('kramkit:related:experiment')
            ->setDescription('Evaluate a recommendation holdout from a two-arm aggregate JSON document on stdin.');
    }

    /**
     * Read bounded input and emit the report as raw JSON.
     *
     * @param InputInterface $input
     * @param OutputInterface $output
     * @return int
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $errors = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        try {
            $report = $this->report->run($this->stdin->read(Aggregates::MAX_INPUT_BYTES));
        } catch (InvalidArgumentException $exception) {
            $errors->writeln($exception->getMessage(), OutputInterface::OUTPUT_RAW);
            return self::FAILURE;
        }
        $output->writeln(
            json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_PRESERVE_ZERO_FRACTION),
            OutputInterface::OUTPUT_RAW
        );
        return self::SUCCESS;
    }
}
