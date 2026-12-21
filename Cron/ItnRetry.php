<?php

declare(strict_types=1);

namespace BlueMedia\BluePayment\Cron;

use BlueMedia\BluePayment\Logger\Logger;
use Magento\MysqlMq\Model\MessageStatus;
use Magento\MysqlMq\Model\Queue;
use Magento\MysqlMq\Model\QueueFactory;
use Magento\MysqlMq\Model\QueueManagement;
use Magento\MysqlMq\Model\ResourceModel\MessageStatusCollectionFactory;
use Magento\MysqlMq\Model\ResourceModel\Queue as QueueResource;

class ItnRetry
{
    public const QUEUE_NAME = 'autopay.itn.process';
    public const RETRY_DELAY_SECONDS = 120;
    public const MAX_TRIALS = 20;

    /** @var QueueFactory */
    private $queueFactory;

    /** @var QueueResource */
    private $queueResource;

    /** @var MessageStatusCollectionFactory */
    private $messageStatusCollectionFactory;

    /** @var QueueManagement */
    private $queueManagement;

    /** @var Logger */
    private $logger;

    public function __construct(
        QueueFactory $queueFactory,
        QueueResource $queueResource,
        MessageStatusCollectionFactory $messageStatusCollectionFactory,
        QueueManagement $queueManagement,
        Logger $logger
    ) {
        $this->queueFactory = $queueFactory;
        $this->queueResource = $queueResource;
        $this->messageStatusCollectionFactory = $messageStatusCollectionFactory;
        $this->queueManagement = $queueManagement;
        $this->logger = $logger;
    }

    public function execute(): void
    {
        $queue = $this->queueFactory->create();
        $this->queueResource->load($queue, self::QUEUE_NAME, Queue::KEY_NAME);
        if (!$queue->getId()) {
            return;
        }

        $cutoffTime = gmdate('Y-m-d H:i:s', time() - self::RETRY_DELAY_SECONDS);
        $collection = $this->messageStatusCollectionFactory->create();
        $collection
            ->addFieldToFilter('queue_id', (int) $queue->getId())
            ->addFieldToFilter('status', QueueManagement::MESSAGE_STATUS_IN_PROGRESS)
            ->addFieldToFilter('updated_at', ['lteq' => $cutoffTime]);

        $failedIds = [];
        $retriedCount = 0;

        /** @var MessageStatus $messageStatus */
        foreach ($collection as $messageStatus) {
            $relationId = (int) $messageStatus->getId();
            $trials = (int) $messageStatus->getData('number_of_trials');

            if ($trials < self::MAX_TRIALS) {
                $this->queueManagement->pushToQueueForRetry($relationId);
                $retriedCount++;
            } else {
                $failedIds[] = $relationId;
            }
        }

        if (!empty($failedIds)) {
            $this->queueManagement->changeStatus($failedIds, QueueManagement::MESSAGE_STATUS_ERROR);
            $this->logger->critical('ItnRetry: ITN queue messages exceeded max retry trials', [
                'relationIds' => $failedIds,
                'maxTrials' => self::MAX_TRIALS,
            ]);
        }

        if ($retriedCount > 0) {
            $this->logger->info('ItnRetry: Requeued ITN messages for retry', [
                'count' => $retriedCount,
            ]);
        }
    }
}
