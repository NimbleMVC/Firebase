<?php

namespace NimblePHP\Firebase;

use krzysztofzylka\DatabaseManager\Condition;
use NimblePHP\Framework\Abstracts\AbstractModel;
use NimblePHP\Framework\Attributes\Cron\Cron;
use NimblePHP\Framework\Cron as CronManager;
use NimblePHP\Framework\Exception\DatabaseException;

/**
 * Registry of push devices (FCM tokens) linked to users/accounts.
 * Table: module_firebase_device
 */
class ModuleFirebaseDeviceModel extends AbstractModel
{

    /**
     * Number of days an inactive (errored) device is kept before cleanup
     * @var int
     */
    private const int INACTIVE_RETENTION_DAYS = 30;

    public null|string|false $useTable = 'module_firebase_device';

    /**
     * Register or refresh a device by its installation id (upsert).
     *
     * Linking a device to a user/account is the host application's
     * responsibility - keep that mapping in your own table, keyed by the
     * returned device id or by installation_id.
     * @param array $data keys: installation_id, token (required); platform, name, device_model, app_version (optional)
     * @return int device id
     * @throws DatabaseException
     * @throws FirebaseException
     */
    public function register(array $data): int
    {
        $installationId = trim((string)($data['installation_id'] ?? ''));
        $token = trim((string)($data['token'] ?? ''));

        if ($installationId === '' || $token === '') {
            throw new FirebaseException('installation_id and token are required to register a device');
        }

        $now = date('Y-m-d H:i:s');
        $payload = [
            'installation_id' => $installationId,
            'token' => $token,
            'platform' => trim((string)($data['platform'] ?? 'android')) ?: 'android',
            'name' => $this->nullableString($data['name'] ?? null),
            'device_model' => $this->nullableString($data['device_model'] ?? null),
            'app_version' => $this->nullableString($data['app_version'] ?? null),
            'active' => 1,
            'invalidated_at' => null,
            'last_registered_at' => $now,
            'last_error_at' => null,
            'last_error_message' => null,
        ];

        $existing = $this->clearConditions()->unbindAll()->read(
            ['module_firebase_device.installation_id' => $installationId],
            ['module_firebase_device.id']
        );

        if (!empty($existing['module_firebase_device']['id'])) {
            $id = (int)$existing['module_firebase_device']['id'];
            $this->setId($id)->save($payload);

            return $id;
        }

        $this->setId(null)->create($payload);

        return (int)$this->getId();
    }

    /**
     * Look up a device by its installation id.
     * @param string $installationId
     * @return array|null device row fields or null when not found
     * @throws DatabaseException
     */
    public function getByInstallationId(string $installationId): ?array
    {
        $row = $this->clearConditions()->unbindAll()->read(
            ['module_firebase_device.installation_id' => $installationId],
            [
                'module_firebase_device.id',
                'module_firebase_device.token',
                'module_firebase_device.installation_id',
                'module_firebase_device.active',
            ]
        );

        return empty($row['module_firebase_device']['id']) ? null : $row['module_firebase_device'];
    }

    /**
     * Deactivate a device (e.g. on logout).
     * @param int $id
     * @return bool
     * @throws DatabaseException
     */
    public function deactivate(int $id): bool
    {
        return $this->setId($id)->save([
            'active' => 0,
            'invalidated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * Remove inactive, errored devices older than the retention window.
     * @return void
     * @throws DatabaseException
     */
    #[Cron('30 3 * * *', CronManager::PRIORITY_LOW)]
    public function cleanupInactiveDevicesCron(): void
    {
        $thresholdDate = date('Y-m-d H:i:s', strtotime('-' . self::INACTIVE_RETENTION_DAYS . ' day'));

        $devices = $this->clearConditions()->unbindAll()->readAll(
            [
                new Condition('module_firebase_device.active', '=', 0),
                new Condition('module_firebase_device.last_error_message', 'IS NOT', null),
                new Condition('module_firebase_device.date_modify', '<', $thresholdDate),
            ],
            ['module_firebase_device.id']
        );

        $deleted = 0;

        foreach ($devices as $device) {
            $id = (int)($device['module_firebase_device']['id'] ?? 0);

            if ($id <= 0) {
                continue;
            }

            $this->setId($id)->delete();
            $deleted++;
        }

        $this->log('Firebase: cleaned up inactive devices', 'INFO', [
            'found' => count($devices),
            'deleted' => $deleted,
        ]);
    }

    private function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim((string)$value);

        return $value === '' ? null : $value;
    }

}
