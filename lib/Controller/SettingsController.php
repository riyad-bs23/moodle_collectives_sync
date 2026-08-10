<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Controller;

use OCA\MoodleCollectivesSync\AppInfo\Application;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataResponse;
use OCP\IAppConfig;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Persists the admin settings form. Deliberately NOT an OCSController and
 * carries neither #[PublicPage] nor #[NoCSRFRequired]: this is a
 * session-authenticated browser route, the mirror image of the webhook/health
 * routes which are signature-authenticated and carry no session at all.
 *
 * The framework's default SecurityMiddleware only enforces "logged in", not
 * "admin", for a plain Controller — admin settings routes are not
 * auto-privileged just because they are linked from the admin section — so
 * admin membership is checked explicitly below.
 */
class SettingsController extends Controller {
    public function __construct(
        string $appName,
        IRequest $request,
        private IAppConfig $config,
        private IUserSession $userSession,
        private IGroupManager $groupManager,
    ) {
        parent::__construct($appName, $request);
    }

    public function save(
        string $allowed_instances = '',
        string $nextcloud_base_url = '',
        string $moodle_base_url = '',
        string $frame_ancestor_origin = '',
        bool $allow_cross_site_launch = false,
        string $bot_uid = '',
        bool $adopt_by_email = false,
        int $timestamp_window = 300,
        int $debounce_window = 300,
        string $shared_secret = '',
        string $bot_app_password = '',
        string $moodle_ws_token = '',
    ): DataResponse {
        $user = $this->userSession->getUser();
        if ($user === null || !$this->groupManager->isAdmin($user->getUID())) {
            // Never echo the submitted values back, secrets included: this is
            // an error path, not a preview.
            return new DataResponse(['message' => 'admin required'], Http::STATUS_FORBIDDEN);
        }

        $appId = Application::APP_ID;

        $instances = array_values(array_filter(array_map(
            'trim',
            preg_split('/[\r\n,]+/', $allowed_instances) ?: []
        ), static fn (string $v): bool => $v !== ''));

        $this->config->setValueString($appId, 'allowed_instances', json_encode($instances));
        $this->config->setValueString($appId, 'nextcloud_base_url', trim($nextcloud_base_url));
        $this->config->setValueString($appId, 'moodle_base_url', trim($moodle_base_url));
        $this->config->setValueString($appId, 'frame_ancestor_origin', trim($frame_ancestor_origin));
        $this->config->setValueBool($appId, 'allow_cross_site_launch', $allow_cross_site_launch);
        $this->config->setValueString($appId, 'bot_uid', trim($bot_uid) !== '' ? trim($bot_uid) : 'moodle-collectives-bot');
        $this->config->setValueBool($appId, 'adopt_by_email', $adopt_by_email);
        $this->config->setValueInt($appId, 'timestamp_window', $timestamp_window);
        $this->config->setValueInt($appId, 'debounce_window', $debounce_window);

        // Sensitive fields: an empty submission means "leave unchanged", never
        // "clear the secret" — a blank password field on page load must not be
        // able to wipe a working configuration by accident.
        foreach ([
            'shared_secret' => $shared_secret,
            'bot_app_password' => $bot_app_password,
            'moodle_ws_token' => $moodle_ws_token,
        ] as $key => $value) {
            if ($value !== '') {
                $this->config->setValueString($appId, $key, $value, sensitive: true);
            }
        }

        // Booleans only — never the values themselves, even in the save
        // confirmation.
        return new DataResponse([
            'saved' => true,
            'shared_secret_configured' => $this->config->getValueString($appId, 'shared_secret', '') !== '',
            'bot_app_password_configured' => $this->config->getValueString($appId, 'bot_app_password', '') !== '',
            'moodle_ws_token_configured' => $this->config->getValueString($appId, 'moodle_ws_token', '') !== '',
        ]);
    }
}
