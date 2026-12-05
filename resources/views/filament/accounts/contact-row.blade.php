@php
    use Filament\Support\Icons\Heroicon;

    $contact = $getRecord();
    $isVerified = $contact->verified_at !== null;
@endphp

<div data-contact-row
    class="flex min-w-0 flex-wrap items-center gap-3 rounded-xl border border-gray-200 bg-gray-50/70 px-4 py-3 dark:border-white/10 dark:bg-white/5">
    <div class="min-w-0 flex-1 basis-32">
        {{ $getChildSchema() }}
    </div>

    <x-filament::badge :color="$isVerified ? 'success' : 'warning'" :icon="$isVerified ? Heroicon::OutlinedCheckCircle : Heroicon::OutlinedClock">
        {{ $isVerified ? 'Verified' : 'Unverified' }}
    </x-filament::badge>

    {{ $getChildSchema('actions') }}
</div>
