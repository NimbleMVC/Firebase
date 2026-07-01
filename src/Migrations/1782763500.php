<?php

use krzysztofzylka\DatabaseManager\Columns\BoolColumn;
use krzysztofzylka\DatabaseManager\Columns\DateCreatedColumn;
use krzysztofzylka\DatabaseManager\Columns\DatetimeColumn;
use krzysztofzylka\DatabaseManager\Columns\DateModifyColumn;
use krzysztofzylka\DatabaseManager\Columns\IdColumn;
use krzysztofzylka\DatabaseManager\Columns\IntColumn;
use krzysztofzylka\DatabaseManager\Columns\JsonColumn;
use krzysztofzylka\DatabaseManager\Columns\TextColumn;
use krzysztofzylka\DatabaseManager\Columns\VarcharColumn;
use krzysztofzylka\DatabaseManager\CreateTable;
use NimblePHP\Migrations\AbstractMigration;

return new class extends AbstractMigration {

    public function run(): void
    {
        $device = new CreateTable('module_firebase_device');
        $device->addColumn(new IdColumn);
        $device->addColumn((new VarcharColumn('installation_id', 191))->setNull(false));
        $device->addColumn((new VarcharColumn('token', 512))->setNull(false));
        $device->addColumn((new VarcharColumn('platform', 32, false))->setDefault('android'));
        $device->addColumn(new VarcharColumn('name', 255));
        $device->addColumn(new VarcharColumn('device_model', 255));
        $device->addColumn(new VarcharColumn('app_version', 64));
        $device->addColumn(new BoolColumn('active', true));
        $device->addColumn(new DatetimeColumn('last_registered_at'));
        $device->addColumn(new DatetimeColumn('last_used_at'));
        $device->addColumn(new DatetimeColumn('last_error_at'));
        $device->addColumn(new VarcharColumn('last_error_message', 255));
        $device->addColumn(new DatetimeColumn('invalidated_at'));
        $device->addColumn(new DateCreatedColumn);
        $device->addColumn(new DateModifyColumn);
        $device->execute();

        $this->query("
            ALTER TABLE `module_firebase_device`
            ADD UNIQUE KEY `module_firebase_device_installation` (`installation_id`),
            ADD KEY `module_firebase_device_active` (`active`, `invalidated_at`)
        ");

        $delivery = new CreateTable('module_firebase_delivery');
        $delivery->addColumn(new IdColumn);
        $delivery->addColumn((new IntColumn('device_id', false, true))->setNull(false));
        $delivery->addColumn(new VarcharColumn('title', 255));
        $delivery->addColumn(new TextColumn('body'));
        $delivery->addColumn(new JsonColumn('data'));
        $delivery->addColumn((new IntColumn('priority', false, false))->setDefault(0));
        $delivery->addColumn((new VarcharColumn('provider', 32, false))->setDefault('fcm'));
        $delivery->addColumn((new VarcharColumn('status', 20, false))->setDefault('new'));
        $delivery->addColumn((new IntColumn('attempts', false, true))->setDefault(0));
        $delivery->addColumn(new DatetimeColumn('sent_at'));
        $delivery->addColumn(new DatetimeColumn('last_attempt_at'));
        $delivery->addColumn(new VarcharColumn('error_message', 255));
        $delivery->addColumn(new DateCreatedColumn);
        $delivery->addColumn(new DateModifyColumn);
        $delivery->execute();

        $this->query("
            ALTER TABLE `module_firebase_delivery`
            ADD KEY `module_firebase_delivery_status` (`status`, `id`),
            ADD KEY `module_firebase_delivery_device` (`device_id`)
        ");
    }

};
