<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model\Resolver;

use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Exception\GraphQlInputException;
use Magento\Framework\GraphQl\Query\Resolver\BatchResolverInterface;
use Magento\Framework\GraphQl\Query\Resolver\BatchResponse;
use Magento\Framework\GraphQl\Query\Resolver\ContextInterface;

class RelatedProductGroups implements BatchResolverInterface
{
    /**
     * @param RelatedProducts $products
     */
    public function __construct(private readonly RelatedProducts $products)
    {
    }

    /**
     * @inheritDoc
     */
    public function resolve(ContextInterface $context, Field $field, array $requests): BatchResponse
    {
        $inputs = [];
        $distinct = [];
        foreach ($requests as $index => $request) {
            $skus = $request->getArgs()['skus'] ?? [];
            if (!$skus || count($skus) > RelatedProducts::MAX_SOURCE_SKUS) {
                throw new GraphQlInputException(
                    __('Provide between one and %1 SKUs.', RelatedProducts::MAX_SOURCE_SKUS)
                );
            }
            foreach ($skus as $sku) {
                if (!$this->products->isValidSku($sku)) {
                    throw new GraphQlInputException(__('Provide a valid source SKU.'));
                }
                $inputs[$index][$sku] = $sku;
                $distinct[$sku] = $sku;
            }
        }
        $selections = $this->products->selectIds($context, array_values($distinct));
        $response = new BatchResponse();
        foreach ($requests as $index => $request) {
            $groups = [];
            foreach ($inputs[$index] as $sku) {
                $ids = $selections[$sku] ?? [];
                // Group after all ranking, exclusions, price and stock checks, including the requested order.
                $key = implode(',', $ids);
                $groups[$key]['source_skus'][] = $sku;
                $groups[$key]['selection'] = $ids;
            }
            $response->addResponse($request, array_values($groups));
        }
        return $response;
    }
}
