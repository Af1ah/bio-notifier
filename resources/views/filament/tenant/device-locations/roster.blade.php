<div class="space-y-3">
    @if ($devices->isNotEmpty())
        <ul class="space-y-1 text-sm">
            @foreach ($devices as $device)
                <li>{{ $device->name }} · {{ $bindings[$device->id]->synced_at ? 'Location synced' : 'Location sync pending' }}</li>
            @endforeach
        </ul>
    @endif
    <p class="text-sm text-gray-500 dark:text-gray-400">Users reported by terminals assigned to this location.</p>
    @forelse ($rows->take(100) as $row)
        <div class="flex justify-between gap-4 border-b border-gray-200 py-2 text-sm dark:border-gray-700">
            <span>{{ $row->name ?: $row->pin }}</span>
            <span>{{ $devices[$row->device_id]->name }}</span>
        </div>
    @empty
        <p class="text-sm">No users have been reported by these devices.</p>
    @endforelse
    @if ($rows->count() > 100)
        <p class="text-sm">Showing the first 100 terminal user records.</p>
    @endif
</div>
