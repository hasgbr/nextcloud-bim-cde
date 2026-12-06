<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Bcf\Export;

use XMLWriter;

/**
 * Gera os XML do BCF-XML (versões 3.0 e 2.1) a partir do JSON interno no formato da BCF-API 3.0.
 *
 * Só monta texto (nenhum acesso a banco ou arquivo), para ser testado contra os XSD oficiais.
 * Regras que as duas versões impõem e que moldam o código:
 * - 3.0: `TopicType` e `TopicStatus` são obrigatórios e os textos não podem ser vazios (campo vazio
 *   é omitido); a câmera é obrigatória no `.bcfv`; `AspectRatio` é obrigatório.
 * - 2.1: `FieldOfView` fica entre 45 e 60 (o valor é limitado a essa faixa); `Visibility` é
 *   obrigatório quando há `Components`; listas como `Selection` e `Lines` não podem ser vazias.
 */
final class BcfXml {
	public const V30 = '3.0';
	public const V21 = '2.1';

	/** Proporção padrão quando o ponto de vista não traz imagem para deduzi-la (16:9). */
	private const DEFAULT_ASPECT = 16 / 9;

	/** @return list<string> */
	public static function versions(): array {
		return [self::V30, self::V21];
	}

	/** Conteúdo de `bcf.version`. */
	public static function version(string $version): string {
		$w = self::open();
		if ($version === self::V21) {
			$w->startElement('Version');
			$w->writeAttribute('VersionId', '2.1');
			$w->writeElement('DetailedVersion', '2.1');
			$w->endElement();
		} else {
			$w->startElement('Version');
			$w->writeAttribute('VersionId', '3.0');
			$w->endElement();
		}
		return self::close($w);
	}

	/** Conteúdo de `project.bcfp`. */
	public static function project(string $version, string $projectId, string $name): string {
		$w = self::open();
		if ($version === self::V21) {
			$w->startElement('ProjectExtension');
			$w->startElement('Project');
			$w->writeAttribute('ProjectId', self::text($projectId));
			self::optional($w, 'Name', $name);
			$w->endElement();
			$w->writeElement('ExtensionSchema', '');
			$w->endElement();
		} else {
			$w->startElement('ProjectInfo');
			$w->startElement('Project');
			$w->writeAttribute('ProjectId', self::text($projectId));
			self::optional($w, 'Name', $name);
			$w->endElement();
			$w->endElement();
		}
		return self::close($w);
	}

	/**
	 * Conteúdo de `extensions.xml` (só na 3.0; a 2.1 usa um `extensions.xsd` que não é gerado).
	 *
	 * @param array<string, list<string>> $lists listas da obra (`topic_type`, `topic_status`, `priority`, `topic_label`, `stage`)
	 * @param list<string> $users e-mails dos participantes citados nos apontamentos
	 */
	public static function extensions(array $lists, array $users): string {
		$w = self::open();
		$w->startElement('Extensions');
		foreach ([['TopicTypes', 'TopicType', 'topic_type'], ['TopicStatuses', 'TopicStatus', 'topic_status'], ['Priorities', 'Priority', 'priority'], ['TopicLabels', 'TopicLabel', 'topic_label']] as [$group, $item, $key]) {
			self::list($w, $group, $item, $lists[$key] ?? []);
		}
		self::list($w, 'Users', 'User', $users);
		self::list($w, 'Stages', 'Stage', $lists['stage'] ?? []);
		$w->endElement();
		return self::close($w);
	}

	/**
	 * Conteúdo de `<guid>/markup.bcf`.
	 *
	 * @param array<string, mixed> $topic apontamento com `files`, `document_references` e `related_topics`
	 * @param list<array<string, mixed>> $comments
	 * @param list<array<string, mixed>> $viewpoints cada um com `file` (nome do `.bcfv`, ou null) e `snapshot_file`
	 * @param callable(string): string $author uid → texto do autor (e-mail quando houver)
	 */
	public static function markup(string $version, array $topic, array $comments, array $viewpoints, callable $author): string {
		$w = self::open();
		$w->startElement('Markup');
		$files = array_values(array_filter(self::rows($topic['files'] ?? null), static fn (array $f): bool => ($f['visible'] ?? false) && is_string($f['filename'] ?? null) && $f['filename'] !== ''));
		if ($files !== []) {
			$w->startElement('Header');
			if ($version === self::V30) {
				$w->startElement('Files');
			}
			foreach ($files as $f) {
				$w->startElement('File');
				if (is_string($f['ifc_project'] ?? null) && preg_match('/^[0-9A-Za-z_$]{22}$/', $f['ifc_project']) === 1) {
					$w->writeAttribute('IfcProject', $f['ifc_project']);
				}
				$w->writeAttribute($version === self::V30 ? 'IsExternal' : 'isExternal', 'false');
				self::optional($w, 'Filename', $f['filename']);
				self::optional($w, 'Date', $f['date'] ?? null);
				$w->endElement();
			}
			if ($version === self::V30) {
				$w->endElement();
			}
			$w->endElement();
		}
		self::topic($w, $version, $topic, $comments, $viewpoints, $author);
		$w->endElement();
		return self::close($w);
	}

	/**
	 * Conteúdo de um `.bcfv`, ou null quando o ponto de vista não tem câmera (a 3.0 a exige).
	 *
	 * @param array<string, mixed> $vp ponto de vista 3D no formato da BCF-API 3.0
	 * @param ?array{0: int, 1: int} $imageSize largura e altura da imagem (dá a proporção da câmera)
	 */
	public static function viewpoint(string $version, array $vp, ?array $imageSize): ?string {
		$camera = $vp['perspective_camera'] ?? $vp['orthogonal_camera'] ?? null;
		if (!is_array($camera)) {
			return null;
		}
		$perspective = isset($vp['perspective_camera']);
		$v30 = $version === self::V30;
		$w = self::open();
		$w->startElement('VisualizationInfo');
		$w->writeAttribute('Guid', self::guid($vp['guid']));
		$components = is_array($vp['components'] ?? null) ? $vp['components'] : null;
		if ($components !== null) {
			self::components($w, $version, $components);
		}
		$aspect = is_numeric($camera['aspect_ratio'] ?? null) && (float)$camera['aspect_ratio'] > 0
			? (float)$camera['aspect_ratio']
			: ($imageSize !== null && $imageSize[1] > 0 ? $imageSize[0] / $imageSize[1] : self::DEFAULT_ASPECT);
		$w->startElement($perspective ? 'PerspectiveCamera' : 'OrthogonalCamera');
		self::point($w, 'CameraViewPoint', $camera['camera_view_point'] ?? []);
		self::point($w, 'CameraDirection', $camera['camera_direction'] ?? []);
		self::point($w, 'CameraUpVector', $camera['camera_up_vector'] ?? []);
		if ($perspective) {
			$fov = (float)($camera['field_of_view'] ?? 60.0);
			$w->writeElement('FieldOfView', self::num($v30 ? $fov : max(45.0, min(60.0, $fov))));
		} else {
			$w->writeElement('ViewToWorldScale', self::num((float)($camera['view_to_world_scale'] ?? 1.0)));
		}
		if ($v30) {
			$w->writeElement('AspectRatio', self::num($aspect));
		}
		$w->endElement();
		$lines = self::rows($vp['lines'] ?? null);
		if ($lines !== []) {
			$w->startElement('Lines');
			foreach ($lines as $l) {
				$w->startElement('Line');
				self::point($w, 'StartPoint', $l['start_point'] ?? []);
				self::point($w, 'EndPoint', $l['end_point'] ?? []);
				$w->endElement();
			}
			$w->endElement();
		}
		$planes = self::rows($vp['clipping_planes'] ?? null);
		if ($planes !== []) {
			$w->startElement('ClippingPlanes');
			foreach ($planes as $p) {
				$w->startElement('ClippingPlane');
				self::point($w, 'Location', $p['location'] ?? []);
				self::point($w, 'Direction', $p['direction'] ?? []);
				$w->endElement();
			}
			$w->endElement();
		}
		$w->endElement();
		return self::close($w);
	}

	/** Converte número para `xs:double` sem notação que o XSD recuse e sem `-0`. */
	public static function num(float $v): string {
		if (!is_finite($v)) {
			return '0';
		}
		$s = rtrim(rtrim(sprintf('%.9F', $v), '0'), '.');
		return ($s === '' || $s === '-0') ? '0' : $s;
	}

	/** Tira caracteres que o XML 1.0 não admite. */
	public static function text(string $s): string {
		return (string)preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x{FFFE}\x{FFFF}]/u', '', $s);
	}

	/** GUID em minúsculas (a 3.0 só aceita minúsculas). */
	public static function guid(mixed $g): string {
		return strtolower((string)$g);
	}

	// ----- partes -----

	/**
	 * @param array<string, mixed> $t
	 * @param list<array<string, mixed>> $comments
	 * @param list<array<string, mixed>> $viewpoints
	 */
	private static function topic(XMLWriter $w, string $version, array $t, array $comments, array $viewpoints, callable $author): void {
		$v30 = $version === self::V30;
		$w->startElement('Topic');
		$w->writeAttribute('Guid', self::guid($t['guid']));
		if ($v30 && is_string($t['server_assigned_id'] ?? null) && $t['server_assigned_id'] !== '') {
			$w->writeAttribute('ServerAssignedId', self::text($t['server_assigned_id']));
		}
		$w->writeAttribute('TopicType', self::text((string)(($t['topic_type'] ?? '') !== '' ? $t['topic_type'] : 'comment')));
		$w->writeAttribute('TopicStatus', self::text((string)(($t['topic_status'] ?? '') !== '' ? $t['topic_status'] : 'open')));
		// o XSD recusa título vazio (e um texto só de controles/brancos vira vazio ao sair)
		$title = trim(self::text((string)$t['title']));
		$w->writeElement('Title', $title === '' ? '(untitled)' : $title);
		self::optional($w, 'Priority', $t['priority'] ?? null);
		if (isset($t['index']) && is_int($t['index'])) {
			$w->writeElement('Index', (string)$t['index']);
		}
		$labels = self::strings($t['labels'] ?? null);
		if ($v30 && $labels !== []) {
			$w->startElement('Labels');
		}
		foreach ($labels as $l) {
			$w->writeElement($v30 ? 'Label' : 'Labels', self::text($l));
		}
		if ($v30 && $labels !== []) {
			$w->endElement();
		}
		$w->writeElement('CreationDate', (string)$t['creation_date']);
		$w->writeElement('CreationAuthor', self::text($author((string)$t['creation_author'])));
		self::optional($w, 'ModifiedDate', $t['modified_date'] ?? null);
		if (is_string($t['modified_author'] ?? null) && $t['modified_author'] !== '') {
			$w->writeElement('ModifiedAuthor', self::text($author($t['modified_author'])));
		}
		self::optional($w, 'DueDate', $t['due_date'] ?? null);
		if (is_string($t['assigned_to'] ?? null) && $t['assigned_to'] !== '') {
			$w->writeElement('AssignedTo', self::text($author($t['assigned_to'])));
		}
		self::optional($w, 'Stage', $t['stage'] ?? null);
		self::optional($w, 'Description', $t['description'] ?? null);
		$refs = array_values(array_filter(self::rows($t['document_references'] ?? null), static fn (array $r): bool => (bool)($r['visible'] ?? false)));
		if ($v30 && $refs !== []) {
			$w->startElement('DocumentReferences');
		}
		foreach ($refs as $r) {
			$w->startElement('DocumentReference');
			$w->writeAttribute('Guid', self::guid($r['guid']));
			if (!$v30) {
				// uma URL fica fora do zip (`true`); `false` faria a ferramenta procurar uma entrada com esse nome
				$w->writeAttribute('isExternal', is_string($r['url'] ?? null) && $r['url'] !== '' ? 'true' : 'false');
			}
			if (is_string($r['url'] ?? null) && $r['url'] !== '') {
				$w->writeElement($v30 ? 'Url' : 'ReferencedDocument', self::text($r['url']));
			}
			self::optional($w, 'Description', $r['description'] ?? null);
			$w->endElement();
		}
		if ($v30 && $refs !== []) {
			$w->endElement();
		}
		$related = self::rows($t['related_topics'] ?? null);
		if ($v30 && $related !== []) {
			$w->startElement('RelatedTopics');
		}
		foreach ($related as $r) {
			$w->startElement('RelatedTopic');
			$w->writeAttribute('Guid', self::guid($r['related_topic_guid']));
			$w->endElement();
		}
		if ($v30 && $related !== []) {
			$w->endElement();
		}
		// 3.0: Comments e Viewpoints são filhos de Topic; 2.1: irmãos de Topic, no fim de Markup
		if ($v30) {
			if ($comments !== []) {
				$w->startElement('Comments');
				foreach ($comments as $c) {
					self::comment($w, $version, $c, $author);
				}
				$w->endElement();
			}
			if ($viewpoints !== []) {
				$w->startElement('Viewpoints');
				foreach ($viewpoints as $vp) {
					self::viewpointEntry($w, $version, $vp);
				}
				$w->endElement();
			}
			$w->endElement();
			return;
		}
		$w->endElement();
		foreach ($comments as $c) {
			self::comment($w, $version, $c, $author);
		}
		foreach ($viewpoints as $vp) {
			self::viewpointEntry($w, $version, $vp);
		}
	}

	/** @param array<string, mixed> $v */
	private static function viewpointEntry(XMLWriter $w, string $version, array $v): void {
		$w->startElement($version === self::V30 ? 'ViewPoint' : 'Viewpoints');
		$w->writeAttribute('Guid', self::guid($v['guid']));
		self::optional($w, 'Viewpoint', $v['file'] ?? null);
		self::optional($w, 'Snapshot', $v['snapshot_file'] ?? null);
		if (isset($v['index']) && is_int($v['index'])) {
			$w->writeElement('Index', (string)$v['index']);
		}
		$w->endElement();
	}

	/** @param array<string, mixed> $c */
	private static function comment(XMLWriter $w, string $version, array $c, callable $author): void {
		$w->startElement('Comment');
		$w->writeAttribute('Guid', self::guid($c['guid']));
		$w->writeElement('Date', (string)$c['date']);
		$w->writeElement('Author', self::text($author((string)$c['author'])));
		$text = trim(self::text((string)($c['comment'] ?? '')));
		if ($version === self::V21 || $text !== '') {
			$w->writeElement('Comment', $text);
		}
		if (is_string($c['viewpoint_guid'] ?? null) && $c['viewpoint_guid'] !== '') {
			$w->startElement('Viewpoint');
			$w->writeAttribute('Guid', self::guid($c['viewpoint_guid']));
			$w->endElement();
		}
		self::optional($w, 'ModifiedDate', $c['modified_date'] ?? null);
		if (is_string($c['modified_author'] ?? null) && $c['modified_author'] !== '') {
			$w->writeElement('ModifiedAuthor', self::text($author($c['modified_author'])));
		}
		$w->endElement();
	}

	/** @param array<string, mixed> $c */
	private static function components(XMLWriter $w, string $version, array $c): void {
		$v30 = $version === self::V30;
		$selection = self::rows($c['selection'] ?? null);
		$visibility = is_array($c['visibility'] ?? null) ? $c['visibility'] : null;
		$coloring = self::rows($c['coloring'] ?? null);
		if ($selection === [] && $visibility === null && $coloring === []) {
			return;
		}
		$w->startElement('Components');
		$hints = $visibility !== null && is_array($visibility['view_setup_hints'] ?? null) ? $visibility['view_setup_hints'] : [];
		if (!$v30 && $hints !== []) {
			self::hints($w, $hints);
		}
		if ($selection !== []) {
			$w->startElement('Selection');
			foreach ($selection as $comp) {
				self::component($w, $comp);
			}
			$w->endElement();
		}
		// 2.1 exige Visibility quando há Components
		if ($visibility !== null || !$v30) {
			$exceptions = self::rows($visibility['exceptions'] ?? null);
			$w->startElement('Visibility');
			$w->writeAttribute('DefaultVisibility', ($visibility['default_visibility'] ?? true) ? 'true' : 'false');
			if ($v30 && $hints !== []) {
				self::hints($w, $hints);
			}
			if ($exceptions !== []) {
				$w->startElement('Exceptions');
				foreach ($exceptions as $comp) {
					self::component($w, $comp);
				}
				$w->endElement();
			}
			$w->endElement();
		}
		$groups = array_values(array_filter($coloring, static fn (array $g): bool => is_string($g['color'] ?? null) && ($g['components'] ?? []) !== []));
		if ($groups !== []) {
			$w->startElement('Coloring');
			foreach ($groups as $g) {
				$w->startElement('Color');
				$w->writeAttribute('Color', strtoupper($g['color']));
				if ($v30) {
					$w->startElement('Components');
				}
				foreach ($g['components'] as $comp) {
					if (is_array($comp)) {
						self::component($w, $comp);
					}
				}
				if ($v30) {
					$w->endElement();
				}
				$w->endElement();
			}
			$w->endElement();
		}
		$w->endElement();
	}

	/** @param array<string, mixed> $hints */
	private static function hints(XMLWriter $w, array $hints): void {
		$w->startElement('ViewSetupHints');
		foreach (['spaces_visible' => 'SpacesVisible', 'space_boundaries_visible' => 'SpaceBoundariesVisible', 'openings_visible' => 'OpeningsVisible'] as $key => $attr) {
			if (isset($hints[$key])) {
				$w->writeAttribute($attr, $hints[$key] ? 'true' : 'false');
			}
		}
		$w->endElement();
	}

	/** @param array<string, mixed> $comp */
	private static function component(XMLWriter $w, array $comp): void {
		$w->startElement('Component');
		$w->writeAttribute('IfcGuid', (string)$comp['ifc_guid']);
		self::optional($w, 'OriginatingSystem', $comp['originating_system'] ?? null);
		self::optional($w, 'AuthoringToolId', $comp['authoring_tool_id'] ?? null);
		$w->endElement();
	}

	/** @param array<string, mixed> $p */
	private static function point(XMLWriter $w, string $name, array $p): void {
		$w->startElement($name);
		foreach (['x' => 'X', 'y' => 'Y', 'z' => 'Z'] as $key => $tag) {
			$w->writeElement($tag, self::num((float)($p[$key] ?? 0)));
		}
		$w->endElement();
	}

	/** @return list<array<string, mixed>> só os itens que são listas associativas */
	private static function rows(mixed $v): array {
		$out = [];
		if (is_array($v)) {
			foreach ($v as $item) {
				if (is_array($item)) {
					$out[] = $item;
				}
			}
		}
		return $out;
	}

	/** @return list<string> só os textos não vazios */
	private static function strings(mixed $v): array {
		$out = [];
		if (is_array($v)) {
			foreach ($v as $item) {
				if (is_string($item) && trim(self::text($item)) !== '') {
					$out[] = trim(self::text($item));
				}
			}
		}
		return $out;
	}

	/** @param list<string> $items */
	private static function list(XMLWriter $w, string $group, string $item, array $items): void {
		$items = array_values(array_unique(array_filter($items, static fn ($i): bool => is_string($i) && $i !== '')));
		if ($items === []) {
			return;
		}
		$w->startElement($group);
		foreach ($items as $i) {
			$w->writeElement($item, self::text($i));
		}
		$w->endElement();
	}

	private static function optional(XMLWriter $w, string $name, mixed $value): void {
		// texto que fica vazio depois de tirar controles e brancos é omitido (o XSD recusa elemento vazio)
		if (is_string($value) && trim(self::text($value)) !== '') {
			$w->writeElement($name, self::text($value));
		}
	}

	private static function open(): XMLWriter {
		$w = new XMLWriter();
		$w->openMemory();
		$w->setIndent(true);
		$w->setIndentString('  ');
		$w->startDocument('1.0', 'UTF-8');
		return $w;
	}

	private static function close(XMLWriter $w): string {
		$w->endDocument();
		return $w->outputMemory();
	}
}
