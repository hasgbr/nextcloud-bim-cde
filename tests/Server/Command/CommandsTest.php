<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Server\Command;

use OCA\BimCde\Command\AccessCheck;
use OCA\BimCde\Command\MemberAdd;
use OCA\BimCde\Command\MemberList;
use OCA\BimCde\Command\MemberRemove;
use OCA\BimCde\Command\ProjectCreate;
use OCA\BimCde\Command\ProjectList;
use OCA\BimCde\Command\Repair;
use OCA\BimCde\Command\TeamAdd;
use OCA\BimCde\Db\AuditEntryMapper;
use OCA\BimCde\Db\MemberMapper;
use OCA\BimCde\Db\ProjectShareMapper;
use OCA\BimCde\Db\TeamMapper;
use OCA\BimCde\Service\ManagedGroups;
use OCA\BimCde\Service\ServiceAccount;
use OCA\BimCde\Tests\Integration\IntegrationTestCase;
use OCA\BimCde\Tests\Server\CreatesProjects;
use OCP\Files\Folder;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\Server;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Etapa 1.4: comandos `occ bimcde:*` contra a instância real (container do NC, contas do seed).
 *
 * As montagens vistas pelos membros são conferidas pelo WebDAV (outro processo): no mesmo processo,
 * o Nextcloud guarda em cache as montagens de um usuário já inicializado.
 *
 * Cobre saída e código de saída de cada comando, a explicação do access:check comparada com o
 * que o Nextcloud de fato concede, e o repair: o dry-run não altera nada (estado comparado antes
 * e depois) e o reparo restaura cada tipo de dano.
 */
class CommandsTest extends IntegrationTestCase {
	use CreatesProjects;

	protected function tearDown(): void {
		$this->cleanupProjects();
	}

	/** @param array<string, mixed> $input */
	private static function exec(string $class, array $input): CommandTester {
		$tester = new CommandTester(Server::get($class));
		$tester->execute($input);
		return $tester;
	}

	/** @return list<string> */
	private static function groupUsers(string $gid): array {
		$g = Server::get(IGroupManager::class)->get($gid);
		self::assertNotNull($g, "grupo $gid ausente");
		return array_map(static fn ($u) => $u->getUID(), array_values($g->searchUsers('')));
	}

	public function testProjectTeamAndMemberCommands(): void {
		$code = self::code();
		$t = self::exec(ProjectCreate::class, ['code' => $code, 'name' => 'Obra via occ', '--description' => 'teste']);
		self::assertSame(Command::SUCCESS, $t->getStatusCode(), $t->getDisplay());
		$p = $this->track($code);
		self::assertStringContainsString($code, $t->getDisplay());
		self::assertSame('Obra via occ', $p->getName());

		// código repetido, template inexistente e código inválido: saída 1, mensagem, nada criado
		self::assertSame(Command::FAILURE, self::exec(ProjectCreate::class, ['code' => $code, 'name' => 'X'])->getStatusCode());
		$bad = self::exec(ProjectCreate::class, ['code' => self::code(), 'name' => 'X', '--template' => 'nao-existe']);
		self::assertSame(Command::FAILURE, $bad->getStatusCode());
		self::assertSame(Command::FAILURE, self::exec(ProjectCreate::class, ['code' => 'a b', 'name' => 'X'])->getStatusCode());

		$t = self::exec(TeamAdd::class, ['project' => $code, 'team' => 'MEC', 'name' => 'Mecânica', '--organization' => 'Empresa Exemplo']);
		self::assertSame(Command::SUCCESS, $t->getStatusCode(), $t->getDisplay());
		$mec = Server::get(TeamMapper::class)->findByProjectAndCode($p->getId(), 'MEC');
		self::assertSame('Empresa Exemplo', $mec->getOrganization());
		self::assertSame(Command::FAILURE, self::exec(TeamAdd::class, ['project' => $code, 'team' => 'MEC', 'name' => 'De novo'])->getStatusCode());
		self::assertSame(Command::FAILURE, self::exec(TeamAdd::class, ['project' => 'NAOEXISTE', 'team' => 'X', 'name' => 'X'])->getStatusCode());

		$ok = [
			['principal' => 'ele1', 'role' => 'team_member', '--team' => 'ELE'],
			['principal' => 'user:ele1', 'role' => 'reader'],
			['principal' => 'group:legado-todos', 'role' => 'reader'],
			['principal' => 'coord1', 'role' => 'lead'],
		];
		foreach ($ok as $args) {
			$t = self::exec(MemberAdd::class, ['project' => $code] + $args);
			self::assertSame(Command::SUCCESS, $t->getStatusCode(), $t->getDisplay());
		}
		$fail = [
			['principal' => 'ele1', 'role' => 'chefe'],                       // papel inválido
			['principal' => 'ele1', 'role' => 'team_member'],                 // sem equipe
			['principal' => 'ele1', 'role' => 'team_member', '--team' => 'XYZ'], // equipe inexistente
			['principal' => 'ninguem-' . bin2hex(random_bytes(3)), 'role' => 'reader'],
			['principal' => 'cde', 'role' => 'reader'],                       // conta de serviço
			['principal' => 'group:' . ManagedGroups::members($p->getId()), 'role' => 'reader'],
			['principal' => 'ele1', 'role' => 'team_member', '--team' => 'ELE'], // duplicada
		];
		foreach ($fail as $args) {
			$t = self::exec(MemberAdd::class, ['project' => $code] + $args);
			self::assertSame(Command::FAILURE, $t->getStatusCode(), json_encode($args) . ': ' . $t->getDisplay());
		}
		self::assertContains('ele1', self::groupUsers(ManagedGroups::team($p->getId(), 'ELE')));

		$list = self::exec(MemberList::class, ['project' => $code])->getDisplay();
		self::assertStringContainsString('group:legado-todos', $list);
		self::assertStringContainsString('ELE', $list);

		// duas participações: exige --role; com ele, encerra só a escolhida
		$t = self::exec(MemberRemove::class, ['project' => $code, 'principal' => 'ele1']);
		self::assertSame(Command::FAILURE, $t->getStatusCode());
		self::assertStringContainsString('--role', $t->getDisplay());
		$t = self::exec(MemberRemove::class, ['project' => $code, 'principal' => 'ele1', '--role' => 'team_member', '--reason' => 'fim do contrato']);
		self::assertSame(Command::SUCCESS, $t->getStatusCode(), $t->getDisplay());
		self::assertNotContains('ele1', self::groupUsers(ManagedGroups::team($p->getId(), 'ELE')));
		self::assertSame(Command::FAILURE, self::exec(MemberRemove::class, ['project' => $code, 'principal' => 'ele1', '--role' => 'team_member'])->getStatusCode());

		// motivo obrigatório também no occ
		$t = self::exec(MemberRemove::class, ['project' => $code, 'principal' => 'ele1', '--role' => 'reader']);
		self::assertSame(Command::FAILURE, $t->getStatusCode());
		self::assertStringContainsString('--reason', $t->getDisplay());

		$all = self::exec(MemberList::class, ['project' => $code, '--all' => true])->getDisplay();
		self::assertStringContainsString('fim do contrato', $all);
		$ended = array_values(array_filter(Server::get(MemberMapper::class)->findByProject($p->getId()), static fn ($m) => $m->getEndedAt() !== null));
		self::assertCount(1, $ended);
		self::assertSame('occ', $ended[0]->getEndedBy());

		$json = json_decode(self::exec(ProjectList::class, ['--json' => true])->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
		$row = array_values(array_filter($json, static fn ($r) => $r['code'] === $code))[0] ?? null;
		self::assertNotNull($row);
		self::assertSame('ARQ,EST,ELE,HID,MEC', $row['teams']);
		self::assertSame(3, $row['members']);
		self::assertStringContainsString($code, self::exec(ProjectList::class, [])->getDisplay());

		// trava do último administrador: com dois, um sai; o que sobra não
		foreach (['arq1', 'coord1'] as $u) {
			self::assertSame(Command::SUCCESS, self::exec(MemberAdd::class, ['project' => $code, 'principal' => $u, 'role' => 'admin'])->getStatusCode());
		}
		$t = self::exec(MemberRemove::class, ['project' => $code, 'principal' => 'arq1', '--role' => 'admin', '--reason' => 'troca de gestor']);
		self::assertSame(Command::SUCCESS, $t->getStatusCode(), $t->getDisplay());
		$t = self::exec(MemberRemove::class, ['project' => $code, 'principal' => 'coord1', '--role' => 'admin', '--reason' => 'saindo']);
		self::assertSame(Command::FAILURE, $t->getStatusCode(), $t->getDisplay());
		self::assertStringContainsString('admin', strtolower($t->getDisplay()));

		$actions = array_map(static fn ($e) => $e->getAction() . '/' . $e->getActorUid(), Server::get(AuditEntryMapper::class)->findByProject($p->getId(), 100));
		self::assertContains('project.created/occ', $actions);
		self::assertContains('team.created/occ', $actions);
		self::assertContains('member.ended/occ', $actions);
	}

	public function testAccessCheckMatchesNextcloud(): void {
		$p = $this->createProject();
		$code = $p->getCode();
		self::assertSame(0, self::exec(MemberAdd::class, ['project' => $code, 'principal' => 'ele1', 'role' => 'team_member', '--team' => 'ELE'])->getStatusCode());
		// Testes anteriores no mesmo processo (ex.: `purgeStale`, que resolve arquivos por todas as
		// montagens) deixam o sistema de arquivos de ele1 montado sem os shares desta obra nova. Em
		// produção cada requisição ou comando monta tudo do zero.
		\OC_Util::tearDownFS();
		$check = static function (string $user, string $path) use ($code): array {
			$t = self::exec(AccessCheck::class, ['user' => $user, 'project' => $code, 'path' => $path, '--json' => true]);
			self::assertSame(Command::SUCCESS, $t->getStatusCode(), $t->getDisplay());
			return json_decode($t->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
		};

		$wip = $check('ele1', 'WIP/ELE');
		self::assertSame(['team_member@ELE'], $wip['memberships']);
		self::assertSame(15, $wip['effective'] & 15, 'WIP da própria equipe: RUCD');
		self::assertSame("/CDE/$code – Em andamento – ELE", $wip['user_path']);
		self::assertTrue($wip['shares'][0]['member']);

		$other = $check('ele1', 'WIP/ARQ');
		self::assertNull($other['effective'], 'WIP de outra equipe: sem acesso');
		self::assertFalse($other['shares'][0]['member']);

		$shared = $check('ele1', '/Obra//01_COMPARTILHADO/ELE/');
		self::assertSame('Obra/01_COMPARTILHADO/ELE', $shared['path'], 'caminho normalizado');
		self::assertSame(1, $shared['effective'], 'Compartilhado: só leitura');
		self::assertTrue($shared['structural']);
		self::assertFalse($shared['layer2_active']);

		$out = $check('externo1', 'Obra');
		self::assertSame([], $out['memberships']);
		self::assertNull($out['effective']);

		$text = self::exec(AccessCheck::class, ['user' => 'ele1', 'project' => $code, 'path' => 'WIP/ELE'])->getDisplay();
		self::assertStringContainsString('team_member@ELE', $text);
		self::assertStringContainsString('GDNVCK', $text);

		self::assertSame(Command::FAILURE, self::exec(AccessCheck::class, ['user' => 'ele1', 'project' => $code, 'path' => 'Obra/../WIP'])->getStatusCode());
		self::assertSame(Command::FAILURE, self::exec(AccessCheck::class, ['user' => 'ninguem-x', 'project' => $code])->getStatusCode());
	}

	/**
	 * Estado observável da obra, para comparar antes e depois do dry-run.
	 *
	 * @return array<string, mixed>
	 */
	private function snapshot(int $pid, string $code): array {
		$groups = [];
		foreach (Server::get(IGroupManager::class)->search(ManagedGroups::PREFIX . $pid . '-') as $g) {
			$uids = array_map(static fn ($u) => $u->getUID(), array_values($g->searchUsers('')));
			sort($uids);
			$groups[$g->getGID()] = $uids;
		}
		ksort($groups);
		$shares = [];
		foreach (Server::get(IShareManager::class)->getSharesBy('cde', IShare::TYPE_GROUP, null, true, -1) as $s) {
			if (str_starts_with($s->getSharedWith(), ManagedGroups::PREFIX . $pid . '-')) {
				$shares[] = $s->getId() . ':' . $s->getSharedWith() . ':' . $s->getPermissions() . ':' . $s->getNodeId();
			}
		}
		sort($shares);
		$rows = array_map(static fn ($r) => json_encode($r), Server::get(ProjectShareMapper::class)->findByProject($pid));
		sort($rows);
		$root = Server::get(ServiceAccount::class)->folder()->get("CDE/$code");
		self::assertInstanceOf(Folder::class, $root);
		$folders = [];
		$walk = static function (Folder $f, string $prefix) use (&$walk, &$folders): void {
			foreach ($f->getDirectoryListing() as $n) {
				if ($n instanceof Folder) {
					$folders[] = $prefix . $n->getName();
					$walk($n, $prefix . $n->getName() . '/');
				}
			}
		};
		$walk($root, '');
		sort($folders);
		return [
			'groups' => $groups,
			'shares' => $shares,
			'rows' => $rows,
			'folders' => $folders,
			'arq1_home' => $this->listing('arq1'),
			'audit' => count(Server::get(AuditEntryMapper::class)->findByProject($pid, 1000)),
		];
	}

	public function testRepairDryRunAndFix(): void {
		$p = $this->createProject();
		$pid = $p->getId();
		$code = $p->getCode();
		foreach ([['ele1', 'team_member', 'ELE'], ['arq1', 'team_member', 'ARQ'], ['coord1', 'lead', null]] as [$u, $r, $team]) {
			self::assertSame(0, self::exec(MemberAdd::class, ['project' => $code, 'principal' => $u, 'role' => $r] + ($team !== null ? ['--team' => $team] : []))->getStatusCode());
		}
		$t = self::exec(Repair::class, ['project' => $code]);
		self::assertSame(Command::SUCCESS, $t->getStatusCode());
		self::assertStringContainsString("$code: OK", $t->getDisplay(), 'obra recém-criada está íntegra');

		// danos: share apagado, permissões alteradas, grupo apagado, membro removido e estranho
		// adicionado por fora, pasta estrutural apagada, montagem movida pelo membro
		$sm = Server::get(IShareManager::class);
		$gm = Server::get(IGroupManager::class);
		$um = Server::get(IUserManager::class);
		// o grupo gerenciado apagado é recriado, com o share, na hora pelo ProjectLifecycleListener
		// (1.9); por isso é apagado antes dos demais danos, que o reparo automático não deve desfazer
		$gm->get(ManagedGroups::team($pid, 'HID'))?->delete();
		self::assertTrue($gm->groupExists(ManagedGroups::team($pid, 'HID')), 'grupo recriado na hora');
		foreach (Server::get(ProjectShareMapper::class)->findByProject($pid) as $row) {
			try {
				$s = $sm->getShareById('ocinternal:' . $row->getNcShareId());
			} catch (\OCP\Share\Exceptions\ShareNotFound) {
				continue; // o share do grupo apagado já foi removido pelo Nextcloud
			}
			if ($row->getKind() === 'root') {
				$sm->deleteShare($s);
			} elseif ($row->getKind() === 'published') {
				$s->setPermissions(31);
				$sm->updateShare($s);
			}
		}
		$gm->get(ManagedGroups::team($pid, 'ELE'))?->removeUser($um->get('ele1'));
		$gm->get(ManagedGroups::members($pid))?->addUser($um->get('externo1'));
		Server::get(ServiceAccount::class)->folder()->get("CDE/$code/Obra/03_ARQUIVADO/EST")->delete();
		$moved = 'Movida-' . $code;
		self::assertSame(201, $this->move('arq1', "CDE/$code – Em andamento – ARQ", $moved));

		$before = $this->snapshot($pid, $code);
		$dry = self::exec(Repair::class, ['project' => $code, '--dry-run' => true]);
		self::assertSame(Command::SUCCESS, $dry->getStatusCode());
		self::assertSame($before, $this->snapshot($pid, $code), 'dry-run não pode alterar nada');
		$out = $dry->getDisplay();
		foreach (['Obra/03_ARQUIVADO/EST', '"root"', '"published"', ManagedGroups::team($pid, 'ELE') . ':ele1', ManagedGroups::members($pid) . ':externo1', $moved] as $needle) {
			self::assertStringContainsString($needle, $out);
		}

		$fix = self::exec(Repair::class, ['project' => $code]);
		self::assertSame(Command::SUCCESS, $fix->getStatusCode(), $fix->getDisplay());
		$after = $this->snapshot($pid, $code);
		self::assertContains('Obra/03_ARQUIVADO/EST', $after['folders']);
		self::assertArrayHasKey(ManagedGroups::team($pid, 'HID'), $after['groups']);
		self::assertContains('ele1', $after['groups'][ManagedGroups::team($pid, 'ELE')]);
		self::assertNotContains('externo1', $after['groups'][ManagedGroups::members($pid)]);
		self::assertCount(1, array_filter($after['shares'], static fn ($s) => str_contains($s, ':' . ManagedGroups::readers($pid) . ':1:')), 'publicado de volta a só leitura');
		self::assertCount(1, array_filter($after['shares'], static fn ($s) => str_contains($s, ':' . ManagedGroups::members($pid) . ':')), 'share da raiz recriado');
		$audit = array_map(static fn ($e) => $e->getAction(), Server::get(AuditEntryMapper::class)->findByProject($pid, 100));
		self::assertContains('project.repaired', $audit);

		// o share recriado aparece no lugar padrão para quem já estava no grupo
		self::assertContains("$code – CDE", $this->listing('ele1', 'CDE') ?? []);
		// a montagem movida pelo membro só é avisada...
		$again = self::exec(Repair::class, ['project' => $code]);
		self::assertStringContainsString($moved, $again->getDisplay());
		self::assertContains($moved, $this->listing('arq1') ?? []);
		// ...e só volta ao lugar com --fix-mounts
		self::assertSame(Command::SUCCESS, self::exec(Repair::class, ['project' => $code, '--fix-mounts' => true])->getStatusCode());
		self::assertNotContains($moved, $this->listing('arq1') ?? []);
		self::assertContains("$code – Em andamento – ARQ", $this->listing('arq1', 'CDE') ?? []);
		self::assertStringContainsString("$code: OK", self::exec(Repair::class, ['project' => $code])->getDisplay());
	}

	public function testRealOccBinary(): void {
		$occ = '/var/www/nextcloud/occ';
		exec('php ' . escapeshellarg($occ) . ' bimcde:repair --help 2>&1', $out, $rc);
		self::assertSame(0, $rc, implode("\n", $out));
		self::assertStringContainsString('--dry-run', implode("\n", $out));
		$out = [];
		exec('php ' . escapeshellarg($occ) . ' bimcde:project:create ' . escapeshellarg('código inválido') . ' X 2>&1', $out, $rc);
		self::assertSame(1, $rc, implode("\n", $out));
		$out = [];
		exec('php ' . escapeshellarg($occ) . ' bimcde:project:list --json 2>&1', $out, $rc);
		self::assertSame(0, $rc);
		self::assertIsArray(json_decode(implode("\n", $out), true));
	}
}
