<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Server;

use OCA\BimCde\Db\AuditEntryMapper;
use OCA\BimCde\Service\SensitiveProjectService;
use OCA\BimCde\Service\ServiceAccount;
use OCA\BimCde\Service\StructureBuilder;
use OCP\Constants;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Events\BeforeDirectFileDownloadEvent;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Server;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;
use PHPUnit\Framework\TestCase;

/**
 * Etapa 1.9, ISO-16: obra sensível recusa link público dentro da pasta da obra.
 */
class SensitiveProjectTest extends TestCase {
	use CreatesProjects;

	/** @var list<IShare> */
	private array $links = [];

	protected function tearDown(): void {
		foreach ($this->links as $s) {
			try {
				Server::get(IShareManager::class)->deleteShare($s);
			} catch (\Throwable) {
			}
		}
		$this->cleanupProjects();
	}

	private function link(\OCP\Files\Node $node): IShare {
		$mgr = Server::get(IShareManager::class);
		$share = $mgr->newShare();
		$share->setNode($node)
			->setShareType(IShare::TYPE_LINK)
			->setPermissions(Constants::PERMISSION_READ)
			->setSharedBy(Server::get(ServiceAccount::class)->uid())
			->setShareOwner(Server::get(ServiceAccount::class)->uid());
		$share = $mgr->createShare($share);
		$this->links[] = $share;
		return $share;
	}

	public function testDirectDownloadLinkIsRefusedInsideASensitiveProject(): void {
		$p = $this->createProject();
		$other = $this->createProject();
		$svc = Server::get(SensitiveProjectService::class);
		$svc->setSensitive($p, true, 'test');
		$sessions = Server::get(IUserSession::class);
		$users = Server::get(IUserManager::class);
		$sessions->setUser($users->get(Server::get(ServiceAccount::class)->uid()));
		try {
			$inside = new BeforeDirectFileDownloadEvent('CDE/' . $p->getCode() . '/Obra');
			Server::get(IEventDispatcher::class)->dispatchTyped($inside);
			self::assertFalse($inside->isSuccessful());
			self::assertNotEmpty($inside->getErrorMessage());

			$outside = new BeforeDirectFileDownloadEvent('CDE/' . $other->getCode() . '/Obra');
			Server::get(IEventDispatcher::class)->dispatchTyped($outside);
			self::assertTrue($outside->isSuccessful());
		} finally {
			$sessions->setUser(null);
		}
	}

	public function testPublicLinkIsRefusedInsideASensitiveProject(): void {
		$p = $this->createProject();
		$svc = Server::get(SensitiveProjectService::class);
		$other = $this->createProject();
		$builder = Server::get(StructureBuilder::class);

		// sem o modo sensível, o link é criado
		$ok = $this->link($builder->projectRoot($p)->get('Obra'));
		Server::get(IShareManager::class)->deleteShare($ok);
		$this->links = [];

		$svc->setSensitive($p, true, 'test');
		foreach (['Obra', 'Obra/01_COMPARTILHADO'] as $path) {
			try {
				$this->link($builder->projectRoot($p)->get($path));
				self::fail('o link deveria ser recusado em ' . $path);
			} catch (\Exception $e) {
				self::assertStringContainsString('sensitive', $e->getMessage());
			}
		}
		self::assertSame([], $this->links);
		$actions = array_map(static fn ($e) => $e->getAction(), Server::get(AuditEntryMapper::class)->findByProject($p->getId(), 100, 0));
		self::assertContains('project.sensitive_enabled', $actions);
		self::assertContains('share.blocked_sensitive', $actions);

		// outra obra, não sensível, continua podendo
		self::assertNotNull($this->link($builder->projectRoot($other)->get('Obra')));

		// desligando, volta a poder
		$svc->setSensitive($p, false, 'test');
		self::assertNotNull($this->link($builder->projectRoot($p)->get('Obra')));
	}
}
