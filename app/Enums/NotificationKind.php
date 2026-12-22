<?php

namespace App\Enums;

use App\Models\User;

/**
 * The catalogue of staff notices (spec 037, data-model.md): one case per
 * kind, with who may receive it, its channels, and whether its email can be
 * switched off. The value is the stored `notifications.type` for every kind
 * except the billing ones, which keep the detailed types they stored before
 * (storedTypes()).
 */
enum NotificationKind: string
{
    // Existing notices (E1–E7).
    case TASK_ASSIGNED = 'task.assigned';
    case TASK_AI_CREATED = 'task.ai_created';
    case BOOKING_CANCELLATION_REQUESTED = 'booking.cancellation_requested';
    case RESERVATION_WHATSAPP_CREATED = 'reservation.whatsapp_created';
    case TASK_ROUTING_PROBLEM = 'task.routing_problem';
    case BILLING_TRIAL_ENDING = 'billing.trial_ending';
    case BILLING_STANDING = 'billing.standing';
    case BILLING_PAYMENT = 'billing.payment';
    case CREDITS_THRESHOLD = 'credits.threshold';

    // Someone has to act (N1–N8; N5 is a platform alert, not a kind).
    case GUEST_ESCALATED = 'guest.escalated';
    case GUEST_MEMORY_REQUEST = 'guest.memory_request';
    case TASK_OVERDUE = 'task.overdue';
    case IMPORT_FAILED = 'import.failed';
    case VOUCHER_EMAIL_FAILED = 'voucher_email.failed';
    case ACCOUNT_ADMIN_CHANGED = 'account.admin_changed';
    case KNOWLEDGE_BLOCKED = 'knowledge.blocked';

    // Good to know (N9–N15).
    case IMPORT_COMPLETED = 'import.completed';
    case KNOWLEDGE_FAILED = 'knowledge.failed';
    case INSIGHTS_READY = 'insights.ready';
    case SUMMARY_ARRIVALS_WITHOUT_ROOM = 'summary.arrivals_without_room';
    case SUMMARY_PROACTIVE_SKIPPED = 'summary.proactive_skipped';
    case TASK_COMPLETED = 'task.completed';
    case ACCOUNT_ACCESS_CHANGED = 'account.access_changed';

    // Email only (N16–N17).
    case BILLING_STATEMENT = 'billing.statement';
    case ACCOUNT_SUPPORT_SESSION = 'account.support_session';

    // Spec 039: the hotel's AI concierge reached its daily message cap.
    case AI_CAP_NEAR = 'ai_cap.near';
    case AI_CAP_REACHED = 'ai_cap.reached';

    // Spec 039: a hotel reached the monthly credit limit its owner set.
    case CREDIT_LIMIT_NEAR = 'credit_limit.near';
    case CREDIT_LIMIT_REACHED = 'credit_limit.reached';

    // Spec 039: the user's own account security.
    case ACCOUNT_LOGIN_ALERT = 'account.login_alert';
    case ACCOUNT_TWO_FACTOR_RESET = 'account.two_factor_reset';

    // Spec 048: the Concierge took an activity booking. Two kinds, because
    // only one that waits for an answer is emailed unless asked for.
    case BOOKING_APPROVAL_NEEDED = 'booking.approval_needed';
    case BOOKING_CONCIERGE_CONFIRMED = 'booking.concierge_confirmed';

    /** Hotel notices concern one hotel; account notices concern the whole account. */
    public function scope(): string
    {
        return match ($this) {
            self::BILLING_TRIAL_ENDING, self::BILLING_STANDING, self::BILLING_PAYMENT, self::CREDITS_THRESHOLD,
            self::ACCOUNT_ADMIN_CHANGED, self::BILLING_STATEMENT, self::ACCOUNT_SUPPORT_SESSION,
            self::ACCOUNT_LOGIN_ALERT, self::ACCOUNT_TWO_FACTOR_RESET => 'account',
            default => 'hotel',
        };
    }

    /** The permission that makes a user a recipient, or null when none does. */
    public function permission(): ?Permission
    {
        return match ($this) {
            self::TASK_AI_CREATED, self::TASK_OVERDUE => Permission::TASKS_UPDATE,
            self::BOOKING_CANCELLATION_REQUESTED, self::BOOKING_APPROVAL_NEEDED,
            self::BOOKING_CONCIERGE_CONFIRMED => Permission::BOOKINGS_UPDATE_STATUS,
            self::RESERVATION_WHATSAPP_CREATED => Permission::RESERVATIONS_VIEW,
            self::TASK_ROUTING_PROBLEM => Permission::TEAMS_UPDATE,
            self::GUEST_ESCALATED => Permission::CONVERSATIONS_VIEW,
            self::GUEST_MEMORY_REQUEST => Permission::GUEST_MEMORIES_DELETE,
            self::VOUCHER_EMAIL_FAILED => Permission::RESERVATIONS_VOUCHER_EMAIL,
            self::KNOWLEDGE_BLOCKED, self::KNOWLEDGE_FAILED => Permission::KNOWLEDGE_DOCUMENTS_UPDATE,
            self::INSIGHTS_READY => Permission::AI_INSIGHTS_VIEW,
            self::SUMMARY_ARRIVALS_WITHOUT_ROOM => Permission::RESERVATIONS_ASSIGN_ROOM,
            self::SUMMARY_PROACTIVE_SKIPPED => Permission::RECOMMENDATIONS_VIEW,
            default => null,
        };
    }

    /**
     * Whether a named person (assignee, uploader, requester, creator, the user
     * concerned) can receive this kind without holding its permission. Their
     * notice is rechecked for hotel reach only.
     */
    public function hasNamedRecipient(): bool
    {
        return match ($this) {
            self::TASK_ASSIGNED, self::TASK_OVERDUE, self::IMPORT_FAILED, self::IMPORT_COMPLETED,
            self::VOUCHER_EMAIL_FAILED, self::KNOWLEDGE_BLOCKED, self::KNOWLEDGE_FAILED,
            self::TASK_COMPLETED, self::ACCOUNT_ACCESS_CHANGED, self::ACCOUNT_ADMIN_CHANGED,
            self::ACCOUNT_SUPPORT_SESSION, self::ACCOUNT_LOGIN_ALERT, self::ACCOUNT_TWO_FACTOR_RESET => true,
            default => false,
        };
    }

    /** @return list<'database'|'mail'> */
    public function channels(): array
    {
        return match ($this) {
            self::IMPORT_COMPLETED, self::KNOWLEDGE_FAILED, self::INSIGHTS_READY,
            self::SUMMARY_ARRIVALS_WITHOUT_ROOM, self::SUMMARY_PROACTIVE_SKIPPED,
            self::TASK_COMPLETED, self::ACCOUNT_ACCESS_CHANGED => ['database'],
            self::BILLING_STATEMENT, self::ACCOUNT_SUPPORT_SESSION, self::ACCOUNT_LOGIN_ALERT => ['mail'],
            default => ['database', 'mail'],
        };
    }

    public function hasMail(): bool
    {
        return in_array('mail', $this->channels(), true);
    }

    /** Null when the kind sends no email. */
    public function emailByDefault(): ?bool
    {
        if (! $this->hasMail()) {
            return null;
        }

        return ! in_array($this, [self::RESERVATION_WHATSAPP_CREATED, self::BOOKING_CONCIERGE_CONFIRMED], true);
    }

    /** Email that a user cannot switch off (FR-015). */
    public function mandatory(): bool
    {
        return match ($this) {
            self::BILLING_TRIAL_ENDING, self::BILLING_STANDING, self::BILLING_PAYMENT, self::CREDITS_THRESHOLD,
            self::ACCOUNT_ADMIN_CHANGED, self::ACCOUNT_SUPPORT_SESSION,
            self::ACCOUNT_LOGIN_ALERT, self::ACCOUNT_TWO_FACTOR_RESET => true,
            default => false,
        };
    }

    /**
     * Email that goes out even in the recipient's quiet hours (spec 039,
     * FR-033): mandatory notices and the ones that need someone now.
     */
    public function passesQuietHours(): bool
    {
        return $this->mandatory() || match ($this) {
            self::GUEST_ESCALATED, self::AI_CAP_REACHED, self::CREDIT_LIMIT_REACHED => true,
            default => false,
        };
    }

    public function emailConfigurable(): bool
    {
        return $this->hasMail() && ! $this->mandatory();
    }

    /**
     * The `notifications.type` values a kind is stored as. Billing notices
     * keep the detailed types they were stored with before spec 037.
     *
     * @return list<string>
     */
    public function storedTypes(): array
    {
        return match ($this) {
            self::BILLING_STANDING => array_map(fn (BillingNoticeKind $kind) => "billing.{$kind->value}", BillingNoticeKind::cases()),
            self::BILLING_PAYMENT => ['billing.payment_received'],
            default => [$this->value],
        };
    }

    public static function fromStoredType(string $type): ?self
    {
        foreach (self::cases() as $kind) {
            if (in_array($type, $kind->storedTypes(), true)) {
                return $kind;
            }
        }

        return null;
    }

    /**
     * Whether this user can receive the kind at all, with their current role
     * and permissions: what the preferences list shows them (FR-013).
     */
    public function receivableBy(User $user): bool
    {
        if ($user->isSuperAdmin()) {
            return false;
        }

        return match ($this) {
            self::BILLING_TRIAL_ENDING, self::BILLING_PAYMENT, self::BILLING_STATEMENT => $user->isOwner(),
            self::BILLING_STANDING, self::CREDITS_THRESHOLD, self::ACCOUNT_ADMIN_CHANGED,
            self::AI_CAP_NEAR, self::AI_CAP_REACHED,
            self::CREDIT_LIMIT_NEAR, self::CREDIT_LIMIT_REACHED => $user->isOwner() || $user->isAdmin(),
            self::ACCOUNT_ACCESS_CHANGED => $user->isEmployee(),
            self::TASK_ASSIGNED, self::TASK_OVERDUE, self::TASK_COMPLETED, self::ACCOUNT_SUPPORT_SESSION,
            self::ACCOUNT_LOGIN_ALERT, self::ACCOUNT_TWO_FACTOR_RESET => true,
            // The uploader of an import, or of a knowledge document.
            self::IMPORT_FAILED, self::IMPORT_COMPLETED => $user->hasPermission(Permission::RESERVATIONS_IMPORT),
            self::KNOWLEDGE_BLOCKED, self::KNOWLEDGE_FAILED => $user->hasPermission(Permission::KNOWLEDGE_DOCUMENTS_CREATE)
                || $user->hasPermission(Permission::KNOWLEDGE_DOCUMENTS_UPDATE),
            default => $user->hasPermission($this->permission()),
        };
    }
}
