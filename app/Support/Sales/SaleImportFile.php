<?php

namespace App\Support\Sales;

use App\Enums\SaleCategory;
use App\Models\Booking;
use App\Models\Hotel;
use App\Models\Sale;
use App\Support\HotelTime;
use App\Support\Import\AmountParser;
use App\Support\Import\DateParser;
use App\Support\Import\Digits;
use App\Support\Import\Reservations\ImportFileReader;
use App\Support\Money\Currencies;
use App\Support\Stays\RoomOccupancy;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithLimit;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Cell\StringValueBinder;
use PhpOffice\PhpSpreadsheet\Shared\Date as SpreadsheetDate;
use Throwable;

/**
 * Reads a filled-in sales template and checks every row before anything is
 * saved (spec 049, research R8). Every wrong row is reported in one go; a
 * value that could mean two things is an error, never a guess.
 *
 * Receipts, rooms, stays and bookings are loaded once for the whole file.
 */
class SaleImportFile
{
    public const MAX_ROWS = 5000;

    /** @var list<array<string, mixed>> column values ready for SaleService::import() */
    public array $rows = [];

    public int $alreadyImported = 0;

    /** @var list<array{row: ?int, column: ?string, message: string}> */
    public array $errors = [];

    /** @var array<string, SaleCategory> */
    private readonly array $categories;

    private function __construct(private readonly Hotel $hotel)
    {
        $this->categories = SaleImportTemplate::categoriesByName();
    }

    public static function check(Hotel $hotel, UploadedFile $upload): self
    {
        $file = new self($hotel);
        $rows = $file->read($upload);

        if ($file->errors === []) {
            $file->checkRows($rows);
        }

        usort($file->errors, fn (array $a, array $b) => $a['row'] <=> $b['row']);

        return $file;
    }

    /**
     * @return array<int, array<string, mixed>> spreadsheet row number => values by column
     */
    private function read(UploadedFile $upload): array
    {
        try {
            $sheet = Excel::toArray($this->reader($upload), $upload)[0] ?? [];
        } catch (Throwable $e) {
            report($e);
            $this->error(null, null, __('The file could not be read. Upload the template as .xlsx, .xls or .csv.'));

            return [];
        }

        $known = SaleImportTemplate::columnsByHeading();
        $columns = [];
        foreach (array_shift($sheet) ?? [] as $position => $header) {
            $column = $known[ImportFileReader::normalizeHeader($header)] ?? null;
            if ($column !== null && ! in_array($column, $columns, true)) {
                $columns[$position] = $column;
            }
        }

        foreach (array_diff(SaleImportTemplate::REQUIRED, $columns) as $missing) {
            $this->error(null, $missing, __('The file has no :column column. Use the template.', ['column' => SaleImportTemplate::heading($missing)]));
        }

        $rows = [];
        foreach ($sheet as $index => $cells) {
            $values = array_combine($columns, array_map(fn (int $position) => $cells[$position] ?? null, array_keys($columns)));
            if (! ImportFileReader::isBlank($values)) {
                $rows[$index + 2] = $values;
            }
        }

        if ($this->errors === [] && $rows === []) {
            $this->error(null, null, __('The file has no sales in it.'));
        }

        if ($rows !== [] && array_key_last($rows) > self::MAX_ROWS + 1) {
            $this->error(null, null, __('The file has more than :max rows. Split it and upload each part.', ['max' => number_format(self::MAX_ROWS)]));
        }

        return $rows;
    }

    /**
     * Reads one row more than allowed, to notice a file that is too long.
     *
     * A CSV cell stays the text it is: read as a number, receipt "12.10" would
     * become "12.1". A spreadsheet cell keeps its type, so a date is a date.
     */
    private function reader(UploadedFile $upload): WithLimit
    {
        if (strtolower($upload->getClientOriginalExtension()) !== 'csv') {
            return new class implements WithLimit
            {
                public function limit(): int
                {
                    return SaleImportFile::MAX_ROWS + 2;
                }
            };
        }

        return new class extends StringValueBinder implements WithCustomValueBinder, WithLimit
        {
            public function limit(): int
            {
                return SaleImportFile::MAX_ROWS + 2;
            }
        };
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function checkRows(array $rows): void
    {
        $receipts = array_map(fn (array $values) => $this->identifier($values['receipt_number'] ?? null), $rows);
        $repeated = array_filter(array_count_values(array_filter($receipts, fn ($receipt) => $receipt !== null)), fn (int $count) => $count > 1);
        $imported = Sale::withoutGlobalScope('hotel')
            ->where('hotel_id', $this->hotel->id)
            ->whereIn('receipt_number', array_values(array_filter($receipts, fn ($receipt) => $receipt !== null)))
            ->pluck('receipt_number')
            ->flip();

        $parsed = [];
        foreach ($rows as $number => $values) {
            $receipt = $receipts[$number];

            if ($receipt !== null && $imported->has($receipt)) {
                $this->alreadyImported++;

                continue;
            }

            if ($receipt === null) {
                $this->error($number, 'receipt_number', __('Enter the receipt number, formatted as text.'));
            } elseif (mb_strlen($receipt) > 100) {
                $this->error($number, 'receipt_number', __('The receipt number is longer than 100 characters.'));
            } elseif (isset($repeated[$receipt])) {
                $this->error($number, 'receipt_number', __('Receipt :receipt is in the file more than once.', ['receipt' => $receipt]));
            }

            $parsed[$number] = ['receipt_number' => $receipt, ...$this->fields($number, $values)];
        }

        $this->link($parsed);
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function fields(int $row, array $values): array
    {
        $item = trim((string) ($values['item'] ?? ''));
        if ($item === '' || mb_strlen($item) > 255) {
            $this->error($row, 'item', $item === '' ? __('Enter what was sold.') : __('The item is longer than 255 characters.'));
        }

        $category = $this->categories[ImportFileReader::normalizeHeader($values['category'] ?? null)] ?? null;
        if ($category === null) {
            $this->error($row, 'category', __('The category must be one of: :categories.', ['categories' => SaleCategory::list()]));
        } elseif ($category === SaleCategory::ROOMS) {
            $this->error($row, 'category', SaleCategory::roomsRefusal());
        }

        $amount = AmountParser::money($values['amount'] ?? null);
        if ($amount === null) {
            $this->error($row, 'amount', __('The amount must be above zero and written like 1200.50 or 1,200.50.'));
        }

        $soldAt = $this->time($values['time'] ?? null);
        if ($soldAt === null) {
            $this->error($row, 'time', __('Write the date and time like 2026-12-25 14:30.'));
        } elseif ($soldAt->isFuture()) {
            $this->error($row, 'time', __('The time of sale cannot be in the future.'));
        }

        $currency = strtoupper(trim((string) ($values['currency'] ?? ''))) ?: null;
        if ($currency !== null && ! preg_match('/^[A-Z]{3}$/', $currency)) {
            $this->error($row, 'currency', __('The currency must be three letters, like USD.'));
        } elseif ($currency !== null && blank($values['booking_code'] ?? null) && ! $this->hotel->acceptsCurrency($currency)) {
            // A booking's own currency is checked against the booking instead.
            $this->error($row, 'currency', Currencies::message($currency));
        }

        return [
            'item' => $item,
            'category' => $category?->value,
            'amount' => $amount,
            'sold_at' => $soldAt,
            'currency' => $currency,
            'room_number' => $this->identifier($values['room_number'] ?? null),
            'booking_code' => ($code = $this->identifier($values['booking_code'] ?? null)) === null ? null : strtoupper($code),
        ];
    }

    /**
     * Finds each row's room, guest and booking.
     *
     * @param  array<int, array<string, mixed>>  $parsed
     */
    private function link(array $parsed): void
    {
        $times = array_filter(array_column($parsed, 'sold_at'));
        $occupancy = RoomOccupancy::forPeriod($this->hotel, $times ? min($times) : now(), $times ? max($times) : now());
        $codes = array_count_values(array_filter(array_column($parsed, 'booking_code')));
        $bookings = $this->bookings(array_map(strval(...), array_keys($codes)));

        foreach ($parsed as $row => $sale) {
            ['room_number' => $roomNumber, 'booking_code' => $code, 'sold_at' => $soldAt] = $sale;
            $roomId = $roomNumber === null ? null : $occupancy->roomId($roomNumber);
            $stay = null;
            $booking = null;

            if ($roomNumber !== null && $roomId === null) {
                $this->error($row, 'room_number', __('There is no room :room.', ['room' => $roomNumber]));
            } elseif ($roomNumber !== null && $soldAt !== null) {
                $stay = $occupancy->stayIn($roomNumber, $soldAt);
            }

            if ($code !== null) {
                $booking = $bookings->get($code);
                $this->checkBooking($row, $code, $codes[$code], $booking, $sale['currency']);

                if ($booking !== null && $roomId === null && $booking->stay !== null && $soldAt !== null) {
                    $roomId = $occupancy->roomIdAt($booking->stay, $soldAt);
                }
            }

            $this->rows[] = [
                'receipt_number' => $sale['receipt_number'],
                'item' => $sale['item'],
                'category' => $sale['category'],
                'amount' => $sale['amount'],
                'currency' => $sale['currency'] ?? $booking?->currency ?? $this->hotel->currency,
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
    private function bookings(array $codes): Collection
    {
        return $codes === [] ? collect() : Booking::withoutGlobalScope('hotel')
            ->where('hotel_id', $this->hotel->id)
            ->whereIn('reference', $codes)
            ->with(['activeSale', 'stay'])
            ->get()
            ->keyBy('reference');
    }

    private function checkBooking(int $row, string $code, int $uses, ?Booking $booking, ?string $currency): void
    {
        $why = match (true) {
            $booking === null => __('There is no booking :code.', ['code' => $code]),
            $uses > 1 => __('Booking :code is in the file more than once. A booking is paid with one sale.', ['code' => $code]),
            ! $booking->canBePaid() => __('Booking :code cannot be paid: it is :reason.', ['code' => $code, 'reason' => $booking->paymentRefusal()]),
            $currency !== null && $booking->currency !== null && $currency !== $booking->currency => __('Booking :code is in :booking_currency, not :currency.', ['code' => $code, 'booking_currency' => $booking->currency, 'currency' => $currency]),
            default => null,
        };

        if ($why !== null) {
            $this->error($row, 'booking_code', $why);
        }
    }

    /**
     * A receipt, room or booking code. A spreadsheet number is taken only when
     * it can be written back exactly.
     */
    private function identifier(mixed $raw): ?string
    {
        if (is_int($raw) || is_float($raw)) {
            return floor((float) $raw) === (float) $raw && abs($raw) < 1e15 ? number_format($raw, 0, '', '') : null;
        }

        $value = trim((string) $raw);

        return $value === '' ? null : $value;
    }

    /**
     * A date cell with a time, or text like 2026-12-25 14:30, in hotel time.
     */
    private function time(mixed $raw): ?CarbonImmutable
    {
        if (is_int($raw) || is_float($raw)) {
            // A whole number is a date with no time.
            if ($raw < 1 || $raw >= DateParser::MAX_SERIAL || floor((float) $raw) === (float) $raw) {
                return null;
            }

            $raw = SpreadsheetDate::excelToDateTimeObject($raw)->format('Y-m-d H:i:s');
        }

        $value = trim(Digits::ascii((string) $raw));

        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})[ T]([01]?\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $value, $m)
            || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        return HotelTime::read($value, $this->hotel->timezone);
    }

    private function error(?int $row, ?string $column, string $message): void
    {
        $this->errors[] = ['row' => $row, 'column' => $column, 'message' => $message];
    }
}
