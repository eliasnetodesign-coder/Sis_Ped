# Pedidos no Portal Admin — Especificação

> Documento de especificação funcional. Define **como deve se comportar**,
> não como foi implementado. Atualizar sempre que uma decisão for tomada.
> Relacionado: `descontos-spec.md`, `margem-fiscal-spec.md`, `../09-portal-cliente-spec.md` (pedido feito pelo cliente),
> `../cadastros/campanhas-spec.md`, `../cadastros/concessao-creditos-spec.md`, `../cadastros/cotacao-cambio-spec.md`.
> **Escopo:** o ciclo do pedido no portal admin — criar (`admin/novo-pedido.php`), listar (`admin/pedidos.php`),
> detalhar e agir (`admin/pedido.php`), fluxo de status, log e PDF (`admin/pedido-pdf.php`).
> **Não cobre:** as regras de desconto (`descontos-spec.md`), a margem e o detalhamento fiscal (`margem-fiscal-spec.md`),
> o pedido feito pelo cliente (`../09-portal-cliente-spec.md`) nem a importação "Importa Pedido" do A&M (botão da lista,
> descrito na spec do módulo A&M).
> **Origem:** escrita a partir do código em produção (2026-12-10); **substitui** `06-pedidos.md` e partes de `10-regras-de-negocio.md`.

**Versão:** 1 · **Última atualização:** 2026-12-10 · **Status:** 🟢 Aprovado

---

## Acesso e Visibilidade <a name="acesso"></a>

### Regra definida
> Os quatro perfis internos entram nas telas de pedidos; o que cada um **vê** e **faz** depende do perfil e do status do pedido.

- **Entrar na lista, no detalhe e no PDF** (`requireAdmin()`): `comercial`, `financeiro`, `supervisor` e `tecnologia da informacao` (TI). A TI atua como Comercial **e** Financeiro.
- **Criar pedido** (`requireComercial()`): `comercial`, `supervisor` e TI. O `financeiro` não cria.
- **Editar itens, quantidades e descontos** de um pedido: só `comercial` e TI, e só enquanto o status é `comercial`. O `supervisor` **não** edita itens.
- **Supervisor só na própria carteira** *(decidido e implementado em 2026-12-10)*: vê e age só nos pedidos dos **clientes da própria carteira** (`COALESCE(clientes.supervisor, clientes.vendedor) = nome do supervisor`) — na **lista** (inclusive nos cards de totais), no **detalhe**, no **PDF** e nas **ações** de aprovar e cancelar. Pedido de fora da carteira responde "Pedido não encontrado." (detalhe/PDF) ou "Ação não permitida." (ações). `comercial`, `financeiro` e TI veem todos.
- **Financeiro e TI na lista:** têm colunas extras (ver [Lista de Pedidos](#lista)). Ao filtrar por cliente, o filtro inclui os pedidos de **todos os clientes do mesmo grupo de empresas**.
- **Impacto em Legados:** não aplicável.

---

## Novo Pedido (Admin) <a name="novo"></a>

### Regra definida
> O comercial monta o pedido de um cliente em duas etapas (produtos → resumo); cada produto vira uma linha em `pedidos` e o pedido nasce em **Aguardando Comercial**.

- **Etapa 1 — cliente e produtos:**
  - Cliente por busca (nome/código); só clientes `ativo` (para o `supervisor`, só os da própria carteira). Ao escolher, aparecem os descontos do cliente e do canal e as campanhas vigentes.
  - **Tipo de venda:** Venda ou Bonificação. Bonificação usa o preço **Network**, não recebe desconto de cliente/canal/campanha e fica com `valor_total` conforme `descontos-spec.md#bonificacao`.
  - Produtos **ativos**, em abas por Linha, com filtro rápido por nome/código. Cada linha mostra preço unitário já com os descontos, múltiplo, quantidade e total. A quantidade é digitada em **múltiplos**: `quantidade total = quantidade × múltiplo do produto`.
  - **Moeda:** os preços seguem a moeda do cliente (`clientes.moeda`); a cotação do dia é gravada no pedido (ver `../cadastros/cotacao-cambio-spec.md#uso-pedidos`).
- **Carrinho e resumo:** carrinho lateral com itens, total e botão Avançar (exige cliente e ao menos um produto). O resumo agrupa por linha, com subtotais e campo **Observação** (vale para o pedido todo).
- **Gravação:**
  - Um registro de `pedidos` por produto, com status `comercial`, data de hoje, moeda e cotação do cliente, supervisor do cliente e a observação.
  - **Lote:** com mais de um produto, todos recebem o mesmo `lote_id`; com um só, `lote_id` fica vazio.
  - **Número** *(decidido e implementado em 2026-12-10)*: o mesmo do Portal do Cliente — formato **`PAAMMNNNNN`**, **um número por lote**, sem repetição, numa sequência única do sistema (ver `../09-portal-cliente-spec.md#gravacao`). Vale para o novo pedido do admin e para "Adicionar produto" (o item novo recebe o número do lote). Números já gravados não mudam.
  - **Desconto de campanha** recalculado no servidor (o valor enviado pelo navegador só vale se coincidir com uma campanha vigente). Bonificação automática de campanha é gerada na hora; campanha de bonificação **selecionável** leva à tela de escolha antes de voltar ao pedido.
  - Sem forma de pagamento, Pix ou crédito: esses dados só existem no pedido feito pelo cliente (`../09-portal-cliente-spec.md#pagamento`).
- **Conferência no servidor** *(decidido e implementado em 2026-12-10)*: o servidor recusa cliente inexistente ou **inativo** (qualquer perfil) e, para o `supervisor`, cliente de **outra carteira**, com mensagem clara e sem gravar nada. `comercial` e TI criam para qualquer cliente ativo.
- **Impacto em Legados:** não aplicável.

---

## Lista de Pedidos <a name="lista"></a>

### Regra definida
> A lista mostra **um pedido por lote**, com cards por status, filtros e as ações de cada perfil.

- **Agrupamento:** por `lote_id` (item sem lote aparece sozinho). Valor = soma do lote; badge "N itens". O status do lote é o menor status entre os itens.
- **Cards por status:** Total Geral, Ag. Comercial, Ag. Financeiro, Ag. Faturamento, Faturado e Cancelados, cada um com quantidade e valor **em R$** (USD/EUR convertidos pela cotação gravada no pedido; bonificação fora da conversão) e a divisão Venda/Bonificação. Clicar no card filtra a lista; o card ativo ganha borda colorida.
- **Filtros combinados:** status (cards), período (data inicial/final; padrão: mês corrente) e cliente (nome, código ou CNPJ).
- **Colunas:** Nº, Código, Cliente, Supervisor, Data, Tipo (Venda/Bonificação), Valor (na moeda do pedido, com a conversão ≈ R$ quando não for BRL), Status, Observações e Ações.
- **Colunas extras (`financeiro` e TI):** Crédito Aplicado, Detalhamento Fiscal (Total NF), **Accademia** (Valor − NF; negativo em vermelho; só para canal do tipo "Network / Accademia", "—" nos demais e na bonificação — ver `margem-fiscal-spec.md#lista`), % Desconto e Valor Desconto (Pix).
- **Botão "Importa Pedido"** (só `comercial`/TI): importa pedido do A&M; fora do escopo desta spec.
- **Impacto em Legados:** não aplicável.

---

## Detalhe do Pedido <a name="detalhe"></a>

### Regra definida
> O detalhe mostra o lote inteiro, os valores aplicados, o log e os botões de ação conforme o perfil e o status.

- **Cabeçalho:** número, status, cliente, canal, tipo de venda, data/hora, supervisor, forma de pagamento (se houver), **Crédito aplicado** e **Desconto Pix (5%)** (se houver), observações e o **Total a Pagar** (`total − Pix − crédito`; o total original aparece riscado). Quando a moeda não é BRL, mostra a conversão ≈ R$.
- **Botões do topo:** Log, Detalhamento Fiscal, Margem (valor e % do pedido) e PDF — ver `margem-fiscal-spec.md`.
- **Descontos e Campanhas:** percentuais de cliente e canal, margem de negociação (teto do desconto comercial) e as campanhas atingidas — ver `descontos-spec.md`.
- **Tabela de itens:** produto, código, múltiplo, quantidade total, preço de tabela, preço com descontos de cliente + canal, **Desc. Comercial**, **Desc. Diretoria**, valor unitário final, desconto de campanha e total.
- **Edição (status `comercial`, só `comercial`/TI):**
  - **Quantidade:** campo por item, em múltiplos; ao alterar, regrava a quantidade total.
  - **Desc. Comercial / Desc. Diretoria:** campo por item (regras e tetos em `descontos-spec.md`).
  - **Adicionar produto:** produto ativo, quantidade (× múltiplo) e tipo de venda; o item entra no mesmo lote (cria o lote se o pedido era de um item só) e herda número, data, cliente, moeda e cotação.
  - **Remover item:** só em lote com mais de um item; apaga a linha. Se sobrar um item, o lote é desfeito.
  - **Crédito do item removido** *(decidido e implementado em 2026-12-10)*: o crédito aplicado fica gravado no 1º item do lote. Se o item removido o guarda, o valor (e a marca de devolução, se houver) **passa para o primeiro item que sobrar**; o saldo do cliente não muda e o log registra "Crédito movido para outro item". O desconto Pix já é recalculado no item que sobra.
  - Depois de qualquer alteração o servidor **recalcula** os valores do lote (descontos de campanha, cascata dos descontos) e o desconto Pix, e registra no log.
  - **Crédito revalidado** *(decidido e implementado em 2026-12-10)*: depois de cada alteração (quantidade, desconto, item adicionado ou removido), o servidor recalcula o limite do crédito (`valor − NF − Pix`, ver `../09-portal-cliente-spec.md#credito`). Se o crédito aplicado passar do limite, **reduz o crédito ao limite**, **devolve a diferença ao saldo do cliente** (mesma devolução, em ordem inversa, do cancelamento) e avisa o comercial na tela e no log ("Crédito reduzido de R$ X para R$ Y; R$ Z devolvidos ao saldo"). Se o limite ficar zero ou negativo, o crédito inteiro é devolvido.
- **Sem "Editar item"** *(decidido e implementado em 2026-12-10)*: não existe ação de trocar produto/quantidade/tipo de um item por formulário; o servidor **recusa** a ação `editar`. Para trocar o produto de um item, o comercial remove o item e adiciona outro.
- **Impacto em Legados:** não aplicável.

---

## Fluxo de Status e Ações <a name="fluxo"></a>

### Regra definida
> O pedido percorre `comercial → financeiro → faturamento → faturado`; pode ser **cancelado** (`reprovado`) ou **retornado** ao Comercial. Toda ação vale para o **lote inteiro**.

```
comercial ──aprovar──▶ financeiro ──aprovar──▶ faturamento ──faturar──▶ faturado
    │                      │  ▲                      │
    │                      └──┴──── retornar ◀───────┘   (volta a comercial)
    └──cancelar──▶ cancelado (reprovado) ◀── cancelar (de financeiro ou faturamento)
```

| Ação | Quem | Em que status | Resultado |
|---|---|---|---|
| **Aprovar** → Financeiro | `comercial`, `supervisor`, TI | `comercial` | status `financeiro` |
| **Aprovar** → Faturamento | `financeiro`, TI | `financeiro` | status `faturamento` |
| **Faturar** ("Confirmar Faturamento") | `financeiro`, TI *(decidido e implementado em 2026-12-10)* | `faturamento` | status `faturado`, `data_faturamento` = hoje, e ficam gravadas no pedido as alíquotas de Impostos (`../cadastros/impostos-spec.md#uso`) e os descontos de cliente e canal (`descontos-spec.md#cliente-canal`) daquele momento |
| **Retornar ao Comercial** | `financeiro`, TI | `financeiro` ou `faturamento` | status `comercial` |
| **Cancelar** | `comercial`, `supervisor`, TI | `comercial` | status `reprovado` (exibido como "Cancelado") |
| **Cancelar** | `financeiro`, TI | `financeiro` ou `faturamento` | idem |

- **Quem fatura** *(decidido e implementado em 2026-12-10)*: só `financeiro` e TI. *(Motivo: faturar encerra o pedido, grava a data que conta para os bônus e congela as alíquotas; fica com quem cuida do financeiro.)* O `comercial` continua vendo o pedido em Aguardando Faturamento, sem o botão.
- **Ação fora do status permitido:** o servidor recusa e mostra "Ação não permitida para o status atual.". Pedido `faturado` ou cancelado não tem mais ações.
- **Motivo obrigatório ao cancelar** *(decidido e implementado em 2026-12-10)*: ao cancelar (na lista ou no detalhe), o sistema pede o **motivo** (até 255 caracteres, sem ficar em branco) e o servidor recusa o cancelamento sem motivo. O motivo vai para o log do pedido (ação "Cancelado", detalhes "Motivo: {motivo}") e aparece no botão **Log**. Pedidos já cancelados continuam sem motivo. *(Mesmo padrão de reprovar crédito e bônus.)*
- **Cancelar devolve o crédito:** o crédito do cliente usado no pedido volta ao saldo (idempotente), e o valor devolvido vai para o log e para a mensagem. Ver `../cadastros/concessao-creditos-spec.md`.
- **Aprovar não revalida nada** (nem crédito, nem preço): o pedido segue com os valores gravados.
- **Dois status de cancelamento** *(decidido em 2026-12-10)*: `reprovado` é o cancelamento gravado (206 linhas hoje) e `cancelado` é um valor **reservado, sem uso**; os dois aparecem como "Cancelado". Nada muda no banco: a lista, o dashboard, os relatórios e os bônus já tratam `reprovado`. Qualquer tela nova deve tratar os dois.
- **Impacto em Legados:** não aplicável.

---

## Log de Pedidos <a name="log"></a>

### Regra definida
> Toda mudança de status e toda edição do pedido grava uma linha em `pedido_logs`, visível no botão **Log** do detalhe.

- **Campos:** pedido, número, usuário (nome e perfil), ação, status antes/depois, detalhes e data/hora.
- **Ações registradas:** aprovação, cancelamento (com o crédito devolvido), retorno ao Comercial, faturamento, quantidade alterada, desconto alterado ("Desconto Comercial: 5%"), produto adicionado, item removido, item editado; o pedido do cliente e a importação do A&M gravam as suas.
- **Status de origem real** *(decidido e implementado em 2026-12-10)*: o log de "Retornar ao Comercial" grava o status em que o pedido estava (`financeiro` ou `faturamento`). Registros antigos não mudam. *(Hoje grava sempre `financeiro`.)*
- **Consulta:** o Log do detalhe lista as linhas do **mesmo número de pedido**, da mais recente para a mais antiga.
- **Sem exclusão:** o log não é apagado.
- **Impacto em Legados:** não aplicável.

---

## PDF do Pedido <a name="pdf"></a>

### Regra definida
> O PDF do admin reproduz o pedido (cliente, itens por linha de produto, totais) para impressão.

- **Acesso:** os quatro perfis internos (`requireAdmin()`); abre pelo botão PDF do detalhe, em nova aba.
- **Conteúdo:** dados do cliente, número, data, supervisor, observações, status, itens agrupados por Linha de produto (ordenados) e o **total geral dos itens**, na moeda do pedido.
- **Crédito, Pix e Total a Pagar** *(decidido e implementado em 2026-12-10)*: o PDF do admin passa a trazer as linhas "Crédito aplicado" e "Desconto Pix (5%)" (quando existirem) e o **Total a Pagar** (`total − Pix − crédito`), como o detalhe e o PDF do cliente.
- **Impacto em Legados:** não aplicável.

---

## Critérios de Aceite <a name="criterios"></a>

- [ ] Dado um `financeiro`, quando tenta abrir "Novo Pedido", então é redirecionado com "Acesso restrito ao módulo Comercial.".
- [ ] Dado um cliente inativo, ou (para o supervisor) de outra carteira, quando se tenta criar o pedido por POST, então o servidor recusa e nenhum pedido é gravado.
- [ ] Dado um cliente e dois produtos, quando o comercial finaliza o novo pedido, então são criadas duas linhas com o mesmo `lote_id`, status `comercial`, moeda e cotação do cliente.
- [ ] Dado um novo pedido do admin com três produtos, quando é gravado, então as três linhas têm o mesmo número (`PAAMMNNNNN`), que nenhum outro pedido usa; e, ao adicionar um produto depois, o item novo recebe esse mesmo número.
- [ ] Dado um produto com múltiplo 12 e quantidade 2, quando o pedido é gravado, então a linha tem `quantidade_total = 24`.
- [ ] Dado um supervisor, quando abre a lista, então só vê pedidos de clientes da própria carteira, e os cards refletem só esses pedidos.
- [ ] Dado um supervisor e um pedido de cliente de outra carteira, quando abre o detalhe ou o PDF pelo `id`, então recebe "Pedido não encontrado."; e, se tenta aprovar ou cancelar por POST, então o servidor recusa e o status não muda.
- [ ] Dado um pedido em `comercial`, quando o comercial altera a quantidade de um item, então o valor do item, o desconto de campanha e o desconto Pix do lote são recalculados e o log registra "Quantidade alterada".
- [ ] Dado um pedido em `financeiro`, quando o `comercial` tenta alterar um item (POST direto), então o servidor recusa.
- [ ] Dado um lote cujo 1º item guarda um crédito de R$ 100,00, quando esse item é removido, então o crédito de R$ 100,00 passa a constar no primeiro item restante, o saldo do cliente não muda e o log registra a mudança.
- [ ] Dado um pedido com R$ 100,00 de crédito aplicado cujo limite cai para R$ 60,00 depois de o comercial dar um desconto, quando o desconto é gravado, então o crédito do pedido passa a R$ 60,00, R$ 40,00 voltam ao saldo do cliente e o log registra a redução.
- [ ] Dado um POST com a ação `editar` num pedido em `comercial`, quando enviado, então o servidor recusa e o item não muda.
- [ ] Dado um lote com um único item, quando se tenta removê-lo, então aparece "Não é possível remover o único item do pedido.".
- [ ] Dado um pedido em `comercial`, quando o `comercial` aprova, então o lote inteiro vai para `financeiro` e o log registra "Aprovado → Financeiro".
- [ ] Dado um pedido em `financeiro`, quando o `financeiro` aprova duas vezes seguidas, então na segunda o status já é `faturamento` e a ação seguinte é "Confirmar Faturamento".
- [ ] Dado um pedido em `faturamento` e um usuário `comercial`, quando ele tenta faturar (botão ou POST), então o servidor recusa com "Ação não permitida para o status atual." e o status não muda.
- [ ] Dado um pedido em `faturamento`, quando é faturado, então o lote vai para `faturado`, `data_faturamento` = hoje e as alíquotas de Impostos ficam gravadas no pedido.
- [ ] Dado um pedido em `comercial`, quando se tenta cancelar sem motivo (em branco ou só espaços, ou com mais de 255 caracteres), então o servidor recusa e o status não muda; com motivo, o pedido é cancelado e o log registra "Motivo: {motivo}".
- [ ] Dado um pedido com crédito aplicado, quando é cancelado, então o crédito volta ao saldo do cliente e o log mostra "Crédito devolvido ao saldo: R$ X".
- [ ] Dado um pedido `faturado` ou cancelado, quando qualquer perfil tenta aprovar, cancelar ou retornar, então o servidor recusa com "Ação não permitida para o status atual.".
- [ ] Dado um pedido em `faturamento`, quando o `financeiro` o retorna, então o lote volta a `comercial`, pode ser editado e o log registra `faturamento` como status de origem.
- [ ] Dado um pedido com R$ 100,00 de crédito e Pix, quando se abre o PDF do admin, então ele mostra "Crédito aplicado", "Desconto Pix (5%)" e o Total a Pagar.

---

## Dependências e Impactos Cruzados

- **Descontos** (`descontos-spec.md`) e **Campanhas** (`../cadastros/campanhas-spec.md`): definem o valor de cada linha e a bonificação gerada no novo pedido.
- **Margem e Fiscal** (`margem-fiscal-spec.md`) e **Impostos** (`../cadastros/impostos-spec.md`): botões Margem e Detalhamento Fiscal; faturar congela as alíquotas.
- **Créditos** (`../cadastros/concessao-creditos-spec.md`): cancelar devolve o crédito usado.
- **Portal do Cliente** (`../09-portal-cliente-spec.md`): o mesmo pedido, visto e criado pelo cliente (forma de pagamento, Pix, crédito, edição pelo cliente).
- **Câmbio** (`../cadastros/cotacao-cambio-spec.md`): cotação gravada no pedido e conversões dos totais.
- **Grupo de Empresas** (`../cadastros/grupo-empresas-spec.md`): filtro por cliente do financeiro inclui o grupo.
- **Bônus de Desempenho e de Material de Apoio** (`../cadastros/bonus-desempenho-spec.md`, `../cadastros/bonus-material-apoio-spec.md`): consideram só pedidos `faturado`, pela `data_faturamento`.
- **Banco de Dados** (`../12-banco-de-dados.md`): tabelas `pedidos` (uma linha por produto) e `pedido_logs`.

---

## Índice de Decisões já tomadas

- **Acesso: os quatro perfis entram; criar só `comercial`/`supervisor`/TI; editar itens só `comercial`/TI em status `comercial`** — *Dev+Contexto (código em produção, 2026-12-10)* → [Ir para Regra](#acesso)
- **Supervisor vê e age só na própria carteira (lista, detalhe, PDF e ações)** — *Aprovado por: usuário, 2026-12-10 (implementado)* → [Ir para Regra](#acesso)
- **Novo pedido: servidor exige cliente ativo e, para o supervisor, da própria carteira** — *Aprovado por: usuário, 2026-12-10 (implementado)* → [Ir para Regra](#novo)
- **Número do pedido do admin: o mesmo do portal (`PAAMMNNNNN`, um por lote, sem repetição)** — *Aprovado por: usuário, 2026-12-10 (implementado)* → [Ir para Regra](#novo)
- **Remover o item que guarda o crédito move o crédito para o primeiro item restante** — *Aprovado por: usuário, 2026-12-10 (implementado)* → [Ir para Regra](#detalhe)
- **Alterar itens/descontos revalida o crédito e devolve ao saldo o que passar do limite** — *Aprovado por: usuário, 2026-12-10 (implementado)* → [Ir para Regra](#detalhe)
- **Remover o código sem uso de "Editar item" (troca de produto = remover e adicionar)** — *Aprovado por: usuário, 2026-12-10 (implementado)* → [Ir para Regra](#detalhe)
- **Um registro por produto, lote por `lote_id`, status inicial `comercial`** — *Dev+Contexto (código em produção, 2026-12-10)* → [Ir para Regra](#novo)
- **Fluxo `comercial → financeiro → faturamento → faturado`, com cancelar e retornar; ações valem para o lote inteiro** — *Dev+Contexto (código em produção, 2026-12-10)* → [Ir para Regra](#fluxo)
- **Cancelar devolve o crédito ao saldo** — *Aprovado por: usuário, 2026-12-09* → [Ir para Regra](#fluxo)
- **Só `financeiro` e TI faturam** — *Aprovado por: usuário, 2026-12-10 (implementado)* → [Ir para Regra](#fluxo)
- **Cancelar exige motivo (até 255 caracteres), gravado no log** — *Aprovado por: usuário, 2026-12-10 (implementado)* → [Ir para Regra](#fluxo)
- **Log do "Retornar" grava o status de origem real** — *Aprovado por: usuário, 2026-12-10 (implementado)* → [Ir para Regra](#log)
- **PDF do admin inclui Crédito, Pix e Total a Pagar** — *Aprovado por: usuário, 2026-12-10 (implementado)* → [Ir para Regra](#pdf)
- **Faturar grava as alíquotas de Impostos no pedido** — *Aprovado por: usuário, 2026-12-10* → [Ir para Regra](#fluxo)
- **Mantêm-se os dois status de cancelamento (`reprovado` gravado; `cancelado` reservado)** — *Aprovado por: usuário, 2026-12-10* → [Ir para Regra](#fluxo)
- **Toda mudança fica no log do pedido** — *Dev+Contexto (código em produção, 2026-12-10)* → [Ir para Regra](#log)

---

## Pendências para decidir <a name="pendencias"></a>

- [x] **Supervisor fora da carteira:** decidido em 2026-12-10 — restringir tudo à carteira; implementado (ver [Acesso](#acesso)).
- [x] **Novo pedido sem conferência no servidor:** decidido em 2026-12-10 — exigir cliente ativo e, para o supervisor, da carteira; implementado (ver [Novo Pedido](#novo)).
- [x] **Número do pedido:** decidido em 2026-12-10 — mesma regra do portal (`PAAMMNNNNN`, um por lote); implementado em 2026-12-10 para todos os pontos de criação (admin, portal, bonificação e importação A&M) (ver [Novo Pedido](#novo)).
- [x] **Remover item que guarda o crédito:** decidido em 2026-12-10 — mover o crédito para o primeiro item restante; implementado (ver [Detalhe do Pedido](#detalhe)).
- [x] **Alterar itens ou descontos não revalida o crédito:** decidido em 2026-12-10 — revalidar e devolver o excedente ao saldo; implementado (ver [Detalhe do Pedido](#detalhe)).
- [x] **Quem fatura:** decidido em 2026-12-10 — só `financeiro` e TI; implementado (ver [Fluxo de Status](#fluxo)).
- [x] **Cancelar sem motivo:** decidido em 2026-12-10 — motivo obrigatório, gravado no log; implementado (ver [Fluxo de Status](#fluxo)).
- [x] **Log do "Retornar":** decidido em 2026-12-10 — gravar o status real de origem; implementado (ver [Log](#log)).
- [x] **"Editar item":** decidido em 2026-12-10 — remover o código sem uso; implementado (ver [Detalhe do Pedido](#detalhe)).
- [x] **PDF do admin sem Crédito e Pix:** decidido em 2026-12-10 — incluir Crédito, Pix e Total a Pagar; implementado (ver [PDF](#pdf)).
- [x] **Status `cancelado`:** decidido em 2026-12-10 — manter os dois, sem mudar.

---

## Changelog

| Versão | Data | O que mudou |
|---|---|---|
| 1 | 2026-12-10 | Criação inicial — spec derivada do código em produção (`admin/novo-pedido.php`, `admin/pedidos.php`, `admin/pedido.php`, `admin/pedido-pdf.php`), em substituição a `06-pedidos.md`. 11 decisões do usuário, 10 implementadas e testadas em 2026-12-10 (carteira do supervisor, conferência do cliente, número único por lote, crédito ao remover/revalidar, só financeiro/TI faturam, motivo ao cancelar, log de origem, PDF, remoção do "Editar item"). Nenhuma pendência aberta. |

---

Voltar ao [índice](../README.md).
