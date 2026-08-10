<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Service;

use OCA\MoodleCollectivesSync\Db\UserMapMapper;
use OCA\MoodleCollectivesSync\Exception\MappingException;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

/**
 * Resolution order is specified in
 * docs/specs/01-architecture/data-model-and-mapping.md §4.
 * The map key is (moodle_site, moodle_userid) — never email.
 */
class UserResolver {
    public function __construct(
        private UserMapMapper $mapper,
        private IUserManager $userManager,
        private LoggerInterface $logger,
        private bool $adoptByEmail,
    ) {
    }

    public function resolve(string $site, int $moodleUserId, string $email, string $displayName): string {
        // 1. existing mapping
        $existing = $this->mapper->findByMoodleUser($site, $moodleUserId);
        if ($existing !== null) {
            $this->mapper->touch($existing);
            $this->refreshProfile($existing->getNcUid(), $email, $displayName, $existing->getCreatedByUs());
            return $existing->getNcUid();
        }

        // 2. optional adopt-by-email
        if ($this->adoptByEmail && $email !== '') {
            // getByEmail() does NOT filter disabled accounts (verified in stable33's
            // Manager::get()). Without this filter a disabled duplicate causes a
            // wrongful refusal, and a lone disabled match causes adoption of an
            // account that cannot log in — the student would then hit
            // "account disabled" at launch with no way to diagnose it.
            $candidates = array_values(array_filter(
                $this->userManager->getByEmail($email),
                static fn(\OCP\IUser $u): bool => $u->isEnabled()
            ));
            if (count($candidates) === 1) {
                $uid = $candidates[0]->getUID();
                $this->mapper->insertMapping($site, $moodleUserId, $uid, false, $email);
                $this->logger->info('[moodle_collectives_sync] adopted existing account by email', [
                    'nc_uid' => $uid, 'moodle_userid' => $moodleUserId,
                ]);
                return $uid;
            }
            if (count($candidates) > 1) {
                // Never guess which human this is.
                throw new MappingException(
                    'email matches ' . count($candidates) . ' accounts; refusing to adopt'
                );
            }
        }

        // 3. provision
        $uid = $this->uniqueUid('mdl-' . $moodleUserId);
        // Random, never stored, never transmitted: these accounts are only ever
        // entered through /launch.
        $password = bin2hex(random_bytes(32));
        $user = $this->userManager->createUser($uid, $password);
        if ($user === false) {
            throw new MappingException('could not create Nextcloud account ' . $uid);
        }
        if ($email !== '') {
            $user->setEMailAddress($email);
        }
        if ($displayName !== '') {
            $user->setDisplayName($displayName);
        }
        $this->mapper->insertMapping($site, $moodleUserId, $uid, true, $email !== '' ? $email : null);
        return $uid;
    }

    private function uniqueUid(string $base): string {
        if (!$this->userManager->userExists($base)) {
            return $base;
        }
        for ($i = 2; $i < 100; $i++) {
            $candidate = $base . '-' . $i;
            if (!$this->userManager->userExists($candidate)) {
                return $candidate;
            }
        }
        throw new MappingException('exhausted uid candidates for ' . $base);
    }

    /**
     * Moodle stays the system of record for name and email — but only for accounts
     * we created. An adopted account belongs to the institution, not to us.
     */
    private function refreshProfile(string $uid, string $email, string $displayName, bool $ours): void {
        if (!$ours) {
            return;
        }
        $user = $this->userManager->get($uid);
        if ($user === null) {
            return;
        }
        if ($email !== '' && $user->getEMailAddress() !== $email) {
            $user->setEMailAddress($email);
        }
        if ($displayName !== '' && $user->getDisplayName() !== $displayName) {
            $user->setDisplayName($displayName);
        }
    }
}
