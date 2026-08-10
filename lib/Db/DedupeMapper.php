<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\Exception as DbException;
use OCP\IDBConnection;

/**
 * @extends QBMapper<Dedupe>
 */
class DedupeMapper extends QBMapper {
    public const KIND_NONCE = 'nonce';
    public const KIND_EVENT = 'event';
    public const KIND_JTI = 'jti';

    public function __construct(IDBConnection $db) {
        parent::__construct($db, 'moodlecoll_event_dedupe', Dedupe::class);
    }

    /**
     * Record (kind, value) if absent. Returns true when newly claimed, false when
     * it was already there — i.e. false means "replay".
     *
     * Relies on the unique index rather than SELECT-then-INSERT so two concurrent
     * requests cannot both win.
     */
    public function claim(string $kind, string $value, int $expiresAt): bool {
        $row = new Dedupe();
        $row->setKind($kind);
        $row->setValue($value);
        $row->setExpiresAt($expiresAt);
        try {
            $this->insert($row);
            return true;
        } catch (DbException $e) {
            if ($e->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                return false;
            }
            throw $e;
        }
    }

    /**
     * Give a claim back so a retried event is not answered 409 — which the
     * sender reads as success — while nothing was actually applied. Used only
     * when the handler for a just-claimed event_id throws; a successful
     * dispatch must NEVER call this, or duplicate protection is silently
     * disabled.
     */
    public function release(string $kind, string $value): void {
        $qb = $this->db->getQueryBuilder();
        $qb->delete($this->getTableName())
           ->where($qb->expr()->eq('kind', $qb->createNamedParameter($kind)))
           ->andWhere($qb->expr()->eq('value', $qb->createNamedParameter($value)));
        $qb->executeStatement();
    }

    public function pruneExpired(int $now): int {
        $qb = $this->db->getQueryBuilder();
        $qb->delete($this->getTableName())
           ->where($qb->expr()->lt('expires_at', $qb->createNamedParameter($now)));
        return $qb->executeStatement();
    }
}
