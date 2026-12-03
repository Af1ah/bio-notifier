<?php

namespace App\Services\Integrations;

use App\Models\AttendanceLog;
use App\Models\GatewayConnection;
use App\Models\GatewayDeviceBinding;
use App\Services\Devices\DeviceIntegration;
use App\Services\Devices\Gateway\GatewayClient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class GatewayFrappe
{
    public static function enabled(): bool
    {
        return tenant()?->device_integration === DeviceIntegration::GATEWAY
            && in_array((string) tenant('id'), config('device_gateway.frappe_organisations', []), true);
    }

    public function importHistory(string $from, string $to): ?array
    {
        Validator::make(compact('from', 'to'), [
            'from' => 'required|date_format:Y-m-d',
            'to' => 'required|date_format:Y-m-d|after_or_equal:from',
        ])->validate();
        $key = 'frappe-gateway-history:'.tenant('id').':'.$from.':'.$to;

        return Cache::lock($key.':lock', 20)->get(function () use ($key, $from, $to) {
            $logs = AttendanceLog::query()->whereBetween('punched_at', [$from.' 00:00:00', $to.' 23:59:59.999999'])
                ->where('id', '>', (int) Cache::get($key, 0))
                ->whereNotExists(fn ($query) => $query->from('frappe_checkin_deliveries as legacy')
                    ->whereColumn('legacy.attendance_log_id', 'attendance_logs.id')
                    ->where(fn ($delivery) => $delivery->whereNotNull('sent_at')->orWhereNotNull('retry_at')))
                ->orderBy('id')->limit(251)->get();
            $page = $logs->take(250);
            $queued = 0;
            if ($page->isNotEmpty()) {
                $punches = $page->map(function (AttendanceLog $log) {
                    $payload = FrappeCheckins::payload($log);
                    $payload['timestamp'] = substr($payload['timestamp'], 0, 19);

                    return $payload;
                })->all();
                $queued = $this->call('POST', '/history', ['punches' => $punches])['queued'];
            }

            $more = $logs->count() > 250;
            if ($more) {
                Cache::put($key, $page->last()->id, now()->addDay());
            } else {
                Cache::forget($key);
            }

            return compact('queued', 'more');
        }) ?: null;
    }

    public function call(string $method, string $action = '', array $data = []): array
    {
        abort_unless(self::enabled(), 403);
        $connections = GatewayDeviceBinding::query()->where('organisation_id', tenant('id'))
            ->where('enabled', true)->whereNotNull('synced_at')->distinct()->pluck('gateway_connection_id');
        $connection = $connections->count() === 1 ? GatewayConnection::find($connections->first()) : null;
        if (! $connection) {
            throw ValidationException::withMessages(['data.hostname' => __('organisation-settings.frappe_gateway_unavailable')]);
        }

        return app(GatewayClient::class)->call($connection, $method, '/v1/frappe/'.rawurlencode((string) tenant('id')).$action, $data);
    }
}
