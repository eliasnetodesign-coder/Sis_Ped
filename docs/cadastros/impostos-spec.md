# Impostos (Empresas do Grupo) — Especificação

> Documento de especificação funcional. Define **como deve se comportar**,
> não como foi implementado. Atualizar sempre que uma decisão for tomada.
> Relacionado: `ncm-spec.md`, `tabela-precos-spec.md`, `canal-venda-spec.md`, `../pedidos/margem-fiscal-spec.md` (waterfall de margem).
> **Escopo:** a tela `admin/cadastros/impostos.php` — cadastro das **empresas do grupo** com seus percentuais próprios de
> IRPJ, CSLL e ISS — e **como o cálculo de margem do pedido usa esse cadastro** (`calcularMargemItens()` em `config.php`).
> As fórmulas completas do waterfall de margem estão em `../pedidos/margem-fiscal-spec.md`; aqui ficam as regras que dependem deste cadastro.
> **Origem:** esta spec foi escrita a partir do código em produção (2026-12-10) e **substitui** o antigo `impostos.md`,
> que não dizia que a empresa "Network" era identificada pelo **nome** nem que alterar este cadastro mudava a margem de pedidos já feitos
> (ambos corrigidos pelas decisões abaixo).

**Versão:** 1 · **Última atualização:** 2026-12-10 · **Status:** 🟢 Aprovado

---

## Acesso <a name="acesso"></a>

### Regra definida
> Só `comercial` e `tecnologia da informacao` **alteram**; `supervisor` e `financeiro` **consultam** (somente leitura). *(decidido e implementado em 2026-12-10)*

- **Quem altera:** `comercial` e `tecnologia da informacao` — criar, editar, inativar e reativar empresas e alíquotas. O servidor recusa a gravação de qualquer outro perfil (mensagem "Somente o Comercial e a TI alteram este cadastro.").
- **Quem só consulta:** `supervisor` e `financeiro` entram na tela em **modo somente leitura**: veem a lista (e o histórico, se houver), sem botões de criar, editar, inativar nem reativar. *(Motivo: mudar uma alíquota altera a margem de todos os pedidos do grupo, não só da carteira do supervisor; o financeiro precisa enxergar os percentuais que compõem a margem.)*
- **Outros perfis:** recebem "Acesso restrito ao módulo Comercial." e voltam ao dashboard. Menu: Cadastros Comerciais → Impostos (passa a aparecer também para o `financeiro`).
- **Impacto em Legados:** não aplicável.

---

## Cadastro das Empresas <a name="cadastro"></a>

### Regra definida
> Cada empresa do grupo tem **Nome**, **CNPJ** e os percentuais de **IRPJ**, **CSLL** e **ISS** (padrão 0).

- **Nome:** obrigatório, até 120 caracteres, **único** (sem diferenciar maiúsculas/minúsculas e ignorando espaços nas pontas).
- **CNPJ:** obrigatório, **14 dígitos válidos** (dígitos verificadores conferidos) e **único**; aceita com ou sem máscara e é gravado só com dígitos (ex.: `03424849000504`).
- **IRPJ, CSLL e ISS (%):** números com 2 casas (`DECIMAL(5,2)`), padrão 0 (em branco vale 0), **entre 0 e 100**.
- **Validação no servidor** *(decidido e implementado em 2026-12-10)*: o servidor confere todas as regras acima e, se alguma falhar, **não grava nada** e mostra mensagem clara dizendo qual campo está errado. *(Motivo: um percentual errado distorce a margem de todos os pedidos.)*
- **Quantidade:** quantas empresas forem necessárias. Hoje existem 2: **Network** (IRPJ 2,14 · CSLL 1,15 · ISS 0) e **Accademia** (IRPJ 7,89 · CSLL 2,88 · ISS 5,00).
- **Listagem:** ordenada por nome, com os três percentuais em selos; sem empresas: "Nenhuma empresa cadastrada.".
- **Impacto em Legados:** não aplicável.

---

## Como o Cálculo de Margem Usa o Cadastro <a name="uso"></a>

### Regra definida
> A margem do pedido lê **as alíquotas atuais** deste cadastro; a empresa **Network** é a que tiver "net" no nome e as demais formam os blocos seguintes.

- **Identificação da "Network" por marca explícita** *(decidido e implementado em 2026-12-10)*: o cadastro tem o campo **"Empresa principal (Network)"** (selo "Principal (Network)" na lista), marcado em **exatamente uma** empresa; a margem usa essa marca, não o nome. Na migração, a empresa que se chamava Network foi a marcada (nada mudou no cálculo). Criar a primeira empresa, ou uma quando não há principal, já a marca como principal; marcar outra empresa troca a principal (e isso vai ao histórico). O servidor garante uma só marcada, e **recusa excluir ou desmarcar a principal** (para trocar, marca-se outra). *(Motivo: renomear ou excluir a empresa não pode mudar, sem aviso, quem recebe os impostos do NCM nem a margem de todos os pedidos.)*
- **Impostos da Network:** ICMS (por NCM e UF do cliente), IPI/PIS/COFINS do NCM e os IRPJ/CSLL/ISS da própria empresa, sobre o **Preço Network** (canal Network/Accademia) ou sobre o resultado após crédito sem IPI (canal só Network). Detalhe em `../pedidos/margem-fiscal-spec.md#principal`.
- **Demais empresas** (ex.: Accademia): só entram quando o **canal de venda do cliente é do tipo "Network / Accademia"**; cada uma vira um bloco em sequência, com PIS/COFINS específicos do NCM (`ncm.pis_accademia`/`cofins_accademia`) e os próprios IRPJ/CSLL/ISS, sobre uma base que nunca fica negativa. Com canal só "Network", esses blocos não existem.
- **Alíquotas congeladas ao faturar** *(decidido e implementado em 2026-12-10)*: quando o pedido é **faturado**, as alíquotas das empresas (nome, IRPJ, CSLL, ISS e qual é a principal) usadas no cálculo ficam **gravadas no pedido**; a margem de pedido faturado passa a usar essa cópia e **não muda mais** quando o cadastro é alterado. Pedidos **ainda não faturados** continuam usando as alíquotas atuais (ao vivo). *(Motivo: a margem de um pedido já faturado não deve mudar por uma alteração de tributação posterior.)* **Pedidos já faturados** *(decidido e implementado em 2026-12-10)*: na migração (feita em 2026-12-10), cada pedido já faturado recebeu uma **cópia das alíquotas de hoje**, de modo que a margem dele fica igual à de hoje e não muda mais com alterações futuras do cadastro.
- **Efeito de inativar:** a empresa inativa some dos blocos de impostos dos pedidos **não faturados** (a margem sobe); os faturados não mudam.
- **Pedidos faturados no A&M** (relatório `margem-am-faturados`) *(decidido em 2026-12-10)*: não existem no SisPed e **não têm cópia gravada**; a margem deles usa sempre as alíquotas atuais (ao vivo). É um relatório gerencial sob demanda, sem pedido a congelar.
- **Onde fica a cópia:** coluna `pedidos.aliquotas_json` (todas as linhas do lote recebem a mesma cópia), gravada em `congelarAliquotasPedido()` no momento do faturamento (`admin/pedido.php`).
- **Impacto em Legados:** não aplicável.

---

## Exclusão <a name="exclusao"></a>

### Regra definida
> "Excluir" passa a **inativar** a empresa: ela deixa de entrar nos cálculos futuros, mas continua no cadastro e pode ser reativada. *(decidido e implementado em 2026-12-10)*

- **Inativar:** pede confirmação e muda a empresa para `inativo`; ela some da listagem padrão e dos blocos de impostos da margem dos pedidos **não faturados**. Pedidos **faturados** não mudam, pois usam a cópia das alíquotas gravada ao faturar.
- **Travas:** o servidor **recusa**, com aviso, inativar a **empresa principal (Network)** (para trocar, marca-se outra antes) e a **última empresa ativa**.
- **Ver inativos / Reativar:** botão "Ver inativos" lista as inativas (com selo "Inativo") e permite **Reativar**; a empresa reativada volta aos cálculos. Mesmo padrão de NCM, Clientes e Usuários. As regras de nome/CNPJ únicos valem também contra as inativas.
- **Impacto em Legados:** não aplicável.

---

## Histórico de Alterações <a name="historico"></a>

### Regra definida
> Toda alteração do cadastro fica registrada, com botão **Histórico** na tela. *(decidido e implementado em 2026-12-10)*

- **O que registra:** criação, edição, inativação, reativação e troca da empresa principal (Network). Cada linha guarda **quem** fez (nome do usuário gravado no momento), **quando**, a **ação** e, nas edições, os valores **antes e depois** de nome, CNPJ, IRPJ, CSLL e ISS (só o que mudou).
- **Consulta:** botão "Histórico" na tela mostra as **últimas 100** alterações, visível para todos os perfis que entram (inclusive `supervisor` e `financeiro`). O histórico não é apagado.
- **Mesmo padrão** de Grupo de Empresas e Usuários. *(Motivo: a margem dos pedidos não faturados depende destes percentuais; é preciso saber quem os mudou e quando.)*
- **Impacto em Legados:** não aplicável.

---

## Critérios de Aceite <a name="criterios"></a>

- [ ] Dado um perfil fora de `comercial`, `supervisor`, `financeiro` e `tecnologia da informacao`, quando acessa a tela, então recebe "Acesso restrito ao módulo Comercial.".
- [ ] Dado um `supervisor` ou `financeiro`, quando abre a tela, então vê a lista sem botões de criar, editar, inativar ou reativar; e, se enviar uma gravação direta (POST), o servidor recusa e nada muda.
- [ ] Dado um `comercial` ou TI, quando cria, edita, inativa ou reativa uma empresa, então a operação é gravada.
- [ ] Dada a edição de uma alíquota (ex.: IRPJ de 2,14 para 3,00), quando se abre o Histórico, então aparece uma linha com o usuário, a data/hora, a ação e "IRPJ: 2,14 → 3,00".
- [ ] Dado um `supervisor` ou `financeiro`, quando abre o Histórico, então vê as últimas 100 alterações.
- [ ] Dado o cadastro de uma empresa com nome, CNPJ e percentuais, quando salvo, então aparece na lista (ordem alfabética) com os três percentuais; percentuais em branco valem 0.
- [ ] Dado um cadastro (ou edição) com nome vazio, nome já usado por outra empresa, CNPJ inválido ou já usado, ou percentual abaixo de 0 ou acima de 100, quando enviado, então nada é gravado e aparece mensagem indicando o campo.
- [ ] Dado o pedido de um cliente de canal "Network / Accademia" com as empresas Network e Accademia cadastradas, quando se abre a margem do item, então aparecem o bloco da Network e o da Accademia, cada um com seus IRPJ, CSLL e ISS.
- [ ] Dado o pedido de um cliente de canal só "Network", quando se abre a margem, então só existe o bloco da Network.
- [ ] Dada uma alteração de percentual (ex.: IRPJ da Network de 2,14 para 3,00), quando se abre a margem de um pedido **não faturado**, então o cálculo usa o novo percentual; a de um pedido **faturado** não muda.
- [ ] Dado um pedido que passa a faturado, quando o faturamento é gravado, então as alíquotas daquele momento ficam guardadas no pedido (todas as linhas do lote).
- [ ] Dada a troca da empresa principal (Network) para outra empresa, quando se abre a margem de um pedido não faturado, então o bloco "Network" (com ICMS/IPI/PIS/COFINS do NCM) é o da nova principal.
- [ ] Dada uma empresa inativada, quando se abre a margem de um pedido não faturado, então o bloco dela não aparece; a de um pedido faturado continua igual.
- [ ] Dada a empresa principal (Network) ou a última empresa ativa, quando se tenta inativar, então o servidor recusa com aviso e nada muda.
- [ ] Dado um pedido faturado no A&M, quando se abre o relatório de margem, então ele usa as alíquotas atuais do cadastro.
- [ ] Dada uma empresa inativa, quando se clica em Reativar, então ela volta à lista padrão e aos cálculos.

---

## Dependências e Impactos Cruzados

- **Pedidos** (`../pedidos/margem-fiscal-spec.md`): o botão Margem e o detalhamento fiscal do pedido leem este cadastro; relatórios de margem (A&M) usam a mesma função de cálculo.
- **NCM** (`ncm-spec.md`): fornece ICMS, IPI e PIS/COFINS (inclusive `pis_accademia`/`cofins_accademia`) que se somam aos percentuais da empresa.
- **Tabela de Preços** (`tabela-precos-spec.md`): `preco_network` é a base do bloco da Network no canal Network/Accademia.
- **Canal de Venda** (`canal-venda-spec.md`): o tipo do canal ("Network" ou "Network / Accademia") decide se há blocos das demais empresas.
- **Banco de Dados** (`../12-banco-de-dados.md`): tabela `impostos_empresas` (id, nome, cnpj, irpj, csll, iss, status, principal, created_at); `impostos_logs` (histórico); `pedidos.aliquotas_json` (cópia das alíquotas gravada ao faturar).

---

## Índice de Decisões já tomadas

- **Altera: `comercial` e `tecnologia da informacao`; consulta (somente leitura): `supervisor` e `financeiro`** — *Aprovado por: usuário, 2026-12-10 (implementado)* → [Ir para Regra](#acesso)
- **Empresa = nome, CNPJ e IRPJ/CSLL/ISS (padrão 0), em quantidade livre** — *Dev+Contexto (código em produção, 2026-12-10)* → [Ir para Regra](#cadastro)
- **A Network é identificada por uma marca explícita no cadastro, não pelo nome** — *Aprovado por: usuário, 2026-12-10 (implementado)* → [Ir para Regra](#uso)
- **Ao faturar, as alíquotas usadas ficam gravadas no pedido (margem do faturado não muda mais)** — *Aprovado por: usuário, 2026-12-10 (implementado)* → [Ir para Regra](#uso)
- **Pedidos já faturados recebem na migração uma cópia das alíquotas de hoje** — *Aprovado por: usuário, 2026-12-10 (implementado)* → [Ir para Regra](#uso)
- **"Excluir" vira inativação, com trava na Network e na última empresa ativa** — *Aprovado por: usuário, 2026-12-10 (implementado)* → [Ir para Regra](#exclusao)
- **Histórico das alterações do cadastro (quem, quando, antes/depois), com botão na tela** — *Aprovado por: usuário, 2026-12-10 (implementado)* → [Ir para Regra](#historico)
- **Relatório de margem dos faturados do A&M usa as alíquotas atuais (ao vivo)** — *Aprovado por: usuário, 2026-12-10* → [Ir para Regra](#uso)
- **Pedido ainda não faturado usa as alíquotas atuais (ao vivo)** — *Dev+Contexto (código em produção, 2026-12-10)* → [Ir para Regra](#uso)
- **Servidor valida tudo: nome obrigatório e único, CNPJ de 14 dígitos válido e único, percentuais de 0 a 100** — *Aprovado por: usuário, 2026-12-10 (implementado)* → [Ir para Regra](#cadastro)
- **Demais empresas só entram no canal "Network / Accademia"** — *Dev+Contexto (código em produção, 2026-12-10)* → [Ir para Regra](#uso)

---

## Pendências para decidir <a name="pendencias"></a>

- [x] **Identificação da Network:** decidido e implementado em 2026-12-10 — marca explícita "Empresa principal (Network)".
- [x] **Alíquotas mudando margens antigas:** decidido e implementado em 2026-12-10 — alíquotas congeladas ao faturar.
- [x] **Pedidos já faturados:** decidido e implementado em 2026-12-10 — receberam na migração as alíquotas de hoje.
- [x] **Validação no servidor:** decidido em 2026-12-10 — validar tudo (nome obrigatório e único, CNPJ válido e único, percentuais 0–100); implementado.
- [x] **Exclusão:** decidido em 2026-12-10 — inativação com "Ver inativos"/"Reativar", bloqueando a Network e a última empresa ativa; implementado.
- [x] **Quem altera:** decidido em 2026-12-10 — só `comercial` e TI alteram; `supervisor` e `financeiro` consultam; implementado.
- [x] **Histórico:** decidido em 2026-12-10 — registrar com botão Histórico (últimas 100); implementado.
- [x] **Margem dos pedidos faturados no A&M:** decidido em 2026-12-10 — manter ao vivo (alíquotas atuais).

---

## Changelog

| Versão | Data | O que mudou |
|---|---|---|
| 1 | 2026-12-10 | Criação inicial — spec derivada do código em produção (`admin/cadastros/impostos.php`, `config.php` — `calcularMargemItens()` e migração de `impostos_empresas`), em substituição a `impostos.md`. decisões do usuário (todas implementadas e testadas em 2026-12-10): Network identificada por marca explícita; alíquotas congeladas ao faturar, com cópia das alíquotas de hoje nos já faturados; validação completa no servidor. exclusão passa a inativação com travas; só comercial e TI alteram (supervisor e financeiro consultam). histórico de alterações com botão Histórico. margem dos faturados do A&M mantida ao vivo. Nenhuma pendência aberta. |

---

Voltar ao [índice de Cadastros](../04-cadastros-comerciais.md).
