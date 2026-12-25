<?php

namespace App\Models;

use App\Enums\UserRole;
use App\Models\Concerns\Filterable;
use App\Models\Concerns\RecordsHotelSideEvents;
use App\Models\Concerns\SavesFullPhoneNumbers;
use App\Services\Metering\MeteringService;
use App\Support\Housekeeping\HotelOperationalDefaults;
use App\Support\Money\Currencies;
use App\Support\Proactive\ProactiveSettings;
use App\Support\Settings\HotelSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class Hotel extends Model
{
    use Filterable, HasFactory, HasUuids, RecordsHotelSideEvents, SavesFullPhoneNumbers, SoftDeletes;

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'hotel_group_id',
        'name',
        'slug',
        'timezone',
        'currency',
        'accepted_currencies',
        'country_code',
        'city',
        'address',
        'whatsapp_number',
        'email',
        'phone',
        'is_active',
        // Where automatic housekeeping and maintenance tasks go, read by id.
        // HotelOperationalDefaults fills the empty ones for every hotel.
        'housekeeping_team_id',
        'cleaning_task_category_id',
        'inspection_task_category_id',
        'maintenance_team_id',
        'maintenance_task_category_id',
        'inspection_required',
        // Guest memories on or off for this hotel (SPEC-084 FR-032).
        'guest_memories_enabled',
    ];

    protected $attributes = [
        'accepted_currencies' => '[]',
    ];

    protected $casts = [
        'accepted_currencies' => 'array',
        'is_active' => 'boolean',
        'inspection_required' => 'boolean',
        'inspection_required_since' => 'datetime',
        // Not fillable: written only through SettingsWriter (spec 039).
        'settings' => 'array',
        'guest_memories_enabled' => 'boolean',
        'suspended_at' => 'datetime',
    ];

    /** The one new records are in unless another is chosen. */
    public function mainCurrency(): string
    {
        return strtoupper($this->currency ?? 'USD');
    }

    /**
     * Every currency money can be taken in here, the hotel's own first
     * (spec 052). The only such list; the writers check it.
     *
     * @return list<string>
     */
    public function currencies(): array
    {
        return array_values(array_unique([$this->mainCurrency(), ...($this->accepted_currencies ?? [])]));
    }

    public function acceptsCurrency(string $code): bool
    {
        return in_array(strtoupper($code), $this->currencies(), true);
    }

    /**
     * For a writer that was given a currency: refused on the `currency` field
     * when the hotel does not take it.
     *
     * @throws ValidationException
     */
    public function assertAcceptsCurrency(string $code): void
    {
        if (! $this->acceptsCurrency($code)) {
            throw ValidationException::withMessages(['currency' => Currencies::message($code)]);
        }
    }

    protected static function booted(): void
    {
        // Every hotel belongs to an account. A hotel created without a group
        // gets a single-property group of its own, so that group-keyed code
        // never has to handle a hotel with no account. Doing it here rather
        // than in the two controllers that create hotels covers the ordinary
        // entry points at once.
        //
        // It does NOT cover everything: anything that suppresses model events
        // (DatabaseSeeder uses WithoutModelEvents) or writes through the query
        // builder bypasses this and must set the group itself. The NOT NULL
        // constraint on the column is the actual guarantee — this hook is
        // only the convenience.
        static::creating(function (self $hotel): void {
            if ($hotel->hotel_group_id === null) {
                $hotel->hotel_group_id = HotelGroup::singlePropertyFor($hotel)->id;
            }
        });

        // Properties are a seat: the count is read back from this table, never
        // incremented. Incrementing would leave a property count that only
        // ever rises, surviving every hotel anyone deletes — which is exactly
        // what the recount on delete is here to prevent.
        // Every hotel starts with Housekeeping and Maintenance teams and their
        // categories (D7). DatabaseSeeder runs WithoutModelEvents, so seeders
        // call HotelOperationalDefaults::ensure() themselves.
        static::created(function (self $hotel): void {
            $hotel->recountSeats();
            HotelOperationalDefaults::ensure($hotel);
        });
        static::deleted(fn (self $hotel) => $hotel->recountSeats());
        static::restored(fn (self $hotel) => $hotel->recountSeats());

        // A hotel can move between accounts — the single-property group above
        // is explicitly a placeholder that hotels get reassigned out of once
        // a real group is formed. Both sides are recounted: the group gaining
        // the property and the one losing it.
        static::updated(function (self $hotel): void {
            if (! $hotel->wasChanged('hotel_group_id')) {
                return;
            }

            $hotel->recountSeats();

            self::recountAccount($hotel->getOriginal('hotel_group_id'));
        });
    }

    protected function phoneColumns(): array
    {
        return ['phone', 'whatsapp_number'];
    }

    protected function countryForPhones(): ?string
    {
        return $this->phoneCountry();
    }

    /** The hotel's contact phone may be a short hotline; its WhatsApp number may not. */
    protected function allowsShortPhone(string $column): bool
    {
        return $column === 'phone';
    }

    /**
     * The country a phone number typed without one belongs to (spec 047): the
     * hotel's own, else its account's. Null when neither is set.
     */
    public function phoneCountry(): ?string
    {
        // Read from the attributes, so a hotel not saved yet (or saved with a
        // new country in this request) answers with what it is about to hold.
        $own = strtoupper(trim((string) $this->country_code));

        if ($own !== '' || ! $this->hotel_group_id) {
            return $own !== '' ? $own : null;
        }

        $account = strtoupper(trim((string) DB::table('hotel_groups')->where('id', $this->hotel_group_id)->value('country_code')));

        return $account !== '' ? $account : null;
    }

    /**
     * The same, by id and in one query, for code that holds a hotel_id and not
     * the hotel (a guest or user being saved).
     */
    public static function phoneCountryFor(?string $hotelId): ?string
    {
        if (! $hotelId) {
            return null;
        }

        $country = DB::table('hotels')
            ->leftJoin('hotel_groups', 'hotel_groups.id', '=', 'hotels.hotel_group_id')
            ->where('hotels.id', $hotelId)
            ->selectRaw("coalesce(nullif(hotels.country_code, ''), nullif(hotel_groups.country_code, '')) as country")
            ->value('country');

        return $country ? strtoupper($country) : null;
    }

    private function recountSeats(): void
    {
        self::recountAccount($this->getAttribute('hotel_group_id'));
    }

    /**
     * Takes a raw id rather than a model so it can be called with a hotel's
     * *previous* group, which is how the account a hotel just left gets
     * corrected.
     */
    private static function recountAccount(?string $hotelGroupId): void
    {
        if (! $hotelGroupId) {
            return;
        }

        $metering = app(MeteringService::class);

        $metering->safely(function (MeteringService $m) use ($hotelGroupId): void {
            if ($account = HotelGroup::withTrashed()->find($hotelGroupId)) {
                $m->recountSeats($account);
            }
        });
    }

    /**
     * The proactive messaging settings: the hotel's own values over the
     * account's, over the defaults (off), spec 039.
     */
    public function proactiveSettings(): ProactiveSettings
    {
        return ProactiveSettings::fromArray(HotelSettings::for($this)->get('ai_concierge.proactive'));
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /**
     * Admins who can reach this hotel, by the same three routes as
     * User::accessibleHotelIds(): their own hotel_id, the hotel_user pivot,
     * or group-wide access to this hotel's group.
     *
     * @return Builder<User>
     */
    public function admins(): Builder
    {
        return User::query()
            ->where('role', UserRole::ADMIN)
            ->where(fn (Builder $query) => $query
                ->where('hotel_id', $this->id)
                ->orWhereHas('hotels', fn (Builder $hotels) => $hotels->whereKey($this->id))
                ->orWhere(fn (Builder $group) => $group
                    ->where('hotel_group_id', $this->hotel_group_id)
                    ->whereNotNull('group_role')));
    }

    /**
     * The setup wizard's state (spec 033). Null until the owner applies a
     * preset or dismisses the reminder.
     */
    public function setup(): HasOne
    {
        return $this->hasOne(HotelSetup::class);
    }

    public function hotelGroup(): BelongsTo
    {
        return $this->belongsTo(HotelGroup::class);
    }

    /**
     * Users explicitly granted access to this hotel via the hotel_user
     * pivot — distinct from users() above, which is the legacy single
     * hotel_id relation.
     */
    public function pivotUsers()
    {
        return $this->belongsToMany(User::class, 'hotel_user')
            ->withPivot(['role', 'is_primary'])
            ->withTimestamps();
    }

    /**
     * The team a check-out's cleaning task is assigned to (FR-013).
     */
    public function housekeepingTeam(): BelongsTo
    {
        return $this->belongsTo(Team::class, 'housekeeping_team_id');
    }

    /**
     * The task category a check-out's cleaning task is filed under (FR-013).
     */
    public function cleaningTaskCategory(): BelongsTo
    {
        return $this->belongsTo(TaskCategory::class, 'cleaning_task_category_id');
    }

    /**
     * Where an inspection task is filed (SPEC-030).
     */
    public function inspectionTaskCategory(): BelongsTo
    {
        return $this->belongsTo(TaskCategory::class, 'inspection_task_category_id');
    }

    /**
     * The team maintenance tasks and room issues go to (SPEC-033).
     */
    public function maintenanceTeam(): BelongsTo
    {
        return $this->belongsTo(Team::class, 'maintenance_team_id');
    }

    /**
     * Where a maintenance task from a room issue is filed (SPEC-035).
     */
    public function maintenanceTaskCategory(): BelongsTo
    {
        return $this->belongsTo(TaskCategory::class, 'maintenance_task_category_id');
    }

    public function teams(): HasMany
    {
        return $this->hasMany(Team::class);
    }

    public function taskCategories(): HasMany
    {
        return $this->hasMany(TaskCategory::class);
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
    }

    public function guests(): HasMany
    {
        return $this->hasMany(Guest::class);
    }

    public function rooms(): HasMany
    {
        return $this->hasMany(Room::class);
    }

    public function roomTypes(): HasMany
    {
        return $this->hasMany(RoomType::class);
    }

    public function reservations(): HasMany
    {
        return $this->hasMany(Reservation::class);
    }

    public function stays(): HasMany
    {
        return $this->hasMany(Stay::class);
    }

    public function activityCategories(): HasMany
    {
        return $this->hasMany(ActivityCategory::class);
    }

    public function activities(): HasMany
    {
        return $this->hasMany(Activity::class);
    }

    public function policies(): HasMany
    {
        return $this->hasMany(HotelPolicy::class);
    }

    public function knowledgeBaseArticles(): HasMany
    {
        return $this->hasMany(KnowledgeBaseArticle::class);
    }

    public function staffRoles(): HasMany
    {
        return $this->hasMany(StaffRole::class);
    }

    /**
     * A hotel counts as suspended when it or its account is. This is the one
     * rule every suspension check uses. The suspended_* columns are not
     * fillable: only App\Services\Superadmin\Suspension writes them.
     */
    public function isSuspended(): bool
    {
        return $this->suspended_at !== null || $this->accountIsSuspended();
    }

    /**
     * Reads a soft-deleted account too, so a suspended account counts the same
     * on every path. Uses the value withSuspension() selected, when it did.
     */
    public function accountIsSuspended(): bool
    {
        if (array_key_exists('account_suspended_at', $this->attributes)) {
            return $this->attributes['account_suspended_at'] !== null;
        }

        return HotelGroup::withTrashed()
            ->whereKey($this->hotel_group_id)
            ->whereNotNull('suspended_at')
            ->exists();
    }

    /**
     * Adds account_suspended_at, so a list can answer isSuspended() without a
     * query per row. Call any select() before this: a later one would drop it,
     * and hide the account's suspension.
     */
    public function scopeWithSuspension(Builder $query): Builder
    {
        if ($query->getQuery()->columns === null) {
            $query->select('hotels.*');
        }

        return $query->selectSub(
            HotelGroup::withTrashed()
                ->select('hotel_groups.suspended_at')
                ->whereColumn('hotel_groups.id', 'hotels.hotel_group_id'),
            'account_suspended_at',
        );
    }

    /**
     * No join: both tables have id and is_active, so one would make those
     * ambiguous in every caller.
     */
    public function scopeNotSuspended(Builder $query): Builder
    {
        return $query
            ->whereNull('hotels.suspended_at')
            ->whereNotIn('hotels.hotel_group_id', HotelGroup::withTrashed()->whereNotNull('suspended_at')->select('id'));
    }

    public function scopeSuspended(Builder $query): Builder
    {
        return $query->where(fn (Builder $suspended) => $suspended
            ->whereNotNull('hotels.suspended_at')
            ->orWhereIn('hotels.hotel_group_id', HotelGroup::withTrashed()->whereNotNull('suspended_at')->select('id')));
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function scopeBySlug($query, string $slug)
    {
        return $query->where('slug', $slug);
    }

    /**
     * @return array<int, string>
     */
    public function eventLoggedAttributes(): array
    {
        return ['name', 'slug', 'timezone', 'currency', 'country_code', 'city', 'address', 'email', 'phone', 'whatsapp_number', 'is_active', 'housekeeping_team_id', 'cleaning_task_category_id', 'inspection_task_category_id', 'maintenance_team_id', 'maintenance_task_category_id', 'inspection_required', 'guest_memories_enabled'];
    }

    public function eventLogName(): ?string
    {
        return $this->name;
    }

    /**
     * A hotel removed for good has no log left to hold the entry, and the
     * row could not name a hotel that no longer exists.
     */
    public function skipsEventLog(string $verb): bool
    {
        return ($verb === 'deleted' && $this->isForceDeleting())
            || $this->writtenFromPlatform();
    }
}
