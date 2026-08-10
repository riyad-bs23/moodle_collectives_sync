<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Tests\Unit;

use OCA\MoodleCollectivesSync\Db\CollectiveMap;
use OCA\MoodleCollectivesSync\Db\CollectiveMapMapper;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;

/**
 * Pins findCollectiveIdByName's DECISION RULE: exactly one active match yields
 * its id; no match and an ambiguous match both yield null.
 *
 * Task 7's review flagged this as an uncovered correctness hinge, and named the
 * exact regression to guard against: adding `setMaxResults(1)` to the query
 * would silently turn "ambiguous → null" into "pick whichever row the database
 * returned first". That is cross-course completion misattribution — a student's
 * edit in one course ticking a different course's activity — with nothing
 * failing anywhere.
 *
 * The rule is tested by overriding findEntities(), the seam between the query
 * and the decision. That deliberately does NOT cover the SQL itself (the WHERE
 * clause, the 'active' state filter, or the absence of a LIMIT). SQL against a
 * real database is covered by
 * tests/manual/prove-collective-name-lookup.php, run inside the container —
 * this suite never boots the server, by design.
 */
class CollectiveMapMapperNameLookupTest extends TestCase {

    /**
     * A connection whose query builder accepts every fluent call and records
     * nothing. The mapper still builds its real query — so a syntax-level
     * mistake in the builder chain still surfaces here — but the rows come from
     * the overridden findEntities() below rather than from a database.
     */
    private function connection(): IDBConnection {
        $expr = $this->createMock(IExpressionBuilder::class);
        $expr->method('eq')->willReturn('1=1');

        $qb = $this->createMock(IQueryBuilder::class);
        foreach (['select', 'from', 'where', 'andWhere', 'orderBy', 'setMaxResults'] as $fluent) {
            $qb->method($fluent)->willReturnSelf();
        }
        $qb->method('expr')->willReturn($expr);
        $qb->method('createNamedParameter')->willReturn(':p');

        $db = $this->createMock(IDBConnection::class);
        $db->method('getQueryBuilder')->willReturn($qb);
        return $db;
    }

    /** @param CollectiveMap[] $rows */
    private function mapperReturning(array $rows): CollectiveMapMapper {
        return new class ($this->connection(), $rows) extends CollectiveMapMapper {
            /** @param CollectiveMap[] $rows */
            public function __construct(IDBConnection $db, private array $rows) {
                parent::__construct($db);
            }

            /** @return CollectiveMap[] */
            protected function findEntities(IQueryBuilder $query): array {
                return $this->rows;
            }
        };
    }

    private function row(int $collectiveId): CollectiveMap {
        $row = new CollectiveMap();
        $row->setCollectiveId($collectiveId);
        return $row;
    }

    public function testExactlyOneActiveMatchYieldsItsCollectiveId(): void {
        $mapper = $this->mapperReturning([$this->row(8)]);
        $this->assertSame(8, $mapper->findCollectiveIdByName('CS101 — Course Wiki'));
    }

    public function testNoMatchYieldsNull(): void {
        // A Collective someone created by hand in Nextcloud is none of our
        // business, and must not be attributed to any course.
        $mapper = $this->mapperReturning([]);
        $this->assertNull($mapper->findCollectiveIdByName('Someone Else\'s Wiki'));
    }

    public function testAnAmbiguousMatchYieldsNullRatherThanGuessing(): void {
        // `name` carries no unique index — only (moodle_site, cmid) and
        // collective_id do — and archived rows are kept rather than deleted. So
        // the same name legitimately appears twice: two courses on two Moodle
        // sites producing the same "shortname — activity" string, or an archived
        // Collective whose replacement reused the name. A name lookup has no
        // cmid or site to disambiguate with, and crediting the WRONG course is a
        // worse failure than crediting none.
        $mapper = $this->mapperReturning([$this->row(8), $this->row(9)]);
        $this->assertNull($mapper->findCollectiveIdByName('CS101 — Course Wiki'));
    }

    public function testThreeWayAmbiguityIsAlsoNull(): void {
        // Guards the shape of the check: `count !== 1`, not `count !== 2`.
        $mapper = $this->mapperReturning([$this->row(8), $this->row(9), $this->row(10)]);
        $this->assertNull($mapper->findCollectiveIdByName('CS101 — Course Wiki'));
    }
}
