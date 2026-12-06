/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { describe, expect, it } from 'vitest'
import { decodeEditorText, splitMentions } from './mentions.ts'

describe('splitMentions', () => {
	it('mantém texto sem menção em um trecho só', () => {
		expect(splitMentions('Revisar a prancha 3')).toEqual([{ text: 'Revisar a prancha 3', mention: null }])
	})

	it('reconhece @usuario e @"usuario com espaço"', () => {
		expect(splitMentions('oi @ele1, veja com @"ana maria" hoje')).toEqual([
			{ text: 'oi ', mention: null },
			{ text: '@ele1', mention: 'ele1' },
			{ text: ', veja com ', mention: null },
			{ text: '@"ana maria"', mention: 'ana maria' },
			{ text: ' hoje', mention: null },
		])
	})

	it('não trata e-mail como menção', () => {
		expect(splitMentions('escreva para a@b.com')).toEqual([{ text: 'escreva para a@b.com', mention: null }])
	})

	it('não interpreta marcação: HTML continua texto', () => {
		const segs = splitMentions('<img src=x onerror=alert(1)> @ele1')
		expect(segs[0]).toEqual({ text: '<img src=x onerror=alert(1)> ', mention: null })
		expect(segs[1].mention).toBe('ele1')
	})

	it('texto vazio não gera trechos', () => {
		expect(splitMentions('')).toEqual([])
	})
})

describe('decodeEditorText', () => {
	it('devolve as entidades do editor para texto puro', () => {
		expect(decodeEditorText('a &lt;b&gt;x&lt;/b&gt; &amp; &quot;c&quot; d&#39;e')).toBe('a <b>x</b> & "c" d\'e')
	})
})
