<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Unit\Service;

use OCA\BimCde\Db\Member;
use OCA\BimCde\Db\MemberMapper;
use OCA\BimCde\Db\Project;
use OCA\BimCde\Db\ProjectMapper;
use OCA\BimCde\Db\TeamMapper;
use OCA\BimCde\Event\EventBus;
use OCA\BimCde\Exception\ProjectException;
use OCA\BimCde\Service\AuditService;
use OCA\BimCde\Service\GroupSyncService;
use OCA\BimCde\Service\MemberService;
use OCA\BimCde\Service\ProjectAccessService;
use OCA\BimCde\Service\ProjectService;
use OCA\BimCde\Service\ServiceAccount;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Travas de `MemberService::end`: motivo obrigatório e último administrador da obra.
 */
final class MemberServiceTest extends TestCase {
	private MemberMapper&MockObject $mapper;
	private IUserManager&MockObject $users;
	private IGroupManager&MockObject $groups;
	private MemberService $svc;
	/** @var array<int, Member> */
	private array $rows = [];

	protected function setUp(): void {
		$this->mapper = $this->createMock(MemberMapper::class);
		$this->users = $this->createMock(IUserManager::class);
		$this->groups = $this->createMock(IGroupManager::class);
		$service = $this->createMock(ServiceAccount::class);
		$service->method('uid')->willReturn('cde');
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnArgument(0);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(1000);
		$project = new Project();
		$project->setCode('OBR1');
		$projectRows = $this->createMock(ProjectMapper::class);
		$projectRows->method('find')->willReturn($project);

		$this->mapper->method('find')->willReturnCallback(fn (int $id) => $this->rows[$id]);
		$this->mapper->method('findActiveByProject')->willReturnCallback(
			fn (int $pid) => array_values(array_filter($this->rows, static fn (Member $m) => $m->getProjectId() === $pid && $m->getEndedAt() === null)),
		);
		$this->mapper->method('update')->willReturnArgument(0);

		$this->svc = new MemberService(
			$this->mapper,
			$this->createMock(TeamMapper::class),
			$this->createMock(ProjectService::class),
			$this->createMock(GroupSyncService::class),
			$this->createMock(ProjectAccessService::class),
			$service,
			$this->createMock(AuditService::class),
			$this->createMock(EventBus::class),
			$projectRows,
			$this->users,
			$this->groups,
			$time,
			$l,
		);
	}

	private function row(int $id, string $role, string $principal = 'u1', string $type = Member::PRINCIPAL_USER): Member {
		$m = new Member();
		$m->setId($id);
		$m->setProjectId(7);
		$m->setRole($role);
		$m->setPrincipalType($type);
		$m->setPrincipalId($principal);
		$this->rows[$id] = $m;
		return $m;
	}

	private function user(string $uid, bool $enabled = true): IUser&MockObject {
		$u = $this->createMock(IUser::class);
		$u->method('getUID')->willReturn($uid);
		$u->method('isEnabled')->willReturn($enabled);
		return $u;
	}

	/** @param array<string, IUser> $map */
	private function givenUsers(array $map): void {
		$this->users->method('get')->willReturnCallback(static fn (string $uid) => $map[$uid] ?? null);
	}

	private function assertFails(int $code, callable $fn): void {
		try {
			$fn();
			self::fail('esperava ProjectException');
		} catch (ProjectException $e) {
			self::assertSame($code, $e->getCode(), $e->getMessage());
		}
	}

	public function testReasonIsRequired(): void {
		$this->row(1, 'reader');
		$this->assertFails(ProjectException::INVALID, fn () => $this->svc->end(1, 'gestor1', null));
		$this->assertFails(ProjectException::INVALID, fn () => $this->svc->end(1, 'gestor1', '   '));
		self::assertNull($this->rows[1]->getEndedAt(), 'nada encerrado');
		self::assertSame('fim do contrato', $this->svc->end(1, 'gestor1', ' fim do contrato ')->getEndReason());
	}

	public function testLastAdminCannotBeEnded(): void {
		$this->row(1, 'admin', 'gestor1');
		$this->row(2, 'lead', 'coord1');
		$this->givenUsers(['gestor1' => $this->user('gestor1'), 'coord1' => $this->user('coord1')]);
		$this->assertFails(ProjectException::CONFLICT, fn () => $this->svc->end(1, 'gestor1', 'saiu'));
		self::assertNull($this->rows[1]->getEndedAt());
	}

	public function testDisabledOrMissingAdminsDoNotCount(): void {
		$this->row(1, 'admin', 'gestor1');
		$this->row(2, 'admin', 'desativado');
		$this->row(3, 'admin', 'excluido');
		$this->row(4, 'admin', 'grupo-vazio', Member::PRINCIPAL_GROUP);
		$empty = $this->createMock(IGroup::class);
		$empty->method('getUsers')->willReturn([$this->user('desativado', false), $this->user('cde')]);
		$this->groups->method('get')->willReturnMap([['grupo-vazio', $empty]]);
		$this->givenUsers(['gestor1' => $this->user('gestor1'), 'desativado' => $this->user('desativado', false)]);
		$this->assertFails(ProjectException::CONFLICT, fn () => $this->svc->end(1, 'gestor1', 'saiu'));
	}

	public function testAnotherAdminAllowsEnding(): void {
		$this->row(1, 'admin', 'gestor1');
		$this->row(2, 'admin', 'gestores', Member::PRINCIPAL_GROUP);
		$group = $this->createMock(IGroup::class);
		$group->method('getUsers')->willReturn([$this->user('gestor2')]);
		$this->groups->method('get')->willReturnMap([['gestores', $group]]);
		$this->givenUsers(['gestor1' => $this->user('gestor1')]);
		self::assertNotNull($this->svc->end(1, 'gestor1', 'troca de gestor')->getEndedAt());
	}

	public function testSystemEndingSkipsBothLocks(): void {
		$this->row(1, 'admin', 'gestor1');
		$m = $this->svc->end(1, 'cde', 'user_deleted', true);
		self::assertNotNull($m->getEndedAt());
		$this->row(2, 'reader');
		self::assertNull($this->svc->end(2, 'cde', null, true)->getEndReason());
	}

	public function testAlreadyEndedIsConflictBeforeReason(): void {
		$this->row(1, 'reader')->setEndedAt(10);
		$this->assertFails(ProjectException::CONFLICT, fn () => $this->svc->end(1, 'gestor1', null));
	}
}
