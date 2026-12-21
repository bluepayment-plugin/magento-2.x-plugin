<?php

namespace BlueMedia\BluePayment\Model;

use BlueMedia\BluePayment\Api\TransactionRepositoryInterface;
use BlueMedia\BluePayment\Block\Form;
use BlueMedia\BluePayment\Block\Info;
use BlueMedia\BluePayment\Exception\EmptyRemoteIdException;
use BlueMedia\BluePayment\Exception\WebapiUnavailableException;
use BlueMedia\BluePayment\Helper\Data;
use BlueMedia\BluePayment\Helper\Gateways;
use BlueMedia\BluePayment\Helper\Refunds;
use BlueMedia\BluePayment\Helper\Webapi;
use BlueMedia\BluePayment\Logger\Logger as BMLogger;
use BlueMedia\BluePayment\Model\ResourceModel\Card as CardResource;
use BlueMedia\BluePayment\Model\ResourceModel\Card\CollectionFactory as CardCollectionFactory;
use BlueMedia\BluePayment\Model\ResourceModel\Gateway\CollectionFactory as GatewayFactory;
use DateTimeZone;
use DOMDocument;
use DOMElement;
use DOMException;
use Exception;
use Magento\Framework\Api\AttributeValueFactory;
use Magento\Framework\Api\ExtensionAttributesFactory;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Data\Collection\AbstractDb;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\AlreadyExistsException;
use Magento\Framework\Exception\CouldNotSaveException;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\HTTP\Client\Curl;
use Magento\Framework\Model\Context;
use Magento\Framework\Model\ResourceModel\AbstractResource;
use Magento\Framework\Registry;
use Magento\Framework\UrlInterface;
use Magento\Payment\Helper\Data as PaymentData;
use Magento\Payment\Model\InfoInterface;
use Magento\Payment\Model\Method\AbstractMethod;
use Magento\Payment\Model\Method\Logger;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory as OrderCollectionFactory;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\Store;
use SimpleXMLElement;

/**
 * BluePayment class
 */
class Payment extends AbstractMethod
{
    public const PLATFORM_NAME = 'Magento';

    public const METHOD_CODE = 'bluepayment';
    public const IFRAME_SCREEN_TYPE = 'IFRAME';
    public const SEPARATED_PREFIX_CODE = 'bluepayment_';

    /**
     * Stałe statusów płatności
     */
    public const PAYMENT_STATUS_PENDING = 'PENDING';
    public const PAYMENT_STATUS_SUCCESS = 'SUCCESS';
    public const PAYMENT_STATUS_FAILURE = 'FAILURE';

    /**
     * Stałe potwierdzenia autentyczności transakcji
     */
    public const TRANSACTION_CONFIRMED = 'CONFIRMED';
    public const TRANSACTION_NOTCONFIRMED = 'NOTCONFIRMED';

    public const QUOTE_PREFIX = 'QUOTE_';

    /** @var string[] */
    private static $orderParams = [
        'ServiceID', // 1
        'OrderID', // 2
        'Amount', // 3
        'GatewayID', // 5
        'Currency', // 6
        'CustomerEmail', // 7
        'Language', // 7
        'CustomerIP', // 13
        'Title', // 14
        'Products', // 16
        'CustomerPhone', // 17
        'ValidityTime', // 19
        'VerificationFName', // 25
        'VerificationLName', // 26
        'LinkValidityTime', // 34
        'RecurringAcceptanceState', // 35
        'RecurringAction', // 36
        'ClientHash', // 37
        'AuthorizationCode', // 40
        'ScreenType', // 41
        'ReturnURL', // 45
        'PaymentToken', // 47
        'DefaultRegulationAcceptanceState', // 51
        'DefaultRegulationAcceptanceID', // 52
        'DefaultRegulationAcceptanceTime', // 53
        'PlatformName', // 170
        'PlatformVersion', // 171
        'PlatformPluginVersion', // 172
    ];

    /**
     * @var string[]
     */
    private $checkHashArray = [];

    /**
     * Unikatowy wewnętrzny identyfikator metody płatności
     *
     * @var string [a-z0-9_]
     */
    protected $_code = self::METHOD_CODE;

    /**
     * Blok z formularza płatności
     *
     * @var string
     */
    protected $_formBlockType = Form::class;

    /** @var string */
    protected $_infoBlockType = Info::class;

    /**
     * Czy ta opcja płatności może być pokazywana na stronie
     * płatności w zakupach typu 'checkout' ?
     *
     * @var bool
     */
    protected $_canUseCheckout = true;

    /**
     * Czy ta metoda płatności jest bramką (online auth/charge) ?
     *
     * @var bool
     */
    protected $_isGateway = false;

    /**
     * Możliwość użycia formy płatności z panelu administracyjnego
     *
     * @var bool
     */
    protected $_canUseInternal = true;

    /**
     * Możliwość zwrotu on-line
     *
     * @var bool
     */
    protected $_canRefund = true;

    /**
     * Możliwość częściowego zwrotu
     *
     * @var bool
     */
    protected $_canRefundInvoicePartial = true;

    /**
     * Czy wymagana jest inicjalizacja ?
     *
     * @var bool
     */
    protected $_isInitializeNeeded = false;

    /**
     * @var bool
     */
    protected $_canOrder = true;

    protected $_canAuthorize = false;
    protected $_canCapture = false;

    /**
     * Is separated method?
     *
     * Currently used only for GraphQL integration.
     *
     * @var bool
     */
    private $isSeparated = false;

    /**
     * Related gateway (channel) model.
     *
     * Currently used only for GraphQL integration.
     *
     * @var null|Gateway
     */
    private $gatewayModel = null;

    /** @var OrderFactory */
    private $orderFactory;

    /** @var CardFactory */
    private $cardFactory;

    /** @var CardCollectionFactory */
    private $cardCollectionFactory;

    /** @var CardResource */
    private $cardResource;

    /** @var Curl */
    private $curl;

    /** @var BMLogger */
    private $bmLooger;

    /** @var Data */
    private $helper;

    /** @var UrlInterface */
    private $url;

    /** @var TransactionFactory */
    private $transactionFactory;

    /** @var TransactionRepositoryInterface */
    private $transactionRepository;

    /** @var OrderRepositoryInterface */
    private $orderRepository;

    /** @var GatewayFactory */
    private $gatewayFactory;

    /** @var Refunds */
    private $refunds;

    /** @var OrderCollectionFactory */
    private $orderCollectionFactory;

    /** @var string */
    private $title;

    /** @var ConfigProvider */
    private $configProvider;

    /** @var Webapi */
    private $webapi;

    /** @var GetStateForStatus */
    private $getStateForStatus;

    /** @var GetStoreByServiceId */
    private $getStoreByServiceId;

    /** @var GetTransactionLifetime */
    private $getTransactionLifetime;

    /** @var Metadata */
    private $metadata;

    /** @var GetPhoneForOrder */
    private $getPhoneForOrder;

    /**
     * Payment constructor.
     *
     * @param  Data  $helper
     * @param  UrlInterface  $url
     * @param  OrderFactory  $orderFactory
     * @param  Context  $context
     * @param  Registry  $registry
     * @param  ExtensionAttributesFactory  $extensionFactory
     * @param  AttributeValueFactory  $customAttributeFactory
     * @param  PaymentData  $paymentData
     * @param  ScopeConfigInterface  $scopeConfig
     * @param  Logger  $logger
     * @param  TransactionFactory  $transactionFactory
     * @param  TransactionRepositoryInterface  $transactionRepository
     * @param  CardFactory  $cardFactory
     * @param  CardCollectionFactory  $cardCollectionFactory
     * @param  CardResource  $cardResource
     * @param  OrderCollectionFactory  $orderCollectionFactory
     * @param  Curl  $curl
     * @param  BMLogger  $bmLogger
     * @param  OrderRepositoryInterface  $orderRepository
     * @param  GatewayFactory  $gatewayFactory
     * @param  Refunds  $refunds
     * @param  ConfigProvider  $configProvider
     * @param  Webapi  $webapi
     * @param  GetStateForStatus  $getStateForStatus
     * @param  GetStoreByServiceId  $getStoreByServiceId
     * @param  GetTransactionLifetime  $getTransactionLifetime
     * @param  Metadata  $metadata
     * @param  GetPhoneForOrder  $getPhoneForOrder
     * @param  SendConfirmationEmail  $sendConfirmationEmail
     * @param  AbstractResource|null  $resource
     * @param  AbstractDb|null  $resourceCollection
     * @param  array  $data
     */
    public function __construct(
        Data $helper,
        UrlInterface $url,
        OrderFactory $orderFactory,
        Context $context,
        Registry $registry,
        ExtensionAttributesFactory $extensionFactory,
        AttributeValueFactory $customAttributeFactory,
        PaymentData $paymentData,
        ScopeConfigInterface $scopeConfig,
        Logger $logger,
        TransactionFactory $transactionFactory,
        TransactionRepositoryInterface $transactionRepository,
        CardFactory $cardFactory,
        CardCollectionFactory $cardCollectionFactory,
        CardResource $cardResource,
        OrderCollectionFactory $orderCollectionFactory,
        Curl $curl,
        BMLogger $bmLogger,
        OrderRepositoryInterface $orderRepository,
        GatewayFactory $gatewayFactory,
        Refunds $refunds,
        ConfigProvider $configProvider,
        Webapi $webapi,
        GetStateForStatus $getStateForStatus,
        GetStoreByServiceId $getStoreByServiceId,
        GetTransactionLifetime $getTransactionLifetime,
        Metadata $metadata,
        GetPhoneForOrder $getPhoneForOrder,
        SendConfirmationEmail $sendConfirmationEmail,
        AbstractResource $resource = null,
        AbstractDb $resourceCollection = null,
        array $data = []
    ) {
        $this->url = $url;
        $this->helper = $helper;
        $this->orderFactory = $orderFactory;
        $this->cardFactory = $cardFactory;
        $this->cardCollectionFactory = $cardCollectionFactory;
        $this->cardResource = $cardResource;
        $this->curl = $curl;
        $this->bmLooger = $bmLogger;
        $this->orderCollectionFactory = $orderCollectionFactory;
        $this->transactionFactory = $transactionFactory;
        $this->transactionRepository = $transactionRepository;
        $this->orderRepository = $orderRepository;
        $this->gatewayFactory = $gatewayFactory;
        $this->refunds = $refunds;
        $this->configProvider = $configProvider;
        $this->webapi = $webapi;
        $this->getStateForStatus = $getStateForStatus;
        $this->getStoreByServiceId = $getStoreByServiceId;
        $this->getTransactionLifetime = $getTransactionLifetime;
        $this->metadata = $metadata;
        $this->getPhoneForOrder = $getPhoneForOrder;
        $this->sendConfirmationEmail = $sendConfirmationEmail;

        parent::__construct(
            $context,
            $registry,
            $extensionFactory,
            $customAttributeFactory,
            $paymentData,
            $scopeConfig,
            $logger,
            $resource,
            $resourceCollection,
            $data
        );
    }

    /**
     * Zwraca adres url kontrolera do przekierowania po potwierdzeniu zamówienia
     *
     * @return string
     */
    public function getOrderPlaceRedirectUrl()
    {
        return $this->url->getUrl('/bluepayment/processing/create', ['_secure' => true]);
    }

    /**
     * Zwraca adres bramki
     *
     * @return string
     */
    public function getUrlGateway()
    {
        $testMode = $this->_scopeConfig->getValue(
            'payment/bluepayment/test_mode',
            ScopeInterface::SCOPE_STORE
        );

        if ($testMode) {
            return $this->_scopeConfig->getValue(
                'payment/bluepayment/test_address_url',
                ScopeInterface::SCOPE_STORE
            );
        }

        return $this->_scopeConfig->getValue(
            'payment/bluepayment/prod_address_url',
            ScopeInterface::SCOPE_STORE
        );
    }

    /**
     * Tablica z parametrami do wysłania metodą GET do bramki
     *
     * @param Order $order
     * @param int $gatewayId
     * @param array $agreementsIds
     * @param bool $automatic
     * @param string $authorizationCode
     * @param string $paymentToken
     * @param int $cardIndex
     * @param ?string $backUrl
     *
     * @return string[]
     * @throws LocalizedException
     */
    public function getFormRedirectFields(
        Order $order,
        int $gatewayId = 0,
        array $agreementsIds = [],
        bool $automatic = false,
        string $authorizationCode = '',
        string $paymentToken = '',
        int $cardIndex = -1,
        string $backUrl = null
    ): array {
        $orderId       = $order->getRealOrderId();
        $amount        = number_format(round($order->getGrandTotal(), 2), 2, '.', '');
        $currency      = $order->getOrderCurrencyCode();

        // Config
        $serviceId     = $this->_scopeConfig->getValue(
            'payment/bluepayment/' . strtolower($currency) . '/service_id',
            ScopeInterface::SCOPE_STORE
        );
        $sharedKey     = $this->_scopeConfig->getValue(
            'payment/bluepayment/' . strtolower($currency) . '/shared_key',
            ScopeInterface::SCOPE_STORE
        );

        $customerId = $order->getCustomerId();
        $validityTime = $this->getTransactionLifetime($order);

        $locale = $this->_scopeConfig
            ->getValue(
                'general/locale/code',
                ScopeInterface::SCOPE_STORE
            );
        $language = $this->helper->getLanguageFromLocale($locale);

        $params = [
            'ServiceID' => $serviceId,
            'OrderID' => $orderId,
            'Amount' => $amount,
            'Currency' => $currency,
            'CustomerEmail' => $order->getCustomerEmail(),
            'VerificationFName' => $order->getCustomerFirstname(),
            'VerificationLName' => $order->getCustomerLastname(),
            'Language' => $language,
            'PlatformName' => self::PLATFORM_NAME . ' ' . $this->metadata->getMagentoEdition(),
            'PlatformVersion' => $this->metadata->getMagentoVersion(),
            'PlatformPluginVersion' => $this->metadata->getModuleVersion(),
        ];

        /* Ustawiona ważność linku */
        if ($validityTime !== null) {
            $params['LinkValidityTime'] = $validityTime;
            $params['ValidityTime'] = $validityTime;
        }

        /* Wybrana bramka płatnicza */
        if ($gatewayId !== 0) {
            $params['GatewayID'] = $gatewayId;
        }

        if ($backUrl !== null) {
            $params['ReturnURL'] = $backUrl;
        }

        if ($this->configProvider->isWithPhoneEnabled() && $phone = $this->getPhoneForOrder->execute($order)) {
            $params['CustomerPhone'] = $phone;
        }

        if ($automatic === true) {
            switch ($gatewayId) {
                case ConfigProvider::CARD_GATEWAY_ID:
                    $params['ScreenType'] = self::IFRAME_SCREEN_TYPE;
                    break;
                case ConfigProvider::BLIK_GATEWAY_ID == $gatewayId:
                    $params['AuthorizationCode'] = $authorizationCode;
                    break;
                case ConfigProvider::GPAY_GATEWAY_ID == $gatewayId:
                    $params['Description'] = '';
                    $params['PaymentToken'] = base64_encode($paymentToken);
                    break;
            }
        }

        /* Płatność automatyczna kartowa */
        if (ConfigProvider::ONECLICK_GATEWAY_ID == $gatewayId) {
            $params = $this->autopayGateway($params, $automatic, $customerId, $cardIndex);
        } else {
            $agreementId = reset($agreementsIds);

            if ($agreementId) {
                $params['DefaultRegulationAcceptanceState'] = 'ACCEPTED';
                $params['DefaultRegulationAcceptanceID'] = $agreementId;
                $params['DefaultRegulationAcceptanceTime'] = date('Y-m-d H:i:s');
            }
        }

        $hashSeparator = (string) $this->configProvider->getHashSeparator((int) $order->getStoreId());
        if ($hashSeparator !== '') {
            foreach ($params as $key => $value) {
                if (is_string($value)) {
                    $params[$key] = str_replace($hashSeparator, '', $value);
                }
            }
        }

        $hashArray = array_values(self::sortParams($params));
        $hashArray[] = $sharedKey;

        $params['Hash'] = $this->helper->generateAndReturnHash($hashArray);

        return $params;
    }

    /**
     * @param array $params
     * @return array
     */
    public static function sortParams(array $params): array
    {
        $ordered = [];
        foreach (self::$orderParams as $value) {
            if (array_key_exists($value, $params)) {
                $ordered[$value] = $params[$value];
                unset($params[$value]);
            }
        }

        return $ordered + $params;
    }

    /**
     * Transaction lifetime
     *
     * @param Order $order
     * @return ?string
     * @throws LocalizedException
     */
    private function getTransactionLifetime(Order $order): ?string
    {
        $lifetime = $this->getTransactionLifetime->getForOrder($order);

        if ($lifetime === true) {
            return null;
        }

        if ($lifetime === false) {
            throw new LocalizedException(__('Transaction is expired. Place order again.'));
        }

        $lifetime->setTimezone(new DateTimeZone('Europe/Warsaw'));
        return $lifetime->format('Y-m-d H:i:s');
    }

    /**
     * Ustawia odpowiedni status transakcji/płatności zgodnie z uzyskaną informacją z akcji 'statusAction'
     *
     * @param  SimpleXMLElement  $response
     *
     * @return string|null
     * @throws DOMException
     */
    public function processStatusPayment(SimpleXMLElement $response)
    {
        if ($response->getName() !== 'transactionList') {
            $this->bmLooger->error('PAYMENT: ' . __LINE__ . ' - Invalid ITN root element');
            return false;
        }

        $serviceId = (string) $response->serviceID;
        $storeAndCurrency = $this->getStoreByServiceId->execute($serviceId);

        if ($storeAndCurrency === false) {
            $this->bmLooger->error('PAYMENT: ' . __LINE__ . ' - Cannot find ServiceID', [
                'serviceID' => $serviceId,
            ]);

            return false;
        }

        [$store, $currency] = $storeAndCurrency;

        if ($this->validAllTransaction($response, $store, $currency)) {
            $transaction = $response->transactions->transaction;
            return $this->updateStatusTransactionAndOrder($transaction, $serviceId, $store);
        }

        return null;
    }

    /**
     * Procesuje zapis/usunięcie automatycznej płatności
     *
     * @param  SimpleXMLElement  $response
     *
     * @return string|null
     */
    public function processRecurring(SimpleXMLElement $response)
    {
        if (!in_array($response->getName(), ['recurringActivation', 'recurringDeactivation'], true)) {
            $this->bmLooger->error('PAYMENT: ' . __LINE__ . ' - Invalid recurring root element');
            return false;
        }

        $serviceId = (string) $response->serviceID;
        $storeAndCurrency = $this->getStoreByServiceId->execute($serviceId);

        if ($storeAndCurrency === false) {
            $this->bmLooger->error('PAYMENT: ' . __LINE__ . ' - Cannot find ServiceID', [
                'serviceID' => $serviceId,
            ]);

            return false;
        }

        [$store, $currency] = $storeAndCurrency;

        try {
            if ($this->validAllTransaction($response, $store, $currency)) {
                switch ($response->getName()) {
                    case 'recurringActivation':
                        return $this->saveCardData($response, $store, $currency);
                    case 'recurringDeactivation':
                        return $this->deleteCardData($response, $store, $currency);
                    default:
                        break;
                }
            }
        } catch (Exception $e) {
            $this->bmLooger->err('PAYMENT: ' . __LINE__, [
                'exception' => $e->getMessage(),
            ]);

            return false;
        }

        return false;
    }

    /**
     * @param SimpleXMLElement $data
     * @param StoreInterface $store
     * @param string $currency
     * @return string
     * @throws AlreadyExistsException
     * @throws DOMException
     */
    private function saveCardData(
        SimpleXMLElement $data,
        StoreInterface $store,
        string $currency = 'PLN'
    ): string {
        $clientHash = trim((string) $data->recurringData->clientHash);
        if (!$this->isValidClientHash($clientHash)) {
            return '';
        }

        $orderId = (string) $data->transaction->orderID;
        $order = $this->orderFactory->create()->loadByIncrementId($orderId);
        if (!$order->getId()) {
            return '';
        }

        $customerId = $order->getCustomerId();
        $status = self::TRANSACTION_NOTCONFIRMED;

        if ($customerId && isset($data->cardData) && isset($data->cardData->index)) {
            $cardData = $data->cardData;

            $cardCollection = $this->cardCollectionFactory->create();
            $card = $cardCollection
                ->addFieldToFilter('card_index', (int) $cardData->index)
                ->addFieldToFilter('customer_id', (int) $customerId)
                ->getFirstItem();

            if (!$card || !$card->getId()) {
                $card = $this->cardFactory->create();
                $card->setData('card_index', (int) $cardData->index);
            }

            $card->setData('customer_id', (int) $customerId);
            $card->setData('validity_year', (string) $cardData->validityYear);
            $card->setData('validity_month', (string) $cardData->validityMonth);
            $card->setData('issuer', (string) $cardData->issuer);
            $card->setData('mask', (string) $cardData->mask);
            $card->setData('client_hash', $clientHash);

            $this->cardResource->save($card);
            $status = self::TRANSACTION_CONFIRMED;
        }

        return $this->recurringResponse($clientHash, $status, $store, $currency);
    }

    /**
     * @param SimpleXMLElement $data
     * @param StoreInterface $store
     * @param string $currency
     *
     * @return string
     * @throws DOMException
     */
    private function deleteCardData(
        SimpleXMLElement $data,
        StoreInterface $store,
        string $currency = 'PLN'
    ): string {
        $clientHash = trim((string) $data->recurringData->clientHash);
        if (!$this->isValidClientHash($clientHash)) {
            return '';
        }

        /** @var CardResource\Collection $cardCollection */
        $cardCollection = $this->cardCollectionFactory->create();

        /** @var Card $card */
        $card = $cardCollection->getItemByColumnValue('client_hash', $clientHash);

        if ($card === null || !$card->getId()) {
            return '';
        }

        $this->cardResource->delete($card);

        return $this->recurringResponse($clientHash, self::TRANSACTION_CONFIRMED, $store, $currency);
    }

    /**
     * Waliduje zgodność otrzymanego XML'a
     *
     * @param SimpleXMLElement $response
     * @param StoreInterface $store
     * @param string|null $currency
     *
     * @return bool
     */
    public function validAllTransaction(SimpleXMLElement $response, StoreInterface $store, $currency = null)
    {
        if ($currency === null) {
            if (property_exists($response, 'transactions')) {
                $currency = (string) $response->transactions->transaction->currency;
            } else {
                $currencies = Gateways::$currencies;

                foreach ($currencies as $c) {
                    if ($this->_scopeConfig->getValue(
                            'payment/bluepayment/' . strtolower($c) . '/service_id',
                            ScopeInterface::SCOPE_STORE,
                            $store
                        ) == $response->serviceID) {
                        $currency = $c;
                        break;
                    }
                }
            }
        }

        if (!is_string($currency) || trim($currency) === '') {
            return false;
        }

        $serviceId      = $this->_scopeConfig->getValue(
            'payment/bluepayment/' . strtolower($currency) . '/service_id',
            ScopeInterface::SCOPE_STORE,
            $store
        );
        $sharedKey      = $this->_scopeConfig->getValue(
            'payment/bluepayment/' . strtolower($currency) . '/shared_key',
            ScopeInterface::SCOPE_STORE,
            $store
        );
        if (!is_string($sharedKey) || empty(trim((string) $serviceId)) || empty(trim($sharedKey))) {
            return false;
        }

        $hashSeparator  = $this->_scopeConfig->getValue(
            'payment/bluepayment/hash_separator',
            ScopeInterface::SCOPE_STORE,
            $store
        );
        $hashAlgorithm  = $this->_scopeConfig->getValue(
            'payment/bluepayment/hash_algorithm',
            ScopeInterface::SCOPE_STORE,
            $store
        );

        if (!is_string($hashAlgorithm) || trim($hashAlgorithm) === '') {
            return false;
        }

        $remoteServiceId = trim((string) $response->serviceID);
        $this->bmLooger->info('PAYMENT:' . __LINE__, [
            'local_service_id' => $serviceId,
            'remote_service_id' => $remoteServiceId,
        ]);

        if (trim((string) $serviceId) !== $remoteServiceId) {
            return false;
        }

        $remoteHash = trim((string) $response->hash);
        if ($remoteHash === ''
            || !empty($response->getDocNamespaces(true))
            || !empty($response->getNamespaces(true))
        ) {
            return false;
        }

        $hashValues = $this->extractStrictHashValues($response, (string) $hashSeparator);
        if (empty($hashValues)) {
            return false;
        }

        $hashValues[] = $sharedKey;
        $localHash = hash($hashAlgorithm, implode((string) $hashSeparator, $hashValues));

        $this->bmLooger->info('PAYMENT:' . __LINE__, [
            'serviceId' => $serviceId,
        ]);

        return hash_equals($localHash, $remoteHash);
    }

    /**
     * Aktualizacja statusu zamówienia, transakcji oraz wysyłka maila do klienta
     *
     * @param  SimpleXMLElement  $payment
     * @param  string  $serviceId
     * @param  StoreInterface  $store
     *
     * @return string
     * @throws DOMException
     * @throws WebapiUnavailableException
     */
    protected function updateStatusTransactionAndOrder(
        SimpleXMLElement $payment,
        string $serviceId,
        StoreInterface $store
    ): string {
        $paymentStatus = (string) $payment->paymentStatus;

        $remoteId = (string) $payment->remoteID;
        $orderId = (string) $payment->orderID;
        $gatewayId = (int) $payment->gatewayID;
        $currency = (string) $payment->currency;
        $amount = (float) str_replace(',', '.', (string) $payment->amount);

        $this->bmLooger->info('PAYMENT:' . __LINE__, [
            'remoteId' => $remoteId,
            'orderId' => $orderId,
            'gatewayId' => $gatewayId,
        ]);

        $gateway = $this->gatewayFactory->create()
            ->addFieldToFilter('gateway_service_id', $serviceId)
            ->addFieldToFilter('gateway_id', $gatewayId)
            ->getFirstItem();

        $unchangeableStatuses = $this->configProvider->getUnchangableStatuses($store);
        $statusSuccess = $this->configProvider->getStatusSuccessPayment($store);

        switch ($paymentStatus) {
            case self::PAYMENT_STATUS_SUCCESS:
                $status = $statusSuccess;
                $state = Order::STATE_PROCESSING;
                break;
            case self::PAYMENT_STATUS_FAILURE:
                $status = $this->configProvider->getStatusErrorPayment($store);
                $state = Order::STATE_CANCELED;
                break;
            case self::PAYMENT_STATUS_PENDING:
            default:
                $status = $this->configProvider->getStatusWaitingPayment($store);
                $state = Order::STATE_PENDING_PAYMENT;
                break;
        }

        $state = $this->getStateForStatus->execute($status, $state);

        $orders = [];
        $expectedAmount = 0.0;
        foreach ($this->getOrdersByOrderId($orderId) as $order) {
            $orderPayment = $order->getId() ? $order->getPayment() : null;
            if ($orderPayment !== null && $orderPayment->getMethod() === self::METHOD_CODE) {
                $orders[] = $order;
                $expectedAmount += (float) $order->getGrandTotal();
            }
        }

        $matchingOrders = [];
        foreach ($orders as $order) {
            if ($this->isOrderMatchingNotification(
                $order,
                $serviceId,
                $currency,
                $amount,
                $paymentStatus,
                $expectedAmount
            )) {
                $matchingOrders[] = $order;
            }
        }

        if (empty($matchingOrders)) {
            return $this->returnConfirmation($orderId, $currency, self::TRANSACTION_CONFIRMED, $store);
        }

        try {
            $updateOrders = $this->shouldUpdateOrder(
                $paymentStatus,
                $serviceId,
                $orderId,
                $currency,
                $store,
                $remoteId,
                $amount
            );
        } catch (WebapiUnavailableException $e) {
            $notConfirmedXml = $this->returnConfirmation($orderId, $currency, self::TRANSACTION_NOTCONFIRMED, $store);
            throw new WebapiUnavailableException($e->getMessage(), $notConfirmedXml, $e);
        }

        $isMultishipping = count($matchingOrders) > 1
            || strpos($orderId, self::QUOTE_PREFIX) === 0;

        $time1 = microtime(true);
        $orderPaymentState = null;

        foreach ($matchingOrders as $order) {
            $orderPayment = $order->getPayment();
            if ($orderPayment === null) {
                continue;
            }

            $orderAmount = $isMultishipping ? (float) $order->getGrandTotal() : $amount;

            /** @var string $orderPaymentState */
            $orderPaymentState = $orderPayment->getAdditionalInformation('bluepayment_state');
            $formattedAmount = number_format(round($orderAmount, 2), 2, '.', '');

            $changeable = $updateOrders;

            if ($changeable) {
                if ($orderPaymentState === self::PAYMENT_STATUS_SUCCESS) {
                    $changeable = false;
                }
                if (in_array($order->getStatus(), $unchangeableStatuses)) {
                    $changeable = false;
                }
                foreach ($order->getAllStatusHistory() as $historyStatus) {
                    if ($historyStatus->getStatus() == $statusSuccess && $order->getTotalDue() == 0) {
                        $changeable = false;
                    }
                }
            }

            try {
                $eventToCall = null;

                if ($changeable && $orderPaymentState != $paymentStatus) {
                    $orderComment =
                        '[BM] Transaction ID: ' . $remoteId
                        . ' | Amount: ' . $formattedAmount . ' ' . $currency
                        . ' | Status: ' . $paymentStatus;

                    $order->setState($state);
                    $order->addStatusToHistory($status, $orderComment);
                    $order->setBlueGatewayId($gatewayId);
                    $order->setPaymentChannel($gateway->getData('gateway_name'));

                    $orderPayment->setTransactionId($remoteId);
                    $orderPayment->prependMessage('[' . $paymentStatus . ']');
                    $orderPayment->setAdditionalInformation('bluepayment_state', $paymentStatus);
                    $orderPayment->setAdditionalInformation('bluepayment_gateway', $gatewayId);

                    switch ($paymentStatus) {
                        case self::PAYMENT_STATUS_FAILURE:
                            $eventToCall = 'bluemedia_payment_failure';
                            break;
                        case self::PAYMENT_STATUS_PENDING:
                            $eventToCall = 'bluemedia_payment_pending';
                            $orderPayment->setIsTransactionPending(true);
                            break;
                        case self::PAYMENT_STATUS_SUCCESS:
                            $eventToCall = 'bluemedia_payment_success';

                            $captureAmount = $orderAmount;
                            if ($order->getBaseCurrencyCode() !== $currency) {
                                $rate = $order->getBaseToOrderRate();
                                $captureAmount = $captureAmount / $rate;
                            }

                            $orderPayment->registerCaptureNotification($captureAmount, true);
                            $orderPayment->setIsTransactionApproved(true);
                            $orderPayment->setIsTransactionClosed(true);
                            break;
                        default:
                            break;
                    }

                    if ($eventToCall) {
                        $this->_eventManager->dispatch($eventToCall, [
                            'order' => $order,
                            'payment' => $payment,
                            'transaction_id' => $remoteId,
                        ]);
                    }
                } else {
                    $orderComment =
                        '[BM] Transaction ID: ' . $remoteId
                        . ' | Amount: ' . $formattedAmount . ' ' . $currency
                        . ' | Status: ' . $paymentStatus . ' [IGNORED]'
                        . (!$updateOrders ? ' Status SUCCESS/PENDING verification mismatch based on WebAPI.' : '');

                    $order->addStatusToHistory($order->getStatus(), $orderComment);
                }

                $this->orderRepository->save($order);
                $this->sendConfirmationEmail->execute($order);
            } catch (Exception $e) {
                $this->bmLooger->critical($e);
                $notConfirmedXml = $this->returnConfirmation($orderId, $currency, self::TRANSACTION_NOTCONFIRMED, $store);
                throw new WebapiUnavailableException('ITN processing failed: ' . $e->getMessage(), $notConfirmedXml, $e);
            }
        }

        if ($paymentStatus !== self::PAYMENT_STATUS_SUCCESS || $updateOrders) {
            $this->saveTransactionResponse($payment);
        }

        $time2 = microtime(true);

        $this->bmLooger->info('PAYMENT:' . __LINE__, [
            'orderID' => $orderId,
            'paymentStatus' => $paymentStatus,
            'orderPaymentState' => $orderPaymentState,
            'time' => round(($time2 - $time1) * 1000, 2) . ' ms',
        ]);

        return $this->returnConfirmation(
            $orderId,
            $currency,
            self::TRANSACTION_CONFIRMED,
            $store
        );
    }

    /**
     * Validate notification XML tree (S1), core structure/formats (S2), and forbid hash separator (S3).
     *
     * @return string[]|null
     */
    private function extractStrictHashValues(SimpleXMLElement $response, string $hashSeparator): ?array
    {
        $root = dom_import_simplexml($response);
        if (!$root instanceof DOMElement) {
            return null;
        }

        $rootName = $root->nodeName;
        if ($rootName === 'transactionList') {
            $txs = isset($response->transactions) ? $response->transactions->children() : null;
            if ($txs === null || count($txs) !== 1 || $txs[0]->getName() !== 'transaction'
                || !$this->isValidTransactionNode($txs[0])
            ) {
                return null;
            }
        } elseif ($rootName === 'recurringActivation') {
            if (!isset($response->transaction, $response->recurringData->clientHash)
                || !$this->isValidTransactionNode($response->transaction)
                || !$this->isValidClientHash(trim((string) $response->recurringData->clientHash))
            ) {
                return null;
            }
            if (isset($response->cardData->index) && trim((string) $response->cardData->index) !== ''
                && preg_match('/^\d+$/', trim((string) $response->cardData->index)) !== 1
            ) {
                return null;
            }
        } elseif ($rootName === 'recurringDeactivation') {
            if (!isset($response->recurringData->clientHash)
                || !$this->isValidClientHash(trim((string) $response->recurringData->clientHash))
            ) {
                return null;
            }
        } else {
            return null;
        }

        $values = [];
        $hashCount = 0;
        if (!$this->collectSimpleXmlLeaves($root, $values, $hashSeparator, true, $hashCount) || $hashCount !== 1) {
            return null;
        }

        return $values;
    }

    /**
     * DOM walker replacing checkInList(): rejects attributes, comments, CDATA, PIs, mixed content,
     * duplicate sibling tags, and hash separator inside values.
     *
     * @param string[] $values
     */
    private function collectSimpleXmlLeaves(
        DOMElement $element,
        array &$values,
        string $hashSeparator,
        bool $isRoot,
        int &$hashCount
    ): bool {
        if ($element->hasAttributes()) {
            return false;
        }

        $childElements = [];
        foreach ($element->childNodes as $child) {
            if ($child->nodeType === XML_ELEMENT_NODE && $child instanceof DOMElement) {
                $childElements[] = $child;
            } elseif ($child->nodeType !== XML_TEXT_NODE) {
                return false;
            }
        }

        if (!empty($childElements)) {
            foreach ($element->childNodes as $child) {
                if (!$child instanceof DOMElement && trim($child->nodeValue ?? '') !== '') {
                    return false;
                }
            }

            $seen = [];
            $allowDuplicates = ($element->nodeName === 'verificationStatusReasons');
            foreach ($childElements as $child) {
                if (!$allowDuplicates && isset($seen[$child->nodeName])) {
                    return false;
                }
                $seen[$child->nodeName] = true;

                if ($isRoot && $child->nodeName === 'hash') {
                    $hashCount++;
                    foreach ($child->childNodes as $hc) {
                        if ($hc->nodeType !== XML_TEXT_NODE) {
                            return false;
                        }
                    }
                    if ($child->hasAttributes()
                        || trim($child->textContent) === ''
                        || ($hashSeparator !== '' && strpos($child->textContent, $hashSeparator) !== false)
                    ) {
                        return false;
                    }
                    continue;
                }

                if (!$this->collectSimpleXmlLeaves($child, $values, $hashSeparator, false, $hashCount)) {
                    return false;
                }
            }

            return true;
        }

        $value = $element->textContent;
        if ($hashSeparator !== '' && strpos($value, $hashSeparator) !== false) {
            return false;
        }
        if ($value !== '') {
            $values[] = $value;
        }

        return true;
    }

    /**
     * Ensure <transaction> starts with (orderID, remoteID, amount, currency) and valid core formats (M2-16).
     */
    private function isValidTransactionNode(SimpleXMLElement $tx): bool
    {
        $names = [];
        foreach ($tx->children() as $child) {
            $names[] = $child->getName();
        }
        if (array_slice($names, 0, 4) !== ['orderID', 'remoteID', 'amount', 'currency']) {
            return false;
        }

        return preg_match('/^[A-Za-z0-9_-]{1,64}$/', trim((string) $tx->orderID)) === 1
            && preg_match('/^[A-Za-z0-9_-]{1,64}$/', trim((string) $tx->remoteID)) === 1
            && preg_match('/^\d+\.\d{2}$/', trim((string) $tx->amount)) === 1
            && preg_match('/^[A-Z]{3}$/', trim((string) $tx->currency)) === 1
            && preg_match('/^(?:\d{14}|\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})$/', trim((string) $tx->paymentDate)) === 1
            && in_array(trim((string) $tx->paymentStatus), [
                self::PAYMENT_STATUS_PENDING,
                self::PAYMENT_STATUS_SUCCESS,
                self::PAYMENT_STATUS_FAILURE,
            ], true);
    }

    private function isValidClientHash(string $clientHash): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{1,64}$/', $clientHash) === 1;
    }

    /**
     * Potwierdzenie w postaci xml o prawidłowej/nieprawidłowej transakcji
     *
     * @param  string  $orderId
     * @param  string  $currency
     * @param  string  $confirmation
     * @param  StoreInterface  $store
     *
     * @return string
     * @throws DOMException
     */
    public function returnConfirmation(
        string $orderId,
        string $currency,
        string $confirmation,
        StoreInterface $store
    ): string {
        $serviceId = $this->_scopeConfig->getValue(
            'payment/bluepayment/' . strtolower($currency) . '/service_id',
            ScopeInterface::SCOPE_STORE,
            $store
        );
        $sharedKey = $this->_scopeConfig->getValue(
            'payment/bluepayment/' . strtolower($currency) . '/shared_key',
            ScopeInterface::SCOPE_STORE,
            $store
        );
        $hashData = [$serviceId, $orderId, $confirmation, $sharedKey];
        $hashConfirmation = $this->helper->generateAndReturnHash($hashData, (int) $store->getId());

        $dom = new DOMDocument('1.0', 'UTF-8');

        $confirmationList = $dom->createElement('confirmationList');

        $domServiceID = $dom->createElement('serviceID', $serviceId);
        $confirmationList->appendChild($domServiceID);

        $transactionsConfirmations = $dom->createElement('transactionsConfirmations');
        $confirmationList->appendChild($transactionsConfirmations);

        $domTransactionConfirmed = $dom->createElement('transactionConfirmed');
        $transactionsConfirmations->appendChild($domTransactionConfirmed);

        $domOrderID = $dom->createElement('orderID', $orderId);
        $domTransactionConfirmed->appendChild($domOrderID);

        $domConfirmation = $dom->createElement('confirmation', $confirmation);
        $domTransactionConfirmed->appendChild($domConfirmation);

        $domHash = $dom->createElement('hash', $hashConfirmation);
        $confirmationList->appendChild($domHash);

        $dom->appendChild($confirmationList);

        $xml = $dom->saveXML();

        return $xml ?: '';
    }

    /**
     * @param  string  $clientHash
     * @param  string  $status
     * @param  StoreInterface  $store
     *
     * @return string
     * @throws DOMException
     */
    private function recurringResponse(
        string $clientHash,
        string $status,
        StoreInterface $store,
        string $currency = 'PLN'
    ): string {
        if (!$this->isValidClientHash($clientHash)) {
            return '';
        }

        $serviceId        = $this->_scopeConfig->getValue(
            'payment/bluepayment/' . strtolower($currency) . '/service_id',
            ScopeInterface::SCOPE_STORE,
            $store
        );
        $sharedKey        = $this->_scopeConfig->getValue(
            'payment/bluepayment/' . strtolower($currency) . '/shared_key',
            ScopeInterface::SCOPE_STORE,
            $store
        );
        $hashData = [$serviceId, $clientHash, $status, $sharedKey];
        $hashConfirmation = $this->helper->generateAndReturnHash($hashData, (int) $store->getId());

        $dom = new DOMDocument('1.0', 'UTF-8');

        $confirmationList = $dom->createElement('confirmationList');

        $domServiceID = $dom->createElement('serviceID', $serviceId);
        $confirmationList->appendChild($domServiceID);

        $recurringConfirmations = $dom->createElement('recurringConfirmations');
        $confirmationList->appendChild($recurringConfirmations);

        $recurringConfirmed = $dom->createElement('recurringConfirmed');
        $recurringConfirmations->appendChild($recurringConfirmed);

        $clientHash = $dom->createElement('clientHash', $clientHash);
        $recurringConfirmed->appendChild($clientHash);

        $domConfirmation = $dom->createElement('confirmation', $status);
        $recurringConfirmed->appendChild($domConfirmation);

        $domHash = $dom->createElement('hash', $hashConfirmation);
        $confirmationList->appendChild($domHash);

        $dom->appendChild($confirmationList);

        $xml = $dom->saveXML();

        return $xml ?: '';
    }

    /**
     * @param SimpleXMLElement $transactionResponse
     *
     * @return void
     */
    private function saveTransactionResponse(SimpleXMLElement $transactionResponse): void
    {
        /** @var Transaction $transaction */
        $transaction = $this->transactionFactory->create();
        $transaction->setOrderId((string)$transactionResponse->orderID)
            ->setRemoteId((string)$transactionResponse->remoteID)
            ->setAmount((float)$transactionResponse->amount)
            ->setCurrency((string)$transactionResponse->currency)
            ->setGatewayId((int)$transactionResponse->gatewayID)
            ->setPaymentDate((string)$transactionResponse->paymentDate)
            ->setPaymentStatus((string)$transactionResponse->paymentStatus)
            ->setPaymentStatusDetails((string)$transactionResponse->paymentStatusDetails);

        try {
            $this->transactionRepository->save($transaction);
        } catch (CouldNotSaveException $e) {
            $this->bmLooger->error(__('Could not save Autopay Transaction entity: ') . $transaction->toJson());
        }
    }

    /**
     * @param array $params
     * @param  bool  $automatic
     * @param  int  $customerId
     * @param  int  $cardIndex
     *
     * @return array
     */
    private function autopayGateway(array $params, bool $automatic, int $customerId, int $cardIndex): array
    {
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

        if ($automatic === true) {
            $params['ScreenType'] = self::IFRAME_SCREEN_TYPE;
        }
        return $params;
    }

    public function order(InfoInterface $payment, $amount)
    {
        /** @var Order $order */
        $order = $payment->getOrder();
        $ip = $order->getRemoteIp();

        $this->bmLooger->info('PAYMENT:' . __LINE__, [
            'orderId' => $order->getIncrementId(),
        ]);

        $createOrder = $payment->getAdditionalInformation('create_payment') === true || $order->getRemoteIp() === null;

        /** Manually create order (multishipping / GraphQL) */
        if ($createOrder) {
            $backUrl = $payment->getAdditionalInformation('back_url');
            $gatewayId = $payment->hasAdditionalInformation('gateway_id')
                ? $payment->getAdditionalInformation('gateway_id')
                : 0;
            $agreementsIds  = $payment->hasAdditionalInformation('agreements_ids')
                ? explode(',', $payment->getAdditionalInformation('agreements_ids') ?? '')
                : [];

            $this->bmLooger->info('PAYMENT:' . __LINE__, [
                'orderId' => $order->getIncrementId(),
                'gatewayId' => $gatewayId,
            ]);

            $params = $this->getFormRedirectFields(
                $order,
                $gatewayId,
                $agreementsIds,
                false,
                '',
                '',
                -1,
                $backUrl
            );

            $this->createPaymentLink($order, $params);
        }

        return $this;
    }

    /**
     * @param InfoInterface $payment
     * @param float $amount
     *
     * @return Payment
     * @throws LocalizedException
     */
    public function refund(InfoInterface $payment, $amount)
    {
        try {
            $order = $payment->getOrder();
            $transaction = $this->transactionRepository->getSuccessTransactionFromOrder($order);
            $result = $this->refunds->makeRefund($transaction, $amount);

            if (isset($result['error']) && $result['error'] === true) {
                $payment->setIsTransactionDenied(true);

                throw new LocalizedException(
                    __($result['message'])
                );
            } else {
                $payment->setIsTransactionApproved(true);
            }
        } catch (InputException $e) {
            $payment->setIsTransactionDenied(true);

            throw new LocalizedException(
                __('Order ID is mandatory.')
            );
        } catch (EmptyRemoteIdException $e) {
            $payment->setIsTransactionDenied(true);

            throw new LocalizedException(
                __('There is no succeeded payment transaction.')
            );
        } catch (NoSuchEntityException $e) {
            $payment->setIsTransactionDenied(true);

            throw new LocalizedException(
                __('There is no such order.')
            );
        }

        return $this;
    }

    /**
     * @param array $params
     *
     * @return SimpleXMLElement|false
     */
    public function sendRequest($params)
    {
        if (array_key_exists('ClientHash', $params)) {
            $this->curl->addHeader('BmHeader', 'pay-bm');
        } else {
            $this->curl->addHeader('BmHeader', 'pay-bm-continue-transaction-url');
        }

        $params = (array) $params;

        $url = $this->getUrlGateway();
        $this->bmLooger->info('PAYMENT:' . __LINE__, [
            'url' => $url,
            'serviceId' => $params['ServiceID'] ?? null,
            'orderId' => $params['OrderID'] ?? null,
            'amount' => $params['Amount'] ?? null,
            'currency' => $params['Currency'] ?? null,
            'gatewayId' => $params['GatewayID'] ?? null,
        ]);

        $this->curl->post($url, $params);
        $response = $this->curl->getBody();

        $xml = simplexml_load_string(
            $response,
            \SimpleXMLElement::class,
            LIBXML_NOCDATA | LIBXML_NONET
        );
        $this->bmLooger->info('PAYMENT:' . __LINE__, [
            'orderId' => $params['OrderID'] ?? null,
            'gatewayId' => $params['GatewayID'] ?? null,
            'confirmation' => ($xml !== false && property_exists($xml, 'confirmation')) ? (string) $xml->confirmation : null,
            'status' => ($xml !== false && property_exists($xml, 'status')) ? (string) $xml->status : null,
        ]);

        return $xml;
    }

    public function setCode(string $code): self
    {
        $this->_code = $code;
        return $this;
    }

    /**
     * Retrieve information from payment configuration
     *
     * @param  string  $field
     * @param  int|string|null|Store  $storeId
     *
     * @return mixed
     * @throws LocalizedException
     * @deprecated 100.2.0
     */
    public function getConfigData($field, $storeId = null)
    {
        if (false === strpos($this->_code, self::SEPARATED_PREFIX_CODE)) {
            return parent::getConfigData($field);
        }

        if ($field === 'order_place_redirect_url') {
            return $this->getOrderPlaceRedirectUrl();
        }

        if ($field === 'sort_order') {
            if ($this->getGatewayModel()) {
                return $this->getGatewayModel()->getSortOrder();
            }

            return parent::getConfigData('sort_order');
        }

        $path = 'payment/bluepayment/' . $field;
        return $this->_scopeConfig->getValue($path, ScopeInterface::SCOPE_STORE);
    }

    /**
     * Is active
     *
     * @param int|null $storeId
     * @return bool
     * @throws LocalizedException
     * @deprecated 100.2.0
     */
    public function isActive($storeId = null): bool
    {
        return (bool)(int)$this->getConfigData('active', $storeId);
    }

    /**
     * Get payment method title
     *
     * @return string
     * @throws LocalizedException
     */
    public function getTitle(): string
    {
        if (false !== strpos($this->getCode(), self::SEPARATED_PREFIX_CODE)) {
            return $this->title;
        }

        return parent::getTitle();
    }

    /**
     * Set payment method title
     *
     * @param string $title
     * @return void
     */
    public function setTitle(string $title): self
    {
        $this->title = $title;
        return $this;
    }

    /**
     * Set is payment method separated.
     *
     * @param bool $isSeparated
     * @return void
     */
    public function setIsSeparated(bool $isSeparated = true): self
    {
        $this->isSeparated = $isSeparated;
        return $this;
    }

    /**
     * Returns whether payment method is separated channel.
     *
     * @return bool
     */
    public function getIsSeparated(): bool
    {
        return $this->isSeparated;
    }

    /**
     * Set Gateway (channel) model to payment method.
     *
     * @param Gateway $gatewayModel
     * @return $this
     */
    public function setGatewayModel(Gateway $gatewayModel): self
    {
        $this->gatewayModel = $gatewayModel;
        $this->title = $gatewayModel->getName();
        $this->isSeparated = $gatewayModel->isSeparatedMethod();

        return $this;
    }

    /**
     * Returns Gateway (channel) model.
     *
     * @return Gateway|null
     */
    public function getGatewayModel()
    {
        return $this->gatewayModel;
    }

    /**
     * Create link to payment for order.
     *
     * @param Order $order
     * @param array $params
     * @return false|SimpleXMLElement
     * @throws Exception
     */
    public function createPaymentLink(Order $order, array $params)
    {
        $payment = $order->getPayment();

        $response = $this->sendRequest($params);
        $remoteId = $response->transactionId;
        $redirectUrl = $response->redirecturl;
        $orderStatus = $response->status;
        $confirmation = $response->confirmation;

        if ($confirmation == 'NOTCONFIRMED') {
            $orderComment = 'Unable to create transaction. Reason: '.$response->reason;
            $order->addCommentToStatusHistory($orderComment);
        } else {
            $payment->setAdditionalInformation('bluepayment_redirect_url', (string) $redirectUrl);

            $unchangeableStatuses = $this->configProvider->getUnchangableStatuses();
            $status = $this->configProvider->getStatusWaitingPayment();
            $state = $this->getStateForStatus->execute($status, Order::STATE_PENDING_PAYMENT);

            if (!in_array($order->getStatus(), $unchangeableStatuses, false)) {
                $amount = $order->getGrandTotal();
                $formattedAmount = number_format(round($amount, 2), 2, '.', '');

                $orderComment = '[BM] Transaction ID: '. $remoteId
                    .' | Amount: '.$formattedAmount
                    .' | Status: '.$orderStatus
                    .' | URL: '.$redirectUrl;

                $order->setState($state)
                    ->setStatus($status)
                    ->addStatusToHistory($status, $orderComment, false)
                    ->save();
            }

            return $redirectUrl;
        }

        return false;
    }

    private function getOrdersByOrderId(string $orderId): array
    {
        if (strpos($orderId, self::QUOTE_PREFIX) === 0) {
            $quoteId = substr($orderId, strlen(self::QUOTE_PREFIX));

            $orderCollection = $this->orderCollectionFactory->create()
                ->addFieldToFilter('quote_id', $quoteId)
                ->load();

            /** @var Order[] $orders */
            $orders = [];
            $orderIds = [];
            foreach ($orderCollection as $order) {
                $orders[] = $order;
                $orderIds[] = $order->getIncrementId();
            }

            $this->bmLooger->info('PAYMENT:' . __LINE__, [
                'quoteId' => (string) $quoteId,
                'orderIds' => $orderIds,
            ]);
        } else {
            /** @var Order[] $orders */
            $orders = [$this->orderFactory->create()->loadByIncrementId($orderId)];
        }

        return $orders;
    }

    /**
     * @throws WebapiUnavailableException
     */
    private function shouldUpdateOrder(
        string $paymentStatus,
        string $serviceId,
        string $orderId,
        string $currency,
        StoreInterface $store,
        string $remoteId,
        float $amount
    ): bool {
        if ($paymentStatus === self::PAYMENT_STATUS_FAILURE) {
            if (!$this->hasOnlyFailureStatuses($serviceId, $orderId, $currency, $store)) {
                $this->bmLooger->info('Change order ignored');
                return false;
            }
        } elseif ($paymentStatus === self::PAYMENT_STATUS_SUCCESS) {
            if (!$this->hasVerifiedSuccessStatus($serviceId, $orderId, $currency, $store, $remoteId, $amount)) {
                $this->bmLooger->error('Change order to SUCCESS ignored - WebAPI verification failed');
                return false;
            }
        }

        return true;
    }

    /**
     * @throws WebapiUnavailableException
     */
    private function hasVerifiedSuccessStatus(
        string $serviceId,
        string $orderId,
        string $currency,
        StoreInterface $store,
        string $remoteId,
        float $amount
    ): bool {
        $response = $this->fetchVerifiedTransactionStatus($serviceId, $orderId, $currency, $store);

        $hasPending = false;
        foreach ($response->transactions->transaction as $transaction) {
            $txRemoteId = trim((string) $transaction->remoteID);
            $txOrderId = trim((string) $transaction->orderID);
            $txCurrency = strtoupper(trim((string) $transaction->currency));
            $txStatus = trim((string) $transaction->paymentStatus);
            $txAmount = (float) str_replace(',', '.', (string) $transaction->amount);

            if ($txOrderId !== $orderId || $txCurrency !== strtoupper($currency)) {
                continue;
            }

            if ($txRemoteId === $remoteId
                && $txStatus === self::PAYMENT_STATUS_SUCCESS
                && abs(round($txAmount, 2) - round($amount, 2)) < 0.001
            ) {
                return true;
            }

            if ($txRemoteId === $remoteId && $txStatus === self::PAYMENT_STATUS_PENDING) {
                $hasPending = true;
            }
        }

        if ($hasPending) {
            $this->bmLooger->warning('PAYMENT:' . __LINE__ . ' - WebAPI still reports PENDING for SUCCESS ITN, deferring for retry', [
                'serviceId' => $serviceId,
                'orderId' => $orderId,
                'remoteId' => $remoteId,
                'currency' => $currency,
            ]);
            throw new WebapiUnavailableException('WebAPI still reports PENDING for SUCCESS ITN');
        }

        $this->bmLooger->error('PAYMENT:' . __LINE__ . ' - WebAPI did not confirm SUCCESS transaction', [
            'serviceId' => $serviceId,
            'orderId' => $orderId,
            'remoteId' => $remoteId,
            'currency' => $currency,
        ]);

        return false;
    }

    /**
     * @throws WebapiUnavailableException
     */
    private function hasOnlyFailureStatuses(
        string $serviceId,
        string $orderId,
        string $currency,
        StoreInterface $store
    ): bool {
        $response = $this->fetchVerifiedTransactionStatus($serviceId, $orderId, $currency, $store);

        $this->bmLooger->info('PAYMENT:' . __LINE__, [
            'serviceId' => $serviceId,
            'orderId' => $orderId,
            'currency' => $currency,
        ]);

        foreach ($response->transactions->transaction as $transaction) {
            $status = (string) $transaction->paymentStatus;
            if ($status !== self::PAYMENT_STATUS_FAILURE) {
                $this->bmLooger->info('Has not final status.');
                return false;
            }
        }

        $this->bmLooger->info('Has ONLY FAILURE statuses');
        return true;
    }

    /**
     * @throws WebapiUnavailableException
     */
    private function fetchVerifiedTransactionStatus(
        string $serviceId,
        string $orderId,
        string $currency,
        StoreInterface $store
    ): SimpleXMLElement {
        $response = $this->webapi->transactionStatus($serviceId, $orderId, $currency, $store);
        if (!$response instanceof SimpleXMLElement) {
            $this->bmLooger->error('PAYMENT:' . __LINE__ . ' - transactionStatus WebAPI unavailable', [
                'serviceId' => $serviceId,
                'orderId' => $orderId,
                'currency' => $currency,
            ]);
            throw new WebapiUnavailableException('Autopay transactionStatus WebAPI is unavailable');
        }

        if (!$this->isValidTransactionStatusResponse($response, $serviceId, $currency, $store)) {
            $this->bmLooger->error('PAYMENT:' . __LINE__ . ' - Invalid transactionStatus WebAPI signature or serviceID', [
                'serviceId' => $serviceId,
                'orderId' => $orderId,
                'currency' => $currency,
            ]);
            throw new WebapiUnavailableException('Autopay transactionStatus WebAPI returned invalid response');
        }

        return $response;
    }

    private function isValidTransactionStatusResponse(
        SimpleXMLElement $response,
        string $expectedServiceId,
        string $currency,
        StoreInterface $store
    ): bool {
        $storeId = (int) $store->getId();
        $sharedKey = trim($this->configProvider->getSharedKey($currency, $storeId));
        $hashAlgorithm = trim($this->configProvider->getHashAlgorithm($storeId));
        $hashSeparator = $this->configProvider->getHashSeparator($storeId);
        $remoteHash = trim((string) $response->hash);

        if ($response->getName() !== 'transactionList'
            || !isset($response->transactions)
            || $sharedKey === ''
            || $hashAlgorithm === ''
            || $remoteHash === ''
            || trim((string) $response->serviceID) !== trim($expectedServiceId)
        ) {
            return false;
        }

        $hashFields = [
            'orderID', 'remoteID', 'amount', 'currency', 'gatewayID', 'paymentDate',
            'paymentStatus', 'paymentStatusDetails', 'startAmount', 'addressIP', 'title',
            'invoiceNumber', 'customerNumber', 'customerEmail', 'customerPhone',
            'verificationStatus', 'gatewayCustomerID', 'schemeTransactionID',
            'transferDate', 'receiverName',
        ];
        $hashValues = [trim((string) $response->serviceID)];
        foreach ($response->transactions->transaction as $tx) {
            foreach ($hashFields as $field) {
                $val = isset($tx->$field) ? (string) $tx->$field : '';
                if ($val !== '') {
                    $hashValues[] = $val;
                }
            }
            foreach (['customerData', 'cardData', 'recurringData', 'blikData', 'verificationStatusReasons'] as $sub) {
                if (isset($tx->$sub)) {
                    foreach ($tx->$sub->children() as $child) {
                        $val = (string) $child;
                        if ($val !== '') {
                            $hashValues[] = $val;
                        }
                    }
                }
            }
        }
        $hashValues[] = $sharedKey;

        return hash_equals(hash($hashAlgorithm, implode($hashSeparator, $hashValues)), $remoteHash);
    }

    private function isOrderMatchingNotification(
        Order $order,
        string $serviceId,
        string $currency,
        float $amount,
        string $paymentStatus,
        float $expectedAmount
    ): bool {
        $expectedCurrency = (string) $order->getOrderCurrencyCode();
        $expectedServiceId = $this->configProvider->getServiceID($expectedCurrency, (int) $order->getStoreId());

        if (strtoupper($currency) !== strtoupper($expectedCurrency)
            || $expectedServiceId === ''
            || $expectedServiceId !== $serviceId
        ) {
            $this->bmLooger->error('PAYMENT:' . __LINE__ . ' - ServiceID or currency mismatch', [
                'orderId' => $order->getIncrementId(),
                'expectedCurrency' => $expectedCurrency,
                'receivedCurrency' => $currency,
                'expectedServiceId' => $expectedServiceId,
                'receivedServiceId' => $serviceId,
            ]);
            return false;
        }

        if ($paymentStatus === self::PAYMENT_STATUS_SUCCESS
            && ($amount <= 0 || round($amount, 2) + 0.001 < round($expectedAmount, 2))
        ) {
            $this->bmLooger->error('PAYMENT:' . __LINE__ . ' - Amount mismatch', [
                'orderId' => $order->getIncrementId(),
                'expectedAmount' => number_format(round($expectedAmount, 2), 2, '.', ''),
                'receivedAmount' => number_format(round($amount, 2), 2, '.', ''),
            ]);
            return false;
        }

        return true;
    }
}
