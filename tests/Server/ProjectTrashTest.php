<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Server;

use OCA\BimCde\BackgroundJob\RestoreTrashItemJob;
use OCA\BimCde\Db\AuditEntryMapper;
use OCA\BimCde\Db\Member;
use OCA\BimCde\Db\Project;
use OCA\BimCde\Db\TeamMapper;
use OCA\BimCde\Exception\AccessDeniedException;
use OCA\BimCde\Exception\ProjectException;
use OCA\BimCde\Model\Role;
use OCA\BimCde\Service\MemberService;
use OCA\BimCde\Service\ProjectTrashService;
use OCA\BimCde\Service\ServiceAccount;
use OCA\BimCde\Service\TrashGateway;
use OCA\BimCde\Tests\Integration\IntegrationTestCase;
use OCP\BackgroundJob\IJobList;
use OCP\Server;

/**
 * Etapa 1.10: "Lixeira da obra". Os membros excluem pelo Apache (WebDAV), como no uso real; a
 * listagem, a autorização e a restauração (que o cron faz como conta de serviço) rodam aqui.
 *
 * Papéis: gestor1 admin · ele_lider líder da ELE · ele1 membro da ELE · arq_lider líder da ARQ ·
 * arq1 membro da ARQ.
 */
class ProjectTrashTest extends IntegrationTestCase {
	use CreatesProjects;

	private const BASE = 'apps/bimcde/api/v1';

	/** @var list<array{trashName: string, fileId: int}> itens de teste a remover da lixeira */
	private array $trashed = [];

	protected function tearDown(): void {
		$this->purgeTrash();
		$this->cleanupProjects();
	}

	private function fixture(): Project {
		$p = $this->createProject();
		$ms = Server::get(MemberService::class);
		$teams = Server::get(TeamMapper::class);
		$ms->add($p->getId(), Member::PRINCIPAL_USER, 'gestor1', Role::Admin, null, 'test');
		$ele = $teams->findByProjectAndCode($p->getId(), 'ELE')->getId();
		$arq = $teams->findByProjectAndCode($p->getId(), 'ARQ')->getId();
		$ms->add($p->getId(), Member::PRINCIPAL_USER, 'ele_lider', Role::TeamLead, $ele, 'test');
		$ms->add($p->getId(), Member::PRINCIPAL_USER, 'ele1', Role::TeamMember, $ele, 'test');
		$ms->add($p->getId(), Member::PRINCIPAL_USER, 'arq_lider', Role::TeamLead, $arq, 'test');
		$ms->add($p->getId(), Member::PRINCIPAL_USER, 'arq1', Role::TeamMember, $arq, 'test');
		return $p;
	}

	private function wip(Project $p, string $team, string $path = ''): string {
		return 'CDE/' . $p->getCode() . ' – Em andamento – ' . $team . ($path === '' ? '' : '/' . $path);
	}

	private function service(): ProjectTrashService {
		return Server::get(ProjectTrashService::class);
	}

	/** @return list<array<string, mixed>> */
	private function items(Project $p, string $uid, ?string $team = null): array {
		return $this->service()->listFor($p, $uid, $team, 100, 0)['items'];
	}

	/** @param list<array<string, mixed>> $items */
	private static function find(array $items, string $name): array {
		foreach ($items as $i) {
			if ($i['name'] === $name) {
				return $i;
			}
		}
		self::fail('item não está na lixeira: ' . $name);
	}

	/** Cria e exclui um arquivo (pelo WebDAV, como o membro) e devolve o item da lixeira. */
	private function deleted(Project $p, string $user, string $team, string $path): array {
		$parts = explode('/', $path);
		$name = array_pop($parts);
		$dir = '';
		foreach ($parts as $seg) {
			$dir = ltrim($dir . '/' . $seg, '/');
			$this->mkcol($user, $this->wip($p, $team, $dir));
		}
		self::assertSame(201, $this->put($user, $this->wip($p, $team, $path), 'conteudo ' . $name));
		self::assertSame(204, $this->delete($user, $this->wip($p, $team, $path)));
		$item = self::find($this->items($p, 'gestor1'), $name);
		$this->trashed[] = ['trashName' => $item['trashName'], 'fileId' => $item['fileId']];
		return $item;
	}

	private function purgeTrash(): void {
		if ($this->trashed === [] || !Server::get(TrashGateway::class)->available()) {
			return;
		}
		try {
			$manager = Server::get('OCA\\Files_Trashbin\\Trash\\ITrashManager');
			$cde = Server::get(ServiceAccount::class)->user();
			foreach ($this->trashed as $t) {
				$item = $manager->getTrashRootItem($cde, $t['trashName']);
				if ($item !== null) {
					$manager->removeItem($item);
				}
			}
		} catch (\Throwable) {
		}
		$this->trashed = [];
	}

	public function testListIsScopedByRole(): void {
		$p = $this->fixture();
		$a = $this->deleted($p, 'ele1', 'ELE', 'a-' . bin2hex(random_bytes(2)) . '.txt');
		$b = $this->deleted($p, 'arq1', 'ARQ', 'b-' . bin2hex(random_bytes(2)) . '.txt');

		self::assertSame('ELE', $a['team']);
		self::assertSame('WIP/ELE/' . $a['name'], $a['path']);
		self::assertSame('ele1', $a['deletedBy']['uid']);

		$admin = array_column($this->items($p, 'gestor1'), 'name');
		self::assertContains($a['name'], $admin);
		self::assertContains($b['name'], $admin);

		$ele = array_column($this->items($p, 'ele_lider'), 'name');
		self::assertContains($a['name'], $ele);
		self::assertNotContains($b['name'], $ele);

		$arq = array_column($this->items($p, 'arq_lider'), 'name');
		self::assertContains($b['name'], $arq);
		self::assertNotContains($a['name'], $arq);

		self::assertSame([$a['name']], array_values(array_intersect(array_column($this->items($p, 'gestor1', 'ELE'), 'name'), [$a['name'], $b['name']])));

		foreach (['ele1', 'arq1', 'externo1', 'leitor1', 'coord1'] as $uid) {
			try {
				$this->items($p, $uid);
				self::fail("$uid não deveria ver a lixeira");
			} catch (AccessDeniedException) {
				$this->addToAssertionCount(1);
			}
		}
	}

	public function testRestoreByTeamLeadPutsTheItemBackAndAudits(): void {
		$p = $this->fixture();
		$name = 'r-' . bin2hex(random_bytes(2)) . '.txt';
		$item = $this->deleted($p, 'ele1', 'ELE', $name);
		self::assertNull($this->get('ele1', $this->wip($p, 'ELE', $name)));

		$this->service()->requestRestore($p, 'ele_lider', $item['trashName'], $item['fileId']);
		self::assertTrue(Server::get(IJobList::class)->has(RestoreTrashItemJob::class, [
			'projectId' => $p->getId(), 'requestedBy' => 'ele_lider', 'trashName' => $item['trashName'], 'fileId' => $item['fileId'],
		]));

		self::assertTrue($this->service()->performRestore($p->getId(), 'ele_lider', $item['trashName'], $item['fileId']));
		self::assertSame('conteudo ' . $name, $this->get('ele1', $this->wip($p, 'ELE', $name)));
		self::assertNotContains($name, array_column($this->items($p, 'gestor1'), 'name'));

		$actions = array_map(static fn ($e) => $e->getAction() . ':' . $e->getActorUid(), Server::get(AuditEntryMapper::class)->findByProject($p->getId(), 50, 0));
		self::assertContains('trash.restore_requested:ele_lider', $actions);
		self::assertContains('trash.restore_done:ele_lider', $actions);

		// segunda vez: o item não está mais na lixeira
		self::assertFalse($this->service()->performRestore($p->getId(), 'ele_lider', $item['trashName'], $item['fileId']));
	}

	public function testRestoreRecreatesAMissingParentInsideTheProject(): void {
		$p = $this->fixture();
		$dir = 'pasta-' . bin2hex(random_bytes(2));
		$file = $this->deleted($p, 'ele1', 'ELE', $dir . '/x.txt');
		self::assertSame(204, $this->delete('ele1', $this->wip($p, 'ELE', $dir)));
		$this->trashed[] = ['trashName' => self::find($this->items($p, 'gestor1'), $dir)['trashName'], 'fileId' => self::find($this->items($p, 'gestor1'), $dir)['fileId']];

		$this->service()->requestRestore($p, 'ele_lider', $file['trashName'], $file['fileId']);
		self::assertTrue($this->service()->performRestore($p->getId(), 'ele_lider', $file['trashName'], $file['fileId']));
		self::assertSame('conteudo x.txt', $this->get('ele1', $this->wip($p, 'ELE', $dir . '/x.txt')));
		// nada foi parar na raiz da conta de serviço
		self::assertFalse(Server::get(ServiceAccount::class)->folder()->nodeExists('x.txt'));
	}

	public function testRestoreOfAnExistingNameKeepsBothFiles(): void {
		$p = $this->fixture();
		$name = 'dup-' . bin2hex(random_bytes(2)) . '.txt';
		$item = $this->deleted($p, 'ele1', 'ELE', $name);
		self::assertSame(201, $this->put('ele1', $this->wip($p, 'ELE', $name), 'novo'));
		$this->service()->requestRestore($p, 'ele_lider', $item['trashName'], $item['fileId']);
		self::assertTrue($this->service()->performRestore($p->getId(), 'ele_lider', $item['trashName'], $item['fileId']));
		self::assertSame('novo', $this->get('ele1', $this->wip($p, 'ELE', $name)));
		$names = array_filter($this->listing('ele1', $this->wip($p, 'ELE')) ?? [], static fn ($n) => str_contains((string)$n, 'dup-'));
		self::assertCount(2, $names, json_encode($names));
	}

	public function testRestoreIsRefusedOutsideTheScope(): void {
		$p = $this->fixture();
		$other = $this->fixture();
		$mine = $this->deleted($p, 'ele1', 'ELE', 'm-' . bin2hex(random_bytes(2)) . '.txt');
		$theirs = $this->deleted($p, 'arq1', 'ARQ', 't-' . bin2hex(random_bytes(2)) . '.txt');

		$refusals = [
			'outra equipe' => [$p, 'ele_lider', $theirs['trashName'], $theirs['fileId']],
			'outra obra' => [$other, 'ele_lider', $mine['trashName'], $mine['fileId']],
			'fileId errado' => [$p, 'ele_lider', $mine['trashName'], $mine['fileId'] + 1],
			'nome inexistente' => [$p, 'ele_lider', 'nao-existe.d1', $mine['fileId']],
			'caminho no nome' => [$p, 'ele_lider', '../' . $mine['trashName'], $mine['fileId']],
		];
		foreach ($refusals as $why => [$project, $uid, $trashName, $fileId]) {
			try {
				$this->service()->requestRestore($project, $uid, $trashName, $fileId);
				self::fail("deveria recusar: $why");
			} catch (ProjectException $e) {
				self::assertSame(ProjectException::NOT_FOUND, $e->getKind(), $why);
			}
			self::assertFalse($this->service()->performRestore($project->getId(), $uid, $trashName, $fileId), $why);
		}
		try {
			$this->service()->requestRestore($p, 'ele1', $mine['trashName'], $mine['fileId']);
			self::fail('membro comum não restaura');
		} catch (AccessDeniedException) {
			$this->addToAssertionCount(1);
		}
		// nada saiu da lixeira
		self::assertContains($mine['name'], array_column($this->items($p, 'gestor1'), 'name'));
		self::assertContains($theirs['name'], array_column($this->items($p, 'gestor1'), 'name'));
	}

	public function testOcsApi(): void {
		$p = $this->fixture();
		$name = 'o-' . bin2hex(random_bytes(2)) . '.txt';
		$item = $this->deleted($p, 'ele1', 'ELE', $name);
		$url = self::BASE . '/projects/' . $p->getId() . '/trash';

		$res = $this->ocs('ele_lider', 'GET', $url);
		self::assertSame(200, $res->getStatusCode(), (string)$res->getBody());
		$data = json_decode((string)$res->getBody(), true)['ocs']['data'];
		self::assertTrue($data['available']);
		self::assertContains($name, array_column($data['items'], 'name'));

		foreach (['ele1', 'arq1', 'externo1'] as $uid) {
			self::assertSame(403, $this->ocs($uid, 'GET', $url)->getStatusCode(), $uid);
			self::assertSame(403, $this->ocs($uid, 'POST', $url, ['trashName' => $item['trashName'], 'fileId' => $item['fileId']])->getStatusCode(), $uid);
		}
		self::assertSame(401, $this->ocs(null, 'GET', $url)->getStatusCode());
		self::assertSame(404, $this->ocs('arq_lider', 'POST', $url, ['trashName' => $item['trashName'], 'fileId' => $item['fileId']])->getStatusCode());

		$res = $this->ocs('ele_lider', 'POST', $url, ['trashName' => $item['trashName'], 'fileId' => $item['fileId']]);
		self::assertSame(202, $res->getStatusCode(), (string)$res->getBody());
		self::assertTrue(Server::get(IJobList::class)->has(RestoreTrashItemJob::class, [
			'projectId' => $p->getId(), 'requestedBy' => 'ele_lider', 'trashName' => $item['trashName'], 'fileId' => $item['fileId'],
		]));
		// o job do cron termina o serviço
		self::assertTrue($this->service()->performRestore($p->getId(), 'ele_lider', $item['trashName'], $item['fileId']));
		self::assertSame('conteudo ' . $name, $this->get('ele1', $this->wip($p, 'ELE', $name)));
	}

	public function testNormalizeAndWithin(): void {
		self::assertSame('CDE/X/WIP/ELE/a', ProjectTrashService::normalize('/CDE//X/WIP/ELE/a/'));
		self::assertNull(ProjectTrashService::normalize('CDE/X/../Y'));
		self::assertNull(ProjectTrashService::normalize('CDE/X/./Y'));
		self::assertTrue(ProjectTrashService::within('CDE/X/WIP/ELE/a.txt', ['CDE/X/WIP/ELE']));
		self::assertFalse(ProjectTrashService::within('CDE/X/WIP/ELE', ['CDE/X/WIP/ELE']));
		self::assertFalse(ProjectTrashService::within('CDE/X/WIP/ELE2/a.txt', ['CDE/X/WIP/ELE']));
		self::assertFalse(ProjectTrashService::within('CDE/X/WIP/ELE/a.txt', []));
	}
}
