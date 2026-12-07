<?php

namespace App\Filament\Tenant\Resources\DeviceLocations;

use App\Filament\Tenant\Resources\DeviceLocations\Pages\ManageDeviceLocations;
use App\Models\Device;
use App\Models\DeviceLocation;
use App\Models\DeviceRosterEntry;
use App\Models\GatewayDeviceBinding;
use App\Services\Devices\DeviceIntegration;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;

class DeviceLocationResource extends Resource
{
    protected static ?string $model = DeviceLocation::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-map-pin';

    protected static string|\UnitEnum|null $navigationGroup = 'Device Management';

    public static function canViewAny(): bool
    {
        $user = auth('web')->user();

        return tenant()?->device_integration === DeviceIntegration::GATEWAY
            && $user?->has_login && $user->canManageDevices();
    }

    public static function canCreate(): bool
    {
        return self::canViewAny();
    }

    public static function canEdit(Model $record): bool
    {
        return self::canViewAny();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->required()->maxLength(255),
            Select::make('branch_id')->relationship('branch', 'name')->searchable()->exists('branches', 'id'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('name')->searchable()->sortable(),
            TextColumn::make('branch.name')->placeholder('No branch'),
        ])->recordActions([
            Action::make('employees')->label('Employees')->slideOver()
                ->authorize(fn (): bool => self::canViewAny())
                ->modalSubmitAction(false)->modalCancelActionLabel('Close')
                ->modalContent(fn (DeviceLocation $record): View => self::roster($record)),
            EditAction::make(),
        ])->defaultSort('name');
    }

    private static function roster(DeviceLocation $location): View
    {
        abort_unless(self::canViewAny(), 403);
        $bindings = GatewayDeviceBinding::where('organisation_id', tenant('id'))
            ->where('device_location_id', $location->id)->where('enabled', true)->get()->keyBy('device_id');
        $devices = Device::whereKey($bindings->keys()->all())->get()
            ->filter(fn (Device $device): bool => $bindings[$device->id]->serial === $device->serial_number)
            ->keyBy('id');
        $rows = DeviceRosterEntry::whereIn('device_id', $devices->keys()->all())
            ->orderBy('name')->orderBy('id')->limit(101)->get(['id', 'device_id', 'name', 'pin']);

        return view('filament.tenant.device-locations.roster', compact('bindings', 'devices', 'rows'));
    }

    public static function getPages(): array
    {
        return ['index' => ManageDeviceLocations::route('/')];
    }
}
