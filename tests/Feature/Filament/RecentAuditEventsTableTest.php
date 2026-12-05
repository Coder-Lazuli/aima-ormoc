<?php

use App\Filament\Widgets\RecentAuditEventsTable;
use App\Models\Audit;
use App\Models\AuditActionType;
use App\Models\User;
use Database\Seeders\AuditActionTypeSeeder;
use Illuminate\Support\Facades\Auth;
use Livewire\Livewire;

beforeEach(function (): void {

    (new AuditActionTypeSeeder)->run();
});
it('shows the five latest audit events to an app admin', function (): void {
    // withAppAdmin() is load-bearing: Audit::visibleTo() resolves an app admin
    // through app_admin_accounts, so a plain user sees nothing at all.
    $admin = User::factory()->withAppAdmin()->create(['profile_id' => null]);
    Auth::login($admin);

    $action = AuditActionType::query()->where('code', 'FACILITY_CREATED')->firstOrFail();

    $records = collect(range(1, 12))
        ->map(fn (int $i): Audit => Audit::create([
            'action_id' => $action->id,
            'description' => "Event {$i}",
            'created_at' => now()->subMinutes($i),
        ]));

    Livewire::test(RecentAuditEventsTable::class)
        ->assertCanSeeTableRecords($records->take(5))
        ->assertCanNotSeeTableRecords($records->skip(5));
});

it('is empty for authenticated users without facility or admin access', function (): void {
    $viewer = User::factory()->create(['profile_id' => null]);
    Auth::login($viewer);

    $action = AuditActionType::query()->where('code', 'FACILITY_CREATED')->firstOrFail();

    Audit::create(['action_id' => $action->id, 'description' => 'Hidden event', 'created_at' => now()]);

    Livewire::test(RecentAuditEventsTable::class)
        ->assertCanNotSeeTableRecords([1]);
});
