<?php

namespace App\Http\Controllers\Superadmin;

use App\Http\Controllers\Controller;
use App\Http\Resources\Billing\CreditBalanceResource;
use App\Http\Resources\Superadmin\Billing\CreditEntryDetailResource;
use App\Models\CreditBalance;
use App\Models\CreditEntry;
use App\Models\HotelGroup;
use App\Services\Billing\CreditLedger;
use App\Services\Billing\CreditReconciliation;
use App\Services\Billing\CreditStatement;
use App\Support\Audit\EventLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * A super admin's view and corrections of one account's AI credits
 * (spec 035, US8). The route file's super_admin guard is the authorization.
 * Reports are plain arrays, like the other cross-account report endpoints.
 */
class AccountCreditController extends Controller
{
    public function show(HotelGroup $account, CreditStatement $statement): JsonResponse
    {
        return apiResponse(__('Credits fetched successfully.'), 200, CreditBalanceResource::make($statement->balance($account->id)));
    }

    /** The full ledger, with rates, meter events and actors. */
    public function entries(Request $request, HotelGroup $account): JsonResponse
    {
        $validated = $request->validate([
            'kind' => ['nullable', 'string'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $page = CreditEntry::query()
            ->where('hotel_group_id', $account->id)
            ->when($validated['kind'] ?? null, fn ($q, string $kind) => $q->where('kind', $kind))
            ->with(['hotel:id,name', 'grant'])
            ->orderByDesc('occurred_at')
            ->paginate($validated['per_page'] ?? 25);

        return apiResponse(__('Credit history fetched successfully.'), 200, CreditEntryDetailResource::collection($page));
    }

    /** Accounts by balance, lowest first: who is out of credits or close to it. */
    public function accounts(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'max_balance' => ['nullable', 'integer'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $page = CreditBalance::query()
            ->join('hotel_groups', 'hotel_groups.id', '=', 'credit_balances.hotel_group_id')
            ->leftJoin('subscriptions', 'subscriptions.hotel_group_id', '=', 'credit_balances.hotel_group_id')
            ->when(isset($validated['max_balance']), fn ($q) => $q->where('credit_balances.balance', '<=', (int) $validated['max_balance']))
            ->orderBy('credit_balances.balance')
            ->select(['credit_balances.hotel_group_id', 'credit_balances.balance', 'credit_balances.overdraft', 'hotel_groups.name', 'subscriptions.state'])
            ->paginate($validated['per_page'] ?? 25);

        return apiResponse(__('Accounts by credit balance fetched successfully.'), 200, [
            'data' => collect($page->items())->map(fn (CreditBalance $row) => [
                'account_id' => $row->hotel_group_id,
                'name' => $row->name,
                'subscription_state' => $row->state,
                'balance' => $row->balance,
                'overdraft' => $row->overdraft,
            ])->all(),
            'meta' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    /** Add or remove credits with a reason (FR-010). */
    public function adjust(Request $request, HotelGroup $account, CreditLedger $ledger, CreditStatement $statement): JsonResponse
    {
        $validated = $request->validate([
            'credits' => ['required', 'integer', 'not_in:0'],
            'reason' => ['required', 'string', 'max:500'],
            'expires_at' => ['nullable', 'date', 'after:today'],
        ]);

        if ((int) $validated['credits'] < 0 && isset($validated['expires_at'])) {
            abort(422, __('An expiry applies only to added credits.'));
        }

        $ledger->adjust(
            $account->id,
            (int) $validated['credits'],
            $validated['reason'],
            $request->user(),
            isset($validated['expires_at']) ? Carbon::parse($validated['expires_at'])->endOfDay() : null,
        );

        EventLogger::recordPlatform('billing.credits_adjusted', $account, context: [
            'credits' => (int) $validated['credits'],
            'reason' => $validated['reason'],
        ]);

        return apiResponse(__('Credits adjusted.'), 201, CreditBalanceResource::make($statement->balance($account->id)));
    }

    public function reconciliation(Request $request, HotelGroup $account, CreditReconciliation $reconciliation): JsonResponse
    {
        $validated = $request->validate([
            'from' => ['required', 'date'],
            'to' => ['required', 'date', 'after_or_equal:from'],
        ]);

        $from = Carbon::parse($validated['from'])->startOfDay();
        $to = Carbon::parse($validated['to'])->endOfDay();
        abort_if($from->diffInDays($to) > 92, 422, __('Reconcile at most 92 days at a time.'));

        return apiResponse(__('Credit reconciliation computed.'), 200, $reconciliation->for($account->id, $from, $to));
    }
}
