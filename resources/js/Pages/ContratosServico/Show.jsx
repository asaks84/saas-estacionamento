import { Link, router, useForm } from '@inertiajs/react'
import { useState } from 'react'
import { data as dataBr, moeda } from '../../lib/formato'
import TituloPagina from '../../Components/TituloPagina'
import Campo from '../../Components/Campo'
import CampoData from '../../Components/CampoData'
import CampoValor from '../../Components/CampoValor'
import Janela from '../../Components/Janela'
import Icone from '../../Components/Icone'
import { usePode } from '../../lib/permissoes'

const SITUACAO = { aberta: ['Em aberto', 'selo-aviso'], paga: ['Paga', 'selo-ok'], cancelada: ['Cancelada', ''] }
const COBRANCA = { aberta: 'em aberto', parcial: 'parcial', paga: 'paga', levada: 'levada' }
const SELO_TABELA = { vigente: ['selo-ok', 'Vigente'], futura: ['selo-aviso', 'Futura'], encerrada: ['', 'Encerrada'] }

/**
 * Valet do contrato: a modalidade com tag obrigatória e a tabela de preço do motorista. A tabela é a mesma tela de
 * Tabelas de estadia (salvar volta para cá). Na saída do PDV, carro a carro: motorista paga, na conta do cliente do
 * contrato ou sem cobrança.
 */
function Valet({ contrato, valet, livres }) {
    const pode = usePode()
    const tabelas = pode('configuracoes')
    const ligar = useForm({ nome: '', modalidade_id: '' })
    const [editando, setEditando] = useState(false)
    const alterar = useForm({ nome: valet?.nome || '', ativa: !!valet?.ativa })

    if (!valet) {
        return (
            <form className="card" noValidate onSubmit={(e) => { e.preventDefault(); ligar.post(`/contratos-servico/${contrato.id}/valet`, { preserveScroll: true }) }}>
                <div className="card-header">Valet</div>
                <div className="card-body">
                    <p className="small text-muted">Ligue se este contrato tem valet: a entrada no PDV pede a tag do carro e cobra do motorista pela tabela que você define aqui. Na saída, carro a carro: o motorista paga, vai para a conta de {contrato.cliente} ou sai sem cobrança.</p>
                    {livres.length > 0 && (
                        <Campo as="select" rotulo="Usar um valet que já existe (opcional)" value={ligar.data.modalidade_id} onChange={(e) => ligar.setData('modalidade_id', e.target.value)} erro={ligar.errors.modalidade_id}
                            ajuda="Leva junto as tabelas que ele já tem.">
                            <option value="">Criar um valet novo</option>
                            {livres.map((m) => <option key={m.id} value={m.id}>{m.nome}</option>)}
                        </Campo>
                    )}
                    {!ligar.data.modalidade_id && <Campo rotulo="Nome no PDV" value={ligar.data.nome} onChange={(e) => ligar.setData('nome', e.target.value)} erro={ligar.errors.nome || ligar.errors.valet} maxLength={40}
                        ajuda={`Vazio: Valet ${contrato.cliente}`.slice(0, 50)} />}
                    <button type="submit" className="btn btn-outline-primary w-100" disabled={ligar.processing || !contrato.ativo}>Ligar valet</button>
                    {!contrato.ativo && <div className="small text-muted mt-2">Contrato inativo: ative para ligar o valet.</div>}
                </div>
            </form>
        )
    }

    const vigente = valet.tabelas.some((t) => t.situacao === 'vigente')
    return (
        <div className={`card${valet.ativa ? '' : ' opacity-75'}`}>
            <div className="card-header d-flex align-items-center gap-2">
                <span className="flex-grow-1">Valet · {valet.nome}</span>
                {valet.ativa ? <span className="selo selo-ok">Ligado</span> : <span className="selo">Desligado</span>}
                <button type="button" className="btn btn-sm btn-outline-secondary" aria-label="Editar o valet" onClick={() => { alterar.setData({ nome: valet.nome, ativa: valet.ativa }); setEditando(!editando) }}><Icone nome="lapis" tamanho={16} /></button>
            </div>
            {editando && (
                <form className="card-body border-bottom" noValidate onSubmit={(e) => { e.preventDefault(); alterar.put(`/contratos-servico/${contrato.id}/valet`, { preserveScroll: true, onSuccess: () => setEditando(false) }) }}>
                    <Campo rotulo="Nome no PDV" value={alterar.data.nome} onChange={(e) => alterar.setData('nome', e.target.value)} erro={alterar.errors.nome} maxLength={40} />
                    <div className="form-check form-switch mb-2">
                        <input className="form-check-input" type="checkbox" id="valet-ativo" checked={alterar.data.ativa} onChange={(e) => alterar.setData('ativa', e.target.checked)} />
                        <label className="form-check-label" htmlFor="valet-ativo">Ligado (desligado sai do PDV; estadias e tabelas ficam)</label>
                    </div>
                    {alterar.errors.ativa && <div className="text-danger small mb-2">{alterar.errors.ativa}</div>}
                    <button type="submit" className="btn btn-primary btn-sm" disabled={alterar.processing}>Salvar</button>
                </form>
            )}
            <div className="card-body">
                <div className="d-flex align-items-center mb-2">
                    <span className="fw-semibold small flex-grow-1">Preço do motorista</span>
                    {tabelas && <Link href={`/configuracoes/tarifas/nova?modalidade=${valet.id}`} className="btn btn-sm btn-outline-primary d-inline-flex align-items-center gap-1"><Icone nome="mais" tamanho={16} /> Tabela</Link>}
                </div>
                {valet.tabelas.length === 0 && <p className="small text-muted mb-0">Sem tabela: o valet não aparece no PDV até ter uma tabela com opções.{!tabelas && ' Peça a quem cuida das Configurações.'}</p>}
                <ul className="list-unstyled mb-0">
                    {valet.tabelas.map((t) => {
                        const [classe, rotulo] = SELO_TABELA[t.situacao]
                        return (
                            <li key={t.id} className={`border rounded p-2 mb-2${t.situacao === 'encerrada' ? ' inativo' : ''}`}>
                                <div className="d-flex align-items-start gap-2">
                                    <div className="flex-grow-1 small">
                                        <div className="fw-semibold">{t.nome} <span className={`selo ${classe}`}>{rotulo}</span></div>
                                        <div className="text-muted">{t.resumo}</div>
                                        <div className="text-muted">{t.tipos.join(', ') || <span className="text-danger">nenhum tipo</span>}{t.unidade ? ` · só ${t.unidade}` : ''}
                                            {' · '}{t.vigencia_inicio <= '2000-01-01' ? 'desde sempre' : `de ${dataBr(t.vigencia_inicio)}`}{t.vigencia_fim ? ` até ${dataBr(t.vigencia_fim)}` : ''}</div>
                                    </div>
                                    {tabelas && t.situacao !== 'encerrada' && <Link href={`/configuracoes/tarifas/nova?copiar=${t.id}`} className="btn btn-sm btn-outline-secondary">Reajustar</Link>}
                                    {tabelas && <Link href={`/configuracoes/tarifas/${t.id}`} className="btn btn-sm btn-outline-secondary" aria-label={`Editar ${t.nome}`}><Icone nome="lapis" tamanho={16} /></Link>}
                                </div>
                            </li>
                        )
                    })}
                </ul>
                {valet.ativa && vigente && <p className="small text-muted mt-2 mb-0">No celular do valet: Configurações › Aparelhos, "Só {valet.nome}".</p>}
            </div>
        </div>
    )
}

/** Contrato de serviço: marcar datas (uma ordem por data), gerar a cobrança de cada ordem, reajuste e dados. */
// valet / modalidades_livres só chegam com o módulo Estacionamento ligado (Modulos::contratoServico)
export default function ContratoServicoShow({ contrato, datas, unidades, hoje, valet = null, modalidades_livres: livres }) {
    const [janela, setJanela] = useState(null) // { tipo: 'cobranca'|'cancelar'|'reajuste'|'editar', ordem? }
    const marcar = useForm({ datas: [], valor: '', complemento: '' })
    const [novaData, setNovaData] = useState('')
    const acao = useForm({ vencimento: '', motivo: '', valor: '', a_partir: hoje })
    const editar = useForm({ descricao: contrato.descricao, unidade_id: contrato.unidade_id || '', observacoes: contrato.observacoes || '', ativo: contrato.ativo })

    const adicionarData = () => {
        if (novaData && !marcar.data.datas.includes(novaData)) marcar.setData('datas', [...marcar.data.datas, novaData].sort())
        setNovaData('')
    }
    const fechar = () => { setJanela(null); acao.clearErrors() }
    const abrir = (tipo, ordem = null) => {
        acao.setData({ vencimento: ordem ? (ordem.data >= hoje ? ordem.data : hoje) : '', motivo: '', valor: contrato.valor, a_partir: hoje })
        acao.clearErrors()
        setJanela({ tipo, ordem })
    }
    function enviarMarcar(e) {
        e.preventDefault()
        marcar.post(`/contratos-servico/${contrato.id}/datas`, { preserveScroll: true, onSuccess: () => marcar.reset() })
    }
    function enviarJanela() {
        const { tipo, ordem } = janela
        const base = `/contratos-servico/${contrato.id}`
        const op = { preserveScroll: true, onSuccess: fechar }
        if (tipo === 'editar') { editar.put(base, op); return }
        const campos = { cobranca: ['vencimento'], cancelar: ['motivo'], reajuste: ['valor', 'a_partir'] }[tipo]
        acao.transform((d) => Object.fromEntries(campos.map((k) => [k, d[k]])))
        const url = { cobranca: `${base}/ordens/${ordem?.id}/cobranca`, cancelar: `${base}/ordens/${ordem?.id}/cancelar`, reajuste: `${base}/reajustar` }[tipo]
        acao.post(url, op)
    }
    const erroDatas = marcar.errors.datas || Object.entries(marcar.errors).find(([k]) => k.startsWith('datas.'))?.[1]

    return (
        <div className="pagina">
            <TituloPagina titulo={contrato.descricao} descricao={<>Contrato de serviço de <Link href={`/clientes/${contrato.cliente_id}`}>{contrato.cliente}</Link></>}>
                <button type="button" className="btn btn-outline-secondary d-inline-flex align-items-center gap-2" onClick={() => setJanela({ tipo: 'editar' })}><Icone nome="lapis" tamanho={16} /> Editar</button>
            </TituloPagina>
            <div className="d-flex flex-wrap gap-2 mb-3" style={{ marginTop: -12 }}>
                {contrato.ativo ? <span className="selo selo-ok">Ativo</span> : <span className="selo selo-erro">Inativo</span>}
                {contrato.unidade && <span className="selo">{contrato.unidade}</span>}
            </div>

            <div className="row g-4">
                <div className="col-lg-4">
                    <div className="card">
                        <div className="card-header d-flex align-items-center"><span className="flex-grow-1">Valor</span>
                            <button type="button" className="btn btn-sm btn-outline-secondary" onClick={() => abrir('reajuste')}>Reajustar</button>
                        </div>
                        <div className="card-body">
                            <div className="fs-3 fw-bold">{moeda(contrato.valor)}</div>
                            <div className="small text-muted">por data, hoje</div>
                            {contrato.valores.length > 1 && (
                                <ul className="list-unstyled small mt-3 mb-0">
                                    {contrato.valores.map((v, i) => <li key={v.a_partir}>{i === 0 ? 'Início' : `A partir de ${dataBr(v.a_partir)}`}: {moeda(v.valor)}</li>)}
                                </ul>
                            )}
                            {contrato.observacoes && <p className="small mt-3 mb-0 text-break">{contrato.observacoes}</p>}
                        </div>
                    </div>

                    {contrato.ativo && (
                        <form onSubmit={enviarMarcar} className="card mt-4" noValidate>
                            <div className="card-header">Marcar datas</div>
                            <div className="card-body">
                                <p className="small text-muted">Cada data gera uma ordem de serviço com vencimento no dia. Depois, gere a cobrança de cada uma.</p>
                                <div className="d-flex gap-2 align-items-start">
                                    <CampoData rotulo="Data" value={novaData} onChange={setNovaData} className="flex-grow-1" />
                                    <button type="button" className="btn btn-outline-primary" style={{ marginTop: 10 }} disabled={!novaData} onClick={adicionarData}>Adicionar</button>
                                </div>
                                {marcar.data.datas.length > 0 && (
                                    <div className="d-flex flex-wrap gap-2 mb-3">
                                        {marcar.data.datas.map((d) => (
                                            <span key={d} className="selo d-inline-flex align-items-center gap-1">{dataBr(d)}
                                                <button type="button" className="btn btn-link btn-sm p-0 lh-1" aria-label={`Tirar ${dataBr(d)}`} onClick={() => marcar.setData('datas', marcar.data.datas.filter((x) => x !== d))}>×</button>
                                            </span>
                                        ))}
                                    </div>
                                )}
                                {erroDatas && <div className="text-danger small mb-3">{erroDatas}</div>}
                                <Campo rotulo="Complemento na descrição (opcional)" value={marcar.data.complemento} onChange={(e) => marcar.setData('complemento', e.target.value)} erro={marcar.errors.complemento} maxLength={40} ajuda="Ex.: Casamento, Festa de fim de ano" />
                                <CampoValor opcional rotulo={`Valor só destas datas (vazio = ${moeda(contrato.valor)})`} value={marcar.data.valor} onChange={(v) => marcar.setData('valor', v)} erro={marcar.errors.valor} />
                                <button type="submit" className="btn btn-primary w-100" disabled={marcar.processing || marcar.data.datas.length === 0}>
                                    {marcar.data.datas.length > 1 ? `Gerar ${marcar.data.datas.length} ordens` : 'Gerar ordem'}
                                </button>
                            </div>
                        </form>
                    )}
                </div>

                {/* datas ao lado do valor; o valet (com a tabela do motorista) embaixo das datas */}
                <div className="col-lg-8">
                    <h2 className="fs-5 fw-semibold mb-2">Datas</h2>
                    <div className="card">
                        <div className="table-responsive">
                            <table className="table align-middle mb-0">
                                <thead><tr><th>Data</th><th>Ordem</th><th className="text-end">Valor</th><th>Situação</th><th>Cobrança</th><th /></tr></thead>
                                <tbody>
                                    {datas.length === 0 && <tr><td colSpan="6" className="text-center text-muted py-4">Nenhuma data marcada.</td></tr>}
                                    {datas.map((o) => {
                                        const [rotulo, classe] = SITUACAO[o.situacao] || [o.situacao, '']
                                        return (
                                            <tr key={o.id} className={o.situacao === 'cancelada' ? 'inativo' : undefined}>
                                                <td className="text-nowrap">{dataBr(o.data)}</td>
                                                <td>#{o.numero}{o.descricao !== contrato.descricao && <div className="small text-muted">{o.descricao}</div>}</td>
                                                <td className="text-end text-nowrap">{moeda(o.valor)}</td>
                                                <td><span className={`selo ${classe}`}>{rotulo}</span>{o.motivo && <div className="small text-muted">{o.motivo}</div>}</td>
                                                <td className="small">
                                                    {o.cobranca
                                                        ? <Link href={`/cobrancas/${o.cobranca.id}`}>Nº {o.cobranca.numero}</Link>
                                                        : '—'}
                                                    {o.cobranca && <div className="text-muted">vence {dataBr(o.cobranca.vencimento)} · {COBRANCA[o.cobranca.situacao] || o.cobranca.situacao}{o.cobranca.boleto ? ' · boleto' : ''}</div>}
                                                </td>
                                                <td className="text-end text-nowrap">
                                                    {o.situacao === 'aberta' && !o.cobranca && <button type="button" className="btn btn-sm btn-primary me-1" onClick={() => abrir('cobranca', o)}>Gerar cobrança</button>}
                                                    {o.situacao === 'aberta' && <button type="button" className="btn btn-sm btn-outline-danger" onClick={() => abrir('cancelar', o)}>Cancelar</button>}
                                                </td>
                                            </tr>
                                        )
                                    })}
                                </tbody>
                            </table>
                        </div>
                    </div>

                    {livres !== undefined && <div className="mt-4">
                        <Valet key={valet ? `v${valet.id}` : 'sem'} contrato={contrato} valet={valet} livres={livres} />
                    </div>}
                </div>
            </div>

            <Janela aberta={janela?.tipo === 'cobranca'} titulo={`Gerar cobrança · ${janela?.ordem ? dataBr(janela.ordem.data) : ''}`} rotuloOk="Gerar cobrança" onFechar={fechar} onEnviar={enviarJanela} ocupado={acao.processing}>
                <p className="small">Cobrança só da ordem #{janela?.ordem?.numero} ({moeda(janela?.ordem?.valor)}). Depois, na tela da cobrança, dá para emitir o boleto ou o Pix.</p>
                <CampoData rotulo="Vencimento" value={acao.data.vencimento} onChange={(v) => acao.setData('vencimento', v)} erro={acao.errors.vencimento || acao.errors.ordem || acao.errors.competencia || acao.errors.cliente} />
            </Janela>
            <Janela aberta={janela?.tipo === 'cancelar'} titulo={`Cancelar a data ${janela?.ordem ? dataBr(janela.ordem.data) : ''}`} rotuloOk="Cancelar a data" perigo onFechar={fechar} onEnviar={enviarJanela} ocupado={acao.processing}>
                <p className="small">A ordem #{janela?.ordem?.numero} é cancelada{janela?.ordem?.cobranca ? ' junto com a cobrança dela' : ''}. Nada é apagado: fica o motivo.</p>
                <Campo rotulo="Motivo" value={acao.data.motivo} onChange={(e) => acao.setData('motivo', e.target.value)} erro={acao.errors.motivo} maxLength={200} />
            </Janela>
            <Janela aberta={janela?.tipo === 'reajuste'} titulo="Reajustar o valor" onFechar={fechar} onEnviar={enviarJanela} ocupado={acao.processing}>
                <p className="small">Vale para as datas a partir do dia escolhido. Ordens já geradas não mudam.</p>
                <CampoValor rotulo="Novo valor (por data)" value={acao.data.valor} onChange={(v) => acao.setData('valor', v)} erro={acao.errors.valor} />
                <CampoData rotulo="A partir de" value={acao.data.a_partir} onChange={(v) => acao.setData('a_partir', v)} erro={acao.errors.a_partir} />
            </Janela>
            <Janela aberta={janela?.tipo === 'editar'} titulo="Editar contrato" onFechar={fechar} onEnviar={enviarJanela} ocupado={editar.processing}>
                <Campo rotulo="Descrição" value={editar.data.descricao} onChange={(e) => editar.setData('descricao', e.target.value)} erro={editar.errors.descricao} maxLength={60} ajuda="Vale para as próximas datas; as ordens já geradas ficam com a descrição antiga." />
                <Campo as="select" rotulo="Unidade" value={editar.data.unidade_id} onChange={(e) => editar.setData('unidade_id', e.target.value)} erro={editar.errors.unidade_id}>
                    {unidades.map((u) => <option key={u.id} value={u.id}>{u.nome}</option>)}
                </Campo>
                <Campo as="textarea" style={{ height: 80 }} rotulo="Observações" value={editar.data.observacoes} onChange={(e) => editar.setData('observacoes', e.target.value)} erro={editar.errors.observacoes} maxLength={500} />
                <div className="form-check">
                    <input className="form-check-input" type="checkbox" id="contrato-ativo" checked={editar.data.ativo} onChange={(e) => editar.setData('ativo', e.target.checked)} />
                    <label className="form-check-label" htmlFor="contrato-ativo">Contrato ativo (inativo não deixa marcar datas)</label>
                </div>
            </Janela>
        </div>
    )
}
