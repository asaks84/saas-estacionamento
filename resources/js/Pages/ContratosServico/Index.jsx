import { Link } from '@inertiajs/react'
import { data, moeda } from '../../lib/formato'
import TituloPagina from '../../Components/TituloPagina'
import Icone from '../../Components/Icone'

/** Contratos de serviço fixo: valor combinado com um cliente; cada data marcada vira uma ordem. */
export default function ContratosServicoIndex({ contratos }) {
    return (
        <div className="pagina">
            <TituloPagina titulo="Contratos de serviço" descricao="Valor combinado com um cliente, sem veículo (ex.: taxa do restaurante pelo valet). Cada data marcada gera uma ordem de serviço, cobrada à parte.">
                <Link href="/contratos-servico/novo" className="btn btn-primary d-inline-flex align-items-center gap-2"><Icone nome="mais" /> Novo contrato</Link>
            </TituloPagina>
            <div className="card">
                <div className="table-responsive">
                    <table className="table table-hover align-middle">
                        <thead><tr><th>Cliente</th><th>Contrato</th><th className="text-end">Valor</th><th>Próxima data</th><th>Em aberto</th><th>Situação</th></tr></thead>
                        <tbody>
                            {contratos.length === 0 && <tr><td colSpan="6" className="text-center text-muted py-4">Nenhum contrato de serviço.</td></tr>}
                            {contratos.map((c) => (
                                <tr key={c.id} className={c.ativo ? undefined : 'inativo'}>
                                    <td><Link href={`/clientes/${c.cliente_id}`}>{c.cliente}</Link></td>
                                    <td><Link href={`/contratos-servico/${c.id}`} className="fw-semibold">{c.descricao}</Link>{c.unidade && <div className="small text-muted">{c.unidade}</div>}</td>
                                    <td className="text-end text-nowrap">{moeda(c.valor)}</td>
                                    <td>{c.proxima ? data(c.proxima) : '—'}</td>
                                    <td>{c.abertas > 0 ? <span className="selo selo-aviso">{c.abertas} ordem(ns)</span> : '—'}</td>
                                    <td>{c.ativo ? <span className="selo selo-ok">Ativo</span> : <span className="selo">Inativo</span>}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    )
}
