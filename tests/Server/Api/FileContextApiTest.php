<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Server\Api;

use OCA\BimCde\Db\Member;
use OCA\BimCde\Model\Role;
use OCA\BimCde\Service\LegacyService;
use OCA\BimCde\Service\MemberService;
use OCA\BimCde\Service\ServiceAccount;
use OCA\BimCde\Tests\Integration\IntegrationTestCase;
use OCA\BimCde\Tests\Server\CreatesProjects;
use OCP\Constants;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\Server;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;

/**
 * Etapa 1.8: `GET /api/v1/files/{fileId}/context` (aba "CDE" da barra lateral do Files).
 */
class FileContextApiTest extends IntegrationTestCase {
	use CreatesProjects;

	private const BASE = 'apps/bimcde/api/v1';
	private string $legacyPath = '';
	private ?File $personal = null;
	private string $gid = '';
	private ?IShare $share = null;

	protected function tearDown(): void {
		if ($this->share !== null) {
			$sm = Server::get(IShareManager::class);
			try {
				$sm->deleteShare($sm->getShareById($this->share->getFullId()));
			} catch (\Throwable) {
			}
		}
		if ($this->gid !== '') {
			Server::get(IGroupManager::class)->get($this->gid)?->delete();
		}
		$this->cleanupProjects();
		$home = Server::get(ServiceAccount::class)->folder();
		if ($this->legacyPath !== '' && $home->nodeExists($this->legacyPath)) {
			$home->get($this->legacyPath)->delete();
		}
		$this->personal?->delete();
	}

	/** @return array{0: int, 1: mixed} */
	private function context(?string $user, int $fileId): array {
		$res = $this->ocs($user, 'GET', self::BASE . "/files/$fileId/context");
		$body = json_decode((string)$res->getBody(), true);
		return [$res->getStatusCode(), is_array($body) ? ($body['ocs']['data'] ?? null) : null];
	}

	private function file(Folder $base, string $path, string $content = 'x'): int {
		$parts = explode('/', $path);
		$name = array_pop($parts);
		$folder = $base;
		foreach ($parts as $p) {
			$folder = $folder->nodeExists($p) ? $folder->get($p) : $folder->newFolder($p);
			self::assertInstanceOf(Folder::class, $folder);
		}
		return $folder->newFile($name, $content)->getId();
	}

	public function testIsoAreasTeamsAndVisibility(): void {
		$p = $this->createProject();
		$ms = Server::get(MemberService::class);
		$ms->add($p->getId(), Member::PRINCIPAL_USER, 'gestor1', Role::Admin, null, 'test');
		$team = $this->teamId($p->getId(), 'ELE');
		$ms->add($p->getId(), Member::PRINCIPAL_USER, 'ele1', Role::TeamMember, $team, 'test');
		$ms->add($p->getId(), Member::PRINCIPAL_USER, 'arq1', Role::TeamMember, $this->teamId($p->getId(), 'ARQ'), 'test');

		$home = Server::get(ServiceAccount::class)->folder();
		$root = $home->get('CDE/' . $p->getCode());
		self::assertInstanceOf(Folder::class, $root);
		$wip = $this->file($root, 'WIP/ELE/a.txt');
		$shared = $this->file($root, 'Obra/01_COMPARTILHADO/ELE/b.txt');
		$mgmt = $this->file($root, 'Obra/00_GESTAO/c.txt');

		// ele1 na própria área de trabalho
		[$status, $c] = $this->context('ele1', $wip);
		self::assertSame(200, $status, json_encode($c));
		self::assertTrue($c['inProject']);
		self::assertSame($p->getCode(), $c['project']['code']);
		self::assertSame('wip', $c['area']);
		self::assertSame('ELE', $c['team']['code']);
		self::assertSame(['team_member'], $c['roles']);
		self::assertTrue($c['canWrite']);
		self::assertFalse($c['isDir']);
		self::assertSame('a.txt', $c['name']);

		// área Compartilhado: lê, não escreve
		[, $c] = $this->context('ele1', $shared);
		self::assertSame('shared', $c['area']);
		self::assertSame('ELE', $c['team']['code']);
		self::assertFalse($c['canWrite']);

		// Gestão: sem equipe
		[, $c] = $this->context('ele1', $mgmt);
		self::assertSame('mgmt', $c['area']);
		self::assertNull($c['team']);

		// a pasta Obra/ (compartilhada com os membros)
		$obra = $root->get('Obra');
		self::assertInstanceOf(Folder::class, $obra);
		[, $c] = $this->context('gestor1', $obra->getId());
		self::assertSame('root', $c['area']);
		self::assertTrue($c['isDir']);

		// WIP de outra equipe e item inexistente: o mesmo 404, sem revelar nada
		self::assertSame(404, $this->context('arq1', $wip)[0]);
		self::assertSame(404, $this->context('arq1', 999999999)[0]);
		// quem não participa de nenhuma obra não vê o arquivo
		self::assertSame(404, $this->context('externo1', $shared)[0]);
		// sem sessão
		self::assertSame(401, $this->context(null, $shared)[0]);
	}

	public function testItemOutsideAnyProject(): void {
		$p = $this->createProject();
		Server::get(MemberService::class)->add($p->getId(), Member::PRINCIPAL_USER, 'ele1', Role::Reader, null, 'test');
		$home = Server::get(IRootFolder::class)->getUserFolder('ele1');
		$this->personal = $home->newFile('bimcde-ctx-' . bin2hex(random_bytes(3)) . '.txt', 'pessoal');
		[$status, $c] = $this->context('ele1', $this->personal->getId());
		self::assertSame(200, $status);
		self::assertFalse($c['inProject']);
		self::assertNull($c['project']);
		self::assertNull($c['area']);
		self::assertSame([], $c['roles']);
		self::assertTrue($c['canWrite']);
	}

	public function testLegacyProjectMapsTheTeam(): void {
		$home = Server::get(ServiceAccount::class)->folder();
		$obras = $home->nodeExists('Obras') ? $home->get('Obras') : $home->newFolder('Obras');
		self::assertInstanceOf(Folder::class, $obras);
		$name = 'C' . strtoupper(bin2hex(random_bytes(3)));
		$this->legacyPath = 'Obras/' . $name;
		$root = $obras->newFolder($name);
		$root->newFolder('ARQ');
		$root->newFolder('ELE');
		$id = $this->file($root, 'ELE/quadro.txt');
		$this->gid = 'bimcdet-ctx-' . bin2hex(random_bytes(3));
		Server::get(IGroupManager::class)->createGroup($this->gid)?->addUser(Server::get(IUserManager::class)->get('ele1'));
		$sm = Server::get(IShareManager::class);
		$share = $sm->newShare();
		$share->setNode($root)->setShareType(IShare::TYPE_GROUP)->setSharedWith($this->gid)
			->setPermissions(Constants::PERMISSION_ALL & ~Constants::PERMISSION_SHARE)->setSharedBy('cde')->setShareOwner('cde');
		$this->share = $sm->createShare($share);
		$code = self::code();
		$res = Server::get(LegacyService::class)->import('cde', $this->legacyPath, $code, 'Legada', ['ARQ' => 'ARQ', 'ELE' => 'ELE'], false, 'test');
		$p = $res['project'];
		self::assertNotNull($p);
		$this->created[$p->getId()] = $code;
		Server::get(MemberService::class)->add($p->getId(), Member::PRINCIPAL_USER, 'ele1', Role::TeamMember, $this->teamId($p->getId(), 'ELE'), 'test');

		[$status, $c] = $this->context('ele1', $id);
		self::assertSame(200, $status, json_encode($c));
		self::assertTrue($c['inProject']);
		self::assertSame('legacy', $c['area']);
		self::assertSame('legacy', $c['project']['mode']);
		self::assertSame('ELE', $c['team']['code']);
	}

	private function teamId(int $pid, string $code): int {
		return Server::get(\OCA\BimCde\Db\TeamMapper::class)->findByProjectAndCode($pid, $code)->getId();
	}
}
