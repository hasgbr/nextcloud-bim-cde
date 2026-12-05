<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Command;

use OCA\BimCde\Db\Member;
use OCA\BimCde\Exception\ProjectException;
use OCA\BimCde\Model\Role;
use OCP\IL10N;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Base dos comandos `bimcde:*`: textos traduzidos (o `--help` segue o idioma padrão do
 * servidor), ator da auditoria e tratamento uniforme de erros (saída 1).
 */
abstract class Base extends Command {
	/** Ator gravado na auditoria pelas ações feitas no terminal. */
	public const ACTOR = 'occ';

	public function __construct(
		protected readonly IL10N $l,
	) {
		// configure() (chamado pelo construtor do Symfony) já usa $this->l
		parent::__construct();
	}

	/** Mostra o erro e devolve o código de saída 1. Erros inesperados também vão para o log do NC. */
	protected function fail(OutputInterface $output, Throwable $e): int {
		$msg = $e instanceof ProjectException ? $e->getMessage() : $this->l->t('Unexpected error: %s', [$e->getMessage()]);
		$output->writeln('<error>' . $msg . '</error>');
		return self::FAILURE;
	}

	/**
	 * `user:uid`, `group:gid` ou só `uid`.
	 *
	 * @return array{0: string, 1: string} tipo (Member::PRINCIPAL_*) e id
	 */
	protected function parsePrincipal(string $value): array {
		if (str_starts_with($value, 'group:')) {
			return [Member::PRINCIPAL_GROUP, substr($value, 6)];
		}
		if (str_starts_with($value, 'user:')) {
			return [Member::PRINCIPAL_USER, substr($value, 5)];
		}
		return [Member::PRINCIPAL_USER, $value];
	}

	/** @throws ProjectException INVALID */
	protected function parseRole(string $value): Role {
		$role = Role::tryFrom($value);
		if ($role === null) {
			throw new ProjectException($this->l->t('Invalid role "%1$s". Use one of: %2$s.', [$value, implode(', ', self::roleCodes())]), ProjectException::INVALID);
		}
		return $role;
	}

	/** @return list<string> */
	protected static function roleCodes(): array {
		return array_map(static fn (Role $r) => $r->value, Role::cases());
	}
}
