<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Workflow;

/**
 * Uma execução da aceitação de pacote descobriu, ao renovar a reserva, que outra ficou com o pacote:
 * ela para sem gravar nada (a outra execução termina o trabalho).
 */
final class LeaseLostException extends \RuntimeException {
}
