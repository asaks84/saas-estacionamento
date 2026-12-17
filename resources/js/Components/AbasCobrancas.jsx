import { Link, usePage } from '@inertiajs/react'

const ABAS = [
    ['/cobrancas', 'Cobranças'],
    ['/cobrancas/impressao', 'Imprimir cobranças'],
    ['/avisos', 'Avisos de cobrança'],
]

/** Abas de Cobranças. Trocar de aba mantém o mês (os avisos não usam o mês, só o repassam). */
export default function AbasCobrancas({ mes }) {
    const [caminho, busca] = usePage().url.split('?')
    const m = mes || new URLSearchParams(busca || '').get('mes')
    return (
        <nav className="abas-config mb-3" aria-label="Cobranças">
            <ul className="nav nav-underline flex-nowrap">
                {ABAS.map(([href, rotulo]) => (
                    <li key={href} className="nav-item">
                        <Link href={m ? `${href}?mes=${m}` : href} className={`nav-link text-nowrap${caminho === href ? ' active' : ''}`} aria-current={caminho === href ? 'page' : undefined}>{rotulo}</Link>
                    </li>
                ))}
            </ul>
        </nav>
    )
}
