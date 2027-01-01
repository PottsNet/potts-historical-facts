<?php

declare(strict_types=1);

use Fisharebest\Webtrees\Date;
use Fisharebest\Webtrees\DB;
use Fisharebest\Webtrees\Fact;
use Fisharebest\Webtrees\Factories\CalendarDateFactory;
use Fisharebest\Webtrees\Factories\ElementFactory;
use Fisharebest\Webtrees\I18N;
use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Tree;
use Illuminate\Support\Collection;
use PottsNet\HistoricalFacts\ResidenceHistory;

require getenv('WT_TEST_ROOT') . '/vendor/autoload.php';
Registry::calendarDateFactory(new CalendarDateFactory());
Registry::elementFactory(new ElementFactory());
I18N::init('en-AU', true);
define('WT_DATA_DIR', getenv('RUNNER_TEMP') . '/historical-residence-test/');
$data = WT_DATA_DIR . 'modules/potts_historical_facts/data/';
mkdir($data, 0775, true);

$db = new DB();
$db->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
$db->setAsGlobal();
DB::connection()->statement('CREATE TABLE module_setting (module_name TEXT, setting_name TEXT, setting_value TEXT, PRIMARY KEY(module_name, setting_name))');
$module = require dirname(__DIR__) . '/module.php';
$module->setName('potts_historical_facts');

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function invoke(object $module, string $method, mixed ...$args): mixed
{
    return (new ReflectionMethod($module, $method))->invoke($module, ...$args);
}

// Fixtures supply the current viewer's access decision; the module must use
// those filtered Fact objects rather than raw GEDCOM. Date parsing and generated
// historic Fact objects are real webtrees classes.
class TestPerson extends Individual
{
    public bool $visible = true;
    public bool $member = false;
    public array $fixtureFacts = [];

    public function canShow(?int $access_level = null): bool
    {
        return $this->visible;
    }

    public function facts(array $filter = [], bool $sort = false, ?int $access_level = null, bool $ignore_deleted = false): Collection
    {
        return new Collection(array_values(array_filter($this->fixtureFacts, fn (Fact $fact): bool =>
            ($filter === [] || in_array(substr($fact->tag(), 5), $filter, true))
            && $fact->canShow($access_level)
            && (!$ignore_deleted || !$fact->isPendingDeletion()))));
    }

    public function tag(): string
    {
        return 'INDI';
    }

    public function gedcom(): string
    {
        throw new RuntimeException('Raw GEDCOM must not be read');
    }
}

class TestFact extends Fact
{
    public function __construct(string $gedcom, private TestPerson $person, private bool $private = false)
    {
        parent::__construct($gedcom, $person, md5($gedcom));
    }

    public function canShow(?int $access_level = null): bool
    {
        return !$this->private || $this->person->member;
    }
}

$tree = new Tree(9001, 'fixture', 'Fixture', '', 'fixture.ged', true, false, null, null);
function person(Tree $tree, array $events, bool $member = false): TestPerson
{
    $person = new TestPerson('I1', "0 @I1@ INDI\n1 NAME Test /Person/", null, $tree);
    $person->member = $member;
    foreach ($events as $event) {
        [$tag, $date, $place] = $event;
        $fact = new TestFact("1 " . $tag . "\n2 DATE " . $date . ($place === '' ? '' : "\n2 PLAC " . $place), $person, $event[3] ?? false);
        if ($event[4] ?? false) {
            $fact->setPendingAddition();
        }
        $person->fixtureFacts[] = $fact;
    }
    return $person;
}

function rows(object $module, TestPerson $person): string
{
    return implode("\n", $module->historicEventsForIndividual($person)->map(static fn (Fact $fact): string => $fact->gedcom())->all());
}
function has(string $rows, string $name): bool
{
    return str_contains($rows, '1 EVEN ' . $name . "\n");
}

$fixtures = [
    'en_IE' => [
        '1 JAN 1835;;Irish childhood',
        '31 DEC 1843;;Irish pre-migration',
        '1 JAN 1844;;Irish arrival-day',
        '1844;;Irish vague migration year',
        '1 FEB 1845;;Irish post-migration',
        '1 JAN 1871;;Irish return',
    ],
    'en_AU' => [
        '1 JAN 1835;;Australian pre-migration',
        '31 DEC 1843;;Australian previous-day',
        '1 JAN 1844;;Australian arrival-day',
        '1844;;Australian vague migration year',
        '1 FEB 1845;;Australian post-migration',
        '1 JAN 1871;;Australian after return',
        '1 JAN 1901;;Australian after death',
    ],
    'en_US' => ['1 FEB 1845;;American history'],
    'en_WLD' => ['1 FEB 1845;;World history'],
    'en_GB' => ['1 FEB 1845;;British history'],
    'en_SCT' => ['1 FEB 1845;;Scottish history'],
    'en_DE' => ['1 FEB 1845;;German history'],
    'de_DE' => ['1 FEB 1845;;Deutsche Geschichte'],
];
foreach ($fixtures as $code => $events) {
    file_put_contents($data . $code . '.csv', "#date;end_date;event_text;link;category\n" . implode("\n", array_map(fn (string $e): string => $e . ';https://example.org/history;History', $events)) . "\n");
}
$module->setPreference('ENABLED_COLLECTIONS', 'en_IE,en_AU,en_US,en_WLD,en_GB,en_SCT,en_DE');
$module->setPreference('DEFAULT_COLLECTIONS', 'en_AU,en_WLD');
$module->setPreference('FOLLOW_RESIDENCE', '1');

$life = [
    ['BIRT', '1 JAN 1820', 'Cork, Ireland'],
    ['IMMI', '1 JAN 1844', 'Melbourne, Victoria, Australia'],
    ['DEAT', '1 JAN 1890', 'Melbourne, Victoria, Australia'],
];
$person = person($tree, $life);
$result = rows($module, $person);
check(has($result, 'Irish childhood') && has($result, 'Irish pre-migration'), 'Irish facts before immigration');
check(!has($result, 'Irish arrival-day') && !has($result, 'Irish post-migration'), 'No Irish facts after immigration');
check(!has($result, 'Australian pre-migration') && !has($result, 'Australian previous-day'), 'No Australian facts before immigration');
check(has($result, 'Australian arrival-day') && has($result, 'Australian post-migration'), 'Australian facts from immigration');
check(has($result, 'World history') && !has($result, 'American history') && !has($result, 'Australian after death'), 'World opt-in and lifespan');
check(str_contains($result, '__POTTS_HISTORY_AGE__') && str_contains($result, '24 years'), 'Age retained from birth');
check(has($result, 'Australian vague migration year') && !has($result, 'Irish vague migration year'), 'Year-only event wholly lies in destination on exact 1 January move');

$midYear = $life;
$midYear[1][1] = '1 JUL 1844';
$result = rows($module, person($tree, $midYear));
check(has($result, 'Irish arrival-day') && !has($result, 'Australian arrival-day'), 'Move in middle of year preserves earlier country');
check(!has($result, 'Irish vague migration year') && !has($result, 'Australian vague migration year'), 'Imprecise event across an exact midyear move is unassigned');

$estimated = $life;
$estimated[1][1] = 'ABT 1 JAN 1844';
$result = rows($module, person($tree, $estimated));
check(!has($result, 'Australian arrival-day') && has($result, 'Australian post-migration'), 'Estimated migration is not an exact transition');

$partial = $life;
$partial[1][1] = '1844';
$result = rows($module, person($tree, $partial));
check(!has($result, 'Irish vague migration year') && !has($result, 'Australian vague migration year') && !has($result, 'Australian arrival-day'), 'Year-only migration does not invent a day');
check(has($result, 'Irish pre-migration') && has($result, 'Australian post-migration'), 'Partial-date transition retains years on either side');

$yearPair = $partial;
$yearPair[] = ['EMIG', '1844', 'Cork, Ireland'];
$result = rows($module, person($tree, $yearPair));
check(!has($result, 'Irish vague migration year') && !has($result, 'Australian vague migration year') && has($result, 'Australian post-migration'), 'Year-only departure and arrival with distinct named countries retain arrival after the uncertainty gap');

$travel = $life;
$travel[] = ['EMIG', '31 DEC 1843', 'Cork, Ireland'];
$travel[] = ['RESI', '1 JAN 1870', 'Dublin, Ireland'];
$result = rows($module, person($tree, $travel));
check(!has($result, 'Irish pre-migration') && has($result, 'Australian arrival-day') && has($result, 'Irish return') && !has($result, 'Australian after return'), 'Departure, arrival and return migration');

$private = $life;
$private[1][3] = true;
$guest = person($tree, $private);
$member = person($tree, $private, true);
check(!has(rows($module, $guest), 'Australian post-migration') && has(rows($module, $guest), 'Irish post-migration'), 'Private move not inferred for guests');
check(has(rows($module, $member), 'Australian post-migration'), 'Visible move applied for permitted viewer');
$privateBirth = $life;
$privateBirth[0][3] = true;
check(rows($module, person($tree, $privateBirth)) === '', 'No dates or derived ages from a private birth');
$pending = $life;
$pending[1][4] = true;
check(!has(rows($module, person($tree, $pending)), 'Australian post-migration'), 'Pending move excluded');
$hidden = person($tree, $life);
$hidden->visible = false;
check(rows($module, $hidden) === '', 'Hidden individual excluded');

$unknown = $life;
$unknown[1][2] = 'Unknown destination';
$result = rows($module, person($tree, $unknown));
check(!has($result, 'Irish post-migration') && !has($result, 'Australian post-migration') && has($result, 'World history'), 'Unknown destination is not assigned to either country');
$uk = [['BIRT', '1 JAN 1820', 'Glasgow, Scotland, United Kingdom'], ['DEAT', '1 JAN 1890', 'Scotland']];
$result = rows($module, person($tree, $uk));
check(has($result, 'British history') && has($result, 'Scottish history') && !has($result, 'Irish childhood'), 'Home nation and UK collections');
$german = person($tree, [['BIRT', '1 JAN 1820', 'Deutschland']]);
$result = invoke($module, 'buildHistoricalEventGedcom', 'de-DE', $german)->implode("\n");
check(str_contains($result, 'Deutsche Geschichte') && !str_contains($result, 'German history'), 'Language preference retained');

$_COOKIE['potts_history_collections'] = 'en_US';
$result = rows($module, $person);
check(has($result, 'American history') && !has($result, 'Irish childhood') && !has($result, 'Australian post-migration'), 'Explicit visitor collection overrides residence');
unset($_COOKIE['potts_history_collections']);
$module->setPreference('FOLLOW_RESIDENCE', '0');
$result = rows($module, $person);
check(has($result, 'Australian pre-migration') && !has($result, 'Irish childhood'), 'Existing default remains unchanged when feature disabled');

$module->setPreference('FOLLOW_RESIDENCE', '1');
$module->setPreference('ENABLED_COLLECTIONS', 'en_AU,en_WLD');
$result = rows($module, $person);
check(!has($result, 'Irish childhood') && has($result, 'Australian post-migration'), 'Disabled collection never auto-selected');

check(ResidenceHistory::country('Dublin, Ireland') === 'IE' && ResidenceHistory::country('Victoria') === null, 'No ambiguous city or state guessing');
check(ResidenceHistory::country('Melbourne, Victoria, Australia') === 'AU', 'Explicit country aliases');
check(ResidenceHistory::matches(ResidenceHistory::periods([
    ['start' => 10, 'end' => 10, 'country' => 'IE', 'tag' => 'BIRT'],
    ['start' => 20, 'end' => 20, 'country' => 'IE', 'tag' => 'EMIG'],
    ['start' => 20, 'end' => 20, 'country' => 'AU', 'tag' => 'IMMI'],
], 40), 'AU', 20, 20), 'Same-day departure and arrival');

echo "Residence-aware historical event integration checks passed.\n";
