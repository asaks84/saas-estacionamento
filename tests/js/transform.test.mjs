import test from 'node:test'
import assert from 'node:assert/strict'
import { readdirSync, readFileSync } from 'node:fs'

// No Inertia 3, form.transform() não devolve o formulário: form.transform(...).put(...) quebra e nada é enviado.
const raiz = new URL('../../resources/js/', import.meta.url)

/** o que vem logo depois do fecha-parênteses de cada transform( */
function encadeados(texto) {
    const achados = []
    for (const m of texto.matchAll(/\btransform\(/g)) {
        let i = m.index + m[0].length
        for (let abertos = 1; abertos && i < texto.length; i++) {
            if (texto[i] === '(') abertos++
            else if (texto[i] === ')') abertos--
        }
        if (/^\s*\??\.\s*\w/.test(texto.slice(i))) achados.push(texto.slice(0, m.index).split('\n').length)
    }
    return achados
}

test('detecta o envio encadeado, inclusive em outra linha', () => {
    assert.deepEqual(encadeados('form.transform((d) => ({ ...d }))\n  .put("/x")'), [1])
    assert.deepEqual(encadeados('form.transform((d) => ({ ...d }))\nform.put("/x")'), [])
})

test('nenhuma tela encadeia o envio no transform do formulário', () => {
    const erros = readdirSync(raiz, { recursive: true })
        .map((a) => String(a).replaceAll('\\', '/'))
        .filter((a) => /\.jsx?$/.test(a))
        .flatMap((a) => encadeados(readFileSync(new URL(a, raiz), 'utf8')).map((l) => `${a}:${l}`))
    assert.deepEqual(erros, [])
})
