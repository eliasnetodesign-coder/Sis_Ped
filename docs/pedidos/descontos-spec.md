# Descontos no Pedido — Especificação

> Documento de especificação funcional. Define **como deve se comportar**,
> não como foi implementado. Atualizar sempre que uma decisão for tomada.
> Relacionado: `pedido-admin-spec.md`, `margem-fiscal-spec.md`, `../09-portal-cliente-spec.md` (pedido do cliente),
> `../cadastros/campanhas-spec.md`, `../cadastros/clientes-spec.md#descontos`, `../cadastros/canal-venda-spec.md#governanca`,
> `../cadastros/tabela-precos-spec.md`, `../cadastros/produtos-spec.md` (múltiplo).
> **Escopo:** como o valor de cada item do pedido é calculado — as cinco camadas de desconto (cliente, canal, comercial,
> diretoria e campanha), a bonificação e o múltiplo de venda — e quando esse valor é recalculado. **Não cobre:** a regra
> das campanhas em si (`campanhas-spec.md`), os cadastros de onde vêm os percentuais (cliente e canal), o desconto
> de pagamento Pix nem o crédito (`../09-portal-cliente-spec.md#pagamento`), nem a margem (`margem-fiscal-spec.md`).
> **Origem:** escrita a partir do código em produção (2026-12-10); **substitui** a seção "Descontos no pedido" e o "Múltiplo de venda"
> de `10-regras-de-negocio.md`, que dizia que os cinco descontos "somam" (não é o que o código faz).

**Versão:** 1 · **Última atualização:** 2026-12-10 · **Status:** 🟢 Aprovado

---

## Camadas e Ordem de Cálculo <a name="camadas"></a>

### Regra definida
> O valor do item é o preço da tabela na moeda do cliente, com **cliente + canal somados**, depois **comercial** e **diretoria em cascata**, e por fim a **campanha**, também em cascata.

```
valor = qtd × preço × (1 − min(100, dCliente + dCanal)/100) × (1 − dComercial/100) × (1 − dDiretoria/100) × (1 − dCampanha/100)
```

- **Cliente + canal:** somam entre si (5% + 3% = 8%) e valem no máximo 100%.
- **Comercial e diretoria:** cada um incide sobre o resultado do anterior (10% e 5% valem 14,5%, não 15%); cada um é limitado a 100% na conta.
- **Campanha:** multiplicativa, por último, sobre o resultado acima.
- **Exemplo:** preço R$ 100,00 · cliente 5% + canal 3% → R$ 92,00 · comercial 10% → R$ 82,80 · diretoria 5% → R$ 78,66 · campanha 10% → **R$ 70,79** por unidade.
- **Valor gravado:** `pedidos.valor_total` (DECIMAL 12,2) por linha, na moeda do pedido. Cada percentual fica gravado só onde nasceu: `desconto_comercial`, `desconto_diretoria` e `desconto_campanha` na linha do pedido; cliente e canal ficam no cadastro do cliente.
- **Impacto em Legados:** não aplicável.

---

## Desconto do Cliente e do Canal <a name="cliente-canal"></a>

### Regra definida
> São percentuais fixos do cadastro do cliente, aplicados a todos os itens de venda; o do canal é limitado ao teto do canal.

- **Desconto do Cliente** (`clientes.desconto_cliente`) e **Desconto do Canal** (`clientes.desconto_canal`, limitado ao Desconto Máximo % do canal ao salvar o cliente): regras de cadastro em `../cadastros/clientes-spec.md#descontos` e `../cadastros/canal-venda-spec.md#governanca`.
- **Quem não tem canal:** não tem teto de canal; o desconto do canal salvo vale como está.
- **Congelados ao faturar** *(decidido e implementado em 2026-12-10)*: enquanto o pedido **não está faturado**, o valor recalculado e a margem usam os percentuais **de hoje** do cliente. Quando o pedido é **faturado**, o desconto do cliente e o do canal usados ficam **gravados no pedido** (em todas as linhas do lote) e a margem passa a usar essa cópia, que **não muda mais** quando o cadastro do cliente é alterado. Os pedidos **já faturados** recebem, na migração, uma cópia dos percentuais de hoje do cliente. *(Mesma ideia do congelamento das alíquotas de Impostos: `../cadastros/impostos-spec.md#uso`.)*
- **Impacto em Legados:** não aplicável.

---

## Desconto Comercial <a name="comercial"></a>

### Regra definida
> É um desconto por item, dado pelo comercial na etapa Comercial, limitado pela **Margem de Negociação** do canal do cliente.

- **Onde se dá:** campo "Desc. Comercial" em cada item do detalhe do pedido (`../pedidos/pedido-admin-spec.md#detalhe`); só `comercial` e TI, só com o pedido em status `comercial`. Itens de bonificação não têm o campo.
- **Teto:** `canal_venda.margem_negociacao` do canal do cliente. O campo aceita no máximo esse valor e o **servidor corta** o valor enviado para o teto (a mensagem avisa "Valor ajustado ao limite da margem de negociação"). Valor negativo vira 0.
- **Cliente sem canal, ou canal com margem 0:** o teto é 0, então o desconto comercial não pode ser dado.
- **Log:** cada alteração grava "Desconto alterado" com o percentual aplicado ("Desconto Comercial: 5%") e, se cortado, o teto.
- **Importação do A&M:** traz o desconto comercial do A&M e o grava como veio, **sem conferir o teto** da margem de negociação do SisPed.
- **Impacto em Legados:** não aplicável.

---

## Desconto da Diretoria <a name="diretoria"></a>

### Regra definida
> É um desconto por item, dado pelo comercial na etapa Comercial, **sem teto de canal** (a diretoria autoriza fora do sistema).

- **Onde se dá:** campo "Desc. Diretoria" no detalhe do pedido, com as mesmas permissões do comercial (`comercial` e TI, status `comercial`).
- **Sem limite de margem:** o teto da margem de negociação **não** vale para a diretoria.
- **Faixa 0 a 100%** *(decidido e implementado em 2026-12-10)*: o servidor corta o valor da diretoria para o intervalo de 0 a 100% (negativo vira 0; acima de 100 vira 100), com o mesmo aviso de ajuste do desconto comercial, e o campo da tela tem `max=100`.
- **Importação do A&M:** traz o %Diretoria do A&M como veio.
- **Impacto em Legados:** não aplicável.

---

## Desconto de Campanha <a name="campanha"></a>

### Regra definida
> A campanha vigente que o item (ou o lote) atinge dá um desconto; vale o **maior** entre os elegíveis, por item, e é recalculado quando o lote muda.

- **Regra das campanhas** (alvo, mínimo, canal, vigência, condições, "e"/"ou"): `../cadastros/campanhas-spec.md`. Aqui vale só como entra no valor: o `desconto_campanha` do item entra como a **última camada** da fórmula.
- **Quantidades do lote:** o mínimo de uma campanha por produto soma as quantidades de **todos os itens do lote** que a campanha cobre; campanha por linha/grupo/subgrupo soma os itens daquele grupo.
- **Canal** *(decidido e implementado em 2026-12-10)*: campanha restrita a um canal só vale para clientes desse canal, em **todos** os caminhos — criação, recálculo de lote e recálculo de pedido de **item único**.
- **Bonificação:** no novo pedido, a bonificação não recebe desconto de campanha.
- **Impacto em Legados:** não aplicável.

---

## Bonificação <a name="bonificacao"></a>

### Regra definida
> Pedido de **bonificação** usa o preço da tabela **Network**, sem desconto de cliente, canal, comercial, diretoria nem campanha, e nunca recebe Pix nem crédito.

- **Preço Network:** a coluna `preco_network` da tabela de preços, na moeda BRL (sem conversão, `cotacao = NULL`).
- **Bonificação nunca soma ao Pix:** o desconto de pagamento considera só linhas de venda.
- **Valor da bonificação** *(decidido e implementado em 2026-12-10)*: `valor_total` = **quantidade × preço Network** em **todos** os caminhos — novo pedido (admin e portal), bonificação de campanha e de exportação, importação do A&M e qualquer recálculo do lote (mudar quantidade, adicionar/remover item, mudar desconto). O valor aparece nas listas e no detalhamento fiscal; Pix e crédito continuam ignorando bonificação.
- **Bonificações já gravadas com valor zero** *(decidido em 2026-12-10)*: **ficam como estão** — as 56 linhas zeradas só passam a ter valor se o lote for recalculado (mudar quantidade, adicionar/remover item ou desconto). Não houve ajuste em massa.
- **Impacto em Legados:** as bonificações recalculadas passam a ter valor e entram nos totais de lista, dashboard e relatórios.

---

## Múltiplo de Venda <a name="multiplo"></a>

### Regra definida
> Cada produto tem um **múltiplo**; a quantidade digitada vale em múltiplos e a quantidade gravada é `quantidade × múltiplo`.

- **Novo pedido (admin e portal):** o campo é em múltiplos (caixas); a "Quantidade Total" mostrada e gravada é `quantidade × múltiplo`.
- **Detalhe do pedido (admin):** o campo da quantidade do item é em múltiplos (`quantidade total ÷ múltiplo`, mínimo 1); "Adicionar produto" multiplica pelo múltiplo; o múltiplo aparece em coluna própria.
- **Múltiplo ausente ou zero:** vale 1.
- **Importação do A&M:** a quantidade já vem final (o A&M já considera o múltiplo), por isso **não** é multiplicada de novo.
- **Cadastro:** o múltiplo é um campo do produto (`../cadastros/produtos-spec.md`).
- **Impacto em Legados:** não aplicável.

---

## Quando o Valor É Recalculado <a name="recalculo"></a>

### Regra definida
> O valor dos itens é recalculado sempre que algo do lote muda, usando os percentuais gravados nos itens e os do cadastro do cliente de hoje.

- **Gatilhos:** mudar quantidade, adicionar item, remover item, mudar desconto comercial ou diretoria (`../pedidos/pedido-admin-spec.md#detalhe`). Também recalcula o desconto Pix e, depois, revalida o crédito.
- **Lote com vários itens:** recalcula todos os itens juntos (a campanha depende do conjunto). **Item único:** recalcula só o item.
- **Sem recalcular:** aprovar, retornar, cancelar e faturar não recalculam; o pedido segue com os valores gravados.
- **Preço:** usa o preço de tabela **de hoje**, na moeda do pedido (`../cadastros/tabela-precos-spec.md`); um item sem preço na tabela usa `produtos.vendas_varejo` de reserva.
- **Impacto em Legados:** não aplicável.

---

## Critérios de Aceite <a name="criterios"></a>

- [ ] Dado um produto de R$ 100,00, cliente 5% e canal 3%, sem outros descontos, quando o pedido é gravado, então o valor unitário é R$ 92,00.
- [ ] Dado o mesmo produto com desconto comercial 10%, diretoria 5% e campanha 10%, quando o pedido é recalculado, então o valor unitário é R$ 70,79 (cascata, não soma).
- [ ] Dado um canal com margem de negociação 5%, quando o comercial digita 8% de desconto comercial, então o servidor grava 5% e avisa que o valor foi ajustado.
- [ ] Dado um cliente sem canal, quando o comercial tenta dar desconto comercial, então o valor gravado é 0.
- [ ] Dado um desconto de diretoria de 150% enviado por POST, quando é gravado, então o servidor grava 100% e avisa o ajuste.
- [ ] Dado um pedido de item único de um cliente do canal A e uma campanha restrita ao canal B, quando o item é recalculado (quantidade ou desconto alterado), então o desconto da campanha não é aplicado.
- [ ] Dado um desconto de diretoria de 40% num canal com margem de negociação 5%, quando é gravado, então fica 40% (sem teto de margem).
- [ ] Dado um lote com 2 produtos da mesma campanha de 10 un. mínimas (6 + 5 un.), quando o lote é gravado, então os dois itens recebem o desconto da campanha.
- [ ] Dado um produto com múltiplo 12, quando o comercial digita 2 no detalhe, então a quantidade gravada é 24.
- [ ] Dado um pedido de bonificação de 10 un. com preço Network de R$ 20,00, quando o comercial altera a quantidade para 12 no detalhe, então o valor do item passa a R$ 240,00 (e não zero); o mesmo vale para um pedido de bonificação importado do A&M.
- [ ] Dado um pedido faturado de um cliente com desconto de 5%, quando o desconto do cliente é alterado para 8%, então a margem do pedido faturado continua calculada com 5%; e a de um pedido ainda não faturado passa a usar 8%.
- [ ] Dado um pedido em `faturamento`, quando é faturado, então o desconto do cliente e o do canal daquele momento ficam gravados em todas as linhas do lote.
- [ ] Dado um item de bonificação, quando o detalhe é aberto, então não há campo de desconto comercial.
- [ ] Dado um pedido em `financeiro`, quando se altera um desconto por POST direto, então o servidor recusa.

---

## Dependências e Impactos Cruzados

- **Clientes** (`../cadastros/clientes-spec.md#descontos`) e **Canal de Venda** (`../cadastros/canal-venda-spec.md`): origem dos descontos de cliente e canal e dos tetos (Desconto Máximo e Margem de Negociação).
- **Campanhas** (`../cadastros/campanhas-spec.md`): origem do desconto de campanha.
- **Tabela de Preços** (`../cadastros/tabela-precos-spec.md`) e **Câmbio** (`../cadastros/cotacao-cambio-spec.md`): preço por moeda; preço Network da bonificação.
- **Pedidos** (`pedido-admin-spec.md`) e **Portal do Cliente** (`../09-portal-cliente-spec.md`): onde os descontos são dados e exibidos.
- **Margem** (`margem-fiscal-spec.md`): o waterfall repete a mesma ordem de descontos a partir do preço de tabela.
- **Produtos** (`../cadastros/produtos-spec.md`): múltiplo de venda.

---

## Índice de Decisões já tomadas

- **Cliente + canal somam; comercial e diretoria em cascata; campanha por último, multiplicativa** — *Dev+Contexto (código em produção, 2026-12-10)* → [Ir para Regra](#camadas)
- **Desconto comercial limitado pela margem de negociação do canal; servidor corta ao teto** — *Dev+Contexto (código em produção, 2026-12-10)* → [Ir para Regra](#comercial)
- **Desconto da diretoria sem teto de margem** — *Dev+Contexto (código em produção, 2026-12-10)* → [Ir para Regra](#diretoria)
- **Descontos de cliente e canal ficam gravados no pedido ao faturar (já faturados: cópia de hoje na migração)** — *Aprovado por: usuário, 2026-12-10 (implementado)* → [Ir para Regra](#cliente-canal)
- **Desconto da diretoria limitado de 0 a 100% no servidor (sem teto de margem)** — *Aprovado por: usuário, 2026-12-10 (implementado)* → [Ir para Regra](#diretoria)
- **Campanha restrita a canal vale só para esse canal também no recálculo de item único** — *Aprovado por: usuário, 2026-12-10 (implementado)* → [Ir para Regra](#campanha)
- **Campanha: maior desconto elegível por item, calculado sobre o lote** — *Dev+Contexto (código em produção, 2026-12-10)* → [Ir para Regra](#campanha)
- **Bonificação usa preço Network, sem descontos, sem Pix** — *Dev+Contexto (código em produção, 2026-12-10)* → [Ir para Regra](#bonificacao)
- **Valor da bonificação = quantidade × preço Network em todos os caminhos (inclusive A&M e recálculo)** — *Aprovado por: usuário, 2026-12-10 (implementado)* → [Ir para Regra](#bonificacao)
- **Quantidade em múltiplos; gravada como `quantidade × múltiplo`** — *Dev+Contexto (código em produção, 2026-12-10)* → [Ir para Regra](#multiplo)

---

## Pendências para decidir <a name="pendencias"></a>

- [x] **Valor da bonificação:** decidido em 2026-12-10 — vale o preço Network em todos os caminhos; implementado (ver [Bonificação](#bonificacao)).
- [x] **Descontos de cliente e canal não ficam no pedido:** decidido em 2026-12-10 — gravar ao faturar (já faturados recebem a cópia de hoje); implementado (ver [Cliente e Canal](#cliente-canal)).
- [x] **Campanha de canal em pedido de item único:** decidido em 2026-12-10 — conferir o canal também aí; implementado (ver [Campanha](#campanha)).
- [x] **Desconto da diretoria sem limite de 100%:** decidido em 2026-12-10 — limitar entre 0 e 100; implementado (ver [Diretoria](#diretoria)).

---

## Changelog

| Versão | Data | O que mudou |
|---|---|---|
| 1 | 2026-12-10 | Criação inicial — spec derivada do código em produção (`recalcularValorItem()`, `recalcularDescontosCampanha()` e novo pedido), em substituição à seção "Descontos no pedido" de `10-regras-de-negocio.md`. 4 decisões do usuário, implementadas e testadas em 2026-12-10 (bonificação vale o preço Network em todos os caminhos; descontos de cliente e canal congelados ao faturar; diretoria de 0 a 100%; canal da campanha também no item único). Nenhuma pendência aberta. |

---

Voltar ao [índice](../README.md).
