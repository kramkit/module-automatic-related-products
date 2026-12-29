<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model;

use Magento\Framework\Exception\LocalizedException;

class PreviewCases
{
    /**
     * Capture editable assertions for a verified choice in the CLI check format.
     *
     * @param array $report
     * @return string
     * @throws LocalizedException
     */
    public function export(array $report): string
    {
        if (empty($report['source_eligible']) || !isset($report['selected_sku'])) {
            throw new LocalizedException(__('Choose an eligible variant before exporting a check case.'));
        }

        $case = [
            'label' => 'Variant: ' . $report['selected_sku'],
            'source_sku' => $report['source'],
            'selected_sku' => $report['selected_sku']
        ];
        if ($report['selected']) {
            $case['first_sku'] = reset($report['selected']);
            $case['required_skus'] = array_values($report['selected']);
            $case['min_count'] = count($report['selected']);
        } else {
            $case['expect_empty'] = true;
        }
        $candidate = $report['candidate'] ?? null;
        if ($candidate && $candidate['reason'] !== 'other_website'
            && !in_array($candidate['sku'], $report['selected'], true)
        ) {
            $case['forbidden_skus'] = [$candidate['sku']];
        }

        return json_encode(
            ['cases' => [$case]],
            JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE
        ) . "\n";
    }
}
