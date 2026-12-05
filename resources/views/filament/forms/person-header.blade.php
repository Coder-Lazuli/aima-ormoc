{{-- `person` is filled by the browser the moment someone is picked, from the option that was
     clicked, so the header is right before the server has answered. The server's own version
     is what shows otherwise, and carries the same name and picture. --}}
<div
    x-data="{ person: null }"
    x-on:person-picked.window="person = $event.detail"
    x-on:wizard-profile-rejected.window="person = null"
>
    <div x-show="! person" class="flex items-center gap-4">
        <img src="{{ $avatar }}" alt="" width="56" height="56" class="flex-none rounded-full">

        <p class="m-0 text-sm font-medium">Input the contact of {{ $name }}.</p>
    </div>

    <div x-show="person" x-cloak class="flex items-center gap-4">
        <img x-bind:src="person?.avatar" alt="" width="56" height="56" class="flex-none rounded-full">

        <p class="m-0 text-sm font-medium">Input the contact of <span x-text="person?.name"></span>.</p>
    </div>
</div>
