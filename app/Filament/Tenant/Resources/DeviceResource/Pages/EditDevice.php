<?php

namespace App\Filament\Tenant\Resources\DeviceResource\Pages;

use App\Filament\Tenant\Resources\DeviceResource;
use App\Services\Devices\DeviceIntegration;
use App\Services\Devices\DeviceLocationMembership;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditDevice extends EditRecord
{
    protected static string $resource = DeviceResource::class;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        if (tenant()?->device_integration === DeviceIntegration::GATEWAY) {
            $data['device_location_id'] = app(DeviceLocationMembership::class)->locationId($this->getRecord());
        }

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $hasLocation = array_key_exists('device_location_id', $data);
        $locationId = filled($data['device_location_id'] ?? null) ? $data['device_location_id'] : null;
        unset($data['device_location_id']);

        if ($hasLocation && tenant()?->device_integration === DeviceIntegration::GATEWAY) {
            $membership = app(DeviceLocationMembership::class);
            if ($membership->locationId($record) !== $locationId) {
                $membership->assign($record, $locationId);
            }
        }

        return parent::handleRecordUpdate($record, $data);
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\ViewAction::make(),
            DeviceResource::removeDeviceAction(),
        ];
    }
}
