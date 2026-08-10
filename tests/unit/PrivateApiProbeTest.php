<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Fails loudly at the boundary rather than mysteriously at runtime.
 *
 * Reflection, not mocks: a mock would happily accept a signature Nextcloud no
 * longer has, which is the entire failure this guards against. These assertions
 * are the reason a Nextcloud upgrade that moves these methods produces a red test
 * instead of a broken launch flow discovered by a teacher.
 *
 * See docs/specs/01-architecture/private-api-dependencies.md.
 */
final class PrivateApiProbeTest extends TestCase {
    private const SESSION_CLASS = 'OC\\User\\Session';

    public function testTheSessionClassStillExists(): void {
        $this->assertTrue(class_exists(self::SESSION_CLASS),
            self::SESSION_CLASS . ' is gone: session establishment must be rewritten');
    }

    public function testCompleteLoginExistsWithTheSignatureWeCall(): void {
        $m = new \ReflectionMethod(self::SESSION_CLASS, 'completeLogin');
        $this->assertTrue($m->isPublic(), 'completeLogin() must be callable from outside');
        $names = array_map(fn(\ReflectionParameter $p): string => $p->getName(), $m->getParameters());
        $this->assertSame(['user', 'loginDetails'], array_slice($names, 0, 2),
            'we call completeLogin($user, $loginDetails, false)');
    }

    public function testCreateSessionTokenExistsWithTheSignatureWeCall(): void {
        $m = new \ReflectionMethod(self::SESSION_CLASS, 'createSessionToken');
        $this->assertTrue($m->isPublic());
        $names = array_map(fn(\ReflectionParameter $p): string => $p->getName(), $m->getParameters());
        $this->assertSame(['request', 'uid', 'loginName'], array_slice($names, 0, 3),
            'we call createSessionToken($request, $uid, $loginName)');
    }

    /**
     * SessionEstablisher::currentSessionPassphrase() (Task 5) reflects into this
     * class's `passphrase` property because CryptoWrapper exposes no public
     * getter. Pinning its existence and type here means a Nextcloud upgrade that
     * renames or removes it produces a red test, not a launch that silently stops
     * re-issuing oc_sessionPassphrase and 401s every mode-B collective page.
     */
    public function testCryptoWrapperStillHasThePassphrasePropertyWeReflectInto(): void {
        $class = 'OC\\Session\\CryptoWrapper';
        $this->assertTrue(class_exists($class), $class . ' is gone: currentSessionPassphrase() must be rewritten');

        $property = new \ReflectionProperty($class, 'passphrase');
        $this->assertTrue($property->hasType());
        $this->assertSame('string', (string)$property->getType());
    }

    /**
     * The Circles session API we depend on. Public API, but its BEHAVIOUR is
     * context-dependent, which is why PrivateApiProbe probes it live instead of
     * relying on this test alone: startSuperSession() leaves no initiator inside an
     * unauthenticated OCS request, and that broke provisioning while every unit
     * test passed.
     */
    public function testTheCirclesSessionApiWeDependOnIsPresent(): void {
        if (!class_exists(\OCA\Circles\CirclesManager::class)) {
            $this->markTestSkipped('circles is not installed in this environment');
        }
        foreach (['startSession', 'startSuperSession', 'stopSession',
                  'getLocalFederatedUser', 'getCurrentFederatedUser', 'flagAsAppManaged'] as $method) {
            $this->assertTrue(method_exists(\OCA\Circles\CirclesManager::class, $method),
                "CirclesManager::{$method}() is gone: TeamService must be revisited");
        }
    }
}
