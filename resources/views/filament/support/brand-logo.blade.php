<div class="flex min-w-0 flex-col items-start">
    <img src="{{ asset('brand/logo-'.$theme.'.svg') }}" width="160" height="40" alt="BioNotifier">
    @if (filled($company))
        <span class="max-w-40 truncate text-xs font-medium text-gray-600 dark:text-gray-300" title="{{ $company }}">{{ $company }}</span>
    @endif
</div>
