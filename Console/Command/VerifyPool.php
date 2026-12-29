<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Console\Command;

use Magento\Framework\HTTP\Client\CurlFactory;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/** Run before routing traffic to a new PHP-FPM pool. Never retry a failed startup check silently. */
class VerifyPool extends Command
{
    /**
     * @param CurlFactory $clients
     */
    public function __construct(private readonly CurlFactory $clients)
    {
        parent::__construct();
    }

    /**
     * @inheritDoc
     */
    protected function configure(): void
    {
        $this->setName('kramkit:related:verify-pool')
            ->setDescription('Warm a private GraphQL origin and check a known recommendation before cutover.')
            ->addOption('endpoint', null, InputOption::VALUE_REQUIRED, 'Direct origin URL ending in /graphql')
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Store view code', 'default')
            ->addOption('source', null, InputOption::VALUE_REQUIRED, 'Stable source SKU')
            ->addOption('expected', null, InputOption::VALUE_REQUIRED, 'Expected first related SKU');
    }

    /**
     * @inheritDoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $url = (string) $input->getOption('endpoint');
        $store = (string) $input->getOption('store');
        $source = (string) $input->getOption('source');
        $expected = (string) $input->getOption('expected');
        if (!$this->validOrigin($url) || !preg_match('/\A[a-zA-Z][a-zA-Z0-9_]{0,63}\z/', $store)
            || trim($source) === '' || trim($expected) === '' || $source === $expected
        ) {
            $output->writeln('Provide a direct HTTPS or loopback GraphQL endpoint, store and two distinct SKUs.');
            return self::INVALID;
        }
        $phase = 'missing source';
        try {
            if ($this->read($url, $store, 'missing-' . bin2hex(random_bytes(16))) !== []) {
                $output->writeln('Unexpected recommendations for a missing SKU. Keep the pool out of rotation.');
                return self::FAILURE;
            }
            $phase = 'known source';
            $rows = $this->read($url, $store, $source);
            if (($rows[0]->sku ?? null) !== $expected) {
                $output->writeln('The first related SKU did not match. Check the store, rules and stock.');
                return self::FAILURE;
            }
        } catch (\Exception) {
            $output->writeln('Origin check failed for ' . $phase . '. Inspect PHP-FPM and web server logs.');
            return self::FAILURE;
        }
        $output->writeln('The origin returned the expected empty and populated selections.');
        return self::SUCCESS;
    }

    /**
     * Reject credentials, redirects to untrusted destinations and cleartext requests outside loopback.
     *
     * @param string $url
     * @return bool
     */
    private function validOrigin(string $url): bool
    {
        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }
        // Inspect the validated URL without normalizing away user information or empty query strings.
        // phpcs:ignore Magento2.Functions.DiscouragedFunction.Discouraged
        $parts = parse_url($url);
        if (!isset($parts['host'], $parts['scheme'])
            || array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($parts))
            || !str_ends_with($parts['path'] ?? '', '/graphql')
        ) {
            return false;
        }
        $host = $parts['host'];
        return $parts['scheme'] === 'https'
            || ($parts['scheme'] === 'http' && str_starts_with($host, '127.')
                && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4));
    }

    /**
     * Require a complete response even when GraphQL returns HTTP 200 for an application error.
     *
     * @param string $url
     * @param string $store
     * @param string $sku
     * @return array
     */
    private function read(string $url, string $store, string $sku): array
    {
        $client = $this->clients->create();
        $client->setTimeout(30);
        $client->setOption(CURLOPT_FOLLOWLOCATION, false);
        $client->setHeaders(['Content-Type' => 'application/json', 'Store' => $store, 'Cache-Control' => 'no-cache']);
        $client->post($url, json_encode([
            'query' => 'query CheckPool($sku:String!){kramkitRelatedProducts(sku:$sku)'
                . '{sku name price_range{minimum_price{final_price{value currency}}}}}',
            'variables' => ['sku' => $sku]
        ], JSON_THROW_ON_ERROR));
        $response = json_decode($client->getBody(), false, 32, JSON_THROW_ON_ERROR);
        $items = $response->data->kramkitRelatedProducts ?? null;
        if ((int) $client->getStatus() !== 200 || !empty($response->errors) || !is_array($items)) {
            throw new \UnexpectedValueException('Invalid GraphQL response.');
        }
        foreach ($items as $item) {
            $price = $item->price_range->minimum_price->final_price ?? null;
            if (!is_string($item->sku ?? null) || trim($item->sku) === ''
                || !is_string($item->name ?? null) || trim($item->name) === ''
                || (!is_int($price->value ?? null) && !is_float($price->value ?? null))
                || !is_finite($price->value) || $price->value < 0
                || !is_string($price->currency ?? null) || !preg_match('/\A[A-Z]{3}\z/', $price->currency)
            ) {
                throw new \UnexpectedValueException('Incomplete recommendation.');
            }
        }
        return $items;
    }
}
