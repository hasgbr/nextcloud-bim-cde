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
use OCA\BimCde\Service\MemberService;
use OCA\BimCde\Service\ServiceAccount;
use OCA\BimCde\Tests\Integration\IntegrationTestCase;
use OCA\BimCde\Tests\Server\CreatesProjects;
use OCP\Files\Folder;
use OCP\Server;

/**
 * Etapa 2.3: `GET /api/v1/models?project=` (lista de modelos IFC para a federação no visualizador).
 */
class ModelApiTest extends IntegrationTestCase {
	use CreatesProjects;

	private const BASE = 'apps/bimcde/api/v1';

	protected function tearDown(): void {
		$this->cleanupProjects();
	}

	/** @return array{0: int, 1: mixed} */
	private function models(?string $user, string $project): array {
		$res = $this->ocs($user, 'GET', self::BASE . '/models', ['project' => $project]);
		$body = json_decode((string)$res->getBody(), true);
		return [$res->getStatusCode(), is_array($body) ? ($body['ocs']['data'] ?? null) : null];
	}

	private function teamId(int $pid, string $code): int {
		return Server::get(TeamMapper::class)->findByProjectAndCode($pid, $code)->getId();
	}

	private function file(Folder $base, string $path): int {
		$parts = explode('/', $path);
		$name = array_pop($parts);
		$folder = $base;
		foreach ($parts as $p) {
			$folder = $folder->nodeExists($p) ? $folder->get($p) : $folder->newFolder($p);
			self::assertInstanceOf(Folder::class, $folder);
		}
		return $folder->newFile($name, 'ISO-10303-21;')->getId();
	}

	public function testListsOnlyWhatTheUserCanSee(): void {
		$p = $this->createProject();
		$ms = Server::get(MemberService::class);
		$ms->add($p->getId(), Member::PRINCIPAL_USER, 'ele1', Role::TeamMember, $this->teamId($p->getId(), 'ELE'), 'test');
		$ms->add($p->getId(), Member::PRINCIPAL_USER, 'arq1', Role::TeamMember, $this->teamId($p->getId(), 'ARQ'), 'test');
		$ms->add($p->getId(), Member::PRINCIPAL_USER, 'leitor1', Role::Reader, null, 'test');

		$root = Server::get(ServiceAccount::class)->folder()->get('CDE/' . $p->getCode());
		self::assertInstanceOf(Folder::class, $root);
		$wipEle = $this->file($root, 'WIP/ELE/eletrica.ifc');
		$wipArq = $this->file($root, 'WIP/ARQ/arquitetura.IFC');
		$shared = $this->file($root, 'Obra/01_COMPARTILHADO/ARQ/compartilhado.ifc');
		$published = $this->file($root, 'Obra/02_PUBLICADO/ARQ/publicado.ifc');
		$this->file($root, 'Obra/01_COMPARTILHADO/ARQ/leia-me.txt');
		$this->file($root, 'Obra/01_COMPARTILHADO/ARQ/modelo.ifcxml');
		$this->file($root, '_STAGING/pendente.ifc');

		[$status, $list] = $this->models('ele1', $p->getCode());
		self::assertSame(200, $status, json_encode($list));
		$byId = array_column($list, null, 'fileId');
		// ele1 vê o próprio WIP e o que é Compartilhado/Publicado; não vê o WIP da ARQ nem o staging
		self::assertEqualsCanonicalizing([$wipEle, $shared, $published], array_keys($byId));
		self::assertSame('wip', $byId[$wipEle]['area']);
		self::assertSame('ELE', $byId[$wipEle]['team']['code']);
		self::assertSame('shared', $byId[$shared]['area']);
		self::assertSame('published', $byId[$published]['area']);
		// ordem: Publicado, Compartilhado, Em andamento
		self::assertSame([$published, $shared, $wipEle], array_column($list, 'fileId'));
		self::assertSame('compartilhado.ifc', $byId[$shared]['name']);
		// o caminho é o da home de quem pergunta, não o da pasta da obra na conta dona
		foreach ($list as $item) {
			self::assertStringStartsWith('CDE/', $item['path']);
			self::assertStringNotContainsString('/WIP/', '/' . $item['path']);
		}

		// a extensão é comparada sem diferenciar maiúsculas
		[, $arq] = $this->models('arq1', $p->getCode());
		self::assertContains($wipArq, array_column($arq, 'fileId'));
		self::assertNotContains($wipEle, array_column($arq, 'fileId'));

		// leitor: só o Publicado
		[, $reader] = $this->models('leitor1', $p->getCode());
		self::assertSame([$published], array_column($reader, 'fileId'));
	}

	public function testNonMembersAndBadInput(): void {
		$p = $this->createProject();
		Server::get(MemberService::class)->add($p->getId(), Member::PRINCIPAL_USER, 'ele1', Role::Reader, null, 'test');
		// quem não participa e obra inexistente recebem a mesma resposta
		self::assertSame(403, $this->models('externo1', $p->getCode())[0]);
		self::assertSame(403, $this->models('ele1', 'NAOEXISTE')[0]);
		// código fora do padrão
		self::assertSame(400, $this->models('ele1', '../etc')[0]);
		// sem sessão
		self::assertSame(401, $this->models(null, $p->getCode())[0]);
		// código em minúsculas é aceito
		self::assertSame(200, $this->models('ele1', strtolower($p->getCode()))[0]);
	}
}
