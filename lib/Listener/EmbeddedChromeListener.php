<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Listener;

use OCA\MoodleCollectivesSync\AppInfo\Application;
use OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\ISession;
use OCP\Util;

/**
 * Injects `embedded.css` on every page render for a session the /launch
 * controller flagged as embedded -- additive only. Nothing here edits
 * Collectives or core templates; the stylesheet just hides chrome via CSS.
 *
 * Detection is a session flag set by /launch, deliberately NOT the Referer
 * header or Sec-Fetch-Dest: both describe the request that fetched the page,
 * not the session, and both are attacker-influenceable (an attacker's own
 * top-level navigation can carry any Referer or fetch metadata it likes) --
 * neither proves this session was actually established via a verified ticket.
 *
 * @implements IEventListener<BeforeTemplateRenderedEvent>
 */
class EmbeddedChromeListener implements IEventListener {

    public function __construct(private ISession $session) {
    }

    public function handle(Event $event): void {
        if (!$event instanceof BeforeTemplateRenderedEvent) {
            return;
        }
        // Only sessions created by /launch are embedded. A user who logs into
        // Nextcloud directly (no flag ever set) must keep the full interface.
        if ($this->session->get(Application::APP_ID . '.embedded') !== true) {
            return;
        }
        // Only inject on Collectives views. Standard Nextcloud apps (Dashboard,
        // Files, Settings) must always retain their full header and user menus.
        if ($event->getResponse()->getApp() !== 'collectives') {
            return;
        }
        Util::addStyle(Application::APP_ID, 'embedded');
        Util::addScript(Application::APP_ID, 'embedded');
    }
}
