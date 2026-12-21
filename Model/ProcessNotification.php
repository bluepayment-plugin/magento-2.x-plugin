<?php

declare(strict_types=1);

namespace BlueMedia\BluePayment\Model;

use BlueMedia\BluePayment\Api\Data\ItnProcessRequestInterface;
use BlueMedia\BluePayment\Api\Data\ItnProcessRequestInterfaceFactory;
use BlueMedia\BluePayment\Api\TransactionRepositoryInterface;
use BlueMedia\BluePayment\Exception\WebapiUnavailableException;
use BlueMedia\BluePayment\Helper\Webapi;
use BlueMedia\BluePayment\Logger\Logger;
use BlueMedia\BluePayment\Model\ResourceModel\Gateway\CollectionFactory as GatewayFactory;
use Exception;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DataObject;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Exception\CouldNotSaveException;
use Magento\Framework\MessageQueue\PublisherInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory as OrderCollectionFactory;
use SimpleXMLElement;

class ProcessNotification
{
    /** @var Logger */
    protected $logger;

    /** @var GatewayFactory */
    protected $gatewayFactory;

    /** @var ConfigProvider */
    protected $configProvider;

    /** @var GetStateForStatus */
    protected $getStateForStatus;

    /** @var TransactionFactory */
    protected $transactionFactory;

    /** @var TransactionRepositoryInterface */
    protected $transactionRepository;

    /** @var OrderRepositoryInterface */
    protected $orderRepository;

    /** @var ManagerInterface */
    protected $eventManager;

    /** @var SendConfirmationEmail */
    protected $sendConfirmationEmail;

    /** @var OrderCollectionFactory */
    protected $orderCollectionFactory;

    /** @var Webapi */
    protected $webapi;

    /** @var OrderFactory */
    protected $orderFactory;

    /** @var PublisherInterface */
    protected $publisher;

    /** @var ItnProcessRequestInterfaceFactory */
    protected $itnProcessRequestFactory;

    /** @var ResourceConnection */
    protected $resourceConnection;

    public function __construct(
        Logger $logger,
        GatewayFactory $gatewayFactory,
        ConfigProvider $configProvider,
        GetStateForStatus $getStateForStatus,
        TransactionFactory $transactionFactory,
        TransactionRepositoryInterface $transactionRepository,
        OrderRepositoryInterface $orderRepository,
        ManagerInterface $eventManager,
        SendConfirmationEmail $sendConfirmationEmail,
        OrderCollectionFactory $orderCollectionFactory,
        Webapi $webapi,
        OrderFactory $orderFactory,
        PublisherInterface $publisher,
        ItnProcessRequestInterfaceFactory $itnProcessRequestFactory,
        ResourceConnection $resourceConnection
    ) {
        $this->logger = $logger;
        $this->gatewayFactory = $gatewayFactory;
        $this->configProvider = $configProvider;
        $this->getStateForStatus = $getStateForStatus;
        $this->transactionFactory = $transactionFactory;
        $this->transactionRepository = $transactionRepository;
        $this->orderRepository = $orderRepository;
        $this->eventManager = $eventManager;
        $this->sendConfirmationEmail = $sendConfirmationEmail;
        $this->orderCollectionFactory = $orderCollectionFactory;
        $this->webapi = $webapi;
        $this->orderFactory = $orderFactory;
        $this->publisher = $publisher;
        $this->itnProcessRequestFactory = $itnProcessRequestFactory;
        $this->resourceConnection = $resourceConnection;
    }

    public function asyncExecute(
        SimpleXMLElement $payment,
        string $serviceId,
        int $storeId
    ) {
        $isAsyncEnabled = $this->configProvider->isAsyncProcess();

        $this->logger->info('ProcessNotification:' . __LINE__, [
            'isAsyncEnabled' => $isAsyncEnabled,
        ]);

        if ($isAsyncEnabled) {
            $data = $this->itnProcessRequestFactory->create()
                ->setPaymentXml($payment->asXML())
                ->setServiceId($serviceId)
                ->setStoreId($storeId);

            $this->publisher->publish(
                'autopay.itn.process',
                $data
            );

            $this->logger->info('ProcessNotification:' . __LINE__, [
                'published' => 'autopay.itn.process',
            ]);
        } else {
            $this->execute($payment, $serviceId, $storeId);
        }
    }

    public function execute(
        SimpleXMLElement $payment,
        string $serviceId,
        int $storeId
    ) {
        $paymentStatus = (string) $payment->paymentStatus;

        $remoteId = (string) $payment->remoteID;
        $orderId = (string) $payment->orderID;
        $gatewayId = (int) $payment->gatewayID;
        $currency = (string) $payment->currency;
        $amount = (float) str_replace(',', '.', (string) $payment->amount);

        $this->logger->info('ProcessNotification:' . __LINE__, [
            'remoteId' => $remoteId,
            'orderId' => $orderId,
            'gatewayId' => $gatewayId,
        ]);

        $gateway = $this->gatewayFactory->create()
            ->addFieldToFilter('gateway_service_id', $serviceId)
            ->addFieldToFilter('gateway_id', $gatewayId)
            ->getFirstItem();

        $unchangeableStatuses = $this->configProvider->getUnchangableStatuses($storeId);
        $statusSuccess = $this->configProvider->getStatusSuccessPayment($storeId);

        switch ($paymentStatus) {
            case Payment::PAYMENT_STATUS_SUCCESS:
                $status = $statusSuccess;
                $defaultState = Order::STATE_PROCESSING;
                break;
            case Payment::PAYMENT_STATUS_FAILURE:
                $status = $this->configProvider->getStatusErrorPayment($storeId);
                $defaultState = Order::STATE_CANCELED;
                break;
            case Payment::PAYMENT_STATUS_PENDING:
            default:
                $status = $this->configProvider->getStatusWaitingPayment($storeId);
                $defaultState = Order::STATE_PENDING_PAYMENT;
                break;
        }

        $state = $this->getStateForStatus->execute($status, $defaultState);

        $orders = [];
        $expectedAmount = 0.0;
        foreach ($this->getOrdersByOrderId($orderId) as $order) {
            $orderPayment = $order->getId() ? $order->getPayment() : null;
            if ($orderPayment !== null && $this->isBluepaymentMethod((string) $orderPayment->getMethod())) {
                $orders[] = $order;
                $expectedAmount += $this->configProvider->isUseBaseCurrency((int) $order->getStoreId())
                    ? (float) $order->getBaseGrandTotal()
                    : (float) $order->getGrandTotal();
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
            return;
        }

        $shouldUpdateOrder = $this->shouldUpdateOrder(
            $paymentStatus,
            $serviceId,
            $orderId,
            $currency,
            $storeId,
            $remoteId,
            $amount
        );

        $isMultishipping = count($matchingOrders) > 1
            || strpos($orderId, Payment::QUOTE_PREFIX) === 0;

        $time1 = microtime(true);
        $orderPaymentState = null;

        $connection = $this->resourceConnection->getConnection();

        foreach ($matchingOrders as $order) {
            $transactionStarted = false;
            try {
                // Lock the order row
                $tableName = $this->resourceConnection->getTableName('sales_order');
                $orderEntityId = (int) $order->getId();

                $connection->beginTransaction();
                $transactionStarted = true;
                $select = $connection->select()
                    ->from($tableName)
                    ->where('entity_id = ?', $orderEntityId)
                    ->forUpdate();
                $connection->fetchAll($select);

                // Reload order and payment inside the FOR UPDATE lock to avoid acting on stale state.
                $lockedOrder = $this->orderFactory->create()->load($orderEntityId);
                if (!$lockedOrder->getId()) {
                    $connection->commit();
                    continue;
                }
                $lockedOrderPayment = $lockedOrder->getPayment();
                if ($lockedOrderPayment === null) {
                    $connection->commit();
                    continue;
                }

                $orderAmount = $isMultishipping
                    ? ($this->configProvider->isUseBaseCurrency((int) $lockedOrder->getStoreId())
                        ? (float) $lockedOrder->getBaseGrandTotal()
                        : (float) $lockedOrder->getGrandTotal())
                    : $amount;

                $orderPaymentState = $this->processOrder(
                    $lockedOrderPayment,
                    $orderAmount,
                    $shouldUpdateOrder,
                    $lockedOrder,
                    $unchangeableStatuses,
                    $statusSuccess,
                    $paymentStatus,
                    $remoteId,
                    $currency,
                    $state,
                    $status,
                    $gatewayId,
                    $gateway,
                    $payment
                );

                // Unlock
                $connection->commit();
            } catch (Exception $e) {
                $this->logger->critical('ProcessNotification:' . __LINE__ . ' - ' . $e->getMessage());
                if ($transactionStarted) {
                    $connection->rollBack();
                }
                throw $e;
            }
        }

        // Only persist SUCCESS notifications after order matching, WebAPI verification, and order commit succeed,
        // so rejected, failed, or unverified SUCCESS payloads cannot be selected for refunds.
        if ($paymentStatus !== Payment::PAYMENT_STATUS_SUCCESS || $shouldUpdateOrder) {
            $this->saveTransactionResponse($payment);
        }

        $time2 = microtime(true);

        $this->logger->info('ProcessNotification:' . __LINE__, [
            'orderID' => $orderId,
            'paymentStatus' => $paymentStatus,
            'orderPaymentState' => $orderPaymentState,
            'time' => round(($time2 - $time1) * 1000, 2) . ' ms',
        ]);
    }


    /**
     * @param SimpleXMLElement $transactionResponse
     *
     * @return void
     */
    private function saveTransactionResponse(SimpleXMLElement $transactionResponse): void
    {
        $transaction = $this->transactionFactory->create();
        $transaction->setOrderId((string) $transactionResponse->orderID)
            ->setRemoteId((string) $transactionResponse->remoteID)
            ->setAmount((float) $transactionResponse->amount)
            ->setCurrency((string) $transactionResponse->currency)
            ->setGatewayId((int) $transactionResponse->gatewayID)
            ->setPaymentDate((string) $transactionResponse->paymentDate)
            ->setPaymentStatus((string) $transactionResponse->paymentStatus)
            ->setPaymentStatusDetails((string) $transactionResponse->paymentStatusDetails);

        try {
            $this->transactionRepository->save($transaction);
        } catch (CouldNotSaveException $e) {
            $this->logger->error(__('Could not save Autopay Transaction entity: ') . $transaction->toJson());
        }
    }

    private function getOrdersByOrderId(string $orderId): array
    {
        if (strpos($orderId, Payment::QUOTE_PREFIX) === 0) {
            $quoteId = substr($orderId, strlen(Payment::QUOTE_PREFIX));

            /** @var DataObject|Order[] $ordersCollection */
            $ordersCollection = $this->orderCollectionFactory->create()
                ->addFieldToFilter('quote_id', $quoteId)
                ->load();

            $orders = [];
            $orderIds = [];
            foreach ($ordersCollection as $order) {
                $orders[] = $order;
                $orderIds[] = $order->getIncrementId();
            }

            $this->logger->info('ProcessNotification:' . __LINE__, [
                'quoteId' => (string)$quoteId,
                'orderIds' => $orderIds,
            ]);
        } else {
            /** @var Order[] $orders */
            $orders = [$this->orderFactory->create()->loadByIncrementId($orderId)];
        }

        return $orders;
    }

    /**
     * Verify FAILURE and SUCCESS statuses against Autopay WebAPI before updating the order.
     */
    protected function shouldUpdateOrder(
        string $paymentStatus,
        string $serviceId,
        string $orderId,
        string $currency,
        int $storeId,
        ?string $remoteId = null,
        ?float $amount = null
    ): bool {
        if ($paymentStatus === Payment::PAYMENT_STATUS_FAILURE) {
            // Double verify current order status, based on response from WebAPI.
            if (!$this->hasOnlyFailureStatuses($serviceId, $orderId, $currency, $storeId)) {
                // Order has one success transaction - do not change status to failure
                $this->logger->info('Change order ignored');
                return false;
            }
        }

        if ($paymentStatus === Payment::PAYMENT_STATUS_SUCCESS) {
            if (!$this->hasVerifiedSuccessStatus($serviceId, $orderId, $currency, $storeId, $remoteId, $amount)) {
                $this->logger->error('Change order to SUCCESS ignored - WebAPI verification failed');
                return false;
            }
        }

        return true;
    }

    /**
     * Verify via WebAPI that a matching SUCCESS transaction exists in Autopay.
     *
     * @throws WebapiUnavailableException When WebAPI cannot be reached or returns an invalid/unsigned response.
     */
    private function hasVerifiedSuccessStatus(
        string $serviceId,
        string $orderId,
        string $currency,
        int $storeId,
        ?string $remoteId = null,
        ?float $amount = null
    ): bool {
        $response = $this->fetchVerifiedTransactionStatus($serviceId, $orderId, $currency, $storeId);

        $hasMatchingPending = false;
        if (isset($response->transactions->transaction)) {
            foreach ($response->transactions->transaction as $transaction) {
                if ((string) $transaction->orderID !== $orderId
                    || strtoupper((string) $transaction->currency) !== strtoupper($currency)
                ) {
                    continue;
                }
                if ($remoteId !== null && $remoteId !== '' && (string) $transaction->remoteID !== $remoteId) {
                    continue;
                }

                $txStatus = (string) $transaction->paymentStatus;
                if ($txStatus === Payment::PAYMENT_STATUS_PENDING) {
                    $hasMatchingPending = true;
                    continue;
                }
                if ($txStatus !== Payment::PAYMENT_STATUS_SUCCESS) {
                    continue;
                }
                if ($amount !== null) {
                    $apiAmount = (float) str_replace(',', '.', (string) $transaction->amount);
                    if (abs(round($apiAmount, 2) - round($amount, 2)) > 0.001) {
                        continue;
                    }
                }

                return true;
            }
        }

        if ($hasMatchingPending) {
            $this->logger->warning('ProcessNotification:' . __LINE__ . ' - WebAPI still reports PENDING for SUCCESS ITN, deferring for retry', [
                'serviceId' => $serviceId,
                'orderId' => $orderId,
                'remoteId' => $remoteId,
            ]);
            throw new WebapiUnavailableException('Autopay WebAPI still reports PENDING for SUCCESS notification.');
        }

        $this->logger->error('ProcessNotification:' . __LINE__ . ' - WebAPI did not confirm SUCCESS transaction', [
            'serviceId' => $serviceId,
            'orderId' => $orderId,
            'remoteId' => $remoteId,
        ]);

        return false;
    }

    /**
     * Check if order has only failure statuses by API.
     *
     * @param string $serviceId
     * @param string $orderId
     * @param string $currency
     * @param int $storeId
     * @return bool
     * @throws WebapiUnavailableException When WebAPI cannot be reached or returns an invalid/unsigned response.
     */
    private function hasOnlyFailureStatuses(
        string $serviceId,
        string $orderId,
        string $currency,
        int $storeId
    ): bool {
        $response = $this->fetchVerifiedTransactionStatus($serviceId, $orderId, $currency, $storeId);

        $this->logger->info('ProcessNotification:' . __LINE__, [
            'serviceId' => $serviceId,
            'orderId' => $orderId,
            'currency' => $currency,
        ]);

        if (!isset($response->transactions->transaction) || count($response->transactions->transaction) === 0) {
            return false;
        }

        foreach ($response->transactions->transaction as $transaction) {
            $status = (string) $transaction->paymentStatus;

            if ($status !== Payment::PAYMENT_STATUS_FAILURE) {
                $this->logger->info('Has not final status.');
                return false;
            }
        }

        $this->logger->info('Has ONLY FAILURE statuses');
        return true;
    }

    /**
     * Fetch transactionStatus from WebAPI and verify its root serviceID, XML structure, and cryptographic signature.
     *
     * @throws WebapiUnavailableException
     */
    private function fetchVerifiedTransactionStatus(
        string $serviceId,
        string $orderId,
        string $currency,
        int $storeId
    ): SimpleXMLElement {
        $response = $this->webapi->transactionStatus($serviceId, $orderId, $currency, $storeId);
        if (!$response instanceof SimpleXMLElement) {
            $this->logger->error('ProcessNotification:' . __LINE__ . ' - transactionStatus WebAPI unavailable', [
                'serviceId' => $serviceId,
                'orderId' => $orderId,
            ]);
            throw new WebapiUnavailableException('Autopay WebAPI transactionStatus request failed.');
        }

        if (!$this->isValidTransactionStatusResponse($response, $serviceId, $currency, $storeId)) {
            $this->logger->error('ProcessNotification:' . __LINE__ . ' - Invalid transactionStatus WebAPI signature or serviceID', [
                'serviceId' => $serviceId,
                'orderId' => $orderId,
            ]);
            throw new WebapiUnavailableException('Autopay WebAPI transactionStatus response failed verification.');
        }

        return $response;
    }

    /**
     * Verify transactionStatus WebAPI XML response: matching serviceID and signature across all transactions.
     */
    private function isValidTransactionStatusResponse(
        SimpleXMLElement $response,
        string $expectedServiceId,
        string $currency,
        int $storeId
    ): bool {
        $sharedKey = trim($this->configProvider->getSharedKey($currency, $storeId));
        $hashAlgorithm = trim($this->configProvider->getHashAlgorithm($storeId));
        $hashSeparator = $this->configProvider->getHashSeparator($storeId);
        $remoteServiceId = trim((string) $response->serviceID);
        $remoteHash = trim((string) $response->hash);

        if ($response->getName() !== 'transactionList'
            || $sharedKey === ''
            || $hashAlgorithm === ''
            || $remoteHash === ''
            || $remoteServiceId !== trim($expectedServiceId)
        ) {
            return false;
        }

        // Autopay transactionStatus XML returns <amount>/<currency> at the end of <transaction>,
        // while the signature is always computed in the fixed numbered order from the specification.
        $hashFields = [
            'orderID',
            'remoteID',
            'amount',
            'currency',
            'gatewayID',
            'paymentDate',
            'paymentStatus',
            'paymentStatusDetails',
        ];
        $hashValues = [$remoteServiceId];
        if (isset($response->transactions->transaction)) {
            foreach ($response->transactions->transaction as $tx) {
                foreach ($hashFields as $field) {
                    if (isset($tx->$field) && (string) $tx->$field !== '') {
                        $hashValues[] = (string) $tx->$field;
                    }
                }
            }
        }
        $hashValues[] = $sharedKey;

        return hash_equals(hash($hashAlgorithm, implode($hashSeparator, $hashValues)), $remoteHash);
    }

    /**
     * @param $orderPayment
     * @param $amount
     * @param bool $shouldUpdateOrder
     * @param Order $order
     * @param array $unchangeableStatuses
     * @param ?string $statusSuccess
     * @param string $paymentStatus
     * @param string $remoteId
     * @param $currency
     * @param $state
     * @param string|null $status
     * @param int $gatewayId
     * @param DataObject $gateway
     * @param SimpleXMLElement $payment
     * @return string
     */
    protected function processOrder(
        $orderPayment,
        $amount,
        bool $shouldUpdateOrder,
        Order $order,
        array $unchangeableStatuses,
        ?string $statusSuccess,
        string $paymentStatus,
        string $remoteId,
        $currency,
        $state,
        ?string $status,
        int $gatewayId,
        DataObject $gateway,
        SimpleXMLElement $payment
    ): ?string {
        /** @var string $orderPaymentState */
        $orderPaymentState = $orderPayment->getAdditionalInformation('bluepayment_state');
        $formattedAmount = number_format(round($amount, 2), 2, '.', '');

        $changeable = $shouldUpdateOrder;

        if ($changeable) {
            if ($orderPaymentState === Payment::PAYMENT_STATUS_SUCCESS) {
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

        if ($changeable && $orderPaymentState != $paymentStatus) {
            $orderComment =
                '[BM] Transaction ID: '.$remoteId
                .' | Amount: '.$formattedAmount.' '.$currency
                .' | Status: '.$paymentStatus;

            $order->setState($state);
            $order->addStatusToHistory($status, $orderComment);
            $order->setBlueGatewayId($gatewayId);
            $order->setPaymentChannel($gateway->getData('gateway_name'));

            $orderPayment->setTransactionId($remoteId);
            $orderPayment->prependMessage('['.$paymentStatus.']');
            $orderPayment->setAdditionalInformation('bluepayment_state', $paymentStatus);
            $orderPayment->setAdditionalInformation('bluepayment_gateway', $gatewayId);

            switch ($paymentStatus) {
                case Payment::PAYMENT_STATUS_PENDING:
                    $orderPayment->setIsTransactionPending(true);
                    break;
                case Payment::PAYMENT_STATUS_SUCCESS:
                    if ($order->getBaseCurrencyCode() !== $currency) {
                        $rate = $order->getBaseToOrderRate();
                        $amount = $amount / $rate;
                    }

                    $orderPayment->registerCaptureNotification($amount, true);
                    $orderPayment->setIsTransactionApproved(true);
                    $orderPayment->setIsTransactionClosed(true);
                    break;
                default:
                case Payment::PAYMENT_STATUS_FAILURE:
                    break;
            }

            $this->dispatchEvent(
                $paymentStatus,
                $order,
                $payment,
                $remoteId
            );
        } else {
            $webapiReason = '';
            if (!$shouldUpdateOrder) {
                $webapiReason = $paymentStatus === Payment::PAYMENT_STATUS_SUCCESS
                    ? ' Status SUCCESS was not confirmed by WebAPI.'
                    : ' Status SUCCESS/PENDING is in other transaction based on WebAPI.';
            }

            $orderComment =
                '[BM] Transaction ID: '.$remoteId
                .' | Amount: '.$formattedAmount.' '.$currency
                .' | Status: '.$paymentStatus.' [IGNORED]'
                .$webapiReason;

            // Saving the order itself can change its state even when the notification is ignored.
            $order->addCommentToStatusHistory($orderComment, $order->getStatus())
                ->setParentId($order->getId())
                ->setIsCustomerNotified(false)
                ->save();
            $this->sendConfirmationEmail->execute($order);
            return $orderPaymentState;
        }

        $this->orderRepository->save($order);
        $this->sendConfirmationEmail->execute($order);

        return $orderPaymentState;
    }

    /**
     * @param $paymentStatus
     * @param  Order  $order
     * @param  SimpleXMLElement  $payment
     * @param  string  $remoteId
     * @return void
     */
    protected function dispatchEvent($paymentStatus, Order $order, SimpleXMLElement $payment, string $remoteId): void
    {
        $eventToCall = null;
        switch ($paymentStatus) {
            case Payment::PAYMENT_STATUS_FAILURE:
                $eventToCall = 'bluemedia_payment_failure';
                break;
            case Payment::PAYMENT_STATUS_PENDING:
                $eventToCall = 'bluemedia_payment_pending';
                break;
            case Payment::PAYMENT_STATUS_SUCCESS:
                $eventToCall = 'bluemedia_payment_success';
                break;
            default:
                break;
        }

        if ($eventToCall) {
            // Dispatch event
            $this->eventManager->dispatch($eventToCall, [
                'order' => $order,
                'payment' => $payment,
                'transaction_id' => $remoteId,
            ]);
        }
    }

    private function isBluepaymentMethod(string $method): bool
    {
        return $method === Payment::METHOD_CODE
            || strpos($method, Payment::SEPARATED_PREFIX_CODE) === 0;
    }

    /**
     * Validate that the notification's service, currency, and (for SUCCESS) amount match the order.
     */
    private function isOrderMatchingNotification(
        Order $order,
        string $serviceId,
        string $currency,
        float $amount,
        string $paymentStatus,
        float $expectedAmount
    ): bool {
        $expectedCurrency = $this->configProvider->isUseBaseCurrency((int) $order->getStoreId())
            ? (string) $order->getBaseCurrencyCode()
            : (string) $order->getOrderCurrencyCode();
        $expectedServiceId = $this->configProvider->getServiceID($expectedCurrency, (int) $order->getStoreId());

        if (strtoupper($currency) !== strtoupper($expectedCurrency)
            || $expectedServiceId === ''
            || $expectedServiceId !== $serviceId
        ) {
            $this->logger->error('ProcessNotification:' . __LINE__ . ' - ServiceID or currency mismatch', [
                'orderId' => $order->getIncrementId(),
                'expectedCurrency' => $expectedCurrency,
                'receivedCurrency' => $currency,
                'expectedServiceId' => $expectedServiceId,
                'receivedServiceId' => $serviceId,
            ]);
            return false;
        }

        if ($paymentStatus === Payment::PAYMENT_STATUS_SUCCESS
            && ($amount <= 0 || round($amount, 2) + 0.001 < round($expectedAmount, 2))
        ) {
            $this->logger->error('ProcessNotification:' . __LINE__ . ' - Amount mismatch', [
                'orderId' => $order->getIncrementId(),
                'expectedAmount' => number_format(round($expectedAmount, 2), 2, '.', ''),
                'receivedAmount' => number_format(round($amount, 2), 2, '.', ''),
            ]);
            return false;
        }

        return true;
    }
}
