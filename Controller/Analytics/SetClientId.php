<?php

namespace BlueMedia\BluePayment\Controller\Analytics;

use BlueMedia\BluePayment\Model\Analytics;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Api\Data\CartInterface;
use Magento\Store\Model\StoreManagerInterface;

class SetClientId implements HttpPostActionInterface
{
    /** @var RequestInterface */
    private $request;

    /** @var JsonFactory */
    private $jsonFactory;


    /** @var CartRepositoryInterface */
    private $cartRepository;

    /** @var StoreManagerInterface */
    private $storeManager;

    /** @var Analytics */
    private $analytics;

    public function __construct(
        RequestInterface $request,
        JsonFactory $jsonFactory,
        CartRepositoryInterface $cartRepository,
        StoreManagerInterface $storeManager,
        Analytics $analytics
    ) {
        $this->request = $request;
        $this->jsonFactory = $jsonFactory;
        $this->cartRepository = $cartRepository;
        $this->storeManager = $storeManager;
        $this->analytics = $analytics;
    }

    /**
     * @inheritDoc
     */
    public function execute()
    {
        /** @var Json $resultJson */
        $resultJson = $this->jsonFactory->create();
        $clientId = $this->request->getParam('client_id');

        if (!is_string($clientId) || preg_match('/^[A-Za-z0-9._-]{1,64}$/', $clientId) !== 1) {
            return $resultJson->setHttpResponseCode(400)->setData(['error' => true]);
        }

        $quote = $this->analytics->getQuote();
        if (!$quote->getId()) {
            return $resultJson->setData([
                'client_id' => $clientId,
                'cart_store_id' => null,
                'store_id' => $this->storeManager->getStore()->getId(),
            ]);
        }

        $quote->setGaClientId($clientId);
        $this->cartRepository->save($quote);

        return $resultJson->setData([
            'client_id' => $clientId,
            'cart_store_id' => $quote->getStoreId(),
            'store_id' => $this->storeManager->getStore()->getId(),
        ]);
    }
}
