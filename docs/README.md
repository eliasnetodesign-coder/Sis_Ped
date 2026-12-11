# Documentação — Sis_Ped

Documentação modular do **Sis_Ped**, sistema web de gestão de pedidos B2B da **Itallian Hairtech**. Cada arquivo detalha um módulo do sistema. A fonte-mãe é a [especificação funcional](../especificacao.md) na raiz do projeto.

## Índice

| # | Documento | Conteúdo |
|---|-----------|----------|
| 01 | [Visão Geral](01-visao-geral.md) | Propósito, arquitetura, stack e requisitos técnicos |
| 02 | [Autenticação e Acesso](geral/autenticacao-spec.md) | Login, senha, 2FA por WhatsApp, perfis e travas de rota |
| 03 | [Portal Administrativo](03-portal-admin.md) | Dashboard admin, navegação e tema |
| 04 | [Cadastros Comerciais](04-cadastros-comerciais.md) | Índice dos cadastros (detalhados em [`cadastros/`](cadastros/)): clientes, produtos, preços, canal, NCM, metas, bônus, créditos, usuários |
| 05 | [Campanhas](cadastros/campanhas-spec.md) | Modelo avançado de campanhas (condições, desconto, bonificação) |
| 06 | [Pedidos do Admin](pedidos/pedido-admin-spec.md) | Novo pedido, lista, detalhe, fluxo de status, log e PDF (pasta [`pedidos/`](pedidos/)) |
|  | [Descontos](pedidos/descontos-spec.md) | Camadas de desconto, campanha, bonificação, múltiplo e recálculo |
|  | [Margem e Detalhamento Fiscal](pedidos/margem-fiscal-spec.md) | Waterfall da margem, NF, impostos, exportação e congelamento ao faturar |
| 07 | [Relatórios](07-relatorios.md) | 9 relatórios de faturamento |
| 08 | [Módulo Financeiro](financeiro/financeiro-spec.md) | Contas, fornecedores, ordens de pagamento/investimento (o que é do A&M não tem spec) |
| 09 | [Portal do Cliente](09-portal-cliente-spec.md) | Dashboard, pedidos, financeiro, perfil, grupo de empresas |
| 11 | [Idioma e Formatação](pedidos/i18n-spec.md) | Tradução PT/EN/ES do portal, nome do produto, formatos e mapa das regras de moeda |
| 12 | [Banco de Dados](12-banco-de-dados.md) | Tabelas, colunas-chave e migrações automáticas |
| 13 | [Integrações](13-integracoes.md) | Webhook Pipefy, WhatsApp, cotação de câmbio, bibliotecas |

## Convenções

- **Portais:** o sistema tem dois portais — **Admin** (equipe interna) e **Cliente** (comprador externo).
- **Perfis de acesso:** `comercial`, `financeiro`, `supervisor`, `tecnologia da informacao` (acesso total) e `cliente`. Ver [Autenticação e Acesso](geral/autenticacao-spec.md#perfis).
- **Fonte de verdade:** a lógica de negócio (descontos, campanhas, moeda) é avaliada no **PHP** (`config.php`); o JavaScript apenas espelha para preview.
