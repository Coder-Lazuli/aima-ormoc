<?php

use App\Enums\BloodUnitAction;
use Illuminate\Support\Facades\Schema;

/*
| R4.2.2/R4.2.4 lineage. The domain tests build `blood_units` from the
| hand-rolled schema in Tests\Support\DonationAttemptTestSupport, so a column
| renamed in only one of the two places stays green there and breaks against
| the real table. These assertions run on the migrated schema.
*/

it('has a nullable external DIN and product code, unique as a pair, on the real migrated table', function (): void {
    // R4.2.9: the unit's own pre-existing external identifier. Nullable because
    // it is never required, and unique because two units must never claim the
    // same outside number.
    //
    // Asserted as the three traits that carry behaviour, rather than as a
    // type string: the suite runs on SQLite, which reports `varchar` where
    // MySQL reports `varchar(64)`, so a literal type comparison would only
    // ever pass on one driver. The declared length lives in the migration,
    // which is the authority for it.
    foreach (['external_din', 'external_product_code'] as $name) {
        $column = collect(Schema::getColumns('blood_units'))->firstWhere('name', $name);

        expect($column)->not->toBeNull()
            ->and($column['nullable'])->toBeTrue();
    }

    $indexes = collect(Schema::getIndexes('blood_units'))
        ->filter(fn (array $index): bool => $index['columns'] === ['external_din', 'external_product_code']);

    expect($indexes)->not->toBeEmpty()
        ->and($indexes->first()['unique'])->toBeTrue();
});

it('has an action enum the migrated blood_unit_timeline column can actually store', function (): void {
    // R4.2. Every BloodUnitAction must be a value of blood_unit_timeline.action.
    //
    // The suite cannot catch a violation of this on its own, and that is the
    // whole reason for asserting it here. MySQL stores the column as a native
    // ENUM and rejects an unlisted value. SQLite *would* compile the same column
    // to `varchar check ("action" in (...))` - but migration
    // 0002_01_01_000038_add_deferred_foreign_keys adds this table's foreign keys
    // via Schema::table, and on SQLite that rebuilds the table, dropping the
    // CHECK. So the constraint is gone by the time tests run, and a write of an
    // unknown action passes cleanly in CI and throws in production. ISSUED_UNRETURNED
    // sat in the enum for exactly that reason.
    //
    // Read from the migration rather than from Schema::getColumns(), which
    // reports `varchar` on SQLite and so cannot recover the allowed values on
    // either driver - the migration is the authority for what was declared.
    $migration = file_get_contents(
        database_path('migrations/0002_01_01_000030_create_blood_unit_timeline_table.php')
    );

    preg_match("/enum\('action',\s*\[(.*?)\]/s", $migration, $matches);

    $declared = collect(explode(',', $matches[1]))
        ->map(fn (string $value): string => trim($value, " \t\n\r'\""))
        ->filter()
        ->all();

    $actions = array_map(fn (BloodUnitAction $action): string => $action->value, BloodUnitAction::cases());

    // Both directions: an action the column cannot store throws on write in
    // production, and a declared value nothing maps to is dead schema the enum
    // has drifted from.
    expect(array_diff($actions, $declared))->toBeEmpty('BloodUnitAction cases absent from the migrated action enum')
        ->and(array_diff($declared, $actions))->toBeEmpty('migrated action enum values with no BloodUnitAction case');
});
