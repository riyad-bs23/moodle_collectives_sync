<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Service;

use OCA\Circles\CirclesManager;
use OCA\Circles\Model\Circle;
use OCA\MoodleCollectivesSync\Exception\UpstreamException;
use OCP\Server;
use Psr\Log\LoggerInterface;

/**
 * Wraps the public OCA\Circles\CirclesManager. Every super session is closed in a
 * finally block: leaking one would leave later requests acting with app authority.
 */
class TeamService implements ITeamService {
    public function __construct(
        private LoggerInterface $logger,
        private string $botUid = 'moodle-collectives-bot',
    ) {
    }

    /**
     * Starts a Circles session AS THE BOT, a real Nextcloud user.
     *
     * Every mutating Circles call needs this rather than startSuperSession().
     * Circles records who performed each membership change via
     * FederatedUserService::setMemberPatron(), resolving currentApp -> occ ->
     * adminPatron -> currentUser; startSuperSession() only sets the bypass flag
     * and leaves currentUser NULL, so in an unauthenticated OCS request all four
     * are empty and null reaches the typed Member::setInvitedBy() -> TypeError.
     *
     * The bot owns every Team this app creates, so it always has the rights the
     * operation needs. Reads may still use a super session; writes may not.
     */
    private function startBotSession(CirclesManager $m): void {
        $m->startSession($m->getLocalFederatedUser($this->botUid), true);
    }

    private function manager(): CirclesManager {
        if (!class_exists(CirclesManager::class)) {
            throw new UpstreamException('the Teams (circles) app is not available', 412);
        }
        return Server::get(CirclesManager::class);
    }

    public function createTeam(string $name, string $ownerUid): string {
        $m = $this->manager();
        $circleId = null;

        // Act AS THE BOT — a real Nextcloud user — not as "the app".
        //
        // CircleService::create() calls FederatedUserService::setMemberPatron(),
        // which records who invited the owner, resolved in this order:
        // currentApp -> occ -> adminPatron -> currentUser. startSuperSession()
        // only sets the bypass flag, so mustHaveCurrentUser() returns early while
        // currentUser stays NULL — and in an unauthenticated OCS request every
        // other branch is empty too, so null reaches the typed
        // Member::setInvitedBy() and throws TypeError.
        //
        // startSession($botUser) sets currentUser legitimately, so the last
        // branch resolves to the bot: no private API, and the Team's recorded
        // inviter is the identity that genuinely performed the action.
        // The same call succeeds from CLI, which is why unit tests and CLI probes
        // all passed while the live webhook failed — see
        // docs/plans/phase-1-verification.md.
        try {
            $owner = $m->getLocalFederatedUser($ownerUid);
            $m->startSession($owner, true);
            $this->logger->debug('[moodle_collectives_sync] createTeam session', [
                'owner_uid' => $ownerUid,
                'owner_single_id' => $owner->getSingleId(),
                'current_user' => $this->currentUserId($m),
            ]);
            // Look BEFORE creating. Circles does NOT reject a duplicate name — it
            // silently renames the new Team to "<name> (2)". So a create-then-
            // adopt-on-error pattern never adopts: create always "succeeds" and
            // returns a SECOND Team. That produced a live split-brain in Task 14
            // verification: members were added to "CS101 — Course Wiki (2)" while
            // Collectives attached the Collective to the original same-named Team,
            // leaving Moodle reporting syncstate=ready for a wiki only the bot
            // could reach. Idempotency here is a correctness requirement, not an
            // optimisation — every retry re-enters this path.
            $circle = $this->findByName($m, $name);
            if ($circle !== null) {
                $this->logger->info('[moodle_collectives_sync] adopting existing Team',
                    ['name' => $name, 'circle_id' => $circle->getSingleId()]);
            }
            try {
                $circle ??= $m->createCircle($name, $owner);
            } catch (\Throwable $e) {
                $circle = $this->findByName($m, $name);
                if ($circle === null) {
                    // Log the ORIGINAL cause. Attaching it as UpstreamException's
                    // $previous is not enough: the OCS response carries only the
                    // outer message, and nothing else logs it — so a real failure
                    // surfaced in Moodle as a bare "HTTP 503 could not create or
                    // find Team" with the reason nowhere on either side. Cost a
                    // full diagnosis cycle during Task 14 verification.
                    $this->logger->error('[moodle_collectives_sync] createCircle failed', [
                        'name' => $name,
                        'owner' => $ownerUid,
                        'exception_class' => get_class($e),
                        'exception_message' => $e->getMessage(),
                    ]);
                    throw new UpstreamException('could not create or find Team: ' . $name
                        . ' (' . get_class($e) . ': ' . $e->getMessage() . ')', 500, $e);
                }
                $this->logger->info('[moodle_collectives_sync] reusing existing Team', ['name' => $name]);
            }
            $circleId = $circle->getSingleId();
        } finally {
            $m->stopSession();
        }

        // Separate session, deliberately: flagAsAppManaged() calls
        // confirmSuperSession() and throws SuperSessionException("Must initialise
        // Super Session") under a user session. Creation needs a real initiator,
        // flagging needs the bypass — the two cannot share one session.
        try {
            $m->startSuperSession(true);
            $m->flagAsAppManaged($circleId);
        } finally {
            $m->stopSession();
        }

        return $circleId;
    }

    /** Diagnostic only: which identity Circles believes is acting. */
    private function currentUserId(CirclesManager $m): string {
        try {
            return $m->getCurrentFederatedUser()->getUserId() ?: '(empty)';
        } catch (\Throwable $e) {
            return '(none: ' . get_class($e) . ')';
        }
    }

    private function findByName(CirclesManager $m, string $name): ?Circle {
        foreach ($m->getCircles() as $circle) {
            if ($circle->getDisplayName() === $name) {
                return $circle;
            }
        }
        foreach ($m->getCircles() as $circle) {
            if ($circle->getSanitizedName() === $name || $circle->getName() === $name) {
                return $circle;
            }
        }
        return null;
    }

    public function addMember(string $circleId, string $uid, int $level): void {
        $m = $this->manager();
        try {
            $this->startBotSession($m);
            $existing = $this->memberIdFor($m, $circleId, $uid);
            if ($existing !== null) {
                if ($existing['level'] !== $level) {
                    $m->levelMember($existing['memberId'], $level);
                }
                return;      // idempotent
            }
            $memberId = null;
            try {
                $member = $m->addMember($circleId, $m->getLocalFederatedUser($uid));
                $memberId = $member->getId();
            } catch (\Throwable $e) {
                $existing = $this->memberIdFor($m, $circleId, $uid);
                if ($existing === null) {
                    throw $e;
                }
                $memberId = $existing['memberId'];
            }
            if ($level !== self::LEVEL_MEMBER && $memberId !== null) {
                try {
                    $m->levelMember($memberId, $level);
                } catch (\Throwable $e) {
                    // Non-critical if level broadcast encounters a network exception
                }
            }
        } finally {
            $m->stopSession();
        }
    }

    public function setLevel(string $circleId, string $uid, int $level): void {
        $m = $this->manager();
        try {
            $this->startBotSession($m);
            $existing = $this->memberIdFor($m, $circleId, $uid);
            if ($existing === null) {
                throw new UpstreamException($uid . ' is not a member of ' . $circleId, 422);
            }
            if ($existing['level'] !== $level) {
                $m->levelMember($existing['memberId'], $level);
            }
        } finally {
            $m->stopSession();
        }
    }

    public function removeMember(string $circleId, string $uid): bool {
        $m = $this->manager();
        try {
            $this->startBotSession($m);
            $existing = $this->memberIdFor($m, $circleId, $uid);
            if ($existing === null) {
                return false;   // removing an absent member is a no-op, not an error
            }
            $m->removeMember($existing['memberId']);
            return true;
        } finally {
            $m->stopSession();
        }
    }

    public function listMemberUids(string $circleId): array {
        $m = $this->manager();
        try {
            $m->startSuperSession(true);
            $out = [];
            foreach ($m->getCircle($circleId)->getInheritedMembers() as $member) {
                $out[$member->getUserId()] = $member->getLevel();
            }
            return $out;
        } finally {
            $m->stopSession();
        }
    }

    public function deleteTeam(string $circleId): void {
        $m = $this->manager();
        try {
            // Unflag BEFORE destroying: an app-managed Team cannot be destroyed.
            // Proven live — destroyCircle() on a flagged Team throws
            // FederatedItemBadRequestException on circles 33.0.0.
            // Unflagging needs confirmSuperSession(); destroying needs an
            // initiator with owner rights, which a super session does NOT provide
            // (InitiatorNotConfirmedException: "Initiator does not exist").
            // Two sessions, proven live while cleaning up orphan Teams in Task 14.
            $m->startSuperSession(true);
            $m->flagAsAppManaged($circleId, false);
            $m->stopSession();

            $this->startBotSession($m);
            $m->destroyCircle($circleId);
        } finally {
            $m->stopSession();
        }
    }

    /** @return array{memberId:string,level:int}|null */
    private function memberIdFor(CirclesManager $m, string $circleId, string $uid): ?array {
        foreach ($m->getCircle($circleId)->getInheritedMembers() as $member) {
            if ($member->getUserId() === $uid) {
                return ['memberId' => $member->getId(), 'level' => $member->getLevel()];
            }
        }
        return null;
    }
}
