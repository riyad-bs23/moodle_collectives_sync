<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method string getContributionId()
 * @method void setContributionId(string $v)
 * @method string getMoodleSite()
 * @method void setMoodleSite(string $v)
 * @method int getCmid()
 * @method void setCmid(int $v)
 * @method int getCollectiveId()
 * @method void setCollectiveId(int $v)
 * @method int|null getPageId()
 * @method void setPageId(?int $v)
 * @method string getNcUid()
 * @method void setNcUid(string $v)
 * @method int|null getMoodleUserid()
 * @method void setMoodleUserid(?int $v)
 * @method int getOccurredAt()
 * @method void setOccurredAt(int $v)
 * @method string getDeliveryState()
 * @method void setDeliveryState(string $v)
 * @method int getAttempts()
 * @method void setAttempts(int $v)
 * @method string|null getLastError()
 * @method void setLastError(?string $v)
 * @method int getNextAttemptAt()
 * @method void setNextAttemptAt(int $v)
 */
class Contribution extends Entity {
    protected $contributionId = '';
    protected $moodleSite = '';
    protected $cmid = 0;
    protected $collectiveId = 0;
    protected $pageId = null;
    protected $ncUid = '';
    protected $moodleUserid = null;
    protected $occurredAt = 0;
    protected $deliveryState = 'pending';
    protected $attempts = 0;
    protected $lastError = null;
    protected $nextAttemptAt = 0;

    public function __construct() {
        $this->addType('cmid', 'integer');
        $this->addType('collectiveId', 'integer');
        $this->addType('pageId', 'integer');
        $this->addType('moodleUserid', 'integer');
        $this->addType('occurredAt', 'integer');
        $this->addType('attempts', 'integer');
        $this->addType('nextAttemptAt', 'integer');
    }
}
