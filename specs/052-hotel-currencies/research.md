# Research: Hotel Currencies

## R1. Where the list lives

- **Decision**: `hotels.accepted_currencies` (JSON array, the other currencies only), a column-backed General setting beside `currency`. `Hotel::currencies()` returns the hotel currency first, then the others, without duplicates.
- **Why**: The settings module already validates, locks and logs. Hotel level only, like `currency`.
- **Rejected**: A currencies table; nothing hangs off a currency.

## R2. Which codes are real

- **Decision**: A constant list of active ISO 4217 codes in `App\Support\Money\Currencies`, with `GET /api/currencies` (API key only, so registration can use it).
- **Why**: `ext-intl` also lists dead currencies, and the server's list should not change with its ICU version.

## R3. Where the check happens

- **Decision**: In the writers: `ReservationCreator`, `SaleService`, the two importers. Requests only check the code is real. A value equal to what the record already has is always allowed.
- **Why**: The writers also serve imports and the AI tools. A model hook would refuse legitimate old currencies, such as paying a booking priced before the hotel changed currency.

## R4. Activities and bookings

- **Decision**: Requests prohibit `currency`. The `Activity` model sets the hotel currency on create when none is given, and again when `price` changes. A booking takes its activity's currency, else the hotel's.
- **Why**: One place for the controller, the AI tool and setup presets.

## R5. A reservation without a currency

- **Decision**: `ReservationCreator::create()` fills the hotel currency for a new reservation.
- **Why**: Today the column default makes it USD at any hotel.

## R6. Cross-currency payments

- **Decision**: Every `rooms` sale stores `covered_amount` and `covered_currency`; in the same currency they equal `amount` and `currency`. The balance sums `covered_amount`.
- **Why**: One sum with no cases, and a voided payment still shows what it covered after the reservation's currency changes.
- **Rejected**: Storing an exchange rate, or only filling the pair when the currencies differ.

## R7. Dashboard

- **Decision**: `booking_value_today` and `room_revenue_today` become lists of `{currency, amount}`, hotel currency first; nothing gives one zero entry in the hotel currency. The advisor's report tool returns the same.
- **Why**: The only totals found that mix currencies; sales and the conversion report already group.

## R8. Existing data

- **Decision**: No backfill. The dev database is rebuilt.
