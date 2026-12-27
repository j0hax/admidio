---
name: admidio-events-ical-export
description: Seed a multitude of event types into the Admidio test database and produce a verified iCalendar export. Use when creating event test data (all-day, multi-day, recurring series with cancelled, modified or generated occurrences) or when exercising the iCal export.
---

# Event data seeding and iCal export

Create a broad set of event records — single, all-day, multi-day and recurring events with
exceptions — in the test database, export them with the iCal export service and verify the
resulting iCalendar document. The bundled reference script does all of this in one run.

## Scope and safety

This workflow always runs against the test database configured by `.env.test`; never point it at
a development or production database. Read the [admidio-testing](../admidio-testing/SKILL.md)
skill for the container and configuration safety rules before setting the environment up.

## Environment

Start the test services and run the setup script, which installs the full production schema and
default data into the test database:

```
docker compose -f docker-compose.test.yml up -d
php tests/bin/setup-test-env.php
```

Wait for the database health checks before the setup script; it verifies the connection itself.

## Standalone script bootstrap

A seeding script is a plain PHP script, not a PHPUnit test. Boot it like the integration tests
do, then establish the same actor context as `AdministratorTestCase`:

```php
require $admidioRoot . '/tests/bootstrap.php';        // session start and autoload
require $admidioRoot . '/tests/bootstrap-admidio.php'; // env, table constants, database

$gCurrentOrgId = /* org_id from TBL_ORGANIZATIONS */;
$gProfileFields = new ProfileFields($gDb, $gCurrentOrgId);
$gCurrentUser = new User($gDb, $gProfileFields, $administratorId); // administrator membership
$gCurrentUserId = $administratorId;
$gValidLogin = true;
$gCurrentOrganization = new Organization($gDb, $gCurrentOrgId);
$gSettingsManager = $gCurrentOrganization->getSettingsManager();
```

Resolve the administrator like `AdministratorTestCase::setUp()` does: the membership of a role
with `rol_administrator = true` of the current organization. `Event::save()` checks
`$gCurrentUser->getAllEditableCategories('EVT')`, so a real administrator is required.

The settings manager is not optional. Without `$gSettingsManager`, `Entity::getValue()` formats
timestamp columns with an empty format string and returns an empty string, so
`Event::setValue('dat_deadline', ...)` compares the deadline against `strtotime('')` and wrongly
throws `SYS_DEADLINE_AFTER_START`. It also makes the export read proper date formats.

## Creating events

Create events with the `Event` entity: `dat_cat_id` (an `EVT` category of the organization),
`dat_headline`, `dat_begin` and `dat_end`, then `save()`. Date times are stored in the
organization time zone. Useful variety columns: `dat_description`, `dat_location`,
`dat_country`, `dat_highlight`, `dat_max_members` and `dat_deadline` in the exact format
`Y-m-d H:i` (no seconds).

All-day events store the begin at `00:00:00`, the end at `23:59:59` of the last day and set
`dat_all_day` to true. A multi-day event simply ends on a later day, with or without times.

## Creating recurring series

Build the rule with `EventRecurrenceRule`: frequency `daily`, `weekly`, `monthly` or `yearly`,
`$interval`, `$byDay` (`MO`…`SU`, weekly only), `$byMonthDay` (1–31, monthly only) and an end of
`never`, `until` (a `DateTimeImmutable`) or `count`. Then follow the save workflow of
`EventSaveService`:

1. Save the master event, then `$recurrenceRepository->save($masterId, $rule, $timezone, $generatedUntil)`
   and set `dat_evr_id` plus `dat_recurrence_status = 'master'` on it.
2. Materialize generated occurrences with `EventOccurrenceGenerator::generate()` — every
   occurrence except the master's own becomes an event record with the status `generated`.
   Afterwards record the horizon with `$recurrenceRepository->update($recurrenceId, $rule,
   $timezone, $lastGeneratedBegin)`, which the export turns into an UNTIL for open-ended series.
3. Add exceptions as own event records of the series. Their `dat_recurrence_original_begin` must
   be an actual occurrence of the rule, because the export derives EXDATE and RECURRENCE-ID from
   it: a `cancelled` record keeps the original begin and end, a `modified` record carries the new
   begin and end (a moved date is valid) and both need the original begin.

Consult `tests/Integration/Events/EventICalExportTest.php` for worked examples of every status.

## Exporting

```php
$events = new EventRepository($gDb);
$events->setDateRange('2000-01-01', DATE_MAX);
$service = new EventICalExportService($gDb, $timezone); // the organization time zone
$ics = (string) $service->createCalendar($events->getDataSet()['recordset']);
```

Write the string to a file outside the working tree; the export already uses CRLF line endings
as RFC 5545 requires.

## Verifying the export

Check the document structurally before trusting it — a full iCal parser is often not installed:

- Balanced `BEGIN:`/`END:` components, every `VEVENT` carries `UID`, `DTSTAMP`, `SUMMARY` and
  `DTSTART`, the file ends with a CRLF.
- The counts add up: `VEVENT` blocks are the single events, masters and modified occurrences;
  generated occurrences never become own VEVENTs, cancelled occurrences appear as `EXDATE` of
  the master and modified occurrences as own VEVENTs sharing the master UID with a
  `RECURRENCE-ID` of the original begin.
- All-day events export as `DTSTART;VALUE=DATE` date values without time components; an
  open-ended all-day series with generated records exports without UNTIL.
- A non-UTC organization time zone produces a `VTIMEZONE` definition covering the transitions
  between the exported occurrences.

Deprecation warnings from the vendored `eluceo/ical` library under a newer PHP CLI are
pre-existing library noise, not an error of the export.

## Reference implementation

`scripts/seed-events-and-export.php` in this skill folder seeds the whole breadth described
above — ten single events, nine series with cancelled, modified and generated occurrences and
events around the DST transitions — and writes the export. Run it after the environment is up:

```
php .agents/skills/admidio-events-ical-export/scripts/seed-events-and-export.php [output.ics] [timezone]
```

It is re-runnable: it deletes its own previous events, recurrences and categories first. The
script documents every event type inline; adapt it instead of starting from scratch.
