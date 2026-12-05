<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Server;

use OCA\BimCde\Db\AuditEntryMapper;
use OCA\BimCde\Db\Member;
use OCA\BimCde\Db\MemberMapper;
use OCA\BimCde\Db\ProjectShareMapper;
use OCA\BimCde\Model\Role;
use OCA\BimCde\Service\ManagedGroups;
use OCA\BimCde\Service\MemberService;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * Etapa 1.9: conta ou grupo gerenciado excluído fora do app (`ProjectLifecycleListener`).
 */
class ProjectLifecycleTest extends TestCase {
	use CreatesProjects;

	private ?string $tmpUser = null;

	protected function tearDown(): void {
		$this->cleanupProjects();
		if ($this->tmpUser !== null) {
			Server::get(IUserManager::class)->get($this->tmpUser)?->delete();
		}
	}

	/** @return list<string> */
	private function actions(int $pid): array {
		return array_map(static fn ($e) => $e->getAction(), Server::get(AuditEntryMapper::class)->findByProject($pid, 100, 0));
	}

	public function testDeletingAnAccountEndsItsParticipations(): void {
		$p = $this->createProject();
		$this->tmpUser = 'bimcdet' . bin2hex(random_bytes(3));
		$user = Server::get(IUserManager::class)->createUser($this->tmpUser, bin2hex(random_bytes(16)) . 'Aa1!');
		self::assertNotFalse($user);
		$ms = Server::get(MemberService::class);
		$m = $ms->add($p->getId(), Member::PRINCIPAL_USER, $this->tmpUser, Role::Reader, null, 'test');
		self::assertContains($this->tmpUser, array_map(static fn ($u) => $u->getUID(), Server::get(IGroupManager::class)->get(ManagedGroups::readers($p->getId()))->searchUsers('')));

		self::assertTrue($user->delete());

		$ended = Server::get(MemberMapper::class)->find($m->getId());
		self::assertNotNull($ended->getEndedAt());
		self::assertSame('user_deleted', $ended->getEndReason());
		self::assertSame([], Server::get(MemberMapper::class)->findActiveByPrincipal(Member::PRINCIPAL_USER, $this->tmpUser));
		self::assertContains('member.ended', $this->actions($p->getId()));
		$this->tmpUser = null;
	}

	public function testDeletingAManagedGroupIsRepaired(): void {
		$p = $this->createProject();
		$pid = $p->getId();
		$gid = ManagedGroups::members($pid);
		$groups = Server::get(IGroupManager::class);
		self::assertTrue($groups->groupExists($gid));
		$sharesBefore = count(Server::get(ProjectShareMapper::class)->findByProject($pid));

		$groups->get($gid)->delete();

		self::assertTrue($groups->groupExists($gid), 'o grupo gerenciado foi recriado');
		self::assertContains('group.deleted_external', $this->actions($pid));
		$rows = Server::get(ProjectShareMapper::class)->findByProject($pid);
		self::assertSame($sharesBefore, count($rows));
		// o core apaga os shares do grupo ao excluí-lo; o reparo tem de tê-los recriado DEPOIS disso
		$sm = Server::get(\OCP\Share\IManager::class);
		foreach ($rows as $row) {
			self::assertNotNull($sm->getShareById('ocinternal:' . $row->getNcShareId()), 'share ' . $row->getKind() . ' existe de verdade');
		}
		$share = $sm->getShareById('ocinternal:' . array_values(array_filter($rows, static fn ($r) => $r->getKind() === 'root'))[0]->getNcShareId());
		self::assertSame($gid, $share->getSharedWith());
	}

	public function testDeletingAnExternalPrincipalGroupEndsItsParticipation(): void {
		$p = $this->createProject();
		$gid = 'bimcdetg' . bin2hex(random_bytes(3));
		$groups = Server::get(IGroupManager::class);
		$groups->createGroup($gid);
		$m = Server::get(MemberService::class)->add($p->getId(), Member::PRINCIPAL_GROUP, $gid, Role::Reader, null, 'test');

		$groups->get($gid)->delete();

		$ended = Server::get(MemberMapper::class)->find($m->getId());
		self::assertNotNull($ended->getEndedAt());
		self::assertSame('group_deleted', $ended->getEndReason());
		self::assertSame([], Server::get(MemberMapper::class)->findActiveByPrincipal(Member::PRINCIPAL_GROUP, $gid));
	}
}
