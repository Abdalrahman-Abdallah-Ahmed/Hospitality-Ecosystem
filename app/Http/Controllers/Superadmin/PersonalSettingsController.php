<?php

namespace App\Http\Controllers\Superadmin;

use App\Http\Controllers\Concerns\SavesPersonalSettings;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Localization\Locale;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * A super admin's own language (spec 053). Their token is refused on the hotel
 * routes, so the personal settings there are out of reach.
 */
class PersonalSettingsController extends Controller
{
    use SavesPersonalSettings;

    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'language' => ['present', 'nullable', 'string', Rule::in(Locale::SUPPORTED)],
        ]);

        /** @var User $user */
        $user = $request->user();
        $user->forceFill(['locale' => $validated['language']]);
        $this->saveOwnSettings($user);

        return apiResponse(__('Personal settings updated successfully.'), 200, [
            'locale' => $user->preferredLocale(),
            'locale_choice' => $user->locale,
        ]);
    }
}
