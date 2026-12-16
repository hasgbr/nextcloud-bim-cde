<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Service;

use OCP\Files\File;
use OCP\Files\Folder;

/**
 * Lista os arquivos de uma obra legada alterados desde um instante (P.1, reconciliação).
 *
 * Enquanto o app fica desativado a máscara (camada 2) some e quem tem o compartilhamento do dono
 * volta a ter escrita em toda a pasta (R-11). Não há como saber **quem** alterou, mas dá para listar
 * **o que** mudou no intervalo e marcar o que fica fora das pastas das equipes (áreas que a máscara
 * deixa só leitura), para o administrador revisar.
 *
 * Percorre só o que mudou: o Nextcloud propaga o `mtime` de um arquivo para as pastas acima dele,
 * então uma pasta com `mtime` anterior ao instante não tem nada novo e não é aberta.
 */
class LegacyChangeScanner {
	/** Itens listados por obra (o resto só é contado). */
	public const LIMIT = 200;

	/**
	 * @param list<string> $teamFolders pastas das equipes, relativas à raiz da obra
	 * @return array{changed: list<array{path: string, mtime: int, teamArea: bool}>, total: int, outsideTeams: int}
	 */
	public function scan(Folder $root, int $since, array $teamFolders): array {
		$teams = array_values(array_filter(array_map(static fn (string $p) => trim($p, '/'), $teamFolders), static fn (string $p) => $p !== ''));
		$changed = [];
		$total = 0;
		$outside = 0;
		$stack = [[$root, '']];
		while ($stack !== []) {
			[$folder, $prefix] = array_pop($stack);
			foreach ($folder->getDirectoryListing() as $node) {
				if ($node->getMTime() < $since) {
					continue;
				}
				$path = $prefix === '' ? $node->getName() : $prefix . '/' . $node->getName();
				if ($node instanceof Folder) {
					$stack[] = [$node, $path];
					continue;
				}
				if (!$node instanceof File) {
					continue;
				}
				$inTeam = self::inTeamArea($path, $teams);
				$total++;
				if (!$inTeam) {
					$outside++;
				}
				if (count($changed) < self::LIMIT) {
					$changed[] = ['path' => $path, 'mtime' => $node->getMTime(), 'teamArea' => $inTeam];
				}
			}
		}
		usort($changed, static fn (array $a, array $b) => [$a['teamArea'], $a['path']] <=> [$b['teamArea'], $b['path']]);
		return ['changed' => $changed, 'total' => $total, 'outsideTeams' => $outside];
	}

	/** @param list<string> $teams */
	public static function inTeamArea(string $path, array $teams): bool {
		foreach ($teams as $team) {
			if ($path === $team || str_starts_with($path, $team . '/')) {
				return true;
			}
		}
		return false;
	}
}
