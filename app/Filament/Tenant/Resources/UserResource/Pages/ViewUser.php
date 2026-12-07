<?php

namespace App\Filament\Tenant\Resources\UserResource\Pages;

use App\Filament\Tenant\Actions\AssignShiftAction;
use App\Filament\Tenant\Actions\EndShiftAssignmentAction;
use App\Filament\Tenant\Resources\UserResource;
use Filament\Actions;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Contracts\Support\Htmlable;

class ViewUser extends ViewRecord
{
    protected static string $resource = UserResource::class;

    public string $profileTab = 'overview';

    public function getTitle(): string | Htmlable
    {
        return $this->getRecord()->name ?: 'Employee';
    }

    protected function getHeaderActions(): array
    {
        return [
            AssignShiftAction::make('user'),
            EndShiftAssignmentAction::make('user'),
            \App\Filament\Tenant\Actions\RefreshEbioPhotoAction::make(),
            Actions\EditAction::make(),
        ];
    }
}
