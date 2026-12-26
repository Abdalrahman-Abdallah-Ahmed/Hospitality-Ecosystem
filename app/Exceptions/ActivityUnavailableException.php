<?php

namespace App\Exceptions;

use App\Enums\ActivityUnavailableReason;
use App\Models\Activity;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * An activity cannot take this booking: closed, out of season, outside its
 * hours, or out of places. A ValidationException, so every caller that
 * already handles validation errors handles this one too; the API response
 * adds the structured `unavailable` details the frontend needs for its
 * override prompt, and the AI tools read the same details to explain it.
 */
class ActivityUnavailableException extends ValidationException
{
    public ActivityUnavailableReason $reason;

    /**
     * @var array{reason: string, date: string, windows: list<array{start: string, end: string}>, capacity: ?int, booked: ?int, remaining: ?int, closure_reason: ?string, overridable: bool}
     */
    public array $unavailable = [];

    /**
     * @param  array{windows?: list<array{start: string, end: string}>, capacity?: ?int, booked?: ?int, remaining?: ?int, closure_reason?: ?string, time?: ?string, pax?: int}  $details
     */
    public static function for(Activity $activity, ActivityUnavailableReason $reason, string $date, array $details = []): self
    {
        $exception = static::withMessages(['scheduled_for' => self::describe($activity, $reason, $date, $details)]);
        $exception->reason = $reason;
        $exception->unavailable = [
            'reason' => $reason->value,
            'date' => $date,
            'windows' => $details['windows'] ?? [],
            'capacity' => $details['capacity'] ?? null,
            'booked' => $details['booked'] ?? null,
            'remaining' => $details['remaining'] ?? null,
            'closure_reason' => $details['closure_reason'] ?? null,
            'overridable' => $reason->overridable(),
        ];

        return $exception;
    }

    public function render(Request $request): ?JsonResponse
    {
        if (! $request->expectsJson() && ! $request->is('api/*')) {
            return null;
        }

        return response()->json([
            'message' => $this->getMessage(),
            'errors' => $this->errors(),
            'unavailable' => $this->unavailable,
        ], $this->status);
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private static function describe(Activity $activity, ActivityUnavailableReason $reason, string $date, array $details): string
    {
        $name = $activity->name;
        $windows = self::windows($details['windows'] ?? []);

        return match ($reason) {
            ActivityUnavailableReason::INACTIVE => __(':activity is not currently offered.', ['activity' => $name]),
            ActivityUnavailableReason::PAST_DATE => __(':activity cannot be booked for :date, which is in the past.', ['activity' => $name, 'date' => $date]),
            ActivityUnavailableReason::OUT_OF_SEASON => __(':activity is out of season on :date.', ['activity' => $name, 'date' => $date]),
            ActivityUnavailableReason::CLOSURE_PERIOD => ($details['closure_reason'] ?? null)
                ? __(':activity is closed on :date (:reason).', ['activity' => $name, 'date' => $date, 'reason' => $details['closure_reason']])
                : __(':activity is closed on :date.', ['activity' => $name, 'date' => $date]),
            ActivityUnavailableReason::CLOSED_WEEKDAY => __(':activity is closed on :weekday.', [
                'activity' => $name,
                'weekday' => __('words.every_weekday.'.strtolower(CarbonImmutable::parse($date)->format('l'))),
            ]),
            ActivityUnavailableReason::TIME_REQUIRED => __(':activity needs a start time on :date: it runs :hours.', ['activity' => $name, 'date' => $date, 'hours' => $windows]),
            ActivityUnavailableReason::OUTSIDE_OPENING_HOURS => __(':activity runs :hours on :date; :time is outside those hours.', [
                'activity' => $name,
                'hours' => $windows,
                'date' => $date,
                'time' => $details['time'] ?? __('that time'),
            ]),
            ActivityUnavailableReason::PAST_TIME => ($details['finished'] ?? false)
                ? __(':activity has already finished for today (:date).', ['activity' => $name, 'date' => $date])
                : __(':activity cannot be booked for :time on :date: that time has already passed.', ['activity' => $name, 'time' => $details['time'], 'date' => $date]),
            ActivityUnavailableReason::PARTY_EXCEEDS_CAPACITY => __(':activity takes at most :capacity people a day, so a party of :pax cannot fit.', ['activity' => $name, 'capacity' => $details['capacity'], 'pax' => $details['pax']]),
            ActivityUnavailableReason::FULLY_BOOKED => __(':activity is fully booked on :date (:remaining of :capacity places left).', [
                'activity' => $name,
                'date' => $date,
                'remaining' => max(0, (int) $details['remaining']),
                'capacity' => $details['capacity'],
            ]),
            ActivityUnavailableReason::OUTSIDE_RESERVATION => __(":date is outside the guest's reservation.", ['date' => $date]),
        };
    }

    /**
     * @param  list<array{start: string, end: string}>  $windows
     */
    private static function windows(array $windows): string
    {
        return implode(__('words.and'), array_map(fn (array $w) => "{$w['start']}–{$w['end']}", $windows)) ?: __('no hours that day');
    }
}
