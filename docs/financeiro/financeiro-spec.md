# Módulo Financeiro — Especificação

> Documento de especificação funcional. Define **como deve se comportar**,
> não como foi implementado. Atualizar sempre que uma decisão for tomada.
> Relacionado: `../cadastros/contas-comercial-spec.md` (telas antigas do Comercial, que redirecionam para cá),
> `../cadastros/clientes-spec.md`, `../09-portal-cliente-spec.md#financeiro` (o cliente vê os próprios títulos),
> `../cadastros/bonus-material-apoio-spec.md` e `../cadastros/concessao-creditos-spec.md` (média de atraso).
> **Escopo:** o menu **Financeiro** do admin (`admin/financeiro/*`): Clientes, Fornecedores, Contas a Receber,
> Contas a Pagar, Ordens de Pagamento e Ordens de Investimento. **Fora do escopo:** o que é do A&M (Análise
> Financeira, Campanhas A&M e demais telas ligadas ao A&M), que não vai para specs por decisão do usuário (2026-12-11).
> **Origem:** escrita a partir do código em produção (2026-12-11); **substitui** o antigo `08-modulo-financeiro.md`.
> Por decisão do usuário, descreve as telas **como estão** e deixa as melhorias como pendências para quando o
> módulo for usado de verdade — o código não muda nesta versão.

**Versão:** 1 · **Última atualização:** 2026-12-11 · **Status:** 🟡 Em definição

---

## Uso Atual do Módulo <a name="uso"></a>

### Regra definida
> O módulo existe, mas **nunca foi usado**: as tabelas só têm os dados de exemplo da instalação.

- **Dados de hoje:** 11 registros, todos criados no mesmo segundo (2026-06-05 03:30) com datas de 2024 — 3 títulos a receber (NF-001 a NF-003), 2 contas a pagar, 2 fornecedores ("Distribuidora de Insumos SA", "Embalagens Brasil Ltda"), 2 ordens de pagamento e 2 de investimento.
- **Quem lê fora do módulo:** só `contas_receber` — o portal do cliente (tela Financeiro e totais do dashboard) e a **Média de Atraso** do Bônus MA e da Concessão de Créditos. Os 3 títulos de exemplo pertencem aos clientes 1 ("Distribuidora Beleza Ltda") e 2 ("Salão Top Style").
- **Moeda:** todos os valores do módulo são em **R$**, sem conversão (ver `../pedidos/i18n-spec.md#moeda`).
- **Impacto em Legados:** não aplicável.

---

## Acesso <a name="acesso"></a>

### Regra definida
> O menu Financeiro aparece para `financeiro` e TI; as páginas também aceitam o `comercial`.

- **Menu:** o grupo "Financeiro" só aparece para `financeiro` e `tecnologia da informacao`.
- **Páginas:** Fornecedores, Contas a Receber/Pagar e Ordens aceitam `comercial`, `financeiro` e `tecnologia da informacao`; o `comercial` chega a elas só pelo endereço (ou pelo redirecionamento das telas antigas do Comercial, ver `../cadastros/contas-comercial-spec.md#destino`). Outros perfis vão para o login.
- **Impacto em Legados:** não aplicável.

---

## Clientes <a name="clientes"></a>

### Regra definida
> O item "Clientes" do menu Financeiro abre o cadastro de clientes.

- `admin/financeiro/clientes.php` só redireciona para `admin/cadastros/clientes.php` (ver `../cadastros/clientes-spec.md`). Não há "visão financeira" própria do cliente (títulos, saldo devedor, limite), ao contrário do que dizia o antigo `08-modulo-financeiro.md`.
- **Impacto em Legados:** não aplicável.

---

## Fornecedores <a name="fornecedores"></a>

### Regra definida
> Cadastro simples de fornecedores, usado pelas Contas a Pagar.

- **Campos:** Código, **Razão Social** (obrigatória só no navegador), CNPJ, E-mail, Telefone, Cidade, UF e Status (`ativo`/`inativo`).
- **Lista:** Código, Razão Social, CNPJ, Cidade/UF, E-mail, Telefone, Status e Ações; busca por razão social ou CNPJ; ordem por razão social.
- **Operações:** criar, editar e excluir. A exclusão **apaga** o registro; as contas a pagar desse fornecedor ficam sem fornecedor (aparecem com "—").
- **Contas a Pagar** só oferecem fornecedores `ativo`.
- **Sem validação no servidor:** CNPJ sem formato nem unicidade; código sem unicidade.
- **Impacto em Legados:** não aplicável.

---

## Contas a Receber <a name="receber"></a>

### Regra definida
> Títulos a receber de clientes, lançados à mão, com situação escolhida pelo usuário.

- **Campos:** Nº Documento, Cliente (clientes `ativo`), Valor a Receber, Descontos, Situação (`aberto`, `pago`, `vencido`, `cancelado`), Data de Emissão, Vencimento e Pagamento.
- **Líquido** = Valor − Descontos.
- **Cards de resumo** (sem filtro, sobre todos os títulos): **Em Aberto**, **Vencido** e **Pago**, cada um com a soma do Líquido dos títulos naquela situação.
- **Lista:** Documento, Cliente, Valor, Desconto, Líquido, Emissão, Vencimento, Pagamento, Situação e Ações; filtro por situação (Todos, Aberto, Vencido, Pago, Cancelado); ordem por vencimento **crescente**; linha vermelha quando a situação é "vencido".
- **Situação manual:** nada muda a situação sozinho — um título "aberto" com vencimento passado continua "aberto" (os 2 títulos "aberto" de hoje já estão vencidos).
- **Sem validação no servidor:** cliente, valores e datas podem ficar vazios ou incoerentes (o título "pago" de hoje não tem data de pagamento).
- **Exclusão física:** o título é apagado.
- **Impacto em Legados:** não aplicável.

---

## Contas a Pagar <a name="pagar"></a>

### Regra definida
> Contas a pagar a fornecedores, com as mesmas regras das Contas a Receber e um campo de juros.

- **Campos:** Nº Documento, Fornecedor (fornecedores `ativo`), Valor a Pagar, Descontos, **Juros**, Situação, Data de Emissão, Vencimento e Pagamento.
- **Cards de resumo** (sem filtro): **Em Aberto** e **Vencido** somam `Valor − Descontos + Juros`; **Pago** soma só o **Valor**, sem descontos nem juros. (O antigo `08-modulo-financeiro.md` dizia que não havia cards.)
- **Lista:** Documento, Fornecedor, Valor, Desconto, Juros, Emissão, Vencimento, Pagamento, Situação e Ações (sem coluna de líquido); mesmo filtro, ordem e linha vermelha das Contas a Receber.
- **Mesmas lacunas das Contas a Receber:** situação manual, sem validação no servidor, exclusão física (hoje a conta "pago" também não tem data de pagamento).
- **Impacto em Legados:** não aplicável.

---

## Ordens de Pagamento <a name="ordens-pagamento"></a>

### Regra definida
> Registro simples de ordens de pagamento, sem fluxo de aprovação.

- **Campos:** Número, Descrição, Valor, Data e Status (`pendente`, `aprovado`, `cancelado`).
- **Lista:** Número, Descrição, Valor, Data, Status e Ações; filtro por status; ordem por data **decrescente**. Sem cards.
- **Status manual:** qualquer usuário com acesso escolhe o status no formulário; não há aprovação separada nem log.
- **Número livre:** digitado, sem sequência nem unicidade.
- **Exclusão física.**
- **Impacto em Legados:** não aplicável.

---

## Ordens de Investimento <a name="ordens-investimento"></a>

### Regra definida
> Como as Ordens de Pagamento, com o retorno esperado e o ROI das ordens aprovadas.

- **Campos:** Número, Descrição, Valor do Investimento, Retorno Esperado, Data e Status (`pendente`, `aprovado`, `cancelado`).
- **Cards de resumo** (só ordens `aprovado`, sem filtro): **Total Investido**, **Retorno Esperado** e **ROI Esperado** = `(Retorno ÷ Investimento − 1) × 100`, com 1 casa decimal; "—" quando não há investimento aprovado.
- **Lista:** Número, Descrição, Valor, Retorno Esperado, Data, Status e Ações; filtro por status.
- **Mesmas lacunas das Ordens de Pagamento:** status manual, número livre, exclusão física.
- **Impacto em Legados:** não aplicável.

---

## Critérios de Aceite <a name="criterios"></a>

- [ ] Dado o perfil `financeiro` ou TI, quando abre o menu, então vê o grupo Financeiro com Clientes, Fornecedores, Contas a Receber, Contas a Pagar, Ordens de Pagamento, Ordens de Investimento (e a Análise Financeira, do A&M).
- [ ] Dado o perfil `comercial`, quando abre `admin/financeiro/contas-receber.php` pelo endereço, então vê a tela; dado o `supervisor`, então vai para o login.
- [ ] Dado "Clientes" no menu Financeiro, quando clicado, então abre o cadastro de clientes.
- [ ] Dado um título a receber de R$ 100 com R$ 10 de desconto e situação "aberto", quando a tela abre, então o Líquido é R$ 90 e o card Em Aberto soma R$ 90.
- [ ] Dada uma conta a pagar de R$ 100, desconto R$ 10 e juros R$ 5, quando está "aberto", então soma R$ 95 em Em Aberto; quando está "pago", então soma R$ 100 em Pago.
- [ ] Dadas duas ordens de investimento aprovadas (R$ 1.000 → retorno R$ 1.200 e R$ 1.000 → R$ 1.000), quando a tela abre, então o ROI Esperado é 10%.
- [ ] Dado um fornecedor com contas a pagar, quando excluído, então as contas continuam e aparecem sem fornecedor.

---

## Dependências e Impactos Cruzados

- **Contas do Comercial** (`../cadastros/contas-comercial-spec.md`): as telas antigas redirecionam para cá; as regras dos títulos que lá ficaram para "o Módulo Financeiro" estão nas [Pendências](#pendencias) desta spec.
- **Portal do Cliente** (`../09-portal-cliente-spec.md#financeiro`): o cliente vê os próprios títulos de `contas_receber`; a situação manual e os dados de exemplo aparecem lá também.
- **Bônus MA e Concessão de Créditos**: a Média de Atraso lê `contas_receber` (pago depois do vencimento); título "pago" sem data de pagamento não entra na média.

---

## Índice de Decisões já tomadas

- **A spec descreve o módulo como está; melhorias ficam como pendências até o módulo ser usado** — *Aprovado por: usuário, 2026-12-11* → [Ir para Regra](#uso)
- **O que é do A&M fica fora das specs** (Análise Financeira, Campanhas A&M) — *Aprovado por: usuário, 2026-12-11*
- **Acesso, telas, campos, cards e exclusão** como descritos — *Dev+Contexto (código em produção, 2026-12-11)* → [Ir para Regra](#acesso)

---

## Pendências para decidir <a name="pendencias"></a>

Para decidir quando o módulo for usado de verdade:

- [ ] **Dados de exemplo:** apagar os 11 registros de 2024 antes do uso real? Os 3 títulos a receber aparecem no portal dos clientes 1 e 2 e entram na média de atraso. → [Uso Atual](#uso)
- [ ] **Acesso do `comercial`:** as páginas o aceitam, mas o menu não mostra o Financeiro para ele. Mostrar o menu, ou tirar o acesso? → [Acesso](#acesso)
- [ ] **Situação "vencido" automática:** título "aberto" com vencimento passado vira "vencido" sozinho? (vem da `contas-comercial-spec.md`) → [Contas a Receber](#receber)
- [ ] **Validação no servidor** dos títulos: cliente/fornecedor, valores ≥ 0, datas, e "pago" exigir data de pagamento (vem da `contas-comercial-spec.md`). → [Contas a Receber](#receber)
- [ ] **Exclusão física x inativação** de títulos, fornecedores e ordens (vem da `contas-comercial-spec.md`). → [Fornecedores](#fornecedores)
- [ ] **Card "Pago" das Contas a Pagar:** soma só o valor, enquanto Em Aberto e Vencido somam valor − desconto + juros. Usar a mesma conta nos três? → [Contas a Pagar](#pagar)
- [ ] **Fornecedores:** validar CNPJ e exigir CNPJ/código únicos? → [Fornecedores](#fornecedores)
- [ ] **Ordens:** número automático e único; aprovação separada (quem aprova) e log? → [Ordens de Pagamento](#ordens-pagamento)

---

## Changelog

| Versão | Data | O que mudou |
|---|---|---|
| 1 | 2026-12-11 | Criação a partir do código em produção; substitui `08-modulo-financeiro.md`. Corrigido o que o doc antigo dizia de Clientes (só redireciona) e das Contas a Pagar (têm cards). Decisões do usuário: descrever como está, com as melhorias em pendências; A&M fora das specs. Nada mudou no código. |
