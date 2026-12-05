<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Bootstrap da suíte "server": carrega o Nextcloud de verdade (instância de dev ou do CI) para
 * testar mappers e serviços contra o banco e as APIs reais. Roda como o usuário do servidor
 * web (www-data), via dev/tools/test-server.sh.
 *
 * O autoloader do Nextcloud é registrado com prepend, então as classes OCP reais têm prioridade
 * sobre os stubs de nextcloud/ocp (autoload-dev do composer).
 */

$ncRoot = getenv('NC_ROOT') ?: '/var/www/nextcloud';
require_once $ncRoot . '/lib/base.php';

$appManager = \OCP\Server::get(\OCP\App\IAppManager::class);
if (!$appManager->isEnabledForAnyone('bimcde')) {
	fwrite(STDERR, "O app bimcde não está ativo nesta instância (dev/occ app:enable bimcde)\n");
	exit(1);
}
$appManager->loadApp('bimcde');
