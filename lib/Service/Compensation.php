<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Service;

use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Diário de ações compensatórias (padrão saga): cada efeito colateral registra como desfazê-lo;
 * em caso de falha, `rollback()` desfaz tudo em ordem inversa.
 *
 * Usado no lugar de uma transação de banco, porque pastas, grupos e shares do Nextcloud não
 * participam dela de forma coerente (ADR-003). Uma falha ao desfazer um passo é registrada e
 * não interrompe os demais.
 */
final class Compensation {
	/** @var list<array{string, callable(): void}> */
	private array $steps = [];
	/** Quantas compensações estão desfazendo passos agora (os listeners de grupo não reagem). */
	private static int $rollingBack = 0;

	public function __construct(
		private readonly LoggerInterface $logger,
	) {
	}

	/**
	 * @param string $label descrição curta do efeito (para log e auditoria; sem dados pessoais)
	 * @param callable(): void $undo
	 */
	public function add(string $label, callable $undo): void {
		$this->steps[] = [$label, $undo];
	}

	/**
	 * Desfaz os passos registrados, do último para o primeiro, e esvazia o diário.
	 *
	 * @return list<string> rótulos dos passos que **não** puderam ser desfeitos
	 */
	public function rollback(): array {
		$failed = [];
		self::$rollingBack++;
		try {
			foreach (array_reverse($this->steps) as [$label, $undo]) {
				try {
					$undo();
				} catch (Throwable $e) {
					$failed[] = $label;
					$this->logger->error('bimcde: falha ao desfazer "' . $label . '"', ['app' => 'bimcde', 'exception' => $e]);
				}
			}
		} finally {
			self::$rollingBack--;
		}
		$this->steps = [];
		return $failed;
	}

	/** Verdadeiro enquanto o próprio app desfaz uma operação (ex.: apaga grupos que acabou de criar). */
	public static function isRollingBack(): bool {
		return self::$rollingBack > 0;
	}

	/** Esquece os passos (operação concluída com sucesso). */
	public function commit(): void {
		$this->steps = [];
	}
}
