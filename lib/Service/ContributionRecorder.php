<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Service;

use OCA\MoodleCollectivesSync\Db\CollectiveMapMapper;
use OCA\MoodleCollectivesSync\Db\Contribution;
use OCA\MoodleCollectivesSync\Db\ContributionMapper;
use Psr\Log\LoggerInterface;

/**
 * Records that a person edited a Collectives page, debounced so the ledger does
 * not become a keystroke log.
 *
 * The debounce window comes from the app-config key `debounce_window` — the
 * SAME key SettingsController writes and AdminSettings displays. An earlier
 * version read `contribution_debounce_seconds`, which nothing writes, and since
 * both defaulted to 300 the setting appeared to work perfectly: an admin set 60,
 * the form redisplayed 60, `occ` confirmed 60, and the recorder used 300 forever.
 * If the key name ever changes it must change in all four places at once
 * (here's injector in Application.php, SettingsController, AdminSettings, and
 * templates/admin-settings.php).
 */
class ContributionRecorder {

    public function __construct(
        private ContributionMapper $contributions,
        private CollectiveMapMapper $maps,
        private LoggerInterface $logger,
        private int $debounceWindow,
    ) {
    }

    /**
     * @return bool true when a NEW row was inserted (i.e. there is something new
     *              to deliver); false when debounced, or when this collective is
     *              not one of ours.
     */
    public function record(int $collectiveId, ?int $pageId, string $ncUid, int $occurredAt): bool {
        $map = $this->maps->findByCollectiveId($collectiveId);
        if ($map === null) {
            return false;   // not one of ours
        }

        // Page-keyed, not collective-keyed: see ContributionMapper::findRecentForPage().
        $recent = $this->contributions->findRecentForPage(
            $collectiveId,
            $pageId,
            $ncUid,
            $occurredAt - $this->debounceWindow
        );
        if ($recent !== null) {
            // Same person, same page, inside the window: bump the timestamp
            // rather than adding a row. Completion needs "did they contribute",
            // and the report needs first/last, both of which one row per window
            // answers.
            $recent->setOccurredAt($occurredAt);
            $this->contributions->update($recent);
            return false;
        }

        $row = new Contribution();
        $row->setContributionId($this->uuid4());
        $row->setMoodleSite($map->getMoodleSite());
        $row->setCmid($map->getCmid());
        $row->setCollectiveId($collectiveId);
        $row->setPageId($pageId);
        $row->setNcUid($ncUid);
        $row->setOccurredAt($occurredAt);
        $row->setDeliveryState('pending');
        $row->setAttempts(0);
        $row->setNextAttemptAt(0);
        $this->contributions->insert($row);

        return true;
    }

    private function uuid4(): string {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return implode('-', [
            bin2hex(substr($bytes, 0, 4)),
            bin2hex(substr($bytes, 4, 2)),
            bin2hex(substr($bytes, 6, 2)),
            bin2hex(substr($bytes, 8, 2)),
            bin2hex(substr($bytes, 10, 6)),
        ]);
    }
}
