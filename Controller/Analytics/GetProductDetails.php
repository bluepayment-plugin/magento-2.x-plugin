<?php

namespace BlueMedia\BluePayment\Controller\Analytics;

use BlueMedia\BluePayment\Model\Analytics;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Exception\NoSuchEntityException;

class GetProductDetails implements HttpPostActionInterface
{
    /** @var RequestInterface */
    private $request;

    /** @var JsonFactory */
    private $jsonFactory;

    /** @var Analytics */
    private $analytics;

    /** @var ProductRepositoryInterface */
    private $productRepository;

    public function __construct(
        RequestInterface $request,
        JsonFactory $jsonFactory,
        Analytics $analytics,
        ProductRepositoryInterface $productRepository
    ) {
        $this->request = $request;
        $this->jsonFactory = $jsonFactory;
        $this->analytics = $analytics;
        $this->productRepository = $productRepository;
    }

    /**
     * @inheritDoc
     */
    public function execute()
    {
        /** @var Json $resultJson */
        $resultJson = $this->jsonFactory->create();
        $productId = (int) $this->request->getParam('product_id');

        try {
            /** @var Product $product */
            $product = $this->productRepository->getById($productId);
        } catch (NoSuchEntityException $e) {
            return $resultJson->setHttpResponseCode(404)->setData([]);
        }

        if ($product->isDisabled()
            || !$product->isVisibleInSiteVisibility()
            || !in_array((int) $product->getStore()->getWebsiteId(), array_map('intval', (array) $product->getWebsiteIds()), true)
        ) {
            return $resultJson->setHttpResponseCode(404)->setData([]);
        }

        return $resultJson->setData([
            'id' => $product->getSku(),
            'name' => $product->getName(),
            'category' => $this->analytics->getCategoryName($product),
            'price' => $this->analytics->getPrice($product)
        ]);
    }
}
