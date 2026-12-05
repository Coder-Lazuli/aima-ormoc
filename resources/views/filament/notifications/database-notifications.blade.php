{{-- A copy of filament/notifications' database-notifications view, with changes marked "Added" (a link in the footer, the close button hidden). Compare it with the vendor file when Filament is upgraded. --}}
@php
    use Filament\Notifications\View\NotificationsIconAlias;
    use Filament\Support\Enums\Alignment;
    use Filament\Support\Icons\Heroicon;
    use Filament\Support\View\ComponentAttributeBag as FilamentComponentAttributeBag;
    use Filament\Support\View\Components\BadgeComponent;
    use Illuminate\Contracts\Pagination\Paginator;

    $notifications = $this->getNotifications();
    $unreadNotificationsCount = $this->getUnreadNotificationsCount();
    $hasNotifications = $notifications->count();
    $isPaginated = $notifications instanceof Paginator && $notifications->hasPages();
    $pollingInterval = $this->getPollingInterval();
    $allNotificationsUrl = $this->getAllNotificationsUrl();
@endphp

<div class="fi-no-database">
    {{-- Added: a notice is deleted with a Delete button beside Mark read, so the close X is hidden. The style is inside the root: a Livewire view has one root element, and anything before it would take the component's place. --}}
    <style>
        .fi-no-database-deletable .fi-no-notification-close-btn { display: none; }
        .fi-no-database-all { width: 100%; text-align: center; }
    </style>

    {{-- The focus trap autofocuses the modal window itself when the slide-over opens, since the first tabbable element is the `Mark all as read` header action, which `Enter` would otherwise immediately (and irreversibly) trigger. The window must carry the `autofocus` attribute because the focus trap resolves it once, when the modal first initializes, and the window is always rendered. --}}
    <x-filament::modal
        :alignment="$hasNotifications ? null : Alignment::Center"
        aria-labelledby="database-notifications.heading"
        close-button
        :description="$hasNotifications ? null : __('filament-notifications::database.modal.empty.description')"
        :extra-modal-window-attribute-bag="
            new FilamentComponentAttributeBag([
                'autofocus' => true,
                'tabindex' => '-1',
                // Added: the modal is teleported to the body, so the marker sits on its window.
                'class' => 'fi-no-database-deletable',
            ])
        "
        :heading="$hasNotifications ? null : __('filament-notifications::database.modal.empty.heading')"
        :icon="$hasNotifications ? null : Heroicon::OutlinedBellSlash"
        :icon-alias="
            $hasNotifications
            ? null
            : NotificationsIconAlias::DATABASE_MODAL_EMPTY_STATE
        "
        :icon-color="$hasNotifications ? null : 'gray'"
        id="database-notifications"
        slide-over
        :sticky-header="$hasNotifications"
        :sticky-footer="$hasNotifications && filled($allNotificationsUrl)"
        teleport="body"
        width="md"
        class="fi-no-database"
        :attributes="
            new FilamentComponentAttributeBag([
                'wire:poll.' . $pollingInterval => $pollingInterval ? '' : false,
            ])
        "
    >
        @if ($trigger = $this->getTrigger())
            <x-slot name="trigger">
                {{ $trigger->with(['unreadNotificationsCount' => $unreadNotificationsCount]) }}
            </x-slot>
        @endif

        @if ($hasNotifications)
            <x-slot name="header">
                <div>
                    <h2
                        id="database-notifications.heading"
                        class="fi-modal-heading"
                    >
                        {{ __('filament-notifications::database.modal.heading') }}

                        @if ($unreadNotificationsCount)
                            <span
                                {{
                                    (new FilamentComponentAttributeBag)->color(BadgeComponent::class, 'primary')->class([
                                        'fi-badge fi-size-xs',
                                    ])
                                }}
                            >
                                {{ $unreadNotificationsCount }}
                            </span>
                        @endif
                    </h2>

                    <div class="fi-ac">
                        @if ($unreadNotificationsCount && $this->markAllNotificationsAsReadAction?->isVisible())
                            {{ $this->markAllNotificationsAsReadAction }}
                        @endif

                        @if ($this->clearNotificationsAction?->isVisible())
                            {{ $this->clearNotificationsAction }}
                        @endif
                    </div>
                </div>
            </x-slot>

            <div
                aria-label="{{ __('filament-notifications::database.modal.heading') }}"
                role="list"
                class="fi-no-notifications"
            >
                @foreach ($notifications as $notification)
                    <div
                        role="listitem"
                        wire:key="{{ $notification->getKey() }}.database-notifications.ctn"
                        @class([
                            'fi-no-notification-read-ctn' => ! $notification->unread(),
                            'fi-no-notification-unread-ctn' => $notification->unread(),
                        ])
                    >
                        @if ($notification->unread())
                            <span class="fi-sr-only">
                                {{ __('filament-notifications::database.modal.unread_label') }}
                            </span>
                        @endif

                        {{-- Added (R6.1, B169): clicking the notice marks it read and goes to what it is about; its own buttons keep their meaning. The slide-over is teleported, so the click is wired here rather than on the page. --}}
                        @php($destination = $this->destinationLabel($notification))
                        <div
                            wire:key="{{ $notification->getKey() }}.database-notifications.open"
                            @class(['cursor-pointer' => $destination !== null])
                            x-on:click="if (! $event.target.closest('button, a')) $wire.openNotification(@js((string) $notification->getKey()))"
                        >
                            {{ $this->getNotification($notification)->inline() }}
                        </div>
                    </div>
                @endforeach
            </div>

            @if ($broadcastChannel = $this->getBroadcastChannel())
                @script
                    <script>
                        window.addEventListener('EchoLoaded', () => {
                            window.Echo.private(@js($broadcastChannel)).listen(
                                '.database-notifications.sent',
                                () => {
                                    setTimeout(
                                        () => $wire.call('$refresh'),
                                        500,
                                    )
                                },
                            )
                        })

                        if (window.Echo) {
                            window.dispatchEvent(new CustomEvent('EchoLoaded'))
                        }
                    </script>
                @endscript
            @endif

            @if ($isPaginated || $allNotificationsUrl)
                <x-slot name="footer">
                    {{-- Added: the facility and admin panels have no Notifications item in the sidebar, and the donor panel has no other way to its page; it is reached from here. --}}
                    @if ($allNotificationsUrl)
                        <div class="fi-no-database-all">
                            {{-- Closes the slide-over first: with in-app navigation it would otherwise stay open over the page it led to. --}}
                            <x-filament::link :href="$allNotificationsUrl" x-on:click="$dispatch('close-modal', { id: 'database-notifications' })">
                                {{ __('See all notifications') }}
                            </x-filament::link>
                        </div>
                    @endif

                    @if ($isPaginated)
                        <x-filament::pagination :paginator="$notifications" />
                    @endif
                </x-slot>
            @endif
        @endif
    </x-filament::modal>
</div>
