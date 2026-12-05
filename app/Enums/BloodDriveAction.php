<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasIcon;
use Filament\Support\Contracts\HasLabel;
use Filament\Support\Icons\Heroicon;

/**
 * R5.3 - every action recorded on `blood_drive_timeline`.
 *
 * These twelve values are the migration's own enum column, so the PHP enum and the
 * schema cannot drift without a failing insert rather than a silent gap.
 *
 * Two rules split the set in two, and R5.3 states them separately, so they are
 * two predicates rather than one:
 *
 * - **TAC9** - `partner_bsf_id` is written on five actions: `BSF_INVITED`,
 *   `INVITATION_CANCELLED` (the host taking an invitation back; drafted) and the
 *   three partner responses.
 * - **TAC10** - a partner facility sees only its own three responses, so
 *   `BSF_INVITED` names a partner while staying the host's row.
 */
enum BloodDriveAction: string implements HasColor, HasIcon, HasLabel
{
    case Created = 'CREATED';
    case Postponed = 'POSTPONED';
    case VenueChanged = 'VENUE_CHANGED';
    case OrgPartnersUpdated = 'ORG_PARTNERS_UPDATED';
    case BannerChanged = 'BANNER_CHANGED';
    case BsfInvited = 'BSF_INVITED';
    case InvitationCancelled = 'INVITATION_CANCELLED';
    case InvitedBsfAccepted = 'INVITED_BSF_ACCEPTED';
    case InvitedBsfDeclined = 'INVITED_BSF_DECLINED';
    case InvitedBsfWithdrawn = 'INVITED_BSF_WITHDRAWN';
    case Cancelled = 'CANCELLED';
    case CancellationReverted = 'CANCELLATION_REVERTED';

    public function getLabel(): string
    {
        return match ($this) {
            self::Created => 'Drive created',
            self::Postponed => 'Drive postponed',
            self::VenueChanged => 'Venue changed',
            self::OrgPartnersUpdated => 'Organization partners updated',
            self::BannerChanged => 'Cover photo changed',
            self::BsfInvited => 'Partner facility invited',
            self::InvitationCancelled => 'Invitation cancelled',
            self::InvitedBsfAccepted => 'Invitation accepted',
            self::InvitedBsfDeclined => 'Invitation declined',
            self::InvitedBsfWithdrawn => 'Partnership withdrawn',
            self::Cancelled => 'Drive cancelled',
            self::CancellationReverted => 'Cancellation reverted',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Created, self::Postponed, self::VenueChanged, self::OrgPartnersUpdated, self::BannerChanged => 'primary',
            self::BsfInvited, self::InvitedBsfAccepted => 'info',
            self::InvitedBsfDeclined, self::InvitedBsfWithdrawn, self::Cancelled => 'danger',
            self::InvitationCancelled => 'warning',
            self::CancellationReverted => 'warning',
        };
    }

    public function getIcon(): Heroicon
    {
        return match ($this) {
            self::Created => Heroicon::OutlinedCalendar,
            self::Postponed => Heroicon::OutlinedClock,
            self::VenueChanged => Heroicon::OutlinedMapPin,
            self::OrgPartnersUpdated => Heroicon::OutlinedBuildingOffice2,
            self::BannerChanged => Heroicon::OutlinedPhoto,
            self::BsfInvited => Heroicon::OutlinedEnvelope,
            self::InvitationCancelled => Heroicon::OutlinedEnvelopeOpen,
            self::InvitedBsfAccepted => Heroicon::OutlinedCheckCircle,
            self::InvitedBsfDeclined, self::InvitedBsfWithdrawn => Heroicon::OutlinedNoSymbol,
            self::Cancelled => Heroicon::OutlinedXCircle,
            self::CancellationReverted => Heroicon::OutlinedArrowUturnLeft,
        };
    }

    /**
     * R5.3-TAC9: `partner_bsf_id` is set on exactly these four actions - the
     * invite and the three ways of answering it - because each is the only
     * point at which a specific partner facility is the subject of the row.
     *
     * Distinct from {@see isPartnerResponse()}: `BSF_INVITED` names the partner
     * but was recorded by the *host*, so it carries the column while staying out
     * of the partner's own visible set. The two rules are separate in the
     * requirement and are kept separate here so neither can be applied by
     * reaching for the other.
     */
    public function carriesPartnerBsf(): bool
    {
        return $this === self::BsfInvited
            || $this === self::InvitationCancelled
            || $this->isPartnerResponse();
    }

    /**
     * R5.3-TAC10: the three actions the *partner's* own administrator records.
     * A partner facility sees only these rows naming it - never the host's
     * management of the drive, and never another partner's answers.
     */
    public function isPartnerResponse(): bool
    {
        return in_array($this, [
            self::InvitedBsfAccepted,
            self::InvitedBsfDeclined,
            self::InvitedBsfWithdrawn,
        ], true);
    }
}
