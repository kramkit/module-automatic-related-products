<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Controller\Adminhtml\Policy;

use KramKit\AutomaticRelatedProducts\Model\Audit\ComparisonFactory;
use KramKit\AutomaticRelatedProducts\Model\Policy\Publisher;
use KramKit\AutomaticRelatedProducts\Model\Policy\Repository;
use Magento\Backend\App\Action;
use Magento\Backend\Model\Auth\Session;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\View\Result\PageFactory;
use Magento\Store\Model\App\Emulation;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class Index extends Action implements HttpGetActionInterface, HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_AutomaticRelatedProducts::rules';

    /**
     * @param Action\Context $context
     * @param PageFactory $pages
     * @param Repository $repository
     * @param Publisher $publisher
     * @param ComparisonFactory $comparison
     * @param State $state
     * @param Emulation $environment
     * @param StoreManagerInterface $stores
     * @param Session $session
     * @param LoggerInterface $logger
     */
    public function __construct(
        Action\Context $context,
        private readonly PageFactory $pages,
        private readonly Repository $repository,
        private readonly Publisher $publisher,
        private readonly ComparisonFactory $comparison,
        private readonly State $state,
        private readonly Emulation $environment,
        private readonly StoreManagerInterface $stores,
        private readonly Session $session,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    /**
     * Display the editor, compare a saved revision or process an explicit POST operation.
     *
     * @return \Magento\Framework\Controller\ResultInterface
     */
    public function execute()
    {
        $request = $this->getRequest();
        $post = $request->isPost();
        $input = $post ? $request->getPostValue() : $request->getQueryValue();
        $page = $this->pages->create();
        $page->setActiveMenu(self::ADMIN_RESOURCE);
        $page->getConfig()->getTitle()->prepend(__('Related Product Rules'));
        $block = $page->getLayout()->getBlock('kramkit.related.rules');
        try {
            $code = $input['store_code'] ?? '';
            if (!$post && $code === '') {
                $code = array_key_first($block->storeOptions());
            }
            if (!is_string($code) || $code === '') {
                throw new LocalizedException(__('Choose an active store view.'));
            }
            $store = $this->stores->getStore($code);
            $id = (int) $store->getId();
            if (!$id || !$store->getIsActive() || $store->getCode() !== $code) {
                throw new LocalizedException(__('Choose an active store view.'));
            }
            $revision = $this->number($input['revision'] ?? '0');
            $block->setData('store_code', $code)->setData('store_id', $id);
            if ($revision) {
                $this->repository->get($id, $revision);
            }
            $block->setData('revision_id', $revision);
            if ($post) {
                $action = $input['operation'] ?? '';
                if ($action === 'compare') {
                    $category = $this->number($input['category'] ?? '');
                    $cursor = $this->number($input['after'] ?? '0');
                    $block->setData('category', $category);
                    $block->setData('impact', $this->compare($id, $revision, $category, $cursor));
                } else {
                    $revision = $this->save($id, $revision, $input);
                    return $this->resultRedirectFactory->create()->setPath(
                        '*/*/index',
                        ['_query' => ['store_code' => $code, 'revision' => $revision]]
                    );
                }
            }
        } catch (LocalizedException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
        } catch (\Exception $e) {
            $this->logger->error('Related product policies could not be processed.', ['exception' => $e]);
            $this->messageManager->addErrorMessage(__('Check the application log and refresh the policy status.'));
        }
        if ($post && isset($input['policy']) && is_array($input['policy'])) {
            $block->setData('unsaved', $input['policy']);
            $block->setData('label', is_string($input['label'] ?? null) ? $input['label'] : '');
        }
        return $page;
    }

    /**
     * Create an immutable draft or apply a separately authorized publication operation.
     *
     * @param int $storeId
     * @param int $revision
     * @param array $input
     * @return int
     */
    private function save(int $storeId, int $revision, array $input): int
    {
        $action = $input['operation'] ?? '';
        $actor = 'admin-' . (int) $this->session->getUser()->getId();
        if ($action === 'draft') {
            $policy = $input['policy'] ?? null;
            $label = $input['label'] ?? '';
            if (!is_string($label) || !is_array($policy) || !is_array($policy['rules'] ?? null)) {
                throw new LocalizedException(__('Check the draft fields.'));
            }
            $policy['rules'] = array_values(array_filter(
                $policy['rules'],
                static fn ($r) => !is_array($r) || array_filter($r, static fn ($value) => $value !== '')
            ));
            $new = $this->repository->saveDraft($storeId, $label, $policy, $actor);
            $this->messageManager->addSuccessMessage(__('Saved draft #%1. The live selection is unchanged.', $new));
            return $new;
        }
        if (!$this->_authorization->isAllowed('KramKit_AutomaticRelatedProducts::publish')) {
            throw new LocalizedException(__('You need permission to publish recommendation rules.'));
        }
        if (!is_string($action) || !is_string($input['starts'] ?? '') || !is_string($input['ends'] ?? '')) {
            throw new LocalizedException(__('Check the requested publication operation.'));
        }
        $state = $this->publisher->execute(
            $storeId,
            $this->number($input['generation'] ?? ''),
            $action,
            $revision,
            $actor,
            $input['starts'] ?? null,
            $input['ends'] ?? null
        );
        $this->messageManager->addSuccessMessage(__('Saved publication change #%1.', $state['generation']));
        return 0;
    }

    /**
     * Compare a page of products in the selected storefront and restore Admin scope.
     *
     * @param int $storeId
     * @param int $revision
     * @param int $category
     * @param int $cursor
     * @return array
     */
    private function compare(int $storeId, int $revision, int $category, int $cursor): array
    {
        $policy = $revision ? $this->repository->get($storeId, $revision)['policy'] : null;
        $run = function () use ($storeId, $category, $policy, $cursor): array {
            $this->environment->startEnvironmentEmulation($storeId, Area::AREA_FRONTEND, true);
            try {
                return $this->comparison->create()->page($storeId, $category, $policy, $cursor, 20);
            } finally {
                $this->environment->stopEnvironmentEmulation();
            }
        };
        return $this->state->emulateAreaCode(Area::AREA_FRONTEND, $run);
    }

    /**
     * Accept only a decimal identifier or generation.
     *
     * @param mixed $input
     * @return int
     */
    private function number(mixed $input): int
    {
        if (!is_string($input) || !preg_match('/^(0|[1-9][0-9]{0,9})$/D', $input)) {
            throw new LocalizedException(__('Check the numeric fields and try again.'));
        }
        return (int) $input;
    }
}
