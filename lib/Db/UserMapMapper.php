<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\IDBConnection;

/**
 * @extends QBMapper<UserMap>
 */
class UserMapMapper extends QBMapper {
    public function __construct(IDBConnection $db) {
        parent::__construct($db, 'moodlecoll_user_map', UserMap::class);
    }

    public function findByMoodleUser(string $site, int $moodleUserId): ?UserMap {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from($this->getTableName())
           ->where($qb->expr()->eq('moodle_site', $qb->createNamedParameter($site)))
           ->andWhere($qb->expr()->eq('moodle_userid', $qb->createNamedParameter($moodleUserId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
        try {
            return $this->findEntity($qb);
        } catch (DoesNotExistException) {
            return null;
        }
    }

    /** Reverse lookup used by the Phase 2 contribution listener. */
    public function findByNcUid(string $site, string $ncUid): ?UserMap {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from($this->getTableName())
           ->where($qb->expr()->eq('moodle_site', $qb->createNamedParameter($site)))
           ->andWhere($qb->expr()->eq('nc_uid', $qb->createNamedParameter($ncUid)));
        try {
            return $this->findEntity($qb);
        } catch (DoesNotExistException) {
            return null;
        }
    }

    public function insertMapping(
        string $site,
        int $moodleUserId,
        string $ncUid,
        bool $createdByUs,
        ?string $email,
    ): UserMap {
        $now = time();
        $row = new UserMap();
        $row->setMoodleSite($site);
        $row->setMoodleUserid($moodleUserId);
        $row->setNcUid($ncUid);
        $row->setCreatedByUs($createdByUs);
        $row->setEmailAtLink($email);
        $row->setCreatedAt($now);
        $row->setLastSeenAt($now);
        return $this->insert($row);
    }

    public function touch(UserMap $row): void {
        $row->setLastSeenAt(time());
        $this->update($row);
    }
}
