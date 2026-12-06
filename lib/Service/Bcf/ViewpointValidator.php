<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Service\Bcf;

use OCA\BimCde\Exception\ODataException;

/**
 * Valida e **normaliza** o JSON de um ponto de vista (PHP puro, etapa 3.2).
 *
 * O cliente nunca é confiável: só os campos conhecidos da BCF-API 3.0 sobrevivem (o resto é
 * descartado), números precisam ser finitos, listas têm tamanho máximo e textos são apenas texto
 * (a interface os escreve com `textContent`). O resultado é o que vai para o banco e para o
 * `.bcfzip`.
 */
final class ViewpointValidator {
	public const MAX_JSON_BYTES = 1_500_000;
	private const MAX_COMPONENTS = 20000;
	private const MAX_COORD = 1.0e9;

	/**
	 * Câmera 3D: devolve `['perspective_camera' => …]` ou `['orthogonal_camera' => …]`, ou `[]` se não há.
	 *
	 * @param array<mixed> $in o corpo do ponto de vista
	 * @return array<string, array<string, mixed>>
	 * @throws ODataException
	 */
	public static function camera(array $in): array {
		$p = $in['perspective_camera'] ?? null;
		$o = $in['orthogonal_camera'] ?? null;
		if ($p !== null && $o !== null) {
			throw new ODataException('Use only one camera');
		}
		if ($p !== null) {
			$c = self::cameraBase($p);
			$fov = self::number($p['field_of_view'] ?? null, 'field_of_view');
			if ($fov <= 0 || $fov >= 180) {
				throw new ODataException('field_of_view must be between 0 and 180');
			}
			return ['perspective_camera' => $c + ['field_of_view' => $fov]];
		}
		if ($o !== null) {
			$c = self::cameraBase($o);
			$scale = self::number($o['view_to_world_scale'] ?? null, 'view_to_world_scale');
			if ($scale <= 0) {
				throw new ODataException('view_to_world_scale must be positive');
			}
			return ['orthogonal_camera' => $c + ['view_to_world_scale' => $scale]];
		}
		return [];
	}

	/**
	 * @param mixed $cam
	 * @return array{camera_view_point: array{x: float, y: float, z: float}, camera_direction: array{x: float, y: float, z: float}, camera_up_vector: array{x: float, y: float, z: float}}
	 */
	private static function cameraBase(mixed $cam): array {
		if (!is_array($cam)) {
			throw new ODataException('Invalid camera');
		}
		return [
			'camera_view_point' => self::point($cam['camera_view_point'] ?? null),
			'camera_direction' => self::point($cam['camera_direction'] ?? null),
			'camera_up_vector' => self::point($cam['camera_up_vector'] ?? null),
		];
	}

	/**
	 * @return list<array{start_point: array{x: float, y: float, z: float}, end_point: array{x: float, y: float, z: float}}>
	 * @throws ODataException
	 */
	public static function lines(mixed $lines): array {
		$out = [];
		foreach (self::list($lines, 5000, 'lines') as $l) {
			$out[] = ['start_point' => self::point($l['start_point'] ?? null), 'end_point' => self::point($l['end_point'] ?? null)];
		}
		return $out;
	}

	/**
	 * @return list<array{location: array{x: float, y: float, z: float}, direction: array{x: float, y: float, z: float}}>
	 * @throws ODataException
	 */
	public static function clippingPlanes(mixed $planes): array {
		$out = [];
		foreach (self::list($planes, 100, 'clipping_planes') as $c) {
			$out[] = ['location' => self::point($c['location'] ?? null), 'direction' => self::point($c['direction'] ?? null)];
		}
		return $out;
	}

	/**
	 * @return array{selection?: list<array<string, string>>, coloring?: list<array{color: string, components: list<array<string, string>>}>, visibility?: array{default_visibility: bool, exceptions: list<array<string, string>>, view_setup_hints: array<string, bool>}}
	 * @throws ODataException
	 */
	public static function components(mixed $components): array {
		if ($components === null) {
			return [];
		}
		if (!is_array($components)) {
			throw new ODataException('Invalid components');
		}
		$out = [];
		if (isset($components['selection'])) {
			$out['selection'] = self::componentList($components['selection']);
		}
		if (isset($components['coloring'])) {
			$out['coloring'] = [];
			foreach (self::list($components['coloring'], 200, 'coloring') as $g) {
				$color = $g['color'] ?? null;
				if (!is_string($color) || preg_match('/^[0-9A-Fa-f]{6}([0-9A-Fa-f]{2})?$/', $color) !== 1) {
					throw new ODataException('Invalid color');
				}
				$out['coloring'][] = ['color' => strtoupper($color), 'components' => self::componentList($g['components'] ?? [])];
			}
		}
		if (isset($components['visibility'])) {
			$v = $components['visibility'];
			if (!is_array($v)) {
				throw new ODataException('Invalid visibility');
			}
			$hints = [];
			foreach (['spaces_visible', 'space_boundaries_visible', 'openings_visible'] as $h) {
				if (isset($v['view_setup_hints'][$h])) {
					$hints[$h] = (bool)$v['view_setup_hints'][$h];
				}
			}
			$out['visibility'] = [
				'default_visibility' => (bool)($v['default_visibility'] ?? true),
				'exceptions' => self::componentList($v['exceptions'] ?? []),
				'view_setup_hints' => $hints,
			];
		}
		return $out;
	}

	/**
	 * Marcação 2D sobre um PDF (extensão do app): página, retângulo normalizado (0 a 1) e formas.
	 *
	 * @return array{file_id: int, page: int, rect: array{x: float, y: float, w: float, h: float}, shapes: list<array<string, mixed>>}
	 * @throws ODataException
	 */
	public static function pdfMarkup(mixed $m): array {
		if (!is_array($m)) {
			throw new ODataException('Invalid pdf_markup');
		}
		$fileId = $m['file_id'] ?? null;
		$page = $m['page'] ?? null;
		if (!is_int($fileId) || $fileId < 1 || !is_int($page) || $page < 1 || $page > 10000) {
			throw new ODataException('Invalid file_id or page');
		}
		$r = $m['rect'] ?? [];
		$rect = ['x' => self::unit($r['x'] ?? null), 'y' => self::unit($r['y'] ?? null), 'w' => self::unit($r['w'] ?? null), 'h' => self::unit($r['h'] ?? null)];
		if ($rect['w'] <= 0 || $rect['h'] <= 0 || $rect['x'] + $rect['w'] > 1.0000001 || $rect['y'] + $rect['h'] > 1.0000001) {
			throw new ODataException('Invalid rect');
		}
		$shapes = [];
		foreach (self::list($m['shapes'] ?? [], 200, 'shapes') as $s) {
			$type = $s['type'] ?? null;
			if (!is_string($type) || !in_array($type, ['pin', 'rect', 'cloud', 'arrow', 'text'], true)) {
				throw new ODataException('Invalid shape type');
			}
			$points = [];
			foreach (self::list($s['points'] ?? [], 500, 'points') as $pt) {
				$points[] = ['x' => self::unit($pt['x'] ?? null), 'y' => self::unit($pt['y'] ?? null)];
			}
			$shape = ['type' => $type, 'points' => $points];
			if (isset($s['text'])) {
				if (!is_string($s['text']) || mb_strlen($s['text']) > 500) {
					throw new ODataException('Invalid shape text');
				}
				$shape['text'] = $s['text'];
			}
			if (isset($s['color'])) {
				if (!is_string($s['color']) || preg_match('/^[0-9A-Fa-f]{6}$/', $s['color']) !== 1) {
					throw new ODataException('Invalid shape color');
				}
				$shape['color'] = strtoupper($s['color']);
			}
			$shapes[] = $shape;
		}
		return ['file_id' => $fileId, 'page' => $page, 'rect' => $rect, 'shapes' => $shapes];
	}

	/** Garante o tamanho máximo do conjunto já normalizado. @throws ODataException */
	public static function assertSize(mixed $normalized): void {
		$json = json_encode($normalized);
		if ($json === false || strlen($json) > self::MAX_JSON_BYTES) {
			throw new ODataException('Viewpoint too large');
		}
	}

	/**
	 * @return list<array<string, string>>
	 * @throws ODataException
	 */
	private static function componentList(mixed $list): array {
		$out = [];
		foreach (self::list($list, self::MAX_COMPONENTS, 'components') as $c) {
			$guid = $c['ifc_guid'] ?? null;
			if (!is_string($guid) || preg_match('/^[0-9A-Za-z_$]{22}$/', $guid) !== 1) {
				throw new ODataException('Invalid ifc_guid');
			}
			$item = ['ifc_guid' => $guid];
			foreach (['originating_system', 'authoring_tool_id'] as $k) {
				if (isset($c[$k])) {
					if (!is_string($c[$k]) || strlen($c[$k]) > 255) {
						throw new ODataException("Invalid $k");
					}
					$item[$k] = $c[$k];
				}
			}
			$out[] = $item;
		}
		return $out;
	}

	/**
	 * @return list<array<mixed>>
	 * @throws ODataException
	 */
	private static function list(mixed $value, int $max, string $name): array {
		if ($value === null) {
			return [];
		}
		if (!is_array($value) || !array_is_list($value) || count($value) > $max) {
			throw new ODataException("Invalid or too long list: $name");
		}
		foreach ($value as $item) {
			if (!is_array($item)) {
				throw new ODataException("Invalid item in $name");
			}
		}
		return $value;
	}

	/**
	 * @return array{x: float, y: float, z: float}
	 * @throws ODataException
	 */
	private static function point(mixed $p): array {
		if (!is_array($p)) {
			throw new ODataException('Invalid point');
		}
		$out = [];
		foreach (['x', 'y', 'z'] as $axis) {
			$v = self::number($p[$axis] ?? null, $axis);
			if (abs($v) > self::MAX_COORD) {
				throw new ODataException('Coordinate out of range');
			}
			$out[$axis] = $v;
		}
		return $out;
	}

	/** @throws ODataException */
	private static function number(mixed $v, string $name): float {
		if (!is_int($v) && !is_float($v) || !is_finite((float)$v)) {
			throw new ODataException("Invalid number: $name");
		}
		return (float)$v;
	}

	/** @throws ODataException */
	private static function unit(mixed $v): float {
		$n = self::number($v, 'coordinate');
		if ($n < 0 || $n > 1) {
			throw new ODataException('Normalized coordinate must be between 0 and 1');
		}
		return $n;
	}
}
