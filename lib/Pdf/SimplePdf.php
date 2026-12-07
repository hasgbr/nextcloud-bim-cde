<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Pdf;

/**
 * Gerador mínimo de PDF para relatórios de texto (o transmittal do pacote de entrega, etapa 5.5).
 *
 * Por que não uma biblioteca (ADR-006): as opções (tcpdf, mpdf, dompdf) somam dezenas de MB e exigem
 * levar `vendor/` no pacote; aqui só preciso de texto em colunas. Usa as fontes padrão do PDF
 * (Courier e Courier-Bold, não embutidas) com codificação WinAnsi, que cobre português e inglês. Courier
 * tem largura fixa (0,6 em), então a quebra de linhas e as colunas são exatas, sem tabela de métricas, e
 * os hashes SHA-256 ficam alinhados.
 *
 * O resultado é determinístico (sem data de criação nem identificador aleatório): o mesmo conteúdo gera o
 * mesmo arquivo. Não faz imagens, links nem texto fora do WinAnsi (o que não cabe vira `?`).
 */
final class SimplePdf {
	private const PAGE_W = 595.28;
	private const PAGE_H = 841.89;
	private const MARGIN = 48.0;
	/** Largura de um caractere Courier, em fração do corpo. */
	private const CHAR_W = 0.6;

	/** @var list<string> conteúdo de cada página */
	private array $pages = [];
	private string $stream = '';
	private float $y = 0.0;
	private bool $open = false;
	private bool $lossy = false;

	public function __construct(
		private readonly string $title,
		private readonly string $footer = '',
	) {
	}

	/** Algum caractere não existia no alfabeto do PDF e saiu como `?` (por exemplo, cirílico ou grego). */
	public function hadReplacements(): bool {
		return $this->lossy;
	}

	/** Quantos caracteres cabem numa linha no corpo dado. */
	public function columns(float $size = 9.0): int {
		return (int)floor((self::PAGE_W - 2 * self::MARGIN) / (self::CHAR_W * $size));
	}

	/** Texto corrido, quebrado na largura da página. */
	public function text(string $s, float $size = 9.0, bool $bold = false): void {
		foreach ($this->wrap($s, $this->columns($size)) as $line) {
			$this->line($line, $size, $bold);
		}
	}

	/** Título de seção. */
	public function heading(string $s, float $size = 12.0): void {
		$this->gap(6.0);
		$this->text($s, $size, true);
		$this->gap(2.0);
	}

	/** Espaço vertical, em pontos. */
	public function gap(float $pts): void {
		$this->ensurePage();
		$this->y -= $pts;
	}

	/** Linha horizontal. */
	public function rule(): void {
		$this->ensurePage(8.0);
		$this->stream .= sprintf("0.5 w %.2F %.2F m %.2F %.2F l S\n", self::MARGIN, $this->y + 2, self::PAGE_W - self::MARGIN, $this->y + 2);
		$this->y -= 6.0;
	}

	/**
	 * Uma linha de tabela: cada célula é quebrada na sua largura (em caracteres) e as linhas resultantes
	 * saem alinhadas.
	 *
	 * @param list<string> $cells
	 * @param list<int> $widths largura de cada coluna em caracteres (as colunas se separam por dois espaços)
	 */
	public function row(array $cells, array $widths, float $size = 8.0, bool $bold = false): void {
		if (array_sum($widths) + 2 * (count($widths) - 1) > $this->columns($size)) {
			throw new \LogicException('The table is wider than the page');
		}
		$wrapped = [];
		$height = 1;
		foreach ($widths as $i => $w) {
			$wrapped[$i] = $this->wrap($cells[$i] ?? '', $w);
			$height = max($height, count($wrapped[$i]));
		}
		for ($n = 0; $n < $height; $n++) {
			$parts = [];
			foreach ($widths as $i => $w) {
				$cell = $wrapped[$i][$n] ?? '';
				// conta caracteres, não bytes: acentos não deslocam as colunas seguintes
				$parts[] = $cell . str_repeat(' ', max(0, $w - mb_strlen($cell)));
			}
			$this->line(rtrim(implode('  ', $parts)), $size, $bold);
		}
	}

	/** Monta o arquivo. */
	public function output(): string {
		$this->closePage();
		if ($this->pages === []) {
			$this->pages[] = '';
		}
		$total = count($this->pages);
		$objects = [];
		$objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
		$kids = [];
		for ($i = 0; $i < $total; $i++) {
			$kids[] = (5 + 2 * $i) . ' 0 R';
		}
		$objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . $total . ' >>';
		$objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Courier /Encoding /WinAnsiEncoding >>';
		$objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Courier-Bold /Encoding /WinAnsiEncoding >>';
		foreach ($this->pages as $i => $content) {
			$content .= $this->footerStream($i + 1, $total);
			$objects[5 + 2 * $i] = sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents %d 0 R >>', self::PAGE_W, self::PAGE_H, 6 + 2 * $i);
			$objects[6 + 2 * $i] = '<< /Length ' . strlen($content) . " >>\nstream\n" . $content . "\nendstream";
		}
		$info = 5 + 2 * $total;
		// texto do dicionário de informação: UTF-16BE com BOM, que cobre qualquer título
		$objects[$info] = '<< /Title <FEFF' . strtoupper(bin2hex((string)mb_convert_encoding($this->normalize($this->title), 'UTF-16BE', 'UTF-8'))) . '> /Producer (nextcloud-bim-cde) >>';

		$out = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
		$offsets = [];
		foreach ($objects as $n => $body) {
			$offsets[$n] = strlen($out);
			$out .= $n . " 0 obj\n" . $body . "\nendobj\n";
		}
		$xref = strlen($out);
		$out .= 'xref
0 ' . ($info + 1) . "\n0000000000 65535 f \n";
		for ($n = 1; $n <= $info; $n++) {
			$out .= sprintf("%010d 00000 n \n", $offsets[$n]);
		}
		$out .= 'trailer
<< /Size ' . ($info + 1) . ' /Root 1 0 R /Info ' . $info . " 0 R >>\nstartxref\n" . $xref . "\n%%EOF\n";
		return $out;
	}

	private function line(string $text, float $size, bool $bold): void {
		$this->ensurePage($size * 1.3);
		$this->stream .= sprintf("BT /%s %.1F Tf %.2F %.2F Td (%s) Tj ET\n", $bold ? 'F2' : 'F1', $size, self::MARGIN, $this->y, $this->escape($this->encode($text)));
		$this->y -= $size * 1.3;
	}

	private function ensurePage(float $needed = 0.0): void {
		if (!$this->open) {
			$this->open = true;
			$this->stream = '';
			$this->y = self::PAGE_H - self::MARGIN;
			return;
		}
		if ($this->y - $needed < self::MARGIN + 14.0) {
			$this->closePage();
			$this->ensurePage();
		}
	}

	private function closePage(): void {
		if ($this->open) {
			$this->pages[] = $this->stream;
			$this->open = false;
		}
	}

	private function footerStream(int $page, int $total): string {
		$counter = "$page / $total";
		// o rodapé nunca passa da margem nem cobre o contador de páginas
		$room = max(0, $this->columns(7.0) - mb_strlen($counter) - 5);
		$left = mb_strlen($this->footer) > $room ? mb_substr($this->footer, 0, max(0, $room - 3)) . '...' : $this->footer;
		$text = $left === '' ? $counter : $left . '  -  ' . $counter;
		return sprintf("BT /F1 7.0 Tf %.2F %.2F Td (%s) Tj ET\n", self::MARGIN, self::MARGIN - 20.0, $this->escape($this->encode($text)));
	}

	/**
	 * Quebra em linhas de até `$width` caracteres: nas quebras de linha do texto, nos espaços e, se uma
	 * palavra não cabe (um hash, por exemplo), no meio dela.
	 *
	 * @return list<string>
	 */
	private function wrap(string $s, int $width): array {
		$width = max(1, $width);
		$out = [];
		foreach (preg_split('/\R/u', $s) ?: [''] as $para) {
			$line = '';
			foreach (preg_split('/ +/u', $para) ?: [''] as $word) {
				while (mb_strlen($word) > $width) {
					if ($line !== '') {
						$out[] = $line;
						$line = '';
					}
					$out[] = mb_substr($word, 0, $width);
					$word = mb_substr($word, $width);
				}
				if ($line === '') {
					$line = $word;
				} elseif (mb_strlen($line) + 1 + mb_strlen($word) <= $width) {
					$line .= ' ' . $word;
				} else {
					$out[] = $line;
					$line = $word;
				}
			}
			$out[] = $line;
		}
		return $out;
	}

	/** UTF-8 → Windows-1252; o que não existe nesta codificação vira `?`. */
	private function encode(string $s): string {
		$s = preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/u', '', $this->normalize($s)) ?? '';
		$out = (string)mb_convert_encoding($s, 'Windows-1252', 'UTF-8');
		if (substr_count($out, '?') > substr_count($s, '?')) {
			$this->lossy = true;
		}
		return $out;
	}

	/** Forma composta (NFC): o "e" seguido do acento digitado no macOS vira o "é" que a fonte conhece. */
	private function normalize(string $s): string {
		if (class_exists(\Normalizer::class)) {
			$n = \Normalizer::normalize($s, \Normalizer::FORM_C);
			return $n === false ? $s : $n;
		}
		return $s;
	}

	private function escape(string $s): string {
		return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $s);
	}
}
