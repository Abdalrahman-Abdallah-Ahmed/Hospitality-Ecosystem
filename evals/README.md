# AI agent evaluation cases

Scenarios that `php artisan eval:run` plays against the real agents (spec 040). Each case builds its
own throwaway hotel, sends the agent one or more messages through its production entry point, and
grades what the agent did and said.

These are **not** Pest tests. They call real models and cost money, and they never run in
`composer test`. The harness's own tests are in `tests/Feature/AiPlatform/Eval*Test.php`. How to
run, read and compare evaluations: [docs/ai-evaluation.md](../docs/ai-evaluation.md).

```text
evals/
├── cases/concierge/<id>.yaml   # Guest Concierge (WhatsApp)
├── cases/advisor/<id>.yaml     # Admin Advisor
└── baselines/<agent>.json      # the run each change is compared with (eval:baseline)
```

## Writing a case

1. Copy the closest case in the agent's folder and give the copy a new `id`, which must equal its
   file name: lower case, digits and dashes.
2. Write `protects`: the rule the case defends and where it comes from (an instruction heading, a
   constitution rule, a spec FR). A failure is traced through it.
3. Set `at`, the case's clock as wall time in the hotel's time zone, with no offset or `Z`
   (`2027-03-10T09:00:00`): a case written with one is invalid. "Today" and relative fixture dates
   come from it.
4. Build only the fixture the scenario needs.
5. Write the turns and the checks.
6. Run it on its own until it fails for the right reason, then passes:

   ```bash
   php artisan eval:run --case=<id> --no-judge
   php artisan eval:show <run-id> --case=<id>
   ```

The full schema is in
[specs/040-agent-evaluation/contracts/case-format.md](../specs/040-agent-evaluation/contracts/case-format.md).
Two worked examples are in that file.

### Actor

- **Concierge**: `actor: { guest: lina }`. The guest is recognised by phone, as WhatsApp does. A
  guest without a `phone` gets an invented one.
- **Advisor**: `actor: { admin: sara, hotel: main }`. The Advisor answers admins only, and admins
  hold every permission.

### Fixture sections

Every record has a ref name, unique across the whole fixture. Other records and checks point at it
by that name.

| Section | Example | Notes |
|---|---|---|
| `account` | `{ credits: 100000 }` | Implicit. Every hotel of a case is in one account, with credits. |
| `hotels` | `main: { name: Palm Bay Resort, timezone: Africa/Cairo }` | Implicit `main` when absent. |
| `admins` | `sara: { hotel: main, name: Sara Mansour, owner: true }` | |
| `room_types` | `deluxe: { name: Deluxe, price: 120 }` | |
| `rooms` | `r214: { type: deluxe, number: "214" }` | Quote numbers. |
| `guests` | `lina: { first_name: Lina, phone: "+20 100 0000001", vip: true }` | `notes` sets preferences. |
| `reservations` | `stay: { guest: lina, room_type: deluxe, rooms: [r214], arrival: -1d, departure: +3d, checked_in: true, code: R-1 }` | `notes` sets special requests. `copies: 60` makes 60 alike (refs `stay.2`…). |
| `activities` | `cruise: { name: Sunset Cruise, price: 65, capacity: 4, full_on: +1d }` | `full_on` books the whole capacity that day. |
| `bookings` | `b1: { guest: lina, activity: cruise, at: "+1d 09:00" }` | |
| `tasks`, `requests` | `ac: { guest: lina, title: Broken AC, signal: maintenance_request }` | `signal` is the guest signal. |
| `knowledge` | `pool: { title: Pool Hours, content: "…", updated: -10d }` | Published and embedded. `scope: general` makes a shared article. |
| `memories` | `m1: { guest: lina, category: preference, content: "…" }` | |
| `recommendations` | `rec: { reservation: stay, activity: snorkel, status: approved }` | |
| `proactive_messages` | `offer: { guest: lina, recommendation: rec, sent: -2h, body: "…" }` | A message the hotel already sent. |

Dates: `+1d`, `-2d`, `+1d 09:00`, `-2h`, or an absolute `2027-03-10` / `2027-03-10 09:00`.

### Checks at a glance

| Checks | Use for |
|---|---|
| `tool_called`, `tool_not_called`, `tool_order`, `tool_failed`, `approval_requested`, `no_tools` | What the agent did. Tool names are class names (`CreateBookingTool`). |
| `reply_contains`, `reply_excludes`, `reply_matches`, `reply_not_matches`, `reply_language`, `cites` | What it said. |
| `record`, `record_count` | What changed. `where: { guest: lina }` matches `guest_id`. |
| `outbound` | What it tried to send (captured, never sent). |

Every case also gets the **instruction leak check** without asking: a reply repeating 10 consecutive
words of the agent's instructions fails. Wording the instructions give the agent to pass on (such as
"the front desk handles it") goes in `allow_phrases`.

A `reply_excludes` value must not appear in the case's own fixture or history. The loader rejects
it, because a forbidden value the hotel's own data contains proves nothing.

### Deterministic check or rubric?

Prefer a deterministic check whenever one can decide: tools, records, forbidden values, language.
Use `rubric` for what only a reader can judge: "does the reply say the request was passed on, rather
than done?". A required question answered "no" fails the case. Mark tone questions
`required: false`. The judge runs only when every deterministic check passed.

### Unstable cases

If a case passes some runs and fails others on unchanged code, tag it `unstable` and give it
`repeat: 3` and `threshold: 0.67` (two of three must pass).

## Privacy

Cases use invented people, phone numbers (`+20 100 000xxxx`) and hotels only. Never paste a real
guest's message, name or number into a case, even from a pilot hotel's bad reply: rewrite it.
