<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Server\Api;

use GuzzleHttp\Psr7\Response;
use OCA\BimCde\Audit\AuditChainVerifier;
use OCA\BimCde\Audit\AuditExport;
use OCA\BimCde\Command\AuditExportCommand;
use OCA\BimCde\Command\AuditVerify;
use OCA\BimCde\Command\ProjectSensitive;
use OCA\BimCde\Db\AuditEntry;
use OCA\BimCde\Db\AuditEntryMapper;
use OCA\BimCde\Db\Member;
use OCA\BimCde\Db\MemberMapper;
use OCA\BimCde\Db\Project;
use OCA\BimCde\Db\ProjectMapper;
use OCA\BimCde\Exception\ProjectException;
use OCA\BimCde\Model\Role;
use OCA\BimCde\Service\AuditService;
use OCA\BimCde\Service\MemberService;
use OCA\BimCde\Service\SensitiveProjectService;
use OCA\BimCde\Service\ServiceAccount;
use OCA\BimCde\Spreadsheet\Csv;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\Folder;
use OCP\IDBConnection;
use OCP\Server;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Etapa 5.10: trilha de auditoria com hash encadeado (ISO-16, R-02): selo por registro e por obra, detecção de
 * registro alterado, apagado (no meio e no fim) e inserido por fora, exportação assinada e sua conferência,
 * `occ bimcde:audit:verify`, relatório de participação e auditoria opcional de leituras em obra sensível.
 */
class AuditChainTest extends BcfApiTestCase {
	private Project $p;
	private IDBConnection $db;

	protected function setUp(): void {
		parent::setUp();
		$this->db = Server::get(IDBConnection::class);
		$this->db->getQueryBuilder()->delete('ratelimit_entries')->executeStatement();
		$this->p = $this->setupProject();
	}

	private function api(string $user, string $method, string $path): Response {
		[$client, $token] = $this->session($user);
		return $client->request($method, 'index.php/apps/bimcde/api/v1/projects/' . $this->p->getId() . '/' . $path, ['headers' => ['requesttoken' => $token]]);
	}

	/** @return array<string, mixed> */
	private function ok(Response $r, int $status = 200): array {
		self::assertSame($status, $r->getStatusCode(), (string)$r->getBody());
		return $this->json($r);
	}

	/** @return list<AuditEntry> */
	private function rows(?int $chain = null): array {
		return Server::get(AuditEntryMapper::class)->chainBatch($chain ?? $this->p->getId(), 0, 10000);
	}

	/** @return array{ok: bool, unsealed: int, strays: int, chains: list<array<string, mixed>>} */
	private function verify(?int $chain = null): array {
		return Server::get(AuditChainVerifier::class)->verify($chain ?? $this->p->getId());
	}

	/** @return list<string> */
	private function codes(?int $chain = null): array {
		$r = $this->verify($chain);
		return array_map(static fn (array $x): string => $x['code'] . '@' . $x['seq'], $r['chains'][0]['problems'] ?? []);
	}

	private function sql(string $table, array $set, string $where, int|string $value): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update($table);
		foreach ($set as $col => $v) {
			$qb->set($col, $qb->createNamedParameter($v));
		}
		$qb->where($qb->expr()->eq($where, $qb->createNamedParameter($value, is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR)))->executeStatement();
	}

	private function seqRow(int $seq): AuditEntry {
		foreach ($this->rows() as $e) {
			if ($e->getSeq() === $seq) {
				return $e;
			}
		}
		self::fail("sem o registro $seq");
	}

	private function deleteSeq(int $seq): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete('bimcde_audit')->where($qb->expr()->eq('id', $qb->createNamedParameter($this->seqRow($seq)->getId(), IQueryBuilder::PARAM_INT)))->executeStatement();
	}

	public function testEveryEntryIsSealedAndChainedPerProject(): void {
		$rows = $this->rows();
		self::assertGreaterThanOrEqual(5, count($rows), 'a criação da obra e os membros geram registros');
		$prev = null;
		foreach ($rows as $i => $e) {
			self::assertSame($i + 1, $e->getSeq());
			self::assertSame($this->p->getId(), $e->getChainId());
			self::assertSame($prev, $e->getPrevHash());
			self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string)$e->getEntryHash());
			$prev = $e->getEntryHash();
		}
		$r = $this->verify();
		self::assertTrue($r['ok'], json_encode($r));
		self::assertSame(count($rows), $r['chains'][0]['entries']);
		self::assertSame(['seq' => count($rows), 'hash' => $prev], $r['chains'][0]['head']);

		// outra obra tem a sua cadeia, começando em 1
		$other = $this->createProject();
		self::assertSame(1, $this->rows($other->getId())[0]->getSeq());
		self::assertNull($this->rows($other->getId())[0]->getPrevHash());
		self::assertTrue($this->verify($other->getId())['ok']);

		// registro sem obra: cadeia 0
		$e = Server::get(AuditService::class)->log(null, 'occ', 'test.global');
		self::assertSame(0, $e->getChainId());
		self::assertNotNull($e->getSeq());
		self::assertTrue($this->verify(0)['ok']);
	}

	public function testARolledBackTransactionLeavesNoGapAndANestedOneKeepsTheChain(): void {
		$audit = Server::get(AuditService::class);
		$before = count($this->rows());
		$this->db->beginTransaction();
		$audit->log($this->p->getId(), 't', 'x.rolled_back');
		$this->db->rollBack();
		self::assertCount($before, $this->rows());
		$this->db->beginTransaction();
		$audit->log($this->p->getId(), 't', 'x.one');
		$audit->log($this->p->getId(), 't', 'x.two', null, null, ['k' => ['b' => 1, 'a' => 2]]);
		$this->db->commit();
		$rows = $this->rows();
		self::assertCount($before + 2, $rows);
		self::assertSame('x.two', $rows[$before + 1]->getAction());
		self::assertSame($before + 2, $rows[$before + 1]->getSeq());
		self::assertTrue($this->verify()['ok'], json_encode($this->verify()));
	}

	public function testAlteringARecordIsDetectedAndOnlyThatRecord(): void {
		$target = $this->seqRow(3);
		$this->sql('bimcde_audit', ['action' => 'member.removed'], 'id', $target->getId());
		self::assertSame([AuditChainVerifier::HASH_MISMATCH . '@3'], $this->codes());
		self::assertFalse($this->verify()['ok']);
		$this->sql('bimcde_audit', ['action' => $target->getAction()], 'id', $target->getId());
		self::assertTrue($this->verify()['ok']);

		foreach ([['actor_uid' => 'outro'], ['created_at' => $target->getCreatedAt() + 1], ['object_id' => '9999'], ['data' => '{"role":"admin","x":1}']] as $change) {
			$this->sql('bimcde_audit', $change, 'id', $target->getId());
			self::assertSame([AuditChainVerifier::HASH_MISMATCH . '@3'], $this->codes(), json_encode($change));
			$col = (string)key($change);
			$this->sql('bimcde_audit', [$col => $this->original($target, $col)], 'id', $target->getId());
			self::assertTrue($this->verify()['ok'], "restaurado: $col");
		}
	}

	private function original(AuditEntry $e, string $col): mixed {
		return match ($col) {
			'actor_uid' => $e->getActorUid(),
			'created_at' => $e->getCreatedAt(),
			'object_id' => $e->getObjectId(),
			default => $e->getData() === null ? null : json_encode($e->getData(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
		};
	}

	public function testAnAttackerWithoutTheInstanceSecretCannotRewriteTheChain(): void {
		// refaz o selo do registro 3 com um SHA-256 comum (sem a chave): a cadeia continua quebrada
		$e = $this->seqRow(3);
		$forged = hash('sha256', json_encode([$e->getPrevHash(), 3, 'member.removed']));
		$this->sql('bimcde_audit', ['action' => 'member.removed', 'entry_hash' => $forged], 'id', $e->getId());
		$codes = $this->codes();
		self::assertContains(AuditChainVerifier::HASH_MISMATCH . '@3', $codes);
		self::assertContains(AuditChainVerifier::PREV_MISMATCH . '@4', $codes, 'o seguinte aponta para o selo antigo');
	}

	public function testDeletingRecordsIsDetected(): void {
		$n = count($this->rows());
		$this->deleteSeq(2);
		$codes = $this->codes();
		self::assertContains(AuditChainVerifier::GAP . '@3', $codes);
		self::assertContains(AuditChainVerifier::PREV_MISMATCH . '@3', $codes);
		$this->deleteSeq($n);
		self::assertContains(AuditChainVerifier::HEAD_MISMATCH . '@' . $n, $this->codes(), 'apagar o fim da cadeia muda a ponta');
	}

	public function testDeletingTheWholeChainOfAProjectThatHadRecordsIsDetected(): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete('bimcde_audit')->where($qb->expr()->eq('project_id', $qb->createNamedParameter($this->p->getId(), IQueryBuilder::PARAM_INT)))->executeStatement();
		self::assertSame([AuditChainVerifier::EMPTY . '@', AuditChainVerifier::HEAD_MISMATCH . '@' . Server::get(AuditEntryMapper::class)->head($this->p->getId())['seq']], $this->codes());
	}

	public function testAChainWhoseRecordsAndHeadWereBothDeletedIsEmptyAndDetected(): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete('bimcde_audit')->where($qb->expr()->eq('project_id', $qb->createNamedParameter($this->p->getId(), IQueryBuilder::PARAM_INT)))->executeStatement();
		$qb = $this->db->getQueryBuilder();
		$qb->delete('bimcde_audit_head')->where($qb->expr()->eq('chain_id', $qb->createNamedParameter($this->p->getId(), IQueryBuilder::PARAM_INT)))->executeStatement();
		self::assertSame([AuditChainVerifier::EMPTY . '@'], $this->codes());
		self::assertFalse($this->verify()['ok']);
	}

	public function testRecordsOutsideTheVerifiedChainAreFlaggedNotListedAsLegitimate(): void {
		$mapper = Server::get(AuditEntryMapper::class);
		$mk = function (int $chain, int $seq, ?int $project): void {
			$e = new AuditEntry();
			$e->setProjectId($project);
			$e->setChainId($chain);
			$e->setSeq($seq);
			$e->setPrevHash(null);
			$e->setEntryHash(str_repeat('b', 64));
			$e->setActorUid('intruso');
			$e->setAction('member.added');
			$e->setCreatedAt(time());
			Server::get(AuditEntryMapper::class)->insert($e);
		};
		self::assertSame(0, $mapper->countStrays($this->p->getId()));
		// a) número de ordem 0 na própria cadeia (o filtro `seq > 0` do conferidor nunca o lê)
		$mk($this->p->getId(), 0, $this->p->getId());
		self::assertSame(1, $this->verify()['strays']);
		self::assertFalse($this->verify()['ok']);
		// b) linha da obra apontando para uma cadeia que não existe
		$mk(999999, 1, $this->p->getId());
		$r = $this->verify();
		self::assertSame(2, $r['strays']);
		self::assertTrue($r['chains'][0]['ok'], 'a cadeia da obra em si continua intacta');
		self::assertSame(2, Server::get(AuditChainVerifier::class)->verify()['strays'], 'a conferência de todas as cadeias também acusa');
		$api = $this->ok($this->api('gestor1', 'GET', 'audit/verify'));
		self::assertFalse($api['ok']);
		self::assertSame(2, $api['strays']);
		self::assertSame(409, $this->api('gestor1', 'GET', 'audit/export')->getStatusCode(), 'não se assina uma trilha com registros fora da cadeia');
	}

	public function testTheSealingMigrationContinuesTheChainAndCanRunAgain(): void {
		$before = count($this->rows());
		$mapper = Server::get(AuditEntryMapper::class);
		foreach (['antigo.1', 'antigo.2', 'antigo.3'] as $action) {
			$e = new AuditEntry();
			$e->setProjectId($this->p->getId());
			$e->setActorUid('legado');
			$e->setAction($action);
			$e->setCreatedAt(time());
			$mapper->insert($e);
		}
		self::assertSame(3, $this->verify()['unsealed']);
		$migration = new \OCA\BimCde\Migration\Version000510Date20261220000000(Server::get(IDBConnection::class), Server::get(\OCA\BimCde\Audit\AuditHasher::class));
		$out = $this->createMock(\OCP\Migration\IOutput::class);
		$migration->postSchemaChange($out, static fn () => null, []);
		$migration->postSchemaChange($out, static fn () => null, []);
		$r = $this->verify();
		self::assertTrue($r['ok'], json_encode($r));
		self::assertSame(0, $r['unsealed']);
		self::assertSame($before + 3, $r['chains'][0]['entries']);
		self::assertSame(['seq' => $before + 3, 'hash' => $this->seqRow($before + 3)->getEntryHash()], $r['chains'][0]['head']);
		// a cadeia continua aceitando gravações depois da selagem
		Server::get(AuditService::class)->log($this->p->getId(), 'x', 'depois.da.selagem');
		self::assertTrue($this->verify()['ok']);
	}

	public function testARecordInsertedOutsideTheServiceIsUnsealed(): void {
		$e = new AuditEntry();
		$e->setProjectId($this->p->getId());
		$e->setActorUid('intruso');
		$e->setAction('member.added');
		$e->setCreatedAt(time());
		Server::get(AuditEntryMapper::class)->insert($e);
		$r = $this->verify();
		self::assertSame(1, $r['unsealed']);
		self::assertFalse($r['ok']);
		self::assertTrue($r['chains'][0]['ok'], 'a cadeia em si continua intacta; o registro sem selo é apontado à parte');
		// o próprio serviço continua gravando sem tropeçar nele
		Server::get(AuditService::class)->log($this->p->getId(), 'x', 'after.unsealed');
		self::assertSame(1, $this->verify()['unsealed']);
	}

	public function testTheVerifyEndpointIsAdminOnlyAndReportsProblems(): void {
		foreach (['arq1', 'coord1', 'leitor1', 'externo1'] as $u) {
			self::assertSame(403, $this->api($u, 'GET', 'audit/verify')->getStatusCode(), $u);
		}
		$ok = $this->ok($this->api('gestor1', 'GET', 'audit/verify'));
		self::assertTrue($ok['ok']);
		self::assertSame(0, $ok['problemCount']);
		self::assertGreaterThanOrEqual(5, $ok['entries']);
		self::assertSame($ok['entries'], $ok['head']['seq']);
		$this->sql('bimcde_audit', ['action' => 'project.deleted'], 'id', $this->seqRow(2)->getId());
		$bad = $this->ok($this->api('gestor1', 'GET', 'audit/verify'));
		self::assertFalse($bad['ok']);
		self::assertSame('hash_mismatch', $bad['problems'][0]['code']);
		self::assertSame(2, $bad['problems'][0]['seq']);
		self::assertNotSame('', $bad['problems'][0]['message']);
	}

	public function testTheSignedExportIsVerifiableAndTamperingWithItIsDetected(): void {
		foreach (['arq1', 'coord1', 'leitor1', 'externo1'] as $u) {
			self::assertSame(403, $this->api($u, 'GET', 'audit/export')->getStatusCode(), $u);
		}
		$res = $this->api('gestor1', 'GET', 'audit/export');
		self::assertSame(200, $res->getStatusCode());
		self::assertStringContainsString('attachment', $res->getHeaderLine('Content-Disposition'));
		self::assertStringContainsString('-audit-trail.json', $res->getHeaderLine('Content-Disposition'));
		$doc = json_decode((string)$res->getBody(), true);
		self::assertSame(AuditExport::FORMAT, $doc['format']);
		self::assertSame($this->p->getCode(), $doc['project']);
		self::assertSame(count($doc['entries']), $doc['count']);
		self::assertSame($doc['count'], $doc['head']['seq']);
		self::assertSame('gestor1', $doc['generated_by']);
		self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $doc['seal']);
		$export = Server::get(AuditExport::class);
		$good = $export->verifyDocument($doc);
		self::assertTrue($good['ok'], json_encode($good));
		self::assertSame($doc['count'], $good['count']);

		// a exportação foi auditada, e a seguinte a inclui
		self::assertContains('audit.exported', array_map(static fn (AuditEntry $e) => $e->getAction(), $this->rows()));
		$second = $this->ok($this->api('gestor1', 'GET', 'audit/export'));
		self::assertSame($doc['count'] + 1, $second['count']);

		$tamper = static function (callable $f) use ($doc): array {
			$d = $doc;
			$f($d);
			return $d;
		};
		$cases = [
			'conteúdo de um registro' => [static function (array &$d): void {
				$d['entries'][2]['action'] = 'member.removed';
			}, 'hash_mismatch@3'],
			'apagar o último' => [static function (array &$d): void {
				array_pop($d['entries']);
			}, 'head'],
			'apagar um do meio' => [static function (array &$d): void {
				array_splice($d['entries'], 1, 1);
			}, 'gap@3'],
			'quem gerou' => [static function (array &$d): void {
				$d['generated_by'] = 'outro';
			}, 'seal'],
			'hora legível' => [static function (array &$d): void {
				$d['entries'][1]['time'] = '1999-01-01T00:00:00Z';
			}, 'hash_mismatch@2'],
			'campo a mais' => [static function (array &$d): void {
				$d['extra'] = 1;
			}, 'seal'],
			'selo trocado' => [static function (array &$d): void {
				$d['seal'] = str_repeat('0', 64);
			}, 'seal'],
		];
		foreach ($cases as $label => [$f, $expected]) {
			$r = $export->verifyDocument($tamper($f));
			self::assertFalse($r['ok'], $label);
			self::assertContains($expected, $r['problems'], $label . ': ' . json_encode($r['problems']));
		}
		self::assertSame(['format'], $export->verifyDocument(['format' => 'outro'])['problems']);
	}

	public function testTheExportAnchorsTheEndOfTheChainAgainstTheDatabase(): void {
		$doc = $this->ok($this->api('gestor1', 'GET', 'audit/export'));
		$export = Server::get(AuditExport::class);
		self::assertTrue($export->verifyDocument($doc)['ok']);
		// alguém apaga os dois últimos registros e acerta a ponta: o banco sozinho parece íntegro...
		// (a própria exportação grava `audit.exported` depois do documento: o banco tem um registro a mais)
		$n = count($this->rows());
		self::assertSame($doc['count'] + 1, $n);
		$this->deleteSeq($n);
		$this->deleteSeq($n - 1);
		$this->sql('bimcde_audit_head', ['seq' => $n - 2, 'entry_hash' => $this->seqRow($n - 2)->getEntryHash()], 'chain_id', $this->p->getId());
		self::assertTrue($this->verify()['ok'], 'sem o arquivo guardado fora, o fim da cadeia não se prova');
		// ...mas a cópia exportada acusa
		$r = $export->verifyDocument($doc);
		self::assertFalse($r['ok']);
		self::assertSame(['database_shorter@' . $doc['count']], $r['problems']);
		// e uma cópia que o banco não reconhece também
		$this->sql('bimcde_audit', ['entry_hash' => str_repeat('a', 64)], 'id', $this->seqRow(2)->getId());
		self::assertSame(['database_differs@2'], $export->verifyDocument($doc)['problems']);
	}

	public function testTheExportRefusesToSignABrokenTrail(): void {
		$this->sql('bimcde_audit', ['action' => 'x.changed'], 'id', $this->seqRow(2)->getId());
		self::assertSame(409, $this->api('gestor1', 'GET', 'audit/export')->getStatusCode());
		$this->expectException(ProjectException::class);
		Server::get(AuditExport::class)->build($this->p, 'gestor1', time());
	}

	public function testOccVerifyAndExportCommands(): void {
		$run = static function (string $class, array $input): CommandTester {
			$t = new CommandTester(Server::get($class));
			$t->execute($input);
			return $t;
		};
		$t = $run(AuditVerify::class, ['project' => $this->p->getCode()]);
		self::assertSame(Command::SUCCESS, $t->getStatusCode(), $t->getDisplay());
		self::assertStringContainsString('intact', $t->getDisplay());
		self::assertSame(Command::FAILURE, $run(AuditVerify::class, ['project' => 'NAOEXISTE'])->getStatusCode());
		$json = json_decode($run(AuditVerify::class, ['project' => $this->p->getCode(), '--json' => true])->getDisplay(), true);
		self::assertTrue($json['ok']);

		$file = sys_get_temp_dir() . '/bimcde-audit-' . bin2hex(random_bytes(4)) . '.json';
		try {
			$e = $run(AuditExportCommand::class, ['project' => $this->p->getCode(), '--output' => $file]);
			self::assertSame(Command::SUCCESS, $e->getStatusCode(), $e->getDisplay());
			self::assertFileExists($file);
			self::assertSame('0600', substr(sprintf('%o', fileperms($file)), -4), 'o arquivo só é legível pelo dono');
			self::assertSame(Command::FAILURE, $run(AuditExportCommand::class, ['project' => $this->p->getCode(), '--output' => $file])->getStatusCode(), 'não sobrescreve');
			self::assertSame(Command::FAILURE, $run(AuditExportCommand::class, ['project' => $this->p->getCode()])->getStatusCode(), 'exige --output');
			$v = $run(AuditVerify::class, ['--file' => $file]);
			self::assertSame(Command::SUCCESS, $v->getStatusCode(), $v->getDisplay());
			// editar o arquivo: falha
			$doc = json_decode((string)file_get_contents($file), true);
			$doc['entries'][1]['actor'] = 'outro';
			file_put_contents($file, json_encode($doc));
			$bad = $run(AuditVerify::class, ['--file' => $file]);
			self::assertSame(Command::FAILURE, $bad->getStatusCode());
			self::assertStringContainsString('changed after it was written', $bad->getDisplay());
			self::assertSame(Command::FAILURE, $run(AuditVerify::class, ['--file' => '/nao/existe.json'])->getStatusCode());
			file_put_contents($file, 'não é json');
			self::assertSame(Command::FAILURE, $run(AuditVerify::class, ['--file' => $file])->getStatusCode());
		} finally {
			@unlink($file);
		}
		// adulterar o banco: o comando acusa e sai com 1
		$this->sql('bimcde_audit', ['action' => 'x.changed'], 'id', $this->seqRow(2)->getId());
		$bad = $run(AuditVerify::class, ['project' => $this->p->getCode()]);
		self::assertSame(Command::FAILURE, $bad->getStatusCode());
		self::assertStringContainsString('NOT intact', $bad->getDisplay());
		self::assertStringContainsString('(record 2)', $bad->getDisplay());
	}

	public function testTheParticipationReportShowsWhatTheMemberDidAndReceived(): void {
		$audit = Server::get(AuditService::class);
		$members = Server::get(MemberMapper::class);
		$ele = null;
		foreach ($members->findByProject($this->p->getId()) as $m) {
			if ($m->getPrincipalId() === 'ele1') {
				$ele = $m;
			}
		}
		self::assertNotNull($ele);
		$audit->log($this->p->getId(), 'ele1', 'file.read', 'file', '123', ['name' => 'a.ifc']);
		$audit->log($this->p->getId(), 'ele1', 'file.read', 'file', '123', ['name' => 'a.ifc']);
		$audit->log($this->p->getId(), 'ele1', 'review.submitted', 'review', '7');
		$audit->log($this->p->getId(), 'arq1', 'file.read', 'file', '999', ['name' => 'de-outro.ifc']);
		Server::get(MemberService::class)->end($ele->getId(), 'gestor1', 'fim do contrato');

		foreach (['ele1', 'coord1', 'arq1', 'leitor1', 'externo1'] as $u) {
			self::assertSame(403, $this->api($u, 'GET', 'members/' . $ele->getId() . '/report')->getStatusCode(), $u);
		}
		$r = $this->ok($this->api('gestor1', 'GET', 'members/' . $ele->getId() . '/report'));
		self::assertSame('ele1', $r['member']['principalId']);
		self::assertSame('team_member', $r['member']['role']);
		self::assertSame('ELE', $r['member']['team']);
		self::assertSame('fim do contrato', $r['member']['endReason']);
		self::assertSame('gestor1', $r['member']['endedBy']);
		self::assertTrue($r['activityAvailable']);
		self::assertSame(3, $r['activity']['total']);
		self::assertSame(['file.read' => 2, 'review.submitted' => 1], $r['activity']['byAction']);
		self::assertTrue($r['readsRecorded']);
		self::assertCount(1, $r['reads'], 'só as leituras dele');
		self::assertSame(['fileId' => 123, 'name' => 'a.ifc', 'count' => 2], array_intersect_key($r['reads'][0], ['fileId' => 1, 'name' => 1, 'count' => 1]));
		self::assertSame(['member.added', 'member.ended'], array_column($r['received'], 'action'));
		self::assertSame('fim do contrato', $r['received'][1]['data']['reason']);
		self::assertCount(3, $r['entries']);
		self::assertNotNull($r['entries'][0]['seq']);
		self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $r['entries'][0]['hash']);

		$csv = $this->api('gestor1', 'GET', 'members/' . $ele->getId() . '/report?format=csv');
		self::assertSame(200, $csv->getStatusCode());
		self::assertStringContainsString('attachment', $csv->getHeaderLine('Content-Disposition'));
		$rows = Csv::read((string)$csv->getBody());
		self::assertSame(['time', 'kind', 'action', 'object_type', 'object_id', 'seq', 'hash'], $rows[0]);
		// a chamada JSON acima registrou `member.report_exported` sobre este membro: 3 recebidos
		self::assertCount(1 + 3 + 3, $rows);
		self::assertSame(400, $this->api('gestor1', 'GET', 'members/' . $ele->getId() . '/report?format=pdf')->getStatusCode());
		self::assertSame(404, $this->api('gestor1', 'GET', 'members/999999999/report')->getStatusCode());
		self::assertContains('member.report_exported', array_map(static fn (AuditEntry $e) => $e->getAction(), $this->rows()));

		// a participação de outra obra não é alcançável por esta
		$other = $this->createProject();
		Server::get(MemberService::class)->add($other->getId(), Member::PRINCIPAL_USER, 'arq1', Role::Reader, null, 'test');
		$foreign = null;
		foreach ($members->findByProject($other->getId()) as $m) {
			if ($m->getPrincipalId() === 'arq1') {
				$foreign = $m;
			}
		}
		self::assertNotNull($foreign);
		self::assertSame(404, $this->api('gestor1', 'GET', 'members/' . $foreign->getId() . '/report')->getStatusCode());

		// participação de grupo: sem atividade própria na auditoria
		$g = Server::get(MemberService::class)->add($this->p->getId(), Member::PRINCIPAL_GROUP, 'legado-todos', Role::Reader, null, 'test');
		$gr = $this->ok($this->api('gestor1', 'GET', 'members/' . $g->getId() . '/report'));
		self::assertFalse($gr['activityAvailable']);
		self::assertSame(0, $gr['activity']['total']);
	}

	public function testReadsAreAuditedOnlyInSensitiveProjectsThatTurnedItOn(): void {
		$sensitive = Server::get(SensitiveProjectService::class);
		try {
			$sensitive->setAuditReads($this->p, true, 'test');
			self::fail('só vale em obra sensível');
		} catch (ProjectException $e) {
			self::assertSame(ProjectException::CONFLICT, $e->getKind());
		}
		$root = Server::get(ServiceAccount::class)->folder()->get('CDE/' . $this->p->getCode() . '/Obra/04_REFERENCIA');
		self::assertInstanceOf(Folder::class, $root);
		$ref = $root->newFile('nota-' . bin2hex(random_bytes(3)) . '.txt', 'conteúdo da nota');
		$name = $ref->getName();

		// ligar e desligar pelo occ
		$t = new CommandTester(Server::get(ProjectSensitive::class));
		$t->execute(['project' => $this->p->getCode(), '--enable' => true, '--audit-reads' => true]);
		self::assertSame(Command::SUCCESS, $t->getStatusCode(), $t->getDisplay());
		self::assertStringContainsString('Read auditing of ' . $this->p->getCode() . ': enabled', $t->getDisplay());
		$p = Server::get(ProjectMapper::class)->find($this->p->getId());
		self::assertTrue($sensitive->isAuditingReads($p));
		self::assertContains($p->getId(), array_map('intval', \OCP\Server::get(\OCP\IAppConfig::class)->getValueArray('bimcde', SensitiveProjectService::AUDITED_KEY, [])));
		sleep(4); // o Apache guarda a configuração do app em cache local por 3 s

		$mount = $this->mountOf('arq1');
		self::assertSame('conteúdo da nota', $this->get('arq1', "CDE/$mount/04_REFERENCIA/$name"));
		self::assertSame('conteúdo da nota', $this->get('arq1', "CDE/$mount/04_REFERENCIA/$name"));
		$reads = $this->readsOf('arq1');
		self::assertCount(1, $reads, 'duas leituras seguidas viram um registro');
		self::assertSame($ref->getId(), (int)$reads[0]->getObjectId());
		self::assertSame(['name' => $name], $reads[0]->getData());
		self::assertSame([], $this->readsOf('ele1'), 'quem não leu não aparece');
		self::assertTrue($this->verify()['ok'], 'os registros gravados pelo Apache entram na mesma cadeia');

		// outro usuário lê o mesmo arquivo: registro dele
		self::assertSame('conteúdo da nota', $this->get('ele1', "CDE/{$this->mountOf('ele1')}/04_REFERENCIA/$name"));
		self::assertCount(1, $this->readsOf('ele1'));

		// desligar: novas leituras não geram registro
		$t = new CommandTester(Server::get(ProjectSensitive::class));
		$t->execute(['project' => $this->p->getCode(), '--no-audit-reads' => true]);
		self::assertSame(Command::SUCCESS, $t->getStatusCode(), $t->getDisplay());
		self::assertFalse($sensitive->isAuditingReads(Server::get(ProjectMapper::class)->find($this->p->getId())));
		sleep(4);
		$other = $root->newFile('outra-' . bin2hex(random_bytes(3)) . '.txt', 'x');
		self::assertSame('x', $this->get('arq1', "CDE/$mount/04_REFERENCIA/" . $other->getName()));
		self::assertCount(1, $this->readsOf('arq1'));

		// desligar o modo sensível também desliga a auditoria de leituras
		$sensitive->setAuditReads(Server::get(ProjectMapper::class)->find($this->p->getId()), true, 'test');
		$p = $sensitive->setSensitive(Server::get(ProjectMapper::class)->find($this->p->getId()), false, 'test');
		self::assertFalse($sensitive->isAuditingReads($p));
		self::assertNotContains($p->getId(), array_map('intval', Server::get(\OCP\IAppConfig::class)->getValueArray('bimcde', SensitiveProjectService::AUDITED_KEY, [])));
	}

	/** O nome do monte da raiz da obra (`<CÓDIGO> – …`) na pasta `CDE` do usuário. */
	private function mountOf(string $user): string {
		foreach ($this->listing($user, 'CDE') ?? [] as $name) {
			if (str_starts_with($name, $this->p->getCode() . ' – ') && in_array('04_REFERENCIA', $this->listing($user, 'CDE/' . $name) ?? [], true)) {
				return $name;
			}
		}
		self::fail('o monte da obra não aparece para ' . $user);
	}

	/** @return list<AuditEntry> as leituras registradas de um usuário */
	private function readsOf(string $uid): array {
		return array_values(array_filter(Server::get(AuditEntryMapper::class)->findByActor($this->p->getId(), $uid, 100), static fn (AuditEntry $e) => $e->getAction() === 'file.read'));
	}
}
