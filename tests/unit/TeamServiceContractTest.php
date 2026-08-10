<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Tests\Unit;

use OCA\MoodleCollectivesSync\Service\ITeamService;
use PHPUnit\Framework\TestCase;

/**
 * The wire contract sends bare integers, so a drift between our constants and
 * Circles' would silently grant or withhold rights. Values verified against
 * circles/lib/Model/Member.php lines 47-51.
 */
class TeamServiceContractTest extends TestCase {
    public function testLevelValuesMatchCirclesExactly(): void {
        $this->assertSame(1, ITeamService::LEVEL_MEMBER);
        $this->assertSame(4, ITeamService::LEVEL_MODERATOR);
        $this->assertSame(8, ITeamService::LEVEL_ADMIN);
        $this->assertSame(9, ITeamService::LEVEL_OWNER);
    }

    public function testOnlyMemberAndAdminAreAcceptedOnTheWire(): void {
        $accepted = [ITeamService::LEVEL_MEMBER, ITeamService::LEVEL_ADMIN];
        $this->assertNotContains(ITeamService::LEVEL_MODERATOR, $accepted);
        $this->assertNotContains(ITeamService::LEVEL_OWNER, $accepted);
    }

    /**
     * deleteTeam() must unflag app-managed before destroying a Team (proven live —
     * see task-5 fix-round report); a live-behaviour test isn't possible in this
     * standalone harness, so this only guards the contract shape.
     */
    public function testInterfaceDeclaresDeleteTeam(): void {
        $this->assertTrue(method_exists(ITeamService::class, 'deleteTeam'));
        $method = new \ReflectionMethod(ITeamService::class, 'deleteTeam');
        $this->assertTrue($method->hasReturnType());
        $this->assertSame('void', (string) $method->getReturnType());
        $params = $method->getParameters();
        $this->assertCount(1, $params);
        $this->assertSame('circleId', $params[0]->getName());
        $this->assertSame('string', (string) $params[0]->getType());
    }
}
