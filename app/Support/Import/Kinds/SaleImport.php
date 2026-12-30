<?php

namespace App\Support\Import\Kinds;

use App\Enums\ImportKind;
use App\Enums\SaleCategory;
use App\Models\Booking;
use App\Models\Hotel;
use App\Models\Sale;
use App\Models\User;
use App\Services\Sales\SaleService;
use App\Support\Import\AmountParser;
use App\Support\Import\DateTimeParser;
use App\Support\Import\SheetReader;
use App\Support\Localization\Labels;
use App\Support\Money\Currencies;
use App\Support\Stays\RoomOccupancy;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Sales from a file (spec 049, any spreadsheet since spec 055). A receipt
 * already imported is skipped; a sale is never changed. A value that could mean
 * two things is an error, never a guess.
 *
 * Receipts, rooms, stays and bookings are loaded once for the whole file.
 */
class SaleImport extends KindImport
{
    public function __construct(private readonly SaleService $sales) {}

    public function kind(): string
    {
        return ImportKind::SALES->value;
    }

    public function fields(): array
    {
        return [
            new ImportField('receipt_number', required: true),
            new ImportField('item', required: true),
            new ImportField('category', required: true, list: true),
            new ImportField('amount', required: true, format: ImportField::AMOUNT),
            // Either the one, or the two after it: mapProblems().
            new ImportField('time', format: ImportField::DATE),
            new ImportField('date', format: ImportField::DATE),
            new ImportField('clock_time'),
            new ImportField('currency'),
            new ImportField('room_number'),
            new ImportField('booking_code'),
        ];
    }

    public function options(Hotel $hotel, string $field): array
    {
        $options = [];
        foreach (SaleCategory::typed() as $category) {
            $options[$category->value] = Labels::enum($category);
        }

        return $options;
    }

    public function mapProblems(array $mapped): array
    {
        $one = in_array('time', $mapped, true);
        $two = array_intersect(['date', 'clock_time'], $mapped);

        return match (true) {
            $one && $two !== [], ! $one && count($two) < 2 => [__('Map a column to :time, or one to :date and one to :clock.', [
                'time' => $this->label('time'),
                'date' => $this->label('date'),
                'clock' => $this->label('clock_time'),
            ])],
            default => [],
        };
    }

    public function check(ImportInput $input): CheckedRows
    {
        $out = new CheckedRows;
        $own = [];
        foreach (self::enumNames(SaleCategory::class) as $name => $category) {
            $own[] = [(string) $name, $category->value];
        }
        $out->names = new NameMatcher('category', $this->options($input->hotel, 'category'), $input, $own, SheetReader::normalizeHeader(...));

        $receipts = array_map(fn (array $values) => $this->identifier($values['receipt_number'] ?? null), $input->rows);
        $imported = Sale::withoutGlobalScope('hotel')
            ->where('hotel_id', $input->hotel->id)
            ->whereIn('receipt_number', array_values(array_filter($receipts, fn ($receipt) => $receipt !== null)))
            ->pluck('receipt_number')
            ->flip();

        $this->refuseRepeated(
            $out,
            array_filter($receipts, fn (?string $receipt) => $receipt !== null && ! $imported->has($receipt)),
            'receipt_number',
            fn (string $receipt) => __('Receipt :receipt is in the file more than once.', ['receipt' => $receipt]),
        );

        $parsed = [];
        foreach ($input->rows as $row => $values) {
            $receipt = $receipts[$row];

            if ($receipt !== null && $imported->has($receipt)) {
                $out->skipped++;

                continue;
            }

            if ($receipt === null) {
                $out->error($row, 'receipt_number', __('Enter the receipt number, formatted as text.'));
            } elseif (mb_strlen($receipt) > 100) {
                $out->error($row, 'receipt_number', __('The receipt number is longer than 100 characters.'));
            }

            $parsed[$row] = ['receipt_number' => $receipt, ...$this->fieldsOf($out, $row, $values, $input)];
        }

        $this->link($out, $input->hotel, $parsed);

        $out->added = count($out->writes);
        $out->extra = ['matched_to_guests' => count(array_filter(array_column($out->writes, 'guest_id')))];

        return $out;
    }

    /** SaleService records the import's one event and its usage. */
    public function write(Hotel $hotel, User $user, CheckedRows $rows): array
    {
        $this->sales->import($hotel, $user, $rows->writes, $rows->skipped);

        return [];
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function fieldsOf(CheckedRows $out, int $row, array $values, ImportInput $input): array
    {
        $hotel = $input->hotel;
        $item = trim((string) ($values['item'] ?? ''));
        if ($item === '' || mb_strlen($item) > 255) {
            $out->error($row, 'item', $item === '' ? __('Enter what was sold.') : __('The item is longer than 255 characters.'));
        }

        $name = $this->text($values['category'] ?? null);
        $category = $input->defaults['category'] ?? ($name === null ? null : $out->names->match($name));
        if ($category === null) {
            $out->error($row, 'category', __('The category must be one of: :categories.', ['categories' => SaleCategory::list()]));
        } elseif ($category === SaleCategory::ROOMS->value) {
            $out->error($row, 'category', SaleCategory::roomsRefusal());
        }

        $amount = AmountParser::money($values['amount'] ?? null, $input->decimalMark);
        if ($amount === null) {
            $out->error($row, 'amount', __('The amount must be above zero and written like :example.', ['example' => $input->decimalMark->example()]));
        }

        $soldAt = $this->soldAt($values, $input);
        $timeField = array_key_exists('time', $values) ? 'time' : 'date';
        if ($soldAt === null) {
            $out->error($row, $timeField, __('Write the date and time like 2026-12-25 14:30.'));
        } elseif ($soldAt->isFuture()) {
            $out->error($row, $timeField, __('The time of sale cannot be in the future.'));
        }

        $currency = strtoupper(trim((string) ($values['currency'] ?? ''))) ?: null;
        if ($currency !== null && ! preg_match('/^[A-Z]{3}$/', $currency)) {
            $out->error($row, 'currency', __('The currency must be three letters, like USD.'));
        } elseif ($currency !== null && blank($values['booking_code'] ?? null) && ! $hotel->acceptsCurrency($currency)) {
            // A booking's own currency is checked against the booking instead.
            $out->error($row, 'currency', Currencies::message($currency));
        }

        return [
            'item' => $item,
            'category' => $category,
            'amount' => $amount,
            'sold_at' => $soldAt,
            'currency' => $currency,
            'room_number' => $this->identifier($values['room_number'] ?? null),
            'booking_code' => ($code = $this->identifier($values['booking_code'] ?? null)) === null ? null : strtoupper($code),
        ];
    }

    /** @param array<string, mixed> $values */
    private function soldAt(array $values, ImportInput $input): ?CarbonImmutable
    {
        return array_key_exists('time', $values)
            ? DateTimeParser::parse($values['time'], $input->dateOrder, $input->hotel->timezone)
            : DateTimeParser::combine($values['date'] ?? null, $values['clock_time'] ?? null, $input->dateOrder, $input->hotel->timezone);
    }

    /**
     * Finds each row's room, guest and booking.
     *
     * @param  array<int, array<string, mixed>>  $parsed
     */
    private function link(CheckedRows $out, Hotel $hotel, array $parsed): void
    {
        $times = array_filter(array_column($parsed, 'sold_at'));
        $occupancy = RoomOccupancy::forPeriod($hotel, $times ? min($times) : now(), $times ? max($times) : now());
        $codes = array_count_values(array_filter(array_column($parsed, 'booking_code')));
        $bookings = $this->bookings($hotel, array_map(strval(...), array_keys($codes)));

        foreach ($parsed as $row => $sale) {
            ['room_number' => $roomNumber, 'booking_code' => $code, 'sold_at' => $soldAt] = $sale;
            $roomId = $roomNumber === null ? null : $occupancy->roomId($roomNumber);
            $stay = null;
            $booking = null;

            if ($roomNumber !== null && $roomId === null) {
                $out->error($row, 'room_number', __('There is no room :room.', ['room' => $roomNumber]));
            } elseif ($roomNumber !== null && $soldAt !== null) {
                $stay = $occupancy->stayIn($roomNumber, $soldAt);
            }

            if ($code !== null) {
                $booking = $bookings->get($code);
                $this->checkBooking($out, $row, $code, $codes[$code], $booking, $sale['currency']);

                if ($booking !== null && $roomId === null && $booking->stay !== null && $soldAt !== null) {
                    $roomId = $occupancy->roomIdAt($booking->stay, $soldAt);
                }
            }

            if ($out->isWrong($row)) {
                continue;
            }

            $out->writes[] = [
                'receipt_number' => $sale['receipt_number'],
                'item' => $sale['item'],
                'category' => $sale['category'],
                'amount' => $sale['amount'],
                'currency' => $sale['currency'] ?? $booking?->currency ?? $hotel->currency,
                'sold_at' => $soldAt?->utc(),
                'room_id' => $roomId,
                // The booking says who paid, whatever room is on the receipt.
                'stay_id' => $booking ? $booking->stay_id : $stay?->id,
                'guest_id' => $booking ? $booking->guest_id : $stay?->guest_id,
                'booking_id' => $booking?->id,
            ];
        }
    }

    /**
     * @param  list<string>  $codes
     * @return Collection<string, Booking>
     */
    private function bookings(Hotel $hotel, array $codes): Collection
    {
        return $codes === [] ? collect() : Booking::withoutGlobalScope('hotel')
            ->where('hotel_id', $hotel->id)
            ->whereIn('reference', $codes)
            ->with(['activeSale', 'stay'])
            ->get()
            ->keyBy('reference');
    }

    private function checkBooking(CheckedRows $out, int $row, string $code, int $uses, ?Booking $booking, ?string $currency): void
    {
        $why = match (true) {
            $booking === null => __('There is no booking :code.', ['code' => $code]),
            $uses > 1 => __('Booking :code is in the file more than once. A booking is paid with one sale.', ['code' => $code]),
            ! $booking->canBePaid() => __('Booking :code cannot be paid: it is :reason.', ['code' => $code, 'reason' => $booking->paymentRefusal()]),
            $currency !== null && $booking->currency !== null && $currency !== $booking->currency => __('Booking :code is in :booking_currency, not :currency.', ['code' => $code, 'booking_currency' => $booking->currency, 'currency' => $currency]),
            default => null,
        };

        if ($why !== null) {
            $out->error($row, 'booking_code', $why);
        }
    }

    /**
     * A receipt, room or booking code. A spreadsheet number is taken only when
     * it can be written back exactly.
     */
    private function identifier(mixed $raw): ?string
    {
        return is_float($raw) && (floor($raw) !== $raw || abs($raw) >= 1e15) ? null : $this->text($raw);
    }
}
