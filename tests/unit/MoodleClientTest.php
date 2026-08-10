<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Tests\Unit;

use OCA\MoodleCollectivesSync\Exception\UpstreamException;
use OCA\MoodleCollectivesSync\Service\MoodleClient;
use OCA\MoodleCollectivesSync\Service\Signature;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class MoodleClientTest extends TestCase {

    private const SECRET = 'test-secret-0123456789abcdef0123456789abcdef';

    /** @var array<string,mixed> the options of the last request made */
    private array $lastOptions = [];
    private string $lastUrl = '';

    private function client(
        int $status,
        string $body,
        string $moodleUrl = 'http://moodle.mnc.local',
        string $token = 'wstoken123',
        string $secret = self::SECRET,
        ?\Throwable $throw = null,
    ): MoodleClient {
        $response = $this->createMock(IResponse::class);
        $response->method('getStatusCode')->willReturn($status);
        $response->method('getBody')->willReturn($body);

        $http = $this->createMock(IClient::class);
        $http->method('post')->willReturnCallback(
            function (string $url, array $options) use ($response, $throw) {
                $this->lastUrl = $url;
                $this->lastOptions = $options;
                if ($throw !== null) {
                    throw $throw;
                }
                return $response;
            }
        );

        $service = $this->createMock(IClientService::class);
        $service->method('newClient')->willReturn($http);

        return new MoodleClient(
            $service,
            new Signature(),
            new NullLogger(),
            $moodleUrl,
            $token,
            $secret,
            'http://nextcloud.mnc.local'
        );
    }

    private function items(string ...$uuids): array {
        return array_map(static fn (string $u): array => [
            'contribution_id' => $u,
            'cmid' => 13,
            'nc_uid' => 'mdl-7',
            'page_id' => 195,
            'occurred_at' => 1785283200,
        ], $uuids);
    }

    private function okBody(array $states): string {
        $results = [];
        foreach ($states as $id => $state) {
            $results[] = ['contribution_id' => $id, 'state' => $state];
        }
        return (string) json_encode([
            'accepted' => count(array_filter($states, static fn ($s) => $s === 'accepted')),
            'duplicates' => count(array_filter($states, static fn ($s) => $s === 'duplicate')),
            'unmapped' => count(array_filter($states, static fn ($s) => $s === 'unmapped')),
            'results' => $results,
        ]);
    }

    // --- The wire format, which is where the plan was wrong -----------------

    public function testTheBodyIsFormEncodedNotJson(): void {
        // Moodle's REST server builds its parameters from array_merge($_GET,
        // $_POST) and never reads php://input. A JSON body populates NOTHING:
        // `contributions` arrives empty, the endpoint answers accepted:0, every
        // row is marked delivered, and not one contribution is recorded — with no
        // error anywhere. The plan specified canonical JSON here.
        $client = $this->client(200, $this->okBody(['abc' => 'accepted']));
        $client->push($this->items('abc'));

        $body = $this->lastOptions['body'];
        $this->assertIsString($body);
        $this->assertStringContainsString('contributions%5B0%5D%5Bcontribution_id%5D=abc', $body);
        // Not JSON. json_decode succeeding here would mean the plan's format
        // shipped and every contribution silently vanished.
        $this->assertNull(json_decode($body, true));
        $this->assertSame(
            'application/x-www-form-urlencoded',
            $this->lastOptions['headers']['Content-Type']
        );
    }

    public function testTheSignatureIsOverTheExactBytesSent(): void {
        // The HMAC must cover the same bytes Moodle parses its parameters from,
        // not a parallel encoding of the same data. Otherwise the signature
        // attests to something nobody acts on.
        $client = $this->client(200, $this->okBody(['abc' => 'accepted']));
        $client->push($this->items('abc'));

        $headers = $this->lastOptions['headers'];
        $expected = (new Signature())->sign(
            self::SECRET,
            $headers['X-Nextcloud-Timestamp'],
            $headers['X-Nextcloud-Nonce'],
            $this->lastOptions['body']
        );
        $this->assertSame('sha256=' . $expected, $headers['X-Nextcloud-Signature']);
    }

    public function testTheTokenTravelsInTheQueryStringNotTheSignedBody(): void {
        // Keeping the token out of the signed bytes means changing how it is
        // transmitted cannot invalidate every signature at once.
        $client = $this->client(200, $this->okBody(['abc' => 'accepted']));
        $client->push($this->items('abc'));

        $this->assertStringContainsString('wstoken=wstoken123', $this->lastUrl);
        $this->assertStringContainsString(
            'wsfunction=mod_nextcloudcollective_report_contributions',
            $this->lastUrl
        );
        $this->assertStringNotContainsString('wstoken', $this->lastOptions['body']);
    }

    // --- Verdict mapping ---------------------------------------------------

    public function testReturnsAPerContributionVerdict(): void {
        $client = $this->client(200, $this->okBody([
            'aaa' => 'accepted',
            'bbb' => 'duplicate',
            'ccc' => 'unmapped',
        ]));
        $this->assertSame(
            ['aaa' => 'accepted', 'bbb' => 'duplicate', 'ccc' => 'unmapped'],
            $client->push($this->items('aaa', 'bbb', 'ccc'))
        );
    }

    public function testAnEmptyBatchMakesNoRequestAtAll(): void {
        $client = $this->client(200, '{}');
        $this->assertSame([], $client->push([]));
        $this->assertSame('', $this->lastUrl);
    }

    // --- Failures ----------------------------------------------------------

    public function testAMoodleWebServiceErrorIsDetectedDespiteHttp200(): void {
        // Moodle answers web-service errors with HTTP 200 and an `exception` key,
        // so the status code alone tells you almost nothing.
        $client = $this->client(200, (string) json_encode([
            'exception' => 'moodle_exception',
            'errorcode' => 'invalidrecord',
            'message' => 'boom',
        ]));
        try {
            $client->push($this->items('aaa'));
            $this->fail('expected UpstreamException');
        } catch (UpstreamException $e) {
            // Unknown error code → retryable, not terminal.
            $this->assertSame(503, $e->getStatus());
        }
    }

    /** @dataProvider terminalErrorCodes */
    public function testAnAuthOrCapabilityErrorIsTerminal(string $code): void {
        // These never fix themselves by retrying — they need an admin. Burning
        // the attempts fast beats hammering Moodle for four days.
        $client = $this->client(200, (string) json_encode([
            'exception' => 'webservice_access_exception',
            'errorcode' => $code,
        ]));
        try {
            $client->push($this->items('aaa'));
            $this->fail('expected UpstreamException');
        } catch (UpstreamException $e) {
            $this->assertSame(400, $e->getStatus(), $code . ' must be terminal');
        }
    }

    public static function terminalErrorCodes(): array {
        return [
            ['invalidtoken'],
            ['accessexception'],
            ['invalidsignature'],
            ['requiredcapability'],
            ['nopermissions'],
        ];
    }

    public function testA200WithNoResultsKeyIsNotTreatedAsSuccess(): void {
        // Marking every row delivered on the strength of an unrecognised response
        // shape is the silent-loss failure this class exists to avoid.
        $client = $this->client(200, (string) json_encode(['accepted' => 0]));
        $this->expectException(UpstreamException::class);
        $client->push($this->items('aaa'));
    }

    public function testAnUnparseableBodyIsAFailure(): void {
        $client = $this->client(200, '<html>504 Gateway Time-out</html>');
        $this->expectException(UpstreamException::class);
        $client->push($this->items('aaa'));
    }

    public function testAnHttpErrorStatusIsAFailure(): void {
        $client = $this->client(500, 'server error');
        try {
            $client->push($this->items('aaa'));
            $this->fail('expected UpstreamException');
        } catch (UpstreamException $e) {
            $this->assertSame(500, $e->getStatus());
        }
    }

    public function testATransportFailureIsRetryable(): void {
        $client = $this->client(200, '', throw: new \RuntimeException('connection refused'));
        try {
            $client->push($this->items('aaa'));
            $this->fail('expected UpstreamException');
        } catch (UpstreamException $e) {
            $this->assertSame(503, $e->getStatus());
        }
    }

    public function testAnUnconfiguredClientFailsRetryablyRatherThanTerminally(): void {
        // An admin who sets the token an hour after the first edit must not find
        // the queue already dead.
        foreach ([
            ['', 'token', self::SECRET],
            ['http://moodle.mnc.local', '', self::SECRET],
            ['http://moodle.mnc.local', 'token', ''],
        ] as [$url, $token, $secret]) {
            $client = $this->client(200, '{}', $url, $token, $secret);
            $this->assertFalse($client->isConfigured());
            try {
                $client->push($this->items('aaa'));
                $this->fail('expected UpstreamException');
            } catch (UpstreamException $e) {
                $this->assertSame(503, $e->getStatus());
            }
        }
    }
}
