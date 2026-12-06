<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Bcf\Import;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use OCA\BimCde\Bcf\Export\BcfZipWriter;
use OCA\BimCde\Exception\ODataException;
use OCA\BimCde\Service\Bcf\ViewpointValidator;

/**
 * Lê um `.bcfzip` (BCF-XML 2.0, 2.1 ou 3.0) e devolve os apontamentos no formato interno (o da
 * BCF-API 3.0 que a API do app já usa). Só interpreta: não grava nada e não conhece usuários.
 *
 * O leitor é **tolerante**: um campo ou ponto de vista malformado vira aviso e é descartado, nunca
 * derruba o resto; só um pacote que não é BCF, é inseguro ou excede os tetos é recusado (ver
 * `BcfPackage`). Os XSD oficiais não são validados em tempo de execução (não podem ser distribuídos
 * com o app); a checagem estrutural é a do próprio código, com aviso para o que falta de obrigatório.
 *
 * As diferenças entre as versões ficam aqui: na 3.0 `Comments`, `Viewpoints` e `Labels` são filhos
 * de `Topic`; na 2.x `Comment` e `Viewpoints` são irmãos de `Topic` e cada rótulo é um `Labels`.
 */
final class BcfReader {
	public const MAX_TOPICS = 5000;
	public const MAX_COMMENTS = 500;
	public const MAX_VIEWPOINTS = 30;
	/** Filhos diretos máximos de `Topic`/`Markup`: acima disso o tópico é recusado (custo do XPath por campo). */
	private const MAX_CHILDREN = 5000;
	/** Nós `Component` olhados por ponto de vista (o validador aceita 20 000; um pouco mais para os descartados). */
	private const MAX_COMPONENT_NODES = 30000;
	private const GUID = '/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/';

	/** @var list<string> */
	private array $warnings = [];
	/** Componentes descartados (sem IFC GUID válido) no ponto de vista em leitura. */
	private int $dropped = 0;
	/** Nós `Component` já olhados no ponto de vista em leitura. */
	private int $componentNodes = 0;
	private bool $componentsCut = false;
	/** @var array<string, array<string, mixed>> pontos de vista já lidos, por entrada (várias referências ao mesmo `.bcfv` não repetem o trabalho) */
	private array $visualizations = [];

	private function __construct(
		private readonly BcfPackage $pkg,
	) {
	}

	/**
	 * @return array{version: string, topics: list<array<string, mixed>>, warnings: list<string>}
	 * @throws BcfImportException
	 */
	public static function read(BcfPackage $pkg): array {
		$reader = new self($pkg);
		$version = $reader->version();
		$topics = $reader->topics($version);
		return ['version' => $version, 'topics' => $topics, 'warnings' => $reader->warnings];
	}

	/** @throws BcfImportException */
	private function version(): string {
		$xml = $this->pkg->readXml($this->pkg->find('bcf.version') ?? '');
		$id = null;
		if ($xml !== null && ($doc = $this->load($xml, 'bcf.version')) !== null) {
			$id = trim((string)$doc->documentElement?->getAttribute('VersionId'));
		}
		if ($id === null || $id === '') {
			$this->warn('bcf.version is missing; assuming BCF 2.1.');
			return '2.1';
		}
		if (preg_match('/^(2\.0|2\.1|3\.0)(\.\d+)?$/', $id, $m) !== 1) {
			throw new BcfImportException(BcfImportException::UNSUPPORTED, 'Unsupported BCF version: ' . mb_substr($id, 0, 20));
		}
		return $m[1];
	}

	/**
	 * @return list<array<string, mixed>>
	 * @throws BcfImportException
	 */
	private function topics(string $version): array {
		$out = [];
		$seen = [];
		foreach ($this->pkg->names() as $name) {
			if (strcasecmp(basename($name), 'markup.bcf') !== 0) {
				continue;
			}
			if (count($out) >= self::MAX_TOPICS) {
				$this->warn('Too many topics; the rest was ignored (limit ' . self::MAX_TOPICS . ').');
				break;
			}
			$dir = dirname($name);
			$dir = $dir === '.' ? '' : $dir . '/';
			$topic = $this->topic($name, $dir, $version);
			if ($topic === null) {
				continue;
			}
			if (isset($seen[$topic['guid']])) {
				$this->warn('Topic ' . $topic['guid'] . ' appears twice in the file; the second one was ignored.');
				continue;
			}
			$seen[$topic['guid']] = true;
			$out[] = $topic;
		}
		if ($out === [] && !$this->hasAnyMarkup()) {
			throw new BcfImportException(BcfImportException::NOT_BCF, 'No markup.bcf in the file');
		}
		return $out;
	}

	private function hasAnyMarkup(): bool {
		foreach ($this->pkg->names() as $name) {
			if (strcasecmp(basename($name), 'markup.bcf') === 0) {
				return true;
			}
		}
		return false;
	}

	/** @return ?array<string, mixed> */
	private function topic(string $markupName, string $dir, string $version): ?array {
		$xml = $this->pkg->readXml($markupName);
		$doc = $xml === null ? null : $this->load($xml, $markupName);
		if ($doc === null) {
			return null;
		}
		$xp = new DOMXPath($doc);
		$t = $this->first($xp, '/*[local-name()="Markup"]/*[local-name()="Topic"]');
		if ($t === null) {
			$this->warn("$markupName has no Topic; ignored.");
			return null;
		}
		if ($t->childNodes->length > self::MAX_CHILDREN || $doc->documentElement === null || $doc->documentElement->childNodes->length > self::MAX_CHILDREN) {
			$this->warn("$markupName has too many elements; ignored.");
			return null;
		}
		$guid = strtolower(trim($t->getAttribute('Guid')));
		if (preg_match(self::GUID, $guid) !== 1) {
			$this->warn("$markupName has an invalid Topic Guid; ignored.");
			return null;
		}
		$title = $this->text($xp, $t, 'Title');
		$titleMissing = $title === null;
		if ($title === null) {
			$this->warn("Topic $guid has no title; \"(untitled)\" was used.");
			$title = '(untitled)';
		}
		$v30 = $version === '3.0';
		$now = time();
		$created = $this->date($this->text($xp, $t, 'CreationDate'));
		if ($created === null) {
			$this->warn("Topic $guid has no valid creation date; the import date was used.");
		}
		$topic = [
			'guid' => $guid,
			'server_assigned_id' => $this->nullIfEmpty($t->getAttribute('ServerAssignedId')),
			'topic_type' => $this->nullIfEmpty($t->getAttribute('TopicType')),
			'topic_status' => $this->nullIfEmpty($t->getAttribute('TopicStatus')),
			'title' => mb_substr($title, 0, 255),
			'title_missing' => $titleMissing,
			'priority' => $this->short($this->text($xp, $t, 'Priority'), 255),
			'index' => $this->int($this->text($xp, $t, 'Index')),
			'labels' => $this->labels($xp, $t),
			'creation_date' => $created ?? $now,
			'creation_author' => $this->short($this->text($xp, $t, 'CreationAuthor'), 255),
			'modified_date' => $this->date($this->text($xp, $t, 'ModifiedDate')),
			'modified_author' => $this->short($this->text($xp, $t, 'ModifiedAuthor'), 255),
			'due_date' => $this->date($this->text($xp, $t, 'DueDate')),
			'assigned_to' => $this->short($this->text($xp, $t, 'AssignedTo'), 255),
			'stage' => $this->short($this->text($xp, $t, 'Stage'), 255),
			'description' => $this->short($this->text($xp, $t, 'Description'), 20000),
			'files' => $this->files($xp, $doc),
			'document_references' => $this->documentReferences($xp, $t, $v30),
			'related' => $this->related($xp, $t),
			'comments' => $this->comments($xp, $doc, $guid),
			'viewpoints' => [],
			'pdf_markups' => $this->pdfMarkups($dir, $guid),
		];
		$topic['viewpoints'] = $this->viewpoints($xp, $doc, $dir, $guid);
		return $topic;
	}

	// ----- campos simples -----

	/** @return list<string> */
	private function labels(DOMXPath $xp, DOMElement $t): array {
		$out = [];
		foreach ($xp->query('./*[local-name()="Labels"]', $t) ?: [] as $node) {
			$inner = $xp->query('./*[local-name()="Label"]', $node);
			if ($inner !== false && $inner->length > 0) {
				foreach ($inner as $l) {
					$out[] = trim($l->textContent);
				}
			} else {
				$out[] = trim($node->textContent);
			}
		}
		$out = array_values(array_unique(array_filter(array_map(static fn (string $l): string => mb_substr($l, 0, 64), $out), static fn (string $l): bool => $l !== '')));
		return array_slice($out, 0, 20);
	}

	/** @return list<array{filename: string, date: ?int, ifc_project: ?string, reference: ?string}> */
	private function files(DOMXPath $xp, DOMDocument $doc): array {
		$out = [];
		foreach ($xp->query('/*[local-name()="Markup"]/*[local-name()="Header"]//*[local-name()="File"]') ?: [] as $f) {
			if (!$f instanceof DOMElement) {
				continue;
			}
			$name = $this->text($xp, $f, 'Filename');
			$ifc = trim($f->getAttribute('IfcProject'));
			$ref = $this->text($xp, $f, 'Reference');
			$out[] = [
				'filename' => $name === null ? '' : mb_substr($name, 0, 255),
				'date' => $this->date($this->text($xp, $f, 'Date')),
				'ifc_project' => preg_match('/^[0-9A-Za-z_$]{22}$/', $ifc) === 1 ? $ifc : null,
				// a referência de uma obra de outro servidor não aponta para nada aqui: guarda só se for texto curto
				'reference' => $ref === null ? null : mb_substr($ref, 0, 1024),
			];
		}
		return array_slice(array_values(array_filter($out, static fn (array $f): bool => $f['filename'] !== '')), 0, 50);
	}

	/** @return list<array{guid: ?string, url: ?string, description: ?string}> */
	private function documentReferences(DOMXPath $xp, DOMElement $t, bool $v30): array {
		$out = [];
		foreach ($xp->query('./*[local-name()="DocumentReferences"]/*[local-name()="DocumentReference"] | ./*[local-name()="DocumentReference"]', $t) ?: [] as $r) {
			if (!$r instanceof DOMElement) {
				continue;
			}
			$guid = strtolower(trim($r->getAttribute('Guid')));
			$url = $this->text($xp, $r, 'Url');
			if ($url === null && !$v30) {
				$url = $this->text($xp, $r, 'ReferencedDocument');
			}
			$out[] = [
				'guid' => preg_match(self::GUID, $guid) === 1 ? $guid : null,
				'url' => $url !== null && preg_match('#^https?://[^\s<>"\']+$#i', $url) === 1 && strlen($url) <= 2000 ? $url : null,
				'description' => ($d = $this->text($xp, $r, 'Description')) === null ? null : mb_substr($d, 0, 1000),
			];
		}
		return array_slice($out, 0, 50);
	}

	/** @return list<string> */
	private function related(DOMXPath $xp, DOMElement $t): array {
		$out = [];
		foreach ($xp->query('./*[local-name()="RelatedTopics"]/*[local-name()="RelatedTopic"] | ./*[local-name()="RelatedTopic"]', $t) ?: [] as $r) {
			if ($r instanceof DOMElement) {
				$g = strtolower(trim($r->getAttribute('Guid')));
				if (preg_match(self::GUID, $g) === 1) {
					$out[$g] = $g;
				}
			}
		}
		return array_slice(array_values($out), 0, 50);
	}

	/** @return list<array<string, mixed>> */
	private function comments(DOMXPath $xp, DOMDocument $doc, string $topicGuid): array {
		$out = [];
		$seenGuids = [];
		$nodes = $xp->query('/*[local-name()="Markup"]/*[local-name()="Comment"] | /*[local-name()="Markup"]/*[local-name()="Topic"]/*[local-name()="Comments"]/*[local-name()="Comment"]');
		foreach ($nodes ?: [] as $c) {
			if (!$c instanceof DOMElement) {
				continue;
			}
			if (count($out) >= self::MAX_COMMENTS) {
				$this->warn("Topic $topicGuid has more than " . self::MAX_COMMENTS . ' comments; the rest was ignored.');
				break;
			}
			$guid = strtolower(trim($c->getAttribute('Guid')));
			if ($guid !== '') {
				if (isset($seenGuids[$guid])) {
					$this->warn("Topic $topicGuid has two comments with the same Guid; the second one got a new identity.");
					$guid = '';
				} else {
					$seenGuids[$guid] = true;
				}
			}
			$vp = $this->first($xp, './*[local-name()="Viewpoint"]', $c);
			$vpGuid = $vp === null ? '' : strtolower(trim($vp->getAttribute('Guid')));
			$date = $this->date($this->text($xp, $c, 'Date'));
			$out[] = [
				'guid' => preg_match(self::GUID, $guid) === 1 ? $guid : null,
				'date' => $date ?? time(),
				'author' => $this->short($this->text($xp, $c, 'Author'), 255),
				'comment' => mb_substr((string)$this->text($xp, $c, 'Comment'), 0, 10000),
				'viewpoint_guid' => preg_match(self::GUID, $vpGuid) === 1 ? $vpGuid : null,
				'modified_date' => $this->date($this->text($xp, $c, 'ModifiedDate')),
				'modified_author' => $this->short($this->text($xp, $c, 'ModifiedAuthor'), 255),
			];
		}
		return $out;
	}

	/**
	 * Pontos de vista do `markup.bcf` e, para cada um, o `.bcfv` lido (já no formato interno) e o
	 * nome da entrada da imagem (lida só na hora de gravar).
	 *
	 * @return list<array<string, mixed>>
	 */
	private function viewpoints(DOMXPath $xp, DOMDocument $doc, string $dir, string $topicGuid): array {
		$out = [];
		$seenGuids = [];
		$nodes = $xp->query('/*[local-name()="Markup"]/*[local-name()="Viewpoints"] | /*[local-name()="Markup"]/*[local-name()="Topic"]/*[local-name()="Viewpoints"]/*[local-name()="ViewPoint"]');
		foreach ($nodes ?: [] as $n) {
			if (!$n instanceof DOMElement) {
				continue;
			}
			if (count($out) >= self::MAX_VIEWPOINTS) {
				$this->warn("Topic $topicGuid has more than " . self::MAX_VIEWPOINTS . ' viewpoints; the rest was ignored.');
				break;
			}
			$guid = strtolower(trim($n->getAttribute('Guid')));
			if (preg_match(self::GUID, $guid) !== 1) {
				$this->warn("A viewpoint of topic $topicGuid has an invalid Guid; ignored.");
				continue;
			}
			if (isset($seenGuids[$guid])) {
				$this->warn("Topic $topicGuid has two viewpoints with the same Guid $guid; the second one was ignored.");
				continue;
			}
			$seenGuids[$guid] = true;
			$file = $this->text($xp, $n, 'Viewpoint');
			$snapshot = $this->text($xp, $n, 'Snapshot');
			$vp = null;
			if ($file !== null) {
				$entry = $this->pkg->find($this->entryPath($dir, $file));
				if ($entry === null) {
					$this->warn("Viewpoint $guid refers to " . mb_substr($file, 0, 80) . ', which is not in the file.');
				} else {
					$vp = $this->visualizations[$entry] ??= $this->readVisualization($entry, $guid);
				}
			}
			$snapshotEntry = null;
			if ($snapshot !== null) {
				$snapshotEntry = $this->pkg->find($this->entryPath($dir, $snapshot));
				if ($snapshotEntry === null) {
					$this->warn("Viewpoint $guid refers to the image " . mb_substr($snapshot, 0, 80) . ', which is not in the file.');
				}
			}
			$out[] = [
				'guid' => $guid,
				'index' => $this->int($this->text($xp, $n, 'Index')),
				'viewpoint' => $vp,
				'snapshot_entry' => $snapshotEntry,
			];
		}
		return $out;
	}

	/** Caminho de uma entrada referida no `markup.bcf` (relativo à pasta do tópico; aceita `./` e `\`). */
	private function entryPath(string $dir, string $ref): string {
		$ref = ltrim(str_replace('\\', '/', $ref), '/');
		while (str_starts_with($ref, './')) {
			$ref = substr($ref, 2);
		}
		return $dir . $ref;
	}

	/** @return array<string, mixed> */
	private function readVisualization(string $entry, string $guid): array {
		$xml = $this->pkg->readXml($entry);
		return $xml === null ? [] : $this->visualization($xml, $entry, $guid);
	}

	/**
	 * Marcações de PDF do arquivo extra do app (`bimcde-pdf-markup.json`); outras ferramentas não o têm.
	 *
	 * @return list<array{viewpoint_guid: string, document: ?string, pdf_markup: array<string, mixed>}>
	 */
	private function pdfMarkups(string $dir, string $topicGuid): array {
		$entry = $this->pkg->find($dir . BcfZipWriter::PDF_MARKUP_FILE);
		if ($entry === null) {
			return [];
		}
		$json = json_decode((string)$this->pkg->read($entry, BcfPackage::MAX_JSON_BYTES), true);
		if (!is_array($json) || ($json['format'] ?? null) !== 'bimcde-pdf-markup' || !is_array($json['markups'] ?? null)) {
			$this->warn("Topic $topicGuid has an unreadable PDF markup file; ignored.");
			return [];
		}
		$out = [];
		foreach ($json['markups'] as $m) {
			if (is_array($m) && is_string($m['viewpoint_guid'] ?? null) && preg_match(self::GUID, strtolower($m['viewpoint_guid'])) === 1 && is_array($m['pdf_markup'] ?? null)) {
				$out[] = ['viewpoint_guid' => strtolower($m['viewpoint_guid']), 'document' => is_string($m['document'] ?? null) ? $m['document'] : null, 'pdf_markup' => $m['pdf_markup']];
			}
		}
		return array_slice($out, 0, self::MAX_VIEWPOINTS);
	}

	// ----- .bcfv -----

	/**
	 * @return array<string, mixed> ponto de vista 3D no formato interno (partes inválidas descartadas com aviso)
	 */
	private function visualization(string $xml, string $name, string $guid): array {
		$doc = $this->load($xml, $name);
		if ($doc === null) {
			return [];
		}
		$xp = new DOMXPath($doc);
		$root = $doc->documentElement;
		if ($root === null || $root->localName !== 'VisualizationInfo') {
			$this->warn("$name is not a VisualizationInfo; ignored.");
			return [];
		}
		$out = [];
		$this->componentNodes = 0;
		$this->componentsCut = false;
		$camera = $this->camera($xp, $root, $name);
		try {
			$out += ViewpointValidator::camera($camera);
		} catch (ODataException $e) {
			$this->warn("Viewpoint $guid: camera ignored (" . $e->getMessage() . ').');
		}
		$lines = [];
		foreach ($xp->query('./*[local-name()="Lines"]/*[local-name()="Line"]', $root) ?: [] as $l) {
			$lines[] = ['start_point' => $this->point($xp, $l, 'StartPoint'), 'end_point' => $this->point($xp, $l, 'EndPoint')];
		}
		if ($lines !== []) {
			try {
				$out['lines'] = ViewpointValidator::lines(array_slice($lines, 0, 5000));
			} catch (ODataException $e) {
				$this->warn("Viewpoint $guid: lines ignored (" . $e->getMessage() . ').');
			}
		}
		$planes = [];
		foreach ($xp->query('./*[local-name()="ClippingPlanes"]/*[local-name()="ClippingPlane"]', $root) ?: [] as $p) {
			$planes[] = ['location' => $this->point($xp, $p, 'Location'), 'direction' => $this->point($xp, $p, 'Direction')];
		}
		if ($planes !== []) {
			try {
				$out['clipping_planes'] = ViewpointValidator::clippingPlanes(array_slice($planes, 0, 100));
			} catch (ODataException $e) {
				$this->warn("Viewpoint $guid: clipping planes ignored (" . $e->getMessage() . ').');
			}
		}
		$components = $this->components($xp, $root, $guid);
		if ($components !== []) {
			try {
				$out['components'] = ViewpointValidator::components($components);
			} catch (ODataException $e) {
				$this->warn("Viewpoint $guid: components ignored (" . $e->getMessage() . ').');
			}
		}
		return $out;
	}

	/** @return array<string, mixed> */
	private function camera(DOMXPath $xp, DOMElement $root, string $name): array {
		foreach (['PerspectiveCamera' => 'perspective_camera', 'OrthogonalCamera' => 'orthogonal_camera'] as $tag => $key) {
			$c = $this->first($xp, './*[local-name()="' . $tag . '"]', $root);
			if ($c === null) {
				continue;
			}
			$cam = [
				'camera_view_point' => $this->point($xp, $c, 'CameraViewPoint'),
				'camera_direction' => $this->point($xp, $c, 'CameraDirection'),
				'camera_up_vector' => $this->point($xp, $c, 'CameraUpVector'),
			];
			if ($key === 'perspective_camera') {
				$cam['field_of_view'] = $this->number($this->text($xp, $c, 'FieldOfView'));
			} else {
				$cam['view_to_world_scale'] = $this->number($this->text($xp, $c, 'ViewToWorldScale'));
			}
			return [$key => $cam];
		}
		return [];
	}

	/** @return array<string, mixed> */
	private function components(DOMXPath $xp, DOMElement $root, string $guid): array {
		$c = $this->first($xp, './*[local-name()="Components"]', $root);
		if ($c === null) {
			return [];
		}
		$before = $this->dropped;
		$out = [];
		// BCF 2.0: lista plana de `Component` com os atributos Selected, Visible e Color
		$flat = $xp->query('./*[local-name()="Component"]', $c) ?: [];
		if ($flat->length > 0) {
			$selected = [];
			$hidden = [];
			$colored = [];
			foreach ($flat as $comp) {
				if (!$comp instanceof DOMElement) {
					continue;
				}
				$item = $this->componentItem($xp, $comp);
				if ($item === null) {
					continue;
				}
				if ($this->bool($comp->getAttribute('Selected'))) {
					$selected[] = $item;
				}
				if (strtolower(trim($comp->getAttribute('Visible'))) === 'false') {
					$hidden[] = $item;
				}
				$color = strtoupper(trim($comp->getAttribute('Color')));
				if (preg_match('/^[0-9A-F]{6}([0-9A-F]{2})?$/', $color) === 1) {
					$colored[$color][] = $item;
				}
			}
			if ($selected !== []) {
				$out['selection'] = $selected;
			}
			if ($hidden !== []) {
				$out['visibility'] = ['default_visibility' => true, 'exceptions' => $hidden, 'view_setup_hints' => []];
			}
			foreach ($colored as $color => $members) {
				$out['coloring'][] = ['color' => (string)$color, 'components' => $members];
			}
		}
		$selection = $this->first($xp, './*[local-name()="Selection"]', $c);
		if ($selection !== null) {
			$out['selection'] = $this->componentList($xp, $selection, './*[local-name()="Component"]');
		}
		$visibility = $this->first($xp, './*[local-name()="Visibility"]', $c);
		if ($visibility !== null) {
			$hints = [];
			$hintNode = $this->first($xp, './*[local-name()="ViewSetupHints"]', $visibility) ?? $this->first($xp, './*[local-name()="ViewSetupHints"]', $c);
			foreach (['SpacesVisible' => 'spaces_visible', 'SpaceBoundariesVisible' => 'space_boundaries_visible', 'OpeningsVisible' => 'openings_visible'] as $attr => $key) {
				if ($hintNode !== null && $hintNode->hasAttribute($attr)) {
					$hints[$key] = $this->bool($hintNode->getAttribute($attr));
				}
			}
			$out['visibility'] = [
				// o XSD define "falso" como padrão do atributo ausente
				'default_visibility' => $this->bool($visibility->getAttribute('DefaultVisibility')),
				'exceptions' => $this->componentList($xp, $this->first($xp, './*[local-name()="Exceptions"]', $visibility), './*[local-name()="Component"]'),
				'view_setup_hints' => $hints,
			];
		}
		$coloring = $this->first($xp, './*[local-name()="Coloring"]', $c);
		if ($coloring !== null) {
			$groups = [];
			foreach ($xp->query('./*[local-name()="Color"]', $coloring) ?: [] as $col) {
				if (!$col instanceof DOMElement) {
					continue;
				}
				$color = strtoupper(trim($col->getAttribute('Color')));
				$members = array_merge(
					$this->componentList($xp, $col, './*[local-name()="Component"]'),
					$this->componentList($xp, $this->first($xp, './*[local-name()="Components"]', $col), './*[local-name()="Component"]'),
				);
				if (preg_match('/^[0-9A-F]{6}([0-9A-F]{2})?$/', $color) === 1 && $members !== []) {
					$groups[] = ['color' => $color, 'components' => $members];
				}
			}
			$out['coloring'] = $groups;
		}
		if ($this->dropped > $before) {
			$this->warn("Viewpoint $guid: " . ($this->dropped - $before) . ' component(s) without a valid IFC GUID were ignored.');
		}
		if ($this->componentsCut) {
			$this->warn("Viewpoint $guid has too many components; the rest was ignored.");
		}
		return $out;
	}

	/** @return ?array<string, string> componente no formato interno, ou null se o IFC GUID é inválido (contado em `$dropped`) */
	private function componentItem(DOMXPath $xp, DOMElement $comp): ?array {
		if (++$this->componentNodes > self::MAX_COMPONENT_NODES) {
			$this->componentsCut = true;
			return null;
		}
		$ifc = trim($comp->getAttribute('IfcGuid'));
		if (preg_match('/^[0-9A-Za-z_$]{22}$/', $ifc) !== 1) {
			$this->dropped++;
			return null;
		}
		$item = ['ifc_guid' => $ifc];
		foreach (['OriginatingSystem' => 'originating_system', 'AuthoringToolId' => 'authoring_tool_id'] as $tag => $key) {
			$v = $this->text($xp, $comp, $tag);
			if ($v !== null) {
				$item[$key] = mb_substr($v, 0, 255);
			}
		}
		return $item;
	}

	/** @return list<array<string, string>> */
	private function componentList(DOMXPath $xp, ?DOMNode $parent, string $path): array {
		$out = [];
		foreach ($parent === null ? [] : ($xp->query($path, $parent) ?: []) as $comp) {
			$item = $comp instanceof DOMElement ? $this->componentItem($xp, $comp) : null;
			if ($item !== null) {
				$out[] = $item;
			}
		}
		return $out;
	}

	// ----- utilidades -----

	/** @return array{x: ?float, y: ?float, z: ?float} */
	private function point(DOMXPath $xp, DOMNode $parent, string $name): array {
		$p = $this->first($xp, './*[local-name()="' . $name . '"]', $parent);
		return [
			'x' => $p === null ? null : $this->number($this->text($xp, $p, 'X')),
			'y' => $p === null ? null : $this->number($this->text($xp, $p, 'Y')),
			'z' => $p === null ? null : $this->number($this->text($xp, $p, 'Z')),
		];
	}

	private function load(string $xml, string $name): ?DOMDocument {
		$doc = new DOMDocument();
		$previous = libxml_use_internal_errors(true);
		$ok = $doc->loadXML($xml, LIBXML_NONET | LIBXML_NOBLANKS);
		libxml_clear_errors();
		libxml_use_internal_errors($previous);
		if (!$ok || $doc->documentElement === null) {
			$this->warn("$name is not well-formed XML; ignored.");
			return null;
		}
		// vale para qualquer codificação, ao contrário da busca de bytes feita em `BcfPackage::readXml`
		if ($doc->doctype !== null) {
			throw new BcfImportException(BcfImportException::UNSAFE, 'XML with DOCTYPE or entities is not accepted: ' . $name);
		}
		return $doc;
	}

	private function first(DOMXPath $xp, string $path, ?DOMNode $context = null): ?DOMElement {
		$nodes = $context === null ? $xp->query($path) : $xp->query($path, $context);
		$n = $nodes === false ? null : $nodes->item(0);
		return $n instanceof DOMElement ? $n : null;
	}

	private function text(DOMXPath $xp, DOMNode $parent, string $name): ?string {
		$n = $this->first($xp, './*[local-name()="' . $name . '"]', $parent);
		if ($n === null) {
			return null;
		}
		$v = trim($n->textContent);
		return $v === '' ? null : $v;
	}

	private function short(?string $v, int $max): ?string {
		return $v === null ? null : mb_substr($v, 0, $max);
	}

	private function nullIfEmpty(string $v): ?string {
		$v = trim($v);
		return $v === '' ? null : $v;
	}

	private function int(?string $v): ?int {
		return $v !== null && preg_match('/^-?\d{1,9}$/', $v) === 1 ? (int)$v : null;
	}

	private function number(?string $v): ?float {
		return $v !== null && is_numeric($v) && is_finite((float)$v) ? (float)$v : null;
	}

	private function bool(string $v): bool {
		return in_array(strtolower(trim($v)), ['true', '1'], true);
	}

	/** `xs:dateTime` (com ou sem fuso; sem fuso vale UTC) → timestamp. */
	private function date(?string $v): ?int {
		if ($v === null) {
			return null;
		}
		// só ISO 8601 (a `new DateTimeImmutable` também aceitaria "now" ou "next monday")
		if (preg_match('/^\d{4}-\d{2}-\d{2}(?:[T ]\d{2}:\d{2}(?::\d{2}(?:[.,]\d+)?)?)?\s*(?:Z|[+-]\d{2}(?::?\d{2})?)?$/i', $v) !== 1) {
			return null;
		}
		try {
			$d = new \DateTimeImmutable($v, new \DateTimeZone('UTC'));
		} catch (\Exception) {
			return null;
		}
		$ts = $d->getTimestamp();
		return $ts > 0 && $ts < 4102444800 ? $ts : null;
	}

	private function warn(string $message): void {
		if (count($this->warnings) < 200) {
			$this->warnings[] = $message;
		}
	}
}
