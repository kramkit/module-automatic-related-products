<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Console\Command;

use KramKit\AutomaticRelatedProducts\Console\StandardInput;
use KramKit\AutomaticRelatedProducts\Model\Config\Settings;
use KramKit\AutomaticRelatedProducts\Model\Policy\Repository as Policies;
use KramKit\AutomaticRelatedProducts\Model\Trial\Profitability;
use KramKit\AutomaticRelatedProducts\Model\Trial\Report;
use KramKit\AutomaticRelatedProducts\Model\Trial\Repository;
use KramKit\AutomaticRelatedProducts\Model\Trial\Settlement;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Store\Model\StoreManagerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class Trial extends Command
{
    /**
     * @param Repository $trials
     * @param StoreManagerInterface $stores
     * @param Policies $policies
     * @param Settings $settings
     * @param DateTime $clock
     * @param Settlement $settlement
     * @param Report $report
     * @param StandardInput $stdin
     * @param Profitability $profitability
     */
    public function __construct(
        private readonly Repository $trials,
        private readonly StoreManagerInterface $stores,
        private readonly Policies $policies,
        private readonly Settings $settings,
        private readonly DateTime $clock,
        private readonly Settlement $settlement,
        private readonly Report $report,
        private readonly StandardInput $stdin,
        private readonly Profitability $profitability
    ) {
        parent::__construct();
    }

    /**
     * Define trial operations and enrollment parameters.
     *
     * @return void
     */
    protected function configure(): void
    {
        $this->setName('kramkit:related:trial')
            ->setDescription('Manage private recommendation trials and settled order contribution.')
            ->addArgument(
                'operation',
                InputArgument::REQUIRED,
                'create, settle, report, profitability, stop, finalize or purge'
            )
            ->addArgument('trial-id', InputArgument::OPTIONAL, 'Trial ID for an existing trial')
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Store view code for the trial')
            ->addOption('control', null, InputOption::VALUE_REQUIRED, 'Saved control policy revision ID')
            ->addOption('treatment', null, InputOption::VALUE_REQUIRED, 'Saved treatment policy revision ID')
            ->addOption('start', null, InputOption::VALUE_REQUIRED, 'First enrollment date in UTC (YYYY-MM-DD)')
            ->addOption('end', null, InputOption::VALUE_REQUIRED, 'Exclusive enrollment end date in UTC (YYYY-MM-DD)')
            ->addOption('treatment-bps', null, InputOption::VALUE_REQUIRED, 'Treatment share in basis points', '5000')
            ->addOption('attribution-days', null, InputOption::VALUE_REQUIRED, 'Attribution days per visitor', '7')
            ->addOption('cohort-start', null, InputOption::VALUE_REQUIRED, 'First assignment date in UTC (YYYY-MM-DD)')
            ->addOption('cohort-end', null, InputOption::VALUE_REQUIRED, 'Exclusive UTC assignment date (YYYY-MM-DD)')
            ->addOption('treatment-fixed-cost', null, InputOption::VALUE_REQUIRED, 'Extra cost in trial currency');
    }

    /**
     * Dispatch an operator action and return JSON or a validation error.
     *
     * @param InputInterface $input
     * @param OutputInterface $output
     * @return int
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $operation = $input->getArgument('operation');
        try {
            if ($operation === 'create') {
                $result = $this->create($input);
            } else {
                $trialId = $this->integer($input->getArgument('trial-id'), 4294967295, 'trial-id');
                $result = match ($operation) {
                    'settle' => $this->settle($trialId),
                    'report' => $this->report->run($trialId),
                    'profitability' => $this->profitability($trialId, $input),
                    'stop', 'finalize', 'purge' => $this->change($trialId, $operation),
                    default => throw new LocalizedException(__('Unknown trial operation.'))
                };
            }
        } catch (LocalizedException | \InvalidArgumentException $exception) {
            $errors = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
            $errors->writeln($exception->getMessage(), OutputInterface::OUTPUT_RAW);
            return self::FAILURE;
        }
        $output->writeln(
            json_encode($result, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_PRESERVE_ZERO_FRACTION),
            OutputInterface::OUTPUT_RAW
        );
        return self::SUCCESS;
    }

    /**
     * Validate the store and both policies before issuing a backend key.
     *
     * @param InputInterface $input
     * @return array
     */
    private function create(InputInterface $input): array
    {
        $code = $input->getOption('store');
        if (!is_string($code) || $code === '') {
            throw new LocalizedException(__('Enter an active store view code.'));
        }
        $store = $this->stores->getStore($code);
        $storeId = (int) $store->getId();
        if (!$storeId || !$store->getIsActive() || $store->getCode() !== $code
            || !$this->settings->isEnabled($storeId)
        ) {
            throw new LocalizedException(__('Enable automatic recommendations on the selected active store view.'));
        }

        $control = $this->integer($input->getOption('control'), 4294967295, 'control');
        $treatment = $this->integer($input->getOption('treatment'), 4294967295, 'treatment');
        if ($control === $treatment) {
            throw new LocalizedException(__('Choose two different saved revision IDs.'));
        }
        $this->policies->get($storeId, $control);
        $this->policies->get($storeId, $treatment);

        $start = $this->date($input->getOption('start'));
        $end = $this->date($input->getOption('end'));
        $span = strtotime($end . ' UTC') - strtotime($start . ' UTC');
        if ($span <= 0 || $span > 90 * 86400 || $end <= $this->clock->gmtDate()) {
            throw new LocalizedException(__('Choose a future end date one to 90 days after the start date.'));
        }
        $currency = $store->getBaseCurrencyCode();
        if (!is_string($currency) || preg_match('/\A[A-Z]{3}\z/', $currency) !== 1) {
            throw new LocalizedException(__('The trial store must have a valid base currency.'));
        }
        $key = bin2hex(random_bytes(32));
        $trialId = $this->trials->create([
            'store_id' => $storeId,
            'control_revision' => $control,
            'treatment_revision' => $treatment,
            'starts_at' => $start,
            'ends_at' => $end,
            'treatment_bps' => $this->integer($input->getOption('treatment-bps'), 9999, 'treatment-bps'),
            'attribution_days' => $this->integer($input->getOption('attribution-days'), 30, 'attribution-days'),
            'currency' => $currency,
            'credential_hash' => hash('sha256', $key),
            'assignment_salt' => bin2hex(random_bytes(32))
        ]);
        return ['trial_id' => $trialId, 'backend_key' => $key];
    }

    /**
     * Read a bounded settlement snapshot and verify its Magento order.
     *
     * @param int $trialId
     * @return array
     */
    private function settle(int $trialId): array
    {
        $trial = $this->trials->requireTrial($trialId);
        $event = $this->settlement->decode($this->stdin->read(Settlement::MAX_INPUT_BYTES));
        $order = $this->settlement->order($event['order_id'], $trial);
        return ['trial_id' => $trialId, 'status' => $this->trials->settle($trialId, $event, $order->getCreatedAt())];
    }

    /**
     * Resolve the requested store and optional UTC cohort for read-only profitability reporting.
     *
     * @param int $trialId
     * @param InputInterface $input
     * @return array
     */
    private function profitability(int $trialId, InputInterface $input): array
    {
        $code = $input->getOption('store');
        if (!is_string($code) || $code === '') {
            throw new LocalizedException(__('Enter the trial store view code.'));
        }
        $store = $this->stores->getStore($code);
        if ((int) $store->getId() < 1 || $store->getCode() !== $code) {
            throw new LocalizedException(__('Enter the trial store view code.'));
        }
        $start = $input->getOption('cohort-start');
        $end = $input->getOption('cohort-end');
        $cohort = $start === null && $end === null ? null : [
            'start' => substr($this->date($start), 0, 10),
            'end' => substr($this->date($end), 0, 10)
        ];
        return $this->profitability->run(
            $trialId,
            (int) $store->getId(),
            $store->getCode(),
            $cohort,
            $input->getOption('treatment-fixed-cost')
        );
    }

    /**
     * Apply the requested lifecycle change.
     *
     * @param int $trialId
     * @param string $operation
     * @return array
     */
    private function change(int $trialId, string $operation): array
    {
        $status = match ($operation) {
            'stop' => 'stopped',
            'finalize' => 'finalized',
            'purge' => 'purged'
        };
        $this->trials->{$operation}($trialId);
        return ['trial_id' => $trialId, 'status' => $status];
    }

    /**
     * Validate a positive option or argument before conversion.
     *
     * @param mixed $value
     * @param int $max
     * @param string $field
     * @return int
     */
    private function integer(mixed $value, int $max, string $field): int
    {
        if (!is_string($value) || preg_match('/\A[1-9][0-9]{0,9}\z/', $value) !== 1 || (int) $value > $max) {
            throw new LocalizedException(__('Enter an integer from 1 to %1 for %2.', $max, $field));
        }
        return (int) $value;
    }

    /**
     * Normalize a validated UTC calendar date to midnight.
     *
     * @param mixed $value
     * @return string
     */
    private function date(mixed $value): string
    {
        if (!is_string($value) || preg_match('/\A([1-9][0-9]{3})-([0-9]{2})-([0-9]{2})\z/', $value, $parts) !== 1
            || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
        ) {
            throw new LocalizedException(__('Enter a valid UTC date in YYYY-MM-DD format.'));
        }
        return $value . ' 00:00:00';
    }
}
