<?php

namespace NimblePHP\Firebase;

use NimblePHP\Framework\Abstracts\AbstractModel;
use NimblePHP\Framework\Attributes\Cron\Cron;
use NimblePHP\Framework\Cron as CronManager;
use NimblePHP\Framework\Exception\DatabaseException;
use NimblePHP\Framework\Exception\NimbleException;

/**
 * Outbox queue of push messages. A row with status "new" is picked up by the
 * cron worker and delivered through FcmService.
 * Table: module_firebase_delivery
 */
class ModuleFirebaseDeliveryModel extends AbstractModel
{

    /**
     * Maximum number of deliveries dispatched (turned into send jobs) by a
     * single cron run. Dispatching is cheap (DB inserts only), so this can be
     * large; the actual FCM calls happen in separate per-delivery jobs.
     * @var int
     */
    public const int DISPATCH_BATCH_LIMIT = 10000;

    public null|string|false $useTable = 'module_firebase_delivery';

    /**
     * Queue a push message for a single device.
     * @param int $deviceId
     * @param string $title
     * @param string $body
     * @param array $data extra scalar data payload
     * @param int $priority FCM priority (>=2 => HIGH)
     * @return int delivery id
     * @throws DatabaseException
     */
    public function enqueue(
        int $deviceId,
        string $title,
        string $body,
        array $data = [],
        int $priority = 0
    ): int {
        $this->setId(null)->create([
            'device_id' => $deviceId,
            'title' => $title,
            'body' => $body,
            'data' => $data === [] ? null : json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'priority' => $priority,
            'provider' => 'fcm',
            'status' => 'new',
            'attempts' => 0,
        ]);

        return (int)$this->getId();
    }

    /**
     * Dispatcher: every minute, turn pending deliveries into per-delivery send
     * jobs. Stays fast even with a huge backlog - it does not call FCM itself.
     * @return void
     * @throws DatabaseException
     * @throws NimbleException
     */
    #[Cron('* * * * *', CronManager::PRIORITY_LOW)]
    public function dispatchQueueCron(): void
    {
        $dispatched = (new PushService())->dispatchPending($this, self::DISPATCH_BATCH_LIMIT);

        if ($dispatched > 0) {
            $this->log('Firebase: push deliveries dispatched', 'INFO', ['dispatched' => $dispatched]);
        }
    }

    /**
     * Per-delivery send job (enqueued via Cron::addJob by the dispatcher).
     * Performs a single FCM call - short-lived, never blocks the queue.
     * @param int $deliveryId
     * @return void
     * @throws DatabaseException
     * @throws NimbleException
     */
    public function sendDeliveryJob(int $deliveryId): void
    {
        /** @var ModuleFirebaseDeviceModel $deviceModel */
        $deviceModel = $this->loadModel(ModuleFirebaseDeviceModel::class);

        (new PushService())->sendDelivery($this, $deviceModel, $deliveryId);
    }

}
