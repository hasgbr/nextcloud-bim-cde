<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Lista em Markdown os N testes mais lentos de um log junit do PHPUnit.
 * Uso: php dev/tools/junit-slowest.php <junit.xml> [N=15]
 */
$file = $argv[1] ?? '';
$top = (int)($argv[2] ?? 15);
if (!is_file($file)) {
	fwrite(STDERR, "junit não encontrado: $file\n");
	exit(1);
}
$xml = simplexml_load_file($file);
$rows = [];
$total = 0.0;
foreach ($xml->xpath('//testcase') ?: [] as $c) {
	$t = (float)$c['time'];
	$total += $t;
	$rows[] = [$t, ((string)$c['class'] ?: (string)$c['classname']) . '::' . (string)$c['name']];
}
usort($rows, static fn (array $a, array $b): int => $b[0] <=> $a[0]);
printf("### Testes de servidor: %d testes, %.0f s somados\n\n| s | teste |\n|---|---|\n", count($rows), $total);
foreach (array_slice($rows, 0, $top) as [$t, $n]) {
	printf("| %.1f | `%s` |\n", $t, str_replace('OCA\\BimCde\\Tests\\Server\\', '', $n));
}
