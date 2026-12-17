<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Integration;

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

/**
 * Base dos testes de integração: fala HTTP com a instância de dev (dev/setup-nextcloud.sh + dev/seed.sh).
 *
 * Configuração por variáveis de ambiente (as mesmas de ~/.nc-dev-credentials):
 * NC_URL (padrão http://localhost:8080), DEV_USER_PASS (contas do seed), ADMIN_USER/ADMIN_PASS.
 * Nenhuma requisição lança exceção por status HTTP: os testes conferem o código explicitamente.
 */
abstract class IntegrationTestCase extends TestCase {
	protected static function baseUrl(): string {
		return rtrim(getenv('NC_URL') ?: 'http://localhost:8080', '/');
	}

	/** Senha da conta: admin usa ADMIN_PASS; as demais, DEV_USER_PASS. */
	protected static function password(string $user): string {
		$var = $user === (getenv('ADMIN_USER') ?: 'admin') ? 'ADMIN_PASS' : 'DEV_USER_PASS';
		$pass = getenv($var);
		if ($pass === false || $pass === '') {
			self::markTestSkipped("Variável $var não definida (veja ~/.nc-dev-credentials)");
		}
		return $pass;
	}

	/** @var array<string, string> usuário → senha de aplicativo (uma por processo) */
	private static array $appPasswords = [];

	/**
	 * Credenciais Basic de $user para as requisições dos testes. Com a senha da conta, o Nextcloud
	 * cria uma sessão nova a cada requisição sem cookie, e isso gera um par de chaves RSA de 2048
	 * bits (~200 ms) por requisição. Uma senha de aplicativo, pedida uma só vez por usuário e por
	 * processo, evita esse custo (~5x mais rápido por requisição).
	 *
	 * @return array{0: string, 1: string}
	 */
	protected static function authFor(string $user): array {
		$password = self::password($user);
		// o admin continua com a senha: as rotas de administração exigem confirmação de senha
		// (#[PasswordConfirmationRequired]), que uma senha de aplicativo não dá
		if ($user === (getenv('ADMIN_USER') ?: 'admin')) {
			return [$user, $password];
		}
		if (!isset(self::$appPasswords[$user])) {
			$res = (new Client(['base_uri' => self::baseUrl() . '/', 'http_errors' => false, 'allow_redirects' => false, 'timeout' => 60]))
				->request('GET', 'ocs/v2.php/core/getapppassword', [
					'auth' => [$user, $password],
					'headers' => ['OCS-APIRequest' => 'true', 'Accept' => 'application/json'],
				]);
			$token = json_decode((string)$res->getBody(), true)['ocs']['data']['apppassword'] ?? '';
			// sem senha de aplicativo (ex.: usuário bloqueado pelo teste): volta para a senha da conta
			self::$appPasswords[$user] = $res->getStatusCode() === 200 && $token !== '' ? $token : $password;
		}
		return [$user, self::$appPasswords[$user]];
	}

	/** Cliente HTTP autenticado como $user (ou anônimo com null). */
	protected function asUser(?string $user): Client {
		$options = ['base_uri' => self::baseUrl() . '/', 'http_errors' => false, 'allow_redirects' => false, 'timeout' => 60];
		if ($user !== null) {
			$options['auth'] = self::authFor($user);
		}
		return new Client($options);
	}

	/** Codifica cada segmento de um caminho relativo (mantém as barras). */
	protected static function encodePath(string $path): string {
		return implode('/', array_map('rawurlencode', explode('/', ltrim($path, '/'))));
	}

	/** URL WebDAV de um caminho na pasta de arquivos do usuário. */
	protected function dav(string $user, string $path = ''): string {
		return 'remote.php/dav/files/' . rawurlencode($user) . '/' . self::encodePath($path);
	}

	/**
	 * Requisição OCS (JSON).
	 *
	 * @param array<string, mixed> $params corpo (form) ou query, conforme o método
	 */
	protected function ocs(?string $user, string $method, string $path, array $params = []): Response {
		$opts = ['headers' => ['OCS-APIRequest' => 'true', 'Accept' => 'application/json']];
		$opts[$method === 'GET' ? 'query' : 'form_params'] = $params;
		/** @var Response */
		return $this->asUser($user)->request($method, 'ocs/v2.php/' . ltrim($path, '/'), $opts);
	}

	/** PROPFIND Depth 0: retorna as permissões DAV (`oc:permissions`, ex. "RGDNVW") ou null se não acessível. */
	protected function propfindPermissions(string $user, string $path): ?string {
		$body = '<?xml version="1.0"?><d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns"><d:prop><oc:permissions/></d:prop></d:propfind>';
		$res = $this->asUser($user)->request('PROPFIND', $this->dav($user, $path), ['headers' => ['Depth' => '0'], 'body' => $body]);
		if ($res->getStatusCode() !== 207) {
			return null;
		}
		return preg_match('#<oc:permissions>([^<]*)</oc:permissions>#', (string)$res->getBody(), $m) === 1 ? $m[1] : null;
	}

	protected function put(string $user, string $path, string $content): int {
		return $this->asUser($user)->request('PUT', $this->dav($user, $path), ['body' => $content])->getStatusCode();
	}

	protected function mkcol(string $user, string $path): int {
		return $this->asUser($user)->request('MKCOL', $this->dav($user, $path))->getStatusCode();
	}

	protected function delete(string $user, string $path): int {
		return $this->asUser($user)->request('DELETE', $this->dav($user, $path))->getStatusCode();
	}

	protected function move(string $user, string $from, string $to, bool $overwrite = false): int {
		return $this->davTransfer('MOVE', $user, $from, $to, $overwrite);
	}

	protected function copy(string $user, string $from, string $to, bool $overwrite = false): int {
		return $this->davTransfer('COPY', $user, $from, $to, $overwrite);
	}

	private function davTransfer(string $method, string $user, string $from, string $to, bool $overwrite): int {
		return $this->asUser($user)->request($method, $this->dav($user, $from), ['headers' => [
			'Destination' => self::baseUrl() . '/' . $this->dav($user, $to),
			'Overwrite' => $overwrite ? 'T' : 'F',
		]])->getStatusCode();
	}

	/** Conteúdo de um arquivo via WebDAV (GET) ou null se não 200. */
	protected function get(string $user, string $path): ?string {
		$res = $this->asUser($user)->request('GET', $this->dav($user, $path));
		return $res->getStatusCode() === 200 ? (string)$res->getBody() : null;
	}

	/**
	 * Nomes dos itens de uma pasta (PROPFIND Depth 1), sem a própria pasta; null se inacessível.
	 *
	 * @return list<string>|null
	 */
	protected function listing(string $user, string $path = ''): ?array {
		$res = $this->asUser($user)->request('PROPFIND', $this->dav($user, $path), ['headers' => ['Depth' => '1'],
			'body' => '<?xml version="1.0"?><d:propfind xmlns:d="DAV:"><d:prop><d:resourcetype/></d:prop></d:propfind>']);
		if ($res->getStatusCode() !== 207) {
			return null;
		}
		preg_match_all('#<d:href>([^<]*)</d:href>#', (string)$res->getBody(), $m);
		$names = [];
		foreach (array_slice($m[1], 1) as $href) {
			$names[] = rawurldecode(basename(rtrim($href, '/')));
		}
		return $names;
	}
}
