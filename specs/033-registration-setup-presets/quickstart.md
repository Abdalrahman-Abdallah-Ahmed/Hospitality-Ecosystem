# Quickstart: validating the hotel setup flow

## Prerequisites

```bash
docker compose -f .postgres/compose.yaml up -d     # Postgres with pgvector
php artisan migrate                                # adds hotel_setups
```

## Automated checks

```bash
php artisan test tests/Feature/Core --parallel --processes=4   # module run after each edit
composer test                                                  # full run with invariants, before commit
./vendor/bin/pint
```

| Scenario (spec) | Test file | Expected |
|-----------------|-----------|----------|
| Detection rules 1–5, reasons, 422 cases | `HotelSetupRecommendationTest` | Each card gives its preset (SC-003); hotel + up to 20 rooms gives `small_hotel`; hotel + 2 facilities gives `resort` |
| Catalog shape, `exists` flags, defaults present | `HotelSetupCatalogTest` | Housekeeping, Maintenance, Cleaning, Inspection and Maintenance flagged `exists: true` on a fresh hotel; every staff-role permission is a `Permission` case |
| Numbering formats, skipped numbers, limits | `RoomNumberPlannerTest` | US1b scenarios 2, 6 and 7 exactly; preview equals apply (FR-025) |
| Apply: contents, rooms, prices, settings, `exclude` cascade, nothing-to-create | `HotelSetupApplyTest` | US1 scenarios 1–6, US1b, US2 |
| Apply twice / concurrent | `HotelSetupApplyTest` | Second call 409, no duplicate rows (SC-004) |
| Undo, blockers, rename, restored team, re-apply | `HotelSetupUndoTest` | US5 scenarios 1–5 |
| Dismiss, reminder survives undo | `HotelSetupApplyTest` | US3 scenarios 4–5 |
| Owner only, super admin token, impersonation actor | `HotelSetupAuthorizationTest` | 403 for admin / employee / other owner; event actor is the super admin in a session |
| Another hotel can't see or affect it | `HotelSetupIsolationTest` | Apply in hotel A leaves hotel B unchanged; `GET /hotel-setup` with `X-Hotel-Id` B shows B's own state |
| Invariants | `EntryPointInventoryTest`, `SuspensionRouteInventoryTest`, `SuperAdminDeniedOnTenantRoutesTest` | Green with the new routes listed |

## Manual walk-through (API)

Use any HTTP client with `X-API-KEY` and a bearer token.

1. `POST /api/register` with a new owner and hotel. Check that `body.hotel.setup.status` is `not_completed`.
2. `GET /api/hotel-setup/catalog`. Check the six presets, and that the defaults show `exists: true`.
3. `POST /api/hotel-setup/recommendation` with `{ "property_type": "hotel", "size": "from_21_to_80", "facilities": [] }`. Check you get `city_hotel`.
4. `POST /api/hotel-setup/room-preview` with 3 Standard Double and 2 Twin rooms, `by_floor`, 2 per floor. Check the result is 101–201 and 202–301.
5. `POST /api/hotel-setup` with the same plan and a price of 120 on Standard Double. Check you get `201`, with `next_steps.set_prices` listing the other types.
6. `GET /api/rooms` shows 5 rooms, all available and clean. `POST /api/reservations` on a Standard Double works with no further setup (SC-002).
7. `DELETE /api/hotel-setup`. Check you get `409` with a `reservations` blocker. Delete the reservation by hand: undo is still blocked, because soft-deleted reservations count (research R5).
8. On a second fresh account, apply and then undo. Check that the hotel returns to the defaults only, and that `GET /api/hotel-setup` shows `not_completed`.
9. `POST /api/hotel-setup/dismiss`, then `GET /api/user`. Check that `hotel.setup.reminder_dismissed` is `true`, and that apply still works.
