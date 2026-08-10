<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Tests\Unit;

use OCA\MoodleCollectivesSync\Service\RawBody;
use PHPUnit\Framework\TestCase;

class RawBodyTest extends TestCase {
    /**
     * The whole point of RawBody is that php://input is read at most once per
     * request and the result is reused. If caching were removed (i.e. get()
     * called read() every time), this test would fail: $reads would be 2 and
     * the two returned values would no longer provably come from a single read.
     */
    public function testGetReadsOnlyOnceAcrossTwoCalls(): void {
        $rawBody = new class extends RawBody {
            public int $reads = 0;

            protected function read(): string {
                $this->reads++;
                return 'raw-bytes-' . $this->reads;
            }
        };

        $first = $rawBody->get();
        $second = $rawBody->get();

        $this->assertSame($first, $second, 'two get() calls must return the identical cached string');
        $this->assertSame(1, $rawBody->reads, 'the underlying read() must be invoked exactly once');
    }
}
