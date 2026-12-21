<?php

namespace BlueMedia\BluePayment\Controller\Processing;

use BlueMedia\BluePayment\Helper\Data;
use BlueMedia\BluePayment\Logger\Logger;
use BlueMedia\BluePayment\Model\ConfigProvider;
use BlueMedia\BluePayment\Model\GetStateForStatus;
use BlueMedia\BluePayment\Model\Payment;
use BlueMedia\BluePayment\Model\PaymentFactory;
use BlueMedia\BluePayment\Model\ResourceModel\Gateway\CollectionFactory;
use BlueMedia\BluePayment\Model\SendConfirmationEmail;
use Exception;
use Magento\Checkout\Model\Session;
use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Response\Http;
use Magento\Framework\App\ResponseInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\ResourceModel\Order\Status\Collection;
use Magento\Store\Model\ScopeInterface;
use SimpleXMLElement;

/**
 * Create payment (Autopay transaction) controller
 */
class Create extends Action
{
    public const IFRAME_GATEWAY_ID = 'IFRAME';
    public const BLIK_CODE_LENGTH = 6;

    /** @var OrderFactory */
    public $orderFactory;

    /** @var Session */
    public $session;

    /** @var Logger */
    public $logger;

    /** @var ScopeConfigInterface */
    public $scopeConfig;

    /** @var Data */
    public $helper;

    /** @var JsonFactory */
    public $resultJsonFactory;

    /** @var Collection  */
    public $collection;

    /** @var CollectionFactory */
    public $gatewayFactory;

    /** @var Payment */
    public $bluepayment;

    /** @var GetStateForStatus */
    public $getStateForStatus;

    /** @var ConfigProvider */
    public $configProvider;

    /** @var OrderRepositoryInterface */
    private $orderRepository;

    /** @var SendConfirmationEmail */
    private $sendConfirmationEmail;

    /**
     * Create constructor.
     *
     * @param  Context  $context
     * @param  PaymentFactory  $paymentFactory
     * @param  OrderFactory  $orderFactory
     * @param  Session  $session
     * @param  Logger  $logger
     * @param  ScopeConfigInterface  $scopeConfig
     * @param  Data  $helper
     * @param  JsonFactory  $resultJsonFactory
     * @param  Collection  $collection
     * @param  CollectionFactory  $gatewayFactory
     * @param  GetStateForStatus  $getStateForStatus
     * @param  ConfigProvider  $configProvider
     * @param  OrderRepositoryInterface  $orderRepository
     * @param  SendConfirmationEmail  $sendConfirmationEmail
     */
    public function __construct(
        Context $context,
        PaymentFactory $paymentFactory,
        OrderFactory $orderFactory,
        Session $session,
        Logger $logger,
        ScopeConfigInterface $scopeConfig,
        Data $helper,
        JsonFactory $resultJsonFactory,
        Collection $collection,
        CollectionFactory $gatewayFactory,
        GetStateForStatus $getStateForStatus,
        ConfigProvider $configProvider,
        OrderRepositoryInterface $orderRepository,
        SendConfirmationEmail $sendConfirmationEmail
    ) {
        $this->scopeConfig = $scopeConfig;
        $this->logger = $logger;
        $this->session = $session;
        $this->orderFactory = $orderFactory;
        $this->helper = $helper;
        $this->resultJsonFactory = $resultJsonFactory;
        $this->collection = $collection;
        $this->gatewayFactory = $gatewayFactory;
        $this->getStateForStatus = $getStateForStatus;
        $this->configProvider = $configProvider;
        $this->orderRepository = $orderRepository;
        $this->sendConfirmationEmail = $sendConfirmationEmail;

        $this->bluepayment = $paymentFactory->create();

        parent::__construct($context);
    }

    /**
     * Rozpoczęcie procesu płatności
     *
     * @return ResponseInterface|Json
     */
    public function execute()
    {
        try {
            $session       = $this->session;
            $quoteModuleId = $session->getBluePaymentQuoteId();
            $this->logger->info('CREATE:' . __LINE__, ['quoteModuleId' => $quoteModuleId]);
            $session->setQuoteId($quoteModuleId);
            $sessionLastRealOrderSessionId = $session->getLastRealOrderId();

            $this->logger->info('CREATE:' . __LINE__, [
                'sessionLastRealOrderSessionId' => $sessionLastRealOrderSessionId
            ]);

            $gatewayId = (int) $this->getRequest()->getParam('gateway_id', 0);
            $automatic = (bool) $this->getRequest()->getParam('automatic', false);
            $cardIndex = (int) $this->getRequest()->getParam('card_index', 0);
            $paymentToken = (string) $this->getRequest()->getParam('token', '');
            $resultJson = $this->resultJsonFactory->create();

            $order = $this->orderFactory->create()->loadByIncrementId($sessionLastRealOrderSessionId);
            if (!$order->getId()) {
                $this->logger->info('CREATE:' . __LINE__, ['Zamówienie bez identyfikatora']);
                return $automatic === true
                    ? $resultJson->setData(['error' => true])
                    : $this->_redirect('checkout/cart');
            }

            $orderPayment = $order->getPayment();
            $orderPaymentState = $orderPayment
                ? (string) $orderPayment->getAdditionalInformation('bluepayment_state')
                : '';
            $isPaid = $orderPaymentState === Payment::PAYMENT_STATUS_SUCCESS
                || (float) $order->getTotalPaid() > 0
                || $order->getState() === Order::STATE_COMPLETE;
            if ($isPaid || in_array($order->getState(), [Order::STATE_CLOSED, Order::STATE_CANCELED], true)) {
                if ($automatic === true) {
                    return $resultJson->setData(['error' => true]);
                }

                return $this->_redirect(
                    $isPaid ? 'checkout/onepage/success' : 'checkout/cart',
                    ['_scope' => $order->getStoreId(), '_secure' => true]
                );
            }

            if ($this->configProvider->isUseBaseCurrency((int) $order->getStoreId())) {
                $currency = $order->getBaseCurrencyCode();
            } else {
                $currency = $order->getOrderCurrencyCode();
            }

            $this->logger->info('CREATE:' . __LINE__, [
                'orderId' => $order->getId(),
                'currency' => $currency
            ]);

            $serviceId      = $this->scopeConfig->getValue(
                'payment/bluepayment/'.strtolower($currency).'/service_id',
                ScopeInterface::SCOPE_STORE
            );
            $sharedKey      = $this->scopeConfig->getValue(
                'payment/bluepayment/'.strtolower($currency).'/shared_key',
                ScopeInterface::SCOPE_STORE
            );
            $orderId        = $order->getRealOrderId();
            $agreementsIds  = $orderPayment && $orderPayment->hasAdditionalInformation('agreements_ids')
                ? array_unique(explode(',', $orderPayment->getAdditionalInformation('agreements_ids') ?: ''))
                : [];

            $unchangeableStatuses = $this->configProvider->getUnchangableStatuses();
            $status = $this->configProvider->getStatusWaitingPayment();
            $state = $this->getStateForStatus->execute($status, Order::STATE_PENDING_PAYMENT);

            if (!in_array($order->getStatus(), $unchangeableStatuses)) {
                $this->logger->info('CREATE:' . __LINE__, ['state' => $state]);
                $this->logger->info('CREATE:' . __LINE__, ['status' => $status]);

                $order->setState($state)
                    ->setStatus($status);
            }

            // Set Payment Channel to Order
            $gateway = $this->gatewayFactory->create()
                ->addFieldToFilter('gateway_service_id', $serviceId)
                ->addFieldToFilter('gateway_id', $gatewayId)
                ->getFirstItem();

            $order->setBlueGatewayId($gatewayId);
            $order->setPaymentChannel($gateway->getData('gateway_name'));

            $this->orderRepository->save($order);
            $this->sendConfirmationEmail->execute($order);

            $this->logger->info('CREATE:' . __LINE__, [
                'orderId' => $order->getId(),
                'gatewayId' => $gatewayId,
                'automatic' => $automatic === true ? 'true' : 'false'
            ]);

            if (ConfigProvider::CARD_GATEWAY_ID == $gatewayId && $automatic === true) {
                if ($paymentToken === '') {
                    $resultJson->setData(['error' => true]);
                    return $resultJson;
                }

                $params = $this->bluepayment->getFormRedirectFields(
                    $order,
                    $gatewayId,
                    $agreementsIds,
                    true,
                    '',
                    $paymentToken
                );

                $resultJson->setData(
                    $this->prepareWidgetTokenJsonResponse($order, $serviceId, $sharedKey, $params)
                );
                return $resultJson;
            }

            if (ConfigProvider::BLIK_GATEWAY_ID == $gatewayId && $automatic === true) {
                $authorizationCode = $this->getRequest()->getParam('code', 0);
                $this->logger->info('CREATE:' . __LINE__, [
                    'orderId' => $orderId,
                    'gatewayId' => $gatewayId,
                ]);

                if ($this->validateBlikCode($authorizationCode)) {
                    $params = $this->bluepayment->getFormRedirectFields(
                        $order,
                        $gatewayId,
                        $agreementsIds,
                        true,
                        $authorizationCode
                    );

                    $xml = $this->sendRequest($params);

                    if ($xml === false) {
                        $resultJson->setData([
                            'error' => true
                        ]);
                        return $resultJson;
                    }

                    $hashData  = [$serviceId, $orderId, $sharedKey];
                    $hash = $this->helper->generateAndReturnHash($hashData);

                    $params = [
                        'ServiceID' => $serviceId,
                        'OrderID' => $orderId,
                        'GatewayID' => $gatewayId,
                        'hash' => $hash,
                        'confirmation' => property_exists($xml, 'confirmation') ? (string)$xml->confirmation : null,
                        'paymentStatus' => property_exists($xml, 'status') ? (string)$xml->status : null,
                    ];
                    $result = $this->prepareBlikJsonResponse($authorizationCode, $params);

                    $resultJson->setData($result);
                    return $resultJson;
                }

                $this->logger->info('CREATE: ' . __LINE__ . 'Invalid BLIK code');

                $resultJson->setData([
                    'status' => false,
                    'code' => $authorizationCode
                ]);
                return $resultJson;
            }

            if (ConfigProvider::GPAY_GATEWAY_ID == $gatewayId && $automatic === true) {
                $token = $this->getRequest()->getParam('token');

                $this->logger->info('CREATE:' . __LINE__, [
                    'orderId' => $orderId,
                    'gatewayId' => $gatewayId,
                ]);

                $params = $this->bluepayment->getFormRedirectFields(
                    $order,
                    $gatewayId,
                    $agreementsIds,
                    true,
                    '',
                    $token
                );

                $xml = $this->sendRequest($params);

                if ($xml === false) {
                    $resultJson->setData([
                        'error' => true
                    ]);
                    return $resultJson;
                }

                $hashData  = [$serviceId, $orderId, $sharedKey];
                $hash = $this->helper->generateAndReturnHash($hashData);

                $params = [
                    'ServiceID' => $serviceId,
                    'OrderID' => $orderId,
                    'GatewayID' => $gatewayId,
                    'hash' => $hash,
                    'paymentStatus' => property_exists($xml, 'status') ? (string) $xml->status : null, // GPay has "status" key
                    'redirectUrl' => property_exists($xml, 'redirecturl') ? (string) $xml->redirecturl : null,
                ];
                $result = $this->prepareGPayJsonResponse($this->bluepayment->getUrlGateway(), $params);

                $resultJson->setData($result);
                return $resultJson;
            }

            if (ConfigProvider::ONECLICK_GATEWAY_ID == $gatewayId) {
                if ($automatic === true && $paymentToken === '') {
                    $resultJson->setData(['error' => true]);
                    return $resultJson;
                }

                $params = $this->bluepayment->getFormRedirectFields(
                    $order,
                    $gatewayId,
                    $agreementsIds,
                    $automatic,
                    '',
                    $paymentToken,
                    $cardIndex
                );

                if ($automatic === true) {
                    $resultJson->setData(
                        $this->prepareWidgetTokenJsonResponse($order, $serviceId, $sharedKey, $params)
                    );
                    return $resultJson;
                }

                $xml = $this->sendRequest($params);

                if ($xml === false) {
                    $resultJson->setData([
                        'error' => true
                    ]);
                    return $resultJson;
                }

                $redirecturl = property_exists($xml, 'redirecturl') ? (string) $xml->redirecturl : null;
                if ($redirecturl) {
                    // 3DS
                    $this->logger->info('CREATE:' . __LINE__, [
                        'orderId' => $orderId,
                        'gatewayId' => $gatewayId,
                        'hasRedirectUrl' => true,
                    ]);

                    /** @var Http $response */
                    $response = $this->getResponse();
                    return $response->setRedirect($redirecturl);
                }

                $paymentStatus = property_exists($xml, 'paymentStatus') ? (string) $xml->paymentStatus : null;
                if ($paymentStatus == Payment::PAYMENT_STATUS_SUCCESS) {
                    // Got success status

                    return $this->_redirect('checkout/onepage/success', ['_scope' => $order->getStoreId(), '_secure' => true]);
                }

                // Otherwise - redirect to "waiting" page
                $hashData  = [$serviceId, $orderId, $sharedKey];
                $redirectHash = $this->helper->generateAndReturnHash($hashData);

                return $this->_redirect('bluepayment/processing/back', [
                    '_secure' => true,
                    '_scope' => $order->getStoreId(),
                    '_query' => [
                        'ServiceID' => $serviceId,
                        'OrderID' => $orderId,
                        'Hash' => $redirectHash
                    ]
                ]);
            }

            $params = $this->bluepayment->getFormRedirectFields(
                $order,
                $gatewayId,
                $agreementsIds
            );
            $xml = $this->sendRequest($params);

            $redirecturl = property_exists($xml, 'redirecturl') ? (string)$xml->redirecturl : null;

            if ($redirecturl !== null) {
                $this->logger->info('CREATE:' . __LINE__, [
                    'orderId' => $orderId,
                    'gatewayId' => $gatewayId,
                    'hasRedirectUrl' => true,
                ]);

                $waitingPage = $this->scopeConfig->getValue(
                    'payment/bluepayment/waiting_page',
                    ScopeInterface::SCOPE_STORE
                );

                if ($waitingPage) {
                    $waitingPageSeconds = $this->scopeConfig->getValue(
                        'payment/bluepayment/waiting_page_seconds',
                        ScopeInterface::SCOPE_STORE
                    );

                    // Redirect only if set in settings
                    $session->setRedirectUrl($redirecturl);
                    $session->setWaitingPageSeconds($waitingPageSeconds);

                    $response = $this->getResponse();
                    return $response->setRedirect('/bluepayment/processing/redirect');
                }

                /** @var Http $response */
                $response = $this->getResponse();
                return $response->setRedirect($redirecturl);
            }

            // Otherwise - redirect to "back" page
            $hashData  = [$serviceId, $orderId, $sharedKey];
            $redirectHash = $this->helper->generateAndReturnHash($hashData);

            return $this->_redirect('bluepayment/processing/back', [
                '_secure' => true,
                '_scope' => $order->getStoreId(),
                '_query' => [
                    'ServiceID' => $serviceId,
                    'OrderID' => $orderId,
                    'Hash' => $redirectHash
                ]
            ]);
        } catch (Exception $e) {
            $this->logger->critical($e);
        }

        return $this->_redirect('checkout/cart');
    }

    /**
     * @param  string  $code
     *
     * @return bool
     */
    private function validateBlikCode(string $code): bool
    {
        return false === empty($code) && self::BLIK_CODE_LENGTH === strlen($code);
    }

    /**
     * @param  string  $authorizationCode
     * @param  array  $params
     *
     * @return array
     */
    private function prepareBlikJsonResponse(string $authorizationCode, array $params): array
    {
        $params['GatewayID'] = (string) $params['GatewayID'];
        $params['AuthorizationCode'] = $authorizationCode;

        return [
            'gateway_url' => $this->bluepayment->getUrlGateway(),
            'params' => $params,
        ];
    }

    /**
     * @param  string  $gatewayUrl
     * @param  array  $params
     *
     * @return array
     */
    private function prepareGPayJsonResponse(string $gatewayUrl, array $params): array
    {
        $params['GatewayID'] = (string) $params['GatewayID'];

        return [
            'gateway_url' => $gatewayUrl,
            'params' => $params,
        ];
    }

    /**
     * @param  array  $params
     *
     * @return SimpleXMLElement|false
     */
    private function sendRequest(array $params)
    {
        $this->logger->info('CREATE:' . __LINE__, [
            'serviceId' => $params['ServiceID'] ?? null,
            'orderId' => $params['OrderID'] ?? null,
            'amount' => $params['Amount'] ?? null,
            'currency' => $params['Currency'] ?? null,
            'gatewayId' => $params['GatewayID'] ?? null,
        ]);
        $response = $this->bluepayment->sendRequest($params);
        $this->logger->info('CREATE:' . __LINE__, [
            'orderId' => $params['OrderID'] ?? null,
            'gatewayId' => $params['GatewayID'] ?? null,
            'confirmation' => $response !== false && property_exists($response, 'confirmation')
                ? (string) $response->confirmation
                : null,
            'status' => $response !== false && property_exists($response, 'status')
                ? (string) $response->status
                : null,
        ]);

        return $response;
    }

    /**
     * @param Order $order
     * @param string $serviceId
     * @param string $sharedKey
     * @param array $params
     * @return array
     */
    private function prepareWidgetTokenJsonResponse(
        Order $order,
        string $serviceId,
        string $sharedKey,
        array $params
    ): array {
        $xml = $this->sendRequest($params);

        if ($xml === false) {
            return [
                'error' => true,
            ];
        }

        $redirectUrl = property_exists($xml, 'redirecturl') ? (string) $xml->redirecturl : null;

        if ($redirectUrl) {
            return [
                'redirect_url' => $redirectUrl,
            ];
        }

        $backUrl = $this->prepareBackUrl($order, $serviceId, $sharedKey);

        return [
            'redirect_url' => $backUrl,
        ];
    }

    /**
     * @param Order $order
     * @param string $serviceId
     * @param string $sharedKey
     * @return string
     */
    private function prepareBackUrl(Order $order, string $serviceId, string $sharedKey): string
    {
        $hashData  = [$serviceId, $order->getRealOrderId(), $sharedKey];
        $redirectHash = $this->helper->generateAndReturnHash($hashData);

        return $this->_url->getUrl('bluepayment/processing/back', [
            '_secure' => true,
            '_scope' => $order->getStoreId(),
            '_query' => [
                'ServiceID' => $serviceId,
                'OrderID' => $order->getRealOrderId(),
                'Hash' => $redirectHash
            ]
        ]);
    }
}
