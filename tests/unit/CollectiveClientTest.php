<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Tests\Unit;

use OCA\MoodleCollectivesSync\Exception\UpstreamException;
use OCA\MoodleCollectivesSync\Service\CollectiveClient;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class CollectiveClientTest extends TestCase {
    private function clientReturning(int $status, array $ocsData): IClientService {
        $response = $this->createMock(IResponse::class);
        $response->method('getStatusCode')->willReturn($status);
        $response->method('getBody')->willReturn(json_encode([
            'ocs' => ['meta' => ['status' => 'ok', 'statuscode' => $status], 'data' => $ocsData],
        ]));

        $http = $this->createMock(IClient::class);
        $http->method('post')->willReturn($response);
        $http->method('put')->willReturn($response);
        $http->method('get')->willReturn($response);
        $http->method('delete')->willReturn($response);

        $svc = $this->createMock(IClientService::class);
        $svc->method('newClient')->willReturn($http);
        return $svc;
    }

    private function client(IClientService $svc): CollectiveClient {
        return new CollectiveClient($svc, new NullLogger(), 'http://nextcloud.mnc.local', 'bot', 'botpass');
    }

    public function testCreateReturnsIdSlugCircleIdAndSanitisedName(): void {
        $svc = $this->clientReturning(200, [
            'collective' => [
                'id' => 7,
                'slug' => 'cs101-course-wiki',
                'circleId' => 'aBcD1234',
                'name' => 'CS101 - Course Wiki',
            ],
            'info' => '',
        ]);
        $this->assertSame(
            [
                'id' => 7,
                'slug' => 'cs101-course-wiki',
                'circleId' => 'aBcD1234',
                'name' => 'CS101 - Course Wiki',
            ],
            $this->client($svc)->create('CS101 — Course Wiki')
        );
    }

    public function testCreatePageReturnsPageId(): void {
        $svc = $this->clientReturning(200, ['page' => ['id' => 91, 'title' => 'Plan']]);
        $this->assertSame(91, $this->client($svc)->createPage(7, 0, 'Plan'));
    }

    public function testListPagesNormalisesToIdTitleParent(): void {
        $svc = $this->clientReturning(200, ['pages' => [
            ['id' => 90, 'title' => 'Readme', 'parentId' => 0],
            ['id' => 91, 'title' => 'Plan', 'parentId' => 90],
        ]]);
        $this->assertSame(
            [['id' => 90, 'title' => 'Readme', 'parentId' => 0],
             ['id' => 91, 'title' => 'Plan', 'parentId' => 90]],
            $this->client($svc)->listPages(7)
        );
    }

    /**
     * The single most important behaviour in this class, and the one no
     * response-only test can protect: page content goes over WebDAV, addressed by
     * the SANITISED collective name. If this regressed to the OCS endpoint the write
     * would return 200 and silently do nothing (PUT .../pages/{id} is moveOrCopy).
     */
    public function testWritePageTargetsWebDavKeyedByCollectiveName(): void {
        $seen = null;
        $response = $this->createMock(IResponse::class);
        $response->method('getStatusCode')->willReturn(204);
        $response->method('getBody')->willReturn('');

        $http = $this->createMock(IClient::class);
        $http->expects($this->once())->method('put')
             ->willReturnCallback(function (string $url, array $opts) use (&$seen, $response) {
                 $seen = ['url' => $url, 'body' => $opts['body'] ?? null];
                 return $response;
             });
        $svc = $this->createMock(IClientService::class);
        $svc->method('newClient')->willReturn($http);

        $this->client($svc)->writePage('MNC probe a-b', 'Week 1 & 2', '# hi');

        $this->assertStringContainsString('/remote.php/dav/files/bot/', $seen['url']);
        $this->assertStringContainsString('.Collectives', $seen['url']);
        // Sanitised name and title present, each URL-encoded as its own segment.
        $this->assertStringContainsString(rawurlencode('MNC probe a-b'), $seen['url']);
        $this->assertStringContainsString(rawurlencode('Week 1 & 2') . '.md', $seen['url']);
        // And emphatically NOT the OCS route, which silently ignores content.
        $this->assertStringNotContainsString('/ocs/v2.php', $seen['url']);
        $this->assertSame('# hi', $seen['body']);
    }

    public function testCreateRejectsAResponseWithAnEmptyName(): void {
        // An empty name would send every later WebDAV write to `.Collectives//x.md`.
        $svc = $this->clientReturning(200, [
            'collective' => ['id' => 7, 'slug' => 'slug', 'circleId' => 'c', 'name' => ''],
        ]);
        $this->expectException(UpstreamException::class);
        $this->client($svc)->create('X');
    }

    public function testUpstreamFailureCarriesTheStatusForRetryClassification(): void {
        $svc = $this->clientReturning(503, []);
        try {
            $this->client($svc)->create('X');
            $this->fail('expected UpstreamException');
        } catch (UpstreamException $e) {
            $this->assertSame(503, $e->getStatus());
        }
    }

    public function testWritePageAcceptsStatus204(): void {
        $svc = $this->clientReturning(204, []);
        $this->client($svc)->writePage('CS101-Course-Wiki', 'Readme', '# hello');
        $this->addToAssertionCount(1); // no exception thrown is the assertion
    }

    public function testWritePageRejectsUnexpectedStatus(): void {
        $svc = $this->clientReturning(404, []);
        try {
            $this->client($svc)->writePage('CS101-Course-Wiki', 'Readme', '# hello');
            $this->fail('expected UpstreamException');
        } catch (UpstreamException $e) {
            $this->assertSame(404, $e->getStatus());
        }
    }

    public function testTrashCallsDelete(): void {
        $svc = $this->clientReturning(200, []);
        $this->client($svc)->trash(7);
        $this->addToAssertionCount(1); // reaching here without exception is the assertion
    }
}
