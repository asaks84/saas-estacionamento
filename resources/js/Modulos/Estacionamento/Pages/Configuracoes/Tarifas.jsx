import { Link, router, useForm } from '@inertiajs/react'
import { useState } from 'react'
import AbasConfiguracoes from '@/Components/AbasConfiguracoes'
import TituloPagina from '@/Components/TituloPagina'
import Icone from '@/Components/Icone'
import { data as fData } from '@/lib/formato'

const SELO = { vigente: ['selo-ok', 'Vigente'], futura: ['selo-aviso', 'Futura'], encerrada: ['', 'Encerrada'] }

function TabelaTarifas({ tarifas, vazio }) {
    return (
        <div className="table-responsive">
            <table className="table table-hover align-middle mb-0">
                <thead><tr><th>Tabela</th><th>Tipos</th><th className="d-none d-lg-table-cell">Regras</th><th>Vale</th><th /></tr></thead>
                <tbody>
                    {tarifas.length === 0 && <tr><td colSpan="5" className="text-center text-muted py-4">{vazio}</td></tr>}
                    {tarifas.map((t) => {
                        const [classe, rotulo] = SELO[t.situacao]
                        return (
                            <tr key={t.id} className={t.situacao === 'encerrada' ? 'inativo' : undefined}>
                                <td><span className="fw-semibold">{t.nome}</span>{t.unidade && <span className="d-block small text-muted">Só na unidade {t.unidade}</span>}</td>
                                <td className="small">{t.tipos.join(', ') || <span className="text-danger">nenhum tipo</span>}</td>
                                <td className="d-none d-lg-table-cell small text-muted">{t.resumo}</td>
                                <td className="small text-nowrap">
                                    <span className={`selo ${classe}`}>{rotulo}</span>
                                    <span className="d-block text-muted">{t.vigencia_inicio <= '2000-01-01' ? 'desde sempre' : `de ${fData(t.vigencia_inicio)}`}{t.vigencia_fim ? ` até ${fData(t.vigencia_fim)}` : ''}</span>
                                </td>
                                <td className="text-end text-nowrap">
                                    {t.situacao !== 'encerrada' && <Link href={`/configuracoes/tarifas/nova?copiar=${t.id}`} className="btn btn-sm btn-outline-secondary me-1">Reajustar</Link>}
                                    <Link href={`/configuracoes/tarifas/${t.id}`} className="btn btn-sm btn-outline-secondary" aria-label={`Editar ${t.nome}`}><Icone nome="lapis" tamanho={16} /></Link>
                                </td>
                            </tr>
                        )
                    })}
                </tbody>
            </table>
        </div>
    )
}

function Modalidade({ m, tarifas }) {
    const [editando, setEditando] = useState(false)
    // valet de contrato de serviço: nome, tabela e ligar/desligar ficam na tela do contrato
    if (m.contrato) {
        return (
            <div className={`card mb-3${m.ativa ? '' : ' opacity-75'}`}>
                <div className="card-header d-flex flex-wrap align-items-center gap-2">
                    <span className="fw-semibold">{m.nome}</span>
                    {!m.ativa && <span className="selo">Desligado</span>}
                    <span className="selo">Valet de contrato</span>
                    <span className="ms-auto small text-muted">Configurado no contrato</span>
                    <Link href={`/contratos-servico/${m.contrato.id}`} className="btn btn-sm btn-outline-primary">{m.contrato.nome}</Link>
                </div>
                <TabelaTarifas tarifas={tarifas} vazio="Sem tabela: crie a tabela na tela do contrato." />
            </div>
        )
    }
    const { data, setData, put, processing, errors } = useForm({ nome: m.nome, ordem: m.ordem, ativa: m.ativa, pede_identificador: !!m.pede_identificador, aceita_parcial: !!m.aceita_parcial })
    return (
        <div className={`card mb-3${m.ativa ? '' : ' opacity-75'}`}>
            <div className="card-header d-flex flex-wrap align-items-center gap-2">
                {editando ? (
                    <form className="d-flex flex-wrap align-items-start gap-2 flex-grow-1" onSubmit={(e) => { e.preventDefault(); put(`/configuracoes/modalidades/${m.id}`, { preserveScroll: true, onSuccess: () => setEditando(false) }) }}>
                        <div>
                            <input className={`form-control form-control-sm${errors.nome ? ' is-invalid' : ''}`} value={data.nome} maxLength={40} onChange={(e) => setData('nome', e.target.value)} aria-label="Nome da modalidade" />
                            {errors.nome && <div className="invalid-feedback">{errors.nome}</div>}
                        </div>
                        <input type="number" className="form-control form-control-sm" style={{ width: 80 }} min="0" value={data.ordem} onChange={(e) => setData('ordem', e.target.value)} aria-label="Ordem no PDV" title="Ordem no PDV" />
                        <div className="form-check form-switch pt-1"><input className="form-check-input" type="checkbox" id={`mod-${m.id}`} checked={data.ativa} onChange={(e) => setData('ativa', e.target.checked)} />
                            <label className="form-check-label small" htmlFor={`mod-${m.id}`}>Ativa</label></div>
                        <div className="form-check form-switch pt-1" title="Valet: a entrada pede o número da tag colocada no carro; placa e tamanho ficam opcionais">
                            <input className="form-check-input" type="checkbox" id={`mod-id-${m.id}`} checked={data.pede_identificador} onChange={(e) => setData('pede_identificador', e.target.checked)} />
                            <label className="form-check-label small" htmlFor={`mod-id-${m.id}`}>Pede identificador (valet)</label></div>
                        {!data.pede_identificador && <div className="form-check form-switch pt-1" title="Ex.: Cruzeiro: o cliente pode pagar só uma parte na entrada e o resto na saída">
                            <input className="form-check-input" type="checkbox" id={`mod-parte-${m.id}`} checked={data.aceita_parcial} onChange={(e) => setData('aceita_parcial', e.target.checked)} />
                            <label className="form-check-label small" htmlFor={`mod-parte-${m.id}`}>Aceita parte na entrada</label></div>}
                        <button className="btn btn-sm btn-primary" disabled={processing}>Salvar</button>
                        <button type="button" className="btn btn-sm btn-outline-secondary" onClick={() => setEditando(false)}>Cancelar</button>
                    </form>
                ) : (
                    <>
                        <span className="fw-semibold">{m.nome}</span>
                        {!m.ativa && <span className="selo">Inativa</span>}
                        {m.pede_identificador && <span className="selo" title="A entrada pede o número da tag colocada no carro">Pede identificador</span>}
                        {m.aceita_parcial && !m.pede_identificador && <span className="selo" title="O cliente pode pagar só uma parte na entrada">Aceita parte na entrada</span>}
                        <span className="ms-auto" />
                        <Link href={`/configuracoes/tarifas/nova?modalidade=${m.id}`} className="btn btn-sm btn-outline-primary d-inline-flex align-items-center gap-1"><Icone nome="mais" tamanho={16} /> Tabela</Link>
                        <button type="button" className="btn btn-sm btn-outline-secondary" onClick={() => setEditando(true)} aria-label={`Editar ${m.nome}`}><Icone nome="lapis" tamanho={16} /></button>
                        {m.tarifas_count === 0 && <button type="button" className="btn btn-sm btn-outline-secondary" aria-label={`Excluir ${m.nome}`}
                            onClick={() => router.delete(`/configuracoes/modalidades/${m.id}`, { preserveScroll: true })}><Icone nome="lixeira" tamanho={16} /></button>}
                    </>
                )}
            </div>
            <TabelaTarifas tarifas={tarifas} vazio="Sem tabela: a modalidade não aparece no PDV até ter uma tabela com opções." />
        </div>
    )
}

export default function Tarifas({ tarifas, modalidades = [] }) {
    const novo = useForm({ nome: '', ativa: true })
    const normais = tarifas.filter((t) => !t.modalidade_id)
    // inativas ficam numa seção fechada no fim: a lista principal mostra só o que está em uso
    const ativas = modalidades.filter((m) => m.ativa)
    const inativas = modalidades.filter((m) => !m.ativa)
    const [verInativas, setVerInativas] = useState(false)
    return (
        <div className="pagina">
            <AbasConfiguracoes />
            <TituloPagina titulo="Tabelas de estadia" descricao="Quanto se cobra pelo tempo no pátio, por tipo de veículo. Reajuste = nova versão com data de início; até lá, vale a atual.">
                <Link href="/configuracoes/tarifas/nova" className="btn btn-primary d-inline-flex align-items-center gap-2"><Icone nome="mais" /> Nova tabela</Link>
            </TituloPagina>
            <div className="card mb-4">
                <div className="card-header fw-semibold">Estadia (por hora e diária)</div>
                <TabelaTarifas tarifas={normais} vazio="Nenhuma tabela." />
            </div>

            <h2 className="fs-5 fw-semibold mb-1">Modalidades de preço fechado</h2>
            <p className="small text-muted">Cruzeiro, Viagem, Valet… Cada modalidade vira um botão na Entrada do PDV e mostra as opções da tabela dela (ex.: 3 noites, 7 noites; ou um valet por comércio).
                O preço vale mesmo saindo antes; passando do limite, o excedente é cobrado pela tabela da Estadia.</p>
            {ativas.map((m) => <Modalidade key={m.id} m={m} tarifas={tarifas.filter((t) => t.modalidade_id === m.id)} />)}
            <form className="card" onSubmit={(e) => { e.preventDefault(); novo.post('/configuracoes/modalidades', { preserveScroll: true, onSuccess: () => novo.reset() }) }}>
                <div className="card-body">
                    <div className="row g-2 align-items-start">
                        <div className="col-sm-8">
                            <input className={`form-control${novo.errors.nome ? ' is-invalid' : ''}`} placeholder="Nova modalidade (ex.: Cruzeiro, Viagem, Valet)" maxLength={40} value={novo.data.nome} onChange={(e) => novo.setData('nome', e.target.value)} aria-label="Nome da nova modalidade" />
                            {novo.errors.nome && <div className="invalid-feedback">{novo.errors.nome}</div>}
                        </div>
                        <div className="col-sm-4 d-grid"><button className="btn btn-outline-primary" disabled={novo.processing}>Adicionar modalidade</button></div>
                    </div>
                </div>
            </form>

            {inativas.length > 0 && (
                <div className="mt-4">
                    <button type="button" className="btn btn-link px-0 text-decoration-none d-inline-flex align-items-center gap-1" aria-expanded={verInativas} onClick={() => setVerInativas(!verInativas)}>
                        {verInativas ? '▾' : '▸'} Inativas ({inativas.length})
                    </button>
                    {verInativas && (
                        <>
                            <p className="small text-muted">Fora do PDV. O histórico (tickets e ordens) continua com o nome e o valor da época. Para voltar a usar, abra o lápis e ligue "Ativa".</p>
                            {inativas.map((m) => <Modalidade key={m.id} m={m} tarifas={tarifas.filter((t) => t.modalidade_id === m.id)} />)}
                        </>
                    )}
                </div>
            )}
        </div>
    )
}
