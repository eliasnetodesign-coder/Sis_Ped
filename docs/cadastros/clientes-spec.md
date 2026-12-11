# Cadastro de Clientes — Especificação

> Documento de especificação funcional. Define **como deve se comportar**,
> não como foi implementado. Atualizar sempre que uma decisão for tomada.
> Relacionado: `canal-venda-spec.md`, `grupo-empresas-spec.md`,
> `../pedidos/pedido-admin-spec.md`, `../pedidos/descontos-spec.md`, `../pedidos/i18n-spec.md`.
> **Escopo:** apenas o CRUD do cliente (campos, validações, listagem, importação/exportação,
> exclusão). Regras de uso no fluxo de Pedidos estão em `../pedidos/pedido-admin-spec.md` e
> `../pedidos/descontos-spec.md`.

**Versão:** 5 · **Última atualização:** 2026-12-09 · **Status:** 🟡 Em definição

---

## Campos de Identificação <a name="campos"></a>

### Regra definida
> O cliente é descrito por **Razão Social** (obrigatória); os demais campos de
> identificação são opcionais e usados para conciliação com sistemas legados.

- **Razão Social:** obrigatória (validada no servidor desde 2026-12-09) — é o rótulo do cliente em toda listagem, pedidos e exportação Excel; sem ela o registro não faz sentido.
- **E-mail:** opcional, mas **único quando informado** (comparação case-insensitive; mensagem "Já existe um cliente com este e-mail." desde 2026-12-09 — o banco já tem `UNIQUE`) — serve de login do portal do cliente; pode ficar vazio para clientes sem acesso ao portal.
- **Código do Cliente:** opcional — chave de conciliação com o ERP legado; usado como critério primário no upsert de importação.
- **CNPJ / CPF:** opcionais — critério secundário no upsert de importação; sem unicidade forçada no cadastro manual.
- **Endereço completo:** CEP, Endereço, Número, Complemento, Bairro, Cidade, UF (máx. 2 chars), País — todos opcionais.
- **Telefone 1 / Telefone 2:** opcionais.
- **Status:** `ativo` | `inativo` — default `ativo`; controla visibilidade nos filtros padrão.
- **Regime Tributário** *(adicionado em 2026-08-20)*: `Simples Nacional` | `Lucro Real` | `Lucro Presumido`, opcional (`NULL` = não informado) — define qual linha de ICMS de SP usa o Detalhamento Fiscal (Lucro Real/Presumido → `SP-LR`; ver `ncm-spec.md#estados`).
- **Acesso à tela:** `requireAdmin()` — usuários internos; usuário do tipo `supervisor` vê **apenas os clientes do próprio nome** (filtro por `supervisor`). *(Regra existente, não documentada antes.)*
- **Impacto em Legados:** E-mail deixa de ser obrigatório — a coluna deve aceitar `NULL`; a unicidade se aplica apenas a valores preenchidos. Registros antigos com e-mail continuam válidos sem migração.

---

## Canal de Venda <a name="canal"></a>

### Regra definida
> O cliente é obrigatoriamente vinculado a um Canal de Venda; esse vínculo governa
> os tetos de desconto aplicáveis ao cliente.

- **Canal de Venda:** select dos canais com `status = 'ativo'`; **salvar sem canal exibe aviso de confirmação** ("Cliente sem canal de venda. Deseja continuar?") — o usuário pode prosseguir, mas fica ciente de que tetos de desconto não serão aplicados. *(Aviso implementado em 2026-12-09.)*
  - **Estado atual (a mudar):** o select lista **todos** os canais, porque `canal_venda` ainda não tem coluna `status` (ver `canal-venda-spec.md`).
- **Desconto do Canal %:** armazenado no cliente (`desconto_canal`); limitado ao teto do canal selecionado (hoje a coluna `canal_venda.desconto`; `desconto_maximo` na spec do canal) — valor acima do teto é **cortado** para o teto ao salvar, sem erro.
- **Mudança de canal:** ao trocar o canal para um com teto menor, o `desconto_canal` é **cortado automaticamente** para o novo teto — sem aviso adicional; o valor salvo nunca excede o teto do canal vigente.
- **Dependência:** o campo `desconto_maximo` do canal é definido em `canal-venda-spec.md#campos`; mudança nesse teto **não** reprocessa os clientes já cadastrados — a validação ocorre apenas no salvamento do cliente.

---

## Descontos e Bônus <a name="descontos"></a>

### Regra definida
> Cada cliente tem descontos e bônus percentuais com tetos fixos, todos validados
> no servidor.

- **Desconto do Cliente %:** numérico, faixa **0 a 100%**, default `0` — desconto comercial próprio do cliente, aplicado cumulativamente com os demais no pedido. Fora da faixa é **rejeitado** ("Desconto do Cliente deve ficar entre 0 e 100%.", desde 2026-12-09).
- **Desconto do Canal %:** numérico, faixa **0 ao teto do canal**, default `0` — ver [Canal de Venda](#canal).
- **Bônus Desempenho %:** numérico, faixa **0 a 4%** (aceita decimal, ex: 2.5%), default `0` — percentual do BD trimestral aprovado; teto comercial fixo de 4%. Fora da faixa é **rejeitado** (desde 2026-12-09; antes era cortado em silêncio).
- **Bônus Material de Apoio %:** numérico, faixa **0 a 5%**, **valor inteiro** (sem casas decimais), default `0` — teto comercial de 5%; inteiro pois o cálculo mensal de MA opera em faixas inteiras. Valor decimal ou acima de 5 é **rejeitado no servidor** com mensagem de erro (desde 2026-12-09).
- **Limite de Crédito:** numérico, default `0` — valor em BRL; controla o crédito disponível para uso no checkout do portal (ver `../09-portal-cliente-spec.md#credito`).

---

## Idioma, Moeda e País <a name="i18n"></a>

### Regra definida
> Idioma e Moeda do cliente governam a experiência do portal; País tem default Brasil.

- **Idioma:** `pt` | `en` | `es` — default `pt`; define o idioma da área do cliente no portal.
- **Moeda:** `BRL` | `USD` | `EUR` — default `BRL`; define a moeda de exibição de preços no portal e a moeda dos pedidos.
- **País:** texto livre, default `Brasil`.
- **Impacto em Legados:** registros sem idioma/moeda assumem os defaults (`pt` / `BRL`) na leitura — nenhuma migração necessária. Ver `../pedidos/i18n-spec.md`.

---

## Supervisor <a name="supervisor"></a>

### Regra definida
> Supervisor é um select de usuários internos com perfil "Supervisor" ativos;
> o cliente armazena o **ID** do usuário, não o nome.

- **Fonte do select:** usuários com `tipo_acesso = 'supervisor'` e `status = 'ativo'`, ordenados por nome — garante que apenas supervisores válidos apareçam na opção.
- **Armazenamento:** o cliente guarda o **ID do usuário** (FK para `usuarios`) — o nome é exibição, resolvido dinamicamente; permite renomear o usuário sem alterar o vínculo.
  - **Estado atual (a mudar):** `clientes.supervisor` é `VARCHAR(100)` com o **nome** do usuário (o select já lista só supervisores ativos, mas grava o nome); a mesma string é usada em `pedidos.supervisor`, no filtro do usuário supervisor e nos relatórios por supervisor. Renomear o usuário quebra o vínculo.
- **Opcional:** o cliente pode ficar sem supervisor ("— Nenhum —").

---

## Senha e Acesso ao Portal <a name="senha"></a>

### Regra definida
> A senha do cliente não é exibida nem armazenada em texto puro; novos clientes
> com e-mail recebem um e-mail de definição de senha.

- **Criação:** ao criar um cliente com e-mail, o sistema envia um e-mail ao cliente com link/instruções para cadastrar a própria senha — a tela de cadastro admin não exige nem exibe senha.
- **Edição:** campo senha não é exibido na edição admin — redefinição é feita pelo próprio cliente ou via fluxo "esqueci a senha".
- **Estado atual (a mudar):** o formulário admin **exibe** o campo Senha (texto visível), **obrigatório na criação** ("Senha obrigatória.") e opcional na edição; não há envio de e-mail nem fluxo "esqueci a senha" (o projeto não tem infraestrutura de e-mail). Clientes criados pela importação recebem uma senha aleatória que ninguém vê (gravada como hash); o primeiro acesso exige que o admin defina uma senha, e o login exige troca (`senha_temporaria = 1`).
- **Armazenamento** *(implementado em 2026-12-09)*: a senha é guardada como **hash** (`password_hash`, bcrypt) em `clientes.senha` e `usuarios.senha`; nunca em texto puro nas gravações novas (cadastro/edição admin, troca de senha, perfil do cliente, importação). **Migração gradual:** contas antigas ainda com texto puro (8.353 clientes e 4 usuários em 2026-12-09) continuam entrando — `senhaConfere()` aceita o texto puro e, ao acertar, regrava como hash; hashes de custo antigo também são atualizados. Enquanto a conta não logar, a senha segue em texto puro no banco. Funções em `config.php`: `senhaHash()`, `senhaEhHash()`, `senhaConfere()`.
- **Cliente sem e-mail:** não recebe e-mail e não acessa o portal — cadastro apenas para fins administrativos/histórico.
- **`senha_temporaria`:** campo interno de suporte a fluxo de redefinição; não exibido no formulário admin.

---

## Filtros e Listagem <a name="listagem"></a>

### Regra definida
> A listagem é filtrável por busca textual, canal e status; exibe por padrão
> só clientes ativos, ordenados por Razão Social.

- **Busca:** correspondência parcial em Razão Social, CNPJ, E-mail ou Código do Cliente — cobre os campos de identificação mais usados em buscas operacionais.
- **Filtro de Canal:** filtra pelo canal de venda; opcional. Para o usuário `supervisor`, a listagem só traz os próprios clientes.
- **Filtro de Status:** default `ativo` — a tela abre mostrando apenas clientes ativos; o usuário pode escolher `inativo` ou "Todos".
- **Ordenação:** alfabética por Razão Social.

---

## Exportação Excel <a name="export"></a>

### Regra definida
> Exporta a listagem atual (com os filtros aplicados) para `.xlsx` com colunas
> de identificação, canal, descontos, contato e endereço.

- **Formato:** arquivo `.xlsx` nomeado `clientes_AAAA-MM-DD.xlsx`.
- **Colunas:** Código, Razão Social, CNPJ, CPF, Canal de Venda, Desconto Cliente %, Desconto Canal %, Limite de Crédito, E-mail, Telefone 1, Telefone 2, Supervisor, CEP, Endereço, Número, Complemento, Bairro, Cidade, Estado, País, Status, Regime Tributário *(2026-08-20)*.
- **Largura de coluna:** automática com máx. 45 caracteres — evita colunas excessivamente largas.
- **Estado vazio:** sem registros na listagem, a exportação é abortada com aviso "Nenhum registro para exportar".

---

## Importação Excel <a name="import"></a>

### Regra definida
> Importa clientes de uma planilha `.xlsx/.xls` por drag-and-drop, fazendo upsert
> por Código → CNPJ, com prévia antes de gravar.

- **Leitura:** primeira aba da planilha; **ignora as 5 primeiras linhas** (metadados + cabeçalho); dados a partir da **linha 6**.
- **Mapeamento por índice de coluna:** Código (A), Razão Social (C), CNPJ (E), Endereço (H), Número (I), Complemento (J), Bairro (K), Cidade (L), Estado (N), País (O), CEP (P), Telefone 1 (Q), E-mail (Y), Supervisor (AC), Regime Tributário (BN/BO), Status (BW). *(BN/BO desde 2026-09-11.)*
- **Regime Tributário na importação:** se a coluna **BN ou BO** estiver "Sim"/"S" → `Simples Nacional`; senão → `Lucro Real`. Nunca resulta em `Lucro Presumido` nem em vazio.
- **Importação em lotes** *(2026-09-11)*: a prévia é enviada ao servidor em lotes de **250 linhas** por requisição AJAX (uma requisição única estoura o timeout de 60 s do proxy); os totais são somados na sessão e a mensagem final sai no último lote. Erro num lote interrompe e informa quantos registros já tinham sido importados.
- **E-mail:** extrai o **primeiro e-mail válido** do conteúdo da célula (aceita listas separadas por espaço / `;` / `,` / `/`).
- **Linha sem Razão Social:** ignorada e contabilizada como "ignorada".
- **Upsert:** localiza duplicata primeiro por **Código do Cliente**, depois por **CNPJ**; se existir, atualiza; senão, insere.
- **Campos atualizados no upsert:** apenas os mapeados (identificação, endereço, telefone1, e-mail, supervisor, **regime tributário**, status) — descontos, canal, bônus, idioma e moeda **não** são alterados na atualização, para preservar configurações comerciais já definidas.
  - **Atenção:** como o regime é sempre `Simples Nacional` ou `Lucro Real`, **reimportar sobrescreve** um regime ajustado à mão (ex.: `Lucro Presumido` vira `Lucro Real`). Ver [Pendências](#pendencias).
- **Novos registros:** recebem canal vazio, descontos `0`, Idioma `pt`, Moeda `BRL`.
- **Conflito de e-mail:** e-mail repetido no mesmo lote, ou já pertencente a outro cliente no banco, é **descartado** — o registro é inserido/atualizado normalmente sem e-mail; o conflito é contabilizado no relatório final.
- **Prévia:** exibe até **200 linhas** na tela; se houver mais, avisa que todas serão importadas.
- **Relatório final:** total de inseridos / atualizados / ignorados (sem Razão Social) / e-mails conflitantes descartados.

---

## Exclusão (Soft Delete) <a name="excluir"></a>

### Regra definida
> A exclusão de um cliente é um soft delete (`status = inativo`), com aviso de
> confirmação sempre exibido antes de efetivar. *(Implementado em 2026-12-09; antes era `DELETE` físico.)*

- **Comportamento:** a ação marca o registro como `status = 'inativo'` em vez de `DELETE` físico — preserva o vínculo histórico com pedidos, contas a receber e créditos já associados ao cliente.
- **Aviso:** toda ação de exclusão exibe confirmação ao usuário antes de efetivar, **sempre** — independente de existir ou não histórico de pedidos.
- **Listagem:** clientes com `status = 'inativo'` deixam de aparecer nos filtros padrão (ver [Filtros e Listagem](#listagem)).
- **Reativar:** editar o cliente e trocar o Status para `ativo` (filtro "Inativo" para localizá-lo).
- **Impacto em Legados:** a coluna `status` já existe em `clientes` com os valores `ativo`/`inativo` — nenhuma migration necessária. Clientes apagados de fato antes de 2026-12-09 não voltam.

---

## Critérios de Aceite

- [ ] Dado um cliente sem e-mail, quando o usuário salva com Razão Social preenchida, então o cliente é criado sem e-mail.
- [ ] Dado um e-mail já usado por outro cliente, quando o usuário tenta salvar, então o sistema rejeita com mensagem de e-mail duplicado.
- [ ] Dado um canal com teto de 10%, quando o usuário preenche Desconto do Canal com `15%`, então o valor é gravado como `10%` (cortado ao teto, sem erro).
- [ ] Dado `bonus_desempenho = 4.5%`, quando o usuário salva, então o sistema rejeita por exceder o teto de 4%.
- [ ] Dado `material_apoio = 3.5` ou `6`, quando o usuário salva, então o sistema rejeita (deve ser inteiro de 0 a 5).
- [ ] Dado um cliente com e-mail preenchido sendo criado, quando o admin salva, então o sistema envia e-mail de definição de senha ao cliente *(a implementar — hoje o admin define a senha)*.
- [ ] Dada a listagem sem filtros aplicados, quando a tela carrega, então só aparecem clientes com `status = ativo`, ordenados por Razão Social.
- [ ] Dado um cliente com histórico de pedidos, quando o admin clica em excluir, então um aviso de confirmação é exibido e, ao confirmar, o cliente recebe `status = inativo` (não é deletado fisicamente).
- [ ] Dado um cliente sem nenhum pedido, quando o admin clica em excluir, então o mesmo aviso de confirmação é exibido — a regra vale sempre.
- [ ] Dada uma planilha com 3 linhas de dados a partir da linha 6 (1 sem Razão Social), quando importada, então o relatório informa 1 ignorada e processa as outras 2 por upsert (Código → CNPJ).
- [ ] Dada uma planilha com dois clientes novos usando o mesmo e-mail, quando importada, então o segundo tem o e-mail descartado e é contabilizado como conflito no relatório.
- [ ] Dado o select de Supervisor no formulário, quando abre, então lista apenas usuários com `tipo_acesso = supervisor` e `status = ativo`, ordenados por nome, mais "— Nenhum —"; ao salvar, grava o **ID** do usuário *(a implementar — hoje grava o nome)*.

---

## Dependências e Impactos Cruzados

- **Canal de Venda** (`canal-venda-spec.md`): o campo `desconto_maximo` do canal é o teto de `desconto_canal` do cliente — mudança no teto do canal não reprocessa clientes existentes.
- **Pedidos** (`../pedidos/pedido-admin-spec.md`): `cliente_id` em pedidos; cliente inativo continua resolvendo normalmente em pedidos históricos (soft delete não remove FK).
- **Créditos / Bônus MA / BD** (`concessao-creditos-spec.md`, `bonus-material-apoio-spec.md`, `bonus-desempenho-spec.md`): campos `material_apoio` e `bonus_desempenho` do cliente são a base de cálculo dos bônus mensais e trimestrais.
- **Idioma e moeda** (`../pedidos/i18n-spec.md`): campos `idioma` e `moeda` governam o portal do cliente; defaults `pt` / `BRL` se não preenchidos.
- **Usuários**: campo `supervisor` do cliente deveria ser FK para `usuarios` (renomear o usuário não quebraria o vínculo) — *a implementar; hoje é o nome em texto*, e o filtro "só os próprios clientes" do usuário supervisor depende desse texto.
- **Grupo de Empresas** (`grupo-empresas-spec.md`): clientes podem pertencer a um grupo para login multi-CNPJ — escopo fora deste spec (um cliente pertence a no máximo um grupo; ver `grupo-empresas-spec.md`).

---

## Índice de Decisões já tomadas

- **Identidade:** Razão Social obrigatória; E-mail opcional e único (case-insensitive) quando informado — → [Ir para Regra](#campos)
- **Canal:** opcional com aviso de confirmação se vazio; `desconto_canal` cortado ao teto do canal; troca de canal corta automaticamente o desconto ao novo teto — → [Ir para Regra](#canal)
- **Descontos:** Desconto do Cliente 0–100%; Bônus Desempenho 0–4% (decimal); Material de Apoio 0–5% inteiro; fora da faixa é rejeitado no servidor; Limite de Crédito numérico — → [Ir para Regra](#descontos)
- **i18n:** Idioma pt/en/es (default pt); Moeda BRL/USD/EUR (default BRL); País default Brasil — → [Ir para Regra](#i18n)
- **Supervisor:** select de usuários com `tipo_acesso = supervisor` ativos; grava o **ID** do usuário *(a implementar — hoje grava o nome)* — → [Ir para Regra](#supervisor)
- **Senha:** admin não define senha; novo cliente com e-mail recebe link por e-mail; sem campo senha na edição *(a implementar — hoje o admin define a senha)*; senha nunca em texto puro *(implementado em 2026-12-09, migração gradual no login)* — → [Ir para Regra](#senha)
- **Listagem:** busca por razão/CNPJ/e-mail/código; filtro canal e status; default só ativos; ordena por razão — → [Ir para Regra](#listagem)
- **Exportação:** `.xlsx` com 22 colunas (inclui Regime Tributário); largura auto máx. 45 chars; aborta se vazio — → [Ir para Regra](#export)
- **Importação:** ignora 5 linhas; mapeamento por índice (inclui regime por BN/BO); em lotes de 250; upsert Código→CNPJ; preview 200; e-mail conflitante descartado sem abortar; relatório final — → [Ir para Regra](#import)
- **Exclusão:** soft delete (`status = inativo`), implementado em 2026-12-09; aviso de confirmação sempre exibido — → [Ir para Regra](#excluir)

---

## Pendências para decidir <a name="pendencias"></a>

Decisões da v4 **ainda não implementadas**, salvo indicação (marcadas "Estado atual (a mudar)" nas seções) e itens novos:

- [x] **Senha em texto puro:** decidido em 2026-12-09 e **implementado** com migração gradual no login (ver [Senha e Acesso ao Portal](#senha)). Resta apenas o acompanhamento: `SELECT COUNT(*) FROM clientes WHERE senha NOT LIKE '$2y$%'` mostra quantas contas ainda não logaram desde a mudança.
- [ ] **E-mail de definição de senha:** exige infraestrutura de e-mail (hoje inexistente; só WhatsApp para o 2FA) e a tela "esqueci a senha". Manter o admin definindo a senha até lá?
- [ ] **Supervisor por ID:** migrar `clientes.supervisor` (nome) para ID de `usuarios`, junto com `pedidos.supervisor` e os relatórios por supervisor — mudança ampla; ou manter o nome e proibir renomear usuário supervisor?
- [ ] **Canais ativos no select:** depende de criar `canal_venda.status` (`canal-venda-spec.md`).
- [ ] **Importação sobrescreve o Regime Tributário** (sempre `Simples Nacional`/`Lucro Real`, nunca `Lucro Presumido`): não atualizar o regime de clientes existentes, ou só quando a planilha trouxer o dado?

---

## Changelog

| Versão | Data | O que mudou |
|---|---|---|
| 1 | 2026-07-07 | Criação inicial — spec do CRUD de Cliente, derivado do código e do resumo `clientes.md`. |
| 2 | 2026-07-07 | Resolvidas pendências: E-mail passa a ser opcional (único quando informado); Supervisor vinculado por ID; sem hash de senha no admin; exclusão sem bloqueio por histórico. Status → 🟢 Estável. |
| 3 | 2026-08-04 | Reestruturação para o padrão `erp-spec-doc`: adicionadas seções Canal de Venda, Senha e Acesso, Exclusão (soft delete). Corrigido teto de Material de Apoio (2% → 5%). Critérios de aceite completos. Pendências abertas identificadas (material_apoio decimal, canal obrigatório, comportamento na troca de canal). |
| 4 | 2026-08-04 | Pendências fechadas: `material_apoio` decimal rejeitado no servidor; canal sem vínculo exibe aviso de confirmação (não bloqueia); troca de canal com teto menor corta automaticamente `desconto_canal`. Status → 🟢 Estável. |
| 5 | 2026-12-09 | Revisão conforme produção: documentados Regime Tributário (2026-08-20), importação em lotes de 250 e leitura do regime por BN/BO (2026-09-11), acesso `requireAdmin` e filtro do usuário supervisor. **Implementado:** exclusão como soft delete, Razão Social obrigatória, e-mail único com mensagem própria, faixas rejeitadas (Desconto Cliente 0–100, BD 0–4, MA inteiro 0–5) e aviso ao salvar sem canal. Marcados "Estado atual (a mudar)": senha (admin define, texto puro), Supervisor por nome, canais sem `status`, desconto do canal cortado. Senha passou a ser gravada como hash, com migração gradual no login (2026-12-09). 4 pendências abertas. Status → Em definição. |
