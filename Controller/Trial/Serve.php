<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Controller\Trial;

use KramKit\AutomaticRelatedProducts\Model\Trial\Storefront;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Exception\InputException;

class Serve implements HttpPostActionInterface, CsrfAwareActionInterface
{
    private const MAX_REQUEST_BYTES = 2048;

    /**
     * @param Http $request
     * @param JsonFactory $results
     * @param Storefront $storefront
     */
    public function __construct(
        private readonly Http $request,
        private readonly JsonFactory $results,
        private readonly Storefront $storefront
    ) {
    }

    /**
     * Handle a private JSON delivery or exposure request.
     *
     * @return Json
     */
    public function execute(): Json
    {
        $result = $this->results->create();
        $result->setHeader('Cache-Control', 'private, no-store, max-age=0', true);
        $result->setHeader('Pragma', 'no-cache', true);
        $result->setHeader('X-Content-Type-Options', 'nosniff', true);
        $contentType = explode(';', (string) $this->request->getHeader('Content-Type'), 2)[0];
        if (strtolower(trim($contentType)) !== 'application/json') {
            return $result->setHttpResponseCode(415)->setData(['error' => (string) __('Use application/json.')]);
        }

        $body = (string) $this->request->getContent();
        if (strlen($body) > self::MAX_REQUEST_BYTES) {
            return $result->setHttpResponseCode(413)->setData(['error' => (string) __('The request is too large.')]);
        }
        $data = json_decode($body, true, 4);
        if (!is_array($data) || array_is_list($data)) {
            return $result->setHttpResponseCode(400)->setData(['error' => (string) __('Provide a JSON object.')]);
        }

        try {
            $response = $this->storefront->respond($data, (string) $this->request->getHeader('X-KramKit-Trial-Key'));
            return $result->setData($response);
        } catch (AuthorizationException $exception) {
            return $result->setHttpResponseCode(401)->setData(['error' => $exception->getMessage()]);
        } catch (InputException $exception) {
            return $result->setHttpResponseCode(400)->setData(['error' => $exception->getMessage()]);
        }
    }

    /**
     * Use the framework exception if request validation fails.
     *
     * @param RequestInterface $request
     * @return InvalidRequestException|null
     */
    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    /**
     * Use the endpoint credential policy instead of the session form key.
     *
     * @param RequestInterface $request
     * @return bool|null
     */
    public function validateForCsrf(RequestInterface $request): ?bool
    {
        // Enrollment writes require an explicit backend credential in a custom header.
        return true;
    }
}
