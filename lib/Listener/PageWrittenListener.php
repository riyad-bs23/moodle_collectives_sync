<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Listener;

use OCA\MoodleCollectivesSync\Db\CollectiveMapMapper;
use OCA\MoodleCollectivesSync\Service\ContributionPusher;
use OCA\MoodleCollectivesSync\Service\ContributionRecorder;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Files\Events\Node\NodeWrittenEvent;
use OCP\Files\Node;
use OCP\IUserSession;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Records a contribution when a Collectives page is written.
 *
 * Collectives dispatches no page create/edit event (its lib/Events holds only
 * CollectivesLoadAdditionalScriptsEvent), so this listens to the core file
 * write instead — which means it runs on EVERY file write in Nextcloud.
 *
 * Two consequences shape the whole class:
 *
 * 1. THE NEGATIVE PATH MUST BE CHEAP. Nextcloud resolves a registered listener
 *    from the container when the event fires, so anything in this constructor is
 *    built on every single write. That is why ContributionRecorder and
 *    CollectiveMapMapper are pulled from the container inside handle(), after the
 *    cheap checks have already passed, rather than injected. It mattered less
 *    when the recorder was two mappers and an app-config read; Task 8 puts an
 *    HTTP client behind that same factory, and then every upload on the instance
 *    would pay for it. IUserSession and LoggerInterface stay injected: both are
 *    core singletons the request has already built, so resolving them costs a
 *    hash lookup.
 *
 * 2. THE PATH IS NOT EVIDENCE. An earlier version decided "is this a Collectives
 *    page?" purely from the node's path, so a user could `mkdir
 *    ~/.Collectives/"CS101 — Course Wiki"`, write a .md inside it, and forge a
 *    contribution carrying that activity's cmid — ticking their own Moodle
 *    completion without ever opening the wiki (Task 7 review, I3). Paths are
 *    user-controlled; mounts are not. The gate is now the node's MOUNT TYPE.
 *
 * @implements IEventListener<NodeWrittenEvent>
 */
class PageWrittenListener implements IEventListener {

    /**
     * OCA\Collectives\Mount\CollectiveMountPoint::getMountType() returns exactly
     * this, and core's own MountPoint (every home mount, which is where a
     * hand-made .Collectives folder lands) returns ''. getMountType() is PUBLIC
     * API — OCP\Files\Mount\IMountPoint::getMountType() — so the security gate
     * adds no private-API dependency.
     *
     * Pinned live against Nextcloud 33.0.7 + Collectives 4.4.2 by
     * tests/manual/prove-collectives-mount-discriminator.php, which asserts both
     * halves: a real page reports 'collective', and a hand-made folder at the
     * same path shape reports ''. Re-run it after any Nextcloud or Collectives
     * upgrade; if it ever stops discriminating, this class fails CLOSED (records
     * nothing) rather than open.
     */
    private const COLLECTIVES_MOUNT_TYPE = 'collective';

    public function __construct(
        private ContainerInterface $container,
        private IUserSession $userSession,
        private LoggerInterface $logger,
    ) {
    }

    public function handle(Event $event): void {
        if (!$event instanceof NodeWrittenEvent) {
            return;
        }
        $node = $event->getNode();

        // Cheapest first: a string suffix, no I/O. This is the check that returns
        // for essentially every write on the instance.
        if (!str_ends_with(strtolower($node->getName()), '.md')) {
            return;
        }

        // The security gate. In-memory — the mount point is already on the
        // FileInfo — and no database access.
        if (!$this->isOnCollectivesMount($node)) {
            return;
        }

        $user = $this->userSession->getUser();
        if ($user === null) {
            // A background job, or the bot's own template seeding. Neither is a
            // student's contribution.
            return;
        }

        $collectiveId = $this->collectiveIdFor($node);
        if ($collectiveId === null) {
            return;
        }

        // A post-write event. The save has ALREADY succeeded, so anything that
        // throws from here — a DB deadlock on insert, a mapper failure — would
        // turn a successful save into a 500 for the student. The queue is the
        // safety net for delivery; there is no safety net for a 500.
        try {
            $recorder = $this->container->get(ContributionRecorder::class);
            $inserted = $recorder->record($collectiveId, $this->pageIdFor($node), $user->getUID(), time());
        } catch (\Throwable $e) {
            $this->logger->warning(
                'moodle_collectives_sync: could not record a contribution for collective '
                . $collectiveId . ' — the page save itself was unaffected',
                ['exception' => $e]
            );
            return;
        }

        if ($inserted) {
            $this->drainImmediately();
        }
    }

    /**
     * Pushes the new row to Moodle now, so completion ticks within seconds rather
     * than waiting up to five minutes for OutboxDrain.
     *
     * Only after a row was actually INSERTED. A debounced write has nothing new to
     * deliver, and draining on every autosave would put an HTTP request behind
     * every keystroke-batch.
     *
     * Failures are swallowed on purpose. The queue is the safety net, and a slow
     * or unreachable Moodle must never make a student's page save appear to fail —
     * this runs inside a post-write event, so an exception here would 500 a save
     * that already succeeded. Also note the pusher (and therefore the HTTP client)
     * is resolved HERE, not in the constructor: that is the same reason the
     * recorder is, and Task 8 adding this client is exactly the cost finding I1
     * predicted.
     */
    private function drainImmediately(): void {
        try {
            $this->container->get(ContributionPusher::class)->drain();
        } catch (\Throwable $e) {
            $this->logger->info(
                'moodle_collectives_sync: immediate contribution delivery failed;'
                . ' the row stays queued for OutboxDrain',
                ['exception' => $e]
            );
        }
    }

    /**
     * Fails closed on any error: a write we cannot place on a Collectives mount
     * records nothing. Recording a forgery is strictly worse than missing a real
     * edit, because a missed edit is visible to the student (completion does not
     * tick) while a forged one is visible to nobody.
     */
    private function isOnCollectivesMount(Node $node): bool {
        try {
            return $node->getMountPoint()->getMountType() === self::COLLECTIVES_MOUNT_TYPE;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * The Collective's numeric id.
     *
     * Preferred source is the mount point itself: Collectives'
     * CollectiveMountPoint::getFolderId() returns the collective id directly
     * (verified as 8 for the dev fixture, matching moodlecoll_collective_map's
     * own collective_id). That is authoritative and needs no database read at
     * all. It is also PRIVATE API, so it is reached through method_exists()
     * rather than a type declaration and falls through on any failure — see
     * docs/specs/01-architecture/private-api-dependencies.md.
     *
     * The fallback resolves the collective by NAME, taken from the mount point's
     * own path rather than by regex over the node path. The mount root is
     * configurable (Collectives' UserFolderHelper::getUserFolderSetting(),
     * default ".Collectives"), so a regex hardcoding that name silently records
     * nothing on any site whose admin changed it. The mount point's last path
     * segment is the collective's name whatever the root is called.
     *
     * The name lookup can legitimately be ambiguous — `name` carries no unique
     * index and archived rows are kept — and returns null in that case rather
     * than guessing; see CollectiveMapMapper::findCollectiveIdByName().
     */
    private function collectiveIdFor(Node $node): ?int {
        $mount = $node->getMountPoint();

        if (method_exists($mount, 'getFolderId')) {
            try {
                $id = $mount->getFolderId();
                if (is_int($id) && $id > 0) {
                    return $id;
                }
            } catch (\Throwable) {
                // Fall through to the name lookup.
            }
        }

        $name = basename(rtrim($mount->getMountPoint(), '/'));
        if ($name === '' || $name === '.' || $name === '/') {
            return null;
        }

        try {
            /** @var CollectiveMapMapper $maps */
            $maps = $this->container->get(CollectiveMapMapper::class);
            return $maps->findCollectiveIdByName(rawurldecode($name));
        } catch (\Throwable $e) {
            $this->logger->warning(
                'moodle_collectives_sync: could not resolve the collective for a page write',
                ['exception' => $e]
            );
            return null;
        }
    }

    private function pageIdFor(Node $node): ?int {
        try {
            return $node->getId();
        } catch (\Throwable) {
            return null;
        }
    }
}
