<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Exception;

class TicketException extends \RuntimeException {
    public function __construct(private string $reason, string $message = '') {
        parent::__construct($message !== '' ? $message : $reason);
    }

    public function getReason(): string {
        return $this->reason;
    }
}
