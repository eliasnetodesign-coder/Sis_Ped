# Contas a Receber / Pagar (Comercial) — Especificação

> Documento de especificação funcional. Define **como deve se comportar**,
> não como foi implementado. Atualizar sempre que uma decisão for tomada.
> Relacionado: `../financeiro/financeiro-spec.md` (telas do Financeiro), `concessao-creditos-spec.md`, `bonus-material-apoio-spec.md`.
> **Escopo:** as duas telas `admin/cadastros/contas-receber.php` e `admin/cadastros/contas-pagar.php` (versão "Comercial")
> e o que fazer com elas. As regras dos títulos em si (situação, exclusão, validação) pertencem às telas do **Financeiro**
> (`admin/financeiro/contas-receber.php` e `contas-pagar.php`) e serão especificadas junto com o Módulo Financeiro.
> **Origem:** esta spec foi escrita a partir do código em produção (2026-12-10) e **substitui** o antigo `contas-comercial.md`,
> que descrevia as duas telas como se fizessem parte do menu Comercial — elas não têm link em nenhum menu.

**Versão:** 1 · **Última atualização:** 2026-12-10 · **Status:** 🟢 Aprovado

---

## Situação das Telas do Comercial <a name="situacao"></a>

### Regra definida
> As telas do Comercial são **cópias sem link no menu** das telas do Financeiro; abrem só por URL direta.

- **O que existem:** `admin/cadastros/contas-receber.php` (títulos a receber de clientes) e `admin/cadastros/contas-pagar.php` (contas a pagar a fornecedores). O menu lateral só leva às versões de `admin/financeiro/`.
- **Mesmos dados:** gravam e leem as mesmas tabelas `contas_receber` e `contas_pagar` das telas do Financeiro; o código é quase idêntico.
- **Diferenças para as do Financeiro:** não têm os cards de resumo (Em Aberto, Vencido, Pago); ordenam por vencimento **decrescente** (o Financeiro, crescente); aceitam também o perfil `supervisor` (a trava é `requireAdmin()`, enquanto a do Financeiro é `comercial`, `financeiro` e `tecnologia da informacao`).
- **Hoje:** as duas páginas só redirecionam (ver [Destino](#destino)); o comportamento descrito acima é o de **antes** da decisão de 2026-12-10.
- **Impacto em Legados:** não aplicável. Hoje há 3 títulos a receber e 2 contas a pagar.

---

## Destino das Telas do Comercial <a name="destino"></a>

### Regra definida
> As duas telas do Comercial passam a **redirecionar** para as do Financeiro; existe uma única tela por assunto.

- **Redirecionamento** *(decidido em 2026-12-10; implementado)*: abrir `admin/cadastros/contas-receber.php` ou `contas-pagar.php` leva (HTTP 303) à tela equivalente em `admin/financeiro/` (que já aceita `comercial`, `financeiro` e `tecnologia da informacao`), **preservando a query string** (ex.: `?situacao=vencido`). As páginas antigas não têm formulário, não leem dados e não gravam nada — inclusive um POST direto só redireciona; links antigos salvos continuam funcionando. *(Motivo: elimina código duplicado e o risco de as cópias divergirem; as regras dos títulos serão decididas uma só vez.)*
- **Efeito no Supervisor:** o `supervisor` deixa de ter acesso a essas telas por URL direta, igual ao que o menu já fazia.
- **Impacto em Legados:** não aplicável; nenhum dado é alterado.

---

## Regras dos Títulos (decididas no Módulo Financeiro) <a name="regras-titulos"></a>

### Regra definida
> Situação, exclusão e validação dos títulos valem para as telas do Financeiro e serão especificadas no **Módulo Financeiro**.

- **Quem consome `contas_receber`:** o portal do cliente (Financeiro e dashboard: totais a vencer, vencido e pago), a **Média de Atraso** de Concessão de Créditos e do Bônus MA (títulos pagos após o vencimento).
- **Estado atual dos títulos** (válido para as telas do Financeiro e as cópias): situação escolhida à mão (`aberto`, `pago`, `vencido`, `cancelado`) — **nada** muda a situação para "vencido" sozinho (hoje 2 títulos "aberto" já vencidos); sem validação no servidor (cliente, valores, datas, coerência entre situação e data de pagamento — hoje 1 título "pago" sem data de pagamento); exclusão **física**; Líquido = Valor − Descontos; linha vermelha quando "vencido".
- **Impacto em Legados:** não aplicável.

---

## Critérios de Aceite <a name="criterios"></a>

- [ ] Dado um usuário autenticado, quando abre `admin/cadastros/contas-receber.php`, então é redirecionado para `admin/financeiro/contas-receber.php`; o mesmo para `contas-pagar.php`.
- [ ] Dado um POST enviado direto às páginas antigas do Comercial, quando recebido, então nada é gravado (a página só redireciona).
- [ ] Dado o perfil `supervisor`, quando segue o redirecionamento, então a tela do Financeiro o recusa (sem acesso).
- [ ] Dado o perfil `comercial`, `financeiro` ou `tecnologia da informacao`, quando segue o redirecionamento, então vê a tela do Financeiro com os cards de resumo.

---

## Dependências e Impactos Cruzados

- **Módulo Financeiro** (`../financeiro/financeiro-spec.md`): é onde vivem as telas e as regras dos títulos; os itens daqui estão nas [pendências](../financeiro/financeiro-spec.md#pendencias) de lá (2026-12-11).
- **Concessão de Créditos** (`concessao-creditos-spec.md`) e **Bônus MA** (`bonus-material-apoio-spec.md`): a Média de Atraso lê `contas_receber`.
- **Portal do Cliente** (`../09-portal-cliente-spec.md`): as telas Financeiro e Dashboard do cliente leem `contas_receber`.

---

## Índice de Decisões já tomadas

- **As telas do Comercial não têm link no menu; abrem só por URL direta** — *Dev+Contexto (código em produção, 2026-12-10)* → [Ir para Regra](#situacao)
- **As telas do Comercial passam a redirecionar para as do Financeiro** — *Aprovado por: usuário, 2026-12-10* → [Ir para Regra](#destino)
- **As regras dos títulos (situação, exclusão, validação) ficam para a spec do Módulo Financeiro** — *Aprovado por: usuário, 2026-12-10* → [Ir para Regra](#regras-titulos)

---

## Pendências para decidir <a name="pendencias"></a>

- [x] **Regras dos títulos:** decidido em 2026-12-10 — tratadas na spec do Módulo Financeiro. **Itens a levar para lá:** situação "vencido" automática (hoje 2 títulos "aberto" já vencidos), validação no servidor, exclusão física x inativação, coerência entre "pago" e data de pagamento (hoje 1 título "pago" sem data).

---

## Changelog

| Versão | Data | O que mudou |
|---|---|---|
| 1 | 2026-12-10 | Criação inicial — spec derivada do código em produção (`admin/cadastros/contas-receber.php`, `contas-pagar.php` e as equivalentes de `admin/financeiro/`), em substituição a `contas-comercial.md`. Decisão do usuário: as telas do Comercial passam a redirecionar para as do Financeiro (implementada e testada por HTTP: 303 com query string preservada e POST direto sem gravar nada). As regras dos títulos ficam para a spec do Módulo Financeiro. Nenhuma pendência aberta; usuário encerrou a etapa. Status → 🟢 Aprovado. |

---

Voltar ao [índice de Cadastros](../04-cadastros-comerciais.md) · Ver também [Módulo Financeiro](../financeiro/financeiro-spec.md).
