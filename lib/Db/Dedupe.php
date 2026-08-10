<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method string getKind()
 * @method void setKind(string $kind)
 * @method string getValue()
 * @method void setValue(string $value)
 * @method int getExpiresAt()
 * @method void setExpiresAt(int $expiresAt)
 */
class Dedupe extends Entity {
    protected $kind = '';
    protected $value = '';
    protected $expiresAt = 0;

    public function __construct() {
        $this->addType('expiresAt', 'integer');
    }
}
