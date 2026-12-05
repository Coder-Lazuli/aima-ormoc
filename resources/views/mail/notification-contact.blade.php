<x-mail::message>
# {{ $heading }}

@if($notificationMessage)
{{ $notificationMessage }}

@endif
{{ $notificationType->description }}

@if($donorHomeUrl)
<x-mail::button :url="$donorHomeUrl">View donor home</x-mail::button>

@endif
Open Aima Ormoc to see the full notification.
</x-mail::message>
