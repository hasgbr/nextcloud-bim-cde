<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Audit;

use OCP\IConfig;
use RuntimeException;

/**
 * Selo de cada registro da trilha de auditoria (etapa 5.10, ISO-16, R-02).
 *
 * Cada registro guarda `prev_hash` (o selo do anterior da mesma cadeia) e `entry_hash`, um **HMAC-SHA256**
 * do conteúdo do registro mais o `prev_hash`. A chave vem do `secret` da instância (`config.php`), **fora do
 * banco**: quem altera só o banco não consegue refazer a cadeia depois de mexer num registro. Quem tem o banco
 * **e** o `config.php` consegue; por isso o selo só **detecta**, não impede (R-02), e a exportação assinada
 * guardada fora do servidor é o que ancora o fim da cadeia (apagar os últimos registros).
 *
 * O conteúdo é canônico: chaves do JSON ordenadas, sem escapes opcionais, para o resultado não depender da ordem
 * em que o banco devolve as chaves de `data` (o JSON do MySQL, por exemplo, as reordena).
 */
class AuditHasher {
	/** Versão do formato do conteúdo selado; entra no selo, então mudar o formato exige outra versão. */
	public const VERSION = 1;

	private ?string $key = null;

	public function __construct(
		private readonly IConfig $config,
	) {
	}

	/**
	 * Selo de um registro.
	 *
	 * @param string|null $prevHash selo do registro anterior da cadeia (null no primeiro)
	 * @param array<array-key, mixed>|null $data dados do registro
	 */
	public function seal(?string $prevHash, int $chainId, int $seq, ?int $projectId, ?string $actor, string $action, ?string $objectType, ?string $objectId, ?array $data, int $createdAt): string {
		return $this->mac(self::canonical([
			'v' => self::VERSION,
			'prev' => $prevHash ?? '',
			'chain' => $chainId,
			'seq' => $seq,
			'project' => $projectId,
			'actor' => $actor,
			'action' => $action,
			'object_type' => $objectType,
			'object_id' => $objectId,
			'data' => $data,
			'created_at' => $createdAt,
		]));
	}

	/**
	 * Selo de uma exportação (cabeça da cadeia mais o contexto), com prefixo próprio para nunca coincidir com o de um registro.
	 *
	 * @param array<array-key, mixed> $head
	 */
	public function sealExport(array $head): string {
		return $this->mac('export:' . self::canonical($head));
	}

	/** Compara dois selos em tempo constante. */
	public function equals(string $expected, ?string $given): bool {
		return $given !== null && hash_equals($expected, $given);
	}

	/**
	 * JSON canônico: chaves de objetos ordenadas em todos os níveis, sem escapar `/` nem Unicode.
	 *
	 * @throws \JsonException se o valor não puder ser codificado (UTF-8 inválido)
	 */
	public static function canonical(mixed $value): string {
		return json_encode(self::sortKeys($value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
	}

	private static function sortKeys(mixed $v): mixed {
		if (!is_array($v)) {
			return $v;
		}
		foreach ($v as $k => $item) {
			$v[$k] = self::sortKeys($item);
		}
		if (!array_is_list($v)) {
			ksort($v, SORT_STRING);
		}
		return $v;
	}

	private function mac(string $message): string {
		return hash_hmac('sha256', $message, $this->key());
	}

	/** Chave de selo derivada do segredo da instância (com rótulo, para não reusar o segredo cru). */
	private function key(): string {
		if ($this->key === null) {
			$secret = $this->config->getSystemValueString('secret', '');
			if ($secret === '') {
				throw new RuntimeException('O segredo da instância (config.php) está vazio: não é possível selar a auditoria.');
			}
			$this->key = hash_hmac('sha256', 'bimcde:audit-chain:v' . self::VERSION, $secret);
		}
		return $this->key;
	}
}
