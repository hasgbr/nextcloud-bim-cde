<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Server;

use OC\InitialStateService;
use OCA\BimCde\Controller\PageController;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * Etapa 2.1: página do visualizador. A CSP é ajustada só na resposta dela, e os parâmetros que
 * viram estado inicial são saneados.
 */
class ViewerPageTest extends TestCase {
	protected function setUp(): void {
		Server::get(IUserSession::class)->setUser(Server::get(IUserManager::class)->get('arq1'));
	}

	protected function tearDown(): void {
		Server::get(IUserSession::class)->setUser(null);
	}

	/** @return array<string, mixed> */
	private function state(): array {
		$all = Server::get(InitialStateService::class)->getInitialStates();
		$raw = $all['bimcde-viewer'] ?? null;
		self::assertNotNull($raw);
		$data = json_decode(is_string($raw) ? $raw : (string)json_encode($raw), true);
		self::assertIsArray($data);
		return $data;
	}

	public function testViewerResponseAllowsWasmAndWorkersOnlyHere(): void {
		$response = Server::get(PageController::class)->viewer();
		$policy = $response->getContentSecurityPolicy()->buildPolicy();
		self::assertStringContainsString("'wasm-unsafe-eval'", $policy);
		self::assertMatchesRegularExpression("/worker-src[^;]*'self'[^;]*blob:|worker-src[^;]*blob:[^;]*'self'/", $policy);
		self::assertSame('viewer', $response->getTemplateName());

		$main = Server::get(PageController::class)->index();
		self::assertStringNotContainsString("'wasm-unsafe-eval'", $main->getContentSecurityPolicy()->buildPolicy());
	}

	public function testParametersAreSanitized(): void {
		Server::get(PageController::class)->viewer('obr1', '12, 7 ,abc,-3,0,12,9999999999999999999,8');
		$state = $this->state();
		self::assertSame('OBR1', $state['project']);
		self::assertSame([12, 7, 8], $state['files']);
		self::assertStringEndsWith('/js/vendor', (string)$state['assetBase']);

		Server::get(PageController::class)->viewer('../x;<b>', str_repeat('1,', 100));
		$state = $this->state();
		self::assertSame('', $state['project']);
		self::assertSame([1], $state['files']);
	}

	public function testFileLimit(): void {
		Server::get(PageController::class)->viewer('', implode(',', range(1, 50)));
		self::assertCount(20, $this->state()['files']);
	}
}
