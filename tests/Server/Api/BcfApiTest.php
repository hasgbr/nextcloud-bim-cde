<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Server\Api;

use GuzzleHttp\Client;
use OCA\BimCde\Model\BcfDefaults;
use OCA\BimCde\Service\ServiceAccount;
use OCP\Files\Folder;
use OCP\Server;

/**
 * Etapa 3.2: API interna de apontamentos no formato da BCF-API 3.0 (sessão + CSRF, sem API pública).
 */
class BcfApiTest extends BcfApiTestCase {
	public function testOnlyParticipantsWithAnIssueRoleHaveAccess(): void {
		$p = $this->setupProject();
		$code = $p->getCode();
		$t = $this->newTopic('arq1', $p);
		foreach (['externo1', 'leitor1'] as $user) {
			self::assertSame(403, $this->call($user, 'GET', "$code/topics")->getStatusCode(), $user);
			self::assertSame(403, $this->call($user, 'GET', "$code/topics/{$t['guid']}")->getStatusCode(), $user);
			self::assertSame(403, $this->call($user, 'POST', "$code/topics", ['title' => 'x'])->getStatusCode(), $user);
			self::assertSame(403, $this->call($user, 'GET', "$code/extensions")->getStatusCode(), $user);
			self::assertSame(403, $this->call($user, 'GET', "$code/topics/{$t['guid']}/comments")->getStatusCode(), $user);
			self::assertSame(403, $this->call($user, 'GET', "$code/topics/{$t['guid']}/events")->getStatusCode(), $user);
		}
		// obra inexistente: a mesma resposta (não revela quais obras existem)
		self::assertSame(403, $this->call('arq1', 'GET', 'NAOEXISTE/topics')->getStatusCode());
		$missing = $this->call('externo1', 'GET', "$code/topics");
		$ghost = $this->call('externo1', 'GET', 'NAOEXISTE/topics');
		self::assertSame((string)$missing->getBody(), (string)$ghost->getBody());
	}

	public function testRoutesRequireSessionAndCsrf(): void {
		$p = $this->setupProject();
		$anon = new Client(['base_uri' => self::baseUrl() . '/', 'http_errors' => false, 'allow_redirects' => false]);
		self::assertContains($anon->get('index.php/apps/bimcde/bcf/3.0/projects/' . $p->getCode() . '/topics')->getStatusCode(), [401, 302, 303, 412]);
		self::assertSame(412, $this->call('arq1', 'POST', $p->getCode() . '/topics', ['title' => 'x'], false)->getStatusCode());
	}

	public function testCreateGetAndList(): void {
		$p = $this->setupProject();
		$code = $p->getCode();
		$a = $this->newTopic('arq1', $p, ['description' => 'Viga cruza o eletroduto', 'labels' => ['estrutura'], 'priority' => 'high', 'assigned_to' => 'ele1', 'due_date' => '2026-12-31T00:00:00Z']);
		$b = $this->newTopic('ele1', $p, ['title' => 'Dúvida sobre o quadro', 'topic_type' => 'question']);
		self::assertSame($code . '-0001', $a['server_assigned_id']);
		self::assertSame($code . '-0002', $b['server_assigned_id']);
		self::assertTrue(BcfDefaults::isGuid($a['guid']));
		self::assertSame('open', $a['topic_status']);
		self::assertSame('arq1', $a['creation_author']);
		self::assertSame('ele1', $a['assigned_to']);
		self::assertSame('2026-12-31T00:00:00Z', $a['due_date']);
		self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $a['creation_date']);
		self::assertSame(['estrutura'], $a['labels']);
		self::assertContains('update', $a['authorization']['topic_actions']);

		$list = $this->json($this->call('coord1', 'GET', "$code/topics?includeAuthorization=true"));
		self::assertCount(2, $list);
		self::assertSame($b['guid'], $list[0]['guid'], 'o mais recente primeiro');
		self::assertContains('updateFiles', $list[0]['authorization']['topic_actions'], 'lead edita o de outro');
		$one = $this->json($this->call('ele1', 'GET', "$code/topics/{$a['guid']}?includeAuthorization=true"));
		self::assertSame(['update', 'createComment', 'createViewpoint'], $one['authorization']['topic_actions'], 'responsável só muda o status');
		self::assertSame([], $one['files']);
	}

	public function testValidation(): void {
		$p = $this->setupProject();
		$code = $p->getCode();
		$bad = [
			'sem título' => ['topic_type' => 'clash'],
			'título vazio' => ['title' => '  '],
			'título enorme' => ['title' => str_repeat('a', 256)],
			'tipo desconhecido' => ['title' => 'x', 'topic_type' => 'banana'],
			'status desconhecido' => ['title' => 'x', 'topic_status' => 'banana'],
			'prioridade desconhecida' => ['title' => 'x', 'priority' => 'urgentissima'],
			'responsável fora da obra' => ['title' => 'x', 'assigned_to' => 'externo1'],
			'responsável leitor' => ['title' => 'x', 'assigned_to' => 'leitor1'],
			'GUID inválido' => ['title' => 'x', 'guid' => 'abc'],
			'data inválida' => ['title' => 'x', 'due_date' => 'amanhã'],
			'rótulos não lista' => ['title' => 'x', 'labels' => 'a'],
			'rótulo longo' => ['title' => 'x', 'labels' => [str_repeat('a', 65)]],
			'arquivo invisível' => ['title' => 'x', 'files' => [['file_id' => 999999999]]],
			'URL perigosa' => ['title' => 'x', 'document_references' => [['url' => 'javascript:alert(1)']]],
		];
		foreach ($bad as $name => $body) {
			self::assertSame(400, $this->call('arq1', 'POST', "$code/topics", $body)->getStatusCode(), $name);
		}
		self::assertSame([], $this->json($this->call('arq1', 'GET', "$code/topics")), 'nada foi criado');
		// GUID repetido: 409
		$a = $this->newTopic('arq1', $p);
		self::assertSame(409, $this->call('arq1', 'POST', "$code/topics", ['title' => 'x', 'guid' => $a['guid']])->getStatusCode());
	}

	public function testUpdatePermissions(): void {
		$p = $this->setupProject();
		$code = $p->getCode();
		$t = $this->newTopic('arq1', $p, ['assigned_to' => 'ele1']);
		$g = $t['guid'];
		$other = $this->newTopic('ele1', $p, ['title' => 'do ele1']);
		self::assertSame(403, $this->call('arq1', 'PUT', "$code/topics/{$other['guid']}", ['title' => 'roubado'])->getStatusCode());
		self::assertSame(403, $this->call('arq1', 'PUT', "$code/topics/{$other['guid']}", ['topic_status' => 'closed'])->getStatusCode(), 'nem o status, sem ser responsável');
		// o responsável muda só o status, mesmo reenviando o objeto inteiro com os mesmos valores
		$full = $t;
		$full['topic_status'] = 'in_progress';
		self::assertSame(200, $this->call('ele1', 'PUT', "$code/topics/$g", $full)->getStatusCode());
		self::assertSame(403, $this->call('ele1', 'PUT', "$code/topics/$g", ['title' => 'trocou o título'])->getStatusCode());
		self::assertSame(403, $this->call('ele1', 'PUT', "$code/topics/$g", ['assigned_to' => null])->getStatusCode());
		// o autor e a gestão editam
		$r = $this->call('arq1', 'PUT', "$code/topics/$g", ['title' => 'Título novo', 'priority' => 'critical', 'assigned_to' => null]);
		self::assertSame(200, $r->getStatusCode());
		self::assertSame('Título novo', $this->json($r)['title']);
		self::assertNull($this->json($r)['assigned_to']);
		self::assertSame('arq1', $this->json($r)['modified_author']);
		self::assertSame(200, $this->call('coord1', 'PUT', "$code/topics/{$other['guid']}", ['topic_status' => 'resolved'])->getStatusCode());
		// campos inválidos continuam 400 e não alteram nada
		self::assertSame(400, $this->call('arq1', 'PUT', "$code/topics/$g", ['topic_status' => 'banana'])->getStatusCode());
		// histórico
		$events = $this->json($this->call('arq1', 'GET', "$code/topics/$g/events"));
		self::assertSame(['created', 'status_updated', 'assigned_to_updated', 'updated'], array_column($events, 'type'));
		self::assertSame(['from' => 'open', 'to' => 'in_progress'], $events[1]['value']);
	}

	public function testOnlyAdminDeletesAndEverythingGoesWithTheTopic(): void {
		$p = $this->setupProject();
		$code = $p->getCode();
		$t = $this->newTopic('arq1', $p);
		$g = $t['guid'];
		$vp = $this->json($this->call('arq1', 'POST', "$code/topics/$g/viewpoints", ['snapshot' => ['snapshot_type' => 'png', 'snapshot_data' => self::PNG]]));
		$this->call('arq1', 'POST', "$code/topics/$g/comments", ['comment' => 'olá', 'viewpoint_guid' => $vp['guid']]);
		foreach (['arq1', 'coord1', 'ele1'] as $user) {
			self::assertSame(403, $this->call($user, 'DELETE', "$code/topics/$g")->getStatusCode(), $user);
		}
		self::assertSame(204, $this->call('gestor1', 'DELETE', "$code/topics/$g")->getStatusCode());
		self::assertSame(404, $this->call('gestor1', 'GET', "$code/topics/$g")->getStatusCode());
		self::assertSame(404, $this->call('gestor1', 'GET', "$code/topics/$g/comments")->getStatusCode());
		$db = Server::get(\OCP\IDBConnection::class);
		foreach (['bimcde_comments', 'bimcde_viewpoints', 'bimcde_topic_events'] as $table) {
			$qb = $db->getQueryBuilder();
			$qb->select($qb->func()->count('*'))->from($table)->where($qb->expr()->eq('topic_guid', $qb->createNamedParameter($g)));
			self::assertSame(0, (int)$qb->executeQuery()->fetchOne(), $table);
		}
		self::assertSame(404, $this->call('arq1', 'GET', "$code/topics/$g/viewpoints/{$vp['guid']}/snapshot")->getStatusCode());
	}

	public function testAGuidFromAnotherProjectIsNotFound(): void {
		$p1 = $this->setupProject();
		$p2 = $this->setupProject();
		$t = $this->newTopic('arq1', $p1);
		self::assertSame(404, $this->call('arq1', 'GET', $p2->getCode() . "/topics/{$t['guid']}")->getStatusCode());
		self::assertSame(404, $this->call('gestor1', 'DELETE', $p2->getCode() . "/topics/{$t['guid']}")->getStatusCode());
		self::assertSame(404, $this->call('arq1', 'GET', $p1->getCode() . '/topics/nao-e-guid')->getStatusCode());
		self::assertSame([], $this->json($this->call('arq1', 'GET', $p2->getCode() . '/topics')));
	}

	public function testODataFilterOrderAndPaging(): void {
		$p = $this->setupProject();
		$code = $p->getCode();
		$a = $this->newTopic('arq1', $p, ['title' => 'A', 'labels' => ['estrutura', 'urgente'], 'priority' => 'high', 'assigned_to' => 'ele1', 'due_date' => '2026-12-10']);
		$b = $this->newTopic('arq1', $p, ['title' => 'B', 'labels' => ['estrutura'], 'topic_type' => 'question']);
		$c = $this->newTopic('ele1', $p, ['title' => "It's C", 'priority' => 'low', 'due_date' => '2026-12-20']);
		$this->call('arq1', 'PUT', "$code/topics/{$b['guid']}", ['topic_status' => 'closed']);
		$ids = fn (string $q): array => array_column($this->json($this->call('coord1', 'GET', "$code/topics?" . $q)), 'title');
		$enc = fn (string $s): string => rawurlencode($s);
		self::assertSame(['B'], $ids('$filter=' . $enc("topic_status eq 'closed'")));
		self::assertEqualsCanonicalizing(['A', "It's C"], $ids('$filter=' . $enc("topic_status ne 'closed'")));
		self::assertSame(['A'], $ids('$filter=' . $enc("assigned_to eq 'ele1'")));
		self::assertEqualsCanonicalizing(['B', "It's C"], $ids('$filter=' . $enc('assigned_to eq null')));
		self::assertEqualsCanonicalizing(['A', 'B'], $ids('$filter=' . $enc("labels/any(l:l eq 'estrutura')")));
		self::assertSame(['A'], $ids('$filter=' . $enc("labels/any(l:l eq 'estrutura') and labels/any(l:l eq 'urgente')")));
		self::assertSame(["It's C"], $ids('$filter=' . $enc("title eq 'It''s C'")));
		self::assertSame(['A', "It's C"], $ids('$filter=' . $enc('due_date ge 2026-12-01T00:00:00Z') . '&$orderby=due_date'));
		self::assertSame(["It's C"], $ids('$filter=' . $enc('due_date gt 2026-12-15')));
		self::assertSame(['B'], $ids('$filter=' . $enc("topic_type eq 'question' and creation_author eq 'arq1'")));
		self::assertSame(["It's C", 'B', 'A'], $ids('$orderby=' . $enc('server_assigned_id desc')));
		self::assertSame(['B', 'A'], $ids('$orderby=' . $enc('server_assigned_id desc') . '&$skip=1'));
		self::assertSame(['A', 'B'], $ids('$orderby=' . $enc('server_assigned_id') . '&$top=2'));
		self::assertSame(['B'], $ids('$orderby=' . $enc('server_assigned_id') . '&$top=1&$skip=1'));
		self::assertSame(['B'], $ids('$filter=' . $enc("labels/any(l:l eq 'estrutura')") . '&$orderby=' . $enc('server_assigned_id') . '&$top=1&$skip=1'));
		self::assertSame([], $c['labels']);
		// consultas malformadas ou perigosas: 400 e nenhum efeito
		foreach ([
			'$filter=' . $enc("topic_status eq 'x' or 1 eq 1"),
			'$filter=' . $enc("topic_status eq 'x'; drop table oc_bimcde_topics"),
			'$filter=' . $enc("password eq 'x'"),
			'$filter=' . $enc("title eq 'a") ,
			'$orderby=' . $enc('title; select 1'),
			'$top=0', '$top=501', '$top=abc', '$skip=-1',
		] as $bad) {
			self::assertSame(400, $this->call('coord1', 'GET', "$code/topics?" . $bad)->getStatusCode(), $bad);
		}
		self::assertCount(3, $this->json($this->call('coord1', 'GET', "$code/topics")), 'a tabela continua intacta');
	}

	public function testComments(): void {
		$p = $this->setupProject();
		$code = $p->getCode();
		$t = $this->newTopic('arq1', $p);
		$g = $t['guid'];
		$other = $this->newTopic('arq1', $p, ['title' => 'outro']);
		$vpOther = $this->json($this->call('arq1', 'POST', "$code/topics/{$other['guid']}/viewpoints", []));
		self::assertSame(400, $this->call('ele1', 'POST', "$code/topics/$g/comments", ['comment' => ''])->getStatusCode());
		self::assertSame(400, $this->call('ele1', 'POST', "$code/topics/$g/comments", ['comment' => str_repeat('a', 10001)])->getStatusCode());
		self::assertSame(400, $this->call('ele1', 'POST', "$code/topics/$g/comments", ['comment' => 'x', 'viewpoint_guid' => $vpOther['guid']])->getStatusCode(), 'ponto de vista de outro apontamento');
		$r = $this->call('ele1', 'POST', "$code/topics/$g/comments", ['comment' => "Primeira linha\nação & <b>negrito</b>"]);
		self::assertSame(201, $r->getStatusCode());
		$c = $this->json($r);
		self::assertSame('ele1', $c['author']);
		self::assertSame("Primeira linha\nação & <b>negrito</b>", $c['comment'], 'o texto não é alterado nem interpretado');
		$list = $this->json($this->call('arq1', 'GET', "$code/topics/$g/comments?includeAuthorization=true"));
		self::assertCount(1, $list);
		self::assertSame([], $list[0]['authorization']['comment_actions']);
		// só o autor reescreve; a gestão pode excluir
		self::assertSame(403, $this->call('arq1', 'PUT', "$code/topics/$g/comments/{$c['guid']}", ['comment' => 'x'])->getStatusCode());
		self::assertSame(403, $this->call('coord1', 'PUT', "$code/topics/$g/comments/{$c['guid']}", ['comment' => 'x'])->getStatusCode());
		$edited = $this->call('ele1', 'PUT', "$code/topics/$g/comments/{$c['guid']}", ['comment' => 'editado']);
		self::assertSame('editado', $this->json($edited)['comment']);
		self::assertSame('ele1', $this->json($edited)['modified_author']);
		self::assertSame(403, $this->call('arq1', 'DELETE', "$code/topics/$g/comments/{$c['guid']}")->getStatusCode());
		self::assertSame(204, $this->call('coord1', 'DELETE', "$code/topics/$g/comments/{$c['guid']}")->getStatusCode());
		self::assertSame(404, $this->call('coord1', 'DELETE', "$code/topics/$g/comments/{$c['guid']}")->getStatusCode());
		// o comentário de outro apontamento não se alcança pela URL deste
		$c2 = $this->json($this->call('ele1', 'POST', "$code/topics/{$other['guid']}/comments", ['comment' => 'y']));
		self::assertSame(404, $this->call('ele1', 'PUT', "$code/topics/$g/comments/{$c2['guid']}", ['comment' => 'z'])->getStatusCode());
	}

	public function testViewpointsAndSnapshots(): void {
		$p = $this->setupProject();
		$code = $p->getCode();
		$t = $this->newTopic('arq1', $p);
		$g = $t['guid'];
		$camera = ['camera_view_point' => ['x' => 1, 'y' => 2, 'z' => 3], 'camera_direction' => ['x' => 0, 'y' => 1, 'z' => 0], 'camera_up_vector' => ['x' => 0, 'y' => 0, 'z' => 1], 'field_of_view' => 60];
		$r = $this->call('arq1', 'POST', "$code/topics/$g/viewpoints", [
			'perspective_camera' => $camera,
			'components' => ['selection' => [['ifc_guid' => self::IFC_GUID]], 'visibility' => ['default_visibility' => true, 'exceptions' => []]],
			'clipping_planes' => [['location' => ['x' => 0, 'y' => 0, 'z' => 1], 'direction' => ['x' => 0, 'y' => 0, 'z' => 1]]],
			'snapshot' => ['snapshot_type' => 'png', 'snapshot_data' => self::PNG],
			'hack' => '<script>',
		]);
		self::assertSame(201, $r->getStatusCode(), (string)$r->getBody());
		$vp = $this->json($r);
		self::assertSame('3d', $vp['kind']);
		self::assertEquals(60, $vp['perspective_camera']['field_of_view']);
		self::assertSame(self::IFC_GUID, $vp['components']['selection'][0]['ifc_guid']);
		self::assertSame('png', $vp['snapshot']['snapshot_type']);
		self::assertArrayNotHasKey('hack', $vp);

		$img = $this->call('ele1', 'GET', "$code/topics/$g/viewpoints/{$vp['guid']}/snapshot");
		self::assertSame(200, $img->getStatusCode());
		self::assertSame('image/png', $img->getHeaderLine('Content-Type'));
		self::assertSame('nosniff', $img->getHeaderLine('X-Content-Type-Options'));
		self::assertSame(base64_decode(self::PNG), (string)$img->getBody());
		self::assertSame(403, $this->call('leitor1', 'GET', "$code/topics/$g/viewpoints/{$vp['guid']}/snapshot")->getStatusCode());
		self::assertCount(1, $this->json($this->call('ele1', 'GET', "$code/topics/$g/viewpoints")));

		$bad = [
			'imagem que não é imagem' => ['snapshot' => ['snapshot_data' => base64_encode('<html><script>alert(1)</script></html>')]],
			'base64 inválido' => ['snapshot' => ['snapshot_data' => '%%%']],
			'câmera ruim' => ['perspective_camera' => ['field_of_view' => 60]],
			'seleção ruim' => ['components' => ['selection' => [['ifc_guid' => '<script>']]]],
			'tipo desconhecido' => ['kind' => 'holograma'],
			'pdf sem arquivo visível' => ['kind' => 'pdf', 'pdf_markup' => ['file_id' => 999999999, 'page' => 1, 'rect' => ['x' => 0, 'y' => 0, 'w' => 1, 'h' => 1]]],
		];
		foreach ($bad as $name => $body) {
			self::assertSame(400, $this->call('arq1', 'POST', "$code/topics/$g/viewpoints", $body)->getStatusCode(), $name);
		}
		// excluir: autor ou gestão
		self::assertSame(403, $this->call('ele1', 'DELETE', "$code/topics/$g/viewpoints/{$vp['guid']}")->getStatusCode());
		$this->call('ele1', 'POST', "$code/topics/$g/comments", ['comment' => 'veja', 'viewpoint_guid' => $vp['guid']]);
		self::assertSame(204, $this->call('coord1', 'DELETE', "$code/topics/$g/viewpoints/{$vp['guid']}")->getStatusCode());
		self::assertSame(404, $this->call('arq1', 'GET', "$code/topics/$g/viewpoints/{$vp['guid']}")->getStatusCode());
		self::assertNull($this->json($this->call('arq1', 'GET', "$code/topics/$g/comments"))[0]['viewpoint_guid'], 'o comentário não aponta mais para o ponto de vista excluído');
	}

	public function testPdfViewpointNeedsAFileTheUserCanSee(): void {
		$p = $this->setupProject();
		$code = $p->getCode();
		$t = $this->newTopic('arq1', $p);
		$root = Server::get(ServiceAccount::class)->folder()->get('CDE/' . $code);
		self::assertInstanceOf(Folder::class, $root);
		$arqPdf = $root->get('WIP/ARQ')->newFile('prancha.pdf', "%PDF-1.4\n%%EOF\n");
		$markup = ['file_id' => $arqPdf->getId(), 'page' => 2, 'rect' => ['x' => 0.1, 'y' => 0.2, 'w' => 0.3, 'h' => 0.1], 'shapes' => [['type' => 'pin', 'points' => [['x' => 0.2, 'y' => 0.25]]]]];
		$r = $this->call('arq1', 'POST', "$code/topics/{$t['guid']}/viewpoints", ['pdf_markup' => $markup]);
		self::assertSame(201, $r->getStatusCode(), (string)$r->getBody());
		self::assertSame('pdf', $this->json($r)['kind']);
		self::assertSame(2, $this->json($r)['pdf_markup']['page']);
		// ele1 não enxerga o WIP da ARQ: não pode marcar esse PDF
		self::assertSame(400, $this->call('ele1', 'POST', "$code/topics/{$t['guid']}/viewpoints", ['pdf_markup' => $markup])->getStatusCode());
	}

	public function testFilesAreHiddenFromWhoCannotSeeThem(): void {
		$p = $this->setupProject();
		$code = $p->getCode();
		$root = Server::get(ServiceAccount::class)->folder()->get('CDE/' . $code);
		self::assertInstanceOf(Folder::class, $root);
		$ifc = $root->get('WIP/ARQ')->newFile('segredo-arq.ifc', 'ISO-10303-21;');
		$t = $this->newTopic('arq1', $p, ['files' => [['file_id' => $ifc->getId()]]]);
		$mine = $this->json($this->call('arq1', 'GET', "$code/topics/{$t['guid']}"));
		self::assertSame('segredo-arq.ifc', $mine['files'][0]['filename']);
		self::assertTrue($mine['files'][0]['visible']);
		$theirs = $this->json($this->call('ele1', 'GET', "$code/topics/{$t['guid']}"));
		self::assertSame(['file_id' => null, 'visible' => false], $theirs['files'][0], 'quem não vê o arquivo não recebe nome nem id');
		// arq1 troca a lista; ele1 não pode (não é o autor nem gestão)
		self::assertSame(403, $this->call('ele1', 'PUT', "$code/topics/{$t['guid']}/files", ['files' => []])->getStatusCode());
		self::assertSame(200, $this->call('arq1', 'PUT', "$code/topics/{$t['guid']}/files", ['files' => []])->getStatusCode());
		self::assertSame([], $this->json($this->call('arq1', 'GET', "$code/topics/{$t['guid']}"))['files']);
		// referências a documento
		$ref = $this->call('arq1', 'PUT', "$code/topics/{$t['guid']}/document_references", ['document_references' => [['url' => 'https://example.test/doc.pdf', 'description' => 'Memorial'], ['file_id' => $ifc->getId()]]]);
		self::assertSame(200, $ref->getStatusCode());
		self::assertCount(2, $this->json($ref));
		self::assertSame(400, $this->call('arq1', 'PUT', "$code/topics/{$t['guid']}/document_references", ['document_references' => [['url' => 'https://a.test', 'file_id' => 1]]])->getStatusCode());
	}

	public function testRelatedTopicsWorkInBothDirections(): void {
		$p = $this->setupProject();
		$code = $p->getCode();
		$a = $this->newTopic('arq1', $p, ['title' => 'A']);
		$b = $this->newTopic('arq1', $p, ['title' => 'B']);
		$other = $this->setupProject();
		$foreign = $this->newTopic('arq1', $other, ['title' => 'de outra obra']);
		$r = $this->call('arq1', 'PUT', "$code/topics/{$a['guid']}/related_topics", ['related_topics' => [$b['guid']]]);
		self::assertSame([['related_topic_guid' => $b['guid']]], $this->json($r));
		self::assertSame([['related_topic_guid' => $a['guid']]], $this->json($this->call('arq1', 'GET', "$code/topics/{$b['guid']}"))['related_topics']);
		// o formato oficial também é aceito: lista de objetos no corpo inteiro
		self::assertSame([['related_topic_guid' => $b['guid']]], $this->json($this->call('arq1', 'PUT', "$code/topics/{$a['guid']}/related_topics", [['related_topic_guid' => $b['guid']]])));
		self::assertSame(404, $this->call('arq1', 'PUT', "$code/topics/{$a['guid']}/related_topics", ['related_topics' => [$foreign['guid']]])->getStatusCode(), 'não liga apontamentos de outra obra');
		self::assertSame(400, $this->call('arq1', 'PUT', "$code/topics/{$a['guid']}/related_topics", ['related_topics' => [$a['guid']]])->getStatusCode(), 'não liga a si mesmo');
		// o apontamento ligado desfaz a ligação feita a partir do outro (um par, uma linha)
		self::assertSame([], $this->json($this->call('arq1', 'PUT', "$code/topics/{$b['guid']}/related_topics", ['related_topics' => []])));
		self::assertSame([], $this->json($this->call('arq1', 'GET', "$code/topics/{$a['guid']}"))['related_topics']);
		// ligar dos dois lados não duplica
		$this->call('arq1', 'PUT', "$code/topics/{$a['guid']}/related_topics", ['related_topics' => [$b['guid']]]);
		$this->call('arq1', 'PUT', "$code/topics/{$b['guid']}/related_topics", ['related_topics' => [$a['guid']]]);
		self::assertCount(1, $this->json($this->call('arq1', 'GET', "$code/topics/{$a['guid']}"))['related_topics']);
		self::assertSame([], $this->json($this->call('arq1', 'PUT', "$code/topics/{$a['guid']}/related_topics", ['related_topics' => []])));
		// excluir um dos dois leva a ligação junto
		$this->call('arq1', 'PUT', "$code/topics/{$b['guid']}/related_topics", ['related_topics' => [$a['guid']]]);
		self::assertSame(204, $this->call('gestor1', 'DELETE', "$code/topics/{$b['guid']}")->getStatusCode());
		self::assertSame([], $this->json($this->call('arq1', 'GET', "$code/topics/{$a['guid']}"))['related_topics']);
	}

	public function testExtensionsAreDefaultsUntilTheAdminChangesThem(): void {
		$p = $this->setupProject();
		$code = $p->getCode();
		$e = $this->json($this->call('ele1', 'GET', "$code/extensions"));
		self::assertSame(['open', 'in_progress', 'resolved', 'closed'], $e['topic_status']);
		self::assertSame(403, $this->call('coord1', 'PUT', "$code/extensions", ['topic_label' => ['a']])->getStatusCode(), 'só o admin');
		self::assertSame(400, $this->call('gestor1', 'PUT', "$code/extensions", ['topic_status' => []])->getStatusCode());
		self::assertSame(400, $this->call('gestor1', 'PUT', "$code/extensions", ['topic_label' => ['<img>']])->getStatusCode());
		$saved = $this->json($this->call('gestor1', 'PUT', "$code/extensions", ['topic_label' => ['estrutura', 'elétrica'], 'stage' => ['Projeto']]));
		self::assertSame(['estrutura', 'elétrica'], $saved['topic_label']);
		self::assertSame(['open', 'in_progress', 'resolved', 'closed'], $saved['topic_status'], 'o que não foi enviado continua');
		// agora os rótulos e a etapa só aceitam os valores da lista
		self::assertSame(400, $this->call('arq1', 'POST', "$code/topics", ['title' => 'x', 'labels' => ['outro']])->getStatusCode());
		self::assertSame(201, $this->call('arq1', 'POST', "$code/topics", ['title' => 'x', 'labels' => ['elétrica'], 'stage' => 'Projeto'])->getStatusCode());
		self::assertSame(400, $this->call('arq1', 'POST', "$code/topics", ['title' => 'x', 'stage' => 'Obra'])->getStatusCode());
	}

	public function testRemovingAListValueDoesNotBreakFullObjectUpdates(): void {
		$p = $this->setupProject();
		$code = $p->getCode();
		$this->call('gestor1', 'PUT', "$code/extensions", ['topic_label' => ['estrutura', 'elétrica']]);
		$t = $this->newTopic('arq1', $p, ['labels' => ['estrutura'], 'assigned_to' => 'ele1']);
		// o administrador tira "estrutura" da lista depois
		$this->call('gestor1', 'PUT', "$code/extensions", ['topic_label' => ['elétrica']]);
		$full = $t;
		$full['topic_status'] = 'in_progress';
		$r = $this->call('ele1', 'PUT', "$code/topics/{$t['guid']}", $full);
		self::assertSame(200, $r->getStatusCode(), (string)$r->getBody());
		self::assertSame(['estrutura'], $this->json($r)['labels']);
		// rótulo novo fora da lista continua negado
		self::assertSame(400, $this->call('arq1', 'PUT', "$code/topics/{$t['guid']}", ['labels' => ['estrutura', 'banana']])->getStatusCode());
	}

	public function testLabelFilterPagesAfterFiltering(): void {
		$p = $this->setupProject();
		$code = $p->getCode();
		foreach (['A', 'B', 'C', 'D', 'E'] as $i => $title) {
			$this->newTopic($i % 2 === 0 ? 'arq1' : 'ele1', $p, ['title' => $title, 'labels' => $i === 1 ? ['x'] : ['estrutura']]);
		}
		$q = rawurlencode("labels/any(l:l eq 'estrutura')");
		$titles = fn (string $extra): array => array_column($this->json($this->call('coord1', 'GET', "$code/topics?\$filter=$q&\$orderby=" . rawurlencode('server_assigned_id') . $extra)), 'title');
		self::assertSame(['A', 'C', 'D', 'E'], $titles(''));
		self::assertSame(['C', 'D'], $titles('&$skip=1&$top=2'));
	}

	public function testDuplicateViewpointGuidIsAConflictAndLeavesNoImageBehind(): void {
		$p = $this->setupProject();
		$code = $p->getCode();
		$t = $this->newTopic('arq1', $p);
		$g = '00000000-0000-4000-8000-000000000000';
		$body = ['guid' => $g, 'snapshot' => ['snapshot_type' => 'png', 'snapshot_data' => self::PNG]];
		self::assertSame(201, $this->call('arq1', 'POST', "$code/topics/{$t['guid']}/viewpoints", $body)->getStatusCode());
		self::assertSame(409, $this->call('arq1', 'POST', "$code/topics/{$t['guid']}/viewpoints", $body)->getStatusCode());
		self::assertSame(base64_decode(self::PNG), (string)$this->call('arq1', 'GET', "$code/topics/{$t['guid']}/viewpoints/$g/snapshot")->getBody(), 'a imagem original continua');
		self::assertSame(204, $this->call('arq1', 'DELETE', "$code/topics/{$t['guid']}/viewpoints/$g")->getStatusCode());
	}
}
