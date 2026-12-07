<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Server\Service;

use OCA\BimCde\Db\AuditEntryMapper;
use OCA\BimCde\Db\Member;
use OCA\BimCde\Db\MemberMapper;
use OCA\BimCde\Db\Project;
use OCA\BimCde\Db\ProjectMapper;
use OCA\BimCde\Model\Role;
use OCA\BimCde\Service\AuditService;
use OCA\BimCde\Service\ProjectAccessService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * Etapa 1.2: serviços resolvidos pelo container do NC, com usuário e grupo reais.
 * Cria um usuário e um grupo temporários (nunca toca na conta de serviço) e apaga tudo no fim.
 */
class AccessServicesTest extends TestCase {
	private IDBConnection $db;
	private ?IUser $user = null;
	private string $gid = '';
	private ?Project $project = null;

	protected function setUp(): void {
		$this->db = Server::get(IDBConnection::class);
		$suffix = bin2hex(random_bytes(4));
		$this->user = Server::get(IUserManager::class)->createUser('bimcdet' . $suffix, bin2hex(random_bytes(24)) . 'Aa1!');
		self::assertNotFalse($this->user);
		$this->gid = 'bimcde-test-' . $suffix;
		$group = Server::get(IGroupManager::class)->createGroup($this->gid);
		self::assertNotNull($group);
		$group->addUser($this->user);

		$p = new Project();
		$p->setCode('T' . strtoupper($suffix));
		$p->setName('Obra de teste');
		$p->setOwnerUid('cde');
		$p->setCreatedAt(time());
		$p->setCreatedBy('gestor1');
		$this->project = Server::get(ProjectMapper::class)->insert($p);
	}

	protected function tearDown(): void {
		if ($this->project !== null) {
			$id = $this->project->getId();
			foreach (['bimcde_members' => 'project_id', 'bimcde_audit' => 'project_id', 'bimcde_audit_head' => 'chain_id', 'bimcde_projects' => 'id'] as $table => $col) {
				$qb = $this->db->getQueryBuilder();
				$qb->delete($table)->where($qb->expr()->eq($col, $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
			}
		}
		Server::get(IGroupManager::class)->get($this->gid)?->delete();
		$this->user?->delete();
	}

	private function addMember(string $type, string $principal, Role $role, ?int $team = null): void {
		$m = new Member();
		$m->setProjectId($this->project->getId());
		$m->setPrincipalType($type);
		$m->setPrincipalId($principal);
		$m->setRole($role->value);
		$m->setTeamId($team);
		$m->setAddedAt(time());
		$m->setAddedBy('gestor1');
		Server::get(MemberMapper::class)->insert($m);
	}

	public function testRolesThroughRealGroup(): void {
		$uid = $this->user->getUID();
		$pid = $this->project->getId();
		$svc = Server::get(ProjectAccessService::class);
		self::assertFalse($svc->isMember($uid, $pid));

		$this->addMember(Member::PRINCIPAL_GROUP, $this->gid, Role::TeamMember, 3);
		$this->addMember(Member::PRINCIPAL_USER, $uid, Role::Lead);
		$svc->clearCache();

		self::assertSame([Role::Lead, Role::TeamMember], $svc->getRoles($uid, $pid));
		self::assertSame([3], $svc->teamsOf($uid, $pid));
		self::assertContains($pid, $svc->projectIdsOf($uid));
		$svc->assertRole($uid, $pid, Role::Lead);
	}

	public function testAuditServiceWritesThroughContainer(): void {
		$e = Server::get(AuditService::class)->log($this->project->getId(), 'gestor1', 'test.event', 'project', (string)$this->project->getId(), ['k' => 'v']);
		self::assertGreaterThan(0, $e->getId());
		$rows = Server::get(AuditEntryMapper::class)->findByProject($this->project->getId());
		self::assertCount(1, $rows);
		self::assertSame(['k' => 'v'], $rows[0]->getData());
		self::assertGreaterThan(time() - 60, $rows[0]->getCreatedAt());
	}
}
