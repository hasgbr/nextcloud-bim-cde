<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Server\Api;

use GuzzleHttp\Psr7\Response;
use OCA\BimCde\Db\AuditEntryMapper;
use OCA\BimCde\Db\ContainerMapper;
use OCA\BimCde\Db\ContainerRevisionMapper;
use OCA\BimCde\Db\Member;
use OCA\BimCde\Db\Project;
use OCA\BimCde\Db\TeamMapper;
use OCA\BimCde\Model\Role;
use OCA\BimCde\Service\MemberService;
use OCA\BimCde\Service\ServiceAccount;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\IDBConnection;
use OCP\Server;

/**
 * Etapa 5.7: checklist de revisão (critérios por categoria, obrigatórios) e verificação do esquema IFC pelo
 * cabeçalho STEP do arquivo congelado, bloqueando a aprovação; o resultado vai para a linha imutável.
 */
class ReviewChecklistApiTest extends BcfApiTestCase {
	private Project $p;

	protected function setUp(): void {
		parent::setUp();
		Server::get(IDBConnection::class)->getQueryBuilder()->delete('ratelimit_entries')->executeStatement();
		$this->p = $this->setupProject();
		$ms = Server::get(MemberService::class);
		$teams = Server::get(TeamMapper::class);
		$ms->add($this->p->getId(), Member::PRINCIPAL_USER, 'arq_lider', Role::TeamLead, $teams->findByProjectAndCode($this->p->getId(), 'ARQ')->getId(), 'test');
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

	private function wip(string $file, string $content): File {
		$home = Server::get(ServiceAccount::class)->folder();
		$root = $home->get('CDE/' . $this->p->getCode());
		self::assertInstanceOf(Folder::class, $root);
		$dir = $root->get('WIP/ARQ');
		self::assertInstanceOf(Folder::class, $dir);
		return $dir->newFile($file, $content);
	}

	private static function ifc(string $schema): string {
		return "ISO-10303-21;\nHEADER;\nFILE_DESCRIPTION(('ViewDefinition [CoordinationView]'),'2;1');\nFILE_NAME('m.ifc','2026-01-01T00:00:00',('Autor'),('Org'),'Pre','Sistema Exemplo','');\nFILE_SCHEMA(('$schema'));\nENDSEC;\nDATA;\nENDSEC;\nEND-ISO-10303-21;\n";
	}

	private static function n(int $i): string {
		return sprintf('%04d', $i);
	}

	/** @return array<string, mixed> o pedido criado */
	private function submit(string $file, string $content, int $i): array {
		$f = $this->wip($this->p->getCode() . '-ARQ-ZZ-ZZ-M3-A-' . self::n($i) . ".$file", $content);
		return $this->ok($this->api('arq1', 'POST', 'reviews', ['fileId' => $f->getId(), 'suitability_code' => 'coordination', 'title' => 'Planta']), 201);
	}

	/** @param list<array<string, mixed>> $items */
	private function save(array $schemas, array $items, string $user = 'gestor1'): Response {
		return $this->api($user, 'PUT', 'review-checklist', ['ifc_schemas' => $schemas, 'items' => $items]);
	}

	/** @return array<string, mixed>|null */
	private function auto(array $review, string $key): ?array {
		foreach ($review['checklistResult']['automatic'] ?? [] as $c) {
			if ($c['key'] === $key) {
				return $c;
			}
		}
		return null;
	}

	public function testTheDefaultChecklistHasOneCriterionPerCategoryAndNothingIsRequired(): void {
		$cfg = $this->ok($this->api('arq1', 'GET', 'review-checklist'));
		self::assertSame([], $cfg['ifcSchemas']);
		self::assertCount(6, $cfg['items']);
		self::assertSame(['cde', 'conformity', 'continuity', 'communication', 'consistency', 'completeness'], array_column($cfg['items'], 'category'));
		self::assertSame([], array_filter(array_column($cfg['items'], 'required')));
		self::assertSame(['IFC2X3', 'IFC4', 'IFC4X3'], $cfg['knownSchemas']);
		self::assertNotSame('', $cfg['items'][0]['label']);
		// sem obrigatórios, aprovar sem marcar nada continua funcionando (compatível com a 5.3)
		$r = $this->submit('pdf', '%PDF-1.4', 1);
		self::assertSame('approved', $this->ok($this->api('arq_lider', 'POST', 'reviews/' . $r['id'] . '/approve'))['status']);
	}

	public function testOnlyTheAdministratorChangesTheChecklistAndItIsAudited(): void {
		self::assertSame(403, $this->save([], [], 'arq_lider')->getStatusCode());
		self::assertSame(403, $this->save([], [], 'coord1')->getStatusCode());
		self::assertSame(403, $this->api('externo1', 'GET', 'review-checklist')->getStatusCode());
		$cfg = $this->ok($this->save(['IFC4'], [['key' => 'cde_metadata', 'required' => true], ['key' => 'custom-a1', 'category' => 'completeness', 'text' => 'Legenda conferida', 'required' => false]]));
		self::assertSame(['IFC4'], $cfg['ifcSchemas']);
		$byKey = array_column($cfg['items'], null, 'key');
		self::assertTrue($byKey['cde_metadata']['required']);
		self::assertSame('Legenda conferida', $byKey['custom-a1']['label']);
		self::assertTrue($byKey['custom-a1']['custom']);
		self::assertFalse($byKey['conformity_format']['required'], 'os padrões que faltam voltam ligados e não obrigatórios');
		$actions = array_map(static fn ($e) => $e->getAction(), Server::get(AuditEntryMapper::class)->findByProject($this->p->getId(), 50, 0));
		self::assertContains('review.checklist_changed', $actions);
	}

	public function testInvalidChecklistsAreRefused(): void {
		self::assertSame(400, $this->save(['IFC9'], [])->getStatusCode(), 'esquema desconhecido');
		self::assertSame(400, $this->save([], [['key' => 'qualquer']])->getStatusCode(), 'chave desconhecida');
		self::assertSame(400, $this->save([], [['key' => 'custom-a1', 'category' => 'completeness', 'text' => '  ']])->getStatusCode(), 'texto vazio');
		self::assertSame(400, $this->save([], [['key' => 'custom-a1', 'category' => 'outra', 'text' => 'x']])->getStatusCode(), 'categoria desconhecida');
		self::assertSame(400, $this->save([], [['key' => 'custom-a1', 'category' => 'cde', 'text' => str_repeat('x', 201)]])->getStatusCode(), 'texto longo');
		self::assertSame(400, $this->save([], [['key' => 'cde_metadata'], ['key' => 'cde_metadata']])->getStatusCode(), 'chave repetida');
		$many = [];
		for ($i = 0; $i < 21; $i++) {
			$many[] = ['key' => 'custom-' . $i, 'category' => 'cde', 'text' => "Critério $i"];
		}
		self::assertSame(400, $this->save([], $many)->getStatusCode(), 'mais de 20 próprios');
	}

	public function testARequiredCriterionMustBeConfirmedAndTheAnswerIsRecorded(): void {
		$this->ok($this->save([], [['key' => 'cde_metadata', 'required' => true], ['key' => 'custom-a1', 'category' => 'completeness', 'text' => 'Legenda conferida', 'required' => true], ['key' => 'consistency_models', 'enabled' => false]]));
		$r = $this->submit('pdf', '%PDF-1.4', 2);

		$refused = $this->api('arq_lider', 'POST', 'reviews/' . $r['id'] . '/approve', ['checked' => ['cde_metadata']]);
		self::assertSame(400, $refused->getStatusCode());
		self::assertStringContainsString('Legenda conferida', $this->json($refused)['message']);
		self::assertSame('pending', $this->ok($this->api('arq_lider', 'GET', 'reviews/' . $r['id']))['status'], 'o pedido continua à espera, não preso em approving');
		self::assertSame(400, $this->api('arq_lider', 'POST', 'reviews/' . $r['id'] . '/approve', ['checked' => ['cde_metadata', 'consistency_models']])->getStatusCode(), 'critério desligado não existe');
		self::assertSame(400, $this->api('arq_lider', 'POST', 'reviews/' . $r['id'] . '/approve', ['checked' => ['inventado']])->getStatusCode());

		$done = $this->ok($this->api('arq_lider', 'POST', 'reviews/' . $r['id'] . '/approve', ['checked' => ['cde_metadata', 'custom-a1', 'conformity_format']]));
		self::assertSame('approved', $done['status']);
		$manual = array_column($done['checklistResult']['manual'], null, 'key');
		self::assertTrue($manual['cde_metadata']['checked']);
		self::assertTrue($manual['conformity_format']['checked']);
		self::assertFalse($manual['continuity_previous']['checked']);
		self::assertSame('Legenda conferida', $manual['custom-a1']['text']);
		self::assertArrayNotHasKey('consistency_models', $manual);
		self::assertArrayHasKey('automatic', $done['checklistResult'], 'a parte automática não se perde');

		// vai para a linha imutável da aprovação
		$c = Server::get(ContainerMapper::class)->findByContainerId($this->p->getId(), $this->p->getCode() . '-ARQ-ZZ-ZZ-M3-A-0002');
		$rows = Server::get(ContainerRevisionMapper::class)->findByContainer($c->getId());
		$approved = array_values(array_filter($rows, static fn ($x) => $x->getDecision() === 'approved'))[0];
		self::assertSame('cde_metadata', $approved->getChecklistResult()['manual'][0]['key']);
	}

	public function testTheIfcSchemaOfTheFrozenFileIsReadAndRecorded(): void {
		$r = $this->submit('ifc', self::ifc('IFC4X3_ADD2'), 3);
		$check = $this->auto($r, 'ifc_schema');
		self::assertNotNull($check);
		self::assertSame(['IFC4X3'], $check['found']);
		self::assertTrue($check['ok']);
		self::assertFalse($check['blocking'], 'sem restrição só registra');
		self::assertSame('Sistema Exemplo', $check['system']);
		self::assertStringNotContainsString('Autor', json_encode($r['checklistResult'], JSON_THROW_ON_ERROR), 'nome do autor do cabeçalho não é guardado');
		self::assertNull($this->auto($this->submit('pdf', '%PDF-1.4', 4), 'ifc_schema'), 'só IFC tem a verificação');
	}

	public function testASchemaTheProjectDoesNotAcceptBlocksTheApprovalUntilTheProjectChanges(): void {
		$this->ok($this->save(['IFC4'], []));
		$r = $this->submit('ifc', self::ifc('IFC2X3'), 5);
		self::assertFalse($this->auto($r, 'ifc_schema')['ok']);
		$shown = $this->ok($this->api('arq_lider', 'GET', 'reviews/' . $r['id']));
		self::assertCount(1, $shown['blockers']);
		self::assertSame([], $this->ok($this->api('arq1', 'GET', 'reviews/' . $r['id']))['blockers'], 'quem não decide não vê a lista');

		$refused = $this->api('arq_lider', 'POST', 'reviews/' . $r['id'] . '/approve');
		self::assertSame(400, $refused->getStatusCode());
		self::assertStringContainsString('IFC2X3', $this->json($refused)['message']);
		self::assertSame('pending', $this->ok($this->api('arq_lider', 'GET', 'reviews/' . $r['id']))['status']);
		// rejeitar continua possível
		self::assertSame(200, $this->api('arq_lider', 'POST', 'reviews/' . $r['id'] . '/reject', ['reason' => 'Esquema errado'])->getStatusCode());

		// o administrador passa a aceitar o esquema: um pedido novo é aprovado
		$this->ok($this->save(['IFC2X3', 'IFC4'], []));
		$r2 = $this->submit('ifc', self::ifc('IFC2X3'), 5);
		self::assertSame('approved', $this->ok($this->api('arq_lider', 'POST', 'reviews/' . $r2['id'] . '/approve'))['status']);
	}

	public function testAConfigurationChangedAfterTheSubmissionIsHonoured(): void {
		$r = $this->submit('ifc', self::ifc('IFC4'), 6);
		self::assertSame([], $this->ok($this->api('arq_lider', 'GET', 'reviews/' . $r['id']))['blockers']);
		$this->ok($this->save(['IFC2X3'], []));
		self::assertCount(1, $this->ok($this->api('arq_lider', 'GET', 'reviews/' . $r['id']))['blockers'], 'o esquema é reavaliado com a regra de agora');
		self::assertSame(400, $this->api('arq_lider', 'POST', 'reviews/' . $r['id'] . '/approve')->getStatusCode());
	}

	public function testAnIfcWithoutAReadableHeaderIsBlockedOnlyWhenTheProjectRestrictsSchemas(): void {
		$r = $this->submit('ifc', 'isto não é um arquivo STEP', 7);
		self::assertFalse($this->auto($r, 'ifc_schema')['readable']);
		self::assertSame([], $this->ok($this->api('arq_lider', 'GET', 'reviews/' . $r['id']))['blockers'], 'sem restrição não bloqueia');
		$this->ok($this->save(['IFC4'], []));
		$shown = $this->ok($this->api('arq_lider', 'GET', 'reviews/' . $r['id']));
		self::assertCount(1, $shown['blockers']);
		self::assertSame(400, $this->api('arq_lider', 'POST', 'reviews/' . $r['id'] . '/approve')->getStatusCode());
	}
}
