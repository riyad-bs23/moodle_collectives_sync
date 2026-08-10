<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Tests\Unit;

use OCA\MoodleCollectivesSync\Db\CollectiveMapMapper;
use OCA\MoodleCollectivesSync\Listener\PageWrittenListener;
use OCA\MoodleCollectivesSync\Service\ContributionRecorder;
use OCP\EventDispatcher\Event;
use OCP\Files\Events\Node\NodeWrittenEvent;
use OCP\Files\Mount\IMountPoint;
use OCP\Files\Node;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;

/**
 * A mount point that also exposes Collectives' own getFolderId().
 *
 * OCA\Collectives\Mount\CollectiveMountPoint is not loadable here (the
 * Collectives app is not on the unit suite's autoload path), and it is private
 * API besides — the listener reaches it through method_exists() precisely
 * because it must not depend on the type. This double stands in for it, which
 * also means these tests exercise the same duck-typed path production does.
 */
interface FolderIdMountPoint extends IMountPoint {
    public function getFolderId(): int;
}

class PageWrittenListenerTest extends TestCase {

    private ContributionRecorder&MockObject $recorder;
    private CollectiveMapMapper&MockObject $maps;
    private IUserSession&MockObject $userSession;
    private ContainerInterface&MockObject $container;
    private PageWrittenListener $listener;

    protected function setUp(): void {
        parent::setUp();
        $this->recorder = $this->createMock(ContributionRecorder::class);
        $this->maps = $this->createMock(CollectiveMapMapper::class);
        $this->userSession = $this->createMock(IUserSession::class);

        $this->container = $this->createMock(ContainerInterface::class);
        $this->container->method('get')->willReturnCallback(fn (string $id) => match ($id) {
            ContributionRecorder::class => $this->recorder,
            CollectiveMapMapper::class => $this->maps,
            default => throw new \RuntimeException('unexpected container lookup: ' . $id),
        });

        $this->listener = new PageWrittenListener($this->container, $this->userSession, new NullLogger());
    }

    /**
     * @param string $mountType 'collective' for a real Collectives mount; ''
     *        for a home mount, which is where a hand-made .Collectives folder
     *        lands.
     * @param ?int $folderId when non-null the mount point exposes
     *        getFolderId(), as Collectives' own does.
     */
    private function nodeEvent(
        string $path,
        string $name,
        string $mountType = 'collective',
        string $mountPointPath = '/alice/files/.Collectives/CS101 — Course Wiki/',
        ?int $folderId = null,
        int|\Throwable $nodeId = 91,
    ): NodeWrittenEvent&MockObject {
        if ($folderId === null) {
            $mount = $this->createMock(IMountPoint::class);
        } else {
            $mount = $this->createMock(FolderIdMountPoint::class);
            $mount->method('getFolderId')->willReturn($folderId);
        }
        $mount->method('getMountType')->willReturn($mountType);
        $mount->method('getMountPoint')->willReturn($mountPointPath);

        $node = $this->createMock(Node::class);
        $node->method('getPath')->willReturn($path);
        $node->method('getName')->willReturn($name);
        $node->method('getMountPoint')->willReturn($mount);
        if ($nodeId instanceof \Throwable) {
            $node->method('getId')->willThrowException($nodeId);
        } else {
            $node->method('getId')->willReturn($nodeId);
        }

        $event = $this->createMock(NodeWrittenEvent::class);
        $event->method('getNode')->willReturn($node);
        return $event;
    }

    private function loggedInAs(string $uid): void {
        $user = $this->createMock(IUser::class);
        $user->method('getUID')->willReturn($uid);
        $this->userSession->method('getUser')->willReturn($user);
    }

    /**
     * Rebuilds the listener with a container that fails the test if ANYTHING is
     * resolved from it — the recorder, the mapper, anything.
     *
     * Every caller logs a user in FIRST. That is not decoration: without it the
     * null-user check short-circuits handle() before the check under test is
     * reached, so the assertion passes whether or not that check exists. A
     * mutation run caught exactly this — neutering the mount-type gate left the
     * whole suite green, because the forgery test had no session and was really
     * only testing the null-user branch.
     */
    private function expectNoServiceResolution(): void {
        $this->loggedInAs('mdl-7');
        $container = $this->createMock(ContainerInterface::class);
        $container->expects($this->never())->method('get');
        $this->listener = new PageWrittenListener($container, $this->userSession, new NullLogger());
    }

    // --- Negative path: must cost no more than the cheap checks ---

    public function testWrongEventTypeIsIgnoredWithoutTouchingAnything(): void {
        $this->expectNoServiceResolution();
        $this->listener->handle($this->createMock(Event::class));
    }

    public function testNonMarkdownWriteResolvesNoServices(): void {
        // The suffix check must fail closed BEFORE anything is pulled from the
        // container -- this is the case that runs on every upload on the
        // instance, and Task 8 puts an HTTP client behind the recorder's factory.
        // Note the mount says 'collective', so ONLY the suffix check can be what
        // stops this.
        $this->expectNoServiceResolution();
        $this->listener->handle($this->nodeEvent('/alice/files/Photos/holiday.jpg', 'holiday.jpg'));
    }

    // --- The forgery this gate exists to stop (Task 7 review, I3) ---

    public function testAHandMadeCollectivesLookalikeFolderRecordsNothing(): void {
        // `mkdir ~/.Collectives/"CS101 — Course Wiki"` then write a .md inside
        // it: the PATH is indistinguishable from a real page, so a path-only
        // check let any enrolled student forge a contribution carrying that
        // activity's cmid and tick their own completion without opening the
        // wiki. The folder lands on the user's HOME mount, whose getMountType()
        // is '' -- verified live by
        // tests/manual/prove-collectives-mount-discriminator.php.
        //
        // The mount point path here is the collective-shaped one a forger would
        // produce, so if the gate is removed the name lookup DOES fire and this
        // fails — which is the point.
        $this->expectNoServiceResolution();
        $this->listener->handle($this->nodeEvent(
            '/alice/files/.Collectives/CS101 — Course Wiki/Readme.md',
            'Readme.md',
            mountType: '',
            mountPointPath: '/alice/files/.Collectives/CS101 — Course Wiki/'
        ));
    }

    public function testMarkdownWriteOnAnOrdinaryHomeMountRecordsNothing(): void {
        // The everyday case: a .md file somewhere in a user's own files.
        $this->expectNoServiceResolution();
        $this->listener->handle($this->nodeEvent(
            '/alice/files/Notes/todo.md',
            'todo.md',
            mountType: '',
            mountPointPath: '/alice/files/Notes/'
        ));
    }

    public function testAnExternalStorageMountIsNotACollectiveEither(): void {
        // Guards the shape of the gate: it must compare against 'collective'
        // exactly, not merely check that a mount type is non-empty.
        $this->expectNoServiceResolution();
        $this->listener->handle($this->nodeEvent(
            '/alice/files/S3 bucket/.Collectives/CS101 — Course Wiki/Readme.md',
            'Readme.md',
            mountType: 'external',
            mountPointPath: '/alice/files/S3 bucket/.Collectives/CS101 — Course Wiki/'
        ));
    }

    public function testAMountThatThrowsIsTreatedAsNotACollective(): void {
        // Fail CLOSED. A missed real edit is visible (completion does not tick);
        // a recorded forgery is visible to nobody.
        $mount = $this->createMock(IMountPoint::class);
        $mount->method('getMountType')->willThrowException(new \RuntimeException('storage gone'));
        $mount->method('getMountPoint')->willReturn('/alice/files/.Collectives/CS101 — Course Wiki/');

        $node = $this->createMock(Node::class);
        $node->method('getName')->willReturn('Readme.md');
        $node->method('getMountPoint')->willReturn($mount);
        $node->method('getId')->willReturn(91);
        $event = $this->createMock(NodeWrittenEvent::class);
        $event->method('getNode')->willReturn($node);

        $this->expectNoServiceResolution();
        $this->listener->handle($event);
    }

    // --- Still-negative paths that legitimately reach the container ---

    public function testUnresolvableCollectiveNameNeverReachesTheRecorder(): void {
        $this->maps->method('findCollectiveIdByName')->willReturn(null);
        $this->loggedInAs('mdl-7');
        $this->recorder->expects($this->never())->method('record');

        $this->listener->handle($this->nodeEvent(
            '/alice/files/.Collectives/Some Collective/Readme.md',
            'Readme.md',
            mountPointPath: '/alice/files/.Collectives/Some Collective/'
        ));
    }

    public function testSystemWriteWithNoLoggedInUserResolvesNoServices(): void {
        // Background jobs and the bot's own template-seeding writes must not be
        // recorded as a student's contribution -- and must not pay for a mapper
        // to find that out.
        //
        // Built inline rather than via expectNoServiceResolution(), which logs a
        // user IN: this is the one test where the absent session IS the subject.
        $session = $this->createMock(IUserSession::class);
        $session->method('getUser')->willReturn(null);
        $container = $this->createMock(ContainerInterface::class);
        $container->expects($this->never())->method('get');
        $listener = new PageWrittenListener($container, $session, new NullLogger());

        $listener->handle($this->nodeEvent(
            '/alice/files/.Collectives/CS101 — Course Wiki/Readme.md',
            'Readme.md'
        ));
    }

    // --- Positive path ---

    public function testMatchingWriteRecordsAContributionForTheLoggedInUser(): void {
        $this->maps->method('findCollectiveIdByName')
            ->with('CS101 — Course Wiki')
            ->willReturn(8);
        $this->loggedInAs('mdl-7');

        $captured = null;
        $this->recorder->expects($this->once())->method('record')
            ->willReturnCallback(function (...$args) use (&$captured) {
                $captured = $args;
                return true;
            });

        $before = time();
        $this->listener->handle($this->nodeEvent(
            '/alice/files/.Collectives/CS101 — Course Wiki/Readme.md',
            'Readme.md'
        ));
        $after = time();

        [$collectiveId, $pageId, $ncUid, $occurredAt] = $captured;
        $this->assertSame(8, $collectiveId);
        $this->assertSame(91, $pageId);
        $this->assertSame('mdl-7', $ncUid);
        $this->assertGreaterThanOrEqual($before, $occurredAt);
        $this->assertLessThanOrEqual($after, $occurredAt);
    }

    public function testTheMountsOwnFolderIdIsPreferredOverANameLookup(): void {
        // Collectives' CollectiveMountPoint::getFolderId() IS the collective id,
        // so it needs no database read and cannot be ambiguous the way a name
        // lookup can. The mapper must not be consulted at all.
        $this->maps->expects($this->never())->method('findCollectiveIdByName');
        $this->loggedInAs('mdl-7');
        $this->recorder->expects($this->once())->method('record')
            ->with(8, 91, 'mdl-7', $this->anything());

        $this->listener->handle($this->nodeEvent(
            '/mdl-7/files/.Collectives/CS101 — Course Wiki/Readme.md',
            'Readme.md',
            folderId: 8
        ));
    }

    public function testTheCollectiveNameComesFromTheMountPointNotTheNodePath(): void {
        // The mount root is configurable (Collectives'
        // UserFolderHelper::getUserFolderSetting()), so a regex hardcoding
        // ".Collectives" records nothing at all on a site whose admin renamed
        // it. Here the root is "Wikis" and the lookup must still see the
        // collective's own name.
        $this->maps->expects($this->once())->method('findCollectiveIdByName')
            ->with('CS101 — Course Wiki')
            ->willReturn(8);
        $this->loggedInAs('mdl-7');
        $this->recorder->expects($this->once())->method('record');

        $this->listener->handle($this->nodeEvent(
            '/mdl-7/files/Wikis/CS101 — Course Wiki/Readme.md',
            'Readme.md',
            mountPointPath: '/mdl-7/files/Wikis/CS101 — Course Wiki/'
        ));
    }

    public function testUppercaseMdExtensionStillMatches(): void {
        // The suffix check lowercases before comparing.
        $this->maps->method('findCollectiveIdByName')->willReturn(8);
        $this->loggedInAs('mdl-7');
        $this->recorder->expects($this->once())->method('record');

        $this->listener->handle($this->nodeEvent(
            '/alice/files/.Collectives/CS101 — Course Wiki/README.MD',
            'README.MD'
        ));
    }

    public function testUnresolvableNodeIdStillRecordsWithANullPageId(): void {
        $this->maps->method('findCollectiveIdByName')->willReturn(8);
        $this->loggedInAs('mdl-7');
        $this->recorder->expects($this->once())->method('record')
            ->with(8, null, 'mdl-7', $this->anything());

        $this->listener->handle($this->nodeEvent(
            '/alice/files/.Collectives/CS101 — Course Wiki/Readme.md',
            'Readme.md',
            nodeId: new \OCP\Files\NotFoundException()
        ));
    }

    // --- Error containment (Task 7 review, I4) ---

    public function testARecorderFailureDoesNotEscapeAndBreakTheSave(): void {
        // This is a POST-write event: the student's save has already succeeded.
        // A DB deadlock during insert() propagating out of here would turn that
        // successful save into a 500.
        $this->maps->method('findCollectiveIdByName')->willReturn(8);
        $this->loggedInAs('mdl-7');
        $this->recorder->method('record')
            ->willThrowException(new \RuntimeException('deadlock found when trying to get lock'));

        $this->listener->handle($this->nodeEvent(
            '/alice/files/.Collectives/CS101 — Course Wiki/Readme.md',
            'Readme.md'
        ));

        // Reaching here at all is the assertion.
        $this->assertTrue(true);
    }

    public function testAMapperFailureDoesNotEscapeEither(): void {
        $this->maps->method('findCollectiveIdByName')
            ->willThrowException(new \RuntimeException('database has gone away'));
        $this->loggedInAs('mdl-7');
        $this->recorder->expects($this->never())->method('record');

        $this->listener->handle($this->nodeEvent(
            '/alice/files/.Collectives/CS101 — Course Wiki/Readme.md',
            'Readme.md'
        ));

        $this->assertTrue(true);
    }
}
