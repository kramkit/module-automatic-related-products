<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model\Trial;

class Assignment
{
    /**
     * Validate the format used for all trial keys and tokens.
     *
     * @param mixed $key
     * @return bool
     */
    public function isOpaqueKey(mixed $key): bool
    {
        return is_string($key) && preg_match('/\A[a-f0-9]{64}\z/', $key) === 1;
    }

    /**
     * Derive the trial-specific token stored in assignment and order rows.
     *
     * @param string $visitorKey
     * @param string $salt
     * @return string
     */
    public function token(string $visitorKey, string $salt): string
    {
        return hash_hmac('sha256', $visitorKey, $salt);
    }

    /**
     * Allocate across the full unsigned 32-bit hash prefix.
     *
     * @param string $token
     * @param int $treatmentBasisPoints
     * @return string
     */
    public function arm(string $token, int $treatmentBasisPoints): string
    {
        $bucket = hexdec(substr($token, 0, 8));
        return $bucket * 10000 < $treatmentBasisPoints * 4294967296 ? 'treatment' : 'control';
    }
}
