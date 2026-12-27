<?php

namespace App\Support\Setup;

use App\Enums\RoomNumberingFormat;
use Illuminate\Validation\ValidationException;

/**
 * Numbers the rooms a setup creates (spec 033, Room numbering). Pure: the
 * taken numbers come in, so the preview and the apply run the same code and
 * always agree (FR-025, research R11).
 *
 * Rooms are numbered grouped by room type, in the order given. A taken
 * number is skipped and numbering carries on with the next one.
 *
 * @phpstan-type PlannedRoom array{key: string, room_number: string, floor: string|null, building: string|null}
 */
class RoomNumberPlanner
{
    /**
     * Each format's settings, with defaults and limits, as the catalog
     * endpoint shows them.
     *
     * @return array<string, array<string, array<string, mixed>>>
     */
    public static function formats(): array
    {
        return [
            RoomNumberingFormat::AUTOMATIC->value => [],
            RoomNumberingFormat::SEQUENCE->value => [
                'start' => ['default' => 1, 'min' => 1, 'max' => 99999],
                'pad' => ['default' => 0, 'options' => [0, 2, 3]],
            ],
            RoomNumberingFormat::BY_FLOOR->value => [
                'first_floor' => ['default' => 1, 'min' => 0, 'max' => 99],
                'per_floor' => ['default' => 20, 'min' => 1, 'max' => 99],
            ],
            RoomNumberingFormat::TYPE_PREFIX->value => [
                'codes' => ['pattern' => '^[A-Z]{1,5}$', 'default_from' => 'room_types[].prefix_code'],
                'pad' => ['default' => 2, 'options' => [0, 2, 3]],
            ],
            RoomNumberingFormat::BUILDING_BLOCK->value => [
                'first_block' => ['default' => 'A', 'pattern' => '^[A-Z]$'],
                'per_block' => ['default' => 20, 'min' => 1, 'max' => 999],
            ],
        ];
    }

    /**
     * @param  list<array{key: string, count: int}>  $ordered  room types in catalog order
     * @param  array<string, mixed>  $settings
     * @param  array<string, string>  $defaultCodes  room type key => catalog prefix code
     * @param  list<string>  $taken  numbers the hotel already uses
     * @return array{rooms: list<PlannedRoom>, skipped: list<string>}
     *
     * @throws ValidationException
     */
    public function plan(array $ordered, RoomNumberingFormat $format, array $settings, array $defaultCodes, array $taken): array
    {
        $ordered = array_values(array_filter($ordered, fn (array $line) => $line['count'] > 0));
        $settings = $this->settings($format, $settings, $ordered, $defaultCodes);
        $taken = array_flip($taken);

        $rooms = [];
        $skipped = [];
        $next = $this->sequence($format, $settings);

        foreach ($ordered as $line) {
            for ($made = 0; $made < $line['count'];) {
                $slot = $next($line['key']);

                if (isset($taken[$slot['room_number']])) {
                    $skipped[] = $slot['room_number'];

                    continue;
                }

                $taken[$slot['room_number']] = true;
                $rooms[] = ['key' => $line['key'], ...$slot];
                $made++;
            }
        }

        return ['rooms' => $rooms, 'skipped' => $skipped];
    }

    /**
     * The next slot for a room of the given type, as a closure over the
     * format's counters.
     *
     * @param  array<string, mixed>  $settings
     * @return callable(string): array{room_number: string, floor: string|null, building: string|null}
     */
    private function sequence(RoomNumberingFormat $format, array $settings): callable
    {
        return match ($format) {
            RoomNumberingFormat::AUTOMATIC, RoomNumberingFormat::SEQUENCE => $this->simple($settings['start'], $settings['pad']),
            RoomNumberingFormat::BY_FLOOR => $this->byFloor($settings['first_floor'], $settings['per_floor']),
            RoomNumberingFormat::TYPE_PREFIX => $this->typePrefix($settings['codes'], $settings['pad']),
            RoomNumberingFormat::BUILDING_BLOCK => $this->byBlock($settings['first_block'], $settings['per_block']),
        };
    }

    private function simple(int $start, int $pad): callable
    {
        $n = $start;

        return function () use (&$n, $pad): array {
            return self::slot(self::pad($n++, $pad));
        };
    }

    private function byFloor(int $floor, int $perFloor): callable
    {
        $index = 0;

        return function () use (&$floor, &$index, $perFloor): array {
            if (++$index > $perFloor) {
                $floor++;
                $index = 1;
            }

            if ($floor > 99) {
                throw ValidationException::withMessages([
                    'numbering.settings.per_floor' => __('These rooms need more than 99 floors. Raise the rooms per floor.'),
                ]);
            }

            return self::slot(sprintf('%d%02d', $floor, $index), floor: (string) $floor);
        };
    }

    /**
     * @param  array<string, string>  $codes
     */
    private function typePrefix(array $codes, int $pad): callable
    {
        $counters = [];

        return function (string $key) use (&$counters, $codes, $pad): array {
            $counters[$key] = ($counters[$key] ?? 0) + 1;

            return self::slot($codes[$key].'-'.self::pad($counters[$key], $pad));
        };
    }

    private function byBlock(string $block, int $perBlock): callable
    {
        $index = 0;

        return function () use (&$block, &$index, $perBlock): array {
            if (++$index > $perBlock) {
                $block = chr(ord($block) + 1);
                $index = 1;
            }

            if ($block > 'Z') {
                throw ValidationException::withMessages([
                    'numbering.settings.per_block' => __('These rooms need more blocks than A to Z. Raise the rooms per block.'),
                ]);
            }

            return self::slot($block.'-'.(100 + $index), building: $block);
        };
    }

    /**
     * The format's settings with defaults filled in, checked against its
     * limits.
     *
     * @param  array<string, mixed>  $given
     * @param  list<array{key: string, count: int}>  $ordered
     * @param  array<string, string>  $defaultCodes
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function settings(RoomNumberingFormat $format, array $given, array $ordered, array $defaultCodes): array
    {
        if ($format === RoomNumberingFormat::AUTOMATIC) {
            return ['start' => 101, 'pad' => 0];
        }

        $errors = [];
        $settings = [];

        foreach (self::formats()[$format->value] as $name => $rule) {
            if ($name === 'codes') {
                continue;
            }

            $value = $given[$name] ?? $rule['default'];
            $field = "numbering.settings.{$name}";
            $label = __("words.numbering.{$name}");

            if (isset($rule['options']) && ! in_array($value, $rule['options'], true)) {
                $errors[$field] = __('The :name must be one of :options.', ['name' => $label, 'options' => implode(', ', $rule['options'])]);
            } elseif (isset($rule['min']) && (! is_int($value) || $value < $rule['min'] || $value > $rule['max'])) {
                $errors[$field] = __('The :name must be a whole number from :min to :max.', ['name' => $label, 'min' => $rule['min'], 'max' => $rule['max']]);
            } elseif (isset($rule['pattern']) && (! is_string($value) || ! preg_match('/'.$rule['pattern'].'/', $value))) {
                $errors[$field] = __('The :name must be one capital letter.', ['name' => $label]);
            }

            $settings[$name] = $value;
        }

        if ($format === RoomNumberingFormat::TYPE_PREFIX) {
            $settings['codes'] = [];
            $givenCodes = is_array($given['codes'] ?? null) ? $given['codes'] : [];

            foreach ($ordered as $line) {
                $code = $givenCodes[$line['key']] ?? $defaultCodes[$line['key']];

                if (! is_string($code) || ! preg_match('/^[A-Z]{1,5}$/', $code)) {
                    $errors["numbering.settings.codes.{$line['key']}"] = __('A code is one to five capital letters.');
                } elseif (in_array($code, $settings['codes'], true)) {
                    $errors["numbering.settings.codes.{$line['key']}"] = __('The code :code is already used by another room type.', ['code' => $code]);
                }

                $settings['codes'][$line['key']] = $code;
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $settings;
    }

    private static function pad(int $n, int $pad): string
    {
        return $pad > 0 ? str_pad((string) $n, $pad, '0', STR_PAD_LEFT) : (string) $n;
    }

    /**
     * @return array{room_number: string, floor: string|null, building: string|null}
     */
    private static function slot(string $number, ?string $floor = null, ?string $building = null): array
    {
        return ['room_number' => $number, 'floor' => $floor, 'building' => $building];
    }
}
