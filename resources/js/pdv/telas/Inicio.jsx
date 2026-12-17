import { useCallback, useEffect, useState } from 'react'
import { api } from '../api'
import { Icone, TopoInicio } from '../visual'
import { modulosLigados } from '../modulos'

// cartão da base: o caixa é de todos os ramos
const CAIXA = { tela: 'caixa', icone: 'carteira', titulo: 'Caixa', legenda: 'Receber conta, retirada, fechar' }

/**
 * Início (8.8): atalhos e cartões de cada módulo de ramo ligado (no Estacionamento: Entrada, Saída, Estadia, Lavagem), Caixa, impressão e aparelho.
 * Modo do aparelho (eu.modo, ligado na gestão em Aparelhos; no Estacionamento, o valet): o módulo mostra só o que vale
 * naquele modo (INICIO pode ser uma função do aparelho) e o caixa é o próprio do modo.
 */
export default function Inicio({ eu, irPara }) {
    const [resumo, setResumo] = useState(null)
    const carregar = useCallback(() => api('GET', '/inicio').then(setResumo).catch(() => { /* sem números: os botões funcionam igual */ }), [])
    useEffect(() => {
        carregar()
        const t = setInterval(carregar, 60000)
        return () => clearInterval(t)
    }, [carregar])

    const modo = eu.modo
    const inicios = modulosLigados(eu).map((m) => (typeof m.INICIO === 'function' ? m.INICIO(eu) : m.INICIO) || {})
    const atalhos = inicios.flatMap((i) => i.atalhos || [])
    const cartoes = inicios.flatMap((i) => i.cartoes || [])
    const caixa = modo ? { ...CAIXA, titulo: `Caixa do ${modo.nome}`, legenda: 'Separado do balcão: retirada, fechar' } : CAIXA
    return (
        <div className="pdv-inicio">
            <TopoInicio eu={eu} caixa={resumo ? resumo.caixa : undefined} />
            <div className="pdv-inicio-corpo">
                {modo && <div className="alert aviso-neutro py-2 small mb-3"><strong>Modo {modo.nome}</strong> · este aparelho só faz o {modo.nome}. Para mudar, a gestão troca em Configurações › Aparelhos.</div>}
                {atalhos.length > 0 && (
                    <div className="pdv-atalhos">
                        {atalhos.map((a) => (
                            <button key={a.tela} type="button" className={`pdv-atalho${a.contorno ? ' pdv-atalho-contorno' : ''}`} onClick={() => irPara(a.tela)}>
                                <Icone nome={a.icone} tamanho={30} espessura={a.espessura} />
                                <span><span className="pdv-atalho-titulo">{a.titulo}</span><span className="pdv-atalho-legenda">{a.legenda}</span></span>
                            </button>
                        ))}
                    </div>
                )}

                <div className="pdv-cartoes">
                    {[...cartoes, caixa].map((c) => {
                        const n = c.numero?.(resumo)
                        return (
                            <button key={c.tela} type="button" className="pdv-cartao" onClick={() => irPara(c.tela)}>
                                <span className="pdv-cartao-icone"><Icone nome={c.icone} tamanho={c.tamanho ?? 28} /></span>
                                <span className="pdv-cartao-texto"><strong>{c.titulo}</strong><span>{c.legenda}</span></span>
                                {n ? <span className="pdv-numero">{n}</span> : <Icone nome="seta" tamanho={20} espessura={2.4} className="pdv-seta" />}
                            </button>
                        )
                    })}
                </div>

                <div className="pdv-lista">
                    <button type="button" onClick={() => irPara('impressao')}><Icone nome="impressora" tamanho={22} />Impressão</button>
                    <button type="button" onClick={() => irPara('aparelho')}><Icone nome="celular" tamanho={22} />Este aparelho<span className="pdv-lista-extra">tema, PIN</span></button>
                </div>
            </div>
        </div>
    )
}
