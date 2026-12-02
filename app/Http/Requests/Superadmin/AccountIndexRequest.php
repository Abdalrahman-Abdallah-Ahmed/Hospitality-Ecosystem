<?php

namespace App\Http\Requests\Superadmin;

use App\Enums\SubscriptionState;
use App\Http\Requests\Generic\GenericIndexRequest;
use App\Http\Requests\Superadmin\Concerns\FiltersBySuspension;
use App\Models\HotelGroup;
use Illuminate\Validation\Rule;

class AccountIndexRequest extends GenericIndexRequest
{
    use FiltersBySuspension {
        rules as suspensionRules;
        filterColumns as suspensionFilterColumns;
    }

    /**
     * An account is a HotelGroup, so the name can't be inferred from the
     * controller.
     */
    protected function modelClass(): string
    {
        return HotelGroup::class;
    }

    /**
     * An allowlist, because filtering or sorting on a hidden column would
     * reveal its values.
     *
     * @return array<int, string>
     */
    public function availableColumns(): array
    {
        return ['id', 'name', 'slug', 'country_code', 'default_currency', 'default_timezone', 'created_at', 'updated_at'];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            ...$this->suspensionRules(),
            // Subscription filters (spec 034, FR-031).
            'filter.subscription_state' => ['nullable', Rule::enum(SubscriptionState::class)],
            'filter.plan_id' => ['nullable', 'uuid'],
        ];
    }

    /** @return array<int, string> */
    protected function filterColumns(): array
    {
        return [...$this->suspensionFilterColumns(), 'subscription_state', 'plan_id'];
    }
}
