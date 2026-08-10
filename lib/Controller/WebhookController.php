<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Controller;

use OCA\MoodleCollectivesSync\Db\DedupeMapper;
use OCA\MoodleCollectivesSync\Exception\MappingException;
use OCA\MoodleCollectivesSync\Exception\ReplayException;
use OCA\MoodleCollectivesSync\Exception\UpstreamException;
use OCA\MoodleCollectivesSync\Handler\ArchiveCollectiveHandler;
use OCA\MoodleCollectivesSync\Handler\EnsureCollectiveHandler;
use OCA\MoodleCollectivesSync\Handler\RevokeMembershipHandler;
use OCA\MoodleCollectivesSync\Handler\SyncRosterHandler;
use OCA\MoodleCollectivesSync\Service\RawBody;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCA\MoodleCollectivesSync\Db\CollectiveMapMapper;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

class WebhookController extends OCSController {
    public function __construct(
        string $appName,
        IRequest $request,
        private EnsureCollectiveHandler $ensure,
        private SyncRosterHandler $roster,
        private RevokeMembershipHandler $revoke,
        private ArchiveCollectiveHandler $archive,
        private DedupeMapper $dedupe,
        private CollectiveMapMapper $maps,
        private RawBody $rawBody,
        private LoggerInterface $logger,
    ) {
        parent::__construct($appName, $request);
    }

    /**
     * Authenticated by HmacAuthMiddleware, not by a session — the caller is a
     * server and cannot hold a Nextcloud CSRF token.
     */
    #[PublicPage]
    #[NoCSRFRequired]
    public function receive(): DataResponse {
        // RawBody, not php://input: the middleware already consumed the stream to
        // verify the signature. See Task 3, Service/RawBody.php.
        $envelope = json_decode($this->rawBody->get(), true);
        if (!is_array($envelope) || !isset($envelope['event'], $envelope['event_id'], $envelope['instance'])) {
            return new DataResponse(['message' => 'malformed envelope'], Http::STATUS_BAD_REQUEST);
        }

        $eventId = (string)$envelope['event_id'];
        if (!$this->dedupe->claim(DedupeMapper::KIND_EVENT, $eventId, time() + 900)) {
            // Already applied. The sender treats this as success, so it must still
            // learn the mapping: a 409 carrying no collective id leaves Moodle with
            // collectiveid NULL and syncstate 'pending' with no row left to re-send,
            // recoverable only by a manual Retry. That is reachable by exactly the
            // client-side timeout seen in Task 14 — the far side applied the event
            // and the response was lost, so the retry is a duplicate.
            //
            // Answering 'skipped' with the current mapping instead of throwing keeps
            // the replay idempotent AND self-describing. The NONCE is deduped by the
            // middleware; the EVENT_ID is deduped here, once the body is parsed.
            $cmid = (int)($envelope['payload']['activity']['cmid'] ?? 0);
            $map = $cmid > 0
                ? $this->maps->findByCmid((string)$envelope['instance'], $cmid)
                : null;
            if ($map !== null) {
                return new DataResponse([
                    'event_id' => $eventId,
                    'status' => 'skipped',
                    'collective' => [
                        'id' => (int)$map->getCollectiveId(),
                        'circle_id' => $map->getCircleId(),
                        'slug' => $map->getSlug(),
                    ],
                ]);
            }
            // No mapping to report: fall back to the plain replay answer.
            throw new ReplayException('duplicate event_id ' . $eventId);
        }

        try {
            $data = match ($envelope['event']) {
                'collective.ensure' => $this->ensure->handle($envelope),
                'roster.sync' => $this->roster->handle($envelope),
                'membership.revoke' => $this->revoke->handle($envelope),
                'collective.archive' => $this->archive->handle($envelope),
                default => null,
            };
        } catch (\Throwable $e) {
            // Give the claim back BEFORE answering with an error. The claim exists to
            // refuse a CONCURRENT duplicate, not to suppress the retry of work that
            // failed: a retry answered 409 is read as success by the sender, which then
            // stops retrying while nothing was applied — leaving, for ensure, a Team and
            // Collective with no map row, and every later roster.sync/archive for that
            // cmid answering 422 forever. Handlers converge, so letting a retry through
            // is safe; suppressing it is not.
            $this->dedupe->release(DedupeMapper::KIND_EVENT, $eventId);

            if ($e instanceof \InvalidArgumentException) {
                return new DataResponse(['message' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
            }
            if ($e instanceof MappingException) {
                return new DataResponse(['message' => $e->getMessage()], Http::STATUS_UNPROCESSABLE_ENTITY);
            }
            if ($e instanceof UpstreamException) {
                $status = match ($e->getStatus()) {
                    412 => Http::STATUS_PRECONDITION_FAILED,
                    422 => Http::STATUS_UNPROCESSABLE_ENTITY,
                    default => Http::STATUS_SERVICE_UNAVAILABLE,
                };
                $this->logger->warning('[moodle_collectives_sync] upstream failure', [
                    'event_id' => $eventId, 'error' => $e->getMessage(),
                ]);
                return new DataResponse(['message' => $e->getMessage()], $status);
            }
            throw $e;   // anything unexpected keeps its stack trace
        }

        if ($data === null) {
            return new DataResponse(['message' => 'unknown event: ' . $envelope['event']], Http::STATUS_BAD_REQUEST);
        }

        return new DataResponse(['event_id' => $eventId] + $data);
    }
}
