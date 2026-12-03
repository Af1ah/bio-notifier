<?php

namespace Tests\Feature;

use App\Filament\Tenant\Resources\DeviceResource\Actions\MatrixMaintenanceAction;
use App\Models\Device;
use App\Models\DeviceCommand;
use App\Models\User;
use App\Services\Attendance\DeviceCommandBuilder;
use App\Services\Attendance\MatrixDeviceService;
use App\Services\Attendance\MatrixMaintenance;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class MatrixMaintenanceTest extends TestCase
{
    private function device(string $vendor = 'matrix'): Device
    {
        return new Device(['vendor' => $vendor, 'ip_address' => '192.0.2.10', 'port' => 80, 'username' => 'admin', 'password' => 'secret']);
    }

    public function test_documented_commands_send_exact_parameters_once(): void
    {
        foreach (['clearAlarm' => ['action' => 'clearalarm', 'format' => 'xml'],
            'deleteAllCredentials' => ['action' => 'deletecredential', 'format' => 'xml', 'type' => '0'],
            'resetSystemConfiguration' => ['action' => 'systemdefault', 'format' => 'xml']] as $method => $expected) {
            Http::fake(['*' => Http::response('<COSEC_API><Response-Code>0</Response-Code></COSEC_API>')]);
            $result = app(MatrixDeviceService::class)->maintenance($this->device(), $method);
            $this->assertTrue($result['success']);
            Http::assertSent(function ($request) use ($expected): bool {
                parse_str(parse_url($request->url(), PHP_URL_QUERY), $parameters);

                return parse_url($request->url(), PHP_URL_PATH) === '/device.cgi/command' && $parameters === $expected;
            });
            Http::assertSentCount(1);
        }
    }

    public function test_device_rejection_and_missing_acknowledgement_do_not_report_success(): void
    {
        Http::fakeSequence()->push('<COSEC_API><Response-Code> 16 </Response-Code></COSEC_API>')
            ->push('<COSEC_API></COSEC_API>')->push('login page');
        $service = app(MatrixDeviceService::class);
        $result = $service->maintenance($this->device(), 'resetSystemConfiguration');
        $this->assertFalse($result['success']);
        $this->assertSame(16, $result['code']);
        foreach (['deleteAllCredentials', 'resetSystemConfiguration'] as $method) {
            $result = $service->maintenance($this->device(), $method);
            $this->assertFalse($result['success']);
            $this->assertTrue($result['outcome_unknown']);
        }
    }

    public function test_transport_failure_is_uncertain_and_is_not_retried(): void
    {
        Http::fake(['*' => Http::failedConnection()]);
        $result = app(MatrixDeviceService::class)->maintenance($this->device(), 'resetSystemConfiguration');
        $this->assertFalse($result['success']);
        $this->assertTrue($result['outcome_unknown']);
    }

    public function test_only_matrix_administrators_can_access_maintenance(): void
    {
        $user = (new User)->forceFill(['id' => 42, 'privilege' => 14, 'role' => 'admin']);
        $this->actingAs($user);
        $action = MatrixMaintenanceAction::make()->record($this->device());
        $this->assertTrue($action->isVisible());
        $this->assertTrue($action->isAuthorized());
        $this->assertCount(3, MatrixMaintenance::options());
        $action->record($this->device('zkteco'));
        $this->assertFalse($action->isVisible());
        $this->assertFalse($action->isAuthorized());
        $user->forceFill(['privilege' => 1, 'role' => 'user']);
        $action->record($this->device());
        $this->assertFalse($action->isVisible());
        $this->assertFalse($action->isAuthorized());
        $this->assertSame([], MatrixMaintenance::options());
    }

    public function test_builder_rejects_non_admin_before_creating_a_command(): void
    {
        $this->actingAs((new User)->forceFill(['id' => 42, 'privilege' => 1, 'role' => 'user']));
        Http::fake();
        foreach (array_keys(MatrixMaintenance::COMMANDS) as $method) {
            try {
                app(DeviceCommandBuilder::class)->$method($this->device());
                $this->fail('An unauthorized maintenance command was accepted.');
            } catch (HttpException $e) {
                $this->assertSame(403, $e->getStatusCode());
            }
        }
        Http::assertNothingSent();
    }

    public function test_uncertain_maintenance_cannot_be_retried_on_either_connection_mode(): void
    {
        foreach (['sent', 'failed'] as $status) {
            $command = new DeviceCommand([
                'command_content' => 'MATRIX SYSTEM_DEFAULT', 'status' => $status, 'outcome_unknown' => true,
            ]);
            try {
                $command->retry();
                $this->fail('An uncertain destructive command was allowed to retry.');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('Check device state', $e->getMessage());
            }
        }
    }
}
