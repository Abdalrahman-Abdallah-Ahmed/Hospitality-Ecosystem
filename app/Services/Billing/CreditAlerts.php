<?php

namespace App\Services\Billing;

use App\Enums\UserRole;
use App\Models\CreditAlert;
use App\Models\CreditBalance;
use App\Models\Hotel;
use App\Models\User;
use App\Notifications\CreditThresholdNotification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/**
 * The 80 % and 100 % credit notices (spec 035, FR-024). Called by
 * CreditLedger inside its lock, after every write that moves the balance.
 *
 * "Once per threshold per period" is a unique row in credit_alerts, so two
 * debits crossing a threshold together still send one notice. A grant that
 * lifts the account back above a threshold moves `alert_arm` on, so the next
 * crossing is told again. A new period has a new key, so both are armed again.
 */
class CreditAlerts
{
    public function __construct(private readonly CreditBalances $balances) {}

    public function afterSpend(CreditBalance $balance): void
    {
        if ($balance->period_key === null) {
            return;
        }

        $sent = $this->sent($balance);
        $left = $this->left($balance);

        if (! in_array(100, $sent, true) && $left <= 0) {
            $this->send($balance, 100, $left);
        }

        // The period's debits are summed only while the 80 % notice is due.
        if (! in_array(80, $sent, true) && $this->pastEightyPercent($balance, $left)) {
            $this->send($balance, 80, $left);
        }
    }

    /** Only re-arms: notices are sent when credits are spent or expire. */
    public function afterGrant(CreditBalance $balance): void
    {
        if ($balance->period_key === null) {
            return;
        }

        $sent = $this->sent($balance);
        $left = $this->left($balance);
        $lifted = (in_array(100, $sent, true) && $left > 0)
            || (in_array(80, $sent, true) && ! $this->pastEightyPercent($balance, $left));

        if ($lifted) {
            $balance->forceFill(['alert_arm' => $balance->alert_arm + 1])->save();
        }
    }

    /** @return list<int> the thresholds already told for this period and arm */
    private function sent(CreditBalance $balance): array
    {
        return CreditAlert::query()
            ->where('hotel_group_id', $balance->hotel_group_id)
            ->where('period_key', $balance->period_key)
            ->where('arm', $balance->alert_arm)
            ->pluck('threshold')
            ->all();
    }

    /**
     * What the period had is what it used plus what is left, so grants and
     * expiries in the period move it without being tracked separately. With
     * nothing available there is no 80 % to speak of; only 0 applies.
     */
    private function pastEightyPercent(CreditBalance $balance, int $left): bool
    {
        $used = $this->balances->usedInPeriod($balance);
        $available = $used + $left;

        return $available > 0 && $used * 100 >= 80 * $available;
    }

    /**
     * What the account can spend now, as the AI entry point sees it: grants
     * past their expiry are left out even before the expiry job stamps them.
     */
    private function left(CreditBalance $balance): int
    {
        return $this->balances->available($balance->hotel_group_id);
    }

    private function send(CreditBalance $balance, int $threshold, int $left): void
    {
        $inserted = DB::table('credit_alerts')->insertOrIgnore([
            'id' => (string) Str::uuid(),
            'hotel_group_id' => $balance->hotel_group_id,
            'period_key' => $balance->period_key,
            'threshold' => $threshold,
            'arm' => $balance->alert_arm,
            'sent_at' => now(),
        ]);

        if ($inserted === 0) {
            return;
        }

        $notification = new CreditThresholdNotification($threshold, $left, $balance->hotel_group_id);
        $recipients = $this->recipients($balance->hotel_group_id);

        DB::afterCommit(fn () => Notification::send($recipients, $notification));
    }

    /**
     * The account owner and every admin of its hotels (clarification 2026-12-02).
     *
     * @return Collection<int, User>
     */
    private function recipients(string $accountId): Collection
    {
        $hotelIds = Hotel::query()->where('hotel_group_id', $accountId)->pluck('id')->all();

        return User::query()
            ->where('role', UserRole::ADMIN)
            ->where(fn (Builder $q) => $q
                ->attachedToHotel($hotelIds)
                // The owner of an account with no hotel yet.
                ->orWhere(fn (Builder $owner) => $owner->where('hotel_group_id', $accountId)->whereNotNull('group_role')))
            ->get();
    }
}
