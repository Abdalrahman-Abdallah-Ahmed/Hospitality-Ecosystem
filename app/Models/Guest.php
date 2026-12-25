<?php

namespace App\Models;

use App\Concerns\BelongsToHotel;
use App\Models\Concerns\Filterable;
use App\Models\Concerns\RecordsEvents;
use App\Models\Concerns\SavesFullPhoneNumbers;
use App\Services\GuestIdentityService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Laravel\Ai\Models\Conversation;
use Laravel\Ai\Models\ConversationMessage;

class Guest extends Model
{
    use BelongsToHotel, Filterable, HasUuids, RecordsEvents, SavesFullPhoneNumbers, SoftDeletes;

    protected $keyType = 'string';

    public $incrementing = false;

    /**
     * Mirrors the column default so a freshly created guest reports
     * `is_vip: false` instead of null before it is reloaded.
     */
    protected $attributes = [
        'is_vip' => false,
    ];

    protected $fillable = [
        'hotel_id',
        'first_name',
        'last_name',
        'email',
        'phone_number',
        'preferred_language',
        'nationality',
        'preferences',
        'loyalty_status',
        'is_vip',
        'external_id',
        'channel',
        // `import` for an old-system guest id from a reservation import.
        'external_source',
    ];

    protected $casts = [
        'preferences' => 'array',
        'is_vip' => 'boolean',
        'identity_resolved_at' => 'datetime',
        // Written only by GuestContactService; deliberately not fillable.
        'first_contacted_at' => 'datetime',
        'last_contacted_at' => 'datetime',
        // Written only by GuestContactPreferenceService; deliberately not fillable.
        'proactive_opted_out_at' => 'datetime',
        // Typed by the guest in chat, so it never identifies them. Not
        // fillable: only SaveGuestEmailTool sets it.
        'email_from_chat' => 'boolean',
    ];

    /**
     * The guest asked for no proactive messages and no unsolicited offers.
     * Answers to their own questions continue.
     */
    public function isProactiveOptedOut(): bool
    {
        return $this->proactive_opted_out_at !== null;
    }

    protected static function booted(): void
    {
        // Recompute the identity fingerprint whenever the fields it's
        // derived from change, so nobody has to remember to call
        // GuestIdentityService by hand at every creation site.
        static::saving(function (Guest $guest) {
            // Whoever else changes the address vouches for it; only the
            // Concierge's tool saves one typed in chat (spec 048).
            if ($guest->isDirty('email') && ! $guest->isDirty('email_from_chat')) {
                $guest->email_from_chat = false;
            }

            if ($guest->isDirty(['email', 'phone_number', 'email_from_chat'])) {
                $guest->identity_hash = app(GuestIdentityService::class)->computeIdentityHash($guest);
                $guest->identity_resolved_at = $guest->identity_hash ? now() : null;
            }
        });

        // A deleted guest's memories go with them, for good: memories are
        // protected guest data and restoring the guest must not bring them
        // back (SPEC-084 FR-020). `deleted` fires on soft delete too; the
        // foreign key cascades on a force delete. One by one, so each
        // deletion is audited.
        static::deleted(function (Guest $guest) {
            GuestMemory::query()->where('guest_id', $guest->id)->get()->each->delete();
        });
    }

    /**
     * The identity fingerprint (identity_hash) is deliberately excluded — it
     * is derived, not entered, and adds noise to the trail.
     *
     * @return array<int, string>
     */
    public function eventLoggedAttributes(): array
    {
        return [
            'first_name', 'last_name', 'email', 'phone_number',
            'preferred_language', 'nationality', 'preferences', 'loyalty_status', 'is_vip',
            'external_id', 'channel', 'master_guest_id',
        ];
    }

    protected function phoneColumns(): array
    {
        return ['phone_number'];
    }

    /**
     * The guest's hotel. A new guest has no hotel_id yet when it is saved
     * (BelongsToHotel stamps it later), so the request's hotel stands in.
     */
    protected function countryForPhones(): ?string
    {
        return Hotel::phoneCountryFor($this->hotel_id ?: TenantContext::currentHotelId());
    }

    public function memories(): HasMany
    {
        return $this->hasMany(GuestMemory::class);
    }

    public function reservations(): HasMany
    {
        return $this->hasMany(Reservation::class);
    }

    public function stays(): HasMany
    {
        return $this->hasMany(Stay::class);
    }

    public function conversations(): HasMany
    {
        return $this->hasMany(Conversation::class, 'participant_id', 'id')
            ->where('participant_type', $this->getMorphClass());
    }

    /**
     * Scope agent conversation messages to those authored by a guest of the given hotel.
     */
    public static function hotelConversationMessagesQuery(Hotel $hotel): Builder
    {
        $morphType = (new self)->getMorphClass();

        return ConversationMessage::query()
            ->where('role', 'user')
            ->where('participant_type', $morphType)
            ->whereHas('conversation', fn ($query) => $query
                ->where('participant_type', $morphType)
                ->whereIn('participant_id', self::query()
                    ->where('hotel_id', $hotel->id)
                    ->select('id')));
    }

    public function eventLogName(): ?string
    {
        return trim($this->first_name.' '.$this->last_name) ?: null;
    }
}
