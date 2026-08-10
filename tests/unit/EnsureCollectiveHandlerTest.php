<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Tests\Unit;

use OCA\MoodleCollectivesSync\Db\CollectiveMap;
use OCA\MoodleCollectivesSync\Db\CollectiveMapMapper;
use OCA\MoodleCollectivesSync\Exception\UpstreamException;
use OCA\MoodleCollectivesSync\Handler\EnsureCollectiveHandler;
use OCA\MoodleCollectivesSync\Service\ICollectiveClient;
use OCA\MoodleCollectivesSync\Service\ITeamService;
use OCA\MoodleCollectivesSync\Service\TemplateSeeder;
use OCA\MoodleCollectivesSync\Service\UserResolver;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class EnsureCollectiveHandlerTest extends TestCase {
    private array $envelope = [
        'event' => 'collective.ensure',
        'event_id' => 'evt_1',
        'occurred_at' => 1785283200,
        'instance' => 'http://moodle.mnc.local',
        'course' => ['id' => 12, 'shortname' => 'CS101', 'fullname' => 'Intro to CS'],
        'payload' => [
            'activity' => ['cmid' => 42, 'name' => 'Course Wiki', 'template' => 'group-project'],
            'teacher' => ['userid' => 4711, 'email' => 't@e.com', 'name' => 'T E'],
            'settings' => ['edit_level' => 1, 'share_level' => 8],
        ],
    ];

    private function handler(
        CollectiveMapMapper $maps,
        ?ITeamService $teams = null,
        ?ICollectiveClient $collectives = null,
        ?TemplateSeeder $seeder = null,
    ): EnsureCollectiveHandler {
        $resolver = $this->createMock(UserResolver::class);
        $resolver->method('resolve')->willReturn('mdl-4711');

        $teams ??= $this->createMock(ITeamService::class);
        $collectives ??= $this->createMock(ICollectiveClient::class);
        $seeder ??= $this->createMock(TemplateSeeder::class);

        return new EnsureCollectiveHandler(
            $maps, $resolver, $teams, $collectives, $seeder, new NullLogger(), 'moodle-collectives-bot'
        );
    }

    public function testCreatesTeamThenCollectiveThenLevelsThenSeedsThenPromotes(): void {
        $calls = [];

        $teams = $this->createMock(ITeamService::class);
        $teams->method('createTeam')->willReturnCallback(function () use (&$calls) {
            $calls[] = 'createTeam';
            return 'circle-1';
        });
        $teams->method('addMember')->willReturnCallback(function () use (&$calls) {
            $calls[] = 'addMember';
        });
        $teams->method('setLevel')->willReturnCallback(function () use (&$calls) {
            $calls[] = 'promoteTeacher';
        });

        $collectives = $this->createMock(ICollectiveClient::class);
        $collectives->method('create')->willReturnCallback(function () use (&$calls) {
            $calls[] = 'createCollective';
            return ['id' => 7, 'slug' => 'cs101-course-wiki', 'circleId' => 'circle-1', 'name' => 'CS101 - Course Wiki'];
        });
        $collectives->method('setEditLevel')->willReturnCallback(function () use (&$calls) {
            $calls[] = 'editLevel';
        });
        $collectives->method('setShareLevel')->willReturnCallback(function () use (&$calls) {
            $calls[] = 'shareLevel';
        });

        $seeder = $this->createMock(TemplateSeeder::class);
        $seeder->method('seed')->willReturnCallback(function () use (&$calls) {
            $calls[] = 'seed';
            return 3;
        });

        $maps = $this->createMock(CollectiveMapMapper::class);
        $maps->method('findByCmid')->willReturn(null);
        $maps->expects($this->once())->method('insertMapping');

        $result = $this->handler($maps, $teams, $collectives, $seeder)->handle($this->envelope);

        $this->assertSame('applied', $result['status']);
        $this->assertSame(7, $result['collective']['id']);
        $this->assertSame('cs101-course-wiki', $result['collective']['slug']);
        $this->assertSame(3, $result['pages_seeded']);
        // Levels and seeding must precede promotion, so a teacher opening the wiki
        // the instant it appears never sees a half-built tree.
        $this->assertSame(
            ['createTeam', 'addMember', 'createCollective', 'editLevel', 'shareLevel', 'seed', 'promoteTeacher'],
            $calls
        );
    }

    public function testExistingMappingIsSkippedWithoutTouchingUpstream(): void {
        $row = new CollectiveMap();
        $row->setCollectiveId(7);
        $row->setCircleId('circle-1');
        $row->setSlug('cs101-course-wiki');

        $maps = $this->createMock(CollectiveMapMapper::class);
        $maps->method('findByCmid')->willReturn($row);
        $maps->expects($this->never())->method('insertMapping');

        $teams = $this->createMock(ITeamService::class);
        $teams->expects($this->never())->method('createTeam');

        $result = $this->handler($maps, $teams)->handle($this->envelope);
        $this->assertSame('skipped', $result['status']);
        $this->assertSame(7, $result['collective']['id']);
    }

    public function testTemplateFailureDegradesToPartialRatherThanFailing(): void {
        $teams = $this->createMock(ITeamService::class);
        $teams->method('createTeam')->willReturn('circle-1');

        $collectives = $this->createMock(ICollectiveClient::class);
        $collectives->method('create')->willReturn(
            ['id' => 7, 'slug' => 'slug', 'circleId' => 'circle-1', 'name' => 'Slug']
        );

        $seeder = $this->createMock(TemplateSeeder::class);
        $seeder->method('seed')->willThrowException(new \RuntimeException('disk on fire'));

        $maps = $this->createMock(CollectiveMapMapper::class);
        $maps->method('findByCmid')->willReturn(null);

        $result = $this->handler($maps, $teams, $collectives, $seeder)->handle($this->envelope);
        $this->assertSame('partial', $result['status']);
        $this->assertSame(0, $result['pages_seeded']);
    }

    /**
     * A retried `ensure` calls create() again for a Team that already has a
     * Collective. Collectives answers a second create with a terminal 400
     * ("Collective already exists.") and creates nothing — so without an
     * adopt fallback, the retry would die and leave the mapping row (and
     * therefore roster.sync/archive for this cmid) permanently unrecoverable.
     */
    public function testFailedCreateIsRecoveredByAdoptingTheExistingCollective(): void {
        $teams = $this->createMock(ITeamService::class);
        $teams->method('createTeam')->willReturn('circle-1');

        $collectives = $this->createMock(ICollectiveClient::class);
        $collectives->method('create')->willThrowException(
            new UpstreamException('Collective already exists.', 400)
        );
        $collectives->expects($this->once())->method('findByCircleId')
            ->with('circle-1')
            ->willReturn(['id' => 7, 'slug' => 'cs101-course-wiki', 'circleId' => 'circle-1', 'name' => 'CS101 - Course Wiki']);

        $seeder = $this->createMock(TemplateSeeder::class);
        $seeder->method('seed')->willReturn(3);

        $maps = $this->createMock(CollectiveMapMapper::class);
        $maps->method('findByCmid')->willReturn(null);
        $maps->expects($this->once())->method('insertMapping')
            ->with(
                $this->anything(), $this->anything(), $this->anything(),
                7, 'circle-1', 'cs101-course-wiki', 'CS101 - Course Wiki', $this->anything()
            );

        $result = $this->handler($maps, $teams, $collectives, $seeder)->handle($this->envelope);

        $this->assertSame(7, $result['collective']['id']);
        $this->assertSame('cs101-course-wiki', $result['collective']['slug']);
    }
}
