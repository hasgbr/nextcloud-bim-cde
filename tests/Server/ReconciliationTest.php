<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Server;

use OCA\BimCde\AppInfo\Application;
use OCA\BimCde\Command\Reconcile;
use OCA\BimCde\Service\LegacyService;
use OCA\BimCde\Service\ManagedGroups;
use OCA\BimCde\Service\ReconciliationService;
use OCA\BimCde\Service\ServiceAccount;
use OCA\BimCde\SetupCheck\ReconciliationCheck;
use OCP\BackgroundJob\IJobList;
use OCP\Files\Folder;
use OCP\IAppConfig;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\Server;
use OCP\SetupCheck\SetupResult;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * P.1: reconciliação ao reabilitar o app. Desativar o app de verdade no meio da suíte derrubaria os
 * demais testes, então o "intervalo sem o app" é simulado: alterações feitas por fora (grupo
 * gerenciado, arquivo de obra legada) e o `disabled_at` que o `AppDisabledListener` gravaria. O ciclo
 * completo (desativar, mexer, reativar) está no roteiro de QA manual (bloco P).
 */
class ReconciliationTest extends TestCase {
	use CreatesProjects;

	/** @var list<string> */
	private array $tmpFolders = [];

	protected function tearDown(): void {
		$this->cleanupProjects();
		$home = Server::get(ServiceAccount::class)->folder();
		foreach ($this->tmpFolders as $p) {
			if ($home->nodeExists($p)) {
				$home->get($p)->delete();
			}
		}
		$cfg = Server::get(IAppConfig::class);
		foreach ([ReconciliationService::KEY_PENDING, ReconciliationService::KEY_DISABLED_AT, ReconciliationService::KEY_LAST] as $k) {
			$cfg->deleteKey(Application::APP_ID, $k);
		}
	}

	public function testAnIsoProjectIsRepairedAfterTheWindow(): void {
		$p = $this->createProject();
		$svc = Server::get(ReconciliationService::class);
		$gm = Server::get(IGroupManager::class);
		$gid = ManagedGroups::members($p->getId());
		$intruder = Server::get(IUserManager::class)->get('externo1');
		self::assertNotNull($intruder);

		// "durante o intervalo": alguém mexe no grupo gerenciado (sem o app, nada desfaria)
		Server::get(IAppConfig::class)->setValueInt(Application::APP_ID, ReconciliationService::KEY_DISABLED_AT, time() - 600, lazy: true);
		$gm->get($gid)?->addUser($intruder);

		$window = $svc->schedule('test');
		self::assertNotNull($window);
		self::assertSame('disabled_event', $window['source']);
		self::assertTrue($svc->isPending());
		self::assertTrue(Server::get(IJobList::class)->has(\OCA\BimCde\BackgroundJob\ReconcileJob::class, null));
		self::assertSame(SetupResult::INFO, Server::get(ReconciliationCheck::class)->run()->getSeverity());

		$summary = $svc->run(null, 'test', $p->getCode());
		self::assertArrayHasKey($p->getCode(), $summary['iso'], json_encode($summary));
		self::assertNotContains('externo1', array_map(static fn ($u) => $u->getUID(), $gm->get($gid)?->getUsers() ?? []));
		self::assertSame($window['from'], $summary['from']);
		self::assertGreaterThan(0, $summary['findings']);

		// ainda pendente (rodou só uma obra); a rodada completa limparia
		self::assertTrue($svc->isPending());
		Server::get(IAppConfig::class)->deleteKey(Application::APP_ID, ReconciliationService::KEY_PENDING);
		self::assertSame(SetupResult::WARNING, Server::get(ReconciliationCheck::class)->run()->getSeverity());
		self::assertTrue($svc->acknowledge('test'));
		self::assertSame(SetupResult::SUCCESS, Server::get(ReconciliationCheck::class)->run()->getSeverity());
		self::assertFalse($svc->acknowledge('test'), 'conferir duas vezes não faz nada');
	}

	public function testLegacyChangesInTheWindowAreListedForReview(): void {
		$path = 'Obras/R' . strtoupper(bin2hex(random_bytes(3)));
		$home = Server::get(ServiceAccount::class)->folder();
		$obras = $home->nodeExists('Obras') ? $home->get('Obras') : $home->newFolder('Obras');
		self::assertInstanceOf(Folder::class, $obras);
		$root = $obras->newFolder(basename($path));
		$this->tmpFolders[] = $path;
		$root->newFolder('ARQ')->newFile('antigo.ifc', 'antes');
		$root->newFolder('Gestao')->newFile('ata.txt', 'antes');
		$code = self::code();
		Server::get(LegacyService::class)->import(Server::get(ServiceAccount::class)->uid(), $path, $code, null, ['ARQ' => 'ARQ'], false, 'test');
		$this->track($code);

		// o mtime tem resolução de segundo e o corte é inclusivo: sem esta espera os arquivos criados
		// antes (no mesmo segundo) entrariam na lista
		sleep(1);
		$since = time();
		sleep(1);
		$root->get('Gestao')->newFile('alterado-sem-app.txt', 'durante o intervalo');
		$root->get('ARQ')->newFile('novo.ifc', 'durante o intervalo');

		$t = new CommandTester(Server::get(Reconcile::class));
		$t->execute(['project' => $code, '--since' => gmdate('Y-m-d\TH:i:s', $since), '--json' => true]);
		$summary = json_decode($t->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
		$legacy = $summary['legacy'][$code] ?? null;
		self::assertIsArray($legacy, $t->getDisplay());
		self::assertSame([2, 1], [$legacy['total'], $legacy['outsideTeams']]);
		$paths = array_column($legacy['changed'], 'teamArea', 'path');
		self::assertSame(['Gestao/alterado-sem-app.txt' => false, 'ARQ/novo.ifc' => true], $paths);
		self::assertSame(1, $t->getStatusCode(), 'há algo a revisar');
		// nada foi desfeito: o arquivo continua lá
		self::assertTrue($root->nodeExists('Gestao/alterado-sem-app.txt'));
	}
}
