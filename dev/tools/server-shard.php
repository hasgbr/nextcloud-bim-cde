<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Divide a suíte "server" em N partes de tamanho parecido e grava uma configuração do PHPUnit só
 * com os arquivos da parte pedida (o CI roda uma parte por job, em paralelo).
 *
 * Uso: php dev/tools/server-shard.php <parte> <total> [saída.xml]   (parte de 1 a total)
 * Pesos: php dev/tools/server-shard.php --update <junit.xml> [<junit.xml>...]
 * Imprime o caminho da configuração gerada. Peso de cada arquivo = tempo medido (ver abaixo); distribuição gulosa (maior primeiro, na parte mais leve), determinística: o mesmo
 * conjunto de arquivos sempre dá as mesmas partes. Com `--plan`, imprime o plano de todas as partes.
 */
if (($argv[1] ?? '') === '--update') {
	// php dev/tools/server-shard.php --update <junit.xml>...: regrava os pesos com os tempos medidos
	$sum = [];
	foreach (array_slice($argv, 2) as $junit) {
		$xml = simplexml_load_file($junit);
		if ($xml === false) {
			fwrite(STDERR, "junit ilegível: $junit\n");
			exit(2);
		}
		foreach ($xml->xpath('//testcase') ?: [] as $c) {
			$cls = (string)($c['class'] ?: $c['classname']);
			$k = substr($cls, (int)strrpos($cls, '\\') + (str_contains($cls, '\\') ? 1 : 0));
			$sum[$k] = ($sum[$k] ?? 0) + (float)$c['time'];
		}
	}
	ksort($sum);
	file_put_contents(__DIR__ . '/server-shard-weights.json', json_encode(array_map(static fn (float $v): float => round($v, 1), $sum), JSON_PRETTY_PRINT) . "\n");
	echo count($sum), " classes\n";
	exit(0);
}
$args = array_values(array_filter($argv, static fn (string $a): bool => $a !== '--plan'));
$plan = in_array('--plan', $argv, true);
$part = (int)($args[1] ?? 0);
$total = (int)($args[2] ?? 0);
if ($total < 1 || ($part < 1 && !$plan) || $part > $total) {
	fwrite(STDERR, "Uso: php dev/tools/server-shard.php <parte> <total> [saída.xml] [--plan]\n");
	exit(2);
}
$root = dirname(__DIR__, 2);
$files = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/tests/Server', FilesystemIterator::SKIP_DOTS)) as $f) {
	if (str_ends_with($f->getFilename(), 'Test.php')) {
		$files[] = substr($f->getPathname(), strlen($root . '/tests/'));
	}
}
sort($files);
// Pesos: tempo medido por arquivo (dev/tools/server-shard-weights.json, gerado com --update a
// partir de um log junit); arquivo novo, sem medida: nº de testes x 1,6 s (média da suíte).
$weightsFile = __DIR__ . '/server-shard-weights.json';
$measured = is_file($weightsFile) ? (json_decode((string)file_get_contents($weightsFile), true) ?: []) : [];
$weights = [];
foreach ($files as $rel) {
	$base = basename($rel, '.php');
	if (isset($measured[$base])) {
		$weights[$rel] = (float)$measured[$base];
		continue;
	}
	$src = (string)file_get_contents($root . '/tests/' . $rel);
	$weights[$rel] = max(1, preg_match_all('/function\s+test[A-Za-z0-9_]*\s*\(/', $src)) * 1.6;
}
arsort($weights, SORT_NUMERIC); // empate: ordem alfabética já vem do sort()
$bins = array_fill(1, $total, ['w' => 0, 'files' => []]);
foreach ($weights as $rel => $w) {
	$lightest = 1;
	foreach ($bins as $i => $b) {
		if ($b['w'] < $bins[$lightest]['w']) {
			$lightest = $i;
		}
	}
	$bins[$lightest]['w'] += $w;
	$bins[$lightest]['files'][] = $rel;
}
if ($plan) {
	foreach ($bins as $i => $b) {
		printf("parte %d/%d: peso %d, %d arquivos\n", $i, $total, $b['w'], count($b['files']));
		foreach ($b['files'] as $rel) {
			echo "  $rel\n";
		}
	}
	exit(0);
}
$dom = new DOMDocument();
$dom->load($root . '/tests/phpunit.server.xml');
$suite = $dom->getElementsByTagName('testsuite')->item(0);
while ($suite->firstChild) {
	$suite->removeChild($suite->firstChild);
}
$mine = $bins[$part]['files'];
sort($mine);
foreach ($mine as $rel) {
	$suite->appendChild($dom->createElement('file', $rel));
}
$out = $args[3] ?? $root . '/tests/.phpunit.server.shard.xml';
$dom->save($out);
echo $out, "\n";
