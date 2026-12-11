# Concessão de Créditos — Especificação

> Documento de especificação funcional. Define **como deve se comportar**,
> não como foi implementado. Atualizar sempre que uma decisão for tomada.
> Relacionado: `bonus-desempenho-spec.md` (gera créditos "BD nºTRI aaaa"), `clientes-spec.md`,
> `../09-portal-cliente-spec.md` (uso do crédito no pedido),
> `../pedidos/pedido-admin-spec.md` (Importa Pedido A&M), `../12-banco-de-dados.md`.
> **Escopo:** a tela `admin/cadastros/concessao-creditos.php` — lançamento manual de créditos para clientes,
> aprovação/reprovação e exclusão — e as regras de **saldo e consumo** do crédito no portal do cliente.
> **Origem:** esta spec foi escrita a partir do código em produção (2026-12-09) e **substitui** o antigo
> `concessao-creditos.md`, que dizia "Cancelar" em vez de "Reprovar", citava semáforo de atraso "igual ao Bônus MA"
> (que era 3/5/6 dias — o código usa 10/30) e não descrevia a origem automática dos créditos.

**Versão:** 1 · **Última atualização:** 2026-12-09 · **Status:** 🟢 Aprovado

---

## Acesso <a name="acesso"></a>

### Regra definida
> O Comercial **lança**; o Financeiro **aprova**. A mesma tela atende os dois, cada perfil vê só os botões da sua função.

- **Quem entra:** `comercial`, `supervisor`, `financeiro` e `tecnologia da informacao`; outros perfis recebem "Acesso restrito." e voltam ao dashboard. O Financeiro ganhou o link **Concess. Créditos** no menu *(decidido em 2026-12-09; implementado)*.
- **Lançar e excluir:** `comercial`, `supervisor` e `tecnologia da informacao`. Para o Financeiro, o botão "Conceder Crédito" e o de excluir não aparecem e o servidor recusa com "Você não tem permissão para esta ação.".
- **Aprovar e reprovar:** só `financeiro` e `tecnologia da informacao` *(decidido em 2026-12-09; implementado)*. Para Comercial/Supervisor os botões de aprovar/reprovar não aparecem e o servidor recusa com "Apenas o Financeiro aprova ou reprova créditos.". *(Motivo: separação de funções — quem lança o crédito não o libera.)*
- **`tecnologia da informacao`** faz tudo (acesso total), como no BD.
- **Vale para todos os créditos**, inclusive os gerados automaticamente (BD, Importa Pedido): quem os reprova/reaprova nesta tela é o Financeiro.
- **Supervisor só age sobre os próprios clientes** *(decidido em 2026-12-09; implementado, alinhado ao BD e ao Bônus MA)*: cliente "dele" = `COALESCE(supervisor, vendedor)` igual ao nome do usuário. Na tela, a listagem e a busca de cliente do "Conceder Crédito" mostram só esses clientes; no servidor, lançar para outro cliente é recusado com "Você só pode conceder créditos aos seus próprios clientes." e excluir/reativar crédito de outro cliente com "Você só pode gerenciar créditos dos seus próprios clientes.". Comercial, Financeiro e TI veem todos.
- **Impacto em Legados:** não aplicável.

---

## Origem dos Créditos <a name="origem"></a>

### Regra definida
> Um crédito nasce de três formas; só o crédito **aprovado** (último log = `aprovado`) pode ser usado pelo cliente.

1. **Manual:** botão "Conceder Crédito" nesta tela. Nasce **sem log** (pendente): não aparece nem pode ser usado pelo cliente até alguém aprovar.
2. **Automático — Bônus de Desempenho:** a aprovação do Financeiro cria/atualiza o crédito `BD nºTRI aaaa` já com log `aprovado` (ver `bonus-desempenho-spec.md#credito`).
3. **Automático — Importa Pedido (A&M):** ao importar um pedido que usou crédito no A&M, o sistema registra um crédito com a observação "Importado automaticamente via Importa Pedido (A&M)", já **consumido** (`valor_utilizado = valor`) e com log `aprovado`, só para que o histórico bata.
- **Impacto em Legados:** não aplicável.

---

## Lançar Crédito <a name="lancar"></a>

### Regra definida
> O lançamento manual pede cliente, data e valor; descrição e observação são livres.

- **Campos:** Cliente (busca por nome ou código, só clientes **ativos**) *(obrigatório)*; Crédito Referente (descrição, texto livre, ex.: "Bônus de desempenho Q2/2026"); Data *(obrigatória, padrão hoje)*; Valor do Crédito em R$ *(obrigatório, mínimo 0,01, 2 casas)*; Observação Interna (texto livre, só visível no admin).
- **Quem lançou:** `usuario_id` do usuário logado, mostrado na coluna Solicitante.
- **Edição** *(decidido em 2026-12-09; implementado)*: botão ✏ "Editar" abre um modal com **Crédito Referente**, **Valor** e **Observação Interna**; cliente e data **não** mudam (para isso, excluir e lançar de novo — ver [Exclusão](#exclusao)).
  - **Quem edita:** quem lança (`comercial`, `supervisor`, `tecnologia da informacao`), com o supervisor restrito aos próprios clientes (também no servidor).
  - **Quando:** só crédito **ativo** e **não aprovado** (pendente ou reprovado); com o último log `aprovado` o servidor recusa com "Crédito aprovado não pode ser editado; peça ao Financeiro para reprová-lo antes.". Crédito inativo: "Crédito inativo: reative antes de editar.".
  - **Valor:** só muda se o crédito **não foi utilizado** (`valor_utilizado = 0`); com uso, o campo fica travado e o servidor recusa ("Este crédito já foi utilizado em um pedido: o valor não pode ser alterado."). Valor ≤ 0 é recusado; vírgula decimal é aceita.
  - **Créditos do Bônus de Desempenho** (descrição `BD nºTRI aaaa`) **não são editáveis aqui**, porque o BD localiza o crédito pela descrição; mexer nela geraria um crédito duplicado. *(Decisão de implementação, confirmada pelo usuário em 2026-12-09 no encerramento da etapa.)*
  - **Histórico de edição** *(decidido em 2026-12-09; implementado)*: cada edição que muda algo grava uma linha em `creditos_edicoes` (`credito_id`, `usuario_nome`, `alteracoes` em JSON com **antes → depois** só dos campos alterados, `created_at`). Salvar sem mudar nada não grava e avisa "Nada foi alterado.". A coluna **Log** mostra "Editado por *nome* em *data hora*" (com "(N edições)" quando houver mais de uma); o tooltip detalha a última edição (ex.: "Valor: R$ 100,00 → R$ 100,50"). A atualização do crédito e a linha do histórico são gravadas juntas.
- **Validação no servidor** *(decidido em 2026-12-09; implementado)*: além do formulário, o servidor confere, nesta ordem: cliente existe ("Cliente não encontrado."); cliente ativo ("Cliente inativo: só clientes ativos recebem crédito."); valor maior que zero, aceitando vírgula decimal ("O valor do crédito deve ser maior que zero."); data real no formato AAAA-MM-DD ("Data inválida."). Em qualquer falha nada é gravado. A descrição continua opcional e é cortada em 255 caracteres. *(Motivo: um POST direto não pode criar crédito para cliente inexistente/inativo, com valor ≤ 0 ou data inválida.)*
- **Impacto em Legados:** não aplicável.

---

## Listagem <a name="listagem"></a>

### Regra definida
> A listagem mostra os créditos do período, mais recentes primeiro.

- **Filtros:** busca por nome/código do cliente e Data inicial/final (padrão: o **mês atual**), aplicadas sobre a **data do crédito** (`creditos.data`); lista só créditos **ativos** — "Ver inativos" mostra os inativos ([Exclusão](#exclusao)). "Limpar" volta ao padrão.
- **Colunas:** Data, Código, Cliente, Crédito Referente, Observação Interna, Média de Atraso, Valor do Crédito, Solicitante, Ações, Log.
- **Ordenação:** data decrescente, depois criação decrescente.
- **Totais por situação** *(decidido em 2026-12-09; implementado)*: no lugar de um total único, a barra de filtros mostra **Aprovados** (em destaque, verde), **Pendentes** (sem log) e **Reprovados**, cada um somando o **valor** dos créditos listados naquela situação (situação = último log). Não é saldo disponível (não desconta `valor_utilizado`). *(Motivo: o total único misturava pendentes e reprovados e inflava o número.)*
- **Média de Atraso:** média de dias de atraso dos pagamentos do cliente (`contas_receber` pago após o vencimento) **cujo vencimento caiu no último mês** (`data_vencimento >= hoje − 1 mês`) *(decidido em 2026-12-09; implementado)*; "—" se 0; cinza até 10 dias, amarelo de 10 a 30, vermelho acima de 30. Só informativa.
- **Log:** último log (Aprovado/Reprovado), nome de quem agiu e data/hora; "—" se pendente.
- **Impacto em Legados:** não aplicável.

---

## Aprovação <a name="aprovacao"></a>

### Regra definida
> A visibilidade do crédito para o cliente é definida pelo **último** log em `creditos_logs`.

- **Ações:** `aprovado` ou `reprovado` (não existe "Cancelar"); o botão de uma ação some quando ela já é o último estado.
- **Efeito:** `aprovado` → o crédito aparece no portal e pode ser usado; `reprovado` → fica oculto (o registro, o valor e o valor já utilizado permanecem); pendente (sem log) → oculto.
- **Reprovar um crédito parcialmente usado** oculta só o **saldo restante**; o que já foi abatido em pedidos continua abatido.
- **Motivo obrigatório na reprovação** *(decidido em 2026-12-09; implementado, alinhado ao BD e ao Bônus MA)*: ao clicar em reprovar, a tela pede o motivo (prompt; cancelar ou vazio não envia) e o servidor também exige — sem motivo recusa com "Informe o motivo da reprovação." e não grava o log. O motivo (até 255 caracteres, cortado se maior) fica em `creditos_logs.motivo` e aparece em vermelho na coluna Log ("Motivo: …"). Aprovar não pede motivo.
- **Estado atual:** a aprovação não tem trava de data (o BD e o Bônus MA só aprovam após o fim do período); não foi tratado como pendência por se tratar de crédito avulso — reavaliar se o usuário quiser.
- **Impacto em Legados:** não aplicável.

---

## Exclusão (Inativação) <a name="exclusao"></a>

### Regra definida
> "Excluir" **inativa** o crédito (`creditos.status = 'inativo'`); nada é apagado. Só se inativa crédito **pendente ou reprovado e sem uso**.

- **Inativação em vez de exclusão** *(decidido em 2026-12-09; implementado)*: o botão continua "Excluir", mas pede confirmação ("Excluir este crédito? Ele será inativado (o histórico é preservado).") e grava `status = 'inativo'`; o crédito **e seus logs** são preservados. *(Motivo: mesmo padrão de NCM, Produtos e Clientes; preserva o histórico e elimina logs órfãos.)*
- **Quem inativa e reativa:** `comercial`, `supervisor` e `tecnologia da informacao` (quem lança); o Financeiro não.
- **Bloqueio por uso:** com `valor_utilizado > 0` o botão fica desabilitado ("Crédito já utilizado — não pode ser excluído") e o servidor recusa com "Este crédito já foi utilizado em um pedido e não pode ser excluído.".
- **Bloqueio por aprovação** *(decidido em 2026-12-09; implementado)*: com o último log `aprovado` (mesmo sem uso) o botão fica desabilitado ("Crédito aprovado — só o Financeiro pode reprová-lo; depois dá para excluir") e o servidor recusa com "Este crédito está aprovado e não pode ser excluído; peça ao Financeiro para reprová-lo antes.". Para sair do bloqueio, o Financeiro **reprova**. *(Motivo: o Comercial não pode desfazer a aprovação do Financeiro.)*
- **Ver inativos / Reativar:** a listagem tem o botão "Ver inativos" (e "Ver ativos" para voltar), mantendo os filtros; em "Ver inativos" cada linha tem **Reativar** (volta como estava: pendente ou reprovado). Mensagens: "Crédito inativado." e "Crédito reativado.".
- **Crédito inativo é inerte:** não aparece na listagem padrão, **não pode ser aprovado/reprovado** (os botões somem e o servidor recusa com "Crédito inativo: reative antes de aprovar ou reprovar.") e **não é utilizável** no portal (o saldo do cliente só considera créditos `ativo` e aprovados).
- **BD:** se o Financeiro aprovar o BD de um trimestre cujo crédito `BD nºTRI aaaa` está inativo, a aprovação **reativa** o crédito (para nunca ficar aprovado e invisível). *(Consequência da regra acima, confirmada pelo usuário em 2026-12-09 no encerramento da etapa.)*
- **Logs órfãos antigos:** o 1 log órfão que já existe (de exclusões anteriores à inativação) permanece; não afeta nada.
- **Impacto em Legados:** os 81 créditos existentes ficam `ativo`.

---

## Saldo e Consumo no Portal <a name="consumo"></a>

### Regra definida
> O cliente usa o saldo de créditos aprovados no pedido, limitado à diferença entre o pedido e a NF; o consumo é FIFO.

- **Saldo disponível** = Σ `valor − valor_utilizado` dos créditos **aprovados e ativos** do cliente com saldo > 0, nunca negativo.
- **Limite por pedido:** só sobre a diferença = valor do pedido − detalhamento fiscal (NF) − desconto Pix (regra completa em `../09-portal-cliente-spec.md#credito`); o excedente fica para outro pedido.
- **Consumo FIFO:** o valor aplicado abate primeiro o crédito mais antigo (`data` crescente, depois `id`), atualizando `creditos.valor_utilizado`; o total aplicado fica em `pedidos.credito_utilizado` (no primeiro item do lote) e aparece nas telas do pedido ("Crédito utilizado").
- **Edição de pedido pelo cliente** não reaplica crédito.
- **Devolução ao cancelar** *(decidido em 2026-12-09; implementado)*: ao cancelar (reprovar) um pedido em `admin/pedido.php`, o crédito que ele usou volta ao saldo do cliente (`devolverCreditoPedido()` em `config.php`). Como o consumo é FIFO e não registra quais créditos cada pedido abateu, a devolução **desfaz o consumo na ordem inversa** (crédito mais novo com uso primeiro), reduzindo `valor_utilizado`. `pedidos.credito_utilizado` é mantido como histórico e `pedidos.credito_devolvido` marca o valor devolvido (a devolução ocorre uma só vez). A mensagem do cancelamento e o log do pedido informam "Crédito devolvido ao saldo: R$ X". Só vale para crédito aprovado e ativo que já esteja no saldo — o crédito devolvido volta a ser usável conforme o status do crédito (inativo/reprovado continua inerte). Um pedido cancelado **não volta** ao fluxo: "Retornar ao Comercial" só é aceito (também no servidor) em Financeiro/Faturamento.
- **Impacto em Legados:** não aplicável.

---

## Critérios de Aceite <a name="criterios"></a>

- [ ] Dado o perfil `comercial` ou `supervisor`, quando a tela abre, então há "Conceder Crédito" e excluir, e não há aprovar/reprovar; um POST de aprovação é recusado com "Apenas o Financeiro aprova ou reprova créditos." e nenhum log é gravado.
- [ ] Dado o perfil `financeiro`, quando a tela abre, então há aprovar/reprovar, e não há "Conceder Crédito" nem excluir; um POST de lançar ou excluir é recusado e nada muda.
- [ ] Dado o perfil `supervisor`, quando a tela abre, então a lista e a busca de cliente trazem só os clientes dele; um POST para lançar, excluir ou reativar crédito de cliente de outro supervisor é recusado e nada muda.
- [ ] Dado um lançamento com cliente inexistente, cliente inativo, valor ≤ 0 (ou não numérico) ou data inválida (ex.: 2026-02-31), quando enviado direto ao servidor, então é recusado com a mensagem correspondente e nenhum crédito é criado; com valor "10,5" o crédito nasce com R$ 10,50.
- [ ] Dado um pedido com R$ 60 de crédito usado (créditos do cliente: A de 100 totalmente usado, B de 50 com 30 usados, B mais novo), quando é cancelado, então B fica com 0 usado, A com 70, o saldo do cliente sobe R$ 60 e o log do pedido registra "Crédito devolvido ao saldo: R$ 60,00"; repetir a devolução não altera nada.
- [ ] Dado um pedido cancelado, quando o Financeiro tenta "Retornar ao Comercial" (botão ou POST direto), então é recusado com "Ação não permitida para o status atual.".
- [ ] Dado um crédito pendente ou aprovado, quando o Financeiro tenta reprovar sem motivo (vazio ou só espaços, prompt ou POST direto), então é recusado com "Informe o motivo da reprovação." e nenhum log é gravado; com motivo, o log fica `reprovado` e a coluna Log mostra "Motivo: …".
- [ ] Dado um crédito pendente, quando o Financeiro aprova sem informar motivo, então a aprovação é gravada normalmente.
- [ ] Dado um crédito pendente ou reprovado e sem uso, quando o Comercial edita descrição, observação e valor, então os três são atualizados; com o crédito usado, só descrição e observação mudam e o valor é recusado.
- [ ] Dado um crédito aprovado, inativo ou do tipo `BD nºTRI aaaa`, quando se tenta editar (botão ou POST direto), então é recusado e nada muda; o botão Editar nem aparece para aprovados e BD.
- [ ] Dado o perfil `financeiro`, quando tenta editar por POST, então é recusado; um supervisor só edita créditos dos seus clientes.
- [ ] Dado um cliente com uma conta de vencimento há 10 dias paga com 5 dias de atraso e outra de vencimento há 60 dias paga com 20 dias de atraso, quando a tela abre, então a Média de Atraso mostra 5,0 dias (a conta antiga não entra).
- [ ] Dado uma edição que muda descrição, observação e valor, quando salva, então `creditos_edicoes` ganha uma linha com quem editou e os valores antes/depois dos três campos, e a coluna Log mostra "Editado por …"; salvar sem mudar nada não grava histórico e avisa "Nada foi alterado.".
- [ ] Dado um perfil fora dos quatro (ex.: `marketing`), quando acessa a tela, então recebe "Acesso restrito.".
- [ ] Dado o lançamento de um crédito manual, quando salvo, então ele aparece na lista como pendente ("—" no Log) e **não** aparece para o cliente no portal.
- [ ] Dado um crédito pendente, quando o Financeiro aprova, então o log fica `aprovado` e o cliente vê o saldo no novo pedido.
- [ ] Dado um crédito aprovado e não usado, quando é reprovado, então some do portal e o registro permanece na lista com "Reprovado".
- [ ] Dado um crédito com `valor_utilizado > 0`, quando se tenta excluir (botão ou POST direto), então é recusado e o crédito permanece.
- [ ] Dado um crédito pendente ou reprovado e sem uso, quando "excluído" com confirmação, então ele some da lista padrão, continua no banco com `status = 'inativo'` (logs preservados) e aparece em "Ver inativos".
- [ ] Dado um crédito inativo, quando o Comercial clica em Reativar, então ele volta à lista padrão como estava; o Financeiro não vê o botão e um POST dele é recusado.
- [ ] Dado um crédito inativo, quando o Financeiro tenta aprovar ou reprovar (botão ou POST), então é recusado com "Crédito inativo: reative antes de aprovar ou reprovar.".
- [ ] Dado um crédito aprovado mas inativo, quando o cliente abre o Novo Pedido, então o crédito não entra no saldo disponível.
- [ ] Dado um crédito `BD nºTRI aaaa` inativo, quando o Financeiro aprova o BD, então o crédito é reativado e o cliente o vê.
- [ ] Dado um crédito aprovado e sem uso, quando se tenta excluir (botão ou POST direto), então é recusado com a mensagem de crédito aprovado; depois que o Financeiro reprova, a exclusão é aceita.
- [ ] Dado créditos no período de R$ 100 e R$ 20 aprovados, R$ 7,50 pendente e R$ 40 reprovado, quando a tela abre, então mostra Aprovados R$ 120,00, Pendentes R$ 7,50 e Reprovados R$ 40,00.
- [ ] Dado o filtro padrão, quando a tela abre, então mostra só créditos com data no mês atual e os totais por situação somam o valor deles.
- [ ] Dado um cliente com créditos aprovados de R$ 100 (jan) e R$ 200 (fev) e um pedido que usa R$ 150, quando o pedido é gravado, então o de janeiro fica totalmente usado (R$ 100) e o de fevereiro tem R$ 50 usados.
- [ ] Dado um saldo maior que o limite do pedido, quando o pedido é gravado, então só o limite é abatido e o resto segue disponível.
- [ ] Dado um pedido importado do A&M que usou R$ 300 de crédito, quando importado, então nasce um crédito de R$ 300 já consumido e aprovado, ligado ao pedido.

---

## Dependências e Impactos Cruzados

- **Bônus de Desempenho** (`bonus-desempenho-spec.md`): cria/oculta/atualiza o crédito `BD nºTRI aaaa` (`creditos` + `creditos_logs`).
- **Portal do Cliente** (`../09-portal-cliente-spec.md`): consome o saldo no Novo Pedido e mostra o crédito usado em Meus Pedidos.
- **Importa Pedido A&M** (`../pedidos/pedido-admin-spec.md#lista`): grava crédito já consumido.
- **Portal do Cliente** (`../09-portal-cliente-spec.md#credito`): limite de uso por pedido (NF e Pix).
- **Clientes** (`clientes-spec.md`): só clientes ativos recebem crédito novo; inativar o cliente não remove seus créditos.
- **Banco de Dados** (`../12-banco-de-dados.md`): `creditos` (com `status`), `creditos_logs` (com `motivo`), `creditos_edicoes`, `pedidos.credito_utilizado`.

---

## Índice de Decisões já tomadas

- **Lança o Comercial; aprova/reprova só o Financeiro (e a TI)** — *Aprovado por: usuário, 2026-12-09* → [Ir para Regra](#acesso)
- **Lançamento validado no servidor** (cliente ativo, valor > 0, data real) — *Aprovado por: usuário, 2026-12-09* → [Ir para Regra](#lancar)
- **Edição de crédito deixa histórico (quem, quando, antes → depois)** — *Aprovado por: usuário, 2026-12-09* → [Ir para Regra](#lancar)
- **Média de Atraso só sobre os vencimentos do último mês** — *Aprovado por: usuário, 2026-12-09* → [Ir para Regra](#listagem)
- **Créditos BD não editáveis na tela; aprovação do BD reativa o crédito BD inativo** — *Aprovado por: usuário, 2026-12-09* → [Ir para Regra](#lancar)
- **Crédito pendente/reprovado (sem uso) pode ser editado por quem lança; valor só se sem uso** — *Aprovado por: usuário, 2026-12-09* → [Ir para Regra](#lancar)
- **Totais da listagem separados por situação (Aprovados/Pendentes/Reprovados)** — *Aprovado por: usuário, 2026-12-09* → [Ir para Regra](#listagem)
- **Reprovar crédito exige motivo** (alinhado ao BD e ao Bônus MA) — *Aprovado por: usuário, 2026-12-09* → [Ir para Regra](#aprovacao)
- **Cancelar pedido devolve o crédito usado ao saldo** — *Aprovado por: usuário, 2026-12-09* → [Ir para Regra](#consumo)
- **Supervisor só vê e age sobre os próprios clientes** (alinhado ao BD e ao Bônus MA) — *Aprovado por: usuário, 2026-12-09* → [Ir para Regra](#acesso)
- **Crédito só é utilizável se o último log for `aprovado`** — *Dev+Contexto (código em produção, 2026-12-09)* → [Ir para Regra](#aprovacao)
- **Consumo FIFO, limitado à diferença pedido − NF − Pix** — *Dev+Contexto (código em produção, 2026-12-09)* → [Ir para Regra](#consumo)
- **Crédito usado não pode ser excluído** — *Dev+Contexto (código em produção, 2026-12-09)* → [Ir para Regra](#exclusao)
- **"Excluir" = inativar** (preserva crédito e logs; Ver inativos/Reativar) — *Aprovado por: usuário, 2026-12-09* → [Ir para Regra](#exclusao)
- **Só se exclui crédito pendente ou reprovado (sem uso), por quem lança** — *Aprovado por: usuário, 2026-12-09* → [Ir para Regra](#exclusao)

---

## Pendências para decidir <a name="pendencias"></a>

- [x] **Quem aprova:** decidido em 2026-12-09 — só o Financeiro (e a TI) (ver [Acesso](#acesso)).
- [x] **Quem exclui:** decidido em 2026-12-09 — só pendente/reprovado e sem uso, por quem lança (ver [Exclusão](#exclusao)).
- [x] **Supervisor:** decidido em 2026-12-09 — só os próprios clientes, como no BD e no MA (ver [Acesso](#acesso)).
- [x] **Validação no servidor do lançamento:** decidido em 2026-12-09 — cliente existente e ativo, valor > 0, data válida (ver [Lançar Crédito](#lancar)).
- [x] **Exclusão e logs:** decidido em 2026-12-09 — troca por inativação (ver [Exclusão](#exclusao)).
- [x] **Pedido cancelado/reprovado:** decidido em 2026-12-09 — devolve o crédito ao saldo (ver [Saldo e Consumo](#consumo)).
- [x] **Motivo na reprovação:** decidido em 2026-12-09 — obrigatório (ver [Aprovação](#aprovacao)).
- [x] **Total no período:** decidido em 2026-12-09 — separado por situação (ver [Listagem](#listagem)).
- [x] **Edição:** decidido em 2026-12-09 — permitida (ver [Lançar Crédito](#lancar)).
- [x] **Histórico de edição:** decidido em 2026-12-09 — registrado em `creditos_edicoes` e mostrado na coluna Log (ver [Lançar Crédito](#lancar)).
- [x] **Méd. Atraso:** decidido em 2026-12-09 — só vencimentos do último mês (ver [Listagem](#listagem)).

---

## Changelog

| Versão | Data | O que mudou |
|---|---|---|
| 1 | 2026-12-09 | Criação inicial — spec derivada do código em produção (`admin/cadastros/concessao-creditos.php`, `cliente/novo-pedido.php`, `admin/pedidos.php`, tabelas `creditos` e `creditos_logs`), em substituição a `concessao-creditos.md`. Decisão do usuário (implementada): lança o Comercial, aprova/reprova só o Financeiro (e a TI), com link no menu do Financeiro, exclusão só de crédito pendente/reprovado sem uso e troca da exclusão por inativação (`creditos.status`); testadas por perfil em transação revertida. supervisor restrito aos próprios clientes (lista, lançamento, exclusão e reativação, também no servidor). validação do lançamento no servidor. devolução do crédito ao cancelar o pedido. motivo obrigatório ao reprovar crédito (`creditos_logs.motivo`). totais da listagem separados por situação. edição de crédito (descrição, observação e valor sem uso; só pendente/reprovado; BD fora). Média de Atraso limitada aos vencimentos do último mês. histórico de edição (`creditos_edicoes`). Nenhuma pendência aberta; usuário confirmou o bloqueio de edição dos créditos BD e a reativação do crédito BD inativo na aprovação e encerrou a etapa. Status → 🟢 Aprovado. |

---

Voltar ao [índice de Cadastros](../04-cadastros-comerciais.md).
