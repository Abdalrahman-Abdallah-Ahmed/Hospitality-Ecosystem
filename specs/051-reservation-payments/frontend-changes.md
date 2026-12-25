# Frontend changes: reservation payments

Read by the `frontend-apply-changes` skill ([tasks.md](tasks.md), T024), which checks it against the
backend code first. All paths are in `D:\ecosystem-frontend`; follow its `AGENTS.md`. API:
[contracts/reservation-payments-api.md](contracts/reservation-payments-api.md).

- [ ] Types: `payment` and `payments` on the reservation in `src/types/reservation.ts`; `reservation`, the category `rooms` ("Rooms") and the source `reservation` ("Reservation payment") in `src/types/sale.ts`, with the three categories that can be typed kept apart from the four that can be shown
- [ ] `src/services/sales.ts` and `src/store/saleStore.ts`: record a reservation payment
- [ ] [US1] `src/components/reservations/ReservationModal.tsx`: Mark as paid when `payment.can_be_paid` and the user has `sales.add`. Reuse `src/components/sales/MarkPaidForm.tsx`: amount pre-filled with `payment.left`, empty when it is null; show a `422` on the amount field; refetch after success and after a refusal
- [ ] [US2] Same modal: "Not paid", "Paid 200 of 600 USD", "Paid 200 USD" without a value, or "Paid"; below it the list of payments when `payments` is present, voided ones crossed out, each opening its sale
- [ ] [US2] `app/reservations/page.tsx`: the same label in the list
- [ ] [US3] `app/sales/page.tsx` and `SalesSummary.tsx`: Rooms in the filter and totals. `SaleFormModal.tsx` does not offer it and says where to record it. `SaleModal.tsx` shows the reservation's code
- [ ] The reservation form shows a `422` on `currency` when a payment exists
- [ ] Nothing appears when `payment` is absent (sales off)
- [ ] Browser tests for the three stories, a user without `sales.add` or `sales.view`, and sales switched off
