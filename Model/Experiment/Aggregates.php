<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model\Experiment;

use InvalidArgumentException;
use JsonException;
use stdClass;

class Aggregates
{
    public const MAX_INPUT_BYTES = 8192;

    private const MAX_VISITORS = 1000000000;
    private const MAX_MOMENT = 1.0e100;
    private const MIN_NONZERO_MOMENT = 1.0e-100;
    private const FIELD_COUNT = 15;

    /**
     * Decode the bounded two-arm aggregate document.
     *
     * @param string $json
     * @return array
     * @throws InvalidArgumentException
     */
    public function decode(string $json): array
    {
        if (strlen($json) > self::MAX_INPUT_BYTES) {
            throw new InvalidArgumentException('Experiment input exceeds the 8192 byte limit.');
        }
        try {
            $decoded = json_decode($json, false, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Provide a valid experiment JSON object.', 0, $exception);
        }
        $root = $this->object(
            $decoded,
            ['currency', 'period', 'planned_treatment_basis_points', 'control', 'treatment'],
            'experiment'
        );
        $period = $this->object($root['period'], ['start', 'end'], 'period');
        $currency = $root['currency'];
        if (!is_string($currency) || preg_match('/\A[A-Z]{3}\z/', $currency) !== 1) {
            throw new InvalidArgumentException('Use a three-letter uppercase currency code.');
        }
        if (!$this->isDate($period['start']) || !$this->isDate($period['end']) || $period['start'] >= $period['end']) {
            throw new InvalidArgumentException('Use valid YYYY-MM-DD period dates with end later than start.');
        }
        $share = $this->integer($root['planned_treatment_basis_points'], 1, 9999, 'planned_treatment_basis_points');
        $control = $this->arm($root['control'], 'control');
        $treatment = $this->arm($root['treatment'], 'treatment');

        $this->validateTokens($json);
        return [
            'currency' => $currency,
            'period' => ['start' => $period['start'], 'end' => $period['end']],
            'planned_treatment_basis_points' => $share,
            'control' => $control,
            'treatment' => $treatment
        ];
    }

    /**
     * Detect discarded duplicate keys and numbers that decode to zero through underflow.
     *
     * @param string $json
     * @return void
     */
    private function validateTokens(string $json): void
    {
        preg_match_all(
            '~"(?:[^"\\\\]++|\\\\.)*+"(?:\s*+(:))?|(-?[0-9]+(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?)~s',
            $json,
            $tokens,
            PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL
        );
        $fields = 0;
        foreach ($tokens as [, $separator, $number]) {
            $fields += (int) ($separator !== null);
            if ($number !== null && (float) $number === 0.0 && preg_match('/\A-?[0-9.]*[1-9]/', $number) === 1) {
                throw new InvalidArgumentException('Use numbers in the supported range.');
            }
        }
        if ($fields !== self::FIELD_COUNT) {
            throw new InvalidArgumentException('Each experiment input field must appear exactly once.');
        }
    }

    /**
     * Require an object with exactly the documented keys.
     *
     * @param mixed $value
     * @param array $fields
     * @param string $path
     * @return array
     */
    private function object(mixed $value, array $fields, string $path): array
    {
        $object = $value instanceof stdClass ? get_object_vars($value) : [];
        if (count($object) !== count($fields) || array_diff($fields, array_keys($object)) !== []) {
            throw new InvalidArgumentException(sprintf('Invalid fields in %s object.', $path));
        }
        return $object;
    }

    /**
     * Verify the format and calendar date.
     *
     * @param mixed $value
     * @return bool
     */
    private function isDate(mixed $value): bool
    {
        return is_string($value)
            && preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $value, $parts) === 1
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
    }

    /**
     * Validate counts and derive the unbiased visitor-level sample variance.
     *
     * @param mixed $value
     * @param string $path
     * @return array
     */
    private function arm(mixed $value, string $path): array
    {
        $arm = $this->object(
            $value,
            ['visitors', 'converted', 'net_contribution_sum', 'net_contribution_squared_sum'],
            $path
        );
        $visitors = $this->integer($arm['visitors'], 0, self::MAX_VISITORS, $path . '.visitors');
        $converted = $this->integer($arm['converted'], 0, $visitors, $path . '.converted');
        $sum = $this->moment($arm['net_contribution_sum'], $path . '.net_contribution_sum');
        $squares = $this->moment($arm['net_contribution_squared_sum'], $path . '.net_contribution_squared_sum');
        // Non-converting visitors contribute zero. With one conversion the lower bound must be attained.
        $minimum = $converted === 0 ? 0.0 : ($sum / $converted) * $sum;
        $tolerance = 16.0 * PHP_FLOAT_EPSILON * max($minimum, $squares);
        if ($squares < 0 || ($converted === 0 && ($sum !== 0.0 || $squares !== 0.0))
            || ($converted === 1 && abs($squares - $minimum) > $tolerance)
            || $squares < $minimum - $tolerance
        ) {
            throw new InvalidArgumentException(sprintf('Inconsistent contribution moments in %s object.', $path));
        }
        $centered = $visitors === 0 ? 0.0 : $squares - ($sum / $visitors) * $sum;
        return [
            'visitors' => $visitors,
            'converted' => $converted,
            'net_contribution_sum' => $sum,
            'net_contribution_variance' => $visitors > 1 && $centered > $tolerance
                ? $centered / ($visitors - 1)
                : 0.0
        ];
    }

    /**
     * Check a bounded JSON integer.
     *
     * @param mixed $value
     * @param int $min
     * @param int $max
     * @param string $path
     * @return int
     */
    private function integer(mixed $value, int $min, int $max, string $path): int
    {
        if (!is_int($value) || $value < $min || $value > $max) {
            throw new InvalidArgumentException(sprintf('Use an integer from %d to %d for %s.', $min, $max, $path));
        }
        return $value;
    }

    /**
     * Bound finite moments so the variance arithmetic stays in range.
     *
     * @param mixed $value
     * @param string $path
     * @return float
     */
    private function moment(mixed $value, string $path): float
    {
        if ((!is_int($value) && !is_float($value)) || !is_finite((float) $value)
            || abs($value) > self::MAX_MOMENT
            || ($value != 0.0 && abs($value) < self::MIN_NONZERO_MOMENT)
        ) {
            throw new InvalidArgumentException(sprintf('Use a finite number in the supported range for %s.', $path));
        }
        return (float) $value;
    }
}
