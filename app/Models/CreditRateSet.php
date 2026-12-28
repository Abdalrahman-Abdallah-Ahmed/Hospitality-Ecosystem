<?php

namespace App\Models;

use App\Enums\MeterFeature;
use App\Exceptions\DomainRuleException;
use App\Models\Concerns\Filterable;
use App\Models\Concerns\Freezable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * How many AI credits each action costs (spec 034, D20). Frozen once
 * published; a plan version references one, and a subscription copies it.
 */
class CreditRateSet extends Model
{
    use Filterable, Freezable, HasUuids;

    /** Outbound WhatsApp messages are paid from credits too (D23), but are not a meter. */
    public const WHATSAPP_OUTBOUND = 'whatsapp_outbound';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = ['version', 'rates', 'published_at'];

    protected $casts = [
        'version' => 'integer',
        'rates' => 'array',
        'published_at' => 'datetime',
    ];

    protected function isFrozen(): bool
    {
        return $this->getOriginal('published_at') !== null;
    }

    public function isPublished(): bool
    {
        return $this->published_at !== null;
    }

    /**
     * What a rate can be set for: every cost-driver meter, and outbound WhatsApp.
     *
     * @return list<string>
     */
    public static function codes(): array
    {
        return [
            self::WHATSAPP_OUTBOUND,
            ...array_map(
                fn (MeterFeature $feature) => $feature->value,
                array_values(array_filter(MeterFeature::cases(), fn (MeterFeature $feature) => $feature->category() === 'cost_driver')),
            ),
        ];
    }

    /**
     * Every key a cost-driver meter or outbound WhatsApp, every value a whole
     * number of credits, zero or more.
     *
     * @param  array<string, mixed>  $rates
     */
    public static function assertValidRates(array $rates): void
    {
        foreach ($rates as $code => $credits) {
            if (! in_array($code, self::codes(), true)) {
                throw new DomainRuleException(__('Unknown credit rate [:code].', ['code' => $code]), 422);
            }

            if (! is_int($credits) || $credits < 0) {
                throw new DomainRuleException(__('The rate for [:code] must be a whole number of credits, zero or more.', ['code' => $code]), 422);
            }
        }
    }

    public function eventLogName(): ?string
    {
        return "v{$this->version}";
    }
}
