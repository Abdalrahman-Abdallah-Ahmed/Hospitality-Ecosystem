<?php

namespace App\Http\Controllers\Tasks;

use App\Http\Controllers\Controller;
use App\Http\Requests\Generic\GenericIndexRequest;
use App\Http\Requests\Generic\GenericStoreRequest;
use App\Http\Requests\Generic\GenericUpdateRequest;
use App\Http\Resources\TeamResource;
use App\Models\Team;
use App\Models\User;
use App\Support\RequestRules\GenericQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class TeamController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(GenericIndexRequest $request)
    {
        $this->authorize('viewAny', Team::class);

        $query = Team::with(['hotel']);

        $teams = GenericQuery::apply($query, $request);

        return apiResponse(__('Teams fetched successfully.'), 200, TeamResource::collection($teams));
    }

    /**
     * Display the specified resource.
     */
    public function show(Team $team)
    {
        $this->authorize('view', $team);

        $team->load(['hotel', 'members']);

        return apiResponse(__('Team fetched successfully.'), 200, TeamResource::make($team));
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(GenericStoreRequest $request): JsonResponse
    {
        $this->authorize('create', Team::class);

        $validated = unsetAttributes($request->validated(), ['hotel_id']);

        $hotel = resolveHotel($request->user());
        if (! $hotel) {
            return apiResponse(__('You must belong to a hotel.'), 403);
        }

        if (Team::where('hotel_id', $hotel->id)->where('name', $validated['name'])->exists()) {
            throw ValidationException::withMessages([
                'name' => __('A team with this name already exists.'),
            ]);
        }

        $team = Team::create([...$validated, 'hotel_id' => $hotel->id]);

        return apiResponse(__('Team created successfully.'), 201, TeamResource::make($team->load(['hotel'])));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(GenericUpdateRequest $request, Team $team): JsonResponse
    {
        $this->authorize('update', $team);

        $validated = unsetAttributes($request->validated(), ['hotel_id']);

        if (
            array_key_exists('name', $validated)
            && Team::where('hotel_id', $team->hotel_id)
                ->where('name', $validated['name'])
                ->where('id', '!=', $team->id)
                ->exists()
        ) {
            throw ValidationException::withMessages([
                'name' => __('A team with this name already exists.'),
            ]);
        }

        $team->update($validated);

        return apiResponse(__('Team updated successfully.'), 200, TeamResource::make($team->load(['hotel'])));
    }

    /**
     * Add a member to the team.
     */
    public function addMember(Request $request, Team $team): JsonResponse
    {
        $this->authorize('update', $team);

        $validated = $request->validate([
            'user_id' => ['required', 'uuid', 'exists:users,id'],
        ]);

        if (invalidRelation($team->hotel, ['users' => $validated['user_id']])) {
            return apiResponse(__('The selected user does not belong to you.'), 403);
        }

        $user = User::find($validated['user_id']);

        if (! $user->isEmployee()) {
            return apiResponse(__('Only employees can be added to a team.'), 422);
        }

        $user->update(['team_id' => $team->id]);

        return apiResponse(__('Member added to the team successfully.'), 200, TeamResource::make($team->load(['hotel', 'members'])));
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Team $team)
    {
        $this->authorize('delete', $team);
        $team->delete();

        return apiResponse(__('Team deleted successfully.'), 200);
    }
}
