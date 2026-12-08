<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Unit\Security;

use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * Trava, por reflexão sobre os controllers, as decisões de segurança da v1 (D5 do plano: o app não
 * tem API externa). Uma rota nova que quebre uma regra faz este teste falhar e obriga a decisão a
 * ser revista e registrada aqui, em vez de passar despercebida.
 */
final class RouteSecurityTest extends TestCase {
	/**
	 * Únicas rotas sem verificação de CSRF: páginas e imagens abertas por navegação (GET, sem efeito
	 * colateral). Toda rota que altera dados exige o `requesttoken` (ou o cabeçalho OCS-APIREQUEST).
	 */
	private const NO_CSRF_ALLOWED = [
		'PageController::index',
		'PageController::viewer',
		'BcfController::snapshot',
	];

	/** Atributos que abririam o app a quem não tem sessão ou a outras origens. */
	private const FORBIDDEN_ATTRIBUTES = ['PublicPage', 'CORS', 'AnonRateLimit', 'BruteForceProtection', 'ExAppRequired'];

	/** Controllers só de administradores do Nextcloud (sem `NoAdminRequired`). */
	private const ADMIN_ONLY_CONTROLLERS = ['SetupController'];

	/** @return list<array{string, ReflectionMethod, list<string>, string, string}> [rótulo, método, atributos, verbo, url] */
	private static function routes(): array {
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
				$verb = $url = '';
				$names = [];
				foreach ($m->getAttributes() as $a) {
					$names[] = (new ReflectionClass($a->getName()))->getShortName();
					if (in_array($a->getName(), [FrontpageRoute::class, ApiRoute::class], true)) {
						$verb = (string)($a->getArguments()['verb'] ?? '');
						$url = (string)($a->getArguments()['url'] ?? '');
					}
				}
				if ($url !== '') {
					$out[] = [$rc->getShortName() . '::' . $m->getName(), $m, $names, $verb, $url];
				}
			}
		}
		return $out;
	}

	/** @return iterable<string, array{string, list<string>, string, string}> */
	public static function routeProvider(): iterable {
		foreach (self::routes() as [$label, , $names, $verb, $url]) {
			yield $label => [$label, $names, $verb, $url];
		}
	}

	public function testRoutesWereDiscovered(): void {
		// um conjunto vazio faria todos os testes abaixo passarem sem verificar nada
		self::assertGreaterThan(80, count(self::routes()));
	}

	/** @param list<string> $names */
	#[DataProvider('routeProvider')]
	public function testNoPublicOrCrossOriginAccess(string $label, array $names, string $verb, string $url): void {
		self::assertSame([], array_values(array_intersect($names, self::FORBIDDEN_ATTRIBUTES)), $label . ': o app não tem API externa (sem página pública, CORS ou acesso anônimo)');
	}

	/** @param list<string> $names */
	#[DataProvider('routeProvider')]
	public function testCsrfIsOnlySkippedOnAllowedReadOnlyPages(string $label, array $names, string $verb, string $url): void {
		if (in_array('NoCSRFRequired', $names, true)) {
			self::assertContains($label, self::NO_CSRF_ALLOWED, $label . ' dispensa o token CSRF fora da lista revisada');
			self::assertSame('GET', $verb, $label . ': só GET pode dispensar o token CSRF');
		}
		self::assertContains($verb, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], $label);
	}

	public function testCsrfAllowListHasNoStaleEntries(): void {
		$labels = array_column(self::routes(), 0);
		foreach (self::NO_CSRF_ALLOWED as $l) {
			self::assertContains($l, $labels, $l . ' saiu do código; remova da lista');
		}
	}

	/** @param list<string> $names */
	#[DataProvider('routeProvider')]
	public function testOnlySetupRoutesAreAdminOnly(string $label, array $names, string $verb, string $url): void {
		$controller = explode('::', $label)[0];
		$adminOnly = !in_array('NoAdminRequired', $names, true);
		self::assertSame(in_array($controller, self::ADMIN_ONLY_CONTROLLERS, true), $adminOnly, $label . ': sem `NoAdminRequired` a rota só serve a administradores do Nextcloud; com ele, a autorização por obra é feita no código');
	}

	/** @param list<string> $names */
	#[DataProvider('routeProvider')]
	public function testEveryMutationAndHeavyRouteIsRateLimited(string $label, array $names, string $verb, string $url): void {
		$heavy = $verb !== 'GET' || str_contains($url, '/export') || str_contains($url, '/content') || str_contains($url, '/import');
		self::assertTrue(!$heavy || in_array('UserRateLimit', $names, true), $label . ' (' . $verb . ' ' . $url . '): rota que altera dados, importa, exporta ou transmite arquivo precisa de #[UserRateLimit]');
	}

	/** @param list<string> $names */
	#[DataProvider('routeProvider')]
	public function testRouteUrlsAreOnlyUnderTheAppAndNeverExposeAFolderPath(string $label, array $names, string $verb, string $url): void {
		self::assertStringStartsWith('/', $url);
		// caminho de arquivo vindo do cliente seria um risco de travessia; as rotas usam `fileId`
		self::assertDoesNotMatchRegularExpression('/\{(path|file|filename|folder)\}/i', $url, $label . ': não receba caminho de arquivo na URL; resolva por `fileId` na pasta do usuário');
	}

	public function testUserRateLimitAttributeIsTheCoreOne(): void {
		// garante que o nome curto procurado acima é o atributo do Nextcloud, e não uma classe homônima
		self::assertSame('UserRateLimit', (new ReflectionClass(UserRateLimit::class))->getShortName());
		self::assertSame('NoAdminRequired', (new ReflectionClass(NoAdminRequired::class))->getShortName());
		self::assertSame('NoCSRFRequired', (new ReflectionClass(NoCSRFRequired::class))->getShortName());
	}
}
