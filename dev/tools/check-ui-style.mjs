// SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
/**
 * Checagem de estilo da interface (docs/ui-style.md). Falha se:
 *  1. uma classe `bimcde-*` usada num template não tem nenhum CSS que a defina (ex.: `.bimcde-field` sem regra);
 *  2. há cor fixa (#hex, rgb(), rgba(), hsl()) em CSS/SCSS/<style>, fora das linhas marcadas com `ui-style: allow`;
 *  3. há `<input type="file">` sem a classe `bimcde-file`.
 * Uso: node dev/tools/check-ui-style.mjs
 */
import { readdirSync, readFileSync, statSync } from 'node:fs'
import { join, relative } from 'node:path'

const root = new URL('../../', import.meta.url).pathname
const src = join(root, 'src')

/**
 * @param {string} dir pasta a percorrer
 * @return {string[]} arquivos .vue, .scss e .css
 */
function walk(dir) {
	return readdirSync(dir).flatMap((name) => {
		const p = join(dir, name)
		if (statSync(p).isDirectory()) {
			return walk(p)
		}
		return /\.(vue|scss|css)$/.test(name) ? [p] : []
	})
}

// Classes só estruturais (sem CSS próprio, de propósito). Nova classe sem CSS: defina a regra ou
// acrescente aqui com justificativa na revisão do PR.
const HOOKS = new Set([
	'bimcde-simulator',
	'bimcde-issue__header',
	'bimcde-issue__labels',
	'bimcde-issue__comments',
	'bimcde-issue__new-comment',
	'bimcde-issue__history',
	'bimcde-form__self',
	'bimcde-checklist',
	'bimcde-issues',
	'bimcde-board__move',
	'bimcde-import__report',
	'bimcde-card__name',
	'bimcde-project__header',
])

const files = walk(src)
const errors = []
const styleChunks = [] // { file, text, startLine }
const templates = [] // { file, text }

for (const file of files) {
	const text = readFileSync(file, 'utf8')
	if (file.endsWith('.vue')) {
		const tpl = text.match(/<template>([\s\S]*?)<\/template>\s*(?=<script|<style|$)/)
		if (tpl) {
			templates.push({ file, text: tpl[1] })
		}
		for (const m of text.matchAll(/<style[^>]*>([\s\S]*?)<\/style>/g)) {
			const startLine = text.slice(0, m.index).split('\n').length
			styleChunks.push({ file, text: m[1], startLine })
		}
	} else {
		styleChunks.push({ file, text, startLine: 1 })
	}
}

// Regra 1: classes bimcde-* usadas e nunca definidas. Resolve o aninhamento SCSS (`&__x`, `&--x`).
const defined = new Set()
/**
 * @param {string} css conteúdo de um bloco de estilo
 */
function collectClasses(css) {
	const stack = [] // classes resolvidas de cada nível aberto
	const re = /([^{};]+)\{|\}/g
	let m
	while ((m = re.exec(css)) !== null) {
		if (m[0] === '}') {
			stack.pop()
			continue
		}
		const parents = stack.at(-1) ?? ['']
		const own = []
		for (const sel of m[1].split(',')) {
			for (const part of sel.matchAll(/&([_-]{1,2}[\w-]+)|\.(bimcde-[\w-]+)/g)) {
				if (part[2]) {
					own.push(part[2])
					defined.add(part[2])
				} else {
					for (const parent of parents) {
						if (parent) {
							own.push(parent + part[1])
							defined.add(parent + part[1])
						}
					}
				}
			}
		}
		stack.push(own.length > 0 ? own : parents)
	}
}
for (const c of styleChunks) {
	collectClasses(c.text.replace(/\/\*[\s\S]*?\*\//g, '').replace(/^\s*\/\/.*$/gm, ''))
}
for (const { file, text } of templates) {
	for (const m of text.matchAll(/\bclass="([^"]*)"/g)) {
		for (const cls of m[1].split(/\s+/)) {
			if (/^bimcde-[\w-]+$/.test(cls) && !defined.has(cls) && !HOOKS.has(cls)) {
				errors.push(`${relative(root, file)}: a classe "${cls}" é usada mas nenhum CSS a define`)
			}
		}
	}
}

// Regra 2: cores fixas.
const colorRe = /#[0-9a-fA-F]{3,8}\b|\b(?:rgba?|hsla?)\(/
for (const { file, text, startLine } of styleChunks) {
	text.split('\n').forEach((line, i) => {
		if (colorRe.test(line) && !line.includes('ui-style: allow') && !/^\s*(\/\/|\/\*|\*)/.test(line)) {
			errors.push(`${relative(root, file)}:${startLine + i}: cor fixa (use variáveis --color-* do Nextcloud ou marque "ui-style: allow"): ${line.trim()}`)
		}
	})
}

// Regra 3: campo de arquivo nativo precisa da classe bimcde-file.
for (const { file, text } of templates) {
	for (const m of text.matchAll(/<input\b[^>]*>/g)) {
		if (/type="file"/.test(m[0]) && !/bimcde-file/.test(m[0])) {
			errors.push(`${relative(root, file)}: <input type="file"> sem a classe "bimcde-file"`)
		}
	}
}

if (errors.length > 0) {
	console.error(`Estilo da interface: ${errors.length} problema(s) (ver docs/ui-style.md)\n- ${errors.join('\n- ')}`)
	process.exit(1)
}
console.log(`Estilo da interface: ${files.length} arquivos verificados, sem problemas.`)
