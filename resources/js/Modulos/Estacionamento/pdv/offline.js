import { ErroApi } from '@/pdv/offline/servidor'
import { novoCodigo, novoUuid } from '@/pdv/offline/estado'
import { enfileirar, fila, pacote } from '@/pdv/offline/fila'
import { trancarPin } from '@/pdv/offline/pins'
import { br, erro, moeda, pessoa, placaDe } from '@/pdv/offline/ajuda'
import { agoraBrasilia, calcularEstadia, duracao, minutosDe } from './offline/tarifador'

/*
 * Estacionamento no modo sem internet do PDV (8.7). A base (pacote, fila, PIN, /eu, /inicio) é do núcleo
 * (resources/js/pdv/offline/local.js); aqui ficam as rotas de estadia que o celular responde sozinho, com as
 * mesmas respostas da API, para as telas funcionarem sem mudar. Lavagem e cancelamento pedem internet.
 * Do lado do servidor, o par é App\Modulos\Estacionamento\Servicos\Pdv\EstadiasSemInternet.
 */
export const MODULO = 'estacionamento'

/** o que funciona sem internet (entra na mensagem "Isso precisa de internet; ... funcionam sem.") */
export const DESCRICAO = 'entrada e saída de estadia'

/** ações (POST) que levam código único e, sem internet, entram na fila */
export const ACOES = [/^\/estadias$/, /^\/estadias\/[^/]+\/saida$/]

/** endereços que só o celular conhece (estadia feita sem internet que ainda não subiu) */
export const SO_LOCAL = /\/estadias\/l-/

/** antes de mandar: a entrada leva o código do QR, gerado aqui, para o ticket impresso valer dos dois jeitos */
export function preparar(metodo, caminho, dados) {
    if (metodo === 'POST' && caminho === '/estadias' && !dados.codigo) dados.codigo = novoCodigo()
    return dados
}

/** rotas que o celular sabe responder sem internet */
export const ROTAS = [
    ['GET', /^\/estadias\/opcoes$/], ['GET', /^\/estadias\/patio$/], ['GET', /^\/estadias\/placa\/[^/]+$/], ['GET', /^\/estadias\/buscar/],
    ['GET', /^\/estadias\/[^/]+\/calculo/], ['GET', /^\/ticket/], ['GET', /^\/clientes/], ['POST', /^\/estadias$/], ['POST', /^\/estadias\/[^/]+\/saida$/],
]

/** números do Início sem internet */
export const inicio = () => ({ patio: patioLocal().length, lavagens: null })

// tag do valet: igual ao servidor (Estadia::normalizarIdentificador)
const tagDe = (t) => { const v = String(t || '').toUpperCase().replace(/\s+/g, ''); return /^[A-Z0-9-]{1,10}$/.test(v) ? v : null }

const DESTINOS = {
    sem_cobranca: 'Sem cobrança (valet)',
    pago: 'Pago na saída', conta: 'Na conta do cliente', convenio: 'Pago pelo convênio', mensalista: 'Mensalista',
    gratis: 'Sem cobrança (tolerância)', pago_entrada: 'Pago na entrada',
}


/** o pátio deste celular: o do pacote, mais as entradas e menos as saídas que estão na fila */
export function patioLocal() {
    const p = pacote()
    if (!p) return []
    let lista = (p.patio || []).map((e) => ({ ...e }))
    for (const i of fila()) {
        if (i.tipo === 'estadia_entrada' && i.local?.estadia && !lista.some((e) => e.codigo === i.local.estadia.codigo)) lista.unshift({ ...i.local.estadia })
        if (i.tipo === 'estadia_saida') lista = lista.filter((e) => e.codigo !== i.dados.codigo)
    }
    const agora = minutosDe(agoraBrasilia())
    return lista.map((e) => ({ ...e, tempo: duracao(Math.max(0, agora - minutosDe(e.entrada))) }))
}

function acharNoPatio(q) {
    let t = String(q || '').trim()
    const m = /\/t\/([a-z0-9]{16})/i.exec(t)
    if (m) [, t] = m
    const lista = patioLocal()
    if (/^[a-z0-9]{16}$/i.test(t) && !/^\d+$/.test(t)) {
        const e = lista.find((x) => x.codigo === t.toLowerCase())
        if (e) return e
    }
    // modo valet: o número digitado é a tag daquele valet
    const tag = tagDe(t)
    const modo = pacote()?.eu?.modo
    if (tag && modo) {
        const e = lista.find((x) => x.identificador === tag && x.modalidade_id === modo.id)
        if (e) return e
    }
    if (/^\d+$/.test(t)) {
        const n = Number(t)
        const e = lista.find((x) => x.numero === n) || lista.find((x) => x.numero_impresso === n)
        if (e) return e
    }
    const p = placaDe(t)
    return (p && lista.find((x) => x.placa === p)) || (tag && lista.find((x) => x.identificador === tag)) || null
}

const acharPorId = (id) => patioLocal().find((e) => String(e.id) === String(id)) || null

function proximoNumero() {
    const p = pacote()
    const daFila = fila().filter((i) => i.tipo === 'estadia_entrada').map((i) => Number(i.dados.numero) || 0)
    return Math.max(Number(p?.ultimo_numero) || 0, ...daFila, 0) + 1
}

function convenioDe(id) {
    return (pacote()?.convenios || []).find((c) => c.id === Number(id)) || null
}

function calcular(e, convenioId, saida) {
    const p = pacote()
    const conv = convenioId === undefined ? (e.convenio ? convenioDe(e.convenio.id) : null) : convenioId ? convenioDe(convenioId) : null
    if (convenioId && !conv) throw erro('Convênio não encontrado, inativo ou sem estadias.', 'convenio_id')
    return calcularEstadia(e, saida || agoraBrasilia(), p.tabelas?.[e.tipo_veiculo_id], conv)
}

/** responde uma rota de ROTAS (sem internet); devolve undefined se não for daqui */
export async function responder(metodo, rota, q, dados, p) {
    let m
    if (metodo === 'GET') {
        if (rota === '/estadias/opcoes') return p.opcoes
        if (rota === '/estadias/patio') return patioLocal()
        if (rota.startsWith('/clientes')) return []
        if ((m = /^\/estadias\/placa\/(.+)$/.exec(rota))) {
            const placa = placaDe(decodeURIComponent(m[1]))
            const no = placa && patioLocal().find((e) => e.placa === placa)
            const v = placa && (p.mensalistas || []).find((x) => x.placa === placa)
            return {
                placa,
                no_patio: no ? { id: no.id, numero: no.numero, entrada: `${no.entrada.slice(8, 10)}/${no.entrada.slice(5, 7)} ${no.entrada.slice(11, 16)}` } : null,
                veiculo: v ? { modelo: v.modelo, tipo_id: v.tipo_id, cliente: v.cliente, mensalista: true } : null,
                ultima: null,
            }
        }
        if (rota === '/estadias/buscar' || rota === '/ticket') {
            const e = acharNoPatio(q.get('q'))
            if (!e) throw new ErroApi(rota === '/ticket' ? 'Nenhuma estadia no pátio com esse QR, número ou placa (sem internet, só estadias).' : 'Nenhum veículo no pátio com esse ticket ou placa.', 404)
            return rota === '/ticket'
                ? { achados: [{ tipo: 'estadia', id: e.id, numero: e.numero, placa: e.rotulo, detalhe: `Estadia · entrou ${e.entrada.slice(11, 16)}` }] }
                : { estadia: e }
        }
        if ((m = /^\/estadias\/([^/]+)\/calculo$/.exec(rota))) {
            const e = acharPorId(m[1])
            if (!e) throw new ErroApi('Esta estadia não está mais no pátio.', 404)
            const conv = q.has('convenio_id') ? (q.get('convenio_id') || null) : undefined
            try {
                return { estadia: e, calculo: calcular(e, conv) }
            } catch (ex) {
                throw ex instanceof ErroApi ? ex : erro(ex.message)
            }
        }
    }
    if (metodo === 'POST') {
        if (rota === '/estadias') return entrar(p, dados)
        if ((m = /^\/estadias\/([^/]+)\/saida$/.exec(rota))) return sair(p, m[1], dados)
    }
    return undefined
}

async function entrar(p, d) {
    const placa = placaDe(d.placa)
    const ident = String(d.identificacao || '').trim() || null
    const tipo = (p.opcoes.tipos || []).find((t) => t.id === Number(d.tipo_veiculo_id))
    if (!tipo || !p.tabelas?.[tipo.id]) throw erro('Escolha o tamanho do veículo.', 'tipo_veiculo_id')
    // modalidade (Cruzeiro, Valet…): a opção vem da tabela da modalidade para aquele tamanho
    const modalidade = d.modalidade_id ? (tipo.modalidades || []).find((m) => m.id === Number(d.modalidade_id)) : null
    if (d.modalidade_id && !modalidade) throw erro('Esta modalidade não tem tabela para este tamanho de veículo.', 'modalidade_id')
    if (p.eu?.modo && modalidade?.id !== p.eu.modo.id) throw erro('Este aparelho está no modo valet: só faz a entrada do valet.', 'modalidade_id')
    // valet: a tag colocada no carro é obrigatória e não pode estar em outro carro do pátio (mesma modalidade)
    let tag = null
    if (modalidade?.pede_identificador) {
        if (!String(d.identificador || '').trim()) throw erro('Informe o número do identificador colocado no carro.', 'identificador')
        tag = tagDe(d.identificador)
        if (!tag) throw erro('O identificador tem até 10 letras ou números.', 'identificador')
        const usado = patioLocal().find((e) => e.identificador === tag && e.modalidade_id === modalidade.id)
        if (usado) throw erro(`O identificador ${tag} está em outro carro no pátio (ticket ${usado.numero}). Confira a tag.`, 'identificador')
    }
    if (!placa && !ident && !tag) throw erro('Informe a placa (ou, sem placa, uma identificação do veículo).', 'placa')
    if (placa && patioLocal().some((e) => e.placa === placa)) throw erro(`${placa} já está no pátio.`, 'placa')
    if (modalidade && !d.pacote_id) throw erro(`Escolha a opção de ${modalidade.nome}.`, 'pacote_id')
    const lista = modalidade ? modalidade.opcoes : (tipo.diarias || [])
    const diaria = d.pacote_id ? lista.find((x) => x.id === Number(d.pacote_id)) : null
    if (d.pacote_id && !diaria) throw erro(modalidade ? `Opção não encontrada na tabela de ${modalidade.nome} para ${tipo.nome}.` : 'Diária não encontrada na tabela deste tamanho de veículo.', 'pacote_id')
    const pagarAgora = !!(diaria && d.pagar_agora)
    const forma = pagarAgora ? (p.opcoes.formas || []).find((f) => f.id === Number(d.forma_pagamento_id)) : null
    if (pagarAgora && !forma) throw erro('Escolha a forma de pagamento.', 'forma_pagamento_id')
    // só na modalidade que aceita (Cruzeiro) dá para pagar parte na entrada
    let pago = pagarAgora ? diaria.valor : 0
    if (pagarAgora && modalidade && d.valor_entrada !== null && d.valor_entrada !== undefined && d.valor_entrada !== '') {
        pago = Math.round(Number(d.valor_entrada) * 100) / 100
        if (!(pago > 0) || pago > diaria.valor + 0.001) throw erro(`O valor pago na entrada precisa ser maior que zero e no máximo ${moeda(diaria.valor)}.`, 'valor_entrada')
        if (!modalidade.aceita_parcial && Math.abs(pago - diaria.valor) > 0.009) throw erro(`Em ${modalidade.nome}, a entrada paga o valor inteiro (${moeda(diaria.valor)}) ou fica para a saída.`, 'valor_entrada')
    }
    const servico = modalidade ? `${modalidade.nome} · ${diaria.nome}` : diaria ? diaria.nome : 'Estadia'
    const recebido = d.valor_recebido !== null && d.valor_recebido !== undefined && d.valor_recebido !== '' ? Number(d.valor_recebido) : null
    if (forma?.tipo === 'dinheiro' && recebido !== null && recebido + 0.001 < pago) throw erro(`O valor recebido é menor que o total (${moeda(pago)}).`, 'valor_recebido')
    const mens = placa && (p.mensalistas || []).find((x) => x.placa === placa)
    if (mens && !d.confirmar_mensalista) {
        throw erro(`Mensalista: ${mens.cliente || placa}. Mensalista não registra entrada; confirme só se for preciso (ex.: veículo fora do contrato).`, 'mensalista')
    }
    const u = await pessoa(d.pin)

    const uuid = d.acao_uuid || novoUuid()
    const prova = await trancarPin(d.pin, uuid)
    const codigo = d.codigo || novoCodigo()
    const numero = proximoNumero()
    const entrada = agoraBrasilia()
    const modelo = String(d.modelo || '').trim().slice(0, 40) || mens?.modelo || null
    const veiculo = placa || (ident ? ident.slice(0, 40) : null)
    const rotulo = tag ? `TAG ${tag}${veiculo ? ` · ${veiculo}` : ''}` : veiculo
    const estadia = {
        id: `l-${uuid}`, numero, codigo, rotulo, valet: !!modalidade?.pede_identificador, conta_padrao: modalidade?.conta_padrao ?? null, placa, identificacao: placa || !ident ? null : ident.slice(0, 40), identificador: tag, veiculo, modelo,
        servico, modalidade: modalidade ? { id: modalidade.id, nome: modalidade.nome } : null,
        diaria: diaria ? { nome: diaria.nome, valor: diaria.valor } : null, pago_entrada: pago, retirada: null, pdv: true,
        tipo: tipo.nome, tipo_veiculo_id: tipo.id, cliente: mens ? { id: mens.cliente_id, nome: mens.cliente } : null, convenio: null, mensalista: !!mens,
        celular: null, entrada, saida: null, tempo: '0 min', valor_calculado: null, valor_convenio: 0, valor_cliente: null, situacao: 'patio', destino: null,
        pacote_id: diaria?.id ?? null, valor_pacote: diaria?.valor ?? null, numero_impresso: null, sem_internet: true,
        modalidade_id: modalidade?.id ?? null, pacote_nome: diaria?.nome ?? null,
        pacote_duracao_min: diaria?.duracao_min ?? null, pacote_noites: modalidade ? (diaria?.noites ?? null) : null,
    }
    const troco = forma?.tipo === 'dinheiro' && recebido !== null && recebido > pago ? `Recebido ${moeda(recebido)} · troco ${moeda(recebido - pago)}` : null
    enfileirar({
        uuid, tipo: 'estadia_entrada', feita_em: new Date().toISOString(), usuario_id: u.id, prova,
        dados: { placa, identificacao: placa ? null : ident, identificador: tag, modelo, tipo_veiculo_id: tipo.id, pacote_id: diaria?.id ?? null, pagar_agora: pagarAgora,
            modalidade_id: modalidade?.id ?? null, valor_entrada: pagarAgora && modalidade ? pago : null,
            forma_pagamento_id: forma?.id ?? null, valor_recebido: recebido, codigo, numero, rotulo },
        local: { estadia },
    })
    return {
        estadia,
        recibo: {
            numero, codigo, placa: rotulo, identificador: tag, veiculo, modelo, tipo: tipo.nome, servico, entrada: br(entrada), saida: null, tempo: null,
            valor: null, convenio: null, pago_entrada: pago,
            pago: pagarAgora ? { valor: pago, forma: forma.nome, observacao: troco } : null, destino: null,
        },
        sem_internet: true,
    }
}

async function sair(p, id, d) {
    const e = acharPorId(id)
    if (!e) throw erro('Esta estadia não está mais no pátio deste celular.', 'saida')
    const destino = d.destino || 'pago'
    if (destino === 'sem_cobranca') {
        if (!e.valet) throw erro('Sem cobrança só vale no valet.', 'destino')
        if (e.pago_entrada > 0) throw erro('Já houve pagamento na entrada: não dá para sair sem cobrança.', 'destino')
        d = { ...d, convenio_id: null }
    }
    let convenioId
    if ('convenio_id' in d) {
        convenioId = d.convenio_id || null
        if (convenioId && e.pago_entrada > 0) throw erro('Já houve pagamento na entrada: não leva convênio.', 'convenio_id')
    }
    const perdido = !!d.perdido
    const nome = String(d.retirada_nome || '').trim()
    const doc = String(d.retirada_documento || '').trim()
    if (perdido && (nome.length < 3 || doc.length < 4)) throw erro('Ticket perdido: informe o nome e o número de um documento de quem está retirando.', 'retirada_nome')
    const saida = d.saida_calculo && /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}/.test(d.saida_calculo) && minutosDe(agoraBrasilia()) - minutosDe(d.saida_calculo) <= 20
        ? d.saida_calculo.slice(0, 16) : agoraBrasilia()
    let c
    try {
        c = calcular(e, convenioId, saida)
    } catch (ex) {
        throw ex instanceof ErroApi ? ex : erro(ex.message, 'saida')
    }
    if (destino === 'mensalista' && !e.mensalista) throw erro('Este veículo não tem mensalidade vigente.', 'destino')
    let contaId = null
    if (destino === 'conta') {
        contaId = Number(d.conta_cliente_id) || e.cliente?.id || e.conta_padrao?.id || null
        if (!contaId) throw erro('Sem internet, escolha "Pagar agora" ou lance depois na gestão (a busca de clientes precisa de internet).', 'conta_cliente_id')
    }
    const cliente = destino === 'mensalista' || destino === 'sem_cobranca' ? 0 : c.a_pagar
    const forma = (p.opcoes.formas || []).find((f) => f.id === Number(d.forma_pagamento_id)) || null
    if (cliente > 0 && destino === 'pago' && !forma) throw erro('Escolha a forma de pagamento.', 'forma_pagamento_id')
    const recebido = d.valor_recebido !== null && d.valor_recebido !== undefined && d.valor_recebido !== '' ? Number(d.valor_recebido) : null
    if (destino === 'pago' && forma?.tipo === 'dinheiro' && recebido !== null && recebido + 0.001 < cliente) throw erro(`O valor recebido é menor que o total (${moeda(cliente)}).`, 'valor_recebido')
    const u = await pessoa(d.pin)

    const final = destino === 'mensalista' || destino === 'sem_cobranca' ? destino : cliente > 0 ? destino : c.convenio > 0 ? 'convenio' : c.pago_entrada > 0 ? 'pago_entrada' : 'gratis'
    const conv = convenioId === undefined ? e.convenio : convenioId ? convenioDe(convenioId) : null
    const uuid = d.acao_uuid || novoUuid()
    const prova = await trancarPin(d.pin, uuid)
    enfileirar({
        uuid, tipo: 'estadia_saida', feita_em: new Date().toISOString(), usuario_id: u.id, prova,
        dados: { codigo: e.codigo, destino, convenio_id: convenioId === undefined ? (e.convenio?.id ?? null) : convenioId, conta_cliente_id: contaId,
            forma_pagamento_id: forma?.id ?? null, forma_nome: forma?.nome ?? null, valor_recebido: recebido, cobrado: cliente,
            perdido, retirada_nome: perdido ? nome : null, retirada_documento: perdido ? doc : null, rotulo: e.rotulo },
    })
    const troco = forma?.tipo === 'dinheiro' && recebido !== null && recebido > cliente ? `Recebido ${moeda(recebido)} · troco ${moeda(recebido - cliente)}` : null
    return {
        estadia: { ...e, situacao: 'finalizada', saida: c.saida, destino: final, destino_rotulo: DESTINOS[final], valor_calculado: c.valor, valor_cliente: cliente },
        recibo: {
            numero: e.numero, codigo: e.codigo, placa: e.rotulo, modelo: e.modelo, tipo: e.tipo, servico: e.servico || (e.diaria ? e.diaria.nome : 'Estadia'),
            entrada: br(e.entrada), saida: br(c.saida), tempo: c.tempo, valor: c.valor,
            convenio: c.convenio > 0 ? { nome: conv?.nome ?? null, valor: c.convenio } : null, pago_entrada: c.pago_entrada,
            pago: destino === 'pago' && cliente > 0 ? { valor: cliente, forma: forma?.nome, observacao: troco } : null, destino: DESTINOS[final],
        },
        mensagem: `Saída de ${e.rotulo}: ${c.tempo} · ${DESTINOS[final]} (sem internet, sobe depois).`,
        sem_internet: true,
    }
}
