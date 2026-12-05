<?php

use App\Enums\BsfKind;
use App\Enums\BsfStatus;
use App\Filament\Resources\BloodServiceFacilities\Decommissioned\BsfDecommissionedResource;
use App\Filament\Resources\BloodServiceFacilities\Unverified\UnverifiedFacilityResource;
use App\Filament\Resources\BloodServiceFacilities\Verified\BsfVerifiedResource;
use App\Filament\Resources\Users\Accounts\AccountResource;
use App\Http\Controllers\Admin\SearchController;
use App\Http\Middleware\VerifyDeviceTrust;
use App\Models\AppAdminAccount;
use App\Models\BsfContact;
use App\Models\Contact;
use App\Models\DonorAccount;
use App\Models\Profile;
use App\Models\User;
use App\Services\Search\AdminUniversalSearch;
use Database\Seeders\AuditActionTypeSeeder;
use Filament\Facades\Filament;
use Filament\Http\Middleware\Authenticate;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\BloodUnitFixtures as T;

/*
| R8.3 (B168, step 3, drafted) — the app administrator's header search: the people who hold an account and the facilities, each by what
| the Accounts and facility lists let an administrator reach. A donor is found by name only; a person with staff or administrator
| access also by their contacts. The audit log is not searched. Nothing is audited.
*/

beforeEach(function (): void {
    T::seedReferenceData();
    (new AuditActionTypeSeeder)->run();

    $this->adminUser = T::user(T::profile('Head', 'Admin'));
    $adminId = (string) Str::uuid();
    AppAdminAccount::create(['id' => $adminId, 'user_id' => $this->adminUser->id, 'created_by' => $adminId, 'updated_by' => $adminId]);

    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->actingAs($this->adminUser);
});

/** What the administrator's search finds for what was typed, as group key => the results of it. */
function adminSearched(string $typed): array
{
    return collect(app(AdminUniversalSearch::class)->search($typed, Filament::auth()->user()))
        ->mapWithKeys(fn ($group): array => [$group->key => $group->results])
        ->all();
}

function adminSearchTitles(string $typed, string $group): array
{
    return collect(adminSearched($typed)[$group] ?? [])->map->title->all();
}

function adminPerson(string $last, string $first, ?string $contact = null, ?string $access = 'donor'): User
{
    $user = T::user(T::profile($last, $first));

    match ($access) {
        'donor' => DonorAccount::factory()->create(['user_id' => $user->id]),
        'staff' => T::staff($user, T::facility('Home Bank '.$last), 'STAFF'),
        default => null,
    };

    if ($contact !== null) {
        Contact::factory()->phoneNumber()->claimedBy($user->id)->create(['contact' => $contact]);
    }

    return $user;
}

it('finds nothing for fewer than three characters, and takes a wildcard as a character (R8.3)', function (): void {
    adminPerson('Santos', 'Maria');
    T::facility('Ormoc Blood Bank');

    expect(adminSearched('sa'))->toBe([])
        ->and(adminSearched('%%%'))->toBe([])
        ->and(adminSearched('_____'))->toBe([]);
});

it('finds a person who holds an account by the start of a word of their name, naming their accesses (R8.3, R1.18)', function (): void {
    adminPerson('Santos', 'Maria Elena');
    adminPerson('Reyes', 'Juan');

    $found = adminSearched('elena');

    expect(collect($found['people'])->map->title->all())->toBe(['MARIA ELENA SANTOS'])
        ->and($found['people'][0]->subtitle)->toBe('Donor')
        ->and($found['people'][0]->url)->toBe(AccountResource::getUrl('view', ['record' => Profile::query()->where('last_name', 'SANTOS')->sole()]))
        ->and(adminSearchTitles('lena', 'people'))->toBe([]);
});

it('finds a person with staff or administrator access by a contact, however a number is written, and a donor by name only (R8.3, R1.18)', function (): void {
    adminPerson('Tan', 'Gus', '+639175550199', 'staff');
    adminPerson('Lim', 'Dora', '+639175550123', 'donor');

    $found = adminSearched('0917 555 0199');

    expect(collect($found['people'])->map->title->all())->toBe(['GUS TAN'])
        ->and($found['people'][0]->subtitle)->toContain('BSF Staff')->toContain('+639175550199')
        ->and(adminSearched('0917 555 0123'))->not->toHaveKey('people')
        ->and(adminSearchTitles('dora', 'people'))->toBe(['DORA LIM']);
});

it('finds a facility by name or public contact, a decommissioned one, and an unverified one, each opening its own page (R8.3, R3.1, R3.7)', function (): void {
    $maasin = T::facility('Maasin Blood Bank');
    BsfContact::factory()->create(['bsf_verified_id' => $maasin->id, 'contact' => '+639171234567', 'kind' => 'PHONE_NUMBER']);
    $suspended = T::facility('Maasin Annex Station', BsfKind::BloodStation);
    $suspended->update(['status' => BsfStatus::Suspended->value]);
    $gone = T::facility('Maasin Old Bank');
    $gone->update(['status' => BsfStatus::Decommissioned->value]);
    $outreach = T::unverifiedFacility('Maasin Outreach');

    $found = collect(adminSearched('maasin')['facilities'])->mapWithKeys(fn ($result): array => [$result->title => $result]);

    expect($found->keys()->sort()->values()->all())->toBe(['Maasin Annex Station', 'Maasin Blood Bank', 'Maasin Old Bank', 'Maasin Outreach'])
        ->and($found['Maasin Blood Bank']->url)->toBe(BsfVerifiedResource::getUrl('view', ['record' => $maasin]))
        ->and($found['Maasin Annex Station']->subtitle)->toContain('Suspended')
        ->and($found['Maasin Old Bank']->url)->toBe(BsfDecommissionedResource::getUrl('view', ['record' => $gone]))
        ->and($found['Maasin Outreach']->url)->toBe(UnverifiedFacilityResource::getUrl('edit', ['record' => $outreach]));

    $byContact = adminSearched('0917 123 4567');

    expect(collect($byContact['facilities'])->map->title->all())->toBe(['Maasin Blood Bank'])
        ->and($byContact['facilities'][0]->subtitle)->toContain('+639171234567');
});

it('does not search the audit log (R8.3, R7.3)', function (): void {
    adminPerson('Santos', 'Maria');

    expect(array_keys(adminSearched('maria')))->toBe(['people']);
});

it('answers the header with the groups it found, never caches them, and is for an app administrator only (R8.3)', function (): void {
    adminPerson('Santos', 'Maria');

    $ask = fn (array $input) => app(SearchController::class)(Request::create('/admin/search', 'POST', $input), app(AdminUniversalSearch::class));

    $response = $ask(['q' => 'maria']);

    expect($response->getData(true)['groups'][0])->toMatchArray(['key' => 'people', 'label' => 'People'])
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and(fn () => $ask(['q' => '']))->toThrow(ValidationException::class);

    // Someone who is not an app administrator is refused, however they reached the route.
    $staffUser = adminPerson('Plain', 'Pat', null, 'staff');
    $this->actingAs($staffUser);

    expect(fn () => $ask(['q' => 'maria']))->toThrow(HttpException::class);
});

it('is reached only through the panel\'s authentication and device trust, and is rate limited (R8.3)', function (): void {
    $route = app('router')->getRoutes()->getByName('filament.admin.search');
    $middleware = $route->gatherMiddleware();

    expect($route->methods())->toContain('POST')
        ->and($middleware)->toContain(Authenticate::class)
        ->and($middleware)->toContain(VerifyDeviceTrust::class)
        ->and($middleware)->toContain('throttle:120,1');
});

it('draws the search box in the header for an app administrator, asking the admin Search route, and for no one else (R8.3)', function (): void {
    $html = view('filament.hooks.admin-search-bar')->render();

    expect($html)->toContain('universalSearch')
        // The address is written into the page as script text, with its slashes escaped.
        ->and($html)->toContain(str_replace('/', '\/', route('filament.admin.search')));

    $this->actingAs(adminPerson('Plain', 'Pat', null, 'staff'));

    expect(trim(view('filament.hooks.admin-search-bar')->render()))->toBe('');
});
