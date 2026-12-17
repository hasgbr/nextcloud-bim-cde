<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Server\Api;

use OCA\BimCde\Db\Member;
use OCA\BimCde\Db\TeamMapper;
use OCA\BimCde\Model\Role;
use OCA\BimCde\Service\LegacyService;
use OCA\BimCde\Service\MemberService;
use OCA\BimCde\Service\ServiceAccount;
use OCA\BimCde\Tests\Integration\IntegrationTestCase;
use OCA\BimCde\Tests\Server\CreatesProjects;
use OCP\Files\Folder;
use OCP\Server;

/**
 * Etapa 1.7: rotas da tela "Permissões" (matriz ISO; regras da máscara de obras legadas).
 */
class PermissionsApiTest extends IntegrationTestCase {
	use CreatesProjects;

	private const BASE = 'apps/bimcde/api/v1';
	private string $legacyPath = '';

	protected function tearDown(): void {
		$this->cleanupProjects();
		$home = Server::get(ServiceAccount::class)->folder();
		if ($this->legacyPath !== '' && $home->nodeExists($this->legacyPath)) {
			$home->get($this->legacyPath)->delete();
		}
	}

	/**
	 * @param array<string, mixed> $params
	 * @return array{0: int, 1: mixed}
	 */
	private function api(?string $user, string $method, string $path, array $params = []): array {
		$res = $this->ocs($user, $method, self::BASE . $path, $params);
		$body = json_decode((string)$res->getBody(), true);
		return [$res->getStatusCode(), is_array($body) ? ($body['ocs']['data'] ?? null) : null];
	}

	private function team(int $pid, string $code): int {
		return Server::get(TeamMapper::class)->findByProjectAndCode($pid, $code)->getId();
	}

	/** @param array<string, mixed> $m */
	private static function row(array $m, string $role): array {
		$keys = array_column($m['columns'], 'key');
		foreach ($m['rows'] as $r) {
			if ($r['role'] === $role) {
				return array_combine($keys, $r['cells']);
			}
		}
		self::fail("papel $role ausente");
	}

	public function testIsoMatrixFollowsTheShares(): void {
		$p = $this->createProject();
		$ms = Server::get(MemberService::class);
		$ms->add($p->getId(), Member::PRINCIPAL_USER, 'gestor1', Role::Admin, null, 'test');
		$ms->add($p->getId(), Member::PRINCIPAL_USER, 'ele1', Role::TeamMember, $this->team($p->getId(), 'ELE'), 'test');

		[$status, $m] = $this->api('ele1', 'GET', "/projects/{$p->getId()}/permissions");
		self::assertSame(200, $status, json_encode($m));
		self::assertSame('iso', $m['mode']);
		self::assertSame(['mgmt', 'shared', 'published', 'archived', 'reference', 'wip_own', 'wip_other'], array_column($m['columns'], 'key'));
		self::assertSame('Obra/00_GESTAO', $m['columns'][0]['path']);

		$member = self::row($m, 'team_member');
		self::assertSame(1, ($member['shared'] ?? 0) & 1, 'membro lê o Compartilhado');
		self::assertSame(0, ($member['shared'] ?? 0) & (2 | 4 | 8), 'membro não escreve no Compartilhado');
		self::assertSame(1, $member['mgmt'] & 15, 'membro lê a Gestão (pelo share de Obra/), sem escrever');
		self::assertSame(15, $member['wip_own'] & 15);
		self::assertNull($member['wip_other']);

		$admin = self::row($m, 'admin');
		self::assertSame(15, $admin['mgmt'] & 15);
		self::assertSame(15, $admin['reference'] & 15);
		self::assertNull($admin['wip_own']);

		$reader = self::row($m, 'reader');
		self::assertNull($reader['shared']);
		self::assertSame(1, $reader['published'] & 1);
		self::assertNull($reader['archived']);

		// obra ISO não tem regras
		self::assertSame(400, $this->api('gestor1', 'PUT', "/projects/{$p->getId()}/rules", ['subject' => 'team:ELE', 'path' => 'WIP', 'permissions' => 'r'])[0]);
		// remover regra em obra ISO também é recusado
		self::assertSame(400, $this->api('gestor1', 'DELETE', "/projects/{$p->getId()}/rules", ['subject' => 'team:ELE', 'path' => 'WIP'])[0]);
		// sem participação: mesma resposta de obra inexistente
		self::assertSame(403, $this->api('externo1', 'GET', "/projects/{$p->getId()}/permissions")[0]);
	}

	/** ADR-011: edição da matriz ISO pelo administrador da obra. */
	public function testIsoMatrixIsEditableByTheProjectAdmin(): void {
		$p = $this->createProject();
		$pid = $p->getId();
		$ms = Server::get(MemberService::class);
		$ms->add($pid, Member::PRINCIPAL_USER, 'gestor1', Role::Admin, null, 'test');
		$ms->add($pid, Member::PRINCIPAL_USER, 'ele1', Role::TeamMember, $this->team($pid, 'ELE'), 'test');
		$url = "/projects/$pid/permissions";

		[, $m] = $this->api('gestor1', 'GET', $url);
		self::assertSame(['shared', 'published', 'archived', 'wip_other'], $m['sensitive']);
		$keys = array_column($m['columns'], 'key');
		$byRole = array_column($m['rows'], null, 'role');
		$col = array_flip($keys);
		self::assertSame([], $byRole['admin']['options'][$col['mgmt']], 'admin sempre escreve em Gestão');
		self::assertSame(['read', 'write'], $byRole['team_member']['options'][$col['reference']]);
		self::assertSame('read', $byRole['team_member']['levels'][$col['reference']]);
		self::assertSame([], $byRole['team_member']['options'][$col['wip_own']]);

		$cell = ['role' => 'team_member', 'area' => 'reference', 'level' => 'write'];
		self::assertSame(403, $this->api('ele1', 'PUT', $url, $cell)[0], 'só o administrador da obra');
		[$status, $m] = $this->api('gestor1', 'PUT', $url, $cell);
		self::assertSame(200, $status, json_encode($m));
		self::assertSame(15, self::row($m, 'team_member')['reference'] & 15);

		// fora de Gestão e Referência: exige confirmação expressa
		$sensitive = ['role' => 'team_member', 'area' => 'published', 'level' => 'write'];
		self::assertSame(400, $this->api('gestor1', 'PUT', $url, $sensitive)[0]);
		self::assertSame(400, $this->api('gestor1', 'PUT', $url, ['confirmed' => false] + $sensitive)[0]);
		[$status, $m] = $this->api('gestor1', 'PUT', $url, ['confirmed' => true] + $sensitive);
		self::assertSame(200, $status, json_encode($m));
		self::assertSame(15, self::row($m, 'team_member')['published'] & 15);

		// limites fixos
		self::assertSame(400, $this->api('gestor1', 'PUT', $url, ['role' => 'admin', 'area' => 'mgmt', 'level' => 'read'])[0]);
		self::assertSame(400, $this->api('gestor1', 'PUT', $url, ['role' => 'team_member', 'area' => 'shared', 'level' => 'none', 'confirmed' => true])[0]);
		self::assertSame(400, $this->api('gestor1', 'PUT', $url, ['role' => 'team_member', 'area' => 'wip_own', 'level' => 'read'])[0]);
		self::assertSame(400, $this->api('gestor1', 'PUT', $url, ['role' => 'chefe', 'area' => 'mgmt', 'level' => 'write'])[0]);
	}

	public function testLegacyRules(): void {
		$home = Server::get(ServiceAccount::class)->folder();
		$obras = $home->nodeExists('Obras') ? $home->get('Obras') : $home->newFolder('Obras');
		self::assertInstanceOf(Folder::class, $obras);
		$name = 'L' . strtoupper(bin2hex(random_bytes(3)));
		$this->legacyPath = 'Obras/' . $name;
		$root = $obras->newFolder($name);
		$root->newFolder('ARQ');
		$root->newFolder('ELE');
		$code = self::code();
		$res = Server::get(LegacyService::class)->import('cde', $this->legacyPath, $code, 'Legada', ['ARQ' => 'ARQ', 'ELE' => 'ELE'], false, 'test');
		$p = $res['project'];
		self::assertNotNull($p);
		$this->created[$p->getId()] = $code;
		$pid = $p->getId();
		$ms = Server::get(MemberService::class);
		$ms->add($pid, Member::PRINCIPAL_USER, 'gestor1', Role::Admin, null, 'test');
		$ms->add($pid, Member::PRINCIPAL_USER, 'ele1', Role::TeamMember, $this->team($pid, 'ELE'), 'test');

		[$status, $m] = $this->api('ele1', 'GET', "/projects/$pid/permissions");
		self::assertSame(200, $status);
		self::assertSame('legacy', $m['mode']);
		self::assertFalse($m['mask']);
		self::assertContains(['subject' => 'team:ARQ', 'path' => 'ARQ', 'permissions' => 'rwcd'], $m['rules']);
		self::assertContains('ELE', $m['structural']);
		[, $project] = $this->api('ele1', 'GET', "/projects/$pid");
		self::assertFalse($project['mask']);

		// só o administrador da obra altera regras
		$rule = ['subject' => 'team:ELE', 'path' => 'ARQ/Coord', 'permissions' => 'rwc'];
		self::assertSame(403, $this->api('ele1', 'PUT', "/projects/$pid/rules", $rule)[0]);
		[$status, $m] = $this->api('gestor1', 'PUT', "/projects/$pid/rules", $rule);
		self::assertSame(200, $status, json_encode($m));
		self::assertContains($rule, $m['rules']);
		// substitui as permissões
		[, $m] = $this->api('gestor1', 'PUT', "/projects/$pid/rules", ['permissions' => 'r'] + $rule);
		self::assertContains(['subject' => 'team:ELE', 'path' => 'ARQ/Coord', 'permissions' => 'r'], $m['rules']);
		self::assertNotContains($rule, $m['rules']);

		self::assertSame(400, $this->api('gestor1', 'PUT', "/projects/$pid/rules", ['permissions' => 'rx'] + $rule)[0]);
		self::assertSame(400, $this->api('gestor1', 'PUT', "/projects/$pid/rules", ['path' => '../x'] + $rule)[0]);
		self::assertSame(400, $this->api('gestor1', 'PUT', "/projects/$pid/rules", ['subject' => 'chefe'] + $rule)[0]);
		// caracteres de controle/formatação (RTL override) e caminho gigante
		self::assertSame(400, $this->api('gestor1', 'PUT', "/projects/$pid/rules", ['path' => "ARQ/a\u{202E}b"] + $rule)[0]);
		self::assertSame(400, $this->api('gestor1', 'PUT', "/projects/$pid/rules", ['path' => "ARQ/a\nb"] + $rule)[0]);
		self::assertSame(400, $this->api('gestor1', 'PUT', "/projects/$pid/rules", ['path' => 'ARQ/' . str_repeat('x', 1100)] + $rule)[0]);

		[$status, $m] = $this->api('gestor1', 'DELETE', "/projects/$pid/rules", ['subject' => 'team:ELE', 'path' => 'ARQ/Coord']);
		self::assertSame(200, $status);
		self::assertSame([], array_values(array_filter($m['rules'], static fn (array $r) => $r['path'] === 'ARQ/Coord')));
		self::assertSame(404, $this->api('gestor1', 'DELETE', "/projects/$pid/rules", ['subject' => 'team:ELE', 'path' => 'ARQ/Coord'])[0]);

		$audit = $this->api('gestor1', 'GET', "/projects/$pid/audit")[1];
		self::assertContains('acl.removed', array_column($audit['entries'], 'action'));
		self::assertContains('acl.set', array_column($audit['entries'], 'action'));
	}
}
