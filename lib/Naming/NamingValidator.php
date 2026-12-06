<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Naming;

/**
 * Confere o nome de um arquivo contra a convenção da obra (ISO-01). PHP puro, sem dependência do Nextcloud.
 *
 * O nome é lido **sem a extensão** (o último `.xxx`), dividido pelo delimitador e comparado campo a campo.
 * Campos opcionais só podem faltar no **fim** do nome. Devolve todos os problemas de uma vez, na ordem
 * dos campos, para o usuário corrigir tudo numa só volta.
 */
final class NamingValidator {
	/** @return list<NamingError> vazia quando o nome é válido */
	public function validate(NamingConvention $convention, string $filename): array {
		$base = self::withoutExtension($filename);
		if (trim($base) === '') {
			return [new NamingError(NamingError::EMPTY_NAME)];
		}
		$tokens = explode($convention->delimiter, $base);
		$fields = $convention->fields;
		$required = 0;
		foreach ($fields as $i => $f) {
			if ($f->required) {
				$required = $i + 1;
			}
		}
		$errors = [];
		foreach ($fields as $i => $field) {
			if (!array_key_exists($i, $tokens)) {
				if ($i < $required) {
					$errors[] = new NamingError(NamingError::MISSING, $field->key);
				}
				continue;
			}
			$value = $tokens[$i];
			if ($value === '') {
				$errors[] = $field->required || $i < $required
					? new NamingError(NamingError::MISSING, $field->key)
					: new NamingError(NamingError::INVALID, $field->key, '');
				continue;
			}
			if (!$field->accepts($value)) {
				$errors[] = new NamingError(NamingError::INVALID, $field->key, $value);
			}
		}
		if (count($tokens) > count($fields)) {
			$errors[] = new NamingError(NamingError::EXTRA, null, implode($convention->delimiter, array_slice($tokens, count($fields))));
		}
		return $errors;
	}

	/** O nome sem a extensão: só o último `.xxx` com até 8 letras ou dígitos; `a.b.c.ifc` → `a.b.c`. */
	public static function withoutExtension(string $filename): string {
		$name = basename(str_replace('\\', '/', $filename));
		return preg_replace('/\.[A-Za-z0-9]{1,8}$/', '', $name) ?? $name;
	}
}
