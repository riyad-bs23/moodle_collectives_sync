<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Middleware;

use OCA\MoodleCollectivesSync\AppInfo\Application;
use OCA\MoodleCollectivesSync\Db\DedupeMapper;
use OCA\MoodleCollectivesSync\Exception\AuthException;
use OCA\MoodleCollectivesSync\Exception\ReplayException;
use OCA\MoodleCollectivesSync\Service\RawBody;
use OCA\MoodleCollectivesSync\Service\Signature;
use OCA\MoodleCollectivesSync\Service\TimestampWindow;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Middleware;
use OCP\IAppConfig;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * Checks run cheapest-first so a hostile caller is rejected before any crypto.
 * Order is specified in docs/specs/01-architecture/authentication-and-security.md §1.4.
 */
class HmacAuthMiddleware extends Middleware {
    public function __construct(
        private IRequest $request,
        private IAppConfig $appConfig,
        private DedupeMapper $dedupe,
        private Signature $signature,
        private RawBody $rawBody,
        private TimestampWindow $timestampWindow,
        private LoggerInterface $logger,
    ) {
    }

    public function beforeController($controller, $methodName): void {
        // The launch route is browser-facing and ticket-authenticated (Phase 2).
        if (!$controller instanceof \OCP\AppFramework\OCSController) {
            return;
        }

        $instance = (string)$this->request->getHeader('X-Moodle-Instance');
        $timestamp = (string)$this->request->getHeader('X-Moodle-Timestamp');
        $nonce = (string)$this->request->getHeader('X-Moodle-Nonce');
        $eventId = (string)$this->request->getHeader('X-Moodle-Event-Id');
        $provided = (string)$this->request->getHeader('X-Moodle-Signature');

        // 1. instance allow-list
        $allowed = json_decode(
            $this->appConfig->getValueString(Application::APP_ID, 'allowed_instances', '[]'),
            true
        ) ?: [];
        if ($instance === '' || !in_array($instance, $allowed, true)) {
            $this->reject('instance_not_allowed', ['instance' => $instance]);
        }

        // 2. replay window
        $window = $this->appConfig->getValueInt(Application::APP_ID, 'timestamp_window', 300);
        // ctype_digit, not just non-empty: a non-numeric header would otherwise cast
        // to 0 and only be rejected because 0 happens to be far from now — which
        // stops being true if someone misconfigures a very large window.
        if (!$this->timestampWindow->isValid($timestamp, time(), $window)) {
            $this->reject('timestamp_outside_window', [
                'skew' => ($timestamp !== '' && ctype_digit($timestamp)) ? time() - (int)$timestamp : null,
            ]);
        }

        // 3. nonce + event_id dedupe
        $expires = time() + $window + 600;
        if ($nonce === '' || !$this->dedupe->claim(DedupeMapper::KIND_NONCE, $nonce, $expires)) {
            $this->reject('nonce_replayed', ['event_id' => $eventId]);
        }

        // 4. signature over the RAW bytes, never a re-encode
        $secret = $this->appConfig->getValueString(Application::APP_ID, 'shared_secret', '');
        // Via RawBody, NOT file_get_contents('php://input') directly: the controller
        // must read the same bytes afterwards to parse the envelope, and whether the
        // stream is re-readable depends on the SAPI. Reading once and caching removes
        // that dependency — otherwise a valid request could verify here and then
        // arrive at the controller as an empty body ("malformed envelope").
        $raw = $this->rawBody->get();
        // A bodyless GET (the health route) carries no bytes on the wire at
        // all, so php://input reads back "". The contract's canonical-json.md
        // rule 8 defines what such a request signs as the two literal bytes
        // "{}" (the canonical form of an empty map), never the empty string —
        // so an empty raw body is canonicalised the same way here, on the one
        // route that can ever produce it.
        if ($raw === '') {
            $raw = '{}';
        }
        if ($secret === '' || !$this->signature->verify($secret, $timestamp, $nonce, $raw, $provided)) {
            $this->reject('bad_signature', [
                'event_id' => $eventId,
                // 8 chars only, for correlation. Never the whole signature.
                'sig_prefix' => substr($provided, 0, 8),
            ]);
        }
    }

    private function reject(string $reason, array $context = []): never {
        $this->logger->warning('[moodle_collectives_sync] rejected: ' . $reason, $context);
        throw new AuthException($reason);
    }

    public function afterException($controller, $methodName, \Exception $exception) {
        if ($exception instanceof AuthException) {
            return new JSONResponse(['message' => 'unauthorised'], Http::STATUS_UNAUTHORIZED);
        }
        if ($exception instanceof ReplayException) {
            return new JSONResponse(['message' => 'duplicate'], Http::STATUS_CONFLICT);
        }
        throw $exception;
    }
}
