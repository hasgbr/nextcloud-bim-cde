<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Server\Api;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Psr7\Response;
use OCA\BimCde\AppInfo\Application;
use OCA\BimCde\Db\AuditEntryMapper;
use OCA\BimCde\Db\Member;
use OCA\BimCde\Db\TeamMapper;
use OCA\BimCde\Exception\ProjectException;
use OCA\BimCde\Model\Role;
use OCA\BimCde\Service\FragmentCacheService;
use OCA\BimCde\Service\MemberService;
use OCA\BimCde\Service\ServiceAccount;
use OCA\BimCde\Tests\Integration\IntegrationTestCase;
use OCA\BimCde\Tests\Server\CreatesProjects;
use OCP\Constants;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\Server;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;

/**
 * Etapa 2.2: conteúdo dos arquivos e cache de fragments do visualizador (risco R-12).
 */
class FragmentApiTest extends IntegrationTestCase {
	use CreatesProjects;

	private const BASE = 'index.php/apps/bimcde/api/v1';
	/** @var array<string, array{0: Client, 1: string}> cliente e token CSRF por usuário */
	private array $clients = [];
	private ?string $maxBefore = null;
	private ?string $userMaxBefore = null;
	private ?string $sharedMaxBefore = null;

	protected function tearDown(): void {
		if ($this->userMaxBefore !== null) {
			Server::get(IAppConfig::class)->setValueInt(Application::APP_ID, 'fragments_user_max_mb', (int)$this->userMaxBefore);
			$this->userMaxBefore = null;
		}
		if ($this->sharedMaxBefore !== null) {
			Server::get(IAppConfig::class)->setValueInt(Application::APP_ID, 'fragments_shared_max_mb', (int)$this->sharedMaxBefore);
			$this->sharedMaxBefore = null;
		}
		if ($this->maxBefore !== null) {
			Server::get(IAppConfig::class)->setValueInt(Application::APP_ID, 'fragments_max_mb', (int)$this->maxBefore);
			$this->maxBefore = null;
		}
		$this->cleanupProjects();
		// as entradas dos arquivos apagados saem no job de limpeza
		Server::get(FragmentCacheService::class)->purgeStale();
	}

	/** @return array{0: Client, 1: string} */
	private function session(string $user): array {
		if (!isset($this->clients[$user])) {
			$client = new Client([
				'base_uri' => self::baseUrl() . '/',
				'http_errors' => false,
				'allow_redirects' => false,
				'timeout' => 60,
				'cookies' => new CookieJar(),
				'auth' => [$user, self::password($user)],
			]);
			$token = json_decode((string)$client->get('index.php/csrftoken')->getBody(), true)['token'] ?? '';
			self::assertNotSame('', $token);
			$this->clients[$user] = [$client, $token];
		}
		return $this->clients[$user];
	}

	private function call(string $user, string $method, string $path, ?string $body = null): Response {
		[$client, $token] = $this->session($user);
		$options = ['headers' => ['requesttoken' => $token]];
		if ($body !== null) {
			$options['body'] = $body;
		}
		return $client->request($method, self::BASE . $path, $options);
	}

	/** Obra com ele1 (equipe ELE), arq1 (equipe ARQ) e gestor1 (admin), com um IFC no WIP e outro no Compartilhado. */
	private function setupProject(): array {
		$p = $this->createProject();
		$ms = Server::get(MemberService::class);
		$teams = Server::get(TeamMapper::class);
		$ms->add($p->getId(), Member::PRINCIPAL_USER, 'gestor1', Role::Admin, null, 'test');
		$ms->add($p->getId(), Member::PRINCIPAL_USER, 'ele1', Role::TeamMember, $teams->findByProjectAndCode($p->getId(), 'ELE')->getId(), 'test');
		$ms->add($p->getId(), Member::PRINCIPAL_USER, 'arq1', Role::TeamMember, $teams->findByProjectAndCode($p->getId(), 'ARQ')->getId(), 'test');
		$root = Server::get(ServiceAccount::class)->folder()->get('CDE/' . $p->getCode());
		self::assertInstanceOf(Folder::class, $root);
		$wip = $root->get('WIP/ELE');
		$shared = $root->get('Obra/01_COMPARTILHADO/ELE');
		self::assertInstanceOf(Folder::class, $wip);
		self::assertInstanceOf(Folder::class, $shared);
		return [
			$wip->newFile('modelo.ifc', "ISO-10303-21;\nHEADER;\nENDSEC;\nDATA;\nENDSEC;\nEND-ISO-10303-21;\n"),
			$shared->newFile('publicado.ifc', "ISO-10303-21;\nHEADER;\nENDSEC;\nDATA;\nENDSEC;\nEND-ISO-10303-21;\n"),
			$wip->newFile('notas.txt', 'texto'),
		];
	}

	private static function frag(): string {
		return 'FRAG' . random_bytes(64);
	}

	public function testContentFollowsVisibility(): void {
		[$wipIfc, $sharedIfc, $txt] = $this->setupProject();

		$res = $this->call('ele1', 'GET', '/files/' . $wipIfc->getId() . '/content');
		self::assertSame(200, $res->getStatusCode());
		self::assertStringStartsWith('ISO-10303-21;', (string)$res->getBody());
		$etag = $res->getHeaderLine('X-Bimcde-Etag');
		self::assertTrue(FragmentCacheService::validEtag($etag), $etag);

		// WIP de outra equipe, item inexistente e quem não participa: o mesmo 404
		self::assertSame(404, $this->call('arq1', 'GET', '/files/' . $wipIfc->getId() . '/content')->getStatusCode());
		self::assertSame(404, $this->call('externo1', 'GET', '/files/' . $sharedIfc->getId() . '/content')->getStatusCode());
		self::assertSame(404, $this->call('ele1', 'GET', '/files/999999999/content')->getStatusCode());
		// só tipos que o visualizador abre
		self::assertSame(415, $this->call('ele1', 'GET', '/files/' . $txt->getId() . '/content')->getStatusCode());
		// o Compartilhado é visível a todos os membros
		self::assertSame(200, $this->call('arq1', 'GET', '/files/' . $sharedIfc->getId() . '/content')->getStatusCode());
	}

	public function testWriterFeedsTheSharedCache(): void {
		[$wipIfc] = $this->setupProject();
		$id = $wipIfc->getId();
		$etag = $this->call('ele1', 'GET', "/files/$id/content")->getHeaderLine('X-Bimcde-Etag');

		self::assertSame(404, $this->call('ele1', 'GET', "/files/$id/fragments")->getStatusCode(), 'sem cache ainda');

		$frag = self::frag();
		$put = $this->call('ele1', 'PUT', "/files/$id/fragments?etag=$etag", $frag);
		self::assertSame(201, $put->getStatusCode(), (string)$put->getBody());
		self::assertSame('shared', json_decode((string)$put->getBody(), true)['source']);

		$get = $this->call('ele1', 'GET', "/files/$id/fragments");
		self::assertSame(200, $get->getStatusCode());
		self::assertSame('shared', $get->getHeaderLine('X-Bimcde-Fragments-Source'));
		self::assertSame($frag, (string)$get->getBody());

		// quem não enxerga o arquivo não lê nem grava o cache
		self::assertSame(404, $this->call('arq1', 'GET', "/files/$id/fragments")->getStatusCode());
		self::assertSame(404, $this->call('externo1', 'PUT', "/files/$id/fragments?etag=$etag", $frag)->getStatusCode());
	}

	public function testReaderWithoutUpdateGetsAPrivateCache(): void {
		[, $sharedIfc] = $this->setupProject();
		$id = $sharedIfc->getId();
		$etag = $this->call('ele1', 'GET', "/files/$id/content")->getHeaderLine('X-Bimcde-Etag');

		// ele1 só lê o Compartilhado: o fragment dele não vai para os outros (R-12)
		$mine = self::frag();
		$put = $this->call('ele1', 'PUT', "/files/$id/fragments?etag=$etag", $mine);
		self::assertSame(201, $put->getStatusCode(), (string)$put->getBody());
		self::assertSame('user', json_decode((string)$put->getBody(), true)['source']);
		$own = $this->call('ele1', 'GET', "/files/$id/fragments");
		self::assertSame('user', $own->getHeaderLine('X-Bimcde-Fragments-Source'));
		self::assertSame($mine, (string)$own->getBody());
		self::assertSame(404, $this->call('arq1', 'GET', "/files/$id/fragments")->getStatusCode(), 'o cache de ele1 não vaza');

		// o admin da obra alimenta o cache compartilhado (e isso fica na trilha da obra); depois disso arq1 o recebe e ele1 mantém o próprio
		$official = self::frag();
		$adminPut = $this->call('gestor1', 'PUT', "/files/$id/fragments?etag=$etag", $official);
		self::assertSame(201, $adminPut->getStatusCode(), (string)$adminPut->getBody());
		self::assertSame('shared', json_decode((string)$adminPut->getBody(), true)['source']);
		$arq = $this->call('arq1', 'GET', "/files/$id/fragments");
		self::assertSame('shared', $arq->getHeaderLine('X-Bimcde-Fragments-Source'));
		self::assertSame($official, (string)$arq->getBody());
		self::assertSame($mine, (string)$this->call('ele1', 'GET', "/files/$id/fragments")->getBody());
		$actions = array_map(static fn ($e) => $e->getAction(), Server::get(AuditEntryMapper::class)->findByProject((int)array_key_first($this->created), 100, 0));
		self::assertContains('fragments.shared_stored', $actions);
	}

	public function testPersonalFileNeverFeedsTheSharedCache(): void {
		// um IFC na home de externo1 (onde ele tem UPDATE) não é de nenhuma obra: o cache é só dele
		$home = Server::get(IRootFolder::class)->getUserFolder('externo1');
		$file = $home->newFile('pessoal-' . bin2hex(random_bytes(3)) . '.ifc', "ISO-10303-21;\nHEADER;\nENDSEC;\nDATA;\nENDSEC;\nEND-ISO-10303-21;\n");
		try {
			$id = $file->getId();
			$etag = $this->call('externo1', 'GET', "/files/$id/content")->getHeaderLine('X-Bimcde-Etag');
			$put = $this->call('externo1', 'PUT', "/files/$id/fragments?etag=$etag", self::frag());
			self::assertSame(201, $put->getStatusCode(), (string)$put->getBody());
			self::assertSame('user', json_decode((string)$put->getBody(), true)['source']);
		} finally {
			$file->delete();
		}
	}

	public function testSharedCacheHasAGlobalCeiling(): void {
		[, $sharedIfc] = $this->setupProject();
		$config = Server::get(IAppConfig::class);
		$this->sharedMaxBefore = (string)$config->getValueInt(Application::APP_ID, 'fragments_shared_max_mb', FragmentCacheService::DEFAULT_SHARED_MAX_MB);
		$config->setValueInt(Application::APP_ID, 'fragments_shared_max_mb', 1);
		$big = 'FRAG' . random_bytes(700 * 1024);
		// gestor1 (admin) enxerga o Compartilhado, não o WIP das equipes: os dois arquivos ficam lá
		$other = $sharedIfc->getParent()->newFile('outro.ifc', "ISO-10303-21;\nHEADER;\nENDSEC;\nDATA;\nENDSEC;\nEND-ISO-10303-21;\n");
		$a = $sharedIfc->getId();
		$b = $other->getId();
		$etagA = $this->call('gestor1', 'GET', "/files/$a/content")->getHeaderLine('X-Bimcde-Etag');
		$etagB = $this->call('gestor1', 'GET', "/files/$b/content")->getHeaderLine('X-Bimcde-Etag');
		self::assertSame(201, $this->call('gestor1', 'PUT', "/files/$a/fragments?etag=$etagA", $big)->getStatusCode());
		// o segundo estouraria o teto de 1 MB do cache compartilhado
		self::assertSame(413, $this->call('gestor1', 'PUT', "/files/$b/fragments?etag=$etagB", $big)->getStatusCode());
		// regravar o mesmo arquivo continua permitido (a entrada antiga não conta duas vezes)
		self::assertSame(201, $this->call('gestor1', 'PUT', "/files/$a/fragments?etag=$etagA", $big)->getStatusCode());
	}

	public function testViewOnlyShareCannotUseTheFragmentRoutes(): void {
		// externo1 compartilha um IFC dele com arq1 sem permitir download: o conteúdo é 403 e os fragments também
		$home = Server::get(IRootFolder::class)->getUserFolder('externo1');
		$file = $home->newFile('somente-leitura-' . bin2hex(random_bytes(3)) . '.ifc', "ISO-10303-21;\nHEADER;\nENDSEC;\nDATA;\nENDSEC;\nEND-ISO-10303-21;\n");
		$manager = Server::get(IShareManager::class);
		$share = $manager->newShare();
		$share->setNode($file)->setShareType(IShare::TYPE_USER)->setSharedWith('arq1')->setSharedBy('externo1')->setPermissions(Constants::PERMISSION_READ);
		$attributes = $share->newAttributes();
		$attributes->setAttribute('permissions', 'download', false);
		$share->setAttributes($attributes);
		$share = $manager->createShare($share);
		try {
			$id = $file->getId();
			// o dono grava no próprio cache; o destinatário não recebe nada, nem grava
			$etag = $this->call('externo1', 'GET', "/files/$id/content")->getHeaderLine('X-Bimcde-Etag');
			self::assertSame(201, $this->call('externo1', 'PUT', "/files/$id/fragments?etag=$etag", self::frag())->getStatusCode());
			self::assertSame(403, $this->call('arq1', 'GET', "/files/$id/content")->getStatusCode());
			self::assertSame(403, $this->call('arq1', 'GET', "/files/$id/fragments")->getStatusCode());
			self::assertSame(403, $this->call('arq1', 'PUT', "/files/$id/fragments?etag=$etag", self::frag())->getStatusCode());
		} finally {
			$manager->deleteShare($share);
			$file->delete();
		}
	}

	public function testStaleEtagAndBadRequests(): void {
		[$wipIfc] = $this->setupProject();
		$id = $wipIfc->getId();
		$etag = $this->call('ele1', 'GET', "/files/$id/content")->getHeaderLine('X-Bimcde-Etag');

		self::assertSame(400, $this->call('ele1', 'PUT', "/files/$id/fragments?etag=../x", self::frag())->getStatusCode());
		self::assertSame(400, $this->call('ele1', 'PUT', "/files/$id/fragments", self::frag())->getStatusCode(), 'sem etag');
		self::assertSame(400, $this->call('ele1', 'PUT', "/files/$id/fragments?etag=$etag", '')->getStatusCode(), 'corpo vazio');
		self::assertSame(409, $this->call('ele1', 'PUT', "/files/$id/fragments?etag=abcdef0123456789", self::frag())->getStatusCode(), 'etag de outra versão');

		// o arquivo muda: o cache antigo deixa de valer e o etag antigo é recusado
		$put = $this->call('ele1', 'PUT', "/files/$id/fragments?etag=$etag", self::frag());
		self::assertSame(201, $put->getStatusCode());
		$wipIfc->putContent("ISO-10303-21;\nHEADER;\nENDSEC;\nDATA;\n/* v2 */\nENDSEC;\nEND-ISO-10303-21;\n");
		self::assertSame(404, $this->call('ele1', 'GET', "/files/$id/fragments")->getStatusCode());
		self::assertSame(409, $this->call('ele1', 'PUT', "/files/$id/fragments?etag=$etag", self::frag())->getStatusCode());
		$new = $this->call('ele1', 'GET', "/files/$id/content")->getHeaderLine('X-Bimcde-Etag');
		self::assertNotSame($etag, $new);
		self::assertSame(201, $this->call('ele1', 'PUT', "/files/$id/fragments?etag=$new", self::frag())->getStatusCode());
	}

	public function testRoutesRequireSessionAndCsrf(): void {
		[$wipIfc] = $this->setupProject();
		$id = $wipIfc->getId();
		$anon = $this->asUser(null);
		self::assertContains($anon->get(self::BASE . "/files/$id/content")->getStatusCode(), [401, 403, 412, 303, 302]);
		// com credenciais mas sem o token CSRF, o PUT não passa
		$noToken = $this->asUser('ele1')->put(self::BASE . "/files/$id/fragments?etag=abcdef0123456789", ['body' => self::frag()]);
		self::assertSame(412, $noToken->getStatusCode());
	}

	public function testSizeLimitAndCleanup(): void {
		[, $sharedIfc] = $this->setupProject();
		$svc = Server::get(FragmentCacheService::class);
		$config = Server::get(IAppConfig::class);
		$this->maxBefore = (string)$config->getValueInt(Application::APP_ID, 'fragments_max_mb', FragmentCacheService::DEFAULT_MAX_MB);
		$config->setValueInt(Application::APP_ID, 'fragments_max_mb', 1);

		// quem grava no cache compartilhado é um membro da obra com escrita (gestor1, admin)
		$file = Server::get(IRootFolder::class)->getUserFolder('gestor1')->getFirstNodeById($sharedIfc->getId());
		self::assertInstanceOf(File::class, $file);
		$etag = $file->getEtag();

		$big = fopen('php://temp', 'r+b');
		fwrite($big, str_repeat('A', 1024 * 1024 + 10));
		rewind($big);
		try {
			$svc->store('gestor1', $file, $etag, $big);
			self::fail('o limite deveria recusar');
		} catch (ProjectException $e) {
			self::assertSame(ProjectException::TOO_LARGE, $e->getKind());
		} finally {
			fclose($big);
		}
		self::assertNull($svc->find('gestor1', $file), 'nada fica pela metade');

		$ok = fopen('php://temp', 'r+b');
		fwrite($ok, str_repeat('B', 1000));
		rewind($ok);
		self::assertSame('shared', $svc->store('gestor1', $file, $etag, $ok));
		fclose($ok);
		self::assertNotNull($svc->find('gestor1', $file));

		// o arquivo muda → a entrada vira lixo e o job semanal a remove
		$sharedIfc->putContent('ISO-10303-21; novo conteudo;');
		self::assertGreaterThanOrEqual(2, $svc->purgeStale(), 'o .frag e o .json');
		self::assertNull($svc->find('gestor1', $file));
	}

	public function testPerUserQuotaOnlyAppliesToTheUserScope(): void {
		[, $sharedIfc, ] = $this->setupProject();
		$svc = Server::get(FragmentCacheService::class);
		$config = Server::get(IAppConfig::class);
		$this->userMaxBefore = (string)$config->getValueInt(Application::APP_ID, 'fragments_user_max_mb', FragmentCacheService::DEFAULT_USER_MAX_MB);
		$config->setValueInt(Application::APP_ID, 'fragments_user_max_mb', 1);

		// ele1 só lê o Compartilhado: o cache dele é o por usuário, com cota
		$node = Server::get(\OCP\Files\IRootFolder::class)->getUserFolder('ele1')->getFirstNodeById($sharedIfc->getId());
		self::assertInstanceOf(File::class, $node);
		$stream = static function (int $bytes) {
			$s = fopen('php://temp', 'r+b');
			fwrite($s, str_repeat('D', $bytes));
			rewind($s);
			return $s;
		};
		self::assertSame('user', $svc->store('ele1', $node, $node->getEtag(), $stream(600 * 1024)));
		// outro arquivo do mesmo usuário passaria de 1 MB no total
		$other = Server::get(ServiceAccount::class)->folder()->get('CDE/' . array_values($this->created)[0] . '/Obra/01_COMPARTILHADO/ELE');
		self::assertInstanceOf(Folder::class, $other);
		$second = $other->newFile('segundo.ifc', 'ISO-10303-21; segundo');
		$node2 = Server::get(\OCP\Files\IRootFolder::class)->getUserFolder('ele1')->getFirstNodeById($second->getId());
		self::assertInstanceOf(File::class, $node2);
		try {
			$svc->store('ele1', $node2, $node2->getEtag(), $stream(600 * 1024));
			self::fail('a cota por usuário deveria recusar');
		} catch (ProjectException $e) {
			self::assertSame(ProjectException::TOO_LARGE, $e->getKind());
		}
		// regravar o mesmo arquivo não conta duas vezes
		self::assertSame('user', $svc->store('ele1', $node, $node->getEtag(), $stream(900 * 1024)));
	}
}
