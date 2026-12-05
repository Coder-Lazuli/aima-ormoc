<?php

namespace App\Services\Push;

/**
 * R6.1: what a push says. Always the same line and the notice's id, never the notice itself: the lock screen and the
 * push service (Google) see this, and a notice can name a blood type, a facility or a security event. The app opens
 * the notice by its id after the donor is signed in.
 *
 * A browser is also told which page to open (a path on this site, `webUrl`), since it has no app to decide.
 */
final class PushMessage implements \JsonSerializable
{
    public const TITLE = 'AIMA Ormoc';

    public const BODY = 'You have a new notification.';

    public function __construct(public readonly int $notificationId, public readonly ?string $webUrl = null) {}

    /** @return array{title: string, body: string, notification_id: int} */
    public function jsonSerialize(): array
    {
        return ['title' => self::TITLE, 'body' => self::BODY, 'notification_id' => $this->notificationId];
    }

    /** What a browser receives (encrypted for it on the way): the same line and id, and the path to open. */
    public function webPayload(): string
    {
        return json_encode([...$this->jsonSerialize(), 'url' => $this->webUrl ?? '/'], JSON_THROW_ON_ERROR);
    }
}
