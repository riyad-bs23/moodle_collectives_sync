<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Tests\Unit;

use OCA\MoodleCollectivesSync\Service\Canonical;
use OCA\MoodleCollectivesSync\Tests\FixturePath;
use PHPUnit\Framework\TestCase;

class CanonicalTest extends TestCase {
    private function fixture(string $name): array {
        $path = FixturePath::fixturesDir() . '/' . $name;
        $this->assertFileExists($path, 'fixtures must be generated first');
        return json_decode((string)file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @dataProvider ruleCases */
    public function testEncodesPerRules(mixed $input, string $expected): void {
        $this->assertSame($expected, (new Canonical())->encode($input));
    }

    public static function ruleCases(): array {
        return [
            'keys sorted'        => [['b' => 1, 'a' => 2], '{"a":2,"b":1}'],
            'nested sorted'      => [['a' => ['z' => 1, 'y' => 2]], '{"a":{"y":2,"z":1}}'],
            'list order kept'    => [['a' => [3, 1, 2]], '{"a":[3,1,2]}'],
            'empty map'          => [['a' => new \stdClass()], '{"a":{}}'],
            'empty list'         => [['a' => []], '{"a":[]}'],
            'null preserved'     => [['a' => null], '{"a":null}'],
            'slash unescaped'    => [['a' => 'x/y'], '{"a":"x/y"}'],
            'unicode literal'    => [['a' => 'café'], '{"a":"café"}'],
            'zero fraction kept' => [['a' => 1.0], '{"a":1.0}'],
            'byte-order sorting' => [['a' => 1, 'Z' => 2], '{"Z":2,"a":1}'],
        ];
    }

    /**
     * Contract rule 5. Rejecting these is what keeps the two servers in byte
     * agreement — PHP's textual form for a non-integral float depends on a
     * per-server ini setting.
     */
    public function testRejectsNonIntegralFloats(): void {
        $c = new Canonical();
        $this->assertSame('{"a":1.0}', $c->encode(['a' => 1.0]));   // integral: legal
        foreach ([0.1, 0.1 + 0.2, NAN, INF] as $bad) {
            try {
                $c->encode(['a' => $bad]);
                $this->fail('expected rejection of ' . var_export($bad, true));
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('non-integral float', $e->getMessage());
            }
        }
    }

    public function testReproducesEveryFixtureBodyExactly(): void {
        foreach (['collective.ensure', 'roster.sync', 'membership.revoke', 'collective.archive'] as $case) {
            $f = $this->fixture($case . '.json');
            $envelope = json_decode($f['body_raw'], true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame(
                $f['body_raw'],
                (new Canonical())->encode($envelope),
                "re-encoding {$case} must reproduce the fixture bytes"
            );
        }
    }
}
