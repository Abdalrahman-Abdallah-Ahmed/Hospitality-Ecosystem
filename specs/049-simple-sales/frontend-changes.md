# Frontend changes: simple sales

Draft for the handoff ([tasks.md](tasks.md), T057). The `frontend-apply-changes` skill reads it, checks it against
the backend code, and sends the work to a session in `D:\ecosystem-frontend`. Backend sessions do not make these changes.
All paths are in `D:\ecosystem-frontend`; follow its `AGENTS.md`. API: [contracts/sales-api.md](contracts/sales-api.md).

**Already started**: a backend session made part of these changes directly, uncommitted on the frontend's
`049-simple-sales` branch. Review that work against this list and the API, then finish it. Do not start over.

- [ ] Replace the transaction files: `src/types/sale.ts`, `src/schemas/sale.ts`, `src/services/sales.ts`, `src/store/saleStore.ts`, `src/hooks/useSalesEnabled.ts`; update `src/types/hotel.ts`, `staffRole.ts`, `booking.ts` and `history.ts`; remove `app/transactions`, `src/components/transactions` and `src/lib/transactionImport.ts`; update `src/components/layout/navigation.ts` and `src/components/staff-roles/StaffRoleModal.tsx`
- [ ] [US1] Create `app/sales/page.tsx` with the filters and list, and `src/components/sales/SaleFormModal.tsx` (guest picker from `stay-options`) and `SaleModal.tsx` (details and history)
- [ ] [US3] Add the totals above the list in `src/components/sales/SalesSummary.tsx`: one block per currency, and clicking a category filters the list
- [ ] [US2] Add the Paid label, the link to the sale and Mark as paid (pre-filled amount and time) to `src/components/bookings/BookingModal.tsx`, and the label to the bookings list, all driven by `paid` and `can_be_paid`
- [ ] [US4] Add Void with a required reason to `src/components/sales/SaleModal.tsx`; show voided sales crossed out in the list
- [ ] [US5] Create `src/components/sales/SaleImportModal.tsx`: download the template, upload, then the counts or the table of wrong rows
- [ ] Add `e2e/sales.spec.ts` for the five journeys, a user with only `sales.view`, and the switch off. Run lint, the type check, the build and this test
