<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Server\Db;

use LogicException;
use OCA\BimCde\Db\Container;
use OCA\BimCde\Db\ContainerMapper;
use OCA\BimCde\Db\ContainerRevision;
use OCA\BimCde\Db\ContainerRevisionMapper;
use OCA\BimCde\Exception\ProjectException;
use OCA\BimCde\Model\ContainerState;
use OCA\BimCde\Model\RevisionState;
use OCA\BimCde\Service\SuitabilityService;
use OCA\BimCde\Workflow\RevisionCalculator;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\Exception as DbException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * Etapa 5.1: tabelas dos contêineres contra o banco real. Usa um `project_id` fictício muito alto (não há
 * chaves estrangeiras) e limpa tudo no fim.
 */
class ContainerMappersTest extends TestCase {
	private const PROJECT = 987654322;

	private IDBConnection $db;

	protected function setUp(): void {
		$this->db = Server::get(IDBConnection::class);
		$this->clean();
	}

	protected function tearDown(): void {
		$this->clean();
	}

	private function clean(): void {
		foreach (['bimcde_container_revisions' => 'container_id', 'bimcde_containers' => 'project_id', 'bimcde_suitability_codes' => 'project_id'] as $table => $col) {
			$qb = $this->db->getQueryBuilder();
			if ($col === 'container_id') {
				$ids = $this->db->getQueryBuilder();
				$ids->select('id')->from('bimcde_containers')->where($ids->expr()->eq('project_id', $ids->createNamedParameter(self::PROJECT, IQueryBuilder::PARAM_INT)));
				$qb->delete($table)->where($qb->expr()->in($col, $qb->createFunction($ids->getSQL())))->setParameters($ids->getParameters(), $ids->getParameterTypes())->executeStatement();
			} else {
				$qb->delete($table)->where($qb->expr()->eq($col, $qb->createNamedParameter(self::PROJECT, IQueryBuilder::PARAM_INT)))->executeStatement();
			}
		}
	}

	private function container(string $id = 'OBR1-ARQ-ZZ-ZZ-M3-A-0001'): Container {
		$c = new Container();
		$c->setProjectId(self::PROJECT);
		$c->setTeamId(3);
		$c->setContainerId($id);
		$c->setCreatedAt(1000);
		$c->setCreatedBy('arq1');
		$c->setUpdatedAt(1000);
		$c->setUpdatedBy('arq1');
		return Server::get(ContainerMapper::class)->insert($c);
	}

	public function testContainerStartsInWipWithNeutralZeros(): void {
		$c = Server::get(ContainerMapper::class)->find($this->container()->getId());
		$this->assertSame('wip', $c->getState());
		$this->assertSame([0, 0, 0, 0], [$c->getSharedRev(), $c->getPublishedRev(), $c->getWipVersion(), $c->getArchivedRev()]);
		$this->assertNull($c->getSuitabilityCode());
		$this->assertNull($c->getFileidShared());
	}

	public function testTheContainerIdIsUniquePerProject(): void {
		$this->container();
		$this->expectException(DbException::class);
		$this->container();
	}

	public function testFindByProjectFiltersByTeamAndFindsByContainerId(): void {
		$this->container('A-1');
		$mapper = Server::get(ContainerMapper::class);
		$this->assertCount(1, $mapper->findByProject(self::PROJECT));
		$this->assertCount(1, $mapper->findByProject(self::PROJECT, 3));
		$this->assertCount(0, $mapper->findByProject(self::PROJECT, 4));
		$this->assertSame('A-1', $mapper->findByContainerId(self::PROJECT, 'A-1')->getContainerId());
		$this->expectException(DoesNotExistException::class);
		$mapper->findByContainerId(self::PROJECT, 'inexistente');
	}

	public function testTheCalculatorResultSurvivesAWriteAndARead(): void {
		$calc = new RevisionCalculator();
		$s = $calc->newWipVersion($calc->share(new RevisionState()));
		$c = $this->container();
		$c->setState($s->state->value);
		$c->setSharedRev($s->sharedRev);
		$c->setWipVersion($s->wipVersion);
		$mapper = Server::get(ContainerMapper::class);
		$mapper->update($c);
		$back = $mapper->find($c->getId());
		$this->assertSame(ContainerState::Wip, ContainerState::from($back->getState()));
		$this->assertSame([1, 0, 1], [$back->getSharedRev(), $back->getPublishedRev(), $back->getWipVersion()]);
	}

	public function testRevisionsAreInsertOnly(): void {
		$c = $this->container();
		$mapper = Server::get(ContainerRevisionMapper::class);
		$r = new ContainerRevision();
		$r->setContainerId($c->getId());
		$r->setState('shared');
		$r->setRevNumber(1);
		$r->setVersionNumber(0);
		$r->setActorUid('ele_lider');
		$r->setDecidedAt(2000);
		$r->setDecision('approved');
		$r->setSha256(str_repeat('a', 64));
		$r->setChecklistResult(['naming' => 'ok']);
		$r = $mapper->insert($r);
		$list = $mapper->findByContainer($c->getId());
		$this->assertCount(1, $list);
		$this->assertSame(['naming' => 'ok'], $list[0]->getChecklistResult());
		foreach (['update', 'delete', 'insertOrUpdate'] as $op) {
			try {
				$mapper->$op($r);
				$this->fail("$op deveria ser recusado");
			} catch (LogicException) {
				$this->addToAssertionCount(1);
			}
		}
	}

	public function testRevisionHistoryComesNewestFirst(): void {
		$c = $this->container();
		$mapper = Server::get(ContainerRevisionMapper::class);
		foreach ([[1, 1000], [2, 3000], [3, 2000]] as [$rev, $at]) {
			$r = new ContainerRevision();
			$r->setContainerId($c->getId());
			$r->setState('shared');
			$r->setRevNumber($rev);
			$r->setActorUid('x');
			$r->setDecidedAt($at);
			$r->setDecision('approved');
			$mapper->insert($r);
		}
		$this->assertSame([2, 3, 1], array_map(static fn (ContainerRevision $r) => $r->getRevNumber(), $mapper->findByContainer($c->getId())));
	}

	public function testSuitabilityCodesAreBuiltInPlusTheProjectsOwn(): void {
		$svc = Server::get(SuitabilityService::class);
		$base = count($svc->forProject(self::PROJECT, 'en'));
		$this->assertSame(6, $base);
		$svc->add(self::PROJECT, 'for_bidding', ContainerState::Published, 'Para licitação', 'For bidding');
		$pt = array_column($svc->forProject(self::PROJECT, 'pt_BR'), 'label', 'code');
		$en = array_column($svc->forProject(self::PROJECT, 'en'), 'label', 'code');
		$this->assertSame('Para licitação', $pt['for_bidding']);
		$this->assertSame('For bidding', $en['for_bidding']);
		$this->assertTrue($svc->isValid(self::PROJECT, 'for_bidding', ContainerState::Published));
		$this->assertFalse($svc->isValid(self::PROJECT, 'for_bidding', ContainerState::Shared), 'o código só vale no estado dele');
		$this->assertTrue($svc->isValid(self::PROJECT, 'coordination', ContainerState::Shared));
		$this->assertFalse($svc->isValid(self::PROJECT, 'nope', ContainerState::Shared));
	}

	/** @return iterable<string, array{string, ContainerState, string, string, int}> */
	public static function invalidCodes(): iterable {
		yield 'maiúscula' => ['Bad', ContainerState::Shared, 'a', 'b', ProjectException::INVALID];
		yield 'curto' => ['a', ContainerState::Shared, 'a', 'b', ProjectException::INVALID];
		yield 'em andamento não tem adequação' => ['ok_code', ContainerState::Wip, 'a', 'b', ProjectException::INVALID];
		yield 'rótulo vazio' => ['ok_code', ContainerState::Shared, ' ', 'b', ProjectException::INVALID];
		yield 'rótulo longo' => ['ok_code', ContainerState::Shared, str_repeat('x', 129), 'b', ProjectException::INVALID];
		yield 'colide com o padrão' => ['coordination', ContainerState::Shared, 'a', 'b', ProjectException::CONFLICT];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('invalidCodes')]
	public function testInvalidSuitabilityCodesAreRefused(string $code, ContainerState $state, string $pt, string $en, int $kind): void {
		try {
			Server::get(SuitabilityService::class)->add(self::PROJECT, $code, $state, $pt, $en);
			$this->fail('deveria recusar');
		} catch (ProjectException $e) {
			$this->assertSame($kind, $e->getKind());
		}
	}

	public function testDuplicateOwnCodeConflicts(): void {
		$svc = Server::get(SuitabilityService::class);
		$svc->add(self::PROJECT, 'for_bidding', ContainerState::Published, 'a', 'b');
		$this->expectException(ProjectException::class);
		$svc->add(self::PROJECT, 'for_bidding', ContainerState::Published, 'c', 'd');
	}
}
