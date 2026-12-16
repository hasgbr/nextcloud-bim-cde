<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Server\Api;

use OCA\BimCde\AppInfo\Application;
use OCA\BimCde\Controller\ProjectApiController;
use OCA\BimCde\Tests\Integration\IntegrationTestCase;
use OCA\BimCde\Tests\Server\CreatesProjects;
use OCP\IAppConfig;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\Server;

/**
 * Etapa 1.5: API interna (OCS) pelo Apache, com as contas do seed.
 *
 * Fica na suíte server para poder limpar o que cria (obras, grupos) pelo container do NC.
 * Foco: autorização (401/403), não vazamento para quem não participa, validação (400/404/409)
 * e o fluxo feliz que a interface da 1.7 vai usar.
 */
class ProjectsApiTest extends IntegrationTestCase {
	use CreatesProjects;

	private const BASE = 'apps/bimcde/api/v1';
	/** @var list<string> */
	private array $tmpGroups = [];

	protected function tearDown(): void {
		$this->cleanupProjects();
		foreach ($this->tmpGroups as $gid) {
			Server::get(IGroupManager::class)->get($gid)?->delete();
		}
		Server::get(IAppConfig::class)->deleteKey(Application::APP_ID, ProjectApiController::CONFIG_CREATORS);
	}

	private static function admin(): string {
		return getenv('ADMIN_USER') ?: 'admin';
	}

	/**
	 * @param array<string, mixed> $params
	 * @return array{0: int, 1: mixed} status HTTP e `ocs.data`
	 */
	private function api(?string $user, string $method, string $path, array $params = []): array {
		$res = $this->ocs($user, $method, self::BASE . $path, $params);
		$body = json_decode((string)$res->getBody(), true);
		return [$res->getStatusCode(), is_array($body) ? ($body['ocs']['data'] ?? null) : null];
	}

	/** Cria uma obra pela API como o admin do NC e a registra para limpeza. */
	private function createViaApi(): array {
		$code = self::code();
		[$status, $data] = $this->api(self::admin(), 'POST', '/projects', ['code' => $code, 'name' => 'Obra API', 'description' => 'via API']);
		self::assertSame(201, $status, json_encode($data));
		$this->track($code);
		return $data;
	}

	private function teamId(array $project, string $code): int {
		foreach ($project['teams'] as $t) {
			if ($t['code'] === $code) {
				return $t['id'];
			}
		}
		self::fail("equipe $code ausente");
	}

	public function testRequiresLogin(): void {
		self::assertSame(401, $this->api(null, 'GET', '/projects')[0]);
		self::assertSame(401, $this->api(null, 'POST', '/projects', ['code' => 'X1', 'name' => 'X'])[0]);
	}

	public function testCreatePermissionsAndValidation(): void {
		// usuário comum não cria...
		[$status, $data] = $this->api('gestor1', 'POST', '/projects', ['code' => self::code(), 'name' => 'X']);
		self::assertSame(403, $status);
		self::assertIsString($data['message'] ?? null);
		// ...até estar num grupo da configuração project_creators
		$gid = 'bimcdet-criadores-' . bin2hex(random_bytes(3));
		$g = Server::get(IGroupManager::class)->createGroup($gid);
		$this->tmpGroups[] = $gid;
		$g->addUser(Server::get(IUserManager::class)->get('gestor1'));
		Server::get(IAppConfig::class)->setValueArray(Application::APP_ID, ProjectApiController::CONFIG_CREATORS, [$gid]);
		sleep(4); // cache local da AppConfig no Apache (LESSONS 0.9)
		$code = self::code();
		[$status, $data] = $this->api('gestor1', 'POST', '/projects', ['code' => $code, 'name' => 'Obra do gestor']);
		self::assertSame(201, $status, json_encode($data));
		$this->track($code);
		self::assertSame(['admin'], $data['roles'], 'quem cria vira admin da obra');
		self::assertSame(['ARQ', 'EST', 'ELE', 'HID'], array_column($data['teams'], 'code'));
		self::assertArrayNotHasKey('rootPath', $data);

		// validação e conflito
		self::assertSame(409, $this->api(self::admin(), 'POST', '/projects', ['code' => $code, 'name' => 'X'])[0]);
		self::assertSame(400, $this->api(self::admin(), 'POST', '/projects', ['code' => 'minúsculo', 'name' => 'X'])[0]);
		self::assertSame(400, $this->api(self::admin(), 'POST', '/projects', ['code' => self::code(), 'name' => ''])[0]);
		self::assertSame(400, $this->api(self::admin(), 'POST', '/projects', ['code' => self::code(), 'name' => 'X', 'template' => 'nao-existe'])[0]);
	}

	public function testMemberFlowAndRoles(): void {
		$p = $this->createViaApi();
		$id = $p['id'];
		$ele = $this->teamId($p, 'ELE');

		// admin da obra adiciona; validação
		[$s, $m] = $this->api(self::admin(), 'POST', "/projects/$id/members", ['principalType' => 'user', 'principalId' => 'ele1', 'role' => 'team_member', 'teamId' => $ele]);
		self::assertSame(201, $s, json_encode($m));
		self::assertSame('ele1', $m['principalId']);
		self::assertNotSame('', $m['displayName']);
		self::assertSame(409, $this->api(self::admin(), 'POST', "/projects/$id/members", ['principalType' => 'user', 'principalId' => 'ele1', 'role' => 'team_member', 'teamId' => $ele])[0]);
		self::assertSame(400, $this->api(self::admin(), 'POST', "/projects/$id/members", ['principalType' => 'user', 'principalId' => 'arq1', 'role' => 'chefe'])[0]);
		self::assertSame(400, $this->api(self::admin(), 'POST', "/projects/$id/members", ['principalType' => 'user', 'principalId' => 'arq1', 'role' => 'team_member'])[0]);
		self::assertSame(404, $this->api(self::admin(), 'POST', "/projects/$id/members", ['principalType' => 'user', 'principalId' => 'ninguem-x', 'role' => 'reader'])[0]);
		self::assertSame(400, $this->api(self::admin(), 'POST', "/projects/$id/members", ['principalType' => 'user', 'principalId' => 'cde', 'role' => 'reader'])[0]);
		[$s, $coord] = $this->api(self::admin(), 'POST', "/projects/$id/members", ['principalType' => 'user', 'principalId' => 'coord1', 'role' => 'lead']);
		self::assertSame(201, $s);

		// o participante vê a obra, com o próprio papel, e não administra
		[$s, $list] = $this->api('ele1', 'GET', '/projects');
		self::assertSame(200, $s);
		self::assertContains($p['code'], array_column($list, 'code'));
		[$s, $one] = $this->api('ele1', 'GET', "/projects/$id");
		self::assertSame([200, ['team_member']], [$s, $one['roles']]);
		[$s, $members] = $this->api('ele1', 'GET', "/projects/$id/members");
		self::assertSame(200, $s);
		self::assertContains('coord1', array_column($members, 'principalId'));
		self::assertSame(200, $this->api('ele1', 'GET', "/projects/$id/teams")[0]);
		foreach ([
			['POST', "/projects/$id/members", ['principalType' => 'user', 'principalId' => 'arq1', 'role' => 'reader']],
			['DELETE', "/projects/$id/members/{$coord['id']}", []],
			['PATCH', "/projects/$id", ['name' => 'Hack']],
			['POST', "/projects/$id/teams", ['code' => 'MEC', 'name' => 'Mecânica']],
			['GET', "/projects/$id/audit", []],
			['GET', "/projects/$id/members", ['all' => 1]],
			['GET', "/projects/$id/access", ['user' => 'coord1']],
		] as [$method, $path, $params]) {
			self::assertSame(403, $this->api('ele1', $method, $path, $params)[0], "$method $path");
		}

		// simulador: o próprio acesso (participante) e o de outra pessoa (admin da obra)
		[$s, $acc] = $this->api('ele1', 'GET', "/projects/$id/access", ['path' => 'WIP/ELE']);
		self::assertSame(200, $s, json_encode($acc));
		self::assertSame(15, $acc['effective'] & 15);
		self::assertSame(['team_member@ELE'], $acc['memberships']);
		[$s, $acc] = $this->api(self::admin(), 'GET', "/projects/$id/access", ['path' => 'WIP/ARQ', 'user' => 'ele1']);
		self::assertSame(200, $s);
		self::assertNull($acc['effective']);
		self::assertTrue($acc['exists'], 'o admin da obra vê que a pasta existe');
		// o participante comum não descobre o que existe no WIP de outra equipe (ISO-05)
		[$s, $acc] = $this->api('ele1', 'GET', "/projects/$id/access", ['path' => 'WIP/ARQ']);
		self::assertSame([200, false, false, null], [$s, $acc['exists'], $acc['isDir'], $acc['effective']]);
		self::assertSame(400, $this->api(self::admin(), 'GET', "/projects/$id/access", ['path' => '../x'])[0]);

		// alterações do admin da obra
		[$s, $upd] = $this->api(self::admin(), 'PATCH', "/projects/$id", ['name' => 'Obra renomeada', 'description' => '']);
		self::assertSame(200, $s, json_encode($upd));
		self::assertSame(['Obra renomeada', null, $p['code']], [$upd['name'], $upd['description'], $upd['code']]);
		self::assertSame(400, $this->api(self::admin(), 'PATCH', "/projects/$id", ['name' => '   '])[0]);
		[$s, $team] = $this->api(self::admin(), 'POST', "/projects/$id/teams", ['code' => 'MEC', 'name' => 'Mecânica', 'organization' => 'Empresa Exemplo']);
		self::assertSame([201, 'MEC'], [$s, $team['code']]);
		self::assertSame(409, $this->api(self::admin(), 'POST', "/projects/$id/teams", ['code' => 'MEC', 'name' => 'De novo'])[0]);

		// encerrar: motivo obrigatório (400) e a última participação de admin fica (409)
		self::assertSame(400, $this->api(self::admin(), 'DELETE', "/projects/$id/members/{$coord['id']}")[0], 'sem motivo');
		self::assertSame(400, $this->api(self::admin(), 'DELETE', "/projects/$id/members/{$coord['id']}", ['reason' => '  '])[0], 'motivo em branco');
		[, $current] = $this->api(self::admin(), 'GET', "/projects/$id/members");
		$mine = array_values(array_filter($current, static fn ($x) => $x['principalId'] === self::admin() && $x['role'] === 'admin'));
		self::assertCount(1, $mine);
		[$s, $err] = $this->api(self::admin(), 'DELETE', "/projects/$id/members/{$mine[0]['id']}", ['reason' => 'saindo']);
		self::assertSame(409, $s, 'último administrador');
		self::assertStringContainsString('admin', strtolower((string)json_encode($err)));

		// encerrar: só participação desta obra; duas vezes → 409
		[$s, $ended] = $this->api(self::admin(), 'DELETE', "/projects/$id/members/{$coord['id']}", ['reason' => 'fim do contrato']);
		self::assertSame(200, $s, json_encode($ended));
		self::assertSame('fim do contrato', $ended['endReason']);
		self::assertSame(409, $this->api(self::admin(), 'DELETE', "/projects/$id/members/{$coord['id']}")[0]);
		$other = $this->createViaApi();
		[$s, $m2] = $this->api(self::admin(), 'POST', "/projects/{$other['id']}/members", ['principalType' => 'user', 'principalId' => 'arq1', 'role' => 'reader']);
		self::assertSame(201, $s);
		self::assertSame(404, $this->api(self::admin(), 'DELETE', "/projects/$id/members/{$m2['id']}")[0], 'participação de outra obra');
		[$s, $all] = $this->api(self::admin(), 'GET', "/projects/$id/members", ['all' => 1]);
		self::assertContains('coord1', array_column(array_filter($all, static fn ($x) => $x['endedAt'] !== null), 'principalId'));

		// auditoria paginada
		[$s, $page] = $this->api(self::admin(), 'GET', "/projects/$id/audit", ['limit' => 2]);
		self::assertSame(200, $s);
		self::assertGreaterThanOrEqual(6, $page['total']);
		self::assertCount(2, $page['entries']);
		self::assertSame('member.ended', $page['entries'][0]['action']);
		[, $page2] = $this->api(self::admin(), 'GET', "/projects/$id/audit", ['limit' => 2, 'offset' => 2]);
		self::assertNotSame($page['entries'][0]['id'], $page2['entries'][0]['id']);
	}

	/**
	 * Aceite da 1.5: quem não participa recebe a mesma resposta para obra existente e
	 * inexistente, em todas as rotas, e nada da obra aparece no corpo.
	 */
	public function testNoLeakToNonMembers(): void {
		$p = $this->createViaApi();
		$id = $p['id'];
		$missing = 999999999;
		$routes = static fn (int $pid): array => [
			['GET', "/projects/$pid", []],
			['PATCH', "/projects/$pid", ['name' => 'X']],
			['GET', "/projects/$pid/members", []],
			['POST', "/projects/$pid/members", ['principalType' => 'user', 'principalId' => 'externo1', 'role' => 'reader']],
			['DELETE', "/projects/$pid/members/1", []],
			['GET', "/projects/$pid/teams", []],
			['POST', "/projects/$pid/teams", ['code' => 'XX', 'name' => 'X']],
			['GET', "/projects/$pid/access", ['path' => '']],
			['GET', "/projects/$pid/audit", []],
		];
		foreach (['externo1', 'leitor1'] as $user) {
			[$s, $list] = $this->api($user, 'GET', '/projects');
			self::assertSame(200, $s);
			self::assertNotContains($p['code'], array_column($list, 'code'));
			foreach ($routes($id) as $i => [$method, $path, $params]) {
				$res = $this->ocs($user, $method, self::BASE . $path, $params);
				$body = (string)$res->getBody();
				self::assertSame(403, $res->getStatusCode(), "$user $method $path");
				self::assertStringNotContainsString($p['code'], $body);
				self::assertStringNotContainsString('Obra API', $body);
				[$method2, $path2, $params2] = $routes($missing)[$i];
				$res2 = $this->ocs($user, $method2, self::BASE . $path2, $params2);
				self::assertSame([403, $body], [$res2->getStatusCode(), (string)$res2->getBody()], 'obra existente e inexistente devem ser indistinguíveis');
			}
		}
		// e nada mudou na obra
		[, $after] = $this->api(self::admin(), 'GET', "/projects/$id");
		self::assertSame([$p['name'], array_column($p['teams'], 'code')], [$after['name'], array_column($after['teams'], 'code')]);
		[, $members] = $this->api(self::admin(), 'GET', "/projects/$id/members");
		self::assertSame([self::admin()], array_column($members, 'principalId'));
	}
}
