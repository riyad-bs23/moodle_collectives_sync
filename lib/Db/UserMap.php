<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method string getMoodleSite()
 * @method void setMoodleSite(string $v)
 * @method int getMoodleUserid()
 * @method void setMoodleUserid(int $v)
 * @method string getNcUid()
 * @method void setNcUid(string $v)
 * @method bool getCreatedByUs()
 * @method void setCreatedByUs(bool $v)
 * @method ?string getEmailAtLink()
 * @method void setEmailAtLink(?string $v)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $v)
 * @method int getLastSeenAt()
 * @method void setLastSeenAt(int $v)
 */
class UserMap extends Entity {
    protected $moodleSite = '';
    protected $moodleUserid = 0;
    protected $ncUid = '';
    protected $createdByUs = false;
    protected $emailAtLink = null;
    protected $createdAt = 0;
    protected $lastSeenAt = 0;

    public function __construct() {
        $this->addType('moodleUserid', 'integer');
        $this->addType('createdByUs', 'boolean');
        $this->addType('createdAt', 'integer');
        $this->addType('lastSeenAt', 'integer');
    }
}
