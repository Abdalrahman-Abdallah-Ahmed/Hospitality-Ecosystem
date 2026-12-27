<?php

namespace App\Http\Controllers\Core;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\UpdateSettingsRequest;
use App\Models\Hotel;
use App\Services\Settings\SettingsSectionView;
use App\Services\Settings\SettingsWriter;
use App\Support\Settings\SettingsSection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * The settings of the hotel the request works in (spec 039, spec 025). Each
 * section is gated by its own permission through SettingsPolicy; no hotel id
 * is ever taken from the client.
 */
class HotelSettingsController extends Controller
{
    public function __construct(
        private readonly SettingsWriter $writer,
        private readonly SettingsSectionView $view,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $hotel = $this->hotel($request);
        $sections = [];
        $permissions = [];

        foreach (SettingsSection::forLevel('hotel') as $section) {
            $permissions[$section->value] = [
                'view' => Gate::allows('view', [$section, $hotel]),
                'update' => Gate::allows('update', [$section, $hotel]),
            ];

            if ($permissions[$section->value]['view']) {
                $sections[$section->value] = $this->view->hotel($hotel, $section)->resolve();
            }
        }

        abort_if($sections === [], 403);

        return apiResponse(__('Settings fetched successfully.'), 200, ['sections' => $sections, 'permissions' => $permissions]);
    }

    public function show(Request $request, string $section): JsonResponse
    {
        $hotel = $this->hotel($request);
        $section = $this->section($section);
        $this->authorize('view', [$section, $hotel]);

        return apiResponse(__('Settings fetched successfully.'), 200, $this->view->hotel($hotel, $section));
    }

    public function update(UpdateSettingsRequest $request, string $section): JsonResponse
    {
        $hotel = $this->hotel($request);
        $section = $this->section($section);
        $this->authorize('update', [$section, $hotel]);

        $this->writer->update($hotel, $section, $request->values(), $request->resetKeys());

        return apiResponse(__('Settings updated successfully.'), 200, $this->view->hotel($hotel->refresh(), $section));
    }

    private function hotel(Request $request): Hotel
    {
        return resolveHotel($request->user()) ?? abort(403);
    }

    private function section(string $value): SettingsSection
    {
        $section = SettingsSection::tryFrom($value);

        abort_unless($section?->hasLevel('hotel'), 404);

        return $section;
    }
}
