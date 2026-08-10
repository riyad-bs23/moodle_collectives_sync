<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Guards app-config key names against drifting apart between the code that
 * WRITES a setting and the code that READS it.
 *
 * This exists because of a real defect that no other kind of test could catch
 * (Task 7 review, finding C1/S1). Application.php read
 * `contribution_debounce_seconds`; SettingsController wrote, AdminSettings
 * displayed, and the admin template posted `debounce_window`. Nothing wrote the
 * key the recorder read. Both defaults were 300, so the setting looked like it
 * worked perfectly end to end: the admin set 60, the form redisplayed 60, `occ
 * config:app:get` confirmed 60 — and the recorder used 300 forever.
 *
 * Unit tests cannot see this: they inject the window directly, so they pass with
 * either key. Integration tests cannot see it either without asserting on the
 * effect of a setting change, which nothing did. What is actually wrong is a
 * STRING MISMATCH ACROSS FILES, so that is what this asserts — the only place a
 * key literal appears more than once is checked to be the same literal.
 *
 * Adding a setting? Add its key here. The list is deliberately explicit rather
 * than discovered, so a typo in a NEW key cannot make itself the expected value.
 */
class ConfigKeyWiringTest extends TestCase {

    private const APP_ROOT = __DIR__ . '/../..';

    /**
     * Every app-config key, and every file that must agree on its spelling.
     *
     * @return array<string, array{0: string, 1: list<string>}>
     */
    public static function keys(): array {
        $reader = 'lib/AppInfo/Application.php';
        $writer = 'lib/Controller/SettingsController.php';
        $form   = 'lib/Settings/AdminSettings.php';
        $tpl    = 'templates/admin-settings.php';

        return [
            'debounce_window'         => ['debounce_window', [$reader, $writer, $form, $tpl]],
            'timestamp_window'        => ['timestamp_window', [$writer, $form, $tpl]],
            'shared_secret'           => ['shared_secret', [$reader, $writer, $form]],
            'bot_uid'                 => ['bot_uid', [$reader, $writer, $form, $tpl]],
            'bot_app_password'        => ['bot_app_password', [$reader, $writer, $form]],
            'allowed_instances'       => ['allowed_instances', [$reader, $writer, $form, $tpl]],
            'nextcloud_base_url'      => ['nextcloud_base_url', [$reader, $writer, $form, $tpl]],
            'moodle_base_url'         => ['moodle_base_url', [$writer, $form, $tpl]],
            'frame_ancestor_origin'   => ['frame_ancestor_origin', [$reader, $writer, $form, $tpl]],
            'adopt_by_email'          => ['adopt_by_email', [$reader, $writer, $form, $tpl]],
            'allow_cross_site_launch' => ['allow_cross_site_launch', [$writer, $form, $tpl]],
            'moodle_ws_token'         => ['moodle_ws_token', [$writer, $form]],
        ];
    }

    /**
     * @param list<string> $files
     * @dataProvider keys
     */
    public function testEveryFileThatUsesAKeySpellsItTheSameWay(string $key, array $files): void {
        foreach ($files as $file) {
            $path = self::APP_ROOT . '/' . $file;
            $this->assertFileExists($path);
            $source = (string) file_get_contents($path);
            $this->assertStringContainsString(
                "'" . $key . "'",
                $source,
                $file . " must use the app-config key '" . $key
                    . "'. A key that only one side of the read/write pair spells "
                    . 'correctly is a setting that silently does nothing.'
            );
        }
    }

    /**
     * The specific dead key, named. Keeping this separate from the data-driven
     * test above means the failure message says what actually went wrong rather
     * than "a string was missing".
     *
     * Asserts on the CONFIG READ, not on the file text: the comment beside that
     * read names the dead key deliberately, so that whoever touches the line next
     * knows what went wrong last time. A plain "this string must not appear
     * anywhere" check would forbid documenting the defect it exists to prevent.
     */
    public function testTheDebounceReadUsesTheKeySettingsControllerWrites(): void {
        $reader = (string) file_get_contents(self::APP_ROOT . '/lib/AppInfo/Application.php');

        $this->assertMatchesRegularExpression(
            "/getValue(Int|String)\(\s*self::APP_ID,\s*'debounce_window'/",
            $reader,
            'Application.php must READ the app-config key `debounce_window`, which is '
            . 'the key SettingsController actually writes.'
        );
        $this->assertDoesNotMatchRegularExpression(
            "/getValue\w*\([^)]*'contribution_debounce_seconds'/",
            $reader,
            '`contribution_debounce_seconds` is written by nothing. Reading it means '
            . 'the admin setting silently does nothing — and because both defaults are '
            . '300, it looks like it works: set 60, the form shows 60, occ confirms 60, '
            . 'and the recorder uses 300 forever.'
        );
    }
}
