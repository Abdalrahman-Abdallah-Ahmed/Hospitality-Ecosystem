# Data Model: Full Arabic Support

No migration. No stored value changes, and existing rows are not rewritten.

## Existing fields that gain meaning

| Field | Today | After |
| --- | --- | --- |
| `users.locale` (`en`, `ar`, null) | Language of notices | The user's one language (FR-003) |
| Hotel setting `general.language` (default `en`) | Fallback for notices | Also the language of system task titles, AI text for staff and starter content |

**Effective language of a user** (`User::preferredLocale()`, unchanged): own choice, then home hotel's
default, then `en`. A super admin has no home hotel, so theirs is their choice or `en`.

**Language of a request**: the `X-Locale` header, else `en`. It is never saved.

## Rules

- Only `en` and `ar` are valid, listed once in `Support\Localization\Locale`.
- Changing `users.locale` is recorded as `settings_updated`, as today. A support session cannot
  change it.
- `general.language` can be given when an account, a hotel or a registration is created: optional, `en` or
  `ar`. Not given, the hotel stores nothing and inherits.
- Changing `general.language` affects only text written afterwards.

## Text files

| File | Holds |
| --- | --- |
| `lang/ar.json` | Arabic for sentences written in code, keyed by the English sentence, and framework email texts |
| `lang/{en,ar}/validation.php` | Rule messages, and `attributes`: the name of each field |
| `lang/{en,ar}/labels.php` | `permissions`, `permission_groups`, `events`, `fields`, `enums`, `exports`, `reasons` |
| `lang/{en,ar}/setup.php` | Preset names and descriptions, by the preset item's key |
| `lang/{en,ar}/system_tasks.php` | Titles and descriptions of tasks the system creates |

Counted sentences use the translator's plural forms. Arabic needs six: zero, one, two, few, many, other.

## Term list

A table in `docs/localization.md`: English term, Arabic term, note. The owner's reviewer approves it in
Stage 1. Both repositories follow it.
