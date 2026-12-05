<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Exception;

/** Caminho com `..` ou byte nulo: rejeitado antes de qualquer decisão de permissão. */
class PathTraversalException extends \InvalidArgumentException {
}
