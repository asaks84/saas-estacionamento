import { useEffect, useState } from 'react'
import { api } from '@/pdv/api'
import { usePin } from '@/pdv/Pin'
import { cursorNoFim } from '@/Components/CampoValor'
import { CampoDinheiro, Folha, Formas, PerguntaImprimir, moeda, papel, PixQr, usaPixQr } from '@/pdv/comum'
import { dadosTicket } from '../impressao'
import { preferencia } from '@/pdv/impressao/preferencia'
import { Icone, PlacaMercosul, TopoEtapa, passoDe, useErro } from '@/pdv/visual'

const soPlaca = (v) => v.replace(/[^A-Za-z0-9]/g, '').toUpperCase().slice(0, 7)
// tag do valet: letras, números e hífen, até 10 (igual ao servidor)
const soTag = (v) => v.toUpperCase().replace(/[^A-Z0-9-]/g, '').slice(0, 10)

/**
 * Entrada em etapas, uma decisão por tela, com o que já foi escolhido fixo no alto:
 * 1. placa  2. modelo e tamanho  3. por hora ou diária (na modalidade: a opção, ex.: 7 noites)
 * 4. paga na saída ou agora (na modalidade, também só uma parte agora)  5. forma de pagamento
 * 6. dinheiro: quanto o cliente deu. Depois, PIN e "Imprimir o ticket?".
 * Modalidade que pede identificador (valet): a 1ª tela pede a tag colocada no carro (obrigatória) e a placa (opcional);
 * o tamanho não é perguntado (vale o primeiro com tabela da modalidade) e o ticket sai no papel do valet.
 */
export default function EstadiaEntrada({ eu, opcoes, modalidadeId = null, onVoltar, onFeito }) {
    const { pedirPin } = usePin()
    const [etapa, setEtapa] = useState('placa') // placa | veiculo | cobranca | diaria | parte | forma | dinheiro | pix
    const [placa, setPlaca] = useState('')
    const [semPlaca, setSemPlaca] = useState(false)
    const [identificacao, setIdentificacao] = useState('')
    const [modelo, setModelo] = useState('')
    // modalidade (Cruzeiro, Valet…): só os tamanhos que têm opções nela
    const tipos = modalidadeId ? opcoes.tipos.filter((t) => (t.modalidades || []).some((m) => m.id === modalidadeId)) : opcoes.tipos
    const modalidade = modalidadeId ? opcoes.tipos.flatMap((t) => t.modalidades || []).find((m) => m.id === modalidadeId) : null
    const valet = !!modalidade?.pede_identificador
    const [tag, setTag] = useState('')
    const [patio, setPatio] = useState(null) // valet: para avisar já na 1ª tela se a tag está em outro carro
    const [tipo, setTipo] = useState(tipos.length === 1 || (valet && tipos.length) ? tipos[0].id : null)
    const [parte, setParte] = useState(null) // modalidade: quanto paga agora, se não for tudo
    const [info, setInfo] = useState(null)
    const [pacote, setPacote] = useState(null)
    const [forma, setForma] = useState(null)
    const [recebido, setRecebido] = useState(0)
    const [erro, setErro] = useErro()
    const [enviando, setEnviando] = useState(false)
    const [confirmarMensalista, setConfirmarMensalista] = useState(null) // { pin, dados, texto }
    const [feito, setFeito] = useState(null)

    // placa completa: o que o sistema sabe dela (cadastro ou última visita)
    useEffect(() => {
        setInfo(null)
        if (semPlaca || placa.length < 7) return undefined
        let vivo = true
        api('GET', `/estadias/placa/${placa}`).then((j) => {
            if (!vivo) return
            setInfo(j)
            const s = j.veiculo || j.ultima
            if (s) {
                if (s.modelo) setModelo((m) => m || s.modelo.toUpperCase())
                if (s.tipo_id && tipos.some((t) => t.id === s.tipo_id)) setTipo(s.tipo_id)
            }
        }).catch(() => {})
        return () => { vivo = false }
    }, [placa, semPlaca, opcoes.tipos]) // eslint-disable-line react-hooks/exhaustive-deps

    useEffect(() => {
        if (!valet) return
        api('GET', '/estadias/patio').then(setPatio).catch(() => setPatio([]))
    }, [valet])
    const tagEmUso = valet && tag && (patio || []).find((e) => e.identificador === tag && e.modalidade?.id === modalidadeId)

    const tipoObj = tipos.find((t) => t.id === tipo)
    // diárias da Estadia ou as opções da modalidade para o tamanho escolhido
    const diarias = modalidadeId ? ((tipoObj?.modalidades || []).find((m) => m.id === modalidadeId)?.opcoes || []) : (tipoObj?.diarias || [])
    const diaria = diarias.find((d) => d.id === pacote)
    const aPagar = parte ?? diaria?.valor ?? 0 // o que paga agora
    const formaObj = opcoes.formas.find((f) => f.id === forma)
    const rotulo = valet ? `TAG ${tag}${placa ? ` · ${placa}` : ''}` : semPlaca ? identificacao.trim() : placa

    function enviar(pin, dados) {
        setEnviando(true)
        setErro(null)
        api('POST', '/estadias', { pin, ...dados }).then((j) => setFeito({ ...j, recebido: dados.valor_recebido })).catch((e) => {
            if (e.campos?.mensalista) { setConfirmarMensalista({ pin, dados, texto: e.campos.mensalista[0] }); return }
            if (e.campos?.identificador) setEtapa('placa') // tag repetida: volta para trocar
            setErro(e.message)
        }).finally(() => setEnviando(false))
    }
    /** registra com o que foi escolhido: por hora (sem diária), diária paga na saída ou paga agora */
    function registrar({ comPacote = null, pagarAgora = false, valorRecebido = null, pixId = null } = {}) {
        const dados = {
            placa: semPlaca || (valet && placa.length < 7) ? null : placa, identificacao: semPlaca && !valet ? identificacao : null, modelo, tipo_veiculo_id: tipo,
            identificador: valet ? tag : null,
            pacote_id: comPacote, pagar_agora: pagarAgora, forma_pagamento_id: pagarAgora ? forma : null, valor_recebido: valorRecebido, pix_id: pixId,
            modalidade_id: modalidadeId, valor_entrada: pagarAgora && parte !== null ? parte : null,
        }
        pedirPin('PIN para registrar a entrada').then(({ pin }) => enviar(pin, dados)).catch(() => {})
    }
    const ir = (e) => { setErro(null); setEtapa(e) }
    const voltar = () => ir({ veiculo: 'placa', cobranca: valet ? 'placa' : 'veiculo', diaria: valet && diarias.length === 1 ? 'placa' : 'cobranca', parte: 'diaria', forma: parte !== null ? 'parte' : 'diaria', dinheiro: 'forma', pix: 'forma' }[etapa])

    if (feito) {
        const r = feito.recibo
        const troco = r.pago && feito.recebido ? Math.round((feito.recebido - r.pago.valor) * 100) / 100 : 0
        return (
            <PerguntaImprimir titulo={troco > 0 ? 'Entregue o troco. Imprimir o ticket?' : `Entrada de ${r.placa} registrada. Imprimir o ticket?`}
                destaque={troco > 0 && <div className="pdv-troco-final"><div>Troco <strong>{moeda(troco)}</strong></div></div>}
                {...papel(eu, r.identificador ? 'ticket_valet' : 'ticket', dadosTicket(r, eu))}
                onFim={() => onFeito(`Entrada de ${r.placa} · Nº ${r.numero}${r.pago ? ` · ${r.servico} · pago ${moeda(r.pago.valor)}` : ''}.`)} />
        )
    }

    const placaOk = valet ? tag.length > 0 && !tagEmUso && (placa.length === 0 || placa.length >= 7) : semPlaca ? identificacao.trim().length > 0 : placa.length >= 7
    // valet: da tag vai direto à opção (ou, se só houver uma, a quando paga)
    const depoisDaPlaca = () => {
        if (!valet) { ir('veiculo'); return }
        if (diarias.length === 1) { setPacote(diarias[0].id); setParte(null); ir('diaria') } else ir('cobranca')
    }
    return (
        <div className="pb-5">
            <TopoEtapa titulo={`Entrada · ${modalidade ? modalidade.nome : 'estadia'}`} onVoltar={etapa === 'placa' ? onVoltar : voltar}
                passo={passoDe(valet ? ['placa', 'cobranca', 'diaria', 'forma'] : ['placa', 'veiculo', 'cobranca', 'diaria', 'forma'], etapa, { parte: 'diaria', dinheiro: 'forma', pix: 'forma' })} />
            {etapa !== 'placa' && (
                <div className="pdv-resumo-fixo">
                    <div className="d-flex justify-content-between align-items-baseline gap-2">
                        <span className="fs-4 fw-bold" style={{ letterSpacing: '.04em' }}>{rotulo}</span>
                        <span className="small text-muted text-end">{valet ? modelo : [modelo, tipoObj?.nome].filter(Boolean).join(' · ')}</span>
                    </div>
                    {diaria && ['diaria', 'parte', 'forma', 'dinheiro', 'pix'].includes(etapa) && (
                        <div className="d-flex justify-content-between align-items-baseline mt-1"><span className="fw-semibold">{modalidade ? `${modalidade.nome} · ` : ''}{diaria.nome}</span><span className="fs-4 fw-bold">{moeda(diaria.valor)}</span></div>
                    )}
                    {diaria && parte !== null && ['forma', 'dinheiro', 'pix'].includes(etapa) && (
                        <div className="d-flex justify-content-between align-items-baseline small"><span>Paga agora · o resto na saída</span><span className="fw-bold">{moeda(parte)}</span></div>
                    )}
                </div>
            )}

            {etapa === 'placa' && valet && (
                <div className="mt-2">
                    <h2 className="h4 fw-bold text-center mb-3">Tag do carro</h2>
                    <label className="form-label fw-semibold mb-1" htmlFor="tag-valet">Número da tag</label>
                    <input id="tag-valet" className="form-control form-control-lg text-center fw-bold" style={{ fontSize: '2rem', letterSpacing: '.08em' }} value={tag} maxLength={10} autoFocus
                        inputMode="text" autoCapitalize="characters" autoComplete="off" enterKeyHint="next" placeholder="Ex.: 200"
                        onChange={(e) => setTag(soTag(e.target.value))} onKeyDown={(e) => { if (e.key === 'Enter' && placaOk && !info?.no_patio) depoisDaPlaca() }} />
                    {tagEmUso && <div className="alert alert-danger py-2 small mt-2">A tag {tag} está em outro carro no pátio (Nº {tagEmUso.numero}, entrou {tagEmUso.entrada.slice(11, 16)}). Confira a tag.</div>}
                    <label className="form-label fw-semibold mb-1 mt-3" htmlFor="placa-valet">Placa <span className="fw-normal text-muted">(opcional)</span></label>
                    <input id="placa-valet" className="form-control form-control-lg" value={placa} maxLength={8} autoCapitalize="characters" autoComplete="off" enterKeyHint="done"
                        onChange={(e) => setPlaca(soPlaca(e.target.value))} onKeyDown={(e) => { if (e.key === 'Enter' && placaOk && !info?.no_patio) depoisDaPlaca() }} />
                    {placa.length > 0 && placa.length < 7 && <div className="small text-muted mt-1">Placa incompleta: complete ou apague.</div>}
                    {info?.no_patio && <div className="alert alert-danger py-2 small mt-2">Essa placa já está no pátio: Nº {info.no_patio.numero}, entrou {info.no_patio.entrada}.</div>}
                    <button type="button" className="btn btn-primary btn-lg w-100 mt-3" disabled={!placaOk || !!info?.no_patio || !tipo} onClick={depoisDaPlaca}>Continuar</button>
                    {!tipo && <div className="text-danger small mt-2">{modalidade.nome} sem tabela com opções. Cadastre na gestão.</div>}
                </div>
            )}

            {etapa === 'placa' && !valet && (
                <div className="mt-2">
                    <h2 className="h4 fw-bold text-center mb-3">{semPlaca ? 'Veículo sem placa' : 'Placa do veículo'}</h2>
                    {semPlaca ? (
                        <>
                            <label className="form-label fw-semibold mb-1" htmlFor="ident">Identificação</label>
                            <input id="ident" enterKeyHint="next" onKeyDown={(e) => { if (e.key === 'Enter' && placaOk && !info?.no_patio) ir('veiculo') }} className="form-control form-control-lg" value={identificacao} maxLength={40} autoFocus autoCapitalize="characters" onChange={(e) => setIdentificacao(e.target.value.toUpperCase())} placeholder="Ex.: BICICLETA" />
                        </>
                    ) : (
                        <PlacaMercosul value={placa} onChange={(v) => { setPlaca(soPlaca(v)); setModelo('') }}
                            onEnter={() => { if (placaOk && !info?.no_patio) ir('veiculo') }} />
                    )}
                    <button type="button" className="btn btn-link px-0 mt-1 fw-semibold" onClick={() => setSemPlaca(!semPlaca)}>{semPlaca ? 'Tem placa' : 'Veículo sem placa'}</button>

                    {info?.no_patio && <div className="alert alert-danger py-2 small mt-2">Já está no pátio: Nº {info.no_patio.numero}, entrou {info.no_patio.entrada}.</div>}
                    {info?.veiculo && (
                        <div className={`alert py-2 small mt-2 ${info.veiculo.mensalista ? 'alert-warning' : 'aviso-neutro'}`}>
                            {info.veiculo.mensalista ? <><strong>Mensalista</strong> · {info.veiculo.cliente}. Mensalista não registra entrada.</> : <>Cadastrado: {info.veiculo.cliente}</>}
                        </div>
                    )}
                    {info && !info.veiculo && info.ultima && (
                        <div className="pdv-cartao mt-2">
                            <span className="pdv-cartao-icone" style={{ width: 40, height: 40, borderRadius: 12 }}><Icone nome="relogio" tamanho={20} /></span>
                            <span className="pdv-cartao-texto">
                                <strong style={{ fontSize: '1rem' }}>{[info.ultima.modelo, tipos.find((t) => t.id === info.ultima.tipo_id)?.nome].filter(Boolean).join(' · ') || 'Já esteve aqui'}</strong>
                                <span>Já esteve aqui em {info.ultima.quando} · dados preenchidos</span>
                            </span>
                        </div>
                    )}

                    <button type="button" className="btn btn-primary btn-lg w-100 mt-3" disabled={!placaOk || !!info?.no_patio} onClick={() => ir('veiculo')}>Continuar</button>
                </div>
            )}

            {etapa === 'veiculo' && (
                <div className="mt-2">
                    <label className="form-label fw-semibold mb-1" htmlFor="modelo">Modelo</label>
                    <input id="modelo" className="form-control form-control-lg mb-3" value={modelo} maxLength={40} autoFocus={!modelo} enterKeyHint="done" onFocus={(e) => cursorNoFim(e.target)} onKeyDown={(e) => { if (e.key === 'Enter') e.target.blur() }} autoCapitalize="characters" onChange={(e) => setModelo(e.target.value.toUpperCase())} placeholder="Ex.: ONIX" />
                    <div className="fw-semibold mb-1">Tamanho</div>
                    <div className="pdv-opcoes">
                        {tipos.map((t) => <button key={t.id} type="button" className={`btn btn-lg ${tipo === t.id ? 'btn-primary' : 'btn-outline-secondary'}`} onClick={() => { setTipo(t.id); setPacote(null); setParte(null) }}>{t.nome}</button>)}
                    </div>
                    {modalidade && tipos.length < opcoes.tipos.length && <div className="small text-muted mt-2">Só aparecem os tamanhos com tabela de {modalidade.nome}.</div>}
                    {diarias.length > 0 || !tipo || modalidadeId
                        ? <button type="button" className="btn btn-primary btn-lg w-100 mt-3" disabled={!tipo} onClick={() => ir('cobranca')}>Continuar</button>
                        : <button type="button" className="btn btn-primary btn-lg w-100 mt-3" disabled={enviando} onClick={() => registrar()}>{enviando ? 'Registrando…' : 'Registrar entrada'}</button>}
                </div>
            )}

            {etapa === 'cobranca' && (
                modalidade ? (
                    <div className="mt-3">
                        <div className="fw-semibold mb-2">Qual {modalidade.nome}?</div>
                        <div className="d-grid gap-2">
                            {diarias.map((d) => (
                                <button key={d.id} type="button" className="btn btn-outline-primary btn-lg d-flex justify-content-between align-items-center gap-2 text-start"
                                    onClick={() => { setPacote(d.id); setParte(null); ir('diaria') }}>
                                    <span>{d.nome}<span className="d-block small opacity-75">{d.limite === 'sem limite' ? 'Sem limite de tempo' : `Até ${d.limite}`}</span></span>
                                    <strong>{moeda(d.valor)}</strong>
                                </button>
                            ))}
                        </div>
                        <div className="small text-muted mt-2">Preço fechado, mesmo saindo antes. Passou do limite, o excedente é cobrado pela tabela de estadia na saída.</div>
                    </div>
                ) : (
                <div className="mt-3">
                    <div className="fw-semibold mb-2">Como vai cobrar?</div>
                    <div className="d-grid gap-2">
                        <button type="button" className="btn btn-primary btn-lg" disabled={enviando} onClick={() => { setPacote(null); registrar() }}>Por hora · registrar entrada</button>
                        {diarias.map((d) => (
                            <button key={d.id} type="button" className="btn btn-outline-primary btn-lg" onClick={() => { setPacote(d.id); ir('diaria') }}>{d.nome} · {moeda(d.valor)}</button>
                        ))}
                    </div>
                    <div className="small text-muted mt-2">Diária é preço fechado, mesmo saindo antes. Passou do tempo, paga a diferença na saída.</div>
                </div>
                )
            )}

            {etapa === 'diaria' && (
                <div className="mt-3">
                    <div className="fw-semibold mb-2">Quando paga{modalidade ? '' : ` a ${diaria?.nome}`}?</div>
                    <div className="d-grid gap-2">
                        <button type="button" className="btn btn-primary btn-lg" onClick={() => { setParte(null); setForma(null); ir('forma') }}>Paga {modalidade?.aceita_parcial ? 'tudo ' : ''}agora ({moeda(diaria?.valor)})</button>
                        {modalidade?.aceita_parcial && <button type="button" className="btn btn-outline-primary btn-lg" onClick={() => { setParte(0); setForma(null); ir('parte') }}>Paga uma parte agora</button>}
                        <button type="button" className="btn btn-outline-primary btn-lg" disabled={enviando} onClick={() => { setParte(null); registrar({ comPacote: pacote }) }}>Paga na saída · registrar entrada</button>
                    </div>
                    {modalidade && !valet && <div className="small text-muted mt-2">Pagou na entrada{modalidade.aceita_parcial ? ' (tudo ou parte)' : ''}, a estadia não leva convênio.</div>}
                </div>
            )}

            {etapa === 'parte' && (() => {
                const total = diaria?.valor || 0
                const ok = parte > 0 && parte <= total + 0.001
                return (
                    <div className="mt-3">
                        <label className="form-label fw-semibold mb-1" htmlFor="parte">Quanto paga agora?</label>
                        <CampoDinheiro id="parte" autoFocus value={parte || 0} onChange={setParte} />
                        {parte > total + 0.001 && <div className="text-danger small mt-2">No máximo {moeda(total)}.</div>}
                        {ok && <div className="small text-muted mt-2">Na saída: {moeda(total - parte)}{diaria?.limite !== 'sem limite' ? ' (mais o excedente, se passar do limite)' : ''}.</div>}
                        <button type="button" className="btn btn-primary btn-lg w-100 mt-3" disabled={!ok} onClick={() => ir('forma')}>Continuar</button>
                    </div>
                )
            })()}

            {etapa === 'forma' && (
                <div className="mt-3">
                    <div className="fw-semibold mb-2">Forma de pagamento</div>
                    <Formas formas={opcoes.formas} value={forma} onChange={(fid) => {
                        setForma(fid)
                        setErro(null)
                        const f = opcoes.formas.find((x) => x.id === fid)
                        if (f?.tipo === 'dinheiro') { setRecebido(0); setEtapa('dinheiro') } else if (usaPixQr(eu, f)) setEtapa('pix')
                    }} />
                    {formaObj && formaObj.tipo !== 'dinheiro' && !usaPixQr(eu, formaObj) && (
                        <button type="button" className="btn btn-primary btn-lg w-100 mt-3" disabled={enviando} onClick={() => registrar({ comPacote: pacote, pagarAgora: true })}>
                            {enviando ? 'Registrando…' : `Recebi ${moeda(aPagar)} no ${formaObj.nome.replace(/^Cartão de /i, '').toLowerCase()}`}
                        </button>
                    )}
                </div>
            )}

            {etapa === 'pix' && (
                <PixQr valor={aPagar} descricao={`${modalidade ? modalidade.nome : 'Diária'} ${rotulo}`} enviando={enviando} erro={erro}
                    onPago={(pixId) => registrar({ comPacote: pacote, pagarAgora: true, pixId })} onManual={() => registrar({ comPacote: pacote, pagarAgora: true })} />
            )}

            {etapa === 'dinheiro' && (() => {
                const total = aPagar
                return (
                    <div className="mt-3">
                        <label className="form-label fw-semibold mb-1" htmlFor="recebido">Quanto o cliente deu?</label>
                        <CampoDinheiro id="recebido" autoFocus value={recebido} onChange={setRecebido} />
                        <div className="pdv-opcoes mt-2">
                            <button type="button" className="btn btn-outline-secondary" onClick={() => setRecebido(total)}>Valor exato</button>
                            {[...new Set([Math.ceil(total / 10) * 10, Math.ceil(total / 50) * 50, 100, 200].filter((v) => v > total))].slice(0, 3)
                                .map((v) => <button key={v} type="button" className="btn btn-outline-secondary" onClick={() => setRecebido(v)}>{moeda(v)}</button>)}
                        </div>
                        {recebido > 0 && recebido + 0.001 < total && <div className="text-danger small mt-2">Menor que {moeda(total)}.</div>}
                        <button type="button" className="btn btn-primary btn-lg w-100 mt-3" disabled={enviando || recebido + 0.001 < total}
                            onClick={() => registrar({ comPacote: pacote, pagarAgora: true, valorRecebido: recebido })}>
                            {enviando ? 'Registrando…' : recebido >= total ? `Confirmar ${moeda(recebido)} recebidos` : 'Confirmar valor recebido'}
                        </button>
                    </div>
                )
            })()}

            {confirmarMensalista && (
                <Folha titulo="Placa de mensalista" onFechar={() => setConfirmarMensalista(null)}>
                    <p className="small">{confirmarMensalista.texto}</p>
                    <div className="d-grid gap-2">
                        <button type="button" className="btn btn-warning btn-lg" onClick={() => { const c = confirmarMensalista; setConfirmarMensalista(null); enviar(c.pin, { ...c.dados, confirmar_mensalista: true }) }}>Registrar mesmo assim</button>
                        <button type="button" className="btn btn-outline-secondary btn-lg" onClick={() => setConfirmarMensalista(null)}>Não registrar</button>
                    </div>
                </Folha>
            )}
        </div>
    )
}
