<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\BackgroundJob;

use OCA\MoodleCollectivesSync\Service\ContributionPusher;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

/**
 * The safety net for contribution delivery.
 *
 * The fast path is the listener draining immediately after a page write, so
 * completion ticks within seconds. This job exists for everything that path
 * cannot cover: Moodle down at the moment of the edit, a transport failure, a row
 * still backing off, or an edit made while the token was not yet configured.
 *
 * Five minutes rather than one: a due row is picked up by the immediate drain the
 * next time anyone edits anything, so this interval only bounds the worst case
 * where nobody edits at all — and Nextcloud's own cron granularity makes a
 * shorter interval mostly aspirational anyway.
 *
 * Registered in appinfo/info.xml. Nextcloud reads that file at app-upgrade time,
 * so adding a job without bumping <version> leaves it unregistered and silently
 * never run — the same trap db/tasks.php set on the Moodle side.
 */
class OutboxDrain extends TimedJob {

    public function __construct(
        ITimeFactory $time,
        private ContributionPusher $pusher,
        private LoggerInterface $logger,
    ) {
        parent::__construct($time);
        $this->setInterval(300);
    }

    protected function run($argument): void {
        try {
            $summary = $this->pusher->drain();
        } catch (\Throwable $e) {
            // A background job that throws is retried by Nextcloud, but the
            // exception is all anyone sees. Log what was being attempted.
            $this->logger->error('[moodle_collectives_sync] contribution drain failed', ['exception' => $e]);
            return;
        }

        // Silence when there was nothing to do: this runs every five minutes
        // forever, and a log line per run would bury the ones that matter.
        if ($summary['claimed'] > 0) {
            $this->logger->info('[moodle_collectives_sync] contribution drain: ' . json_encode($summary));
        }
    }
}
