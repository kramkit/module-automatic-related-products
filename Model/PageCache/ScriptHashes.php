<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model\PageCache;

use Magento\Csp\Model\Policy\FetchPolicy;

/** Keep only page-specific inline scripts already authorized by Magento's dynamic collector. */
class ScriptHashes
{
    private const LENGTHS = ['sha256' => 32, 'sha384' => 48, 'sha512' => 64];

    /**
     * Filter registered hashes against rendered scripts. Mark nonce-bearing pages for regeneration.
     *
     * @param array $policies
     * @param string $html
     * @return array<string,string>|null
     */
    public function capture(array $policies, string $html): ?array
    {
        $registered = [];
        foreach ($policies as $policy) {
            if (!$policy instanceof FetchPolicy) {
                continue;
            }
            if ($policy->getNonceValues()) {
                return null;
            }
            if ($policy->getId() === 'script-src') {
                $registered += $policy->getHashes();
            }
        }
        if (!$this->valid($registered)) {
            return null;
        }
        if (!$registered) {
            return [];
        }

        // A block cache can carry approvals for other blocks. HTML alone cannot grant an approval.
        $matched = [];
        $algorithms = array_unique($registered);
        if (preg_match_all('~<script\b[^>]*>(.*?)</script\s*>~is', $html, $scripts) === false) {
            return null;
        }
        foreach ($scripts[1] as $body) {
            if ($body === '') {
                continue;
            }
            foreach ($algorithms as $algorithm) {
                $digest = base64_encode(hash($algorithm, $body, true));
                if (($registered[$digest] ?? null) === $algorithm) {
                    $matched[$digest] = $algorithm;
                }
            }
        }
        return $matched;
    }

    /**
     * Validate the exact keys and algorithm names before passing them to Magento's header renderer.
     *
     * @param array $hashes
     * @return bool
     */
    public function valid(array $hashes): bool
    {
        foreach ($hashes as $digest => $algorithm) {
            if (!is_string($algorithm) || !isset(self::LENGTHS[$algorithm]) || !is_string($digest)) {
                return false;
            }
            // CSP digests require strict standard Base64 with the exact decoded size for each algorithm.
            // phpcs:ignore Magento2.Functions.DiscouragedFunction.Discouraged
            $bytes = base64_decode($digest, true);
            if ($bytes === false || strlen($bytes) !== self::LENGTHS[$algorithm] || base64_encode($bytes) !== $digest) {
                return false;
            }
        }
        return true;
    }
}
