<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends QBMapper<Contribution>
 */
class ContributionMapper extends QBMapper {
    public function __construct(IDBConnection $db) {
        parent::__construct($db, 'moodlecoll_contribution', Contribution::class);
    }

    /**
     * Most recent contribution for this PAGE and person at or after $since, used
     * by ContributionRecorder to debounce rapid-fire saves into a single row.
     *
     * Keyed on (page_id, nc_uid), NOT (collective_id, nc_uid). The plan
     * contradicted itself here — its Global Constraints and three spec docs say
     * page-keyed, its own Task 7 sample code and the original migration index say
     * collective-keyed — and the collective-keyed reading loses page attribution
     * outright: a student editing pages 195 → 201 → 207 inside one debounce
     * window leaves ONE row claiming page 195 and no record that the other two
     * were touched at all. Completion is unaffected either way (any row
     * suffices), which is exactly why the defect was invisible. Ruling recorded
     * in .superpowers/sdd/phase-2-embedded-workspace/progress.md (Task 7, S2).
     *
     * $pageId null falls back to the collective key. A node whose id could not be
     * read has no page to key on, and the alternative — no key at all — turns
     * every autosave into a new row. Coarser debouncing on a path that should
     * almost never be taken beats an unbounded one.
     */
    public function findRecentForPage(int $collectiveId, ?int $pageId, string $ncUid, int $since): ?Contribution {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from($this->getTableName())
           ->where($qb->expr()->eq('nc_uid', $qb->createNamedParameter($ncUid)))
           ->andWhere($qb->expr()->gte('occurred_at', $qb->createNamedParameter($since, IQueryBuilder::PARAM_INT)));

        if ($pageId !== null) {
            $qb->andWhere($qb->expr()->eq('page_id', $qb->createNamedParameter($pageId, IQueryBuilder::PARAM_INT)));
        } else {
            $qb->andWhere($qb->expr()->eq('collective_id', $qb->createNamedParameter($collectiveId, IQueryBuilder::PARAM_INT)))
               ->andWhere($qb->expr()->isNull('page_id'));
        }

        $qb->orderBy('occurred_at', 'DESC')->setMaxResults(1);
        try {
            return $this->findEntity($qb);
        } catch (DoesNotExistException) {
            return null;
        }
    }

    /**
     * Up to $limit rows the outbox drain (Task 8) should attempt to deliver next:
     * still pending and due (next_attempt_at <= $now). Selection only -- the
     * caller is responsible for updating delivery_state once it knows the
     * outcome, since a single TimedJob run is the only writer at a time.
     *
     * @return Contribution[]
     */
    public function claimBatch(int $limit, int $now): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from($this->getTableName())
           ->where($qb->expr()->eq('delivery_state', $qb->createNamedParameter('pending')))
           ->andWhere($qb->expr()->lte('next_attempt_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT)))
           ->orderBy('next_attempt_at', 'ASC')
           ->addOrderBy('id', 'ASC')
           ->setMaxResults($limit);
        return $this->findEntities($qb);
    }
}
