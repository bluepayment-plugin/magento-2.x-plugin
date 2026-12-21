<?php

namespace BlueMedia\BluePayment\Model\Multishipping;

use BlueMedia\BluePayment\Helper\Data;
use BlueMedia\BluePayment\Model\Card;
use BlueMedia\BluePayment\Model\ConfigProvider;
use BlueMedia\BluePayment\Model\CustomFieldResolver;
use BlueMedia\BluePayment\Model\Metadata;
use BlueMedia\BluePayment\Model\Payment;
use BlueMedia\BluePayment\Model\ResourceModel\Gateway\CollectionFactory;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Convert\ConvertArray;
use Magento\Framework\HTTP\Client\Curl;
use Magento\Framework\Session\Generic;
use Magento\Multishipping\Model\Checkout\Type\Multishipping\PlaceOrderInterface;
use Magento\Sales\Api\OrderManagementInterface;
use Magento\Sales\Model\Order;
use Magento\Store\Model\ScopeInterface;
use BlueMedia\BluePayment\Model\ResourceModel\Card\CollectionFactory as CardCollectionFactory;
use BlueMedia\BluePayment\Logger\Logger;

class PlaceOrder implements PlaceOrderInterface
{
    /**
     * @var OrderManagementInterface
     */
    public $orderManagement;

    /** @var CollectionFactory */
    public $gatewayFactory;

    /** @var ScopeConfigInterface */
    public $scopeConfig;

    /** @var ConvertArray */
    public $convertArray;

    /** @var Data */
    public $helper;

    /** @var Curl */
    public $curl;

    /** @var Generic */
    public $session;

    /** @var CardCollectionFactory */
    public $cardCollectionFactory;

    /** @var Logger */
    public $logger;

    /** @var Metadata */
    public $metadata;

    /** @var CustomFieldResolver */
    public $customFieldResolver;

    /**
     * @param  OrderManagementInterface  $orderManagement
     * @param  CollectionFactory  $gatewayFactory
     * @param  ScopeConfigInterface  $scopeConfig
     * @param  ConvertArray  $convertArray
     * @param  Data  $helper
     * @param  Curl  $curl
     * @param  Generic  $session
     * @param  CardCollectionFactory  $cardCollectionFactory
     * @param  Logger  $logger
     * @param  Metadata  $metadata
     * @param  CustomFieldResolver  $customFieldResolver
     */
    /** @var ConfigProvider */
    public $configProvider;

    public function __construct(
        OrderManagementInterface $orderManagement,
        CollectionFactory $gatewayFactory,
        ScopeConfigInterface $scopeConfig,
        ConvertArray $convertArray,
        Data $helper,
        Curl $curl,
        Generic $session,
        CardCollectionFactory $cardCollectionFactory,
        Logger $logger,
        Metadata $metadata,
        CustomFieldResolver $customFieldResolver,
        ConfigProvider $configProvider
    ) {
        $this->orderManagement = $orderManagement;
        $this->gatewayFactory = $gatewayFactory;
        $this->scopeConfig = $scopeConfig;
        $this->convertArray = $convertArray;
        $this->helper = $helper;
        $this->curl = $curl;
        $this->session = $session;
        $this->cardCollectionFactory = $cardCollectionFactory;
        $this->logger = $logger;
        $this->metadata = $metadata;
        $this->customFieldResolver = $customFieldResolver;
        $this->configProvider = $configProvider;
    }

    /**
     * {@inheritdoc}
     */
    public function place(array $orderList): array
    {
        if (empty($orderList)) {
            return [];
        }

        $errorList = $this->createPayment($orderList);
        foreach ($orderList as $order) {
            try {
                $this->orderManagement->place($order);
            } catch (\Exception $e) {
                $incrementId = $order->getIncrementId();
                $errorList[$incrementId] = $e;
            }
        }

        return $errorList;
    }

    /**
     * @param Order[] $orderList
     *
     * @return array Error list
     */
    protected function createPayment(array $orderList = []): array
    {
        $productsList = [];
        $totalToPay = 0;

        foreach ($orderList as $order) {
            $payment = $order->getPayment();

            $this->logger->info('PlaceOrder:' . __LINE__, ['orderID' => $order->getIncrementId()]);

            if ($payment->getMethod() == Payment::METHOD_CODE) {
                $gatewayId = $payment->getAdditionalInformation('gateway_id');
                $useBaseCurrency = $this->scopeConfig->isSetFlag(
                    'payment/bluepayment/use_base_currency',
                    ScopeInterface::SCOPE_STORE
                );
                $currency = $useBaseCurrency ? $order->getBaseCurrencyCode() : $order->getOrderCurrencyCode();
                $serviceId = $this->scopeConfig->getValue(
                    'payment/bluepayment/' . strtolower($currency) . '/service_id',
                    ScopeInterface::SCOPE_STORE
                );
                // Set Payment Channel to Order
                $gateway = $this->gatewayFactory->create()
                    ->addFieldToFilter('gateway_service_id', $serviceId)
                    ->addFieldToFilter('gateway_id', $gatewayId)
                    ->getFirstItem();

                $order->setBlueGatewayId((int) $gatewayId);
                $order->setPaymentChannel($gateway->getData('gateway_name'));

                $this->logger->info('PlaceOrder:' . __LINE__, ['gatewayID' => $gatewayId]);

                $useBaseCurrency = $this->configProvider->isUseBaseCurrency();

                foreach ($order->getAllItems() as $item) {
                    $productsList[] = [
                        'subAmount' => $useBaseCurrency ? $item->getBaseRowTotalInclTax() : $item->getRowTotalInclTax(),
                        'params' => [
                            'productName' => ($item->getQtyOrdered() * 1) . 'x ' . $item->getName(),
                        ],
                    ];
                }

                if (!$order->getIsVirtual()
                    && ((double)$order->getShippingAmount() || $order->getShippingDescription())
                ) {
                    $productsList[] = [
                        'subAmount' => $useBaseCurrency ? (double)$order->getBaseShippingAmount() : (double)$order->getShippingAmount(),
                        'params' => [
                            'productName' => __('Shipping & Handling')->render(),
                        ],
                    ];
                }

                $totalToPay += $useBaseCurrency ? $order->getBaseGrandTotal() : $order->getGrandTotal();
            }
        }

        // @ToDo Create Payment
        $useBaseCurrency = $this->configProvider->isUseBaseCurrency();

        if ($useBaseCurrency) {
            $totalToPay = 0;
            foreach ($orderList as $o) {
                if ($o->getPayment()->getMethod() == Payment::METHOD_CODE) {
                    $totalToPay += $o->getBaseGrandTotal();
                }
            }
            $currency = $order->getBaseCurrencyCode();
        } else {
            $currency = $order->getOrderCurrencyCode();
        }

        $amount = number_format(round($totalToPay, 2), 2, '.', '');

        // Config
        $serviceId = $this->scopeConfig->getValue(
            'payment/bluepayment/' . strtolower($currency) . '/service_id',
            ScopeInterface::SCOPE_STORE
        );
        $sharedKey = $this->scopeConfig->getValue(
            'payment/bluepayment/' . strtolower($currency) . '/shared_key',
            ScopeInterface::SCOPE_STORE
        );

        $customerId = $order->getCustomerId();

        $xml = new \SimpleXMLElement('<productList/>');

        foreach ($productsList as $item) {
            if ($item['subAmount'] === null) {
                continue;
            }

            $subAmount = number_format(round($item['subAmount'], 2), 2, '.', '');

            $product = $xml->addChild('product');
            $product->addChild('subAmount', $subAmount);
            $params = $product->addChild('params');

            foreach ($item['params'] as $key => $value) {
                $param = $params->addChild('param');
                $param->addAttribute('name', $key);
                $param->addAttribute('value', $value);
            }
        }

        $params = [
            'ServiceID' => $serviceId,
            'OrderID' => Payment::QUOTE_PREFIX . $order->getQuoteId(),
            'Amount' => $amount,
            'Currency' => $currency,
            'CustomerEmail' => $order->getCustomerEmail(),
            'Products' => base64_encode($xml->asXML()),
            'GatewayID' => $gatewayId,

            'VerificationFName' => $order->getCustomerFirstname(),
            'VerificationLName' => $order->getCustomerLastname(),

            'PlatformName' => Payment::PLATFORM_NAME . ' ' . $this->metadata->getMagentoEdition(),
            'PlatformVersion' => $this->metadata->getMagentoVersion(),
            'PlatformPluginVersion' => $this->metadata->getModuleVersion(),
        ];

        /* Transaction settlement model after each payment */
        $customerNrb = $order->getCustomAttribute('customer_nrb')
            ? $order->getCustomAttribute('customer_nrb')->getValue() : null;
        $title = $order->getCustomAttribute('receiver_title')
            ? $order->getCustomAttribute('receiver_title')->getValue() : null;
        $receiverName = $order->getCustomAttribute('receiver_name')
            ? $order->getCustomAttribute('receiver_name')->getValue() : null;

        if ($customerNrb && $title && $receiverName) {
            $params['CustomerNRB'] = $customerNrb;
            $params['Title'] = $title;
            $params['ReceiverName'] = $receiverName;
        }

        if ((int) $gatewayId !== 0) {
            $params = $this->customFieldResolver->resolve(
                (int)$gatewayId,
                $order,
                $params
            );
        }

        /* Płatność one-click kartowa */
        if (ConfigProvider::ONECLICK_GATEWAY_ID == $gatewayId) {
            $cardIndex = $payment->getAdditionalInformation('gateway_index');

            /** @var Card $card */
            $card = $this->cardCollectionFactory
                ->create()
                ->addFieldToFilter('card_index', (string) $cardIndex)
                ->addFieldToFilter('customer_id', (string) $customerId)
                ->getFirstItem();

            if ($cardIndex == -1 || $card == null) {
                $params['RecurringAcceptanceState'] = 'ACCEPTED';
                $params['RecurringAction'] = 'INIT_WITH_PAYMENT';
            } else {
                $params['RecurringAction'] = 'MANUAL';
                $params['ClientHash'] = $card->getClientHash();
            }
        } else {
            $agreementsIds  = $payment->hasAdditionalInformation('agreements_ids')
                ? array_unique(explode(',', $payment->getAdditionalInformation('agreements_ids') ?: ''))
                : [];

            $agreementId = reset($agreementsIds);

            if ($agreementId) {
                $params['DefaultRegulationAcceptanceState'] = 'ACCEPTED';
                $params['DefaultRegulationAcceptanceID'] = $agreementId;
                $params['DefaultRegulationAcceptanceTime'] = date('Y-m-d H:i:s');
            }
        }

        $hashSeparator = (string) $this->scopeConfig->getValue(
            'payment/bluepayment/hash_separator',
            ScopeInterface::SCOPE_STORE,
            $order->getStoreId()
        );
        if ($hashSeparator !== '') {
            foreach ($params as $key => $value) {
                if (is_string($value)) {
                    $params[$key] = str_replace($hashSeparator, '', $value);
                }
            }
        }

        $hashArray = array_values(Payment::sortParams($params));
        $hashArray[] = $sharedKey;

        $params['Hash'] = $this->helper->generateAndReturnHash($hashArray);

        $testMode = $this->scopeConfig->getValue(
            'payment/bluepayment/test_mode',
            ScopeInterface::SCOPE_STORE
        );

        $urlGateway = $this->scopeConfig->getValue(
            'payment/bluepayment/' . ($testMode ? 'test' : 'prod') . '_address_url',
            ScopeInterface::SCOPE_STORE
        );

        $this->logger->info('PlaceOrder:' . __LINE__, [
            'serviceId' => $params['ServiceID'] ?? null,
            'orderId' => $params['OrderID'] ?? null,
            'amount' => $params['Amount'] ?? null,
            'currency' => $params['Currency'] ?? null,
            'gatewayId' => $gatewayId,
        ]);

        $this->curl->addHeader('BmHeader', 'pay-bm-continue-transaction-url');
        $this->curl->post($urlGateway, $params);
        $response = $this->curl->getBody();

        $xml = simplexml_load_string(
            $response,
            \SimpleXMLElement::class,
            LIBXML_NOCDATA | LIBXML_NONET
        );

        $redirectUrl = property_exists($xml, 'redirecturl') ? (string)$xml->redirecturl : null;
        $this->session->setAuthorizationRedirect($redirectUrl);

        $this->logger->info('PlaceOrder:' . __LINE__, [
            'orderId' => $params['OrderID'] ?? null,
            'gatewayId' => $gatewayId,
            'hasRedirectUrl' => $redirectUrl !== null,
        ]);

        return [];
    }
}
