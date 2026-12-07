<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Server\Api;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Psr7\Response;
use OCA\BimCde\Db\Member;
use OCA\BimCde\Db\Project;
use OCA\BimCde\Db\TeamMapper;
use OCA\BimCde\Model\Role;
use OCA\BimCde\Service\MemberService;
use OCA\BimCde\Tests\Integration\IntegrationTestCase;
use OCA\BimCde\Tests\Server\CreatesProjects;
use OCP\Server;

/**
 * Base dos testes da API de apontamentos: sessão + CSRF, obra de teste e atalhos.
 */
abstract class BcfApiTestCase extends IntegrationTestCase {
	use CreatesProjects;

	protected const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';
	protected const IFC_GUID = '2O2Fr$t4X7Zf8NOew3FLOH';

	/** @var array<string, array{0: Client, 1: string}> */
	protected array $clients = [];

	protected function tearDown(): void {
		$this->cleanupProjects();
	}

	/** Limpeza das obras de teste para quem monta a obra uma vez por classe (`tearDownAfterClass`). */
	protected function cleanupFixture(): void {
		$this->cleanupProjects();
	}

	/** @return array{0: Client, 1: string} */
	protected function session(string $user): array {
		if (!isset($this->clients[$user])) {
			$client = new Client([
				'base_uri' => self::baseUrl() . '/',
				'http_errors' => false,
				'allow_redirects' => false,
				'timeout' => 60,
				'cookies' => new CookieJar(),
				'auth' => [$user, self::password($user)],
			]);
			$token = json_decode((string)$client->get('index.php/csrftoken')->getBody(), true)['token'] ?? '';
			self::assertNotSame('', $token);
			$this->clients[$user] = [$client, $token];
		}
		return $this->clients[$user];
	}

	protected function call(string $user, string $method, string $path, ?array $body = null, bool $csrf = true): Response {
		[$client, $token] = $this->session($user);
		$options = ['headers' => $csrf ? ['requesttoken' => $token] : []];
		if ($body !== null) {
			$options['json'] = $body;
		}
		return $client->request($method, 'index.php/apps/bimcde/bcf/3.0/projects/' . $path, $options);
	}

	/** @return array<string, mixed> */
	protected function json(Response $r): array {
		return json_decode((string)$r->getBody(), true) ?? [];
	}

	/** Obra com gestor1 (admin), coord1 (lead), arq1 e ele1 (membros de equipes), leitor1 (reader). */
	protected function setupProject(): Project {
		$p = $this->createProject();
		$ms = Server::get(MemberService::class);
		$teams = Server::get(TeamMapper::class);
		$ms->add($p->getId(), Member::PRINCIPAL_USER, 'gestor1', Role::Admin, null, 'test');
		$ms->add($p->getId(), Member::PRINCIPAL_USER, 'coord1', Role::Lead, null, 'test');
		$ms->add($p->getId(), Member::PRINCIPAL_USER, 'arq1', Role::TeamMember, $teams->findByProjectAndCode($p->getId(), 'ARQ')->getId(), 'test');
		$ms->add($p->getId(), Member::PRINCIPAL_USER, 'ele1', Role::TeamMember, $teams->findByProjectAndCode($p->getId(), 'ELE')->getId(), 'test');
		$ms->add($p->getId(), Member::PRINCIPAL_USER, 'leitor1', Role::Reader, null, 'test');
		return $p;
	}

	/** @return array<string, mixed> o apontamento criado por $user */
	protected function newTopic(string $user, Project $p, array $extra = []): array {
		$r = $this->call($user, 'POST', $p->getCode() . '/topics', $extra + ['title' => 'Colisão no eixo B', 'topic_type' => 'clash']);
		self::assertSame(201, $r->getStatusCode(), (string)$r->getBody());
		return $this->json($r);
	}
}
