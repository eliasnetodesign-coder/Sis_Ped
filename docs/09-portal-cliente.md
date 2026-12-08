# 09 — Portal do Cliente

Portal `cliente/*`, acessado pelo comprador externo (login com o e-mail de `clientes`). Todas as páginas exigem `requireCliente()`, exceto `perfil.php` e `bonificacao-selecionavel.php`, que usam `requireLogin()` (ver [Autenticação e Acesso](02-autenticacao-e-acesso.md)). Os textos são traduzidos para PT/EN/ES conforme `clientes.idioma`, e os preços aparecem na moeda do cliente (ver [Multimoeda e i18n](11-multimoeda-e-i18n.md)).

## Navegação (`layout/header.php`)

- **Menu lateral "Área do Cliente":** Dashboard, Novo Pedido, Meus Pedidos, Financeiro, Meu Perfil.
- **Botão "Bônus MA"** no fim do menu, com o saldo, quando há Bônus de Material de Apoio disponível (mesma regra do dashboard). Leva a `novo-pedido.php?modo=ma_bonus`.
- **Barra superior:** razão social, CNPJ, badge "Cliente" e botão Sair (pede confirmação). Quando o cliente pertence a um grupo de empresas, o nome abre o modal **Trocar Empresa** (ver [Grupo de Empresas](#grupo-de-empresas)).
- O portal do cliente usa sempre o tema claro. O botão de alternar tema existe apenas no portal admin.
- **Senha temporária:** quando `senha_temporaria = 1`, um modal obrigatório pede a nova senha no primeiro acesso (ver [Autenticação e Acesso](02-autenticacao-e-acesso.md#senha-temporária-trocar-senhaphp)).

## Dashboard (`dashboard.php`)

- **Cabeçalho:** "Bem-vindo, {razão social}!" e botão **Novo Pedido**.
- **1ª linha de cards:**
  - **Total de Pedidos:** conta as linhas de `pedidos` do cliente, ou seja, itens e não lotes.
  - **Em Andamento:** itens com status `comercial` ou `financeiro`.
  - **Faturados.**
  - **Valor Faturado:** soma de `valor_total` dos faturados, convertida para R$ pela `cotacao` do pedido quando a moeda não é BRL.
  - **Bônus MA:** card clicável, exibido apenas quando há saldo.
- **2ª linha de cards:**
  - **Boletos Vencidos** e **Boletos em Aberto:** quantidades em `contas_receber`.
  - **Saldo a Pagar:** soma de `valor_receber − descontos` dos títulos abertos e vencidos.
  - **Cancelados:** status `reprovado`.
- **Últimos Pedidos:** os 5 itens mais recentes, sem agrupar por lote. Colunas: Nº Pedido, Produto, Data, Qtd, Valor, Status. Link "Ver todos" para Meus Pedidos.
- **Bônus de Material de Apoio (MA):**
  - **Quando existe:** o último registro de `bonus_ma_logs` do **mês atual** tem `acao = 'aprovado'` e o cliente tem `material_apoio > 0`.
  - **Cálculo do saldo:** `faturamento do mês anterior (faturados, em R$) × material_apoio / 100 − valor_utilizado`.
  - **Avisos:** com saldo > 0, aparecem o card e o botão do menu. Um **popup** "Bônus de Material de Apoio Disponível!" é exibido **uma vez por mês por sessão** (chave `ma_popup_{id}_{mes}_{ano}`), com os botões "Não" e "Sim, utilizar agora".
- **Carrinho salvo:** se houver itens no carrinho do acesso anterior (`localStorage`), um aviso no canto inferior oferece "Continuar pedido" e some após 7 s.

## Novo Pedido (`novo-pedido.php`)

Fluxo em duas etapas na mesma página: **(1) catálogo** e **(2) resumo**, seguidos da forma de pagamento. O cliente do pedido é sempre o usuário logado. Nesta página, o PHP é a fonte de verdade para preços e descontos; o JavaScript serve apenas para a prévia.

### Etapa 1 — Catálogo

- **Produtos:** apenas os com `status = 'ativo'`, agrupados em **abas por linha**. As linhas `MAT APOIO ITALLIAN - BRINDE` e `MAT APOIO ITALLIAN - VENDIDO` aparecem juntas na aba **MATERIAL DE APOIO**. Cada aba mostra a quantidade de produtos com quantidade informada.
- **Filtro de produto:** busca por nome, código ou código de barras, ocultando o que não corresponde e abrindo a aba do primeiro resultado.
- **Colunas:** Código, Cód. Barras, Produto, Preço Unit., Múlt., Quantidade, Quantidade Total, Total.
  - **Produto:** usa `desc_cliente_{idioma}`, ou `descricao_pt` quando o campo está vazio.
  - **Quantidade e Quantidade Total:** o cliente digita a quantidade em **múltiplos** (caixas), e a Quantidade Total é `quantidade × multiplo`. O valor gravado no pedido é a Quantidade Total.
- **Preço:**
  - **Venda:** coluna da moeda do cliente (`preco_padrao`, `preco_dolar` ou `preco_euro`, com `vendas_varejo` como alternativa), já com o **desconto do cliente + desconto do canal** (`desconto_cliente + desconto_canal`, somados).
  - **Bonificação (MA):** `preco_network`, sem desconto de cliente ou canal.
  - **Desconto de campanha:** quando a campanha é atingida, o preço do item aparece riscado ao lado do preço com desconto, e o item recebe o badge `-X%`.
- **Cabeçalho:** total do pedido e botão **Carrinho**, com badge da soma das quantidades digitadas.

### Campanhas Ativas

- **Quais aparecem:** um quadro recolhível no topo, que fica fixo junto com as abas, lista as campanhas **vigentes** (`campanhaVigenteSql()`) válidas para o cliente. Uma campanha é válida quando é do canal do cliente, não tem canal, ou é de clientes específicos e inclui este cliente (`campanhaValeParaCliente()`). O quadro não aparece no modo MA.
- **Cada cartão mostra:**
  - Código e badge "atingida".
  - **Gatilho**, em destaque. O texto vem da `observacao` da campanha ou, se ela estiver vazia, é montado a partir das condições: linha, grupo, subgrupo ou produto, com quantidade ou valor mínimo, ligados por `E`/`OU`, mais o total das condições.
  - **Bonificação:** "Brinde: Nx produto" (modo fixo) ou "Você escolhe (até N un. / valor): produtos" (modo selecionável).
  - **Barras de progresso:** uma por condição. Até 3 ficam visíveis, e as demais aparecem em "ver mais". Há também barras para "Σ Total das condições" e "ou Valor" (valor-alvo).
  - **Faixas escalonadas:** marcas das faixas na barra e mensagens como "Faltam X para liberar Y% OFF", "Você já tem Y% OFF, mais X e sobe para Z% OFF" e "Desconto máximo atingido".
  - **Aviso de quantidades iguais:** "As quantidades das condições precisam ser iguais", nas campanhas com `cond_mesma_qtd = 1`.
- O topo do quadro mostra o total de campanhas e quantas foram atingidas. Regras completas em [Campanhas](05-campanhas.md).

### Carrinho (offcanvas)

- Itens com `qtd × múltiplo = total un. × preço`, badge de desconto de campanha e subtotal. Botões **Avançar** (exige ao menos 1 item) e **Limpar Carrinho** (pede confirmação).
- **Persistência:** o carrinho é salvo em `localStorage` (`sis_ped_cart_{cliente_id}`) a cada alteração e restaurado ao abrir um novo pedido. Isso não vale na edição nem no modo MA. O carrinho é apagado ao finalizar o pedido.

### Etapa 2 — Resumo

- Itens agrupados por linha, com subtotal por linha e **Total Geral**. A quantidade pode ser alterada no próprio resumo.
- **Observação (opcional)**, gravada em todos os itens do lote.
- **Botão final:**
  - **Venda comum:** **Avançar para Pagamento**.
  - **Modo MA ou canal Exportação:** **Finalizar Pedido** direto, sem modal de pagamento. Para Exportação, a forma de pagamento é gravada como **"A Vista"**, tanto no cliente quanto no servidor.

### Forma de Pagamento e Crédito

- **Modal de Forma de Pagamento** (obrigatório na venda, validado também no servidor): **Pix** (destacado, **5% de desconto**), **Boleto 30 dias**, **Boleto 30/60** e **Boleto 30/60/90**. Fechar o modal limpa a seleção.
- **Desconto Pix:** 5% sobre o total do pedido em R$, gravado em `desconto_pagamento` no primeiro item do lote.
- **Crédito:** o bloco "Crédito disponível" aparece quando o cliente tem créditos aprovados com saldo. Lista os lançamentos e tem o botão **Usar crédito no pedido**.
  - **Limite** = `(valor do pedido − detalhamento fiscal) − desconto Pix`, sendo `NF = Σ qtd × preco_network × (1 + IPI/100)`.
  - **Limite ≤ 0:** um aviso informa que o crédito não pode ser usado, e o botão é desligado.
  - **Crédito maior que o limite:** o sistema pede confirmação para usar só o limite. O restante fica para outro pedido.
  - **No servidor:** o valor aplicado é limitado de novo ao limite e gravado em `credito_utilizado`, no primeiro item do lote. O saldo é abatido dos créditos aprovados por **ordem de antiguidade (FIFO)** (`creditos.valor_utilizado`).
- **Aviso de campanha atingida:** se o pedido atingiu alguma campanha, o modal **"Campanha atingida!"** lista os benefícios antes do envio (desconto %, faixa, brindes × multiplicador ou limite de escolha). "Voltar" cancela e "Continuar" envia.

### Gravação (servidor)

- **Itens e lote:** cada produto vira uma linha em `pedidos` com o mesmo `lote_id`, `status = 'comercial'`, número `PED-YYYY-NNNN`, `supervisor` do cliente, `moeda` do cliente e `cotacao` do dia. A bonificação grava `cotacao = NULL`.
- **Desconto de campanha:** recalculado no PHP, combinando o modelo legado (por quantidade de produto, linha, grupo ou subgrupo) com o modelo novo (`avaliarCampanhasDescontoAvancadas()`), e gravado em `desconto_campanha`.
- **Log:** registro em `pedido_logs` ("Pedido criado pelo cliente" / "Pedido editado pelo cliente"), com forma de pagamento e crédito usado.
- **Destino após gravar (venda nova):**
  - **Bonificação fixa de campanha** (`gerarBonificacaoCampanha()`): gera automaticamente o pedido bonificado, e a confirmação exibe "Você foi bonificado!".
  - **Bonificação selecionável** (`detectarBonificacaoSelecionavel()`) ou **Bônus de Exportação** (`bonusExportacaoSelecionavel()`): redireciona para [Bonificação Selecionável](#bonificação-selecionável-bonificacao-selecionavelphp).
  - **Nenhuma das anteriores:** redireciona para a [Confirmação do Pedido](#confirmação--pdf-pedido-pdfphp).
  - **Falha na bonificação:** não impede a confirmação da venda.

### Edição (`novo-pedido.php?editar={id}`)

- **Quando é permitida:** apenas para pedidos do próprio cliente em status `comercial`. A tela carrega todos os itens do lote, já preenchidos.
- **Descontos de campanha:** os itens que já existiam **mantêm o desconto gravado**. Itens novos são calculados. Itens que ficarem com quantidade zero são **excluídos**.
- **Pagamento:** a forma de pagamento é escolhida de novo e o Pix é recalculado. **O crédito não é reaplicado** na edição (`credito_aplicado = 0`).
- **Bonificação:** a edição não gera nova bonificação de campanha nem Bônus de Exportação.
- **Observação:** o campo não vem preenchido, e o texto salvo substitui a observação dos itens.

### Modo Bônus MA (`novo-pedido.php?modo=ma_bonus`)

- **Catálogo e preço:** apenas a aba **MATERIAL DE APOIO**, com `tipo_venda = 'bonificacao'`, preço `preco_network` e sem desconto. Não há quadro de campanhas nem carrinho persistente.
- **Saldo disponível:** um banner mostra o saldo, com a mesma fórmula do dashboard. Na edição de um pedido MA, o valor original do pedido volta ao saldo.
- **Limite:** ao **Avançar** ou ao alterar quantidades no resumo, o sistema bloqueia pedidos com total acima do saldo. Esse bloqueio existe só no navegador.
- **Ao gravar:** `bonus_ma_logs.valor_utilizado` recebe o acréscimo `novo total − total original`. Não há forma de pagamento.

## Bonificação Selecionável (`bonificacao-selecionavel.php`)

Tela "Escolha seus produtos bônus", que lê o contexto de `$_SESSION['bonus_selecionavel']` (sem ele, volta para Meus Pedidos).

- **Cartões:** um por campanha, com **limite por quantidade ou por valor** e contador "Selecionado: x / limite". O aviso "Limite excedido" desabilita **Confirmar bônus**. O mesmo limite é validado no servidor.
- **Tabela de produtos:** Código, Produto, Preço unit. (moeda da campanha), Múlt., Quantidade e Qtd. Total (`quantidade × múltiplo`).
- **Bônus de Exportação:** ao abrir a tela, um popup mostra o cálculo: valor da venda, percentual (5%) e bônus para escolher, na moeda do cliente. A escolha é feita entre **todos os produtos ativos com preço**.
- **Confirmar bônus:** `criarPedidoBonificado()` cria um **novo lote** (`LB…`) de bonificação, com status `comercial`, valor `qtd × preço exibido` e a observação "Bonificação selecionável de campanha (ref. PED-…) — {códigos}".
- **Pular:** pede confirmação ("Você não poderá selecionar depois") e não cria bônus.
- Nos dois casos, o fluxo segue para a confirmação do pedido de venda.

## Meus Pedidos (`meus-pedidos.php`)

- **Todos** os pedidos do cliente, **agrupados por `lote_id`** (item sem lote aparece sozinho) e ordenados do mais recente para o mais antigo. Os pedidos bonificados aparecem como lotes próprios.
- **Filtro por status:** Todos, Aguardando Comercial (`comercial`), Aguardando Financeiro (`financeiro`), Aguardando Faturamento (`faturado`) e Cancelado (`reprovado`). O status do lote é `MIN(status)` dos itens.
- **Colunas:**
  - **Nº Pedido:** inclui o badge "N itens" quando o lote tem mais de 1 item.
  - **Data:** com a hora de criação.
  - **Tipo:** Venda ou Bonificação.
  - **Valor:** total do lote na moeda do pedido.
  - **Status.**
  - **Ação:** botão **Detalhes**.
- Botão **Novo Pedido** e contador "N pedido(s) encontrado(s)".

## Detalhe do Pedido (`pedido.php?id={id}`)

- **Acesso:** apenas pedidos do próprio cliente. Caso contrário, a página volta para Meus Pedidos com aviso. Os valores usam o símbolo da moeda do pedido.
- **Cabeçalho:** número, status e botões **PDF** e **Voltar**.
- **Informações:**
  - Tipo de Venda e Data/hora.
  - **Valor Total**, ou **Total a Pagar** quando há Pix ou crédito, com o valor bruto riscado.
  - Forma de Pagamento, Crédito Aplicado, Desconto Pix (5%) e Observações.
- **Campanhas Atingidas** (informativo): badges de desconto ou bonificação, alvo, detalhe e brindes. Os valores são recalculados a cada visualização pelas campanhas vigentes.
- **Itens do Pedido** (todos os itens do lote):
  - **Colunas:** Produto, Código, Qtd, Preço Unit. (`valor_total / qtd`, já líquido), Desconto (`desconto_campanha` %) e Total.
  - **Rodapé:** Subtotal, Crédito aplicado, Desconto Pix e **Total a Pagar** (ou Total Geral).
- **Status do Pedido** (coluna lateral): ícone, badge e mensagem por status. Em `comercial`, inclui o botão **Editar Pedido**, que abre `novo-pedido.php?editar=`. Mostra também "Criado em".

## Confirmação / PDF (`pedido-pdf.php`)

- **Duas formas de acesso:**
  - **Após finalizar o pedido:** os IDs vêm da sessão (`pdf_pedidos_ids`), e a página abre a impressão automaticamente.
  - **Pelo botão PDF do detalhe** (`?id=`): a página verifica se o pedido é do cliente e carrega o lote, sem impressão automática.
- **Conteúdo:**
  - **Cabeçalho:** "Itallian Hairtech — Confirmação de Pedido", com status, tipo, data e supervisor.
  - **Dados do Cliente:** Razão Social, CNPJ/CPF, Cidade/Estado e Canal.
  - **Itens agrupados por linha**, com subtotal: Produto, Cód. Produto, Cód. Barras, Qtd., Preço Unit., Desconto e Valor Total.
  - **Totais:** Subtotal, Crédito aplicado, Desconto Pix e Total a Pagar (ou Total Geral do Pedido).
  - Forma de Pagamento e Observações.
  - **Rodapé:** "Gerado em".
- **Barra de ações** (não sai na impressão): aviso "Você foi bonificado!" com os itens bonificados, quando houver, e os botões **Meus Pedidos** e **Salvar / Imprimir PDF** (impressão do navegador).

## Financeiro (`financeiro.php`)

- Somente os títulos (`contas_receber`) do cliente logado. **Somente leitura:** o cliente não cria nem edita títulos.
- **Cards:** Total, Em Aberto, Vencido e Pago, todos pelo valor líquido (`valor_receber − descontos`).
- **Filtro por situação:** Todos, Em Aberto, Vencido, Pago e Cancelado.
- **Colunas:** Documento, Valor, Desconto, Líquido, Emissão, Vencimento, Pagamento e Situação. A lista segue o vencimento mais próximo, e as linhas vencidas aparecem em vermelho.

## Perfil (`perfil.php`)

- **Todos os dados cadastrais são somente leitura**, com o aviso "Para alterar seus dados, entre em contato com o suporte."
  - **Contato e Endereço:** E-mail (login), Telefone 1, Telefone 2, CEP, Endereço, Número, Complemento, Bairro, Cidade, UF e País.
  - **Dados Cadastrais** (coluna lateral): Código, Razão Social, CNPJ, Supervisor, Canal de Venda e Status. Campos vazios não são exibidos.
- **Alterar Senha:** campos Nova Senha e Confirmar Senha, ambos obrigatórios, iguais e com no mínimo 4 caracteres. Também zera `senha_temporaria`.
- Um usuário que não seja cliente é redirecionado para o dashboard admin.

## Grupo de Empresas

Permite que um mesmo login opere com vários CNPJs do mesmo grupo (`grupo_empresas_clientes`).

- **Seleção no login (`selecionar-cnpj.php`):**
  - **Quando aparece:** se o cliente pertence a um grupo com mais de uma empresa **ativa**. O login grava a lista em `grupo_opcoes` e `grupo_selecao` na sessão e redireciona para a tela "Selecionar Empresa".
  - **Tela:** cartões com razão social, CNPJ e código, já marcando a empresa do login. Inclui o link "Sair e entrar com outra conta".
  - **Validação e troca:** o servidor confere se a empresa escolhida está em `grupo_selecao` e se continua ativa. Em seguida, troca `id`, `nome` e `cnpj` da sessão.
- **Troca durante a sessão (`trocar-cnpj.php`):**
  - **Como trocar:** pelo modal **Trocar Empresa** da barra superior (a empresa atual tem o badge "Atual"), sem novo login.
  - **Validação:** a empresa precisa estar em `grupo_opcoes` e continuar ativa.
  - **Retorno:** o usuário volta à página de origem (`voltar`). Só são aceitos caminhos locais, e qualquer outro valor leva ao dashboard.

Relacionado: [Pedidos](06-pedidos.md), [Campanhas](05-campanhas.md), [Regras de Negócio](10-regras-de-negocio.md), [Multimoeda e i18n](11-multimoeda-e-i18n.md), [Autenticação e Acesso](02-autenticacao-e-acesso.md).
