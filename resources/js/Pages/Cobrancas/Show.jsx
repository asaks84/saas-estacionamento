import { Link, useForm } from '@inertiajs/react'
import { useState } from 'react'
import TituloPagina from '../../Components/TituloPagina'
import Icone from '../../Components/Icone'
import Janela from '../../Components/Janela'
import Campo from '../../Components/Campo'
import BoletoCobranca from '../../Components/BoletoCobranca'
import { SeloCobranca, competencia } from '../../Components/Dinheiro'
import { data as fData, dataHora, moeda } from '../../lib/formato'
import { usePode } from '../../lib/permissoes'

const AGORA = { aberta: ['Em aberto', 'selo-aviso'], paga: ['Paga', 'selo-ok'], cancelada: ['Cancelada', ''], levada: ['Na cobrança seguinte', ''], removida: ['Removida', ''] }

function Grupo({ titulo, itens }) {
    if (!itens.length) return null
    return (
        <>
            <tr className="table-light"><td colSpan="5" className="fw-semibold small text-uppercase text-muted">{titulo}</td></tr>
            {itens.map((i) => {
                const [r, c] = AGORA[i.agora] || [i.agora, '']
                return (
                    <tr key={`${i.grupo}-${i.numero}`}>
                        <td className="text-muted">{i.numero}</td>
                        <td>{i.descricao}{i.placa && <div className="small text-muted">{i.placa}</div>}</td>
                        <td className="d-none d-md-table-cell">{i.tipo === 'credito' ? '—' : fData(i.vencimento || i.data)}</td>
                        <td className={`text-end text-nowrap ${i.valor < 0 ? 'text-success' : ''}`}>{moeda(i.valor)}</td>
                        <td><span className={`selo ${c}`}>{r}</span></td>
                    </tr>
                )
            })}
        </>
    )
}

export default function CobrancaShow({ cobranca, cliente, itens, boletos = [], inter = false, em_aberto: emAberto = 0, falta_cadastro: faltaCadastro = [], regras_sugerido: regrasSugerido = true, boleto_vencimento: boletoVencimento, pontualidade = null, sem_nota: semNota = 0, retencao = null }) {
    const pode = usePode()
    const [cancelar, setCancelar] = useState(false)
    const form = useForm({ motivo: '' })
    const [refazer, setRefazer] = useState(false)
    const formRefazer = useForm({})
    const erroRefazer = Object.values(formRefazer.errors)[0]

    return (
        <div className="pagina">
            <TituloPagina titulo={`Cobrança ${cobranca.numero}`} descricao={`${cliente.nome} · ${competencia(cobranca.competencia)}`}>
                <a href={`/cobrancas/imprimir?ids[]=${cobranca.id}`} target="_blank" rel="noopener" className="btn btn-outline-secondary d-inline-flex align-items-center gap-2"><Icone nome="impressora" tamanho={16} /> Imprimir</a>
                {pode('nfse') && semNota > 0 && <Link href={`/notas-fiscais/conferir?cobrancas=${cobranca.id}&mes=${cobranca.vencimento.slice(0, 7)}`} className="btn btn-outline-primary d-inline-flex align-items-center gap-2"><Icone nome="documento" tamanho={16} /> Emitir nota</Link>}
                {pode('contas_editar') && cobranca.situacao === 'aberta' && <button type="button" className="btn btn-outline-danger" onClick={() => setCancelar(true)}>Cancelar</button>}
            </TituloPagina>
            <div className="d-flex flex-wrap gap-3 mb-3 align-items-center">
                <SeloCobranca situacao={cobranca.situacao} />
                <span>Vencimento <strong>{fData(cobranca.vencimento)}</strong></span>
                <span>Total <strong>{moeda(cobranca.total)}</strong></span>
                {pontualidade && <span className="text-success-emphasis">Desconto de pontualidade das mensalidades (até {fData(pontualidade.ate)}): <strong>−{moeda(pontualidade.valor)}</strong> · Pagando até {fData(pontualidade.ate)}: <strong>{moeda(pontualidade.a_pagar)}</strong></span>}
                {cobranca.desconto > 0 && <span title={cobranca.desconto_motivo || undefined}>Desconto negociado <strong>−{moeda(cobranca.desconto)}</strong> · A pagar <strong>{moeda(cobranca.total - cobranca.desconto)}</strong></span>}
                <span className="text-muted small">Emitida em {dataHora(cobranca.emitida_em)}</span>
                <Link href={`/clientes/${cliente.id}`} className="ms-auto">Abrir cliente</Link>
            </div>
            {cobranca.situacao === 'cancelada' && <div className="alert alert-secondary">Cancelada: {cobranca.motivo_cancelamento}</div>}
            {retencao && (
                <div className="alert alert-warning d-flex flex-wrap align-items-center gap-2">
                    <div className="me-auto">
                        <strong>O Imposto Retido no Tomador mudou depois desta cobrança.</strong>
                        <ul className="mb-0 small">
                            {retencao.entrar.map((c, i) => <li key={`e${i}`}>Falta descontar: {c.descricao} (−{moeda(c.valor)})</li>)}
                            {retencao.sair.map((c, i) => <li key={`s${i}`}>Nota cancelada, o desconto sai: {c.descricao} (+{moeda(c.valor)})</li>)}
                        </ul>
                        {!retencao.pode_refazer && <div className="small">Esta cobrança já tem pagamento: o acerto entra na próxima cobrança.</div>}
                    </div>
                    {retencao.pode_refazer && pode('contas_editar') && <button type="button" className="btn btn-warning" onClick={() => setRefazer(true)}>Refazer cobrança</button>}
                </div>
            )}
            <BoletoCobranca cobranca={cobranca} boletos={boletos} inter={inter} emAberto={emAberto} faltaCadastro={faltaCadastro} clienteId={cliente.id} regrasSugerido={regrasSugerido} vencimentoSugerido={boletoVencimento} />
            <div className="card">
                <div className="table-responsive">
                    <table className="table align-middle mb-0">
                        <thead><tr><th>Nº</th><th>Descrição</th><th className="d-none d-md-table-cell">Vencimento</th><th className="text-end">Valor</th><th>Agora</th></tr></thead>
                        <tbody>
                            <Grupo titulo="Saldo anterior" itens={itens.filter((i) => i.grupo === 'saldo_anterior')} />
                            <Grupo titulo="Deste mês" itens={itens.filter((i) => i.grupo === 'atual')} />
                        </tbody>
                        <tfoot><tr><td colSpan="3" className="text-end fw-semibold">Total</td><td className="text-end fw-bold text-nowrap">{moeda(cobranca.total)}</td><td /></tr></tfoot>
                    </table>
                </div>
            </div>
            <p className="small text-muted mt-2">Os valores são os da emissão. A coluna "Agora" mostra como cada conta está hoje.</p>

            <Janela aberta={refazer} titulo={`Refazer cobrança ${cobranca.numero}`} rotuloOk="Refazer cobrança" onFechar={() => setRefazer(false)}
                onEnviar={() => formRefazer.post(`/cobrancas/${cobranca.id}/refazer`, { onSuccess: () => setRefazer(false) })} ocupado={formRefazer.processing}>
                <p>Esta cobrança é cancelada{boletos.some((b) => b.ativo) ? ', o boleto é cancelado no Inter,' : ''} e sai uma nova com as mesmas contas, o mesmo vencimento e o Imposto Retido no Tomador certo.</p>
                {inter && <p className="mb-0">Depois, gere o boleto novo na tela da cobrança nova e mande para o cliente.</p>}
                {erroRefazer && <div className="alert alert-danger py-2 small mt-2 mb-0">{erroRefazer}</div>}
            </Janela>
            <Janela aberta={cancelar} titulo={`Cancelar cobrança ${cobranca.numero}`} perigo rotuloOk="Cancelar cobrança" onFechar={() => setCancelar(false)}
                onEnviar={() => form.post(`/cobrancas/${cobranca.id}/cancelar`, { onSuccess: () => setCancelar(false) })} ocupado={form.processing}>
                <p>As contas continuam em aberto e podem entrar numa nova cobrança.</p>
                <Campo rotulo="Motivo" value={form.data.motivo} onChange={(e) => form.setData('motivo', e.target.value)} erro={form.errors.motivo} maxLength={200} autoFocus />
            </Janela>
        </div>
    )
}
