<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Service;

use OCA\MoodleCollectivesSync\Exception\UpstreamException;
use OCP\Http\Client\IClientService;
use Psr\Log\LoggerInterface;

/**
 * The only unit that speaks HTTP to Moodle. Mirror image of the Moodle plugin's
 * local\client, which speaks the other direction.
 *
 * WIRE FORMAT — this is the part the plan got wrong, and it fails SILENTLY.
 * The plan specified posting canonical JSON as the request body. Moodle's REST
 * server builds its parameters from `array_merge($_GET, $_POST)`
 * (public/webservice/rest/locallib.php:60,83) — it never reads php://input. A
 * JSON body therefore populates NOTHING: `contributions` arrives as an empty
 * array, the endpoint cheerfully answers `{"accepted":0,...}`, every row is
 * marked delivered, and not one contribution is ever recorded. No error
 * anywhere. So the body is FORM-ENCODED, and the HMAC is computed over exactly
 * those bytes — which also means the signature covers precisely what Moodle
 * parses, rather than a parallel encoding of it (see the Moodle side's
 * request_signature::covers()).
 *
 * Two guards on every request, matching the receiving end:
 *   - the web-service token (wstoken), giving capability checks and audit logging
 *   - the HMAC over the raw body, so a leaked token alone is not enough
 */
class MoodleClient {

    private const FUNCTION = 'mod_nextcloudcollective_report_contributions';

    public function __construct(
        private IClientService $clientService,
        private Signature $signature,
        private LoggerInterface $logger,
        private string $moodleBaseUrl,
        private string $wsToken,
        private string $sharedSecret,
        private string $nextcloudBaseUrl,
        private int $timeout = 30,
    ) {
    }

    public function isConfigured(): bool {
        return $this->moodleBaseUrl !== '' && $this->wsToken !== '' && $this->sharedSecret !== '';
    }

    /**
     * @param list<array{contribution_id:string, cmid:int, nc_uid:string, page_id:int, occurred_at:int}> $contributions
     * @return array<string,string> contribution_id => accepted|duplicate|unmapped|rejected
     * @throws UpstreamException
     */
    public function push(array $contributions): array {
        if ($contributions === []) {
            return [];
        }
        if (!$this->isConfigured()) {
            // 503, not 400: this is retryable. An admin configuring the token an
            // hour after the first edit must not find the queue already dead.
            throw new UpstreamException('moodle push not configured (base url, token or secret missing)', 503);
        }

        $body = http_build_query(['contributions' => $contributions]);
        $timestamp = (string) time();
        $nonce = bin2hex(random_bytes(16));
        $signature = $this->signature->sign($this->sharedSecret, $timestamp, $nonce, $body);

        try {
            $response = $this->clientService->newClient()->post($this->endpoint(), [
                'body' => $body,
                'headers' => [
                    'Content-Type' => 'application/x-www-form-urlencoded',
                    'Accept' => 'application/json',
                    'X-Nextcloud-Signature' => 'sha256=' . $signature,
                    'X-Nextcloud-Timestamp' => $timestamp,
                    'X-Nextcloud-Nonce' => $nonce,
                    'X-Nextcloud-Instance' => $this->nextcloudBaseUrl,
                ],
                'timeout' => $this->timeout,
            ]);
        } catch (\Throwable $e) {
            throw new UpstreamException('moodle push transport failure', 503, $e);
        }

        $status = $response->getStatusCode();
        $raw = (string) $response->getBody();

        // Moodle's REST server answers web-service errors with HTTP 200 and an
        // `exception` key in the body, so the status code alone tells you almost
        // nothing. The body must be inspected.
        if ($status < 200 || $status >= 300) {
            throw new UpstreamException('moodle returned HTTP ' . $status, $status);
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new UpstreamException('moodle returned an unparseable body', 502);
        }

        if (isset($decoded['exception'])) {
            $code = (string) ($decoded['errorcode'] ?? 'error');
            // Terminal vs retryable. A bad token or a refused capability will
            // never fix itself by retrying, and neither will a signature the far
            // side cannot verify — those need an admin, so burn the attempts fast
            // rather than hammering for five days. Everything else (a 500 inside
            // Moodle, a locked database) is worth retrying.
            $terminal = in_array($code, [
                'invalidtoken',
                'accessexception',
                'invalidsignature',
                'requiredcapability',
                'nopermissions',
            ], true);
            $this->logger->warning('[moodle_collectives_sync] moodle rejected a contribution push', [
                'errorcode' => $code,
                'terminal' => $terminal,
            ]);
            throw new UpstreamException('moodle: ' . $code, $terminal ? 400 : 503);
        }

        if (!isset($decoded['results']) || !is_array($decoded['results'])) {
            // A 200 with no per-item verdicts is NOT success. Treating it as
            // success would mark every row delivered on the strength of a
            // response shape nobody recognised — exactly the silent-loss failure
            // the form-encoding note above describes.
            throw new UpstreamException('moodle returned no per-contribution results', 502);
        }

        $states = [];
        foreach ($decoded['results'] as $result) {
            if (!isset($result['contribution_id'], $result['state'])) {
                continue;
            }
            $states[(string) $result['contribution_id']] = (string) $result['state'];
        }
        return $states;
    }

    private function endpoint(): string {
        // wstoken and wsfunction go in the QUERY STRING deliberately: they must
        // not be part of the signed body, or the signature would cover the token
        // and any future change to how it is transmitted would break every
        // signature at once. moodlewsrestformat=json asks for a JSON RESPONSE; it
        // has no bearing on how the request is parsed.
        return rtrim($this->moodleBaseUrl, '/') . '/webservice/rest/server.php?'
            . http_build_query([
                'wstoken' => $this->wsToken,
                'wsfunction' => self::FUNCTION,
                'moodlewsrestformat' => 'json',
            ]);
    }
}
