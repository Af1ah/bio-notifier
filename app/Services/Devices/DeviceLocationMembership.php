<?php

namespace App\Services\Devices;

use App\Jobs\Gateway\SyncGatewayBinding;
use App\Models\Device;
use App\Models\DeviceLocation;
use App\Models\GatewayDeviceBinding;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class DeviceLocationMembership
{
    public function assign(Device $device, ?string $locationId): void
    {
        $actor = auth('web')->user();
        abort_unless($actor?->has_login && $actor->canManageDevices(), 403);
        abort_unless(tenant()?->device_integration === DeviceIntegration::GATEWAY, 403);
        $device = Device::query()->findOrFail($device->getKey());
        abort_unless($locationId === null || Str::isUuid($locationId), 422);
        $location = $locationId === null ? null : DeviceLocation::query()->findOrFail($locationId);

        $central = DB::connection(config('tenancy.database.central_connection'));
        $binding = $central->transaction(function () use ($device, $location) {
            $binding = GatewayDeviceBinding::where('organisation_id', tenant('id'))
                ->where('device_id', $device->id)->where('serial', $device->serial_number)
                ->where('enabled', true)->lockForUpdate()->firstOrFail();

            if ($binding->device_location_id === $location?->id) {
                return null;
            }

            $binding->update([
                'device_location_id' => $location?->id,
                'location_cross_sync' => false,
                'version' => $binding->version + 1,
                'synced_at' => null,
                'last_error' => null,
            ]);

            return $binding;
        });

        if ($binding) {
            try {
                SyncGatewayBinding::dispatch($binding->id)->onConnection('gateway')->onQueue('device-commands');
            } catch (\Throwable $exception) {
                report($exception);
            }
        }
    }

    public function locationId(Device $device): ?string
    {
        return GatewayDeviceBinding::where('organisation_id', tenant('id'))
            ->where('device_id', $device->id)->where('serial', $device->serial_number)
            ->where('enabled', true)->value('device_location_id');
    }
}
