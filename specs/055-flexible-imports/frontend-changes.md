# Frontend changes: flexible imports

Read by the `frontend-apply-changes` skill, which checks it against the backend first. API:
[contracts/imports-api.md](contracts/imports-api.md).

- [ ] One import screen for rooms, activities and sales, opened from an Import button on each list and
      shown only with the permissions in the contract. Reuse the reservation mapping screen's parts;
      that screen does not change
- [ ] Steps: upload → match columns → check → import → result. Show open uploads to reopen or discard
- [ ] Matching: sheet picker when there is more than one, header row, a field per column with samples,
      date order, decimal mark, and "one value for the whole file" for list fields with no column
- [ ] Check: counts, the date and amount format it assumed (`assumed`), every error by row, and unknown names with a picker each. Checking again sends the
      chosen names. Show remembered name matches, changeable
- [ ] Import: poll while `queued` or `running`; the user may leave and come back
- [ ] Result: counts, ignored columns, activities without opening hours, bookings affected, sales matched
      to guests. A `limit` error gets the usual upgrade prompt
- [ ] Activities: say that prices are read in the hotel's main currency
- [ ] Sales: remove the one-step upload (`POST /api/sales/import` is gone); keep the template download
- [ ] Arabic, right to left
- [ ] Browser tests: rooms with an unknown type name; price update; POS export; a failed import
