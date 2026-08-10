<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\AppInfo;

use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;

class Application extends App implements IBootstrap {
    public const APP_ID = 'moodle_collectives_sync';

    public function __construct(array $urlParams = []) {
        parent::__construct(self::APP_ID, $urlParams);
    }

    public function register(IRegistrationContext $context): void {
        // Registered WITHOUT the global flag: applies to this app's controllers
        // only. (The frame-ancestors middleware below is the global one.)
        $context->registerMiddleware(\OCA\MoodleCollectivesSync\Middleware\HmacAuthMiddleware::class);

        $context->registerService(\OCA\MoodleCollectivesSync\Middleware\FrameAncestorsMiddleware::class, function ($c) {
            return new \OCA\MoodleCollectivesSync\Middleware\FrameAncestorsMiddleware(
                $c->get(\OCP\IAppConfig::class)->getValueString(self::APP_ID, 'frame_ancestor_origin', '')
            );
        });
        // TRUE = global: applies to every app's responses, not just ours --
        // including Collectives', /remote.php, and the files app, which is
        // the point (see the class docblock for exactly what that does and
        // does not affect).
        $context->registerMiddleware(\OCA\MoodleCollectivesSync\Middleware\FrameAncestorsMiddleware::class, true);

        $context->registerEventListener(
            \OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent::class,
            \OCA\MoodleCollectivesSync\Listener\EmbeddedChromeListener::class
        );

        $context->registerService(\OCA\MoodleCollectivesSync\Service\ContributionRecorder::class, function ($c) {
            $config = $c->get(\OCP\IAppConfig::class);
            return new \OCA\MoodleCollectivesSync\Service\ContributionRecorder(
                $c->get(\OCA\MoodleCollectivesSync\Db\ContributionMapper::class),
                $c->get(\OCA\MoodleCollectivesSync\Db\CollectiveMapMapper::class),
                $c->get(\Psr\Log\LoggerInterface::class),
                // `debounce_window` — the SAME key SettingsController writes and
                // AdminSettings displays. This read said
                // `contribution_debounce_seconds`, which nothing anywhere writes;
                // because both defaulted to 300 the setting looked like it worked
                // (set 60, form shows 60, occ confirms 60) while the recorder used
                // 300 forever. Task 7 review, finding C1/S1.
                $config->getValueInt(self::APP_ID, 'debounce_window', 300)
            );
        });

        // Handed the CONTAINER, not the recorder. Nextcloud resolves a listener
        // when its event fires, and this one's event is every file write on the
        // instance — so injecting ContributionRecorder here would construct it,
        // two mappers and an app-config read before the .md suffix check even
        // runs. It resolves them itself, after the cheap checks pass. Task 7
        // review, finding I1. IUserSession and LoggerInterface are core
        // singletons the request has already built, so those stay injected.
        $context->registerService(\OCA\MoodleCollectivesSync\Listener\PageWrittenListener::class, function ($c) {
            return new \OCA\MoodleCollectivesSync\Listener\PageWrittenListener(
                $c,
                $c->get(\OCP\IUserSession::class),
                $c->get(\Psr\Log\LoggerInterface::class)
            );
        });
        $context->registerEventListener(
            \OCP\Files\Events\Node\NodeWrittenEvent::class,
            \OCA\MoodleCollectivesSync\Listener\PageWrittenListener::class
        );

        $context->registerService(\OCA\MoodleCollectivesSync\Service\MoodleClient::class, function ($c) {
            $config = $c->get(\OCP\IAppConfig::class);
            return new \OCA\MoodleCollectivesSync\Service\MoodleClient(
                $c->get(\OCP\Http\Client\IClientService::class),
                $c->get(\OCA\MoodleCollectivesSync\Service\Signature::class),
                $c->get(\Psr\Log\LoggerInterface::class),
                $config->getValueString(self::APP_ID, 'moodle_base_url', ''),
                $config->getValueString(self::APP_ID, 'moodle_ws_token', ''),
                $config->getValueString(self::APP_ID, 'shared_secret', ''),
                $config->getValueString(self::APP_ID, 'nextcloud_base_url', '')
            );
        });

        $context->registerService(\OCA\MoodleCollectivesSync\Service\ITeamService::class, function ($c) {
            $config = $c->get(\OCP\IAppConfig::class);
            return new \OCA\MoodleCollectivesSync\Service\TeamService(
                $c->get(\Psr\Log\LoggerInterface::class),
                // The bot is a REAL Nextcloud user and every mutating Circles call
                // acts as it. Circles records an inviter for each membership change
                // and a super session supplies none, so the bot's identity is a
                // hard requirement, not a convenience. See TeamService::createTeam().
                $config->getValueString(self::APP_ID, 'bot_uid', 'moodle-collectives-bot')
            );
        });

        $context->registerService(\OCA\MoodleCollectivesSync\Service\ICollectiveClient::class, function ($c) {
            $config = $c->get(\OCP\IAppConfig::class);
            return new \OCA\MoodleCollectivesSync\Service\CollectiveClient(
                $c->get(\OCP\Http\Client\IClientService::class),
                $c->get(\Psr\Log\LoggerInterface::class),
                $config->getValueString(self::APP_ID, 'nextcloud_base_url', 'http://localhost'),
                $config->getValueString(self::APP_ID, 'bot_uid', 'moodle-collectives-bot'),
                $config->getValueString(self::APP_ID, 'bot_app_password', '')
            );
        });

        $context->registerService(\OCA\MoodleCollectivesSync\Service\UserResolver::class, function ($c) {
            return new \OCA\MoodleCollectivesSync\Service\UserResolver(
                $c->get(\OCA\MoodleCollectivesSync\Db\UserMapMapper::class),
                $c->get(\OCP\IUserManager::class),
                $c->get(\Psr\Log\LoggerInterface::class),
                $c->get(\OCP\IAppConfig::class)->getValueBool(self::APP_ID, 'adopt_by_email', false)
            );
        });

        $context->registerService(\OCA\MoodleCollectivesSync\Service\TicketVerifier::class, function ($c) {
            $config = $c->get(\OCP\IAppConfig::class);
            return new \OCA\MoodleCollectivesSync\Service\TicketVerifier(
                $c->get(\OCA\MoodleCollectivesSync\Service\Signature::class),
                $c->get(\OCA\MoodleCollectivesSync\Db\DedupeMapper::class),
                $config->getValueString(self::APP_ID, 'shared_secret', ''),
                json_decode($config->getValueString(self::APP_ID, 'allowed_instances', '[]'), true) ?: [],
                fn() => time()
            );
        });

        $context->registerService(\OCA\MoodleCollectivesSync\Service\PrivateApiProbe::class, function ($c) {
            $config = $c->get(\OCP\IAppConfig::class);
            return new \OCA\MoodleCollectivesSync\Service\PrivateApiProbe(
                $c->get(\Psr\Log\LoggerInterface::class),
                $config->getValueString(self::APP_ID, 'bot_uid', 'moodle-collectives-bot')
            );
        });

        $context->registerService(\OCA\MoodleCollectivesSync\Service\TemplateSeeder::class, function ($c) {
            return new \OCA\MoodleCollectivesSync\Service\TemplateSeeder(
                $c->get(\OCA\MoodleCollectivesSync\Service\ICollectiveClient::class),
                $c->get(\Psr\Log\LoggerInterface::class),
                \dirname(__DIR__, 2) . '/seeds'
            );
        });

        foreach ([
            \OCA\MoodleCollectivesSync\Handler\EnsureCollectiveHandler::class,
            \OCA\MoodleCollectivesSync\Handler\ArchiveCollectiveHandler::class,
        ] as $handler) {
            $context->registerService($handler, function ($c) use ($handler) {
                $botUid = $c->get(\OCP\IAppConfig::class)
                    ->getValueString(self::APP_ID, 'bot_uid', 'moodle-collectives-bot');
                return match ($handler) {
                    \OCA\MoodleCollectivesSync\Handler\EnsureCollectiveHandler::class =>
                        new $handler(
                            $c->get(\OCA\MoodleCollectivesSync\Db\CollectiveMapMapper::class),
                            $c->get(\OCA\MoodleCollectivesSync\Service\UserResolver::class),
                            $c->get(\OCA\MoodleCollectivesSync\Service\ITeamService::class),
                            $c->get(\OCA\MoodleCollectivesSync\Service\ICollectiveClient::class),
                            $c->get(\OCA\MoodleCollectivesSync\Service\TemplateSeeder::class),
                            $c->get(\Psr\Log\LoggerInterface::class),
                            $botUid
                        ),
                    default =>
                        new $handler(
                            $c->get(\OCA\MoodleCollectivesSync\Db\CollectiveMapMapper::class),
                            $c->get(\OCA\MoodleCollectivesSync\Service\ICollectiveClient::class),
                            $c->get(\OCA\MoodleCollectivesSync\Service\ITeamService::class),
                            $botUid
                        ),
                };
            });
        }
    }

    public function boot(IBootContext $context): void {
    }
}
