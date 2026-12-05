<?php

namespace Tests;

use Database\Seeders\AuditActionTypeSeeder;
use Database\Seeders\NotificationTypeSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    /**
     * Audit action types and notification types are lookup data the migrations
     * create the table for but do not populate. Almost every Feature test
     * writes an audit row or a notification, so they are seeded once for the
     * whole suite rather than re-seeded in dozens of files.
     *
     * Both seeders are idempotent, so a test that runs one itself is harmless.
     * This runs inside the per-test transaction, so nothing leaks between
     * tests.
     */
    protected function setUp(): void
    {
        parent::setUp();

        (new AuditActionTypeSeeder)->run();
        (new NotificationTypeSeeder)->run();

        $this->registerFacilityTenancyScopes();
    }

    /**
     * A real request boots the facility panel, which puts Filament's tenancy scope on the model of every
     * tenant-scoped resource. Livewire tests never boot it, so without this they see every facility's rows
     * while the browser sees one's own (B37). The scope only acts while the facility panel is current and
     * has a tenant, so other panels' tests are not affected.
     */
    private function registerFacilityTenancyScopes(): void
    {
        $panel = Filament::getPanel('facility');

        foreach ($panel->getResources() as $resource) {
            $resource::registerTenancyModelGlobalScope($panel);
        }
    }
}
