<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Exception;

class UpstreamException extends \RuntimeException {
    public function __construct(string $message, private int $status = 500, ?\Throwable $previous = null) {
        parent::__construct($message, 0, $previous);
    }

    public function getStatus(): int {
        return $this->status;
    }
}
