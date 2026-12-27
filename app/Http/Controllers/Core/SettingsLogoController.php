<?php

namespace App\Http\Controllers\Core;

use App\Http\Controllers\Controller;
use App\Models\Hotel;
use App\Models\HotelGroup;
use App\Services\Settings\SettingsSectionView;
use App\Services\Settings\SettingsWriter;
use App\Support\Settings\AccountSettings;
use App\Support\Settings\HotelSettings;
use App\Support\Settings\SettingsCatalog;
use App\Support\Settings\SettingsSection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * A section's logo (spec 039): `general` (branding) and `invoice`, at hotel or
 * account level. The file goes to the private disk; the path is written by the
 * server, never by the client (the catalogue prohibits it in a PATCH).
 */
class SettingsLogoController extends Controller
{
    public function __construct(
        private readonly SettingsWriter $writer,
        private readonly SettingsSectionView $view,
    ) {}

    public function store(Request $request, string $level, string $section): JsonResponse
    {
        [$subject, $section] = $this->target($request, $level, $section);

        $request->validate([
            'logo' => ['required', 'file', 'image', 'mimes:png,jpg,jpeg,webp', 'max:2048', 'dimensions:min_width=200,min_height=200'],
        ]);

        // A new name each time, so the stored logo is never overwritten before
        // the write succeeds; the file that loses is deleted either way.
        $previous = $this->storedLogo($subject, $section);
        $file = $request->file('logo');
        $path = $file->storeAs(
            "settings/{$level}/{$subject->getKey()}",
            "{$section->value}-logo-".Str::lower(Str::random(12)).".{$file->extension()}",
            'local',
        );

        try {
            $this->writer->update($subject, $section, Arr::undot([$this->logoKey($section) => $path]), fromServer: true);
        } catch (Throwable $e) {
            Storage::disk('local')->delete($path);

            throw $e;
        }

        if ($previous && $previous !== $path) {
            Storage::disk('local')->delete($previous);
        }

        return $this->respond($request, $subject, $section);
    }

    public function destroy(Request $request, string $level, string $section): JsonResponse
    {
        [$subject, $section] = $this->target($request, $level, $section);

        if ($stored = $this->storedLogo($subject, $section)) {
            Storage::disk('local')->delete($stored);
        }

        $this->writer->update($subject, $section, [], [$this->logoKey($section)]);

        return $this->respond($request, $subject, $section);
    }

    /** @return array{0: Hotel|HotelGroup, 1: SettingsSection} */
    private function target(Request $request, string $level, string $value): array
    {
        $section = SettingsSection::tryFrom($value);
        abort_unless(in_array($level, ['hotel', 'account'], true), 404);
        abort_unless(in_array($section, [SettingsSection::GENERAL, SettingsSection::INVOICE], true), 404);

        $hotel = resolveHotel($request->user()) ?? abort(403);

        if ($level === 'hotel') {
            $this->authorize('update', [$section, $hotel]);

            return [$hotel, $section];
        }

        $account = HotelGroup::find($hotel->hotel_group_id) ?? abort(403);
        $this->authorize('updateAccount', [$section, $account]);

        return [$account, $section];
    }

    /** The logo path stored at the subject's own level, if any. */
    private function storedLogo(Hotel|HotelGroup $subject, SettingsSection $section): ?string
    {
        $key = "{$section->value}.{$this->logoKey($section)}";

        return $subject instanceof Hotel ? HotelSettings::for($subject)->own($key) : AccountSettings::for($subject)->get($key);
    }

    /** Where the section keeps its logo: the catalogue's server-only key. */
    private function logoKey(SettingsSection $section): string
    {
        foreach (SettingsCatalog::fields($section) as $field) {
            if ($key = $field->serverOnlyKey()) {
                return $key;
            }
        }

        abort(404);
    }

    private function respond(Request $request, Hotel|HotelGroup $subject, SettingsSection $section): JsonResponse
    {
        $body = $subject instanceof Hotel
            ? $this->view->hotel($subject->refresh(), $section)
            : $this->view->account($subject->refresh(), $section, $request->user());

        return apiResponse(__('Logo updated successfully.'), 200, $body);
    }
}
