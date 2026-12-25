# Frontend changes: hotel currencies

Read by the `frontend-apply-changes` skill ([tasks.md](tasks.md), T019), which checks it against the
backend first. API: [contracts/hotel-currencies-api.md](contracts/hotel-currencies-api.md).

- [ ] Types: `currencies: string[]` on the hotel; `accepted_currencies` in general settings; `covered_amount`, `covered_currency` on a sale; dashboard figures as `{ currency, amount }[]`
- [ ] A currency picker fed by `GET /api/currencies` for General settings (currency and accepted), registration and the account default currency; no free typing
- [ ] Reservation and sale forms: pre-select the hotel currency; show the picker only when `currencies.length > 1`. Editing a record in a removed currency keeps it selectable
- [ ] Activity and booking forms: remove the currency field and stop sending it; show the record's currency beside the price
- [ ] Mark as paid on a reservation: a currency picker when there is more than one; in another currency ask for "Received" and "Covers (reservation currency)", with no pre-filled or calculated amount; same currency as today. Show both on such a payment
- [ ] Dashboard: one figure per currency, formatted with its own code; never default to USD
- [ ] Browser tests: one-currency hotel sees no picker; cross-currency payment; dashboard with two currencies
