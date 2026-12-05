<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Unit\Service;

use OCA\BimCde\Db\Member;
use OCA\BimCde\Db\MemberMapper;
use OCA\BimCde\Exception\AccessDeniedException;
use OCA\BimCde\Model\Role;
use OCA\BimCde\Service\ProjectAccessService;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class ProjectAccessServiceTest extends TestCase {
	private MemberMapper&MockObject $mapper;
	private IGroupManager&MockObject $groups;
	private IUserManager&MockObject $users;
	private ProjectAccessService $svc;

	protected function setUp(): void {
		$this->mapper = $this->createMock(MemberMapper::class);
		$this->groups = $this->createMock(IGroupManager::class);
		$this->users = $this->createMock(IUserManager::class);
		$this->svc = new ProjectAccessService($this->mapper, $this->groups, $this->users);
	}

	private static function member(int $project, string $role, ?int $team = null, string $type = Member::PRINCIPAL_USER, string $id = 'ele1'): Member {
		$m = new Member();
		$m->setProjectId($project);
		$m->setRole($role);
		$m->setTeamId($team);
		$m->setPrincipalType($type);
		$m->setPrincipalId($id);
		return $m;
	}

	/** @param list<Member> $members */
	private function given(string $uid, array $groups, array $members, ?int $project = 1): void {
		$user = $this->createMock(IUser::class);
		$this->users->method('get')->with($uid)->willReturn($user);
		$this->groups->method('getUserGroupIds')->with($user)->willReturn($groups);
		$this->mapper->method('findActiveForUser')->with($uid, $groups, $project)->willReturn($members);
	}

	public function testRolesFromDirectAndGroupMemberships(): void {
		$this->given('ele1', ['eletrica'], [
			self::member(1, 'team_member', 3),
			self::member(1, 'lead', null, Member::PRINCIPAL_GROUP, 'eletrica'),
			self::member(1, 'team_member', 3, Member::PRINCIPAL_GROUP, 'eletrica'),
		]);
		$this->assertSame([Role::Lead, Role::TeamMember], $this->svc->getRoles('ele1', 1));
		$this->assertTrue($this->svc->isMember('ele1', 1));
	}

	public function testGroupIdsAreCastToString(): void {
		// grupos com id numérico chegam como int do array
		$user = $this->createMock(IUser::class);
		$this->users->method('get')->willReturn($user);
		$this->groups->method('getUserGroupIds')->willReturn([123, 'abc']);
		$this->mapper->expects($this->once())->method('findActiveForUser')
			->with('u', ['123', 'abc'], 1)->willReturn([]);
		$this->assertFalse($this->svc->isMember('u', 1));
	}

	public function testUnknownUserHasNoGroups(): void {
		$this->users->method('get')->willReturn(null);
		$this->groups->expects($this->never())->method('getUserGroupIds');
		$this->mapper->method('findActiveForUser')->with('fantasma', [], 1)->willReturn([]);
		$this->assertSame([], $this->svc->getRoles('fantasma', 1));
	}

	public function testUnknownRoleGrantsNothing(): void {
		$this->given('x', [], [self::member(1, 'superuser')]);
		$this->assertSame([], $this->svc->getRoles('x', 1));
		$this->assertFalse($this->svc->isMember('x', 1));
		$this->expectException(AccessDeniedException::class);
		$this->svc->assertMember('x', 1);
	}

	public function testAssertMemberPasses(): void {
		$this->given('leitor1', [], [self::member(1, 'reader')]);
		$this->svc->assertMember('leitor1', 1);
		$this->addToAssertionCount(1);
	}

	public function testAssertRole(): void {
		$this->given('ele_lider', [], [self::member(1, 'team_lead', 3)]);
		$this->svc->assertRole('ele_lider', 1, Role::Admin, Role::TeamLead);
		$this->addToAssertionCount(1);
		$this->expectException(AccessDeniedException::class);
		$this->svc->assertRole('ele_lider', 1, Role::Admin, Role::Lead);
	}

	public function testAssertRoleForNonMember(): void {
		$this->given('externo1', [], []);
		$this->expectException(AccessDeniedException::class);
		$this->svc->assertRole('externo1', 1, Role::Reader);
	}

	public function testTeamsOf(): void {
		$this->given('u', [], [
			self::member(1, 'team_member', 3),
			self::member(1, 'team_lead', 4),
			self::member(1, 'team_member', 4),
			self::member(1, 'lead', 9), // lead não é papel de equipe
			self::member(1, 'team_member', null), // inconsistente: ignorado
		]);
		$this->assertSame([3, 4], $this->svc->teamsOf('u', 1));
		$this->assertSame([4], $this->svc->teamsOf('u', 1, Role::TeamLead));
		$this->assertSame([3, 4], $this->svc->teamsOf('u', 1, Role::TeamMember));
	}

	public function testSubjectsOf(): void {
		$this->given('u', [], [self::member(1, 'team_member', 3)]);
		$this->assertSame(['role:team_member', 'team:3', 'role:team_member@team:3'], $this->svc->subjectsOf('u', 1));
	}

	public function testCacheAndClear(): void {
		$user = $this->createMock(IUser::class);
		$this->users->method('get')->willReturn($user);
		$this->groups->method('getUserGroupIds')->willReturn([]);
		$this->mapper->expects($this->exactly(2))->method('findActiveForUser')
			->willReturn([self::member(1, 'reader')]);
		$this->svc->getRoles('u', 1);
		$this->svc->isMember('u', 1);
		$this->svc->teamsOf('u', 1);
		$this->svc->clearCache();
		$this->svc->getRoles('u', 1);
	}

	public function testProjectIdsOf(): void {
		$this->given('u', ['g'], [
			self::member(1, 'reader'),
			self::member(2, 'team_member', 5),
			self::member(2, 'lead'),
			self::member(7, 'bogus'),
		], null);
		$this->assertSame([1, 2], $this->svc->projectIdsOf('u'));
	}
}
