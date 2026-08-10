<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Handler;

use OCA\MoodleCollectivesSync\Db\CollectiveMapMapper;
use OCA\MoodleCollectivesSync\Exception\UpstreamException;
use OCA\MoodleCollectivesSync\Service\ICollectiveClient;
use OCA\MoodleCollectivesSync\Service\ITeamService;
use OCA\MoodleCollectivesSync\Service\TemplateSeeder;
use OCA\MoodleCollectivesSync\Service\UserResolver;
use Psr\Log\LoggerInterface;

/**
 * Converge-to-desired-state, not apply-a-delta: re-running is `skipped`, never a
 * duplicate. Order is specified in docs/specs/02-integration/sequence-flows.md §1.
 */
class EnsureCollectiveHandler {
    public function __construct(
        private CollectiveMapMapper $maps,
        private UserResolver $users,
        private ITeamService $teams,
        private ICollectiveClient $collectives,
        private TemplateSeeder $seeder,
        private LoggerInterface $logger,
        private string $botUid,
    ) {
    }

    public function handle(array $envelope): array {
        $site = (string)$envelope['instance'];
        $course = $envelope['course'];
        $activity = $envelope['payload']['activity'];
        $teacher = $envelope['payload']['teacher'];
        $settings = $envelope['payload']['settings'] ?? ['edit_level' => 1, 'share_level' => 8];
        $cmid = (int)$activity['cmid'];

        $existing = $this->maps->findByCmid($site, $cmid);
        if ($existing !== null) {
            return $this->result('skipped', $existing->getCollectiveId(), $existing->getCircleId(), $existing->getSlug(), 0, null);
        }

        $teacherUid = $this->users->resolve(
            $site,
            (int)$teacher['userid'],
            (string)($teacher['email'] ?? ''),
            (string)($teacher['name'] ?? '')
        );

        $teamName = trim($course['shortname'] . ' — ' . $activity['name']);
        $circleId = $this->teams->createTeam($teamName, $this->botUid);
        // The bot stays nominal owner so lifecycle control never depends on a
        // teacher's account continuing to exist.
        $this->teams->addMember($circleId, $teacherUid, ITeamService::LEVEL_MEMBER);

        // Create, or adopt what a previous failed attempt already created. A second
        // create for the same Team answers 400 "Collective already exists." and
        // creates nothing; 400 is terminal in the contract, so without this a retried
        // ensure goes dead and leaves the wiki half-provisioned forever.
        try {
            $collective = $this->collectives->create($teamName);
        } catch (UpstreamException $e) {
            $existing = $this->collectives->findByCircleId($circleId) ?? $this->collectives->findByName($teamName);
            if ($existing === null) {
                throw $e;
            }
            $this->logger->info('[moodle_collectives_sync] adopting collective from a previous attempt', [
                'collective_id' => $existing['id'], 'circle_id' => $existing['circleId'] ?? $circleId,
            ]);
            $collective = $existing;
            if (!empty($collective['circleId'])) {
                $circleId = $collective['circleId'];
            }
        }

        // The Collective MUST hang off the Team we just provisioned. create() takes
        // a NAME, so Collectives picks the circle by name — and if a same-named Team
        // exists that is not ours, it silently attaches to that one instead. Task 14
        // hit exactly this: members went to one Team, the Collective to another, and
        // Moodle reported syncstate=ready for a wiki only the bot could open. An
        // inaccessible wiki reported as ready is the worst failure this system can
        // produce (events-and-webhooks.md §6), so it fails loudly instead.
        $boundCircle = (string)($collective['circleId'] ?? $collective['circle_unique_id'] ?? '');
        if ($boundCircle !== '' && $boundCircle !== $circleId) {
            throw new UpstreamException(
                'collective ' . $collective['id'] . ' is bound to Team ' . $boundCircle
                . ' but this activity provisioned Team ' . $circleId
                . ' — a same-named Team already exists on this instance', 409);
        }

        $this->collectives->setEditLevel($collective['id'], (int)$settings['edit_level']);
        $this->collectives->setShareLevel($collective['id'], (int)$settings['share_level']);

        $seeded = 0;
        $status = 'applied';
        try {
            $seeded = $this->seeder->seed($collective['id'], $collective['name'], (string)($activity['template'] ?? 'blank'));
        } catch (\Throwable $e) {
            // A Collective with only its landing page is usable; losing the whole
            // provisioning run over a template file would be a poor trade.
            $this->logger->warning('[moodle_collectives_sync] template seeding failed', [
                'collective_id' => $collective['id'], 'error' => $e->getMessage(),
            ]);
            $status = 'partial';
        }

        // Promote last: levels and pages are in place before the teacher can look.
        $this->teams->setLevel($circleId, $teacherUid, ITeamService::LEVEL_ADMIN);

        $this->maps->insertMapping(
            $site,
            $cmid,
            (int)$course['id'],
            $collective['id'],
            $circleId,
            $collective['slug'],
            // The SANITISED name — Phase 2's write listener resolves the collective
            // from the .Collectives/{name}/ path segment, so it must be stored.
            $collective['name'],
            (string)($activity['template'] ?? 'blank')
        );

        return $this->result($status, $collective['id'], $circleId, $collective['slug'], $seeded, $teacherUid);
    }

    private function result(
        string $status,
        int $collectiveId,
        string $circleId,
        string $slug,
        int $seeded,
        ?string $teacherUid,
    ): array {
        return [
            'status' => $status,
            'collective' => [
                'id' => $collectiveId,
                'circle_id' => $circleId,
                'slug' => $slug,
            ],
            'teacher' => $teacherUid === null ? null : ['nc_uid' => $teacherUid, 'level' => ITeamService::LEVEL_ADMIN],
            'pages_seeded' => $seeded,
        ];
    }
}
