<?php

namespace App\Filament;

use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Support\Enums\Alignment;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Js;

final class ShareModalAction
{
    /** @param array{publicUrl: string, facebookUrl: string} $share */
    public static function forDrive(string $name, array $share, int $reference): Action
    {
        return self::make(
            $name,
            __('Share this drive'),
            __('Anyone with this link can view the blood drive schedule and venue without an account.'),
            [
                self::copyableField('publicUrl', __('Public drive link'), $share['publicUrl'], Heroicon::OutlinedLink, 'copyDriveLink', __('Copy link'), __('Link copied')),
                self::copyableField('driveReference', __('Drive reference'), (string) $reference, Heroicon::OutlinedHashtag, 'copyDriveReference', __('Copy reference'), __('Reference copied')),
            ],
            self::facebookAction('shareDriveOnFacebook', $share['facebookUrl']),
        );
    }

    public static function forRequest(
        string $name,
        string $publicUrl,
        string $reference,
        string $facebookUrl,
        ?string $whyNot,
        bool $showHandoff = true,
    ): Action {
        return self::make(
            $name,
            __('Share this request'),
            __('Give the designated contact this link through your usual communication channel. Anyone with the link can view aggregate progress without an account.'),
            $showHandoff ? [
                self::copyableField('public_progress_link', __('Public progress link'), $publicUrl, Heroicon::OutlinedLink, 'copyProgressLink', __('Copy link'), __('Link copied')),
                self::copyableField('handoff_reference', __('Request reference'), $reference, Heroicon::OutlinedHashtag, 'copyProgressReference', __('Copy reference'), __('Reference copied')),
            ] : [],
            self::facebookAction('shareToFacebook', $facebookUrl)->disabled($whyNot !== null)->tooltip($whyNot),
        );
    }

    /** @param list<TextInput> $fields */
    private static function make(string $name, string $heading, string $description, array $fields, Action $facebook): Action
    {
        return Action::make($name)
            ->label(__('Share'))
            ->icon(Heroicon::OutlinedShare)
            ->color('gray')
            ->modalHeading($heading)
            ->modalDescription($description)
            ->modalWidth(Width::Medium)
            ->modalAlignment(Alignment::Start)
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('Close'))
            ->modalFooterActionsAlignment(Alignment::End)
            ->modalFooterActions(fn (Action $action): array => [$action->getModalCancelAction(), $facebook])
            ->schema($fields);
    }

    private static function facebookAction(string $name, string $url): Action
    {
        return Action::make($name)
            ->label(__('Share to Facebook'))
            ->icon(Heroicon::OutlinedShare)
            ->color('primary')
            ->url($url, shouldOpenInNewTab: true)
            ->extraAttributes(['rel' => 'noopener noreferrer']);
    }

    private static function copyableField(
        string $name,
        string $label,
        string $value,
        Heroicon $icon,
        string $copyActionName,
        string $copyLabel,
        string $copiedMessage,
    ): TextInput {
        $valueJs = Js::from($value)->toHtml();
        $copiedJs = Js::from($copiedMessage)->toHtml();
        $failedTitleJs = Js::from(__('Could not copy'))->toHtml();
        $failedBodyJs = Js::from(__('Select the link or reference to copy it manually.'))->toHtml();

        return TextInput::make($name)
            ->label($label)
            ->default($value)
            ->prefixIcon($icon)
            ->readOnly()
            ->dehydrated(false)
            ->suffixAction(
                Action::make($copyActionName)
                    ->label($copyLabel)
                    ->icon(Heroicon::ClipboardDocument)
                    ->iconButton()
                    ->color('gray')
                    ->alpineClickHandler(<<<JS
                        (async () => {
                            try {
                                await navigator.clipboard.writeText({$valueJs});
                                new window.FilamentNotification().title({$copiedJs}).success().send();
                            } catch {
                                new window.FilamentNotification().title({$failedTitleJs}).body({$failedBodyJs}).warning().send();
                            }
                        })()
                        JS),
            );
    }
}
