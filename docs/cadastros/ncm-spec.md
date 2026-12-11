# NCM — Especificação

> Documento de especificação funcional. Define **como deve se comportar**,
> não como foi implementado. Atualizar sempre que uma decisão for tomada.
> Relacionado: `produtos-spec.md` (usa ncm_id), `../pedidos/margem-fiscal-spec.md` (Detalhamento Fiscal),
> `../12-banco-de-dados.md`.
> **Escopo:** CRUD de NCM e sua tabela filha `ncm_estados` (ICMS por estado).
> O cálculo fiscal nos pedidos está em `../pedidos/margem-fiscal-spec.md#fiscal`.

**Versão:** 3 · **Última atualização:** 2026-12-09 · **Status:** 🟢 Estável

---

## Campos do NCM <a name="campos"></a>

### Regra definida
> O NCM é identificado pelo **código NCM** (obrigatório); os demais campos
> fiscais são opcionais e armazenados com até 4 casas decimais.

- **Código NCM:** texto, **obrigatório** e **único** — chave de identificação fiscal do produto; o sistema rejeita criação/edição com código já existente entre os NCMs ativos. Exibido como badge na listagem.
- **Produto / Categoria (`nome_categoria`):** texto, **opcional** — rótulo descritivo para facilitar a busca; é o título do accordion na listagem. Quando vazio, o accordion exibe o próprio código NCM como fallback.
- **CEST:** texto, opcional — código de substituição tributária; sem validação de formato no sistema.
- **II (Imposto de Importação) %:** numérico, até 4 casas decimais, nullable (`null` = não informado = 0 no cálculo fiscal) — armazenado mas **não utilizado** no Detalhamento Fiscal atual; mantido para referência futura.
- **IPI %:** numérico, até 4 casas decimais, nullable — **utilizado** no Detalhamento Fiscal: soma ao Total dos Produtos para compor o Total da Nota Fiscal.
- **PIS Network % / COFINS Network %** (`pis`, `cofins`): numéricos, até 4 casas decimais, nullable — **utilizados** no Detalhamento Fiscal e na margem para a empresa Network (embutidos no preço, não somam à NF).
- **PIS Accademia % / COFINS Accademia %** (`pis_accademia`, `cofins_accademia`) *(adicionado em 2026-08-13)*: numéricos, até 4 casas decimais, nullable (default `0`) — **utilizados** no cálculo de margem (bloco das demais empresas, ex.: Accademia) e carregados no Detalhamento Fiscal; os únicos PIS/COFINS cadastrados além dos da Network.
- **Código único por categoria** *(implementado em 2026-12-09; ajustado no mesmo dia)*: a comparação ignora pontos, traços e espaços (`3305.90.00` = `33059000`) e só considera NCMs **ativos**. O mesmo código com **categorias diferentes** (`nome_categoria`, sem diferenciar maiúsculas) é **permitido** — decisão do usuário, porque o cadastro tem `3305.90.00` em "Outras Preparações Capilares" e em "Tintura para o cabelo". Criar/editar com código **e** categoria já usados por outro NCM ativo é rejeitado ("Já existe um NCM ativo com este código e categoria.").
  - **Impacto em Legados:** nenhum — os NCMs 13 e 14 (`3305.90.00`, categorias diferentes) continuam válidos e editáveis.
- **Status:** `ativo` | `inativo` — default `ativo` (coluna criada em 2026-12-09, NCMs existentes ficaram `ativo`); controla visibilidade nos selects de produto e nos filtros padrão.

---

## Estados — ICMS por UF <a name="estados"></a>

### Regra definida
> Cada NCM pode ter alíquotas de ICMS definidas para cada um dos 27 estados
> e para a linha extra de SP Lucro Real/Presumido; a tabela `ncm_estados` é substituída por completo a cada edição do NCM.

- **Lista de estados** *(implementado em 2026-12-09)*: as 27 UFs brasileiras (incluindo DF), armazenadas como **sigla de 2 caracteres** (ex: `"SP"`, `"RJ"`) — padroniza com `clientes.estado` e elimina ambiguidade de grafia. O formulário e a listagem exibem o nome por extenso com a sigla ao lado; a lista única fica em `ncmUfNomes()` (`config.php`). Valor fora da lista é ignorado ao salvar.
- **Linha `SP-LR`** *(regra de 2026-08-20)*: 28ª linha, "São Paulo (Lucro Real/Presumido)" — usada no lugar de `SP` quando o cliente é de SP e tem Regime Tributário **Lucro Real** ou **Lucro Presumido** (Simples Nacional e regime vazio usam `SP`). Não é uma UF; só existe em `ncm_estados`.
- **Campos por estado:**

  | Campo | Descrição | Uso no sistema |
  |---|---|---|
  | `icms_local` | ICMS quando UF do cliente = UF da empresa | **Utilizado** no Detalhamento Fiscal |
  | `icms_interestadual` | ICMS quando UF do cliente ≠ UF da empresa | **Utilizado** no Detalhamento Fiscal |
  | `indice_lp` | Índice LP | Armazenado; **não utilizado** no cálculo atual |
  | `red_base_lp` | Redução de base LP | Armazenado; **não utilizado** no cálculo atual |
  | `indice_sp_ls` | Índice SP/LS | Armazenado; **não utilizado** no cálculo atual |
  | `red_base_sp` | Redução de base SP | Armazenado; **não utilizado** no cálculo atual |
  | `fecep` | FECEP | Armazenado; **não utilizado** no cálculo atual |

- **Todos os campos de estado:** numéricos, até 4 casas decimais, nullable — campo vazio = `null` = não informado.
- **Substituição completa:** ao editar um NCM, todos os registros de `ncm_estados` daquele NCM são apagados e reinseridos — simplifica a lógica de edição; estados deixados em branco não geram registro.
- **Sem registro:** estado sem cadastro → alíquota `0` no Detalhamento Fiscal (regra do protótipo; não exibe erro).
- **Campos extras de estado** (`indice_lp`, `red_base_lp`, `indice_sp_ls`, `red_base_sp`, `fecep`): mantidos no ERP por paridade com o protótipo; armazenados mas sem uso no cálculo fiscal atual.
- **Impacto em Legados:** até 2026-12-09 `ncm_estados.estado` guardava o nome (`"São Paulo"`, `"São Paulo (LR/LP)"`, com grafias como `"Pernanbuco"`). A migração em `db()` (idempotente) converteu tudo para sigla / `SP-LR`.

---

## Listagem e Interface <a name="interface"></a>

### Regra definida
> NCMs são exibidos em um accordion, um item por NCM, ordenado por
> `nome_categoria`; os estados são exibidos em tabela dentro do accordion.

- **Accordion:** cada NCM é um item colapsável com título = `nome_categoria` + badges de código NCM e CEST + resumo dos percentuais (II, IPI, PIS/COFINS Network e Accademia) visível sem expandir.
- **Ativos / inativos** *(2026-12-09)*: a tela lista só NCMs ativos; o botão "Ver inativos" mostra os inativados, cada um com "Reativar" (rejeitado se já houver NCM ativo com o mesmo código).
- **Tabela de estados:** exibida dentro do accordion expandido; mostra todos os estados com alíquota cadastrada; estado sem registro não aparece na visualização.
- **Estado vazio:** exibe mensagem "Sem estados cadastrados." na tabela.
- **Formulário:** modal com campos do NCM + tabela inline scrollável com os 27 estados fixos; os valores já cadastrados são carregados no modal ao editar.

---

## Exclusão <a name="excluir"></a>

### Regra definida
> A exclusão de um NCM é um soft delete (`status = inativo`); bloqueada se
> existir produto ativo vinculado. *(Implementado em 2026-12-09; antes era `DELETE` físico.)*

- **Comportamento:** a ação marca o registro como `status = 'inativo'` — preserva o vínculo histórico com produtos e pedidos; os dados fiscais ficam disponíveis para leitura em pedidos já emitidos.
- **Bloqueio:** se existir ao menos um produto com `status = 'ativo'` vinculado ao NCM (`produtos.ncm_id`), a exclusão é **bloqueada** com mensagem de erro ("Existem produtos ativos vinculados a este NCM"). Produtos inativos não impedem a exclusão.
- **Aviso:** quando não houver bloqueio, exibe confirmação antes de efetivar o soft delete.
- **Listagem:** NCMs com `status = 'inativo'` deixam de aparecer na listagem padrão e nos selects de produto.
- **`ncm_estados`:** não são apagados no soft delete — os dados de estado permanecem, pois o NCM pode ser reativado.
- **Reativação:** pela lista de inativos; o NCM volta aos selects e à listagem padrão.
- **Pedidos e produtos antigos:** o Detalhamento Fiscal lê o NCM por `ncm_id`, sem filtrar status — NCM inativo continua valendo para o que já está vinculado. No formulário de Produto, o select lista os ativos e os inativos ainda vinculados a algum produto (marcados "(inativo)").
- **Importação de produtos:** busca o NCM pelo código só entre os **ativos**; se não achar, cria o registro mínimo.
- **Impacto em Legados:** coluna `status` criada na migração automática; todos os NCMs existentes ficaram `ativo`.

---

## Uso no Detalhamento Fiscal (Pedidos) <a name="uso-fiscal"></a>

### Regra definida
> O NCM do produto alimenta o Detalhamento Fiscal do pedido; campos não
> cadastrados resultam em alíquota zero, sem erro.

- **Fonte:** o produto referencia `ncm_id`; o Detalhamento Fiscal lê `ncm.ipi`, `ncm.pis`, `ncm.cofins` (e os `*_accademia` para as demais empresas) e `ncm_estados.icms_local/icms_interestadual` pela sigla da UF do cliente (ou `SP-LR`).
- **IPI:** somado ao total dos produtos para compor o Total da Nota Fiscal.
- **PIS / COFINS / ICMS:** exibidos na tabela fiscal (embutidos no preço; não somam à NF).
- **Produto sem NCM:** alíquotas exibidas como zero no Detalhamento Fiscal — sem erro.
- **Estado sem registro em `ncm_estados`:** ICMS exibido como zero — sem erro.
- **ICMS local vs. interestadual:** determinado comparando a UF do cliente com a UF da empresa (configuração `EMPRESA_UF`); se iguais, usa `icms_local`; caso contrário, `icms_interestadual`.

---

## Critérios de Aceite

- [ ] Dado um NCM sem `nome_categoria`, quando salvo, então aparece na listagem usando o código NCM como fallback no título do accordion — não bloqueia.
- [ ] Dado um código NCM já existente entre os NCMs ativos, quando o usuário tenta criar outro com o mesmo código, então o sistema rejeita com mensagem de código duplicado.
- [ ] Dado um valor `ipi = 1.5000`, quando exibido na listagem accordion, então aparece formatado como `1,5%` (sem zeros à direita desnecessários).
- [ ] Dado um NCM com UF `SP` com `icms_local = 12` e `icms_interestadual = 7`, quando o Detalhamento Fiscal de um pedido de cliente com `estado = SP` é aberto, então exibe ICMS = 12%.
- [ ] Dado um NCM com UF `SP` com `icms_local = 12` e `icms_interestadual = 7`, quando o Detalhamento Fiscal de um pedido de cliente com `estado = RJ` é aberto, então exibe ICMS = 7%.
- [ ] Dado um NCM sem nenhum estado cadastrado, quando o Detalhamento Fiscal é aberto, então ICMS = 0% — sem mensagem de erro.
- [ ] Dado um cliente de SP com Regime Tributário Lucro Real e um NCM com linha `SP-LR` (`icms_local = 18`) e `SP` (`icms_local = 12`), quando o Detalhamento Fiscal é aberto, então usa o ICMS da linha `SP-LR`; com Simples Nacional, usa `SP`.
- [ ] Dado o código `3305.90.00` já usado por um NCM ativo da categoria "Xampus", quando se cria outro com `33059000` e a mesma categoria, então é rejeitado como duplicado; com categoria diferente, ou se o primeiro estiver inativo, é aceito.
- [ ] Dado um NCM com estados cadastrados, quando editado e salvo, então os estados anteriores são substituídos pelos novos (estados deixados em branco no formulário não persistem).
- [ ] Dado um NCM vinculado a um produto ativo, quando o usuário tenta excluir, então o sistema bloqueia com mensagem de erro — o soft delete não é efetuado.
- [ ] Dado um NCM vinculado apenas a produtos inativos (ou sem vínculos), quando o usuário confirma a exclusão, então o NCM recebe `status = inativo` e some da listagem; `ncm_estados` permanece intacto.

---

## Dependências e Impactos Cruzados

- **Produtos** (`produtos-spec.md`): `ncm_id` é FK de `produtos` → exclusão de NCM referenciado pode deixar produtos sem NCM (ver [Pendências](#pendencias)).
- **Detalhamento Fiscal** (`../pedidos/margem-fiscal-spec.md#fiscal`): lê `ncm.ipi/pis/cofins` e `ncm_estados.icms_local/icms_interestadual` — mudança de alíquota afeta apenas novos cálculos; pedidos já gravados usam os valores registrados no momento.
- **Importação de Produtos**: ao importar produtos via Excel, se o NCM informado não existir, é criado um registro mínimo (só com o código NCM); esses registros mínimos precisarão ter os demais campos preenchidos manualmente.

---

## Índice de Decisões já tomadas

- **Campos NCM:** código NCM obrigatório e único entre ativos **por categoria**; nome_categoria opcional (fallback = código); CEST, II, IPI, PIS/COFINS Network e Accademia opcionais; percentuais com até 4 casas decimais, nullable; campo `status` ativo/inativo — → [Ir para Regra](#campos)
- **Estados:** 27 UFs em sigla + linha `SP-LR`; campos extras mantidos; substituição completa a cada edição; estado vazio não gera registro; sem cadastro = alíquota 0 — → [Ir para Regra](#estados)
- **Interface:** accordion por NCM; tabela de estados inline; modal XL para criar/editar — → [Ir para Regra](#interface)
- **Exclusão:** soft delete (`status = inativo`); bloqueado se existir produto ativo vinculado; `ncm_estados` preservados — → [Ir para Regra](#excluir)
- **Uso fiscal:** IPI soma à NF; PIS/COFINS/ICMS embutidos; ICMS local vs. interestadual por UF do cliente vs. EMPRESA_UF — → [Ir para Regra](#uso-fiscal)

---

## Pendências para decidir <a name="pendencias"></a>

Nenhuma pendência aberta. Decidida em 2026-12-09: o mesmo código NCM é permitido com categorias diferentes (NCMs 13 e 14, `3305.90.00`).

---

## Changelog

| Versão | Data | O que mudou |
|---|---|---|
| 1 | 2026-08-04 | Criação inicial — spec do CRUD de NCM e `ncm_estados`, derivado do código do protótipo (`admin/cadastros/ncm.php`) e dos docs `../06-pedidos.md`, `../12-banco-de-dados.md`. 5 pendências identificadas. |
| 2 | 2026-08-04 | Pendências fechadas: código NCM único entre ativos; nome_categoria opcional (fallback = código); estado como sigla UF 2 chars; campos extras mantidos; exclusão alterada para soft delete bloqueado por produto ativo. Status → 🟢 Estável. |
| 3 | 2026-12-09 | Decisões da v2 **implementadas**: soft delete com bloqueio por produto ativo (+ "Ver inativos"/"Reativar"), código único entre ativos, `ncm_estados.estado` em sigla (migração automática). Documentados PIS/COFINS Accademia (2026-08-13) e a linha `SP-LR` (2026-08-20). Código único passou a valer **por categoria** (decisão do usuário, NCMs 13 e 14). Status → 🟢 Estável. |
