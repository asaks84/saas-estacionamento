import { Link, router, useForm } from '@inertiajs/react'
import { useState } from 'react'
import TituloPagina from '../../Components/TituloPagina'
import Icone from '../../Components/Icone'
import CabecalhoImpressao from '../../Components/CabecalhoImpressao'
import CampoData from '../../Components/CampoData'
import Campo from '../../Components/Campo'
import Janela from '../../Components/Janela'
import { dataHora, data as fData, moeda } from '../../lib/formato'
import { quando } from '../../Components/Dinheiro'
import { usePode } from '../../lib/permissoes'

const ORIGEM = { gestao: 'Gestão', extrato: 'Extrato', importacao: 'Sistema atual', pdv: 'PDV', inter: 'Inter' }

export default function Recebimentos({ filtros, resumo, por_forma, por_categoria, conciliacao, formas, pagamentos, limitado, periodo }) {
    const totalCategoria = Math.round(por_categoria.reduce((s, x) => s + x.total, 0) * 100) / 100
    const totalForma = Math.round(por_forma.reduce((s, x) => s + x.total, 0) * 100) / 100
    // contas baixadas (valor cheio) menos o que faz elas diferirem do recebido, até chegar no recebido
    const dif = Math.round((totalCategoria - resumo.total) * 100) / 100
    const semConta = Math.round((conciliacao.desconto + conciliacao.debito - conciliacao.credito - dif) * 100) / 100
    const ajustes = [
        conciliacao.desconto >= 0.005 && { chave: 'desc', rotulo: 'Desconto no recebimento', valor: -conciliacao.desconto },
        conciliacao.debito >= 0.005 && { chave: 'deb', rotulo: 'Pagou a menos (virou dívida)', valor: -conciliacao.debito },
        conciliacao.credito >= 0.005 && { chave: 'cred', rotulo: 'Pagou a mais (virou crédito)', valor: conciliacao.credito },
        Math.abs(semConta) >= 0.005 && { chave: 'sem', rotulo: 'Sem conta / não lançado', valor: semConta },
    ].filter(Boolean)
    const reconcilia = !filtros.forma && (ajustes.length > 0 || Math.abs(dif) >= 0.005)
    const pode = usePode()
    const [f, setF] = useState(filtros)
    const [estornar, setEstornar] = useState(null)
    const form = useForm({ motivo: '' })
    const filtrar = (novo) => {
        const x = { ...f, ...novo }
        setF(x)
        if (x.de && x.ate) router.get('/relatorios/recebimentos', Object.fromEntries(Object.entries(x).filter(([, v]) => v)), { preserveState: true, replace: true })
    }
    const csv = '/relatorios/recebimentos?csv=1&' + new URLSearchParams(Object.fromEntries(Object.entries(filtros).filter(([, v]) => v))).toString()

    return (
        <div className="pagina impressao-retrato">
            <CabecalhoImpressao titulo="Recebimentos" detalhe={`Período: ${periodo}`} />
            <TituloPagina titulo="Recebimentos" descricao={periodo}>
                <button type="button" className="btn btn-outline-secondary d-inline-flex align-items-center gap-2 nao-imprimir" onClick={() => window.print()}><Icone nome="impressora" tamanho={16} /> Imprimir</button>
                <a href={csv} className="btn btn-outline-secondary nao-imprimir">Baixar planilha</a>
            </TituloPagina>
            <div className="row g-2 mb-2 nao-imprimir">
                <div className="col-6 col-md-3"><CampoData rotulo="De" value={f.de} onChange={(v) => filtrar({ de: v })} /></div>
                <div className="col-6 col-md-3"><CampoData rotulo="Até" value={f.ate} onChange={(v) => filtrar({ ate: v })} /></div>
                <div className="col-md-3">
                    <Campo as="select" rotulo="Forma" value={f.forma} onChange={(e) => filtrar({ forma: e.target.value })}>
                        <option value="">Todas</option>
                        {formas.map((x) => <option key={x.id} value={x.id}>{x.nome}</option>)}
                    </Campo>
                </div>
            </div>

            <div className="row g-3 mb-4">
                <div className="col-6 col-md-3"><div className="card card-body"><div className="text-muted small">Recebido</div><div className="fs-4 fw-bold">{moeda(resumo.total)}</div><div className="small text-muted">{resumo.qtd} pagamento(s)</div></div></div>
                <div className="col-6 col-md-3"><div className="card card-body"><div className="text-muted small">Taxas</div><div className="fs-4 fw-bold">{moeda(resumo.taxa)}</div></div></div>
                <div className="col-6 col-md-3"><div className="card card-body"><div className="text-muted small">Líquido</div><div className="fs-4 fw-bold">{moeda(resumo.liquido)}</div></div></div>
            </div>

            <div className="row g-4 mb-4">
                <div className="col-md-6">
                    <div className="card h-100">
                        <div className="card-header">Por forma de pagamento</div>
                        <ul className="list-group list-group-flush">
                            {por_forma.length === 0 && <li className="list-group-item text-muted">Nada no período.</li>}
                            {por_forma.map((x) => <li key={x.nome} className="list-group-item d-flex justify-content-between"><span>{x.nome} <span className="small text-muted">({x.qtd})</span></span><strong>{moeda(x.total)}</strong></li>)}
                            {por_forma.length > 0 && <li className="list-group-item d-flex justify-content-between fw-bold"><span>Total</span><span>{moeda(totalForma)}</span></li>}
                        </ul>
                    </div>
                </div>
                <div className="col-md-6">
                    <div className="card h-100">
                        <div className="card-header">Pelo que foi pago</div>
                        <ul className="list-group list-group-flush">
                            {por_categoria.length === 0 && <li className="list-group-item text-muted">Nada no período.</li>}
                            {por_categoria.map((x) => <li key={x.tipo} className="list-group-item d-flex justify-content-between"><span>{x.rotulo} <span className="small text-muted">({x.qtd})</span></span><strong className={x.total < 0 ? 'text-success' : ''}>{moeda(x.total)}</strong></li>)}
                        </ul>
                        {por_categoria.length > 0 && (
                            <ul className="list-group list-group-flush border-top">
                                <li className="list-group-item d-flex justify-content-between"><span>{reconcilia ? 'Contas baixadas' : 'Total'}</span><strong>{moeda(totalCategoria)}</strong></li>
                                {reconcilia && ajustes.map((a) => (
                                    <li key={a.chave} className="list-group-item d-flex justify-content-between small">
                                        <span className="text-muted">{a.valor < 0 ? '(−) ' : '(+) '}{a.rotulo}</span>
                                        <span className={a.chave === 'cred' ? 'text-success' : a.chave === 'desc' || a.chave === 'deb' ? 'text-danger' : ''}>{a.valor < 0 ? '−' : '+'}{moeda(Math.abs(a.valor))}</span>
                                    </li>
                                ))}
                                {reconcilia && <li className="list-group-item d-flex justify-content-between fw-bold border-top"><span>Recebido</span><span>{moeda(resumo.total)}</span></li>}
                            </ul>
                        )}
                        <div className="card-footer small text-muted">
                            Contas baixadas pelo valor cheio, como no sistema atual (crédito usado entra negativo).
                            {filtros.forma
                                ? ' Não segue o filtro de forma de pagamento.'
                                : reconcilia ? ' As linhas abaixo mostram por que as contas baixadas diferem do que foi recebido.' : ' Bate com o total recebido.'}
                        </div>
                    </div>
                </div>
            </div>

            <div className="card">
                <div className="table-responsive">
                    <table className="table align-middle mb-0">
                        <thead><tr><th>Data</th><th>Cliente</th><th className="d-none d-md-table-cell d-print-table-cell">Forma</th><th className="d-none d-lg-table-cell d-print-table-cell">Ordens</th><th className="text-end">Valor</th><th className="nao-imprimir" /></tr></thead>
                        <tbody>
                            {pagamentos.length === 0 && <tr><td colSpan="6" className="text-center text-muted py-4">Nenhum pagamento no período.</td></tr>}
                            {pagamentos.map((p) => (
                                <tr key={p.id} className={p.situacao === 'estornado' ? 'text-muted' : undefined}>
                                    <td className="text-nowrap">{quando(p.recebido_em)}<div className="small text-muted">{ORIGEM[p.origem] || p.origem}</div></td>
                                    <td>{p.cliente ? <Link href={`/clientes/${p.cliente.id}`}>{p.cliente.nome}</Link> : '—'}</td>
                                    <td className="d-none d-md-table-cell d-print-table-cell">{p.forma || 'Não informada'}{p.taxa > 0 && <div className="small text-muted">taxa {moeda(p.taxa)} · cai {fData(p.previsto_para)}</div>}</td>
                                    <td className="d-none d-lg-table-cell d-print-table-cell small">{p.itens.map((i) => `#${i.numero} ${i.descricao}`).join(', ')}</td>
                                    <td className="text-end text-nowrap">
                                        <span className={p.situacao === 'estornado' ? 'text-decoration-line-through' : ''}>{moeda(p.valor)}</span>
                                        {p.situacao === 'estornado' && <div><span className="selo" title={p.motivo_estorno || undefined}>Desfeito</span></div>}
                                    </td>
                                    <td className="text-end nao-imprimir">{pode('contas_editar') && p.situacao === 'confirmado' && p.origem !== 'importacao' && <button type="button" className="btn btn-sm btn-link" onClick={() => { form.reset(); setEstornar(p) }} title="Pagamento lançado errado: as contas voltam a ficar em aberto">Desfazer</button>}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </div>
            {limitado && <p className="small text-muted mt-2">Mostrando os 500 mais recentes. Baixe a planilha para ver todos.</p>}

            <Janela aberta={!!estornar} titulo="Desfazer pagamento" perigo rotuloOk="Desfazer" onFechar={() => setEstornar(null)}
                onEnviar={() => form.post(`/pagamentos/${estornar.id}/estornar`, { preserveScroll: true, onSuccess: () => setEstornar(null) })} ocupado={form.processing}>
                <p>{estornar && `${dataHora(estornar.recebido_em)} · ${moeda(estornar.valor)}${estornar.cliente ? ` · ${estornar.cliente.nome}` : ''}`}. As contas pagas por ele voltam a ficar em aberto. Para devolver dinheiro ao cliente, use "Estornar" na ficha dele.</p>
                <Campo rotulo="Motivo" value={form.data.motivo} onChange={(e) => form.setData('motivo', e.target.value)} erro={form.errors.motivo} maxLength={200} autoFocus />
            </Janela>
        </div>
    )
}
