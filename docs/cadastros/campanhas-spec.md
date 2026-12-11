# Campanhas — Especificação

> Documento de especificação funcional. Define **como deve se comportar**,
> não como foi implementado. Atualizar sempre que uma decisão for tomada.
> Relacionado: `../pedidos/pedido-admin-spec.md`, `../financeiro/financeiro-spec.md`,
> `../pedidos/descontos-spec.md`, `../pedidos/i18n-spec.md`, `../12-banco-de-dados.md`,
> `../13-integracoes.md`, `produtos-spec.md`, `canal-venda-spec.md`.
> **Escopo:** cadastro de campanhas do Comercial (`admin/cadastros/campanhas.php`), a avaliação das
> campanhas nos pedidos do SisPed e o uso das mesmas campanhas sobre pedidos do A&M (Análise
> Financeira e "Importa Pedido"). O cadastro antigo de campanhas do A&M (`campanhas_am`) fica fora
> deste documento — o "Importa Pedido BF" que o usava foi removido em 2026-11-10, mas a margem dos faturados do A&M com "BF" no Obs ainda o consulta (ver [Pendências](#pendencias)).
> **Acesso ao cadastro:** usuários `comercial`, `supervisor` e `tecnologia da informacao` (`requireComercial()`).

**Versão:** 10 · **Última atualização:** 2026-12-08 · **Status:** 🟡 Em definição

---

## Modelos de campanha (novo × legado) <a name="modelos"></a>

### Regra definida
> Se a campanha tem linhas em `campanha_condicoes`, ela é do **modelo novo**; senão, é **legado**.

- **Fonte de verdade da avaliação:** o PHP (`config.php`). O JS das telas de pedido apenas espelha a regra para a prévia — evita divergência entre o que o cliente vê e o que é gravado.
- **Migrações:** sempre aditivas (`ALTER TABLE ... ADD COLUMN` defensivo em `db()`) — nenhuma campanha existente deixa de funcionar quando uma coluna nova é criada.
- **Cuidado no legado:** loops legados por item devem ignorar `quantidade <= 0` — o cabeçalho do modelo novo grava `quantidade = 0` e categorias `NULL`, e sem essa barreira o desconto seria aplicado a **todos** os itens.
- **Impacto em Legados:** campanhas legadas continuam avaliadas pelo caminho antigo; hoje todas as campanhas cadastradas são do modelo novo.

---

## Cabeçalho da campanha <a name="cabecalho"></a>

### Regra definida
> Uma campanha é identificada por um **ID** numérico único e por um **Nome**, e tem canal, situação, tipo e textos de exibição.

| Campo | Regra |
|-------|-------|
| **ID** | Número sequencial gerado ao criar a campanha (`campanhas.campanha_num`), exibido como `#N` na listagem e no título do assistente. É **fixo**: não muda ao editar nem ao renomear. As campanhas que já existiam receberam IDs na ordem em que foram criadas. |
| **Nome da Campanha*** | Obrigatório (`"Informe o nome da campanha."`), até 50 caracteres e **único** (`"Já existe uma campanha com o nome ..."`) — internamente continua em `codigo_campanha`, que agrupa todas as linhas da campanha nas tabelas filhas; por isso não pode repetir (duas campanhas com o mesmo nome se misturariam). |
| **Aplicar a campanha** | `campanhas.aplicacao`: **No canal de venda** (`canal`, padrão) ou **Para clientes específicos** (`clientes`). |
| **Canais de Venda** | Só na aplicação "No canal de venda" — um ou **vários** canais (botão "Adicionar canal"), gravados em `campanha_canais` (`codigo_campanha`, `canal_venda_id`); nenhum = todos os canais; com canais = só clientes de **qualquer um** deles. O 1º canal também vai em `campanhas.canal_venda_id` (compatibilidade). |
| **Clientes da campanha** | Só na aplicação "Para clientes específicos" — clientes adicionados **um a um** por busca (nome, código ou CNPJ/CPF), gravados em `campanha_clientes` (`codigo_campanha`, `cliente_id`). Obrigatório ao menos um (`"Adicione ao menos um cliente à campanha..."`). A campanha vale **só** para esses clientes; o canal é ignorado (gravado `NULL`). |
| **Ativa/Inativa** | `campanhas.ativo`; campanha inativa é ignorada em **toda** avaliação (pedidos, Análise Financeira, Importa Pedido). |
| **Tipo** | **Desconto** ou **Bonificação**. |
| **Período (Início / Fim)** | Opcionais (`campanhas.data_inicio` / `data_fim`, ao lado do Tipo); fim ≥ início. Fora do período a campanha é ignorada como se estivesse inativa (`campanhaVigenteSql()`, data de hoje) e a listagem mostra **Agendada** / **Encerrada**. Vazio = sem limite naquele lado. |
| **Observação** | Opcional, até 1000 caracteres — texto **para o cliente**: aparece nas telas de pedido (cliente e admin) no lugar do texto da condição. |
| **Observação para o A&M** | Opcional, até **255** caracteres (`campanhas.obs_am`) — texto levado ao campo **Obs** do pedido no A&M (ver [Observação no A&M](#obs-am)). |

- **Dois campos de observação separados** — o texto comercial para o cliente ("Obtenha de 5% até 12%…") não serve como anotação curta no A&M ("Desc 12% color"); misturar os dois obrigaria a escolher um público.
- **Impacto em Legados:** `obs_am` nasce `NULL` em todas as campanhas; enquanto vazio, nada é gravado no Obs do A&M. `data_inicio`/`data_fim` nascem `NULL` — as campanhas existentes continuam valendo sem limite de período. `aplicacao` nasce `canal` — as campanhas existentes mantêm a regra por canal. Campanhas sem linhas em `campanha_canais` continuam usando o canal único de `campanhas.canal_venda_id` (`campanhaCanaisIds()`) — não precisam de migração de dados.
- **Clientes específicos só no modelo novo:** a regra é conferida no gatilho das condições (`avaliarCampanhaTrigger()`); os loops do modelo legado continuam só pelo canal único (`canal_venda_id`) — toda campanha salva pelo formulário atual já é do modelo novo.
- **Período × data do pedido:** a vigência é conferida pela **data de hoje** (momento da avaliação), não pela data do pedido — um pedido do A&M analisado depois do fim da campanha não recebe mais a campanha.

---

## Condições (gatilho) <a name="condicoes"></a>

### Regra definida
> Cada condição é um **filtro composto** (Linha E Grupo E Subgrupo E Produto, cada um opcional)
> com mínimo por **quantidade** ou **valor**; as condições combinam em **E** ou **OU**.

- **Filtro composto:** o item entra na condição se bater em **todos** os campos preenchidos do filtro (`cond_linha`, `cond_grupo`, `cond_subgrupo`, `cond_produto_id`).
- **Mínimo por condição:** `criterio_modo` = `quantidade` (`quantidade`) ou `valor` (`valor_min`), somado entre os itens do pedido que batem no filtro.
- **Operador** (`cond_operador`): **E** = todas as condições precisam ser atingidas; **OU** = basta uma.
- **Mínimo total** (opcional, `cond_total_modo` + `cond_total_min`): soma de qtd ou valor dos itens de **todas** as condições, exigido além do E/OU.
- **Condição com mínimo 0** funciona só como filtro (conta para o mínimo total). É obrigatório informar o mínimo de cada condição **ou** um mínimo total.
- **Ao menos uma condição** é obrigatória (`"Adicione ao menos uma condição..."`).
- **Multiplicador** (bonificação): `floor(atingido / mínimo)` — no E, o menor entre as condições; no OU, o maior entre as atingidas.
- **Impacto em Legados:** campanhas criadas antes do operador têm `cond_operador = 'E'` (default) — comportamento idêntico ao anterior.

---

## Tipo Desconto <a name="desconto"></a>

### Regra definida
> O desconto incide nos itens das condições ou em **alvos** explícitos, com **% fixo** (padrão ou
> por alvo) ou por **faixas escalonadas**.

- **Onde o desconto incide:** o formulário pergunta *"O desconto será aplicado sobre os itens das condições?"* (`desc_itens_cond`):
  - **Sim, nos itens das condições** (padrão) — sem alvos; o desconto recai sobre os itens que batem nas condições.
  - **Não, escolher os produtos** — alvos explícitos (`campanha_desconto_alvo`, filtro composto como as condições); obrigatório ao menos um (`"Escolha ao menos um produto a conceder o desconto..."`). Permite premiar produtos diferentes dos que disparam a campanha.
- **% fixo:** % padrão da campanha, ou % próprio por alvo; o % padrão é obrigatório, a menos que todos os alvos tenham % próprio.
- **Faixas** (`desconto_modo = 'faixas'`, `campanha_faixas` + `campanha_faixa_minimos`): a Faixa 1 é a própria campanha (mínimos + % padrão); as Faixas 2..N trocam os mínimos das condições, o mínimo total e o %.
  - Todo % de faixa é obrigatório e **maior que o da faixa anterior**; toda faixa informa o mínimo de todas as condições (e o total, se usado).
  - Nas faixas, o % por alvo é ignorado — o % vem da faixa.
  - Vale a **maior faixa atingida**.
- **Mesmas quantidades em todas as condições** (`campanhas.cond_mesma_qtd`, opção na barra "Forma do desconto", vale para fixo e faixas): além dos mínimos de cada condição (e de cada faixa), o **pedido final** precisa somar a **mesma quantidade** em todas as condições — ex.: mínimo 10 + 10; 30 × 30 aciona, 30 × 24 não. Exige operador **E**, ao menos 2 condições e todas por Quantidade (recusado ao salvar). Servidor: `avaliarCampanhaTrigger()` / `campanhaQtdsIguais()`; JS: `_campQtdsIguais()` nos novos pedidos (portal mostra "As quantidades das condições precisam ser iguais"); Análise Financeira: linha "Quantidades iguais entre as condições" no detalhe.
- **Aplicação no pedido do SisPed:** multiplicativa, sobre o preço já líquido dos demais descontos; por item vale o **maior** desconto elegível (ver [Descontos](../pedidos/descontos-spec.md#campanha)).
- **Impacto em Legados:** campanhas sem `desconto_modo` são tratadas como `fixo`; `cond_mesma_qtd` nasce `0` (desligado) em todas as campanhas existentes.

---

## Tipo Bonificação <a name="bonificacao"></a>

### Regra definida
> Ao atingir as condições, a campanha concede brinde **fixo** (lista) ou **selecionável** (o cliente escolhe até um limite).

- **Fixo** (`bonif_modo = 'fixo'`): produtos + quantidades de `campanha_bonificacao`, multiplicados pelo multiplicador.
- **Selecionável:** limite por quantidade ou valor (`bonif_limite_tipo` / `bonif_limite_valor`, obrigatório e > 0) × multiplicador; origem dos produtos (`bonif_selec_modo`) = lista de produtos (`campanha_bonificacao`) ou pool por categoria (`campanha_bonif_pool`). O pool usa **critério único** por linha (Produto, Linha, Grupo **ou** Subgrupo) — não é filtro composto como as condições. Obrigatório ao menos um produto na lista / um item no pool.
- **Pedido bonificado:** ao finalizar uma **venda nova** que aciona a campanha, cria-se um pedido separado (`tipo_venda = bonificacao`, lote próprio, status `comercial`, `cotacao = NULL`), valorizado pelo preço **Network** (`gerarBonificacaoCampanha()` / `criarPedidoBonificado()`).
  - **Não** ocorre em edição de pedido.
  - O selecionável passa por `cliente/bonificacao-selecionavel.php` (cliente e admin) antes de concluir.
- **Impacto em Legados:** nenhum — regra já vigente.

---

## Formulário e gravação <a name="formulario"></a>

### Regra definida
> Modal em **assistente passo a passo** (perguntas simples); **salvar substitui** todas as linhas do código; **excluir** passa a ser **inativar**.

- **Assistente em 6 etapas** *(decidido em 2026-10-27)*: cada etapa é uma pergunta curta, e as opções aparecem conforme o que foi escolhido. Escolhas com poucas opções são **cartões clicáveis** com título e exemplo, em vez de selects.
  1. **Identificação:** "Qual o nome da campanha?", "Em qual período ela vale?" (Início/Fim, em branco = sem limite) e "A campanha já fica ativa?".
  2. **Para quem:** "Clientes de um canal de venda" (abre "Quais canais de venda?": um select com "Todos os canais" e o botão "Adicionar canal" para incluir mais; canal já escolhido não se repete; ✕ remove) ou "Clientes específicos" (abre a busca e a lista de clientes).
  3. **Benefício:** "O que o cliente ganha?": Desconto ou Produtos bonificados. No Desconto, "Como é o desconto?": Percentual fixo ou Por faixas. Na Bonificação, "Como é o brinde?": Produtos definidos (fixo) ou O cliente escolhe (selecionável).
  4. **O que comprar:** a tabela de condições (já abre com uma linha; com faixas, mostra as colunas das faixas). Com 2+ condições aparece "O cliente precisa cumprir: Todas as condições / Qualquer uma delas". Com Desconto, 2+ condições e "Todas", aparece "As quantidades precisam ser iguais?" (Mesmas quantidades). O mínimo total fica recolhido em "Mais opções".
  5. **Detalhes:** no Desconto, o percentual (um por faixa) e "Em quais produtos o desconto é aplicado?" (Nos itens das condições / Em outros produtos). Na Bonificação, o limite e o tipo de escolha (no selecionável) e a lista de brindes ou o pool por categoria.
  6. **Revisão:** resumo legível da campanha (período, para quem, o que precisa comprar, o que ganha, onde aplica) e as duas observações opcionais.
- **Navegação:** Voltar/Próximo no rodapé e a barra de etapas no topo. "Próximo" só avança se a etapa estiver válida, com as mesmas regras do servidor (`wzValidar()`). Ao salvar, todas as etapas são conferidas e, se houver problema, o assistente vai até a etapa com erro. Na **criação**, só dá para pular para etapas já visitadas e "Salvar" aparece só na Revisão. Na **edição**, todas as etapas ficam liberadas e "Salvar" aparece em qualquer etapa. Enter em um campo avança a etapa em vez de salvar.
- **Volta ao formulário anterior:** o formulário de tela única (exibição progressiva) está no commit `f75f767`. Os nomes dos campos e o salvamento são os mesmos, então restaurar `admin/cadastros/campanhas.php` desse commit volta o layout antigo sem mudar dados.
- **Duplicar** *(decidido em 2026-11-05)*: botão ao lado de Editar na listagem. Abre o assistente com **todos** os dados da campanha (período, canais/clientes, condições, faixas, alvos, brindes, observações), como **campanha nova**: nome sugerido `"<nome> (cópia)"`, novo ID ao salvar, original intacta. Serve para criar variações sem cadastrar tudo de novo. Quando a [Aprovação](#aprovacao) for implementada, a cópia é uma criação e passa por aprovação.
- **Busca de clientes:** AJAX no próprio cadastro (`?buscar_cliente=`, mínimo 2 caracteres, até 20 resultados, ativos primeiro); cliente já adicionado aparece como "adicionado" e não se repete — a base tem milhares de clientes, por isso não é carregada inteira na página.
- **Salvar:** em transação, apaga e regrava cabeçalho, condições, alvos, pool, bonificação, faixas, canais e clientes do código original e do novo (renomear o código não deixa sobra) — evita linhas órfãs de versões anteriores.
- **Excluir = Inativar** *(decidido em 2026-10-20)*: a ação marca `ativo = 0` em vez de apagar — a campanha some de toda avaliação, mas o histórico (condições, faixas, brindes) é preservado e ela pode ser reativada pelo campo Ativa/Inativa. Evita perder a regra que explicou descontos de pedidos já feitos.
- **Estado atual (a mudar):** hoje o botão apaga só as linhas de `campanhas` (hard delete); condições, alvos, faixas e bonificação ficam órfãs no banco.
- **Listagem:** agrupada por código (condições com o operador, canais (um selo por canal; "Todos" quando nenhum) — ou, em clientes específicos, "N cliente(s)" com os nomes —, tipo, desconto/bonificação, onde incide, status, observação). Status: **Ativa**, **Inativa**, **Agendada** (antes do início) ou **Encerrada** (após o fim), com o período abaixo (`dd/mm/aaaa a dd/mm/aaaa`, `…` no lado vazio); **inativas** e **encerradas** ficam esmaecidas; **agendadas** aparecem normais, só com o selo "Agendada" *(decidido em 2026-11-04 — agendada esmaecida parecia inativa)*. Campanhas com "Mesmas quantidades" mostram "Quantidades iguais entre as condições". Listas longas mostram 3 itens e "+N mais"; quando os alvos são iguais às condições, mostra "Aplica nos mesmos produtos das condições".
- **Erros de validação:** exibidos como mensagem (flash) no topo da tela; nada é gravado parcialmente (rollback). As regras do servidor também são conferidas no navegador, etapa por etapa (`wzValidar()`), sem perder o que foi digitado.
- **Impacto em Legados:** ao **editar** uma campanha legada, o formulário monta as condições a partir de produtos/categoria + quantidade antigos; ao salvar, ela passa a ser do modelo novo. Campanhas já apagadas antes da mudança não são recuperadas; as linhas órfãs delas podem ser removidas numa limpeza única.

---

## Aprovação da campanha <a name="aprovacao"></a>

### Regra definida
> Toda campanha **criada** é submetida à aprovação de um **usuário** ou de um **grupo de usuários**
> definido como aprovador; enquanto não for aprovada, ela não vale em nenhuma avaliação.

*(decidido em 2026-11-05)*

- **Aprovador** *(decidido em 2026-11-05)*: definido **uma vez em Configurações**, valendo para todas as campanhas — um usuário específico **ou** um grupo. **Grupo = tipo de acesso** (`usuarios.tipo_acesso`, ex.: Diretoria): qualquer usuário desse tipo pode aprovar; não haverá cadastro de grupos. No grupo, basta a aprovação de **um** dos integrantes.
- **Situação da aprovação:** **Pendente** (ao salvar a criação), **Aprovada** ou **Reprovada**.
- **Pendente ou Reprovada:** a campanha é ignorada em **toda** avaliação (pedidos do SisPed, portal, Análise Financeira, Importa Pedido), como se estivesse inativa — mesmo com "Ativa" e dentro do período.
- **Listagem:** mostra o selo da situação ("Aguardando aprovação" / "Reprovada"), além do status Ativa/Inativa/Agendada/Encerrada, e um filtro de pendentes.
- **Aviso ao aprovador** *(decidido em 2026-11-05)*: além do filtro de pendentes na tela de Campanhas, o painel (dashboard) do aprovador mostra um aviso com a quantidade de campanhas aguardando aprovação e link para elas. Sem e-mail.
- **Campanha aprovada não pode ser editada** *(decidido em 2026-11-05)*: o assistente abre só para leitura; o único ajuste permitido é o **período** (Início/Fim). Para mudar regras, duplica-se a campanha (ver [Duplicar](#formulario)) e inativa-se a antiga.
  - **Mudança de período:** grava um **histórico** (quem, quando, período anterior → novo) e exige **nova aprovação**. Enquanto a nova aprovação não sai, a campanha **continua valendo no período antigo** (já aprovado); aprovada, passa a valer o novo; reprovada, fica o antigo.
- **Ativar/Inativar** *(decidido em 2026-11-05)*: **inativar** uma campanha aprovada vale na hora (tirar o benefício é seguro); **reativar** volta para aprovação. As duas ações entram no histórico.
- **Campanha pendente ou reprovada** (nunca aprovada) pode ser editada livremente por quem criou; salvar uma reprovada a devolve para Pendente.
- **Registro:** guarda quem aprovou ou reprovou e quando; quem reprova informa o motivo, exibido para quem criou.
- **Quem cria não aprova a própria campanha**, mesmo que faça parte do grupo aprovador.
- **Estado atual (a mudar):** não há aprovação — a campanha vale assim que é salva como ativa. Também não existe cadastro de grupos de usuários (o único agrupamento hoje é o `usuarios.tipo_acesso`).
- **Impacto em Legados:** as campanhas já cadastradas antes da regra entram como **Aprovadas**, para não pararem de valer.

---

## Exibição ao cliente (Novo Pedido do portal) <a name="exibicao-cliente"></a>

### Regra definida
> No novo pedido do portal do cliente, as campanhas ativas do canal aparecem num quadro com o
> progresso de cada condição, para o cliente ver o que falta para ganhar o desconto/brinde.

- **Quadro de campanhas** (`cliente/novo-pedido.php`): cartões em grade, com contador de campanhas atingidas; o quadro pode ser **recolhido**.
- **Barras de progresso:** uma por condição (comprado × mínimo) e uma para o mínimo total, se houver; até **3** condições visíveis e as demais em "ver mais".
- **Faixas:** cada barra mostra as marcas das faixas (atingidas em verde, próxima em destaque) e a frase do que falta para a próxima: *"Faltam X para liberar Y% OFF"*.
- **Observação da campanha:** quando preenchida, aparece no lugar do texto da condição.
- **Mesmas quantidades:** quando as condições somam quantidades diferentes, o cartão mostra *"As quantidades das condições precisam ser iguais"*; nas faixas, se os mínimos da próxima faixa já foram atingidos, a régua mostra esse aviso em vez de "Faltam X".
- **Período:** campanha fora do período não aparece no quadro (mesmo filtro da avaliação).
- **Clientes específicos:** a campanha só aparece no portal para os clientes da lista (`campanhaValeParaCliente()`). No novo pedido do **admin**, o chip indica "Só para clientes específicos" e a prévia em JS só aplica o desconto quando o cliente selecionado está na lista (`_campValeCliente()`).
- **Idiomas:** textos do quadro traduzidos via `lang.php` (pt/en/es).
- **Admin** *(decidido em 2026-10-20)*: o novo pedido do admin (`admin/novo-pedido.php`) passa a ter **o mesmo quadro**, com o mesmo comportamento — quem lança o pedido pelo cliente vê o que falta para cada campanha. **Estado atual (a mudar):** o admin aplica as campanhas, mas ainda não tem o quadro.
- **Impacto em Legados:** nenhum — apenas exibição.

---

## Desconto de campanha no pedido do SisPed <a name="pedido-sisped"></a>

### Regra definida
> Na criação do pedido (portal do cliente e admin), cada item recebe o **maior** % de campanha
> elegível, gravado em `pedidos.desconto_campanha` e aplicado por último, de forma multiplicativa.

- **Cálculo por item:** maior % entre as campanhas legadas (mínimo pela soma do pedido na mesma linha/grupo/subgrupo ou nos produtos da campanha) e as do modelo novo (`avaliarCampanhasDescontoAvancadas()` + alvos). O desconto de campanha não se soma a outro desconto de campanha — evita desconto acumulado em cascata entre campanhas.
- **Valor do item:** preço × (1 − cliente+canal) × (1 − comercial) × (1 − diretoria) × (1 − campanha) — ver [Descontos](../pedidos/descontos-spec.md#camadas).
- **Tipo de venda Bonificação:** não recebe desconto de campanha (o item já sai com valor 0).
- **% vindo da prévia (JS)** *(decidido em 2026-10-20)*: **ignorado** — vale só o % calculado no servidor; a prévia é apenas visual. **Estado atual (a mudar):** o servidor aceita o % do navegador quando ele é igual ao % de **qualquer** campanha cadastrada, sem conferir se ela cobre o produto — permite forjar desconto alterando o envio.
- **Edição (portal e admin)** *(decidido em 2026-10-20)*: itens que já existiam e **não tiveram a quantidade alterada** mantêm o % de campanha gravado; itens **novos** ou com **quantidade alterada** são recalculados pelas campanhas vigentes — campanha encerrada ou alterada não muda pedido já feito, e o pedido não se comporta diferente conforme quem edita.
  - **Estado atual (a mudar):** o portal preserva o % de todo item existente (mesmo com qtd alterada); o admin recalcula todos os itens do lote (`recalcularDescontosCampanha()` / `melhorCampanhaItem()`).
- **Pedido importado do A&M** *(decidido em 2026-10-20)*: editar no admin **não aplica desconto de campanha** — o % da campanha já está no % Diretoria (ver [Importa Pedido](#importa-pedido)); aplicar de novo daria desconto em dobro. Identificação: observação do pedido começando com *"Importado do sistema A&M"*. **Estado atual (a mudar):** a edição reaplica a campanha por cima.
- **Exibição:** o detalhe do pedido no portal do cliente (`cliente/pedido.php`) mostra o quadro **"Campanhas Atingidas"** (informativo, recalculado pelos itens atuais: % ou brinde, alvo e o atingido de cada condição); os PDFs do pedido (admin e cliente) mostram o % de campanha de cada item.
- **Impacto em Legados:** pedidos já gravados mantêm o `desconto_campanha` da época; com a nova regra de edição, só itens novos ou com quantidade alterada passam a usar as campanhas atuais. Pedidos importados do A&M que já foram editados (e podem estar com desconto em dobro) **não** são corrigidos automaticamente.

---

## Bonificação no fechamento do pedido <a name="bonificacao-fechamento"></a>

### Regra definida
> Só em **venda nova** (não em edição, não em pedido de bonificação), ao concluir o pedido o sistema
> gera o brinde fixo e, havendo bonificação selecionável, leva o usuário à tela de escolha.

- **Bonificação fixa:** pedido bonificado criado automaticamente (`gerarBonificacaoCampanha()`), com observação *"Bonificação automática de campanha (ref. Nº) — códigos"*; o usuário vê o aviso com os itens gerados.
- **Bonificação selecionável:** redireciona para `cliente/bonificacao-selecionavel.php` (cliente **e** admin) com as campanhas atingidas, o limite de cada uma e os produtos elegíveis.
  - **Múltiplo de venda:** a quantidade escolhida é multiplicada pelo múltiplo do produto (`produtos.multiplo`).
  - **Limite:** por quantidade (soma das unidades) ou por valor (soma × preço exibido na seleção); passar do limite em qualquer campanha recusa a seleção com *"Campanha X: quantidade/valor selecionado excede o limite."* e volta para a tela.
  - **Gravação:** um pedido bonificado com observação *"Bonificação selecionável de campanha (ref. Nº) — códigos"*, valorizado pelo **preço exibido na seleção** (o mesmo que o cliente viu).
  - **Pular:** o usuário pode seguir sem escolher — nenhum brinde é criado.
  - **Retorno:** portal do cliente → PDF do pedido; admin → detalhe do pedido.
- **Canal de Exportação:** o bônus de exportação (% da venda) entra na **mesma tela** de escolha, como mais uma campanha selecionável por valor — ver [Canal de Venda](canal-venda-spec.md#bonus-exportacao).
- **Falha na bonificação:** não impede a conclusão da venda (erro ignorado) — o pedido do cliente é prioridade.
- **Impacto em Legados:** nenhum — vale para os pedidos concluídos a partir de agora; pedidos antigos não geram brinde retroativo.

---

## Avaliação sobre pedidos do A&M <a name="avaliacao-am"></a>

### Regra definida
> Pedidos do A&M são avaliados contra as **mesmas campanhas ativas do Comercial**, pelo mesmo motor dos pedidos do SisPed (`campanhasComercialAvaliarPedido()`).

- **Produto:** código do item no A&M → `produtos.codigo_produto`; linha/grupo/subgrupo vêm do cadastro do SisPed. Item sem cadastro não entra em nenhuma campanha.
- **Canal:** "Pedido Accademia" do Cadastro de Distribuidores do A&M — `SIM` = canal **Distribuidor**, `NAO` = **Varejo**; sem o dado, o canal do cliente no SisPed. Mesma leitura usada no check de ST — o canal do A&M é a referência mais atual do cliente.
- **Critério por valor:** usa o **"Valor Total" do item no próprio pedido do A&M** (já com os descontos), não o preço de tabela do SisPed — decisão do usuário em 2026-10-20, mantendo o comportamento do modelo antigo (`campanhas_am`).
- **% esperado por item:** maior % das campanhas de desconto acionadas cujo alvo cobre o item; sem campanha = **0%**. Só o **% Diretoria** do item é comparado (não o % Negociação).
- **Onde procurar o brinde** *(decidido em 2026-10-20)*: no **próprio pedido** de venda **e** nos pedidos **Tipo "B"** (bonificação) do mesmo cliente no período analisado — no A&M o brinde costuma ser lançado em pedido separado. **Estado atual (a mudar):** só no próprio pedido.
- **Bonificação fixa:** qtd encontrada ≥ qtd esperada; itens de brinde não passam pela regra do % Diretoria.
- **Bonificação selecionável** *(decidido em 2026-10-20)*: passa a ser **conferida pelo limite** — reprova se os brindes da campanha encontrados (produtos da lista/pool) passarem do limite (quantidade ou valor) × multiplicador; escolher **menos** que o limite não reprova. **Estado atual (a mudar):** não é conferida.
- **Limite por valor na bonificação selecionável** *(decidido em 2026-11-05)*: os brindes encontrados são valorizados pelo **valor do item no pedido do A&M** (o mesmo critério do "Valor Total" usado nas condições). **Estado atual (a mudar):** a conferência pelo limite ainda não existe.
- **Sem filtro "BF":** todo pedido é avaliado; o Obs do pedido no A&M não interfere.
- **Período:** só entram campanhas vigentes **na data da análise** (ver [Cabeçalho](#cabecalho)).
- **Clientes específicos:** o cliente do pedido do A&M é localizado no SisPed — na Análise Financeira pelo **código do cliente** (`clientes.codigo_cliente`), no Importa Pedido pelo cliente identificado/selecionado na importação. Cliente não localizado não recebe campanhas de clientes específicos.
- **Impacto em Legados:** substitui, na Análise Financeira e no "Importa Pedido", o uso de `campanhas_am`. Resultados de buscas da Análise Financeira feitas antes da mudança (arquivos de job) não têm o detalhe novo — basta buscar de novo.

---

## Análise Financeira — check 4 (Campanhas) <a name="analise-financeira"></a>

### Regra definida
> Um pedido passa no check 4 quando **nenhum item** tem % Diretoria acima do esperado (+0,01 de
> tolerância) **e** todas as bonificações fixas acionadas estão com o brinde no pedido.

- **Motivos de item reprovado:** `acima_da_faixa` (acima do % da campanha que cobre o item), `campanha_nao_atingida` (produto de campanha que o pedido não atingiu), `sem_campanha` (nenhuma campanha cobre o item), `nao_cadastrado` (código fora do SisPed).
- **Peso na liberação:** o check 4 entra no "conforme" do pedido (checkbox pré-marcado) e no "aprovado" do cliente, junto com atrasos, limite de crédito e ST.
- **Tela — card "4) Campanhas":** botões **vermelhos** para pedidos reprovados e **verdes** para pedidos aprovados com campanha a mostrar; ambos abrem o mesmo modal.
- **Tela — modal do pedido:** itens fora de campanha; campanhas atingidas (linha **clicável** abre as condições); campanhas **não atingidas** em que o pedido tem produtos; bonificações.
- **Condições no modal:** para cada condição, comprado × mínimo da faixa atingida (ou da Faixa 1, se não atingida), ✓/✗ e os itens do pedido que entraram — explica por que a campanha foi ou não atingida sem abrir o cadastro. Com "Mesmas quantidades", aparece a linha extra **"Quantidades iguais entre as condições"** com as quantidades de cada condição (ex.: `30 · 24 un.`) e ✓/✗.
- **Resumo do cliente:** por campanha, a soma atingida entre os pedidos e o **maior %/faixa** atingidos — cada pedido é avaliado isoladamente (a faixa não é recalculada sobre a soma).
- **Impacto em Legados:** ver [Avaliação sobre pedidos do A&M](#avaliacao-am).

---

## Importa Pedido (A&M → SisPed) <a name="importa-pedido"></a>

### Regra definida
> O botão **"Importa Pedido"** busca o pedido no A&M, avalia **todo** pedido pelas campanhas do
> Comercial (sem olhar o Obs) e permite aplicar o % das campanhas no % Diretoria.

- **Prévia:** por item, campanha e % Diretoria esperado; campanhas atingidas (com faixa); bonificações; texto que irá para o Obs do A&M.
- **Seleção de campanhas** *(2026-10-23)*: a tabela "Campanhas atingidas" tem um checkbox por campanha — todas com % > 0 vêm marcadas, as de 0% ficam desabilitadas. Desmarcar uma campanha zera o % Diretoria dos itens dela (no SisPed e no A&M) e tira o texto dela do Obs; a prévia recalcula na hora. O formulário envia os IDs marcados (`campanhas_sel`); ausente = todas.
- **"Aplicar descontos de campanha no % Diretoria":** só com esse clique o % Diretoria de cada item é trocado pelo % da campanha; item fora de campanha fica com **0**. Sem o clique, importa com o % Diretoria do A&M — mantém o comportamento anterior para quem não quer mexer.
- **Recalculado no servidor** na confirmação — não confia no % vindo do navegador; só respeita a lista de campanhas marcadas.
- **"Gravar também no A&M"** (aparece após aplicar, marcado por padrão, com confirmação): grava o % Diretoria nos itens do pedido do A&M, valida e executa "Conclui Pedido"; registra em `descontos_diretoria_am_logs`.
- **Bloqueios da importação:** produto não cadastrado, sem valor na tabela de preços ou sem custo na competência do mês.
- **Observação no pedido do SisPed:** `"Importado do sistema A&M — Pedido Nº X"` (sem a tag "(BF)").
- **"Importa Pedido BF":** **removido em 2026-11-10** (botão, modal, prévia `&bf=1` e gravação da tag "(BF)"). O "Importa Pedido" cobre os casos do BF.
- **Impacto em Legados:** pedidos importados antes desta mudança não são reprocessados. Pedidos importados pelo BF até 2026-11-10 mantêm a observação `"Importado do sistema A&M (BF) — Pedido Nº X"`.

---

## Observação no A&M <a name="obs-am"></a>

### Regra definida
> Ao gravar no A&M pelo "Importa Pedido", o campo **Obs** do pedido no A&M é **substituído** pela
> "Observação para o A&M" das campanhas atingidas, separadas por `", "`.

- **Só entram** campanhas atingidas com % > 0 e com o campo preenchido; textos repetidos aparecem uma vez.
- **`{pct}`** no texto vira o % atingido, já com o símbolo (`"Desc {pct} color"` → `"Desc 12% color"` na faixa de 12%) — o Obs acompanha a faixa e mudanças futuras de % sem editar o texto.
- **Sem prefixo:** vai exatamente o texto cadastrado (o "Importa Pedido BF" usa o prefixo `"BF-"`; este não).
- **Nenhuma campanha com o campo preenchido:** o Obs do A&M **não é alterado**.
- **% por alvo diferente na mesma campanha:** `{pct}` mostra o **maior** deles.
- **Exemplo recomendado:** Coloração + Oxidantes `Desc {pct} color` · Lavatório `Desc {pct} Lav` · Black Friday `Desc {pct} BF` → `Desc 12% color, Desc 20% Lav, Desc 15% BF`.
- **Limite de 50 caracteres** *(decidido em 2026-10-20)*: o A&M guarda só **50 caracteres** no Obs e corta o resto em silêncio — a tela não tem limite (`textarea` sem `maxlength`), mas os Obs gravados em 2026 param em exatamente 50, cortados no meio da palavra (ex.: `BF-Desc. 22% color, Desc. 5% selec, Desc. 10% lanc`). Se o texto montado passar de 50, o sistema **corta em 50** e **avisa na tela antes de gravar**, mostrando o texto que vai ficar. **Estado atual (a mudar):** envia o texto inteiro.
- **Recomendação de cadastro:** textos curtos (sigla + `{pct}`), porque várias campanhas dividem os mesmos 50 caracteres.
- **Impacto em Legados:** nenhum — campo novo, vazio por padrão.

---

## Helpers centrais (`config.php`) <a name="helpers"></a>

| Função | Papel |
|--------|-------|
| `campanhasAgrupadas()` | Campanhas ativas **e vigentes** agrupadas por código, com condições |
| `campanhaVigenteSql($alias)` | Filtro SQL: ativa e dentro do período (`data_inicio`/`data_fim`, data de hoje) — usado também nas consultas de campanhas de `admin/pedido.php`, `admin/novo-pedido.php` e `cliente/novo-pedido.php` |
| `ctxCampanha($itens, $canal, $clienteId)` | Contexto do pedido (qtd/valor por categoria + itens normalizados + canal e cliente) — todos os chamadores passam o cliente do pedido |
| `campanhaValeParaCliente($row, $canal, $clienteId)` | Aplicação da campanha: clientes específicos (lista `campanha_clientes`) ou canais (nenhum = todos; senão o canal do cliente precisa estar entre eles) — espelhado em JS por `_campValeCliente()` no novo pedido do admin; usado no gatilho, nas campanhas não atingidas do A&M e no filtro do portal |
| `campanhasCanais()` / `campanhaCanaisIds($row)` | Canais por campanha (`campanha_canais`, cache por requisição) / canais de uma campanha, com fallback para `canal_venda_id` |
| `campanhasClientes()` | Clientes específicos por campanha (`codigo => [cliente_id => true]`, cache por requisição) |
| `avaliarCampanhaTrigger($rows, $conds, $ctx)` | Gatilho (E/OU, mínimo total, mesmas quantidades, multiplicador) — espelhado em JS por `_campAvaliar()` / `_campQtdsIguais()` nos novos pedidos |
| `campanhaQtdsIguais($rows, $qtds)` | Regra "Mesmas quantidades": true se desligada ou se todas as condições somam a mesma quantidade |
| `campanhaFaixaAtingida($code, $rows, $conds, $ctx)` | Maior faixa atingida (sem faixas = a própria campanha) |
| `avaliarCampanhasDescontoAvancadas($ctx)` | % e alvos das campanhas de desconto acionadas (pedidos do SisPed) |
| `detectarBonificacaoSelecionavel($itens, $canal, $clienteId)` | Pool da bonificação selecionável |
| `campanhasComercialAvaliarPedido($itens, $canal, $clienteId)` | Avaliação de um pedido do A&M (check 4 e Importa Pedido) |
| `campanhasComercialTextoObsAM($atingidas)` | Monta o Obs do A&M a partir de `obs_am` |
| `canalVendaIdAEM($pedidoAccademia, $fallback)` | Canal do pedido do A&M (Distribuidor/Varejo) |

---

## Critérios de Aceite

- [ ] Dado uma campanha E com "Subgrupo COLORAÇÃO ≥ 360 un." e "Subgrupo OXIDAÇÃO PROFISSIONAL ≥ 30 un.", quando o pedido tem 400 un. de coloração e nenhum oxidante, então a campanha não é atingida e os itens de coloração têm % esperado = 0%.
- [ ] Dado a mesma campanha com faixas 5% / 8% / 12%, quando o pedido atinge os mínimos da faixa 3, então o % esperado dos itens é 12% e o modal mostra "(faixa 3)".
- [ ] Dado um pedido do A&M com item de % Diretoria 8% numa campanha atingida de 5%, quando a Análise Financeira roda, então o item aparece em vermelho com motivo "Acima da faixa" e o pedido não fica "conforme".
- [ ] Dado um pedido com % Diretoria > 0 num produto que não pertence a nenhuma campanha ativa, quando a Análise Financeira roda, então o motivo é "Nenhuma campanha atingida cobre este produto".
- [ ] Dado um pedido que passou no check 4 e tem campanha atingida, quando o usuário clica no botão verde do pedido e depois na linha da campanha, então vê cada condição com comprado, mínimo, ✓/✗ e itens.
- [ ] Dado uma campanha inativa, quando qualquer avaliação roda (pedido, Análise Financeira, Importa Pedido), então ela é ignorada.
- [ ] Dado "Pedido Accademia = SIM" no A&M e uma campanha restrita ao canal Varejo, quando o pedido é avaliado, então a campanha não se aplica.
- [ ] Dado o "Importa Pedido" sem clicar em "Aplicar", quando o usuário confirma, então o pedido é criado com o % Diretoria vindo do A&M.
- [ ] Dado o "Importa Pedido" com "Aplicar", quando o usuário confirma, então item coberto por campanha recebe o % da campanha e item fora de campanha recebe 0%.
- [ ] Dado as campanhas atingidas com `obs_am` "Desc {pct} color" (12%) e "Desc {pct} Lav" (20%), quando o usuário grava no A&M, então o Obs do A&M fica `Desc 12% color, Desc 20% Lav`.
- [ ] Dado nenhuma campanha atingida com `obs_am` preenchido, quando o usuário grava no A&M, então o Obs do A&M permanece inalterado.
- [ ] Dado uma Faixa 2 com % menor ou igual ao da Faixa 1, quando o usuário salva a campanha, então o sistema recusa com "Faixa 2: o percentual deve ser maior que o da faixa anterior."
- [ ] Dado uma campanha de desconto com "Não, escolher os produtos" e nenhum produto escolhido, quando o usuário salva, então o sistema recusa com "Escolha ao menos um produto a conceder o desconto...".
- [ ] Dado um usuário do tipo `financeiro`, quando acessa `admin/cadastros/campanhas.php`, então é redirecionado ao dashboard com "Acesso restrito ao módulo Comercial."
- [ ] Dado uma campanha por faixas com o cliente entre a Faixa 1 e a Faixa 2, quando ele monta o pedido no portal, então o quadro mostra "Faltam X para liberar Y% OFF" com o que falta para a Faixa 2.
- [ ] Dado dois produtos cobertos por campanhas de 10% e 15%, quando o pedido é criado, então o item recebe `desconto_campanha = 15` (o maior), não 25%.
- [ ] Dado um pedido do tipo Bonificação com itens de uma campanha atingida, quando é criado, então nenhum item recebe desconto de campanha.
- [ ] Dado um pedido com item a 12% de campanha, quando o cliente edita o pedido no portal e só adiciona outro item, então o item original continua com 12%.
- [ ] Dado um lote no status `comercial`, quando o admin altera a quantidade de um item, então o % de campanha de todos os itens do lote é recalculado pelas campanhas ativas.
- [ ] Dado uma campanha selecionável com limite de 10 un. e um produto com múltiplo 6, quando o usuário escolhe 2, então a seleção (12 un.) é recusada com "excede o limite".
- [ ] Dado uma venda nova que atinge uma bonificação fixa, quando o pedido é concluído, então um pedido bonificado separado é criado com a observação "Bonificação automática de campanha".
- [ ] Dado a edição de um pedido existente que atinge uma bonificação, quando é salvo, então nenhum pedido bonificado é gerado.
- [ ] Dado um pedido importado do A&M com % Diretoria 20% (Lavatório), quando o admin altera a quantidade de um item, então `desconto_campanha` fica 0 e o valor considera só os 20% do % Diretoria.
- [ ] Dado um item gravado com 12% de campanha e a campanha depois alterada para 8%, quando o pedido é editado (portal ou admin) sem mudar a quantidade desse item, então ele continua com 12%; quando a quantidade dele é alterada, então é recalculado com 8%.
- [ ] Dado um envio do formulário de novo pedido com `camp_desc = 20` num item que nenhuma campanha cobre, quando o pedido é criado, então o item é gravado com 0% de campanha.
- [ ] Dado uma campanha ativa, quando o usuário clica em Excluir e confirma, então ela fica com `ativo = 0`, some da avaliação e continua na listagem como Inativa, com condições e faixas preservadas.
- [ ] Dado o novo pedido do admin, quando o usuário adiciona itens de uma campanha por faixas, então vê o mesmo quadro de progresso do portal, com "Faltam X para liberar Y% OFF".
- [ ] Dado uma campanha selecionável com limite de 12 un. atingida 1 vez, quando o pedido de venda e os pedidos Tipo B do cliente somam 18 un. dos brindes elegíveis, então o check 4 reprova o pedido; com 12 un. ou menos, passa.
- [ ] Dado uma bonificação fixa cujo brinde está num pedido Tipo B do mesmo cliente no período, quando a Análise Financeira roda, então o brinde é encontrado e o check passa.
- [ ] Dado uma campanha ativa com período 01/11/2026 a 30/11/2026, quando um pedido é avaliado em 27/10/2026 ou em 01/12/2026, então ela é ignorada e a listagem mostra "Agendada" / "Encerrada"; em 15/11/2026 ela vale.
- [ ] Dado uma campanha com Fim anterior ao Início, quando o usuário salva, então o sistema recusa com "A data final do período deve ser igual ou posterior à data inicial."
- [ ] Dado uma campanha E com Coloração ≥ 10 un. e Oxidante ≥ 10 un. e "Mesmas quantidades" ligado, quando o pedido tem 30 × 30, então é atingida; com 30 × 24 ou 5 × 5, não.
- [ ] Dado "Mesmas quantidades" ligado com operador OU, uma única condição ou uma condição por valor, quando o usuário salva, então o sistema recusa a campanha.
- [ ] Dado uma campanha "Para clientes específicos" com o cliente A na lista, quando o cliente A faz um pedido que atinge as condições, então recebe a campanha; quando o cliente B (mesmo canal) faz o mesmo pedido, então não recebe e não vê a campanha no portal.
- [ ] Dado uma campanha nos canais Distribuidor e Varejo, quando clientes desses dois canais fazem um pedido que atinge as condições, então ambos recebem a campanha; um cliente de outro canal, não.
- [ ] Dado uma campanha ativa com início no futuro, quando a listagem é aberta, então ela aparece com o selo "Agendada" e **sem** esmaecer; inativas e encerradas ficam esmaecidas.
- [ ] Dado uma campanha recém-criada, ativa e dentro do período, quando um pedido atinge as condições antes da aprovação, então a campanha é ignorada e a listagem mostra "Aguardando aprovação"; depois de aprovada, ela passa a valer.
- [ ] Dado um grupo aprovador com os usuários A e B, quando A aprova a campanha, então ela fica Aprovada sem precisar de B.
- [ ] Dado um usuário do grupo aprovador que criou a campanha, quando tenta aprová-la, então o sistema não permite.
- [ ] Dado uma campanha reprovada com motivo, quando quem a criou abre a listagem, então vê "Reprovada" e o motivo, e a campanha não vale em nenhuma avaliação.
- [ ] Dado uma campanha aprovada, quando o usuário a abre para editar, então só o período fica editável; ao salvar um novo período, a mudança vai para o histórico, a campanha volta para aprovação e continua valendo no período antigo até ser aprovada.
- [ ] Dado uma campanha aprovada, quando é inativada, então deixa de valer na hora; quando é reativada, fica "Aguardando aprovação" até ser aprovada.
- [ ] Dado o aprovador configurado como o tipo de acesso Diretoria, quando há campanhas pendentes, então todo usuário Diretoria vê o aviso no painel com a quantidade e o link.
- [ ] Dado uma nova campanha salva, quando aparece na listagem, então tem um ID `#N` maior que o de todas as outras; ao editá-la e renomeá-la, o ID não muda.
- [ ] Dado uma campanha "Black Friday" já cadastrada, quando o usuário cria (ou renomeia outra para) "Black Friday", então o sistema recusa com "Já existe uma campanha com o nome ...".
- [ ] Dado uma campanha, quando o usuário clica em Duplicar e salva sem mudar nada, então surge "<nome> (cópia)" com novo ID e as mesmas regras, e a original continua igual.
- [ ] Dado "Para clientes específicos" sem nenhum cliente adicionado, quando o usuário salva, então o sistema recusa com "Adicione ao menos um cliente à campanha (ou aplique no canal de venda)."
- [ ] Dado um pedido do A&M de um cliente da lista (pelo código do cliente), quando a Análise Financeira roda, então a campanha de clientes específicos é avaliada para ele; para outros clientes, não.
- [ ] Dado uma nova campanha, quando o usuário clica em "Próximo" sem preencher o obrigatório da etapa (código, clientes, condição, percentual, brindes), então o assistente não avança e explica o que falta.
- [ ] Dado uma campanha de Desconto com 2 condições em "Todas as condições", quando o usuário está na etapa "O que comprar", então vê a pergunta "As quantidades precisam ser iguais?"; com "Qualquer uma delas" ou só 1 condição, a pergunta some e a opção fica desligada.
- [ ] Dado uma campanha existente, quando o usuário clica em editar, então o assistente abre na etapa 1 com tudo preenchido, todas as etapas clicáveis e "Salvar" disponível.
- [ ] Dado campanhas atingidas cujo Obs montado tem 62 caracteres, quando o usuário vai gravar no A&M, então a tela avisa e mostra o texto cortado em 50, e é esse texto que é gravado.

---

## Dependências e Impactos Cruzados

- **Cadastro de Clientes** (`clientes-spec.md`): campanhas de clientes específicos referenciam `clientes.id`; na avaliação do A&M o cliente é achado pelo `codigo_cliente` — alterar o código desfaz o vínculo com os pedidos do A&M.
- **Cadastro de Produtos** (`produtos-spec.md`): renomear linha/grupo/subgrupo ou trocar `codigo_produto` muda quais itens (do SisPed e do A&M) entram nas condições e alvos.
- **Canal de Venda** (`canal-venda-spec.md`): a avaliação do A&M procura os canais pelos nomes exatos **"Distribuidor"** e **"Varejo"** — renomeá-los faz campanhas restritas a canal deixarem de valer para pedidos do A&M.
- **Pedidos** (`../pedidos/pedido-admin-spec.md`, `../pedidos/descontos-spec.md`): a nova regra de edição (preservar o % dos itens sem mudança de qtd; não aplicar campanha em pedido importado do A&M) muda `recalcularDescontosCampanha()`, `recalcularValorItem()` / `melhorCampanhaItem()` (`admin/pedido.php`) e a edição em `cliente/novo-pedido.php` — esses documentos precisam refletir a regra.
- **Análise Financeira do A&M** (`admin/financeiro/analise-financeira.php`, sem spec — A&M fica fora das specs): o check 4 da Análise Financeira depende deste cadastro — desativar/editar uma campanha muda a pré-seleção de pedidos para liberação.
- **Integrações A&M** (`../13-integracoes.md`): "Gravar também no A&M" escreve % Diretoria, Obs e executa "Conclui Pedido" no A&M.

---

## Índice de Decisões já tomadas

- **Modelos:** condições em `campanha_condicoes` = modelo novo; PHP é a fonte de verdade — *Dev+Contexto* → [Ir para Regra](#modelos)
- **Cabeçalho:** código obrigatório; canais opcionais (vários); inativa é ignorada; duas observações (cliente e A&M) — *Usuário* → [Ir para Regra](#cabecalho)
- **Condições:** filtro composto, mínimo por qtd ou valor, operador E/OU, mínimo total opcional — *Dev+Contexto* → [Ir para Regra](#condicoes)
- **Desconto:** alvos opcionais, % fixo ou por alvo, faixas crescentes com maior faixa atingida — *Dev+Contexto* → [Ir para Regra](#desconto)
- **Bonificação:** fixa ou selecionável; pedido bonificado separado só em venda nova — *Dev+Contexto* → [Ir para Regra](#bonificacao)
- **Formulário:** salvar substitui todas as linhas do código (em transação); excluir apaga o cabeçalho; legada é convertida ao salvar — *Dev+Contexto* → [Ir para Regra](#formulario)
- **Onde o desconto incide:** "Sim, nos itens das condições" (padrão) ou "Não, escolher os produtos" (alvos obrigatórios) — *Dev+Contexto* → [Ir para Regra](#desconto)
- **Exibição ao cliente:** quadro de campanhas com progresso por condição, marcas de faixa e "o que falta", recolhível — *Dev+Contexto* → [Ir para Regra](#exibicao-cliente)
- **Desconto no pedido do SisPed:** maior % elegível por item em `desconto_campanha`, multiplicativo; sem desconto em pedido de bonificação; portal preserva o % na edição, admin recalcula o lote — *Dev+Contexto* → [Ir para Regra](#pedido-sisped)
- **Bonificação no fechamento:** só venda nova; fixa gera pedido bonificado automático; selecionável vai para a tela de escolha com limite e múltiplo; falha não bloqueia a venda — *Dev+Contexto* → [Ir para Regra](#bonificacao-fechamento)
- **Avaliação A&M:** mesmas campanhas do Comercial; canal pelo "Pedido Accademia"; só % Diretoria comparado; sem filtro "BF" — *Usuário* → [Ir para Regra](#avaliacao-am)
- **Critério por valor no A&M:** "Valor Total" do item no pedido do A&M (modelo antigo) — *Usuário, 2026-10-20* → [Ir para Regra](#avaliacao-am)
- **Análise Financeira:** check 4 com motivos por item; botões verdes/vermelhos; condições clicáveis; campanhas não atingidas visíveis — *Usuário* → [Ir para Regra](#analise-financeira)
- **Importa Pedido:** campanhas do Comercial, todo pedido; % só aplicado com "Aplicar"; seleção de campanhas por checkbox; BF removido em 2026-11-10 — *Usuário* → [Ir para Regra](#importa-pedido)
- **Obs no A&M:** substitui o Obs pelo `obs_am` das campanhas atingidas, `{pct}` = % atingido, sem prefixo; vazio = não mexe — *Usuário* → [Ir para Regra](#obs-am)
- **Pedido importado do A&M:** edição no admin não aplica desconto de campanha (evita dobro) — *Usuário, 2026-10-20* → [Ir para Regra](#pedido-sisped)
- **Edição de pedido:** portal e admin preservam o % dos itens existentes sem mudança de qtd; recalculam itens novos ou com qtd alterada — *Usuário, 2026-10-20* → [Ir para Regra](#pedido-sisped)
- **% do navegador:** ignorado; vale só o cálculo do servidor — *Usuário, 2026-10-20* → [Ir para Regra](#pedido-sisped)
- **Excluir campanha:** vira inativar (`ativo = 0`), preservando o histórico — *Usuário, 2026-10-20* → [Ir para Regra](#formulario)
- **Quadro de progresso no admin:** igual ao do portal — *Usuário, 2026-10-20* → [Ir para Regra](#exibicao-cliente)
- **Bonificação selecionável na Análise Financeira:** conferida pelo limite × multiplicador; menos que o limite não reprova — *Usuário, 2026-10-20* → [Ir para Regra](#avaliacao-am)
- **Brinde na Análise Financeira:** procurado no próprio pedido e nos pedidos Tipo B do cliente no período — *Usuário, 2026-10-20* → [Ir para Regra](#avaliacao-am)
- **Período de vigência:** Início/Fim opcionais ao lado do Tipo; fora do período = ignorada (data de hoje); listagem Agendada/Encerrada — *Usuário, 2026-10-27* → [Ir para Regra](#cabecalho)
- **Mesmas quantidades:** opção na Forma do desconto; o pedido final precisa ter a mesma quantidade em todas as condições, além dos mínimos; só com E e condições por quantidade — *Usuário, 2026-10-27* → [Ir para Regra](#desconto)
- **Aplicação por clientes específicos:** ao criar, escolher "No canal de venda" ou "Para clientes específicos" (adicionados um a um); na segunda, só os clientes listados recebem a campanha e o canal é ignorado — *Usuário, 2026-10-27* → [Ir para Regra](#cabecalho)
- **Cadastro em assistente:** 6 etapas com perguntas simples e cartões de opção; o formulário anterior fica no commit `f75f767` para voltar, se preferirem — *Usuário, 2026-10-27* → [Ir para Regra](#formulario)
- **Vários canais de venda:** a campanha por canal aceita um ou mais canais (`campanha_canais`); nenhum = todos — *Usuário, 2026-11-04* → [Ir para Regra](#cabecalho)
- **Agendada não esmaece:** na listagem só inativas e encerradas ficam esmaecidas — *Usuário, 2026-11-04* → [Ir para Regra](#formulario)
- **Aprovação da campanha:** toda campanha criada vai para aprovação de um usuário ou grupo; pendente/reprovada não vale; legadas entram aprovadas — *Usuário, 2026-11-05* → [Ir para Regra](#aprovacao)
- **Aprovação — detalhes:** aprovador fixo em Configurações; grupo = tipo de acesso; aprovada não se edita (só período, com histórico e nova aprovação, valendo o antigo até lá); inativar livre, reativar com aprovação; lista de pendentes + aviso no painel — *Usuário, 2026-11-05* → [Ir para Regra](#aprovacao)
- **Nome + ID:** a pergunta passa a ser "Qual o nome da campanha?" (único, até 50 caracteres); cada campanha tem um ID numérico fixo (`campanha_num`) — *Usuário, 2026-11-05* → [Ir para Regra](#cabecalho)
- **Duplicar campanha:** cópia completa como campanha nova, nome "(cópia)", novo ID — *Usuário, 2026-11-05* → [Ir para Regra](#formulario)
- **Limite por valor (selecionável) no A&M:** valor do item no pedido do A&M — *Usuário, 2026-11-05* → [Ir para Regra](#avaliacao-am)
- **Importa Pedido BF:** removido em 2026-11-10; `campanhas_am` aguarda decisão de remoção — *Usuário* → [Ir para Regra](#pendencias)
- **Obs no A&M — limite:** 50 caracteres; texto maior é cortado em 50 com aviso antes de gravar — *Usuário, 2026-10-20* → [Ir para Regra](#obs-am)

---

## Pendências para decidir <a name="pendencias"></a>

- [ ] **Cadastro antigo `campanhas_am`:** com o "Importa Pedido BF" removido (2026-11-10), a tela `admin/financeiro/campanhas-am.php` ficou sem link no menu (só por URL). O cadastro **ainda é usado** pelo relatório de margem dos faturados do A&M (`margemSepararCampanha()` → `campanhasAmAvaliarPedido()`), apenas para pedidos com "BF" no Obs. Manter até esse uso acabar, ou migrar esses pedidos para as campanhas do Comercial e então remover a tela, as funções, as tabelas `campanhas_am*` e o arquivo-semente `campanhas-am-dados.php`?

Decididas (ainda **não implementadas**, salvo indicação):

- [x] "Importa Pedido BF": desativado depois que o "Importa Pedido" cobrisse os casos do BF — *2026-11-05*. **Implementado em 2026-11-10** (botão removido).
- [x] Limite por valor da bonificação selecionável na Análise Financeira: **valor do item no A&M** → [Avaliação sobre pedidos do A&M](#avaliacao-am).
- [x] Aprovação — aprovador **fixo em Configurações**; grupo = **tipo de acesso**; campanha aprovada **não se edita**, só o período (com histórico e nova aprovação, valendo o período antigo enquanto isso); **inativar livre, reativar com aprovação**; aviso por **lista de pendentes + aviso no painel** → [Aprovação da campanha](#aprovacao).

---

## Changelog

| Versão | Data | O que mudou |
|---|---|---|
| 1 | 2026-10-20 | Criação inicial — spec das Campanhas do Comercial, derivado do código atual (`admin/cadastros/campanhas.php`, `config.php`, `admin/pedidos.php`, `admin/financeiro/analise-financeira.php`) e do resumo `../05-campanhas.md`. Inclui as decisões de 2026-10-20: avaliação de pedidos do A&M pelas campanhas do Comercial (Análise Financeira — check 4 — e "Importa Pedido"), critério por valor = Valor Total do A&M, detalhe de condições clicável, campanhas não atingidas e o campo "Observação para o A&M" (`obs_am`, `{pct}`). |
| 2 | 2026-10-20 | Complemento após revisão contra o código: acesso ao cadastro, "onde o desconto incide", pool por critério único, exclusão (só o cabeçalho), conversão de legadas, exibição ao cliente no portal, desconto de campanha no pedido do SisPed (gravação, edição, exibição em pedido e PDF) e bonificação no fechamento (fixa, tela de escolha selecionável, exportação). Novas pendências: recálculo na edição pelo admin e quadro de progresso no admin. |
| 3 | 2026-10-20 | Pendências resolvidas com o usuário (Modo Interativo): edição de pedido importado do A&M sem campanha; edição preserva o % dos itens sem mudança de qtd (portal e admin); % do navegador ignorado; excluir vira inativar; quadro de progresso no admin; bonificação selecionável conferida pelo limite; brinde procurado também em pedidos Tipo B; Obs do A&M limitado a 50 caracteres (descoberto nos dados do A&M) com corte e aviso. Ficam pendentes: destino do cadastro antigo/BF e o preço do limite por valor da bonificação selecionável. As decisões novas ainda **não estão implementadas** (marcadas como "Estado atual (a mudar)"). |
| 4 | 2026-10-27 | **Período de vigência** (`data_inicio`/`data_fim`, ao lado do Tipo; `campanhaVigenteSql()` em toda avaliação; status Agendada/Encerrada na listagem) e **Mesmas quantidades em todas as condições** (`cond_mesma_qtd`, na Forma do desconto: o pedido final precisa ter a mesma quantidade em cada condição, além dos mínimos; servidor, JS dos novos pedidos, aviso no portal e linha extra na Análise Financeira). Implementados. |
| 5 | 2026-10-27 | **Aplicar a campanha:** "No canal de venda" ou "Para clientes específicos" (`campanhas.aplicacao` + tabela `campanha_clientes`, clientes adicionados um a um por busca AJAX). Avaliação via `campanhaValeParaCliente()`; `ctxCampanha()`, `detectarBonificacaoSelecionavel()` e `campanhasComercialAvaliarPedido()` passam a receber o cliente; A&M localiza o cliente pelo código. Implementado. |
| 6 | 2026-10-27 | **Cadastro em assistente passo a passo:** 6 etapas (Identificação, Para quem, Benefício, O que comprar, Detalhes, Revisão), com perguntas simples, cartões de opção, validação por etapa e resumo final. Campos e gravação não mudaram. O formulário anterior fica no commit `f75f767`. Implementado. |
| 7 | 2026-11-04 | **Vários canais de venda por campanha** (tabela `campanha_canais`, botão "Adicionar canal" no assistente, um selo por canal na listagem; `campanhasCanais()` / `campanhaCanaisIds()`, `campanhaValeParaCliente()` e `_campValeCliente()` aceitam qualquer canal da lista; campanhas antigas usam `canal_venda_id`). Listagem: **agendada não fica mais esmaecida**. Implementado. |
| 8 | 2026-11-05 | **Aprovação da campanha:** toda campanha criada é submetida a um usuário ou grupo aprovador; pendente/reprovada é ignorada em toda avaliação; registro de quem aprovou/reprovou e motivo; quem cria não aprova; legadas entram aprovadas. Pendentes: onde definir o aprovador, o que é grupo, edição, aviso e reativação. **Não implementado.** |
| 9 | 2026-11-05 | **Nome + ID:** "Qual o código da campanha?" vira "Qual o nome da campanha?" (único, até 50 caracteres); novo **ID** fixo por campanha (`campanhas.campanha_num`, sequencial, exibido como `#N`; existentes numeradas pela ordem de criação). **Duplicar campanha** (botão na listagem, cópia como nova). Implementados. **Pendências resolvidas** (não implementadas): aprovador fixo em Configurações; grupo = tipo de acesso; aprovada não se edita, só o período (histórico + nova aprovação, vale o antigo até lá); inativar livre, reativar com aprovação; aviso por lista + painel; limite por valor do selecionável = valor do item no A&M; `campanhas_am`/BF mantidos e desativados depois. |
| 10 | 2026-12-08 | Revisão conforme produção: "Importa Pedido BF" removido (2026-11-10); seleção de campanhas por checkbox no "Importa Pedido" (2026-10-23); nova pendência sobre o cadastro `campanhas_am` (tela sem link; ainda usado na margem dos faturados com Obs "BF"). |
