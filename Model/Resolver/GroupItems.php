<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model\Resolver;

use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Query\Resolver\BatchResolverInterface;
use Magento\Framework\GraphQl\Query\Resolver\BatchResponse;
use Magento\Framework\GraphQl\Query\Resolver\ContextInterface;

class GroupItems implements BatchResolverInterface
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
        $selections = [];
        $requested = [];
        foreach ($requests as $index => $request) {
            $selections[$index] = $request->getValue()['selection'] ?? [];
            $requested[$index] = [$request];
        }
        $lists = $this->products->hydrate($context, $field, $selections, $requested);
        $response = new BatchResponse();
        foreach ($requests as $index => $request) {
            $response->addResponse($request, $lists[$index] ?? []);
        }
        return $response;
    }
}
