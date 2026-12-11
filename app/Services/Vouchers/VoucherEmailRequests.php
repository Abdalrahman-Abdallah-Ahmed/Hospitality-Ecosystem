<?php

namespace App\Services\Vouchers;

use App\Enums\VoucherEmailStatus;
use App\Enums\VoucherLanguage;
use App\Jobs\SendReservationVoucherEmailJob;
use App\Models\Reservation;
use App\Models\User;
use App\Models\VoucherEmailRequest;
use App\Models\VoucherTemplate;
use App\Support\Audit\EventLogger;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Queues one voucher email (SPEC-013), for a member of staff or for the hotel
 * itself on confirmation (spec 039, FR-051). Idempotent by request key, and
 * held to the daily cap per reservation; the hourly cap per staff user
 * applies only to a person.
 */
class VoucherEmailRequests
{
    /**
     * @param  array{template_id: ?string, show_total: bool, overrides: array<string, mixed>, staff_note: ?string}  $options
     * @return array{0: ?VoucherEmailRequest, 1: bool, 2: ?string} the request, whether it is new, or the limit's message key
     */
    public function request(
        Reservation $reservation,
        string $recipient,
        string $key,
        ?VoucherTemplate $template,
        VoucherLanguage $language,
        array $options,
        ?User $requestedBy,
    ): array {
        return DB::transaction(function () use ($reservation, $recipient, $key, $template, $language, $options, $requestedBy) {
            // Serializes requests for one reservation so the daily cap holds.
            Reservation::whereKey($reservation->id)->lockForUpdate()->first();

            if ($existing = $this->findByKey($reservation, $key)) {
                return [$existing, false, null];
            }

            $counted = fn () => VoucherEmailRequest::whereNotIn('status', [VoucherEmailStatus::SKIPPED->value, VoucherEmailStatus::FAILED->value]);

            if ($counted()->where('reservation_id', $reservation->id)->where('created_at', '>', now()->subDay())->count()
                >= (int) config('vouchers.email_daily_cap')) {
                return [null, false, 'voucher.errors.daily_cap'];
            }

            // Per staff user across reservations, so the per-reservation cap
            // cannot be multiplied by looping over reservations.
            if ($requestedBy && $counted()->where('requested_by', $requestedBy->id)->where('created_at', '>', now()->subHour())->count()
                >= (int) config('vouchers.email_user_hourly_cap')) {
                return [null, false, 'voucher.errors.user_hourly_cap'];
            }

            try {
                // In a savepoint: on Postgres a failed INSERT aborts the
                // enclosing transaction, and the lookup below must still run.
                $emailRequest = DB::transaction(fn () => VoucherEmailRequest::create([
                    'reservation_id' => $reservation->id,
                    'request_key' => $key,
                    'recipient' => $recipient,
                    'voucher_template_id' => $template?->id,
                    'language' => $language,
                    'show_total' => $options['show_total'],
                    'overrides' => $options['overrides'] ?: null,
                    'staff_note' => $options['staff_note'],
                    'requested_by' => $requestedBy?->id,
                ]));
            } catch (UniqueConstraintViolationException) {
                return [$this->findByKey($reservation, $key), false, null];
            }

            EventLogger::record($reservation, 'voucher_email_requested', self::auditedOptions($options), context: [
                'voucher_email_request_id' => $emailRequest->id,
                'recipient' => $recipient,
                'voucher_template_id' => $template?->id,
                'language' => $language->value,
                'show_total' => $options['show_total'],
            ]);

            SendReservationVoucherEmailJob::dispatch($emailRequest->id)->afterCommit();

            return [$emailRequest, true, null];
        });
    }

    private function findByKey(Reservation $reservation, string $key): ?VoucherEmailRequest
    {
        return VoucherEmailRequest::where('reservation_id', $reservation->id)->where('request_key', $key)->first();
    }

    /**
     * What a voucher claimed beyond the stored reservation: the audit entry is
     * the control on overrides (spec clarification, research R11).
     *
     * @param  array{overrides: array<string, mixed>, staff_note: ?string}  $options
     * @return array<string, mixed>|null
     */
    public static function auditedOptions(array $options): ?array
    {
        return array_filter([
            'overrides' => $options['overrides'] ?: null,
            'staff_note' => $options['staff_note'],
        ], fn ($value) => $value !== null) ?: null;
    }
}
