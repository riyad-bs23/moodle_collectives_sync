<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Handler;

use OCA\MoodleCollectivesSync\Db\CollectiveMapMapper;
use OCA\MoodleCollectivesSync\Exception\UpstreamException;
use OCA\MoodleCollectivesSync\Service\ITeamService;
use OCA\MoodleCollectivesSync\Service\UserResolver;
use Psr\Log\LoggerInterface;

class SyncRosterHandler {
    private const ALLOWED_LEVELS = [ITeamService::LEVEL_MEMBER, ITeamService::LEVEL_ADMIN];

    public function __construct(
        private CollectiveMapMapper $maps,
        private UserResolver $users,
        private ITeamService $teams,
        private LoggerInterface $logger,
    ) {
    }

    public function handle(array $envelope): array {
        $site = (string)$envelope['instance'];
        $payload = $envelope['payload'];
        $cmid = (int)$payload['activity']['cmid'];

        $map = $this->maps->findByCmid($site, $cmid);
        if ($map === null) {
            // The ensure event has not landed yet; the sender retries.
            throw new UpstreamException('no collective mapped for cmid ' . $cmid, 422);
        }

        // Validate the whole batch before touching anything: a bad level is a
        // sender bug, and half-applying it would be worse than rejecting it.
        foreach ($payload['members'] as $member) {
            if (!in_array((int)$member['level'], self::ALLOWED_LEVELS, true)) {
                throw new \InvalidArgumentException('unsupported level: ' . $member['level']);
            }
        }

        $added = 0;
        $failed = 0;
        foreach ($payload['members'] as $member) {
            try {
                $uid = $this->users->resolve(
                    $site,
                    (int)$member['userid'],
                    (string)($member['email'] ?? ''),
                    (string)($member['name'] ?? '')
                );
                $this->teams->addMember($map->getCircleId(), $uid, (int)$member['level']);
                $added++;
            } catch (\Throwable $e) {
                $failed++;
                $this->logger->warning('[moodle_collectives_sync] member sync failed', [
                    'moodle_userid' => $member['userid'] ?? null,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return [
            'status' => $failed === 0 ? 'applied' : 'partial',
            'added' => $added,
            'failed' => $failed,
            'next_cursor' => $payload['batch']['cursor'] ?? null,
        ];
    }
}
