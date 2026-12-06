<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Service;

use OCA\BimCde\Db\Project;
use OCA\BimCde\Exception\ProjectException;
use OCP\Constants;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\Node;

/**
 * Lista os modelos IFC de uma obra que o usuário pode abrir no visualizador (federação, etapa 2.3).
 *
 * Segurança: o `path` devolvido é o da home do próprio usuário (nunca o da conta dona). A busca percorre a pasta da obra como a conta dona (para achar todos os `.ifc`), mas
 * **nada vai para a resposta sem antes ser resolvido na home do próprio usuário** e ter leitura
 * (`getUserFolder($uid)->getFirstNodeById`), a mesma verificação das rotas de conteúdo. Por isso
 * o WIP de outras equipes, `_STAGING` e tudo o que a máscara ou os shares escondem nunca aparece.
 * O chamador é quem garante que o usuário participa da obra.
 */
class ProjectModelsService {
	/** Limite de resultados: um seletor com mais de 500 modelos não é utilizável de qualquer forma. */
	public const MAX_RESULTS = 500;
	/** Nós `.ifc` examinados por consulta (cada um custa uma busca na home do usuário). */
	public const MAX_EXAMINED = 5000;

	/** Ordem de exibição das áreas (as demais vêm depois, por nome). */
	private const AREA_ORDER = ['published' => 0, 'shared' => 1, 'wip' => 2, 'legacy' => 3];

	public function __construct(
		private readonly IRootFolder $rootFolder,
		private readonly StructureBuilder $builder,
		private readonly FileContextService $context,
	) {
	}

	/**
	 * @return list<array{
	 *     fileId: int,
	 *     name: string,
	 *     path: string,
	 *     area: ?string,
	 *     team: ?array{code: string, name: string},
	 *     size: int,
	 *     mtime: int,
	 * }>
	 * @throws ProjectException se a pasta da obra não existe
	 */
	public function listFor(string $uid, Project $project): array {
		$root = $this->builder->projectRoot($project);
		$userHome = $this->rootFolder->getUserFolder($uid);
		$found = [];
		$examined = 0;
		// `search()` (API pública) não aceita limite; o custo por arquivo é o que se controla abaixo
		foreach ($root->search('.ifc') as $node) {
			if (!$node instanceof File || !str_ends_with(strtolower($node->getName()), '.ifc')) {
				continue;
			}
			// limite de nós examinados: cada um custa uma busca na home (obras enormes, DoS)
			if (++$examined > self::MAX_EXAMINED) {
				break;
			}
			$rel = trim($root->getRelativePath($node->getPath()) ?? '', '/');
			// lixeira e versões do dono moram em outra árvore, mas a checagem é barata e explícita
			if ($rel === '' || str_starts_with($rel, 'files_trashbin') || str_starts_with($rel, 'files_versions')) {
				continue;
			}
			$visible = $userHome->getFirstNodeById($node->getId());
			if (!$visible instanceof Node || ($visible->getPermissions() & Constants::PERMISSION_READ) === 0) {
				continue;
			}
			// o caminho devolvido é o que o próprio usuário vê: o da obra no dono revelaria pastas-pai
			// que ele não enxerga (ex.: obra legada ou arquivo recompartilhado)
			$seen = trim($userHome->getRelativePath($visible->getPath()) ?? '', '/');
			if ($seen === '') {
				continue;
			}
			[$area, $teamCode] = $this->context->classify($project, $rel);
			$found[] = [
				'fileId' => $node->getId(),
				'name' => $visible->getName(),
				'path' => $seen,
				'area' => $area,
				'team' => $teamCode === null ? null : $this->context->team($project, $teamCode),
				'size' => (int)$node->getSize(),
				'mtime' => $node->getMTime(),
			];
			// o corte vem da ordenação abaixo; parar cedo evita trabalho em obras enormes
			if (count($found) >= self::MAX_RESULTS * 2) {
				break;
			}
		}
		usort($found, static function (array $a, array $b): int {
			$byArea = (self::AREA_ORDER[$a['area'] ?? ''] ?? 9) <=> (self::AREA_ORDER[$b['area'] ?? ''] ?? 9);
			return $byArea !== 0 ? $byArea : strcmp($a['path'], $b['path']);
		});
		return array_slice($found, 0, self::MAX_RESULTS);
	}
}
