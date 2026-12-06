<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Server\Api;

use OCA\BimCde\Service\ServiceAccount;
use OCP\Files\Folder;
use OCP\IDBConnection;
use OCP\Server;

/**
 * Correções da revisão N3 do fim da fase 3: imagem de marcação de PDF, valores que cabem nas colunas,
 * texto só de controles, histórico de exclusões, listas auditadas e obra encerrada somente leitura.
 */
class BcfPhase3ReviewApiTest extends BcfApiTestCase {
	private function vp(string $user, string $code, string $guid, array $body): array {
		$r = $this->call($user, 'POST', "$code/topics/$guid/viewpoints", $body);
		self::assertSame(201, $r->getStatusCode(), (string)$r->getBody());
		return $this->json($r);
	}

	public function testPdfMarkupSnapshotIsHiddenFromMembersWhoCannotSeeThePdf(): void {
		$p = $this->setupProject();
		$code = $p->getCode();
		$root = Server::get(ServiceAccount::class)->folder()->get('CDE/' . $code);
		self::assertInstanceOf(Folder::class, $root);
		$pdf = $root->get('WIP/ARQ')->newFile('prancha.pdf', "%PDF-1.4\n%%EOF\n")->getId();
		$t = $this->newTopic('arq1', $p);
		$vp = $this->vp('arq1', $code, $t['guid'], [
			'kind' => 'pdf',
			'pdf_markup' => ['file_id' => $pdf, 'page' => 1, 'rect' => ['x' => 0.1, 'y' => 0.1, 'w' => 0.5, 'h' => 0.5], 'shapes' => [['type' => 'pin', 'points' => [['x' => 0.2, 'y' => 0.2]]]]],
			'snapshot' => ['snapshot_type' => 'png', 'snapshot_data' => self::PNG],
		]);
		$url = "$code/topics/{$t['guid']}/viewpoints/{$vp['guid']}";
		self::assertSame(200, $this->call('arq1', 'GET', "$url/snapshot")->getStatusCode(), 'quem enxerga o PDF vê a imagem');
		// ele1 não enxerga o WIP da ARQ
		self::assertSame(404, $this->call('ele1', 'GET', "$url/snapshot")->getStatusCode(), 'a imagem é um recorte do PDF');
		$seen = $this->json($this->call('ele1', 'GET', "$url"));
		self::assertArrayNotHasKey('snapshot', $seen);
		self::assertFalse($seen['pdf_markup']['visible']);
		foreach ($this->json($this->call('ele1', 'GET', "$code/topics/{$t['guid']}/viewpoints")) as $v) {
			self::assertArrayNotHasKey('snapshot', $v);
		}
	}

	public function testValuesLongerThanTheColumnsAreRefused(): void {
		$p = $this->setupProject();
		$code = $p->getCode();
		$long = str_repeat('a', 33);
		foreach (['topic_type', 'topic_status', 'priority'] as $key) {
			$r = $this->call('gestor1', 'PUT', "$code/extensions", [$key => ['ok', $long]]);
			self::assertSame(400, $r->getStatusCode(), $key);
		}
		self::assertSame(400, $this->call('gestor1', 'PUT', "$code/extensions", ['topic_type' => [' espaço ']])->getStatusCode(), 'espaços nas pontas');
		self::assertSame(200, $this->call('gestor1', 'PUT', "$code/extensions", ['stage' => [str_repeat('b', 64)]])->getStatusCode(), 'a etapa tem 64');
		// prioridade livre (lista vazia) também respeita os 32 caracteres
		self::assertSame(200, $this->call('gestor1', 'PUT', "$code/extensions", ['priority' => [], 'topic_label' => []])->getStatusCode());
		self::assertSame(400, $this->call('arq1', 'POST', "$code/topics", ['title' => 'x', 'topic_type' => 'clash', 'priority' => $long])->getStatusCode());
	}

	public function testTextMadeOnlyOfControlCharactersIsRefusedAndNulIsStripped(): void {
		$p = $this->setupProject();
		$code = $p->getCode();
		self::assertSame(400, $this->call('arq1', 'POST', "$code/topics", ['title' => "\u{1}\u{2}", 'topic_type' => 'clash'])->getStatusCode());
		$t = $this->newTopic('arq1', $p, ['title' => "Viga\u{0} cruza", 'description' => "  \n ", 'labels' => []]);
		self::assertSame('Viga cruza', $t['title']);
		self::assertNull($t['description'] ?? null, 'descrição só de brancos vira vazia');
		self::assertSame(400, $this->call('arq1', 'POST', "$code/topics/{$t['guid']}/comments", ['comment' => "\u{2}\u{3}"])->getStatusCode());
		$c = $this->json($this->call('arq1', 'POST', "$code/topics/{$t['guid']}/comments", ['comment' => "oi\u{0}!"]));
		self::assertSame('oi!', $c['comment']);
	}

	public function testDeletionsLeaveHistoryAndEditsKeepThePreviousText(): void {
		$p = $this->setupProject();
		$code = $p->getCode();
		$t = $this->newTopic('arq1', $p);
		$g = $t['guid'];
		$c = $this->json($this->call('ele1', 'POST', "$code/topics/$g/comments", ['comment' => 'texto original']));
		$this->call('ele1', 'PUT', "$code/topics/$g/comments/{$c['guid']}", ['comment' => 'texto novo']);
		$vp = $this->vp('ele1', $code, $g, ['perspective_camera' => ['camera_view_point' => ['x' => 1, 'y' => 2, 'z' => 3], 'camera_direction' => ['x' => 0, 'y' => 1, 'z' => 0], 'camera_up_vector' => ['x' => 0, 'y' => 0, 'z' => 1], 'field_of_view' => 60]]);
		// o líder apaga o comentário e o ponto de vista de outra pessoa
		self::assertSame(204, $this->call('coord1', 'DELETE', "$code/topics/$g/comments/{$c['guid']}")->getStatusCode());
		self::assertSame(204, $this->call('coord1', 'DELETE', "$code/topics/$g/viewpoints/{$vp['guid']}")->getStatusCode());
		$events = $this->json($this->call('arq1', 'GET', "$code/topics/$g/events"));
		$types = array_column($events, 'type');
		self::assertContains('comment_updated', $types);
		self::assertContains('comment_deleted', $types);
		self::assertContains('viewpoint_deleted', $types);
		$edited = $events[array_search('comment_updated', $types, true)];
		self::assertSame('texto original', $edited['value']['previous']);
		$deleted = $events[array_search('comment_deleted', $types, true)];
		self::assertSame('coord1', $deleted['author']);
		self::assertSame('ele1', $deleted['value']['author']);
		$db = Server::get(IDBConnection::class);
		$q = $db->getQueryBuilder();
		$n = (int)$q->select($q->func()->count('*'))->from('bimcde_audit')
			->where($q->expr()->eq('project_id', $q->createNamedParameter($p->getId())))
			->andWhere($q->expr()->in('action', $q->createNamedParameter(['bcf.comment_deleted', 'bcf.viewpoint_deleted'], \Doctrine\DBAL\ArrayParameterType::STRING)))
			->executeQuery()->fetchOne();
		self::assertSame(2, $n, 'apagar algo de outra pessoa é auditado');
	}

	public function testChangingTheProjectListsIsAudited(): void {
		$p = $this->setupProject();
		self::assertSame(200, $this->call('gestor1', 'PUT', "{$p->getCode()}/extensions", ['priority' => ['alta', 'baixa']])->getStatusCode());
		$db = Server::get(IDBConnection::class);
		$q = $db->getQueryBuilder();
		$n = (int)$q->select($q->func()->count('*'))->from('bimcde_audit')
			->where($q->expr()->eq('project_id', $q->createNamedParameter($p->getId())))
			->andWhere($q->expr()->eq('action', $q->createNamedParameter('bcf.extensions_changed')))
			->executeQuery()->fetchOne();
		self::assertSame(1, $n);
	}

	public function testClosedProjectIsReadOnly(): void {
		$p = $this->setupProject();
		$code = $p->getCode();
		$t = $this->newTopic('arq1', $p);
		$c = $this->json($this->call('arq1', 'POST', "{$code}/topics/{$t['guid']}/comments", ['comment' => 'oi']));
		$db = Server::get(IDBConnection::class);
		$q = $db->getQueryBuilder();
		$q->update('bimcde_projects')->set('status', $q->createNamedParameter('closed'))->where($q->expr()->eq('id', $q->createNamedParameter($p->getId())))->executeStatement();
		self::assertSame(200, $this->call('arq1', 'GET', "$code/topics/{$t['guid']}")->getStatusCode(), 'ler continua');
		self::assertSame(403, $this->call('arq1', 'POST', "$code/topics", ['title' => 'x', 'topic_type' => 'clash'])->getStatusCode());
		self::assertSame(403, $this->call('gestor1', 'PUT', "$code/topics/{$t['guid']}", ['title' => 'novo'])->getStatusCode());
		self::assertSame(403, $this->call('arq1', 'POST', "$code/topics/{$t['guid']}/comments", ['comment' => 'x'])->getStatusCode());
		self::assertSame(403, $this->call('arq1', 'PUT', "$code/topics/{$t['guid']}/comments/{$c['guid']}", ['comment' => 'x'])->getStatusCode());
		self::assertSame(403, $this->call('gestor1', 'DELETE', "$code/topics/{$t['guid']}")->getStatusCode());
		self::assertSame(409, $this->call('gestor1', 'PUT', "$code/extensions", ['priority' => ['a']])->getStatusCode());
		$topic = $this->json($this->call('gestor1', 'GET', "$code/topics/{$t['guid']}?includeAuthorization=true"));
		self::assertSame([], $topic['authorization']['topic_actions'], 'a interface esconde os botões');
	}
}
