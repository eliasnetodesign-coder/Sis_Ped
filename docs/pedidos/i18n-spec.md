# Idioma e Moeda da Área do Cliente (i18n) — Especificação

> Documento de especificação funcional. Define **como deve se comportar**,
> não como foi implementado. Atualizar sempre que uma decisão for tomada.
> Relacionado: `../09-portal-cliente-spec.md` (portal do cliente), `../cadastros/clientes-spec.md#i18n` (campos Idioma e Moeda),
> `../cadastros/produtos-spec.md` (nomes do produto por idioma), `../cadastros/tabela-precos-spec.md` (preço por moeda e câmbio de segurança),
> `../cadastros/cotacao-cambio-spec.md` (cotação do dia e conversão em R$), `margem-fiscal-spec.md` (fiscal e margem em R$).
> **Escopo:** o idioma da área do cliente (PT, EN, ES): de onde vem, como os textos são traduzidos, nome do produto, formatação,
> o que fica fora da tradução, e um mapa de onde cada regra de **moeda** está especificada.
> **Não cobre:** as regras de moeda em si (preço por moeda, câmbio, cotação, conversão), que já têm spec própria (ver [Moeda](#moeda)).
> **Origem:** escrita a partir do código em produção (2026-12-11: `idiomaAtual()`, `t()`, `et()`, `htmlLang()`, `statusBadge()` em
> `config.php` e o dicionário `lang.php`); **substitui** `11-multimoeda-e-i18n.md` (a parte de multimoeda e o Bônus de Exportação
> já estão nas specs listadas em [Moeda](#moeda)).

**Versão:** 1 · **Última atualização:** 2026-12-11 · **Status:** 🟢 Aprovado

---

## Onde Vale a Tradução <a name="onde"></a>

### Regra definida
> Só a **área do cliente** é traduzida. O admin e as telas de antes do login ficam sempre em português.

- **Traduzido:** todas as telas de `cliente/*.php` (dashboard, novo pedido, meus pedidos, detalhe e PDF do pedido, bonificação selecionável, financeiro, perfil, seleção e troca de CNPJ), o layout (`layout/header.php` e `layout/footer.php`) quando o usuário é cliente, e `trocar-senha.php`.
- **Sempre em PT:** o admin inteiro, `login.php`, `verificar-acesso.php` (código por WhatsApp, só para usuários internos) e qualquer usuário que não seja cliente — `idiomaAtual()` devolve `pt` para eles.
- `<html lang>` acompanha o idioma (`htmlLang()`: `pt-BR`, `en` ou `es`).
- **Impacto em Legados:** não aplicável.

---

## Idioma do Cliente <a name="idioma"></a>

### Regra definida
> O idioma vem do cadastro do cliente (`clientes.idioma`: `pt`, `en` ou `es`, default `pt`) e só o admin o altera.

- **Leitura:** `idiomaAtual()` lê o idioma do cliente logado, uma vez por requisição; valor vazio ou fora de `en`/`es` vale `pt`.
- **Quem define:** o cadastro de clientes no admin (`../cadastros/clientes-spec.md#i18n`). A importação de clientes cria com `pt` e não altera o idioma de quem já existe.
- **O cliente não escolhe:** não há seletor de idioma no portal nem no perfil. *(Mantido em 2026-12-11.)*
- **Em 2026-12-11:** 1 cliente em `en` e 1 em `es` (ambos em USD); os demais 8.351 em `pt`.
- **Impacto em Legados:** não aplicável.

---

## Tradução dos Textos <a name="traducao"></a>

### Regra definida
> Cada texto da área do cliente é escrito em português e passa por `t()`; a frase em português é a própria chave do dicionário. Sem tradução, aparece em português.

- **`t($pt, ...$args)`:** em `pt` devolve a frase original; em `en`/`es` procura em `lang.php` (`['en' => [...], 'es' => [...]]`) e, se não achar, devolve a frase em português.
- **`et()`** = `t()` já escapado para HTML.
- **Placeholders:** `%s` no PHP (`t('%s pedido(s) encontrado(s).', $n)`); no JavaScript, `%1`…`%4` com o helper `_tfmt()` e um objeto `T` com as frases já traduzidas pelo PHP.
- **Status:** `statusBadge()` traduz os rótulos ("Aguardando Comercial", "Faturado", "Cancelado"…).
- **Mensagens (flash) e erros de validação** da área do cliente também passam por `t()`.
- **Dicionário em 2026-12-11:** 278 frases em `en` e as mesmas 278 em `es`; as telas usam 272 frases literais.
- **Lacunas em 2026-12-11:** 4 frases usadas sem tradução — "Campanhas Atingidas" e "Brinde" (detalhe do pedido), "Mostrar/ocultar menu" e "Alternar tema claro/escuro" (dicas do menu) —, e o botão **"Bônus MA"** do menu lateral do cliente está escrito direto, sem `t()`. A **Observação** da campanha (texto do cartão no quadro de campanhas) só existe em português. **Mantido assim** *(decidido em 2026-12-11)*: essas frases seguem em português para clientes EN/ES.
- **Impacto em Legados:** não aplicável.

---

## Nome do Produto <a name="produto"></a>

### Regra definida
> O produto tem nomes próprios por idioma no cadastro e não passa pelo dicionário. Em todo o portal, o cliente vê o nome no seu idioma.

- **Campos:** `produtos.desc_cliente_pt`, `desc_cliente_en`, `desc_cliente_es` (`../cadastros/produtos-spec.md`).
- **Catálogo do novo pedido:** mostra `desc_cliente_{idioma}`; vazio → `descricao_pt`.
- **Demais telas do portal** (resumo do carrinho no novo pedido, detalhe do pedido, PDF, dashboard, bonificação selecionável, quadro de campanhas e avisos de bônus): mostram `desc_cliente_{idioma}` do cadastro do produto; vazio → o nome gravado no pedido (`pedidos.descricao_produto`) ou `descricao_pt`. *(Decidido em 2026-12-11.)*
- **Vale também para clientes `pt`:** eles passam a ver o `desc_cliente_pt` nessas telas, como já veem no catálogo.
- **Não muda:** o pedido continua gravando o nome em português (`descricao_produto`), e o admin continua mostrando esse nome.
- **Busca do catálogo:** encontra o produto pelo nome no idioma do cliente ou pelo nome em português.
- **Função:** `nomeProdutoCliente($produtoId, $nome)` (`config.php`); para usuários internos devolve o nome recebido.
- **Em 2026-12-11:** dos 321 produtos ativos, 221 têm nome em EN, 221 em ES e 245 em PT de cliente.
- **Impacto em Legados:** não aplicável.

---

## Formatação de Números, Datas e Moeda <a name="formatacao"></a>

### Regra definida
> Em PT e ES, números e datas seguem o padrão brasileiro. Em EN, números no padrão inglês e datas com o mês por extenso, sem ambiguidade entre dia e mês. O símbolo acompanha a moeda do cliente.

- **PT e ES:** valores `1.234,56` e datas `dd/mm/aaaa`.
- **EN** *(decidido em 2026-12-11)*: valores e quantidades `1,234.56`; datas no formato `11 Dec 2026` (com hora, quando houver: `11 Dec 2026 14:30`).
- **Símbolo:** `R$`, `US$` ou `€`, conforme a moeda, em todos os idiomas.
- **Onde vale:** todas as telas e o PDF da área do cliente, inclusive os valores montados em JavaScript (totais, resumo, quadro de campanhas). O admin continua no padrão brasileiro.
- **Funções:** `numCli()`, `pctCli()`, `moedaBR()`, `dataBR()`, `dataHoraBR()` e `localeNumero()` (JS) em `config.php`; como `idiomaAtual()` é `pt` para quem não é cliente, o admin não muda.
- **Impacto em Legados:** não aplicável (só exibição).

---

## Moeda: Onde Cada Regra Está <a name="moeda"></a>

### Regra definida
> A moeda do cliente (`clientes.moeda`: BRL, USD ou EUR) decide a coluna de preço e o símbolo no portal. Cada regra de moeda tem a sua spec.

| Regra | Onde está |
|---|---|
| Campo Moeda do cliente (default BRL) | `../cadastros/clientes-spec.md#i18n` |
| Coluna de preço por moeda (`colPrecoMoeda()`: BRL → `preco_padrao`, USD → `preco_dolar`, EUR → `preco_euro`; bonificação → `preco_network`) e câmbio de segurança | `../cadastros/tabela-precos-spec.md` |
| Cotação do dia, gravação em `pedidos.cotacao`, exibição "≈ R$" no admin e conversão dos totais em R$ | `../cadastros/cotacao-cambio-spec.md` |
| Portal na moeda do cliente, sem conversão para R$; Pix e crédito só em BRL | `../09-portal-cliente-spec.md#pagamento` |
| Bônus de Exportação (pedido bonificado de 5% para o canal Exportação) | `../09-portal-cliente-spec.md` e `../cadastros/canal-venda-spec.md#bonus-exportacao` |
| Detalhamento fiscal e margem sempre em R$; pedido em moeda estrangeira convertido pela cotação | `margem-fiscal-spec.md#exportacao` |
| Valores sempre em R$: saldos de crédito do cliente e o módulo Financeiro (contas a pagar e a receber) | `../cadastros/concessao-creditos-spec.md` e o bloco Financeiro (a especificar) |

- **Impacto em Legados:** não aplicável.

---

## Critérios de Aceite <a name="criterios"></a>

- [ ] Dado um cliente com idioma `en`, quando abre o dashboard, então os textos aparecem em inglês e `<html lang="en">`.
- [ ] Dado um cliente com idioma `es`, quando uma frase não está no dicionário, então ela aparece em português.
- [ ] Dado um usuário interno, quando abre qualquer tela do admin, então tudo fica em português.
- [ ] Dado um cliente com idioma `en` e um produto com `desc_cliente_en` preenchido, quando abre o catálogo do novo pedido, então vê o nome em inglês; sem `desc_cliente_en`, vê `descricao_pt`.
- [ ] Dado um cliente com idioma `es` e um pedido de um produto com `desc_cliente_es`, quando abre o detalhe, o PDF ou Meus Pedidos, então vê o nome em espanhol; o admin, no mesmo pedido, vê o nome em português.
- [ ] Dado um cliente `pt` ou `es` com pedido em USD, quando vê o valor, então aparece `US$ 1.234,56`.
- [ ] Dado um cliente `en` com pedido em USD, quando vê o valor no portal ou no PDF, então aparece `US$ 1,234.56` e a data do pedido como `11 Dec 2026`.
- [ ] Dado um usuário do admin, quando abre o mesmo pedido, então vê `US$ 1.234,56` e `11/12/2026`.

---

## Dependências e Impactos Cruzados

- **Clientes** (`../cadastros/clientes-spec.md#i18n`): o campo Idioma é a origem do idioma.
- **Produtos** (`../cadastros/produtos-spec.md`): nomes por idioma.
- **Portal do Cliente** (`../09-portal-cliente-spec.md`): todas as telas do portal usam `t()`; textos novos precisam entrar em `lang.php` nos dois idiomas.
- **Campanhas** (`../cadastros/campanhas-spec.md`): o quadro de campanhas do portal é traduzido pelo mesmo dicionário.

---

## Índice de Decisões já tomadas

- **Só a área do cliente é traduzida; admin e pré-login em PT** — *Dev+Contexto (código em produção, 2026-12-11)* → [Ir para Regra](#onde)
- **Idioma vem do cadastro do cliente, sem escolha no portal** — *Aprovado por: usuário, 2026-12-11 (mantido como está)* → [Ir para Regra](#idioma)
- **Frase em PT como chave; sem tradução cai para PT** — *Dev+Contexto (código em produção, 2026-12-11)* → [Ir para Regra](#traducao)
- **Produto com nome próprio por idioma, fora do dicionário** — *Dev+Contexto (código em produção, 2026-12-11)* → [Ir para Regra](#produto)
- **Nome do produto no idioma do cliente em todo o portal** (reserva: nome gravado no pedido); pedido e admin seguem em PT — *Aprovado por: usuário, 2026-12-11* → [Ir para Regra](#produto)
- **Lacunas de tradução mantidas** (4 frases, botão "Bônus MA" e Observação da campanha seguem em PT para EN/ES) — *Aprovado por: usuário, 2026-12-11* → [Ir para Regra](#traducao)
- **Formato EN:** números `1,234.56` e datas `11 Dec 2026` para clientes EN; PT, ES e admin no padrão brasileiro — *Aprovado por: usuário, 2026-12-11* → [Ir para Regra](#formatacao)

---

## Pendências para decidir <a name="pendencias"></a>

- [ ] **Moeda no dashboard do cliente:** os valores do dashboard (pedidos recentes, total faturado, saldos) saem sempre com `R$`, mesmo para cliente em USD/EUR, cujos pedidos estão em dólar ou euro. Encontrado nos testes de 2026-12-11; não é regra de idioma — decidir junto com o portal (`../09-portal-cliente-spec.md`).

---

## Changelog

| Versão | Data | Alteração |
|---|---|---|
| 1 | 2026-12-11 | Criação a partir do código em produção. Substitui `11-multimoeda-e-i18n.md`; a parte de moeda vira um mapa para as specs que já a cobrem. Decisões com o usuário: lacunas de tradução mantidas; nome do produto no idioma do cliente em todo o portal; formato EN (`1,234.56`, `11 Dec 2026`); idioma só pelo cadastro. **Implementado e testado** (`config.php`: `nomeProdutoCliente()`, `numCli()`, `pctCli()`, `dataHoraBR()`, `localeNumero()`, `moedaBR()`/`dataBR()` por idioma; telas de `cliente/`). Registrada a pendência da moeda no dashboard. |
