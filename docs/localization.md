# Arabic and English (spec 053)

The system speaks English and Arabic. This page is the rules and the term list. The API details are in
[settings-api-documentation.md](settings-api-documentation.md#language).

## Which language

| Text | Language |
| --- | --- |
| API messages, validation errors, labels, exported files, the import report and the sales template | The request's `X-Locale` header, else English |
| Import problems and warnings, written by a queue worker | The uploader's; the hotel's once they are gone |
| Staff notices and emails | Each recipient's own: their choice, else their home hotel's, else English |
| Guest messages and vouchers | The guest's |
| Fixed WhatsApp replies | Whoever receives them: the guest's, or the staff member's own |
| Text saved for the whole team (system task titles, AI insights, starter content) | The hotel's default language |
| The AI advisor's reply | The message's; the admin's own when it has no letters (an image, a number) |
| What an AI agent reads: instructions, tool results | English |
| Platform operational alerts, command line, logs | English |

## Writing a text

1. Wrap it in `__('The sentence.')` and keep the English wording. Arabic goes in `lang/ar.json`.
2. Inserted values are placeholders: `__('Room :room is not ready.', ['room' => $number])`.
3. A count that changes the wording uses `trans_choice()`. Arabic needs several plural forms.
4. A constant cannot call `__()`, so a sentence is returned by a method.
5. Sets of names go in keyed files (`lang/{en,ar}/*.php`), with the same keys in both.
6. A new field gets its name in `attributes` of both `validation.php` files, as on the form.
7. A guest text always passes its language (`Locale::forGuest()`), and an email sent to an address
   sets `->locale()`. Never let a guest text follow the request.
8. Text typed by people is shown as typed. Never translate it.
9. A status inside a sentence goes through `Words::status()`, and the name of a submitted id through
   `Words::notYours()` (`lang/{en,ar}/words.php`). English shows the stored code, as before.
10. Names sent beside codes are in `lang/{en,ar}/labels.php`, read through `Labels`. A new permission, recorded event
    or record type needs its name in both files. The code itself never changes.
11. Starter content is in `lang/{en,ar}/setup.php`, by the preset item's key. An existing record is found by its name in
    either language, so changing a name there makes the next setup create a second one.
12. Text saved for the whole team is in `lang/{en,ar}/system_tasks.php` and always passes `Locale::forHotel()`.
13. A nested field (`rooms.*.room_id`) is named in the Arabic `validation.php` only: English keeps the
    validator's own name, which shows its position.
14. An AI agent that writes text for staff names the language in its instructions, with
    `Locale::englishName(Locale::forHotel($hotel))`, and says that codes, ids and refs are not translated.
15. Export columns are keyed by their English heading (`columns()`), because date formats find them by it. The written
    heading is `labels.exports.columns`; a new column needs its name in both files.
16. An import heading in `config/reservation_import.php` is written as `ImportFileReader::normalizeHeader()` returns it:
    lower case, `_` for spaces, Arabic folded by `ArabicText`. A name changed in `labels.php` needs its heading there too.
17. A job that writes text for one person runs it in `Locale::as($language, …)`, inside `TenantContext::runForHotel()`.

## Codes the dashboard reads

A client that acts on a refusal or a task reads its code, never its text: `body.reason`,
`reasons.{field}.code` (`App\Enums\RoomRefusal`) and a task's `memory_request`. Before translating a text,
check that no client looks for its English words; if one does, give it a code first.

`tests/Feature/Invariants/TranslationCompletenessTest.php` fails when a sentence anywhere in `app/` has no Arabic. One
sentence is held in English there until the dashboard reads its reason (`staff_have_account_role`).

Who translates what: the API translates what it sends and writes to files. The dashboard translates
what it writes itself, including its own status labels.

## Term list

**Status: approved by the owner on 2026-12-26.** Every later text follows this table (FR-027).
The Stage 2 texts were approved by the owner on 2026-12-26 too. The Stage 3 texts, with the terms marked Stage 3, on 2026-12-27. The Stage 4 texts on 2026-12-27. The Stage 5 texts on 2026-12-28.

| English | Arabic | Note |
| --- | --- | --- |
| Reservation | الحجز | A room reservation. |
| Booking (activity) | حجز النشاط | Never just "الحجز", which is the room reservation. |
| Stay | الإقامة | |
| Check-in | تسجيل الوصول | |
| Check-out | تسجيل المغادرة | |
| No-show | عدم الحضور | |
| Guest | النزيل | |
| Room type | نوع الغرفة | |
| Housekeeping | التدبير المنزلي | |
| Maintenance | الصيانة | |
| Activity | النشاط | |
| Out of order (room) | خارج الخدمة | Approved with Stage 2. |
| Voucher | قسيمة الحجز | As on the printed voucher. |
| Sale | عملية البيع | "المبيعات" for the screen. |
| Void (a sale) | إبطال | Approved with Stage 2. |
| Task | المهمة | |
| Team | الفريق | |
| Staff role | الدور الوظيفي | |
| Permission | الصلاحية | |
| Credits (AI) | رصيد الذكاء الاصطناعي | |
| Plan | الخطة | |
| Insight | الرؤية التحليلية | |
| Recommendation | التوصية | |
| AI concierge | المساعد الذكي | As guests and notices call it today. |
| AI advisor | المستشار الذكي | |
| Support session | جلسة الدعم | A super admin acting as a hotel user. |
| Account | الحساب | |
| Hotel | الفندق | |
| Admin | المدير | Approved with Stage 3. |
| Super admin | مشرف المنصة | Approved with Stage 3. "المشرف" alone is the Supervisor staff role. |
| Order (billing) | الطلب | Approved with Stage 3. |
| Top-up | الرصيد الإضافي | Approved with Stage 3. A pack is "باقة الرصيد الإضافي"; "باقة" is never a plan. |
| Grace period | فترة السماح | Approved with Stage 3. |
| Activity log | سجل النشاط | Approved with Stage 3. A record's history is "سجل التغييرات". |
| Knowledge document | وثيقة المعرفة | Approved with Stage 3. |
| Handoff team | الفريق المستلم للمحادثات | Approved with Stage 3. |
| Proactive message | الرسالة الاستباقية | Approved with Stage 3. |
| Approve (a recommendation) | اعتماد | Approved with Stage 3. |
| Two-factor login | التحقق بخطوتين | Approved with Stage 3. |
