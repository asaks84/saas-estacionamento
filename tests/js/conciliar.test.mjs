// Conferência do extrato: contas sugeridas para cada Pix do cliente (resources/js/lib/conciliar.js).
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { sugerir } from '../../resources/js/lib/conciliar.js'

const pix = (...v) => v.map((valor, indice) => ({ indice, valor, data: '2026-12-01', pontualidade: [] }))
const contas = (...v) => v.map((valor, i) => ({ id: i + 1, valor }))
const ids = (r) => Object.fromEntries(Object.entries(r).map(([k, s]) => [k, s.ordens]))

test('mensalidade e lavagem pagas em dois Pix: cada um na sua conta, em qualquer ordem', () => {
    assert.deepEqual(ids(sugerir(pix(280, 50), contas(280, 50))), { 0: [1], 1: [2] })
    assert.deepEqual(ids(sugerir(pix(50, 280), contas(280, 50))), { 0: [2], 1: [1] })
})

test('pagou só uma: a outra fica em aberto', () => {
    assert.deepEqual(ids(sugerir(pix(280), contas(280, 50))), { 0: [1] })
})

test('um Pix de várias contas, com centavos', () => {
    assert.deepEqual(ids(sugerir(pix(0.3), contas(0.1, 0.2, 5))), { 0: [1, 2] })
    assert.deepEqual(ids(sugerir(pix(330), contas(280, 50))), { 0: [1, 2] })
})

test('nada bate: não sugere (nem quando só a soma dos Pix bate)', () => {
    assert.deepEqual(sugerir(pix(100), contas(280, 50)), {})
    assert.deepEqual(sugerir(pix(200, 130), contas(280, 50)), {})
    assert.deepEqual(sugerir(pix(280), []), {})
})

test('nunca a mesma conta em dois Pix', () => {
    assert.deepEqual(ids(sugerir(pix(50, 50), contas(50, 280))), { 0: [1] })
})

test('casa o maior número de Pix, mesmo abrindo mão da conta mais antiga', () => {
    assert.deepEqual(ids(sugerir(pix(100, 50, 50), contas(50, 50, 100))), { 0: [3], 1: [1], 2: [2] })
})

test('mesmo valor: a mais antiga, com aviso', () => {
    const r = sugerir(pix(50), contas(50, 50))
    assert.deepEqual(r[0].ordens, [1])
    assert.equal(r[0].ambigua, true)
    assert.equal(sugerir(pix(280), contas(280, 50))[0].ambigua, false)
})

test('crédito abate inteiro num Pix só', () => {
    const r = sugerir(pix(280, 40), contas(280, 50), 10)
    assert.deepEqual(ids(r), { 0: [1], 1: [2] })
    assert.deepEqual([r[0].comCredito, r[1].comCredito], [false, true])
    // ignorou o crédito: a baixa abateria de qualquer jeito, então não bate
    assert.deepEqual(sugerir(pix(280), contas(280, 50), 10), {})
})

test('desconto de pontualidade: até o vencimento e só com a mensalidade dele', () => {
    const pont = [{ valor: 20, ate: '2026-12-05', ordens: [1] }]
    const e = { indice: 0, valor: 260, data: '2026-12-05', pontualidade: pont }
    assert.deepEqual(sugerir([e], contas(280, 50))[0], { ordens: [1], falta: 'desconto', comCredito: false, ambigua: false })
    assert.deepEqual(sugerir([{ ...e, data: '2026-12-06' }], contas(280, 50)), {})
    assert.deepEqual(sugerir([{ ...e, valor: 30 }], contas(280, 50)), {})
})

test('muitas contas não travam a tela', () => {
    const t = Date.now()
    sugerir(pix(1234.57, 999.99, 777.77), contas(...Array.from({ length: 60 }, (_, i) => 10 + i)))
    assert.ok(Date.now() - t < 3000)
})
