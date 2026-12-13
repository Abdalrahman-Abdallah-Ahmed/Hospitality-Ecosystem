<?php

namespace Tests;

use App\Ai\Agents\AdvisorToolRouterAgent;
use App\Services\Billing\Gateway\Drivers\FakeGateway;
use App\Support\Ai\AiRun;
use App\Support\Imports\ReservationImportContext;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\ParallelTesting;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // TenantContext is process-static; without this, tenant scoping set by
        // one test's authenticated request would leak into the next test.
        TenantContext::reset();
        ReservationImportContext::reset();

        // So is the AI run in progress (SPEC-083): a test that throws inside
        // one must not leave the next test's writes attributed to it.
        AiRun::reset();

        // The fake payment gateway's queued outcomes are process-static too
        // (spec 036).
        FakeGateway::reset();

        // No test may reach a real service. With real keys in a local .env an
        // unfaked call succeeds (and costs money); on CI it fails with a 403.
        // Failing it everywhere keeps the two in step.
        Http::preventStrayRequests();

        // The Advisor's tool-group classifier runs before every Advisor turn
        // (spec 041). Unless a test fakes it, it answers "unsure", so the
        // Advisor gets every tool, as it did before tool groups.
        AdvisorToolRouterAgent::fake(fn () => ['groups' => [], 'confidence' => 'low']);
    }

    protected function refreshApplication()
    {
        parent::refreshApplication();

        // In a parallel run, Laravel checks the worker database before every
        // test and, if that check fails for any reason (even a slow
        // connection), drops it and creates an empty one. The worker still
        // believes it has migrated, so every later test on it fails with
        // "relation does not exist". Make the next refresh migrate again.
        ParallelTesting::setUpTestDatabase(function () {
            RefreshDatabaseState::$migrated = false;
        });
    }
}
