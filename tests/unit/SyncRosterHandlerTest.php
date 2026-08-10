<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Tests\Unit;

use OCA\MoodleCollectivesSync\Db\CollectiveMap;
use OCA\MoodleCollectivesSync\Db\CollectiveMapMapper;
use OCA\MoodleCollectivesSync\Handler\SyncRosterHandler;
use OCA\MoodleCollectivesSync\Service\ITeamService;
use OCA\MoodleCollectivesSync\Service\UserResolver;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class SyncRosterHandlerTest extends TestCase {
    private function envelope(array $members): array {
        return [
            'event' => 'roster.sync',
            'event_id' => 'evt_2',
            'instance' => 'http://moodle.mnc.local',
            'course' => ['id' => 12, 'shortname' => 'CS101', 'fullname' => 'Intro'],
            'payload' => [
                'activity' => ['cmid' => 42],
                'members' => $members,
                'batch' => ['index' => 1, 'total' => 1, 'cursor' => null],
            ],
        ];
    }

    private function mapWithRow(): CollectiveMapMapper {
        $row = new CollectiveMap();
        $row->setCollectiveId(7);
        $row->setCircleId('circle-1');
        $row->setSlug('slug');
        $maps = $this->createMock(CollectiveMapMapper::class);
        $maps->method('findByCmid')->willReturn($row);
        return $maps;
    }

    public function testAddsMembersAtTheLevelMoodleDecided(): void {
        $seen = [];
        $teams = $this->createMock(ITeamService::class);
        $teams->method('addMember')->willReturnCallback(
            function (string $circleId, string $uid, int $level) use (&$seen): void {
                $seen[$uid] = $level;
            }
        );

        $resolver = $this->createMock(UserResolver::class);
        $resolver->method('resolve')->willReturnCallback(
            fn(string $s, int $id) => 'mdl-' . $id
        );

        $handler = new SyncRosterHandler($this->mapWithRow(), $resolver, $teams, new NullLogger());
        $result = $handler->handle($this->envelope([
            ['userid' => 4711, 'email' => 't@e.com', 'name' => 'T', 'level' => 8],
            ['userid' => 88, 'email' => 's@e.com', 'name' => 'S', 'level' => 1],
        ]));

        $this->assertSame(['mdl-4711' => 8, 'mdl-88' => 1], $seen);
        $this->assertSame('applied', $result['status']);
        $this->assertSame(0, $result['failed']);
    }

    public function testRejectsALevelThatIsNotMemberOrAdmin(): void {
        $teams = $this->createMock(ITeamService::class);
        $teams->expects($this->never())->method('addMember');
        $resolver = $this->createMock(UserResolver::class);

        $handler = new SyncRosterHandler($this->mapWithRow(), $resolver, $teams, new NullLogger());
        $this->expectException(\InvalidArgumentException::class);
        $handler->handle($this->envelope([
            ['userid' => 4711, 'email' => 't@e.com', 'name' => 'T', 'level' => 4],
        ]));
    }

    public function testOneBadMemberDoesNotAbortTheBatch(): void {
        $teams = $this->createMock(ITeamService::class);
        $teams->method('addMember')->willReturnCallback(
            function (string $circleId, string $uid): void {
                if ($uid === 'mdl-99') {
                    throw new \RuntimeException('upstream hiccup');
                }
            }
        );
        $resolver = $this->createMock(UserResolver::class);
        $resolver->method('resolve')->willReturnCallback(fn(string $s, int $id) => 'mdl-' . $id);

        $handler = new SyncRosterHandler($this->mapWithRow(), $resolver, $teams, new NullLogger());
        $result = $handler->handle($this->envelope([
            ['userid' => 99, 'email' => 'x@e.com', 'name' => 'X', 'level' => 1],
            ['userid' => 88, 'email' => 's@e.com', 'name' => 'S', 'level' => 1],
        ]));

        // 99 students must not be blocked by one malformed record.
        $this->assertSame(1, $result['failed']);
        $this->assertSame('partial', $result['status']);
    }
}
