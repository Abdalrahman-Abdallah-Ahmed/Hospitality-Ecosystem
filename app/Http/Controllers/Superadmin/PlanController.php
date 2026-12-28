<?php

namespace App\Http\Controllers\Superadmin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Billing\PlanIndexRequest;
use App\Http\Requests\Superadmin\Billing\PlanVersionRequest;
use App\Models\Plan;
use App\Models\PlanVersion;
use App\Models\Subscription;
use App\Services\Billing\PlanCatalogue;
use App\Support\RequestRules\GenericQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Plans and their versions (spec 034, US7). Editing a published version is
 * refused; a change is a new version. Subscribers keep the version they were
 * sold until migrated.
 */
class PlanController extends Controller
{
    public function __construct(private readonly PlanCatalogue $catalogue) {}

    public function index(PlanIndexRequest $request): JsonResponse
    {
        $query = Plan::query()->with('currentVersion')->orderBy('name');

        return apiResponse(__('Plans fetched successfully.'), 200, GenericQuery::apply($query, $request));
    }

    public function store(PlanVersionRequest $request): JsonResponse
    {
        $plan = $this->catalogue->createPlan($request->validated());

        return apiResponse(__('Plan created.'), 201, $this->detail($plan));
    }

    public function show(Plan $plan): JsonResponse
    {
        return apiResponse(__('Plan fetched successfully.'), 200, $this->detail($plan));
    }

    public function update(Request $request, Plan $plan): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:100'],
            'description' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'is_free_fallback' => ['sometimes', 'boolean'],
        ]);

        $plan->update(array_diff_key($data, ['is_free_fallback' => true]));

        if (array_key_exists('is_free_fallback', $data)) {
            $this->catalogue->setFreeFallback($plan, (bool) $data['is_free_fallback']);
        }

        return apiResponse(__('Plan updated.'), 200, $this->detail($plan));
    }

    public function storeVersion(PlanVersionRequest $request, Plan $plan): JsonResponse
    {
        $this->catalogue->createVersion($plan, $request->validated());

        return apiResponse(__('Plan version created.'), 201, $this->detail($plan));
    }

    public function updateVersion(PlanVersionRequest $request, Plan $plan, PlanVersion $version): JsonResponse
    {
        $this->belongs($plan, $version);
        $this->catalogue->updateDraftVersion($version, $request->validated());

        return apiResponse(__('Plan version updated.'), 200, $this->detail($plan));
    }

    public function publishVersion(Plan $plan, PlanVersion $version): JsonResponse
    {
        $this->belongs($plan, $version);
        $this->catalogue->publishVersion($version);

        return apiResponse(__('Plan version published.'), 200, $this->detail($plan));
    }

    public function retire(Plan $plan): JsonResponse
    {
        $this->catalogue->retire($plan);

        return apiResponse(__('Plan retired.'), 200, $this->detail($plan));
    }

    public function migrate(Request $request, Plan $plan, PlanVersion $version): JsonResponse
    {
        $this->belongs($plan, $version);
        $data = $request->validate(['to_version_id' => ['required', 'uuid', 'exists:plan_versions,id']]);

        $count = $this->catalogue->migrateSubscribers($version, PlanVersion::findOrFail($data['to_version_id']));

        return apiResponse(__('Subscribers will move at their next renewal.'), 200, ['count' => $count]);
    }

    private function belongs(Plan $plan, PlanVersion $version): void
    {
        abort_unless($version->plan_id === $plan->id, 404);
    }

    /** @return array<string, mixed> */
    private function detail(Plan $plan): array
    {
        $plan = Plan::withTrashed()->with(['versions' => fn ($versions) => $versions->orderBy('version')])->findOrFail($plan->id);
        $subscribers = Subscription::query()
            ->whereIn('plan_version_id', $plan->versions->modelKeys())
            ->selectRaw('plan_version_id, count(*) as aggregate')
            ->groupBy('plan_version_id')
            ->pluck('aggregate', 'plan_version_id');

        return [
            ...$plan->only(['id', 'code', 'name', 'description', 'current_version_id']),
            'status' => $plan->status->value,
            'is_free_fallback' => $plan->is_free_fallback,
            'versions' => $plan->versions->map(fn (PlanVersion $version) => [
                ...$version->only(['id', 'version', 'currency', 'included_credits', 'credit_rate_set_id', 'price_minor', 'ai_features', 'max_hotels', 'max_rooms_per_hotel']),
                'published_at' => $version->published_at?->toIso8601String(),
                'subscribers' => (int) ($subscribers[$version->id] ?? 0),
            ])->all(),
        ];
    }
}
