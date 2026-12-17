<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Server\Service;

use OCA\BimCde\Db\AuditEntryMapper;
use OCA\BimCde\Db\Member;
use OCA\BimCde\Db\ProjectMapper;
use OCA\BimCde\Db\ProjectShareMapper;
use OCA\BimCde\Db\TeamMapper;
use OCA\BimCde\Exception\ProjectException;
use OCA\BimCde\Model\Role;
use OCA\BimCde\Service\GroupSyncService;
use OCA\BimCde\Service\ManagedGroups;
use OCA\BimCde\Service\MemberService;
use OCA\BimCde\Service\ProjectService;
use OCA\BimCde\Service\ServiceAccount;
use OCA\BimCde\Tests\Integration\IntegrationTestCase;
use OCA\BimCde\Tests\Server\CreatesProjects;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Files\Folder;
use OCP\IAppConfig;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\Server;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;

/**
 * Etapa 1.3: criação de obra (camada 1) contra a instância real — serviços pelo container do NC
 * e a matriz de acesso pelo WebDAV do Apache, com as contas do seed (dev/seed.sh).
 *
 * Cada teste usa um código aleatório e apaga no fim tudo o que criou (shares, grupos, pastas na
 * conta de serviço, linhas). A conta de serviço em si nunca é alterada.
 */
class ProjectCreationTest extends IntegrationTestCase {
	use CreatesProjects;

	/** @var list<string> grupos e usuários temporários */
	private array $tmpGroups = [];
	private array $tmpUsers = [];

	private function projects(): ProjectService {
		return Server::get(ProjectService::class);
	}

	private function create(?string $code = null, ?ProjectService $svc = null): \OCA\BimCde\Db\Project {
		return $this->createProject($code, $svc);
	}

	protected function tearDown(): void {
		$this->cleanupProjects();
		$groups = Server::get(IGroupManager::class);
		foreach ($this->tmpGroups as $gid) {
			$groups->get($gid)?->delete();
		}
		foreach ($this->tmpUsers as $uid) {
			Server::get(IUserManager::class)->get($uid)?->delete();
		}
	}

	private function addMember(int $pid, string $uid, Role $role, ?string $team = null): Member {
		$teamId = $team === null ? null : Server::get(TeamMapper::class)->findByProjectAndCode($pid, $team)->getId();
		return Server::get(MemberService::class)->add($pid, Member::PRINCIPAL_USER, $uid, $role, $teamId, 'gestor1');
	}

	/** @return list<string> uids do grupo */
	private static function groupUsers(string $gid): array {
		$g = Server::get(IGroupManager::class)->get($gid);
		self::assertNotNull($g, "grupo $gid ausente");
		$uids = array_values(array_diff(array_map(static fn ($u) => $u->getUID(), array_values($g->searchUsers(''))), ['cde']));
		sort($uids);
		return $uids;
	}

	public function testStructureGroupsAndShares(): void {
		$p = $this->create();
		$pid = $p->getId();
		$code = $p->getCode();
		$home = Server::get(ServiceAccount::class)->folder();
		foreach (['Obra/00_GESTAO', 'Obra/01_COMPARTILHADO/ELE', 'Obra/02_PUBLICADO/ARQ', 'Obra/03_ARQUIVADO/HID', 'Obra/04_REFERENCIA', 'WIP/EST', '_STAGING'] as $sub) {
			self::assertInstanceOf(Folder::class, $home->get("CDE/$code/$sub"), $sub);
		}
		self::assertSame($home->get("CDE/$code")->getId(), $p->getRootFileid());
		self::assertSame($home->get("CDE/$code/WIP")->getId(), $p->getWipFileid());
		self::assertSame('iso-ptbr', $p->getTemplate()['id']);

		$groups = Server::get(IGroupManager::class);
		self::assertSame("$code – Membros", $groups->get(ManagedGroups::members($pid))?->getDisplayName());
		self::assertSame("$code – Equipe ELE", $groups->get(ManagedGroups::team($pid, 'ELE'))?->getDisplayName());

		$rows = Server::get(ProjectShareMapper::class)->findByProject($pid);
		self::assertCount(10, $rows); // root, published, mgmt e ref para admin e lead (ADR-011) + 4 WIP
		self::assertSame("$code – Papel Administrador", $groups->get(ManagedGroups::role($pid, Role::Admin))?->getDisplayName());
		self::assertNull($groups->get(ManagedGroups::management($pid)), 'o antigo grupo de gestão não é mais criado');
		$shares = Server::get(IShareManager::class);
		$targets = [];
		foreach ($rows as $row) {
			$s = $shares->getShareById('ocinternal:' . $row->getNcShareId());
			self::assertSame(IShare::TYPE_GROUP, $s->getShareType());
			self::assertSame('cde', $s->getShareOwner());
			self::assertSame($row->getGroupId(), $s->getSharedWith());
			self::assertSame($row->getPermissions(), $s->getPermissions());
			self::assertSame(0, $s->getPermissions() & 16, 'nenhum share da obra permite reshare');
			$targets[$row->getKind() . ($row->getTeamId() === null ? '' : ':' . $row->getTeamId())] = $s->getTarget();
		}
		self::assertSame("/CDE/$code – CDE", $targets['root']);
		self::assertSame("/CDE/$code – Publicado", $targets['published']);
		self::assertSame(1, $shares->getShareById('ocinternal:' . $rows[0]->getNcShareId())->getPermissions());

		$audit = Server::get(AuditEntryMapper::class)->findByProject($pid);
		self::assertSame('project.created', $audit[0]->getAction());
	}

	public function testAccessMatrixOverWebDav(): void {
		self::password('ele1'); // pula se as senhas do seed não estiverem no ambiente
		$p = $this->create();
		$pid = $p->getId();
		$c = $p->getCode();
		$this->addMember($pid, 'ele_lider', Role::TeamLead, 'ELE');
		$ele1 = $this->addMember($pid, 'ele1', Role::TeamMember, 'ELE');
		$this->addMember($pid, 'arq1', Role::TeamMember, 'ARQ');
		$this->addMember($pid, 'coord1', Role::Lead);
		$this->addMember($pid, 'contratante1', Role::Appointing);
		$this->addMember($pid, 'leitor1', Role::Reader);

		self::assertSame(['arq1', 'contratante1', 'coord1', 'ele1', 'ele_lider'], self::groupUsers(ManagedGroups::members($pid)));
		self::assertSame(['leitor1'], self::groupUsers(ManagedGroups::readers($pid)));
		self::assertSame(['coord1'], self::groupUsers(ManagedGroups::role($pid, Role::Lead)));
		self::assertSame(['ele1', 'ele_lider'], self::groupUsers(ManagedGroups::team($pid, 'ELE')));

		$cde = "CDE/$c – CDE";
		$wipEle = "CDE/$c – Em andamento – ELE";
		$wipArq = "CDE/$c – Em andamento – ARQ";

		// ele1 vê a obra e o próprio WIP, não o WIP de ARQ
		$list = $this->listing('ele1', 'CDE') ?? [];
		self::assertContains("$c – CDE", $list);
		self::assertContains("$c – Em andamento – ELE", $list);
		self::assertNotContains("$c – Em andamento – ARQ", $list);
		self::assertNotContains("$c – Publicado", $list);
		self::assertSame(['00_GESTAO', '01_COMPARTILHADO', '02_PUBLICADO', '03_ARQUIVADO', '04_REFERENCIA'], $this->sorted($this->listing('ele1', $cde)));

		self::assertSame(201, $this->put('ele1', "$wipEle/nota.txt", 'wip'));
		self::assertSame(403, $this->put('ele1', "$cde/01_COMPARTILHADO/ELE/x.txt", 'x'));
		self::assertSame(403, $this->put('ele1', "$cde/02_PUBLICADO/x.txt", 'x'));
		self::assertSame(403, $this->mkcol('ele1', "$cde/00_GESTAO/nova"));
		self::assertSame(403, $this->delete('ele1', "$cde/01_COMPARTILHADO/ELE"));
		self::assertNull($this->listing('ele1', $wipArq));
		self::assertSame('G', ltrim((string)$this->propfindPermissions('ele1', "$cde/01_COMPARTILHADO"), 'SM'));

		// arq1 não vê o WIP de ELE
		self::assertNull($this->listing('arq1', $wipEle));
		self::assertNull($this->get('arq1', "$wipEle/nota.txt"));

		// leitor1 só vê o publicado
		self::assertSame(["$c – Publicado"], array_values(array_filter($this->listing('leitor1', 'CDE') ?? [], static fn ($n) => str_starts_with($n, "$c "))));
		self::assertNull($this->listing('leitor1', $cde));
		self::assertSame(403, $this->put('leitor1', "CDE/$c – Publicado/x.txt", 'x'));

		// externo1 não vê nada da obra
		self::assertSame([], array_values(array_filter($this->listing('externo1', 'CDE') ?? [], static fn ($n) => str_starts_with($n, "$c "))));

		// gestão
		self::assertSame(201, $this->put('coord1', "CDE/$c – Gestão/ata.txt", 'ata'));
		self::assertSame(201, $this->put('coord1', "CDE/$c – Referência/modelo.txt", 'ref'));
		self::assertSame(403, $this->put('contratante1', "$cde/00_GESTAO/x.txt", 'x'));
		self::assertNull($this->listing('contratante1', "CDE/$c – Gestão"));
		// o que a gestão grava aparece (somente leitura) na árvore da obra
		self::assertSame('ata', $this->get('ele1', "$cde/00_GESTAO/ata.txt"));

		// encerrar a participação retira o acesso ao WIP
		Server::get(MemberService::class)->end($ele1->getId(), 'gestor1', 'fim do contrato');
		self::assertSame(['ele_lider'], self::groupUsers(ManagedGroups::team($pid, 'ELE')));
		self::assertNull($this->listing('ele1', $wipEle));
		self::assertNull($this->listing('ele1', $cde));
	}

	/** ADR-011: o que o administrador muda na aba "Permissões" vale no WebDAV. */
	public function testEditedPermissionsOverWebDav(): void {
		self::password('ele1');
		$p = $this->create();
		$pid = $p->getId();
		$c = $p->getCode();
		$this->addMember($pid, 'ele1', Role::TeamMember, 'ELE');
		$this->addMember($pid, 'arq1', Role::TeamMember, 'ARQ');
		$this->addMember($pid, 'coord1', Role::Lead);
		$svc = Server::get(\OCA\BimCde\Service\AreaPermissionService::class);
		$cde = "CDE/$c – CDE";

		// membro de equipe passa a escrever em Referência (sem confirmação)
		// sem escrita, ele1 nem recebe a montagem de Referência (só a vê, só leitura, dentro de "– CDE")
		self::assertSame(403, $this->put('ele1', "$cde/04_REFERENCIA/r.txt", 'x'));
		self::assertNull($this->listing('ele1', "CDE/$c – Referência"));
		$p = $svc->set($p, 'team_member', 'reference', 'write', false, 'gestor1');
		self::assertSame(201, $this->put('ele1', "CDE/$c – Referência/r.txt", 'x'));
		self::assertSame(['arq1', 'ele1'], self::groupUsers(ManagedGroups::role($pid, Role::TeamMember)));

		// a coordenação deixa de escrever em Gestão
		self::assertSame(201, $this->put('coord1', "CDE/$c – Gestão/a.txt", 'a'));
		$p = $svc->set($p, 'lead', 'mgmt', 'read', false, 'gestor1');
		self::assertSame(403, $this->put('coord1', "$cde/00_GESTAO/b.txt", 'b'));
		self::assertNull($this->listing('coord1', "CDE/$c – Gestão"));

		// área sensível: sem confirmação, recusa; com confirmação, aplica e audita
		try {
			$svc->set($p, 'team_member', 'wip_other', 'read', false, 'gestor1');
			self::fail('esperava recusa sem confirmação');
		} catch (ProjectException $e) {
			self::assertSame(ProjectException::INVALID, $e->getKind());
		}
		self::assertSame(201, $this->put('ele1', "CDE/$c – Em andamento – ELE/n.txt", 'wip'));
		self::assertNull($this->get('arq1', "CDE/$c – Em andamento – ELE/n.txt"));
		$p = $svc->set($p, 'team_member', 'wip_other', 'read', true, 'gestor1');
		self::assertSame('wip', $this->get('arq1', "CDE/$c – Em andamento – ELE/n.txt"));
		self::assertSame(403, $this->put('arq1', "CDE/$c – Em andamento – ELE/m.txt", 'x'));
		self::assertSame(201, $this->put('ele1', "CDE/$c – Em andamento – ELE/n2.txt", 'ainda escreve no próprio WIP'));
		$audit = array_values(array_filter(Server::get(AuditEntryMapper::class)->findByProject($pid), static fn ($e) => $e->getAction() === 'project.permissions_changed'));
		self::assertCount(3, $audit);

		// voltar ao padrão remove os shares e o grupo de papel que sobrou
		$p = $svc->set($p, 'team_member', 'wip_other', 'none', true, 'gestor1');
		$p = $svc->set($p, 'team_member', 'reference', 'read', false, 'gestor1');
		self::assertNull(Server::get(IGroupManager::class)->get(ManagedGroups::role($pid, Role::TeamMember)));
		self::assertNull($this->get('arq1', "CDE/$c – Em andamento – ELE/n.txt"));
		self::assertSame([], Server::get(\OCA\BimCde\Service\RepairService::class)->repair($p, true, false, 'test'), 'obra íntegra depois das mudanças');
	}

	/** Obras de antes da 0.5.2 (grupo de gestão) migram no repair sem perder a escrita de admin e lead. */
	public function testRepairMigratesTheOldManagementGroup(): void {
		$p = $this->create();
		$pid = $p->getId();
		$this->addMember($pid, 'coord1', Role::Lead);
		$rows = Server::get(ProjectShareMapper::class);
		$shares = Server::get(IShareManager::class);
		$builder = Server::get(\OCA\BimCde\Service\StructureBuilder::class);
		// volta ao modelo antigo: sem shares de papel, com o grupo de gestão
		foreach ($rows->findByProject($pid) as $row) {
			if (in_array($row->getKind(), ['mgmt', 'ref'], true)) {
				$shares->deleteShare($shares->getShareById('ocinternal:' . $row->getNcShareId()));
				$rows->delete($row);
			}
		}
		foreach ([Role::Admin, Role::Lead] as $r) {
			Server::get(IGroupManager::class)->get(ManagedGroups::role($pid, $r))?->delete();
		}
		$template = $this->projects()->templateOf($p);
		$root = $builder->projectRoot($p);
		$old = $builder->group(ManagedGroups::management($pid), $p->getCode() . ' – Gestão');
		GroupSyncService::asApp(static fn () => $old->addUser(Server::get(IUserManager::class)->get('coord1')));
		$builder->share($p, 'mgmt', null, $root->get('Obra/00_GESTAO'), $old, ProjectService::PERMS_WORK, $template->mounts['mgmt']);
		$builder->share($p, 'ref', null, $root->get('Obra/04_REFERENCIA'), $old, ProjectService::PERMS_WORK, $template->mounts['reference']);

		$report = Server::get(\OCA\BimCde\Service\RepairService::class)->repair($p, false, false, 'test');
		self::assertNotSame([], $report);
		self::assertNull(Server::get(IGroupManager::class)->get(ManagedGroups::management($pid)));
		self::assertSame(['coord1'], self::groupUsers(ManagedGroups::role($pid, Role::Lead)));
		$kinds = [];
		foreach ($rows->findByProject($pid) as $row) {
			$kinds[] = $row->getKind() . ':' . $row->getGroupId();
		}
		self::assertContains('mgmt:' . ManagedGroups::role($pid, Role::Lead), $kinds);
		self::assertContains('ref:' . ManagedGroups::role($pid, Role::Admin), $kinds);
		self::assertNotContains('mgmt:' . ManagedGroups::management($pid), $kinds);
		self::assertSame([], Server::get(\OCA\BimCde\Service\RepairService::class)->repair($p, true, false, 'test'), 'segunda passada sem divergências');
	}

	public function testDuplicateCodeIsCleanConflict(): void {
		$p = $this->create();
		$groups = count(Server::get(IGroupManager::class)->search(ManagedGroups::PREFIX));
		try {
			$this->projects()->create($p->getCode(), 'Outra', 'iso-ptbr', 'gestor1');
			self::fail('esperava conflito');
		} catch (ProjectException $e) {
			self::assertSame(ProjectException::CONFLICT, $e->getKind());
		}
		self::assertSame($groups, count(Server::get(IGroupManager::class)->search(ManagedGroups::PREFIX)));
		self::assertCount(10, Server::get(ProjectShareMapper::class)->findByProject($p->getId()));
	}

	public function testInvalidInputHasNoSideEffects(): void {
		foreach (['a', 'obr1', '-AB', 'AB-', 'ABCDEFGHIJKLMNOPQ', 'A B'] as $bad) {
			try {
				$this->projects()->create($bad, 'Obra', 'iso-ptbr', 'gestor1');
				self::fail("aceitou código inválido $bad");
			} catch (ProjectException $e) {
				self::assertSame(ProjectException::INVALID, $e->getKind(), $bad);
			}
		}
		$this->expectExceptionCode(ProjectException::INVALID);
		$this->projects()->create(self::code(), 'Obra', 'nao-existe', 'gestor1');
	}

	public function testFailureMidwayUndoesEverything(): void {
		$real = Server::get(IShareManager::class);
		$calls = 0;
		$failing = $this->createMock(IShareManager::class);
		$failing->method('newShare')->willReturnCallback(static fn () => $real->newShare());
		$failing->method('deleteShare')->willReturnCallback(static fn (IShare $s) => $real->deleteShare($s));
		$failing->method('createShare')->willReturnCallback(static function (IShare $s) use ($real, &$calls) {
			if (++$calls === 8) { // depois dos 6 shares da obra (2 fixos + 4 de papel) e do WIP da 1ª equipe
				throw new \RuntimeException('falha injetada');
			}
			return $real->createShare($s);
		});
		$builder = new \OCA\BimCde\Service\StructureBuilder(
			Server::get(ServiceAccount::class), Server::get(IGroupManager::class), $failing,
			Server::get(ProjectShareMapper::class), Server::get(\OCP\Files\IRootFolder::class),
			Server::get(\OCP\L10N\IFactory::class)->get('bimcde', 'en'),
		);
		$svc = new ProjectService(
			Server::get(ProjectMapper::class), Server::get(TeamMapper::class), Server::get(ProjectShareMapper::class),
			Server::get(\OCA\BimCde\Db\MemberMapper::class), Server::get(\OCA\BimCde\Db\AclRuleMapper::class),
			Server::get(\OCA\BimCde\Service\TemplateService::class), Server::get(ServiceAccount::class),
			Server::get(IGroupManager::class), Server::get(GroupSyncService::class), $builder,
			Server::get(\OCA\BimCde\Service\AuditService::class), Server::get(\OCP\AppFramework\Utility\ITimeFactory::class),
			Server::get(\OCP\L10N\IFactory::class)->get('bimcde', 'en'), Server::get(\Psr\Log\LoggerInterface::class),
		);
		$code = self::code();
		$groupsBefore = count(Server::get(IGroupManager::class)->search(ManagedGroups::PREFIX));
		$sharesBefore = count($real->getSharesBy('cde', IShare::TYPE_GROUP, null, false, -1));
		try {
			$svc->create($code, 'Obra', 'iso-ptbr', 'gestor1');
			self::fail('esperava falha');
		} catch (ProjectException $e) {
			self::assertSame(ProjectException::FAILED, $e->getKind());
			self::assertStringContainsString('all changes were undone', $e->getMessage());
		}
		self::assertSame(8, $calls);
		try {
			Server::get(ProjectMapper::class)->findByCode($code);
			self::fail('a linha da obra ficou');
		} catch (DoesNotExistException) {
		}
		self::assertFalse(Server::get(ServiceAccount::class)->folder()->nodeExists("CDE/$code"), 'a pasta ficou');
		self::assertSame($groupsBefore, count(Server::get(IGroupManager::class)->search(ManagedGroups::PREFIX)), 'grupos ficaram');
		self::assertSame($sharesBefore, count($real->getSharesBy('cde', IShare::TYPE_GROUP, null, false, -1)), 'shares ficaram');
	}

	public function testGroupPrincipalAndExternalChanges(): void {
		$p = $this->create();
		$pid = $p->getId();
		$users = Server::get(IUserManager::class);
		$groups = Server::get(IGroupManager::class);
		$suffix = bin2hex(random_bytes(3));
		$u = $users->createUser('bimcdet' . $suffix, bin2hex(random_bytes(24)) . 'Aa1!');
		self::assertNotFalse($u);
		$this->tmpUsers[] = $u->getUID();
		$g = $groups->createGroup('bimcde-test-' . $suffix);
		self::assertNotNull($g);
		$this->tmpGroups[] = $g->getGID();

		$teamId = Server::get(TeamMapper::class)->findByProjectAndCode($pid, 'HID')->getId();
		Server::get(MemberService::class)->add($pid, Member::PRINCIPAL_GROUP, $g->getGID(), Role::TeamMember, $teamId, 'gestor1');
		self::assertSame([], self::groupUsers(ManagedGroups::team($pid, 'HID')));

		// entrar no grupo-principal dá o acesso (listener → sync); sair retira
		$g->addUser($u);
		self::assertSame([$u->getUID()], self::groupUsers(ManagedGroups::team($pid, 'HID')));
		self::assertContains($u->getUID(), self::groupUsers(ManagedGroups::members($pid)));
		$g->removeUser($u);
		self::assertSame([], self::groupUsers(ManagedGroups::team($pid, 'HID')));

		// alteração manual num grupo gerenciado é auditada
		$managed = $groups->get(ManagedGroups::members($pid));
		$externo = $users->get('externo1');
		self::assertNotNull($externo);
		$managed?->addUser($externo);
		$actions = array_map(static fn ($e) => $e->getAction(), Server::get(AuditEntryMapper::class)->findByProject($pid));
		self::assertContains('group.external_change', $actions);
		// o próximo sync desfaz
		Server::get(GroupSyncService::class)->sync($pid);
		self::assertNotContains('externo1', self::groupUsers(ManagedGroups::members($pid)));

		// grupos gerenciados e a conta de serviço não podem ser membros
		foreach ([[Member::PRINCIPAL_GROUP, ManagedGroups::members($pid)], [Member::PRINCIPAL_USER, 'cde']] as [$type, $id]) {
			try {
				Server::get(MemberService::class)->add($pid, $type, $id, Role::Reader, null, 'gestor1');
				self::fail("aceitou $id");
			} catch (ProjectException $e) {
				self::assertSame(ProjectException::INVALID, $e->getKind());
			}
		}
	}

	public function testWorksWithShareOnlyWithGroupMembers(): void {
		self::password('ele1');
		$config = Server::get(IAppConfig::class);
		$old = $config->getValueString('core', 'shareapi_only_share_with_group_members', 'no');
		$config->setValueString('core', 'shareapi_only_share_with_group_members', 'yes');
		try {
			$p = $this->create();
			$this->addMember($p->getId(), 'ele1', Role::TeamMember, 'ELE');
			self::assertSame(201, $this->put('ele1', 'CDE/' . $p->getCode() . ' – Em andamento – ELE/a.txt', 'a'));
		} finally {
			$config->setValueString('core', 'shareapi_only_share_with_group_members', $old);
		}
	}

	/** @param list<string>|null $l */
	private function sorted(?array $l): array {
		$l ??= [];
		sort($l);
		return $l;
	}
}
