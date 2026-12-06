<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Workflow;

use OCA\BimCde\Model\ContainerState;
use OCA\BimCde\Model\RevisionState;
use OCP\IL10N;

/**
 * Exibição localizada de estado e revisão (ABNT PR 1015 §6.3): a mesma linha do banco aparece como `C02.04`
 * em pt_BR e `S02.04` em inglês. A letra é uma string traduzível por estado (`state-letter:<estado>`); sem
 * tradução cai na letra em inglês, então um idioma novo funciona antes de ser traduzido.
 *
 * Regras do código: estado "em andamento" sem revisão nem versão mostra só a letra; com versão mostra a
 * letra da revisão compartilhada **seguinte** (a que o trabalho vai virar) + `.NN`; compartilhado e
 * publicado mostram a letra e o número da revisão; arquivado mostra `A` + a revisão em que foi arquivado.
 */
final class StateFormatter {
	/** Letras em inglês: também o que vale quando o idioma não traduz. */
	private const FALLBACK = [
		'wip' => 'W',
		'shared' => 'S',
		'published' => 'P',
		'archived' => 'A',
	];

	/** O mesmo texto também fica no `.pot` por estas chamadas literais (a extração exige literais). */
	public function letter(ContainerState $state, IL10N $l): string {
		$key = match ($state) {
			ContainerState::Wip => $l->t('state-letter:wip'),
			ContainerState::Shared => $l->t('state-letter:shared'),
			ContainerState::Published => $l->t('state-letter:published'),
			ContainerState::Archived => $l->t('state-letter:archived'),
		};
		// sem tradução o Nextcloud devolve a própria chave
		return str_starts_with($key, 'state-letter:') ? self::FALLBACK[$state->value] : $key;
	}

	/** Nome do estado no idioma de quem lê. */
	public function name(ContainerState $state, IL10N $l): string {
		return match ($state) {
			ContainerState::Wip => $l->t('Work in progress'),
			ContainerState::Shared => $l->t('Shared'),
			ContainerState::Published => $l->t('Published'),
			ContainerState::Archived => $l->t('Archived'),
		};
	}

	/** Código exibido: letra + revisão com 2 dígitos [+ `.` + versão com 2 dígitos]. */
	public function code(RevisionState $s, IL10N $l): string {
		switch ($s->state) {
			case ContainerState::Wip:
				if ($s->wipVersion === 0) {
					return $this->letter(ContainerState::Wip, $l);
				}
				return $this->letter(ContainerState::Shared, $l) . self::two($s->sharedRev + 1) . '.' . self::two($s->wipVersion);
			case ContainerState::Shared:
				return $this->letter(ContainerState::Shared, $l) . self::two($s->sharedRev);
			case ContainerState::Published:
				return $this->letter(ContainerState::Published, $l) . self::two($s->publishedRev);
			case ContainerState::Archived:
				return $this->letter(ContainerState::Archived, $l) . self::two($s->archivedRev);
		}
	}

	/** "C02 — Compartilhado": o código e o nome, para telas e documentos. */
	public function label(RevisionState $s, IL10N $l): string {
		return $this->code($s, $l) . ' — ' . $this->name($s->state, $l);
	}

	private static function two(int $n): string {
		return str_pad((string)$n, 2, '0', STR_PAD_LEFT);
	}
}
