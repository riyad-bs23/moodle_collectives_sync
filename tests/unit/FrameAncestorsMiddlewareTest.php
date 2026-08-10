<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Tests\Unit;

use OCA\MoodleCollectivesSync\Middleware\FrameAncestorsMiddleware;
use OCP\AppFramework\Http\ContentSecurityPolicy;
use OCP\AppFramework\Http\Response;
use PHPUnit\Framework\TestCase;

class FrameAncestorsMiddlewareTest extends TestCase {

    private function invoke(string $origin, Response $response): Response {
        return (new FrameAncestorsMiddleware($origin))
            ->afterController(new \stdClass(), 'index', $response);
    }

    public function testAppendsTheConfiguredOrigin(): void {
        $response = new Response();
        $response->setContentSecurityPolicy(new ContentSecurityPolicy());
        $out = $this->invoke('https://lms.uni.edu', $response);
        $this->assertStringContainsString(
            'frame-ancestors',
            $out->getContentSecurityPolicy()->buildPolicy()
        );
        $this->assertStringContainsString(
            'https://lms.uni.edu',
            $out->getContentSecurityPolicy()->buildPolicy()
        );
    }

    public function testEmptyOriginIsANoOpSoInstallingTheAppChangesNothing(): void {
        $response = new Response();
        $policy = new ContentSecurityPolicy();
        $response->setContentSecurityPolicy($policy);
        $before = $policy->buildPolicy();
        $out = $this->invoke('', $response);
        $this->assertSame($before, $out->getContentSecurityPolicy()->buildPolicy());
    }

    /** @dataProvider rejectedOrigins */
    public function testRefusesUnsafeOrigins(string $origin): void {
        $response = new Response();
        $policy = new ContentSecurityPolicy();
        $response->setContentSecurityPolicy($policy);
        $before = $policy->buildPolicy();
        $out = $this->invoke($origin, $response);
        $this->assertSame(
            $before,
            $out->getContentSecurityPolicy()->buildPolicy(),
            $origin . ' must never widen the policy'
        );
    }

    public static function rejectedOrigins(): array {
        return [
            'wildcard' => ['*'],
            'wildcard subdomain' => ['https://*.uni.edu'],
            'scheme only' => ['https:'],
            'no scheme' => ['lms.uni.edu'],
            'with path' => ['https://lms.uni.edu/moodle'],
            'space injection' => ['https://lms.uni.edu https://evil.example'],
        ];
    }

    /**
     * The Global Constraint calls out comma-smuggling by name: a validator that
     * only checks for whitespace would accept "https://a.example,https://evil.example"
     * as a single scheme+host+port token if it forgot to reject the comma itself.
     */
    public function testRefusesCommaJoinedSecondOrigin(): void {
        $response = new Response();
        $policy = new ContentSecurityPolicy();
        $response->setContentSecurityPolicy($policy);
        $before = $policy->buildPolicy();
        $out = $this->invoke('https://lms.uni.edu,https://evil.example', $response);
        $this->assertSame($before, $out->getContentSecurityPolicy()->buildPolicy());
    }

    /**
     * Response::getHeaders() merges in Server::get(IRequest::class) for an
     * unrelated X-Request-Id default, which needs the full DI container this
     * bare-unit harness does not boot (see tests/bootstrap.php). Reading the
     * private $headers bag directly via reflection avoids that dependency
     * while still asserting on the real header array the middleware mutates.
     */
    private function headersOf(Response $response): array {
        $prop = new \ReflectionProperty(Response::class, 'headers');
        $prop->setAccessible(true);
        return $prop->getValue($response);
    }

    public function testRemovesXFrameOptionsWhenAnOriginIsConfigured(): void {
        $response = new Response();
        $response->setContentSecurityPolicy(new ContentSecurityPolicy());
        $response->addHeader('X-Frame-Options', 'SAMEORIGIN');
        $out = $this->invoke('https://lms.uni.edu', $response);
        $this->assertArrayNotHasKey('X-Frame-Options', $this->headersOf($out));
    }

    public function testLeavesXFrameOptionsAloneWhenNoOriginIsConfigured(): void {
        $response = new Response();
        $response->setContentSecurityPolicy(new ContentSecurityPolicy());
        $response->addHeader('X-Frame-Options', 'SAMEORIGIN');
        $out = $this->invoke('', $response);
        $this->assertSame('SAMEORIGIN', $this->headersOf($out)['X-Frame-Options']);
    }
}
