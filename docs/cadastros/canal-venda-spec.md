# Canal de Venda — Especificação

> Documento de especificação funcional. Define **como deve se comportar**,
> não como foi implementado. Atualizar sempre que uma decisão for tomada.
> Relacionado: `clientes-spec.md`, `../pedidos/pedido-admin-spec.md`,
> `../09-portal-cliente-spec.md`, `../pedidos/descontos-spec.md`, `../pedidos/margem-fiscal-spec.md`.
> **Escopo:** apenas o CRUD do Canal de Venda. O uso do Desconto Máximo % e
> da Margem de Negociação % dentro do fluxo de Pedidos está detalhado em
> `../pedidos/descontos-spec.md`.

**Versão:** 4 · **Última atualização:** 2026-12-11 · **Status:** 🟢 Estável

---

## Campos do Cadastro <a name="campos"></a>

### Regra definida
> O Canal é identificado por um nome único; possui três percentuais de
> governança independentes (Desconto Máximo, Margem de Negociação e Bônus
> (Pedido Bonificado)), o Tipo (Network ou Network / Accademia) e a Condição
> de Pagamento Fixa.

- **Canal:** obrigatório e **único** (comparação case-insensitive) — evita ambiguidade entre canais e vínculos incorretos no cadastro do cliente.
- **Faixa de Faturamento:** texto livre, opcional — apenas informativo (ex.: "Acima de R$ 50.000"), sem impacto em regra de negócio.
- **Desconto Máximo %:** numérico, faixa **0 a 100%**, default `0` — teto do `desconto_canal` aplicado no cadastro do cliente (ver [Governança dos Tetos](#governanca)).
- **Margem de Negociação %:** numérico, faixa **0 a 100%**, default `0` — teto do Desconto Comercial aplicável por item no pedido (ver [Governança dos Tetos](#governanca)).
- **Bônus (Pedido Bonificado) %:** numérico, faixa **0 a 100%**, default `0` — percentual do bônus concedido automaticamente ao cliente vinculado (ver [Bônus de Exportação](#bonus-exportacao)).
- **Condição de Pagamento Fixa:** select, opcional, default vazio (o cliente escolhe) — ver [Condição de Pagamento Fixa](#condicao-pagamento).
- **Tipo:** `Network` ou `Network / Accademia`, default `Network` (`canal_venda.network_tipo`, já existe) — ver [Tipo do canal](#accademia).
- **Impacto em Legados:** hoje não existe unicidade de nome nem faixa de validação nos três percentuais — nomes de canal duplicados na base precisam ser resolvidos manualmente antes de aplicar a constraint `UNIQUE`. Canais que hoje possuem "export" no nome são migrados **automaticamente**, na mesma entrega dos campos novos, com Bônus % = `5` (valor herdado da constante `BONUS_EXPORTACAO_PCT`), Condição de Pagamento Fixa = `A Vista`, para não perder o comportamento atual (ver [Migração do canal Exportação](#migracao-exportacao)). *(Alterado em 2026-12-08: antes previa preenchimento manual.)*

---

## Governança dos Tetos (Desconto Máximo vs. Margem de Negociação) <a name="governanca"></a>

### Regra definida
> Desconto Máximo % e Margem de Negociação % são tetos independentes porque
> pertencem a camadas de decisão diferentes.

- **Desconto Máximo %:** teto do `desconto_canal` — decisão comercial estável, definida uma única vez no cadastro do cliente.
- **Margem de Negociação %:** teto do Desconto Comercial — decisão operacional e pontual, aplicada item a item pelo vendedor dentro do pedido (ver [Desconto Comercial](../pedidos/descontos-spec.md#comercial)).
- **Justificativa:** separar os dois evita que uma negociação pontual dentro de um pedido corroa permanentemente o desconto padrão do cliente — cada teto tem seu próprio nível de aprovação/governança.
- **Impacto em Legados:** não se aplica — regra já vigente no código atual; esta seção apenas documenta uma decisão pré-existente.

---

## Validação dos Percentuais <a name="validacao"></a>

### Regra definida
> Desconto Máximo %, Margem de Negociação % e Bônus (Pedido Bonificado) % são
> limitados a 0–100% no servidor.

- **Faixa:** `0` a `100` — valores fora da faixa são rejeitados no servidor.
- **Estado atual:** o servidor hoje (`admin/cadastros/canal-venda.php:8`) apenas faz cast para `float`, sem validar faixa mínima/máxima.
- **Impacto em Legados:** registros existentes fora da faixa 0–100% (se houver) precisam ser corrigidos manualmente; a validação passa a valer apenas para novos salvamentos (criação/edição), não reprocessa retroativamente.

---

## Bônus de Exportação (Pedido Bonificado) <a name="bonus-exportacao"></a>

### Regra definida
> O bônus de exportação passa a ser controlado por um campo percentual no
> cadastro do canal (`bonus_pedido_bonificado`), não mais pela detecção do
> texto "export" no nome do canal.

- **Campo:** Bônus (Pedido Bonificado) % — numérico, 0–100%, default `0`.
- **Concessão automática:** qualquer canal com esse campo `> 0` concede ao cliente vinculado um bônus selecionável de **X% do valor da venda** (`X` = valor do campo) ao finalizar uma **venda nova na área do cliente** — substitui a constante fixa `BONUS_EXPORTACAO_PCT = 5.0`.
- **Substituição da regra antiga:** a função `canalEhExportacao()` (`config.php:1041`), que hoje detecta o canal de exportação pelo nome conter "export", deixa de ser usada; a checagem passa a ser `canal_venda.bonus_pedido_bonificado > 0`.
- **Escopo mantido:** aplica-se apenas a vendas novas do cliente no portal (não em edição, não em bonificação/MA).
- **Base e moeda:** o bônus é X% da **soma dos itens da venda** (valor já com descontos, antes de Pix e crédito), **na moeda do cliente**, sem conversão para R$. O limite e os preços da lista ficam na mesma moeda.
- **Lista de produtos:** todos os produtos **ativos** com preço **ativo** na moeda do cliente (`colPrecoMoeda()`), com o nome no idioma do cliente. A escolha usa a mesma tela da bonificação selecionável de campanha (`cliente/bonificacao-selecionavel.php`).
- **Produto sem preço na moeda do cliente** *(decidido e implementado em 2026-12-11)*:
  - **USD/EUR:** o produto sem preço em dólar/euro **fica fora da lista**. Não se usa o preço Network nem o de varejo no lugar, porque eles estão em R$ e seriam lidos como US$/€.
  - **BRL:** preço padrão, senão o Network, senão o de varejo (todos em R$, sem erro de moeda).
  - Produto sem nenhum preço fica fora em qualquer moeda.
  - **Impacto em Legados:** antes, USD/EUR também caíam no Network; em 2026-12-11, 73 dos 321 produtos ativos não tinham preço em dólar e saíram da lista do cliente USD. Pedidos bonificados já gravados não mudam.
- **Gravação:** ao confirmar, `criarPedidoBonificado()` grava o pedido bonificado (status `comercial`) com o mesmo preço mostrado na escolha e `cotacao = NULL`.
- **Estado atual (a mudar):** o campo `bonus_pedido_bonificado` ainda não existe; o bônus é dado pelo nome com "export" e pelo percentual fixo `BONUS_EXPORTACAO_PCT = 5.0`.
- **Impacto em Legados:** ver [Migração do canal Exportação](#migracao-exportacao). Canais sem "export" no nome ficam com `0%` (comportamento inalterado — nunca concederam bônus).

---

## Condição de Pagamento Fixa <a name="condicao-pagamento"></a>

### Regra definida
> O canal pode impor uma forma de pagamento a todos os pedidos de venda dos seus clientes;
> vazio, o cliente escolhe. *(Decidido em 2026-12-08, ver `../09-portal-cliente-spec.md#pagamento`.)*

- **Valores:** (vazio) = o cliente escolhe · `A Vista` · `Pix` · `Boleto 30 Dias` · `Boleto 30/60 Dias` · `Boleto 30/60/90 Dias` — mesma lista do modal de pagamento do portal, para um canal com qualquer condição comercial fixa, não só "A Vista".
- **Independente do bônus e do nome:** a condição não depende de `bonus_pedido_bonificado` nem do nome do canal — mudar um não muda o outro.
- **Portal do cliente:** com condição fixa, o resumo do pedido vai direto para "Finalizar Pedido" (sem o modal de pagamento) e o servidor grava `forma_pagamento` = condição do canal, ignorando o que vier do formulário.
- **Novo pedido do admin:** o pedido lançado pelo admin para cliente desse canal também grava a condição fixa; canal sem condição fixa segue sem forma de pagamento, como hoje.
- **Pix fixo:** recebe o desconto Pix de **5%**, como o Pix escolhido pelo cliente. Cliente com moeda **USD/EUR** em canal com Pix fixo **volta a escolher entre os boletos** — Pix e crédito valem só em BRL (`../09-portal-cliente-spec.md#pagamento`).
- **Bonificação:** pedidos de bonificação (MA, campanha, exportação) não têm forma de pagamento — a condição fixa não se aplica.
- **Estado atual (a mudar):** o campo não existe; o portal grava `A Vista` fixo quando o canal tem "export" no nome (`canalEhExportacao()`), e o admin não grava forma de pagamento.
- **Impacto em Legados:** ver [Migração do canal Exportação](#migracao-exportacao). Pedidos já gravados mantêm a `forma_pagamento` que têm.

---

## Tipo do Canal (Network ou Network / Accademia) <a name="accademia"></a>

### Regra definida
> O Tipo diz se os pedidos dos clientes do canal são divididos entre a Network e a Accademia.
> Só o tipo `Network / Accademia` tem cálculo de Accademia, na margem e na lista do Financeiro.
> *(Decidido em 2026-12-11; substitui o campo "Sem Cálculo de Accademia" decidido em 2026-12-08, que nunca foi implementado.)*

- **Campo:** `canal_venda.network_tipo`, valores `Network` ou `Network / Accademia`, default `Network`. Já existe no cadastro (`admin/cadastros/canal-venda.php`).
- **Na margem:** o tipo decide a base do imposto da empresa principal e se há bloco das demais empresas (ver `../pedidos/margem-fiscal-spec.md#principal`).
- **Na lista de pedidos** (`admin/pedidos.php`, visão do Financeiro): a coluna "Accademia" (valor do pedido − NF) mostra o valor só para pedidos de canal `Network / Accademia`; nos demais canais mostra "—", como na bonificação.
- **Implementado em 2026-12-11:** antes, a coluna mostrava o valor para todo canal, menos o que tinha "export" no nome (`canalEhExportacao()`).
- **Em 2026-12-11:** `Network / Accademia` = Distribuidor e Distribuidor 2; `Network` = Varejo, Exportação e ATACADISTA.
- **Impacto em Legados:** nenhuma migração — o canal Exportação já é do tipo `Network`. Varejo e ATACADISTA deixam de mostrar a coluna Accademia.

---

## Migração do canal Exportação <a name="migracao-exportacao"></a>

### Regra definida
> Na entrega dos campos novos, os canais com "export" no nome recebem automaticamente os valores
> que reproduzem o comportamento atual; depois disso o nome do canal deixa de ter efeito e
> `canalEhExportacao()` é removida. *(Decidido em 2026-12-08.)*

- **Canais com "export" no nome** (em 2026-12-08: só `Exportação`, id 3, 1 cliente em USD): Bônus % = `5`, Condição de Pagamento Fixa = `A Vista`.
- **Demais canais** (`Distribuidor`, `Varejo`, `ATACADISTA`, `Distribuidor 2`): Bônus % = `0`, Condição vazia — nada muda para eles.
- **Automática:** a migração roda junto com a criação dos campos — evita um intervalo em que o canal Exportação perderia o "A Vista" e o bônus. A coluna Accademia não precisa de migração: passa a ler o Tipo, e Exportação já é `Network`.
- **Remoção de `canalEhExportacao()`:** só depois que os usos restantes (bônus e condição de pagamento) passarem a ler os campos; a coluna Accademia já lê o Tipo.

---

## Exclusão (Soft Delete) <a name="excluir"></a>

### Regra definida
> A exclusão de um canal é um soft delete (`status = inativo`), com aviso de
> confirmação sempre exibido, independente de haver clientes vinculados.

- **Comportamento:** em vez de `DELETE FROM canal_venda` (`admin/cadastros/canal-venda.php:16-18`), a ação marca o registro como `status = 'inativo'`, seguindo o mesmo padrão de `status` usado em `clientes`, `usuarios`, `produtos` e `fornecedores` — preserva o vínculo histórico dos clientes/pedidos já associados a esse canal.
- **Aviso:** toda ação de exclusão exibe uma confirmação/aviso ao usuário antes de efetivar, **sempre** — não apenas quando há clientes vinculados.
- **Listagem:** canais com `status = 'inativo'` deixam de aparecer na listagem/selects padrão do cadastro; comportamento de exibição segue o mesmo padrão já usado no filtro de Status de `clientes` (ver [Clientes — Filtros e Listagem](clientes-spec.md#listagem)).
- **Impacto em Legados:** requer migration adicionando a coluna `status` (enum `ativo`/`inativo`, default `ativo`) em `canal_venda` — hoje a tabela só suporta hard delete e não tem essa coluna. Clientes/pedidos que já referenciam um `canal_venda_id` cujo canal foi soft-deletado continuam funcionando normalmente, pois o registro não é mais fisicamente removido.

---

## Unicidade do Nome do Canal <a name="unicidade"></a>

### Regra definida
> O nome do Canal é único entre os canais ativos (comparação case-insensitive).

- **Validação:** o servidor rejeita criação/edição com nome de canal já existente entre os canais com `status = 'ativo'`.
- **Impacto em Legados:** se já existirem canais duplicados na base atual, precisam ser resolvidos manualmente (renomear ou consolidar) antes de aplicar a constraint `UNIQUE`.

---

## Critérios de Aceite

- [ ] Dado um canal com clientes vinculados, quando o usuário exclui o canal, então o registro recebe `status = 'inativo'` (não é removido fisicamente) e uma mensagem de aviso é exibida antes da confirmação.
- [ ] Dado um canal sem nenhum cliente vinculado, quando o usuário exclui o canal, então o mesmo aviso de confirmação é exibido antes do soft delete — a regra vale sempre, não só quando há vínculo.
- [ ] Dado o campo Desconto Máximo % preenchido com `-5` ou `150`, quando o usuário salva o canal, então o sistema rejeita o valor por estar fora da faixa 0–100%.
- [ ] Dado um canal já cadastrado com nome "Varejo", quando o usuário tenta criar outro canal chamado "varejo" (qualquer caixa), então o sistema rejeita por nome duplicado.
- [ ] Dado um canal com Bônus (Pedido Bonificado) % = `5`, quando um cliente vinculado a esse canal finaliza uma venda nova no portal, então o sistema oferece o bônus selecionável de 5% do valor da venda.
- [ ] Dado um canal com Bônus (Pedido Bonificado) % = `0` (default) e nome contendo "export", quando um cliente vinculado a esse canal finaliza uma venda nova, então **nenhum** bônus é oferecido — o nome do canal deixa de ter efeito.
- [ ] Dado um canal com Condição de Pagamento Fixa = `Boleto 30 Dias`, quando um cliente desse canal finaliza uma venda no portal, então não vê o modal de pagamento e o pedido grava `forma_pagamento = 'Boleto 30 Dias'`.
- [ ] Dado um canal com Condição de Pagamento Fixa vazia e nome contendo "export", quando o cliente chega ao resumo, então vê o modal de pagamento.
- [ ] Dado um canal com Condição de Pagamento Fixa = `A Vista`, quando o admin lança um novo pedido para cliente desse canal, então o pedido grava `forma_pagamento = 'A Vista'`.
- [ ] Dado um canal com Condição de Pagamento Fixa = `Pix` e um cliente em BRL, quando a venda de R$ 1.000,00 é gravada, então `desconto_pagamento = 50,00`.
- [ ] Dado um canal com Condição de Pagamento Fixa = `Pix` e um cliente em USD, quando o cliente chega ao resumo, então vê o modal só com as opções de boleto.
- [ ] Dado um canal do tipo `Network` (ex.: Varejo), quando o Financeiro abre a lista de pedidos, então a coluna Accademia dos pedidos desse canal mostra "—".
- [ ] Dado um canal do tipo `Network / Accademia`, quando o Financeiro abre a lista de pedidos, então a coluna Accademia mostra Valor − NF.
- [ ] Dado um cliente em USD de um canal com bônus e um produto ativo sem preço em dólar, quando a tela de escolha do bônus abre, então esse produto não aparece na lista.
- [ ] Dado um cliente em BRL de um canal com bônus e um produto sem preço padrão mas com preço Network, quando a tela de escolha abre, então o produto aparece com o preço Network.
- [ ] Dada a migração dos campos novos, quando executada, então o canal `Exportação` fica com Bônus 5% e Condição `A Vista`, e os demais canais com 0% e vazio.

---

## Dependências e Impactos Cruzados

- `canalEhExportacao()` (`config.php`) tem **dois usos** hoje: bônus de exportação e `A Vista` fixo em `cliente/novo-pedido.php`. A coluna Accademia de `admin/pedidos.php` já lê o Tipo (`network_tipo`) desde 2026-12-11. Cada uso restante passa a ler o seu campo (`bonus_pedido_bonificado`, Condição de Pagamento Fixa); a função só é removida depois deles.
- **Portal do Cliente** (`../09-portal-cliente-spec.md#pagamento`): a Condição de Pagamento Fixa substitui o `A Vista` por nome; a regra "Pix e crédito só em BRL" decidida lá limita o Pix fixo.
- **Novo pedido do admin** (`admin/novo-pedido.php`, `../pedidos/pedido-admin-spec.md#novo`): passa a gravar a Condição de Pagamento Fixa do canal do cliente.
- Soft delete em `canal_venda` (campo `status`) afeta a resolução de nome/teto em `clientes-spec.md#descontos`, já que "Desconto do Canal depende do cadastro de Canal de Venda" — clientes vinculados a um canal inativo continuam resolvendo normalmente.
- Alterar o Desconto Máximo % de um canal já existente afeta a validação de `desconto_canal` documentada em `clientes-spec.md#descontos`.
- Migração de dados automática: canais com "export" no nome recebem Bônus 5% e Condição `A Vista` (ver [Migração do canal Exportação](#migracao-exportacao)).

---

## Índice de Decisões já tomadas

- **Campos e unicidade:** Canal com nome único (case-insensitive); Faixa de Faturamento livre; três percentuais (Desconto Máximo, Margem de Negociação, Bônus) numéricos 0–100%, default `0` — *Alvo/Usuário* → [Ir para Regra](#campos)
- **Governança dos tetos:** Desconto Máximo % = decisão comercial estável (cadastro do cliente); Margem de Negociação % = decisão operacional pontual (item do pedido) — *Alvo/Usuário* → [Ir para Regra](#governanca)
- **Validação:** todos os percentuais limitados a 0–100% no servidor — *Alvo/Usuário* → [Ir para Regra](#validacao)
- **Bônus de Exportação:** substituído o match por nome "export" pelo campo percentual `bonus_pedido_bonificado`; canal concede bônus automaticamente quando `> 0` — *Alvo/Usuário* → [Ir para Regra](#bonus-exportacao)
- **Condição de Pagamento Fixa:** select (vazio ou qualquer forma do modal); grava a forma no portal e no admin; Pix fixo com 5% e só para BRL — *Alvo/Usuário, 2026-12-08* → [Ir para Regra](#condicao-pagamento)
- **Tipo do canal decide o cálculo de Accademia** (margem e coluna da lista); substitui o campo "Sem Cálculo de Accademia" — *Aprovado por: usuário, 2026-12-11* → [Ir para Regra](#accademia)
- **Bônus de Exportação: em USD/EUR, produto sem preço na moeda fica fora da lista; em BRL, preço padrão → Network → varejo** — *Aprovado por: usuário, 2026-12-11* → [Ir para Regra](#bonus-exportacao)
- **Bônus de Exportação: base = soma da venda na moeda do cliente; lista = produtos ativos; gravação com o preço mostrado e `cotacao = NULL`** — *Dev+Contexto (código em produção, 2026-12-11; vindo do antigo `11-multimoeda-e-i18n.md`)* → [Ir para Regra](#bonus-exportacao)
- **Migração do canal Exportação:** automática (Bônus 5%, `A Vista`); `canalEhExportacao()` removida depois dos usos restantes — *Alvo/Usuário, 2026-12-08* → [Ir para Regra](#migracao-exportacao)
- **Exclusão:** soft delete (`status = inativo`), com aviso sempre exibido antes de confirmar — *Alvo/Usuário* → [Ir para Regra](#excluir)
- **Unicidade:** nome do canal único, case-insensitive, entre canais ativos — *Alvo/Usuário* → [Ir para Regra](#unicidade)

---

## Pendências para decidir

Nenhuma pendência aberta — as decisões da v2 (2026-12-08) ainda **não estão implementadas** (ver "Estado atual (a mudar)" em cada seção).

---

## Changelog

| Versão | Data | O que mudou |
|---|---|---|
| 1 | 2026-07-28 | Criação inicial — spec do cadastro de Canal de Venda, derivado do código atual (`admin/cadastros/canal-venda.php`, `config.php`) e do resumo `canal-venda.md`. Decisões novas: soft delete com aviso sempre exibido, validação 0–100% dos três percentuais, nome único, e substituição da detecção de canal de exportação por nome pelo campo percentual `bonus_pedido_bonificado`. |
| 2 | 2026-12-08 | Decisões vindas da revisão do Portal do Cliente (`../09-portal-cliente-spec.md`): novos campos **Condição de Pagamento Fixa** (vazio ou qualquer forma do modal; vale no portal e no novo pedido do admin; Pix fixo com 5% e só para BRL) e **Sem Cálculo de Accademia** (substitui o uso do nome "export" na coluna Accademia de `admin/pedidos.php`). A migração do canal Exportação passa a ser **automática** (Bônus 5%, `A Vista`, Accademia `Sim`), e não mais manual. Registrados os três usos de `canalEhExportacao()` e o estado atual de cada regra. Nada implementado ainda. |
| 3 | 2026-12-11 | Decisão da revisão da Margem (`../pedidos/margem-fiscal-spec.md#lista`): o campo **Sem Cálculo de Accademia** sai da spec; o **Tipo** do canal (`network_tipo`: `Network` ou `Network / Accademia`, que já existia e não estava documentado) passa a decidir a coluna Accademia da lista, como já decide a margem. A migração do canal Exportação deixa de mexer na regra de Accademia. **Implementado** em `admin/pedidos.php` no mesmo dia. |
| 4 | 2026-12-11 | Conferência do antigo `11-multimoeda-e-i18n.md` (removido): a seção do Bônus de Exportação recebe base, moeda, lista de produtos e gravação, como estão em produção. Decisões com o usuário: em USD/EUR, produto sem preço na moeda fica fora da lista do bônus; em BRL segue preço padrão → Network → varejo. **Implementado** em `bonusExportacaoSelecionavel()` no mesmo dia. |
