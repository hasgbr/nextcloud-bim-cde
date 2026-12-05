<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Server\Command;

use OCA\BimCde\Command\AccessCheck;
use OCA\BimCde\Command\MemberAdd;
use OCA\BimCde\Command\ProjectImportLegacy;
use OCA\BimCde\Command\ProjectMigrateLegacy;
use OCA\BimCde\Command\Repair;
use OCA\BimCde\Command\TeamAdd;
use OCA\BimCde\Db\AclRuleMapper;
use OCA\BimCde\Db\AuditEntryMapper;
use OCA\BimCde\Db\Project;
use OCA\BimCde\Db\ProjectMapper;
use OCA\BimCde\Db\TeamMapper;
use OCA\BimCde\Service\ManagedGroups;
use OCA\BimCde\Service\ProjectService;
use OCA\BimCde\Service\ServiceAccount;
use OCA\BimCde\Tests\Server\CreatesProjects;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\Server;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Etapa 1.4 (parte 2, ADR-004): importação e migração de obras legadas.
 *
 * Cada teste monta uma pasta legada própria na conta de serviço (`Obras/L<hex>`), para não
 * depender do estado da obra legada do seed; o último teste usa a do seed (somente leitura:
 * a origem é conferida antes e depois). Tudo o que foi criado é apagado no fim.
 */
class LegacyTest extends TestCase {
	use CreatesProjects;

	/** @var list<string> pastas legadas temporárias na conta de serviço */
	private array $tmpFolders = [];
	/** @var list<string> arquivos de relatório */
	private array $tmpFiles = [];

	protected function tearDown(): void {
		$this->cleanupProjects();
		$home = Server::get(ServiceAccount::class)->folder();
		foreach ($this->tmpFolders as $p) {
			if ($home->nodeExists($p)) {
				$home->get($p)->delete();
			}
		}
		foreach ($this->tmpFiles as $f) {
			@unlink($f);
		}
	}

	/** @param array<string, mixed> $input */
	private static function exec(string $class, array $input): CommandTester {
		$t = new CommandTester(Server::get($class));
		$t->execute($input);
		return $t;
	}

	/** Pasta legada: ARQ (com subpasta), ELE, `Outros docs` (fora do mapa) e um arquivo solto. */
	private function legacyFolder(): string {
		$path = 'Obras/L' . strtoupper(bin2hex(random_bytes(3)));
		$home = Server::get(ServiceAccount::class)->folder();
		$obras = $home->nodeExists('Obras') ? $home->get('Obras') : $home->newFolder('Obras');
		self::assertInstanceOf(Folder::class, $obras);
		$root = $obras->newFolder(basename($path));
		$this->tmpFolders[] = $path;
		$root->newFolder('ARQ/Pranchas')->newFile('A-0001.pdf', "%PDF-1.4 prancha\n");
		$root->get('ARQ')->newFile('modelo.ifc', "ISO-10303-21;\nDATA;\nENDSEC;\n");
		$root->newFolder('ELE')->newFile('quadro.txt', 'quadro de cargas ' . random_bytes(8));
		$root->newFolder('Outros docs')->newFile('ata.txt', 'ata');
		$root->newFile('leiame.txt', 'solto na raiz');
		return $path;
	}

	/** @return array<string, string> caminho relativo → sha256, de uma pasta da conta de serviço */
	private static function hashes(string $path): array {
		$out = [];
		$walk = static function (Folder $f, string $prefix) use (&$walk, &$out): void {
			foreach ($f->getDirectoryListing() as $n) {
				$rel = $prefix . $n->getName();
				if ($n instanceof Folder) {
					$walk($n, $rel . '/');
				} elseif ($n instanceof File) {
					$out[$rel] = $n->hash('sha256');
				}
			}
		};
		$node = Server::get(ServiceAccount::class)->folder()->get($path);
		self::assertInstanceOf(Folder::class, $node);
		$walk($node, '');
		ksort($out);
		return $out;
	}

	private static function groupCount(): int {
		return count(Server::get(IGroupManager::class)->search(ManagedGroups::PREFIX));
	}

	private static function shareCount(): int {
		return count(Server::get(IShareManager::class)->getSharesBy('cde', IShare::TYPE_GROUP, null, true, -1));
	}

	public function testImportLegacy(): void {
		$path = $this->legacyFolder();
		$code = self::code();
		$groups = self::groupCount();
		$shares = self::shareCount();

		// dry-run: mapa automático (ARQ, ELE), "Outros docs" ignorada, nada gravado
		$t = self::exec(ProjectImportLegacy::class, ['owner' => 'cde', 'path' => $path, 'code' => $code, '--dry-run' => true]);
		self::assertSame(Command::SUCCESS, $t->getStatusCode(), $t->getDisplay());
		self::assertStringContainsString('Outros docs', $t->getDisplay());
		try {
			Server::get(ProjectMapper::class)->findByCode($code);
			self::fail('o dry-run gravou a obra');
		} catch (\OCP\AppFramework\Db\DoesNotExistException) {
		}

		$t = self::exec(ProjectImportLegacy::class, ['owner' => 'cde', 'path' => $path, 'code' => $code, '--name' => 'Obra antiga']);
		self::assertSame(Command::SUCCESS, $t->getStatusCode(), $t->getDisplay());
		$p = $this->track($code);
		self::assertSame(Project::MODE_LEGACY, $p->getMode());
		self::assertSame('cde', $p->getOwnerUid());
		self::assertSame($path, $p->getRootPath());
		self::assertSame('Obra antiga', $p->getName());
		self::assertSame(['ARQ' => 'ARQ', 'ELE' => 'ELE'], $p->getSettings()['legacy_map'] ?? null);
		$teams = array_map(static fn ($t) => $t->getCode(), Server::get(TeamMapper::class)->findByProject($p->getId()));
		sort($teams);
		self::assertSame(['ARQ', 'ELE'], $teams);
		$rules = array_map(static fn ($r) => $r->getPath() . ':' . $r->getPermissions() . ':' . ($r->getTeamId() !== null ? 't' : '-'), Server::get(AclRuleMapper::class)->findByProject($p->getId()));
		sort($rules);
		self::assertSame(['ARQ:' . ProjectService::PERMS_WORK . ':t', 'ELE:' . ProjectService::PERMS_WORK . ':t'], $rules);
		self::assertSame($groups, self::groupCount(), 'importação não cria grupos');
		self::assertSame($shares, self::shareCount(), 'importação não cria shares');
		$audit = array_map(static fn ($e) => $e->getAction(), Server::get(AuditEntryMapper::class)->findByProject($p->getId()));
		self::assertContains('project.imported', $audit);

		// recusas: código repetido, mesma pasta, subpasta, pasta que contém a obra, mapa inválido
		$fails = [
			['owner' => 'cde', 'path' => $path . '/ELE', 'code' => self::code()],
			['owner' => 'cde', 'path' => $path, 'code' => self::code()],
			['owner' => 'cde', 'path' => 'Obras', 'code' => self::code()],
			['owner' => 'cde', 'path' => $path, 'code' => $code],
			['owner' => 'cde', 'path' => 'nao/existe', 'code' => self::code()],
			['owner' => 'cde', 'path' => '../x', 'code' => self::code()],
			['owner' => 'ninguem-x', 'path' => $path, 'code' => self::code()],
			['owner' => 'cde', 'path' => 'CDE', 'code' => self::code()],
		];
		$this->createProject(); // garante uma obra ISO em CDE/ para o último caso
		foreach ($fails as $args) {
			$t = self::exec(ProjectImportLegacy::class, $args);
			self::assertSame(Command::FAILURE, $t->getStatusCode(), json_encode($args) . ': ' . $t->getDisplay());
		}
		$other = $this->legacyFolder();
		foreach ([['ARQ=ARQ,ELE=ARQ'], ['ARQ=arq'], ['NAO=X'], ['ARQ=ARQ', 'ARQ/Pranchas=PR'], ['semigual']] as $map) {
			$t = self::exec(ProjectImportLegacy::class, ['owner' => 'cde', 'path' => $other, 'code' => self::code(), '--map' => $map]);
			self::assertSame(Command::FAILURE, $t->getStatusCode(), json_encode($map) . ': ' . $t->getDisplay());
		}
		// mapa explícito com nome de pasta qualquer
		$c2 = self::code();
		$t = self::exec(ProjectImportLegacy::class, ['owner' => 'cde', 'path' => $other, 'code' => $c2, '--map' => ['Outros docs=DOC', 'ELE=ELE']]);
		self::assertSame(Command::SUCCESS, $t->getStatusCode(), $t->getDisplay());
		self::assertSame(['ELE' => 'ELE', 'Outros docs' => 'DOC'], $this->track($c2)->getSettings()['legacy_map'] ?? null);

		// obra legada: equipe só pelo mapa; repair ignora; membros sem grupos gerenciados
		self::assertSame(Command::FAILURE, self::exec(TeamAdd::class, ['project' => $code, 'team' => 'MEC', 'name' => 'X'])->getStatusCode());
		self::assertStringContainsString('legacy', self::exec(Repair::class, ['project' => $code])->getDisplay());
		self::assertSame(0, self::exec(MemberAdd::class, ['project' => $code, 'principal' => 'ele1', 'role' => 'team_member', '--team' => 'ELE'])->getStatusCode());
		self::assertSame([], Server::get(IGroupManager::class)->search(ManagedGroups::PREFIX . $p->getId() . '-'), 'obra legada não tem grupos gerenciados');

		// access:check mostra a regra da camada 2 (inativa até a 1.6)
		$check = static function (string $sub) use ($code): array {
			$t = self::exec(AccessCheck::class, ['user' => 'ele1', 'project' => $code, 'path' => $sub, '--json' => true]);
			self::assertSame(0, $t->getStatusCode(), $t->getDisplay());
			return json_decode($t->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
		};
		$ele = $check('ELE/quadro.txt');
		self::assertTrue($ele['exists']);
		self::assertSame(ProjectService::PERMS_WORK, $ele['layer2'] & ProjectService::PERMS_WORK);
		self::assertFalse($ele['structural']);
		$arq = $check('ARQ/modelo.ifc');
		self::assertSame(1, $arq['layer2']);
		self::assertTrue($check('ELE')['structural']);
		self::assertFalse($ele['layer2_active']);
	}

	public function testMigrateLegacy(): void {
		$path = $this->legacyFolder();
		$legacyCode = self::code();
		self::assertSame(0, self::exec(ProjectImportLegacy::class, ['owner' => 'cde', 'path' => $path, 'code' => $legacyCode])->getStatusCode());
		$this->track($legacyCode);
		$before = self::hashes($path);

		// destino sem a equipe ELE → recusa com instrução
		$target = $this->createProject();
		$tc = $target->getCode();
		$shared = "CDE/$tc/Obra/01_COMPARTILHADO";
		$emptyTarget = self::hashes($shared);
		self::assertSame([], $emptyTarget);
		// a obra ISO do template tem ARQ/EST/ELE/HID; uma legada com equipe DOC exige team:add
		$other = $this->legacyFolder();
		$oc = self::code();
		self::assertSame(0, self::exec(ProjectImportLegacy::class, ['owner' => 'cde', 'path' => $other, 'code' => $oc, '--map' => 'Outros docs=DOC'])->getStatusCode());
		$this->track($oc);
		$t = self::exec(ProjectMigrateLegacy::class, ['legacy' => $oc, 'target' => $tc]);
		self::assertSame(Command::FAILURE, $t->getStatusCode());
		self::assertStringContainsString('bimcde:team:add', $t->getDisplay());
		// obras trocadas
		self::assertSame(Command::FAILURE, self::exec(ProjectMigrateLegacy::class, ['legacy' => $tc, 'target' => $legacyCode])->getStatusCode());

		// dry-run: lista e não copia nada
		$t = self::exec(ProjectMigrateLegacy::class, ['legacy' => $legacyCode, 'target' => $tc]);
		self::assertSame(Command::SUCCESS, $t->getStatusCode(), $t->getDisplay());
		self::assertStringContainsString('would-copy=3', $t->getDisplay());
		self::assertStringContainsString('unmapped=2', $t->getDisplay());
		self::assertSame([], self::hashes($shared));

		// execução, com relatório CSV
		$csv = sys_get_temp_dir() . '/bimcde-migr-' . bin2hex(random_bytes(4)) . '.csv';
		$this->tmpFiles[] = $csv;
		$t = self::exec(ProjectMigrateLegacy::class, ['legacy' => $legacyCode, 'target' => $tc, '--execute' => true, '--report' => $csv]);
		self::assertSame(Command::SUCCESS, $t->getStatusCode(), $t->getDisplay());
		self::assertStringContainsString('copied=3', $t->getDisplay());
		$after = self::hashes($shared);
		self::assertSame([
			'ARQ/Pranchas/A-0001.pdf' => $before['ARQ/Pranchas/A-0001.pdf'],
			'ARQ/modelo.ifc' => $before['ARQ/modelo.ifc'],
			'ELE/quadro.txt' => $before['ELE/quadro.txt'],
		], $after);
		self::assertSame($before, self::hashes($path), 'a origem não pode mudar');
		$lines = array_map(static fn (string $l) => str_getcsv($l, ',', '"', ''), file($csv, FILE_IGNORE_NEW_LINES) ?: []);
		self::assertSame(['status', 'team', 'source', 'target', 'size', 'sha256', 'state', 'revision'], $lines[0]);
		self::assertCount(6, $lines); // cabeçalho + 3 copiados + 2 fora do mapa
		$copied = array_values(array_filter($lines, static fn ($l) => $l[0] === 'copied'));
		self::assertSame(['shared', '1'], [$copied[0][6], $copied[0][7]]);

		// compare-trees.py confirma pelo disco
		$data = rtrim((string)Server::get(IConfig::class)->getSystemValue('datadirectory'), '/');
		$tool = dirname(__DIR__, 3) . '/dev/tools/compare-trees.py';
		$args = '';
		foreach (['ARQ', 'ELE'] as $team) {
			$args .= ' ' . escapeshellarg("$data/cde/files/$path/$team") . ' ' . escapeshellarg("$data/cde/files/$shared/$team");
		}
		exec('python3 ' . escapeshellarg($tool) . $args . ' 2>&1', $out, $rc);
		self::assertSame(0, $rc, implode("\n", $out));

		// reexecução idempotente; conflito não sobrescreve e dá saída 1
		$t = self::exec(ProjectMigrateLegacy::class, ['legacy' => $legacyCode, 'target' => $tc, '--execute' => true]);
		self::assertSame(Command::SUCCESS, $t->getStatusCode());
		self::assertStringContainsString('identical=3', $t->getDisplay());
		$home = Server::get(ServiceAccount::class)->folder();
		$file = $home->get("$shared/ELE/quadro.txt");
		self::assertInstanceOf(File::class, $file);
		$file->putContent('alterado');
		$t = self::exec(ProjectMigrateLegacy::class, ['legacy' => $legacyCode, 'target' => $tc, '--execute' => true]);
		self::assertSame(Command::FAILURE, $t->getStatusCode());
		self::assertStringContainsString('[conflict] ELE/quadro.txt', $t->getDisplay());
		self::assertSame('alterado', $file->getContent());
		exec('python3 ' . escapeshellarg($tool) . $args . ' 2>&1', $out, $rc);
		self::assertSame(1, $rc, 'compare-trees acusa a diferença');

		$audit = array_map(static fn ($e) => $e->getAction(), Server::get(AuditEntryMapper::class)->findByProject($target->getId()));
		self::assertContains('project.migrated', $audit);
	}

	public function testSeedLegacyProject(): void {
		$home = Server::get(ServiceAccount::class)->folder();
		if (!$home->nodeExists('Obras/Obra Legada')) {
			self::markTestSkipped('obra legada do seed ausente');
		}
		$path = 'Obras/Obra Legada';
		$before = self::hashes($path);
		$lc = self::code();
		$t = self::exec(ProjectImportLegacy::class, ['owner' => 'cde', 'path' => $path, 'code' => $lc]);
		self::assertSame(Command::SUCCESS, $t->getStatusCode(), $t->getDisplay());
		$this->track($lc);
		// o acesso de hoje vem do share do seed (legado-todos); o access:check o mostra
		$t = self::exec(AccessCheck::class, ['user' => 'ele1', 'project' => $lc, 'path' => 'ARQ', '--json' => true]);
		$r = json_decode($t->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
		self::assertSame(['legacy-group', 'legado-todos', true], [$r['shares'][0]['kind'] ?? null, $r['shares'][0]['group'] ?? null, $r['shares'][0]['member'] ?? null]);
		self::assertSame('/Obra Legada/ARQ', $r['user_path']);
		$t = self::exec(AccessCheck::class, ['user' => 'externo1', 'project' => $lc, 'path' => 'ARQ', '--json' => true]);
		self::assertNull(json_decode($t->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['effective']);

		$target = $this->createProject();
		$t = self::exec(ProjectMigrateLegacy::class, ['legacy' => $lc, 'target' => $target->getCode(), '--execute' => true]);
		self::assertSame(Command::SUCCESS, $t->getStatusCode(), $t->getDisplay());
		self::assertStringContainsString('copied=' . count($before), $t->getDisplay());
		self::assertSame($before, self::hashes($path));

		$data = rtrim((string)Server::get(IConfig::class)->getSystemValue('datadirectory'), '/');
		$args = '';
		foreach (['ARQ', 'EST', 'ELE', 'HID'] as $team) {
			$args .= ' ' . escapeshellarg("$data/cde/files/$path/$team") . ' ' . escapeshellarg("$data/cde/files/CDE/{$target->getCode()}/Obra/01_COMPARTILHADO/$team");
		}
		exec('python3 ' . escapeshellarg(dirname(__DIR__, 3) . '/dev/tools/compare-trees.py') . $args . ' 2>&1', $out, $rc);
		self::assertSame(0, $rc, implode("\n", $out));
	}
}
