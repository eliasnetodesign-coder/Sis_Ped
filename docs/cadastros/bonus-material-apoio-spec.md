# Bônus de Material de Apoio (MA) — Especificação

> Documento de especificação funcional. Define **como deve se comportar**,
> não como foi implementado. Atualizar sempre que uma decisão for tomada.
> Relacionado: `bonus-desempenho-spec.md` (módulo irmão, trimestral), `clientes-spec.md`
> (`material_apoio`, o % do bônus), `cotacao-cambio-spec.md` (conversão do faturamento para BRL),
> `../09-portal-cliente-spec.md` (banner/popup e pedido de bonificação), `../12-banco-de-dados.md`.
> **Escopo:** a tela `admin/cadastros/bonus-ma.php` — apuração **mensal** do Bônus de Material de Apoio por
> cliente, aprovação pelo Comercial, e o **saldo** que o cliente usa no portal (banner, botão do menu e pedido de
> bonificação). O cadastro do percentual está em `clientes-spec.md#descontos`.
> **Origem:** esta spec foi escrita a partir do código em produção (2026-12-09) e **substitui** o antigo
> `bonus-material-apoio.md`, que descrevia "Cancelar", busca por cliente, mês padrão "anterior", semáforo 3/5/6 dias
> e a gravação de supervisor/canal/%MA/valor na aprovação — nada disso existe no código (ver seções abaixo).

**Versão:** 1 · **Última atualização:** 2026-12-09 · **Status:** 🟡 Em definição

---

## Acesso <a name="acesso"></a>

### Regra definida
> A tela é do Comercial; a aprovação é uma etapa única.

- **Quem entra:** `comercial`, `supervisor` e `tecnologia da informacao`; outros perfis recebem "Acesso restrito ao módulo Comercial." e voltam ao dashboard (`requireComercial()`).
- **Supervisor só vê e age sobre os próprios clientes** *(decidido em 2026-12-09; implementado)*: para o perfil `supervisor`, a lista traz só clientes cujo supervisor (`clientes.supervisor`, ou `vendedor` se vazio) é o nome do usuário, como no BD e no Cadastro de Clientes; `comercial` e `tecnologia da informacao` veem todos. A regra também vale no servidor: aprovar/reprovar cliente de outro supervisor é recusado com "Você não tem permissão para esta ação neste cliente." e nada é gravado. *(Motivo: o supervisor responde só pela própria carteira.)* O vínculo é pelo **nome** em texto — ver `clientes-spec.md#supervisor`.
- **Validação no servidor** *(decidido em 2026-12-09; implementado)*: toda aprovação/reprovação confere, nesta ordem, (1) **mês entre 1 e 12 e ano entre 2000 e 2100** — senão "Mês ou ano inválido."; (2) a regra do supervisor acima; (3) motivo na reprovação e trava de data na aprovação ([Workflow](#workflow)); (4) **elegibilidade do cliente naquele mês** — só se age sobre quem apareceria na tela (decisão já registrada no mês, ou ativo com `material_apoio > 0` e faturamento-base > 0); senão "Este cliente não é elegível ao Bônus MA neste mês." e nada é gravado. *(Motivo: esconder o botão não é a única barreira; um POST direto não pode aprovar o que a tela não mostra.)*
- **Não há etapa do Financeiro** (diferente do BD).
- **Impacto em Legados:** não aplicável.

---

## Período e Elegibilidade <a name="periodo"></a>

### Regra definida
> Cada mês de referência apura o faturamento do **mês anterior** a ele; o bônus aprovado em um mês é usado pelo
> cliente durante esse mês.

- **Mês de referência:** vem de `?mes=&ano=`; padrão = **mês atual** (o antigo doc dizia "anterior" — errado). O faturamento-base é o do mês imediatamente anterior (ex.: referência Dezembro/2026 → faturado de Novembro/2026). Os cards e a coluna mostram "Fat. base: Nov/2026".
- **Navegação:** botões "Mês Anterior" e "Próximo" (este só aparece para meses passados) e "Mês Atual (Padrão)" quando se está em outro mês.
- **Elegível:** `clientes.status = 'ativo'`, `clientes.material_apoio > 0` (inteiro de 0 a 5) **e faturamento do mês-base maior que zero**; cliente sem faturado no mês-base não aparece. **Além disso**, em qualquer mês aparece o cliente que **tem decisão registrada** (qualquer linha em `bonus_ma_logs` daquele mês/ano), mesmo que hoje esteja inativo, com MA `0` ou sem faturamento no mês-base *(decidido em 2026-12-09; implementado)* — assim o histórico mostra tudo o que foi decidido. Nesses casos a coluna %MA mostra o % **atual** do cliente (pode ser 0%) e o Valor MA é o congelado, se houve aprovação. Ordenação por Razão Social.
- **Sem busca/filtro** na tela (o antigo doc citava busca por nome/código — não existe).
- **Impacto em Legados:** não aplicável.

---

## Apuração: Faturamento e Valor MA <a name="apuracao"></a>

### Regra definida
> Valor MA = faturamento do mês-base × `%MA` do cliente ÷ 100, em BRL.

- **Faturamento:** soma de `pedidos.valor_total` com `status = 'faturado'` cuja data de faturamento — `COALESCE(data_faturamento, data_pedido)` — cai no mês-base. Pedidos em USD/EUR são convertidos pela `cotacao` do pedido (1:1 se não houver — ver `cotacao-cambio-spec.md#somatorios`). *(Data-base alinhada ao BD em 2026-12-09; implementada na tela admin, no dashboard, no menu e no novo pedido do cliente.)*
- **%MA:** `clientes.material_apoio`, inteiro 0–5.
- **Valor congelado na aprovação** *(decidido em 2026-12-09; implementado)*: ao **aprovar**, o sistema grava no log o Valor MA do momento (`bonus_ma_logs.valor_ma`). A partir daí, tanto a coluna Valor MA da tela quanto o **saldo do cliente** usam esse valor; pedido faturado, cancelado ou alterado depois não muda o valor aprovado. Logs aprovados **antes** dessa regra não têm valor gravado e continuam calculados ao vivo. Reprovar não grava valor. *(Motivo: o cliente usa o saldo com base no que foi aprovado; ele não pode variar sozinho.)*
- **Marca "Faturamento alterado"** *(decidido em 2026-12-09; implementado)*: quando o mês está aprovado com valor congelado e o valor calculado **hoje** difere do congelado (diferença ≥ R$ 0,01), a linha fica destacada em amarelo e o Valor MA mostra o selo "⚠ Faturamento alterado"; o texto do selo informa o valor aprovado, o valor de hoje e a diferença. O card "Total Bônus MA" mostra "N com faturamento alterado". O selo de floco (❄) indica valor congelado. O faturamento exibido na coluna "Faturado" é sempre o de hoje.
- **Méd. Atr.** *(limitada ao mês-base — decidido em 2026-12-09; implementado)*: média de dias de atraso das contas do cliente (`contas_receber` com `data_pagamento` > `data_vencimento`) cujo **vencimento cai no mês-base**; só informativa: "—" se 0; cinza até 10 dias, amarelo de 10 a 30, vermelho acima de 30 *(o antigo doc dizia 3/5/6 dias)*. Não bloqueia a aprovação. *(Motivo: a média reflete o comportamento do período que gerou o bônus, não atrasos antigos já superados; igual ao BD.)*
- **Totais:** o rodapé e os cards somam o faturamento de hoje e o Valor MA exibido (congelado quando houver).
- **Impacto em Legados:** meses já aprovados antes desta regra seguem ao vivo, sem marca.

---

## Workflow de Aprovação <a name="workflow"></a>

### Regra definida
> O Comercial aprova ou reprova cada cliente no mês; vale a última ação.

- **Ações:** `aprovado` ou `reprovado` (não existe "Cancelar"). O botão de uma ação some quando ela já é o último estado do cliente no mês.
- **Log (`bonus_ma_logs`):** `cliente_id`, `mes`, `ano`, `acao`, `usuario_nome`, `valor_utilizado` (saldo já usado pelo cliente), `valor_ma` (só na aprovação), `motivo` (só na reprovação) e `created_at`. A tela mostra Aprovado/Reprovado, o nome e a data/hora do último log.
- **Reprovar** oculta o bônus do cliente no portal (o último log não é `aprovado`).
- **Reaprovar herda o saldo já usado** *(decidido em 2026-12-09; implementado)*: a nova aprovação copia o `valor_utilizado` do último log `aprovado` do mesmo cliente/mês, e grava o Valor MA do momento. Assim o Comercial pode reprovar e aprovar de novo para **atualizar o valor congelado** (ver marca "Faturamento alterado") sem devolver ao cliente o que ele já gastou. Se o novo valor ficar abaixo do já usado, o saldo é 0 (nunca negativo). *(Motivo: mesmo princípio do crédito do BD, que nunca fica abaixo do utilizado.)*
- **O que a aprovação NÃO faz:** não grava supervisor, canal, desconto, %MA nem Méd. Atraso (o antigo doc dizia que gravava); a tela sempre mostra os dados atuais do cadastro.
- **Só aprova do 1º dia do mês de referência em diante** *(decidido em 2026-12-09; implementado)*: como o faturamento-base é o do mês anterior (já fechado), o mês de referência pode ser aprovado desde o seu primeiro dia; **mês futuro não**. Em mês futuro o botão de aprovar some e o servidor recusa com "Este mês ainda não começou: a aprovação só é liberada a partir do 1º dia do mês de referência." **Reprovar é sempre livre**. *(Motivo: mesma lógica da trava do BD — não aprovar antes de o período apurado estar fechado.)*
- **Motivo obrigatório para reprovar** *(decidido em 2026-12-09; implementado)*: o clique em reprovar abre um diálogo pedindo o motivo (até **255 caracteres**); sem motivo a ação não é enviada e o servidor recusa com "Informe o motivo da reprovação." mesmo por POST direto. O motivo vai em `bonus_ma_logs.motivo` e aparece em vermelho ("Motivo: …") na coluna Log. Aprovar não pede motivo; reprovações antigas ficam sem motivo. *(Motivo da regra: quem reprova deixa o porquê registrado para o Comercial e para o cliente que perguntar; igual ao BD.)*
- **Impacto em Legados:** não aplicável.

---

## Saldo e Uso pelo Cliente <a name="saldo"></a>

### Regra definida
> O cliente só enxerga o bônus do **mês atual** se o último log desse mês for `aprovado`; o saldo é o valor
> aprovado menos o que ele já usou em pedidos de bonificação.

- **Mês do cliente:** o log é do mês atual (`mes/ano` de hoje) e o faturamento-base é o do mês anterior.
- **Saldo** = `valor aprovado (congelado; ao vivo em logs antigos)` − `bonus_ma_logs.valor_utilizado`, nunca negativo. Só há saldo se `clientes.material_apoio > 0`.
- **Banner e popup:** no Dashboard do cliente, com saldo > 0 aparece o banner; o **popup** abre uma vez por mês por sessão. O menu lateral mostra o botão de bonificação com o saldo.
- **Pedido de bonificação** (`novo-pedido.php?modo=ma_bonus`): só enxerga a linha "MATERIAL DE APOIO" e limita o pedido ao saldo; ao gravar, `valor_utilizado` do último log aprovado do mês é aumentado pelo total do pedido (na edição, só pela diferença).
- **Impacto em Legados:** não aplicável.

---

## Critérios de Aceite <a name="criterios"></a>

- [ ] Dado um POST com mês 13 (ou ano fora de 2000–2100), então é recusado com "Mês ou ano inválido." e nenhum log é gravado.
- [ ] Dado um cliente inativo, com `material_apoio = 0` ou sem faturamento no mês-base e sem decisão no mês, quando um POST direto tenta aprovar ou reprovar, então é recusado com "Este cliente não é elegível ao Bônus MA neste mês." e nenhum log é gravado; com decisão já registrada no mês, a ação é aceita.
- [ ] Dado o supervisor "A" e um cliente do supervisor "B", quando "A" abre a tela, então o cliente não aparece, e um POST de aprovação de "A" para esse cliente é recusado sem gravar log.
- [ ] Dado Dezembro/2026 selecionado, quando a tela abre, então o faturamento exibido é o de Novembro/2026 e os cards dizem "Fat. base: Nov/2026".
- [ ] Dado um cliente ativo com `material_apoio = 3` e R$ 10.000 faturados em Novembro, quando a tela de Dezembro abre, então o Valor MA é R$ 300,00.
- [ ] Dado um cliente com `material_apoio = 0`, inativo ou sem faturamento no mês-base e **sem decisão** no mês, então ele não aparece.
- [ ] Dado um cliente aprovado em Maio que depois ficou inativo ou com MA `0`, quando a tela de Maio abre, então ele aparece com o valor congelado e o log da decisão; no mês atual, sem decisão, não aparece.
- [ ] Dado um pedido com `data_faturamento` em Novembro e `data_pedido` em Outubro, quando se apura Dezembro, então o pedido entra no faturamento-base.
- [ ] Dado o clique em Aprovar, então o log guarda `valor_ma` = valor do momento e a linha mostra o ❄.
- [ ] Dado um cliente com uma conta vencida no mês-base paga com 12 dias de atraso e outra, fora do mês-base, paga com 90, quando a tela abre, então a Méd. Atr. mostra 12,0 dias.
- [ ] Dado um mês aprovado com R$ 300,00, quando um pedido do mês-base é cancelado e o valor de hoje cai para R$ 250,00, então a linha fica amarela com "Faturamento alterado" (dica: aprovado R$ 300,00, hoje R$ 250,00, diferença −R$ 50,00), o Valor MA continua R$ 300,00 e o saldo do cliente também.
- [ ] Dado "Faturamento alterado" numa linha, quando o card Total Bônus MA é exibido, então mostra "1 com faturamento alterado".
- [ ] Dado um log aprovado antigo, sem `valor_ma`, quando a tela abre, então o valor é calculado ao vivo e não aparece ❄ nem a marca.
- [ ] Dado um mês aprovado com R$ 120 já usados, quando o Comercial reprova e aprova de novo, então a nova aprovação guarda `valor_utilizado` = R$ 120 e o saldo do cliente = novo valor − R$ 120.
- [ ] Dado o clique em reprovar, quando o motivo fica vazio, então nada é enviado; um POST direto sem motivo é recusado com "Informe o motivo da reprovação." e nenhum log é gravado.
- [ ] Dada uma reprovação com motivo "Cliente inadimplente", quando a tela abre, então a coluna Log mostra "Motivo: Cliente inadimplente" com nome e data/hora.
- [ ] Dado um mês de referência futuro, quando a tela abre, então não há botão de aprovar; um POST de aprovação é recusado com a mensagem de mês não iniciado e nenhum log é gravado; reprovar continua permitido.
- [ ] Dado o mês atual como referência, quando o Comercial aprova, então a aprovação é gravada.
- [ ] Dado o último log do mês = `reprovado`, quando o cliente abre o dashboard, então não vê banner nem popup.
- [ ] Dado saldo > 0, quando o cliente abre o dashboard pela primeira vez no mês, então o popup aparece uma vez; no segundo acesso da sessão, só o banner.
- [ ] Dado um pedido de bonificação de R$ 100 gravado, então `valor_utilizado` aumenta R$ 100 e o saldo cai R$ 100.

---

## Dependências e Impactos Cruzados

- **Clientes** (`clientes-spec.md`): `material_apoio` (0–5) define quem aparece e o %MA; inativar o cliente ou zerar o % tira o cliente da tela, exceto nos meses em que ele já tem decisão registrada.
- **Pedidos e Cotação** (`cotacao-cambio-spec.md`): o faturamento depende de `status = 'faturado'`, `data_faturamento`, `moeda`, `cotacao`.
- **Bônus de Desempenho** (`bonus-desempenho-spec.md`): mesma data-base de faturamento e mesmo padrão de valor congelado.
- **Portal do Cliente** (`../09-portal-cliente-spec.md`): `cliente/dashboard.php`, `layout/header.php` e `cliente/novo-pedido.php` calculam o saldo a partir do log (valor congelado).
- **Contas a receber** (`../financeiro/financeiro-spec.md#receber`): fonte da Méd. Atr.
- **Banco de Dados** (`../12-banco-de-dados.md`): `bonus_ma_logs` (`valor_utilizado`, `valor_ma`, `motivo`).

---

## Índice de Decisões já tomadas

- **Aprovação em etapa única, pelo Comercial** — *Dev+Contexto (código em produção, 2026-12-09)* → [Ir para Regra](#workflow)
- **Faturamento-base é o do mês anterior; saldo vale no mês de referência** — *Dev+Contexto (código em produção, 2026-12-09)* → [Ir para Regra](#periodo)
- **Valor MA congelado na aprovação** (como no BD) — *Aprovado por: usuário, 2026-12-09* → [Ir para Regra](#apuracao)
- **Marca "Faturamento alterado" quando o faturamento muda depois da aprovação** — *Aprovado por: usuário, 2026-12-09* → [Ir para Regra](#apuracao)
- **Validação no servidor: mês/ano válidos e cliente elegível naquele mês** — *Aprovado por: usuário, 2026-12-09* → [Ir para Regra](#acesso)
- **Supervisor só vê e age sobre os próprios clientes** (como no BD) — *Aprovado por: usuário, 2026-12-09* → [Ir para Regra](#acesso)
- **Méd. Atr. limitada ao mês-base** (só informativa) — *Aprovado por: usuário, 2026-12-09* → [Ir para Regra](#apuracao)
- **Meses passados listam quem tem decisão registrada**, mesmo sem MA hoje (como no BD) — *Aprovado por: usuário, 2026-12-09* → [Ir para Regra](#periodo)
- **Motivo obrigatório ao reprovar** (até 255 caracteres, gravado no log) — *Aprovado por: usuário, 2026-12-09* → [Ir para Regra](#workflow)
- **Aprovar só do 1º dia do mês de referência em diante** (reprovar livre) — *Aprovado por: usuário, 2026-12-09* → [Ir para Regra](#workflow)
- **Reaprovar herda o saldo já usado** — *Aprovado por: usuário, 2026-12-09* → [Ir para Regra](#workflow)
- **Data-base do faturamento = `COALESCE(data_faturamento, data_pedido)`** — *Aprovado por: usuário, 2026-12-09* → [Ir para Regra](#apuracao)

---

## Pendências para decidir <a name="pendencias"></a>

- [x] **Reaprovar e o saldo usado:** decidido em 2026-12-09 — herda o `valor_utilizado` (ver [Workflow](#workflow)).
- [x] **Supervisor:** decidido em 2026-12-09 — só os clientes dele (ver [Acesso](#acesso)).
- [x] **Validação no servidor:** decidido em 2026-12-09 — mês/ano válidos e cliente elegível (ver [Acesso](#acesso)).
- [x] **Trava de data:** decidido em 2026-12-09 — aprova-se do 1º dia do mês de referência em diante; mês futuro não (ver [Workflow](#workflow)).
- [x] **Motivo na reprovação:** decidido em 2026-12-09 — obrigatório (ver [Workflow](#workflow)).
- [x] **Cliente que perde o MA:** decidido em 2026-12-09 — meses passados listam quem tem decisão registrada (ver [Período e Elegibilidade](#periodo)).
- [x] **Méd. Atr.:** decidido em 2026-12-09 — limitada ao mês-base (ver [Apuração](#apuracao)).
- [ ] **Pedido de bonificação cancelado:** ao cancelar (reprovar) o pedido, o saldo do MA usado por ele **não volta** (`bonus_ma_logs.valor_utilizado` só aumenta no pedido). Como em Concessão de Créditos, devolver o saldo ao cancelar? *(Descoberta em 2026-12-09 ao implementar a devolução de crédito; nada foi alterado no código.)*
- [ ] **Relatórios gerenciais** ainda agrupam o faturado pela data do pedido (ver `bonus-desempenho-spec.md#pendencias`).

---

## Changelog

| Versão | Data | O que mudou |
|---|---|---|
| 1 | 2026-12-09 | Criação inicial — spec derivada do código em produção (`admin/cadastros/bonus-ma.php`, `cliente/dashboard.php`, `layout/header.php`, `cliente/novo-pedido.php`, tabela `bonus_ma_logs`), em substituição a `bonus-material-apoio.md`. Decisões do usuário (implementadas): Valor MA congelado na aprovação (`bonus_ma_logs.valor_ma`), marca "Faturamento alterado", data-base `data_faturamento` reaprovação herdando o saldo usado supervisor restrito aos próprios clientes trava de aprovação para mês futuro motivo obrigatório ao reprovar listagem de quem tem decisão no mês Méd. Atr. limitada ao mês-base e validação de mês/elegibilidade no servidor (testados em transação revertida). A tela foi renderizada e a marca testada em transação revertida; 1 pendência aberta (data-base dos relatórios gerenciais, compartilhada com o BD). |

---

Voltar ao [índice de Cadastros](../04-cadastros-comerciais.md).
