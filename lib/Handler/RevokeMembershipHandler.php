<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Handler;

use OCA\MoodleCollectivesSync\Db\CollectiveMapMapper;
use OCA\MoodleCollectivesSync\Db\UserMapMapper;
use OCA\MoodleCollectivesSync\Service\ITeamService;

class RevokeMembershipHandler {
    public function __construct(
        private CollectiveMapMapper $maps,
        private UserMapMapper $userMaps,
        private ITeamService $teams,
    ) {
    }

    public function handle(array $envelope): array {
        $site = (string)$envelope['instance'];
        $cmid = (int)$envelope['payload']['activity']['cmid'];
        $moodleUserId = (int)$envelope['payload']['member']['userid'];

        $map = $this->maps->findByCmid($site, $cmid);
        $user = $this->userMaps->findByMoodleUser($site, $moodleUserId);
        if ($map === null || $user === null) {
            // Nothing to revoke is a successful outcome, not an error.
            return ['status' => 'skipped', 'removed' => 0];
        }

        $removed = $this->teams->removeMember($map->getCircleId(), $user->getNcUid());

        // The map row is KEPT: a student who re-enrols resolves to the same account
        // and rejoins the same Team.
        return ['status' => $removed ? 'applied' : 'skipped', 'removed' => $removed ? 1 : 0];
    }
}
