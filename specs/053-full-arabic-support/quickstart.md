# Quickstart: Checking Full Arabic Support

## Before you start

```bash
docker compose -f .postgres/compose.yaml up -d
php artisan config:clear
```

## Automatic checks

Run one at a time; parallel runs share databases.

```bash
php artisan test tests/Feature/Core --parallel --processes=4
php artisan test --filter=TranslationCompletenessTest
php artisan test --filter=GuestLocaleTest
composer test          # at the end of each stage
./vendor/bin/pint
```

Expected: all pass, and the pending list in `TranslationCompletenessTest` is shorter after each stage
and empty after Stage 5.

## What to check by stage

The API details are in [contracts/localization-api.md](contracts/localization-api.md).

**Stage 1**
1. Call any route with a wrong API key and `X-Locale: ar`. The message is Arabic.
2. Repeat with no header, then with `X-Locale: fr`. Both are English.
3. Sign in with a wrong password, and send a form with a missing field, in Arabic. Messages are Arabic
   and name the field as its label does.
4. Use a super admin token on a hotel route in both languages. `body.reason` is the same.
5. Save a super admin's language, then read `GET /api/user`.
6. Create a hotel with `language: ar`, one without in an Arabic account, and register one in Arabic. All
   three report Arabic as their default language.

**Stage 2**
1. Do the daily work of User Story 1 in Arabic, with one mistake per form.
2. As an Arabic user, confirm a booking for a guest whose language is English. The guest's message is
   English. Then swap the languages.
3. Trigger an inspection task in an Arabic hotel. Its title is Arabic for every user.

**Stage 3**
1. Read one old event as an Arabic and as an English admin. Each reads their own language, and the
   stored row is unchanged.
2. Create a hotel in Arabic. Its default teams have Arabic names. Create another in English, change it to
   Arabic, then apply a preset. No team is duplicated.
3. Send an invitation from an Arabic hotel. The email is right to left, and its link opens in Arabic.

**Stage 4** (real AI calls, small cost: ask the owner first)
1. Generate insights and recommendations for an Arabic hotel. Titles, descriptions and reasons are
   Arabic; categories and ids are unchanged.
2. Send the advisor an image with no text as an Arabic user. The reply is Arabic.

**Stage 5**
1. Export each list in Arabic as Excel and CSV and open both. Text is readable, and dates and amounts
   are still dates and numbers.
2. Import a file with Arabic headings and statuses, including one bad row.
3. Go through every platform screen in Arabic. Start a support session as an English user: the screens
   stay Arabic, and that user's saved language does not change.

## Needs people

- The reviewer approves the term list in Stage 1, then each stage's texts.
- Arabic-reading staff try the daily tasks after Stage 2 (SC-002).
