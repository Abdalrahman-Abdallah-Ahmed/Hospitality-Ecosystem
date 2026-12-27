<?php

namespace App\Http\Controllers\Core;

use App\Http\Controllers\Controller;
use App\Http\Requests\Generic\GenericUpdateRequest;
use App\Http\Requests\HotelListRequest;
use App\Http\Resources\HotelResource;
use App\Http\Resources\HotelSummaryResource;
use App\Models\Hotel;
use App\Support\RequestRules\GenericQuery;
use App\Support\Settings\SettingsSection;
use App\Support\Suspension\ImpersonatedRead;
use App\Support\Suspension\SuspendedResponse;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class HotelController extends Controller
{
    /**
     * The column that decides who a hotel belongs to. Never written here, for
     * any caller: moving a hotel between accounts has rules that protect both
     * customers, which live in App\Services\Superadmin\HotelAdministration.
     */
    private const PLATFORM_ATTRIBUTES = ['hotel_group_id'];

    /**
     * The settings that left the hotel record for a settings section
     * (spec 039, FR-007).
     */
    private const MOVED_TO_SETTINGS = [
        'branding' => SettingsSection::GENERAL,
        'currency' => SettingsSection::GENERAL,
        'accepted_currencies' => SettingsSection::GENERAL,
        'timezone' => SettingsSection::GENERAL,
        'ai_preferences' => SettingsSection::AI_CONCIERGE,
        'proactive_settings' => SettingsSection::AI_CONCIERGE,
        'guest_memories_enabled' => SettingsSection::OPERATIONS,
        'inspection_required' => SettingsSection::OPERATIONS,
        'housekeeping_team_id' => SettingsSection::OPERATIONS,
        'cleaning_task_category_id' => SettingsSection::OPERATIONS,
        'inspection_task_category_id' => SettingsSection::OPERATIONS,
        'maintenance_team_id' => SettingsSection::OPERATIONS,
        'maintenance_task_category_id' => SettingsSection::OPERATIONS,
    ];

    /**
     * Display a listing of the resource.
     */
    public function index(HotelListRequest $request)
    {
        $this->authorize('viewAny', Hotel::class);

        // Hotel isn't scoped by BelongsToHotel, and EnsureNotSuspended has
        // already taken suspended hotels out of this list.
        $hotelIds = TenantContext::hotelIds();
        $query = Hotel::query()->when($hotelIds !== null, fn ($query) => $query->whereIn('hotels.id', $hotelIds));

        $hotels = GenericQuery::apply($query, $request);

        return apiResponse(__('Hotels fetched successfully.'), 200, $request->showsFullRecords()
            ? HotelResource::collection($hotels)
            : HotelSummaryResource::collection($hotels));
    }

    /**
     * Display the specified resource.
     */
    public function show(Request $request, Hotel $hotel)
    {
        $this->authorize('view', $hotel);

        if ($this->refusedAsSuspended($hotel) && ! ImpersonatedRead::allows($request)) {
            return SuspendedResponse::forHotel($hotel);
        }

        return apiResponse(__('Hotel fetched successfully.'), 200, HotelResource::make($hotel->load(['setup' => fn ($query) => $query->withoutGlobalScope('hotel')])));
    }

    /**
     * Update the specified resource in storage: the hotel's own record (name,
     * contact details, address). Its settings moved to /api/settings in spec
     * 039 (FR-007), and each of them is refused here, naming its section.
     */
    public function update(GenericUpdateRequest $request, Hotel $hotel)
    {
        $this->authorize('update', $hotel);

        if ($this->refusedAsSuspended($hotel)) {
            return SuspendedResponse::forHotel($hotel);
        }

        $moved = [];

        foreach (array_intersect_key(self::MOVED_TO_SETTINGS, $request->all()) as $field => $section) {
            $moved[$field] = __('settings.errors.moved_field', ['field' => $field, 'section' => $section->label()]);
        }

        if ($moved !== []) {
            throw ValidationException::withMessages($moved);
        }

        $hotel->update(unsetAttributes($request->validated(), self::PLATFORM_ATTRIBUTES));

        return apiResponse(__('Hotel updated successfully.'), 200, HotelResource::make($hotel));
    }

    /**
     * Asked only after authorization, so a caller who can't reach a hotel gets
     * the normal answer and never learns it is suspended. A super admin's null
     * scope is never refused.
     */
    private function refusedAsSuspended(Hotel $hotel): bool
    {
        return TenantContext::hotelIds() !== null && $hotel->isSuspended();
    }
}
