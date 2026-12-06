<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Unit\Service\Bcf;

use OCA\BimCde\Exception\ODataException;
use OCA\BimCde\Service\Bcf\ViewpointValidator;
use PHPUnit\Framework\TestCase;

class ViewpointValidatorTest extends TestCase {
	private const GUID = '2O2Fr$t4X7Zf8NOew3FLOH';

	private static function cam(): array {
		return ['camera_view_point' => ['x' => 1, 'y' => 2.5, 'z' => 3], 'camera_direction' => ['x' => 0, 'y' => 1, 'z' => 0], 'camera_up_vector' => ['x' => 0, 'y' => 0, 'z' => 1], 'junk' => 'x'];
	}

	public function testPerspectiveCameraIsNormalized(): void {
		$c = ViewpointValidator::camera(['perspective_camera' => self::cam() + ['field_of_view' => 60]]);
		self::assertSame(['perspective_camera'], array_keys($c));
		self::assertSame(60.0, $c['perspective_camera']['field_of_view']);
		self::assertArrayNotHasKey('junk', $c['perspective_camera']);
		self::assertSame(1.0, $c['perspective_camera']['camera_view_point']['x']);
	}

	public function testOrthogonalCameraAndNoCamera(): void {
		$c = ViewpointValidator::camera(['orthogonal_camera' => self::cam() + ['view_to_world_scale' => 12.5]]);
		self::assertSame(12.5, $c['orthogonal_camera']['view_to_world_scale']);
		self::assertSame([], ViewpointValidator::camera([]));
	}

	public function testBadCamerasAreRejected(): void {
		$bad = [
			'duas câmeras' => ['perspective_camera' => self::cam() + ['field_of_view' => 60], 'orthogonal_camera' => self::cam() + ['view_to_world_scale' => 1]],
			'fov zero' => ['perspective_camera' => self::cam() + ['field_of_view' => 0]],
			'fov 180' => ['perspective_camera' => self::cam() + ['field_of_view' => 180]],
			'escala negativa' => ['orthogonal_camera' => self::cam() + ['view_to_world_scale' => -1]],
			'texto no lugar de número' => ['perspective_camera' => ['camera_view_point' => ['x' => 'a', 'y' => 0, 'z' => 0]] + self::cam() + ['field_of_view' => 60]],
			'sem vetor' => ['perspective_camera' => ['camera_view_point' => ['x' => 0, 'y' => 0, 'z' => 0], 'field_of_view' => 60]],
			'fora do intervalo' => ['perspective_camera' => ['camera_view_point' => ['x' => 1e12, 'y' => 0, 'z' => 0]] + self::cam() + ['field_of_view' => 60]],
			'NaN' => ['perspective_camera' => ['camera_view_point' => ['x' => NAN, 'y' => 0, 'z' => 0]] + self::cam() + ['field_of_view' => 60]],
		];
		foreach ($bad as $name => $body) {
			try {
				ViewpointValidator::camera($body);
				self::fail($name);
			} catch (ODataException) {
				self::assertTrue(true);
			}
		}
	}

	public function testComponents(): void {
		$c = ViewpointValidator::components([
			'selection' => [['ifc_guid' => self::GUID, 'originating_system' => 'Revit', 'extra' => 'x']],
			'coloring' => [['color' => 'ff0000', 'components' => [['ifc_guid' => self::GUID]]]],
			'visibility' => ['default_visibility' => false, 'exceptions' => [['ifc_guid' => self::GUID]], 'view_setup_hints' => ['spaces_visible' => 1, 'x' => true]],
		]);
		self::assertSame([['ifc_guid' => self::GUID, 'originating_system' => 'Revit']], $c['selection']);
		self::assertSame('FF0000', $c['coloring'][0]['color']);
		self::assertFalse($c['visibility']['default_visibility']);
		self::assertSame(['spaces_visible' => true], $c['visibility']['view_setup_hints']);
		self::assertSame([], ViewpointValidator::components(null));
	}

	public function testBadComponents(): void {
		foreach ([
			['selection' => [['ifc_guid' => 'curto']]],
			['selection' => [['ifc_guid' => str_repeat('<', 22)]]],
			['selection' => 'x'],
			['selection' => [['ifc_guid' => self::GUID, 'originating_system' => str_repeat('a', 300)]]],
			['coloring' => [['color' => 'red', 'components' => []]]],
			['visibility' => 'x'],
			['selection' => array_fill(0, 20001, ['ifc_guid' => self::GUID])],
		] as $body) {
			try {
				ViewpointValidator::components($body);
				self::fail(json_encode($body, JSON_PARTIAL_OUTPUT_ON_ERROR) ?: 'bad');
			} catch (ODataException) {
				self::assertTrue(true);
			}
		}
	}

	public function testLinesAndClippingPlanes(): void {
		$p = ['x' => 1, 'y' => 2, 'z' => 3];
		self::assertCount(1, ViewpointValidator::lines([['start_point' => $p, 'end_point' => $p]]));
		self::assertCount(1, ViewpointValidator::clippingPlanes([['location' => $p, 'direction' => $p]]));
		self::assertSame([], ViewpointValidator::lines(null));
		$this->expectException(ODataException::class);
		ViewpointValidator::clippingPlanes([['location' => $p]]);
	}

	public function testPdfMarkup(): void {
		$m = ViewpointValidator::pdfMarkup([
			'file_id' => 12, 'page' => 2, 'rect' => ['x' => 0.1, 'y' => 0.2, 'w' => 0.3, 'h' => 0.1],
			'shapes' => [['type' => 'pin', 'points' => [['x' => 0.2, 'y' => 0.25]], 'text' => 'Aqui', 'color' => 'ff00aa', 'html' => '<b>']],
		]);
		self::assertSame(2, $m['page']);
		self::assertSame('FF00AA', $m['shapes'][0]['color']);
		self::assertArrayNotHasKey('html', $m['shapes'][0]);
	}

	public function testBadPdfMarkup(): void {
		$ok = ['file_id' => 12, 'page' => 1, 'rect' => ['x' => 0, 'y' => 0, 'w' => 1, 'h' => 1], 'shapes' => []];
		ViewpointValidator::pdfMarkup($ok);
		foreach ([
			['page' => 0],
			['page' => '1'],
			['file_id' => 0],
			['rect' => ['x' => 0.9, 'y' => 0, 'w' => 0.5, 'h' => 1]],
			['rect' => ['x' => 0, 'y' => 0, 'w' => 0, 'h' => 1]],
			['rect' => ['x' => -0.1, 'y' => 0, 'w' => 0.5, 'h' => 1]],
			['shapes' => [['type' => 'script', 'points' => []]]],
			['shapes' => [['type' => 'pin', 'points' => [['x' => 2, 'y' => 0]]]]],
			['shapes' => [['type' => 'text', 'points' => [], 'text' => str_repeat('a', 501)]]],
			['shapes' => [['type' => 'rect', 'points' => [], 'color' => 'url(x)']]],
		] as $patch) {
			try {
				ViewpointValidator::pdfMarkup($patch + $ok);
				self::fail(json_encode($patch));
			} catch (ODataException) {
				self::assertTrue(true);
			}
		}
	}

	public function testSizeLimit(): void {
		ViewpointValidator::assertSize(['a' => 1]);
		$this->expectException(ODataException::class);
		ViewpointValidator::assertSize(['a' => str_repeat('x', 1_600_000)]);
	}
}
