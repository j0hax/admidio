<?php
/**
 * Seeds a large multitude of event types into the Admidio test database and exports
 * them as an iCalendar document.
 *
 * This is the reference implementation of the admidio-events-ical-export skill. It runs
 * against the test database configured by .env.test; never point it at a development or
 * production database.
 *
 * Event types covered:
 * - single events with start and end time, also across midnight and the year change
 * - multi-day events with times
 * - all-day events on a single day and across several days
 * - recurring events (daily, weekly with BYDAY, monthly with BYMONTHDAY, yearly,
 *   with INTERVAL, COUNT and UNTIL endings), including never-ending series
 * - recurring events with cancelled occurrences (EXDATE), modified occurrences
 *   (RECURRENCE-ID) and generated occurrences
 * - all-day recurring events with a cancelled and a moved all-day occurrence
 * - events around the daylight saving time transitions of the export time zone
 * - events with location, country, description, deadline, participant limit and highlight
 *
 * Usage: php seed-events-and-export.php [output.ics] [timezone]
 * The export defaults to the system temporary directory and Europe/Berlin.
 * The script is re-runnable: it deletes its own previous events first.
 */

declare(strict_types=1);

$admidioRoot = dirname(__DIR__, 4);
require $admidioRoot . '/tests/bootstrap.php';
require $admidioRoot . '/tests/bootstrap-admidio.php';

use Admidio\Categories\Entity\Category;
use Admidio\Events\Entity\Event;
use Admidio\Events\Repository\EventRecurrenceRepository;
use Admidio\Events\Repository\EventRepository;
use Admidio\Events\Service\EventICalExportService;
use Admidio\Events\Service\EventOccurrenceGenerator;
use Admidio\Events\ValueObject\EventRecurrenceRule;
use Admidio\Infrastructure\Database;
use Admidio\Organizations\Entity\Organization;
use Admidio\ProfileFields\ValueObjects\ProfileFields;
use Admidio\Users\Entity\User;

$outputFile = $argv[1] ?? (sys_get_temp_dir() . '/admidio-events.ics');
define('EXPORT_TIMEZONE', $argv[2] ?? 'Europe/Berlin');

$gDb = $GLOBALS['gDb'];

// Reset the data of a previous run of this script so it can be repeated. The events and the
// recurrence rules reference each other with foreign keys, so the reference from the events
// to their recurrence rule is cleared before both tables are emptied.
$gDb->queryPrepared('UPDATE ' . TBL_EVENTS . ' SET dat_evr_id = NULL');
$gDb->queryPrepared('DELETE FROM ' . TBL_EVENT_RECURRENCES);
$gDb->queryPrepared('DELETE FROM ' . TBL_EVENTS);
$gDb->queryPrepared(
    'DELETE FROM ' . TBL_CATEGORIES . ' WHERE cat_type = ? AND cat_name IN (?, ?)',
    array('EVT', 'Club Life', 'Competitions')
);

// Establish the same administrator context the integration tests use: the administrator
// membership created by the production installer acts on every event save. The settings
// manager is required, because Entity::getValue() formats timestamp columns with an empty
// format string without it, which breaks the deadline validation of the event entity.
$gCurrentOrgId = (int) $gDb->queryPrepared(
    'SELECT org_id FROM ' . TBL_ORGANIZATIONS . ' ORDER BY org_id LIMIT 1'
)->fetchColumn();
$gProfileFields = new ProfileFields($gDb, $gCurrentOrgId);
$administratorId = (int) $gDb->queryPrepared(
    'SELECT mem_usr_id
       FROM ' . TBL_MEMBERS . '
 INNER JOIN ' . TBL_ROLES . '
         ON rol_id = mem_rol_id
 INNER JOIN ' . TBL_CATEGORIES . '
         ON cat_id = rol_cat_id
      WHERE cat_org_id = ?
        AND rol_administrator = true
        AND rol_valid = true
        AND mem_begin <= ?
        AND mem_end > ?
   ORDER BY mem_id
      LIMIT 1',
    array($gCurrentOrgId, DATE_NOW, DATE_NOW)
)->fetchColumn();
if ($administratorId <= 0) {
    throw new RuntimeException('No active administrator membership found in the test database.');
}
$gCurrentUser = new User($gDb, $gProfileFields, $administratorId);
$gCurrentUserId = $administratorId;
$gValidLogin = true;
$gCurrentOrganization = new Organization($gDb, $gCurrentOrgId);
$gSettingsManager = $gCurrentOrganization->getSettingsManager();

// Two additional event categories next to the default categories of the installer.
$categoryIds = array();
foreach (array('SYS_COMMON', 'Club Life', 'Competitions') as $categoryName) {
    if ($categoryName === 'SYS_COMMON') {
        $categoryIds[$categoryName] = (int) $gDb->queryPrepared(
            'SELECT cat_id FROM ' . TBL_CATEGORIES . '
              WHERE cat_type = ? AND cat_org_id = ? AND cat_name = ?
           ORDER BY cat_id LIMIT 1',
            array('EVT', $gCurrentOrgId, 'SYS_COMMON')
        )->fetchColumn();
        continue;
    }
    $category = new Category($gDb);
    $category->setValue('cat_name', $categoryName);
    $category->setValue('cat_type', 'EVT');
    $category->setValue('cat_org_id', $gCurrentOrgId);
    $category->save();
    $categoryIds[$categoryName] = (int) $category->getValue('cat_id');
}

/**
 * Create and save one event record.
 * @param Database $gDb Database connection of the test environment.
 * @param int $catId ID of the event category the event belongs to.
 * @param string $headline Headline of the event.
 * @param string $begin Begin date time, stored in the organization time zone.
 * @param string $end End date time, stored in the organization time zone.
 * @param array<string,mixed> $values Additional dat_* column values, e.g. dat_all_day or
 *     dat_recurrence_status.
 * @return int ID of the saved event.
 */
function createEvent(Database $gDb, int $catId, string $headline, string $begin, string $end, array $values = array()): int
{
    $event = new Event($gDb);
    $event->setValue('dat_cat_id', $catId);
    $event->setValue('dat_headline', $headline);
    $event->setValue('dat_begin', $begin);
    $event->setValue('dat_end', $end);
    foreach ($values as $column => $value) {
        $event->setValue($column, $value);
    }
    $event->save();
    return (int) $event->getValue('dat_id');
}

/**
 * Create a recurring series like the event save workflow does: save the recurrence rule,
 * mark the master event, materialize the generated occurrences of the given horizon and
 * add cancelled and modified occurrences as exceptions.
 * @param Database $gDb Database connection of the test environment.
 * @param int $catId ID of the event category the series belongs to.
 * @param string $headline Headline of the master and of every occurrence.
 * @param string $masterBegin Begin of the master event, an actual occurrence of the rule.
 * @param string $masterEnd End of the master event.
 * @param array<string,mixed> $masterValues Additional dat_* column values of the master,
 *     e.g. dat_all_day or dat_location.
 * @param EventRecurrenceRule $rule Recurrence rule of the series.
 * @param int $generateCount Number of occurrences to materialize as generated events after
 *     the master, 0 to materialize none.
 * @param array<int,array{status:string,original:string,begin:string,end:string,values?:array<string,mixed>}> $exceptions
 *     Cancelled and modified occurrences; the original begin must be an actual occurrence
 *     of the rule.
 * @return int ID of the saved recurrence rule.
 */
function createSeries(
    Database $gDb,
    int $catId,
    string $headline,
    string $masterBegin,
    string $masterEnd,
    array $masterValues,
    EventRecurrenceRule $rule,
    int $generateCount,
    array $exceptions = array()
): int {
    $allDay = (bool) ($masterValues['dat_all_day'] ?? false);
    $masterId = createEvent($gDb, $catId, $headline, $masterBegin, $masterEnd, $masterValues);

    $recurrenceRepository = new EventRecurrenceRepository($gDb);
    $recurrence = $recurrenceRepository->save(
        $masterId,
        $rule,
        EXPORT_TIMEZONE,
        null
    );
    $recurrenceId = (int) $recurrence->getValue('evr_id');

    $master = new Event($gDb, $masterId);
    $master->setValue('dat_evr_id', $recurrenceId);
    $master->setValue('dat_recurrence_status', 'master');
    $master->save();

    // Materialize generated occurrences like EventSaveService does: every occurrence of the
    // rule except the master's own becomes an event record with the status 'generated'.
    if ($generateCount > 0) {
        $generator = new EventOccurrenceGenerator();
        $occurrences = $generator->generate(
            new DateTimeImmutable($masterBegin),
            new DateTimeImmutable($masterEnd),
            $rule,
            new DateTimeZone(EXPORT_TIMEZONE),
            $allDay
        );
        $generatedCount = 0;
        $lastGeneratedBegin = null;
        foreach ($occurrences as $occurrence) {
            if ($occurrence->getBegin()->format('Y-m-d H:i:s') === $masterBegin) {
                continue;
            }
            createEvent(
                $gDb,
                $catId,
                $headline,
                $occurrence->getBegin()->format('Y-m-d H:i:s'),
                $occurrence->getEnd()->format('Y-m-d H:i:s'),
                array(
                    'dat_evr_id' => $recurrenceId,
                    'dat_recurrence_status' => 'generated'
                )
            );
            $lastGeneratedBegin = $occurrence->getBegin();
            ++$generatedCount;
            if ($generatedCount >= $generateCount) {
                break;
            }
        }
        if ($lastGeneratedBegin !== null) {
            $recurrenceRepository->update($recurrenceId, $rule, EXPORT_TIMEZONE, $lastGeneratedBegin);
        }
    }

    foreach ($exceptions as $exception) {
        $values = array_merge(
            array(
                'dat_evr_id' => $recurrenceId,
                'dat_recurrence_status' => $exception['status'],
                'dat_recurrence_original_begin' => $exception['original']
            ),
            $exception['values'] ?? array()
        );
        createEvent($gDb, $catId, $headline, $exception['begin'], $exception['end'], $values);
    }

    return $recurrenceId;
}

$seeded = 0;
$before = (int) $gDb->queryPrepared('SELECT COUNT(*) FROM ' . TBL_EVENTS)->fetchColumn();

// ---------------------------------------------------------------------------
// Single events with start and end time
// ---------------------------------------------------------------------------
createEvent($gDb, $categoryIds['Club Life'], 'Spring Clean-up Day', '2027-04-10 09:00:00', '2027-04-10 14:00:00', array(
    'dat_description' => 'Joint clean-up of the club grounds. Gloves and tools are provided.',
    'dat_location' => 'Clubhouse Garden',
    'dat_country' => 'Germany'
));
++$seeded;

// Timed event crossing midnight and the year change.
createEvent($gDb, $categoryIds['Club Life'], "New Year's Eve Party", '2026-12-31 20:00:00', '2027-01-01 05:00:00', array(
    'dat_description' => 'Buffet, music and fireworks at midnight.',
    'dat_location' => 'Clubhouse Hall'
));
++$seeded;

// Multi-day event with times.
createEvent($gDb, $categoryIds['Competitions'], 'Hackathon', '2027-03-13 17:00:00', '2027-03-14 11:00:00', array(
    'dat_description' => '24 hours of coding for the club website.',
    'dat_location' => 'Makerspace'
));
++$seeded;

createEvent($gDb, $categoryIds['Club Life'], 'Board Strategy Retreat', '2027-09-17 14:00:00', '2027-09-18 18:00:00', array(
    'dat_description' => 'Two-day planning meeting of the board.',
    'dat_location' => 'Seminar House Lindenhof'
));
++$seeded;

// Event starting before the spring daylight saving transition (02:00 to 03:00).
createEvent($gDb, $categoryIds['Club Life'], 'DST Spring-Forward Night Hike', '2030-03-31 01:30:00', '2030-03-31 03:30:00', array(
    'dat_description' => 'Night hike across the daylight saving gap.'
));
++$seeded;

// Event spanning the autumn daylight saving transition (03:00 back to 02:00).
createEvent($gDb, $categoryIds['Club Life'], 'DST Fall-Back Overnight Vigil', '2030-10-26 22:00:00', '2030-10-27 04:00:00', array(
    'dat_description' => 'Overnight vigil across the repeated hour.'
));
++$seeded;

createEvent($gDb, $categoryIds['Competitions'], 'Charity Fun Run', '2027-06-05 08:30:00', '2027-06-05 12:00:00', array(
    'dat_description' => 'Charity run over 5 and 10 kilometers.',
    'dat_location' => 'City Park',
    'dat_country' => 'Germany',
    'dat_deadline' => '2027-05-29 23:59',
    'dat_max_members' => 150,
    'dat_highlight' => true
));
++$seeded;

// ---------------------------------------------------------------------------
// All-day events
// ---------------------------------------------------------------------------
createEvent($gDb, $categoryIds['Club Life'], 'Club Founding Anniversary', '2027-05-01 00:00:00', '2027-05-01 23:59:59', array(
    'dat_all_day' => true,
    'dat_description' => '75 years of the club.'
));
++$seeded;

createEvent($gDb, $categoryIds['Club Life'], 'Summer Camp', '2027-07-05 00:00:00', '2027-07-12 23:59:59', array(
    'dat_all_day' => true,
    'dat_description' => 'Eight-day summer camp for the youth group.',
    'dat_location' => 'Forest Campsite'
));
++$seeded;

createEvent($gDb, $categoryIds['Club Life'], 'Winter Holiday Bazaar', '2026-12-24 00:00:00', '2026-12-26 23:59:59', array(
    'dat_all_day' => true,
    'dat_location' => 'Clubhouse Hall'
));
++$seeded;

// ---------------------------------------------------------------------------
// Recurring series
// ---------------------------------------------------------------------------

// Weekly on Monday, Wednesday and Friday, never ending, with generated occurrences.
createSeries(
    $gDb,
    $categoryIds['SYS_COMMON'],
    'Morning Standup',
    '2027-01-04 09:00:00',
    '2027-01-04 09:30:00',
    array('dat_location' => 'Club Office'),
    new EventRecurrenceRule(EventRecurrenceRule::FREQUENCY_WEEKLY, 1, array('MO', 'WE', 'FR')),
    8
);
++$seeded;

// Weekly with an end date (UNTIL), one cancelled and one moved occurrence.
createSeries(
    $gDb,
    $categoryIds['SYS_COMMON'],
    'Team Meeting',
    '2027-02-02 18:00:00',
    '2027-02-02 19:30:00',
    array('dat_location' => 'Meeting Room 2'),
    new EventRecurrenceRule(
        EventRecurrenceRule::FREQUENCY_WEEKLY,
        1,
        array('TU'),
        null,
        null,
        EventRecurrenceRule::END_TYPE_UNTIL,
        new DateTimeImmutable('2027-06-30 18:00:00', new DateTimeZone(EXPORT_TIMEZONE))
    ),
    6,
    array(
        array(
            'status' => 'cancelled',
            'original' => '2027-02-16 18:00:00',
            'begin' => '2027-02-16 18:00:00',
            'end' => '2027-02-16 19:30:00'
        ),
        array(
            'status' => 'modified',
            'original' => '2027-03-02 18:00:00',
            'begin' => '2027-03-02 19:00:00',
            'end' => '2027-03-02 20:30:00',
            'values' => array('dat_location' => 'Meeting Room 5')
        )
    )
);
++$seeded;

// Daily series with a fixed number of occurrences (COUNT), one cancelled and one shifted.
createSeries(
    $gDb,
    $categoryIds['SYS_COMMON'],
    'Care Shift Roster',
    '2027-01-03 08:00:00',
    '2027-01-03 12:00:00',
    array('dat_location' => 'Care Station'),
    new EventRecurrenceRule(
        EventRecurrenceRule::FREQUENCY_DAILY,
        1,
        array(),
        null,
        null,
        EventRecurrenceRule::END_TYPE_COUNT,
        null,
        30
    ),
    5,
    array(
        array(
            'status' => 'cancelled',
            'original' => '2027-01-10 08:00:00',
            'begin' => '2027-01-10 08:00:00',
            'end' => '2027-01-10 12:00:00'
        ),
        array(
            'status' => 'modified',
            'original' => '2027-01-20 08:00:00',
            'begin' => '2027-01-20 14:00:00',
            'end' => '2027-01-20 18:00:00'
        )
    )
);
++$seeded;

// All-day weekly series with a cancelled and a moved all-day occurrence.
createSeries(
    $gDb,
    $categoryIds['Club Life'],
    'Weekly Volunteer Day',
    '2027-01-04 00:00:00',
    '2027-01-04 23:59:59',
    array('dat_all_day' => true),
    new EventRecurrenceRule(EventRecurrenceRule::FREQUENCY_WEEKLY, 1, array('MO')),
    4,
    array(
        array(
            'status' => 'cancelled',
            'original' => '2027-01-18 00:00:00',
            'begin' => '2027-01-18 00:00:00',
            'end' => '2027-01-18 23:59:59',
            'values' => array('dat_all_day' => true)
        ),
        array(
            'status' => 'modified',
            'original' => '2027-02-01 00:00:00',
            'begin' => '2027-02-02 00:00:00',
            'end' => '2027-02-02 23:59:59',
            'values' => array('dat_all_day' => true)
        )
    )
);
++$seeded;

// Monthly on the 15th, never ending, with one cancelled and one moved occurrence.
createSeries(
    $gDb,
    $categoryIds['SYS_COMMON'],
    'Members Assembly',
    '2027-02-15 19:00:00',
    '2027-02-15 21:00:00',
    array('dat_location' => 'Clubhouse Hall'),
    new EventRecurrenceRule(
        EventRecurrenceRule::FREQUENCY_MONTHLY,
        1,
        array(),
        15
    ),
    4,
    array(
        array(
            'status' => 'cancelled',
            'original' => '2027-03-15 19:00:00',
            'begin' => '2027-03-15 19:00:00',
            'end' => '2027-03-15 21:00:00'
        ),
        array(
            'status' => 'modified',
            'original' => '2027-04-15 19:00:00',
            'begin' => '2027-04-17 10:00:00',
            'end' => '2027-04-17 12:00:00'
        )
    )
);
++$seeded;

// Yearly series with a moved occurrence in the following year.
createSeries(
    $gDb,
    $categoryIds['SYS_COMMON'],
    'Annual General Meeting',
    '2027-03-20 10:00:00',
    '2027-03-20 16:00:00',
    array('dat_location' => 'Clubhouse Hall'),
    new EventRecurrenceRule(EventRecurrenceRule::FREQUENCY_YEARLY),
    0,
    array(
        array(
            'status' => 'modified',
            'original' => '2028-03-20 10:00:00',
            'begin' => '2028-03-25 11:00:00',
            'end' => '2028-03-25 17:00:00'
        )
    )
);
++$seeded;

// Every third month with a fixed number of occurrences.
createSeries(
    $gDb,
    $categoryIds['SYS_COMMON'],
    'Quarterly Board Review',
    '2027-01-11 18:30:00',
    '2027-01-11 20:00:00',
    array('dat_location' => 'Meeting Room 1'),
    new EventRecurrenceRule(
        EventRecurrenceRule::FREQUENCY_MONTHLY,
        3,
        array(),
        null,
        null,
        EventRecurrenceRule::END_TYPE_COUNT,
        null,
        6
    ),
    0
);
++$seeded;

// Yearly series in the summer.
createSeries(
    $gDb,
    $categoryIds['Competitions'],
    'Midsummer Night Run',
    '2027-06-21 21:00:00',
    '2027-06-21 23:30:00',
    array('dat_location' => 'City Park', 'dat_highlight' => true),
    new EventRecurrenceRule(EventRecurrenceRule::FREQUENCY_YEARLY),
    0
);
++$seeded;

// Yearly series anchored on a leap day.
createSeries(
    $gDb,
    $categoryIds['Club Life'],
    'Leap Day Celebration',
    '2028-02-29 19:00:00',
    '2028-02-29 23:00:00',
    array('dat_location' => 'Clubhouse Hall'),
    new EventRecurrenceRule(EventRecurrenceRule::FREQUENCY_YEARLY),
    0
);
++$seeded;

$after = (int) $gDb->queryPrepared('SELECT COUNT(*) FROM ' . TBL_EVENTS)->fetchColumn();

// ---------------------------------------------------------------------------
// iCalendar export
// ---------------------------------------------------------------------------
$events = new EventRepository($gDb);
$events->setDateRange('2000-01-01', DATE_MAX);
$recordset = $events->getDataSet()['recordset'];

$service = new EventICalExportService($gDb, EXPORT_TIMEZONE);
$ics = (string) $service->createCalendar($recordset);

file_put_contents($outputFile, $ics);

// Summary of the seeded data and the export.
$statusCounts = $gDb->queryPrepared(
    'SELECT COALESCE(dat_recurrence_status, \'single\') AS status, COUNT(*) AS amount
       FROM ' . TBL_EVENTS . '
   GROUP BY status
   ORDER BY status'
)->fetchAll();
echo "Events created: " . ($after - $before) . " (total in database: $after)\n";
foreach ($statusCounts as $row) {
    echo sprintf("  %-10s %d\n", $row['status'], $row['amount']);
}
echo "Exported event records: " . count($recordset) . "\n";
echo "VEVENT blocks: " . substr_count($ics, 'BEGIN:VEVENT') . "\n";
echo "RRULE lines: " . substr_count($ics, 'RRULE:') . "\n";
echo "EXDATE lines: " . substr_count($ics, 'EXDATE') . "\n";
echo "RECURRENCE-ID lines: " . substr_count($ics, 'RECURRENCE-ID') . "\n";
echo "DATE value properties: " . substr_count($ics, 'VALUE=DATE') . "\n";
echo "VTIMEZONE blocks: " . substr_count($ics, 'BEGIN:VTIMEZONE') . "\n";
echo "Bytes written to $outputFile: " . strlen($ics) . "\n";
