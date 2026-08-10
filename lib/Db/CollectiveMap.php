<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method string getMoodleSite()
 * @method void setMoodleSite(string $v)
 * @method int getCmid()
 * @method void setCmid(int $v)
 * @method int getCourseId()
 * @method void setCourseId(int $v)
 * @method int getCollectiveId()
 * @method void setCollectiveId(int $v)
 * @method string getCircleId()
 * @method void setCircleId(string $v)
 * @method string getSlug()
 * @method void setSlug(string $v)
 * @method string getName()
 * @method void setName(string $v)
 * @method string getTemplate()
 * @method void setTemplate(string $v)
 * @method string getState()
 * @method void setState(string $v)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $v)
 * @method int getUpdatedAt()
 * @method void setUpdatedAt(int $v)
 */
class CollectiveMap extends Entity {
    protected $moodleSite = '';
    protected $cmid = 0;
    protected $courseId = 0;
    protected $collectiveId = 0;
    protected $circleId = '';
    protected $slug = '';
    protected $name = '';
    protected $template = '';
    protected $state = 'active';
    protected $createdAt = 0;
    protected $updatedAt = 0;

    public function __construct() {
        $this->addType('cmid', 'integer');
        $this->addType('courseId', 'integer');
        $this->addType('collectiveId', 'integer');
        $this->addType('createdAt', 'integer');
        $this->addType('updatedAt', 'integer');
    }
}
