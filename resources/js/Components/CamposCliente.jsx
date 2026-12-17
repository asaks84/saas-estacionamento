import { useState } from 'react'
import Campo from './Campo'
import CampoData from './CampoData'
import { cep as mCep, cpfCnpj, telefone } from '../lib/mascaras'

/** Campos de cliente (usados no cadastro, na edição e na aprovação da fila). Busca o endereço pelo CEP. */
/** largo: tela inteira (campos lado a lado em telas grandes); sem largo: caixa estreita (cadastro público) */
/** obrigatorios: nomes dos campos que levam o * no rótulo (iguais às regras do servidor daquela tela) */
export default function CamposCliente({ data, setData, errors, mostrarExtras = true, largo = false, obrigatorios = [] }) {
    const lg = (n) => (largo ? ` col-xl-${n}` : '')
    const [buscandoCep, setBuscandoCep] = useState(false)

    function buscarCep(valor) {
        const d = valor.replace(/\D/g, '')
        if (d.length !== 8) return
        setBuscandoCep(true)
        fetch(`https://viacep.com.br/ws/${d}/json/`)
            .then((r) => r.json())
            .then((e) => {
                if (e.erro) return
                setData((atual) => ({
                    ...atual,
                    logradouro: (e.logradouro || atual.logradouro || '').toUpperCase(),
                    bairro: (e.bairro || atual.bairro || '').toUpperCase(),
                    cidade: (e.localidade || atual.cidade || '').toUpperCase(),
                    uf: e.uf || atual.uf,
                }))
            })
            .catch(() => {})
            .finally(() => setBuscandoCep(false))
    }

    const cnpj = (data.documento || '').replace(/\D/g, '').length === 14
    const campo = (nome) => ({ value: data[nome] ?? '', erro: errors[nome], obrigatorio: obrigatorios.includes(nome), onChange: (e) => setData(nome, e.target.value) })

    return (
        <>
            <div className="row g-2">
                <div className={`col-sm-5${lg(3)}`}><Campo rotulo="CPF ou CNPJ" inputMode="numeric" {...campo('documento')} value={cpfCnpj(data.documento)} /></div>
                <div className={`col-sm-7${lg(5)}`}><Campo rotulo={cnpj ? 'Razão social' : 'Nome completo'} maiusculas maxLength={100} {...campo('nome')} /></div>
                {cnpj && data.nome_fantasia !== undefined && (
                    <div className={`col-sm-12${lg(4)}`}><Campo rotulo="Nome fantasia" maiusculas maxLength={100} {...campo('nome_fantasia')} ajuda="Opcional. Aparece nas listas e entra nas buscas; a nota e o boleto saem com a razão social." /></div>
                )}
                <div className={`col-sm-4${lg(4)}`}><Campo rotulo="Celular (WhatsApp)" inputMode="tel" {...campo('celular')} value={telefone(data.celular)} /></div>
                <div className={`col-sm-4${lg(3)}`}><Campo rotulo="Telefone" inputMode="tel" {...campo('telefone')} value={telefone(data.telefone)} /></div>
                <div className={`col-sm-4${lg(5)}`}><Campo rotulo="E-mail" type="email" maxLength={120} {...campo('email')} /></div>
                <div className={`col-sm-4${lg(4)}`}>
                    <Campo rotulo={buscandoCep ? 'CEP (buscando…)' : 'CEP'} inputMode="numeric" {...campo('cep')} value={mCep(data.cep)}
                        onChange={(e) => { setData('cep', e.target.value); buscarCep(e.target.value) }} />
                </div>
                <div className={`col-sm-8${lg(6)}`}><Campo rotulo="Endereço" maiusculas maxLength={100} {...campo('logradouro')} /></div>
                <div className={`col-4 col-sm-3${lg(2)}`}><Campo rotulo="Número" maiusculas maxLength={10} {...campo('numero')} /></div>
                <div className={`col-8 col-sm-9${lg(4)}`}><Campo rotulo="Complemento" maiusculas maxLength={80} {...campo('complemento')} /></div>
                <div className={`col-sm-5${lg(5)}`}><Campo rotulo="Bairro" maiusculas maxLength={60} {...campo('bairro')} /></div>
                <div className={`col-8 col-sm-5${lg(5)}`}><Campo rotulo="Cidade" maiusculas maxLength={60} {...campo('cidade')} /></div>
                <div className={`col-4 col-sm-2${lg(2)}`}><Campo rotulo="UF" maxLength={2} {...campo('uf')} value={(data.uf || '').toUpperCase()} /></div>
            </div>
            {mostrarExtras && (
                <>
                    <div className="row g-2">
                        <div className={`col-sm-6${lg(2)}`}>
                            <Campo rotulo="Dia de vencimento" type="number" min="1" max="31" {...campo('dia_vencimento')}
                                ajuda="Dia 31 vira o último dia do mês." />
                        </div>
                        <div className={`col-sm-6${lg(2)}`}>
                            <CampoData rotulo="Cliente desde" value={data.cliente_desde} erro={errors.cliente_desde} onChange={(v) => setData('cliente_desde', v)} />
                        </div>
                        <div className={largo ? 'col-xl-8' : 'col-12'}><Campo as="textarea" rotulo="Observações" style={{ height: 80 }} maxLength={500} {...campo('observacoes')}
                            ajuda="Só o que ajuda no atendimento. Não anote saúde, religião, conflitos pessoais nem dados de outras pessoas (LGPD)." /></div>
                    </div>
                    <div className="form-check form-switch">
                        <input className="form-check-input" type="checkbox" role="switch" id="nao_recebe_avisos"
                            checked={!!data.nao_recebe_avisos} onChange={(e) => setData('nao_recebe_avisos', e.target.checked)} />
                        <label className="form-check-label" htmlFor="nao_recebe_avisos">Não enviar avisos de cobrança (WhatsApp)</label>
                    </div>
                    {data.nf_tomador !== undefined && (
                        <fieldset className="border rounded p-3 mt-3">
                            <legend className="float-none w-auto px-2 fs-6 mb-0">Nota fiscal (NFS-e)</legend>
                            <p className="small text-muted mb-2">Como sai a nota deste cliente. Na hora de emitir dá para mudar.</p>
                            {[
                                ['nf_tomador', 'Emitir com os dados do tomador (nome e CPF/CNPJ deste cliente)', 'Desligado, a nota sai sem tomador.'],
                                ['nf_iss_retido', 'ISS retido pelo tomador', 'Cliente obrigado a reter o ISS (precisa de endereço completo em Santos).'],
                                ['nf_retem_federal', 'Retenção de tributos federais', 'Só vale se houver retenção em Configurações › Nota fiscal (no Simples, não há).'],
                            ].map(([k, rotulo, ajuda]) => (
                                <div key={k}>
                                    <div className="form-check form-switch">
                                        <input className="form-check-input" type="checkbox" role="switch" id={k} checked={!!data[k]}
                                            disabled={k !== 'nf_tomador' && (!data.nf_tomador || (k === 'nf_iss_retido' && data.nf_outro))}
                                            onChange={(e) => (k === 'nf_tomador' && !e.target.checked
                                                ? setData((d) => ({ ...d, nf_tomador: false, nf_iss_retido: false, nf_retem_federal: false }))
                                                : setData(k, e.target.checked))} />
                                        <label className="form-check-label" htmlFor={k}>{rotulo}</label>
                                        <div className="form-text mt-0 mb-1">{k === 'nf_iss_retido' && data.nf_outro ? 'Com outros dados de nota não há retenção (pede o endereço do cliente).' : ajuda}</div>
                                    </div>
                                    {k === 'nf_tomador' && data.nf_tomador && data.nf_outro !== undefined && (
                                        <div className="ms-4 mb-2">
                                            <div className="form-check">
                                                <input className="form-check-input" type="checkbox" id="nf_mesmo" checked={!data.nf_outro}
                                                    onChange={(e) => setData((d) => ({ ...d, nf_outro: !e.target.checked, nf_iss_retido: e.target.checked && d.nf_iss_retido }))} />
                                                <label className="form-check-label" htmlFor="nf_mesmo">Dados de nota fiscal: mesmo do cadastro</label>
                                                <div className="form-text mt-0">Desmarque para emitir a nota em outro nome (filho, dependente, empresa que reembolsa).</div>
                                            </div>
                                            {data.nf_outro && (
                                                <div className="row g-2 mt-1">
                                                    <div className="col-sm-5"><Campo rotulo="CPF/CNPJ da nota" inputMode="numeric" {...campo('nf_documento')} obrigatorio value={cpfCnpj(data.nf_documento)} /></div>
                                                    <div className="col-sm-7"><Campo rotulo="Nome completo" maiusculas maxLength={150} obrigatorio value={data.nf_nome ?? ''} erro={errors.nf_nome} onChange={(e) => setData('nf_nome', e.target.value)} /></div>
                                                </div>
                                            )}
                                        </div>
                                    )}
                                </div>
                            ))}
                        </fieldset>
                    )}
                </>
            )}
        </>
    )
}
