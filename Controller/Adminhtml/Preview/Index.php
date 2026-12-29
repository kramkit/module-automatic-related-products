<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Controller\Adminhtml\Preview;

use KramKit\AutomaticRelatedProducts\Model\Preview;
use KramKit\AutomaticRelatedProducts\Model\PreviewCases;
use Magento\Backend\App\Action;
use Magento\Backend\Model\View\Result\Page;
use Magento\Catalog\Model\Product\Attribute\Backend\Sku;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\View\Result\PageFactory;
use Psr\Log\LoggerInterface;

class Index extends Action implements HttpGetActionInterface, HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_AutomaticRelatedProducts::preview';

    /**
     * @param Action\Context $context
     * @param PageFactory $pages
     * @param Preview $preview
     * @param LoggerInterface $logger
     * @param PreviewCases $cases
     * @param RawFactory $raw
     */
    public function __construct(
        Action\Context $context,
        private readonly PageFactory $pages,
        private readonly Preview $preview,
        private readonly LoggerInterface $logger,
        private readonly PreviewCases $cases,
        private readonly RawFactory $raw
    ) {
        parent::__construct($context);
    }

    /**
     * Render the form and evaluate only a submitted preview request.
     *
     * @return Page|Raw
     */
    public function execute()
    {
        $page = $this->pages->create();
        $page->setActiveMenu(self::ADMIN_RESOURCE);
        $page->getConfig()->getTitle()->prepend(__('Related Products Preview'));
        $request = $this->getRequest();
        if (!$request->isPost()) {
            return $page;
        }
        $form = $page->getLayout()->getBlock('kramkit.related.preview');
        $input = [];
        foreach (['store_code', 'source', 'candidate', 'revision', 'selected_sku', 'variant_after'] as $field) {
            $value = $request->getPostValue($field, '');
            if (!is_string($value) || strlen($value) > 256) {
                $this->messageManager->addErrorMessage(__('Check the store view and SKU fields.'));
                return $page;
            }
            $input[$field] = $field === 'selected_sku' ? $value : trim($value);
        }
        $form->setData('input', $input);
        try {
            if (!isset($form->storeOptions()[$input['store_code']])) {
                throw new LocalizedException(__('Choose an active store view.'));
            }
            if ($input['revision'] !== '' && !$this->validId($input['revision'])) {
                throw new LocalizedException(__('Use a saved revision number or leave it blank for live rules.'));
            }
            if ($input['variant_after'] !== '' && !$this->validId($input['variant_after'])) {
                throw new LocalizedException(__('Use the sibling page controls to browse variants.'));
            }
            $selected = $input['selected_sku'] === '' ? null : $input['selected_sku'];
            if ($selected !== null && (preg_match('/\A[^\p{Cc}]{1,' . Sku::SKU_MAX_LENGTH . '}\z/u', $selected) !== 1
                || preg_match('/\S/u', $selected) !== 1)
            ) {
                throw new LocalizedException(__('Enter an exact child SKU of 1 to 64 characters.'));
            }
            $export = $request->getPostValue('export_case') === '1';
            $report = $this->preview->run(
                $input['store_code'],
                $input['source'],
                $input['candidate'] === '' ? null : $input['candidate'],
                (int) $input['revision'],
                $selected,
                $export ? null : (int) $input['variant_after']
            );
            if ($export) {
                return $this->raw->create()
                    ->setHeader('Content-Type', 'application/json; charset=UTF-8', true)
                    ->setHeader('X-Content-Type-Options', 'nosniff', true)
                    ->setHeader('Content-Disposition', 'attachment; filename="related-variant-check.json"', true)
                    ->setHeader('Cache-Control', 'private, no-store', true)
                    ->setContents($this->cases->export($report));
            }
            $form->setData('report', $report);
        } catch (LocalizedException $exception) {
            $this->messageManager->addErrorMessage($exception->getMessage());
        } catch (\Exception $exception) {
            $this->logger->error('Related products preview failed.', ['exception' => $exception]);
            $this->messageManager->addErrorMessage(__('Unable to preview these products. Check the application log.'));
        }
        return $page;
    }

    /**
     * Validate unsigned catalog and revision IDs before casting.
     *
     * @param string $value
     * @return bool
     */
    private function validId(string $value): bool
    {
        return preg_match('/\A[1-9][0-9]{0,9}\z/', $value) === 1 && (int) $value <= 4_294_967_295;
    }
}
