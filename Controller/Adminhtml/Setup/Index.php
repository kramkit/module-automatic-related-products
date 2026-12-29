<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Controller\Adminhtml\Setup;

use KramKit\AutomaticRelatedProducts\Model\Config\Settings;
use KramKit\AutomaticRelatedProducts\Model\Policy\Repository;
use KramKit\AutomaticRelatedProducts\Model\Setup\Compatibility;
use KramKit\AutomaticRelatedProducts\Model\Setup\Proposal;
use Magento\Backend\App\Action;
use Magento\Backend\Model\Auth\Session;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\View\Result\PageFactory;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class Index extends Action implements HttpGetActionInterface, HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_AutomaticRelatedProducts::rules';
    private const REVIEW = 'kramkit_related_setup_review';
    private const REVIEW_TTL = 1800;

    /**
     * @param Action\Context $context
     * @param PageFactory $pages
     * @param StoreManagerInterface $stores
     * @param Settings $settings
     * @param Repository $revisions
     * @param Proposal $proposals
     * @param Compatibility $compatibility
     * @param Session $session
     * @param LoggerInterface $logger
     */
    public function __construct(
        Action\Context $context,
        private readonly PageFactory $pages,
        private readonly StoreManagerInterface $stores,
        private readonly Settings $settings,
        private readonly Repository $revisions,
        private readonly Proposal $proposals,
        private readonly Compatibility $compatibility,
        private readonly Session $session,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    /**
     * Process the selected setup step for a storefront.
     *
     * @return \Magento\Framework\Controller\ResultInterface
     */
    public function execute()
    {
        $request = $this->getRequest();
        $page = $this->pages->create();
        $page->setActiveMenu('KramKit_AutomaticRelatedProducts::setup');
        $page->getConfig()->getTitle()->prepend(__('Related Products Setup'));
        $form = $page->getLayout()->getBlock('kramkit.related.setup');
        try {
            $operation = $request->isPost() ? $this->field($request->getPostValue('operation') ?? '', 16) : '';
            if ($operation === 'save') {
                return $this->save(
                    $this->field($request->getPostValue('review_token'), 32),
                    $this->field($request->getPostValue('label'), 400)
                );
            }
            $input = $request->isPost() ? $request->getPostValue() : $request->getQueryValue();
            $code = $this->field($input['store_code'] ?? array_key_first($form->storeOptions()) ?? '', 64);
            $storeId = $this->storeId($code);
            $form->setData('store_code', $code)->setData('store_id', $storeId)
                ->setData('revisions', $this->revisions->recent($storeId));
            if (!$request->isPost()) {
                return $page;
            }
            if (isset($input['suggested'])) {
                $operation = 'review';
                $input['attribute'] = $input['suggested'];
            }
            if (!in_array($operation, ['inspect', 'review', 'discover'], true)) {
                throw new LocalizedException(__('Choose an available setup action.'));
            }
            $this->session->unsetData(self::REVIEW);
            $fields = [
                'revision' => $this->number($input['revision'] ?? '0'),
                'source' => $this->field($input['source'] ?? '', 10),
                'target' => $this->field($input['target'] ?? '', 10),
                'attribute' => $this->field($input['attribute'] ?? '', 60),
                'repair' => $this->number($input['repair'] ?? '0'),
                'sample' => $this->number($input['sample'] ?? '')
            ];
            $form->setData('input', $fields);
            $base = $this->baseline($storeId, $fields['revision']);
            $sampleId = $fields['sample'] ?: ($fields['source'] === '*' ? 0 : $this->number($fields['source']));
            if ($operation === 'discover') {
                $source = $fields['source'] === '*' ? $sampleId : $this->number($fields['source']);
                $target = $fields['target'] === '' ? $source : $this->number($fields['target']);
                if (!$source || !$target) {
                    throw new LocalizedException(__('Choose a source category to check for shared dropdowns.'));
                }
                $form->setData('suggestions', $this->compatibility->suggest(
                    $storeId,
                    $source,
                    $target,
                    array_keys($form->attributes())
                ));
                return $page;
            }
            $form->setData('worklist', $this->compatibility->inspect($storeId, $base['rules'], $sampleId));

            if ($operation === 'review') {
                $proposal = $this->proposal($storeId, $base, $fields);
                if ($proposal['change'] === 'unchanged') {
                    $form->setData('unchanged', $proposal['rule']);
                    return $page;
                }
                $rule = $proposal['rule'];
                $reports = $this->compatibility->inspect(
                    $storeId,
                    [$proposal['policy']['rules'][$rule - 1]],
                    $sampleId
                );
                $report = $reports[0];
                $report['rule'] = $rule;
                $form->setData('proposal', $proposal)->setData('proposed_worklist', [$report]);
                if ($proposal['change'] === 'repair_reference' && !$report['matches']) {
                    throw new LocalizedException(
                        __('The repair needs a sampled source and a different salable target with the same option.')
                    );
                }
                $token = bin2hex(random_bytes(16));
                $this->session->setData(self::REVIEW, [
                    'token' => $token,
                    'expires' => time() + self::REVIEW_TTL,
                    'store_code' => $code,
                    'base' => $base,
                    'fields' => $fields,
                    'policy' => $proposal['policy']
                ]);
                $form->setData('review_token', $token);
            }
        } catch (LocalizedException $exception) {
            $this->messageManager->addErrorMessage($exception->getMessage());
        } catch (\Exception $exception) {
            $this->logger->error('Related products setup failed.', ['exception' => $exception]);
            $this->messageManager->addErrorMessage(__('Unable to complete setup. Check the application log.'));
        }
        return $page;
    }

    /**
     * Recheck a submitted review and redirect to the saved draft.
     *
     * @param string $token
     * @param string $label
     * @return Redirect
     */
    private function save(string $token, string $label): Redirect
    {
        $review = $this->session->getData(self::REVIEW);
        if (!is_array($review) || $review['expires'] <= time() || $review['token'] !== $token) {
            throw new LocalizedException(__('Review the changes again before saving a draft.'));
        }

        $code = $review['store_code'];
        $storeId = $this->storeId($code);
        $fields = $review['fields'];
        $base = $this->baseline($storeId, $fields['revision']);
        if ($base !== $review['base'] || $this->proposal($storeId, $base, $fields)['policy'] !== $review['policy']) {
            throw new LocalizedException(__('The rules changed since review. Generate a fresh proposal.'));
        }
        if ($fields['repair']) {
            $rule = $review['policy']['rules'][$fields['repair'] - 1];
            $report = $this->compatibility->inspect($storeId, [$rule], $fields['sample']);
            if (!$report[0]['matches']) {
                throw new LocalizedException(__('No compatible pair remains in the sample. Review the repair again.'));
            }
        }
        $actor = 'admin-' . (int) $this->session->getUser()->getId();
        $revision = $this->revisions->saveDraft($storeId, $label, $review['policy'], $actor);
        $this->session->unsetData(self::REVIEW);

        $this->messageManager->addSuccessMessage(
            __('Saved draft #%1. Compare coverage and preview any rejected SKU before publishing.', $revision)
        );
        return $this->resultRedirectFactory->create()->setPath(
            'kramkit_related/policy/index',
            ['_query' => ['store_code' => $code, 'revision' => $revision]]
        );
    }

    /**
     * Build a proposal from the normalized form fields and base policy.
     *
     * @param int $storeId
     * @param array $base
     * @param array $fields
     * @return array
     */
    private function proposal(int $storeId, array $base, array $fields): array
    {
        return $this->proposals->build(
            $storeId,
            $base,
            $fields['source'],
            $fields['target'] !== '' ? $fields['target'] : 'same',
            $fields['attribute'],
            $fields['repair']
        );
    }

    /**
     * Load the selected revision or the effective policy for this store.
     *
     * @param int $storeId
     * @param int $revision
     * @return array
     */
    private function baseline(int $storeId, int $revision): array
    {
        return $revision ? $this->revisions->get($storeId, $revision)['policy'] : $this->settings->policy($storeId);
    }

    /**
     * Resolve an active storefront by exact code.
     *
     * @param string $code
     * @return int
     */
    private function storeId(string $code): int
    {
        if ($code === '') {
            throw new LocalizedException(__('Choose an active store view.'));
        }
        $store = $this->stores->getStore($code);
        if (!$store->getId() || !$store->getIsActive() || $store->getCode() !== $code) {
            throw new LocalizedException(__('Choose an active store view.'));
        }
        return (int) $store->getId();
    }

    /**
     * Accept a string within the specified byte limit.
     *
     * @param mixed $value
     * @param int $length
     * @return string
     */
    private function field(mixed $value, int $length): string
    {
        if (!is_string($value) || strlen($value) > $length) {
            throw new LocalizedException(__('Check the setup input fields.'));
        }
        return trim($value);
    }

    /**
     * Parse an unsigned identifier and treat an empty field as zero.
     *
     * @param mixed $value
     * @return int
     */
    private function number(mixed $value): int
    {
        $value = $this->field($value, 10);
        if ($value === '') {
            return 0;
        }
        if (!preg_match('/\A(0|[1-9][0-9]{0,9})\z/', $value) || (int) $value > 4294967295) {
            throw new LocalizedException(__('Enter a valid category, rule or revision number.'));
        }
        return (int) $value;
    }
}
