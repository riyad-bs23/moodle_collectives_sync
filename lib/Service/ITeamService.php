<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Service;

/**
 * Everything handlers know about Teams. Backed by the PUBLIC
 * OCA\Circles\CirclesManager; exists as an interface so handlers are testable
 * without a live Circles app.
 *
 * Levels mirror OCA\Circles\Model\Member (verified: circles/lib/Model/Member.php).
 */
interface ITeamService {
    public const LEVEL_MEMBER = 1;
    public const LEVEL_MODERATOR = 4;
    public const LEVEL_ADMIN = 8;
    public const LEVEL_OWNER = 9;

    public function createTeam(string $name, string $ownerUid): string;

    public function addMember(string $circleId, string $uid, int $level): void;

    public function setLevel(string $circleId, string $uid, int $level): void;

    public function removeMember(string $circleId, string $uid): bool;

    /** @return array<string,int> uid => level */
    public function listMemberUids(string $circleId): array;

    /**
     * Delete a Team we created. MUST unflag app-managed first, or Circles refuses
     * with FederatedItemBadRequestException ("Team is managed from an other app").
     * Not used by Phase 1's handlers — archiving keeps content and only drops
     * members — but required for test cleanup and for Phase 3's group Collectives.
     */
    public function deleteTeam(string $circleId): void;
}
