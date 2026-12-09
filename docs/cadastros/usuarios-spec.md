# Cadastro de Usuários — Especificação

> Documento de especificação funcional. Define **como deve se comportar**,
> não como foi implementado. Atualizar sempre que uma decisão for tomada.
> Relacionado: `../02-autenticacao-e-acesso.md`, `clientes-spec.md`, `concessao-creditos-spec.md`.
> **Escopo:** a tela `admin/cadastros/usuarios.php` — cadastro dos usuários **internos** (quem entra no portal admin):
> campos, perfil de acesso, senha, tipo de usuário (Interno/Externo, que liga o 2FA por WhatsApp), status e exclusão.
> O fluxo de login, a troca de senha e o 2FA em si estão em `../02-autenticacao-e-acesso.md`.
> **Origem:** esta spec foi escrita a partir do código em produção (2026-12-09) e **substitui** o antigo `usuarios.md`,
> que afirmava que os perfis fora dos quatro principais "entram como acesso admin genérico" — o código não permite
> (ver [Perfis de Acesso](#perfis)).

**Versão:** 1 · **Última atualização:** 2026-12-09 · **Status:** 🟢 Aprovado

---

## Acesso à Tela <a name="acesso"></a>

### Regra definida
> A tela é protegida por `requireAdmin()`: entram os perfis `comercial`, `financeiro`, `supervisor` e `tecnologia da informacao`.

- **Quem entra:** os quatro perfis acima; qualquer outro volta para o login. O link **Administração → Usuários** fica no menu lateral.
- **O que cada um faz aqui:** os quatro perfis têm **os mesmos poderes** — listar todos os usuários, criar, editar (inclusive trocar perfil, status e senha de qualquer um) e excluir. **Decidido em 2026-12-09: manter como está** — não há distinção por perfil; por exemplo, um `comercial` pode criar um usuário `tecnologia da informacao` (acesso total) ou redefinir a senha de um `financeiro`. *(Risco aceito pelo usuário: escalada de privilégio por qualquer um dos quatro perfis; revisitar se a equipe crescer.)*
- **Impacto em Legados:** não aplicável.

---

## Campos e Validação <a name="campos"></a>

### Regra definida
> O usuário é descrito por **Nome**, **E-mail** (login), **Senha** e **Tipo de Acesso**; os demais campos são informativos.

- **Código:** texto livre, opcional, sem unicidade.
- **Nome:** obrigatório só no formulário (HTML `required`). O **nome é usado como chave de vínculo** em outras telas (ex.: a carteira do supervisor é `clientes.supervisor = nome`); por isso um supervisor com carteira não pode ser renomeado (ver [Perfis de Acesso](#perfis)).
- **E-mail:** obrigatório só no formulário; é o **login** (comparação exata na tabela `usuarios`, `status = ativo`) e tem **chave única no banco**. Repetir um e-mail gera o erro cru do banco ("Erro: SQLSTATE… Duplicate entry"), sem mensagem amigável.
  - **E-mail de cliente não vale para usuário** *(decidido em 2026-12-09; implementado)*: ao criar ou editar, o servidor recusa um e-mail que já exista em `clientes` (sem diferenciar maiúsculas), com "Este e-mail já é usado por um cliente.". *(Motivo: o login procura `clientes` primeiro; um usuário com e-mail de cliente nunca conseguiria entrar.)* Só esta checagem é nova; as demais validações seguem como estão.
- **Senha:** obrigatória ao criar ("Erro: Senha obrigatória."); ao editar, **em branco = manter**; mínimo de 8 caracteres quando informada e campo oculto — ver [Senha](#senha).
- **Departamento, Divisão de Vendas, Ramal:** texto livre, opcionais. **Celular:** texto livre, opcional (obrigatório na prática para Externo — ver [Tipo de Usuário](#tipo)).
- **Tipo de Acesso** *(obrigatório)*: um dos 11 valores da seção [Perfis de Acesso](#perfis). **Tipo de Usuário:** Interno/Externo. **Status:** `ativo`/`inativo`, padrão `ativo`.
- **Validação no servidor: mantida como está** *(decidido em 2026-12-09)*: o servidor só valida a senha na criação; nome vazio, e-mail inválido, `tipo_acesso`/`status` fora da lista e Externo sem celular dependem só do formulário e do banco, e e-mail repetido mostra o erro do banco. *(Risco aceito pelo usuário.)*
- **Impacto em Legados:** não aplicável. Hoje há 4 usuários (2 `tecnologia da informacao`, 2 `supervisor`), sem e-mail repetido.

---

## Perfis de Acesso <a name="perfis"></a>

### Regra definida
> O Tipo de Acesso (`usuarios.tipo_acesso`) define o que o usuário vê e faz; só **quatro** dos onze valores conseguem entrar no portal admin.

- **Valores** (ENUM, gravados em minúsculo e sem acento; rótulo acentuado na tela): `comercial`, `financeiro`, `supervisor`, `tecnologia da informacao`, `recursos humanos`, `marketing`, `diretoria`, `centro tecnico`, `contabilidade`, `recepcao`, `expedicao`. Padrão ao criar: `comercial`.
- **Os quatro com acesso:** `comercial`, `financeiro`, `supervisor` e `tecnologia da informacao` (este com acesso total) — descrição de poderes em `../02-autenticacao-e-acesso.md#perfis-de-usuário`.
- **Os outros sete não entram:** `requireAdmin()` e as demais travas só aceitam os quatro; quem tem `recursos humanos`, `marketing`, `diretoria`, `centro tecnico`, `contabilidade`, `recepcao` ou `expedicao` loga e é devolvido ao login (não há "acesso admin genérico", ao contrário do que diziam os docs antigos). Os sete valores existem no banco para uso futuro.
- **Os sete saem da lista de escolha** *(decidido em 2026-12-09; implementado)*: o seletor de Tipo de Acesso passa a oferecer só os quatro perfis que funcionam; os sete valores **continuam no ENUM do banco** (nenhum dado se perde) para quando houver um papel definido para eles. Um usuário que já tenha um dos sete mantém o valor visível ao ser editado até que o perfil seja trocado. *(Motivo: evita cadastrar quem nunca consegue entrar.)*
- **Supervisor tem papel extra:** usuários `supervisor` **ativos** formam a lista de supervisores do cadastro de Clientes (`clientes.supervisor` guarda o **nome**). Detalhe em `clientes-spec.md`.
- **Supervisor com carteira não pode ser alterado** *(decidido em 2026-12-09; implementado)*: o servidor recusa **renomear, inativar, excluir ou mudar o perfil** de um usuário `supervisor` que ainda tenha clientes na carteira (`clientes.supervisor` ou, na falta, `clientes.vendedor` igual ao nome), com mensagem que informa a quantidade de clientes (ex.: "Erro: Este supervisor ainda tem 12 clientes na carteira. Reatribua os clientes antes de alterar o nome, o perfil ou o status."). **Conta só clientes ativos** *(detalhe de implementação — o pedido guarda o próprio supervisor, então só os clientes ativos perdem a carteira; confirmar)*. *(Motivo: a carteira é ligada pelo nome; sem a trava, clientes e pedidos ficam sem dono e somem da visão de qualquer supervisor.)*
- **Cor do selo na lista:** comercial = azul, supervisor = verde, financeiro = amarelo, demais = cinza.
- **Impacto em Legados:** não aplicável.

---

## Senha <a name="senha"></a>

### Regra definida
> A senha é guardada como hash bcrypt; contas antigas com senha em texto puro são migradas no primeiro login.

- **Gravação:** ao criar ou ao informar nova senha na edição, `senhaHash()` (bcrypt, custo 10). Senha em branco na edição não altera nada.
- **Migração no login** (`senhaConfere()`): se a senha guardada ainda está em texto puro (ou com custo antigo), o login correto a regrava como hash. **Hoje 3 dos 4 usuários ainda estão em texto puro** (nunca logaram desde a migração).
- **Senha definida pelo administrador** *(decidido em 2026-12-09; implementado)*: ao criar um usuário ou informar nova senha na edição, (1) exige **no mínimo 8 caracteres** (recusa com mensagem clara e nada é gravado); (2) o campo passa a ser **oculto** (`type="password"`, com botão de mostrar/ocultar); (3) a conta é marcada com **`senha_temporaria = 1`**, obrigando o usuário a trocar a senha no próximo login (a tela de troca já existe — ver `../02-autenticacao-e-acesso.md`). Senha em branco na edição continua significando "manter" e **não** liga a troca obrigatória. *(Motivo: o administrador conhece a senha que definiu; ela deve valer só até o primeiro acesso, e senhas curtas como "123" não devem ser aceitas.)*
- **Impacto em Legados:** não aplicável.

---

## Tipo de Usuário e 2FA <a name="tipo"></a>

### Regra definida
> Usuário do tipo **Externo** que entra de fora do IP liberado precisa confirmar um código enviado por WhatsApp; o tipo é escolhido num seletor Interno/Externo.

- **Valores:** `Interno` (padrão) ou `Externo`; valores antigos ou vazios foram normalizados para `Interno` pela migração.
- **Efeito do Externo:** no login, se o IP for diferente de `IP_LIBERADO`, o sistema envia um código de 6 dígitos ao **celular** do usuário (10 minutos, 5 tentativas); sem celular cadastrado, o acesso é **bloqueado** com aviso. Fluxo completo em `../02-autenticacao-e-acesso.md#verificação-de-acesso--2fa-por-whatsapp-verificar-acessophp`.
- **Estado atual:** o cadastro **não exige celular** ao marcar Externo (o bloqueio só aparece no login); hoje o envio é simulado (log), sem provedor real.
- **Impacto em Legados:** não aplicável. Hoje 1 usuário Externo (com celular).

---

## Status e Exclusão <a name="exclusao"></a>

### Regra definida
> "Excluir" **inativa** o usuário (nada é apagado); inativar impede o login, inclusive de quem já está logado.

- **Status `inativo`:** o login só aceita usuários `ativo`, então inativar bloqueia **novos** logins. **Sessão aberta é revalidada a cada página** *(decidido em 2026-12-09; implementado)*: a cada acesso a uma página do admin o sistema confere se o usuário continua `ativo` e com o mesmo Tipo de Acesso; se não, encerra a sessão e volta ao login (com aviso). Vale ao inativar e ao trocar o perfil, com efeito imediato; custo de uma consulta leve por página. *(Motivo: hoje o perfil fica guardado na sessão e quem foi inativado ou rebaixado segue com o acesso antigo.)* Escopo: só **usuários internos**; clientes do portal ficam fora desta decisão.
- **"Excluir" passa a inativar** *(decidido em 2026-12-09; implementado)*: o botão continua "Excluir", mas grava `status = 'inativo'` (o login já recusa inativos); a lista ganha **Ver inativos** e **Reativar**, como em NCM, Produtos, Clientes e Créditos, preservando o autor dos créditos e o histórico. Não precisa de coluna nova (`status` já existe). *(Motivo: mesmo padrão dos outros cadastros; evita Solicitante vazio e logs órfãos.)*
- **Confirmação:** "Excluir este usuário? Ele será inativado (o histórico é preservado).". O botão continua recusando **excluir a si mesmo** ("Erro: Não é possível excluir o próprio usuário."). Supervisor com carteira também é recusado (ver [Perfis de Acesso](#perfis)).
- **Sem proteção do último TI** *(decidido em 2026-12-09)*: dá para inativar, rebaixar ou excluir o último `tecnologia da informacao` ativo; quem errar corrige direto no banco.
- **Auto-edição:** o usuário logado pode **mudar o próprio perfil ou se inativar** pela tela (a sessão só reflete no próximo login) — mantido assim por decisão de 2026-12-09.
- **Impacto em Legados:** não aplicável.

---

## Listagem <a name="listagem"></a>

### Regra definida
> A lista traz os usuários **ativos**, em ordem alfabética de nome, sem filtro nem paginação; "Ver inativos" mostra os inativos.

- **Colunas:** Código, Nome, E-mail, Departamento, Tipo de Acesso (selo), Celular, Status, Ações (editar ✏, excluir 🗑; na visão de inativos, só Reativar ↺).
- **Vazio:** "Nenhum usuário cadastrado." (ativos) ou "Nenhum usuário inativo.". Editar abre o modal com os dados (senha sempre vazia).
- **O hash da senha não vai para a página:** antes, o JSON do botão Editar embutia o hash bcrypt de cada usuário no HTML; agora o campo `senha` é removido do JSON.
- **Histórico de alterações** *(decidido em 2026-12-09; implementado)*: botão **Histórico** no topo da tela (padrão de Grupo de Empresas) mostra as **últimas 100** ações, da mais recente para a mais antiga, gravadas em `usuarios_logs` (`usuario_id`, `usuario_nome` — guardado junto —, `autor_nome` = quem fez, `acao`, `detalhes`, `created_at`). Registra: **criou**; **editou** (só os campos alterados, `antes → depois`; a senha **nunca** é gravada, só "senha redefinida"); **inativou/reativou** (a antiga exclusão). Salvar sem mudar nada não grava. *(Motivo: este cadastro controla quem acessa o sistema; é preciso saber quem deu ou tirou um acesso.)*
- **Impacto em Legados:** não aplicável.

---

## Critérios de Aceite <a name="criterios"></a>

- [ ] Dado um perfil fora de `comercial`, `financeiro`, `supervisor` e `tecnologia da informacao`, quando acessa a tela, então é redirecionado ao login.
- [ ] Dado o formulário de novo usuário sem senha, quando enviado, então o servidor recusa com "Senha obrigatória." e nada é gravado.
- [ ] Dado um usuário existente, quando é editado com a senha em branco, então a senha atual é mantida; com uma nova senha, então ela passa a valer (guardada como hash bcrypt).
- [ ] Dado um usuário com senha em texto puro, quando faz login com a senha certa, então a senha é regravada como hash e o login continua funcionando.
- [ ] Dado um e-mail já usado por outro usuário, quando se tenta salvar, então a operação falha e nenhum registro é criado/alterado.
- [ ] Dado um e-mail que já pertence a um cliente, quando se cria ou edita um usuário com ele, então é recusado com "Este e-mail já é usado por um cliente.".
- [ ] Dada uma senha informada com menos de 8 caracteres (criar ou editar), quando enviada, então é recusada com "A senha deve ter no mínimo 8 caracteres." e nada é gravado; com 8 ou mais, o usuário fica com `senha_temporaria = 1` e é obrigado a trocar a senha no próximo login; senha em branco na edição não altera a senha nem liga a troca.
- [ ] Dado o usuário logado, quando tenta excluir a si mesmo, então o servidor recusa com "Não é possível excluir o próprio usuário.".
- [ ] Dado um usuário `supervisor` com clientes ativos na carteira, quando se tenta renomeá-lo, trocar o perfil, inativá-lo ou "excluí-lo", então é recusado informando a quantidade de clientes e nada muda; sem clientes na carteira, as alterações são aceitas.
- [ ] Dado um usuário comum, quando "excluído" com confirmação, então ele some da lista, continua no banco com `status = 'inativo'` e aparece em "Ver inativos", de onde pode ser reativado.
- [ ] Dado o seletor de Tipo de Acesso, quando o cadastro abre, então oferece só `comercial`, `financeiro`, `supervisor` e `tecnologia da informacao`; ao editar um usuário que tenha outro perfil, o valor atual aparece como "(sem acesso ao portal)" até ser trocado.
- [ ] Dado um usuário logado, quando outro administrador o inativa ou troca o perfil, então na próxima página que ele abrir a sessão é encerrada com o aviso "Seu acesso foi alterado ou desativado. Entre novamente."; um cliente do portal logado não é afetado.
- [ ] Dado criar, editar (com mudança), inativar ou reativar, quando executado, então `usuarios_logs` ganha uma linha com quem fez, o usuário alvo e os detalhes (antes → depois; senha só como "senha redefinida"); o botão Histórico mostra as últimas 100.
- [ ] Dado um usuário `inativo`, quando tenta logar, então o login é recusado.
- [ ] Dado um usuário `Externo` com celular, quando loga de um IP diferente de `IP_LIBERADO`, então recebe o código por WhatsApp antes de entrar; sem celular, o acesso é bloqueado com aviso.
- [ ] Dado um usuário com perfil fora dos quatro com acesso (ex.: `diretoria`), quando faz login, então não consegue usar o portal admin.
- [ ] Dado a lista de usuários, quando a tela abre, então só os ativos aparecem, em ordem alfabética de nome.

---

## Dependências e Impactos Cruzados

- **Autenticação e Acesso** (`../02-autenticacao-e-acesso.md`): login, troca de senha, 2FA e a tabela de perfis dependem destes campos; esse doc diz que os perfis fora dos quatro têm "acesso admin genérico" — incorreto, a corrigir quando for revisado.
- **Clientes** (`clientes-spec.md`): os `supervisor` ativos alimentam o campo Supervisor/Vendedor; **mudar o nome** ou inativar/excluir um supervisor afeta a carteira (a regra de carteira compara pelo **nome**).
- **Concessão de Créditos** (`concessao-creditos-spec.md`): `creditos.usuario_id` guarda quem lançou; como "excluir" agora inativa, a coluna Solicitante continua preenchida.
- **Banco de Dados** (`../12-banco-de-dados.md`): tabelas `usuarios` (e-mail único, `tipo_acesso` ENUM, `senha_temporaria`) e `usuarios_logs`.

---

## Índice de Decisões já tomadas

- **Os quatro perfis gerenciam usuários com os mesmos poderes (risco de escalada aceito)** — *Aprovado por: usuário, 2026-12-09* → [Ir para Regra](#acesso)
- **Supervisor com clientes na carteira não pode ser renomeado, inativado, excluído nem mudar de perfil** — *Aprovado por: usuário, 2026-12-09* → [Ir para Regra](#perfis)
- **"Excluir" usuário passa a inativar (Ver inativos / Reativar)** — *Aprovado por: usuário, 2026-12-09* → [Ir para Regra](#exclusao)
- **Só os 4 perfis com acesso aparecem na escolha de Tipo de Acesso (os outros 7 ficam no banco)** — *Aprovado por: usuário, 2026-12-09* → [Ir para Regra](#perfis)
- **Senha do administrador: mínimo 8, campo oculto, troca obrigatória no próximo login** — *Aprovado por: usuário, 2026-12-09* → [Ir para Regra](#senha)
- **Sessão do usuário interno revalidada a cada página (ativo e mesmo perfil)** — *Aprovado por: usuário, 2026-12-09* → [Ir para Regra](#exclusao)
- **Usuário não pode ter e-mail já usado por um cliente** — *Aprovado por: usuário, 2026-12-09* → [Ir para Regra](#campos)
- **Histórico de alterações de usuários, com botão Histórico (senha nunca gravada)** — *Aprovado por: usuário, 2026-12-09* → [Ir para Regra](#listagem)
- **Sem validação nova no servidor (mantido como está)** — *Aprovado por: usuário, 2026-12-09* → [Ir para Regra](#campos)
- **Sem proteção do último TI nem de auto-bloqueio (mantido como está)** — *Aprovado por: usuário, 2026-12-09* → [Ir para Regra](#exclusao)
- **Só quatro perfis (`comercial`, `financeiro`, `supervisor`, `tecnologia da informacao`) acessam a tela** — *Dev+Contexto (código em produção, 2026-12-09)* → [Ir para Regra](#acesso)
- **E-mail é o login e é único no banco** — *Dev+Contexto (código em produção, 2026-12-09)* → [Ir para Regra](#campos)
- **Onze valores de Tipo de Acesso, só quatro entram no portal admin** — *Dev+Contexto (código em produção, 2026-12-09)* → [Ir para Regra](#perfis)
- **Senha em hash bcrypt, com migração no login; em branco na edição = manter** — *Dev+Contexto (código em produção, 2026-12-09)* → [Ir para Regra](#senha)
- **Tipo Externo liga o 2FA por WhatsApp fora do IP liberado** — *Dev+Contexto (código em produção, 2026-12-09)* → [Ir para Regra](#tipo)
- **Não se exclui o próprio usuário logado** — *Dev+Contexto (código em produção, 2026-12-09)* → [Ir para Regra](#exclusao)

---

## Pendências para decidir <a name="pendencias"></a>

- [x] **Quem gerencia usuários:** decidido em 2026-12-09 — mantém os quatro perfis com poder total (ver [Acesso](#acesso)).
- [x] **Proteção do último TI e auto-bloqueio:** decidido em 2026-12-09 — mantém sem proteção (ver [Status e Exclusão](#exclusao)).
- [x] **Validação no servidor:** decidido em 2026-12-09 — mantém como está (ver [Campos](#campos)).
- [x] **Renomear/inativar/excluir supervisor:** decidido em 2026-12-09 — bloquear com aviso da quantidade de clientes; implementado (ver [Perfis de Acesso](#perfis)).
- [x] **Exclusão de usuário:** decidido em 2026-12-09 — troca por inativação; implementado (ver [Status e Exclusão](#exclusao)).
- [x] **Os sete perfis sem acesso:** decidido em 2026-12-09 — saem da lista de escolha, ficam no banco; implementado (ver [Perfis de Acesso](#perfis)).
- [x] **Senha:** decidido em 2026-12-09 — mínimo 8, campo oculto e troca obrigatória; implementado (ver [Senha](#senha)).
- [x] **Sessão de usuário inativado/alterado:** decidido em 2026-12-09 — revalidar a cada página; implementado (ver [Status e Exclusão](#exclusao)).
- [x] **E-mail igual ao de um cliente:** decidido em 2026-12-09 — impedir no cadastro de usuário; implementado (ver [Campos](#campos)).
- [x] **Histórico:** decidido em 2026-12-09 — registrar com botão Histórico; implementado (ver [Listagem](#listagem)).

---

## Changelog

| Versão | Data | O que mudou |
|---|---|---|
| 1 | 2026-12-09 | Criação inicial — spec derivada do código em produção (`admin/cadastros/usuarios.php`, `config.php` — `requireAdmin`, `usuario()`, `senhaHash`/`senhaConfere`, migrações —, `login.php`, `verificar-acesso.php`), em substituição a `usuarios.md`. Decisões do usuário **implementadas e testadas** em transações revertidas: trava de supervisor com carteira; "Excluir" vira inativação (Ver inativos/Reativar); só 4 perfis na escolha de Tipo de Acesso; senha do administrador com mínimo de 8, campo oculto e troca obrigatória; sessão revalidada a cada página; e-mail de cliente barrado; histórico (`usuarios_logs`) com botão Histórico; hash da senha removido do HTML. Mantidos como estão: quatro perfis com poder total, sem proteção do último TI, sem validação nova no servidor. Nenhuma pendência aberta; usuário encerrou a etapa. Status → 🟢 Aprovado. |

---

Voltar ao [índice de Cadastros](../04-cadastros-comerciais.md).
