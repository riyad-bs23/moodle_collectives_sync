<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Tests\Unit;

use OCA\MoodleCollectivesSync\Db\CollectiveMap;
use OCA\MoodleCollectivesSync\Db\CollectiveMapMapper;
use OCA\MoodleCollectivesSync\Db\Contribution;
use OCA\MoodleCollectivesSync\Db\ContributionMapper;
use OCA\MoodleCollectivesSync\Service\ContributionRecorder;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class ContributionRecorderTest extends TestCase {

    private function maps(): CollectiveMapMapper {
        $row = new CollectiveMap();
        $row->setMoodleSite('http://moodle.mnc.local');
        $row->setCmid(42);
        $row->setCollectiveId(7);
        $maps = $this->createMock(CollectiveMapMapper::class);
        $maps->method('findByCollectiveId')->willReturn($row);
        return $maps;
    }

    public function testFirstWriteInsertsWithAUuid(): void {
        $inserted = null;
        $contribs = $this->createMock(ContributionMapper::class);
        $contribs->method('findRecentForPage')->willReturn(null);
        $contribs->method('insert')->willReturnCallback(function (Contribution $c) use (&$inserted) {
            $inserted = $c;
            return $c;
        });

        $recorder = new ContributionRecorder($contribs, $this->maps(), new NullLogger(), 300);
        $this->assertTrue($recorder->record(7, 91, 'mdl-88', 1785283200));
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            $inserted->getContributionId()
        );
        $this->assertSame(42, $inserted->getCmid());
        $this->assertSame('pending', $inserted->getDeliveryState());
    }

    public function testSecondWriteInsideTheWindowIsDebounced(): void {
        $recent = new Contribution();
        $recent->setOccurredAt(1785283200);

        $contribs = $this->createMock(ContributionMapper::class);
        $contribs->method('findRecentForPage')->willReturn($recent);
        $contribs->expects($this->never())->method('insert');
        // Text autosaves constantly; without the debounce the ledger becomes a
        // keystroke log.
        $contribs->expects($this->once())->method('update');

        $recorder = new ContributionRecorder($contribs, $this->maps(), new NullLogger(), 300);
        $this->assertFalse($recorder->record(7, 91, 'mdl-88', 1785283260));
    }

    public function testTheDebouncedRowIsUpdatedWithTheNEWTimestamp(): void {
        // Mutating setOccurredAt($occurredAt) to setOccurredAt(0) — or dropping
        // the call and keeping the update() — left the suite green while the
        // debounce died completely in production: every subsequent write would
        // find a row stamped 0, fall outside every window, and insert. Assert the
        // value that is actually persisted, not merely that update() was called.
        // Task 7 review, finding I5.
        $recent = new Contribution();
        $recent->setOccurredAt(1785283200);

        $persisted = null;
        $contribs = $this->createMock(ContributionMapper::class);
        $contribs->method('findRecentForPage')->willReturn($recent);
        $contribs->method('update')->willReturnCallback(function (Contribution $c) use (&$persisted) {
            $persisted = $c->getOccurredAt();
            return $c;
        });

        $recorder = new ContributionRecorder($contribs, $this->maps(), new NullLogger(), 300);
        $recorder->record(7, 91, 'mdl-88', 1785283260);

        $this->assertSame(1785283260, $persisted, 'the bumped row must carry the LATEST write time');
    }

    public function testUnmappedCollectiveIsIgnoredSilently(): void {
        $maps = $this->createMock(CollectiveMapMapper::class);
        $maps->method('findByCollectiveId')->willReturn(null);
        $contribs = $this->createMock(ContributionMapper::class);
        $contribs->expects($this->never())->method('insert');

        $recorder = new ContributionRecorder($contribs, $maps, new NullLogger(), 300);
        // A Collective created by hand in Nextcloud is none of our business.
        $this->assertFalse($recorder->record(999, 1, 'someone', 1785283200));
    }

    public function testWriteAtExactlyTheWindowBoundaryIsNotDebounced(): void {
        // findRecentForPage is defined as "since occurredAt - window"; a recent
        // row whose occurredAt sits exactly window seconds behind the new write
        // is out of scope for this recorder -- it delegates the boundary itself
        // to the mapper's "since" semantics. Here we assert the recorder's own
        // behaviour when the mapper reports nothing recent: it must insert a new
        // row, not silently do nothing.
        $contribs = $this->createMock(ContributionMapper::class);
        $contribs->method('findRecentForPage')->willReturn(null);
        $contribs->expects($this->once())->method('insert')->willReturnArgument(0);

        $recorder = new ContributionRecorder($contribs, $this->maps(), new NullLogger(), 300);
        $this->assertTrue($recorder->record(7, 91, 'mdl-88', 1785283500));
    }

    public function testPageIdMayBeNull(): void {
        // Some writes (e.g. a page move) may not resolve a stable page id.
        // The recorder must not choke on that -- it stores null and moves on.
        $inserted = null;
        $contribs = $this->createMock(ContributionMapper::class);
        $contribs->method('findRecentForPage')->willReturn(null);
        $contribs->method('insert')->willReturnCallback(function (Contribution $c) use (&$inserted) {
            $inserted = $c;
            return $c;
        });

        $recorder = new ContributionRecorder($contribs, $this->maps(), new NullLogger(), 300);
        $this->assertTrue($recorder->record(7, null, 'mdl-88', 1785283200));
        $this->assertNull($inserted->getPageId());
    }

    public function testTheDebounceIsKeyedOnThePageNotTheCollective(): void {
        // The plan contradicted itself: its Global Constraints and three spec
        // docs say (page_id, nc_uid); its own Task 7 sample code and the original
        // migration index say (collective_id, nc_uid). Page-keyed wins.
        // Collective-keying loses page attribution outright — a student editing
        // pages 195 → 201 → 207 inside one window leaves ONE row claiming 195 and
        // no record the other two were touched. Completion is unaffected either
        // way, which is exactly why the defect was invisible. Pin the page id in
        // the lookup so a revert to the collective key fails here.
        $contribs = $this->createMock(ContributionMapper::class);
        $contribs->expects($this->once())
            ->method('findRecentForPage')
            ->with(7, 201, 'mdl-88', 1785283200 - 300)
            ->willReturn(null);
        $contribs->method('insert')->willReturnArgument(0);

        $recorder = new ContributionRecorder($contribs, $this->maps(), new NullLogger(), 300);
        $recorder->record(7, 201, 'mdl-88', 1785283200);
    }

    public function testEachDistinctPageGetsItsOwnRowInsideOneWindow(): void {
        // The behavioural consequence of page-keying, stated as behaviour rather
        // than as an argument list: three pages touched inside one window produce
        // three rows.
        $inserted = [];
        $contribs = $this->createMock(ContributionMapper::class);
        // A page-keyed mapper finds nothing recent for a page never seen before.
        $contribs->method('findRecentForPage')->willReturn(null);
        $contribs->method('insert')->willReturnCallback(function (Contribution $c) use (&$inserted) {
            $inserted[] = $c->getPageId();
            return $c;
        });

        $recorder = new ContributionRecorder($contribs, $this->maps(), new NullLogger(), 300);
        $recorder->record(7, 195, 'mdl-88', 1785283200);
        $recorder->record(7, 201, 'mdl-88', 1785283220);
        $recorder->record(7, 207, 'mdl-88', 1785283240);

        $this->assertSame([195, 201, 207], $inserted);
    }

    public function testTheDebounceWindowIsWhateverItWasConstructedWith(): void {
        // The window is injected from the app-config key `debounce_window` (see
        // Application.php). An earlier build read a key nothing writes
        // (`contribution_debounce_seconds`); because both defaulted to 300 the
        // admin setting appeared to work while having no effect at all. This test
        // covers the recorder's half of that: whatever value it is given is the
        // value it uses. Task 7 review, finding C1/S1.
        $contribs = $this->createMock(ContributionMapper::class);
        $contribs->expects($this->once())
            ->method('findRecentForPage')
            ->with(7, 91, 'mdl-88', 1785283200 - 60)
            ->willReturn(null);
        $contribs->method('insert')->willReturnArgument(0);

        $recorder = new ContributionRecorder($contribs, $this->maps(), new NullLogger(), 60);
        $recorder->record(7, 91, 'mdl-88', 1785283200);
    }
}
