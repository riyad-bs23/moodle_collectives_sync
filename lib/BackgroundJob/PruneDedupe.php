<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\BackgroundJob;

use OCA\MoodleCollectivesSync\Db\DedupeMapper;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

class PruneDedupe extends TimedJob {
    public function __construct(ITimeFactory $time, private DedupeMapper $dedupe) {
        parent::__construct($time);
        $this->setInterval(3600);
    }

    protected function run($argument): void {
        $this->dedupe->pruneExpired(time());
    }
}
