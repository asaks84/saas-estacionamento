import { Link, router, useForm } from '@inertiajs/react'
import { useState } from 'react'
import TituloPagina from '../../Components/TituloPagina'
import Campo from '../../Components/Campo'
import BuscaClienteCampo from '../../Components/BuscaClienteCampo'
import { competencia } from '../../Components/Dinheiro'
import { data as fData, dataHora, moeda } from '../../lib/formato'
import { centavos, descontoPontual, sugerir } from '../../lib/conciliar'
import { usePode } from '../../lib/permissoes'

const contasDe = (c) => (c ? c.ordens.filter((o) => o.tipo !== 'credito') : [])
const creditosDe = (c) => (c ? c.ordens.filter((o) => o.tipo === 'credito').reduce((s, o) => s + centavos(o.valor), 0) / 100 : 0)
const dias = (a, b) => Math.abs(Math.round((new Date(`${a}T12:00:00`) - new Date(`${b}T12:00:00`)) / 86400000))

/** baixa feita no sistema atual com o mesmo valor e data próxima: a entrada provavelmente é esse pagamento */
export function jaBaixadoLa(e, cliente) {
    if (!cliente?.importados?.length) return null
    const limite = cliente.dias_ja_baixado ?? 10
    return cliente.importados.filter((p) => centavos(p.valor) === centavos(e.valor) && dias(p.data, e.data) <= limite)
        .sort((a, b) => dias(a.data, e.data) - dias(b.data, e.data))[0] ?? null
}
const soRegistro = (linha, e, cliente) => (linha.so_registro ?? !!jaBaixadoLa(e, cliente))

function Entrada({ e, linha, ocupadas, cliente, servicos, mudar, carregando }) {
    const pode = usePode()
    if (e.processado) {
        return (
            <div className="card mb-2 opacity-75">
                <div className="card-body py-2 d-flex flex-wrap gap-2 align-items-center">
                    <strong>{moeda(e.valor)}</strong><span>{fData(e.data)}</span><span>{e.nome}</span>
                    <span className="selo selo-ok ms-auto">Já baixado{e.processado.cliente ? `: ${e.processado.cliente}` : ''} em {dataHora(e.processado.quando)}</span>
                </div>
            </div>
        )
    }
    const contas = contasDe(cliente)
    const creditos = linha.levaCredito ? creditosDe(cliente) : 0
    const livres = contas.filter((o) => !ocupadas[o.id])
    const marcadas = livres.filter((o) => linha.ordens.includes(o.id))
    const total = (marcadas.reduce((s, o) => s + centavos(o.valor), 0) - centavos(creditos)) / 100
    const dif = (centavos(e.valor) - centavos(total)) / 100
    const la = jaBaixadoLa(e, cliente)
    // desconto de pontualidade: pago até o vencimento, todas as mensalidades com desconto entre as contas marcadas
    const descPontual = descontoPontual(cliente?.pontualidade?.[e.data], e.data, marcadas.map((o) => o.id))
    const ehPontual = descPontual > 0 && dif < 0 && centavos(-dif) <= descPontual
    // mudou as contas: a escolha do que fazer com a diferença não vale mais; marcar uma conta marca o Pix
    const escolher = (ordens) => mudar({ ordens, sobra: '', falta: '', ambigua: false, sugestao: '', ...(ordens.length ? { usar: true } : {}) })
    const registrar = la && soRegistro(linha, e, cliente)

    return (
        <div className={`card mb-2 ${linha.usar ? 'border-primary' : ''}`}>
            <div className="card-body">
                <div className="d-flex flex-wrap gap-2 align-items-center mb-2">
                    <input type="checkbox" className="form-check-input mt-0" checked={linha.usar} disabled={!linha.cliente_id} onChange={(ev) => mudar({ usar: ev.target.checked })} aria-label="Baixar esta entrada" />
                    <strong className="fs-5">{moeda(e.valor)}</strong>
                    <span>{fData(e.data)}</span>
                    <span className="fw-semibold">{e.nome || e.tipo}</span>
                    {e.documento && <span className="small text-muted">doc. {e.documento.length === 6 ? `•••.${e.documento.slice(0, 3)}.${e.documento.slice(3)}-••` : e.documento}</span>}
                    {e.certeza && <span className={`selo ms-auto ${e.certeza === 'alta' ? 'selo-ok' : 'selo-aviso'}`}>{e.motivo}</span>}
                    {!e.certeza && <span className="selo ms-auto">{e.motivo}</span>}
                </div>
                <div className="row g-2">
                    <div className="col-md-6">
                        <BuscaClienteCampo valor={cliente ? { id: cliente.id, nome: cliente.nome } : null} onEscolher={(c) => mudar({ cliente_id: c?.id ?? null, usar: false, so_registro: undefined, ...LIMPA })} />
                        {cliente && (
                            <div className="form-check mt-1">
                                <input className="form-check-input" type="checkbox" id={`lembrar-${e.indice}`} checked={!!linha.lembrar} onChange={(ev) => mudar({ lembrar: ev.target.checked })} />
                                <label className="form-check-label small" htmlFor={`lembrar-${e.indice}`}>Lembrar: este pagador paga por {cliente.nome}</label>
                            </div>
                        )}
                    </div>
                    <div className="col-md-6">
                        {carregando && <p className="text-muted small">Carregando contas…</p>}
                        {cliente && !carregando && la && (
                            <div className="alert alert-warning small py-2 mb-2">
                                Já tem uma baixa de {moeda(la.valor)} em {fData(la.data)} feita no sistema atual para este cliente. Deve ser este mesmo pagamento.
                                <div className="form-check mt-1">
                                    <input className="form-check-input" type="checkbox" id={`reg-${e.indice}`} checked={registrar} onChange={(ev) => mudar({ so_registro: ev.target.checked })} />
                                    <label className="form-check-label" htmlFor={`reg-${e.indice}`}>Só registrar (não lançar outro pagamento)</label>
                                </div>
                            </div>
                        )}
                        {cliente && !carregando && !registrar && (
                            <>
                                {contas.length === 0 ? <p className="small text-danger-emphasis mb-1">Sem contas em aberto: se der baixa, o valor entra como um pagamento novo{linha.sobra === 'credito' ? ' e vira crédito do cliente' : ''}. Confira se a conta já não foi baixada.</p> : (
                                    <>
                                        {linha.sugestao === 'nada' && <div className="alert alert-warning small py-2 mb-2">O valor não bate com nenhuma conta livre. Marque as contas pagas e escolha o que fazer com a diferença.</div>}
                                        {linha.ambigua && <div className="alert alert-warning small py-2 mb-2">Mais de uma combinação de contas dá esse valor. Confira quais foram pagas.</div>}
                                        {contas.map((o) => (
                                            <div key={o.id} className="form-check small">
                                                <input className="form-check-input" type="checkbox" id={`o-${e.indice}-${o.id}`} checked={!ocupadas[o.id] && linha.ordens.includes(o.id)} disabled={!!ocupadas[o.id]}
                                                    onChange={() => escolher(marcadas.some((x) => x.id === o.id) ? marcadas.map((x) => x.id).filter((x) => x !== o.id) : [...marcadas.map((x) => x.id), o.id])} />
                                                <label className="form-check-label" htmlFor={`o-${e.indice}-${o.id}`}>{o.descricao}{o.competencia ? ` ${competencia(o.competencia)}` : ''} · {fData(o.data)} · {moeda(o.valor)}{ocupadas[o.id] ? ` (no Pix de ${moeda(ocupadas[o.id])})` : ''}</label>
                                            </div>
                                        ))}
                                        {creditos > 0 && <div className="small text-success">Crédito em aberto de {moeda(creditos)} (abate sempre)</div>}
                                        <div className="small mt-1">
                                            <span className="fw-semibold">Marcadas: {moeda(total)}</span>
                                            {livres.length > 1 && <button type="button" className="btn btn-sm btn-link py-0" onClick={() => escolher(marcadas.length === livres.length ? [] : livres.map((o) => o.id))}>{marcadas.length === livres.length ? 'Desmarcar todas' : 'Marcar todas'}</button>}
                                        </div>
                                        {linha.usar && livres.length > 0 && marcadas.length === 0 && <div className="small text-danger-emphasis">Marque as contas que foram pagas.</div>}
                                    </>
                                )}
                                {dif > 0 && (livres.length === 0 || marcadas.length > 0) && (
                                    <div className="small mt-1">
                                        <span className="fw-semibold">{moeda(dif)} a mais:</span>
                                        {[['credito', 'crédito'], ['servico', 'serviço na hora'], ['nada', 'não lançar']].map(([v, r]) => (
                                            <label key={v} className="ms-2"><input type="radio" className="form-check-input me-1" checked={linha.sobra === v} onChange={() => mudar({ sobra: v })} />{r}</label>
                                        ))}
                                        {linha.sobra === 'servico' && (
                                            <div className="row g-1 mt-1">
                                                <div className="col-6"><select className="form-select form-select-sm" value={linha.servico_id || ''} onChange={(ev) => mudar({ servico_id: ev.target.value })} aria-label="Serviço"><option value="">Serviço</option><option value="estadia">Estadia avulsa</option>{servicos.map((s) => <option key={s.id} value={s.id}>{s.nome}</option>)}</select></div>
                                                <div className="col-6"><select className="form-select form-select-sm" value={linha.veiculo_id || ''} onChange={(ev) => mudar({ veiculo_id: ev.target.value })} aria-label="Veículo"><option value="">Sem veículo</option>{cliente.veiculos.map((v) => <option key={v.id} value={v.id}>{v.rotulo}</option>)}</select></div>
                                            </div>
                                        )}
                                    </div>
                                )}
                                {dif < 0 && (
                                    <div className="small mt-1">
                                        <span className="fw-semibold">Faltam {moeda(-dif)}{ehPontual ? ' (desconto de pontualidade)' : ''}:</span>
                                        <label className="ms-2"><input type="radio" className="form-check-input me-1" checked={linha.falta === 'debito'} onChange={() => mudar({ falta: 'debito' })} />débito</label>
                                        {(pode('desconto') || ehPontual) && <label className="ms-2"><input type="radio" className="form-check-input me-1" checked={linha.falta === 'desconto'} onChange={() => mudar({ falta: 'desconto' })} />desconto</label>}
                                    </div>
                                )}
                            </>
                        )}
                    </div>
                </div>
            </div>
        </div>
    )
}

function Saidas({ lista, token }) {
    const sem = lista.filter((s) => !s.registro && !s.ignorada)
    const ignoradas = lista.filter((s) => s.ignorada).length
    const [todas, setTodas] = useState(false)
    const [ocupado, setOcupado] = useState(null)
    const mostrar = todas ? lista : sem
    // só a lista de saídas é recarregada: o que já foi escolhido nas entradas continua na tela
    const marcar = (s, reativar) => router.post('/extrato/saidas/ignorar', { token, id: s.id, reativar }, {
        preserveScroll: true, preserveState: true, only: ['lista_saidas', 'flash'], onStart: () => setOcupado(s.id), onFinish: () => setOcupado(null),
    })
    return (
        <div className="card mt-4">
            <div className="card-header d-flex flex-wrap align-items-center gap-2">
                <span className="flex-grow-1">Saídas do período</span>
                <span className="small text-muted">{lista.length - sem.length - ignoradas} de {lista.length} conferida(s) com o sistema{ignoradas ? ` · ${ignoradas} ignorada(s)` : ''}</span>
                {sem.length !== lista.length && <button type="button" className="btn btn-sm btn-link p-0" onClick={() => setTodas(!todas)}>{todas ? 'Só as sem registro' : 'Ver todas'}</button>}
            </div>
            {mostrar.length === 0 ? (
                <div className="card-body small text-muted">Todas as saídas batem com uma conta paga ou um estorno registrado{ignoradas ? ', ou foram ignoradas ("Ver todas" mostra e deixa reativar)' : ''}.</div>
            ) : (
                <div className="table-responsive">
                    <table className="table align-middle mb-0">
                        <thead><tr><th>Data</th><th>Descrição</th><th className="text-end">Valor</th><th>No sistema</th></tr></thead>
                        <tbody>
                            {mostrar.map((s) => (
                                <tr key={s.id}>
                                    <td className="text-nowrap">{fData(s.data)}</td>
                                    <td className="small">{s.descricao}</td>
                                    <td className="text-end text-nowrap">−{moeda(s.valor)}</td>
                                    <td className="small">{s.registro
                                        ? <span className="selo selo-ok">{s.registro.texto}</span>
                                        : s.ignorada
                                            ? <><span className="selo" title={s.ignorada.por ? `Por ${s.ignorada.por} em ${dataHora(s.ignorada.em)}` : undefined}>Ignorada</span> <button type="button" className="btn btn-sm btn-link p-0 ms-1" disabled={ocupado === s.id} onClick={() => marcar(s, true)}>Reativar</button></>
                                            : <><span className="selo selo-aviso">Sem registro</span> <Link href={`/pagar/nova?extrato=${token}&saida=${encodeURIComponent(s.id)}`} className="ms-1">Lançar conta paga</Link>
                                                <button type="button" className="btn btn-sm btn-link p-0 ms-2 text-muted" disabled={ocupado === s.id} onClick={() => marcar(s, false)} title="Não é conta a pagar (ex.: transferência entre contas próprias). Some das próximas conferências; dá para reativar em “Ver todas”.">Ignorar</button></>}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </div>
    )
}

const LIMPA = { ordens: [], sobra: '', falta: '', ambigua: false, comCredito: false, sugestao: '' }

/** o Pix usa contas do cliente? (marcado, com cliente e que não é só registro de baixa do sistema atual) */
const ocupa = (l, entradas, clientes) => l.usar && l.cliente_id && !soRegistro(l, entradas[l.indice], clientes[l.cliente_id])

/** o crédito em aberto abate inteiro no primeiro Pix do cliente a ser baixado: o da sugestão ou o primeiro da lista */
function donoDoCredito(linhas, clienteId, entradas, clientes) {
    const usadas = linhas.filter((l) => l.cliente_id === clienteId && ocupa(l, entradas, clientes))
    return usadas.find((l) => l.comCredito) || usadas[0] || null
}

/** contas já tomadas por outros Pix marcados do mesmo cliente: { id da conta: valor do Pix } */
function contasOcupadas(linhas, linha, entradas, clientes) {
    const m = {}
    linhas.filter((l) => l.indice !== linha.indice && l.cliente_id === linha.cliente_id && ocupa(l, entradas, clientes))
        .forEach((l) => l.ordens.forEach((id) => { m[id] = entradas[l.indice].valor }))
    return m
}

/** sugere as contas das linhas pedidas (do mesmo cliente), com o que os outros Pix marcados deixaram livre */
function sugerirLinhas(linhas, indices, clienteId, entradas, clientes, marcar) {
    const cliente = clientes[clienteId]
    const alvo = linhas.filter((l) => indices.includes(l.indice) && l.cliente_id === clienteId && !soRegistro(l, entradas[l.indice], cliente))
    const fora = linhas.filter((l) => !alvo.includes(l))
    const tomadas = fora.filter((l) => l.cliente_id === clienteId && ocupa(l, entradas, clientes)).flatMap((l) => l.ordens)
    const livres = contasDe(cliente).filter((o) => !tomadas.includes(o.id))
    const creditos = donoDoCredito(fora, clienteId, entradas, clientes) ? 0 : creditosDe(cliente)
    const achadas = sugerir(alvo.map((l) => ({ indice: l.indice, valor: entradas[l.indice].valor, data: entradas[l.indice].data, pontualidade: cliente.pontualidade?.[entradas[l.indice].data] })), livres, creditos)
    const semContas = contasDe(cliente).length === 0
    return linhas.map((l) => {
        if (!alvo.includes(l)) return l
        const s = achadas[l.indice]
        if (s) return { ...l, ...LIMPA, ...s, sugestao: 'bateu', usar: marcar }
        // sem nenhuma conta em aberto: pagamento novo, vira crédito; com contas, a pessoa escolhe
        return { ...l, ...LIMPA, sobra: semContas ? 'credito' : '', sugestao: semContas ? '' : 'nada', usar: semContas && marcar }
    })
}

/** abertura da tela: primeiro os clientes certos (selo verde, vêm marcados), depois os só parecidos com o que sobrou */
function linhasIniciais(entradas, clientes) {
    let linhas = entradas.filter((e) => !e.processado).map((e) => ({ indice: e.indice, cliente_id: e.cliente_id, usar: e.certeza === 'alta', lembrar: false, ...LIMPA }))
    for (const alta of [true, false]) {
        const grupo = linhas.filter((l) => l.cliente_id && (entradas[l.indice].certeza === 'alta') === alta)
        for (const id of new Set(grupo.map((l) => l.cliente_id))) {
            linhas = sugerirLinhas(linhas, grupo.filter((l) => l.cliente_id === id).map((l) => l.indice), id, entradas, clientes, alta)
        }
    }
    return linhas
}

export default function Conferir({ token, arquivo, saidas, entradas, clientes: iniciais, formas, servicos, boletos = 0, lista_saidas: listaSaidas = null }) {
    const [clientes, setClientes] = useState(iniciais)
    const [carregando, setCarregando] = useState({})
    const pix = formas.find((f) => f.tipo === 'pix') || formas[0]
    const [inicio] = useState(() => linhasIniciais(entradas, iniciais))
    const form = useForm({ token, forma_pagamento_id: pix?.id ?? '', linhas: inicio })
    const linhaDe = (i) => form.data.linhas.find((l) => l.indice === i)

    function mudar(indice, campos) {
        form.setData((d) => {
            const antes = d.linhas.find((l) => l.indice === indice)
            let linhas = d.linhas.map((l) => (l.indice === indice ? { ...l, ...campos } : l))
            // voltou a usar o Pix: larga as contas que outro tomou nesse meio-tempo
            if (campos.usar && !antes.usar) {
                const tomadas = contasOcupadas(linhas, { ...antes, ...campos }, entradas, clientes)
                linhas = linhas.map((l) => (l.indice === indice && l.ordens.some((id) => tomadas[id])
                    ? { ...l, ...LIMPA, ordens: l.ordens.filter((id) => !tomadas[id]) } : l))
            }
            // desmarcou "só registrar": agora o Pix vai baixar contas
            if (campos.so_registro === false) linhas = sugerirLinhas(linhas, [indice], antes.cliente_id, entradas, clientes, true)
            return { ...d, linhas }
        })
        const id = campos.cliente_id
        if (!id) return
        const pronto = (todos) => form.setData((d) => {
            const l = d.linhas.find((x) => x.indice === indice)
            if (l?.cliente_id !== id) return d
            // já baixado no sistema atual: só registra, não ocupa contas
            if (soRegistro(l, entradas[indice], todos[id])) return { ...d, linhas: d.linhas.map((x) => (x.indice === indice ? { ...x, usar: true } : x)) }
            return { ...d, linhas: sugerirLinhas(d.linhas, [indice], id, entradas, todos, true) }
        })
        if (clientes[id]?.pontualidade?.[entradas[indice].data]) {
            pronto(clientes)
            return
        }
        setCarregando((c) => ({ ...c, [indice]: true }))
        fetch(`/extrato/cliente/${id}?token=${encodeURIComponent(token)}`, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' })
            .then((r) => r.json()).then((c) => {
                setClientes((x) => ({ ...x, [c.id]: c }))
                pronto({ ...clientes, [c.id]: c })
            })
            .finally(() => setCarregando((c) => ({ ...c, [indice]: false })))
    }
    const donos = {}
    form.data.linhas.forEach((l) => { if (l.cliente_id && !(l.cliente_id in donos)) donos[l.cliente_id] = donoDoCredito(form.data.linhas, l.cliente_id, entradas, clientes)?.indice ?? null })
    const levaCredito = (l) => creditosDe(clientes[l.cliente_id]) > 0 && (donos[l.cliente_id] ?? l.indice) === l.indice
    // falta decidir algo num Pix marcado: contas, ou o que fazer com a diferença
    function pendente(l) {
        if (!l.usar || !l.cliente_id) return false
        const c = clientes[l.cliente_id]
        if (!c || carregando[l.indice]) return true
        if (soRegistro(l, entradas[l.indice], c)) return false
        const tomadas = contasOcupadas(form.data.linhas, l, entradas, clientes)
        const livres = contasDe(c).filter((o) => !tomadas[o.id])
        const pagas = livres.filter((o) => l.ordens.includes(o.id))
        if (livres.length && !pagas.length) return true
        const dif = centavos(entradas[l.indice].valor) - pagas.reduce((s, o) => s + centavos(o.valor), 0) + (levaCredito(l) ? centavos(creditosDe(c)) : 0)
        return (dif > 0 && !l.sobra) || (dif < 0 && !l.falta)
    }
    const faltam = form.data.linhas.filter(pendente).length
    const marcadas = form.data.linhas.filter((l) => l.usar && l.cliente_id)
    const soma = marcadas.reduce((s, l) => s + centavos(entradas.find((e) => e.indice === l.indice).valor), 0) / 100
    const novas = entradas.filter((e) => !e.processado)

    function enviar(ev) {
        ev.preventDefault()
        // ordem da baixa: primeiro quem leva o crédito que já existe; por último quem gera crédito novo (para o outro Pix não consumir)
        const peso = (l) => (levaCredito(l) ? 0 : l.sobra === 'credito' ? 2 : 1)
        // sempre as contas conferidas, nunca "todas as que estiverem abertas na hora"
        form.transform((d) => ({ ...d, linhas: d.linhas.filter((l) => l.usar && l.cliente_id).sort((a, b) => peso(a) - peso(b) || a.indice - b.indice)
            .map((l) => ({ indice: l.indice, cliente_id: l.cliente_id, modo: 'parcial', ordens: l.ordens, sobra: l.sobra, falta: l.falta, servico_id: l.servico_id, veiculo_id: l.veiculo_id, lembrar: l.lembrar,
                so_registro: soRegistro(l, entradas[l.indice], clientes[l.cliente_id]) })) }))
        form.post('/extrato/confirmar')
    }

    return (
        <div className="pagina">
            <TituloPagina titulo="Conferir extrato" descricao={`${arquivo} · ${entradas.length} entrada(s) (${novas.length} nova(s))${saidas && !listaSaidas ? ` · ${saidas} saída(s) ignorada(s)` : ''}`} />
            {boletos > 0 && <div className="alert aviso-neutro small">{boletos} recebimento(s) de boleto do período não aparecem aqui: já foram baixados pela cobrança.</div>}
            <div className="alert aviso-neutro small">Marque só o que tem certeza. Vem marcado o Pix de cliente certo (selo verde) que bate com as contas em aberto; nas amarelas, confira o cliente. O valor e a data que dão baixa são os do arquivo.</div>
            <form onSubmit={enviar}>
                {entradas.map((e) => { const l = linhaDe(e.indice) || {}; return (
                    <Entrada key={e.indice} e={e} linha={{ ...l, levaCredito: l.cliente_id ? levaCredito(l) : false }} ocupadas={l.cliente_id ? contasOcupadas(form.data.linhas, l, entradas, clientes) : {}}
                        cliente={l.cliente_id ? clientes[l.cliente_id] : null} servicos={servicos} mudar={(c) => mudar(e.indice, c)} carregando={carregando[e.indice]} />
                ) })}
                <div className="card mt-3 sticky-bottom">
                    <div className="card-body d-flex flex-wrap gap-3 align-items-center">
                        <div style={{ minWidth: 200 }}>
                            <Campo as="select" rotulo="Forma de pagamento" value={form.data.forma_pagamento_id} onChange={(ev) => form.setData('forma_pagamento_id', ev.target.value)} className="mb-0">
                                {formas.map((f) => <option key={f.id} value={f.id}>{f.nome}</option>)}
                            </Campo>
                        </div>
                        <span className="flex-grow-1">{marcadas.length} entrada(s) marcada(s) · <strong>{moeda(soma)}</strong>{faltam > 0 && <span className="d-block small text-danger-emphasis">{faltam} marcada(s) sem conta ou sem o destino da diferença</span>}</span>
                        <Link href="/extrato" className="btn btn-outline-secondary">Cancelar</Link>
                        <button type="submit" className="btn btn-primary" disabled={form.processing || marcadas.length === 0 || faltam > 0}>Dar baixa</button>
                    </div>
                </div>
            </form>
            {listaSaidas && listaSaidas.length > 0 && <Saidas lista={listaSaidas} token={token} />}
        </div>
    )
}
