<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Server\Api;

use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Metas da etapa 7.1: a listagem de apontamentos e a de contêineres de uma obra grande ficam a
 * menos de 500 ms **acima do custo fixo de uma requisição autenticada** (que depende da máquina:
 * verificação de senha, inicialização do Nextcloud). Medir o excedente em vez do total evita falso
 * alarme em runners lentos e ainda acusa uma consulta que perdeu o índice ou virou N+1.
 */
final class PerformanceTest extends BcfApiTestCase {
	private const TOPICS = 3000;
	private const CONTAINERS = 1500;
	private const BUDGET_MS = 500;

	private static ?self $owner = null;
	private static int $projectId = 0;
	private static string $code = '';

	protected function setUp(): void {
		parent::setUp();
		if (self::$owner === null) {
			// a obra e a massa são montadas uma vez por classe (o tearDown padrão apagaria a obra a cada teste)
			self::$owner = $this;
			$p = $this->setupProject();
			self::$projectId = $p->getId();
			self::$code = $p->getCode();
			$this->seedVolume($p->getId(), $p->getCode());
		}
	}

	protected function tearDown(): void {
	}

	public static function tearDownAfterClass(): void {
		self::$owner?->cleanupFixture();
		self::$owner = null;
		self::$projectId = 0;
	}

	/** Insere os apontamentos, comentários e contêineres de volume direto no banco (rápido e sem efeitos de arquivo). */
	private function seedVolume(int $projectId, string $code): void {
		$db = Server::get(IDBConnection::class);
		$now = time();
		$team = $db->getQueryBuilder();
		$team->select('id')->from('bimcde_teams')->where($team->expr()->eq('project_id', $team->createNamedParameter($projectId)))->setMaxResults(1);
		$teamId = (int)$team->executeQuery()->fetchOne();

		$db->beginTransaction();
		for ($i = 1; $i <= self::TOPICS; $i++) {
			$guid = sprintf('00000000-0000-4000-8000-%012d', $i);
			$qb = $db->getQueryBuilder();
			$qb->insert('bimcde_topics')->values([
				'guid' => $qb->createNamedParameter($guid),
				'project_id' => $qb->createNamedParameter($projectId),
				'seq' => $qb->createNamedParameter($i),
				'server_assigned_id' => $qb->createNamedParameter($code . '-' . str_pad((string)$i, 4, '0', STR_PAD_LEFT)),
				'topic_type' => $qb->createNamedParameter(['clash', 'question', 'request', 'comment', 'rfi'][$i % 5]),
				'topic_status' => $qb->createNamedParameter(['open', 'in_progress', 'resolved', 'closed'][$i % 4]),
				'title' => $qb->createNamedParameter('Apontamento de carga ' . $i),
				'priority' => $qb->createNamedParameter(['low', 'normal', 'high', 'critical'][$i % 4]),
				'labels' => $qb->createNamedParameter('["carga-' . ($i % 7) . '"]'),
				'creation_date' => $qb->createNamedParameter($now - $i * 60),
				'creation_author' => $qb->createNamedParameter('gestor1'),
				'assigned_to' => $qb->createNamedParameter($i % 3 === 0 ? 'ele1' : 'arq1'),
				'description' => $qb->createNamedParameter('Descrição de carga ' . $i),
			])->executeStatement();
		}
		for ($i = 1; $i <= self::CONTAINERS; $i++) {
			$qb = $db->getQueryBuilder();
			$qb->insert('bimcde_containers')->values([
				'project_id' => $qb->createNamedParameter($projectId),
				'team_id' => $qb->createNamedParameter($teamId),
				'container_id' => $qb->createNamedParameter('CARGA-' . str_pad((string)$i, 5, '0', STR_PAD_LEFT)),
				'state' => $qb->createNamedParameter(['wip', 'shared', 'published', 'archived'][$i % 4]),
				'title' => $qb->createNamedParameter('Contêiner de carga ' . $i),
				'created_at' => $qb->createNamedParameter($now),
				'created_by' => $qb->createNamedParameter('gestor1'),
				'updated_at' => $qb->createNamedParameter($now),
				'updated_by' => $qb->createNamedParameter('gestor1'),
			])->executeStatement();
		}
		$db->commit();
	}

	/** Mediana de 5 requisições GET, em ms. */
	private function median(string $user, string $path): float {
		[$client] = $this->session($user);
		$times = [];
		for ($i = 0; $i < 5; $i++) {
			$t = hrtime(true);
			$r = $client->get($path, ['headers' => ['OCS-APIREQUEST' => 'true', 'Accept' => 'application/json']]);
			$times[] = (hrtime(true) - $t) / 1e6;
			self::assertSame(200, $r->getStatusCode(), $path . ' → ' . substr((string)$r->getBody(), 0, 200));
		}
		sort($times);
		return $times[2];
	}

	/**
	 * @return iterable<string, array{string}>
	 */
	public static function topicQueries(): iterable {
		yield 'primeira página' => ['?$top=50'];
		yield 'página no fim da lista' => ['?$top=50&$skip=2900'];
		yield 'filtro por status' => ['?$filter=' . rawurlencode("topic_status eq 'open'") . '&$top=50'];
		yield 'filtro por responsável' => ['?$filter=' . rawurlencode("assigned_to eq 'ele1'") . '&$top=50'];
		yield 'ordenação por data' => ['?$orderby=' . rawurlencode('creation_date desc') . '&$top=50'];
		yield 'filtro por rótulo (aplicado em PHP)' => ['?$filter=' . rawurlencode("labels/any(l:l eq 'carga-3')") . '&$top=50'];
	}

	#[DataProvider('topicQueries')]
	public function testTopicListStaysWithinBudget(string $query): void {
		$base = $this->median('gestor1', 'ocs/v2.php/cloud/user?format=json');
		$ms = $this->median('gestor1', 'index.php/apps/bimcde/bcf/3.0/projects/' . self::$code . '/topics' . $query);
		self::assertLessThan(self::BUDGET_MS, $ms - $base, sprintf('lista de apontamentos %s: %.0f ms (baseline %.0f ms)', $query, $ms, $base));
	}

	public function testContainerListStaysWithinBudget(): void {
		$base = $this->median('gestor1', 'ocs/v2.php/cloud/user?format=json');
		$ms = $this->median('gestor1', 'index.php/apps/bimcde/api/v1/projects/' . self::$projectId . '/containers');
		self::assertLessThan(self::BUDGET_MS, $ms - $base, sprintf('lista de contêineres: %.0f ms (baseline %.0f ms)', $ms, $base));
	}

	public function testProjectListStaysWithinBudget(): void {
		$base = $this->median('gestor1', 'ocs/v2.php/cloud/user?format=json');
		$ms = $this->median('gestor1', 'ocs/v2.php/apps/bimcde/api/v1/projects?format=json');
		self::assertLessThan(self::BUDGET_MS, $ms - $base, sprintf('lista de obras: %.0f ms (baseline %.0f ms)', $ms, $base));
	}
}
