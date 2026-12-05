<?php

use App\Actions\BlockProfileAction;
use App\Models\FormDraft;
use App\Services\Drafts\FormDrafts;
use Illuminate\Support\Facades\DB;
use Tests\Support\DonationAttemptTestSupport as T;

/*
| R8.4 (drafted, B183) — the unfinished entry of a multi-step create form: kept for the person, at the facility, on the form,
| only for the fields the form lists, encrypted, for seven days, and gone once it is submitted, discarded or past them.
*/

beforeEach(function (): void {
    $this->drafts = app(FormDrafts::class);
    $this->user = T::user(T::profile('Draft', 'Dana'));
});

it('keeps only the fields the form lists, so what is typed about someone else is never stored (R8.4)', function (): void {
    $this->drafts->save($this->user, 'bsf:1', 'create-batch', ['kind' => 'paper', 'units' => ['u1'], 'patient_name' => 'MARIA SANTOS CRUZ', 'notes' => 'private'], ['kind', 'units']);

    expect($this->drafts->find($this->user, 'bsf:1', 'create-batch')->data)->toBe(['kind' => 'paper', 'units' => ['u1']]);
});

it('stores the entry encrypted (R8.4)', function (): void {
    $this->drafts->save($this->user, 'bsf:1', 'create-batch', ['request_id' => 'REQ-VISIBLE-123'], ['request_id']);

    expect(DB::table('form_drafts')->value('data'))->not->toContain('REQ-VISIBLE-123');
});

it('keeps one draft per person, facility and form, replaced at each Next (R8.4)', function (): void {
    $other = T::user(T::profile('Other', 'Omar'));

    $this->drafts->save($this->user, 'bsf:1', 'create-batch', ['kind' => 'facility'], ['kind']);
    $this->drafts->save($this->user, 'bsf:1', 'create-batch', ['kind' => 'request'], ['kind']);
    $this->drafts->save($this->user, 'bsf:2', 'create-batch', ['kind' => 'paper'], ['kind']);
    $this->drafts->save($other, 'bsf:1', 'create-batch', ['kind' => 'paper'], ['kind']);

    expect(FormDraft::query()->count())->toBe(3)
        ->and($this->drafts->find($this->user, 'bsf:1', 'create-batch')->data['kind'])->toBe('request')
        ->and($this->drafts->find($this->user, 'bsf:2', 'create-batch')->data['kind'])->toBe('paper')
        ->and($this->drafts->find($other, 'bsf:2', 'create-batch'))->toBeNull();
});

it('deletes a draft that is past seven days when it is met, and the prune command deletes the rest (R8.4)', function (): void {
    $this->drafts->save($this->user, 'bsf:1', 'create-batch', ['kind' => 'facility'], ['kind']);
    $this->drafts->save($this->user, 'bsf:2', 'create-batch', ['kind' => 'facility'], ['kind']);

    $this->travel(FormDrafts::DAYS - 1)->days();
    expect($this->drafts->find($this->user, 'bsf:1', 'create-batch'))->not->toBeNull();

    $this->travel(2)->days();

    expect($this->drafts->find($this->user, 'bsf:1', 'create-batch'))->toBeNull()
        ->and(FormDraft::query()->count())->toBe(1);

    $this->artisan('form-drafts:prune')->assertSuccessful();

    expect(FormDraft::query()->count())->toBe(0);
});

it('keeps no draft of an entry with nothing in it, and clears the earlier one (R8.4)', function (): void {
    $this->drafts->save($this->user, 'bsf:1', 'create-batch', ['units' => ['u1']], ['units']);
    $this->drafts->save($this->user, 'bsf:1', 'create-batch', ['units' => []], ['units']);

    expect(FormDraft::query()->count())->toBe(0);
});

it('deletes a person\'s drafts, at every facility, when their profile is blocked (R8.4, R2.11)', function (): void {
    $this->drafts->save($this->user, 'bsf:1', 'create-batch', ['kind' => 'facility'], ['kind']);
    $this->drafts->save($this->user, 'bsf:2', 'record-donation-attempt', ['source' => 'facility'], ['source']);
    $other = T::user(T::profile('Other', 'Omar'));
    $this->drafts->save($other, 'bsf:1', 'create-batch', ['kind' => 'facility'], ['kind']);

    app(BlockProfileAction::class)->handle($this->user->profile);

    expect(FormDraft::query()->where('user_id', $this->user->getKey())->count())->toBe(0)
        ->and(FormDraft::query()->where('user_id', $other->getKey())->count())->toBe(1);
});
