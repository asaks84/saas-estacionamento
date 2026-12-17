import { Head } from '@inertiajs/react'
import { useEffect, useState } from 'react'
import QRCode from 'qrcode'
import { dataHoraDoTexto, moeda, numero } from '../../lib/formato'

// DANFSe v2.0 (NT SE/CGNFS-e 008/2026 v1.02, Anexo I): uma folha A4 em pé, grade de 4 colunas de 5,09 cm.
// Os dados vêm do XML da nota (App\Servicos\Nfse\Danfse). Campo vazio sai com traço (nota 12 da NT).
// O PDF sai pelo "Salvar como PDF" da impressão do navegador.

const vazio = (v) => v === null || v === undefined || v === ''
const txt = (v) => (vazio(v) ? '-' : v)
const din = (v) => (vazio(v) ? '-' : moeda(v))
const pct = (v) => (vazio(v) ? '-' : `${numero(v, 2)}%`)
/** percentuais lado a lado ("% / %"); todos vazios = traço */
const lista = (vs) => (vs.every(vazio) ? '-' : vs.map(pct).join(' / '))

/** campo: título (label) e conteúdo; span = quantas das 4 colunas ocupa */
function C({ t, v, span = 1, destaque }) {
    return (
        <div className={`df-c${destaque ? ' df-sombra' : ''}`} style={span > 1 ? { gridColumn: `span ${span}` } : undefined}>
            {t && <div className="df-t">{t}</div>}
            <div className="df-v">{txt(v)}</div>
        </div>
    )
}

/** título do bloco, na primeira célula da primeira linha */
const B = ({ children }) => <div className="df-c df-sombra df-bloco">{children}</div>

/** bloco que a nota não traz: uma linha só com o aviso (NT 2.3) */
const Aviso = ({ children }) => <div className="df-linha"><div className="df-c df-aviso" style={{ gridColumn: 'span 4' }}>{children}</div></div>

function Pessoa({ titulo, p, naoIdentificado, comIm = true }) {
    if (!p) return <Aviso>{naoIdentificado}</Aviso>
    return (
        <>
            <div className="df-linha"><B>{titulo}</B><C t="CNPJ / CPF / NIF" v={p.documento} />{comIm ? <C t="Indicador Municipal (Inscrição)" v={p.im} /> : <div className="df-c" />}<C t="Telefone" v={p.fone} /></div>
            <div className="df-linha"><C t="Nome / Nome Empresarial" v={p.nome} span={2} /><C t="Município / Sigla UF" v={p.municipio} /><C t="Código IBGE / CEP" v={p.ibge_cep} /></div>
            <div className="df-linha"><C t="Endereço" v={p.endereco} span={2} /><C t="E-mail" v={p.email} span={2} /></div>
        </>
    )
}

/** linha que pode sumir quando todos os campos estão vazios (nota 5 da NT) */
const algum = (...vs) => vs.some((v) => !vazio(v))

function Tributos({ t }) {
    const fmt = (l, f) => `Federais: ${f(l[0])}; Estaduais: ${f(l[1])}; Municipais: ${f(l[2])}`
    const texto = t.valores ? fmt(t.valores, din) : t.percentuais ? fmt(t.percentuais, pct) : !vazio(t.simples) ? `Simples Nacional: ${pct(t.simples)}` : '-'
    return <>Totais Aproximados dos Tributos cfe. Lei nº 12.741/2012: {texto}</>
}

export default function Danfse({ danfse: d }) {
    const link = `https://www.nfse.gov.br/ConsultaPublica/?tpc=1&chave=${d.nfse.chave}`
    const [qr, setQr] = useState(null)
    useEffect(() => { QRCode.toDataURL(link, { width: 300, margin: 0 }).then(setQr) }, [link])
    const m = d.municipal
    const f = d.federal
    const i = d.ibscbs
    const tot = d.total

    return (
        <div className="imp">
            <Head title={`DANFSe ${d.nfse.numero || ''}`} />
            {/* A4 em pé com margem de 2 mm (NT 008) só enquanto esta tela está aberta; vence o @page geral do _impressao.scss por vir depois */}
            <style>{'@page { size: A4 portrait; margin: 2mm; }'}</style>
            <div className="imp-barra" style={{ maxWidth: '210mm' }}>
                <span className="small">Para gerar o PDF: <strong>Imprimir</strong> e, no destino, <strong>Salvar como PDF</strong> (A4, sem margens).</span>
                <button type="button" className="btn btn-primary btn-sm" onClick={() => window.print()}>Imprimir</button>
            </div>

            <div className="danfse">
                {d.cancelada && <div className="df-marca">CANCELADA</div>}

                <div className="df-linha df-cab">
                    <div className="df-c df-sombra df-logo"><img src="/imagens/nfse-logo.png" alt="NFS-e" /></div>
                    <div className="df-c df-sombra df-titulo" style={{ gridColumn: 'span 2' }}>
                        <div>DANFSe v2.0</div>
                        <div>Documento Auxiliar da NFS-e</div>
                        {d.sem_validade && <div className="df-invalida">NFS-e SEM VALIDADE JURÍDICA</div>}
                    </div>
                    <div className="df-c df-sombra df-amb">
                        {d.cabecalho.municipio && <div className="df-mun">Município: {d.cabecalho.municipio}</div>}
                        <div>{d.cabecalho.ambiente_gerador}</div>
                        <div>{d.cabecalho.tipo_ambiente}</div>
                    </div>
                </div>

                <div className="df-ident">
                    <div className="df-ident-campos">
                        <div className="df-linha"><C t="CHAVE DE ACESSO DA NFS-E" v={d.nfse.chave} span={3} /></div>
                        <div className="df-linha"><C t="NÚMERO DA NFS-E" v={d.nfse.numero} /><C t="COMPETÊNCIA DA NFS-E" v={dataHoraDoTexto(d.nfse.competencia)} /><C t="DATA E HORA DA EMISSÃO DA NFS-E" v={dataHoraDoTexto(d.nfse.emissao_nfse)} /></div>
                        <div className="df-linha"><C t="NÚMERO DA DPS" v={d.nfse.numero_dps} /><C t="SÉRIE DA DPS" v={d.nfse.serie_dps} /><C t="DATA E HORA DA EMISSÃO DA DPS" v={dataHoraDoTexto(d.nfse.emissao_dps)} /></div>
                        <div className="df-linha"><C t="EMITENTE DA NFS-E" v={d.nfse.emitente} destaque /><C t="SITUAÇÃO DA NFS-E" v={d.nfse.situacao} /><C t="FINALIDADE" v={d.nfse.finalidade} /></div>
                    </div>
                    <div className="df-qr">
                        {qr && <img src={qr} alt="QR Code da consulta pública da NFS-e" />}
                        <p>A autenticidade desta NFS-e pode ser verificada pela leitura deste código QR ou pela consulta da chave de acesso no portal nacional da NFS-e</p>
                    </div>
                </div>

                <Pessoa titulo="PRESTADOR / FORNECEDOR" p={d.prestador} />
                <div className="df-linha"><C t="Simples Nacional na Data de Competência" v={d.prestador.simples} /><div className="df-c" /><C t="Regime de Apuração Tributária pelo SN" v={d.prestador.regime_sn} span={2} /></div>

                <Pessoa titulo="TOMADOR / ADQUIRENTE" p={d.tomador} naoIdentificado="TOMADOR/ADQUIRENTE DA OPERAÇÃO NÃO IDENTIFICADO NA NFS-e" />
                <Pessoa titulo="DESTINATÁRIO DA OPERAÇÃO" p={d.destinatario} comIm={false} naoIdentificado="DESTINATÁRIO DA OPERAÇÃO NÃO IDENTIFICADO NA NFS-e" />
                <Pessoa titulo="INTERMEDIÁRIO DA OPERAÇÃO" p={d.intermediario} naoIdentificado="INTERMEDIÁRIO DA OPERAÇÃO NÃO IDENTIFICADO NA NFS-e" />

                <div className="df-linha"><B>SERVIÇO PRESTADO</B><C t="Código de Tributação Nacional / Municipal" v={d.servico.codigo} /><C t="Código da NBS" v={d.servico.nbs} /><C t="Local da Prestação / Sigla UF / País" v={d.servico.local} /></div>
                <div className="df-linha"><C v={d.servico.descricao_codigo} span={4} /></div>
                <div className="df-linha df-cresce"><C t="Descrição do Serviço" v={d.servico.descricao} span={4} /></div>

                {!m ? <Aviso>TRIBUTAÇÃO MUNICIPAL (ISSQN) - OPERAÇÃO NÃO SUJEITA AO ISSQN</Aviso> : (
                    <>
                        <div className="df-linha"><B>TRIBUTAÇÃO MUNICIPAL (ISSQN)</B><C t="Tipo de Tributação do ISSQN" v={m.tributacao} /><C t="Município / Sigla UF / País da Incidência do ISSQN" v={m.incidencia} span={2} /></div>
                        {algum(m.imunidade, m.suspensao, m.processo) && <div className="df-linha"><C t="Regime Especial de Tributação do ISSQN" v={m.regime_especial} /><C t="Tipo de Imunidade do ISSQN" v={m.imunidade} /><C t="Suspensão da Exigibilidade do ISSQN" v={m.suspensao} /><C t="Número Processo Suspensão" v={m.processo} /></div>}
                        {!algum(m.imunidade, m.suspensao, m.processo) && <div className="df-linha"><C t="Regime Especial de Tributação do ISSQN" v={m.regime_especial} span={4} /></div>}
                        {algum(m.beneficio, m.calculo_bm, m.deducoes, m.desconto_incondicionado) && <div className="df-linha"><C t="Benefício Municipal" v={m.beneficio} /><C t="Cálculo do BM" v={din(m.calculo_bm)} /><C t="Total Deduções/Reduções" v={din(m.deducoes)} /><C t="Desconto Incondicionado" v={din(m.desconto_incondicionado)} /></div>}
                        <div className="df-linha"><C t="BC ISSQN" v={din(m.base)} /><C t="Alíquota Aplicada" v={pct(m.aliquota)} /><C t="Retenção do ISSQN" v={m.retencao} /><C t="ISSQN Apurado" v={din(m.issqn)} /></div>
                    </>
                )}

                <div className="df-linha"><B>TRIBUTAÇÃO FEDERAL (EXCETO CBS)</B><C t="IRRF" v={din(f.irrf)} /><C t="Contribuição Previdenciária - Retida" v={din(f.cp)} /><C t="Contribuições Sociais - Retidas" v={din(f.contrib_retidas)} /></div>
                <div className="df-linha"><C t="PIS - Débito Apuração Própria" v={din(f.pis)} /><C t="COFINS - Débito Apuração Própria" v={din(f.cofins)} /><C t="Descrição Contrib. Sociais - Retidas" v={f.descricao_retidas} span={2} /></div>

                <div className="df-linha"><B>TRIBUTAÇÃO IBS / CBS</B><C t="CST / cClassTrib" v={i.cst} /><C t="Indicador de Operação / Código IBGE Incidência / Município Incidência / Sigla UF" v={i.operacao} span={2} /></div>
                <div className="df-linha"><C t="Exclusões e Reduções da Base de Cálculo" v={din(i.exclusoes)} /><C t="Base de Cálculo Após Exclusões e Reduções" v={din(i.base)} /><C t="Red. Alíquota IBS / Red. Alíquota CBS" v={lista(i.red_aliq)} /><C t="Alíquota - IBS UF / IBS Mun" v={lista(i.aliq_ibs)} /></div>
                <div className="df-linha"><C t="Alíq. Efetiva Municipal - IBS" v={pct(i.efet_mun)} /><C t="Valor Apurado Municipal - IBS" v={din(i.ibs_mun)} /><C t="Alíq. Efetiva Estadual - IBS" v={pct(i.efet_uf)} /><C t="Valor Apurado Estadual - IBS" v={din(i.ibs_uf)} /></div>
                <div className="df-linha"><C t="Valor Total Apurado - IBS" v={din(i.ibs_total)} /><C t="Alíquota - CBS" v={pct(i.aliq_cbs)} /><C t="Alíquota Efetiva - CBS" v={pct(i.efet_cbs)} /><C t="Valor Total Apurado - CBS" v={din(i.cbs_total)} /></div>

                <div className="df-linha"><B>VALOR TOTAL DA NFS-E</B><C t="Valor da Operação / Serviço" v={din(tot.servico)} /><C t="Desconto Incondicionado" v={din(tot.desconto_incondicionado)} /><C t="Desconto Condicionado" v={din(tot.desconto_condicionado)} /></div>
                <div className="df-linha"><C t="Total das Retenções (ISSQN / Federais)" v={din(tot.retencoes)} /><C t="Valor Líquido da NFS-e" v={din(tot.liquido)} /><C t="Total do IBS/CBS" v={din(tot.ibscbs)} /><C t="Valor Líquido da NFS-e + IBS/CBS" v={din(tot.liquido_ibscbs)} destaque /></div>

                <div className="df-linha"><div className="df-c df-sombra df-bloco" style={{ gridColumn: 'span 4' }}>INFORMAÇÕES COMPLEMENTARES</div></div>
                <div className="df-linha df-cresce">
                    <div className="df-c df-compl" style={{ gridColumn: 'span 4' }}>
                        {d.complementares && <div>{d.complementares}</div>}
                        <div><Tributos t={d.tributos} /></div>
                    </div>
                </div>
            </div>
        </div>
    )
}

Danfse.layout = null
