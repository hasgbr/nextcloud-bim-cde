<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Server\Storage;

use OCA\BimCde\Command\AclList;
use OCA\BimCde\Command\AclSet;
use OCA\BimCde\Command\ProjectMask;
use OCA\BimCde\Db\Member;
use OCA\BimCde\Db\Project;
use OCA\BimCde\Db\ProjectMapper;
use OCA\BimCde\Db\TeamMapper;
use OCA\BimCde\Model\Role;
use OCA\BimCde\Service\AccessCheckService;
use OCA\BimCde\Service\AclService;
use OCA\BimCde\Service\LegacyService;
use OCA\BimCde\Service\MemberService;
use OCA\BimCde\Service\ProjectAccessService;
use OCA\BimCde\Service\ServiceAccount;
use OCA\BimCde\Storage\PermissionMaskWrapper;
use OCA\BimCde\Storage\ProjectMountResolver;
use OCA\BimCde\Tests\Integration\IntegrationTestCase;
use OCA\BimCde\Tests\Server\CreatesProjects;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\ForbiddenException;
use OCP\Files\IRootFolder;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\Server;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Etapa 1.6: máscara de storage definitiva (camada 2, ADR-001), pelo Apache (WebDAV/OCS) e
 * direto no storage (segunda linha de defesa).
 *
 * Cada teste monta uma obra legada própria: pasta `Obras/M<hex>` na conta de serviço (ARQ, ELE,
 * EST, HID), compartilhada com edição total (31) com um grupo temporário, como no cenário real;
 * importada (`import-legacy`) e com a máscara ligada. Participações:
 * - ele1: team_member ELE · arq1: team_member ARQ · hid1: team_member HID **e** ELE (dois papéis)
 * - est1: team_member EST **via grupo** (participação de grupo do NC) · leitor1: nenhuma
 *
 * Os números (#n) seguem a matriz do spike (docs/test-reports/0.9.md). Tudo é apagado no fim; a
 * obra legada do seed não é usada.
 */
class MaskTest extends IntegrationTestCase {
	use CreatesProjects;

	private const USERS = ['ele1', 'arq1', 'hid1', 'est1', 'leitor1'];
	private const ARQ_FILE = 'ARQ/modelo.ifc';

	private string $tag;
	private string $path = '';
	private string $mount = '';
	private ?Project $project = null;
	/** @var list<string> */
	private array $tmpGroups = [];
	/** @var list<IShare> */
	private array $tmpShares = [];

	protected function setUp(): void {
		$this->tag = bin2hex(random_bytes(3));
	}

	protected function tearDown(): void {
		$sm = Server::get(IShareManager::class);
		foreach ($this->tmpShares as $s) {
			try {
				$sm->deleteShare($sm->getShareById($s->getFullId()));
			} catch (\Throwable) {
			}
		}
		foreach ($this->tmpGroups as $gid) {
			Server::get(IGroupManager::class)->get($gid)?->delete();
		}
		$this->cleanupProjects();
		$home = Server::get(ServiceAccount::class)->folder();
		foreach ([$this->path, $this->path . '-ren'] as $p) {
			if ($p !== '' && $p !== '-ren' && $home->nodeExists($p)) {
				$home->get($p)->delete();
			}
		}
		foreach (self::USERS as $u) {
			foreach (["{$this->tag}-home.txt", "{$this->tag}-out.ifc"] as $f) {
				$this->delete($u, $f);
			}
		}
	}

	// ---- fixture ------------------------------------------------------------------------

	private function fixture(bool $enable = true): Project {
		$code = self::code();
		$name = 'M' . strtoupper($this->tag);
		$this->path = 'Obras/' . $name;
		$this->mount = $name;
		$home = Server::get(ServiceAccount::class)->folder();
		$obras = $home->nodeExists('Obras') ? $home->get('Obras') : $home->newFolder('Obras');
		self::assertInstanceOf(Folder::class, $obras);
		$root = $obras->newFolder($name);
		$root->newFolder('ARQ')->newFile('modelo.ifc', "ISO-10303-21;\nENDSEC;\n");
		$root->newFolder('ELE')->newFile('quadro.txt', 'quadro');
		$root->newFolder('EST');
		$root->newFolder('HID');

		$gm = Server::get(IGroupManager::class);
		$um = Server::get(IUserManager::class);
		$gid = 'bimcdet-leg-' . $this->tag;
		$g = $gm->createGroup($gid);
		$this->tmpGroups[] = $gid;
		foreach (self::USERS as $u) {
			$g->addUser($um->get($u));
		}
		$this->tmpShares[] = $this->shareFolder($root, IShare::TYPE_GROUP, $gid);

		$res = Server::get(LegacyService::class)->import('cde', $this->path, $code, 'Obra mascarada', ['ARQ' => 'ARQ', 'ELE' => 'ELE', 'EST' => 'EST', 'HID' => 'HID'], false, 'test');
		$p = $res['project'];
		self::assertNotNull($p);
		$this->created[$p->getId()] = $code;
		$ms = Server::get(MemberService::class);
		$ms->add($p->getId(), Member::PRINCIPAL_USER, 'ele1', Role::TeamMember, $this->team($p, 'ELE'), 'test');
		$ms->add($p->getId(), Member::PRINCIPAL_USER, 'arq1', Role::TeamMember, $this->team($p, 'ARQ'), 'test');
		$ms->add($p->getId(), Member::PRINCIPAL_USER, 'hid1', Role::TeamMember, $this->team($p, 'HID'), 'test');
		$ms->add($p->getId(), Member::PRINCIPAL_USER, 'hid1', Role::TeamMember, $this->team($p, 'ELE'), 'test');
		$gEst = 'bimcdet-est-' . $this->tag;
		$gm->createGroup($gEst)->addUser($um->get('est1'));
		$this->tmpGroups[] = $gEst;
		$ms->add($p->getId(), Member::PRINCIPAL_GROUP, $gEst, Role::TeamMember, $this->team($p, 'EST'), 'test');
		if ($enable) {
			$p = Server::get(AclService::class)->setEnabled($p, true, 'test');
		}
		$this->project = $p;
		return $p;
	}

	private function shareFolder(Folder $node, int $type, string $with): IShare {
		$sm = Server::get(IShareManager::class);
		$s = $sm->newShare();
		$s->setNode($node)->setShareType($type)->setSharedWith($with)
			->setPermissions(31)->setSharedBy('cde')->setShareOwner('cde');
		return $sm->createShare($s);
	}

	private function team(Project $p, string $code): int {
		return Server::get(TeamMapper::class)->findByProjectAndCode($p->getId(), $code)->getId();
	}

	private function m(string $rel = ''): string {
		return $rel === '' ? $this->mount : $this->mount . '/' . $rel;
	}

	private function ownerHash(string $rel): ?string {
		$home = Server::get(ServiceAccount::class)->folder();
		$full = $this->path . '/' . $rel;
		if (!$home->nodeExists($full)) {
			return null;
		}
		$n = $home->get($full);
		return $n instanceof File ? $n->hash('sha256') : 'dir';
	}

	private function perm(string $user, string $rel): string {
		return (string)$this->propfindPermissions($user, $this->m($rel));
	}

	/** @param list<string> $bits */
	private function assertNoBits(string $user, string $rel, array $bits): void {
		$perm = $this->perm($user, $rel);
		self::assertNotSame('', $perm, "$user não vê $rel");
		foreach ($bits as $b) {
			self::assertStringNotContainsString($b, $perm, "$user: $rel não pode ter $b (tem $perm)");
		}
	}

	// ---- linha de base e matriz -----------------------------------------------------------

	/** Sem a máscara (importada, mas desligada), vale o share: edição total (o motivo do ADR-001). */
	public function testImportAloneChangesNothing(): void {
		$this->fixture(false);
		self::assertSame(201, $this->put('ele1', $this->m("ARQ/{$this->tag}.txt"), 'x'));
		self::assertNotNull($this->ownerHash("ARQ/{$this->tag}.txt"));
	}

	/** #1, #12: permissões expostas; sem R (reshare/link) em lugar nenhum. */
	public function testExposedPermissions(): void {
		$this->fixture();
		foreach (['ARQ', self::ARQ_FILE, 'EST', 'HID'] as $p) {
			$this->assertNoBits('ele1', $p, ['W', 'C', 'K', 'D', 'N', 'V', 'R']);
		}
		$ele = $this->perm('ele1', 'ELE');
		self::assertStringContainsString('C', $ele);
		self::assertStringContainsString('K', $ele);
		$this->assertNoBits('ele1', 'ELE', ['D', 'N', 'V', 'R']);
		$file = $this->perm('ele1', 'ELE/quadro.txt');
		foreach (['W', 'D', 'N', 'V'] as $b) {
			self::assertStringContainsString($b, $file, "ELE/quadro.txt deveria ter $b (tem $file)");
		}
		$this->assertNoBits('ele1', 'ELE/quadro.txt', ['R']);
		// raiz da obra (raiz da montagem): não recebe itens
		self::assertStringNotContainsString('C', $this->perm('ele1', ''));
	}

	/** #2–#7: escrita fora da própria equipe negada, conteúdo intacto, nada na lixeira. */
	public function testWritesOutsideTheTeamAreDenied(): void {
		$this->fixture();
		$before = $this->ownerHash(self::ARQ_FILE);
		self::assertSame(403, $this->put('ele1', $this->m("ARQ/{$this->tag}.txt"), 'x'));
		self::assertSame(403, $this->put('ele1', $this->m(self::ARQ_FILE), 'corrompido'));
		self::assertSame(403, $this->delete('ele1', $this->m(self::ARQ_FILE)));
		self::assertSame(403, $this->delete('ele1', $this->m('ARQ')));
		self::assertSame(403, $this->move('ele1', $this->m(self::ARQ_FILE), $this->m("ELE/{$this->tag}.ifc")));
		self::assertSame(403, $this->move('ele1', $this->m('ELE/quadro.txt'), $this->m("ARQ/{$this->tag}.txt")));
		self::assertSame(403, $this->copy('ele1', $this->m('ELE/quadro.txt'), $this->m("ARQ/{$this->tag}.txt")));
		self::assertSame(403, $this->mkcol('ele1', $this->m("ARQ/{$this->tag}")));
		self::assertSame(403, $this->mkcol('ele1', $this->m($this->tag)));
		self::assertSame($before, $this->ownerHash(self::ARQ_FILE));
		self::assertNotNull($this->ownerHash('ELE/quadro.txt'));
		self::assertNull($this->ownerHash("ARQ/{$this->tag}.txt"));
		self::assertNull($this->ownerHash("ELE/{$this->tag}.ifc"));
		self::assertNull($this->ownerHash($this->tag));
		// leitor1 (recebe o share, sem participação): só leitura em tudo
		self::assertSame(403, $this->put('leitor1', $this->m("ELE/{$this->tag}.txt"), 'x'));
		self::assertSame(403, $this->delete('leitor1', $this->m('ELE/quadro.txt')));
	}

	/** #5/#6 entre storages: home ↔ share. */
	public function testCrossStorageMoves(): void {
		$this->fixture();
		self::assertSame(201, $this->put('ele1', "{$this->tag}-home.txt", 'home'));
		self::assertSame(403, $this->move('ele1', "{$this->tag}-home.txt", $this->m("ARQ/{$this->tag}-home.txt")));
		self::assertSame(403, $this->copy('ele1', "{$this->tag}-home.txt", $this->m("ARQ/{$this->tag}-home.txt")));
		self::assertNull($this->ownerHash("ARQ/{$this->tag}-home.txt"));
		self::assertSame('home', $this->get('ele1', "{$this->tag}-home.txt"));
		$code = $this->move('ele1', $this->m(self::ARQ_FILE), "{$this->tag}-out.ifc");
		self::assertNotNull($this->ownerHash(self::ARQ_FILE), "MOVE para a home removeu o original (HTTP $code)");
		self::assertSame(403, $code);
	}

	/** #8: trabalho dentro da própria equipe; a pasta da equipe não sai do lugar. */
	public function testWorkInsideTheTeam(): void {
		$this->fixture();
		$base = $this->m("ELE/{$this->tag}");
		self::assertSame(201, $this->mkcol('ele1', $base));
		self::assertSame(201, $this->put('ele1', "$base/a.txt", 'v1'));
		self::assertSame(204, $this->put('ele1', "$base/a.txt", 'v2'));
		self::assertSame(201, $this->move('ele1', "$base/a.txt", "$base/b.txt"));
		self::assertSame(201, $this->copy('ele1', "$base/b.txt", "$base/c.txt"));
		self::assertSame(204, $this->delete('ele1', "$base/c.txt"));
		self::assertSame('v2', $this->get('arq1', $this->m("ELE/{$this->tag}/b.txt")));
		self::assertSame(403, $this->delete('ele1', $this->m('ELE')));
		self::assertSame(403, $this->move('ele1', $this->m('ELE'), $this->m('ELE2')));
		self::assertSame('dir', $this->ownerHash('ELE'));
		// e arq1 trabalha em ARQ, não em ELE
		self::assertSame(201, $this->put('arq1', $this->m("ARQ/{$this->tag}.txt"), 'a'));
		self::assertSame(403, $this->put('arq1', $this->m("ELE/{$this->tag}-a.txt"), 'a'));
	}

	/** #9: upload em partes para fora da equipe não deixa arquivo; dentro funciona. */
	public function testChunkedUpload(): void {
		$this->fixture();
		$this->chunked($this->m("ARQ/{$this->tag}.bin"), false);
		self::assertNull($this->ownerHash("ARQ/{$this->tag}.bin"));
		$this->chunked($this->m("ELE/{$this->tag}.bin"), true);
		self::assertSame(hash('sha256', str_repeat('a', 6 * 1024 * 1024) . str_repeat('b', 1024)), $this->ownerHash("ELE/{$this->tag}.bin"));
	}

	private function chunked(string $target, bool $expectOk): void {
		$c = $this->asUser('ele1');
		$dest = self::baseUrl() . '/' . $this->dav('ele1', $target);
		$up = 'remote.php/dav/uploads/ele1/' . $this->tag . ($expectOk ? 'ok' : 'no');
		self::assertSame(201, $c->request('MKCOL', $up, ['headers' => ['Destination' => $dest]])->getStatusCode());
		$c->request('PUT', "$up/00001", ['headers' => ['Destination' => $dest], 'body' => str_repeat('a', 6 * 1024 * 1024)]);
		$c->request('PUT', "$up/00002", ['headers' => ['Destination' => $dest], 'body' => str_repeat('b', 1024)]);
		$code = $c->request('MOVE', "$up/.file", ['headers' => ['Destination' => $dest]])->getStatusCode();
		if ($expectOk) {
			self::assertContains($code, [201, 204]);
		} else {
			self::assertSame(403, $code);
			$c->request('DELETE', $up);
		}
	}

	/** #10 e achado 3: nem link nem reshare, mesmo só leitura e mesmo na pasta da equipe. */
	public function testNoLinksNorReshares(): void {
		$this->fixture();
		foreach ([['ELE/quadro.txt', 3, 1], [self::ARQ_FILE, 3, 1], ['ELE', 0, 1]] as [$rel, $type, $perm]) {
			$params = ['path' => '/' . $this->m($rel), 'shareType' => $type, 'permissions' => $perm];
			if ($type === 0) {
				$params['shareWith'] = 'arq1';
			}
			$json = json_decode((string)$this->ocs('ele1', 'POST', 'apps/files_sharing/api/v1/shares', $params)->getBody(), true);
			self::assertNotSame(200, $json['ocs']['meta']['statuscode'] ?? 0, "compartilhamento de $rel foi aceito");
		}
	}

	/** Links e reshares feitos antes de ligar a máscara são listados ao ligar (achado 3). */
	public function testEnablingListsUnmaskedShares(): void {
		$p = $this->fixture(false);
		$json = json_decode((string)$this->ocs('ele1', 'POST', 'apps/files_sharing/api/v1/shares', [
			'path' => '/' . $this->m('ARQ'), 'shareType' => 3, 'permissions' => 15,
		])->getBody(), true);
		self::assertSame(200, $json['ocs']['meta']['statuscode'] ?? 0, 'sem a máscara o link deveria ser aceito');
		$t = new CommandTester(Server::get(ProjectMask::class));
		self::assertSame(0, $t->execute(['project' => $p->getCode(), '--enable' => true]));
		$out = $t->getDisplay();
		self::assertStringContainsString('#' . $json['ocs']['data']['id'] . ' link ele1', $out);
		self::assertStringContainsString('ARQ', $out);
		self::assertTrue(Server::get(AclService::class)->isEnabled(Server::get(ProjectMapper::class)->find($p->getId())));
		$this->ocs('ele1', 'DELETE', 'apps/files_sharing/api/v1/shares/' . $json['ocs']['data']['id']);
	}

	/** #13/#14: o dono não é mascarado; outro membro segue as próprias regras. */
	public function testOwnerIsNotMasked(): void {
		$this->fixture();
		$home = Server::get(ServiceAccount::class)->folder();
		$f = $home->get($this->path . '/ARQ');
		self::assertInstanceOf(Folder::class, $f);
		$f->newFile("{$this->tag}-dono.txt", 'dono');
		$f->get("{$this->tag}-dono.txt")->delete();
		self::assertNull($this->ownerHash("ARQ/{$this->tag}-dono.txt"));
	}

	/** #15: restaurar uma versão antiga de um arquivo de outra equipe é negado. */
	public function testRestoreOldVersionIsDenied(): void {
		$this->fixture();
		$home = Server::get(ServiceAccount::class)->folder();
		$dir = $home->get($this->path . '/ARQ');
		self::assertInstanceOf(Folder::class, $dir);
		$file = $dir->newFile("{$this->tag}-v.txt", 'versao-1');
		sleep(1);
		$file->putContent('versao-2');
		$list = $this->asUser('ele1')->request('PROPFIND', 'remote.php/dav/versions/ele1/versions/' . $file->getId(), ['headers' => ['Depth' => '1']]);
		self::assertSame(207, $list->getStatusCode());
		preg_match_all('#<d:href>([^<]+/versions/\d+/\d+)</d:href>#', (string)$list->getBody(), $vs);
		self::assertNotEmpty($vs[1], 'nenhuma versão listada para ele1');
		$code = $this->asUser('ele1')->request('MOVE', ltrim($vs[1][0], '/'), ['headers' => [
			'Destination' => self::baseUrl() . '/remote.php/dav/versions/ele1/restore/target',
		]])->getStatusCode();
		self::assertSame(hash('sha256', 'versao-2'), $this->ownerHash("ARQ/{$this->tag}-v.txt"), "restauração alterou o arquivo (HTTP $code)");
		self::assertNotContains($code, [201, 204]);
	}

	/**
	 * #11: cliente de sync (`nextcloudcmd`). Edições locais fora da equipe não chegam ao servidor;
	 * dentro da equipe, sim. Só roda com `BIMCDE_SYNC=1` (precisa do nextcloudcmd instalado).
	 */
	public function testSyncClient(): void {
		if (getenv('BIMCDE_SYNC') !== '1') {
			self::markTestSkipped('defina BIMCDE_SYNC=1 para rodar o cliente de sync');
		}
		$this->fixture();
		$dir = sys_get_temp_dir() . '/bimcde-sync-' . $this->tag;
		mkdir($dir . '/data', 0700, true);
		$sync = function () use ($dir): string {
			$cmd = sprintf('HOME=%s nextcloudcmd --non-interactive --user ele1 --password %s --path %s %s %s 2>&1',
				escapeshellarg($dir), escapeshellarg(self::password('ele1')), escapeshellarg('/' . $this->mount),
				escapeshellarg($dir . '/data'), escapeshellarg(self::baseUrl()));
			exec($cmd, $out);
			return implode("\n", $out);
		};
		try {
			$sync();
			self::assertFileExists("$dir/data/ARQ/modelo.ifc");
			$before = $this->ownerHash(self::ARQ_FILE);
			@chmod("$dir/data/ARQ/modelo.ifc", 0600);
			file_put_contents("$dir/data/ARQ/modelo.ifc", 'editado localmente');
			@chmod("$dir/data/ARQ", 0700);
			@file_put_contents("$dir/data/ARQ/novo-local.txt", 'novo');
			file_put_contents("$dir/data/ELE/sync-ele.txt", 'ok');
			$log = $sync();
			fwrite(STDERR, "\n#11 nextcloudcmd (trechos):\n" . implode("\n", array_filter(explode("\n", $log), static fn (string $l): bool => (bool)preg_match('/not allowed|restor|conflict|read-only|error/i', $l))) . "\n");
			self::assertSame($before, $this->ownerHash(self::ARQ_FILE), 'o servidor mudou');
			self::assertNull($this->ownerHash('ARQ/novo-local.txt'));
			self::assertSame(hash('sha256', 'ok'), $this->ownerHash('ELE/sync-ele.txt'));
		} finally {
			exec('chmod -R u+rwX ' . escapeshellarg($dir) . ' && rm -rf ' . escapeshellarg($dir));
		}
	}

	// ---- casos novos da 1.6 ---------------------------------------------------------------

	/** Dois papéis somam; participação de grupo do NC vale. */
	public function testTwoRolesAndGroupParticipation(): void {
		$this->fixture();
		self::assertSame(201, $this->put('hid1', $this->m("HID/{$this->tag}.txt"), 'h'));
		self::assertSame(201, $this->put('hid1', $this->m("ELE/{$this->tag}-h.txt"), 'h'));
		self::assertSame(403, $this->put('hid1', $this->m("ARQ/{$this->tag}-h.txt"), 'h'));
		self::assertSame(201, $this->put('est1', $this->m("EST/{$this->tag}.txt"), 'e'));
		self::assertSame(403, $this->put('est1', $this->m("ELE/{$this->tag}-e.txt"), 'e'));
	}

	/** Participação encerrada vale na requisição seguinte. */
	public function testEndingParticipationAppliesOnNextRequest(): void {
		$p = $this->fixture();
		self::assertSame(201, $this->put('hid1', $this->m("ELE/{$this->tag}-1.txt"), '1'));
		$ele = $this->team($p, 'ELE');
		foreach (Server::get(ProjectAccessService::class)->memberships('hid1', $p->getId()) as $m) {
			if ($m->getTeamId() === $ele) {
				Server::get(MemberService::class)->end($m->getId(), 'test', 'teste');
			}
		}
		self::assertSame(403, $this->put('hid1', $this->m("ELE/{$this->tag}-2.txt"), '2'));
		self::assertSame(201, $this->put('hid1', $this->m("HID/{$this->tag}-2.txt"), '2'));
	}

	/** Renomear a pasta da obra (dono) ou a montagem (destinatário) não desfaz a máscara. */
	public function testRenamesKeepTheMask(): void {
		$this->fixture();
		$home = Server::get(ServiceAccount::class)->folder();
		$home->get($this->path)->move($home->getPath() . '/' . $this->path . '-ren');
		$this->path .= '-ren';
		self::assertSame(403, $this->put('ele1', $this->m("ARQ/{$this->tag}.txt"), 'x'));
		self::assertSame(201, $this->put('ele1', $this->m("ELE/{$this->tag}.txt"), 'x'));
		// o destinatário move a montagem para outro nome
		$newMount = $this->mount . '-meu';
		self::assertSame(201, $this->move('ele1', $this->mount, $newMount));
		$old = $this->mount;
		$this->mount = $newMount;
		try {
			self::assertSame(403, $this->put('ele1', $this->m("ARQ/{$this->tag}-2.txt"), 'x'));
			self::assertSame(201, $this->put('ele1', $this->m("ELE/{$this->tag}-2.txt"), 'x'));
		} finally {
			$this->move('ele1', $newMount, $old);
			$this->mount = $old;
		}
	}

	/** Share de uma pasta acima da obra: a obra fica protegida; o resto do share, não. */
	public function testShareOfAParentFolder(): void {
		$this->fixture();
		$home = Server::get(ServiceAccount::class)->folder();
		// pasta-mãe própria do teste: P<hex>/<obra>, para não compartilhar "Obras"
		$parentName = 'P' . strtoupper($this->tag);
		$parent = $home->newFolder('Obras/' . $parentName);
		$home->get($this->path)->move($parent->getPath() . '/' . basename($this->path));
		$this->path = 'Obras/' . $parentName . '/' . basename($this->path);
		$this->tmpShares[] = $this->shareFolder($parent, IShare::TYPE_USER, 'arq1');
		try {
			$obra = $parentName . '/' . basename($this->path);
			self::assertSame(403, $this->delete('arq1', $obra), 'a pasta da obra não pode ser apagada');
			self::assertSame(403, $this->move('arq1', $obra, $parentName . '/outra'), 'nem renomeada');
			self::assertSame(403, $this->put('arq1', "$obra/ELE/{$this->tag}.txt", 'x'));
			self::assertSame(201, $this->put('arq1', "$obra/ARQ/{$this->tag}.txt", 'x'));
			// fora da obra, dentro do mesmo share: livre
			self::assertSame(201, $this->put('arq1', "$parentName/{$this->tag}-livre.txt", 'x'));
			self::assertSame(204, $this->delete('arq1', "$parentName/{$this->tag}-livre.txt"));
			$perm = $this->propfindPermissions('arq1', $obra);
			self::assertNotNull($perm, 'arq1 não vê a pasta da obra');
			foreach (['D', 'N', 'V', 'R', 'C', 'K'] as $b) {
				self::assertStringNotContainsString($b, $perm, "pasta da obra não pode ter $b (tem $perm)");
			}
		} finally {
			$home->get($this->path)->move($home->getPath() . '/Obras/' . basename($this->path));
			$this->path = 'Obras/' . basename($this->path);
			$home->get('Obras/' . $parentName)->delete();
		}
	}

	/** Regra fina por `acl:set`; desligar a máscara volta às permissões do share (fail-open, R-11). */
	public function testRulesAndDisable(): void {
		$p = $this->fixture();
		$home = Server::get(ServiceAccount::class)->folder();
		$home->get($this->path . '/ARQ')->newFolder('Coord');
		self::assertSame(403, $this->put('ele1', $this->m("ARQ/Coord/{$this->tag}.txt"), 'x'));
		$t = new CommandTester(Server::get(AclSet::class));
		self::assertSame(0, $t->execute(['project' => $p->getCode(), 'subject' => 'team:ELE', 'path' => 'ARQ/Coord', 'permissions' => 'rwc']));
		self::assertSame(201, $this->put('ele1', $this->m("ARQ/Coord/{$this->tag}.txt"), 'x'));
		self::assertSame(403, $this->delete('ele1', $this->m("ARQ/Coord/{$this->tag}.txt")), 'sem d');
		$l = new CommandTester(Server::get(AclList::class));
		self::assertSame(0, $l->execute(['project' => $p->getCode(), '--json' => true]));
		$json = json_decode($l->getDisplay(), true);
		self::assertTrue($json['mask']);
		self::assertContains(['subject' => 'team:ELE', 'path' => 'ARQ/Coord', 'permissions' => 'rwc'], $json['rules']);
		self::assertSame(0, $t->execute(['project' => $p->getCode(), 'subject' => 'team:ELE', 'path' => 'ARQ/Coord', '--remove' => true]));
		self::assertSame(403, $this->put('ele1', $this->m("ARQ/Coord/{$this->tag}-2.txt"), 'x'));
		// erros de uso
		self::assertSame(1, $t->execute(['project' => $p->getCode(), 'subject' => 'team:XXX', 'path' => 'ARQ', 'permissions' => 'r']));
		self::assertSame(1, $t->execute(['project' => $p->getCode(), 'subject' => 'chefe', 'path' => 'ARQ', 'permissions' => 'r']));
		self::assertSame(1, $t->execute(['project' => $p->getCode(), 'subject' => 'team:ELE', 'path' => '../x', 'permissions' => 'r']));
		self::assertSame(1, $t->execute(['project' => $p->getCode(), 'subject' => 'team:ELE', 'path' => 'ARQ', 'permissions' => 'rx']));
		self::assertSame(1, $t->execute(['project' => $p->getCode(), 'subject' => 'team:ELE', 'path' => 'ARQ', '--remove' => true]));

		$m = new CommandTester(Server::get(ProjectMask::class));
		self::assertSame(0, $m->execute(['project' => $p->getCode(), '--disable' => true]));
		self::assertSame(201, $this->put('ele1', $this->m("ARQ/{$this->tag}-livre.txt"), 'x'), 'sem a máscara valem as permissões do share');
		self::assertSame(0, $m->execute(['project' => $p->getCode(), '--enable' => true]));
		self::assertSame(403, $this->put('ele1', $this->m("ARQ/{$this->tag}-2.txt"), 'x'));
		self::assertSame(1, $m->execute(['project' => $p->getCode(), '--enable' => true, '--disable' => true]));
	}

	/**
	 * Revisão N3 da fase 1 (M2): uma regra restritiva numa subpasta não pode ser contornada
	 * renomeando ou excluindo a pasta acima dela.
	 */
	public function testRestrictiveRuleCannotBeEscapedByRenamingTheParent(): void {
		$p = $this->fixture();
		$home = Server::get(ServiceAccount::class)->folder();
		$home->get($this->path . '/ELE')->newFolder('Projeto')->newFolder('Emitidos');
		$t = new CommandTester(Server::get(AclSet::class));
		self::assertSame(0, $t->execute(['project' => $p->getCode(), 'subject' => 'team:ELE', 'path' => 'ELE/Projeto/Emitidos', 'permissions' => 'r']));
		self::assertSame(403, $this->put('ele1', $this->m("ELE/Projeto/Emitidos/{$this->tag}.txt"), 'x'));
		self::assertSame(201, $this->put('ele1', $this->m("ELE/Projeto/{$this->tag}.txt"), 'x'), 'o resto da pasta continua editável');
		self::assertSame(403, $this->move('ele1', $this->m('ELE/Projeto'), $this->m('ELE/Outro')), 'renomear a pasta-mãe escaparia da regra');
		self::assertSame(403, $this->delete('ele1', $this->m('ELE/Projeto')));
		self::assertTrue($home->nodeExists($this->path . '/ELE/Projeto/Emitidos'));
		self::assertSame(403, $this->put('ele1', $this->m("ELE/Projeto/Emitidos/{$this->tag}-2.txt"), 'x'));
	}

	/** Obra encerrada: tudo só leitura, inclusive para a própria equipe. */
	public function testClosedProjectIsReadOnly(): void {
		$p = $this->fixture();
		$mapper = Server::get(ProjectMapper::class);
		$p->setStatus(Project::STATUS_CLOSED);
		$mapper->update($p);
		try {
			self::assertSame(403, $this->put('ele1', $this->m("ELE/{$this->tag}.txt"), 'x'));
		} finally {
			$p->setStatus(Project::STATUS_ACTIVE);
			$mapper->update($p);
		}
		self::assertSame(201, $this->put('ele1', $this->m("ELE/{$this->tag}.txt"), 'x'));
	}

	/** Uma obra ISO não aceita máscara nem regras. */
	public function testIsoProjectRejectsMask(): void {
		$iso = $this->createProject();
		$m = new CommandTester(Server::get(ProjectMask::class));
		self::assertSame(1, $m->execute(['project' => $iso->getCode(), '--enable' => true]));
		$t = new CommandTester(Server::get(AclSet::class));
		self::assertSame(1, $t->execute(['project' => $iso->getCode(), 'subject' => 'team:ELE', 'path' => 'WIP', 'permissions' => 'r']));
	}

	// ---- segunda linha de defesa e simulador -----------------------------------------------

	/** Sonda direta no storage da montagem (sem DAV/View): toda escrita negada pelo wrapper. */
	public function testDirectStorageProbe(): void {
		$this->fixture();
		$this->freshFilesystem();
		// pelo fileid: força a montagem completa (por caminho, o NC só monta o que já está na
		// tabela oc_mounts, que ainda não conhece o share recém-criado)
		$node = Server::get(IRootFolder::class)->getUserFolder('ele1')->getFirstNodeById((int)$this->project?->getRootFileid());
		self::assertNotNull($node, 'ele1 não vê a pasta da obra');
		$storage = $node->getStorage();
		self::assertSame('', $node->getInternalPath(), 'a pasta da obra deveria ser a raiz da montagem');
		self::assertTrue($storage->instanceOfStorage(PermissionMaskWrapper::class), 'montagem sem a máscara');
		$home = Server::get(IRootFolder::class)->getUserFolder('ele1')->getStorage();
		$before = $this->ownerHash(self::ARQ_FILE);
		$ops = [
			'file_put_contents novo' => fn () => $storage->file_put_contents("ARQ/{$this->tag}.txt", 'x'),
			'file_put_contents existente' => fn () => $storage->file_put_contents(self::ARQ_FILE, 'x'),
			'fopen w' => fn () => $storage->fopen(self::ARQ_FILE, 'w'),
			'fopen a' => fn () => $storage->fopen(self::ARQ_FILE, 'a'),
			'touch' => fn () => $storage->touch("ARQ/{$this->tag}.txt"),
			'mkdir' => fn () => $storage->mkdir("ARQ/{$this->tag}"),
			'unlink' => fn () => $storage->unlink(self::ARQ_FILE),
			'rmdir' => fn () => $storage->rmdir('ARQ'),
			'rename para ELE' => fn () => $storage->rename(self::ARQ_FILE, "ELE/{$this->tag}.ifc"),
			'rename de ELE' => fn () => $storage->rename('ELE/quadro.txt', "ARQ/{$this->tag}.txt"),
			'rename da pasta ELE' => fn () => $storage->rename('ELE', 'ELE2'),
			'copy' => fn () => $storage->copy('ELE/quadro.txt', "ARQ/{$this->tag}.txt"),
			'writeStream' => fn () => $storage->writeStream("ARQ/{$this->tag}.txt", self::stream()),
			'copyFromStorage' => fn () => $storage->copyFromStorage($home, '', "ARQ/{$this->tag}"),
			'moveFromStorage' => fn () => $storage->moveFromStorage($home, "{$this->tag}-nada", "ARQ/{$this->tag}"),
			'raiz: novo arquivo' => fn () => $storage->file_put_contents("{$this->tag}.txt", 'x'),
		];
		foreach ($ops as $name => $op) {
			try {
				$op();
				self::fail("$name não foi negado");
			} catch (ForbiddenException) {
				// esperado
			}
		}
		self::assertSame($before, $this->ownerHash(self::ARQ_FILE));
		self::assertSame('dir', $this->ownerHash('ELE'));
		self::assertNotNull($this->ownerHash('ELE/quadro.txt'));
		// controle positivo: dentro de ELE funciona
		self::assertNotFalse($storage->file_put_contents("ELE/{$this->tag}.txt", 'ok'));
		self::assertTrue($storage->unlink("ELE/{$this->tag}.txt"));
		self::assertSame(1, $storage->getPermissions('ARQ'));
		self::assertSame(1 | 4, $storage->getPermissions('ELE'));
	}

	/** O simulador mostra a máscara ativa e a permissão efetiva já mascarada. */
	public function testAccessCheckShowsTheMask(): void {
		$p = $this->fixture();
		$this->freshFilesystem();
		$r = Server::get(AccessCheckService::class)->explain('ele1', $p, self::ARQ_FILE);
		self::assertTrue($r['layer2_active']);
		self::assertSame(1, $r['effective']);
		self::assertSame(1, $r['layer2']);
		$r = Server::get(AccessCheckService::class)->explain('ele1', $p, 'ELE/quadro.txt');
		self::assertSame(1 | 2 | 8, $r['effective'] & 15, 'arquivo: ler, alterar, excluir (criar não se aplica a arquivo)');
	}

	/**
	 * #17 (desempenho): PROPFIND Depth 1 numa pasta com 500 itens, como ele1, com a máscara
	 * desligada e ligada (mediana de 10 execuções, depois de 2 de aquecimento). Só roda com
	 * `BIMCDE_PERF=1` (mede tempo, depende da máquina); o resultado vai para o test-report.
	 */
	public function testPropfindOverhead(): void {
		if (getenv('BIMCDE_PERF') !== '1') {
			self::markTestSkipped('defina BIMCDE_PERF=1 para medir');
		}
		$p = $this->fixture(false);
		$home = Server::get(ServiceAccount::class)->folder();
		$big = $home->get($this->path . '/ARQ');
		self::assertInstanceOf(Folder::class, $big);
		for ($i = 0; $i < 499; $i++) {
			$big->newFile(sprintf('f%03d.txt', $i), 'x');
		}
		$median = function (): float {
			$client = $this->asUser('ele1');
			$url = $this->dav('ele1', $this->m('ARQ'));
			$body = '<?xml version="1.0"?><d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns"><d:prop><d:getetag/><oc:permissions/><d:getcontentlength/></d:prop></d:propfind>';
			$t = [];
			for ($i = 0; $i < 12; $i++) {
				$start = hrtime(true);
				$res = $client->request('PROPFIND', $url, ['headers' => ['Depth' => '1'], 'body' => $body]);
				$ms = (hrtime(true) - $start) / 1e6;
				self::assertSame(207, $res->getStatusCode());
				self::assertSame(501, substr_count((string)$res->getBody(), '<d:response>'));
				if ($i >= 2) {
					$t[] = $ms;
				}
			}
			sort($t);
			return ($t[4] + $t[5]) / 2;
		};
		$off = $median();
		Server::get(AclService::class)->setEnabled($p, true, 'test');
		$on = $median();
		fwrite(STDERR, sprintf("\n#17 PROPFIND Depth 1, 500 itens: sem máscara %.1f ms, com máscara %.1f ms (%+.1f%%)\n", $off, $on, ($on / $off - 1) * 100));
		self::assertStringNotContainsString('W', $this->perm('ele1', 'ARQ/f000.txt'), 'a máscara deveria estar valendo');
	}

	/** Esquece o sistema de arquivos montado neste processo (as montagens ficam em cache; LESSONS 1.4). */
	private function freshFilesystem(): void {
		\OC_Util::tearDownFS();
		Server::get(ProjectMountResolver::class)->reset();
		Server::get(ProjectAccessService::class)->clearCache();
	}

	/** @return resource */
	private static function stream() {
		$s = fopen('php://memory', 'r+');
		fwrite($s, 'x');
		rewind($s);
		return $s;
	}
}
