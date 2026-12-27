<?php

namespace App\Http\Controllers\Core;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\UpdateSettingsRequest;
use App\Models\HotelGroup;
use App\Services\Settings\SettingsSectionView;
use App\Services\Settings\SettingsWriter;
use App\Support\Settings\SettingsSection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The account level of the settings (spec 039, FR-002): the account's admins
 * read it, the owner alone changes it. The account is the one of the hotel
 * the request works in.
 */
class AccountSettingsController extends Controller
{
    public function __construct(
        private readonly SettingsWriter $writer,
        private readonly SettingsSectionView $view,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $account = $this->account($request);
        $this->authorize('viewAccount', [SettingsSection::GENERAL, $account]);

        $sections = [];

        foreach (SettingsSection::forLevel('account') as $section) {
            $sections[$section->value] = $this->view->account($account, $section, $request->user())->resolve();
        }

        return apiResponse(__('Account settings fetched successfully.'), 200, [
            'sections' => $sections,
            'can_update' => $request->user()->can('updateAccount', [SettingsSection::GENERAL, $account]),
        ]);
    }

    public function show(Request $request, string $section): JsonResponse
    {
        $account = $this->account($request);
        $section = $this->section($section);
        $this->authorize('viewAccount', [$section, $account]);

        return apiResponse(__('Account settings fetched successfully.'), 200, $this->view->account($account, $section, $request->user()));
    }

    public function update(UpdateSettingsRequest $request, string $section): JsonResponse
    {
        $account = $this->account($request);
        $section = $this->section($section);
        $this->authorize('updateAccount', [$section, $account]);

        $this->writer->update($account, $section, $request->values(), $request->resetKeys());

        return apiResponse(__('Account settings updated successfully.'), 200, $this->view->account($account->refresh(), $section, $request->user()));
    }

    private function account(Request $request): HotelGroup
    {
        // Read fresh: a loaded relation can predate a change made in this request's session.
        $accountId = resolveHotel($request->user())?->hotel_group_id;

        return ($accountId ? HotelGroup::find($accountId) : null) ?? abort(403);
    }

    private function section(string $value): SettingsSection
    {
        $section = SettingsSection::tryFrom($value);

        abort_unless($section?->hasLevel('account'), 404);

        return $section;
    }
}
