<?php

namespace App\Filament\Tenant\Resources\DeviceResource\Actions;

use App\Models\Device;
use App\Services\Attendance\DeviceCommandBuilder;
use App\Services\Attendance\MatrixMaintenance;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;

class MatrixMaintenanceAction
{
    public static function make(): Action
    {
        $allowed = fn (Device $record): bool => $record->vendor === 'matrix' && MatrixMaintenance::isAdmin();

        return Action::make('matrixMaintenance')
            ->label(__('Device Maintenance'))
            ->icon(Heroicon::OutlinedWrenchScrewdriver)
            ->color('danger')
            ->visible($allowed)
            ->authorize($allowed)
            ->schema([
                Select::make('command')
                    ->label(__('Command'))
                    ->options(fn () => MatrixMaintenance::options())
                    ->in(fn () => array_keys(MatrixMaintenance::options()))
                    ->required()
                    ->live()
                    ->afterStateUpdated(fn ($set) => $set('confirm', null))
                    ->helperText(fn ($get) => isset(MatrixMaintenance::COMMANDS[$get('command')]) ? __(MatrixMaintenance::COMMANDS[$get('command')]['description']) : null),
                TextInput::make('confirm')
                    ->label(__('Type CONFIRM to execute this command'))
                    ->visible(fn ($get) => MatrixMaintenance::requiresConfirmation($get('command')))
                    ->required()
                    ->in(['CONFIRM']),
            ])
            ->action(function (Device $record, array $data): void {
                MatrixMaintenance::authorize($record);
                abort_unless(isset(MatrixMaintenance::COMMANDS[$data['command']]), 422);
                if (MatrixMaintenance::requiresConfirmation($data['command'])) {
                    abort_unless(($data['confirm'] ?? null) === 'CONFIRM', 422);
                }
                $command = app(DeviceCommandBuilder::class)->{$data['command']}($record);
                Notification::make()
                    ->title(__($command->status === 'acknowledged' ? 'Device confirmed command' : 'Device command failed'))
                    ->body($command->response)
                    ->status($command->status === 'acknowledged' ? 'success' : 'danger')
                    ->persistent()
                    ->send();
            });
    }
}
