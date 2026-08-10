<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Tests\Unit;

use OCA\MoodleCollectivesSync\Controller\WebhookController;
use OCA\MoodleCollectivesSync\Db\CollectiveMapMapper;
use OCA\MoodleCollectivesSync\Db\DedupeMapper;
use OCA\MoodleCollectivesSync\Handler\ArchiveCollectiveHandler;
use OCA\MoodleCollectivesSync\Handler\EnsureCollectiveHandler;
use OCA\MoodleCollectivesSync\Handler\RevokeMembershipHandler;
use OCA\MoodleCollectivesSync\Handler\SyncRosterHandler;
use OCA\MoodleCollectivesSync\Service\RawBody;
use OCP\AppFramework\Http;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The event_id claim exists to refuse a CONCURRENT duplicate, not to suppress
 * retrying work that failed. If a handler throws, the claim must be released
 * so the sender's retry is processed rather than answered 409 (which it reads
 * as success). But the release must be conditional on failure ONLY: releasing
 * unconditionally would silently disable duplicate protection altogether.
 */
class WebhookControllerTest extends TestCase {
    private function envelopeJson(): string {
        return json_encode([
            'event' => 'collective.ensure',
            'event_id' => 'evt_1',
            'instance' => 'http://moodle.mnc.local',
            'course' => ['id' => 12, 'shortname' => 'CS101', 'fullname' => 'Intro'],
            'payload' => ['activity' => ['cmid' => 42]],
        ]);
    }

    private function rawBody(): RawBody {
        $json = $this->envelopeJson();
        return new class($json) extends RawBody {
            public function __construct(private string $json) {
            }
            protected function read(): string {
                return $this->json;
            }
        };
    }

    private function controller(DedupeMapper $dedupe, EnsureCollectiveHandler $ensure): WebhookController {
        return new WebhookController(
            'moodle_collectives_sync',
            $this->createMock(IRequest::class),
            $ensure,
            $this->createMock(SyncRosterHandler::class),
            $this->createMock(RevokeMembershipHandler::class),
            $this->createMock(ArchiveCollectiveHandler::class),
            $dedupe,
            $this->createMock(CollectiveMapMapper::class),
            $this->rawBody(),
            new NullLogger(),
        );
    }

    public function testClaimIsReleasedWhenTheHandlerThrows(): void {
        $dedupe = $this->createMock(DedupeMapper::class);
        $dedupe->method('claim')->willReturn(true);
        $dedupe->expects($this->once())->method('release')
            ->with(DedupeMapper::KIND_EVENT, 'evt_1');

        $ensure = $this->createMock(EnsureCollectiveHandler::class);
        $ensure->method('handle')->willThrowException(new \InvalidArgumentException('bad payload'));

        $response = $this->controller($dedupe, $ensure)->receive();

        $this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
    }

    /**
     * The mirror of the test above: on success, release() must NEVER be
     * called. "Release on failure" implemented as "always release" would
     * pass the test above too, so this is the assertion that actually
     * distinguishes the two.
     */
    public function testClaimIsNeverReleasedOnSuccess(): void {
        $dedupe = $this->createMock(DedupeMapper::class);
        $dedupe->method('claim')->willReturn(true);
        $dedupe->expects($this->never())->method('release');

        $ensure = $this->createMock(EnsureCollectiveHandler::class);
        $ensure->method('handle')->willReturn(['status' => 'applied', 'collective' => ['id' => 1, 'circle_id' => 'c', 'slug' => 's'], 'teacher' => null, 'pages_seeded' => 0]);

        $response = $this->controller($dedupe, $ensure)->receive();

        $this->assertSame(Http::STATUS_OK, $response->getStatus());
    }
}
