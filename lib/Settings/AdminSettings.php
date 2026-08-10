<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Settings;

use OCA\MoodleCollectivesSync\AppInfo\Application;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IAppConfig;
use OCP\IURLGenerator;
use OCP\Settings\ISettings;

/**
 * Configuration keys from docs/specs/04-nextcloud-app/nextcloud-app-structure.md §5.
 *
 * Sensitive values (shared_secret, bot_app_password, moodle_ws_token) are never
 * passed to the template as values — only as booleans indicating "is set". An
 * admin page that redisplays a secret puts it in every browser cache and
 * screenshot.
 */
class AdminSettings implements ISettings {
    public function __construct(
        private IAppConfig $config,
        private IURLGenerator $urlGenerator,
    ) {
    }

    public function getForm(): TemplateResponse {
        $appId = Application::APP_ID;

        $params = [
            // Sensitive: booleans only, never values.
            'shared_secret_configured' =>
                $this->config->getValueString($appId, 'shared_secret', '') !== '',
            'bot_app_password_configured' =>
                $this->config->getValueString($appId, 'bot_app_password', '') !== '',
            'moodle_ws_token_configured' =>
                $this->config->getValueString($appId, 'moodle_ws_token', '') !== '',

            // Non-sensitive: safe to display and re-edit.
            'allowed_instances' =>
                $this->config->getValueString($appId, 'allowed_instances', '[]'),
            'nextcloud_base_url' =>
                $this->config->getValueString($appId, 'nextcloud_base_url', ''),
            'moodle_base_url' =>
                $this->config->getValueString($appId, 'moodle_base_url', ''),
            'frame_ancestor_origin' =>
                $this->config->getValueString($appId, 'frame_ancestor_origin', ''),
            'allow_cross_site_launch' =>
                $this->config->getValueBool($appId, 'allow_cross_site_launch', true),
            'bot_uid' =>
                $this->config->getValueString($appId, 'bot_uid', 'moodle-collectives-bot'),
            'adopt_by_email' =>
                $this->config->getValueBool($appId, 'adopt_by_email', false),
            'timestamp_window' =>
                $this->config->getValueInt($appId, 'timestamp_window', 300),
            'debounce_window' =>
                $this->config->getValueInt($appId, 'debounce_window', 300),

            'save_url' => $this->urlGenerator->linkToRoute('moodle_collectives_sync.settings.save'),
        ];

        return new TemplateResponse($appId, 'admin-settings', $params);
    }

    public function getSection(): string {
        return Application::APP_ID;
    }

    public function getPriority(): int {
        return 80;
    }
}
