<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Console\Command;

use KramKit\AutomaticRelatedProducts\Console\StandardInput;
use KramKit\AutomaticRelatedProducts\Model\Config\Settings;
use KramKit\AutomaticRelatedProducts\Model\Policy\Publisher;
use KramKit\AutomaticRelatedProducts\Model\Policy\Repository;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Policy extends Command
{
    /**
     * @param StoreManagerInterface $stores
     * @param Repository $repository
     * @param Settings $settings
     * @param Publisher $publisher
     * @param StandardInput $stdin
     */
    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly Repository $repository,
        private readonly Settings $settings,
        private readonly Publisher $publisher,
        private readonly StandardInput $stdin
    ) {
        parent::__construct();
    }

    /**
     * Describe the supported review and publication operations.
     *
     * @return void
     */
    protected function configure(): void
    {
        $this->setName('kramkit:related:policy')
            ->setDescription('Review, stage or activate a versioned recommendation policy for one store.')
            ->addArgument(
                'operation',
                InputArgument::REQUIRED,
                'list|export|draft|publish|rollback|inherit|schedule|cancel'
            )
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Store view code')
            ->addOption('label', null, InputOption::VALUE_REQUIRED, 'Name for a draft supplied as JSON on stdin')
            ->addOption('revision', null, InputOption::VALUE_REQUIRED, 'Saved revision ID')
            ->addOption('generation', null, InputOption::VALUE_REQUIRED, 'Expected live generation from list')
            ->addOption('start', null, InputOption::VALUE_REQUIRED, 'Start in UTC, YYYY-MM-DDTHH:MM')
            ->addOption('end', null, InputOption::VALUE_REQUIRED, 'Optional end in UTC, YYYY-MM-DDTHH:MM');
    }

    /**
     * Run one store-scoped operation and print its result.
     *
     * @param InputInterface $input
     * @param OutputInterface $output
     * @return int
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $code = (string) $input->getOption('store');
            $store = $this->stores->getStore($code);
            $id = (int) $store->getId();
            if (!$id || !$store->getIsActive() || $store->getCode() !== $code) {
                throw new LocalizedException(__('Enter an active store code.'));
            }
            $operation = $input->getArgument('operation');
            $revision = $input->getOption('revision');
            if ($revision !== null && !preg_match('/^[1-9][0-9]{0,9}$/D', $revision)) {
                throw new LocalizedException(__('Check the revision ID.'));
            }
            $result = match ($operation) {
                'list' => [
                    'store' => $code,
                    'state' => $this->repository->state($id),
                    'revisions' => $this->repository->recent($id),
                    'history' => $this->repository->history($id)
                ],
                'export' => $revision
                    ? $this->repository->get($id, (int) $revision)['policy']
                    : $this->settings->policy($id),
                'draft' => $this->draft($id, (string) $input->getOption('label')),
                default => $this->publish($id, $input)
            };
            $output->writeln(
                json_encode($result, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT),
                OutputInterface::OUTPUT_RAW
            );
            return self::SUCCESS;
        } catch (LocalizedException | \JsonException $error) {
            $output->writeln($error->getMessage(), OutputInterface::OUTPUT_RAW);
            return self::FAILURE;
        }
    }

    /**
     * Read a bounded JSON policy from standard input.
     *
     * @param int $id
     * @param string $label
     * @return array
     */
    private function draft(int $id, string $label): array
    {
        $json = $this->stdin->read(131072);
        if (!$json || strlen($json) > 131072) {
            throw new LocalizedException(__('Supply a JSON policy up to 128 KiB on standard input.'));
        }
        $data = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($data)) {
            throw new LocalizedException(__('Provide a JSON object.'));
        }
        return ['revision' => $this->repository->saveDraft($id, $label, $data, 'cli')];
    }

    /**
     * Require the last observed live generation for each change.
     *
     * @param int $id
     * @param InputInterface $input
     * @return array
     */
    private function publish(int $id, InputInterface $input): array
    {
        $generation = $input->getOption('generation');
        if (!is_string($generation) || !preg_match('/^(0|[1-9][0-9]{0,9})$/D', $generation)) {
            throw new LocalizedException(__('Supply the generation returned by the list operation.'));
        }
        return $this->publisher->execute(
            $id,
            (int) $generation,
            (string) $input->getArgument('operation'),
            (int) $input->getOption('revision'),
            'cli',
            $input->getOption('start'),
            $input->getOption('end')
        );
    }
}
