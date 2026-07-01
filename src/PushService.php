<?php

namespace NimblePHP\Firebase;

use NimblePHP\Framework\Cron;
use NimblePHP\Framework\Exception\DatabaseException;
use NimblePHP\Framework\Exception\NimbleException;

/**
 * Orchestrates push delivery.
 *
 * Sending is intentionally split into two stages so no single cron tick is held
 * up by slow FCM HTTP calls:
 *  - {@see dispatchPending()} (run every minute) only flips pending rows to
 *    "queued" and enqueues one lightweight job per delivery (cheap inserts,
 *    even for huge backlogs);
 *  - {@see sendDelivery()} performs the actual FCM call for a single delivery
 *    and is executed by those per-delivery jobs.
 */
class PushService
{

    public function __construct(
        protected ?FcmService $fcmService = null
    ) {
        $this->fcmService ??= new FcmService();
    }

    /**
     * Queue the same message for many devices at once (fan-out).
     *
     * Resolve which devices belong to a user in your own application mapping,
     * then pass their ids here.
     * @param ModuleFirebaseDeliveryModel $deliveryModel
     * @param int[] $deviceIds
     * @param string $title
     * @param string $body
     * @param array $data
     * @param int $priority
     * @return int[] created delivery ids
     * @throws DatabaseException
     */
    public function enqueueForDevices(
        ModuleFirebaseDeliveryModel $deliveryModel,
        array $deviceIds,
        string $title,
        string $body,
        array $data = [],
        int $priority = 0
    ): array {
        $deliveryIds = [];

        foreach ($deviceIds as $deviceId) {
            $deviceId = (int)$deviceId;

            if ($deviceId <= 0) {
                continue;
            }

            $deliveryIds[] = $deliveryModel->enqueue($deviceId, $title, $body, $data, $priority);
        }

        return $deliveryIds;
    }

    /**
     * Dispatch stage: flip pending deliveries to "queued" and enqueue one
     * per-delivery send job each. Cheap (no HTTP), so a large backlog clears
     * without holding the cron tick.
     * @param ModuleFirebaseDeliveryModel $deliveryModel
     * @param int $limit max deliveries dispatched in a single run
     * @return int number of deliveries dispatched
     * @throws DatabaseException
     * @throws NimbleException
     */
    public function dispatchPending(
        ModuleFirebaseDeliveryModel $deliveryModel,
        int $limit = ModuleFirebaseDeliveryModel::DISPATCH_BATCH_LIMIT
    ): int {
        $pending = $deliveryModel->clearConditions()->unbindAll()->readAll(
            ['module_firebase_delivery.status' => 'new'],
            ['module_firebase_delivery.id', 'module_firebase_delivery.priority'],
            'module_firebase_delivery.id ASC',
            (string)$limit
        );

        $cron = new Cron();
        $dispatched = 0;

        foreach ($pending as $row) {
            $deliveryId = (int)($row['module_firebase_delivery']['id'] ?? 0);

            if ($deliveryId <= 0) {
                continue;
            }

            // Claim the row first so the next tick never re-dispatches it.
            $deliveryModel->setId($deliveryId)->save(['status' => 'queued']);

            $cron->addJob(
                'model',
                ModuleFirebaseDeliveryModel::class,
                'sendDeliveryJob',
                [$deliveryId],
                (int)($row['module_firebase_delivery']['priority'] ?? Cron::PRIORITY_NORMAL)
            );

            $dispatched++;
        }

        return $dispatched;
    }

    /**
     * Send a single delivery (executed by a per-delivery job). Reads the row,
     * calls FCM and persists the outcome.
     * @param ModuleFirebaseDeliveryModel $deliveryModel
     * @param ModuleFirebaseDeviceModel $deviceModel
     * @param int $deliveryId
     * @return string one of: sent, failed, invalid, skipped
     * @throws DatabaseException
     */
    public function sendDelivery(
        ModuleFirebaseDeliveryModel $deliveryModel,
        ModuleFirebaseDeviceModel $deviceModel,
        int $deliveryId
    ): string {
        $row = $deliveryModel->clearConditions()->unbindAll()->read(
            ['module_firebase_delivery.id' => $deliveryId],
            [
                'module_firebase_delivery.id',
                'module_firebase_delivery.device_id',
                'module_firebase_delivery.title',
                'module_firebase_delivery.body',
                'module_firebase_delivery.data',
                'module_firebase_delivery.priority',
                'module_firebase_delivery.attempts',
                'module_firebase_delivery.status',
            ]
        );

        $delivery = $row['module_firebase_delivery'] ?? [];

        if (empty($delivery['id']) || in_array((string)($delivery['status'] ?? ''), ['sent', 'failed', 'invalid'], true)) {
            return 'skipped';
        }

        return $this->deliver($deliveryModel, $deviceModel, $delivery);
    }

    /**
     * Deliver a single queued message and persist the outcome.
     * @return string one of: sent, failed, invalid
     * @throws DatabaseException
     */
    protected function deliver(
        ModuleFirebaseDeliveryModel $deliveryModel,
        ModuleFirebaseDeviceModel $deviceModel,
        array $delivery
    ): string {
        $now = date('Y-m-d H:i:s');
        $deliveryId = (int)($delivery['id'] ?? 0);
        $deviceId = (int)($delivery['device_id'] ?? 0);
        $attempts = (int)($delivery['attempts'] ?? 0) + 1;

        $deviceRow = $deviceModel->clearConditions()->unbindAll()->read(
            ['module_firebase_device.id' => $deviceId],
            [
                'module_firebase_device.id',
                'module_firebase_device.token',
                'module_firebase_device.installation_id',
                'module_firebase_device.active',
            ]
        );
        $device = $deviceRow['module_firebase_device'] ?? [];
        $token = trim((string)($device['token'] ?? ''));

        if ($token === '' || (int)($device['active'] ?? 0) !== 1) {
            $deliveryModel->setId($deliveryId)->save([
                'status' => 'invalid',
                'attempts' => $attempts,
                'last_attempt_at' => $now,
                'error_message' => 'Device inactive or token missing',
            ]);

            return 'invalid';
        }

        try {
            $this->fcmService->sendToDevice(
                $token,
                [
                    'title' => (string)($delivery['title'] ?? ''),
                    'body' => (string)($delivery['body'] ?? ''),
                    'priority' => (int)($delivery['priority'] ?? 0),
                ],
                $this->decodeData($delivery['data'] ?? null) + [
                    'installation_id' => (string)($device['installation_id'] ?? ''),
                ]
            );
        } catch (FcmDeliveryException $exception) {
            return $this->markFailure($deliveryModel, $deviceModel, $deliveryId, $deviceId, $attempts, $exception, $now);
        }

        $deliveryModel->setId($deliveryId)->save([
            'status' => 'sent',
            'attempts' => $attempts,
            'sent_at' => $now,
            'last_attempt_at' => $now,
            'error_message' => null,
        ]);

        $deviceModel->setId($deviceId)->save([
            'last_used_at' => $now,
            'last_error_at' => null,
            'last_error_message' => null,
        ]);

        return 'sent';
    }

    /**
     * @throws DatabaseException
     */
    protected function markFailure(
        ModuleFirebaseDeliveryModel $deliveryModel,
        ModuleFirebaseDeviceModel $deviceModel,
        int $deliveryId,
        int $deviceId,
        int $attempts,
        FcmDeliveryException $exception,
        string $now
    ): string {
        $status = $exception->isInvalidToken() ? 'invalid' : 'failed';
        $message = substr($exception->getMessage(), 0, 255);

        $deliveryModel->setId($deliveryId)->save([
            'status' => $status,
            'attempts' => $attempts,
            'last_attempt_at' => $now,
            'error_message' => $message,
        ]);

        $devicePayload = [
            'last_error_at' => $now,
            'last_error_message' => $message,
        ];

        if ($exception->isInvalidToken()) {
            $devicePayload['active'] = 0;
            $devicePayload['invalidated_at'] = $now;
        }

        $deviceModel->setId($deviceId)->save($devicePayload);

        return $status;
    }

    /**
     * @param mixed $data stored JSON (string) or already-decoded array
     * @return array
     */
    protected function decodeData(mixed $data): array
    {
        if (is_array($data)) {
            return $data;
        }

        if (is_string($data) && $data !== '') {
            $decoded = json_decode($data, true);

            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return [];
    }

}
