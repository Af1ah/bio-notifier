<?php

namespace App\Http\Controllers;

use App\Jobs\Gateway\ApplyGatewayReceipt;
use App\Models\GatewayBindingVersion;
use App\Models\GatewayConnection;
use App\Models\GatewayDeviceBinding;
use App\Models\GatewayIngressReceipt;
use App\Models\Organisation;
use App\Services\Devices\DeviceAccessSettings;
use App\Services\Devices\DeviceIntegration;
use Illuminate\Http\Request;

final class GatewayEventController extends Controller
{
    public function __invoke(Request $request)
    {
        // This is a service API: session/domain tenancy must never choose its database.
        if (tenancy()->initialized) {
            tenancy()->end();
        }
        $token = $request->bearerToken();
        $connection = null;
        if (is_string($token) && strlen($token) >= 32) {
            foreach (GatewayConnection::where('enabled', true)->limit(20)->get() as $candidate) {
                if (strlen($candidate->events_token) >= 32 && hash_equals($candidate->events_token, $token)) {
                    $connection = $candidate;
                }
            }
        }
        abort_unless($connection, 401);
        abort_if(strlen($request->getContent()) > 1048576, 413);
        $data = $request->validate([
            'id' => ['required', 'uuid'],
            'serial' => ['required', 'regex:/^[A-Za-z0-9_-]{1,64}$/'],
            'binding_version' => ['required', 'integer', 'min:1'],
            'kind' => ['required', 'in:attendance,users,biometrics,biometric_photos,heartbeat,device_info,command_result,access_groups,access_periods'],
            'source_ip' => ['nullable', 'ip'],
            'received_at' => ['required', 'date'],
            'frappe_managed' => ['exclude_unless:kind,attendance', 'sometimes', 'boolean'],
            'punches' => ['required_if:kind,attendance', 'array', 'min:1', 'max:1000'],
            'punches.*' => ['array:pin,at,status,verify,work_code'],
            'punches.*.pin' => ['required', 'string', 'max:64'],
            'punches.*.at' => ['required', 'date_format:Y-m-d\TH:i:sP'],
            'punches.*.status' => ['required', 'integer', 'between:0,255'],
            'punches.*.verify' => ['required', 'integer', 'between:0,255'],
            'punches.*.work_code' => ['nullable', 'integer', 'between:0,255'],
            'access_records' => ['required_if:kind,access_groups,access_periods', 'array', 'min:1', 'max:1000'],
            'access_records.*' => ['array:number,Verify,ValidHoliday,TZ,SunStart,SunEnd,MonStart,MonEnd,TuesStart,TuesEnd,WedStart,WedEnd,ThursStart,ThursEnd,FriStart,FriEnd,SatStart,SatEnd'],
            'access_records.*.*' => ['required', 'string', 'max:64'],
            'users' => ['exclude_unless:kind,users', 'present', 'array', 'max:1000'],
            'users.*' => ['array:pin,name,card,access'],
            'users.*.pin' => ['required', 'string', 'max:64'],
            'users.*.name' => ['nullable', 'string', 'max:255'],
            'users.*.card' => ['nullable', 'string', 'max:64'],
            'users.*.access' => ['sometimes', 'array:Expires,StartDatetime,EndDatetime,VaildCount,ValidCount,Grp,TZ'],
            'users.*.access.*' => ['present', 'string', 'max:64'],
            'biometrics' => ['exclude_unless:kind,biometrics', 'present', 'array', 'min:1', 'max:100'],
            'biometrics.*' => ['array:pin,type,slot,size,valid,tmp,bio_type,index,major_ver,minor_ver,format,duress,representation'],
            'biometrics.*.pin' => ['required', 'string', 'max:64'],
            'biometrics.*.type' => ['required', 'in:finger,face'],
            'biometrics.*.slot' => ['required', 'string', 'max:4'],
            'biometrics.*.size' => ['nullable', 'string', 'max:32'],
            'biometrics.*.valid' => ['nullable', 'string', 'max:32'],
            'biometrics.*.duress' => ['nullable', 'string', 'in:0,1'],
            'biometrics.*.representation' => ['nullable', 'string', 'in:legacy_fp,legacy_face,unified'],
            'biometrics.*.bio_type' => ['nullable', 'string', 'max:4'],
            'biometrics.*.index' => ['nullable', 'string', 'max:4'],
            'biometrics.*.major_ver' => ['nullable', 'string', 'max:32'],
            'biometrics.*.minor_ver' => ['nullable', 'string', 'max:32'],
            'biometrics.*.format' => ['nullable', 'string', 'max:4'],
            'biometrics.*.tmp' => ['required', 'string', 'max:1048576'],
            'photos' => ['exclude_unless:kind,biometric_photos', 'present', 'array', 'min:1', 'max:10'],
            'photos.*' => ['array:pin,content'],
            'photos.*.pin' => ['required', 'string', 'max:64'],
            'photos.*.content' => ['required', 'string', 'max:1048576'],
            'command_id' => ['required_if:kind,command_result', 'uuid'],
            'error_code' => ['exclude_unless:kind,command_result', 'nullable', 'string', 'max:64'],
            'return_code' => ['exclude_unless:kind,command_result', 'nullable', 'integer'],
            'command_state' => ['required_if:kind,command_result', 'in:delivered,awaiting_data,acknowledged,failed,expired,outcome_unknown,cancelled'],
            'device_info' => ['exclude_unless:kind,device_info', 'required', 'array:firmware_version,model,platform,device_type,push_version,serial,user_count,fp_count,att_log_count,max_user_count,max_fp_count,max_att_log_count,face_count,max_face_count,ip_address,mac_address,work_code,lock_count,fp_algorithm_version,face_algorithm_version'],
            'device_info.*' => ['string', 'max:255'],
        ]);
        if (in_array($data['kind'], ['access_groups', 'access_periods'], true)) {
            foreach ($data['access_records'] as $record) {
                DeviceAccessSettings::parameters($data['kind'] === 'access_groups' ? 'set_access_group' : 'set_access_period', $record);
            }
        }
        $hash = hash('sha256', $request->getContent());
        $receipt = $connection->getConnection()->transaction(function () use ($connection, $data, $hash) {
            GatewayConnection::whereKey($connection->id)->lockForUpdate()->firstOrFail();
            $existing = GatewayIngressReceipt::find($data['id']);
            if ($existing) {
                abort_unless($existing->gateway_connection_id === $connection->id && hash_equals($existing->payload_hash, $hash), 409);

                return $existing;
            }
            $binding = GatewayDeviceBinding::where('serial', $data['serial'])->lockForUpdate()->first();
            abort_unless($binding && $binding->enabled && $binding->gateway_connection_id === $connection->id, 422);
            $version = GatewayBindingVersion::where('binding_id', $binding->id)->where('version', $data['binding_version'])->whereNotNull('activated_at')->first();
            abort_unless($version && $version->organisation_id === $binding->organisation_id && $version->device_id === $binding->device_id && $version->gateway_connection_id === $connection->id, 422);
            $organisation = Organisation::find($binding->organisation_id);
            abort_unless($organisation && $organisation->device_integration === DeviceIntegration::GATEWAY, 422);
            abort_if(GatewayIngressReceipt::whereNotIn('state', ['applied'])->count() >= config('device_gateway.max_pending_receipts'), 503);

            return GatewayIngressReceipt::create([
                'id' => $data['id'], 'gateway_connection_id' => $connection->id,
                'binding_id' => $binding->id, 'organisation_id' => $binding->organisation_id,
                'device_id' => $binding->device_id, 'binding_version' => $version->version,
                'kind' => $data['kind'], 'payload_hash' => $hash, 'payload' => $data, 'state' => 'pending',
            ]);
        });
        // The receipt is the outbox; failure to wake a worker must not lose acceptance.
        try {
            ApplyGatewayReceipt::dispatch($receipt->id)->onConnection('gateway')->onQueue('device-ingest');
        } catch (\Throwable $e) {
            report($e);
        }

        return response()->json(['accepted' => true, 'id' => $receipt->id], 202);
    }
}
