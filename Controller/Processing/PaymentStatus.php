<?php

declare(strict_types=1);

namespace BlueMedia\BluePayment\Controller\Processing;

use BlueMedia\BluePayment\Helper\Data;
use BlueMedia\BluePayment\Logger\Logger;
use BlueMedia\BluePayment\Model\Payment;
use Exception;
use Magento\Checkout\Model\Session;
use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResponseInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Email\Sender\OrderSender;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory;
use Magento\Store\Model\ScopeInterface;
use Psr\Log\LoggerInterface;

/**
 * Class Create
 */
class PaymentStatus extends Action
{
    /** @var Session */
    public $session;

    /** @var LoggerInterface */
    public $logger;

    /** @var ScopeConfigInterface */
    public $scopeConfig;

    /** @var OrderSender */
    public $orderSender;

    /** @var Data */
    public $helper;

    /** @var JsonFactory */
    public $resultJsonFactory;

    /** @var OrderFactory */
    public $orderFactory;

    /** @var CollectionFactory */
    public $orderCollectionFactory;

    /**
     * Create constructor.
     *
     * @param Context $context
     * @param OrderSender $orderSender
     * @param Session $session
     * @param Logger $logger
     * @param ScopeConfigInterface $scopeConfig
     * @param Data $helper
     * @param JsonFactory $resultJsonFactory
     * @param OrderFactory $orderFactory
     * @param CollectionFactory $orderCollectionFactory
     */
    public function __construct(
        Context $context,
        OrderSender $orderSender,
        Session $session,
        Logger $logger,
        ScopeConfigInterface $scopeConfig,
        Data $helper,
        JsonFactory $resultJsonFactory,
        OrderFactory $orderFactory,
        CollectionFactory $orderCollectionFactory
    ) {
        $this->orderSender = $orderSender;
        $this->session = $session;
        $this->logger = $logger;
        $this->scopeConfig = $scopeConfig;
        $this->helper = $helper;
        $this->resultJsonFactory = $resultJsonFactory;
        $this->orderFactory = $orderFactory;
        $this->orderCollectionFactory = $orderCollectionFactory;

        parent::__construct($context);
    }

    /**
     * Get order payment status
     *
     * @return Json|ResponseInterface
     */
    public function execute()
    {
        $resultJson = $this->resultJsonFactory->create();
        $orderId = $this->getRequest()->getParam('OrderID', false);
        $hasOrderIdParam = $orderId !== false;

        if ($hasOrderIdParam) {
            if (!is_string($orderId) || trim($orderId) === '') {
                $resultJson->setData([
                    'error' => true,
                    'message' => 'Invalid hash.',
                ]);

                return $resultJson;
            }

            if (substr($orderId, 0, strlen(Payment::QUOTE_PREFIX)) === Payment::QUOTE_PREFIX) {
                $quoteId = substr($orderId, strlen(Payment::QUOTE_PREFIX));

                $order = $this->orderCollectionFactory->create()
                    ->addFieldToFilter('quote_id', $quoteId)
                    ->getFirstItem();
            } else {
                // Check status after back.
                $order = $this->orderFactory->create()->loadByIncrementId($orderId);
            }
        } else {
            // Check status on cart.
            $order = $this->session->getLastRealOrder();
        }

        if (!$order || !$order->getId()) {
            $resultJson->setData([
                'error' => true,
                'message' => $hasOrderIdParam
                    ? 'Invalid hash.'
                    : (string) __('Unable to retrieve payment status.'),
            ]);

            return $resultJson;
        }

        $storeId = (int) $order->getStoreId();
        $useBaseCurrency = $this->scopeConfig->isSetFlag(
            'payment/bluepayment/use_base_currency',
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
        $currency = strtolower(
            $useBaseCurrency ? (string) $order->getBaseCurrencyCode() : (string) $order->getOrderCurrencyCode()
        );
        $serviceId = $this->scopeConfig->getValue(
            'payment/bluepayment/' . $currency . '/service_id',
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
        $sharedKey = $this->scopeConfig->getValue(
            'payment/bluepayment/' . $currency . '/shared_key',
            ScopeInterface::SCOPE_STORE,
            $storeId
        );

        if ($orderId) {
            $hash = $this->getRequest()->getParam('Hash');

            if (!$this->helper->isValidReturnHash($serviceId, $orderId, $sharedKey, $hash, $storeId)) {
                // Check hash for being sure.

                $resultJson->setData([
                    'error' => true,
                    'message' => 'Invalid hash.',
                ]);

                return $resultJson;
            }
        } else {
            $orderId = $order->getIncrementId();
        }

        try {
            // Get payment info
            /** @var Order\Payment $payment */
            $payment = $order->getPayment();
            $status = $payment->getAdditionalInformation('bluepayment_state');

            if (empty(trim((string) $serviceId)) || empty(trim((string) $sharedKey))) {
                $resultJson->setData([
                    'error' => true,
                    'message' => (string) __('Unable to retrieve payment status.'),
                ]);

                return $resultJson;
            }

            // Generate hash
            $hashData = [$serviceId, $orderId, $sharedKey];
            $hash = $this->helper->generateAndReturnHash($hashData, $storeId);

            $resultJson->setData([
                'Status' => $status,
                'ServiceID' => $serviceId,
                'OrderID' => $orderId,
                'hash' => $hash,
            ]);

            return $resultJson;
        } catch (Exception $e) {
            $this->logger->critical($e);
        }

        return parent::_redirect('checkout/cart');
    }
}
