<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Server\Api;

use GuzzleHttp\Psr7\Response;
use OCA\BimCde\Db\ContainerMapper;
use OCA\BimCde\Db\Member;
use OCA\BimCde\Db\Project;
use OCA\BimCde\Db\TeamMapper;
use OCA\BimCde\Model\ContainerState;
use OCA\BimCde\Model\Role;
use OCA\BimCde\Service\ContainerTagger;
use OCA\BimCde\Service\MemberService;
use OCA\BimCde\Service\ServiceAccount;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\IDBConnection;
use OCP\Server;
use OCP\SystemTag\ISystemTagManager;
use OCP\SystemTag\ISystemTagObjectMapper;

/**
 * Etapa 5.4: metadados e histórico de um contêiner (linha do tempo imutável), por contêiner e por arquivo,
 * no idioma de quem lê e só para quem pode ver; e as tags de sistema que espelham o estado.
 */
class ContainerHistoryApiTest extends BcfApiTestCase {
	private Project $p;

	protected function setUp(): void {
		parent::setUp();
		Server::get(IDBConnection::class)->getQueryBuilder()->delete('ratelimit_entries')->executeStatement();
		$this->p = $this->setupProject();
		$teams = Server::get(TeamMapper::class);
		Server::get(MemberService::class)->add($this->p->getId(), Member::PRINCIPAL_USER, 'arq_lider', Role::TeamLead, $teams->findByProjectAndCode($this->p->getId(), 'ARQ')->getId(), 'test');
	}

	private function api(string $user, string $method, string $path, ?array $body = null): Response {
		[$client, $token] = $this->session($user);
		$options = ['headers' => ['requesttoken' => $token]];
		if ($body !== null) {
			$options['json'] = $body;
		}
		return $client->request($method, 'index.php/apps/bimcde/api/v1/' . $path, $options);
	}

	/** @return array<string, mixed> */
	private function ok(Response $r, int $status = 200): array {
		self::assertSame($status, $r->getStatusCode(), (string)$r->getBody());
		return $this->json($r);
	}

	private function root(): Folder {
		$node = Server::get(ServiceAccount::class)->folder()->get('CDE/' . $this->p->getCode());
		self::assertInstanceOf(Folder::class, $node);
		return $node;
	}

	private function wip(string $file, string $content): File {
		$dir = $this->root()->get('WIP/ARQ');
		self::assertInstanceOf(Folder::class, $dir);
		return $dir->newFile($file, $content);
	}

	private function at(string $path): ?File {
		$root = $this->root();
		$n = $root->nodeExists($path) ? $root->get($path) : null;
		return $n instanceof File ? $n : null;
	}

	/** @return array<string, mixed> */
	private function submit(File $f, string $title = 'Planta baixa'): array {
		return $this->ok($this->api('arq1', 'POST', 'projects/' . $this->p->getId() . '/reviews', ['fileId' => $f->getId(), 'suitability_code' => 'coordination', 'title' => $title]), 201);
	}

	private function decide(string $id, string $what, array $body = []): void {
		$this->ok($this->api('arq_lider', 'POST', 'projects/' . $this->p->getId() . "/reviews/$id/$what", $body));
	}

	private function cname(): string {
		return $this->p->getCode() . '-ARQ-ZZ-ZZ-M3-A-0001';
	}

	/** Duas revisões aprovadas e uma rejeitada pelo meio. */
	private function history(): File {
		$name = $this->cname();
		$wip = $this->wip("$name.pdf", 'rev um');
		$this->decide((string)$this->submit($wip)['id'], 'approve', ['comment' => 'ok para coordenação']);
		$wip->putContent('rev dois ruim');
		$this->decide((string)$this->submit($wip, 'Planta v2')['id'], 'reject', ['reason' => 'cotas erradas', 'changes' => ['Corrigir as cotas', 'Revisar a legenda']]);
		$wip->putContent('rev dois');
		$this->decide((string)$this->submit($wip, 'Planta v2 certa')['id'], 'approve');
		return $wip;
	}

	public function testTheTimelineIsCompleteImmutableAndInTheReadersLanguage(): void {
		$this->history();
		$c = Server::get(ContainerMapper::class)->findByContainerId($this->p->getId(), $this->cname());
		$pid = $this->p->getId();

		$pt = $this->ok($this->api('gestor1', 'GET', "projects/$pid/containers/" . $c->getId()));
		self::assertSame('C02', $pt['container']['code'], 'pt_BR: letra C');
		self::assertSame('ARQ', $pt['container']['teamCode']);
		self::assertSame('Para coordenação', $pt['container']['suitabilityLabel']);
		self::assertSame('Planta v2 certa', $pt['container']['title']);
		self::assertArrayNotHasKey('fileidWip', $pt['container'], 'ids internos de arquivo não saem');
		$decisions = array_map(static fn (array $h) => $h['decision'], $pt['history']);
		self::assertSame(['approved', 'submitted', 'rejected', 'submitted', 'approved', 'submitted'], $decisions, 'do mais recente para o mais antigo');

		$approved = array_values(array_filter($pt['history'], static fn (array $h) => $h['decision'] === 'approved'));
		self::assertSame('C02', $approved[0]['code']);
		self::assertSame('C01', $approved[1]['code']);
		self::assertSame(hash('sha256', 'rev dois'), $approved[0]['sha256']);
		self::assertSame(hash('sha256', 'rev um'), $approved[1]['sha256']);
		self::assertSame('ok para coordenação', $approved[1]['comment']);
		self::assertSame('arq_lider', $approved[0]['actor']);
		self::assertNotEmpty($approved[0]['actorName']);
		self::assertGreaterThan(0, $approved[0]['at']);
		self::assertSame($c->getFileidShared(), $approved[0]['fileId'], 'a revisão vigente abre o arquivo compartilhado');
		self::assertNotNull($approved[1]['fileId'], 'a anterior abre a cópia arquivada');
		self::assertNotSame($approved[0]['fileId'], $approved[1]['fileId']);
		self::assertSame('rev um', $this->at("Obra/03_ARQUIVADO/ARQ/{$this->cname()}/C01/{$this->cname()}.pdf")?->getContent());

		$rejected = array_values(array_filter($pt['history'], static fn (array $h) => $h['decision'] === 'rejected'))[0];
		self::assertSame('cotas erradas', $rejected['comment']);
		self::assertSame(['Corrigir as cotas', 'Revisar a legenda'], $rejected['changes']);

		$en = $this->ok($this->api('arq1', 'GET', "projects/$pid/containers/" . $c->getId()));
		self::assertSame('S02', $en['container']['code'], 'inglês: letra S');
		self::assertSame('For coordination', $en['container']['suitabilityLabel']);
		self::assertSame(['S02', 'S01'], array_values(array_map(static fn (array $h) => $h['code'], array_filter($en['history'], static fn (array $h) => $h['decision'] === 'approved'))));
	}

	public function testOnlyWhoMaySeeTheContainerSeesItsHistory(): void {
		$name = $this->cname();
		$wip = $this->wip("$name.pdf", 'v1');
		$pid = $this->p->getId();
		$this->submit($wip);
		$c = Server::get(ContainerMapper::class)->findByContainerId($pid, $name);
		// ainda não compartilhado: o WIP é da equipe
		self::assertSame(200, $this->api('arq1', 'GET', "projects/$pid/containers/" . $c->getId())->getStatusCode());
		self::assertSame(404, $this->api('ele1', 'GET', "projects/$pid/containers/" . $c->getId())->getStatusCode());
		self::assertSame(200, $this->api('gestor1', 'GET', "projects/$pid/containers/" . $c->getId())->getStatusCode());
		self::assertSame(403, $this->api('externo1', 'GET', "projects/$pid/containers/" . $c->getId())->getStatusCode());
		self::assertSame(404, $this->api('gestor1', 'GET', "projects/$pid/containers/999999999")->getStatusCode());

		$r = $this->ok($this->api('arq1', 'GET', "projects/$pid/reviews"))['items'][0];
		$this->decide((string)$r['id'], 'approve');
		self::assertSame(200, $this->api('ele1', 'GET', "projects/$pid/containers/" . $c->getId())->getStatusCode(), 'compartilhado: outras equipes veem');
		self::assertSame(404, $this->api('leitor1', 'GET', "projects/$pid/containers/" . $c->getId())->getStatusCode(), 'o leitor só vê o publicado');
		self::assertSame([], $this->ok($this->api('leitor1', 'GET', "projects/$pid/containers"))['items']);
	}

	public function testTheSidebarFindsTheContainerOfAnyFileWithThatName(): void {
		$name = $this->cname();
		$wip = $this->wip("$name.pdf", 'v1');
		$pid = $this->p->getId();
		self::assertNull($this->ok($this->api('arq1', 'GET', 'files/' . $wip->getId() . '/container'))['container'], 'ainda não enviado');
		$this->decide((string)$this->submit($wip)['id'], 'approve');
		$shared = $this->at("Obra/01_COMPARTILHADO/ARQ/$name.pdf");
		self::assertNotNull($shared);

		$fromWip = $this->ok($this->api('arq1', 'GET', 'files/' . $wip->getId() . '/container'));
		self::assertSame('S01', $fromWip['container']['code']);
		self::assertSame($shared->getId(), $fromWip['container']['sharedFileId']);
		$fromShared = $this->ok($this->api('ele1', 'GET', 'files/' . $shared->getId() . '/container'));
		self::assertSame('C01', $fromShared['container']['code']);
		self::assertNull($fromShared['container']['wipFileId'], 'ele1 não enxerga o WIP da outra equipe');
		self::assertSame(404, $this->api('ele1', 'GET', 'files/' . $wip->getId() . '/container')->getStatusCode());
		self::assertSame(404, $this->api('externo1', 'GET', 'files/' . $shared->getId() . '/container')->getStatusCode());
		self::assertNull($this->ok($this->api('arq1', 'GET', 'files/' . $this->root()->get('Obra')->getId() . '/container'))['container'], 'pasta não é contêiner');
		self::assertSame($pid, Server::get(ContainerMapper::class)->findByContainerId($pid, $name)->getProjectId());
	}

	public function testTheStateIsMirroredInSystemTagsThatUsersCannotAssign(): void {
		$this->history();
		$name = $this->cname();
		$ids = Server::get(ContainerTagger::class)->ensureTags();
		$mapper = Server::get(ISystemTagObjectMapper::class);
		$shared = $this->at("Obra/01_COMPARTILHADO/ARQ/$name.pdf");
		$archived = $this->at("Obra/03_ARQUIVADO/ARQ/$name/C01/$name.pdf");
		self::assertNotNull($shared);
		self::assertNotNull($archived);
		self::assertTrue($mapper->haveTag([(string)$shared->getId()], 'files', (string)$ids[ContainerState::Shared->value]));
		self::assertFalse($mapper->haveTag([(string)$shared->getId()], 'files', (string)$ids[ContainerState::Archived->value]));
		self::assertTrue($mapper->haveTag([(string)$archived->getId()], 'files', (string)$ids[ContainerState::Archived->value]));
		$wip = $this->at("WIP/ARQ/$name.pdf");
		self::assertNotNull($wip);
		self::assertTrue($mapper->haveTag([(string)$wip->getId()], 'files', (string)$ids[ContainerState::Wip->value]));
		self::assertSame([ContainerState::Wip->value, ContainerState::Shared->value, ContainerState::Published->value, ContainerState::Archived->value], array_keys($ids));

		foreach (Server::get(ISystemTagManager::class)->getTagsByIds(array_map('strval', array_values($ids))) as $tag) {
			self::assertTrue($tag->isUserVisible());
			self::assertFalse($tag->isUserAssignable(), 'só o app aplica estas tags');
			self::assertStringStartsWith('CDE:', $tag->getName());
		}
		// nova chamada reaproveita as mesmas tags
		self::assertSame($ids, Server::get(ContainerTagger::class)->ensureTags());
	}
}
