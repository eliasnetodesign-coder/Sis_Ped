# Portal do Cliente — Especificação

> Documento de especificação funcional. Define **como deve se comportar**,
> não como foi implementado. Atualizar sempre que uma decisão for tomada.
> Relacionado: `02-autenticacao-e-acesso.md`, `pedidos/pedido-admin-spec.md`,
> `pedidos/descontos-spec.md`, `pedidos/i18n-spec.md`, `cadastros/campanhas-spec.md`,
> `cadastros/canal-venda-spec.md`, `cadastros/clientes-spec.md`, `cadastros/cotacao-cambio-spec.md`,
> `cadastros/produtos-spec.md`, `cadastros/bonus-material-apoio-spec.md`, `cadastros/concessao-creditos-spec.md`,
> `cadastros/grupo-empresas-spec.md`.
> **Escopo:** as telas do portal do cliente (`cliente/*.php`) e o menu do cliente em `layout/header.php`:
> dashboard, novo pedido (catálogo, carrinho, pagamento, crédito, Bônus MA), escolha de bônus, meus
> pedidos, detalhe, confirmação/PDF, financeiro, perfil e grupo de empresas. As regras de **campanha**
> (avaliação, desconto, brinde) ficam em `cadastros/campanhas-spec.md`, o **Bônus de Exportação** em
> `cadastros/canal-venda-spec.md#bonus-exportacao` e a **cotação** em `cadastros/cotacao-cambio-spec.md`.
> Aqui entra só o que é próprio do portal.
> **Acesso:** usuário `cliente` (login pelo e-mail de `clientes`).

**Versão:** 6 · **Última atualização:** 2026-12-10 · **Status:** 🟡 Em definição

---

## Acesso e Navegação <a name="acesso"></a>

### Regra definida
> O portal é exclusivo do usuário `cliente` e sempre opera sobre a empresa (CNPJ) ativa na sessão.
> Toda consulta filtra pelo `cliente_id` dessa empresa.

- **Proteção:** todas as telas exigem `requireCliente()`, e quem não é cliente volta ao login. Há duas exceções:
  - `perfil.php` usa `requireLogin()` e manda quem não é cliente para o dashboard admin.
  - `bonificacao-selecionavel.php` usa `requireLogin()`, porque o admin também usa a tela de escolha de brinde.
- **Isolamento:** pedidos, títulos, créditos e bônus são sempre lidos com `cliente_id` igual ao da empresa da sessão. Assim o cliente nunca vê dados de outro, nem trocando o ID na URL. Um pedido de outro cliente mostra "Pedido não encontrado." e volta para Meus Pedidos.
- **Menu lateral:** Dashboard, Novo Pedido, Meus Pedidos, Financeiro e Meu Perfil. O botão **Bônus MA**, com o saldo, só aparece quando há saldo (ver [Bônus MA](#bonus-ma)).
- **Barra superior:** razão social, CNPJ, badge "Cliente" e Sair (pede confirmação: "Deseja realmente sair?"). Para quem tem grupo de empresas, o nome abre o modal Trocar Empresa (ver [Grupo de Empresas](#grupo)).
- **Tema:** sempre claro. O alternador de tema é só do portal admin, para manter o visual do portal externo igual para todos os clientes.
- **Idioma e moeda:** textos em PT/EN/ES conforme `clientes.idioma` e preços na moeda do cliente (`clientes.moeda`). Ver [Idioma e Formatação](pedidos/i18n-spec.md).
- **Senha temporária:** com `senha_temporaria = 1`, um modal obrigatório pede a nova senha antes de usar o portal. Ver [Autenticação](02-autenticacao-e-acesso.md#senha-temporária-trocar-senhaphp) e a regra de senha em [Perfil e Senha](#perfil).
- **Impacto em Legados:** nenhum, a regra já está vigente.

---

## Dashboard <a name="dashboard"></a>

> **Em desenvolvimento** (2026-12-08): a tela ainda está sendo construída. As pendências desta seção
> ficam em aberto até ela ser concluída.

### Regra definida
> O dashboard resume a situação do cliente: andamento dos pedidos, valor faturado, títulos em aberto e
> Bônus MA disponível.

- **Cards de pedidos:**
  - Total de Pedidos.
  - Em Andamento: status `comercial` + `financeiro`.
  - Faturados: status `faturado`.
  - Cancelados: status `reprovado`.
  - **Estado atual:** os cards contam **itens** (linhas de `pedidos`), não lotes.
- **Valor Faturado:** soma dos pedidos faturados **em R$** (`valor_total × cotacao` quando a moeda não é BRL). Dá um único total comparável para clientes que compram em mais de uma moeda.
- **Cards financeiros** (em R$):
  - **Boletos Vencidos** e **Boletos em Aberto:** quantidade de títulos.
  - **Saldo a Pagar:** `valor_receber − descontos` dos títulos abertos e vencidos.
- **Últimos Pedidos:** os 5 itens mais recentes (Nº, Produto, Data, Qtd, Valor, Status) e o link "Ver todos". Sem pedidos, mostra "Nenhum pedido encontrado.".
- **Carrinho salvo:** se o cliente deixou um carrinho no acesso anterior, aparece o aviso "Você tem N produto(s) salvos no carrinho…" com o link "Continuar pedido". O aviso some após **7 segundos** e evita que o cliente perca um pedido montado e não enviado.
- [ ] Os cards de pedidos devem contar **lotes** (como Meus Pedidos) em vez de itens?
- [ ] Pedidos em `faturamento` (aprovados pelo Financeiro, aguardando faturamento) devem entrar em "Em Andamento"? Hoje não entram em nenhum card.
- [ ] Em "Últimos Pedidos", o valor de um pedido em USD/EUR deve aparecer com o símbolo da moeda do pedido? Hoje aparece com "R$" e o valor fica sem conversão.
- [ ] O card "Cancelados" deve incluir os pedidos com status `cancelado`? Hoje conta só `reprovado`.
- **Impacto em Legados:** contar por lote muda os números exibidos para clientes com pedidos de vários itens. Nenhum dado gravado muda.

---

## Bônus de Material de Apoio (MA) <a name="bonus-ma"></a>

### Regra definida
> O cliente usa o Bônus MA aprovado no mês num pedido de bonificação com produtos de Material de Apoio,
> até o saldo disponível. O servidor confere aprovação, saldo e registro antes de gravar.

- **Elegibilidade:** o último registro de `bonus_ma_logs` do **mês atual** tem `acao = 'aprovado'` e o cliente tem `clientes.material_apoio > 0`. O saldo usa o valor congelado na aprovação (`bonus_ma_logs.valor_ma`; logs antigos, ao vivo). A aprovação é feita no cadastro [Bônus MA](cadastros/bonus-material-apoio-spec.md).
- **Saldo:** `faturamento faturado do mês anterior (em R$) × material_apoio / 100 − valor_utilizado`. O bônus do mês é calculado sobre o que o cliente faturou no mês anterior.
- **Validade** *(confirmado em 2026-12-08)*: o saldo vale só no mês da aprovação. Na virada do mês, o portal passa a olhar a aprovação do novo mês, e o saldo não usado **expira** (não acumula), porque o bônus é concedido mês a mês.
- **Avisos:**
  - card "Bônus MA" no dashboard;
  - botão no menu lateral;
  - popup "Bônus de Material de Apoio Disponível!" com os botões "Não" e "Sim, utilizar agora", exibido **uma vez por mês por sessão** (chave `ma_popup_{id}_{mes}_{ano}`).
- **Pedido MA** (`novo-pedido.php?modo=ma_bonus`) é um benefício, não uma venda. Por isso:
  - mostra só a aba **MATERIAL DE APOIO** (linhas `MAT APOIO ITALLIAN - BRINDE` e `MAT APOIO ITALLIAN - VENDIDO`);
  - grava o tipo `bonificacao`, com preço `preco_network` e sem desconto de cliente ou canal;
  - não tem quadro de campanhas, carrinho salvo nem forma de pagamento.
- **Limite na tela:** o total do pedido não pode passar do saldo. Se passar, aparece "O valor do pedido (X) ultrapassa o saldo disponível de Bônus MA (Y)." e o pedido não avança.
- **Validação no servidor** *(decidido em 2026-12-08)*: o servidor é a fonte de verdade do Bônus MA. Assim, um envio alterado não cria bonificação sem bônus, não passa do saldo e não altera o saldo de outro cliente.
  - **Sem aprovação no mês ou com saldo zero:** o pedido de bonificação MA é recusado com "Você não possui Bônus MA disponível." e nada é gravado.
  - **Dados do formulário:** o registro MA, o saldo e, na edição, o total original do pedido são lidos do banco para o **cliente da sessão**. Os campos `ma_log_id` e `ma_original_total` do formulário não são usados.
  - **Total acima do saldo:** recusado com "O valor do pedido (X) ultrapassa o saldo disponível de Bônus MA (Y)." e nada é gravado.
  - **Estado atual (a mudar):** o tipo `bonificacao` vem do campo `modo` sem conferência, o saldo só é verificado no navegador, e `ma_log_id`/`ma_original_total` vêm do formulário sem verificar se o registro é do cliente.
- **Consumo:** ao gravar, `bonus_ma_logs.valor_utilizado` recebe `novo total − total original`. Na edição de um pedido MA, o total original volta ao saldo antes da conferência, para o cliente poder reeditar sem gastar o saldo duas vezes.
- [ ] Quais produtos o servidor aceita no pedido MA? Isso depende da regra do cadastro de produtos ("pode ser vendido / pode ser bonificado"). *(Adiada em 2026-12-08: será revista junto com a separação por canais de venda, incluindo por que não liberar para todos os clientes. Até lá continua como está.)* Hoje só a tela limita às duas linhas de Material de Apoio, e o servidor aceita qualquer produto ativo.
- **Impacto em Legados:** validar no servidor não muda pedidos MA já gravados. Valores de `valor_utilizado` que já estejam inconsistentes precisariam de correção manual.

---

## Novo Pedido — Catálogo e Preço <a name="catalogo"></a>

### Regra definida
> O cliente monta o pedido a partir dos produtos ativos, agrupados por linha, vendo o preço na sua
> moeda já com os seus descontos.

- **Produtos:** só os com `status = 'ativo'`, em abas por linha. As linhas `MAT APOIO ITALLIAN - BRINDE` e `MAT APOIO ITALLIAN - VENDIDO` ficam juntas na aba **MATERIAL DE APOIO**. Cada aba mostra quantos produtos já têm quantidade.
- **Busca:** por nome, código ou código de barras. Mostra só os produtos encontrados e abre a aba do primeiro resultado.
- **Nome do produto:** `desc_cliente_{idioma}`, ou `descricao_pt` quando vazio, para o cliente ler o nome no idioma dele.
- **Quantidade:** digitada em **múltiplos** (caixas). A Quantidade Total é `quantidade × produtos.multiplo` e é o valor gravado, o que garante que o pedido respeite a embalagem de venda.
- **Preço de venda:** coluna da moeda do cliente (`preco_padrao`, `preco_dolar` ou `preco_euro`, com `vendas_varejo` de reserva) × `(1 − (desconto_cliente + desconto_canal)/100)`. Fórmula completa em [Descontos](pedidos/descontos-spec.md#camadas).
- **Preço de bonificação:** `preco_network`, sem desconto.
- **Fonte de verdade:** o servidor recalcula preços e descontos ao gravar. Os valores da tela são uma prévia.
- **Impacto em Legados:** nenhum.

---

## Campanhas no Novo Pedido <a name="campanhas"></a>

### Regra definida
> O portal mostra as campanhas vigentes válidas para o cliente e o progresso de cada uma. As regras de
> avaliação, desconto e brinde são as de `cadastros/campanhas-spec.md`.

- **Quadro "Campanhas Ativas":** comportamento descrito em [Exibição ao cliente](cadastros/campanhas-spec.md#exibicao-cliente). O quadro pode ser recolhido, conta as campanhas atingidas, mostra até 3 barras e traz faixas, observação e aviso de quantidades iguais. Não aparece no pedido MA.
- **Aviso antes de enviar:** se o pedido atingiu alguma campanha, o modal "Campanha atingida!" lista os benefícios (desconto %, faixa, brindes × multiplicador ou limite de escolha). "Voltar" cancela e "Continuar" envia. Assim o cliente confirma sabendo o que vai ganhar.
- **Desconto gravado:** ver [Desconto de campanha no pedido](cadastros/campanhas-spec.md#pedido-sisped).
- **Estado atual (a mudar):** duas regras já decididas em `campanhas-spec.md` ainda não estão implementadas no portal:
  1. O % de campanha enviado pelo navegador (`camp_desc`) ainda é aceito quando igual ao % de qualquer campanha vigente.
  2. Na edição, itens que já existiam mantêm o % mesmo quando a quantidade é alterada.
- **Impacto em Legados:** ver [campanhas-spec](cadastros/campanhas-spec.md#pedido-sisped).

---

## Carrinho e Resumo <a name="carrinho"></a>

### Regra definida
> O carrinho fica salvo no navegador até o pedido ser gravado com sucesso. O resumo permite conferir e
> ajustar quantidades antes do pagamento.

- **Carrinho (painel lateral):** itens com `qtd × múltiplo = total un. × preço`, badge de campanha e total.
  - **Avançar** exige ao menos 1 item ("Adicione pelo menos um produto ao carrinho.").
  - **Limpar Carrinho** pede confirmação.
- **Persistência:** o carrinho fica em `localStorage`, na chave `sis_ped_cart_{cliente_id}`.
  - É gravado a cada alteração e restaurado ao abrir um novo pedido.
  - Não é usado na edição nem no pedido MA.
  - Como a chave leva o ID da empresa, trocar de CNPJ não mistura carrinhos.
- **Quando é apagado** *(decidido em 2026-12-08)*: **só depois que o pedido é gravado com sucesso**. Se a gravação falhar, o cliente volta ao Novo Pedido com os mesmos itens e vê a mensagem de erro, sem precisar montar o pedido de novo.
  - **Estado atual (a mudar):** o carrinho é apagado no envio, antes da resposta do servidor, e o erro leva para Meus Pedidos.
- **Resumo:** itens por linha com subtotal, Total Geral e quantidade editável. A Observação (opcional) vale para todos os itens do lote.
- **Botão final:**
  - venda: "Avançar para Pagamento";
  - pedido MA ou canal com condição de pagamento fixa: "Finalizar Pedido", direto (ver [Forma de Pagamento](#pagamento)).
- **Envio:** o botão fica desabilitado com "Processando...", para evitar envio duplicado.
- **Impacto em Legados:** nenhum.

---

## Forma de Pagamento <a name="pagamento"></a>

### Regra definida
> Toda venda exige forma de pagamento. O Pix dá 5% de desconto sobre o total e, como o crédito, existe
> só para pedidos em BRL. Canais com condição fixa pagam sempre "A Vista".

- **Opções:** Pix, Boleto 30 dias, Boleto 30/60 e Boleto 30/60/90, gravadas em `pedidos.forma_pagamento`.
- **Obrigatória na venda:** sem seleção, o modal mostra "Selecione uma forma de pagamento para continuar.". O servidor também recusa com a mesma mensagem, porque o Financeiro precisa da condição de pagamento para aprovar.
- **Pix:** `desconto_pagamento = 5% × total do pedido`, gravado no 1º item do lote, sem alterar `valor_total`. O objetivo é incentivar o pagamento à vista.
- **Ordem Pix × crédito** *(confirmado em 2026-12-08)*: o Pix incide sobre o **total**, e o crédito fica limitado **depois** do Pix (ver [Crédito](#credito)). Assim o total a pagar nunca fica abaixo da NF.
- **Total a Pagar** = `Total − Pix − Crédito`.
- **Pix e crédito só em BRL** *(decidido em 2026-12-08)*: clientes com moeda USD/EUR veem só as opções de boleto, sem o bloco de crédito. O servidor recusa Pix e ignora crédito em pedido que não esteja em BRL, porque Pix é um meio de pagamento brasileiro e o crédito é concedido em R$.
  - **Estado atual (a mudar):** Pix e crédito aparecem para qualquer moeda. São calculados em R$ (total convertido pela cotação) e exibidos com o símbolo da moeda do pedido.
- **Condição de pagamento fixa do canal** *(decidido em 2026-12-08)*: definida por um **campo próprio no cadastro do canal**, "Condição de Pagamento Fixa". Regra completa em [Canal de Venda](cadastros/canal-venda-spec.md#condicao-pagamento).
  - **Vazio:** o cliente escolhe a forma de pagamento.
  - **Preenchido** (A Vista, Pix ou um dos boletos): não mostra o modal, e o servidor grava essa forma em `forma_pagamento`.
  - **Pix fixo:** recebe o desconto de 5%. Cliente em USD/EUR de canal com Pix fixo volta a escolher entre os boletos.
  - O campo é independente do bônus e do nome do canal, para que mudar o nome ou o bônus não altere a forma de pagamento.
  - **Estado atual (a mudar):** a condição "A Vista" vale para o canal com "export" no nome (`canalEhExportacao()`).
- **Pedido MA:** não tem forma de pagamento.
- **Fechar o modal** limpa a seleção.
- **Impacto em Legados:**
  - O pedido em USD que já tem Pix gravado **fica como está**: mantém o valor gravado em R$, e o Comercial ajusta manualmente se precisar. A regra "só BRL" vale para pedidos novos.
  - O canal com "export" no nome é migrado **automaticamente** com "Condição de Pagamento Fixa = A Vista", para não mudar o comportamento (ver [Migração do canal Exportação](cadastros/canal-venda-spec.md#migracao-exportacao)).

---

## Crédito do Cliente <a name="credito"></a>

### Regra definida
> O cliente em BRL pode abater créditos aprovados, mas só sobre a parte do pedido que passa do
> detalhamento fiscal (NF), já descontado o Pix. Cada uso fica registrado por pedido.

- **Crédito disponível:** soma dos saldos (`valor − valor_utilizado`) dos créditos cuja última ação em `creditos_logs` é `aprovado`. O bloco só aparece para pedidos em BRL com saldo maior que zero e lista cada lançamento.
- **Limite** = `(valor do pedido − NF) − desconto Pix`, com `NF = Σ qtd × preco_network × (1 + IPI/100)`. O valor da nota fiscal é sempre pago, e o crédito só abate o que fica acima dela. Ver [Concessão de Créditos](cadastros/concessao-creditos-spec.md#consumo).
- **Limite ≤ 0:** aparece o alerta "Neste pedido não há diferença disponível…", o crédito é desligado e o pedido segue sem crédito.
- **Crédito maior que o limite:** o sistema pede confirmação para usar só o limite. O restante fica para outro pedido.
- **No servidor:**
  - o valor é limitado de novo ao limite;
  - `credito_utilizado` é gravado no 1º item do lote;
  - o valor é abatido dos créditos aprovados **do mais antigo para o mais novo** (por `creditos.data` e `id`), para consumir primeiro o crédito mais antigo.
- **Registro de uso por pedido** *(decidido em 2026-12-08)*: cada uso grava o **pedido (lote), o crédito e o valor** abatido. A devolução na [edição](#edicao) volta exatamente para os lançamentos de onde o valor saiu, e o Comercial passa a ver em qual pedido cada crédito foi usado.
  - **Estado atual (a mudar):** só existe a soma em `creditos.valor_utilizado`, sem saber qual pedido usou.
- **Impacto em Legados:** pedidos antigos não têm registro de uso. Na edição de um deles, o `credito_utilizado` gravado volta aos créditos do cliente **começando pelo último consumido**: créditos com `valor_utilizado > 0`, do mais novo para o mais antigo.

---

## Gravação do Pedido <a name="gravacao"></a>

### Regra definida
> Cada produto do pedido vira uma linha em `pedidos`. Todas as linhas têm o mesmo lote e o mesmo
> número, começam em `comercial` e são gravadas num bloco único, tudo-ou-nada.

- **Lote:** `lote_id = uniqid('L', true)`, comum a todos os itens, para o pedido ser tratado como um só na aprovação, na listagem e no PDF.
- **Campos gravados:**
  - `status = 'comercial'`;
  - `tipo_venda` (`venda` ou `bonificacao`);
  - `data_pedido` = hoje;
  - `supervisor` do cliente;
  - `moeda` do cliente;
  - `cotacao` do dia, ou `null` em bonificação (ver [Uso em Pedidos](cadastros/cotacao-cambio-spec.md#uso-pedidos));
  - `desconto_campanha`, `forma_pagamento` e `observacoes`.
- **Número do pedido** *(decidido em 2026-12-08)*: formato **`PAAMMNNNNN`**, para um número curto, que não se repete e mostra o mês do pedido.
  - **Composição:** `P` (pedido) + ano com 2 dígitos + mês com 2 dígitos + sequência de 5 dígitos que **volta a 00001 todo mês**. Exemplo: `P261200001` é o 1º pedido de dezembro de 2026. O limite é de 99.999 pedidos por mês.
  - **Um número por lote:** todos os itens do pedido recebem o mesmo número.
  - **Sequência única do sistema:** portal, novo pedido do admin, pedidos bonificados e importados do A&M usam a mesma sequência, e dois pedidos nunca recebem o mesmo número. O pedido bonificado gerado por campanha recebe o seu próprio número.
  - **Mês da sequência:** o mês em que o pedido é criado. Na edição, o pedido mantém o número.
  - **Implementado em 2026-12-10** (`proximoNumeroPedido()` em `config.php`, tabela `pedido_numeracao`): portal, novo pedido do admin, pedido bonificado e importação do A&M usam a mesma sequência; um número por lote. Números gravados antes (`PED-AAAA-NNNN`, por item, alguns repetidos) **não foram alterados**.
- **Gravação tudo-ou-nada** *(decidido em 2026-12-08)*: itens (inclusão, alteração e exclusão na edição), saldo MA, desconto Pix, crédito (com o registro de uso) e log são gravados como **um bloco só**.
  - **Falha em qualquer passo:** nada fica gravado. O cliente volta ao Novo Pedido (ou à edição) com o carrinho intacto e a mensagem "Erro: {mensagem}". Isso evita pedido incompleto ou crédito abatido pela metade.
  - **Bonificação de campanha:** é gravada **fora** desse bloco, depois. Se ela falhar, a venda não é desfeita, porque o pedido do cliente é prioridade (ver [campanhas-spec](cadastros/campanhas-spec.md#bonificacao-fechamento)).
  - **Estado atual (a mudar):** cada passo é gravado na hora, sem transação.
- **Log:** registro em `pedido_logs` ("Pedido criado pelo cliente" ou "Pedido editado pelo cliente"), com a forma de pagamento e o crédito usado.
- **Destino:** numa venda nova, o cliente passa pela bonificação (se houver) e depois pela confirmação/PDF (ver [Bonificação no Fechamento](#bonificacao)).
- **Erros:**
  - Item sem produto ativo é ignorado.
  - Sem nenhum item válido, aparece "Adicione ao menos um produto ao carrinho." e o cliente volta ao Novo Pedido.
- **Impacto em Legados:** os pedidos já gravados **mantêm o número antigo** `PED-…`, que pode estar impresso em PDFs e citado no A&M. Só os pedidos novos recebem o formato `P26MM00001`.

---

## Bonificação no Fechamento <a name="bonificacao"></a>

### Regra definida
> Numa venda nova do portal, o brinde fixo é gerado automaticamente, e a bonificação selecionável
> (de campanha ou de exportação) leva à tela de escolha antes da confirmação.

- **Regras gerais:** ver [Bonificação no fechamento](cadastros/campanhas-spec.md#bonificacao-fechamento) e [Bônus de Exportação](cadastros/canal-venda-spec.md#bonus-exportacao).
- **Tela de escolha (portal):** título "Escolha seus produtos bônus".
  - Há um cartão por campanha, com o limite (por quantidade ou por valor) e o contador "Selecionado: x / limite".
  - "Limite excedido" desabilita "Confirmar bônus", e o servidor confere de novo.
  - "Pular" pede confirmação ("Concluir sem escolher bônus? Você não poderá selecionar depois.").
  - Depois da escolha (ou de pular), o cliente vai para a confirmação/PDF.
- **Exportação:** ao abrir a tela, um popup mostra o valor da venda, o percentual e o bônus para escolher, na moeda do cliente, para ele entender de onde vem o valor.
- **Sem contexto na sessão** (por exemplo, ao recarregar a página depois de concluir): o cliente volta para Meus Pedidos. Isso impede escolher bônus duas vezes.
- **Aviso:** a confirmação mostra "Você foi bonificado!" com os itens bonificados.
- **Pedido bonificado:** recebe um número próprio da sequência única (ver [Gravação](#gravacao)).
- **Estado atual (a mudar):** o `canal-venda-spec.md` decidiu que o bônus passa a ser dado por `canal_venda.bonus_pedido_bonificado > 0` (com o % desse campo). Em produção ainda vale o canal com "export" no nome e 5% fixo (`canalEhExportacao()`, `BONUS_EXPORTACAO_PCT`). A condição "A Vista" tem um campo próprio, separado do bônus (ver [Forma de Pagamento](#pagamento)).
- **Impacto em Legados:** ver [canal-venda-spec](cadastros/canal-venda-spec.md#bonus-exportacao).

---

## Edição do Pedido <a name="edicao"></a>

### Regra definida
> O cliente pode editar o próprio pedido enquanto ele está em `comercial`. Depois disso, só a equipe
> interna altera. Na edição, observação e crédito partem do que já estava gravado.

- **Entrada:** o botão "Editar Pedido" do detalhe (só em `comercial`) abre `novo-pedido.php?editar={id}`, com todos os itens do lote preenchidos. Se o pedido estiver em outro status ou for de outro cliente, aparece "Pedido não disponível para edição.".
- **Itens:** os existentes são atualizados, os novos entram no mesmo lote e os zerados são excluídos.
- **Número:** o pedido mantém o número.
- **Campanha:** ver [Campanhas no Novo Pedido](#campanhas), onde há um estado atual a mudar.
- **Pagamento:** a forma é escolhida de novo e o Pix é recalculado.
- **Observação** *(decidido em 2026-12-08)*: a edição abre com a **observação atual preenchida**, e o cliente pode mantê-la ou alterá-la. Assim ele não apaga sem querer o que tinha escrito.
  - **Estado atual (a mudar):** o campo abre vazio, e o texto salvo substitui a observação anterior.
- **Crédito** *(decidido em 2026-12-08)*: ao editar, o crédito usado **volta ao saldo do cliente**, e o cliente escolhe de novo se usa crédito, dentro do novo limite (ver [Crédito](#credito)). O pedido nunca fica com crédito acima do limite.
  - **Como volta:** pelo registro de uso, para os mesmos lançamentos de onde saiu. Para pedidos antigos sem registro, começando pelo último crédito consumido.
  - **Onde fica gravado:** o crédito reaplicado é gravado no 1º item do lote resultante. Com isso, excluir o item que guardava o crédito não faz o registro se perder.
  - **Estado atual (a mudar):** a edição não mexe no crédito, e o cliente não pode usar, aumentar nem retirar crédito. Se o 1º item for excluído, o registro do crédito usado se perde, mas o saldo continua abatido.
- **Bonificação:** a edição não gera brinde nem bônus de exportação, para evitar brinde em dobro.
- **Pedido MA:** ver [Bônus MA](#bonus-ma).
- **Impacto em Legados:** pedidos editados que já perderam o registro do crédito precisariam de correção manual. Os demais seguem a regra de devolução de [Crédito](#credito).

---

## Meus Pedidos <a name="meus-pedidos"></a>

### Regra definida
> Lista todos os pedidos do cliente, um por lote, do mais recente para o mais antigo, com um filtro para
> cada etapa do fluxo.

- **Agrupamento:** por `lote_id`. Um item sem lote aparece sozinho, e os pedidos bonificados aparecem como lotes próprios.
- **Colunas:** Nº (com "N itens"), Data e hora, Tipo, Valor (total do lote na moeda do pedido), Status e Detalhes.
- **Filtros** *(decidido em 2026-12-08)*: cada etapa do fluxo `comercial → financeiro → faturamento → faturado` tem o seu filtro.
  - Todos;
  - Aguardando Comercial (`comercial`);
  - Aguardando Financeiro (`financeiro`);
  - **Aguardando Faturamento** (`faturamento`);
  - **Faturado** (`faturado`);
  - Cancelado (`reprovado`).
  - O status do lote é o `MIN(status)` dos itens.
  - **Estado atual (a mudar):** o botão "Aguardando Faturamento" filtra `faturado`, e os pedidos em `faturamento` não têm filtro.
- **Lista vazia:** "Nenhum pedido encontrado.". O rodapé mostra "N pedido(s) encontrado(s).".
- **Impacto em Legados:** nenhum dado muda.

---

## Detalhe do Pedido <a name="detalhe"></a>

### Regra definida
> Mostra o lote completo, com valores na moeda do pedido, o que foi abatido (crédito e Pix) e o que falta
> pagar.

- **Informações:** tipo, data e hora, Valor Total (ou Total a Pagar, com o valor bruto riscado), forma de pagamento, crédito aplicado, desconto Pix e observações.
- **Itens:** Produto, Código, Qtd, Preço Unit. (`valor_total / qtd`, já líquido), Desconto (`desconto_campanha`) e Total. O rodapé traz Subtotal, Crédito, Pix e Total a Pagar.
- **Campanhas Atingidas** *(confirmado em 2026-12-08)*: quadro informativo, **recalculado a cada visualização** com as campanhas vigentes e os preços atuais. O desconto gravado em cada item (`desconto_campanha`) é o que vale para o pedido.
- **Mensagem por status:**
  - `comercial`: "Aguardando análise do time Comercial.";
  - `financeiro`: "Em análise pelo time Financeiro.";
  - **`faturamento`:** "Pedido aprovado, aguardando faturamento.", com ícone de relógio na cor informativa, a mesma do badge "Aguardando Faturamento" *(decidido em 2026-12-08)*;
  - `faturado`: "Pedido aprovado e faturado.";
  - cancelado: "Pedido cancelado. Entre em contato com seu supervisor.".
  - **Estado atual (a mudar):** `faturamento` aparece sem mensagem e com ícone de interrogação.
- **Ações:** PDF, Voltar e, em `comercial`, Editar Pedido.
- **Edição só pelo Novo Pedido** *(decidido em 2026-12-08)*: a ação antiga de gravação `editar` do `pedido.php` é **removida**. Toda edição passa pelo Novo Pedido, com uma única regra de preço.
  - **Estado atual (a mudar):** a ação ainda existe e pode ser chamada por um envio montado à mão. Ela edita um item com outra regra de preço: sem moeda, sem desconto de canal e sem campanha.
- **Impacto em Legados:** nenhum.

---

## Confirmação e PDF <a name="pdf"></a>

### Regra definida
> O lote tem um documento de confirmação imprimível, na moeda em que o pedido foi feito, disponível logo
> após o pedido e a partir do detalhe.

- **Após o pedido:** os IDs vêm da sessão (`pdf_pedidos_ids`) e são apagados ao abrir. A impressão abre automaticamente.
- **Pelo detalhe** (`?id=`): o sistema verifica se o pedido é do cliente e carrega o lote inteiro, sem impressão automática.
- **Moeda** *(decidido em 2026-12-08)*: o PDF usa símbolo e preços da **moeda gravada no pedido**, igual ao detalhe, para que um pedido antigo não mude de moeda quando o cadastro do cliente muda.
  - **Estado atual (a mudar):** o PDF usa a moeda **atual** do cadastro do cliente.
- **Conteúdo:**
  - cabeçalho "Itallian Hairtech — Confirmação de Pedido", com status, tipo, data e supervisor;
  - dados do cliente: Razão Social, CNPJ/CPF, Cidade/Estado e Canal;
  - itens por linha, com subtotal;
  - Subtotal, Crédito aplicado, Desconto Pix e Total a Pagar;
  - forma de pagamento, observações e "Gerado em".
- **Barra de ações:** não sai na impressão. Mostra o aviso de bonificação e os botões "Meus Pedidos" e "Salvar / Imprimir PDF".
- **Sem pedido válido:** o cliente volta para Meus Pedidos.
- **Impacto em Legados:** só muda algo para clientes que trocaram de moeda depois de fazer pedidos. O PDF desses pedidos passa a mostrar a moeda original.

---

## Financeiro <a name="financeiro"></a>

> **Em desenvolvimento** (2026-12-08): a tela ainda está sendo construída. Novas pendências desta
> seção ficam em aberto até ela ser concluída.

### Regra definida
> O cliente consulta os próprios títulos a receber, só para leitura.

- **Somente leitura:** o cliente não cria nem edita títulos, porque o lançamento é feito pela equipe financeira.
- **Cards:** Total, Em Aberto, Vencido e Pago, pelo valor líquido (`valor_receber − descontos`), em R$.
- **Filtro:** Todos, Em Aberto, Vencido, Pago e Cancelado.
- **Lista:** colunas Documento, Valor, Desconto, Líquido, Emissão, Vencimento, Pagamento e Situação. A ordem é pelo vencimento mais próximo, e as linhas vencidas aparecem em vermelho.
- **Lista vazia:** "Nenhum título encontrado.".
- **Impacto em Legados:** nenhum.

---

## Perfil e Senha <a name="perfil"></a>

### Regra definida
> O cliente vê os próprios dados cadastrais sem poder alterá-los e só troca a própria senha, seguindo a
> regra de senha do sistema.

- **Dados somente leitura:** e-mail (login), telefones, endereço completo, código, razão social, CNPJ, supervisor, canal de venda e status. O cadastro é mantido pela equipe interna, e a tela avisa: "Para alterar seus dados, entre em contato com o suporte.".
- **Regra de senha** *(decidido em 2026-12-08)*: o objetivo é evitar senhas fracas como "123" ou "1234".
  - **Composição:** no mínimo **6 caracteres**, com pelo menos **1 letra** (A–Z, maiúscula ou minúscula), **1 número** (0–9) e **1 caractere especial** (qualquer caractere que não seja letra A–Z nem número). A confirmação precisa ser igual, e a senha padrão "123" fica recusada pela própria regra.
  - **Vale para todos:** clientes e usuários internos (comercial, financeiro, supervisor, TI), em toda tela em que uma senha é definida (Meu Perfil, troca obrigatória `trocar-senha.php` e qualquer outra).
  - **Mensagem:** "A senha deve ter no mínimo 6 caracteres, com pelo menos 1 letra, 1 número e 1 caractere especial.".
  - **Estado atual (a mudar):** mínimo de 4 caracteres, sem exigência de composição. A senha "123" só é recusada no `trocar-senha.php`.
- **Alterar senha:** Nova Senha e Confirmar Senha são obrigatórias, e a troca zera `senha_temporaria`. Mensagens: "Informe a nova senha.", "As senhas não conferem." e "Senha alterada com sucesso!".
- **Estado atual (a mudar):** a senha é gravada e comparada em texto puro (`login.php`, `perfil.php`, `trocar-senha.php`). Isso contraria a regra de [Senha e Acesso ao Portal](cadastros/clientes-spec.md#senha), que diz que a senha não é armazenada em texto puro.
- **Impacto em Legados:**
  - As senhas atuais que não seguem a regra **continuam valendo**. A regra só é exigida na próxima troca, e ninguém é bloqueado no login.
  - Passar a guardar a senha com hash exige migrar as senhas atuais.

---

## Grupo de Empresas <a name="grupo"></a>

### Regra definida
> Um login de um grupo de empresas escolhe com qual CNPJ operar e pode trocar durante a sessão, sem
> novo login.

- **Seleção no login** (`selecionar-cnpj.php`): quando o cliente pertence a um grupo com mais de uma empresa **ativa**, ele escolhe o CNPJ antes de entrar.
  - A tela mostra cartões com razão social, CNPJ e código, já marcando a empresa do login.
  - Há o link "Sair e entrar com outra conta".
- **Troca na sessão** (`trocar-cnpj.php`): pelo modal Trocar Empresa, em que a empresa atual tem o badge "Atual".
- **Validação:**
  - A empresa escolhida precisa estar na lista do grupo guardada na sessão no login e continuar ativa.
  - Se não estiver, aparece "Seleção inválida." ou "Empresa não encontrada.".
  - Validar no servidor impede trocar para um CNPJ fora do grupo alterando o envio.
- **Efeito:** troca `id`, `nome` e `cnpj` da sessão. O e-mail da sessão continua o do login. Pedidos, títulos, créditos, bônus e carrinho passam a ser os da empresa escolhida.
- **Retorno:** o cliente volta à página de origem. Só são aceitos caminhos locais, e qualquer outro valor leva ao dashboard, para evitar redirecionamento para sites externos.
- **Impacto em Legados:** nenhum. O cadastro do grupo está em [Grupo de Empresas](cadastros/grupo-empresas-spec.md).

---

## Critérios de Aceite

**Acesso, catálogo e carrinho**

- [ ] Dado um usuário admin logado, quando acessa `cliente/dashboard.php`, então é redirecionado para o login.
- [ ] Dado o cliente A logado, quando abre `cliente/pedido.php?id={pedido do cliente B}`, então vê "Pedido não encontrado." e volta para Meus Pedidos.
- [ ] Dado um produto com múltiplo 12, quando o cliente digita 2 na Quantidade, então a Quantidade Total mostra 24 e o item é gravado com `quantidade_total = 24`.
- [ ] Dado um cliente com `desconto_cliente = 5` e `desconto_canal = 3` e um produto de R$ 100,00, quando abre o novo pedido, então o Preço Unit. mostra R$ 92,00.
- [ ] Dado um carrinho com itens e o navegador fechado, quando o cliente volta e abre Novo Pedido, então os itens e quantidades são restaurados.
- [ ] Dado um carrinho salvo, quando o cliente abre um pedido em edição ou o pedido MA, então o carrinho salvo não é carregado.
- [ ] Dada uma falha no servidor ao gravar o pedido, quando o cliente volta ao Novo Pedido, então o carrinho está com os mesmos itens e quantidades, e a mensagem de erro aparece.
- [ ] Dado um pedido gravado com sucesso, quando a confirmação abre, então o carrinho salvo daquela empresa está vazio.

**Bônus MA**

- [ ] Dado um Bônus MA aprovado no mês atual, `material_apoio = 3` e R$ 10.000,00 faturados no mês anterior, sem uso, quando o cliente abre o dashboard, então o card e o menu mostram R$ 300,00 e o popup aparece uma única vez naquela sessão no mês.
- [ ] Dado um saldo MA de R$ 300,00 em novembro, sem uso, quando chega dezembro sem nova aprovação, então o card e o botão Bônus MA não aparecem.
- [ ] Dado um saldo MA de R$ 300,00, quando o cliente monta um pedido MA de R$ 350,00 e clica em Avançar, então vê "O valor do pedido … ultrapassa o saldo disponível de Bônus MA …" e não avança.
- [ ] Dado um saldo MA de R$ 300,00, quando o servidor recebe (com o formulário alterado) um pedido MA de R$ 350,00, então recusa com a mesma mensagem e nada é gravado.
- [ ] Dado um cliente sem aprovação MA no mês, quando o servidor recebe um pedido com `modo=ma_bonus`, então recusa com "Você não possui Bônus MA disponível." e nada é gravado.
- [ ] Dado um envio de pedido MA com o `ma_log_id` de outro cliente, quando o pedido é gravado, então só o registro MA do próprio cliente é alterado.
- [ ] Dado um pedido MA de R$ 200,00 gravado, quando o cliente o edita para R$ 250,00, então `valor_utilizado` aumenta R$ 50,00.

**Pagamento e crédito**

- [ ] Dada uma venda sem forma de pagamento selecionada, quando o cliente clica em Finalizar Pedido, então vê "Selecione uma forma de pagamento para continuar." e o pedido não é enviado.
- [ ] Dada uma venda em BRL de R$ 1.000,00 com Pix, quando é gravada, então `desconto_pagamento = 50,00` no 1º item do lote e `valor_total` não muda.
- [ ] Dado um cliente com moeda USD num canal sem condição fixa, quando abre o modal de pagamento, então vê só as três opções de boleto e não vê o bloco de crédito.
- [ ] Dado um envio de pedido em USD com `forma_pagamento = Pix` e crédito, quando o servidor grava, então recusa o Pix e não aplica crédito.
- [ ] Dado um canal com "Condição de pagamento fixa = A Vista", quando um cliente desse canal chega ao resumo, então não vê o modal de pagamento e o pedido é gravado com `forma_pagamento = 'A Vista'`.
- [ ] Dado um canal com "Condição de pagamento fixa" vazia, mesmo que o nome contenha "export", quando o cliente chega ao resumo, então vê o modal de pagamento.
- [ ] Dado um pedido em BRL de R$ 1.000,00 com NF de R$ 800,00, Pix e R$ 500,00 de crédito disponível, quando o cliente liga o crédito e finaliza, então o sistema pede confirmação para usar R$ 150,00 (200 − 50), grava `credito_utilizado = 150,00` e o Total a Pagar é R$ 800,00.
- [ ] Dado um pedido com NF maior ou igual ao valor do pedido, quando o cliente tenta usar crédito, então vê o alerta de que não há diferença disponível e o crédito é desligado.
- [ ] Dados dois créditos aprovados (o mais antigo com saldo de R$ 100,00), quando um pedido usa R$ 150,00, então o mais antigo é zerado, o mais novo é abatido em R$ 50,00 e ficam dois registros de uso desse pedido (R$ 100,00 e R$ 50,00).

**Gravação e número**

- [ ] Dado um pedido de 3 produtos, quando é gravado, então existem 3 linhas em `pedidos` com o mesmo `lote_id`, o mesmo número, `status = 'comercial'` e um registro "Pedido criado pelo cliente" em `pedido_logs`.
- [ ] Dado que o último pedido de dezembro de 2026 foi `P261200041` (de qualquer origem: portal, admin, bonificado ou importado), quando um novo pedido é gravado em dezembro de 2026, então recebe `P261200042`.
- [ ] Dado o primeiro pedido criado em janeiro de 2027, quando é gravado, então recebe `P270100001`.
- [ ] Dada uma venda nova que gera pedido bonificado de campanha, quando os dois são gravados, então o bonificado recebe o número seguinte ao da venda.
- [ ] Dado um pedido antigo `PED-2026-1234`, quando é editado, então mantém o número `PED-2026-1234`.
- [ ] Dado um erro ao gravar o 3º de 5 itens, quando a gravação falha, então nenhum item, desconto Pix, crédito, registro de uso, saldo MA ou log daquele pedido fica gravado.
- [ ] Dada uma venda gravada cuja bonificação de campanha falha, quando o fluxo termina, então a venda continua gravada.

**Bonificação e edição**

- [ ] Dada uma venda nova que atinge uma campanha de bonificação selecionável, quando é gravada, então o cliente vai para "Escolha seus produtos bônus" antes da confirmação.
- [ ] Dada a tela de escolha com o limite excedido em uma campanha, quando o cliente tenta confirmar, então o botão "Confirmar bônus" fica desabilitado.
- [ ] Dada a tela de escolha, quando o cliente clica em Pular e confirma, então nenhum pedido bonificado é criado e ele vai para a confirmação.
- [ ] Dado um pedido em `financeiro`, quando o cliente abre o detalhe, então o botão Editar Pedido não aparece e acessar `novo-pedido.php?editar={id}` mostra "Pedido não disponível para edição.".
- [ ] Dado um pedido em `comercial` com 3 itens, quando o cliente zera um item na edição e salva, então o item é excluído e o lote fica com 2 itens.
- [ ] Dado um pedido com a observação "Entregar pela manhã", quando o cliente abre a edição, então o campo Observação vem com esse texto.
- [ ] Dado um pedido com R$ 150,00 de crédito usado, quando o cliente edita e o novo limite passa a ser R$ 100,00, então os R$ 150,00 voltam aos créditos de onde saíram e o cliente pode aplicar até R$ 100,00.
- [ ] Dado um pedido com crédito usado, quando o cliente exclui na edição o item que guardava o crédito e reaplica o crédito, então o valor reaplicado fica gravado no 1º item do lote resultante.
- [ ] Dado um pedido antigo com `credito_utilizado = 80,00` e sem registro de uso, quando é editado, então os R$ 80,00 voltam aos créditos do cliente começando pelo último consumido.
- [ ] Dada a edição de uma venda, quando é salva, então nenhum brinde nem bônus de exportação é gerado.

**Listagens, detalhe e PDF**

- [ ] Dados 2 lotes do cliente (um de 3 itens), quando ele abre Meus Pedidos, então vê 2 linhas, uma delas com o badge "3 itens".
- [ ] Dado um lote em `faturamento` e outro em `faturado`, quando o cliente filtra "Aguardando Faturamento", então só o primeiro aparece. Quando filtra "Faturado", só o segundo aparece.
- [ ] Dado um pedido em `faturamento`, quando o cliente abre o detalhe, então vê "Pedido aprovado, aguardando faturamento." com ícone de relógio.
- [ ] Dado um envio `action=editar` para `cliente/pedido.php`, quando o servidor recebe, então nenhum pedido é alterado.
- [ ] Dado um pedido feito em BRL por um cliente que depois passou para USD, quando ele abre o PDF desse pedido, então os valores aparecem em R$.
- [ ] Dado um título vencido, quando o cliente abre o Financeiro, então a linha aparece em vermelho e entra no card Vencido pelo valor líquido.

**Senha e grupo de empresas**

- [ ] Dado o Perfil, quando o cliente tenta salvar a senha "abc123" (sem caractere especial), então vê "A senha deve ter no mínimo 6 caracteres, com pelo menos 1 letra, 1 número e 1 caractere especial." e a senha não muda.
- [ ] Dado o Perfil, quando o cliente salva a senha "abc12!" com a confirmação igual, então a senha é trocada.
- [ ] Dado um usuário interno na troca obrigatória, quando informa "a1!b2" (5 caracteres), então a troca é recusada com a mesma mensagem.
- [ ] Dado um cliente cuja senha atual é "1234", quando faz login, então entra normalmente, sem troca obrigatória.
- [ ] Dado um cliente cujo grupo tem 2 empresas ativas, quando faz login, então vai para "Selecionar Empresa" antes do dashboard.
- [ ] Dado o modal Trocar Empresa, quando o envio traz o ID de uma empresa fora do grupo, então o sistema mostra "Seleção inválida." e a sessão não muda.
- [ ] Dada a troca de empresa com `voltar = https://site-externo`, quando confirmada, então o cliente é levado ao dashboard.

---

## Dependências e Impactos Cruzados

- **Campanhas** (`cadastros/campanhas-spec.md`): o quadro, o desconto gravado, a regra de edição e a bonificação no fechamento são definidos lá. Uma mudança lá muda o portal sem alterar este documento. As decisões já tomadas lá, sobre o % do navegador e o recálculo na edição, ainda faltam no portal. O "Campanhas Atingidas" do detalhe continua recalculado, como já descrito lá.
- **Produtos** (`cadastros/produtos-spec.md`): a regra "o produto pode ser vendido / pode ser bonificado" foi adiada para ser revista junto com a separação por canais de venda. Ela vai definir quais produtos o servidor aceita no pedido MA e, provavelmente, no catálogo de venda e nas bonificações (ver a [pendência](#bonus-ma)). Divergência encontrada: as "flags de canal" (`vendas_distribuidor`, `vendas_varejo` e `vendas_exportacao`) estão em 0 em todos os 321 produtos ativos e não filtram nada nos pedidos. Além disso, `vendas_varejo` é usado como preço reserva no portal (`COALESCE(preço da moeda, vendas_varejo)`).
- **Canal de Venda** (`cadastros/canal-venda-spec.md`):
  - **Campos novos** "Condição de Pagamento Fixa" e "Sem Cálculo de Accademia", com migração automática do canal Exportação, registrados em [canal-venda-spec](cadastros/canal-venda-spec.md#condicao-pagamento) (v2).
  - **Bônus de exportação:** a troca para o campo `bonus_pedido_bonificado` continua decidida lá, separada da condição de pagamento.
- **Créditos** (`cadastros/concessao-creditos-spec.md`):
  - O **registro de uso por pedido** (pedido, crédito, valor) é novo. O Comercial passa a ver em qual pedido cada crédito foi usado.
  - A devolução na edição reduz `valor_utilizado`, o que pode voltar a permitir excluir um crédito que antes estava bloqueado.
  - Só créditos com última ação `aprovado` aparecem no portal, e só para pedidos em BRL.
- **Pedidos (admin) e Importa Pedido** (`pedidos/pedido-admin-spec.md`, `config.php`):
  - O número `PAAMMNNNNN` com sequência única vale para `admin/novo-pedido.php`, `criarPedidoBonificado()` e os pedidos importados do A&M, não só para o portal.
  - Os pedidos do portal entram no fluxo `comercial → financeiro → faturamento → faturado`, e o portal passa a tratar `faturamento` em Meus Pedidos e no detalhe. O dashboard ainda é pendência.
- **Autenticação** (`02-autenticacao-e-acesso.md`, `cadastros/clientes-spec.md#senha`): a regra de senha nova vale também para os usuários internos e para a troca obrigatória. A regra de não guardar senha em texto puro está no `clientes-spec.md` e ainda não está implementada.
- **Descontos e crédito** (`pedidos/descontos-spec.md`, `cadastros/concessao-creditos-spec.md#consumo`): a ordem Pix × crédito e a regra "Pix e crédito só em BRL" ficam nesta spec ([Forma de Pagamento](#pagamento), [Crédito](#credito)); o antigo `10-regras-de-negocio.md` foi removido em 2026-12-11.
- **Bônus MA** (`cadastros/bonus-material-apoio-spec.md`):
  - A aprovação gravada em `bonus_ma_logs` (mês de referência e faturamento do mês anterior) é a base do saldo no portal, e o saldo expira no mês.
  - A divergência do período ("mês anterior" × mês atual) foi corrigida na spec do Bônus MA: a tela abre no mês atual e o faturamento-base é o do mês anterior.
- **Cotação** (`cadastros/cotacao-cambio-spec.md`): a `pedidos.cotacao` gravada no portal é usada no Valor Faturado e nos totais em R$.
- **Grupo de Empresas** (`cadastros/grupo-empresas-spec.md`): a lista de empresas que podem ser escolhidas vem de `grupo_empresas_clientes`, e só as empresas ativas entram.

---

## Índice de Decisões já tomadas

- **Acesso:** portal exclusivo do `cliente`; tudo filtrado pela empresa da sessão; tema claro fixo; senha temporária obrigatória — → [Ir para Regra](#acesso)
- **Dashboard:** cards de pedidos, Valor Faturado em R$, cards de títulos, 5 últimos itens, aviso de carrinho salvo por 7 s (seção em desenvolvimento) — → [Ir para Regra](#dashboard)
- **Bônus MA:** aprovação do mês atual × faturamento do mês anterior; o saldo **expira no fim do mês**; pedido de Material de Apoio com preço Network e sem pagamento; **servidor valida aprovação, saldo e registro do próprio cliente** — → [Ir para Regra](#bonus-ma)
- **Catálogo:** só produtos ativos, abas por linha, quantidade em múltiplos, preço na moeda com desconto de cliente + canal, servidor como fonte de verdade — → [Ir para Regra](#catalogo)
- **Campanhas:** quadro e regras conforme `campanhas-spec.md`; modal "Campanha atingida!" antes de enviar — → [Ir para Regra](#campanhas)
- **Carrinho:** salvo por empresa no navegador, fora da edição e do pedido MA; **apagado só depois da gravação com sucesso**; resumo editável; envio bloqueado contra clique duplo — → [Ir para Regra](#carrinho)
- **Pagamento:** obrigatório na venda; Pix 5% sobre o total, com crédito limitado **depois** do Pix; **Pix e crédito só em BRL**; **condição fixa "A Vista" por campo próprio do canal** — → [Ir para Regra](#pagamento)
- **Crédito:** só créditos aprovados; limite = (pedido − NF) − Pix; consumo do mais antigo para o mais novo; **registro de uso por pedido** — → [Ir para Regra](#credito)
- **Gravação:** uma linha por produto com o mesmo lote; **número `PAAMMNNNNN` por lote, com sequência mensal única no sistema**; **bloco tudo-ou-nada** (bonificação fora); log do cliente — → [Ir para Regra](#gravacao)
- **Bonificação:** brinde fixo automático; escolha com limite conferido no servidor; Pular sem volta; popup da exportação; bonificado com número próprio — → [Ir para Regra](#bonificacao)
- **Edição:** só em `comercial`; itens zerados excluídos; **observação preenchida**; **crédito devolvido e reescolhido dentro do novo limite**; sem bonificação nova — → [Ir para Regra](#edicao)
- **Meus Pedidos:** um por lote; **filtros separados para Aguardando Faturamento (`faturamento`) e Faturado (`faturado`)** — → [Ir para Regra](#meus-pedidos)
- **Detalhe:** lote na moeda do pedido; Campanhas Atingidas **recalculadas**; **mensagem para `faturamento`**; **ação antiga `editar` removida** — → [Ir para Regra](#detalhe)
- **PDF:** impressão automática só após o pedido; verifica se o pedido é do cliente; **moeda gravada no pedido** — → [Ir para Regra](#pdf)
- **Financeiro:** somente leitura, valores líquidos, vencidos em vermelho (seção em desenvolvimento) — → [Ir para Regra](#financeiro)
- **Perfil e Senha:** dados só leitura; **senha com 6+ caracteres, letra, número e caractere especial, para todos os usuários**; senhas atuais valem até a próxima troca — → [Ir para Regra](#perfil)
- **Grupo de Empresas:** escolha no login e troca na sessão, validadas no servidor; retorno só para caminho local — → [Ir para Regra](#grupo)

---

## Pendências para decidir <a name="pendencias"></a>

**Em aberto:**

- [ ] **Dashboard** *(em desenvolvimento)*: os cards de pedidos devem contar lotes em vez de itens? → [Dashboard](#dashboard)
- [ ] **Dashboard** *(em desenvolvimento)*: pedidos em `faturamento` devem entrar em "Em Andamento"? → [Dashboard](#dashboard)
- [ ] **Dashboard** *(em desenvolvimento)*: em "Últimos Pedidos", o valor em USD/EUR deve usar o símbolo da moeda do pedido? → [Dashboard](#dashboard)
- [ ] **Dashboard** *(em desenvolvimento)*: o card "Cancelados" deve incluir o status `cancelado`, além de `reprovado`? → [Dashboard](#dashboard)
- [ ] **Bônus MA** *(adiada, revisar com a separação por canais)*: quais produtos o servidor aceita no pedido MA? Depende da regra "pode ser vendido / pode ser bonificado" do cadastro de produtos. → [Bônus MA](#bonus-ma)

**Decididas em 2026-12-08 (ainda não implementadas):**

- [x] Bônus MA validado no servidor: aprovação, saldo e registro do próprio cliente, sem usar `modo`, `ma_log_id` e `ma_original_total` do formulário; acima do saldo é recusado → [Bônus MA](#bonus-ma)
- [x] Saldo MA não usado **expira no fim do mês** (confirmado, já é assim) → [Bônus MA](#bonus-ma)
- [x] Carrinho apagado só depois da gravação com sucesso; em erro, volta ao Novo Pedido com os itens → [Carrinho](#carrinho)
- [x] Ordem Pix × crédito: **Pix sobre o total, crédito limitado depois** (confirmado, já é assim; `10-regras-de-negocio.md` corrigido) → [Forma de Pagamento](#pagamento)
- [x] Pix e crédito **só em BRL**; o pedido em USD que já tem Pix fica como está → [Forma de Pagamento](#pagamento)
- [x] Número `PAAMMNNNNN`, um por lote, com sequência mensal única para todo o sistema; pedidos antigos mantêm `PED-…` → [Gravação](#gravacao)
- [x] Gravação tudo-ou-nada (itens, MA, Pix, crédito, log), com a bonificação fora do bloco → [Gravação](#gravacao)
- [x] Condição "A Vista" por **campo próprio no canal**, independente do bônus e do nome → [Forma de Pagamento](#pagamento)
- [x] Edição abre com a observação preenchida → [Edição](#edicao)
- [x] Crédito na edição: devolvido ao saldo e reescolhido dentro do novo limite. Isso resolve também a perda do registro quando o 1º item é excluído. → [Edição](#edicao)
- [x] Registro de uso do crédito por pedido; pedidos antigos sem registro devolvem começando pelo último crédito consumido → [Crédito](#credito)
- [x] Filtros separados: Aguardando Faturamento (`faturamento`) e Faturado (`faturado`) → [Meus Pedidos](#meus-pedidos)
- [x] Campanhas Atingidas no detalhe **continuam recalculadas** (confirmado, já é assim) → [Detalhe](#detalhe)
- [x] Mensagem de `faturamento`: "Pedido aprovado, aguardando faturamento." → [Detalhe](#detalhe)
- [x] Ação antiga `editar` do `pedido.php` removida → [Detalhe](#detalhe)
- [x] PDF na moeda gravada no pedido → [PDF](#pdf)
- [x] Senha: 6+ caracteres com letra, número e caractere especial, para todos os usuários; senhas atuais valem até a próxima troca → [Perfil e Senha](#perfil)

---

## Changelog

| Versão | Data | O que mudou |
|---|---|---|
| 1 | 2026-12-08 | Criação inicial. Spec do Portal do Cliente derivado do código em produção (`cliente/*.php`, `layout/header.php`, `login.php`, `config.php`) e do resumo `09-portal-cliente.md`, que foi revisado na mesma data. Campanhas, Bônus de Exportação e cotação ficam como referência aos seus specs. Foram registradas como "Estado atual (a mudar)" as regras já decididas em outros specs e ainda não implementadas no portal (% de campanha do navegador, recálculo na edição, bônus pelo campo do canal, senha sem texto puro). Ficam 20 pendências abertas, levantadas na revisão do código. |
| 2 | 2026-12-08 | Pendências resolvidas com o usuário (Modo Interativo). **Decididas e não implementadas:** Bônus MA validado no servidor; carrinho mantido em caso de erro; Pix e crédito só em BRL; número `PAAMMNNNNN` por lote, com sequência mensal única no sistema; gravação tudo-ou-nada; condição "A Vista" por campo próprio do canal; observação preenchida na edição; crédito devolvido e reescolhido na edição, com registro de uso por pedido; filtros separados de faturamento; mensagem de `faturamento`; remoção da ação antiga `editar`; PDF na moeda do pedido; nova regra de senha para todos os usuários. **Confirmadas (já são assim):** saldo MA expira no mês; Pix antes do crédito; Campanhas Atingidas recalculadas. **Mantidas em aberto:** Dashboard (em desenvolvimento, 3 pendências) e os produtos aceitos no pedido MA, que dependem da nova regra de produtos a definir em `produtos-spec.md`. Financeiro marcado como em desenvolvimento. `10-regras-de-negocio.md` corrigido (ordem Pix × crédito). |
| 3 | 2026-12-08 | Regra de produtos "pode ser vendido / pode ser bonificado" **adiada**: será revista junto com a separação por canais de venda, e a pendência dos produtos aceitos no pedido MA continua aberta. Foram registradas como divergência as flags de canal sem uso (todas em 0) e o uso de `vendas_varejo` como preço reserva. Conferência em produção: nenhuma das decisões da v2 está implementada ainda. |
| 4 | 2026-12-08 | A Condição de Pagamento Fixa foi detalhada e registrada em `cadastros/canal-venda-spec.md` (v2): vazio ou qualquer forma do modal, também no novo pedido do admin, Pix fixo com 5% e só para BRL. A migração do canal Exportação passa a ser automática. |
| 5 | 2026-12-08 | Revisão das pendências restantes com o usuário: as do Dashboard (seção em desenvolvimento) e a dos produtos aceitos no pedido MA **continuam em aberto**, para definir depois. Nova pendência encontrada no código: o card "Cancelados" conta só `reprovado` e ignora `cancelado`. |
| 6 | 2026-12-10 | Número do pedido `PAAMMNNNNN` (um por lote, sequência mensal única) **implementado** em portal, novo pedido do admin, bonificação e importação do A&M (`proximoNumeroPedido()`); pedidos antigos mantêm o número. |
