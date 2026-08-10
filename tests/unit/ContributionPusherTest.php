<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Tests\Unit;

use OCA\MoodleCollectivesSync\Db\Contribution;
use OCA\MoodleCollectivesSync\Db\ContributionMapper;
use OCA\MoodleCollectivesSync\Exception\UpstreamException;
use OCA\MoodleCollectivesSync\Service\ContributionPusher;
use OCA\MoodleCollectivesSync\Service\MoodleClient;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class ContributionPusherTest extends TestCase {

    /** @var Contribution[] rows as the mapper last saw them */
    private array $updated = [];

    private function row(string $uuid, int $attempts = 0, ?int $pageId = 195): Contribution {
        $row = new Contribution();
        $row->setContributionId($uuid);
        $row->setMoodleSite('http://moodle.mnc.local');
        $row->setCmid(13);
        $row->setCollectiveId(8);
        $row->setPageId($pageId);
        $row->setNcUid('mdl-7');
        $row->setOccurredAt(1785283200);
        $row->setDeliveryState('pending');
        $row->setAttempts($attempts);
        $row->setNextAttemptAt(0);
        return $row;
    }

    /** @param Contribution[] $rows */
    private function mapper(array $rows): ContributionMapper&MockObject {
        $mapper = $this->createMock(ContributionMapper::class);
        $mapper->method('claimBatch')->willReturn($rows);
        $mapper->method('update')->willReturnCallback(function (Contribution $c) {
            $this->updated[] = $c;
            return $c;
        });
        return $mapper;
    }

    /**
     * @param array<string,string>|\Throwable $outcome
     */
    private function client(array|\Throwable $outcome, bool $configured = true): MoodleClient&MockObject {
        $client = $this->createMock(MoodleClient::class);
        $client->method('isConfigured')->willReturn($configured);
        if ($outcome instanceof \Throwable) {
            $client->method('push')->willThrowException($outcome);
        } else {
            $client->method('push')->willReturn($outcome);
        }
        return $client;
    }

    // --- The three terminal successes ---------------------------------------

    /** @dataProvider terminalSuccesses */
    public function testEveryTerminalSuccessMarksTheRowSent(string $state): void {
        // accepted, duplicate and unmapped are ALL successes. Delivery is
        // at-least-once, so a duplicate means a previous attempt landed and the
        // response was lost — treating it as failure would retry forever. And
        // unmapped is something no retry can fix, so retrying is pure noise.
        $pusher = new ContributionPusher(
            $this->mapper([$this->row('aaa')]),
            $this->client(['aaa' => $state]),
            new NullLogger()
        );
        $summary = $pusher->drain(50, 1785283200);

        $this->assertSame(1, $summary['sent']);
        $this->assertSame(0, $summary['failed']);
        $this->assertSame(0, $summary['dead']);
        $this->assertSame('sent', $this->updated[0]->getDeliveryState());
    }

    public static function terminalSuccesses(): array {
        return [['accepted'], ['duplicate'], ['unmapped']];
    }

    public function testAnAcceptedRowRecordsNoError(): void {
        $pusher = new ContributionPusher(
            $this->mapper([$this->row('aaa')]),
            $this->client(['aaa' => 'accepted']),
            new NullLogger()
        );
        $pusher->drain(50, 1785283200);
        $this->assertNull($this->updated[0]->getLastError());
    }

    public function testADuplicateOrUnmappedRowRecordsWhyItWasNotAccepted(): void {
        // Marked sent, but an operator looking at the table must be able to tell
        // "Moodle recorded this" from "Moodle could not place this account".
        $pusher = new ContributionPusher(
            $this->mapper([$this->row('aaa')]),
            $this->client(['aaa' => 'unmapped']),
            new NullLogger()
        );
        $pusher->drain(50, 1785283200);
        $this->assertSame('sent', $this->updated[0]->getDeliveryState());
        $this->assertSame('unmapped', $this->updated[0]->getLastError());
    }

    // --- Failures ----------------------------------------------------------

    public function testARetryableBatchFailureBacksOffEveryRowAndLosesNone(): void {
        $rows = [$this->row('aaa'), $this->row('bbb')];
        $pusher = new ContributionPusher(
            $this->mapper($rows),
            $this->client(new UpstreamException('transport', 503)),
            new NullLogger()
        );
        $summary = $pusher->drain(50, 1785283200);

        $this->assertSame(2, $summary['failed']);
        $this->assertSame(0, $summary['dead']);
        foreach ($this->updated as $row) {
            $this->assertSame('pending', $row->getDeliveryState());
            $this->assertSame(1, $row->getAttempts());
            $this->assertGreaterThan(1785283200, $row->getNextAttemptAt());
        }
    }

    public function testATerminalBatchFailureKillsTheRowsImmediately(): void {
        // A bad token or a signature Moodle cannot verify needs an admin. Twelve
        // attempts of backoff would only delay the diagnosis by four days.
        $pusher = new ContributionPusher(
            $this->mapper([$this->row('aaa')]),
            $this->client(new UpstreamException('moodle: invalidtoken', 400)),
            new NullLogger()
        );
        $summary = $pusher->drain(50, 1785283200);

        $this->assertSame(1, $summary['dead']);
        $this->assertSame('dead', $this->updated[0]->getDeliveryState());
    }

    public function testARowDiesOnceItRunsOutOfAttempts(): void {
        $pusher = new ContributionPusher(
            $this->mapper([$this->row('aaa', ContributionPusher::MAX_ATTEMPTS - 1)]),
            $this->client(new UpstreamException('still down', 503)),
            new NullLogger()
        );
        $summary = $pusher->drain(50, 1785283200);

        $this->assertSame(1, $summary['dead']);
        $this->assertSame(ContributionPusher::MAX_ATTEMPTS, $this->updated[0]->getAttempts());
    }

    public function testARowWithNoVerdictIsRetriedNotAssumedDelivered(): void {
        // Moodle answered, but said nothing about this row. Assuming success would
        // drop contributions on the floor the moment the far side's batching
        // behaviour changed.
        $pusher = new ContributionPusher(
            $this->mapper([$this->row('aaa'), $this->row('bbb')]),
            $this->client(['aaa' => 'accepted']),
            new NullLogger()
        );
        $summary = $pusher->drain(50, 1785283200);

        $this->assertSame(1, $summary['sent']);
        $this->assertSame(1, $summary['failed']);
        $this->assertSame('pending', $this->updated[1]->getDeliveryState());
    }

    public function testAnUnknownPerItemStateIsTerminal(): void {
        $pusher = new ContributionPusher(
            $this->mapper([$this->row('aaa')]),
            $this->client(['aaa' => 'rejected']),
            new NullLogger()
        );
        $this->assertSame(1, $pusher->drain(50, 1785283200)['dead']);
    }

    // --- Not configured is not a failure ------------------------------------

    public function testAnUnconfiguredPushConsumesNoAttemptAndTouchesNothing(): void {
        // Burning twelve attempts of backoff on a site that was simply not wired
        // up yet means an admin who configures the token a week later gets
        // nothing at all. The rows stay exactly as claimBatch() found them, so
        // they fire on the next drain after configuration.
        $mapper = $this->mapper([$this->row('aaa')]);
        $mapper->expects($this->never())->method('update');

        $client = $this->client([], configured: false);
        $client->expects($this->never())->method('push');

        $pusher = new ContributionPusher($mapper, $client, new NullLogger());
        $summary = $pusher->drain(50, 1785283200);

        $this->assertSame(1, $summary['skipped']);
        $this->assertSame(0, $summary['failed']);
        $this->assertSame(0, $summary['dead']);
    }

    public function testAnEmptyQueueMakesNoRequest(): void {
        $client = $this->client([]);
        $client->expects($this->never())->method('push');

        $pusher = new ContributionPusher($this->mapper([]), $client, new NullLogger());
        $this->assertSame(
            ['claimed' => 0, 'sent' => 0, 'failed' => 0, 'dead' => 0, 'skipped' => 0],
            $pusher->drain(50, 1785283200)
        );
    }

    // --- Wire shape --------------------------------------------------------

    public function testHyphensAreStrippedFromTheIdOnTheWireButNotInTheRow(): void {
        // Moodle's PARAM_ALPHANUMEXT rejects hyphens, and widening that type would
        // accept far more than an idempotency key should. The STORED value keeps
        // its hyphens: this is a wire-format detail, not a change of identity —
        // and the verdict must still be matched back to the right row.
        $uuid = 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee';
        $stripped = str_replace('-', '', $uuid);

        $pushed = null;
        $client = $this->createMock(MoodleClient::class);
        $client->method('isConfigured')->willReturn(true);
        $client->method('push')->willReturnCallback(function (array $items) use (&$pushed, $stripped) {
            $pushed = $items;
            return [$stripped => 'accepted'];
        });

        $pusher = new ContributionPusher($this->mapper([$this->row($uuid)]), $client, new NullLogger());
        $summary = $pusher->drain(50, 1785283200);

        $this->assertSame($stripped, $pushed[0]['contribution_id']);
        $this->assertSame(1, $summary['sent'], 'the verdict must map back to the row it came from');
        $this->assertSame($uuid, $this->updated[0]->getContributionId());
    }

    public function testANullPageIdTravelsAsZero(): void {
        // Moodle's PARAM_INT has no null; the receiving end turns 0 back into null.
        $pushed = null;
        $client = $this->createMock(MoodleClient::class);
        $client->method('isConfigured')->willReturn(true);
        $client->method('push')->willReturnCallback(function (array $items) use (&$pushed) {
            $pushed = $items;
            return ['aaa' => 'accepted'];
        });

        $pusher = new ContributionPusher($this->mapper([$this->row('aaa', 0, null)]), $client, new NullLogger());
        $pusher->drain(50, 1785283200);

        $this->assertSame(0, $pushed[0]['page_id']);
    }

    // --- Backoff -----------------------------------------------------------

    public function testEveryBackoffFallsInItsAttemptsEqualJitterBand(): void {
        // A jitter implementation that can return 0 turns the first retry into a
        // tight loop — a defect this project already fixed once on the Moodle side.
        //
        // Asserts the exact band rather than "the maximum grows": once the base
        // caps at an hour the sampled maximum stops rising, so a monotonicity
        // check on samples fails on a correct implementation roughly one run in
        // ten. Equal jitter means every value lies in [base/2, base], and the
        // base itself is deterministic.
        for ($attempt = 1; $attempt <= 12; $attempt++) {
            $base = min(3600, (int) (30 * (2 ** ($attempt - 1))));
            $floor = max(1, intdiv($base, 2));
            for ($i = 0; $i < 40; $i++) {
                $wait = ContributionPusher::backoff($attempt);
                $this->assertGreaterThanOrEqual($floor, $wait, "attempt {$attempt} waited less than base/2");
                $this->assertLessThanOrEqual($base, $wait, "attempt {$attempt} exceeded its base");
                $this->assertGreaterThanOrEqual(1, $wait, "attempt {$attempt} must never wait 0s");
            }
        }
    }

    public function testTheBandWidensWithAttemptsAndThenStopsAtAnHour(): void {
        // The growth, asserted where it is deterministic: the bands for early and
        // late attempts cannot overlap, and no attempt ever exceeds the cap.
        // Attempt 1's band is [15, 30]; attempt 5's is [240, 480]; attempt 8's
        // base is 30 * 2^7 = 3840, which the cap pulls down to 3600.
        for ($i = 0; $i < 25; $i++) {
            $this->assertLessThan(240, ContributionPusher::backoff(1), 'early attempts retry soon');
            $this->assertGreaterThanOrEqual(240, ContributionPusher::backoff(5), 'later attempts wait longer');
            $this->assertLessThanOrEqual(3600, ContributionPusher::backoff(8), 'the cap is an hour');
            $this->assertLessThanOrEqual(3600, ContributionPusher::backoff(12), 'and it stays an hour');
        }
    }

    public function testBackoffIsJitteredRatherThanFixed(): void {
        // Without jitter every row queued by the same page save retries in the
        // same instant forever, so a Moodle that is merely slow gets a
        // synchronised herd at every backoff step.
        $samples = [];
        for ($i = 0; $i < 60; $i++) {
            $samples[ContributionPusher::backoff(6)] = true;
        }
        $this->assertGreaterThan(1, count($samples), 'backoff must vary between calls');
    }
}
