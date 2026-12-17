import { Link, useForm } from '@inertiajs/react'
import { useState } from 'react'
import TituloPagina from '../../Components/TituloPagina'
import Campo from '../../Components/Campo'
import CampoValor from '../../Components/CampoValor'
import BuscaCliente from '../../Components/BuscaCliente'

/** Novo contrato de serviço fixo: cliente, descrição, unidade e valor combinado. */
export default function ContratoServicoForm({ cliente: clienteInicial, unidades }) {
    const [cliente, setCliente] = useState(clienteInicial || null)
    const { data, setData, post, processing, errors } = useForm({
        cliente_id: clienteInicial?.id || '', descricao: '', unidade_id: unidades.length === 1 ? unidades[0].id : '', valor: '', observacoes: '',
    })

    function salvar(e) {
        e.preventDefault()
        post('/contratos-servico')
    }

    return (
        <div className="estreito">
            <TituloPagina titulo="Novo contrato de serviço" descricao="Depois de salvar, marque as datas: cada data gera uma ordem de serviço com este valor." />
            <form onSubmit={salvar} className="card" noValidate>
                <div className="card-body">
                    <label className="form-label fw-semibold">Cliente</label>
                    {cliente
                        ? <div className="d-flex align-items-center gap-2 mb-3"><strong>{cliente.nome}</strong><button type="button" className="btn btn-link btn-sm" onClick={() => { setCliente(null); setData('cliente_id', '') }}>trocar</button></div>
                        : <div className="mb-3"><BuscaCliente placeholder="Buscar o cliente (ex.: o restaurante)" onEscolher={(c) => { setCliente(c); setData('cliente_id', c.id) }} /></div>}
                    {errors.cliente_id && <div className="text-danger small mb-3" style={{ marginTop: -8 }}>{errors.cliente_id}</div>}

                    <Campo rotulo="Descrição (aparece na ordem, na cobrança e na nota)" value={data.descricao} onChange={(e) => setData('descricao', e.target.value)} erro={errors.descricao} maxLength={60} ajuda="Ex.: Valet – Restaurante Mar Azul" />
                    <div className="row g-2">
                        <div className="col-sm-6">
                            <Campo as="select" rotulo="Unidade" value={data.unidade_id} onChange={(e) => setData('unidade_id', e.target.value)} erro={errors.unidade_id}>
                                <option value="">A do meu usuário</option>
                                {unidades.map((u) => <option key={u.id} value={u.id}>{u.nome}</option>)}
                            </Campo>
                        </div>
                        <div className="col-sm-6"><CampoValor rotulo="Valor combinado (por data)" value={data.valor} onChange={(v) => setData('valor', v)} erro={errors.valor} /></div>
                    </div>
                    <Campo as="textarea" style={{ height: 80 }} rotulo="Observações (opcional)" value={data.observacoes} onChange={(e) => setData('observacoes', e.target.value)} erro={errors.observacoes} maxLength={500} />
                </div>
                <div className="card-footer d-flex gap-2 justify-content-end">
                    <Link href={cliente ? `/clientes/${cliente.id}` : '/contratos-servico'} className="btn btn-outline-secondary">Cancelar</Link>
                    <button type="submit" className="btn btn-primary" disabled={processing}>Salvar contrato</button>
                </div>
            </form>
        </div>
    )
}
