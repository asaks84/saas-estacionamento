import { Link, router, useForm, usePage } from '@inertiajs/react'
import { useEffect, useState } from 'react'
import QRCode from 'qrcode'
import Janela from './Janela'
import Campo from './Campo'
import CampoValor from './CampoValor'
import CampoData from './CampoData'
import { data as fData, dataHora, moeda } from '../lib/formato'
import { usePode } from '../lib/permissoes'

const COR = { em_processamento: '', a_receber: 'selo-aviso', atrasado: 'selo-erro', recebido: 'selo-ok', cancelado: '', expirado: '', falha: 'selo-erro' }

function Copiar({ texto, rotulo }) {
    const [ok, setOk] = useState(false)
    const copiar = () => navigator.clipboard?.writeText(texto).then(() => { setOk(true); setTimeout(() => setOk(false), 1500) })
    return <button type="button" className="btn btn-sm btn-outline-secondary text-nowrap" onClick={copiar}>{ok ? 'Copiado' : rotulo}</button>
}

function Ativo({ b, esgotou }) {
    const [qr, setQr] = useState(null)
    useEffect(() => { if (b.pix_copia_cola) QRCode.toDataURL(b.pix_copia_cola, { width: 360, margin: 1 }).then(setQr) }, [b.pix_copia_cola])
    if (b.situacao === 'em_processamento' && !b.linha_digitavel) {
        return esgotou
            ? <p className="mb-0 small text-muted">O Inter ainda não devolveu o boleto. Clique em Atualizar daqui a pouco (a consulta automática também tenta a cada 10 minutos).</p>
            : <p className="mb-0 small text-muted"><span className="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true" />Aguardando o banco… a tela atualiza sozinha.</p>
    }
    return (
        <div className="row g-3 align-items-center">
            <div className="col-md">
                {b.linha_digitavel && (
                    <div className="mb-3">
                        <div className="small text-muted">Linha digitável</div>
                        <div className="d-flex gap-2 align-items-center">
                            <code className="text-break flex-grow-1">{b.linha_digitavel}</code>
                            <Copiar texto={b.linha_digitavel} rotulo="Copiar" />
                        </div>
                    </div>
                )}
                {b.pix_copia_cola && (
                    <div>
                        <div className="small text-muted">Pix copia e cola</div>
                        <div className="d-flex gap-2 align-items-center">
                            <code className="text-break flex-grow-1 small" style={{ maxHeight: '3.2em', overflow: 'hidden' }}>{b.pix_copia_cola}</code>
                            <Copiar texto={b.pix_copia_cola} rotulo="Copiar" />
                        </div>
                    </div>
                )}
            </div>
            {qr && <div className="col-md-auto text-center"><img src={qr} alt="QR Code Pix do boleto" width="140" height="140" /></div>}
        </div>
    )
}

/** Quadro do boleto com Pix (Banco Inter) na tela da cobrança. */
const iso = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
const somarDias = (s, n) => { const d = new Date(`${s}T12:00:00`); d.setDate(d.getDate() + n); return iso(d) }

export default function BoletoCobranca({ cobranca, boletos, inter, emAberto, faltaCadastro, clienteId, regrasSugerido = true, vencimentoSugerido }) {
    const pode = usePode()
    const { errors = {} } = usePage().props
    // vencimento do boleto: sugerido pelo sistema (vencimento + prazo; mês seguinte se já passou), sempre editável
    const hoje = iso(new Date())
    const [vencimento, setVencimento] = useState(vencimentoSugerido || hoje)
    const [desconto, setDesconto] = useState(cobranca.desconto || '')
    const [motivo, setMotivo] = useState(cobranca.desconto_motivo || '')
    const podeDesconto = pode('desconto')
    const valorBoleto = Math.max(0, Math.round((emAberto - (Number(desconto) || 0)) * 100) / 100)
    const mudouMes = vencimentoSugerido && vencimentoSugerido.slice(0, 7) !== cobranca.vencimento.slice(0, 7) && cobranca.vencimento < hoje
    const [cancelar, setCancelar] = useState(null)
    const [ocupado, setOcupado] = useState(false)
    const [regras, setRegras] = useState(regrasSugerido)
    const form = useForm({ motivo: '' })
    const atual = boletos.find((b) => b.ativo) || null
    const anteriores = boletos.filter((b) => b !== atual)
    const podeGerar = inter && !atual && ['aberta', 'parcial'].includes(cobranca.situacao) && emAberto >= 2.5
    // em emissão: consulta o Inter a cada 5 s, por até 2 minutos, sem precisar clicar em Atualizar
    const esperando = atual?.situacao === 'em_processamento' && !atual.sem_resposta
    const [tentativas, setTentativas] = useState(0)
    useEffect(() => {
        if (!esperando || tentativas >= 24) return
        const t = setTimeout(() => {
            router.post(`/boletos/${atual.id}/atualizar`, { silencioso: true }, { preserveScroll: true, preserveState: true, onFinish: () => setTentativas((n) => n + 1) })
        }, 5000)
        return () => clearTimeout(t)
    }, [esperando, tentativas, atual?.id])
    const acao = (url, dados = {}) => { setOcupado(true); router.post(url, dados, { preserveScroll: true, onFinish: () => setOcupado(false) }) }

    if (!inter && boletos.length === 0) return null

    return (
        <div className="card mb-3">
            <div className="card-header d-flex flex-wrap align-items-center gap-2">
                <span className="flex-grow-1">Boleto com Pix (Banco Inter)</span>
                {atual && <span className={`selo ${COR[atual.situacao]}`}>{atual.situacao_nome}</span>}
                {atual && <button type="button" className="btn btn-sm btn-outline-secondary" disabled={ocupado} onClick={() => acao(`/boletos/${atual.id}/atualizar`)}>Atualizar</button>}
                {atual?.tem_pdf && <a className="btn btn-sm btn-outline-secondary" href={`/boletos/${atual.id}/pdf`} target="_blank" rel="noopener">PDF</a>}
                {atual && pode('contas_editar') && <button type="button" className="btn btn-sm btn-outline-danger" onClick={() => { form.reset(); setCancelar(atual) }}>Cancelar boleto</button>}
            </div>
            <div className="card-body">
                {cobranca.boleto_na_fila && !atual && <div className="alert aviso-neutro small">Boleto na fila: sai nos próximos minutos. Recarregue a página para ver.</div>}
                {!cobranca.boleto_na_fila && cobranca.boleto_erro && !atual && <div className="alert alert-warning small">O boleto não saiu: {cobranca.boleto_erro}</div>}
                {atual?.sem_resposta && <div className="alert alert-warning small">{atual.erro || 'O Inter ainda não confirmou este boleto. Se continuar assim, confira no Inter antes de cancelar e gerar outro.'}</div>}
                {atual && errors.boleto && <div className="alert alert-danger small">{errors.boleto}</div>}
                {atual && (
                    <>
                        <p className="small text-muted">{moeda(atual.valor)} · vence {fData(atual.vencimento)} · nº {atual.seu_numero}{atual.sem_regras && ' · sem multa, juros e desconto'}{atual.consultado_em && ` · consultado ${dataHora(atual.consultado_em)}`}</p>
                        <Ativo b={atual} esgotou={tentativas >= 24} />
                    </>
                )}
                {!atual && podeGerar && faltaCadastro.length > 0 && (
                    <div className="alert alert-warning mb-0">Para gerar o boleto, o Inter exige {faltaCadastro.join(', ')} no cadastro. <Link href={`/clientes/${clienteId}/editar`}>Completar cadastro</Link></div>
                )}
                {!atual && podeGerar && faltaCadastro.length === 0 && (
                    <>
                        <div className="d-flex flex-wrap align-items-center gap-3">
                            <span className="small text-muted flex-grow-1">
                                Gera um boleto de <strong>{moeda(valorBoleto)}</strong>{Number(desconto) > 0 && <> ({moeda(emAberto)} − {moeda(Number(desconto))} de desconto)</>}. Quando for pago, a baixa é automática.
                                {mudouMes && <> O vencimento da cobrança ({fData(cobranca.vencimento)}) já passou: a data sugerida foi para o mês seguinte.</>}
                            </span>
                            <div style={{ minWidth: 220 }} title={`Entre ${fData(hoje)} e ${fData(somarDias(hoje, 90))}`}>
                                <CampoData rotulo="Vencimento do boleto" className="mb-0" value={vencimento} onChange={setVencimento} />
                            </div>
                            <button type="button" className="btn btn-primary align-self-end" disabled={ocupado || !vencimento}
                                onClick={() => acao(`/cobrancas/${cobranca.id}/boleto`, podeDesconto ? { regras, vencimento, desconto: Number(desconto) || 0, desconto_motivo: motivo } : { regras, vencimento })}>{ocupado ? 'Gerando…' : 'Gerar boleto'}</button>
                        </div>
                        {podeDesconto && (
                            <div className="row g-2 mt-1">
                                <div className="col-sm-4 col-lg-3">
                                    <CampoValor opcional rotulo="Desconto negociado" value={desconto} onChange={setDesconto} erro={errors.desconto} ajuda="Opcional" />
                                </div>
                                {Number(desconto) > 0 && (
                                    <div className="col-sm-8 col-lg-6">
                                        <Campo rotulo="Motivo do desconto" value={motivo} onChange={(e) => setMotivo(e.target.value)} erro={errors.desconto_motivo} maxLength={120} placeholder="Ex.: negociado com o cliente" />
                                    </div>
                                )}
                            </div>
                        )}
                        {!podeDesconto && cobranca.desconto > 0 && <p className="small text-muted mt-2 mb-0">Desconto negociado: {moeda(cobranca.desconto)}{cobranca.desconto_motivo && ` (${cobranca.desconto_motivo})`}.</p>}
                        {(errors.boleto || errors.vencimento) && <div className="alert alert-danger small mt-2 mb-0">{errors.boleto || errors.vencimento}</div>}
                        <div className="form-check mt-2 mb-0">
                            <input className="form-check-input" type="checkbox" id="bol-regras" checked={regras} onChange={(e) => setRegras(e.target.checked)} />
                            <label className="form-check-label small" htmlFor="bol-regras">Aplicar as regras do boleto (multa, juros e desconto)</label>
                            {!regrasSugerido && <div className="form-text">Desmarcado porque a cobrança tem a primeira mensalidade (ou uma proporcional).</div>}
                        </div>
                    </>
                )}
                {!atual && !podeGerar && boletos.length === 0 && <p className="small text-muted mb-0">Sem boleto.</p>}
                {anteriores.length > 0 && (
                    <ul className="list-unstyled small mb-0 mt-3">
                        {anteriores.map((b) => (
                            <li key={b.id} className="border-top pt-2 mt-2">
                                <span className={`selo ${COR[b.situacao]} me-2`}>{b.situacao_nome}</span>
                                Nº {b.seu_numero} · {moeda(b.valor)}
                                {b.situacao === 'recebido' && b.valor_recebido !== null && <> · pago {moeda(b.valor_recebido)} em {fData(b.recebido_em)}{b.recebido_por === 'PIX' ? ' (Pix)' : ''}</>}
                                {b.motivo_cancelamento && <> · {b.motivo_cancelamento}</>}
                                {b.erro && <div className="text-danger-emphasis">{b.erro}</div>}
                            </li>
                        ))}
                    </ul>
                )}
            </div>

            <Janela aberta={!!cancelar} titulo="Cancelar boleto" perigo rotuloOk="Cancelar boleto" onFechar={() => setCancelar(null)}
                onEnviar={() => form.post(`/boletos/${cancelar.id}/cancelar`, { preserveScroll: true, onSuccess: () => setCancelar(null) })} ocupado={form.processing}>
                <p>O boleto é cancelado no Inter e não pode mais ser pago. A cobrança continua em aberto.</p>
                <Campo rotulo="Motivo" value={form.data.motivo} onChange={(e) => form.setData('motivo', e.target.value)} erro={form.errors.motivo || form.errors.boleto} maxLength={50} autoFocus />
            </Janela>
        </div>
    )
}
