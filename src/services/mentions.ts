/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/** Trecho de um comentário: texto puro ou menção a uma conta (`@usuario` ou `@"usuario com espaço"`). */
export interface Segment {
	text: string
	mention: string | null
}

// A menção precisa começar o texto ou vir depois de um separador (e-mails como a@b.com não contam).
const MENTION = /(?<![\w.@-])@(?:"([^"\n]{1,64})"|([\w.@'-]{1,64}))/g

/**
 * Separa o texto de um comentário em trechos comuns e menções. O texto nunca é tratado como HTML:
 * a interface mostra cada trecho como texto (nó de texto), então não há injeção de marcação.
 *
 * @param text o comentário como guardado (texto puro)
 */
export function splitMentions(text: string): Segment[] {
	const out: Segment[] = []
	let last = 0
	for (const m of text.matchAll(MENTION)) {
		const start = m.index ?? 0
		if (start > last) {
			out.push({ text: text.slice(last, start), mention: null })
		}
		out.push({ text: m[0], mention: m[1] ?? m[2] ?? null })
		last = start + m[0].length
	}
	if (last < text.length) {
		out.push({ text: text.slice(last), mention: null })
	}
	return out
}

/**
 * O editor de comentários (NcRichContenteditable) devolve o texto com `<`, `>` e aspas como
 * entidades HTML (`&lt;`); o comentário é guardado como texto puro, então elas voltam a ser
 * caracteres antes de enviar. Limitação aceita: quem digita literalmente `&lt;` recebe `<`.
 *
 * @param text valor do editor
 */
export function decodeEditorText(text: string): string {
	return text
		.replace(/&lt;/g, '<')
		.replace(/&gt;/g, '>')
		.replace(/&quot;/g, '"')
		.replace(/&#0?39;/g, "'")
		.replace(/&amp;/g, '&')
}
