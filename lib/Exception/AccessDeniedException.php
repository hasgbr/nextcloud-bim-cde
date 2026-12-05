<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Exception;

/**
 * O usuário não participa da obra ou não tem o papel exigido. Os controllers convertem em 403
 * (ou 404, quando não se deve revelar que a obra existe).
 */
class AccessDeniedException extends \Exception {
}
