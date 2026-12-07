<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Audit;

use DateTimeImmutable;
use DateTimeZone;
use OCA\BimCde\Db\AuditEntry;
use OCA\BimCde\Db\AuditEntryMapper;
use OCA\BimCde\Db\Project;
use OCA\BimCde\Exception\ProjectException;
use OCP\IL10N;

/**
 * Exportação assinada da trilha de auditoria de uma obra (etapa 5.10) e a conferência dela depois.
 *
 * O arquivo é um JSON com a cadeia inteira da obra (`seq`, `prev_hash`, `entry_hash` e o conteúdo de cada registro),
 * a ponta da cadeia e um **selo** HMAC dessa ponta com o contexto da exportação. Guardada **fora do servidor**, ela
 * ancora o fim da cadeia: quem apagar registros do fim depois, ou refizer a cadeia, não consegue igualar a cópia.
 * A conferência (`verifyDocument`) usa o segredo da instância, então só vale na instância que gerou o arquivo (ou
 * numa restauração dela com o mesmo `config.php`).
 */
class AuditExport {
	public const FORMAT = 'bimcde-audit-trail';
	public const FORMAT_VERSION = 1;
	/** Máximo de registros por exportação; acima disso use `occ bimcde:audit:export`. */
	public const MAX_ENTRIES = 50000;

	public function __construct(
		private readonly AuditEntryMapper $mapper,
		private readonly AuditHasher $hasher,
		private readonly AuditChainVerifier $verifier,
		private readonly IL10N $l,
	) {
	}

	/**
	 * Monta o documento da exportação. Recusa se a cadeia da obra já está quebrada: assinar uma trilha adulterada
	 * a faria parecer íntegra.
	 *
	 * @param int $max limite de registros (0 = sem limite, para o occ)
	 * @return array<string, mixed>
	 * @throws ProjectException CONFLICT (cadeia quebrada) ou TOO_LARGE
	 */
	public function build(Project $project, string $generatedBy, int $generatedAt, int $max = self::MAX_ENTRIES): array {
		$check = $this->verifier->verify($project->getId());
		if (!$check['ok']) {
			throw new ProjectException($this->l->t('The audit trail of this project failed the integrity check; it was not exported. Run "occ bimcde:audit:verify" for details.'), ProjectException::CONFLICT);
		}
		// só o que a conferência acabou de ver: registros gravados entre a conferência e a leitura ficam para a próxima
		$upTo = (int)($check['chains'][0]['head']['seq'] ?? 0);
		$entries = [];
		$after = 0;
		while (true) {
			$batch = $this->mapper->chainBatch($project->getId(), $after, AuditChainVerifier::BATCH);
			if ($batch === []) {
				break;
			}
			foreach ($batch as $e) {
				$after = (int)$e->getSeq();
				if ($after > $upTo) {
					break 2;
				}
				if ($max > 0 && count($entries) >= $max) {
					throw new ProjectException($this->l->t('The audit trail is too large to export here (%d records at most). Use "occ bimcde:audit:export".', [$max]), ProjectException::TOO_LARGE);
				}
				$entries[] = $this->row($e);
			}
		}
		$last = $entries === [] ? null : $entries[count($entries) - 1];
		$head = ['seq' => $last['seq'] ?? 0, 'hash' => $last['entry_hash'] ?? null];
		$context = [
			'format' => self::FORMAT,
			'version' => self::FORMAT_VERSION,
			'project' => $project->getCode(),
			'chain' => $project->getId(),
			'count' => count($entries),
			'head' => $head,
			'generated_at' => $this->iso($generatedAt),
			'generated_by' => $generatedBy,
		];
		return $context + ['seal' => $this->hasher->sealExport($context), 'entries' => $entries];
	}

	/**
	 * Confere um arquivo exportado: forma, cadeia dentro do arquivo, selo da ponta e, se pedido, se o banco ainda
	 * tem os mesmos registros (e pelo menos até a mesma ponta).
	 *
	 * @param array<array-key, mixed> $doc o JSON já decodificado
	 * @return array{ok: bool, problems: list<string>, project: string, count: int, head: array{seq: int, hash: ?string}}
	 */
	public function verifyDocument(array $doc, bool $againstDatabase = true): array {
		$problems = [];
		$entries = is_array($doc['entries'] ?? null) ? $doc['entries'] : [];
		$project = is_string($doc['project'] ?? null) ? $doc['project'] : '';
		$chain = is_int($doc['chain'] ?? null) ? $doc['chain'] : -1;
		if (($doc['format'] ?? null) !== self::FORMAT || ($doc['version'] ?? null) !== self::FORMAT_VERSION || $chain < 0) {
			return ['ok' => false, 'problems' => ['format'], 'project' => $project, 'count' => 0, 'head' => ['seq' => 0, 'hash' => null]];
		}
		$prev = null;
		$expected = 1;
		$lastHash = null;
		foreach ($entries as $row) {
			if (!is_array($row) || !is_int($row['seq'] ?? null) || !is_string($row['entry_hash'] ?? null) || !is_string($row['action'] ?? null) || !is_int($row['created_at'] ?? null)) {
				$problems[] = 'entry_format';
				break;
			}
			if ($row['seq'] !== $expected) {
				$problems[] = 'gap@' . $row['seq'];
			}
			$expected = $row['seq'] + 1;
			if (($row['prev_hash'] ?? null) !== $prev) {
				$problems[] = 'prev_mismatch@' . $row['seq'];
			}
			$data = $row['data'] ?? null;
			$mac = $this->hasher->seal($row['prev_hash'] ?? null, $chain, $row['seq'], $row['project_id'] ?? null, $row['actor'] ?? null, $row['action'], $row['object_type'] ?? null, $row['object_id'] ?? null, is_array($data) ? $data : null, $row['created_at']);
			if (!$this->hasher->equals($mac, $row['entry_hash'])) {
				$problems[] = 'hash_mismatch@' . $row['seq'];
			}
			if (array_key_exists('time', $row) && $row['time'] !== $this->iso($row['created_at'])) {
				// o campo legível `time` não entra no selo: tem de ser o mesmo instante de `created_at`
				$problems[] = 'hash_mismatch@' . $row['seq'];
			}
			$prev = $row['entry_hash'];
			$lastHash = $row['entry_hash'];
			if (count($problems) >= AuditChainVerifier::MAX_PROBLEMS) {
				break;
			}
		}
		$count = count($entries);
		$head = ['seq' => $count, 'hash' => $lastHash];
		if (($doc['count'] ?? null) !== $count || ($doc['head']['seq'] ?? null) !== $head['seq'] || ($doc['head']['hash'] ?? null) !== $head['hash']) {
			$problems[] = 'head';
		}
		$context = array_diff_key($doc, ['seal' => 1, 'entries' => 1]);
		if (!is_string($doc['seal'] ?? null) || !$this->hasher->equals($this->hasher->sealExport($context), $doc['seal'])) {
			$problems[] = 'seal';
		}
		if ($againstDatabase && $problems === []) {
			$problems = array_merge($problems, $this->compareWithDatabase($chain, $entries));
			// os selos do arquivo existem no banco, mas o banco em si também tem de estar íntegro
			if ($problems === [] && !$this->verifier->verify($chain)['ok']) {
				$problems[] = 'database_chain';
			}
		}
		return ['ok' => $problems === [], 'problems' => $problems, 'project' => $project, 'count' => $count, 'head' => $head];
	}

	/**
	 * O banco tem os mesmos registros do arquivo? Cada selo do arquivo tem de existir igual no banco, e a cadeia
	 * do banco não pode ser mais curta que a do arquivo (registros do fim apagados). Compara em lotes.
	 *
	 * @param array<array-key, mixed> $entries
	 * @return list<string>
	 */
	private function compareWithDatabase(int $chain, array $entries): array {
		$problems = [];
		$i = 0;
		$after = 0;
		$n = count($entries);
		while ($i < $n) {
			$batch = $this->mapper->chainBatch($chain, $after, AuditChainVerifier::BATCH);
			if ($batch === []) {
				$problems[] = 'database_shorter@' . ($after + 1);
				break;
			}
			foreach ($batch as $e) {
				$after = (int)$e->getSeq();
				if ($i >= $n) {
					break 2;
				}
				if ($e->getEntryHash() !== $entries[$i]['entry_hash'] || $e->getSeq() !== $entries[$i]['seq']) {
					$problems[] = 'database_differs@' . $entries[$i]['seq'];
					return $problems;
				}
				$i++;
			}
		}
		return $problems;
	}

	/** @return array<string, mixed> */
	private function row(AuditEntry $e): array {
		return [
			'seq' => (int)$e->getSeq(),
			'prev_hash' => $e->getPrevHash(),
			'entry_hash' => $e->getEntryHash(),
			'project_id' => $e->getProjectId(),
			'actor' => $e->getActorUid(),
			'action' => $e->getAction(),
			'object_type' => $e->getObjectType(),
			'object_id' => $e->getObjectId(),
			'data' => $e->getData(),
			'created_at' => $e->getCreatedAt(),
			'time' => $this->iso($e->getCreatedAt()),
		];
	}

	private function iso(int $ts): string {
		return (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
	}
}
