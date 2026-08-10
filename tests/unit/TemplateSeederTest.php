<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Tests\Unit;

use OCA\MoodleCollectivesSync\Service\ICollectiveClient;
use OCA\MoodleCollectivesSync\Service\TemplateSeeder;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class TemplateSeederTest extends TestCase {
    private function seedsDir(): string {
        return __DIR__ . '/../../seeds';
    }

    /**
     * As pasted in the original brief, this test omitted a listPages() stub.
     * Under the documented algorithm (resolve the landing-page id via
     * listPages(), bail out returning 0 if none is found — required so we never
     * pass parentId=0) an unstubbed mock returns [], so no landing page is ever
     * found and seed() returns 0 before creating any page at all — not
     * "3 pages instead of 4" as Step 5 predicts. Collectives always
     * auto-creates a landing page before we ever seed, so this stub restores
     * that precondition. The 3-page/3-title assertions below are Step 5's
     * mandated correction: Readme is skipped because the landing page already
     * has that title.
     */
    public function testGroupProjectCreatesThreePagesInOrderWithStrippedTitles(): void {
        $titles = [];
        $client = $this->createMock(ICollectiveClient::class);
        $client->method('listPages')->willReturn([
            ['id' => 143, 'title' => 'Readme', 'parentId' => 0],
        ]);
        $client->method('createPage')->willReturnCallback(
            function (int $collectiveId, int $parentId, string $title) use (&$titles): int {
                $titles[] = $title;
                return 100 + count($titles);
            }
        );
        // Readme is skipped: Collectives' own landing page already has that title,
        // so only Plan, Roles and Meeting Notes get created.
        $client->expects($this->exactly(3))->method('writePage');

        $seeder = new TemplateSeeder($client, new NullLogger(), $this->seedsDir());
        $this->assertSame(3, $seeder->seed(7, 'Group Wiki', 'group-project'));
        $this->assertSame(['Plan', 'Roles', 'Meeting Notes'], $titles);
    }

    /**
     * Seeding re-runs on every retried ensure event and Collectives does not dedupe,
     * so without the skip this guards, a retry grows the page tree every attempt.
     */
    public function testReSeedingCreatesNothingAndDoesNotDuplicate(): void {
        $client = $this->createMock(ICollectiveClient::class);
        $client->method('listPages')->willReturn([
            ['id' => 143, 'title' => 'Landing page', 'parentId' => 0],
            ['id' => 144, 'title' => 'Plan', 'parentId' => 143],
            ['id' => 145, 'title' => 'Roles', 'parentId' => 143],
            ['id' => 146, 'title' => 'Meeting Notes', 'parentId' => 143],
        ]);
        $client->expects($this->never())->method('createPage');
        $client->expects($this->never())->method('writePage');

        $seeder = new TemplateSeeder($client, new NullLogger(), $this->seedsDir());
        $this->assertSame(0, $seeder->seed(7, 'Group Wiki', 'group-project'));
    }

    public function testNeverCreatesAPageWithParentIdZero(): void {
        $seenParents = [];
        $client = $this->createMock(ICollectiveClient::class);
        $client->method('listPages')->willReturn([
            ['id' => 143, 'title' => 'Landing page', 'parentId' => 0],
        ]);
        $client->method('createPage')->willReturnCallback(
            function (int $cid, int $parentId, string $title) use (&$seenParents): int {
                $seenParents[] = $parentId;
                return 200 + count($seenParents);
            }
        );

        $seeder = new TemplateSeeder($client, new NullLogger(), $this->seedsDir());
        $seeder->seed(7, 'Group Wiki', 'group-project');
        $this->assertNotContains(0, $seenParents, 'parentId=0 404s yet still creates a page');
        $this->assertSame([143, 143, 143], $seenParents);
    }

    /**
     * A real failure must not be reported as a created page.
     *
     * The brief's version of this test simulates unreadability with
     * chmod(0000). This container runs the suite as root (verified with
     * `docker exec ... whoami`), and root ignores permission bits — a chmod'd
     * file stays readable, so that approach would fail for an environmental
     * reason, not a code one (confirmed empirically: is_readable() stays true
     * and file_get_contents() still returns the content after chmod 0000 as
     * root). A dangling symlink fails file_get_contents() regardless of
     * privilege, so it is used here instead.
     */
    public function testUnreadableSeedFileThrowsRatherThanCreatingAnEmptyPage(): void {
        $dir = sys_get_temp_dir() . '/mnc-seed-' . bin2hex(random_bytes(4)) . '/broken';
        mkdir($dir, 0700, true);
        $file = $dir . '/10-Unreadable.md';
        symlink($dir . '/does-not-exist-target.md', $file);

        $client = $this->createMock(ICollectiveClient::class);
        $client->method('listPages')->willReturn([
            ['id' => 143, 'title' => 'Landing page', 'parentId' => 0],
        ]);

        $seeder = new TemplateSeeder($client, new NullLogger(), dirname($dir));
        // NOTE: PHPUnit\Framework\AssertionFailedError (thrown by $this->fail())
        // extends RuntimeException in this PHPUnit version (verified via
        // reflection), so a `catch (\RuntimeException $e) { ... } ... $this->fail()`
        // structure would silently swallow its own failure signal — and worse,
        // the fail() message here contains the substring being asserted for, so
        // it would pass vacuously even if the code never threw. Track whether the
        // catch ran instead, and assert on that outside the try/catch.
        $threw = false;
        try {
            $seeder->seed(7, 'Group Wiki', 'broken');
        } catch (\RuntimeException $e) {
            $threw = true;
            $this->assertStringContainsString('unreadable seed file', $e->getMessage());
        } finally {
            unlink($file);
            rmdir($dir);
            rmdir(dirname($dir));
        }
        $this->assertTrue($threw, 'expected an unreadable seed file to throw');
    }

    public function testBlankSeedsNothingBeyondTheLandingPage(): void {
        $client = $this->createMock(ICollectiveClient::class);
        $client->expects($this->never())->method('createPage');

        $seeder = new TemplateSeeder($client, new NullLogger(), $this->seedsDir());
        $this->assertSame(0, $seeder->seed(7, 'Group Wiki', 'blank'));
    }

    public function testUnknownTemplateSeedsNothingRatherThanThrowing(): void {
        $client = $this->createMock(ICollectiveClient::class);
        $client->expects($this->never())->method('createPage');

        $seeder = new TemplateSeeder($client, new NullLogger(), $this->seedsDir());
        $this->assertSame(0, $seeder->seed(7, 'Group Wiki', 'no-such-template'));
    }
}
