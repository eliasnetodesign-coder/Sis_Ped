# Autenticação e Controle de Acesso — Especificação

> Documento de especificação funcional. Define **como deve se comportar**,
> não como foi implementado. Atualizar sempre que uma decisão for tomada.
> Relacionado: `../cadastros/usuarios-spec.md` (cadastro, perfis, senha definida pelo admin, Interno/Externo),
> `../cadastros/clientes-spec.md#senha`, `../09-portal-cliente-spec.md#perfil` (regra de senha) e `#grupo`,
> `../cadastros/grupo-empresas-spec.md`, `../13-integracoes.md` (envio por WhatsApp).
> **Escopo:** entrada no sistema — `login.php`, `logout.php`, `trocar-senha.php`, `verificar-acesso.php` (2FA),
> as travas de rota de `config.php` (`usuario()`, `require*()`) e qualquer outro ponto que faça login.
> **Origem:** escrita a partir do código em produção (2026-12-11); **substitui** o antigo `02-autenticacao-e-acesso.md`,
> que dizia que as senhas eram guardadas em texto puro e que os perfis fora dos quatro principais tinham
> "acesso admin genérico" (nenhum dos dois é verdade hoje).

**Versão:** 2 · **Última atualização:** 2026-12-11 · **Status:** 🟡 Em definição

---

## Login <a name="login"></a>

### Regra definida
> Um formulário único para clientes e usuários internos, por e-mail e senha.

- **Busca:** primeiro em `clientes` (status `ativo`), depois em `usuarios` (status `ativo`), pelo e-mail.
- **Senha:** conferida por `senhaConfere()` (bcrypt); senha antiga em texto puro é aceita e regravada como hash no primeiro login certo (ver `../cadastros/usuarios-spec.md#senha`).
- **Erro:** "E-mail ou senha inválidos."; campos vazios: "Preencha o e-mail e a senha.".
- **Já logado:** quem abre o login é mandado ao `index.php`, que leva cada perfil à sua área.
- **Impacto em Legados:** não aplicável.

---

## Para Onde o Login Leva <a name="destino"></a>

### Regra definida
> Cliente vai ao portal (ou à escolha da empresa, se tiver grupo); usuário interno vai ao dashboard do admin.

- **Cliente sem grupo** (ou com grupo de um só cliente ativo) → `cliente/dashboard.php`.
- **Cliente em grupo com mais de um cliente ativo** → `cliente/selecionar-cnpj.php` (ver `../09-portal-cliente-spec.md#grupo`).
- **Usuário interno** → `admin/dashboard.php` (antes, se for o caso, o [2FA](#2fa)).
- **Impacto em Legados:** não aplicável.

---

## Senha <a name="senha"></a>

### Regra definida
> Senha guardada como hash; troca obrigatória quando marcada como temporária.

- **Armazenamento:** bcrypt (`senhaHash()`), em clientes e usuários; migração gradual no login.
- **Troca obrigatória:** com `senha_temporaria = 1`, a sessão recebe `must_change` e um modal obrigatório (no rodapé do layout) leva a `trocar-senha.php` antes de usar o sistema. A troca grava o hash e zera `senha_temporaria`.
- **Regra da senha escolhida pelo próprio usuário** *(decidida em 2026-12-08 na `../09-portal-cliente-spec.md#perfil`; implementada em 2026-12-11 com `senhaRegraErro()`, também no modal da troca obrigatória)*: no mínimo **6 caracteres**, com pelo menos **1 letra**, **1 número** e **1 caractere especial**, para clientes e usuários internos, na troca obrigatória (`trocar-senha.php`) e no Meu Perfil do cliente. Mensagem: "A senha deve ter no mínimo 6 caracteres, com pelo menos 1 letra, 1 número e 1 caractere especial.".
  - **Senha temporária definida pelo admin** no cadastro de usuários: continua com **8 caracteres**, sem composição, porque vale só até o primeiro acesso (`../cadastros/usuarios-spec.md#senha`).
  - **Impacto em Legados:** senhas atuais fora da regra continuam valendo; a regra só vale na próxima troca. A recusa específica de "123" saiu, porque a regra já a cobre.
- **Impacto em Legados:** ver acima.

---

## Verificação em Duas Etapas (2FA) <a name="2fa"></a>

### Regra definida
> Usuário interno **Externo** que entra de fora do IP liberado confirma um código enviado por WhatsApp.

- **Quando:** `usuarios.tipo_usuario = 'Externo'` e o IP de quem acessa (`ipCliente()`) é diferente de `IP_LIBERADO`.
- **Código:** 6 dígitos aleatórios, enviado ao celular por `enviarWhatsappCodigo()`; na sessão fica só o hash, a validade (`WHATSAPP_CODIGO_VALIDADE`, 10 minutos), o telefone mascarado e o contador de tentativas. O login só vale depois do código certo em `verificar-acesso.php`.
- **Limites:** 5 tentativas; código expirado ou tentativas esgotadas voltam ao login. "Reenviar" gera código novo e zera as tentativas.
- **Sem celular:** acesso bloqueado ("Acesso externo exige verificação por WhatsApp, mas não há celular cadastrado…"). **Falha no envio:** volta ao login com aviso.
- **Envio hoje:** simulado — grava em `whatsapp_logs` e `logs/whatsapp.log`, sem provedor real.
- **IP de quem acessa:** `ipCliente()` usa o primeiro destes cabeçalhos que tiver um IP válido: `CF-Connecting-IP`, `X-Forwarded-For`, `X-Real-IP`; senão, o endereço da conexão.
- **Impacto em Legados:** não aplicável.

---

## Perfis e Travas de Rota <a name="perfis"></a>

### Regra definida
> Só quatro perfis internos entram no admin; o cliente só no portal.

- **Perfis com acesso:** `comercial`, `financeiro`, `supervisor` e `tecnologia da informacao` (TI, que atua como Comercial **e** Financeiro). Os outros 7 valores de `tipo_acesso` logam e são devolvidos ao login (ver `../cadastros/usuarios-spec.md#perfis`).
- **Travas (`config.php`):**

| Função | Quem passa | Quem não passa |
|---|---|---|
| `requireLogin()` | qualquer sessão | vai ao login |
| `requireAdmin()` | `comercial`, `financeiro`, `supervisor`, TI | vai ao login |
| `requireComercial()` | `comercial`, `supervisor`, TI | volta ao dashboard com "Acesso restrito ao módulo Comercial." |
| `requireCliente()` | `cliente` | vai ao login |

- **Telas com trava própria:** o Módulo Financeiro aceita `comercial`, `financeiro` e TI (ver `../financeiro/financeiro-spec.md#acesso`).
- **Regra para código novo:** ao checar papel, incluir TI nos dois grupos (`comercial` e `financeiro`).
- **Impacto em Legados:** não aplicável.

---

## Sessão e Saída <a name="sessao"></a>

### Regra definida
> A sessão do usuário interno cai quando ele é inativado ou muda de perfil.

- **Conferência:** `usuario()` confere uma vez por requisição se o usuário interno continua `ativo` e com o mesmo perfil; se não, encerra a sessão com "Seu acesso foi alterado ou desativado. Entre novamente.". Falha de banco não derruba a sessão. Clientes não passam por essa conferência.
- **Sessão nova ao entrar** *(decidido e implementado em 2026-12-11)*: ao confirmar a senha (cliente ou usuário interno sem 2FA) e ao concluir o 2FA, o sistema gera um identificador de sessão novo (`session_regenerate_id(true)`). *(Motivo: um cookie de sessão plantado antes do login não dá acesso à conta.)*
- **Sair:** `logout.php` destrói a sessão e volta ao login.
- **Impacto em Legados:** não aplicável.

---

## Outros Pontos de Login <a name="outros"></a>

### Regra definida
> O único lugar que faz login é o `login.php`; nenhuma outra página aceita e-mail e senha.

- **Login de `am.php` removido** *(decidido e implementado em 2026-12-11)*: `admin/relatorios/am.php` passa a só exigir a sessão (`requireComercial()`), como as outras páginas; um POST com `login`/`senha` não cria sessão. *(Motivo: pulava o 2FA, mostrava a senha em caso de erro e nenhuma tela o usava.)*
- **Antes:** `admin/relatorios/am.php` (Relatórios A&M) aceitava `login` e `senha` por POST e criava a sessão do usuário interno **sem passar pelo 2FA**; com senha errada, mostrava na tela o e-mail e a senha enviados (`dd()`). Nenhuma tela do sistema usava esse login.
- **Impacto em Legados:** se alguma ferramenta externa usava esse POST, deixa de entrar e passa a precisar do `login.php`.

---

## Critérios de Aceite <a name="criterios"></a>

- [ ] Dado um cliente ativo sem grupo, quando entra com e-mail e senha certos, então vai ao dashboard do portal.
- [ ] Dado um cliente num grupo com outro cliente ativo, quando entra, então vai à escolha da empresa.
- [ ] Dado um usuário `marketing` ativo, quando entra com a senha certa, então volta ao login.
- [ ] Dado um usuário Externo com celular, entrando de fora do `IP_LIBERADO`, quando a senha confere, então só entra depois do código de 6 dígitos; na 5ª tentativa errada volta ao login.
- [ ] Dado um usuário com `senha_temporaria = 1`, quando entra, então precisa trocar a senha antes de usar o sistema.
- [ ] Dado um POST com `login` e `senha` válidos para `admin/relatorios/am.php` sem sessão, quando recebido, então nenhuma sessão é criada e a página manda ao login.
- [ ] Dada a nova senha "abc123" (sem especial) na troca obrigatória ou no Meu Perfil, quando enviada, então é recusada com a mensagem da regra; "abc12!" é aceita.
- [ ] Dado um navegador com cookie de sessão antes do login, quando o login (ou o 2FA) é concluído, então o identificador da sessão muda.
- [ ] Dado um usuário logado que é inativado, quando faz a próxima requisição, então a sessão cai com o aviso.

---

## Dependências e Impactos Cruzados

- **Usuários** (`../cadastros/usuarios-spec.md`): perfis, senha definida pelo admin (8 caracteres) e Interno/Externo.
- **Portal do Cliente** (`../09-portal-cliente-spec.md`): regra de senha e Meu Perfil; escolha de empresa do grupo.
- **Integrações** (`../13-integracoes.md`): envio do código por WhatsApp (simulado).

---

## Índice de Decisões já tomadas

- **Login, destino, senha em hash, 2FA, travas e conferência da sessão** como descritos — *Dev+Contexto (código em produção, 2026-12-11)* → [Ir para Regra](#login)
- **Só o `login.php` faz login; o login por POST de `am.php` é removido** — *Aprovado por: usuário, 2026-12-11* → [Ir para Regra](#outros)
- **Sessão nova (identificador trocado) ao entrar e ao concluir o 2FA** — *Aprovado por: usuário, 2026-12-11* → [Ir para Regra](#sessao)
- **Regra de senha (6 caracteres, letra, número e especial) nas senhas escolhidas pelo usuário; senha temporária do admin segue com 8** — *Aprovado por: usuário, 2026-12-08 (spec do Portal do Cliente) e 2026-12-11* → [Ir para Regra](#senha)

---

## Pendências para decidir <a name="pendencias"></a>

- [x] **Login escondido em `admin/relatorios/am.php`:** decidido em 2026-12-11 — removido. → [Outros Pontos de Login](#outros)
- [ ] **IP do 2FA lido de cabeçalhos:** o `CF-Connecting-IP` só é confiável atrás do Cloudflare; o Traefik do servidor não o apaga. Sem Cloudflare, quem o forjar com o `IP_LIBERADO` pula o 2FA. *Em 2026-12-11 o usuário deixou pendente para verificar se há Cloudflare na frente do site.* → [2FA](#2fa)
- [x] **Regra de senha:** decidido em 2026-12-11 — implementar como decidido em 2026-12-08; a senha temporária do admin segue com 8. → [Senha](#senha)

---

## Changelog

| Versão | Data | O que mudou |
|---|---|---|
| 1 | 2026-12-11 | Rascunho a partir do código em produção; substitui `02-autenticacao-e-acesso.md`. Corrigidos: senha em hash (não texto puro), perfis fora dos quatro sem acesso, conferência da sessão. Registrados o login de `am.php` e o IP por cabeçalho como pendências. |
| 2 | 2026-12-11 | Decisões com o usuário: login de `am.php` removido; regra de senha (6, letra, número, especial) nas senhas escolhidas pelo usuário, com a temporária do admin em 8; sessão nova ao entrar e ao concluir o 2FA. **Implementado e testado** (`am.php`, `login.php`, `verificar-acesso.php`, `trocar-senha.php`, `cliente/perfil.php`, `layout/footer.php`, `lang.php`, `senhaRegraErro()` em `config.php`). IP do 2FA segue pendente (verificar Cloudflare). |
