@props(['blood', 'needed', 'progress', 'url', 'requester', 'emergency' => false])

<a href="{{ $url }}" wire:navigate.hover
    class="group w-full flex items-center gap-4 rounded-xl border border-gray-200 bg-gray-50 py-3 px-4 hover:bg-black/10 hover:shadow-sm  dark:border-white/10 dark:bg-white/5 dark:hover:bg-white/10">
    <span class="flex min-w-0 flex-1 flex-col gap-1 break-words">
        <span class="text-lg font-semibold text-gray-950 dark:text-white">{{ $blood }} blood requested</span>
        <span class="text-sm font-medium text-gray-900 dark:text-white">{{ $needed }}</span>
        @if ($emergency)
            <span class="text-sm font-medium text-danger-700 dark:text-danger-400">Marked as emergency by the requesting facility</span>
        @endif
        <span class="text-sm text-gray-700 dark:text-gray-200">Requested by {{ $requester }}</span>
        <span class="text-sm text-gray-500 dark:text-gray-400">{{ $progress }}</span>
        <span class="text-sm font-medium text-primary-700 underline dark:text-primary-400">View request and how to help</span>
    </span>
    <span class="inline-flex shrink-0 text-gray-400 group-hover:translate-x-0.5 dark:text-gray-500">
        <x-filament::icon :icon="\Filament\Support\Icons\Heroicon::OutlinedChevronRight" class="h-5 w-5" />
    </span>
</a>
