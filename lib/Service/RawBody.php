<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Service;

/**
 * Reads the request body ONCE and caches it.
 *
 * Both the HMAC middleware (to verify the signature over the exact bytes that
 * arrived) and the webhook controller (to parse the envelope) need the raw body.
 * Whether `php://input` can be read a second time depends on the SAPI, and the
 * failure mode is nasty: the signature verifies, then the controller sees an empty
 * body and answers "malformed envelope" for every request. Registered per-request
 * in the DI container, so one read serves both.
 */
class RawBody {
    private ?string $cached = null;

    public function get(): string {
        if ($this->cached === null) {
            $this->cached = $this->read();
        }
        return $this->cached;
    }

    /**
     * Isolated in its own method (rather than inlined in get()) so a test
     * subclass can override it to prove the caching contract without needing
     * a live php://input stream.
     */
    protected function read(): string {
        $raw = file_get_contents('php://input');
        return $raw === false ? '' : $raw;
    }
}
