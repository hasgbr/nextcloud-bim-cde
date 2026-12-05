<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Server\Db;

use LogicException;
use OCA\BimCde\Db\AclRule;
use OCA\BimCde\Db\AclRuleMapper;
use OCA\BimCde\Db\AuditEntry;
use OCA\BimCde\Db\AuditEntryMapper;
use OCA\BimCde\Db\Member;
use OCA\BimCde\Db\MemberMapper;
use OCA\BimCde\Db\Project;
use OCA\BimCde\Db\ProjectMapper;
use OCA\BimCde\Db\ProjectShare;
use OCA\BimCde\Db\ProjectShareMapper;
use OCA\BimCde\Db\Team;
use OCA\BimCde\Db\TeamMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\Exception as DbException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * Etapa 1.1: schema e mappers contra o banco real (suíte "server").
 * Cada teste cria obras com código aleatório e apaga tudo o que criou no tearDown.
 */
class MappersTest extends TestCase {
	private const TABLES = ['bimcde_projects', 'bimcde_teams', 'bimcde_members', 'bimcde_shares', 'bimcde_acl_rules', 'bimcde_audit'];

	private IDBConnection $db;
	private ProjectMapper $projects;
	/** @var list<int> */
	private array $created = [];

	protected function setUp(): void {
		$this->db = Server::get(IDBConnection::class);
		$this->projects = Server::get(ProjectMapper::class);
	}

	protected function tearDown(): void {
		foreach ($this->created as $id) {
			foreach (self::TABLES as $table) {
				$qb = $this->db->getQueryBuilder();
				$col = $table === 'bimcde_projects' ? 'id' : 'project_id';
				$qb->delete($table)->where($qb->expr()->eq($col, $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
			}
		}
	}

	private function newProject(array $template = ['root' => 'Obra']): Project {
		$p = new Project();
		$p->setCode('T' . strtoupper(bin2hex(random_bytes(4))));
		$p->setName('Obra de teste');
		$p->setOwnerUid('cde');
		$p->setTemplate($template);
		$p->setCreatedAt(time());
		$p->setCreatedBy('gestor1');
		$p = $this->projects->insert($p);
		$this->created[] = $p->getId();
		return $p;
	}

	public function testAllTablesExistWithShortNames(): void {
		foreach (self::TABLES as $t) {
			self::assertTrue($this->db->tableExists($t), "tabela $t ausente");
			self::assertLessThanOrEqual(27, strlen($t), "nome de tabela longo demais: $t");
		}
	}

	public function testProjectRoundTripWithDefaultsAndJson(): void {
		$p = $this->newProject(['root' => 'Obra', 'teams' => [['code' => 'ELE', 'name' => 'Elétrica']]]);
		$found = $this->projects->find($p->getId());
		self::assertSame($p->getCode(), $found->getCode());
		self::assertSame(Project::STATUS_ACTIVE, $found->getStatus());
		self::assertSame(Project::MODE_ISO, $found->getMode());
		self::assertSame('Elétrica', $found->getTemplate()['teams'][0]['name']);
		self::assertNull($found->getSettings());
		self::assertSame($p->getId(), $this->projects->findByCode($p->getCode())->getId());
		self::assertSame([$p->getId()], array_map(fn (Project $x) => $x->getId(), $this->projects->findByIds([$p->getId(), -1])));
		self::assertSame([], $this->projects->findByIds([]));

		$found->setStatus(Project::STATUS_CLOSED);
		$found->setSettings(['sensitive' => true]);
		$this->projects->update($found);
		$again = $this->projects->find($p->getId());
		self::assertSame(Project::STATUS_CLOSED, $again->getStatus());
		self::assertSame(['sensitive' => true], $again->getSettings());
		self::assertArrayHasKey('code', $again->jsonSerialize());
	}

	public function testProjectCodeIsUnique(): void {
		$p = $this->newProject();
		$dup = new Project();
		$dup->setCode($p->getCode());
		$dup->setName('dup');
		$dup->setOwnerUid('cde');
		$dup->setCreatedAt(time());
		$dup->setCreatedBy('gestor1');
		try {
			$this->projects->insert($dup);
			self::fail('código duplicado aceito');
		} catch (DbException $e) {
			self::assertSame(DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION, $e->getReason());
		}
	}

	public function testMissingProjectThrows(): void {
		$this->expectException(DoesNotExistException::class);
		$this->projects->findByCode('NAO-EXISTE-' . bin2hex(random_bytes(3)));
	}

	public function testTeamsByProjectAndCodeAndDelete(): void {
		$p = $this->newProject();
		$teams = Server::get(TeamMapper::class);
		foreach (['ARQ', 'ELE'] as $code) {
			$t = new Team();
			$t->setProjectId($p->getId());
			$t->setCode($code);
			$t->setName($code);
			$t->setGroupId('bimcde-' . $p->getId() . '-eq-' . $code);
			$teams->insert($t);
		}
		self::assertSame('bimcde-' . $p->getId() . '-eq-ELE', $teams->findByProjectAndCode($p->getId(), 'ELE')->getGroupId());
		self::assertCount(2, $teams->findByProject($p->getId()));
		self::assertSame(2, $teams->deleteByProject($p->getId()));
		self::assertSame([], $teams->findByProject($p->getId()));
	}

	public function testActiveMembershipsForUserAndGroups(): void {
		$p = $this->newProject();
		$other = $this->newProject();
		$members = Server::get(MemberMapper::class);
		$add = function (int $pid, string $type, string $id, string $role, ?int $endedAt = null) use ($members): Member {
			$m = new Member();
			$m->setProjectId($pid);
			$m->setPrincipalType($type);
			$m->setPrincipalId($id);
			$m->setRole($role);
			$m->setAddedAt(time());
			$m->setAddedBy('gestor1');
			$m->setEndedAt($endedAt);
			return $members->insert($m);
		};
		$add($p->getId(), Member::PRINCIPAL_USER, 'ele1', 'team_member');
		$add($p->getId(), Member::PRINCIPAL_GROUP, 'grupo-x', 'reader');
		$add($p->getId(), Member::PRINCIPAL_USER, 'ele1', 'lead', time()); // encerrada
		$add($other->getId(), Member::PRINCIPAL_USER, 'ele1', 'reader');

		$roles = fn (array $ms) => array_map(fn (Member $m) => $m->getRole(), $ms);
		self::assertSame(['team_member'], $roles($members->findActiveForUser('ele1', [], $p->getId())));
		self::assertSame(['team_member', 'reader'], $roles($members->findActiveForUser('ele1', ['grupo-x'], $p->getId())));
		self::assertCount(3, $members->findActiveForUser('ele1', ['grupo-x']));
		self::assertSame([], $members->findActiveForUser('externo1', [], $p->getId()));
		self::assertCount(2, $members->findActiveByProject($p->getId()));
		self::assertCount(3, $members->findByProject($p->getId()));
	}

	public function testSharesAndAclRules(): void {
		$p = $this->newProject();
		$shares = Server::get(ProjectShareMapper::class);
		$s = new ProjectShare();
		$s->setProjectId($p->getId());
		$s->setKind(ProjectShare::KIND_ROOT);
		$s->setNcShareId(987654321);
		$s->setGroupId('bimcde-' . $p->getId() . '-membros');
		$s->setPermissions(1);
		$shares->insert($s);
		self::assertCount(1, $shares->findByNcShareId(987654321));

		$rules = Server::get(AclRuleMapper::class);
		$r = new AclRule();
		$r->setProjectId($p->getId());
		$r->setRole('team_member');
		$r->setPath(null); // raiz
		$r->setPermissions(1);
		$r->setCreatedAt(time());
		$r->setCreatedBy('gestor1');
		$rules->insert($r);
		$got = $rules->findByProject($p->getId());
		self::assertCount(1, $got);
		self::assertNull($got[0]->getPath());
	}

	public function testAuditIsInsertOnly(): void {
		$p = $this->newProject();
		$audit = Server::get(AuditEntryMapper::class);
		foreach (['project.created', 'member.added'] as $i => $action) {
			$e = new AuditEntry();
			$e->setProjectId($p->getId());
			$e->setActorUid('gestor1');
			$e->setAction($action);
			$e->setData(['n' => $i]);
			$e->setCreatedAt(1_800_000_000 + $i);
			$audit->insert($e);
		}
		$list = $audit->findByProject($p->getId());
		self::assertSame(['member.added', 'project.created'], array_map(fn (AuditEntry $e) => $e->getAction(), $list));
		self::assertSame(['n' => 1], $list[0]->getData());
		self::assertSame(2, $audit->countByProject($p->getId()));
		self::assertCount(1, $audit->findByProject($p->getId(), 1, 1));

		foreach (['update', 'delete', 'insertOrUpdate'] as $method) {
			try {
				$audit->$method($list[0]);
				self::fail("$method permitido na auditoria");
			} catch (LogicException) {
				self::addToAssertionCount(1);
			}
		}
	}
}
