<?php

namespace App\Services\Notifications;

use App\Enums\GroupRole;
use App\Enums\KnowledgeDocumentFailure;
use App\Enums\NotificationKind;
use App\Enums\OrderKind;
use App\Models\Hotel;
use App\Models\KnowledgeDocument;
use App\Models\Order;
use App\Models\Payment;
use App\Models\ReservationImport;
use App\Models\StaffRole;
use App\Models\Subscription;
use App\Models\SubscriptionPeriod;
use App\Models\Task;
use App\Models\User;
use App\Models\VoucherEmailRequest;
use App\Notifications\AccessChangedNotification;
use App\Notifications\AdminChangedNotification;
use App\Notifications\InsightsReadyNotification;
use App\Notifications\KnowledgeDocumentNoticeNotification;
use App\Notifications\MonthlyStatementNotification;
use App\Notifications\ReservationImportNotification;
use App\Notifications\SupportSessionNotification;
use App\Notifications\TaskCompletedNotification;
use App\Notifications\ThresholdNotification;
use App\Notifications\TrialEndingNotification;
use App\Notifications\VoucherEmailFailedNotification;
use App\Services\Billing\CreditStatement;
use Illuminate\Notifications\Notification as BaseNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Throwable;

/**
 * The staff notices raised outside record creation (spec 037): work a user
 * started that finished or failed, and the like. Each picks its recipients
 * through NotificationRecipients and is sent once per event, after commit.
 * Task and reservation creation notices stay in CreationNotificationService.
 */
class StaffNotices
{
    public function __construct(
        private readonly NotificationRecipients $recipients,
        private readonly NotificationReceipts $receipts,
        private readonly CreditStatement $statements,
    ) {}

    /** N4 / N9: the uploader hears how their import ended. */
    public function importFinished(ReservationImport $import): void
    {
        $this->deliver(
            "import:{$import->id}",
            $this->recipients->person(User::find($import->uploaded_by), $import->hotel_id),
            new ReservationImportNotification($import),
        );
    }

    /** N6: the requester and the holders of reservations.voucher_email. */
    public function voucherEmailFailed(VoucherEmailRequest $request): void
    {
        $this->deliver(
            "voucher-email:{$request->id}",
            $this->recipients->person(User::find($request->requested_by), $request->hotel_id)
                ->merge($this->recipients->forKind(NotificationKind::VOUCHER_EMAIL_FAILED, $request->hotel_id)),
            new VoucherEmailFailedNotification($request),
        );
    }

    /**
     * N8 / N10: the uploader and the holders of knowledge_documents.update.
     * A global document belongs to no hotel and has no one to tell here.
     */
    public function knowledgeDocumentFailed(KnowledgeDocument $document, KnowledgeDocumentFailure $failure): void
    {
        if ($document->hotel_id === null) {
            return;
        }

        $this->deliver(
            "knowledge:{$document->id}:{$failure->value}:{$document->updated_at?->timestamp}",
            $this->recipients->person(User::find($document->uploaded_by), $document->hotel_id)
                ->merge($this->recipients->forKind(KnowledgeDocumentNoticeNotification::kindFor($failure), $document->hotel_id)),
            new KnowledgeDocumentNoticeNotification($document, $failure),
        );
    }

    /**
     * N11: one notice per generation run, to the holders of ai_insights.view,
     * other than the user who started it.
     */
    public function insightsReady(string $hotelId, string $runKey, int $count, ?User $actor = null): void
    {
        $this->deliver($runKey, $this->recipients->forKind(NotificationKind::INSIGHTS_READY, $hotelId, $actor), new InsightsReadyNotification($hotelId, $count));
    }

    /** N14: the creator hears that someone else completed their task. */
    public function taskCompleted(Task $task, ?User $actor): void
    {
        if ($task->created_by_user_id === null) {
            return;
        }

        $this->deliver(
            "task:{$task->id}:completed:{$task->completed_at?->timestamp}",
            $this->recipients->person(User::find($task->created_by_user_id), $task->hotel_id, $actor),
            new TaskCompletedNotification($task, $actor?->name),
        );
    }

    /**
     * N15: an employee's staff role changed, or their role's permissions did.
     * Told for their home hotel; the person who made the change is not told.
     * Called once per change, so each call is its own event: moving back to
     * an earlier role, or a second edit within a second, is still told.
     */
    public function accessChanged(User $employee, ?User $actor, string $change, ?StaffRole $role): void
    {
        if (! $employee->isEmployee() || $employee->hotel_id === null) {
            return;
        }

        $this->deliver(
            "access:{$employee->id}:{$change}:".Str::uuid(),
            $this->recipients->person($employee, $employee->hotel_id, $actor),
            new AccessChangedNotification($employee->hotel_id, $role?->name, $change),
        );
    }

    /**
     * N7: compare a user's admin and owner standing before and after a
     * change, and tell the account owner and the user what moved.
     */
    public function adminAccessChanged(User $user, bool $wasAdmin, ?GroupRole $groupRoleBefore): void
    {
        $change = match (true) {
            $groupRoleBefore !== $user->group_role => AdminChangedNotification::OWNER_CHANGED,
            ! $wasAdmin && $user->isAdmin() => AdminChangedNotification::PROMOTED,
            $wasAdmin && ! $user->isAdmin() => AdminChangedNotification::DEMOTED,
            default => null,
        };

        if ($change !== null) {
            $this->tellAccount($user, $change, $user);
        }
    }

    /** N7: an admin was deleted; only the owner is left to tell. Call before deleting. */
    public function adminRemoved(User $user): void
    {
        if ($user->isAdmin()) {
            $this->tellAccount($user, AdminChangedNotification::REMOVED, null);
        }
    }

    /** N17: a platform super admin started a session as this user (email only). */
    public function supportSessionStarted(User $user, int|string $tokenId): void
    {
        $this->deliver("impersonation:{$tokenId}", $this->recipients->account($user), new SupportSessionNotification(now()));
    }

    /**
     * N16: the owner's statement for a period that closed, once per period.
     * Credits used, top-ups bought and payments recorded from its start up
     * to, not including, its end: the next period's start belongs to the
     * next statement.
     *
     * Built after the renewal commits and never thrown out of, so a failing
     * statement cannot undo the renewal (FR-012).
     */
    public function periodClosed(string $accountId, SubscriptionPeriod $period): void
    {
        DB::afterCommit(function () use ($accountId, $period) {
            try {
                $this->sendStatement($accountId, $period);
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }

    private function sendStatement(string $accountId, SubscriptionPeriod $period): void
    {
        $owner = $this->recipients->owner($accountId);

        if ($owner->isEmpty()) {
            return;
        }

        $window = [$period->starts_at, $period->ends_at->copy()->subMicrosecond()];
        $payments = Payment::query()->where('hotel_group_id', $accountId)->whereBetween('received_at', $window);

        $statement = [
            'from' => $period->starts_at->toDateString(),
            'to' => $period->ends_at->toDateString(),
            'credits_used' => (int) $this->statements->usage($accountId, ...$window)['total'],
            'topups' => Order::query()->where('hotel_group_id', $accountId)->where('kind', OrderKind::TOPUP)->whereBetween('paid_at', $window)->count(),
            'payments' => (clone $payments)->count(),
            'paid' => $payments->groupBy('currency')->selectRaw('currency, SUM(amount_minor) AS total')->pluck('total', 'currency')->map(fn ($total) => (int) $total)->all(),
        ];

        $this->deliver("statement:{$period->id}", $owner, new MonthlyStatementNotification($statement));
    }

    /** E6: the account owner hears their trial ends soon, or has ended. */
    public function trialEnding(Subscription $subscription, int $daysLeft, bool $movesToFree = false): void
    {
        $this->deliver(
            "trial:{$subscription->id}:{$daysLeft}",
            $this->recipients->owner($subscription->hotel_group_id),
            new TrialEndingNotification($daysLeft, $movesToFree),
        );
    }

    private function tellAccount(User $user, string $change, ?User $concerned): void
    {
        $accountId = $user->account()?->getKey();

        $this->deliver(
            "admin-change:{$user->id}:{$change}:".Str::uuid(),
            ($accountId ? $this->recipients->owner($accountId) : collect())->merge($this->recipients->account($concerned)),
            new AdminChangedNotification($user->id, $user->name, $change),
        );
    }

    /**
     * Each user once per event of the notice's kind, sent after the
     * surrounding transaction (if any) commits, so a rolled-back change tells
     * nobody (FR-011, FR-012).
     *
     * @param  Collection<int, User>  $users
     */
    /**
     * A hotel limit's two notices (spec 039): near at 80 % and reached at
     * 100 %, each once per `$period`, to the hotel's admins and the account
     * owner. The recipients are looked up only once a threshold is crossed.
     */
    public function threshold(Hotel $hotel, string $period, int $used, int $limit, NotificationKind $near, NotificationKind $reached): void
    {
        $crossed = array_filter([
            $near->value => $used >= (int) ceil(0.8 * $limit) ? $near : null,
            $reached->value => $used >= $limit ? $reached : null,
        ]);

        if ($crossed === []) {
            return;
        }

        $users = $this->recipients->adminsAndOwner($hotel->getKey());

        foreach ($crossed as $kind) {
            $this->deliver("{$kind->value}:{$hotel->getKey()}:{$period}", $users, new ThresholdNotification($kind, $hotel->getKey(), $used, $limit));
        }
    }

    public function deliver(string $subject, Collection $users, BaseNotification $notification): void
    {
        DB::afterCommit(function () use ($subject, $users, $notification) {
            try {
                Notification::send($this->receipts->claim($notification->kind(), $subject, $users), $notification);
            } catch (Throwable $exception) {
                // A notice never undoes or fails the change it is about (FR-012).
                report($exception);
            }
        });
    }
}
