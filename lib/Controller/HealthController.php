<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Controller;

use OCA\MoodleCollectivesSync\AppInfo\Application;
use OCP\App\IAppManager;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IAppConfig;
use OCP\IRequest;
use OCA\MoodleCollectivesSync\Service\PrivateApiProbe;
use OCP\IUserManager;

class HealthController extends OCSController {
    public function __construct(
        string $appName,
        IRequest $request,
        private IAppManager $apps,
        private IAppConfig $config,
        private IUserManager $users,
        private PrivateApiProbe $probe,
    ) {
        parent::__construct($appName, $request);
    }

    #[PublicPage]
    #[NoCSRFRequired]
    public function status(): DataResponse {
        $botUid = $this->config->getValueString(Application::APP_ID, 'bot_uid', 'moodle-collectives-bot');
        $sentTimestamp = (int)$this->request->getHeader('X-Moodle-Timestamp');
        $instance = (string)$this->request->getHeader('X-Moodle-Instance');
        $allowed = json_decode($this->config->getValueString(Application::APP_ID, 'allowed_instances', '[]'), true) ?: [];

        return new DataResponse([
            'app_version' => $this->apps->getAppVersion(Application::APP_ID),
            'nextcloud_version' => implode('.', \OCP\Util::getVersion()),
            'collectives' => [
                'enabled' => $this->apps->isEnabledForUser('collectives'),
                'version' => $this->apps->isEnabledForUser('collectives')
                    ? $this->apps->getAppVersion('collectives') : null,
            ],
            'circles' => ['enabled' => $this->apps->isEnabledForUser('circles')],
            'bot' => [
                'uid' => $botUid,
                'exists' => $this->users->userExists($botUid),
                'app_password_configured' =>
                    $this->config->getValueString(Application::APP_ID, 'bot_app_password', '') !== '',
            ],
            // The first thing to check when signatures start failing on a setup
            // that worked yesterday.
            'clock_skew_seconds' => $sentTimestamp === 0 ? null : time() - $sentTimestamp,
            'frame_ancestors_configured' =>
                $this->config->getValueString(Application::APP_ID, 'frame_ancestor_origin', '') !== '',
            'instance_allowlisted' => in_array($instance, $allowed, true),
            // The internals this app leans on, checked from inside a real request.
            // Surfaced so an admin sees a Nextcloud upgrade break us BEFORE a
            // teacher does. See Service/PrivateApiProbe.php.
            'private_api' => $this->probe->report(),
        ]);
    }
}
