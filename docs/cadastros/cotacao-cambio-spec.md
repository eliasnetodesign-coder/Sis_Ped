# Cotação de Câmbio (AwesomeAPI) — Especificação

> Documento de especificação funcional. Define **como deve se comportar**,
> não como foi implementado. Atualizar sempre que uma decisão for tomada.
> Relacionado: `tabela-precos-spec.md` (Câmbio de Segurança, seção que
> **permanece** naquele documento), `../pedidos/i18n-spec.md`,
> `../13-integracoes.md`, `../pedidos/pedido-admin-spec.md`.
> **Escopo:** consulta, cache e uso da cotação comercial diária USD/EUR em
> BRL (AwesomeAPI) — `buscarCotacaoAPI()`, `cotacaoDia()` e
> `cotacaoExibicaoPedido()`. **Não cobre** o Câmbio de Segurança
> (`dolar_seguranca`/`euro_seguranca`, colunas `preco_dolar`/`preco_euro`
> de `tabela_precos`), que é uma regra independente documentada em
> `tabela-precos-spec.md#cambio`.

**Versão:** 2 · **Última atualização:** 2026-12-08 · **Status:** 🟡 Em definição

---

## Fonte e Consulta à API <a name="fonte"></a>

### Regra definida
> `buscarCotacaoAPI()` consulta USD-BRL e EUR-BRL na AwesomeAPI via cURL,
> com fallback e timeout curtos; falha parcial é tratada como falha total.

- **Endpoint:** `GET https://economia.awesomeapi.com.br/json/last/USD-BRL,EUR-BRL` — usa o campo `bid` (cotação comercial de compra) de `USDBRL` e `EURBRL`.
- **Transporte:** cURL quando disponível (`CURLOPT_RETURNTRANSFER=true`, `CURLOPT_TIMEOUT=10` segundos, `CURLOPT_SSL_VERIFYPEER=false`); se `curl_init` não existir, cai para `file_get_contents($url)` com `@` (silencia warning).
- **Falha de transporte:** se a resposta bruta vier `false`/vazia, ou o JSON não decodificar, `buscarCotacaoAPI()` retorna `null`.
- **Falha parcial = falha total:** se `USDBRL.bid` **ou** `EURBRL.bid` vier vazio, a função retorna `null` para os dois — não há atualização parcial (só dólar ou só euro).
- **Retorno em sucesso:** `['usd' => float, 'eur' => float, 'data' => create_date da API ou null]`.
- **Impacto em Legados:** não aplicável — sem histórico de chamadas anteriores.

---

## Cache Diário <a name="cache"></a>

### Regra definida
> A cotação é cacheada em `configuracoes` e reaproveitada durante o mesmo
> dia; no máximo 1 chamada externa à API por dia pela via automática.

- **Chaves em `configuracoes`:** `cotacao_usd`, `cotacao_eur` (últimos valores válidos), `cotacao_data` (data `Y-m-d` do cache) e `cotacao_atualizado` (timestamp/`create_date` retornado pela API).
- **`cotacaoDia($moeda)`:** usa cache estático em memória (1x por request); se `cotacao_data` do cache já for **hoje**, reaproveita `cotacao_usd`/`cotacao_eur` sem chamar a API. Só chama `buscarCotacaoAPI()` quando a data salva não é hoje **ou** os valores em cache são `≤ 0`.
- **Moeda BRL ou desconhecida:** `cotacaoDia()` retorna `null` imediatamente, sem tocar no cache nem chamar a API.
- **Impacto em Legados:** não aplicável — cache substituído a cada consulta bem-sucedida.

---

## Atualização Manual <a name="manual"></a>

### Regra definida
> O botão "Buscar cotação" da tela de Tabela de Preços força uma nova
> consulta à API, ignorando a data do cache.

- **Endpoint:** `GET tabela-precos.php?cotacao=1` (AJAX, header `X-Requested-With: XMLHttpRequest`), chama `buscarCotacaoAPI()` diretamente — **não** passa por `cotacaoDia()`, então ignora o cache do dia.
- **Sucesso:** grava `cotacao_usd`, `cotacao_eur`, `cotacao_data` (hoje) e `cotacao_atualizado` (`create_date` da API, ou timestamp atual se ausente); retorna JSON `{ok:true, usd, eur, data}`.
- **Feedback visual:** botão mostra spinner + "Buscando..." durante a chamada (desabilitado); em sucesso preenche os campos de cotação (4 casas decimais, vírgula) e exibe "Cotação comercial (compra) — atualizada em {data}. Fonte: AwesomeAPI."
- **Impacto em Legados:** não aplicável.

---

## Falha e Fallback <a name="falha"></a>

### Regra definida
> Qualquer falha da API preserva o último valor cacheado; nunca há erro
> fatal nem `null` propagado para o cálculo de pedidos quando existe cache
> anterior válido.

- **Botão manual:** em falha, endpoint retorna `{ok:false}`; front exibe `alert("Não foi possível buscar a cotação agora. Tente novamente em instantes.")`; o cache anterior em `configuracoes` permanece intacto (não é sobrescrito).
- **Via automática (`cotacaoDia`):** se a API falhar (retorno `null`) e os valores em cache também estiverem `≤ 0`, a função tenta reaproveitar o último `cotacao_usd`/`cotacao_eur` salvo em `configuracoes`, **mesmo que de um dia anterior**, antes de desistir.
- **Sem valor disponível:** se não houver cache anterior e a API falhar, `cotacaoDia()` retorna `null` para aquela moeda naquele request.
- **Impacto em Legados:** não aplicável.

---

## Uso na Criação de Pedidos <a name="uso-pedidos"></a>

### Regra definida
> `pedidos.cotacao` é congelado no momento da criação do pedido a partir
> de `cotacaoDia()`; pedidos de bonificação nunca gravam cotação.

- **Chamada:** `admin/novo-pedido.php` e `cliente/novo-pedido.php` chamam `cotacaoDia($cli['moeda'] ?? 'BRL')` na criação, exceto quando `tipoVenda === 'bonificacao'` — nesse caso `cotacaoPedido` é forçado a `null` sem chamar a função.
- **Congelamento:** o valor retornado é gravado em `pedidos.cotacao` no `INSERT`; alterações posteriores na cotação (automática ou manual) **não** afetam pedidos já criados.
- **BRL:** `cotacaoDia('BRL')` sempre retorna `null` (moeda não é USD/EUR); `pedidos.cotacao` fica `null`/vazio para pedidos em BRL.
- **Item adicionado a pedido existente** (`admin/pedido.php`): o novo item **copia** a `cotacao` do pedido original, sem consultar `cotacaoDia()` — o lote inteiro fica com a mesma taxa.
- **Pedido bonificado automático** (`criarPedidoBonificado()`: bônus de campanha, MA, exportação): grava `cotacao = null` — o valor já fica na moeda do cliente e bonificação não é convertida.
- **Importa Pedido do A&M** (`criarPedidoImportadoAEM()`): deve gravar `cotacaoDia($moeda)` quando a moeda do cliente for **USD ou EUR** (cliente de exportação), mesmo critério do novo pedido; em BRL fica `null`. *(Decidido em 2026-12-08.)*
- **Estado atual (a mudar):** a importação do A&M **não grava** `cotacao` em nenhum caso — pedido de cliente USD/EUR importado fica sem taxa e cai na regra de [Conversão em Somatórios](#somatorios).
- **Impacto em Legados:** pedidos criados em dias com falha total da API (sem cache anterior) e pedidos USD/EUR importados do A&M ficam com `cotacao` vazia — ver [Exibição](#exibicao), [Somatórios](#somatorios) e a [pendência de pedidos sem cotação](#pendencias).

---

## Exibição e Conversão em Telas <a name="exibicao"></a>

### Regra definida
> A exibição de valores convertidos usa a cotação gravada no pedido; só
> recorre à cotação atual como fallback visual quando o pedido não tem
> cotação própria.

- **`cotacaoExibicaoPedido($moeda, $cotacaoPedido)`:** se `$cotacaoPedido > 0`, retorna `['taxa' => $cotacaoPedido, 'fallback' => false]` (usa o valor congelado do pedido). Se `$cotacaoPedido` estiver vazio/zerado, cai para `cotacaoDia($moeda)` atual e marca `fallback => true`. Para moeda `BRL`, retorna `null` sempre.
- **Sem taxa disponível:** se nem o pedido nem `cotacaoDia()` tiverem valor (`fallback` também `≤ 0`), retorna `null` e a tela não exibe conversão.
- **Telas que consomem:** `admin/dashboard.php`, `admin/pedidos.php` (listagem), `admin/pedido.php` (detalhe — topo e rodapé), `admin/relatorios/status-pedidos.php` (linha de cada pedido).
- **Impacto em Legados:** pedidos antigos sem `cotacao` gravada (criados antes desta coluna existir, ou em dia de falha total da API) exibem a conversão com `fallback => true`, usando a cotação **atual** em vez da cotação do dia da venda — a tela pode sinalizar esse caso como aproximado.

---

## Conversão em Somatórios <a name="somatorios"></a>

### Regra definida
> Totais em BRL somam `valor_total × cotacao` dos pedidos em USD/EUR; pedido
> sem cotação gravada entra **1:1** (sem conversão), sem fallback para a
> cotação atual.

- **Fórmula:** `valor_total * (CASE WHEN moeda <> 'BRL' AND cotacao > 0 THEN cotacao ELSE 1 END)` — em SQL nos agregados; a mesma lógica em PHP no desconto Pix.
- **Onde se aplica:** relatórios de faturamento (`admin/relatorios/faturamento-*.php`) e totais de `status-pedidos.php`; Bônus de Desempenho (`admin/cadastros/bonus-desempenho.php`) e Bônus MA (`admin/cadastros/bonus-ma.php`); dashboard do cliente e faturamento do cliente em `cliente/novo-pedido.php` e no menu (`layout/header.php`); desconto Pix de 5% sobre o total do lote (`recalcularDescontoPix()` em `admin/pedido.php`).
- **Diferença em relação à exibição:** a tela de detalhe usa a cotação atual como fallback ([Exibição](#exibicao)); os somatórios não — o mesmo pedido sem cotação aparece convertido no detalhe e sem conversão nos totais.
- **Impacto em Legados:** pedidos USD/EUR sem `cotacao` inflam/reduzem os totais em BRL (US$ 1.000 contam como R$ 1.000). Ver [pendência](#pendencias).

---

## Distinção do Câmbio de Segurança <a name="distincao"></a>

### Regra definida
> Cotação do dia e Câmbio de Segurança são dois valores independentes que
> o operador pode manter propositalmente diferentes.

- **Cotação do dia** (este documento): converte `valor_total` de pedidos em USD/EUR para exibição/relatórios, no momento da venda.
- **Câmbio de segurança** (`dolar_seguranca`/`euro_seguranca`, calcula `preco_dolar`/`preco_euro` em `tabela_precos`): regra própria, **detalhada e mantida em** `tabela-precos-spec.md#cambio` — não duplicada aqui.
- **Por que separados:** o câmbio de segurança costuma ser mais conservador que a cotação real do dia, funcionando como margem de proteção nos preços praticados.
- **Impacto em Legados:** não aplicável — ver `tabela-precos-spec.md#cambio` para o histórico dessa regra.

---

## Cotação de Data Passada (PTAX) <a name="historica"></a>

### Regra definida
> Quando a conta precisa do câmbio de um dia que já passou, usa a PTAX de fechamento do Banco Central daquele dia, guardada depois da primeira consulta.

- **`cotacaoNaData($moeda, $data)`:** USD/EUR em R$, taxa de **compra** do boletim de **Fechamento** da PTAX (API Olinda do BCB, `CotacaoMoedaPeriodo`, sem chave). Fim de semana e feriado usam o último dia útil anterior. Data de hoje ou futura → `cotacaoDia()`. BRL → `null`.
- **Por que PTAX e não AwesomeAPI:** é a taxa oficial por data, sem limite de uso; a AwesomeAPI respondeu "cota excedida" (429) para este servidor em 2026-12-11.
- **Cache:** tabela `cotacao_historico (moeda, data, taxa)`; cada consulta busca os 10 dias até a data e grava todos os dias com fechamento (a PTAX de um dia passado não muda). Timeout de 10s.
- **Falha:** sem resposta do BCB, retorna `null` e não grava nada (tenta de novo na próxima requisição); quem chama cai no fallback da [Exibição](#exibicao) (cotação do dia).
- **Quem usa:** margem dos pedidos do A&M em moeda estrangeira (`calcularMargemPedidoAEM()`, `../pedidos/margem-fiscal-spec.md#aem`). Também serve para a correção proposta na [pendência](#pendencias) de pedidos sem cotação.
- **Impacto em Legados:** não aplicável (função nova, 2026-12-11).

---

## Critérios de Aceite

- [ ] Dado `USDBRL.bid` e `EURBRL.bid` presentes na resposta da API, quando `buscarCotacaoAPI()` é chamada, então retorna `usd`, `eur` e `data` preenchidos.
- [ ] Dado `EURBRL.bid` vazio na resposta da API (mesmo com `USDBRL.bid` presente), quando `buscarCotacaoAPI()` é chamada, então retorna `null` (falha total, nenhum valor parcial é usado).
- [ ] Dado `cotacao_data = hoje` em `configuracoes` com `cotacao_usd`/`cotacao_eur > 0`, quando `cotacaoDia('USD')` é chamada, então retorna o valor cacheado sem chamar a API.
- [ ] Dado `cotacao_data` diferente de hoje, quando `cotacaoDia('USD')` é chamada, então a API é consultada novamente e o cache é atualizado.
- [ ] Dado o botão "Buscar cotação" acionado, quando a API responde com sucesso, então `configuracoes.cotacao_data` é atualizada para hoje independente do valor anterior.
- [ ] Dado o botão "Buscar cotação" acionado, quando a API falha, então o JSON retorna `{ok:false}`, o front exibe alerta de erro e `configuracoes` não é alterada.
- [ ] Dado um pedido do tipo bonificação sendo criado, quando gravado, então `pedidos.cotacao` é `null`, independente do resultado de `cotacaoDia()`.
- [ ] Dado um cliente com moeda USD criando um pedido normal (não bonificação), quando o pedido é gravado, então `pedidos.cotacao` recebe o valor de `cotacaoDia('USD')` no momento da criação.
- [ ] Dado um pedido já criado com `cotacao` gravada, quando o câmbio do dia muda posteriormente, então a exibição desse pedido continua usando a `cotacao` congelada (`fallback => false`).
- [ ] Dado um pedido antigo sem `cotacao` gravada, quando exibido em `admin/pedido.php`, então `cotacaoExibicaoPedido()` usa a cotação atual como fallback (`fallback => true`).
- [ ] Dado nenhum cache anterior em `configuracoes` e falha total da API, quando `cotacaoDia('EUR')` é chamada, então retorna `null`.
- [ ] Dado um item adicionado em `admin/pedido.php` a um pedido em USD com `cotacao` gravada, quando o item é criado, então recebe a mesma `cotacao` do pedido original.
- [ ] Dado um pedido bonificado criado por `criarPedidoBonificado()`, quando gravado, então `pedidos.cotacao` é `null`.
- [ ] Dado um cliente com moeda EUR, quando um pedido é importado do A&M, então `pedidos.cotacao` recebe `cotacaoDia('EUR')` *(a implementar)*.
- [ ] Dado um pedido USD sem `cotacao`, quando somado em um relatório de faturamento, então entra com fator 1 (comportamento atual).

---

## Dependências e Impactos Cruzados

- **Tabela de Preços** (`tabela-precos-spec.md`): hospeda a UI do botão "Buscar cotação" (`admin/cadastros/tabela-precos.php?cotacao=1`); Câmbio de Segurança é regra separada e permanece naquele documento.
- **Pedidos** (`../pedidos/pedido-admin-spec.md`): `admin/novo-pedido.php` e `cliente/novo-pedido.php` chamam `cotacaoDia()` na criação; `pedidos.cotacao` é a coluna congelada consumida por este spec. Inclusão de item em `admin/pedido.php` copia a cotação do pedido; o desconto Pix usa a conversão de [Somatórios](#somatorios).
- **Importa Pedido A&M** (`campanhas-spec.md#avaliacao-am`, `criarPedidoImportadoAEM()`): passa a gravar a cotação para clientes USD/EUR.
- **Relatórios e bônus** (`../07-relatorios.md`, `bonus-desempenho-spec.md`, `bonus-material-apoio-spec.md`): consomem a conversão de [Somatórios](#somatorios).
- **Idioma e moeda** (`../pedidos/i18n-spec.md#moeda`): conversão de totais em BRL (`valor_total * cotacao`) usada em dashboards/relatórios depende de `pedidos.cotacao`, documentado aqui.
- **Configurações** (`configuracoes`): `cotacao_usd`, `cotacao_eur`, `cotacao_data`, `cotacao_atualizado` são chaves globais compartilhadas via `getConfig()`/`setConfig()` — as mesmas chaves usadas pelo Câmbio de Segurança são **distintas** (`dolar_seguranca`/`euro_seguranca`), sem sobreposição.
- **Integrações** (`../13-integracoes.md`): referência geral à AwesomeAPI e à PTAX do BCB como integrações externas do sistema.
- **Margem do A&M** (`../pedidos/margem-fiscal-spec.md#aem`): exportação usa a [cotação da data do pedido](#historica).

---

## Índice de Decisões já tomadas

- **Fonte e Consulta:** AwesomeAPI, `bid` comercial, timeout 10s, fallback `file_get_contents`, falha parcial = falha total — → [Ir para Regra](#fonte)
- **Cache Diário:** chaves em `configuracoes`, no máximo 1 chamada automática por dia, BRL sempre `null` — → [Ir para Regra](#cache)
- **Atualização Manual:** botão força nova consulta ignorando cache, feedback visual com spinner — → [Ir para Regra](#manual)
- **Falha e Fallback:** cache anterior preservado em qualquer falha, `cotacaoDia()` reaproveita último valor mesmo de dia anterior — → [Ir para Regra](#falha)
- **Uso em Pedidos:** `cotacaoDia()` na criação, congelado em `pedidos.cotacao`, bonificação sempre `null` — → [Ir para Regra](#uso-pedidos)
- **Uso em Pedidos (2026-12-08):** item adicionado copia a cotação do pedido; bonificado automático sem cotação; importação A&M grava cotação para cliente USD/EUR (a implementar) — → [Ir para Regra](#uso-pedidos)
- **Exibição e Conversão:** prioriza cotação congelada do pedido; fallback à cotação atual quando ausente, com flag `fallback` — → [Ir para Regra](#exibicao)
- **Conversão em Somatórios:** `valor_total × cotacao`, pedido sem cotação entra 1:1 — → [Ir para Regra](#somatorios)
- **Cotação de Data Passada (2026-12-11):** PTAX de fechamento do BCB (compra), último dia útil até a data, cache em `cotacao_historico` — → [Ir para Regra](#historica)
- **Distinção do Câmbio de Segurança:** valores independentes por design; câmbio de segurança documentado em `tabela-precos-spec.md#cambio` — → [Ir para Regra](#distincao)

---

## Pendências para decidir <a name="pendencias"></a>

- [ ] **Pedidos USD/EUR sem cotação gravada** — hoje o detalhe converte pela cotação atual e os somatórios contam 1:1. Como unificar?
  - **(a) Proposta (recomendada):** correção única que grava em cada pedido sem cotação a taxa **do dia do pedido** (AwesomeAPI tem histórico diário: `/json/daily/USD-BRL/?start_date=…&end_date=…`), somada à correção da importação A&M ([Uso em Pedidos](#uso-pedidos)). Sem pedidos sem cotação, as duas regras passam a dar o mesmo resultado e o fallback vira só proteção.
  - (b) Somatórios passam a usar o mesmo fallback da exibição (cotação atual) — mais simples, mas o valor de pedidos antigos muda a cada dia.
  - (c) Manter como está.

---

## Changelog

| Versão | Data | O que mudou |
|---|---|---|
| 1 | 2026-08-04 | Criação inicial — spec extraído da seção "Cotação do Dia" de `tabela-precos-spec.md` (v2), detalhado a partir do código de `config.php` (`buscarCotacaoAPI()`, `cotacaoDia()`, `cotacaoExibicaoPedido()`) e `admin/cadastros/tabela-precos.php`. Câmbio de Segurança permanece em `tabela-precos-spec.md#cambio`. |
| 2 | 2026-12-08 | Revisão conforme produção: documentados a cópia da cotação ao adicionar item (`admin/pedido.php`), o bonificado automático sem cotação, a importação do A&M (hoje sem cotação; decidido gravar para cliente USD/EUR) e a nova seção [Conversão em Somatórios](#somatorios) (1:1 sem cotação). Aberta a pendência de pedidos sem cotação, com proposta. Status → Em definição. |
| 3 | 2026-12-11 | Nova seção [Cotação de Data Passada (PTAX)](#historica): `cotacaoNaData()` com a PTAX do BCB e cache em `cotacao_historico`, usada pela margem dos pedidos do A&M em moeda estrangeira. **Implementado e testado.** |
