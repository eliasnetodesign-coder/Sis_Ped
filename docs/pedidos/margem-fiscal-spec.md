# Margem e Detalhamento Fiscal do Pedido — Especificação

> Documento de especificação funcional. Define **como deve se comportar**,
> não como foi implementado. Atualizar sempre que uma decisão for tomada.
> Relacionado: `pedido-admin-spec.md`, `descontos-spec.md`, `../cadastros/impostos-spec.md` (empresas e IRPJ/CSLL/ISS),
> `../cadastros/canal-venda-spec.md` (tipo Network / Accademia), `../cadastros/tabela-precos-spec.md` (preço padrão e Network),
> `../09-portal-cliente-spec.md#pagamento` (Pix e crédito), `../07-relatorios.md` (relatório de margem dos faturados do A&M).
> **Escopo:** o modal **Detalhamento Fiscal** (nota fiscal estimada do pedido), o modal **Margem** (waterfall do preço até o
> resultado de cada item), o que é congelado ao faturar, e as colunas **Total NF** e **Accademia** da lista de pedidos.
> **Não cobre:** como o valor do item é calculado (`descontos-spec.md`), o cadastro das alíquotas (`impostos-spec.md` e NCM),
> o cadastro de custos (módulo Custos dos Produtos) nem o limite do crédito (`../09-portal-cliente-spec.md#pagamento`).
> **Origem:** escrita a partir do código em produção (2026-12-10, `calcularMargemItens()` em `config.php`); **substitui** o
> "Botão Margem" e o "Detalhamento Fiscal (modal)" de `06-pedidos.md`, que descrevia Custo MP e Custos Fixos como campos
> manuais (hoje vêm do módulo Custos dos Produtos).

**Versão:** 2 · **Última atualização:** 2026-12-11 · **Status:** 🟢 Aprovado

---

## Onde Aparece e Quem Vê <a name="acesso"></a>

### Regra definida
> A margem e o detalhamento fiscal são calculados por uma única função e aparecem no detalhe do pedido e no relatório de margem dos faturados do A&M.

- **Detalhe do pedido (`admin/pedido.php`):** botões **Detalhamento Fiscal** e **Margem** no topo; o botão Margem já mostra o valor e o % da margem do pedido.
- **Quem vê no detalhe:** todos os perfis do admin que abrem o pedido (`comercial`, `supervisor`, `financeiro` e TI). O supervisor só abre pedidos da sua carteira (`pedido-admin-spec.md`).
- **Lista de pedidos (`admin/pedidos.php`):** colunas **Total NF** e **Accademia** só para `financeiro` e TI (ver [Colunas da lista](#lista)).
- **Relatório "Margem A&M — Faturados"** (`admin/relatorios/margem-am-faturados.php`, perfis `comercial`, `supervisor` e TI): usa o mesmo cálculo e o mesmo modal, montando o pedido em memória a partir do A&M (ver [Pedidos do A&M](#aem)).
- **Fonte única:** `calcularMargemPedido()` (pedido do SisPed) e `calcularMargemItens()` (núcleo, também usado por `calcularMargemPedidoAEM()`); o corpo do modal fica em `admin/partials/margem-waterfall.php`.
- **Impacto em Legados:** não aplicável.

---

## Detalhamento Fiscal <a name="fiscal"></a>

### Regra definida
> Estimativa da nota fiscal do pedido pelo **preço Network**, com ICMS, IPI, PIS e COFINS por item; Total da NF = produtos + IPI.

- **Colunas por item:** Código, Descrição, NCM, Quantidade, Valor Unitário, Valor Total, alíquota e valor de **ICMS**, **IPI**, **PIS** e **COFINS**, com linha de totais.
- **Valor Unitário:** o **preço Network** da tabela (`tabela_precos.preco_network`), independente dos descontos; produto sem preço Network fica zerado. Pedido em moeda estrangeira: preço na moeda × cotação (ver [Exportação](#exportacao)). Os valores do modal são sempre em R$.
- **IPI, PIS e COFINS:** alíquotas do NCM do produto (`ncm.ipi`, `ncm.pis`, `ncm.cofins`), sobre o valor total do item; **zeradas** no pedido em moeda estrangeira (ver [Exportação](#exportacao)).
- **ICMS:** ver [ICMS por UF](#icms).
- **Total da NF** = Total dos Produtos **+ IPI** (ICMS, PIS e COFINS estão embutidos no preço).
- **Impacto em Legados:** não aplicável.

---

## ICMS por UF <a name="icms"></a>

### Regra definida
> A alíquota de ICMS vem do NCM do produto para a UF do cliente: local quando a UF é a da empresa, interestadual nos demais casos.

- **UF da empresa:** constante `EMPRESA_UF` (`SP`).
- **Local x interestadual:** UF do cliente = `EMPRESA_UF` → `ncm_estados.icms_local`; senão → `icms_interestadual`.
- **SP com Lucro Real ou Lucro Presumido:** usa a linha específica `SP-LR` de `ncm_estados` (regime tributário do cadastro do cliente).
- **Sem cadastro** (cliente sem UF, ou NCM sem linha para a UF): alíquota **0**, com aviso no topo do modal (ver [Avisos](#avisos)).
- **Pedido em moeda estrangeira:** ICMS **0** (ver [Exportação](#exportacao)).
- O mesmo ICMS vale para o Detalhamento Fiscal e para o imposto da empresa principal na margem.
- **Impacto em Legados:** não aplicável.

---

## Waterfall da Margem <a name="waterfall"></a>

### Regra definida
> Para cada item, parte do preço padrão e desconta, nesta ordem: descontos, crédito aplicado, impostos da empresa principal, impostos das demais empresas, custo MP, custos fixos e desconto financeiro. O que sobra é o resultado do item.

O modal mostra, no topo, o total do pedido por etapa (Total dos Produtos e o quanto cada etapa tirou) e a **Margem Total** com o seu %; abaixo, um card por item com Valor Unitário, Valor Total (unitário × quantidade) e o % de cada resultado sobre o Resultado após Descontos.

| # | Etapa | Como é calculada (por unidade) |
|---|---|---|
| 1 | **Valor por Produto** | pedido em R$: `tabela_precos.preco_padrao`; pedido em moeda estrangeira: preço da tabela na moeda do pedido × cotação do pedido (ver [Exportação](#exportacao)) |
| 2 | **Descontos** | Canal e Cliente sobre o Valor por Produto; Comercial + Diretoria em cascata sobre o que sobrou; Campanha (só se houver) por último — mesma ordem de `descontos-spec.md#camadas` |
| 3 | **Crédito Aplicado** | só se o pedido usou crédito (ver [Crédito](#credito)) |
| 4 | **Imposto da empresa principal** | ver [Empresa principal](#principal) |
| 5 | **Impostos das demais empresas** | só canal "Network / Accademia" (ver [Demais empresas](#demais)) |
| 6 | **Custo MP** | ver [Custos](#custos) |
| 7 | **Custos Fixos** | ver [Custos](#custos) |
| 8 | **Desconto Financeiro** | ver [Desconto Financeiro](#financeiro) |
| = | **Resultado Final** | o que sobra; verde se ≥ 0, vermelho se negativo |

- **Margem do pedido** = Σ (Resultado Final × qtd). **Margem %** = Margem ÷ Σ (Valor por Produto × qtd), isto é, sobre o preço padrão **antes** dos descontos.
- **Impacto em Legados:** não aplicável.

---

## Crédito Aplicado <a name="credito"></a>

### Regra definida
> O crédito do cliente usado no pedido é rateado entre os itens na proporção do Resultado após Descontos de cada um.

- **Percentual do crédito** = crédito usado no pedido ÷ Σ (Resultado após Descontos × qtd).
- Cada item perde esse % do seu Resultado após Descontos → **Resultado após Crédito**, que passa a ser a base dos impostos.
- O crédito vem do primeiro item do lote com `credito_utilizado > 0`.
- **Impacto em Legados:** não aplicável.

---

## Imposto da Empresa Principal <a name="principal"></a>

### Regra definida
> A empresa marcada como **principal** no cadastro de Impostos (hoje "Network") recebe ICMS, IPI, PIS e COFINS do NCM do produto e o seu próprio IRPJ, CSLL e ISS. A base depende do tipo do canal do cliente.

- **Base — canal "Network / Accademia":** o **preço Network** da tabela (independente dos descontos).
- **Base — canal só "Network":** Resultado após Crédito ÷ (1 + IPI%) — o valor recebido sem o IPI embutido.
- **ICMS, IPI, IRPJ, CSLL e ISS:** % sobre a base.
- **PIS e COFINS:** % sobre a base **menos o ICMS**.
- O total desses impostos reduz o Resultado após Crédito → **Resultado após [empresa principal]**.
- **Tipo do canal:** `canal_venda.network_tipo` contém "Accademia" → canal "Network / Accademia" (hoje Distribuidor e Distribuidor 2); senão, só "Network" (Varejo, Exportação, ATACADISTA).
- **Impacto em Legados:** não aplicável.

---

## Impostos das Demais Empresas <a name="demais"></a>

### Regra definida
> Só no canal "Network / Accademia": cada outra empresa ativa (hoje "Accademia") paga PIS/COFINS próprios do NCM e o seu IRPJ, CSLL e ISS sobre a parte do valor que fica acima da nota da Network.

- **Base** = Resultado após Crédito − preço Network − IPI da Network; se negativa, **base = 0** (sem imposto nesse bloco).
- **PIS e COFINS:** `ncm.pis_accademia` e `ncm.cofins_accademia` (sem IPI). **IRPJ, CSLL e ISS:** os da própria empresa.
- Cada empresa é um bloco em sequência; o total reduz o resultado → **Resultado após Accademia**.
- **Impacto em Legados:** não aplicável.

---

## Custo MP e Custos Fixos <a name="custos"></a>

### Regra definida
> Ambos vêm do módulo **Custos dos Produtos**, pela competência (mês/ano) da data do pedido.

- **Custo MP:** `custos_produtos.custo` do produto na competência do pedido, por unidade. Sem custo cadastrado → **0**, com a nota "sem custo cadastrado para MM/AAAA" no card do item.
- **Custos Fixos:** `custos_fixos.percentual` da competência, aplicado sobre **Valor por Produto − Desconto Canal − Desconto Cliente** (sem os descontos comercial, diretoria e campanha). Sem percentual cadastrado → **0**, com aviso no topo do modal (ver [Avisos](#avisos)).
- **Impacto em Legados:** o texto antigo de `06-pedidos.md` dizia que eram campos manuais editáveis no modal; não são mais.

---

## Desconto Financeiro <a name="financeiro"></a>

### Regra definida
> Pedido pago via Pix (desconto de pagamento de 5%) perde mais 5% do Resultado após Crédito, em qualquer canal.

- **Quando:** pedido com `desconto_pagamento > 0` (Pix), de qualquer canal. *(Decidido em 2026-12-10; antes valia só para o canal "Network / Accademia".)*
- **Valor** = 5% do Resultado após Crédito do item.
- **Impacto em Legados:** os pedidos Pix de canal só "Network" (12 lotes em 2026-12-10) passam a mostrar o Desconto Financeiro e têm a margem reduzida; vale também para os faturados e para a margem dos faturados do A&M ("00 - A Vista"), porque a regra é de cálculo, não de cadastro.

---

## Avisos de Cadastro Faltando <a name="avisos"></a>

### Regra definida
> Quando falta algum cadastro que a conta usa, o cálculo continua com 0, mas um alerta amarelo no topo dos modais Margem e Detalhamento Fiscal diz o que faltou.

- **O que é avisado** *(decidido em 2026-12-10)*:
  - **Custos Fixos** sem percentual para a competência do pedido (só na Margem);
  - **Custo MP** sem custo na competência, com a quantidade de itens afetados (só na Margem);
  - **ICMS** sem linha em `ncm_estados` para a UF do cliente, listando os NCMs;
  - **UF do cliente** em branco;
  - **preço Network** zerado ou ausente, listando os produtos.
- O aviso de ICMS não aparece em pedido em moeda estrangeira, já que lá o ICMS é sempre 0 (ver [Exportação](#exportacao)).
- A nota "sem custo cadastrado" no card do item continua.
- **Impacto em Legados:** não aplicável (só exibição).

---

## Exportação (Pedido em Moeda Estrangeira) <a name="exportacao"></a>

### Regra definida
> Pedido em moeda estrangeira tem a margem calculada sobre o preço que o cliente paga, convertido para R$ pela cotação do pedido, e sem os impostos do NCM.

- **Quando:** pedido com moeda diferente de BRL, qualquer que seja o canal (em 2026-12-11: os clientes em USD são o do canal Exportação e um do Distribuidor). *(Decidido em 2026-12-10.)*
- **Valor por Produto** = preço da tabela na moeda do pedido (`preco_dolar` ou `preco_euro`) × **cotação gravada no pedido** (`pedidos.cotacao`). Sem cotação gravada, usa a cotação do dia, como a lista de pedidos já faz (`cotacaoExibicaoPedido()`).
- **Impostos do NCM zerados:** ICMS, IPI, PIS e COFINS (inclusive PIS/COFINS Accademia) = 0 na margem e no Detalhamento Fiscal. Nesse caso, a base da empresa principal (canal só "Network") é o próprio Resultado após Crédito.
- **Continuam:** IRPJ, CSLL e ISS da empresa principal, Custo MP, Custos Fixos e os demais passos do waterfall. Todos os valores da margem ficam em R$.
- **Detalhamento Fiscal:** o Valor Unitário é o mesmo Valor por Produto da margem (preço na moeda do pedido × cotação, em R$), com os impostos zerados; o Total da NF fica igual ao Total dos Produtos. A coluna Total NF da lista usa a mesma conta. *(Decidido em 2026-12-11.)*
- **Impacto em Legados:** a margem de todos os pedidos em USD (inclusive os faturados) muda: passa a partir do preço em USD convertido e perde os impostos do NCM. Na tabela de hoje, o preço em dólar convertido costuma ficar bem abaixo do preço padrão em R$ (ex.: US$ 1,56 × 5,09 ≈ R$ 7,94 contra R$ 22,93), então a margem desses pedidos caiu bastante.

---

## Pedido Faturado: o Que Fica Congelado <a name="congelado"></a>

### Regra definida
> Ao faturar, o pedido grava as alíquotas das empresas, os descontos de cliente e canal, e, por item, os preços e as alíquotas fiscais daquele momento. A margem, o Detalhamento Fiscal e o Total NF do faturado passam a usar essa cópia.

- **Congelado ao faturar** (`congelarAliquotasPedido()`):
  - por pedido: IRPJ, CSLL e ISS de cada empresa ativa e qual é a principal (`pedidos.aliquotas_json`); percentuais de desconto do cliente e do canal (`desc_cliente_pct`, `desc_canal_pct`);
  - por item (`pedidos.fiscal_json`, via `congelarFiscalItens()`): **preço padrão**, **preço na moeda do pedido** e **preço Network** da tabela, e as alíquotas de **ICMS** (já resolvida para a UF/regime do cliente), **IPI**, **PIS**, **COFINS**, **PIS Accademia** e **COFINS Accademia** do NCM do produto. *(Decidido em 2026-12-10.)*
- **Lido ao vivo, mesmo faturado:** tipo do canal do cliente (`network_tipo`), código e descrição do produto.
- **Pedido em moeda estrangeira:** o preço congelado é o da moeda do pedido; a cotação já fica gravada no pedido desde a criação.
- **Lido pela competência do pedido** (não muda ao longo do tempo, salvo se o cadastro do mês for alterado): Custo MP e Custos Fixos.
- **Pedidos não faturados:** tudo ao vivo.
- **Impacto em Legados:** pedidos já faturados receberam a cópia das alíquotas das empresas de 2026-12-10 e os descontos do cadastro do cliente daquele dia (backfill feito pela migração). Os preços e as alíquotas fiscais por item receberam a cópia de 2026-12-11 (155 itens faturados, backfill da migração).

---

## Colunas Total NF e Accademia da Lista <a name="lista"></a>

### Regra definida
> Na lista de pedidos, o Financeiro e TI veem, por lote, o total estimado da nota e quanto do valor do pedido fica acima dela.

- **Total NF** = Σ qtd × preço Network × (1 + IPI%) — mesma conta do [Detalhamento Fiscal](#fiscal); no pedido faturado, com o preço e o IPI congelados ao faturar.
- **Accademia** = Valor do pedido − Total NF; negativo em vermelho. Mostra o valor só para pedidos de canal do tipo **"Network / Accademia"** — o mesmo critério do bloco Accademia da margem; nos demais canais (Varejo, ATACADISTA, Exportação) e na bonificação, "—". *(Decidido em 2026-12-11; antes mostrava para todo canal menos o que tinha "export" no nome.)*
- **Impacto em Legados:** Varejo e ATACADISTA deixam de mostrar a coluna. O campo "Sem Cálculo de Accademia" previsto na spec do canal foi substituído pelo Tipo do canal (`../cadastros/canal-venda-spec.md#accademia`).
- É a mesma diferença que limita o uso de crédito no pedido (`../09-portal-cliente-spec.md#pagamento`), que continua valendo para todo canal.

---

## Pedidos do A&M <a name="aem"></a>

### Regra definida
> Pedidos faturados no A&M (que não existem no SisPed) têm a margem calculada ao vivo, montando em memória o pedido que o Importa Pedido criaria.

- `calcularMargemPedidoAEM()`: mesmo waterfall, sem gravar nada; preço, NCM e custo MP dos cadastros do SisPed; canal pelo "Pedido Accademia" do A&M; "00 - A Vista" = Pix 5%; "Crédito Utilizado" do A&M = crédito aplicado.
- **Cliente em moeda estrangeira:** o pedido do A&M não traz cotação; a [Exportação](#exportacao) usa a cotação **da data do pedido** (data do pedido no A&M; sem ela, a data do grid), pela PTAX de fechamento do Banco Central (`cotacaoNaData()`, ver `../cadastros/cotacao-cambio-spec.md#historica`). Sem resposta do BCB, cai na cotação do dia. *(Decidido em 2026-12-11; antes usava a cotação do dia, e a margem de pedido já faturado mudava com o câmbio.)*
- **Sempre ao vivo** (decisão da spec de Impostos: não há faturamento no SisPed para congelar).
- Regras do import em si: bloco "Financeiro e A&M" (a especificar).
- **Impacto em Legados:** não aplicável.

---

## Critérios de Aceite <a name="criterios"></a>

- [ ] Dado um item com preço Network R$ 100,00 e IPI 10%, quando o Detalhamento Fiscal é aberto, então o Valor Total é R$ 100,00 por unidade e o Total da NF soma R$ 110,00 por unidade.
- [ ] Dado um cliente de SP com regime Lucro Real, quando o ICMS é calculado, então usa a linha `SP-LR` de `ncm_estados`.
- [ ] Dado um cliente do RJ, quando o ICMS é calculado, então usa `icms_interestadual` do NCM para RJ.
- [ ] Dado um cliente de canal "Network / Accademia", quando a margem é calculada, então a base do imposto da empresa principal é o preço Network e aparece o bloco Accademia.
- [ ] Dado um cliente de canal só "Network", quando a margem é calculada, então a base é Resultado após Crédito ÷ (1 + IPI%) e não há bloco Accademia.
- [ ] Dado Resultado após Crédito menor que preço Network + IPI, quando o bloco Accademia é calculado, então a base é 0 e os impostos desse bloco são 0.
- [ ] Dado um pedido com crédito de R$ 100,00 e Total após Descontos de R$ 1.000,00, quando a margem é calculada, então cada item perde 10% do seu Resultado após Descontos.
- [ ] Dado um pedido em USD com cotação 5,00 e preço em dólar de US$ 20,00, quando a margem é calculada, então o Valor por Produto é R$ 100,00, e ICMS, IPI, PIS e COFINS são 0 na margem e no Detalhamento Fiscal, cujo Valor Unitário também é R$ 100,00.
- [ ] Dado um pedido em USD sem cotação gravada, quando a margem é calculada, então usa a cotação do dia.
- [ ] Dado um pedido de venda de canal Varejo (tipo "Network"), quando o Financeiro abre a lista, então a coluna Accademia mostra "—"; de canal Distribuidor ("Network / Accademia"), mostra Valor − NF.
- [ ] Dado um produto sem custo MP na competência do pedido, quando a margem é aberta, então o Custo MP é 0 e o card mostra "sem custo cadastrado para MM/AAAA".
- [ ] Dado um pedido de uma competência sem Custos Fixos cadastrado, quando a Margem é aberta, então aparece no topo um alerta dizendo que faltam os Custos Fixos de MM/AAAA.
- [ ] Dado um cliente de UF sem linha em `ncm_estados` para o NCM de um item, quando a Margem ou o Detalhamento Fiscal é aberto, então o alerta lista esse NCM.
- [ ] Dado um pedido com todos os cadastros completos, quando os modais são abertos, então nenhum alerta aparece.
- [ ] Dado um pedido Pix em canal "Network / Accademia", quando a margem é calculada, então aparece Desconto Financeiro de 5% do Resultado após Crédito.
- [ ] Dado um pedido Pix em canal só "Network" (ex.: Varejo), quando a margem é calculada, então também aparece Desconto Financeiro de 5% do Resultado após Crédito.
- [ ] Dado um pedido faturado, quando o IRPJ da empresa principal é alterado no cadastro, então a margem desse pedido não muda.
- [ ] Dado um pedido faturado, quando o desconto do cliente é alterado no cadastro, então a margem desse pedido não muda.
- [ ] Dado um pedido faturado, quando o preço padrão ou o preço Network do produto é alterado na tabela, então a margem, o Detalhamento Fiscal e o Total NF desse pedido não mudam.
- [ ] Dado um pedido faturado, quando o IPI ou o ICMS do NCM do produto é alterado, então a margem, o Detalhamento Fiscal e o Total NF desse pedido não mudam.
- [ ] Dado um pedido ainda não faturado, quando o preço da tabela é alterado, então a margem passa a usar o preço novo.

---

## Dependências e Impactos Cruzados

- **Descontos** (`descontos-spec.md`): a etapa 2 repete a ordem das camadas; mudanças lá precisam refletir aqui.
- **Impostos** (`../cadastros/impostos-spec.md`): empresas ativas, empresa principal e IRPJ/CSLL/ISS; faturar congela.
- **NCM** (cadastro): IPI/PIS/COFINS, PIS/COFINS Accademia e ICMS por UF (`ncm_estados`).
- **Canal de venda** (`../cadastros/canal-venda-spec.md#accademia`): o Tipo (`network_tipo`) decide a base, o bloco Accademia e a coluna Accademia da lista.
- **Tabela de preços** (`../cadastros/tabela-precos-spec.md`): preço padrão (etapa 1) e preço Network (fiscal e base da empresa principal).
- **Custos dos Produtos** (módulo do Comercial): Custo MP e Custos Fixos por competência.
- **Crédito e Pix** (`../09-portal-cliente-spec.md#pagamento`): crédito aplicado e Desconto Financeiro.

---

## Índice de Decisões já tomadas

- **Fonte única do cálculo:** `calcularMargemItens()` para o pedido do SisPed e para o relatório do A&M — *Dev+Contexto (código em produção, 2026-12-10)* → [Ir para Regra](#acesso)
- **Margem e Detalhamento Fiscal visíveis a todos os perfis do admin que abrem o pedido** (supervisor incluído, na sua carteira) — *Aprovado por: usuário, 2026-12-10 (mantido como está)* → [Ir para Regra](#acesso)
- **Detalhamento Fiscal pelo preço Network; NF = produtos + IPI** — *Dev+Contexto (código em produção, 2026-12-10)* → [Ir para Regra](#fiscal)
- **ICMS local x interestadual por `EMPRESA_UF`; linha `SP-LR` para Lucro Real/Presumido** — *Dev+Contexto (código em produção, 2026-12-10)* → [Ir para Regra](#icms)
- **Ordem do waterfall e Margem % sobre o preço padrão** — *Dev+Contexto (código em produção, 2026-12-10)* → [Ir para Regra](#waterfall)
- **Base da empresa principal por tipo de canal** — *Dev+Contexto (código em produção, 2026-12-10)* → [Ir para Regra](#principal)
- **Custo MP e Custos Fixos do módulo Custos dos Produtos, pela competência do pedido** — *Dev+Contexto (código em produção, 2026-12-10)* → [Ir para Regra](#custos)
- **Faturar congela alíquotas das empresas e descontos de cliente/canal** — *Aprovado por: usuário, 2026-12-10 (specs de Impostos e Descontos)* → [Ir para Regra](#congelado)
- **Faturar congela também preços (padrão e Network) e alíquotas fiscais por item** (ICMS, IPI, PIS, COFINS, PIS/COFINS Accademia), com backfill dos faturados — *Aprovado por: usuário, 2026-12-10* → [Ir para Regra](#congelado)
- **Pedido em moeda estrangeira:** margem parte do preço na moeda do pedido × cotação do pedido; ICMS, IPI, PIS e COFINS zerados na margem e no fiscal; no fiscal e no Total NF da lista, Valor Unitário = preço na moeda × cotação (2026-12-11) — *Aprovado por: usuário, 2026-12-10* → [Ir para Regra](#exportacao)
- **Desconto Financeiro (Pix 5%) em todo pedido Pix, de qualquer canal** — *Aprovado por: usuário, 2026-12-10* → [Ir para Regra](#financeiro)
- **Aviso no topo dos modais quando falta cadastro** (Custos Fixos, Custo MP, ICMS, UF do cliente, preço Network); cálculo segue com 0 — *Aprovado por: usuário, 2026-12-10* → [Ir para Regra](#avisos)
- **Coluna Accademia da lista segue o Tipo do canal** (só "Network / Accademia"); campo "Sem Cálculo de Accademia" descartado — *Aprovado por: usuário, 2026-12-11* → [Ir para Regra](#lista)
- **Margem dos pedidos do A&M sempre ao vivo** — *Aprovado por: usuário, 2026-12-10 (spec de Impostos)* → [Ir para Regra](#aem)

---

## Pendências para decidir <a name="pendencias"></a>

- [ ] **Bonificação:** a margem é calculada como se fosse venda (parte do preço padrão), embora o cliente não pague. Tratar diferente? Opções levantadas: mostrar o custo da bonificação (receita 0; impostos da principal sobre o preço Network e Custo MP; % "—"), não calcular margem, ou manter. **Adiada pelo usuário em 2026-12-10: lembrar na próxima revisão.**

---

## Changelog

| Versão | Data | Alteração |
|---|---|---|
| 1 | 2026-12-10 | Criação a partir do código em produção. Substitui o "Botão Margem" e o "Detalhamento Fiscal" de `06-pedidos.md` (Custo MP e Custos Fixos deixaram de ser manuais). |
| 2 | 2026-12-11 | Decisões com o usuário: faturar congela também preços e alíquotas fiscais por item; margem e fiscal mantidos para todos os perfis; Desconto Financeiro em todo pedido Pix; pedido em moeda estrangeira com preço convertido pela cotação e sem impostos do NCM; avisos de cadastro faltando no topo dos modais; coluna Accademia segue o Tipo do canal. Bonificação adiada. Na mesma data, também foi decidido que o fiscal de exportação usa o preço na moeda × cotação. **Implementado e testado** (`config.php`: `icmsChaveUF()`, `fiscalProdutosAoVivo()`, `congelarFiscalItens()`, coluna `pedidos.fiscal_json` com backfill; `admin/pedido.php`, `admin/pedidos.php`, `admin/partials/margem-waterfall.php`). |
| 3 | 2026-12-11 | Pedidos do A&M em moeda estrangeira: margem com a cotação da data do pedido (PTAX do BCB, `cotacaoNaData()`), não mais a do dia. **Implementado e testado** (`config.php`: `calcularMargemPedidoAEM()`). |
