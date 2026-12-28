# Latest changes: 2026-12-28

## Full Arabic support (spec 053)

Everything the API writes can now be in Arabic. A client that sends no `X-Locale` header sees one change, listed
first. The rules are in [localization.md](localization.md).

### Changed for every client

- A record that does not exist answers `404` with "Not Found". The text no longer names a model.

### New

- **`X-Locale: en|ar`** on every route, signed in or not. It sets the language of `message`, `errors`, labels and
  downloaded files, never access or data. Missing or anything else means English.
- **Reasons**: read `body.reason`, never a message: `super_admin_token`, `unauthorized`, `account_has_owner`,
  `staff_have_account_role`. Room refusals carry `reasons.{field}.code`, and tasks `memory_request`.
- **Labels**: `GET /api/permissions` labels follow the header; activity log and history entries have `labels`.
- **Saving the language**: `PATCH /api/settings/me`, and the new `PATCH /api/superadmin/settings/me`.
- **`language`** when creating an account or a hotel, and `hotel.language` on `POST /api/register`.
- **Files**: list exports, the import report and the sales template in Arabic, right to left. Both imports read Arabic and
  English headings, statuses and categories, also in one file.
- **Platform screens**: every `/api/superadmin` message in both languages.

### Behaviour to know

- Import problems are in the language of the user who uploaded the file, whoever reads them.
- Task titles the system writes, AI insights and starter content are in the hotel's default language.
- Guests always get their own language, whatever the staff member's screen is in.
- The WhatsApp replies "something went wrong" and "not paired" are in the receiver's language.

### Fixed

- An amount written with an Arabic decimal mark ("١٢٫٥٠") was imported without it, as 1250.

### Deploy

No migration. The backend goes live before the dashboard.
