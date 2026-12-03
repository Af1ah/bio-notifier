<?php

namespace App\Services\Attendance;

use App\Models\Device;

class MatrixMaintenance
{
    public const COMMANDS = [
        'clearAlarm' => ['label' => 'Clear Alarm', 'action' => 'clearalarm', 'content' => 'MATRIX CLEAR_ALARM', 'description' => 'Clear the active alarm on this device.'],
        'deleteAllCredentials' => ['label' => 'Delete All Biometric Credentials', 'action' => 'deletecredential', 'content' => 'MATRIX DELETE_ALL_CREDENTIALS', 'description' => 'Delete biometric credentials for every user on this device. Users will need to enroll their biometrics again.'],
        'resetSystemConfiguration' => ['label' => 'Reset All Device Configuration', 'action' => 'systemdefault', 'content' => 'MATRIX SYSTEM_DEFAULT', 'description' => 'Restore all device configuration to defaults. Connection settings may change and the device may become unreachable. This is a configuration reset; the manual does not specify a user or event-log wipe.'],
    ];

    public static function isAdmin(): bool
    {
        return auth()->check() && ((int) auth()->user()->privilege === 14 || auth()->user()->role === 'admin');
    }

    public static function options(): array
    {
        return self::isAdmin() ? array_map(fn (array $command): string => __($command['label']), self::COMMANDS) : [];
    }

    public static function deviceOptions(): array
    {
        return array_merge([
            'unlockDoor' => 'Unlock Door (Pulse / Release Lock)',
            'lockDoor' => 'Lock Door',
            'normalizeDoor' => 'Set Door to Normal State',
            'syncTime' => 'Sync Time',
            'info' => 'Get Device Info',
            'checkConnection' => 'Check Connection',
            'queryAllUsers' => 'Pull All Users (Counts)',
        ], self::options());
    }

    public static function requiresConfirmation(?string $method): bool
    {
        return in_array($method, ['deleteAllCredentials', 'resetSystemConfiguration'], true);
    }

    public static function authorize(Device $device): void
    {
        abort_unless($device->vendor === 'matrix' && self::isAdmin(), 403);
    }
}
