<?php

/**
 * Tests for State::get_amendment_attempts(), which shows the bills from Richmond Sunlight that cite
 * a law, with links to video of them, and stores them in laws_meta so that most page views don't
 * call Richmond Sunlight's API.
 *
 * These run against a scratch edition built inside the test database, holding a single law, so
 * that they neither depend on nor disturb whatever the import produced. Richmond Sunlight's API is
 * never called: requests go to canned responses instead (see state()).
 *
 * PHP version 8
 *
 * @license   http://www.gnu.org/licenses/gpl.html GPL 3
 */

class AmendmentAttemptsTest extends PHPUnit\Framework\TestCase
{
    private Database $db;
    private int $edition_id;
    private int $law_id;
    private string $section_number;

    /*
     * The responses that the API gives for a section cited by one bill, with video of it.
     */
    private const BILLS = [[
        'year' => '2027',
        'number' => 'hb1234',
        'catch_line' => 'Motor vehicles; speed limits.',
        'summary' => 'Not stored, because law pages do not use it.',
        'outcome' => null,
        'chamber' => 'house',
        'legislator' => 'Not stored either.',
        'url' => 'https://www.richmondsunlight.com/bill/2027/hb1234/',
    ]];

    private const VIDEO = [[
        'slug' => 'b2c3',
        'year' => '2027',
        'bill_number' => 'HB1234',
        'date' => '2027-01-15',
        'chamber' => 'house',
        'url' => 'https://www.richmondsunlight.com/video/b2c3/',
    ]];

    protected function setUp(): void
    {
        global $db, $cache;

        $this->db = new Database(PDO_DSN, PDO_USERNAME, PDO_PASSWORD);
        $db = $this->db;

        /*
         * Without a cache, failed requests aren't remembered. The test of that sets up its own.
         */
        $cache = null;

        /*
         * Law::store_metadata() writes laws_meta.edition_id, which is added by a migration rather
         * than by statedecoded.sql. Skip rather than error if the migrations have not been run.
         */
        $columns = $this->db->query('SHOW COLUMNS FROM laws_meta LIKE "edition_id"');
        if ($columns === false || $columns->rowCount() === 0) {
            $this->markTestSkipped(
                'laws_meta.edition_id is missing — run `statedecoded migrate` first.'
            );
        }

        $this->createScratchLaw();
    }

    protected function tearDown(): void
    {
        if (isset($this->edition_id)) {
            /*
             * laws cascades from editions, and laws_meta from laws.
             */
            $statement = $this->db->prepare('DELETE FROM editions WHERE id = :id');
            $statement->execute([':id' => $this->edition_id]);
        }
    }

    private function createScratchLaw(): void
    {
        $statement = $this->db->prepare(
            'INSERT INTO editions (name, slug, date_created, current, order_by)
                VALUES ("Amendment Attempts Test", :slug, NOW(), 0, 9999)'
        );
        $statement->execute([':slug' => 'rs-test-' . uniqid()]);
        $this->edition_id = (int) $this->db->lastInsertId();

        /*
         * A section number of this test's own, so that Memcached keys from other runs can't
         * interfere.
         */
        $this->section_number = '99-' . substr(uniqid(), -8);

        $statement = $this->db->prepare(
            'INSERT INTO laws (edition_id, section, catch_line, text, date_created)
                VALUES (:edition_id, :section, "Test law", "Text.", NOW())'
        );
        $statement->execute([
            ':edition_id' => $this->edition_id,
            ':section' => $this->section_number,
        ]);
        $this->law_id = (int) $this->db->lastInsertId();
    }

    /**
     * A State for the scratch law, whose requests to Richmond Sunlight get canned responses
     * instead of going to the API. Each request is recorded in $requests.
     *
     * @param string|false $bills the response to the bills request (false for a failed request)
     * @param string|false $video the response to the video request
     */
    private function state($bills, $video = false): State
    {
        $state = new class extends State {
            public $responses = [];
            public $requests = [];

            protected function richmond_sunlight_request($url)
            {
                $this->requests[] = $url;
                $endpoint = (strpos($url, '/section-video/') !== false) ? 'video' : 'bills';
                return $this->responses[$endpoint];
            }
        };

        $state->section_id = $this->law_id;
        $state->section_number = $this->section_number;
        $state->responses = ['bills' => $bills, 'video' => $video];

        return $state;
    }

    /**
     * The value stored in laws_meta for the scratch law under each key, newest last.
     */
    private function stored(string $meta_key): array
    {
        $statement = $this->db->prepare(
            'SELECT meta_value FROM laws_meta
                WHERE law_id = :law_id AND meta_key = :meta_key
                ORDER BY id'
        );
        $statement->execute([':law_id' => $this->law_id, ':meta_key' => $meta_key]);
        return $statement->fetchAll(PDO::FETCH_COLUMN);
    }

    /**
     * Make the scratch law's stored records look as though they were stored some time ago.
     */
    private function age(string $interval): void
    {
        $this->db->exec(
            'UPDATE laws_meta SET date_created = NOW() - INTERVAL ' . $interval
            . ' WHERE law_id = ' . $this->law_id
        );
    }

    private static function json(array $data): string
    {
        return json_encode($data);
    }

    private static function noBills(): string
    {
        return self::json(['error' => ['message' => 'No Bills Found']]);
    }


    public function testFetchesBillsAndVideoAndStoresThem(): void
    {
        $state = $this->state(self::json(self::BILLS), self::json(self::VIDEO));

        $this->assertTrue($state->get_amendment_attempts());
        $this->assertCount(2, $state->requests);

        $this->assertCount(1, $state->bills);
        $this->assertSame('HB1234', $state->bills[0]->number);
        $this->assertSame(
            'Motor vehicles; speed limits. <span class="bill-video">Video: '
                . '<a href="https://www.richmondsunlight.com/video/b2c3/">House, Jan 15</a></span>',
            $state->bills[0]->catch_line
        );

        /*
         * Only the fields that law pages use are stored, and the catch line is stored without the
         * video links, which are added each time that the bills are shown.
         */
        $stored = json_decode($this->stored('amendment_attempts')[0], true);
        $this->assertSame([[
            'year' => '2027',
            'number' => 'hb1234',
            'catch_line' => 'Motor vehicles; speed limits.',
            'outcome' => null,
            'url' => 'https://www.richmondsunlight.com/bill/2027/hb1234/',
        ]], $stored);
        $this->assertCount(1, $this->stored('amendment_video'));

        /*
         * Records belong to the law's edition, so that importing it again deletes them.
         */
        $statement = $this->db->prepare(
            'SELECT DISTINCT edition_id FROM laws_meta WHERE law_id = :law_id'
        );
        $statement->execute([':law_id' => $this->law_id]);
        $this->assertSame([$this->edition_id], array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN)));
    }

    public function testStoredRecordsAreUsedWithoutCallingTheApi(): void
    {
        $this->state(self::json(self::BILLS), self::json(self::VIDEO))->get_amendment_attempts();
        $this->age('1 HOUR');

        /*
         * Were the API called, these requests would fail.
         */
        $state = $this->state(false, false);

        $this->assertTrue($state->get_amendment_attempts());
        $this->assertSame([], $state->requests);
        $this->assertSame('HB1234', $state->bills[0]->number);
        $this->assertStringContainsString('bill-video', $state->bills[0]->catch_line);
    }

    public function testSectionWithNoBillsIsStoredAsEmpty(): void
    {
        $state = $this->state(self::noBills());

        $this->assertFalse($state->get_amendment_attempts());
        $this->assertCount(1, $state->requests, 'Video is not requested when there are no bills.');
        $this->assertSame(['[]'], $this->stored('amendment_attempts'));

        $state = $this->state(false);
        $this->assertFalse($state->get_amendment_attempts());
        $this->assertSame([], $state->requests, 'Having no bills is remembered.');
    }

    public function testExpiredRecordsAreFetchedAgainAndReplaced(): void
    {
        $this->state(self::json(self::BILLS), self::json(self::VIDEO))->get_amendment_attempts();

        /*
         * Older than the longest that records are kept, at any time of year.
         */
        $this->age('31 DAY');

        $new_bill = self::BILLS;
        $new_bill[0]['number'] = 'sb99';
        $state = $this->state(self::json($new_bill), self::json([]));

        $this->assertTrue($state->get_amendment_attempts());
        $this->assertCount(2, $state->requests);
        $this->assertSame('SB99', $state->bills[0]->number);

        $this->assertCount(1, $this->stored('amendment_attempts'), 'The old record is replaced.');
        $this->assertStringContainsString('sb99', $this->stored('amendment_attempts')[0]);
        $this->assertSame(['[]'], $this->stored('amendment_video'));
    }

    public function testFailedRequestIsNotStored(): void
    {
        $state = $this->state(false);

        $this->assertFalse($state->get_amendment_attempts());
        $this->assertSame([], $this->stored('amendment_attempts'));
    }

    public function testExpiredRecordIsShownWhenTheApiFails(): void
    {
        $this->state(self::json(self::BILLS), self::json(self::VIDEO))->get_amendment_attempts();
        $this->age('31 DAY');

        $state = $this->state(false, false);

        $this->assertTrue($state->get_amendment_attempts());
        $this->assertCount(2, $state->requests);
        $this->assertSame('HB1234', $state->bills[0]->number);
        $this->assertStringContainsString('bill-video', $state->bills[0]->catch_line);

        /*
         * The record is kept, still expired, so that the next page view tries the API again.
         */
        $this->assertCount(1, $this->stored('amendment_attempts'));
        $this->assertStringContainsString('hb1234', $this->stored('amendment_attempts')[0]);
    }

    public static function months(): array
    {
        $months = [];
        foreach (range(1, 12) as $month) {
            $in_session = ($month >= 11 || $month <= 4);
            $months[date('F', mktime(0, 0, 0, $month, 1))] = [$month, $in_session ? 86400 : 2592000];
        }
        return $months;
    }

    /**
     * @dataProvider months
     */
    public function testRecordsAreKeptForADayInSessionAndThirtyDaysOtherwise(int $month, int $seconds): void
    {
        $max_age = new ReflectionMethod(State::class, 'richmond_sunlight_max_age');
        $this->assertSame($seconds, $max_age->invoke(new State(), $month));
    }

    public function testFailedRequestIsRememberedForEveryHostname(): void
    {
        global $cache;

        $host = getenv('MEMCACHED_HOST');
        if (!$host || !class_exists('Memcached')) {
            $this->markTestSkipped('Set MEMCACHED_HOST, and install the memcached extension, to test this.');
        }

        $memcached = new Memcached();
        $memcached->addServer($host, (int) (getenv('MEMCACHED_PORT') ?: 11211));
        if ($memcached->set('va-decoded-test', 'y', 10) === false) {
            $this->markTestSkipped("Can't reach Memcached at $host.");
        }

        /*
         * The State class uses the Memcached connection of statedecoded's Cache class, which is
         * all that this stands in for.
         */
        $cache = new stdClass();
        $cache->cache = $memcached;

        $_SERVER['SERVER_NAME'] = 'beta.vacode.org';
        $state = $this->state(false);
        $this->assertFalse($state->get_amendment_attempts());
        $this->assertCount(1, $state->requests);

        /*
         * Another hostname, right afterward, doesn't try again.
         */
        $_SERVER['SERVER_NAME'] = 'vacode.org';
        $state = $this->state(self::json(self::BILLS), self::json(self::VIDEO));
        $this->assertFalse($state->get_amendment_attempts());
        $this->assertSame([], $state->requests);

        $key = substr(md5('vacode.org'), 0, 8) . ':amendment_attempts-unavailable-' . $this->section_number;
        $this->assertSame('y', $memcached->get($key));
        $memcached->delete($key);
    }
}
