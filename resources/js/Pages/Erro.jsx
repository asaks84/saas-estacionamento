import { Link, usePage } from '@inertiajs/react'
import TituloPagina from '../Components/TituloPagina'
import AppLayout from '../Layouts/AppLayout'

const TEXTOS = {
    403: ['Sem permissão', 'Seu nível de acesso não permite abrir esta tela. Se precisar, peça ao administrador.'],
    404: ['Página não encontrada', 'O endereço não existe ou o registro foi removido.'],
    419: ['Tela expirada', 'A tela ficou aberta por muito tempo. Volte e tente de novo.'],
    502: ['Não deu para abrir', 'O serviço de fora não respondeu agora. Tente de novo em alguns minutos.'],
    500: ['Erro no sistema', 'Algo deu errado do nosso lado. Tente de novo; se continuar, avise o suporte.'],
    503: ['Em manutenção', 'O sistema está em manutenção. Volte em alguns minutos.'],
}

export default function Erro({ status, mensagem }) {
    const [titulo, padrao] = TEXTOS[status] || TEXTOS[500]
    const texto = mensagem || padrao
    return (
        <div className="estreito">
            <TituloPagina titulo={titulo} descricao={texto} />
            <Link href="/" className="btn btn-primary">Ir para o Início</Link>
        </div>
    )
}

// logado: com o menu do sistema; sem login: só a mensagem
// (o Inertia 3 não entrega as props ao layout pelo elemento: lê por usePage)
function Moldura({ children }) {
    return usePage().props.auth?.usuario ? <AppLayout>{children}</AppLayout> : <div className="container py-4">{children}</div>
}

Erro.layout = (pagina) => <Moldura>{pagina}</Moldura>
