<?php

declare(strict_types=1);

namespace BlueMedia\BluePayment\Queue\Handler;

use BlueMedia\BluePayment\Api\Data\ItnProcessRequestInterface;
use BlueMedia\BluePayment\Logger\Logger;
use BlueMedia\BluePayment\Model\ProcessNotification;
use Exception;
use Magento\Framework\MessageQueue\ConnectionLostException;
use Magento\Store\Model\StoreManagerInterface;

class ItnProcessRequestHandler
{
    /** @var Logger */
    protected $logger;

    /** @var ProcessNotification */
    protected $processNotification;

    /** @var StoreManagerInterface */
    protected $storeManager;

    public function __construct(
        Logger $logger,
        ProcessNotification $processNotification,
        StoreManagerInterface $storeManager
    ) {
        $this->logger = $logger;
        $this->processNotification = $processNotification;
        $this->storeManager = $storeManager;
    }

    public function process(
        ItnProcessRequestInterface $itnProcessRequest
    ) {
        $xml = simplexml_load_string(
            $itnProcessRequest->getPaymentXml(),
            \SimpleXMLElement::class,
            LIBXML_NOCDATA | LIBXML_NONET
        );

        $this->logger->info('ItnProcessRequestHandler:' . __LINE__, [
            'orderId' => $xml !== false && isset($xml->orderID) ? (string) $xml->orderID : null,
            'remoteId' => $xml !== false && isset($xml->remoteID) ? (string) $xml->remoteID : null,
            'amount' => $xml !== false && isset($xml->amount) ? (string) $xml->amount : null,
            'currency' => $xml !== false && isset($xml->currency) ? (string) $xml->currency : null,
            'gatewayId' => $xml !== false && isset($xml->gatewayID) ? (string) $xml->gatewayID : null,
            'paymentStatus' => $xml !== false && isset($xml->paymentStatus) ? (string) $xml->paymentStatus : null,
            'paymentStatusDetails' => $xml !== false && isset($xml->paymentStatusDetails) ? (string) $xml->paymentStatusDetails : null,
            'storeId' => $itnProcessRequest->getStoreId(),
            'serviceId' => $itnProcessRequest->getServiceId(),
        ]);

        try {
            $this->processNotification->execute(
                $xml,
                (string)$itnProcessRequest->getServiceId(),
                $itnProcessRequest->getStoreId()
            );
        } catch (Exception $e) {
            $this->logger->warning('ItnProcessRequestHandler:' . __LINE__ . ' - Temporary ITN processing failure, deferring for retry', [
                'orderId' => $xml !== false && isset($xml->orderID) ? (string) $xml->orderID : null,
                'storeId' => $itnProcessRequest->getStoreId(),
                'serviceId' => $itnProcessRequest->getServiceId(),
                'error' => $e->getMessage(),
            ]);

            throw new ConnectionLostException($e->getMessage(), 0, $e);
        }

        $this->logger->info('ItnProcessRequestHandler:' . __LINE__, [
            'handled' => true,
        ]);
    }
}
