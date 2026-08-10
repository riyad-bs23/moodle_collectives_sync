<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Tests\Unit;

use OCA\MoodleCollectivesSync\Service\TimestampWindow;
use PHPUnit\Framework\TestCase;

class TimestampWindowTest extends TestCase {
    /**
     * The old check cast a non-numeric header with (int), giving 0 — rejected
     * only because 0 happens to be far from "now". That protection is
     * accidental: it evaporates the moment the window is misconfigured large
     * enough to swallow the gap between 0 and now(). ctype_digit() must reject
     * the non-numeric value outright, regardless of window size.
     */
    public function testRejectsNonNumericTimestampEvenWithAbsurdlyLargeWindow(): void {
        $tw = new TimestampWindow();
        $this->assertFalse($tw->isValid('not-a-number', time(), PHP_INT_MAX));
        $this->assertFalse($tw->isValid('', time(), PHP_INT_MAX));
        $this->assertFalse($tw->isValid('123abc', time(), PHP_INT_MAX));
        $this->assertFalse($tw->isValid('-1', time(), PHP_INT_MAX)); // ctype_digit rejects the sign too
    }

    public function testAcceptsNumericTimestampWithinWindow(): void {
        $tw = new TimestampWindow();
        $now = 1_785_283_200;
        $this->assertTrue($tw->isValid((string)$now, $now, 300));
        $this->assertTrue($tw->isValid((string)($now - 300), $now, 300));
        $this->assertFalse($tw->isValid((string)($now - 301), $now, 300));
    }
}
