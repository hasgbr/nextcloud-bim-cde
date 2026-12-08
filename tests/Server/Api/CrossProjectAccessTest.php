<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Server\Api;

use OCA\BimCde\Db\Member;
use OCA\BimCde\Db\Project;
use OCA\BimCde\Model\Role;
use OCA\BimCde\Service\MemberService;
use OCA\BimCde\Service\ServiceAccount;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\Files\Folder;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use ReflectionMethod;

/**
 * Etapa 7.2 — varredura automática de IDOR: percorre **todas** as rotas do app (descobertas por
 * reflexão, então uma rota nova entra sozinha) que recebem uma obra ou um arquivo e as chama como
 * quem **não** participa da obra A: alguém sem nenhuma obra e um administrador de outra obra B.
 *
 * Duas propriedades, para cada rota:
 *  1. a resposta é 403/404 (nunca sucesso nem erro 500): a autorização vem antes de qualquer efeito;
 *  2. a resposta é a mesma para a obra que existe e para uma que não existe: ninguém descobre por
 *     tentativa quais códigos de obra existem.
 * E um controle positivo: o administrador da obra A recebe resposta de verdade nas mesmas rotas, o
 * que garante que a varredura não passa só porque a URL monta errado.
 */
final class CrossProjectAccessTest extends BcfApiTestCase {
	private const MISSING_ID = '999999999';
	private const MISSING_CODE = 'ZZNOPE9';
	private const MISSING_GUID = '11111111-2222-4333-8444-555555555555';

	private static ?self $owner = null;
	private static ?Project $a = null;
	private static string $topicGuid = '';
	private static int $fileId = 0;

	protected function setUp(): void {
		parent::setUp();
		if (self::$owner === null) {
			self::$owner = $this;
			self::$a = $this->setupProject();
			$b = $this->createProject();
			Server::get(MemberService::class)->add($b->getId(), Member::PRINCIPAL_USER, 'contratante1', Role::Admin, null, 'test');
			self::$topicGuid = (string)($this->newTopic('gestor1', self::$a)['guid'] ?? '');
			$root = Server::get(ServiceAccount::class)->folder()->get('CDE/' . self::$a->getCode());
			$wip = $root->get('WIP/ELE');
			self::assertInstanceOf(Folder::class, $wip);
			self::$fileId = $wip->newFile('modelo.ifc', "ISO-10303-21;\nHEADER;\nENDSEC;\nDATA;\nENDSEC;\nEND-ISO-10303-21;\n")->getId();
		}
	}

	protected function tearDown(): void {
	}

	public static function tearDownAfterClass(): void {
		self::$owner?->cleanupFixture();
		self::$owner = null;
		self::$a = null;
	}

	/**
	 * @return list<array{string, string, string, bool, class-string, string}> [rótulo, verbo, url, é OCS, classe, método] das rotas que recebem obra ou arquivo
	 */
	private static function scopedRoutes(): array {
		$out = [];
		foreach (glob(__DIR__ . '/../../../lib/Controller/*.php') ?: [] as $file) {
			$class = 'OCA\\BimCde\\Controller\\' . basename($file, '.php');
			if (!class_exists($class)) {
				continue;
			}
			$rc = new ReflectionClass($class);
			foreach ($rc->getMethods(ReflectionMethod::IS_PUBLIC) as $m) {
				if ($m->getDeclaringClass()->getName() !== $class) {
					continue;
				}
				foreach ($m->getAttributes() as $attr) {
					if (!in_array($attr->getName(), [FrontpageRoute::class, ApiRoute::class], true)) {
						continue;
					}
					$url = (string)($attr->getArguments()['url'] ?? '');
					if (!preg_match('/\{(id|projectCode|fileId)\}/', $url)) {
						continue;
					}
					$out[] = [$rc->getShortName() . '::' . $m->getName(), (string)($attr->getArguments()['verb'] ?? 'GET'), $url, $attr->getName() === ApiRoute::class, $class, $m->getName()];
				}
			}
		}
		return $out;
	}

	/** @return iterable<string, array{string, string, string, bool, class-string, string}> */
	public static function routeProvider(): iterable {
		foreach (self::scopedRoutes() as $r) {
			yield $r[0] . ' ' . $r[1] . ' ' . $r[2] => $r;
		}
	}

	public function testScanCoversTheScopedRoutes(): void {
		self::assertGreaterThan(70, count(self::scopedRoutes()));
	}

	/** Monta a URL real com a obra e o arquivo da obra A (ou os inexistentes) e chama como $user. */
	private function hit(string $user, string $verb, string $url, bool $ocs, bool $existing, string $class = '', string $method = ''): array {
		$a = self::$a;
		self::assertNotNull($a);
		$map = [
			'{id}' => $existing ? (string)$a->getId() : self::MISSING_ID,
			'{projectCode}' => $existing ? $a->getCode() : self::MISSING_CODE,
			'{fileId}' => $existing ? (string)self::$fileId : self::MISSING_ID,
			'{topicGuid}' => $existing ? self::$topicGuid : self::MISSING_GUID,
			'{viewpointGuid}' => self::MISSING_GUID,
			'{commentGuid}' => self::MISSING_GUID,
			'{reviewId}' => self::MISSING_ID,
			'{packageId}' => self::MISSING_ID,
			'{containerId}' => self::MISSING_ID,
			'{memberId}' => self::MISSING_ID,
			'{deliverableId}' => self::MISSING_ID,
		];
		$path = ($ocs ? 'ocs/v2.php/apps/bimcde' : 'index.php/apps/bimcde') . strtr($url, $map);
		[$client, $token] = $this->session($user);
		$options = [
			'headers' => ['requesttoken' => $token, 'OCS-APIREQUEST' => 'true', 'Accept' => 'application/json'],
			'query' => ['path' => '/', 'etag' => 'abc', 'format' => 'json', 'files' => (string)self::$fileId, 'project' => $a->getCode()],
		];
		// parâmetros obrigatórios do método com valores plausíveis, para a validação do framework passar
		// e a rota chegar à verificação de acesso (um 400 de ligação de parâmetros esconderia a falha)
		$body = [];
		if ($class !== '' && $method !== '') {
			foreach ((new ReflectionMethod($class, $method))->getParameters() as $param) {
				$type = $param->getType();
				if ($param->isOptional() || ($type?->allowsNull() ?? false) || str_contains($url, '{' . $param->getName() . '}')) {
					continue;
				}
				$body[$param->getName()] = match ($type instanceof \ReflectionNamedType ? $type->getName() : 'string') {
					'int' => 1,
					'bool' => false,
					'array' => [],
					default => 'x',
				};
			}
		}
		if ($verb === 'GET') {
			$options['query'] += $body;
		} else {
			$options['json'] = $body === [] ? new \stdClass() : $body;
		}
		$r = $client->request($verb, $path, $options);
		return [$r->getStatusCode(), substr((string)$r->getBody(), 0, 300)];
	}

	/** @return list<string> */
	private static function outsiders(): array {
		return ['externo1', 'contratante1'];
	}

	#[DataProvider('routeProvider')]
	public function testOutsidersAreRefusedAndCannotTellAProjectExists(string $label, string $verb, string $url, bool $ocs, string $class, string $method): void {
		foreach (self::outsiders() as $user) {
			[$real, $body] = $this->hit($user, $verb, $url, $ocs, true, $class, $method);
			[$missing] = $this->hit($user, $verb, $url, $ocs, false, $class, $method);
			// 429 = limite de taxa, que também é uma recusa; só não dá para comparar
			self::assertContains($real, [403, 404, 429], sprintf('%s como %s: %d %s', $label, $user, $real, $body));
			self::assertContains($missing, [403, 404, 429], sprintf('%s (inexistente) como %s: %d', $label, $user, $missing));
			if ($real !== 429 && $missing !== 429) {
				self::assertSame($missing, $real, sprintf('%s como %s: a resposta revela que a obra existe (%d × %d)', $label, $user, $real, $missing));
			}
		}
	}

	/** Controle positivo: quem participa recebe resposta de verdade nas leituras só de obra. */
	public function testAdministratorGetsRealAnswersOnProjectReads(): void {
		$checked = 0;
		foreach (self::scopedRoutes() as [$label, $verb, $url, $ocs, $class, $method]) {
			if ($verb !== 'GET' || preg_match('/\{(?!id\}|projectCode\})/', $url) || !preg_match('#/(projects)/#', $url) || str_contains($url, '/content')) {
				continue;
			}
			[$status, $body] = $this->hit('gestor1', $verb, $url, $ocs, true, $class, $method);
			self::assertContains($status, [200, 400, 412], sprintf('%s como administrador da obra: %d %s', $label, $status, $body));
			$checked++;
		}
		self::assertGreaterThan(15, $checked);
	}

	public function testViewerPageDoesNotHandOutAProjectToOutsiders(): void {
		foreach (self::outsiders() as $user) {
			[$status, $body] = $this->hit($user, 'GET', '/viewer', false, true);
			self::assertNotSame(500, $status);
			self::assertStringNotContainsString('Obra de teste', $body, 'o nome da obra A não deve aparecer para quem não participa');
		}
	}
}
