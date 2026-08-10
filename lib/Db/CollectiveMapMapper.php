<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends QBMapper<CollectiveMap>
 */
class CollectiveMapMapper extends QBMapper {
    public function __construct(IDBConnection $db) {
        parent::__construct($db, 'moodlecoll_collective_map', CollectiveMap::class);
    }

    public function findByCmid(string $site, int $cmid): ?CollectiveMap {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from($this->getTableName())
           ->where($qb->expr()->eq('moodle_site', $qb->createNamedParameter($site)))
           ->andWhere($qb->expr()->eq('cmid', $qb->createNamedParameter($cmid, IQueryBuilder::PARAM_INT)));
        try {
            return $this->findEntity($qb);
        } catch (DoesNotExistException) {
            return null;
        }
    }

    public function findByCollectiveId(int $collectiveId): ?CollectiveMap {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from($this->getTableName())
           ->where($qb->expr()->eq('collective_id', $qb->createNamedParameter($collectiveId, IQueryBuilder::PARAM_INT)));
        try {
            return $this->findEntity($qb);
        } catch (DoesNotExistException) {
            return null;
        }
    }

    /**
     * Resolves a Collective's numeric id from the folder-name path segment
     * PageWrittenListener reads off a WebDAV/Files write (see that class for the
     * exact path shape).
     *
     * `name` carries NO unique index (only `(moodle_site, cmid)` and
     * `collective_id` do) and archived rows are kept, not deleted, so the same
     * name can legitimately appear more than once: two different courses on two
     * different sites happen to produce the same "shortname — activity name"
     * string, or a course's Collective was archived and a replacement
     * provisioned later and reused the name. A name lookup has no cmid/site to
     * disambiguate with. Attributing a write to the WRONG collective would
     * silently credit (or complete) the wrong course for a student, which is a
     * worse failure than recording nothing at all -- so this returns the
     * collective_id only when exactly one ACTIVE row carries that name, and
     * null both when there is no match and when the match is ambiguous.
     */
    public function findCollectiveIdByName(string $name): ?int {
        $qb = $this->db->getQueryBuilder();
        $qb->select('collective_id')->from($this->getTableName())
           ->where($qb->expr()->eq('name', $qb->createNamedParameter($name)))
           ->andWhere($qb->expr()->eq('state', $qb->createNamedParameter('active')));
        $rows = $this->findEntities($qb);
        if (count($rows) !== 1) {
            return null;
        }
        return $rows[0]->getCollectiveId();
    }

    public function insertMapping(
        string $site,
        int $cmid,
        int $courseId,
        int $collectiveId,
        string $circleId,
        string $slug,
        string $name,
        string $template,
    ): CollectiveMap {
        $now = time();
        $row = new CollectiveMap();
        $row->setMoodleSite($site);
        $row->setCmid($cmid);
        $row->setCourseId($courseId);
        $row->setCollectiveId($collectiveId);
        $row->setCircleId($circleId);
        $row->setSlug($slug);
        $row->setName($name);
        $row->setTemplate($template);
        $row->setState('active');
        $row->setCreatedAt($now);
        $row->setUpdatedAt($now);
        return $this->insert($row);
    }

    public function setState(CollectiveMap $row, string $state): void {
        $row->setState($state);
        $row->setUpdatedAt(time());
        $this->update($row);
    }
}
