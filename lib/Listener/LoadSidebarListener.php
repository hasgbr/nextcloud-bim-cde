<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Listener;

use OCA\BimCde\AppInfo\Application;
use OCA\Files\Event\LoadSidebar;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Util;

/**
 * Carrega o script que registra a aba "CDE" na barra lateral do Files (mesmo padrão do
 * `files_versions` no Nextcloud 35: `LoadSidebar` + script de inicialização).
 *
 * @template-implements IEventListener<LoadSidebar>
 */
class LoadSidebarListener implements IEventListener {
	public function handle(Event $event): void {
		if (!($event instanceof LoadSidebar)) {
			return;
		}
		Util::addInitScript(Application::APP_ID, 'bimcde-files');
	}
}
