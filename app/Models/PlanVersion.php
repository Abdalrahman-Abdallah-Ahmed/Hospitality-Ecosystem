<?php

namespace App\Models;

use App\Enums\BillingInterval;
use App\Exceptions\DomainRuleException;
use App\Models\Concerns\Freezable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A plan's priced terms at one time (spec 034): currency, included credits,
 * the credit-rate set, and room-count bands with a platform fee per hotel;
 * since spec 044 also the AI features it includes and its hotel and room
 * limits (null = none). Frozen once published.
 */
class PlanVersion extends Model
{
    use Freezable, HasUuids;

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'plan_id', 'version', 'currency', 'billing_interval', 'included_credits',
        'credit_rate_set_id', 'bands', 'published_at', 'ai_features', 'max_hotels', 'max_rooms',
    ];

    protected $casts = [
        'version' => 'integer',
        'billing_interval' => BillingInterval::class,
        'included_credits' => 'integer',
        'bands' => 'array',
        'published_at' => 'datetime',
        'ai_features' => 'array',
        'max_hotels' => 'integer',
        'max_rooms' => 'integer',
    ];

    protected function isFrozen(): bool
    {
        return $this->getOriginal('published_at') !== null;
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class)->withTrashed();
    }

    public function creditRateSet(): BelongsTo
    {
        return $this->belongsTo(CreditRateSet::class);
    }

    public function isPublished(): bool
    {
        return $this->published_at !== null;
    }

    /**
     * The band a room count falls in, from any bands list (a version's or a
     * subscription's copy).
     *
     * @param  list<array{min_rooms: int, max_rooms: int|null, fee_minor: int}>  $bands
     * @return array{min_rooms: int, max_rooms: int|null, fee_minor: int}
     */
    public static function bandFor(array $bands, int $rooms): array
    {
        foreach ($bands as $band) {
            if ($rooms >= $band['min_rooms'] && ($band['max_rooms'] === null || $rooms <= $band['max_rooms'])) {
                return $band;
            }
        }

        // Unreachable for validated bands, which start at 0 and end open.
        throw new DomainRuleException("No band covers {$rooms} rooms.", 422);
    }

    /**
     * Bands cover every room count from 0 up, with no gap or overlap, and
     * only the last is open-ended (FR-002).
     *
     * @param  array<int, mixed>  $bands
     */
    public static function assertValidBands(array $bands): void
    {
        $fail = fn (string $why) => throw new DomainRuleException("Invalid room-count bands: {$why}.", 422);

        if ($bands === [] || ! array_is_list($bands)) {
            $fail('at least one band is required');
        }

        $expectedMin = 0;
        $last = count($bands) - 1;

        foreach ($bands as $i => $band) {
            $min = $band['min_rooms'] ?? null;
            $max = $band['max_rooms'] ?? null;
            $fee = $band['fee_minor'] ?? null;

            if (! is_int($min) || $min !== $expectedMin) {
                $fail('band '.($i + 1)." must start at {$expectedMin} rooms");
            }

            if (! is_int($fee) || $fee < 0) {
                $fail('every fee must be a whole amount, zero or more');
            }

            if ($i === $last) {
                if ($max !== null) {
                    $fail('the last band must have no upper limit');
                }

                continue;
            }

            if (! is_int($max) || $max < $min) {
                $fail('band '.($i + 1).' needs an upper limit of at least its lower limit');
            }

            $expectedMin = $max + 1;
        }
    }
}
