<?php

// Catálogo de permissões. O dia a dia (clientes, estadias, lavagens, receber contas,
// gerar e imprimir mensalidades) vale para todos os níveis; estas são as ações restritas.
// O nível fixo (Administrador) tem todas. Rotas que qualquer pessoa logada pode abrir usam "livre".
// Ver docs/08-seguranca-permissoes-lgpd.md. Cada módulo de ramo soma as suas em app/Modulos/<Nome>/permissoes.php.
return [
    'Operação' => [
        'contas_editar' => ['Alterar e excluir contas', 'Valor e vencimento de contas lançadas'],
        'desconto' => ['Dar desconto em pagamentos', null],
        'mensalidade_valor' => ['Mudar valor de mensalidade', 'Inclui a primeira cobrança e cortesias'],
        'excluir_cadastro' => ['Remover clientes e veículos', null],
        'aprovar' => ['Aprovar cadastros da fila de espera', null],
        'pdv_gerente' => ['Gerente no PDV', 'Cancelar no PDV; depois, fechar caixa, sangria e suprimento'],
    ],
    'Gestão' => [
        'contas_aberto' => ['Contas em aberto e inadimplência', 'Também os valores no Início'],
        'rel_mensalistas' => ['Relatórios de mensalistas', 'Sem valores de receita'],
        'faturamento' => ['Faturamento', 'Recebimentos, contas recebidas e receita'],
        'extrato' => ['Importar extrato bancário', null],
        'contratos_servico' => ['Contratos de serviço fixo', 'Criar, reajustar e marcar datas (cada data gera uma ordem)'],
        'contas_pagar' => ['Contas a pagar', 'Lançar e pagar despesas, folha e holerites'],
        'resultado' => ['Resultado do mês e fluxo de caixa', 'Receitas e despesas da empresa, lado a lado'],
        'nfse' => ['Notas fiscais (NFS-e)', 'Emitir e cancelar notas e configurar a emissão'],
    ],
    'Sistema' => [
        'configuracoes' => ['Configurações', 'Empresa, unidades, níveis de acesso, preços e serviços'],
        'usuarios' => ['Usuários e registro de atividades', null],
    ],
];
