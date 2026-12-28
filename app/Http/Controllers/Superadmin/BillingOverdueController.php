<?php

namespace App\Http\Controllers\Superadmin;

use App\Enums\SubscriptionState;
use App\Exceptions\BillingRuleException;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Subscription;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * Accounts in grace or billing suspension, with what they owe (spec 036,
 * FR-027). A cross-account report with no model to wrap, so a plain array,
 * paged like the accounts-by-balance report.
 *
 * Amounts in different currencies are never added together: sorting by total
 * needs one currency, named by filter[currency].
 */
class BillingOverdueController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate([
            'filter.state' => ['sometimes', Rule::in([SubscriptionState::GRACE->value, SubscriptionState::BILLING_SUSPENDED->value])],
            'filter.currency' => ['sometimes', 'string', 'size:3'],
            'sort' => ['sometimes', Rule::in(['oldest_due_at', '-total'])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $currency = isset($data['filter']['currency']) ? strtoupper($data['filter']['currency']) : null;
        $sort = $data['sort'] ?? 'oldest_due_at';

        if ($sort === '-total' && ! $currency) {
            throw new BillingRuleException(__('Sorting by total needs filter[currency]: totals in different currencies cannot be compared.'), 422, 'currency_required');
        }

        $states = isset($data['filter']['state']) ? [$data['filter']['state']] : [SubscriptionState::GRACE->value, SubscriptionState::BILLING_SUSPENDED->value];
        $overdue = fn (): Builder => Order::query()->overdue()->whereColumn('orders.subscription_id', 'subscriptions.id');

        $page = Subscription::query()
            ->whereIn('subscriptions.state', $states)
            ->when($currency, fn (Builder $q) => $q->whereExists($overdue()->where('orders.currency', $currency)->selectRaw('1')))
            ->select('subscriptions.*')
            ->selectSub($overdue()->selectRaw('min(orders.due_at)'), 'oldest_due_at')
            ->when($currency, fn (Builder $q) => $q->selectSub($overdue()->where('orders.currency', $currency)->selectRaw('coalesce(sum(orders.total_minor), 0)'), 'currency_total'))
            ->when(
                $sort === '-total',
                fn (Builder $q) => $q->orderByDesc('currency_total'),
                fn (Builder $q) => $q->orderByRaw('oldest_due_at asc nulls last'),
            )
            ->orderBy('subscriptions.id')
            ->with('account:id,name,suspended_at')
            ->paginate($data['per_page'] ?? 25);

        // One query for the page, in the same shape as Subscription::overdueSummary().
        $totals = Order::query()
            ->whereIn('orders.subscription_id', collect($page->items())->pluck('id'))
            ->overdue()
            ->overdueTotals()
            ->addSelect('orders.subscription_id')
            ->groupBy('orders.subscription_id')
            ->toBase()
            ->get()
            ->groupBy('subscription_id');

        return apiResponse(__('Overdue accounts fetched successfully.'), 200, [
            'data' => collect($page->items())->map(fn (Subscription $subscription) => [
                'account_id' => $subscription->hotel_group_id,
                'account_name' => $subscription->account?->name,
                'state' => $subscription->state->value,
                'overdue' => Order::formatOverdueTotals($totals->get($subscription->id, [])),
                'oldest_due_at' => $subscription->oldest_due_at ? Carbon::parse($subscription->oldest_due_at)->toIso8601String() : null,
                'grace_ends_at' => $subscription->grace_ends_at?->toIso8601String(),
                'billing_suspended_at' => $subscription->billing_suspended_at?->toIso8601String(),
                'billing_suspension_ends_at' => $subscription->billing_suspension_ends_at?->toIso8601String(),
                'manually_suspended' => $subscription->account?->suspended_at !== null,
            ])->all(),
            'meta' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }
}
