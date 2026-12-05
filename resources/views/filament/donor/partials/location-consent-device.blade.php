<div
    wire:key="donor-location-consent-device"
    x-data="donorLocationConsent({ wire: $wire })"
    x-on:donor-location-requested.window="request($event.detail.consentId)"
    x-on:donor-location-withdrawn.window="cancel()"
    x-on:livewire:navigating.window="cancel()"
>
    <p role="status" x-cloak x-show="message" x-text="message"></p>
    @error('position') <p role="alert">{{ $message }}</p> @enderror
    @error('position.latitude') <p role="alert">{{ $message }}</p> @enderror
    @error('position.longitude') <p role="alert">{{ $message }}</p> @enderror
</div>
