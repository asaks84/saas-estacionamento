// Conferência do extrato: sugere quais contas cada Pix do mesmo cliente pagou. Só sugere; quem dá baixa é o
// servidor (App\Servicos\Baixa), com as contas que a pessoa conferiu. Regras em docs/05 (Baixa e extrato).

export const centavos = (v) => Math.round(Number(v || 0) * 100)

// limite de tentativas: cliente com muitas contas não trava a tela (sem achar, a pessoa escolhe)
const LIMITE = 30000
const POR_PIX = 60

/** desconto de pontualidade (centavos) das contas marcadas: todas as mensalidades com desconto precisam estar nelas */
export function descontoPontual(pontualidade, data, ids) {
    return (pontualidade || []).filter((p) => data <= p.ate && p.ordens.every((id) => ids.includes(id))).reduce((s, p) => s + centavos(p.valor), 0)
}

/** combinações de contas que dão exatamente o valor do Pix, mais antigas primeiro */
function combinacoes(contas, alvoCheio, entrada, gasto) {
    const pont = entrada.pontualidade || []
    const maxDesc = pont.reduce((s, p) => s + centavos(p.valor), 0)
    const valores = contas.map((c) => centavos(c.valor))
    const resto = valores.map((_, i) => valores.slice(i).reduce((s, v) => s + v, 0))
    const achadas = []
    const ir = (i, ids, soma) => {
        if (achadas.length >= POR_PIX || gasto.n > LIMITE) return
        gasto.n++
        if (ids.length) {
            const desc = descontoPontual(pont, entrada.data, ids)
            if (soma === alvoCheio) achadas.push({ ids: [...ids], falta: '' })
            else if (desc > 0 && soma - desc === alvoCheio) achadas.push({ ids: [...ids], falta: 'desconto' })
        }
        if (i >= contas.length || soma + resto[i] < alvoCheio) return
        for (let k = i; k < contas.length; k++) {
            if (soma + valores[k] <= alvoCheio + maxDesc) ir(k + 1, [...ids, contas[k].id], soma + valores[k])
        }
    }
    ir(0, [], 0)
    return achadas
}

/**
 * entradas: [{ indice, valor, data, pontualidade }] do mesmo cliente; contas em aberto (mais antigas primeiro, sem
 * créditos); creditos em reais (abatem inteiros num Pix só). Procura casar o maior número de Pix, sem repetir conta.
 * Devolve { [indice]: { ordens, falta, comCredito, ambigua } } só dos que bateram.
 */
export function sugerir(entradas, contas, creditos = 0) {
    const cred = centavos(creditos)
    const gasto = { n: 0 }
    let melhor = { n: 0, mapa: {} }
    const ir = (i, livres, usouCredito, mapa, n) => {
        // com crédito em aberto, algum Pix precisa levá-lo: a baixa sempre abate
        if (n > melhor.n && (usouCredito || cred === 0)) melhor = { n, mapa }
        if (i >= entradas.length || n + entradas.length - i <= melhor.n || gasto.n > LIMITE) return
        const e = entradas[i]
        for (const comCredito of cred > 0 && !usouCredito ? [true, false] : [false]) {
            const opcoes = combinacoes(livres, centavos(e.valor) + (comCredito ? cred : 0), e, gasto)
            for (const o of opcoes) {
                ir(i + 1, livres.filter((c) => !o.ids.includes(c.id)), usouCredito || comCredito,
                    { ...mapa, [e.indice]: { ordens: o.ids, falta: o.falta, comCredito, ambigua: false } }, n + 1)
                if (melhor.n === entradas.length) return
            }
        }
        ir(i + 1, livres, usouCredito, mapa, n)
    }
    ir(0, contas, false, {}, 0)

    // mais de uma combinação possível (contas de mesmo valor, coincidência de soma): avisa para conferir
    for (const e of entradas) {
        const s = melhor.mapa[e.indice]
        if (!s) continue
        const g = { n: 0 }
        s.ambigua = combinacoes(contas, centavos(e.valor) + (s.comCredito ? cred : 0), e, g).length > 1 || g.n > LIMITE
    }
    return melhor.mapa
}
