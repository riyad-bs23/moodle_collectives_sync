<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Service;

use OCA\MoodleCollectivesSync\Exception\UpstreamException;
use OCP\Http\Client\IClientService;
use Psr\Log\LoggerInterface;

/**
 * Loopback OCS client acting as the bot service account. HTTP rather than
 * Collectives' private PHP services: the OCS surface is the only part with a
 * documented, versioned contract (D8).
 */
class CollectiveClient implements ICollectiveClient {
    private const API = '/ocs/v2.php/apps/collectives/api/v1.0';

    public function __construct(
        private IClientService $clientService,
        private LoggerInterface $logger,
        private string $baseUrl,
        private string $botUid,
        private string $botAppPassword,
    ) {
    }

    public function create(string $name): array {
        $data = $this->call('post', '/collectives', ['name' => $name]);
        $c = $data['collective'] ?? [];
        // `name` is validated as strictly as id/slug, NOT defaulted to '': it is the
        // WebDAV path segment, so an empty value would send every page write to
        // `.Collectives//{title}.md` — a wrong path that fails late and confusingly.
        if (!isset($c['id'], $c['slug'], $c['name']) || (string)$c['name'] === '') {
            throw new UpstreamException('unexpected create response shape', 500);
        }
        return [
            'id' => (int)$c['id'],
            'slug' => (string)$c['slug'],
            'circleId' => (string)($c['circleId'] ?? ''),
            // The SANITISED name — what the WebDAV folder is actually called.
            // Collectives runs the requested name through sanitiseFilename, so a
            // course title with a slash, colon or emoji will not match what we
            // sent. Persist this and address WebDAV with it.
            'name' => (string)$c['name'],
        ];
    }

    public function findByCircleId(string $circleId): ?array {
        $data = $this->call('get', '/collectives');
        foreach ($data['collectives'] ?? [] as $c) {
            if (!isset($c['circleId']) || (string)$c['circleId'] !== $circleId) {
                continue;
            }
            // Same validation as create(): an empty/missing name is unusable as a
            // WebDAV path segment, so treat that entry as not-found rather than
            // handing back something the caller can't act on.
            if (!isset($c['id'], $c['slug'], $c['name']) || (string)$c['name'] === '') {
                return null;
            }
            return [
                'id' => (int)$c['id'],
                'slug' => (string)$c['slug'],
                'circleId' => (string)$c['circleId'],
                'name' => (string)$c['name'],
            ];
        }
        return null;
    }

    public function findByName(string $name): ?array {
        $data = $this->call('get', '/collectives');
        foreach ($data['collectives'] ?? [] as $c) {
            if (!isset($c['name']) || (string)$c['name'] !== $name) {
                continue;
            }
            if (!isset($c['id'], $c['slug'], $c['name']) || (string)$c['name'] === '') {
                return null;
            }
            return [
                'id' => (int)$c['id'],
                'slug' => (string)$c['slug'],
                'circleId' => (string)($c['circleId'] ?? ''),
                'name' => (string)$c['name'],
            ];
        }
        return null;
    }

    public function setEditLevel(int $collectiveId, int $level): void {
        $this->call('put', '/collectives/' . $collectiveId . '/editLevel', ['level' => $level]);
    }

    public function setShareLevel(int $collectiveId, int $level): void {
        $this->call('put', '/collectives/' . $collectiveId . '/shareLevel', ['level' => $level]);
    }

    public function createPage(int $collectiveId, int $parentId, string $title): int {
        $data = $this->call(
            'post',
            '/collectives/' . $collectiveId . '/pages/' . $parentId,
            ['title' => $title]
        );
        $id = $data['page']['id'] ?? null;
        if ($id === null) {
            throw new UpstreamException('unexpected createPage response shape', 500);
        }
        return (int)$id;
    }

    /**
     * Content is written over WebDAV, NOT OCS.
     *
     * PUT /collectives/{id}/pages/{id} is page#moveOrCopy (routes.php:87) and
     * silently ignores a `content` field — the OCS API has no content-write route.
     * Pages are ordinary Markdown files in a HIDDEN folder keyed by collective
     * NAME: /remote.php/dav/files/{uid}/.Collectives/{name}/{title}.md
     * Verified end to end on 33.0.7 + collectives 4.4.2 (PUT -> 204, GET
     * round-trips the bytes).
     */
    public function writePage(string $collectiveName, string $pageTitle, string $markdown): void {
        $url = rtrim($this->baseUrl, '/') . '/remote.php/dav/files/' . rawurlencode($this->botUid)
            . '/.Collectives/' . rawurlencode($collectiveName) . '/' . rawurlencode($pageTitle) . '.md';
        try {
            $response = $this->clientService->newClient()->put($url, [
                'auth' => [$this->botUid, $this->botAppPassword],
                'body' => $markdown,
                'timeout' => 30,
            ]);
        } catch (\Throwable $e) {
            throw new UpstreamException('WebDAV write failed for ' . $pageTitle, 503, $e);
        }
        $status = $response->getStatusCode();
        if ($status !== 201 && $status !== 204) {
            throw new UpstreamException('WebDAV write returned ' . $status, $status);
        }
    }

    public function listPages(int $collectiveId): array {
        $data = $this->call('get', '/collectives/' . $collectiveId . '/pages');
        $out = [];
        foreach ($data['pages'] ?? [] as $page) {
            $out[] = [
                'id' => (int)$page['id'],
                'title' => (string)($page['title'] ?? ''),
                'parentId' => (int)($page['parentId'] ?? 0),
            ];
        }
        return $out;
    }

    public function trash(int $collectiveId): void {
        $this->call('delete', '/collectives/' . $collectiveId);
    }

    private function call(string $method, string $path, array $body = []): array {
        $client = $this->clientService->newClient();
        $options = [
            'auth' => [$this->botUid, $this->botAppPassword],
            'headers' => [
                'OCS-APIRequest' => 'true',
                'Accept' => 'application/json',
            ],
            'timeout' => 30,
        ];
        if ($body !== []) {
            $options['json'] = $body;
        }

        $url = rtrim($this->baseUrl, '/') . self::API . $path;
        try {
            $response = $client->{$method}($url, $options);
        } catch (\Throwable $e) {
            throw new UpstreamException('collectives request failed: ' . $method . ' ' . $path, 503, $e);
        }

        $status = $response->getStatusCode();
        $decoded = json_decode((string)$response->getBody(), true);
        if ($status < 200 || $status >= 300) {
            $this->logger->warning('[moodle_collectives_sync] collectives returned ' . $status, [
                'path' => $path,
                'ocs_message' => $decoded['ocs']['meta']['message'] ?? null,
            ]);
            throw new UpstreamException('collectives returned ' . $status . ' for ' . $path, $status);
        }
        return $decoded['ocs']['data'] ?? [];
    }
}
