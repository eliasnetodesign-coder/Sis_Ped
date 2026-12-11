# Bônus de Desempenho — Especificação

> Documento de especificação funcional. Define **como deve se comportar**,
> não como foi implementado. Atualizar sempre que uma decisão for tomada.
> Relacionado: `metas-spec.md` (a Meta aparece na tela, só como referência), `clientes-spec.md`
> (`bonus_desempenho`, o % do bônus), `concessao-creditos-spec.md` (o crédito gerado), `../09-portal-cliente-spec.md#credito`,
> `cotacao-cambio-spec.md` (conversão do faturamento para BRL), `../12-banco-de-dados.md`.
> **Escopo:** a tela `admin/cadastros/bonus-desempenho.php` — apuração **trimestral** do Bônus de Desempenho
> (BD) por cliente, aprovação em duas etapas (Comercial → Financeiro) e geração do crédito na área do cliente.
> O cadastro do percentual do cliente está em `clientes-spec.md#descontos`; o uso do crédito no pedido, em
> `../09-portal-cliente-spec.md#credito`.
> **Origem:** esta spec foi escrita a partir do código em produção (2026-12-09) e **substitui** o antigo
> `bonus-desempenho.md`, que descrevia "Cancelar", "atingimento %" e a gravação de "Valor %BD, Valor BD e
> Méd. Atrasos" — nada disso existe no código (ver [Workflow](#workflow)).

**Versão:** 1 · **Última atualização:** 2026-12-09 · **Status:** 🟡 Em definição

---

## Acesso <a name="acesso"></a>

### Regra definida
> A tela é aberta por usuários do Comercial e do Financeiro; cada etapa da
> aprovação só aparece para o perfil dono dela.

- **Quem entra:** `comercial`, `supervisor`, `financeiro` e `tecnologia da informacao`; qualquer outro perfil recebe "Acesso restrito." e volta ao dashboard.
- **Etapa 1 — Comercial:** `comercial`, `supervisor` e `tecnologia da informacao`.
- **Etapa 2 — Financeiro:** `financeiro` e `tecnologia da informacao`.
- **`tecnologia da informacao`** pode agir nas duas etapas — acesso total.
- **Supervisor só vê e age sobre os próprios clientes** *(decidido em 2026-12-09; implementado)*: para o perfil `supervisor`, a lista traz só clientes cujo supervisor (`clientes.supervisor`) é o nome do usuário, como no Cadastro de Clientes (`clientes-spec.md#listagem`); `comercial` e `tecnologia da informacao` veem todos. A regra também vale no servidor: uma ação de supervisor sobre cliente de outro supervisor é recusada com "Você não tem permissão para esta ação nesta etapa.". *(Motivo: o supervisor responde só pela própria carteira.)* O vínculo é pelo **nome** em texto — ver `clientes-spec.md#supervisor` (pendência do vínculo por ID).
- **Validação no servidor:** a ação é recusada ("Você não tem permissão para esta ação nesta etapa.") se o perfil não é dono da etapa ou se o Comercial ainda não aprovou — esconder o botão não é a única barreira.
- **Impacto em Legados:** não aplicável.

---

## Período e Elegibilidade <a name="periodo"></a>

### Regra definida
> A tela mostra um trimestre por vez e lista só clientes ativos com
> Bônus Desempenho maior que zero no cadastro.

- **Trimestre / Ano:** filtros (1º a 4º TRI; ano inteiro). Padrão = trimestre e ano correntes do servidor. Trimestre fora de 1–4 é forçado ao limite mais próximo.
- **Meses do trimestre:** 1º = jan–mar, 2º = abr–jun, 3º = jul–set, 4º = out–dez.
- **Navegação:** "Trimestre Anterior" sempre; "Próximo" só enquanto o período mostrado for anterior ao vigente (**não** dá para navegar a trimestres futuros); "Trimestre Vigente" quando se está em outro.
- **Elegível:** `clientes.status = 'ativo'` **e** `clientes.bonus_desempenho > 0`. **Além disso**, em qualquer trimestre aparece o cliente que **tem decisão registrada** (qualquer linha em `bonus_desempenho_logs` daquele trimestre/ano), mesmo que hoje esteja inativo ou com BD `0` *(decidido em 2026-12-09; implementado)* — assim o histórico mostra tudo o que foi decidido. Nesses casos a coluna %BD mostra o % **atual** do cliente (pode ser 0,00%) e o valor exibido é o congelado, se houve aprovação do Comercial. Cliente inativo/zerado sem nenhuma decisão naquele trimestre não aparece. Ordenação por Razão Social.
- **Cards-resumo:** Período, Clientes (quantidade de linhas), Total Faturado e Total Bônus do trimestre.
- **Linha de totais:** soma de cada mês, Total Faturado, Meta e Valor BD.
- **Sem linha:** exibe "Nenhum cliente elegível para este período."
- **Impacto em Legados:** a elegibilidade é avaliada **hoje** — um cliente que perdeu o BD no cadastro some também dos trimestres passados nesta tela, embora o crédito já gerado continue existindo.

---

## Apuração: Faturamento, Valor BD e Atrasos <a name="apuracao"></a>

### Regra definida
> O Valor BD é o faturamento faturado do trimestre, em BRL, vezes o % de
> Bônus Desempenho do cliente.

- **Faturamento:** soma de `valor_total` dos pedidos com `status = 'faturado'` cuja **data de faturamento** (`pedidos.data_faturamento`) cai no mês/ano — **não** a data do pedido. Pedido feito em setembro e faturado em outubro conta no 4º TRI. Mostrado mês a mês e no Total Faturado. *(Decidido em 2026-12-09; implementado.)*
- **Data de faturamento:** gravada como o dia (`CURDATE()`) em que o pedido passa a `faturado` na tela do pedido (único ponto do sistema que fatura). Pedidos faturados **antes** dessa mudança receberam, na migração automática, a data do log de "faturado" quando existe (8 pedidos) e, para os demais, a **data do pedido** — então o histórico não muda. Um pedido que volte de `faturado` e seja faturado de novo ganha a nova data. Sem `data_faturamento`, a apuração cai para `data_pedido`.
- **Conversão para BRL:** pedido em USD/EUR é multiplicado pela `cotacao` gravada no pedido; sem cotação entra 1:1 (regra de `cotacao-cambio-spec.md#somatorios`).
- **%BD:** `clientes.bonus_desempenho` (0 a 4%, ver `clientes-spec.md#descontos`).
- **Valor BD (coluna):** `Total Faturado × %BD ÷ 100`. Enquanto o Comercial **não aprovou**, é **calculado ao vivo** a cada abertura da tela. Depois da aprovação do Comercial passa a mostrar o **valor congelado** naquele momento (selo de floco com a dica "Valor congelado na aprovação do Comercial", e, se o faturamento atual daria outro valor, "o faturamento atual daria R$ X"). Logs de aprovação antigos, sem valor gravado, seguem ao vivo.
- **Meta:** `metas.meta_cliente` do cliente para o trimestre/ano, "—" quando não há. É **apenas informativa**: não entra no cálculo nem bloqueia a aprovação (decisão registrada em `metas-spec.md#uso-bonus`). Não existe coluna de "atingimento %".
- **Méd. Atrasos** *(decidido em 2026-12-09; implementado)*: média, em dias (1 casa), de `data_pagamento − data_vencimento` das contas a receber do cliente **já pagas com atraso** cujo **vencimento cai no trimestre mostrado** (antes considerava todo o histórico). Contas do trimestre ainda não pagas não entram. "—" quando não há atraso. Cor do selo: cinza até 10 dias, amarelo de 10 a 30, vermelho acima de 30. É só informação para quem aprova.
- **Desconto:** exibe o `desconto_cliente` do cadastro (informativo).
- **Impacto em Legados:** nenhum.

---

## Workflow de Aprovação <a name="workflow"></a>

### Regra definida
> Cada cliente/trimestre/ano passa por duas etapas em ordem — Comercial e,
> só depois de aprovado pelo Comercial, Financeiro; cada decisão fica no log.

- **Ações:** `aprovado` ou `reprovado` por etapa (não existe "Cancelar"). O botão de uma ação some quando ela já é o último estado da etapa.
- **Motivo obrigatório para reprovar** *(decidido em 2026-12-09; implementado)*: o clique em reprovar abre um diálogo pedindo o motivo (texto de até **255 caracteres**); sem motivo a ação não é enviada, e o servidor recusa com "Informe o motivo da reprovação." mesmo por POST direto. O motivo vai em `bonus_desempenho_logs.motivo` e aparece em vermelho ("Motivo: …") sob a decisão de cada etapa. Aprovar não pede motivo. *(Motivo da regra: quem reprova deixa o porquê para o Financeiro/Comercial e para o cliente que perguntar.)* Reprovações antigas ficam sem motivo.
- **Ordem:** a etapa Financeiro só abre quando o **último** log do Comercial para o cliente/trimestre/ano é `aprovado`. Comercial `reprovado` mostra "Reprovado no Comercial"; sem decisão, "Aguardando Comercial".
- **Pode mudar de ideia:** cada clique grava um novo log; vale o **último** de cada etapa. Não há bloqueio por já ter aprovado, nem motivo/observação obrigatória.
- **Log (`bonus_desempenho_logs`):** `cliente_id`, `trimestre`, `ano`, `acao`, `etapa`, `usuario_nome` (nome de quem agiu), `valor_bd` (só na aprovação do Comercial), `motivo` (só na reprovação) e `created_at`. Nunca é editado ou apagado — o histórico completo permanece; a tela mostra o último de cada etapa com nome e data/hora (`dd/mm/aaaa hh:mm`).
- **Só depois do fim do trimestre** *(decidido em 2026-12-09; implementado)*: **aprovar** (Comercial ou Financeiro) só é liberado a partir do dia seguinte ao último dia do trimestre (31/03, 30/06, 30/09, 31/12) — o crédito nunca nasce de faturamento parcial. Antes disso o botão de aprovar não aparece e um POST direto é recusado com "O trimestre ainda não terminou: a aprovação só é liberada após o último dia do período.". **Reprovar** continua possível a qualquer momento. *(Motivo: o valor do BD depende do faturamento fechado do trimestre.)*
- **Sem prazo final:** não há limite de tempo para decidir depois do fim do trimestre.
- **Impacto em Legados:** nenhum. Em 2026-12-09 havia 9 logs: Comercial 3 aprovados; Financeiro 4 aprovados e 2 reprovados.

---

## Crédito Gerado <a name="credito"></a>

### Regra definida
> A aprovação do Financeiro gera, ou atualiza, um crédito do cliente no valor
> do BD, visível na área do cliente; a reprovação do Financeiro o oculta.

- **Gatilho:** só a ação do **Financeiro** (e, pela regra acima, só depois do fim do trimestre). A aprovação do Comercial não gera crédito.
- **Descrição do crédito:** `BD {n}ºTRI {ano}` (ex.: `BD 1ºTRI 2026`) — é a chave para localizar o crédito do trimestre.
- **Valor congelado** *(decidido em 2026-12-09; implementado)*: ao **aprovar**, o Comercial grava no log o Valor BD do momento (`bonus_desempenho_logs.valor_bd`, `bdCalcValor()`: faturamento do trimestre × %BD, 2 casas). Se o Comercial reprovar e aprovar de novo, o valor é recalculado e congelado outra vez.
- **Aprovar (Financeiro):** o crédito recebe **exatamente o valor congelado pelo Comercial**; só se o log do Comercial for antigo e não tiver valor, é recalculado no ato. Sem crédito do trimestre → cria em `creditos` (valor, data de hoje, `usuario_id` = quem aprovou, observação interna "Gerado automaticamente pelo Bônus de Desempenho.") e grava `creditos_logs` com `aprovado`. Com crédito já existente → atualiza o valor para `MAIOR(novo valor, valor já utilizado)` e a data para hoje (**nunca fica abaixo do que o cliente já usou**) e grava outro log `aprovado`.
- **Reprovar:** se já existe o crédito do trimestre, grava `creditos_logs` com `reprovado`, o que o **oculta** da área do cliente; o registro e o valor permanecem. Sem crédito prévio, nada além do log do bônus.
- **Comercial desfaz ou refaz depois do Financeiro** *(decidido em 2026-12-09; implementado)*: se o Comercial **reprova** e já existe crédito ativo do trimestre, o crédito é **ocultado** (log `reprovado` em `creditos_logs`: o cliente deixa de ver e de usar; o registro e o valor permanecem no banco e na Concessão de Créditos), como na reprovação do Financeiro — evita crédito utilizável com a linha mostrando "Reprovado no Comercial". Se o Comercial **reaprova** e o último log do Financeiro continua `aprovado`, o crédito é **reativado** (log `aprovado`); se o Financeiro estiver reprovado ou sem decisão, nada é reativado. Regra resultante: o crédito só fica visível com **Comercial e Financeiro aprovados**.
- **Visibilidade para o cliente:** definida pelo último `creditos_logs` do crédito (ver `concessao-creditos-spec.md`).
- **Valor do crédito × coluna Valor BD:** depois da aprovação do Comercial os dois são o mesmo valor congelado; pedido faturado depois não muda nenhum deles (a dica do selo mostra a diferença). Para refrescar o valor, o Comercial reprova e aprova de novo.
- **Impacto em Legados:** nenhum.

---

## Critérios de Aceite

- [ ] Dado um cliente ativo com `bonus_desempenho = 0` e sem decisão no trimestre, quando a tela abre, então ele não aparece.
- [ ] Dado um cliente que teve aprovação no 1º TRI e depois ficou com BD `0` (ou inativo), quando a tela do 1º TRI abre, então ele aparece com o valor congelado e o histórico das decisões; no trimestre atual, sem decisão, não aparece.
- [ ] Dado um cliente com `bonus_desempenho = 2,5` e R$ 100.000 faturados no trimestre, quando a tela abre, então Valor BD = R$ 2.500,00.
- [ ] Dado um pedido com `data_pedido = 2026-09-28` faturado em `2026-10-02`, quando se apura o 3º e o 4º TRI de 2026, então ele entra no **4º TRI** e não no 3º.
- [ ] Dado um pedido `faturado` antes de 2026-12-09 sem log de faturamento, quando a migração roda, então `data_faturamento = data_pedido` e o trimestre apurado não muda.
- [ ] Dado um cliente com uma conta vencida em fevereiro e paga com 20 dias de atraso e outra vencida em maio paga com 4 dias, quando se vê o 1º TRI, então Méd. Atrasos = 20,0 dias; no 2º TRI = 4,0 dias; um trimestre sem conta paga com atraso mostra "—".
- [ ] Dado um pedido USD de US$ 1.000 com `cotacao = 5,00` e status `faturado`, quando o trimestre é apurado, então entra com R$ 5.000,00; um pedido `financeiro` (não faturado) não entra.
- [ ] Dado o trimestre vigente, quando se olha a navegação, então não existe "Próximo".
- [ ] Dado o trimestre vigente (ou futuro), quando o Comercial ou o Financeiro tenta **aprovar** (inclusive por POST direto), então a ação é recusada com a mensagem de trimestre não terminado e nenhum log é gravado; **reprovar** é aceito.
- [ ] Dado o 3º TRI de 2026 em 2026-10-01, quando o Comercial aprova, então a ação é aceita (30/09 já passou).
- [ ] Dado o clique em reprovar, quando o motivo fica vazio, então nada é enviado; um POST direto sem motivo é recusado com "Informe o motivo da reprovação." e nenhum log é gravado.
- [ ] Dada uma reprovação com motivo "Cliente em renegociação", quando a tela abre, então a coluna da etapa mostra "Motivo: Cliente em renegociação" com nome e data/hora.
- [ ] Dado um crédito `BD 1ºTRI 2026` ativo (Comercial e Financeiro aprovados), quando o Comercial reprova, então o crédito deixa de aparecer ao cliente (último `creditos_logs` = `reprovado`) e o registro permanece.
- [ ] Dado o crédito oculto pela reprovação do Comercial e o Financeiro ainda `aprovado`, quando o Comercial reaprova, então o crédito volta a aparecer; com o Financeiro `reprovado`, permanece oculto.
- [ ] Dado um cliente sem decisão do Comercial, quando o usuário `financeiro` abre a tela, então a coluna 2 mostra "Aguardando Comercial" e uma ação de Financeiro enviada por POST direto é recusada com "Você não tem permissão para esta ação nesta etapa.".
- [ ] Dado o Comercial que aprovou com Valor BD de R$ 2.500,00 e um pedido faturado depois que elevaria o cálculo para R$ 3.000,00, quando o Financeiro aprova, então o crédito `BD 1ºTRI 2026` é de R$ 2.500,00 e a linha mostra "Crédito gerado".
- [ ] Dada a aprovação do Comercial, quando a tela abre, então a coluna Valor BD mostra o valor congelado com o selo de floco; sem aprovação, mostra o cálculo ao vivo.
- [ ] Dado o Comercial que reprova e aprova de novo após novos faturamentos, quando aprova, então o Valor BD congelado é o recalculado nesse momento.
- [ ] Dado um crédito `BD 1ºTRI 2026` de R$ 1.000 com R$ 800 já utilizados, quando o Financeiro reaprova e o novo cálculo dá R$ 500, então o crédito fica em R$ 800.
- [ ] Dado um crédito já gerado, quando o Financeiro reprova, então o crédito deixa de aparecer ao cliente e os dados do crédito permanecem no banco.
- [ ] Dado Comercial `reprovado`, quando a tela abre, então a coluna Financeiro mostra "Reprovado no Comercial" e não oferece ação.
- [ ] Dado um cliente cuja Meta não foi cadastrada, quando a tela abre, então a coluna Meta mostra "—" e a aprovação segue normalmente.
- [ ] Dado o supervisor "A" e um cliente do supervisor "B", quando "A" abre a tela, então o cliente não aparece, e um POST de aprovação de "A" para esse cliente é recusado.
- [ ] Dado o usuário `comercial`, quando abre a tela, então vê os clientes de todos os supervisores.
- [ ] Dado um usuário com perfil `cliente` (fora da lista), quando abre a tela, então recebe "Acesso restrito." e é levado ao dashboard.

---

## Dependências e Impactos Cruzados

- **Clientes** (`clientes-spec.md`): `bonus_desempenho` (0–4%) define quem aparece e o %BD; inativar o cliente ou zerar o % tira o cliente da tela, exceto nos trimestres em que ele já tem decisão registrada.
- **Metas** (`metas-spec.md`): fornece a coluna Meta; só informativa.
- **Crédito do cliente** (`concessao-creditos-spec.md`, `../09-portal-cliente-spec.md#credito`): a aprovação do Financeiro cria/atualiza `creditos` e `creditos_logs`; o crédito é usado no checkout do portal.
- **Pedidos e Cotação** (`cotacao-cambio-spec.md`): o faturamento depende de `pedidos.status = 'faturado'`, `data_faturamento`, `moeda` e `cotacao`. Os relatórios de faturamento (`../07-relatorios.md`) ainda agrupam pelo `data_pedido` — ver [Pendências](#pendencias); o Bônus de Material de Apoio já usa `data_faturamento`, como o BD.
- **Contas a receber** (`../financeiro/financeiro-spec.md#receber`): fonte da Méd. Atrasos (vencimento no trimestre).
- **Bônus de Material de Apoio** (`bonus-material-apoio-spec.md`): módulo irmão, mensal, com o mesmo padrão de valor congelado (aprovação em etapa única).
- **Banco de Dados** (`../12-banco-de-dados.md`): `bonus_desempenho_logs`, `creditos`, `creditos_logs`.

---

## Índice de Decisões já tomadas

- **Acesso:** Comercial e Financeiro, cada um na sua etapa; TI nas duas; validação no servidor — *Dev+Contexto (código em produção, 2026-12-09)* → [Ir para Regra](#acesso)
- **Supervisor só vê e age sobre os próprios clientes** — *Aprovado por: usuário, 2026-12-09* → [Ir para Regra](#acesso)
- **Período:** um trimestre por vez, padrão o vigente; sem navegação a futuro; elegível = ativo com BD > 0 — *Dev+Contexto* → [Ir para Regra](#periodo)
- **Apuração:** faturado em BRL, × %BD; ao vivo até o Comercial aprovar; Meta só informativa — *Dev+Contexto; Meta informativa: decisão do usuário em `metas-spec.md`* → [Ir para Regra](#apuracao)
- **Méd. Atrasos limitada ao trimestre** (vencimento no período; só informativa) — *Aprovado por: usuário, 2026-12-09* → [Ir para Regra](#apuracao)
- **Faturamento pela data de faturamento** (e não pela data do pedido) — *Aprovado por: usuário, 2026-12-09* → [Ir para Regra](#apuracao)
- **Workflow:** Comercial → Financeiro, aprovar/reprovar com log imutável, vale o último — *Dev+Contexto* → [Ir para Regra](#workflow)
- **Aprovar só após o fim do trimestre** (reprovar sempre livre) — *Aprovado por: usuário, 2026-12-09* → [Ir para Regra](#workflow)
- **Trimestres passados listam quem tem decisão registrada**, mesmo sem BD hoje — *Aprovado por: usuário, 2026-12-09* → [Ir para Regra](#periodo)
- **Bônus MA usa a mesma data-base do BD** (`COALESCE(data_faturamento, data_pedido)`) — *Aprovado por: usuário, 2026-12-09* → [Ir para Apuração](#apuracao)
- **Comercial desfaz depois do Financeiro:** a reprovação do Comercial oculta o crédito; reaprovar reativa se o Financeiro segue aprovado — *Aprovado por: usuário, 2026-12-09* → [Ir para Regra](#credito)
- **Motivo obrigatório ao reprovar** (até 255 caracteres, gravado no log) — *Aprovado por: usuário, 2026-12-09* → [Ir para Regra](#workflow)
- **Crédito:** só o Financeiro gera; nunca abaixo do utilizado; reprovar (Financeiro) oculta — *Dev+Contexto* → [Ir para Regra](#credito)
- **Valor BD congelado na aprovação do Comercial** (o Financeiro libera exatamente esse valor) — *Aprovado por: usuário, 2026-12-09* → [Ir para Regra](#credito)

---

## Pendências para decidir <a name="pendencias"></a>

- [x] **Comercial desfaz depois do Financeiro:** decidido em 2026-12-09 — oculta o crédito (ver [Crédito Gerado](#credito)).
- [x] **Trimestre em andamento:** decidido em 2026-12-09 — aprovar só após o fim do trimestre (ver [Workflow](#workflow)).
- [x] **Valor ao vivo × crédito congelado:** decidido em 2026-12-09 — congela na aprovação do Comercial (ver [Crédito Gerado](#credito)).
- [x] **Data do faturamento:** decidido em 2026-12-09 — usa a data de faturamento (ver [Apuração](#apuracao)).
- [x] **Bônus MA:** decidido em 2026-12-09 — passa a apurar o faturamento por `COALESCE(data_faturamento, data_pedido)`, como o BD (implementado em `admin/cadastros/bonus-ma.php` e nos cálculos de saldo do cliente: `cliente/dashboard.php`, `layout/header.php` e `cliente/novo-pedido.php`).
- [ ] **Relatórios gerenciais** (A&M, vendas etc.) ainda agrupam o faturado pela data do pedido; cada um decide a sua data-base quando a spec do relatório for escrita (etapa "Financeiro e A&M" / "Relatórios").
- [x] **Supervisor:** decidido em 2026-12-09 — só os clientes dele (ver [Acesso](#acesso)).
- [x] **Méd. Atrasos:** decidido em 2026-12-09 — limitada ao trimestre, só informativa (ver [Apuração](#apuracao)).
- [x] **Motivo da reprovação:** decidido em 2026-12-09 — obrigatório (ver [Workflow](#workflow)).
- [x] **Cliente que perde o BD:** decidido em 2026-12-09 — trimestres passados listam quem tem decisão registrada (ver Elegíveis).

---

## Changelog

| Versão | Data | O que mudou |
|---|---|---|
| 1 | 2026-12-09 | Criação inicial — spec derivada do código em produção (`admin/cadastros/bonus-desempenho.php`, tabelas `bonus_desempenho_logs`, `creditos`, `creditos_logs`), em substituição a `bonus-desempenho.md`. Decisões do usuário (todas implementadas): reprovação do Comercial oculta o crédito; aprovação só após o fim do trimestre; Valor BD congelado na aprovação do Comercial; faturamento apurado pela data de faturamento (nova coluna `pedidos.data_faturamento`); supervisor restrito aos próprios clientes; Méd. Atrasos limitada ao trimestre; motivo obrigatório ao reprovar; trimestres passados listam quem tem decisão registrada; Bônus MA passa a usar a mesma data de faturamento. A tela foi renderizada em teste; o fluxo de gravação não foi exercitado de ponta a ponta. 1 pendência aberta (data-base dos relatórios gerenciais). |
