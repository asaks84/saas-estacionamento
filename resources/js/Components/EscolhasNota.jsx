import Campo from './Campo'
import { moeda } from '../lib/formato'
import { cpfCnpj } from '../lib/mascaras'

const pct = (v) => `${Number(v).toFixed(2).replace('.', ',')}%`

/**
 * Escolhas de um cliente na NFS-e (o padrão vem do cadastro dele): declarar os dados do cliente, ISSQN retido pelo
 * tomador e retenção de tributos federais (só aparece com retenção na configuração). Mostra a prévia dos valores.
 * esc = { identificar, retido, retem_federal, outro, outro_documento, outro_nome }: outro = dados de nota diferentes do cadastro
 */
export default function EscolhasNota({ cliente: c, valor, esc, setEsc, retFederal, aliquota }) {
    const iss = esc.retido && aliquota ? Math.round(valor * Number(aliquota.iss)) / 100 : 0
    const fed = esc.retem_federal ? Math.round(valor * retFederal) / 100 : 0
    const linha = (r, v, forte) => <div className={`d-flex justify-content-between border-bottom py-1${forte ? ' fw-semibold' : ''}`}><span>{r}</span><span>{v}</span></div>
    const caixa = (k, rotulo, ajuda, desligado, aoMudar) => (
        <div className="form-check mb-2">
            <input className="form-check-input" type="checkbox" id={`esc-${k}-${c.id}`} checked={!!esc[k]} disabled={desligado}
                onChange={(e) => (aoMudar ? aoMudar(e.target.checked) : setEsc({ ...esc, [k]: e.target.checked }))} />
            <label className="form-check-label" htmlFor={`esc-${k}-${c.id}`}>{rotulo}</label>
            <div className="form-text">{ajuda}</div>
        </div>
    )
    return (
        <>
            {caixa('identificar', 'Declarar os dados do tomador na nota',
                'Desmarcado, a nota sai como “Tomador/Adquirente não informado”.',
                false, (v) => setEsc({ ...esc, identificar: v, outro: v && (esc.outro || !c.pode_identificar), retido: v && esc.retido, retem_federal: v && esc.retem_federal }))}
            {esc.identificar && (
                <div className="ms-4 mb-2">
                    <div className="form-check">
                        <input className="form-check-input" type="checkbox" id={`esc-mesmo-${c.id}`} checked={!esc.outro} disabled={!c.pode_identificar}
                            onChange={(e) => setEsc({ ...esc, outro: !e.target.checked, retido: e.target.checked && esc.retido })} />
                        <label className="form-check-label" htmlFor={`esc-mesmo-${c.id}`}>Dados de nota fiscal: mesmo do cadastro</label>
                        <div className="form-text mt-0">{c.pode_identificar ? `${c.nome} · ${c.documento}` : 'Sem CPF/CNPJ válido no cadastro: digite os dados da nota.'}</div>
                    </div>
                    {esc.outro && (
                        <div className="row g-2 mt-1">
                            <div className="col-sm-5"><Campo rotulo="CPF/CNPJ da nota" inputMode="numeric" value={cpfCnpj(esc.outro_documento || '')} onChange={(e) => setEsc({ ...esc, outro_documento: e.target.value })} /></div>
                            <div className="col-sm-7"><Campo rotulo="Nome completo" maiusculas maxLength={150} value={esc.outro_nome || ''} onChange={(e) => setEsc({ ...esc, outro_nome: e.target.value })} /></div>
                        </div>
                    )}
                </div>
            )}
            {caixa('retido', 'ISSQN retido pelo tomador',
                esc.outro ? 'Com outros dados de nota não há retenção (pede o endereço do cliente).'
                    : c.pode_reter ? 'Quando o cliente recolhe o ISS no lugar do Local e desconta do pagamento.' : 'Para reter, o cliente precisa de CPF/CNPJ e endereço completo no município (cadastro do cliente).',
                !c.pode_reter || !esc.identificar || esc.outro)}
            {retFederal > 0 && caixa('retem_federal', 'Retenção de tributos federais',
                `Tipo e alíquotas da configuração (${pct(retFederal)}). Marque quando este cliente é obrigado a reter.`, !esc.identificar)}
            {(iss > 0 || fed > 0) && (
                <div className="small">
                    {iss > 0 && linha(`ISSQN retido (${pct(aliquota.iss)})`, moeda(iss))}
                    {fed > 0 && linha(`Tributos federais retidos (${pct(retFederal)})`, moeda(fed))}
                    {linha('Valor líquido da NFS-e', moeda(valor - iss - fed), true)}
                </div>
            )}
        </>
    )
}

/** as escolhas do cliente em etiquetas, para a lista */
export function EtiquetasNota({ esc, retFederal }) {
    return (
        <span className="d-inline-flex flex-wrap gap-1">
            <span className={`selo ${esc.identificar ? 'selo-info' : ''}`}>{esc.identificar ? 'com dados' : 'sem dados'}</span>
            {esc.identificar && esc.outro && <span className="selo selo-info">nota em nome de {esc.outro_nome || '…'}</span>}
            {esc.retido && <span className="selo selo-aviso">ISS retido</span>}
            {retFederal > 0 && esc.retem_federal && <span className="selo selo-aviso">retenção federal</span>}
        </span>
    )
}

/** escolhas iniciais de um cliente (do cadastro): dados de nota diferentes do cadastro vêm preenchidos */
export function escInicial(c, retFederal) {
    return {
        identificar: c.identificar, retido: c.retido && c.pode_reter && !c.nf_documento, retem_federal: retFederal > 0 && c.federal && c.identificar,
        outro: !!c.nf_documento || (c.identificar && !c.pode_identificar), outro_documento: c.nf_documento || '', outro_nome: c.nf_nome || '',
    }
}

/** o que vai para /notas-fiscais/emitir: outros dados de nota seguem como tomador digitado */
export function paraEnvio(esc) {
    const outro = esc.identificar && esc.outro
    return { identificar: !!esc.identificar, retido: !!esc.retido && !outro, retem_federal: !!esc.retem_federal, avulso_documento: outro ? esc.outro_documento : '', avulso_nome: outro ? esc.outro_nome : '' }
}
