<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Service;

use OCA\MoodleCollectivesSync\Db\Contribution;
use OCA\MoodleCollectivesSync\Db\ContributionMapper;
use OCA\MoodleCollectivesSync\Exception\UpstreamException;
use Psr\Log\LoggerInterface;

/**
 * Drains pending contributions to Moodle.
 *
 * Delivery is AT-LEAST-ONCE: the queue survives Moodle being down, and the
 * receiving end is idempotent on contribution_id, so a row delivered twice is a
 * `duplicate` verdict rather than a double count. That is the whole reason
 * `duplicate` is a terminal SUCCESS and not an error — a sender that treated it
 * as failure would retry forever on rows that had already landed.
 *
 * THREE TERMINAL SUCCESSES, one retry class:
 *   accepted  — recorded
 *   duplicate — already recorded (a previous attempt landed; the response was lost)
 *   unmapped  — Moodle cannot resolve the activity or the account. Nothing a
 *               retry can fix, so retrying is pure noise.
 *   anything else, or a transport/HTTP failure — exponential backoff, dead after
 *               MAX_ATTEMPTS.
 *
 * Backoff mirrors the Moodle-side outbox rather than inventing a second policy,
 * because an operator debugging a stuck integration should not have to learn two.
 */
class ContributionPusher {

    /** Rows per drain. Small enough that one slow request cannot stall a batch for minutes. */
    public const BATCH = 50;

    /**
     * 12 attempts of the backoff below spans a little over four days, which
     * covers a long weekend outage. Past that a human needs to look; silently
     * retrying for a fortnight only hides the problem.
     */
    public const MAX_ATTEMPTS = 12;

    public function __construct(
        private ContributionMapper $contributions,
        private MoodleClient $client,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return array{claimed:int, sent:int, failed:int, dead:int, skipped:int}
     */
    public function drain(int $limit = self::BATCH, ?int $now = null): array {
        $now ??= time();
        $summary = ['claimed' => 0, 'sent' => 0, 'failed' => 0, 'dead' => 0, 'skipped' => 0];

        $rows = $this->contributions->claimBatch($limit, $now);
        $summary['claimed'] = count($rows);
        if ($rows === []) {
            return $summary;
        }

        // Unconfigured is NOT a delivery failure: it consumes no attempt and
        // leaves the rows exactly as claimBatch() found them, so they fire the
        // moment an admin sets the token. Burning 12 attempts of backoff on a
        // site that was simply not wired up yet would mean an admin who
        // configures the integration a week later gets nothing at all — the same
        // reasoning as local\client's `skip` on the Moodle side.
        if (!$this->client->isConfigured()) {
            $summary['skipped'] = count($rows);
            $this->logger->info(
                '[moodle_collectives_sync] ' . count($rows) . ' contribution(s) waiting:'
                . ' moodle_base_url, moodle_ws_token or shared_secret is not set'
            );
            return $summary;
        }

        try {
            $states = $this->client->push(array_map(
                static fn (Contribution $c): array => [
                    // Hyphens stripped: Moodle's PARAM_ALPHANUMEXT rejects them,
                    // and widening that type would accept far more than an
                    // idempotency key should. The stored value keeps its hyphens
                    // — this is a wire-format detail, not a change of identity.
                    'contribution_id' => str_replace('-', '', (string) $c->getContributionId()),
                    'cmid' => (int) $c->getCmid(),
                    'nc_uid' => (string) $c->getNcUid(),
                    'page_id' => (int) ($c->getPageId() ?? 0),
                    'occurred_at' => (int) $c->getOccurredAt(),
                ],
                $rows
            ));
        } catch (UpstreamException $e) {
            // A whole-batch failure. Every row backs off; none is lost.
            $terminal = $e->getStatus() >= 400 && $e->getStatus() < 500;
            foreach ($rows as $row) {
                $this->fail($row, $e->getMessage(), $now, $terminal, $summary);
            }
            return $summary;
        }

        foreach ($rows as $row) {
            $wire = str_replace('-', '', (string) $row->getContributionId());
            $state = $states[$wire] ?? null;

            if ($state === null) {
                // Moodle answered, but said nothing about this row. Do NOT assume
                // success: retry it. Assuming success here would drop
                // contributions on the floor whenever the far side's batching
                // behaviour changed.
                $this->fail($row, 'no verdict returned for this contribution', $now, false, $summary);
                continue;
            }

            if (in_array($state, ['accepted', 'duplicate', 'unmapped'], true)) {
                $row->setDeliveryState('sent');
                $row->setLastError($state === 'accepted' ? null : $state);
                $this->contributions->update($row);
                $summary['sent']++;
                continue;
            }

            // 'rejected', or anything the far side invents later. Per-item and
            // terminal: the sender cannot fix a payload Moodle refuses.
            $this->fail($row, 'moodle state: ' . $state, $now, true, $summary);
        }

        return $summary;
    }

    /**
     * @param array{claimed:int, sent:int, failed:int, dead:int, skipped:int} $summary
     */
    private function fail(
        Contribution $row,
        string $error,
        int $now,
        bool $terminal,
        array &$summary,
    ): void {
        $attempts = (int) $row->getAttempts() + 1;
        $row->setAttempts($attempts);
        // Truncated to the column width. A truncated message that fits beats a
        // DB error while recording a DB error.
        $row->setLastError(mb_substr($error, 0, 255));

        if ($terminal || $attempts >= self::MAX_ATTEMPTS) {
            $row->setDeliveryState('dead');
            $summary['dead']++;
            $this->logger->warning('[moodle_collectives_sync] contribution delivery gave up', [
                'contribution_id' => $row->getContributionId(),
                'attempts' => $attempts,
                'terminal' => $terminal,
                'error' => $error,
            ]);
        } else {
            $row->setNextAttemptAt($now + self::backoff($attempts));
            $summary['failed']++;
        }
        $this->contributions->update($row);
    }

    /**
     * Exponential with equal jitter, capped at an hour.
     *
     * Jitter is not decoration: without it every row queued by the same page save
     * retries in the same instant forever, so a Moodle that is merely slow gets a
     * synchronised thundering herd every backoff step. The floor of 1 second
     * exists because a jitter implementation that can return 0 turns the first
     * retry into a tight loop — a defect this project already fixed once on the
     * Moodle side (see local\outbox's backoff).
     */
    public static function backoff(int $attempts): int {
        $base = min(3600, (int) (30 * (2 ** max(0, $attempts - 1))));
        $half = intdiv($base, 2);
        return max(1, $half + random_int(0, $half));
    }
}
