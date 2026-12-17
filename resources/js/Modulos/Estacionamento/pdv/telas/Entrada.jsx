import { Icone, TopoEtapa } from '@/pdv/visual'

/** modalidades (Cruzeiro, Valet…) que têm opções em algum tamanho, na ordem da gestão */
export function modalidadesDe(opcoes) {
    const vistas = new Map()
    for (const t of opcoes?.tipos || []) for (const m of t.modalidades || []) if (!vistas.has(m.id)) vistas.set(m.id, m)
    return [...vistas.values()]
}

/** Entrada pelo Início: estadia, lavagem ou uma modalidade de preço fechado */
export default function Entrada({ opcoes, onVoltar, onEstadia, onLavagem, onModalidade }) {
    // PDV completo: valet (modalidade com tag) fica oculto; a entrada dele é só no aparelho em modo valet
    const modalidades = modalidadesDe(opcoes).filter((m) => !m.pede_identificador)
    return (
        <div>
            <TopoEtapa titulo="Entrada" onVoltar={onVoltar} />
            <h2 className="h4 fw-bold text-center my-4">O que o carro vai fazer?</h2>
            <div className="d-flex flex-column gap-3">
                <button type="button" className="pdv-escolha" onClick={onEstadia}>
                    <span className="pdv-cartao-icone"><Icone nome="carro" tamanho={40} /></span>
                    <span><strong>Estadia</strong><span className="pdv-escolha-legenda">Por hora ou diária</span></span>
                </button>
                <button type="button" className="pdv-escolha" onClick={onLavagem}>
                    <span className="pdv-cartao-icone"><Icone nome="gota" tamanho={38} /></span>
                    <span><strong>Lavagem</strong><span className="pdv-escolha-legenda">Serviço, adicionais e celular</span></span>
                </button>
                {modalidades.map((m) => {
                    const n = new Set((opcoes.tipos || []).flatMap((t) => (t.modalidades || []).filter((x) => x.id === m.id).flatMap((x) => x.opcoes.map((p) => p.nome)))).size
                    return (
                        <button key={m.id} type="button" className="pdv-escolha" onClick={() => onModalidade(m.id)}>
                            <span className="pdv-cartao-icone"><Icone nome="relogio" tamanho={36} /></span>
                            <span><strong>{m.nome}</strong><span className="pdv-escolha-legenda">Preço fechado · {n} {n === 1 ? 'opção' : 'opções'}</span></span>
                        </button>
                    )
                })}
            </div>
            <p className="small text-muted text-center mt-4">Carro que já está no pátio e pede lavagem: escolha Lavagem; o PDV pergunta o que fazer com a estadia.</p>
        </div>
    )
}
