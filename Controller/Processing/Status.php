<?php

namespace BlueMedia\BluePayment\Controller\Processing;

use BlueMedia\BluePayment\Exception\WebapiUnavailableException;
use BlueMedia\BluePayment\Logger\Logger;
use BlueMedia\BluePayment\Model\Payment;
use BlueMedia\BluePayment\Model\PaymentFactory;
use Exception;
use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Data\Form\FormKey;

class Status extends Action
{
    /** @var PaymentFactory */
    public $paymentFactory;

    /** @var Logger */
    public $logger;

    /** @var RawFactory */
    protected $rawFactory;

    /**
     * Status constructor.
     *
     * @param Context $context
     * @param Logger $logger
     * @param PaymentFactory $paymentFactory
     */
    public function __construct(
        Context $context,
        Logger $logger,
        PaymentFactory $paymentFactory,
        RawFactory $rawFactory
    ) {
        $this->logger = $logger;
        $this->paymentFactory = $paymentFactory;
        $this->rawFactory = $rawFactory;

        parent::__construct($context);

        /**
         * CsrfAwareAction Magento2.3 compatibility
         */
        if (interface_exists("\Magento\Framework\App\CsrfAwareActionInterface")) {
            /** @var Http $request */
            $request = $this->getRequest();

            if ($request->isPost() && empty($request->getParam('form_key'))) {
                $formKey = $this->_objectManager->get(FormKey::class);
                $request->setParam('form_key', $formKey->getFormKey());
            }
        }
    }

    /**
     * ITN - sprawdzenie statusu natychmiastowego powiadomienia o transakcji
     *
     * @return Raw
     * @throws Exception
     */
    public function execute()
    {
        $result = $this->rawFactory->create();
        $payment = $this->paymentFactory->create();

        try {
            /** @var Http $request */
            $request = $this->getRequest();
            if (!$request->isPost()) {
                $result->setContents('Error');
                return $result;
            }

            $params = method_exists($request, 'getPostValue')
                ? (array) $request->getPostValue()
                : $request->getParams();
            $this->logger->info('STATUS:' . __LINE__, [
                'type' => array_key_exists('transactions', $params)
                    ? 'transactions'
                    : (array_key_exists('recurring', $params) ? 'recurring' : 'unknown'),
            ]);

            if (array_key_exists('transactions', $params)) {
                $simpleXml = $this->decodeAndParseXml($params['transactions']);
                if ($simpleXml !== null) {
                    $transaction = $simpleXml->transactions->transaction ?? null;
                    $this->logger->info('STATUS:' . __LINE__, [
                        'serviceId' => isset($simpleXml->serviceID) ? (string) $simpleXml->serviceID : null,
                        'orderId' => $transaction && isset($transaction->orderID) ? (string) $transaction->orderID : null,
                        'remoteId' => $transaction && isset($transaction->remoteID) ? (string) $transaction->remoteID : null,
                        'amount' => $transaction && isset($transaction->amount) ? (string) $transaction->amount : null,
                        'currency' => $transaction && isset($transaction->currency) ? (string) $transaction->currency : null,
                        'gatewayId' => $transaction && isset($transaction->gatewayID) ? (string) $transaction->gatewayID : null,
                        'paymentStatus' => $transaction && isset($transaction->paymentStatus) ? (string) $transaction->paymentStatus : null,
                        'paymentStatusDetails' => $transaction && isset($transaction->paymentStatusDetails) ? (string) $transaction->paymentStatusDetails : null,
                    ]);
                    $xml = $payment->processStatusPayment($simpleXml);
                } else {
                    $xml = '';
                }

                $result->setHeader('Content-Type', 'text/xml');
                $result->setContents(is_string($xml) ? $xml : '');
                return $result;
            }

            if (array_key_exists('recurring', $params)) {
                $simpleXml = $this->decodeAndParseXml($params['recurring']);
                if ($simpleXml !== null) {
                    $this->logger->info('STATUS:' . __LINE__, [
                        'type' => $simpleXml->getName(),
                        'serviceId' => isset($simpleXml->serviceID) ? (string) $simpleXml->serviceID : null,
                        'orderId' => isset($simpleXml->transaction->orderID) ? (string) $simpleXml->transaction->orderID : null,
                    ]);
                    $xml = $payment->processRecurring($simpleXml);
                } else {
                    $xml = '';
                }

                $result->setHeader('Content-Type', 'text/xml');
                $result->setContents(is_string($xml) ? $xml : '');
                return $result;
            }
        } catch (WebapiUnavailableException $e) {
            $this->logger->error('[Status] Temporary WebAPI verification failure: ' . $e->getMessage());
            $result->setHttpResponseCode(503);
            $result->setHeader('Content-Type', 'text/xml');
            $result->setContents($e->getConfirmationXml());
            return $result;
        } catch (Exception $e) {
            $this->logger->critical('[Status] Error processing Notification: ' . $e->getMessage());
        }

        $result->setContents('Error');
        return $result;
    }

    /**
     * Decode base64 ITN payload and parse XML safely with CDATA merged into text nodes.
     *
     * @param mixed $encodedPayload
     * @return \SimpleXMLElement|null
     */
    private function decodeAndParseXml($encodedPayload): ?\SimpleXMLElement
    {
        if (!is_string($encodedPayload) || trim($encodedPayload) === '') {
            return null;
        }

        $normalized = str_replace(' ', '+', $encodedPayload);
        $decoded = base64_decode($normalized, true);
        if ($decoded === false || trim($decoded) === '') {
            return null;
        }

        if (preg_match('/<!(?:DOCTYPE|ENTITY)\b/i', $decoded) === 1 || stripos($decoded, '<![CDATA[') !== false) {
            return null;
        }

        $previousLibxmlErrors = libxml_use_internal_errors(true);
        try {
            $simpleXml = simplexml_load_string(
                $decoded,
                \SimpleXMLElement::class,
                LIBXML_NOCDATA | LIBXML_NONET
            );
            libxml_clear_errors();
        } finally {
            libxml_use_internal_errors($previousLibxmlErrors);
        }

        return $simpleXml instanceof \SimpleXMLElement ? $simpleXml : null;
    }
}
