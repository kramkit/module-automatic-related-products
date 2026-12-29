<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model\Audit;

use RuntimeException;

class Output
{
    /**
     * Encode a summary record followed by product records in a single CSV table.
     *
     * @param array $report
     * @return string
     */
    public function csv(array $report): string
    {
        $rows = $report['rows'];
        unset($report['rows']);
        // phpcs:ignore Magento2.Functions.DiscouragedFunction
        $stream = fopen('php://memory', 'w+b');
        if ($stream === false) {
            throw new RuntimeException('Could not open the audit CSV buffer.');
        }
        try {
            $this->writeRow(
                $stream,
                ['record_type', 'product_id', 'sku', 'before', 'after', 'gained', 'lost', 'reasons', 'report']
            );
            $this->writeRow($stream, ['summary', '', '', '', '', '', '', '', $this->json($report)]);
            foreach ($rows as $row) {
                $this->writeRow($stream, [
                    'product',
                    $row['product_id'],
                    $this->safeCell($row['sku']),
                    $this->json($row['before']),
                    $this->json($row['after']),
                    $this->json($row['gained']),
                    $this->json($row['lost']),
                    $this->json($row['reasons']),
                    ''
                ]);
            }
            rewind($stream);
            // phpcs:ignore Magento2.Functions.DiscouragedFunction
            $csv = stream_get_contents($stream);
            if ($csv === false) {
                throw new RuntimeException('Could not read the audit CSV buffer.');
            }
            return $csv;
        } finally {
            // phpcs:ignore Magento2.Functions.DiscouragedFunction
            fclose($stream);
        }
    }

    /**
     * Encode UTF-8 report data without console or spreadsheet interpretation.
     *
     * @param array $data
     * @param bool $pretty
     * @return string
     */
    public function json(array $data, bool $pretty = false): string
    {
        $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE;
        return json_encode($data, $pretty ? $flags | JSON_PRETTY_PRINT : $flags);
    }

    /**
     * Write one escaped CSV record using standard doubled quotes.
     *
     * @param resource $stream
     * @param array $cells
     * @return void
     */
    private function writeRow($stream, array $cells): void
    {
        // phpcs:ignore Magento2.Functions.DiscouragedFunction
        if (fputcsv($stream, $cells, ',', '"', '', "\r\n") === false) {
            throw new RuntimeException('Could not write an audit CSV record.');
        }
    }

    /**
     * Force spreadsheet formula starters and leading control characters to remain text.
     *
     * @param string $value
     * @return string
     */
    private function safeCell(string $value): string
    {
        $formula = '/^(?:[\t\r\n]|[\p{Z}\p{Cc}\p{Cf}]*[=+@\-\x{FF1D}\x{FF0B}\x{FF20}\x{FF0D}])/u';
        return preg_match($formula, $value) !== 0 ? "'" . $value : $value;
    }
}
