# Grupo de Empresas — Especificação

> Documento de especificação funcional. Define **como deve se comportar**,
> não como foi implementado. Atualizar sempre que uma decisão for tomada.
> Relacionado: `clientes-spec.md`, `../09-portal-cliente-spec.md`, `../pedidos/pedido-admin-spec.md`.
> **Escopo:** a tela `admin/cadastros/grupo-empresas.php` — criar/editar/excluir grupos e
> escolher quais clientes (CNPJs) pertencem a cada um — e os dois usos do grupo no sistema:
> a **troca de empresa** no portal do cliente e a **expansão por grupo** na busca de pedidos do Financeiro.
> **Origem:** esta spec foi escrita a partir do código em produção (2026-12-09) e **substitui** o antigo
> `grupo-empresas.md`. As decisões do usuário de 2026-12-09 (um grupo por cliente, validação, nome único, exclusão física, selo de inativo, histórico) já estão implementadas e marcadas nas seções.

**Versão:** 1 · **Última atualização:** 2026-12-09 · **Status:** 🟢 Aprovado

---

## Acesso <a name="acesso"></a>

### Regra definida
> A tela é do Comercial: quem cadastra grupos são `comercial`, `supervisor` e `tecnologia da informacao`.

- **Quem entra:** `comercial`, `supervisor` e `tecnologia da informacao` (`requireComercial()`); outros perfis recebem "Acesso restrito ao módulo Comercial." e voltam ao dashboard. Menu: Cadastros Comerciais → Grupo de Empresas.
- **Todos os três perfis fazem tudo:** criar, editar, excluir grupo e adicionar/remover empresas. **Supervisor com acesso total** *(decidido em 2026-12-09)*: o supervisor age sobre **todos** os grupos e clientes, não só os da própria carteira (diferente de Clientes, BD, MA e Créditos). *(Motivo: um grupo reúne CNPJs de carteiras diferentes; restringir por supervisor impediria montar grupos cujas empresas têm supervisores distintos.)*
- **Impacto em Legados:** não aplicável.

---

## Cadastro do Grupo <a name="grupo"></a>

### Regra definida
> Um grupo tem **Nome** (obrigatório) e **Descrição** (livre); a tela lista os grupos em ordem alfabética de nome.

- **Nome:** obrigatório, até 120 caracteres; o servidor recusa vazio com "Erro: Informe o nome do grupo." (criar e editar).
- **Nome único** *(decidido em 2026-12-09; implementado)*: dois grupos não podem ter o mesmo nome, **sem diferenciar maiúsculas/minúsculas e ignorando espaços nas pontas**; ao criar ou editar o servidor recusa com "Erro: Já existe um grupo com este nome." e nada é gravado. Na edição o grupo não conflita consigo mesmo (pode trocar só a caixa das letras). *(Motivo: nomes iguais confundem a lista do Comercial e a identificação do grupo.)*
- **Descrição:** opcional, texto livre sem limite.
- **Listagem:** accordion (mesmo padrão do NCM), um item por grupo, ordenado por **nome**; cada item mostra o nome, a descrição e o selo "N empresa(s)"; sem grupos, a tela mostra "Nenhum grupo cadastrado ainda." com o botão "Criar primeiro grupo". Depois de qualquer ação, o grupo é reaberto pela âncora `#grupo-ID`.
- **Estado atual:** o servidor não valida o tamanho do nome (a coluna aceita até 120 caracteres).
- **Impacto em Legados:** não aplicável.

---

## Empresas do Grupo <a name="membros"></a>

### Regra definida
> Um grupo é uma lista de clientes; cada cliente pertence a **no máximo um grupo**.

- **Um grupo só por cliente** *(decidido em 2026-12-09; implementado)*: o autocomplete de adicionar oferece só clientes **ativos** que **não estão em nenhum grupo**. No servidor, adicionar um cliente que já está em outro grupo é recusado com "Este cliente já pertence ao grupo "*nome*". Remova-o de lá antes de adicioná-lo a outro grupo."; adicioná-lo de novo ao mesmo grupo avisa "Este cliente já está neste grupo." e não duplica. O banco reforça com chave única por `cliente_id` (`uq_cliente`). *(Motivo: no login do portal o cliente vê a união das empresas dos seus grupos e troca de CNPJ sem nova senha; com um grupo só, quem tem acesso a quais CNPJs fica previsível.)*
- **Validação no servidor ao adicionar** *(decidido em 2026-12-09; implementado)*: nesta ordem — o grupo existe ("Grupo não encontrado."); o cliente existe ("Cliente não encontrado."); o cliente está ativo ("Cliente inativo: só clientes ativos podem entrar em um grupo."); depois a regra de um grupo só. Em qualquer recusa nada é gravado. *(Motivo: um POST direto não pode vincular grupo/cliente inexistente nem cliente inativo, que ficaria invisível no login.)*
- **Adicionar:** campo com autocomplete por nome ou código, conforme as regras acima.
- **Remover:** botão ✕ por empresa, com confirmação "Remover *razão social* do grupo?"; remove só o vínculo, o cliente não é alterado.
- **Colunas dos membros:** Código, Razão Social, CNPJ (ordenado por razão social). O grupo vazio mostra "Nenhuma empresa neste grupo ainda.".
- **Cliente inativado depois de entrar** *(decidido em 2026-12-09; implementado)*: **continua** no grupo (sem remoção automática) e a lista mostra um selo **Inativo** ao lado da razão social, com o aviso "Cliente inativo: não aparece na seleção de empresa do login do portal. Reative o cliente para restaurar o acesso.". O selo "N empresa(s)" do grupo continua contando todos os vínculos. *(Motivo: reativar o cliente restaura o acesso sem refazer o grupo; remover sozinho apagaria um vínculo que o Comercial montou.)*
- **Impacto em Legados:** não aplicável. Hoje há 2 grupos de 4 empresas cada, sem cliente em dois grupos (a chave única `uq_cliente` foi criada sem conflito) e sem membro inativo.

---

## Exclusão do Grupo <a name="exclusao"></a>

### Regra definida
> Excluir um grupo **apaga de verdade** o grupo e todos os seus vínculos; os clientes não são afetados.

- **Confirmação:** "Excluir o grupo '*nome*'? Isso removerá todas as empresas do grupo.".
- **Efeito:** remove as linhas de `grupo_empresas_clientes` do grupo e depois a linha de `grupo_empresas`; **sem histórico** e sem como reativar.
- **Efeito no portal:** os clientes que só tinham esse grupo deixam de ver "Selecionar Empresa" no próximo login; quem estiver logado mantém as opções na sessão até sair.
- **Exclusão física mantida** *(decidido em 2026-12-09)*: diferente dos demais cadastros (NCM, Produtos, Clientes, Créditos), que **inativam**, aqui o grupo é apagado de verdade. *(Motivo: o grupo é só uma lista de CNPJs; nenhuma outra tabela o referencia, nada de histórico se perde e recriar um grupo é rápido — a confirmação na tela já protege contra engano.)*
- **Impacto em Legados:** não aplicável.

---

## Histórico de Alterações <a name="historico"></a>

### Regra definida
> Toda alteração em grupos e vínculos grava quem fez, quando e o quê; o histórico sobrevive à exclusão do grupo.

- **O que registra** *(decidido em 2026-12-09; implementado)*, em `grupo_empresas_logs` (`grupo_id`, `grupo_nome`, `usuario_nome`, `acao`, `detalhes`, `created_at`):
  - **criou** — nome do grupo e, se houver, a descrição;
  - **editou** — só os campos que mudaram, no formato `Nome: "antes" → "depois"` (salvar sem mudar nada não grava);
  - **excluiu** — com a lista (código — razão social) das empresas que estavam no grupo;
  - **adicionou empresa** / **removeu empresa** — código e razão social do cliente (adição recusada ou remoção de quem não estava no grupo não gravam).
- **`grupo_nome` é guardado junto** porque o grupo pode ser excluído (exclusão física); o log permanece e `grupo_id` fica sem correspondente.
- **Onde ver:** botão **Histórico** no topo da tela abre uma janela com as **últimas 100** alterações (data, usuário, grupo, ação, detalhes), da mais recente para a mais antiga, inclusive de grupos já excluídos; sem registros, mostra "Nenhuma alteração registrada ainda.".
- **Impacto em Legados:** o histórico começa vazio; alterações anteriores a 2026-12-09 não têm registro.

---

## Uso do Grupo no Sistema <a name="uso"></a>

### Regra definida
> O grupo só tem efeito em dois lugares: o login do portal (trocar de CNPJ) e a busca de pedidos do Financeiro.

- **Portal do cliente — login** (`login.php`): ao entrar, o sistema procura **todos os clientes ativos dos grupos do cliente que logou** (inclui ele mesmo); com **mais de uma** empresa, vai para "Selecionar Empresa" antes do dashboard; com uma só, entra direto. Detalhe do fluxo em `../09-portal-cliente-spec.md#grupo`.
- **Portal do cliente — trocar durante a sessão** (`trocar-cnpj.php`): só para empresas da lista guardada na sessão no login e que continuem ativas; o servidor recusa outras com "Seleção inválida.".
- **Quem entra como outro CNPJ herda o acesso:** o login é do cliente que digitou o e-mail/senha; ao trocar, a sessão passa a ser a do outro cliente do grupo (pedidos, financeiro, créditos, perfil dele) **sem nova senha**. *(É o propósito do grupo: um mesmo comprador operar vários CNPJs.)*
- **Financeiro — busca de pedidos** (`admin/pedidos.php`): ao filtrar por um cliente, o perfil `financeiro`/`tecnologia da informacao` recebe também os pedidos de **todos os clientes dos mesmos grupos** do(s) cliente(s) encontrado(s).
- **Não afeta:** preços, descontos, créditos e bônus continuam por cliente; o grupo **não** soma metas, créditos nem faturamento.
- **Impacto em Legados:** não aplicável.

---

## Critérios de Aceite <a name="criterios"></a>

- [ ] Dado qualquer criar, editar (com mudança), excluir, adicionar ou remover empresa, quando executado, então `grupo_empresas_logs` ganha uma linha com o usuário, o grupo e os detalhes (antes → depois na edição; empresas do grupo na exclusão); ações recusadas ou sem efeito não gravam.
- [ ] Dado um grupo excluído, quando se abre o Histórico, então as linhas dele continuam visíveis com o nome do grupo.
- [ ] Dado um perfil fora de `comercial`, `supervisor` e `tecnologia da informacao`, quando acessa a tela, então recebe "Acesso restrito ao módulo Comercial.".
- [ ] Dado o formulário de novo grupo sem nome (ou só espaços), quando enviado, então o servidor recusa com "Informe o nome do grupo." e nada é gravado; o mesmo vale ao editar.
- [ ] Dado o grupo "Rede Ikesaki", quando se cria outro grupo chamado "rede ikesaki " (caixa diferente ou espaços nas pontas) ou se edita outro grupo para esse nome, então é recusado com "Já existe um grupo com este nome."; editar o próprio grupo mudando só a caixa é aceito.
- [ ] Dado um grupo com nome e descrição, quando salvo, então aparece na lista em ordem alfabética com "0 empresa(s)" e "Nenhuma empresa neste grupo ainda.".
- [ ] Dado um grupo aberto, quando o usuário digita parte do nome ou código no campo de adicionar, então só aparecem clientes **ativos** que ainda não estão no grupo.
- [ ] Dado um cliente já no grupo, quando se tenta adicioná-lo de novo, então o vínculo não duplica (permanece uma linha) e aparece "Este cliente já está neste grupo.".
- [ ] Dado um grupo inexistente, um cliente inexistente ou um cliente inativo, quando se tenta adicionar (POST direto), então é recusado com "Grupo não encontrado.", "Cliente não encontrado." ou "Cliente inativo: só clientes ativos podem entrar em um grupo." e nenhum vínculo é criado.
- [ ] Dado um cliente que já pertence ao grupo A, quando se tenta adicioná-lo ao grupo B (tela ou POST direto), então é recusado com a mensagem do grupo A e o vínculo continua só em A; ele nem aparece na busca do grupo B.
- [ ] Dado um membro do grupo que foi inativado, quando a tela abre, então ele continua na lista com o selo "Inativo"; ao reativar o cliente, o selo some e ele volta à seleção do login do portal.
- [ ] Dada uma empresa no grupo, quando o usuário confirma "Remover", então o vínculo some e o cliente continua cadastrado.
- [ ] Dado um grupo com empresas, quando é excluído com confirmação, então grupo e vínculos são apagados e os clientes permanecem.
- [ ] Dado um cliente cujo grupo tem 2 ou mais empresas **ativas**, quando faz login no portal, então vai para "Selecionar Empresa"; com só 1 ativa, entra direto no dashboard.
- [ ] Dado o modal Trocar Empresa, quando o envio traz o ID de uma empresa fora das opções do grupo, então o sistema mostra "Seleção inválida." e a sessão não muda.
- [ ] Dado o perfil `financeiro` filtrando pedidos por um cliente que tem grupo, quando busca, então a lista inclui os pedidos dos outros clientes do grupo.

---

## Dependências e Impactos Cruzados

- **Portal do Cliente** (`../09-portal-cliente-spec.md`): seleção e troca de CNPJ usam as listas de `grupo_empresas_clientes`; mudar quem pertence ao grupo muda quem pode trocar para quem.
- **Pedidos** (`../pedidos/pedido-admin-spec.md#lista`): a busca do Financeiro expande por grupo.
- **Clientes** (`clientes-spec.md`): inativar um cliente o tira da seleção do login (mas não do grupo); excluir não existe para cliente.
- **Banco de Dados** (`../12-banco-de-dados.md`): `grupo_empresas`, `grupo_empresas_clientes` e `grupo_empresas_logs` (chaves únicas grupo + cliente e cliente, sem chave estrangeira).

---

## Índice de Decisões já tomadas

- **Quem cadastra: `comercial`, `supervisor`, `tecnologia da informacao`** — *Dev+Contexto (código em produção, 2026-12-09)* → [Ir para Regra](#acesso)
- **Grupo = nome obrigatório + descrição livre; listado por nome** — *Dev+Contexto (código em produção, 2026-12-09)* → [Ir para Regra](#grupo)
- **Só ativos são oferecidos para adicionar** — *Dev+Contexto (código em produção, 2026-12-09)* → [Ir para Regra](#membros)
- **Adicionar exige grupo e cliente existentes e cliente ativo (validado no servidor)** — *Aprovado por: usuário, 2026-12-09* → [Ir para Regra](#membros)
- **Exclusão do grupo é física (sem inativação)** — *Aprovado por: usuário, 2026-12-09* → [Ir para Regra](#exclusao)
- **Cliente inativado permanece no grupo, sinalizado com selo "Inativo"** — *Aprovado por: usuário, 2026-12-09* → [Ir para Regra](#membros)
- **Histórico de alterações de grupos e vínculos (`grupo_empresas_logs`), visível no botão Histórico** — *Aprovado por: usuário, 2026-12-09* → [Ir para Regra](#historico)
- **Supervisor mantém acesso total (sem restrição por carteira)** — *Aprovado por: usuário, 2026-12-09* → [Ir para Regra](#acesso)
- **Nome do grupo único (sem diferenciar maiúsculas, ignorando espaços nas pontas)** — *Aprovado por: usuário, 2026-12-09* → [Ir para Regra](#grupo)
- **Um cliente pertence a no máximo um grupo** — *Aprovado por: usuário, 2026-12-09* → [Ir para Regra](#membros)
- **Seleção e troca de CNPJ no portal só entre empresas ativas do grupo (≥ 2)** — *Dev+Contexto (código em produção, 2026-12-09)* → [Ir para Regra](#uso)
- **Financeiro expande a busca de pedidos pelos grupos do cliente filtrado** — *Dev+Contexto (código em produção, 2026-12-09)* → [Ir para Regra](#uso)

---

## Pendências para decidir <a name="pendencias"></a>

- [x] **Cliente em mais de um grupo:** decidido em 2026-12-09 — um grupo só por cliente (ver [Empresas do Grupo](#membros)).
- [x] **Validação no servidor:** decidido em 2026-12-09 — grupo e cliente existentes e cliente ativo (ver [Empresas do Grupo](#membros)).
- [x] **Nome único:** decidido em 2026-12-09 — sem repetição, ignorando caixa e espaços nas pontas (ver [Cadastro do Grupo](#grupo)).
- [x] **Exclusão do grupo:** decidido em 2026-12-09 — mantém a exclusão física (ver [Exclusão do Grupo](#exclusao)).
- [x] **Supervisor:** decidido em 2026-12-09 — mantém o acesso total (ver [Acesso](#acesso)).
- [x] **Cliente inativado:** decidido em 2026-12-09 — permanece no grupo, sinalizado com selo "Inativo" (ver [Empresas do Grupo](#membros)).
- [x] **Histórico:** decidido em 2026-12-09 — registrar em `grupo_empresas_logs` e mostrar no botão Histórico (ver [Histórico de Alterações](#historico)). *(A resposta do usuário foi "Mantém log", lida como "gravar o log".)*

---

## Changelog

| Versão | Data | O que mudou |
|---|---|---|
| 1 | 2026-12-09 | Criação inicial — spec derivada do código em produção (`admin/cadastros/grupo-empresas.php`, `login.php`, `cliente/selecionar-cnpj.php`, `cliente/trocar-cnpj.php`, `admin/pedidos.php`, tabelas `grupo_empresas` e `grupo_empresas_clientes`), em substituição a `grupo-empresas.md`. Decisão do usuário (implementada): um grupo só por cliente (servidor, autocomplete e chave única `uq_cliente`); testado em transação revertida. validação no servidor ao adicionar empresa (grupo/cliente existentes, cliente ativo). nome único do grupo ao criar/editar. exclusão física do grupo confirmada. supervisor mantém acesso total. selo "Inativo" para membros inativados. histórico de alterações (`grupo_empresas_logs`) com botão Histórico. Nenhuma pendência aberta; usuário encerrou a etapa. Status → 🟢 Aprovado. |

---

Voltar ao [índice de Cadastros](../04-cadastros-comerciais.md) · Ver também [Clientes](clientes-spec.md).
