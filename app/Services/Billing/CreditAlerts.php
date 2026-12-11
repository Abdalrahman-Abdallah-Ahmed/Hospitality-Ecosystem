<?php

namespace App\Services\Billing;

use App\Models\CreditAlert;
use App\Models\CreditBalance;
use App\Models\HotelGroup;
use App\Notifications\CreditThresholdNotification;
use App\Support\Billing\AccountRecipients;
use App\Support\Settings\AccountSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/**
 * The credit notices (spec 035, FR-024): at each of the owner's alert levels
 * (spec 039, FR-048; 80 % when none is set) and at 100 %. Called by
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

        // The period's debits are summed once, and only while a level is still due.
        $due = array_diff($this->levels($balance), $sent);
        $used = $due === [] ? 0 : $this->balances->usedInPeriod($balance);

        foreach ($due as $level) {
            if ($this->pastPercent($used, $left, $level)) {
                $this->send($balance, $level, $left);
            }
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
            || $this->liftedBelowLevel($balance, $sent, $left);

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

    /** @param list<int> $sent */
    private function liftedBelowLevel(CreditBalance $balance, array $sent, int $left): bool
    {
        $told = array_intersect($this->levels($balance), $sent);

        if ($told === []) {
            return false;
        }

        $used = $this->balances->usedInPeriod($balance);

        return collect($told)->contains(fn (int $level) => ! $this->pastPercent($used, $left, $level));
    }

    /**
     * The owner's alert levels, below 100 (spec 039, FR-048).
     *
     * @return list<int>
     */
    private function levels(CreditBalance $balance): array
    {
        $account = HotelGroup::find($balance->hotel_group_id);
        $levels = $account ? AccountSettings::for($account)->get('credit_budget.alert_levels') : null;

        return $levels ? array_map('intval', $levels) : [80];
    }

    /**
     * What the period had is what it used plus what is left, so grants and
     * expiries in the period move it without being tracked separately. With
     * nothing available there is no percentage to speak of; only 0 applies.
     */
    private function pastPercent(int $used, int $left, int $percent): bool
    {
        $available = $used + $left;

        return $available > 0 && $used * 100 >= $percent * $available;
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
        $recipients = AccountRecipients::for($balance->hotel_group_id);

        DB::afterCommit(fn () => Notification::send($recipients, $notification));
    }
}
