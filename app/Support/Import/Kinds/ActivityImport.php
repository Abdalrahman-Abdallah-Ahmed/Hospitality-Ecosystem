<?php

namespace App\Support\Import\Kinds;

use App\Enums\ActivityAudience;
use App\Enums\ImportKind;
use App\Enums\PriceBasis;
use App\Http\Requests\Concerns\ValidatesActivityPitchingAttributes;
use App\Models\Activity;
use App\Models\ActivityCategory;
use App\Models\Hotel;
use App\Models\User;
use App\Services\ActivityBookings;
use App\Support\Audit\EventLogger;
use App\Support\Import\AmountParser;
use App\Support\Import\DateParser;
use App\Support\Import\SheetReader;

/**
 * Activities from a file (spec 055). A row changes the hotel's activity with
 * that name, or adds one. Prices are in the hotel's main currency. Opening hours
 * and closed periods do not fit a cell, so they are never touched.
 */
class ActivityImport extends KindImport
{
    use ValidatesActivityPitchingAttributes;

    /** How yes and no may be written, as SheetReader::normalizeHeader() returns it. */
    private const YES = ['1', 'yes', 'y', 'true', 'active', 'نعم', 'نشط', 'مفعل'];

    private const NO = ['0', 'no', 'n', 'false', 'inactive', 'لا', 'غير_نشط', 'غير_مفعل'];

    public function __construct(private readonly ActivityBookings $bookings) {}

    public function kind(): string
    {
        return ImportKind::ACTIVITIES->value;
    }

    public function fields(): array
    {
        return [
            new ImportField('name', required: true),
            new ImportField('price', requiredForNew: true, format: ImportField::AMOUNT),
            new ImportField('category', list: true),
            new ImportField('description'),
            new ImportField('price_basis'),
            new ImportField('is_active'),
            new ImportField('available_from', format: ImportField::DATE),
            new ImportField('available_until', format: ImportField::DATE),
            new ImportField('audience'),
            new ImportField('duration_days'),
            new ImportField('daily_capacity'),
        ];
    }

    public function options(Hotel $hotel, string $field): array
    {
        return $this->hotelNames(ActivityCategory::class, $hotel);
    }

    public function check(ImportInput $input): CheckedRows
    {
        $out = new CheckedRows;
        // Two categories may share a name; the matcher then asks which is meant.
        $out->names = $matcher = new NameMatcher('category', $this->options($input->hotel, 'category'), $input);
        $existing = Activity::withoutGlobalScope('hotel')->where('hotel_id', $input->hotel->id)->get()
            ->groupBy(fn (Activity $activity) => NameMatcher::key((string) $activity->name));
        $rules = $this->withPitchingAttributeRules($this->columnRules(Activity::class, ['name', 'description', 'duration_days', 'daily_capacity']));
        $currency = $input->hotel->mainCurrency();

        $names = array_map(fn (array $row) => $this->text($row['name'] ?? null), $input->rows);
        $keys = array_map(fn (?string $name) => $name === null ? null : NameMatcher::key($name), $names);
        $this->refuseRepeated($out, $keys, 'name', __('This activity is in the file more than once.'));

        foreach ($input->rows as $row => $cells) {
            $values = $this->values($out, $row, $cells, $input, $currency, $matcher);
            $this->validate($out, $row, ['name' => $names[$row], ...$values], $rules);

            if ($keys[$row] === null) {
                $out->error($row, 'name', __('Enter the name of the activity.'));

                continue;
            }

            $found = $existing->get($keys[$row])?->all() ?? [];

            if (count($found) > 1) {
                $out->error($row, 'name', __('Your hotel has more than one activity with this name, so the row could mean either.'));
            } elseif ($found === [] && $this->text($cells['price'] ?? null) === null) {
                $out->error($row, 'price', __('A new activity needs a price. Write 0 if it is free.'));
            }

            // Its name is how the activity was found, so its own spelling stays.
            $activity = isset($found[0]) ? $found[0]->fill($values) : new Activity([
                'is_active' => true,
                'currency' => $currency,
                'name' => $names[$row],
                ...$values,
                'hotel_id' => $input->hotel->id,
            ]);

            if ($activity->available_from && $activity->available_until && $activity->available_until->lt($activity->available_from)) {
                $out->error($row, 'available_until', __('The available until date must be on or after the available from date.'));
            }

            if (! $out->isWrong($row)) {
                $out->keep($activity);
            }
        }

        // Hours are not in the import, so no new activity has any.
        $out->extra = ['without_hours' => $out->added];

        return $out;
    }

    public function write(Hotel $hotel, User $user, CheckedRows $rows): array
    {
        $affected = 0;

        foreach ($rows->writes as $activity) {
            $isNew = ! $activity->exists;
            $activity->save();

            // Staff are told how many bookings no longer fit; nothing about them
            // changes (spec 048). A booking has one activity, so none is counted twice.
            if (! $isNew) {
                $affected += $this->bookings->noLongerFitting($activity)?->count() ?? 0;
            }
        }

        EventLogger::record($hotel, 'activities_imported', changes: $rows->counts());

        return ['bookings_affected' => $affected];
    }

    /**
     * The row's values, only for the cells that have one: an empty cell never
     * clears what is stored.
     *
     * @param  array<string, mixed>  $cells
     * @return array<string, mixed>
     */
    private function values(CheckedRows $out, int $row, array $cells, ImportInput $input, string $currency, NameMatcher $matcher): array
    {
        $values = [];
        $filled = fn (string $field) => $this->text($cells[$field] ?? null) !== null;

        if ($filled('price')) {
            $values['price'] = AmountParser::price($cells['price'], $currency, $input->decimalMark);
            // Said outright: an activity still priced in the hotel's earlier
            // currency moves to this one, also when the number is the same.
            $values['currency'] = $currency;

            if ($values['price'] === null) {
                $out->error($row, 'price', __('The price must be zero or more in :currency, written like :example.', [
                    'currency' => $currency,
                    'example' => $input->decimalMark->example(),
                ]));
            }
        }

        $category = $this->text($cells['category'] ?? null);
        $categoryId = $input->defaults['category'] ?? null;
        if ($category !== null && ($categoryId = $matcher->match($category)) === null) {
            $out->error($row, 'category', __('There is no single activity category called ":name". Match it to one of yours, or add it first.', ['name' => $category]));
        }
        if ($categoryId !== null) {
            $values['category_id'] = $categoryId;
        }

        if ($filled('description')) {
            $values['description'] = $this->text($cells['description']);
        }

        foreach (['price_basis' => PriceBasis::class, 'audience' => ActivityAudience::class] as $field => $enum) {
            if ($filled($field) && ($choice = $this->choice($out, $row, $field, $enum, $cells[$field])) !== null) {
                $values[$field] = $choice;
            }
        }

        // false is a value, although it reads as an empty text.
        if ($filled('is_active') || ($cells['is_active'] ?? null) === false) {
            $values['is_active'] = $this->yesOrNo($out, $row, $cells['is_active']);
        }

        foreach (['available_from', 'available_until'] as $field) {
            if ($filled($field)) {
                $date = DateParser::parse($cells[$field], $input->dateOrder);
                $values[$field] = $date?->toDateString();

                if ($date === null) {
                    $out->error($row, $field, __(':field must be a date, written like 2026-12-25.', ['field' => $this->label($field)]));
                }
            }
        }

        foreach (['duration_days', 'daily_capacity'] as $field) {
            if ($filled($field)) {
                $number = $this->integer($cells[$field]);
                $values[$field] = is_int($number) ? $number : null;

                if (! is_int($number)) {
                    $out->error($row, $field, __(':field must be a whole number.', ['field' => $this->label($field)]));
                }
            }
        }

        return $values;
    }

    private function yesOrNo(CheckedRows $out, int $row, mixed $raw): ?bool
    {
        $value = is_bool($raw) ? (string) (int) $raw : SheetReader::normalizeHeader($this->text($raw));

        if (in_array($value, self::YES, true) || in_array($value, self::NO, true)) {
            return in_array($value, self::YES, true);
        }

        $out->error($row, 'is_active', __(':field must be yes or no.', ['field' => $this->label('is_active')]));

        return null;
    }
}
