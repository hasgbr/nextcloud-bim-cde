<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Server\Api;

use GuzzleHttp\Psr7\Response;
use OCA\BimCde\Command\ConsistencyCheck;
use OCA\BimCde\Command\IntegrityVerify;
use OCA\BimCde\Db\AuditEntryMapper;
use OCA\BimCde\Db\ContainerMapper;
use OCA\BimCde\Db\Member;
use OCA\BimCde\Db\Project;
use OCA\BimCde\Db\ProjectMapper;
use OCA\BimCde\Db\TeamMapper;
use OCA\BimCde\Model\Role;
use OCA\BimCde\Service\IntegrityService;
use OCA\BimCde\Service\IntegrityStore;
use OCA\BimCde\Service\MemberService;
use OCA\BimCde\Service\PackageService;
use OCA\BimCde\Service\ReviewService;
use OCA\BimCde\Service\ServiceAccount;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\IDBConnection;
use OCP\Notification\IManager;
use OCP\Server;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Etapa 5.11: verificação de integridade (R-02, R-09). Cópias vigentes adulteradas, apagadas ou sem registro,
 * arquivos órfãos, janela de graça, recuperação, aviso aos administradores (sino, auditoria e barra lateral),
 * resultado na API e os comandos `occ bimcde:integrity:verify` e `bimcde:consistency:check`.
 */
class IntegrityTest extends BcfApiTestCase {
	/** A obra é montada uma vez por classe (criar obra e membros custa ~6 s); cada teste cria e apaga os próprios contêineres. */
	private static ?Project $fixture = null;
	private static ?self $owner = null;

	private Project $p;
	/** Maior id da auditoria antes do teste: só o que vem depois conta. */
	private int $auditFloor = 0;

	protected function setUp(): void {
		// nesta CLI o app Notifications não vem carregado, e sem ele `notify()` não grava nada
		Server::get(\OCP\App\IAppManager::class)->loadApp('notifications');
		parent::setUp();
		if (self::$fixture === null) {
			Server::get(IDBConnection::class)->getQueryBuilder()->delete('ratelimit_entries')->executeStatement();
			self::$owner = $this;
			self::$fixture = $this->setupProject();
			$ms = Server::get(MemberService::class);
			$teams = Server::get(TeamMapper::class);
			$ms->add(self::$fixture->getId(), Member::PRINCIPAL_USER, 'arq_lider', Role::TeamLead, $teams->findByProjectAndCode(self::$fixture->getId(), 'ARQ')->getId(), 'test');
			$ms->add(self::$fixture->getId(), Member::PRINCIPAL_USER, 'contratante1', Role::Appointing, null, 'test');
			// classes anteriores no mesmo processo deixam o sistema de arquivos dos usuários montado sem os
			// compartilhamentos desta obra nova (em produção cada requisição monta tudo do zero; LESSONS 1.4)
			\OC_Util::tearDownFS();
			Server::get(\OCA\BimCde\Service\ProjectAccessService::class)->clearCache();
		}
		$this->p = self::$fixture;
		$this->resetWorkflow();
		$this->auditFloor = $this->lastAuditId();
		$this->clearBell();
	}

	protected function tearDown(): void {
		$this->clearBell();
		$this->resetWorkflow();
	}

	public static function tearDownAfterClass(): void {
		if (self::$owner !== null) {
			self::$owner->cleanupFixture();
		}
		self::$owner = null;
		self::$fixture = null;
	}

	/** Deixa a obra como nova: sem contêineres, pedidos, pacotes, arquivos das áreas controladas nem resultado de verificação. */
	private function resetWorkflow(): void {
		$db = Server::get(IDBConnection::class);
		$pid = $this->p->getId();
		$ids = static function (string $table) use ($db, $pid): array {
			$qb = $db->getQueryBuilder();
			$qb->select('id')->from($table)->where($qb->expr()->eq('project_id', $qb->createNamedParameter($pid, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
			$res = $qb->executeQuery();
			$out = $res->fetchFirstColumn();
			$res->closeCursor();
			return $out;
		};
		$byParent = static function (string $table, string $col, array $parents) use ($db): void {
			if ($parents === []) {
				return;
			}
			$qb = $db->getQueryBuilder();
			$qb->delete($table)->where($qb->expr()->in($col, $qb->createNamedParameter($parents, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)))->executeStatement();
		};
		$byParent('bimcde_container_revisions', 'container_id', $ids('bimcde_containers'));
		$byParent('bimcde_pkg_items', 'package_id', $ids('bimcde_packages'));
		foreach (['bimcde_packages', 'bimcde_reviews', 'bimcde_containers'] as $t) {
			$qb = $db->getQueryBuilder();
			$qb->delete($t)->where($qb->expr()->eq('project_id', $qb->createNamedParameter($pid, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))->executeStatement();
		}
		foreach (['WIP/ARQ', 'Obra/01_COMPARTILHADO/ARQ', 'Obra/02_PUBLICADO/ARQ', 'Obra/03_ARQUIVADO/ARQ', '_STAGING'] as $dir) {
			$folder = $this->root()->get($dir);
			if ($folder instanceof Folder) {
				foreach ($folder->getDirectoryListing() as $child) {
					$child->delete();
				}
			}
		}
		Server::get(IntegrityStore::class)->forget($pid);
	}

	private function lastAuditId(): int {
		$rows = Server::get(AuditEntryMapper::class)->findByProject($this->p->getId(), 1);
		return $rows === [] ? 0 : $rows[0]->getId();
	}

	private function clearBell(): void {
		$m = Server::get(IManager::class);
		foreach (['gestor1', 'coord1'] as $uid) {
			$n = $m->createNotification();
			$n->setApp('bimcde')->setUser($uid);
			$m->markProcessed($n);
		}
	}

	private function api(string $user, string $method, string $path, ?array $body = null): Response {
		[$client, $token] = $this->session($user);
		$options = ['headers' => ['requesttoken' => $token]];
		if ($body !== null) {
			$options['json'] = $body;
		}
		return $client->request($method, 'index.php/apps/bimcde/api/v1/projects/' . $this->p->getId() . '/' . $path, $options);
	}

	/** @return array<string, mixed> */
	private function ok(Response $r, int $status = 200): array {
		self::assertSame($status, $r->getStatusCode(), (string)$r->getBody());
		return $this->json($r);
	}

	private function cname(string $n): string {
		return $this->p->getCode() . "-ARQ-ZZ-ZZ-M3-A-$n";
	}

	private function root(): Folder {
		$node = Server::get(ServiceAccount::class)->folder()->get('CDE/' . $this->p->getCode());
		self::assertInstanceOf(Folder::class, $node);
		return $node;
	}

	private function at(string $path): File {
		$n = $this->root()->get($path);
		self::assertInstanceOf(File::class, $n);
		return $n;
	}

	/** Leva um arquivo do WIP até Publicado, direto pelos serviços (sem HTTP). @return int o id do contêiner */
	private function published(string $n, string $content): int {
		$dir = $this->root()->get('WIP/ARQ');
		self::assertInstanceOf(Folder::class, $dir);
		$file = $dir->newFile($this->cname($n) . '.ifc', '');
		$file->putContent($content);
		$reviews = Server::get(ReviewService::class);
		$review = $reviews->submit($this->p, 'arq1', $file->getId(), ['suitability_code' => 'coordination', 'title' => "Item $n"]);
		$reviews->approve($this->p, 'arq_lider', $review->getId());
		$id = Server::get(ContainerMapper::class)->findByContainerId($this->p->getId(), $this->cname($n))->getId();
		$packages = Server::get(PackageService::class);
		$pkg = $packages->create($this->p, 'coord1', 'Entrega', null, [$id]);
		$packages->submit($this->p, 'coord1', $pkg->getId());
		$packages->authorize($this->p, 'coord1', $pkg->getId());
		$packages->accept($this->p, 'contratante1', $pkg->getId());
		return $id;
	}

	/** Faz a última mexida do contêiner parecer antiga (fora da janela de graça). */
	private function ageContainer(int $id): void {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->update('bimcde_containers')->set('updated_at', $qb->createNamedParameter(time() - 7200))->where($qb->expr()->eq('id', $qb->createNamedParameter($id, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))->executeStatement();
	}

	/** @return array<string, mixed> */
	private function check(bool $full = true, int $grace = 0): array {
		return Server::get(IntegrityService::class)->run(Server::get(ProjectMapper::class)->find($this->p->getId()), $full, 'test', $grace);
	}

	/** @return list<string> */
	private function codes(array $result): array {
		return array_map(static fn (array $p): string => (string)$p['code'], $result['problems']);
	}

	/** @return list<string> */
	private function actions(): array {
		return array_values(array_map(static fn ($a) => $a->getAction(), array_filter(Server::get(AuditEntryMapper::class)->findByProject($this->p->getId(), 500), fn ($a) => $a->getId() > $this->auditFloor)));
	}

	/** @return list<string> os avisos de integridade do sino (há outros avisos do fluxo, de outros assuntos) */
	private function bell(string $uid): array {
		$r = $this->ocs($uid, 'GET', 'apps/notifications/api/v2/notifications');
		self::assertSame(200, $r->getStatusCode(), (string)$r->getBody());
		$data = json_decode((string)$r->getBody(), true)['ocs']['data'] ?? [];
		return array_values(array_map(static fn (array $n) => (string)$n['subject'], array_filter($data, static fn (array $n) => ($n['app'] ?? '') === 'bimcde' && ($n['object_type'] ?? '') === 'integrity')));
	}

	public function testAnUntouchedProjectIsClean(): void {
		$id = $this->published('0001', 'planta v1');
		$r = $this->check();
		self::assertTrue($r['ok'], json_encode($r['problems']));
		self::assertSame(2, $r['files'], 'a cópia compartilhada e a publicada');
		self::assertSame(2, $r['hashed']);
		self::assertSame([], $r['problems']);
		self::assertNotContains('integrity.failed', $this->actions());
		self::assertFalse(Server::get(IntegrityStore::class)->hasWarning($this->p->getId(), $id));
	}

	public function testAPublishedFileChangedBehindTheAppIsDetectedAndRecovers(): void {
		$id = $this->published('0001', 'planta v1');
		$name = $this->cname('0001') . '.ifc';
		$published = $this->at("Obra/02_PUBLICADO/ARQ/$name");
		$published->putContent('planta v2'); // mesmo tamanho, outro conteúdo
		$r = $this->check();
		self::assertFalse($r['ok']);
		self::assertSame(['hash_mismatch'], $this->codes($r));
		self::assertSame($this->cname('0001'), $r['problems'][0]['container']);
		self::assertSame('published', $r['problems'][0]['kind']);
		self::assertSame("Obra/02_PUBLICADO/ARQ/$name", $r['problems'][0]['path']);
		self::assertTrue(Server::get(IntegrityStore::class)->hasWarning($this->p->getId(), $id));
		self::assertContains('integrity.failed', $this->actions());
		self::assertNotEmpty($this->bell('gestor1'), 'o administrador recebe o aviso no sino');
		self::assertSame([], $this->bell('coord1'), 'quem não administra não recebe');

		// rodar de novo sem mudança não repete auditoria nem aviso
		$before = count(array_filter($this->actions(), static fn ($a) => $a === 'integrity.failed'));
		$this->check();
		self::assertSame($before, count(array_filter($this->actions(), static fn ($a) => $a === 'integrity.failed')));

		// o conteúdo de volta: a verificação normaliza e audita a recuperação
		$published->putContent('planta v1');
		$r = $this->check();
		self::assertTrue($r['ok'], json_encode($r['problems']));
		self::assertContains('integrity.recovered', $this->actions());
		self::assertFalse(Server::get(IntegrityStore::class)->hasWarning($this->p->getId(), $id));
		self::assertSame([], $this->bell('gestor1'), 'o aviso antigo sai do sino quando o problema some');
	}

	public function testADifferentSizeIsReportedAndTheQuickCheckDoesNotReadContents(): void {
		$this->published('0001', 'planta v1');
		$name = $this->cname('0001') . '.ifc';
		$this->at("Obra/01_COMPARTILHADO/ARQ/$name")->putContent('planta v1 acrescida');
		$svc = Server::get(IntegrityService::class);
		$p = Server::get(ProjectMapper::class)->find($this->p->getId());
		// verificação rápida: só existência e tamanho, nada de SHA (`since` no futuro e sem amostra)
		$quick = $svc->verify($p, false, PHP_INT_MAX, time() + 86400, 0, false);
		self::assertSame(['size_mismatch'], $this->codes($quick), json_encode($quick['problems']));
		self::assertSame(0, $quick['hashed']);
		$full = $this->check();
		self::assertSame(['size_mismatch'], $this->codes($full));
	}

	public function testAMissingFileIsReported(): void {
		$id = $this->published('0001', 'planta v1');
		$name = $this->cname('0001') . '.ifc';
		$this->at("Obra/01_COMPARTILHADO/ARQ/$name")->delete();
		$r = $this->check();
		self::assertFalse($r['ok']);
		self::assertSame(['missing'], $this->codes($r));
		self::assertTrue(Server::get(IntegrityStore::class)->hasWarning($this->p->getId(), $id));
	}

	public function testOrphansInTheControlledAreasAreReported(): void {
		$this->published('0001', 'planta v1');
		$shared = $this->root()->get('Obra/01_COMPARTILHADO/ARQ');
		self::assertInstanceOf(Folder::class, $shared);
		$shared->newFile('solto.pdf', 'sem registro');
		$archive = $this->root()->get('Obra/03_ARQUIVADO/ARQ');
		self::assertInstanceOf(Folder::class, $archive);
		$archive->newFolder('ID-SEM-CONTEINER');
		$r = $this->check();
		self::assertSame(['orphan', 'orphan'], $this->codes($r));
		$paths = array_map(static fn (array $p) => $p['path'], $r['problems']);
		sort($paths);
		self::assertSame(['Obra/01_COMPARTILHADO/ARQ/solto.pdf', 'Obra/03_ARQUIVADO/ARQ/ID-SEM-CONTEINER'], $paths);
	}

	public function testRecentChangesAreLeftForTheNextRun(): void {
		$id = $this->published('0001', 'planta v1');
		$this->ageContainer($id);
		$name = $this->cname('0001') . '.ifc';
		$this->at("Obra/02_PUBLICADO/ARQ/$name")->putContent('planta v2');
		// a cópia compartilhada, sem mexer, já é antiga (a aprovação foi há horas)
		$this->at("Obra/01_COMPARTILHADO/ARQ/$name")->touch(time() - 7200);
		$shared = $this->root()->get('Obra/01_COMPARTILHADO/ARQ');
		self::assertInstanceOf(Folder::class, $shared);
		$shared->newFile('recente.pdf', 'chegou agora');
		// com a janela de graça (padrão), uma aprovação em andamento não vira falso positivo
		$r = $this->check(true, IntegrityService::GRACE);
		self::assertTrue($r['ok'], json_encode($r['problems']));
		self::assertSame(1, $r['deferred']);
		self::assertSame(1, $r['hashed']);
	}

	public function testADeferredFileIsReadOnTheNextDailyRun(): void {
		$id = $this->published('0001', 'planta v1');
		$this->ageContainer($id);
		$name = $this->cname('0001') . '.ifc';
		$this->at("Obra/01_COMPARTILHADO/ARQ/$name")->touch(time() - 7200);
		$this->at("Obra/02_PUBLICADO/ARQ/$name")->putContent('planta v2');
		// hoje o arquivo mexido há pouco fica para depois (e não aparece como problema)...
		$r = $this->check(false, IntegrityService::GRACE);
		self::assertTrue($r['ok'], json_encode($r['problems']));
		self::assertSame(1, $r['deferred']);
		// ...e na execução seguinte, mesmo diária (sem `--full`, sem mtime novo, talvez fora da amostra), é relido
		$r = $this->check(false, 0);
		self::assertSame(['hash_mismatch'], $this->codes($r));
	}

	public function testAProblemDoesNotVanishOnTheNextDailyRun(): void {
		$id = $this->published('0001', 'planta v1');
		$this->ageContainer($id);
		$name = $this->cname('0001') . '.ifc';
		$this->at("Obra/02_PUBLICADO/ARQ/$name")->putContent('planta v2');
		self::assertSame(['hash_mismatch'], $this->codes($this->check(true, 0)));
		// execuções diárias seguintes (sem `--full`): o arquivo com problema é sempre relido, não some por sair da amostra
		for ($i = 0; $i < 3; $i++) {
			self::assertSame(['hash_mismatch'], $this->codes($this->check(false, 0)), "execução $i");
		}
		self::assertNotContains('integrity.recovered', $this->actions());
	}

	public function testAFileTouchedEveryDayDoesNotEscapeForever(): void {
		$id = $this->published('0001', 'planta v1');
		$this->ageContainer($id);
		$name = $this->cname('0001') . '.ifc';
		$f = $this->at("Obra/02_PUBLICADO/ARQ/$name");
		$f->putContent('planta v2');
		$seen = [];
		for ($i = 0; $i < 4; $i++) {
			$f->touch(time());
			$seen[] = $this->codes($this->check(false, IntegrityService::GRACE));
		}
		// adiado nas duas primeiras execuções; a terceira lê mesmo assim
		self::assertSame([[], [], ['hash_mismatch'], ['hash_mismatch']], $seen);
	}

	public function testACopyMovedOutOfItsAreaIsReported(): void {
		$this->published('0001', 'planta v1');
		$name = $this->cname('0001') . '.ifc';
		$wip = $this->root()->get('WIP/ARQ');
		self::assertInstanceOf(Folder::class, $wip);
		$this->at("Obra/02_PUBLICADO/ARQ/$name")->move($wip->getPath() . '/publicado-fora.ifc');
		$r = $this->check();
		self::assertSame(['misplaced'], $this->codes($r));
		self::assertSame('WIP/ARQ/publicado-fora.ifc', $r['problems'][0]['path']);
	}

	public function testAnApprovalInProgressIsNotReported(): void {
		$id = $this->published('0001', 'planta v1');
		$this->ageContainer($id);
		$c = Server::get(ContainerMapper::class)->find($id);
		$review = Server::get(ReviewService::class)->submit($this->p, 'arq1', $c->getFileidWip(), ['suitability_code' => 'coordination', 'title' => 'Nova revisão']);
		// a aprovação trocou o arquivo compartilhado e ainda não gravou o registro
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->update('bimcde_reviews')->set('status', $qb->createNamedParameter('approving'))->where($qb->expr()->eq('id', $qb->createNamedParameter($review->getId(), \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))->executeStatement();
		$this->at('Obra/01_COMPARTILHADO/ARQ/' . $this->cname('0001') . '.ifc')->delete();
		$r = $this->check(true, 0);
		self::assertTrue($r['ok'], json_encode($r['problems']));
		self::assertSame(2, $r['deferred']);
	}

	public function testHiddenAndLooseFilesAreOrphansButReviewTemporariesAreNot(): void {
		$this->published('0001', 'planta v1');
		$shared = $this->root()->get('Obra/01_COMPARTILHADO/ARQ');
		self::assertInstanceOf(Folder::class, $shared);
		$shared->newFile('.escondido.ifc', 'plantado');
		$shared->newFile('.' . $this->cname('0002') . '.ifc.review77', 'temporário da aprovação');
		$archive = $this->root()->get('Obra/03_ARQUIVADO/ARQ');
		self::assertInstanceOf(Folder::class, $archive);
		$archive->newFile('solto.ifc', 'direto na pasta da equipe');
		$r = $this->check();
		$paths = array_map(static fn (array $p) => $p['path'], $r['problems']);
		sort($paths);
		self::assertSame(['Obra/01_COMPARTILHADO/ARQ/.escondido.ifc', 'Obra/03_ARQUIVADO/ARQ/solto.ifc'], $paths);
	}

	public function testTheApiAndTheSidebarShowTheResultOnlyToTheAdmin(): void {
		self::assertSame(['checked' => false], $this->ok($this->api('gestor1', 'GET', 'integrity')));
		$id = $this->published('0001', 'planta v1');
		$this->at('Obra/02_PUBLICADO/ARQ/' . $this->cname('0001') . '.ifc')->putContent('planta v2');
		$this->check();
		// o Apache guarda a configuração do app em cache local por ~3 s: espera só o necessário
		$body = [];
		for ($i = 0; $i < 12; $i++) {
			$body = $this->ok($this->api('gestor1', 'GET', 'integrity'));
			if ($body['checked']) {
				break;
			}
			usleep(500000);
		}
		self::assertTrue($body['checked']);
		self::assertFalse($body['ok']);
		self::assertSame(1, $body['problemCount']);
		self::assertSame('hash_mismatch', $body['problems'][0]['code']);
		self::assertStringContainsString($this->cname('0001'), $body['problems'][0]['message']);
		foreach (['coord1', 'arq1', 'leitor1', 'externo1'] as $user) {
			self::assertSame(403, $this->api($user, 'GET', 'integrity')->getStatusCode(), $user);
		}
		// a barra lateral do contêiner: só o administrador vê o aviso
		self::assertTrue($this->ok($this->api('gestor1', 'GET', "containers/$id"))['container']['integrityWarning']);
		self::assertFalse($this->ok($this->api('arq1', 'GET', "containers/$id"))['container']['integrityWarning']);
	}

	public function testOccCommands(): void {
		$this->published('0001', 'planta v1');
		$run = static function (string $class, array $input): CommandTester {
			$t = new CommandTester(Server::get($class));
			$t->execute($input);
			return $t;
		};
		$code = $this->p->getCode();
		$t = $run(IntegrityVerify::class, ['project' => $code, '--grace' => '0', '--full' => true]);
		self::assertSame(Command::SUCCESS, $t->getStatusCode(), $t->getDisplay());
		self::assertStringContainsString("$code: OK", $t->getDisplay());
		$t = $run(ConsistencyCheck::class, ['project' => $code]);
		self::assertSame(Command::SUCCESS, $t->getStatusCode(), $t->getDisplay());
		self::assertSame(Command::FAILURE, $run(IntegrityVerify::class, ['project' => 'NAOEXISTE'])->getStatusCode());

		$this->at('Obra/02_PUBLICADO/ARQ/' . $this->cname('0001') . '.ifc')->putContent('planta v2');
		$t = $run(IntegrityVerify::class, ['project' => $code, '--grace' => '0', '--full' => true]);
		self::assertSame(Command::FAILURE, $t->getStatusCode(), $t->getDisplay());
		self::assertStringContainsString('checksum', $t->getDisplay());
		$json = json_decode($run(IntegrityVerify::class, ['project' => $code, '--grace' => '0', '--full' => true, '--json' => true])->getDisplay(), true);
		self::assertFalse($json[$code]['ok']);

		// o consistency:check não lê conteúdo (mesmo tamanho passa), mas acusa o que falta
		self::assertSame(Command::SUCCESS, $run(ConsistencyCheck::class, ['project' => $code])->getStatusCode());
		$this->at('Obra/01_COMPARTILHADO/ARQ/' . $this->cname('0001') . '.ifc')->delete();
		$t = $run(ConsistencyCheck::class, ['project' => $code]);
		self::assertSame(Command::FAILURE, $t->getStatusCode(), $t->getDisplay());
		self::assertStringContainsString('missing', $t->getDisplay());
	}
}
