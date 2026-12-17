<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Model;

use InvalidArgumentException;

/**
 * Template de estrutura de obra (lib/Resources/templates/*.json): nomes de pastas, rótulos das
 * montagens e dos grupos e as equipes iniciais. Os nomes são **dados** no idioma do template
 * (D7): não mudam com o idioma de quem vê.
 *
 * Uma cópia do template validado é gravada na obra (`bimcde_projects.template`); a obra nunca
 * depende do arquivo depois de criada.
 */
final class ProjectTemplate {
	/** Áreas dentro da raiz da obra, em ordem. */
	public const AREAS = ['mgmt', 'shared', 'published', 'archived', 'reference'];
	/** Áreas que recebem uma subpasta por equipe. */
	public const TEAM_AREAS = ['shared', 'published', 'archived'];
	public const TEAM_CODE_PATTERN = '/^[A-Z0-9][A-Z0-9_-]{0,15}$/';

	/**
	 * @param array<string, string> $areas chave de AREAS → nome da pasta
	 * @param array<string, string> $mounts root|published|wip|mgmt|reference → rótulo
	 * @param array<string, string> $groups members|readers|mgmt|team → rótulo
	 * @param list<array{code: string, name: string}> $teams
	 */
	private function __construct(
		public readonly string $id,
		public readonly string $language,
		public readonly string $root,
		public readonly string $wip,
		public readonly string $staging,
		public readonly array $areas,
		public readonly array $mounts,
		public readonly array $groups,
		public readonly array $teams,
	) {
	}

	/**
	 * Valida e cria o template.
	 *
	 * @param array<array-key, mixed> $data
	 * @throws InvalidArgumentException com o campo inválido
	 */
	public static function fromArray(array $data): self {
		$str = static function (array $a, string $key, string $ctx): string {
			$v = $a[$key] ?? null;
			if (!is_string($v) || trim($v) === '') {
				throw new InvalidArgumentException("Template: \"$ctx$key\" ausente ou vazio");
			}
			return $v;
		};
		$map = static function (array $a, string $key, array $keys) use ($str): array {
			$v = $a[$key] ?? null;
			if (!is_array($v)) {
				throw new InvalidArgumentException("Template: \"$key\" ausente");
			}
			$out = [];
			foreach ($keys as $k) {
				$out[$k] = $str($v, $k, "$key.");
			}
			return $out;
		};

		$areas = $map($data, 'areas', self::AREAS);
		$mounts = $map($data, 'mounts', ['root', 'published', 'wip', 'mgmt', 'reference']);
		$groups = $map($data, 'groups', ['members', 'readers', 'mgmt', 'team']);
		$root = $str($data, 'root', '');
		$wip = $str($data, 'wip', '');
		$staging = $str($data, 'staging', '');
		foreach ([...array_values($areas), $root, $wip, $staging] as $folder) {
			self::assertFolderName($folder);
		}
		if (count(array_unique(array_values($areas))) !== count($areas)) {
			throw new InvalidArgumentException('Template: nomes de áreas repetidos');
		}
		if (count(array_unique([$root, $wip, $staging])) !== 3) {
			throw new InvalidArgumentException('Template: root, wip e staging precisam ser diferentes');
		}
		// rótulos viram parte do nome da montagem ("<CÓDIGO> – <rótulo>")
		foreach ($mounts as $label) {
			self::assertFolderName(str_replace('{team}', 'X', $label));
		}
		if (!str_contains($mounts['wip'], '{team}') || !str_contains($groups['team'], '{team}')) {
			throw new InvalidArgumentException('Template: mounts.wip e groups.team precisam de {team}');
		}

		$teams = [];
		$codes = [];
		foreach (($data['teams'] ?? []) as $t) {
			if (!is_array($t)) {
				throw new InvalidArgumentException('Template: equipe inválida');
			}
			$code = $str($t, 'code', 'teams.');
			self::assertTeamCode($code);
			if (isset($codes[$code])) {
				throw new InvalidArgumentException("Template: equipe repetida \"$code\"");
			}
			$codes[$code] = true;
			$teams[] = ['code' => $code, 'name' => $str($t, 'name', 'teams.')];
		}

		return new self($str($data, 'id', ''), $str($data, 'language', ''), $root, $wip, $staging, $areas, $mounts, $groups, $teams);
	}

	/** @return array<string, mixed> forma gravada em `bimcde_projects.template` */
	public function toArray(): array {
		return [
			'id' => $this->id,
			'language' => $this->language,
			'root' => $this->root,
			'wip' => $this->wip,
			'staging' => $this->staging,
			'areas' => $this->areas,
			'mounts' => $this->mounts,
			'groups' => $this->groups,
			'teams' => $this->teams,
		];
	}

	/**
	 * Nome exibido do grupo de um papel (sem o código da obra), no idioma do template. Os templates
	 * gravados antes da 0.5.2 não têm esse rótulo, então ele não vem do JSON.
	 */
	public function roleGroupLabel(Role $role): string {
		$pt = str_starts_with(strtolower($this->language), 'pt');
		return match ($role) {
			Role::Admin => $pt ? 'Papel Administrador' : 'Role Administrator',
			Role::Appointing => $pt ? 'Papel Contratante' : 'Role Appointing party',
			Role::Lead => $pt ? 'Papel Coordenação' : 'Role Lead appointed party',
			Role::TeamLead => $pt ? 'Papel Líder de equipe' : 'Role Team leader',
			Role::TeamMember => $pt ? 'Papel Membro de equipe' : 'Role Team member',
			Role::Reader => $pt ? 'Papel Leitor' : 'Role Reader',
		};
	}

	/** Rótulo da montagem WIP de uma equipe. */
	public function wipMountLabel(string $teamCode): string {
		return str_replace('{team}', $teamCode, $this->mounts['wip']);
	}

	/** Rótulo do grupo de uma equipe. */
	public function teamGroupLabel(string $teamCode): string {
		return str_replace('{team}', $teamCode, $this->groups['team']);
	}

	/**
	 * Pastas estruturais, relativas à raiz da obra (`<base>/<CÓDIGO>`): não podem ser excluídas
	 * nem renomeadas por membros (PathRuleResolver, ADR-001 achado 2).
	 *
	 * @param list<string> $teamCodes
	 * @return list<string>
	 */
	public function structuralPaths(array $teamCodes): array {
		$paths = [$this->root, $this->wip, $this->staging];
		foreach (self::AREAS as $area) {
			$paths[] = $this->root . '/' . $this->areas[$area];
		}
		foreach ($teamCodes as $code) {
			$paths[] = $this->wip . '/' . $code;
			foreach (self::TEAM_AREAS as $area) {
				$paths[] = $this->root . '/' . $this->areas[$area] . '/' . $code;
			}
		}
		return $paths;
	}

	/** @throws InvalidArgumentException */
	public static function assertTeamCode(string $code): void {
		if (preg_match(self::TEAM_CODE_PATTERN, $code) !== 1) {
			throw new InvalidArgumentException("Código de equipe inválido: \"$code\"");
		}
	}

	/** @throws InvalidArgumentException se o nome não serve como nome de pasta */
	public static function assertFolderName(string $name): void {
		if ($name === '' || $name === '.' || $name === '..' || trim($name) !== $name
			|| strlen($name) > 120 || preg_match('#[/\\\\\x00-\x1F]#', $name) === 1) {
			throw new InvalidArgumentException("Nome de pasta inválido: \"$name\"");
		}
	}
}
