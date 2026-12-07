<?php

namespace App\Filament\Tenant\Resources\DeviceLocations\Pages;

use App\Filament\Tenant\Resources\DeviceLocations\DeviceLocationResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageDeviceLocations extends ManageRecords
{
    protected static string $resource = DeviceLocationResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
