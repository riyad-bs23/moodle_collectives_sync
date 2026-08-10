<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Handler;

use OCA\MoodleCollectivesSync\Db\CollectiveMapMapper;
use OCA\MoodleCollectivesSync\Service\ICollectiveClient;
use OCA\MoodleCollectivesSync\Service\ITeamService;

class ArchiveCollectiveHandler {
    public function __construct(
        private CollectiveMapMapper $maps,
        private ICollectiveClient $collectives,
        private ITeamService $teams,
        private string $botUid,
    ) {
    }

    public function handle(array $envelope): array {
        $site = (string)$envelope['instance'];
        $cmid = (int)$envelope['payload']['activity']['cmid'];

        $map = $this->maps->findByCmid($site, $cmid);
        if ($map === null || $map->getState() === 'archived') {
            return ['status' => 'skipped', 'collective_state' => 'archived'];
        }

        // Trash, never a hard delete: accidental loss of a term's collaborative
        // notes is unrecoverable damage; a stale archived Collective is clutter.
        $this->collectives->trash($map->getCollectiveId());

        foreach ($this->teams->listMemberUids($map->getCircleId()) as $uid => $level) {
            if ($uid !== $this->botUid) {
                $this->teams->removeMember($map->getCircleId(), $uid);
            }
        }

        $this->maps->setState($map, 'archived');
        return ['status' => 'applied', 'collective_state' => 'archived'];
    }
}
