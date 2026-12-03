<?php

namespace App\Filament\Tenant\Resources\DeviceResource\Pages;

use App\Filament\Tenant\Resources\DeviceResource;
use App\Models\Device;
use App\Services\Attendance\DeviceCommandBuilder;
use App\Services\Attendance\MatrixMaintenance;
use Filament\Actions;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;

class ListDevices extends ListRecords
{
    protected static string $resource = DeviceResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('runCommand')
                ->label('Run Command')
                ->icon('heroicon-o-command-line')
                ->color('primary')
                ->form([
                    Select::make('device_id')
                        ->label('Select Device')
                        ->options(function () {
                            return Device::all()->mapWithKeys(function ($d) {
                                return [$d->id => $d->name ?: $d->serial_number];
                            });
                        })
                        ->required()
                        ->live()
                        ->afterStateUpdated(function (callable $set) {
                            $set('command', null);
                            $set('confirm', null);
                        })
                        ->default(fn () => Device::count() === 1 ? Device::first()->id : null),
                    Select::make('command')
                        ->label('Select Command')
                        ->afterStateUpdated(fn (callable $set) => $set('confirm', null))
                        ->helperText(fn ($get) => isset(MatrixMaintenance::COMMANDS[$get('command')]) ? __(MatrixMaintenance::COMMANDS[$get('command')]['description']) : null)
                        ->in(fn ($get) => ($device = Device::find($get('device_id'))) && $device->vendor === 'matrix'
                            ? array_keys(MatrixMaintenance::deviceOptions())
                            : null)
                        ->live()
                        ->options(function (callable $get) {
                            $deviceId = $get('device_id');
                            $options = [
                                'unlockDoor' => 'Unlock Door (Pulse / Release Lock)',
                                'lockDoor' => 'Lock Door',
                                'normalizeDoor' => 'Set Door to Normal State',
                                'info' => 'Get Device Info',
                                'reboot' => 'Reboot Device',
                                'checkConnection' => 'Check Connection',
                                'syncTime' => 'Sync Time',
                                'queryAllUsers' => 'Pull All Users',
                                'queryAllFingerprints' => 'Pull All Fingerprints',
                                'queryAttendanceLogs' => 'Pull All Attendance Logs (Recovery)',
                                'clearAttendanceLogs' => 'CRITICAL: Clear Attendance Logs',
                                'clearUsers' => 'CRITICAL: Clear All Users',
                                'clearAllData' => 'CRITICAL: Clear All Data (Hard Reset)',
                            ];

                            if ($deviceId) {
                                $device = Device::find($deviceId);
                                if ($device && $device->vendor === 'hikvision') {
                                    return [
                                        'queryAllUsers' => 'Pull All Users',
                                        'reboot' => 'Reboot Device',
                                    ];
                                } elseif ($device && $device->vendor === 'matrix') {
                                    return MatrixMaintenance::deviceOptions();
                                }
                            }

                            return $options;
                        })
                        ->required(),
                    TextInput::make('confirm')
                        ->label("Type 'CONFIRM' to execute this command")

                        ->required()
                        ->rule(function () {
                            return function (string $attribute, $value, \Closure $fail) {
                                if ($value !== 'CONFIRM') {
                                    $fail("You must type 'CONFIRM' exactly (all caps) to execute this command.");
                                }
                            };
                        })
                        ->hidden(fn ($get) => ! in_array($get('command'), ['clearAttendanceLogs', 'clearUsers', 'clearAllData', 'reboot', 'deleteAllCredentials', 'resetSystemConfiguration'])),
                ])
                ->action(function (array $data) {
                    $device = Device::find($data['device_id']);
                    if (! $device) {
                        return;
                    }

                    if ($device->vendor === 'matrix') {
                        abort_unless(array_key_exists($data['command'], MatrixMaintenance::deviceOptions()), 403);
                    }

                    if (MatrixMaintenance::requiresConfirmation($data['command'])) {
                        MatrixMaintenance::authorize($device);
                        abort_unless(($data['confirm'] ?? null) === 'CONFIRM', 422, 'Type CONFIRM to execute this command.');
                    }

                    $builder = app(DeviceCommandBuilder::class);
                    $commandMethod = $data['command'];

                    if (method_exists($builder, $commandMethod)) {
                        $cmd = $builder->$commandMethod($device);

                        if ($device->vendor === 'matrix') {
                            if ($cmd->status === 'failed') {
                                Notification::make()
                                    ->title('Matrix Command Failed')
                                    ->body($cmd->response ?: "The '{$data['command']}' command failed on the Matrix device.")
                                    ->danger()
                                    ->persistent()
                                    ->send();
                            } else {
                                Notification::make()
                                    ->title('Matrix Command Executed')
                                    ->body($cmd->response ?: "The '{$data['command']}' command completed successfully.")
                                    ->success()
                                    ->send();
                            }
                        } else {
                            Notification::make()
                                ->title('Command Queued')
                                ->body("The '{$data['command']}' command will be executed on the next device poll.")
                                ->success()
                                ->send();
                        }
                    }
                }),
            Actions\CreateAction::make(),
        ];
    }
}
