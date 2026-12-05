<?php

use App\Models\Profile;
use App\Models\User;

it('ships a valid default picture with its license notice (R1.1)', function (): void {
    $svg = public_path('images/avatars/default.svg');

    expect(is_file($svg))->toBeTrue()
        ->and(simplexml_load_file($svg))->not->toBeFalse()
        ->and(is_file(public_path('images/avatars/LICENSE.txt')))->toBeTrue()
        ->and(file_get_contents(public_path('images/avatars/LICENSE.txt')))->toContain('Apache License');
});

it('uses the same default picture for everyone without a stored photo, whatever the sex (R1.1)', function (): void {
    $male = Profile::factory()->create(['sex' => 'MALE', 'profile_img' => null]);
    $female = Profile::factory()->create(['sex' => 'FEMALE', 'profile_img' => null]);

    expect($male->avatar_url)->toEndWith('/images/avatars/default.svg')
        ->and($female->avatar_url)->toBe($male->avatar_url)
        ->and(Profile::defaultAvatarUrl())->toBe($male->avatar_url);
});

it('treats a blank stored photo as none (R1.1)', function (): void {
    expect(Profile::factory()->create(['profile_img' => ''])->avatar_url)->toEndWith('/images/avatars/default.svg');
});

it('prefers the stored photo over the default (R1.1)', function (): void {
    $profile = Profile::factory()->create(['sex' => 'FEMALE', 'profile_img' => 'profiles/maria.jpg']);

    expect($profile->avatar_url)->toEndWith('/storage/profiles/maria.jpg')
        ->and($profile->avatar_url)->not->toContain('default.svg');
});

it('shows the profile picture as the panel user avatar (R1.1)', function (): void {
    $user = User::factory()->create();
    $user->profile->update(['profile_img' => null]);

    expect($user->fresh()->getFilamentAvatarUrl())->toEndWith('/images/avatars/default.svg');
});
