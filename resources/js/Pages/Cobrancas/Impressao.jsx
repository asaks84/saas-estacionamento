import { Link, router } from '@inertiajs/react'
import { useState } from 'react'
import TituloPagina from '../../Components/TituloPagina'
import AbasCobrancas from '../../Components/AbasCobrancas'
import CampoData from '../../Components/CampoData'
import Icone from '../../Components/Icone'
import { SeloCobranca, competencia } from '../../Components/Dinheiro'
import { data as fData, moeda } from '../../lib/formato'

const semAcento = (t) => t.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase()

/** Escolha das cobranças do mês para imprimir a via do cliente. */
export default function ImpressaoCobrancas({ mes, cobrancas, limite }) {
    const [marcadas, setMarcadas] = useState([])
    const [q, setQ] = useState('')
    const termo = semAcento(q.trim())
    const visiveis = cobrancas.filter((c) => !termo || semAcento(`${c.cliente.nome} ${c.cliente.nome_fantasia || ''}`).includes(termo) || String(c.numero) === termo || String(c.cliente.id) === termo)
    // "marcar todas" não pega a parcialmente paga: a via sai com o valor cheio da emissão
    const abertas = visiveis.filter((c) => c.situacao === 'aberta').map((c) => c.id)
    const todas = abertas.length > 0 && abertas.every((id) => marcadas.includes(id))
    const marcar = (id) => setMarcadas(marcadas.includes(id) ? marcadas.filter((x) => x !== id) : [...marcadas, id])
    const marcarTodas = () => setMarcadas(todas ? marcadas.filter((id) => !abertas.includes(id)) : [...new Set([...marcadas, ...abertas])])
    const total = cobrancas.filter((c) => marcadas.includes(c.id)).reduce((s, c) => s + c.total - c.desconto, 0)
    const excedeu = marcadas.length > limite

    return (
        <div className="pagina">
            <TituloPagina titulo="Cobranças" />
            <AbasCobrancas mes={mes} />
            <div className="row g-2 mb-1 align-items-start">
                <div className="col-6 col-md-2"><CampoData mes rotulo="Mês" value={mes} onChange={(v) => v && router.get('/cobrancas/impressao', { mes: v })} /></div>
                <div className="col-6 col-md-4"><input type="search" className="form-control" style={{ height: 58 }} placeholder="Cliente, código ou número" value={q} onChange={(e) => setQ(e.target.value)} aria-label="Buscar" /></div>
                <div className="col-md-6 text-md-end small text-muted pt-md-3">Marcadas: <strong>{marcadas.length}</strong> de {cobrancas.length} · {moeda(total)}</div>
            </div>
            {cobrancas.some((c) => c.situacao === 'parcial') && <div className="alert aviso-neutro small">A parcialmente paga é impressa com o valor da emissão, sem abater o que já foi pago. Por isso “marcar todas” não a inclui.</div>}
            <div className="card">
                <div className="table-responsive">
                    <table className="table table-hover align-middle mb-0">
                        <thead>
                            <tr>
                                <th style={{ width: 40 }}><input type="checkbox" className="form-check-input" aria-label="Marcar todas" disabled={abertas.length === 0} checked={todas} onChange={marcarTodas} /></th>
                                <th>Cliente</th><th className="d-none d-md-table-cell">Nº</th><th className="d-none d-md-table-cell">Vencimento</th><th className="text-end">Total</th>
                            </tr>
                        </thead>
                        <tbody>
                            {visiveis.length === 0 && (
                                <tr><td colSpan="5" className="text-center text-muted py-4">
                                    {cobrancas.length > 0 ? 'Nenhuma cobrança encontrada.' : <>Nenhuma cobrança em aberto de {competencia(mes)}. <Link href={`/cobrancas/gerar?mes=${mes}`}>Emitir cobranças do mês</Link></>}
                                </td></tr>
                            )}
                            {visiveis.map((c) => (
                                <tr key={c.id}>
                                    <td><input type="checkbox" className="form-check-input" id={`cob-${c.id}`} checked={marcadas.includes(c.id)} onChange={() => marcar(c.id)} /></td>
                                    <td>
                                        <label htmlFor={`cob-${c.id}`} style={{ cursor: 'pointer' }}><span className="text-muted">{c.cliente.id} -</span> {c.cliente.nome}</label>
                                        {c.situacao !== 'aberta' && <span className="ms-2"><SeloCobranca situacao={c.situacao} /></span>}
                                    </td>
                                    <td className="d-none d-md-table-cell"><Link href={`/cobrancas/${c.id}`}>{c.numero}</Link></td>
                                    <td className="d-none d-md-table-cell">{fData(c.vencimento)}</td>
                                    <td className="text-end text-nowrap">{moeda(c.total - c.desconto)}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </div>
            {excedeu && <div className="alert alert-warning mt-3 mb-0">São no máximo {limite} cobranças por impressão. Desmarque algumas e imprima em partes.</div>}
            <form action="/cobrancas/imprimir" method="get" target="_blank" className="d-flex justify-content-end mt-3">
                {marcadas.map((id) => <input key={id} type="hidden" name="ids[]" value={id} />)}
                <button type="submit" className="btn btn-primary d-inline-flex align-items-center gap-2" disabled={marcadas.length === 0 || excedeu}><Icone nome="impressora" /> Imprimir {marcadas.length} cobrança(s)</button>
            </form>
        </div>
    )
}
