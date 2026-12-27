<?php

namespace App\Http\Requests\Setup;

use App\Enums\PropertyPreset;
use App\Enums\RoomNumberingFormat;
use App\Support\Setup\PresetCatalog;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * A setup plan: the chosen preset, the items left out, and the rooms to add
 * with their numbering (spec 033 FR-009, FR-020–FR-026, FR-034). The apply
 * request adds the answers. Numbering settings are checked by
 * RoomNumberPlanner, which owns their limits.
 */
class RoomPreviewRequest extends FormRequest
{
    public const ROOMS_PER_TYPE = 500;

    public const ROOMS_TOTAL = 1000;

    /** The largest base_price a room type holds: decimal(10,2). */
    public const MAX_PRICE = 99999999.99;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'preset' => ['required', Rule::enum(PropertyPreset::class)],
            'exclude' => ['nullable', 'array'],
            'exclude.*' => ['string', 'distinct'],
            'rooms' => ['nullable', 'array'],
            'rooms.*.key' => ['required', 'string', 'distinct'],
            'rooms.*.count' => ['required', 'integer', 'min:0', 'max:'.self::ROOMS_PER_TYPE],
            'rooms.*.price' => ['nullable', 'numeric', 'min:0', 'max:'.self::MAX_PRICE],
            'numbering' => ['nullable', 'array'],
            'numbering.format' => ['nullable', Rule::enum(RoomNumberingFormat::class)],
            'numbering.settings' => ['nullable', 'array'],
        ];
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $preset = PresetCatalog::get(PropertyPreset::from($this->input('preset')));
            $keys = self::itemKeys($preset);
            $exclude = $this->input('exclude', []) ?? [];

            foreach ($exclude as $i => $key) {
                if (! in_array($key, $keys, true)) {
                    $validator->errors()->add("exclude.{$i}", __('The item :key is not part of this preset.', ['key' => $key]));
                }
            }

            $roomTypeKeys = array_column($preset['room_types'], 'key');
            $total = 0;

            foreach ($this->input('rooms', []) ?? [] as $i => $line) {
                $total += (int) $line['count'];

                // A left-out room type is refused by HotelSetupService, which
                // knows whether the hotel already has it (then it can't be left out).
                if (! in_array($line['key'], $roomTypeKeys, true)) {
                    $validator->errors()->add("rooms.{$i}.key", __('The room type :key is not part of this preset.', ['key' => $line['key']]));
                }
            }

            if ($total > self::ROOMS_TOTAL) {
                $validator->errors()->add('rooms', trans_choice('At most :count rooms can be added at once.', self::ROOMS_TOTAL));
            }

            if ($total > 0 && ! $this->input('numbering.format')) {
                $validator->errors()->add('numbering.format', __('Choose how to number the rooms.'));
            }
        }];
    }

    /**
     * Every item key of a preset.
     *
     * @param  array<string, mixed>  $preset
     * @return list<string>
     */
    public static function itemKeys(array $preset): array
    {
        $keys = [];

        foreach (['room_types', 'staff_roles', 'activity_categories'] as $kind) {
            array_push($keys, ...array_column($preset[$kind], 'key'));
        }

        foreach ($preset['teams'] as $team) {
            $keys[] = $team['key'];
            array_push($keys, ...array_column($team['task_categories'], 'key'));
        }

        return $keys;
    }
}
