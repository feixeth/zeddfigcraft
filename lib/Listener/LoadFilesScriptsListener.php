<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 ZEDD
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ZeddFigCraft\Listener;

use OCA\Files\Event\LoadAdditionalScriptsEvent;
use OCA\ZeddFigCraft\AppInfo\Application;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IUserSession;
use OCP\Util;

/**
 * Adds "Open in Mockups" (the default action of .figcraft files) to the Files app.
 *
 * @template-implements IEventListener<Event>
 */
class LoadFilesScriptsListener implements IEventListener {
	public function __construct(
		private readonly IUserSession $userSession,
	) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof LoadAdditionalScriptsEvent) {
			return;
		}
		// Also dispatched on public share pages: opening from a public link is not part of level 1.
		if ($this->userSession->getUser() === null) {
			return;
		}
		// An init script: the Files app collects its actions before it starts.
		Util::addInitScript(Application::APP_ID, Application::APP_ID . '-files');
	}
}
