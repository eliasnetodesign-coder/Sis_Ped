# Portal do Cliente — Conceito

> Especificação **conceitual** do portal em que o cliente faz e acompanha os próprios pedidos,
> independente de sistema. Define **o que o portal faz** e **como deve se comportar**. Telas,
> banco de dados, tecnologia e integrações ficam a cargo do sistema que o implementar.
> Derivado de `09-portal-cliente-spec.md` (versão 5), sem as partes específicas de implementação
> (arquivos, tabelas, funções e o comportamento atual a ser corrigido).
> As regras de **campanha** estão em `cadastros/campanhas-spec-conceito.md`, e aqui entra só o
> uso delas no portal.

**Versão:** 1 · **Última atualização:** 2026-12-08

---

## Glossário <a name="glossario"></a>

| Termo | Significado |
|-------|-------------|
| **Cliente** | Empresa compradora (um CNPJ) cadastrada pela equipe interna. É o único usuário do portal. |
| **Grupo de empresas** | Conjunto de CNPJs do mesmo dono, que entram com um único login e escolhem com qual empresa operar. |
| **Empresa ativa** | O CNPJ com que o cliente está operando na sessão. Tudo o que o portal mostra e grava é dessa empresa. |
| **Pedido** | Um pedido de compra com um ou mais produtos, que tem um número e segue um fluxo de aprovação. |
| **Item** | Uma linha do pedido: um produto, a quantidade e o valor. |
| **Venda** | Pedido pago pelo cliente. Tem preço, descontos e forma de pagamento. |
| **Bonificação** | Pedido sem cobrança (brinde ou benefício). Valorizado pelo preço Network, sem descontos e sem forma de pagamento. |
| **Múltiplo de venda** | Quantidade de unidades da embalagem de venda do produto (ex.: caixa com 12). O cliente pede em múltiplos. |
| **Linha** | Classificação comercial do produto usada para agrupar o catálogo. |
| **Preço de tabela** | Preço do produto na moeda do cliente (R$, US$ ou €), antes de qualquer desconto. |
| **Preço Network** | Preço de referência da empresa, em R$, usado para valorizar bonificações e para calcular o valor fiscal (NF). |
| **NF (detalhamento fiscal)** | Valor que vai na nota fiscal: `Σ quantidade × preço Network × (1 + IPI)`. O cliente sempre paga pelo menos esse valor. |
| **Canal de venda** | Segmento comercial do cliente (ex.: Distribuidor, Varejo, Exportação). Define desconto, condição de pagamento e bônus. |
| **Campanha** | Regra comercial que dá desconto ou brinde quando o pedido cumpre condições (ver o conceito de Campanhas). |
| **Crédito** | Valor em R$ concedido manualmente ao cliente pela equipe interna e aprovado, que ele pode abater em pedidos. |
| **Bônus MA** | Bônus mensal de Material de Apoio: um percentual do que o cliente faturou no mês anterior, usado num pedido de bonificação. |
| **Bônus do canal** | Percentual da venda que alguns canais (ex.: Exportação) concedem como brinde selecionável a cada venda nova. |
| **Pix** | Forma de pagamento à vista com 5% de desconto, só para pedidos em R$. |
| **Cotação** | Taxa de câmbio do dia (US$ ou € para R$), guardada no pedido em moeda estrangeira no momento da criação. |
| **Título** | Conta a receber do cliente (boleto, fatura), lançada pela equipe financeira. |

---

## 1. Visão geral <a name="visao-geral"></a>

### Regra definida
> O portal permite ao cliente montar e enviar pedidos de compra, acompanhar cada pedido pelo fluxo
> de aprovação, usar seus benefícios (créditos, Bônus MA, brindes de campanha e do canal) e
> consultar seus títulos, sempre só com os dados da própria empresa.

- **Usuário:** só o cliente. A equipe interna (Comercial, Supervisor, Financeiro, TI) trabalha em outro ambiente, que aprova, ajusta e fatura os pedidos.
- **Áreas do portal:**
  1. **Dashboard:** resumo da situação do cliente *(em desenvolvimento)*.
  2. **Novo Pedido:** catálogo, campanhas, carrinho, resumo, pagamento e crédito.
  3. **Bônus MA:** atalho para um pedido de bonificação, visível só quando há saldo.
  4. **Meus Pedidos:** lista dos pedidos, com filtros por etapa.
  5. **Detalhe do pedido**, com edição enquanto o pedido está no Comercial.
  6. **Confirmação / PDF** do pedido.
  7. **Financeiro:** títulos a receber, só leitura *(em desenvolvimento)*.
  8. **Meu Perfil:** dados cadastrais só leitura e troca de senha.
- **Princípio geral:** tudo o que o cliente vê enquanto monta o pedido (preço, desconto, campanha, Pix, crédito, saldo MA) é **prévia**. O sistema recalcula e confere tudo no momento de gravar e só confia no que ele mesmo calculou (ver [Segurança e fonte de verdade](#seguranca)).

---

## 2. Acesso, sessão e isolamento <a name="acesso"></a>

### Regra definida
> O portal é exclusivo do cliente e sempre opera sobre a empresa ativa da sessão. Um cliente nunca
> vê nem altera dados de outro.

- **Login:** pelo **e-mail** do cliente, que é único entre os clientes, e senha.
- **Senha temporária:** quando a equipe interna define uma senha provisória, o cliente é obrigado a criar uma nova (seguindo a [regra de senha](#senha)) antes de usar qualquer tela.
- **Só cliente:** um usuário interno que tenta abrir uma tela do portal é mandado para o login (ou para o seu próprio ambiente). A tela de escolha de brinde é a exceção: é compartilhada com a equipe interna, que também lança pedidos com brinde.
- **Isolamento:** pedidos, títulos, créditos e bônus são sempre lidos e gravados para a empresa ativa. Mudar o identificador de um pedido no endereço não dá acesso a pedido de outro cliente: aparece "Pedido não encontrado." e o cliente volta para Meus Pedidos.
- **Barra superior:** razão social, CNPJ, identificação "Cliente" e Sair. Sair pede confirmação ("Deseja realmente sair?"). Para quem tem grupo de empresas, o nome da empresa abre a troca de empresa (ver [Grupo de empresas](#grupo)).
- **Menu:** Dashboard, Novo Pedido, Meus Pedidos, Financeiro e Meu Perfil. O botão **Bônus MA**, com o saldo, aparece só quando há saldo.
- **Visual:** sempre no tema claro, igual para todos os clientes.
- **Idioma:** todos os textos do portal em **português, inglês ou espanhol**, conforme o idioma do cadastro do cliente. Os nomes dos produtos têm tradução própria no cadastro do produto. Sem tradução, aparece o nome em português.
- **Moeda:** preços e valores de pedido na **moeda do cliente** (R$, US$ ou €). Créditos, Bônus MA, valor fiscal e títulos são sempre em R$.

---

## 3. Grupo de empresas <a name="grupo"></a>

### Regra definida
> Um login de um grupo de empresas escolhe com qual CNPJ operar e pode trocar durante a sessão, sem
> novo login.

- **Escolha no login:** quando o cliente pertence a um grupo com **mais de uma empresa ativa**, ele escolhe a empresa antes de entrar.
  - A tela mostra um cartão por empresa, com razão social, CNPJ e código, e já marca a empresa do login.
  - Há a opção "Sair e entrar com outra conta".
- **Troca durante a sessão:** pela opção Trocar Empresa, em que a empresa atual aparece marcada como "Atual".
- **Validação:** só pode ser escolhida uma empresa do grupo do login que continue ativa. Fora disso, aparece "Seleção inválida." ou "Empresa não encontrada." e a sessão não muda. A conferência é feita pelo sistema, e não pela tela, para que um envio alterado não dê acesso a outro CNPJ.
- **Efeito:** a empresa ativa muda, e pedidos, títulos, créditos, bônus e carrinho passam a ser os dela. O login (e-mail) continua o mesmo.
- **Retorno:** depois da troca, o cliente volta à página em que estava. Só são aceitos endereços internos do portal, e qualquer outro leva ao dashboard, para evitar redirecionamento para sites externos.

---

## 4. Senha e perfil <a name="senha"></a>

### Regra definida
> O cliente vê os próprios dados sem poder alterá-los e só troca a própria senha. A senha segue uma
> regra de composição única para todos os usuários do sistema e nunca é guardada em texto puro.

- **Dados só leitura:** e-mail (login), telefones, endereço completo, código, razão social, CNPJ, supervisor, canal de venda e status. O cadastro é mantido pela equipe interna, e a tela avisa: "Para alterar seus dados, entre em contato com o suporte.".
- **Regra de senha:** o objetivo é evitar senhas fracas como "123" ou "1234".
  - No mínimo **6 caracteres**.
  - Pelo menos **1 letra** (A–Z, maiúscula ou minúscula).
  - Pelo menos **1 número** (0–9).
  - Pelo menos **1 caractere especial** (qualquer caractere que não seja letra A–Z nem número).
  - A **confirmação** precisa ser igual à senha.
  - Mensagem: "A senha deve ter no mínimo 6 caracteres, com pelo menos 1 letra, 1 número e 1 caractere especial.".
- **Vale para todos:** clientes e usuários internos, em toda tela em que uma senha é definida (perfil, troca obrigatória de senha temporária e qualquer outra).
- **Trocar senha:** Nova Senha e Confirmar Senha são obrigatórias. A troca encerra a condição de senha temporária. Mensagens: "Informe a nova senha.", "As senhas não conferem." e "Senha alterada com sucesso!".
- **Armazenamento:** a senha não é guardada nem comparada em texto puro.

---

## 5. Ciclo de vida do pedido <a name="status"></a>

### Regra definida
> Todo pedido do portal nasce no Comercial e avança pelas etapas Comercial → Financeiro →
> Faturamento → Faturado. Em qualquer etapa antes do faturamento, ele pode ser reprovado ou cancelado
> pela equipe interna. O status vale para o pedido inteiro.

| Status | Significado | Rótulo para o cliente | Mensagem no detalhe | Cliente pode editar? |
|---|---|---|---|---|
| **Comercial** | Recebido, em análise pelo time Comercial. | Aguardando Comercial | "Aguardando análise do time Comercial." | **Sim** |
| **Financeiro** | Aprovado pelo Comercial, em análise de crédito e pagamento. | Aguardando Financeiro | "Em análise pelo time Financeiro." | Não |
| **Faturamento** | Aprovado pelo Financeiro, aguardando a emissão da nota. | Aguardando Faturamento | "Pedido aprovado, aguardando faturamento." (ícone de relógio, cor informativa) | Não |
| **Faturado** | Nota emitida. | Faturado | "Pedido aprovado e faturado." | Não |
| **Reprovado** | Recusado pelo Comercial ou pelo Financeiro. | Cancelado | "Pedido cancelado. Entre em contato com seu supervisor." | Não |
| **Cancelado** | Cancelado pela equipe interna. | Cancelado | "Pedido cancelado. Entre em contato com seu supervisor." | Não |

- **Pedido inteiro:** aprovações e reprovações valem para todos os itens do pedido. Um pedido nunca fica com itens em etapas diferentes.
- **Histórico:** toda mudança de status fica registrada, com quem fez, quando, o status anterior, o novo e os detalhes.
- **Pedidos bonificados** gerados a partir de uma venda (brinde de campanha, bônus do canal) são pedidos próprios, com número próprio, e seguem o mesmo fluxo.

---

## 6. Novo Pedido — Catálogo e preço <a name="catalogo"></a>

### Regra definida
> O cliente monta o pedido a partir dos produtos ativos, agrupados por linha, vendo o preço na sua
> moeda já com os seus descontos.

- **Produtos:** só os **ativos**, em abas por **linha**.
  - As linhas de Material de Apoio ficam juntas numa aba **MATERIAL DE APOIO**.
  - Cada aba mostra quantos produtos dela já têm quantidade no pedido.
- **Busca:** por nome, código ou código de barras. Mostra só os produtos encontrados e abre a aba do primeiro resultado.
- **Nome do produto:** no idioma do cliente, ou em português quando não houver tradução.
- **Quantidade:** digitada em **múltiplos** (caixas).
  - A **Quantidade Total** é `quantidade digitada × múltiplo do produto` e é o valor registrado no pedido.
  - Exemplo: múltiplo 12, o cliente digita 2, a Quantidade Total é 24 unidades.
  - Assim o pedido sempre respeita a embalagem de venda.
- **Preço unitário de venda:**

  ```
  preço unitário = preço de tabela (moeda do cliente) × (1 − (desconto do cliente + desconto do canal) / 100)
  ```

  - O **desconto do cliente** é fixo, definido no cadastro do cliente.
  - O **desconto do canal** é definido no cadastro do cliente, limitado ao teto do canal.
  - Os dois **somam** (com teto de 100%).
  - Exemplo: preço de R$ 100,00, desconto do cliente de 5% e do canal de 3%: preço unitário de R$ 92,00.
- **Desconto de campanha:** aplicado **por último**, de forma **multiplicativa**, sobre o preço já líquido (ver [Campanhas no pedido](#campanhas)).

  ```
  valor do item = Quantidade Total × preço unitário × (1 − % campanha / 100)
  ```

- **Descontos internos:** o desconto Comercial e o desconto da Diretoria por item existem, mas só a equipe interna os aplica, na análise do Comercial. No portal eles são sempre zero.
- **Preço de bonificação:** preço Network, sem nenhum desconto.

---

## 7. Campanhas no pedido <a name="campanhas"></a>

### Regra definida
> O portal mostra as campanhas válidas para o cliente e o progresso de cada uma. As regras de
> avaliação, desconto e brinde são as do conceito de Campanhas.

- **Quadro "Campanhas Ativas":**
  - Mostra só as campanhas aprovadas, ativas, vigentes e do público do cliente.
  - Pode ser **recolhido** e mostra o número de campanhas já atingidas.
  - Em cada campanha, uma barra de progresso por condição (comprado × mínimo) e uma do mínimo total, se houver. Até **3** barras ficam visíveis, e as demais em "ver mais".
  - Nas campanhas por faixas: marcas de cada faixa (atingidas e a próxima) e a frase "Faltam X para liberar Y% OFF".
  - Quando a campanha exige mesmas quantidades e elas diferem: "As quantidades das condições precisam ser iguais".
  - Quando a campanha tem mensagem ao cliente, a mensagem substitui a descrição técnica das condições.
  - O quadro é atualizado a cada mudança de quantidade e **não aparece** no pedido MA.
- **Aviso antes de enviar:** se o pedido atingiu alguma campanha, o modal **"Campanha atingida!"** lista os benefícios: o % de desconto, a faixa, os brindes × multiplicador ou o limite de escolha. "Voltar" cancela e "Continuar" envia, para o cliente confirmar sabendo o que vai ganhar.
- **Desconto gravado:**
  - Cada item recebe o **maior** % de campanha que o cobre. Os % de campanhas diferentes não se somam.
  - O % é **calculado pelo sistema** na gravação. Um % enviado pela tela não é aceito.
  - Um pedido de bonificação não recebe desconto de campanha.
- **Na edição:** itens que já existiam e **não tiveram a quantidade alterada** mantêm o % gravado. Itens **novos** ou com **quantidade alterada** são recalculados pelas campanhas vigentes (ver [Edição](#edicao)).

---

## 8. Carrinho e resumo <a name="carrinho"></a>

### Regra definida
> O carrinho fica salvo no navegador do cliente, separado por empresa, até o pedido ser gravado com
> sucesso. O resumo permite conferir e ajustar o pedido antes do pagamento.

- **Painel do carrinho:**
  - Cada item mostra `quantidade × múltiplo = total de unidades × preço`, a marca de campanha (quando houver) e o total do carrinho.
  - **Avançar** exige ao menos 1 item: "Adicione pelo menos um produto ao carrinho.".
  - **Limpar Carrinho** pede confirmação.
- **Persistência:**
  - O carrinho é salvo a cada alteração e restaurado ao abrir um novo pedido, mesmo depois de fechar o navegador.
  - Fica guardado **por empresa**, e trocar de CNPJ não mistura carrinhos.
  - Não é usado na **edição** de pedido nem no **pedido MA**.
- **Quando é apagado:** **só depois que o pedido é gravado com sucesso**. Se a gravação falhar, o cliente volta ao Novo Pedido com os mesmos itens e quantidades e vê a mensagem de erro.
- **Aviso de carrinho salvo:** ao entrar no dashboard com um carrinho salvo, aparece "Você tem N produto(s) salvos no carrinho…" com o link "Continuar pedido". O aviso some depois de **7 segundos**.
- **Resumo:**
  - Itens agrupados por linha, com subtotal por linha e Total Geral.
  - A quantidade continua editável no resumo.
  - A **Observação** (opcional) vale para o pedido inteiro.
- **Botão final:**
  - venda com escolha de pagamento: **"Avançar para Pagamento"**;
  - pedido MA ou canal com [condição de pagamento fixa](#pagamento): **"Finalizar Pedido"**, direto, sem o modal de pagamento.
- **Envio:** ao enviar, o botão fica desabilitado com "Processando...", para evitar pedido duplicado por clique duplo.

---

## 9. Forma de pagamento <a name="pagamento"></a>

### Regra definida
> Toda venda tem forma de pagamento. O Pix dá 5% de desconto sobre o total e, como o crédito, existe
> só para pedidos em R$. O canal pode fixar a forma de pagamento dos seus clientes.

- **Opções:** Pix, Boleto 30 dias, Boleto 30/60 e Boleto 30/60/90.
- **Obrigatória na venda:**
  - Sem seleção, o modal mostra "Selecione uma forma de pagamento para continuar.".
  - O sistema também recusa a gravação com a mesma mensagem, porque o Financeiro precisa da condição de pagamento para aprovar.
- **Pix:**
  - `desconto Pix = 5% × total do pedido`.
  - O desconto fica registrado no pedido, separado, sem alterar o valor dos itens.
  - O objetivo é incentivar o pagamento à vista.
- **Só em R$:**
  - Clientes em US$ ou € veem só as três opções de boleto e não veem o bloco de crédito.
  - O sistema recusa Pix e ignora crédito em pedido que não esteja em R$, porque o Pix é um meio de pagamento brasileiro e o crédito é concedido em R$.
- **Condição de pagamento fixa do canal:**
  - **Vazia:** o cliente escolhe a forma de pagamento.
  - **Preenchida** (A Vista, Pix ou um dos boletos): o modal não aparece, e o sistema grava a forma do canal, ignorando qualquer outra que venha da tela.
  - **Pix fixo:** recebe o desconto de 5%. Um cliente em US$ ou € de um canal com Pix fixo volta a escolher entre os boletos.
  - A condição fixa vale também para os pedidos lançados pela equipe interna para clientes do canal.
  - A condição é um dado próprio do canal, independente do nome e do bônus do canal.
- **Fechar o modal** limpa a seleção.
- **Pedidos de bonificação** (MA, brinde de campanha, bônus do canal) não têm forma de pagamento.
- **Total a Pagar** = `Total − desconto Pix − crédito aplicado` (ver [Cálculo do total](#calculo)).

---

## 10. Crédito do cliente <a name="credito"></a>

### Regra definida
> O cliente em R$ pode abater créditos aprovados, mas só sobre a parte do pedido que passa do valor
> fiscal (NF), já descontado o Pix. Cada uso fica registrado por pedido e por crédito.

- **Origem:** os créditos são lançados manualmente pela equipe interna (descrição, data, valor) e só podem ser usados depois de **aprovados**.
- **Crédito disponível:** soma dos saldos (`valor − valor já utilizado`) dos créditos aprovados do cliente.
- **Bloco de crédito no pagamento:**
  - Aparece só em venda em R$ com crédito disponível maior que zero.
  - Lista cada crédito disponível.
  - O cliente liga ou desliga o uso do crédito.
- **Limite por pedido:**

  ```
  NF     = Σ (Quantidade Total × preço Network × (1 + IPI / 100))
  limite = (total do pedido − NF) − desconto Pix
  crédito aplicado = menor entre (crédito disponível, limite)
  ```

  - O valor da nota fiscal é sempre pago. O crédito só abate o que fica acima dela.
  - **Limite ≤ 0:** aparece o alerta "Neste pedido não há diferença disponível…", o crédito é desligado e o pedido segue sem crédito.
  - **Crédito disponível maior que o limite:** o sistema pede confirmação para usar só o limite. O restante continua disponível para outro pedido.
- **Na gravação:**
  - O sistema calcula o limite de novo e nunca aplica mais que ele.
  - O valor é abatido dos créditos **do mais antigo para o mais novo** (pela data do crédito), para consumir primeiro o mais antigo.
- **Registro de uso:**
  - Cada abatimento registra **o pedido, o crédito e o valor**.
  - Um pedido que usou dois créditos tem dois registros.
  - Com isso, a devolução volta exatamente para os créditos de onde o valor saiu, e a equipe interna sabe em qual pedido cada crédito foi usado.
- **Exclusão de crédito:** um crédito que já foi usado (mesmo que parcialmente) não pode ser excluído pela equipe interna. Se o uso for devolvido numa edição de pedido, ele volta a poder ser excluído.

---

## 11. Cálculo do total — passo a passo <a name="calculo"></a>

### Regra definida
> Os valores de uma venda são calculados sempre na mesma ordem: itens, total, Pix, crédito e total a
> pagar.

1. **Valor de cada item** = `Quantidade Total × preço de tabela × (1 − (desconto cliente + desconto canal)/100) × (1 − % campanha/100)`.
2. **Total do pedido** = soma dos valores dos itens.
3. **Desconto Pix** = `5% × total do pedido`, se a forma for Pix (escolhida ou fixa do canal) e o pedido for em R$. Caso contrário, zero.
4. **NF** = `Σ Quantidade Total × preço Network × (1 + IPI/100)`.
5. **Crédito aplicado** = `menor entre (crédito disponível, (total − NF) − Pix)`, se o cliente ligou o crédito, o pedido é em R$ e o limite é positivo. Caso contrário, zero.
6. **Total a Pagar** = `total − Pix − crédito aplicado`.

**Exemplo:** venda em R$ com total de R$ 1.000,00, NF de R$ 800,00, Pix e R$ 500,00 de crédito disponível:

| Passo | Valor |
|---|---|
| Total do pedido | R$ 1.000,00 |
| Desconto Pix (5%) | R$ 50,00 |
| Limite de crédito = (1.000 − 800) − 50 | R$ 150,00 |
| Crédito aplicado (com confirmação, porque 500 > 150) | R$ 150,00 |
| **Total a Pagar** = 1.000 − 50 − 150 | **R$ 800,00** (igual à NF) |

---

## 12. Gravação do pedido <a name="gravacao"></a>

### Regra definida
> O pedido é gravado num bloco único, tudo-ou-nada: todos os itens com o mesmo número, no status
> Comercial, junto com o saldo MA, o Pix, o crédito e o histórico.

- **Pedido único:** todos os itens são gravados como **um só pedido**, tratado assim na aprovação, na listagem, no detalhe e no PDF.
- **Dados de cada pedido:**
  - status **Comercial**;
  - tipo: **venda** ou **bonificação**;
  - data do pedido (hoje);
  - supervisor do cliente;
  - moeda do cliente;
  - **cotação** do dia, só para pedidos de venda em US$ ou €;
  - % de campanha de cada item, forma de pagamento, desconto Pix, crédito aplicado e observação.
- **Cotação congelada:** a cotação gravada na criação não muda depois, mesmo que o câmbio mude. Pedidos em R$ e bonificações não têm cotação.
- **Número do pedido:** formato **`PAAMMNNNNN`**, curto, sem repetição e mostrando o mês do pedido.
  - **Composição:** `P` (pedido) + ano com 2 dígitos + mês com 2 dígitos + sequência de 5 dígitos que **volta a 00001 todo mês**.
  - **Exemplos:** `P261200001` é o 1º pedido de dezembro de 2026. `P270100001` é o 1º de janeiro de 2027.
  - **Limite:** 99.999 pedidos por mês.
  - **Um número por pedido:** todos os itens do pedido têm o mesmo número.
  - **Sequência única do sistema:** os pedidos do portal, os lançados pela equipe interna, os bonificados e os vindos de outros sistemas usam a mesma sequência. Dois pedidos nunca recebem o mesmo número, mesmo quando são gravados ao mesmo tempo.
  - **Pedido bonificado** gerado por uma venda (brinde de campanha ou bônus do canal) recebe o seu próprio número, o seguinte da sequência.
  - **Mês da sequência:** o mês em que o pedido é criado. Na edição, o pedido mantém o número.
- **Tudo-ou-nada:** itens (inclusão e, na edição, alteração e exclusão), consumo do saldo MA, desconto Pix, crédito (com os registros de uso) e histórico são gravados **juntos**.
  - **Falha em qualquer passo:** nada fica gravado. O cliente volta ao Novo Pedido (ou à edição) com o carrinho intacto e a mensagem "Erro: {mensagem}". Assim nunca fica pedido incompleto nem crédito abatido pela metade.
  - **Bonificação:** brindes de campanha e bônus do canal são gravados **depois**, fora do bloco. Se falharem, a venda continua gravada, porque o pedido do cliente é prioridade.
- **Histórico:** "Pedido criado pelo cliente" ou "Pedido editado pelo cliente", com a forma de pagamento e o crédito usado.
- **Itens inválidos:**
  - Item de produto que não está ativo é ignorado.
  - Sem nenhum item válido, aparece "Adicione ao menos um produto ao carrinho." e o cliente volta ao Novo Pedido.
- **Depois de gravar uma venda nova:** brinde fixo (se houver), depois a tela de escolha de brinde (se houver) e por fim a confirmação/PDF (ver [Bonificação no fechamento](#bonificacao)).

---

## 13. Bonificação no fechamento <a name="bonificacao"></a>

### Regra definida
> Numa venda nova, o brinde fixo de campanha é gerado automaticamente. Os brindes selecionáveis (de
> campanha ou do bônus do canal) levam a uma tela de escolha antes da confirmação.

- **Só em venda nova:** a edição de um pedido e os pedidos de bonificação (incluindo o MA) não geram brinde nem bônus do canal, para evitar brinde em dobro.
- **Brinde fixo de campanha:** pedido bonificado criado automaticamente com os produtos e quantidades da campanha × multiplicador. A confirmação mostra "Você foi bonificado!" com os itens.
- **Brinde selecionável de campanha:** o cliente escolhe os produtos até o limite da campanha (por quantidade ou por valor) × multiplicador. As regras completas estão no conceito de Campanhas.
- **Bônus do canal (ex.: Exportação):**
  - O canal com bônus maior que zero concede, a cada venda nova, um brinde selecionável por **valor** = **X% do valor da venda** (X definido no canal).
  - O cliente escolhe entre **todos os produtos ativos**.
  - O limite e os preços ficam na **moeda do cliente**, pelo preço de tabela, com o preço Network quando o produto não tem preço na moeda.
  - Ao abrir a tela, um aviso mostra o valor da venda, o percentual e o valor disponível para escolher, para o cliente entender de onde vem o bônus.
  - Na tela de escolha, entra como mais um cartão, igual a uma campanha selecionável por valor.
- **Tela de escolha:** título "Escolha seus produtos bônus".
  - Há um cartão por campanha (e um para o bônus do canal), com o limite e o contador "Selecionado: x / limite".
  - A quantidade escolhida respeita o múltiplo do produto.
  - Passar do limite em qualquer cartão mostra "Limite excedido" e desabilita "Confirmar bônus". O sistema confere o limite de novo ao gravar.
  - **Pular** pede confirmação: "Concluir sem escolher bônus? Você não poderá selecionar depois.". Pulando, nenhum brinde é criado.
  - Depois da escolha (ou de pular), o cliente vai para a confirmação/PDF.
- **Uma única vez:** a escolha só pode ser feita logo após a venda. Recarregar a tela depois de concluir leva para Meus Pedidos, sem permitir escolher de novo.
- **Pedido bonificado:** valorizado pelo preço mostrado na escolha, com número próprio, no status Comercial, sem cotação e com referência à venda de origem.

---

## 14. Bônus de Material de Apoio (MA) <a name="bonus-ma"></a>

### Regra definida
> Todo mês, a equipe interna pode aprovar para o cliente um bônus igual a um percentual do que ele
> faturou no mês anterior. O cliente usa esse saldo num pedido de bonificação de produtos de Material
> de Apoio, só no mês da aprovação. O sistema confere a aprovação, o saldo e o dono do bônus antes de
> gravar.

- **Percentual MA:** definido no cadastro do cliente (até 5%). Clientes com percentual zero não participam.
- **Aprovação:** mensal, pela equipe interna, que pode aprovar ou cancelar o bônus de cada cliente no mês.
- **Elegibilidade:** a última ação do **mês atual** para o cliente é "aprovado" e o percentual MA do cliente é maior que zero.
- **Saldo:**

  ```
  saldo MA = faturamento faturado do mês anterior (em R$) × percentual MA / 100 − valor já utilizado no mês
  ```

  Exemplo: R$ 10.000,00 faturados no mês anterior, 3% de MA e nada usado: saldo de R$ 300,00.
- **Validade:** o saldo vale **só no mês da aprovação**. O que não for usado **expira** na virada do mês e não acumula, porque o bônus é concedido mês a mês.
- **Avisos:**
  - card "Bônus MA" no dashboard;
  - botão Bônus MA no menu, com o saldo;
  - aviso "Bônus de Material de Apoio Disponível!" com os botões "Não" e "Sim, utilizar agora", exibido **uma vez por mês por sessão**.
- **Pedido MA:** é um benefício, não uma venda. Por isso:
  - mostra só a aba **MATERIAL DE APOIO**;
  - é gravado como **bonificação**, pelo preço Network e sem descontos;
  - não tem quadro de campanhas, carrinho salvo nem forma de pagamento.
- **Limite:** o total do pedido MA não pode passar do saldo.
  - Na tela, o pedido não avança e aparece "O valor do pedido (X) ultrapassa o saldo disponível de Bônus MA (Y).".
  - O sistema confere de novo ao gravar, com a mesma mensagem, e nada é gravado.
- **Conferência ao gravar:** o sistema é a fonte de verdade do Bônus MA.
  - Sem aprovação no mês ou com saldo zero, o pedido é recusado com "Você não possui Bônus MA disponível." e nada é gravado.
  - A aprovação, o saldo e (na edição) o total original do pedido são sempre lidos do registro do **próprio cliente da sessão**, nunca de dados enviados pela tela. Assim um envio alterado não cria bonificação sem bônus, não passa do saldo e não altera o saldo de outro cliente.
- **Consumo:** ao gravar, o valor utilizado do mês aumenta em `novo total − total original` (o total original é zero num pedido novo).
- **Edição de pedido MA:** permitida enquanto está no Comercial. O total original volta ao saldo antes da conferência, para o cliente poder reeditar sem gastar o saldo duas vezes.
  - Exemplo: pedido MA de R$ 200,00 editado para R$ 250,00 consome mais R$ 50,00.

---

## 15. Edição do pedido <a name="edicao"></a>

### Regra definida
> O cliente pode editar o próprio pedido enquanto ele está no Comercial. Depois disso, só a equipe
> interna altera. Toda edição passa pela mesma tela e pelas mesmas regras do Novo Pedido.

- **Entrada:** botão "Editar Pedido" no detalhe, só no status Comercial. Abre o Novo Pedido com todos os itens do pedido preenchidos.
- **Bloqueio:** um pedido em outro status ou de outro cliente mostra "Pedido não disponível para edição.".
- **Itens:** os existentes são atualizados, os novos entram no mesmo pedido e os que ficam com quantidade zero são excluídos.
- **Número:** o pedido mantém o número.
- **Campanha:** itens sem mudança de quantidade mantêm o % de campanha gravado, e itens novos ou com quantidade alterada são recalculados pelas campanhas vigentes. A regra é a mesma para o cliente e para a equipe interna.
- **Pagamento:** a forma é escolhida de novo, e o Pix é recalculado sobre o novo total.
- **Observação:** abre **preenchida** com a observação atual, que o cliente pode manter ou alterar.
- **Crédito:**
  - Ao editar, o crédito usado no pedido **volta ao saldo do cliente**, para os mesmos créditos de onde saiu (pelo registro de uso).
  - O cliente escolhe de novo se usa crédito, dentro do **novo limite**. O pedido nunca fica com crédito acima do limite.
  - O crédito reaplicado fica registrado no pedido resultante, mesmo que o item em que estava antes seja excluído.
  - Exemplo: o pedido tinha R$ 150,00 de crédito e o novo limite é R$ 100,00. Os R$ 150,00 voltam aos créditos de origem, e o cliente pode aplicar até R$ 100,00.
- **Bonificação:** a edição não gera brinde de campanha nem bônus do canal.
- **Carrinho salvo:** não é usado na edição.
- **Pedido MA:** ver [Bônus MA](#bonus-ma).
- **Só pela tela de pedido:** não existe outro caminho de edição pelo portal. Uma única regra de preço vale para criar e para editar.

---

## 16. Meus Pedidos <a name="meus-pedidos"></a>

### Regra definida
> Lista todos os pedidos do cliente, um por pedido (não por item), do mais recente para o mais
> antigo, com um filtro para cada etapa do fluxo.

- **Uma linha por pedido:** um pedido de vários produtos aparece uma vez, com a marca "N itens". Os pedidos bonificados aparecem como pedidos próprios.
- **Colunas:** Nº (com "N itens"), Data e hora, Tipo, Valor (total do pedido na moeda do pedido), Status e Detalhes.
- **Filtros:**
  - Todos;
  - Aguardando Comercial;
  - Aguardando Financeiro;
  - Aguardando Faturamento;
  - Faturado;
  - Cancelado.
- **Lista vazia:** "Nenhum pedido encontrado.". O rodapé mostra "N pedido(s) encontrado(s).".

---

## 17. Detalhe do pedido <a name="detalhe"></a>

### Regra definida
> Mostra o pedido completo, com valores na moeda do pedido, o que foi abatido (crédito e Pix) e o que
> falta pagar.

- **Informações:** tipo, data e hora, Valor Total, forma de pagamento, crédito aplicado, desconto Pix e observação. Com abatimentos, mostra o **Total a Pagar** com o valor bruto riscado.
- **Itens:** Produto, Código, Quantidade, Preço Unitário (`valor do item ÷ quantidade`, já líquido), Desconto (% de campanha do item) e Total. O rodapé traz Subtotal, Crédito, Pix e Total a Pagar.
- **Campanhas Atingidas:** quadro só informativo, recalculado a cada visualização com as campanhas vigentes e os preços atuais. O que vale para o pedido é o % de campanha gravado em cada item.
- **Mensagem por status:** conforme a tabela de [Ciclo de vida](#status).
- **Ações:** PDF, Voltar e, no Comercial, Editar Pedido.

---

## 18. Confirmação e PDF <a name="pdf"></a>

### Regra definida
> Todo pedido tem um documento de confirmação imprimível, na moeda em que foi feito, disponível logo
> após o pedido e a partir do detalhe.

- **Logo após o pedido:** a confirmação abre com a venda recém-gravada e a **impressão começa automaticamente**. Os brindes gerados aparecem no aviso de bonificação. Ao abrir, esse vínculo é descartado, e a confirmação seguinte só pelo detalhe.
- **Pelo detalhe:** o sistema confere se o pedido é do cliente e carrega o pedido inteiro, sem impressão automática.
- **Moeda:** símbolo e valores na **moeda gravada no pedido**, para que um pedido antigo não mude de moeda quando o cadastro do cliente muda.
- **Conteúdo:**
  - cabeçalho com o nome da empresa e "Confirmação de Pedido", status, tipo, data e supervisor;
  - dados do cliente: Razão Social, CNPJ/CPF, Cidade/Estado e Canal;
  - itens agrupados por linha, com subtotal por linha;
  - Subtotal, Crédito aplicado, Desconto Pix e Total a Pagar;
  - forma de pagamento, observação e "Gerado em" (data e hora).
- **Barra de ações** (não sai na impressão): aviso de bonificação, quando houver, e os botões "Meus Pedidos" e "Salvar / Imprimir PDF".
- **Sem pedido válido:** o cliente volta para Meus Pedidos.

---

## 19. Financeiro *(em desenvolvimento)* <a name="financeiro"></a>

### Regra definida
> O cliente consulta os próprios títulos a receber, só para leitura.

- **Só leitura:** o cliente não cria nem altera títulos, porque o lançamento é feito pela equipe financeira.
- **Cards:** Total, Em Aberto, Vencido e Pago, pelo **valor líquido** (`valor − descontos`), em R$.
- **Filtro:** Todos, Em Aberto, Vencido, Pago e Cancelado.
- **Lista:** Documento, Valor, Desconto, Líquido, Emissão, Vencimento, Pagamento e Situação. A ordem é pelo vencimento mais próximo, e os títulos vencidos aparecem em vermelho.
- **Lista vazia:** "Nenhum título encontrado.".
- A tela ainda está sendo construída. Novas regras podem entrar.

---

## 20. Dashboard *(em desenvolvimento)* <a name="dashboard"></a>

### Regra definida
> O dashboard resume a situação do cliente: andamento dos pedidos, valor faturado, títulos em aberto
> e Bônus MA disponível.

- **Cards de pedidos:** Total de Pedidos, Em Andamento (Comercial + Financeiro), Faturados e Cancelados. Ver os [pontos em aberto](#em-aberto) sobre a contagem.
- **Valor Faturado:** soma dos pedidos faturados **em R$**. Pedidos em US$ ou € são convertidos pela cotação gravada em cada pedido, o que dá um único total comparável para quem compra em mais de uma moeda.
- **Cards financeiros** (em R$): Boletos Vencidos e Boletos em Aberto (quantidade de títulos) e Saldo a Pagar (valor líquido dos títulos em aberto e vencidos).
- **Bônus MA:** card com o saldo e o aviso mensal (ver [Bônus MA](#bonus-ma)).
- **Últimos Pedidos:** os 5 mais recentes (Nº, Produto, Data, Quantidade, Valor, Status) e o link "Ver todos". Sem pedidos, mostra "Nenhum pedido encontrado.".
- **Aviso de carrinho salvo:** ver [Carrinho](#carrinho).
- A tela ainda está sendo construída, e a contagem dos cards ainda vai ser definida.

---

## 21. Canal de venda: o que o portal usa <a name="canal"></a>

### Regra definida
> O canal de venda do cliente define três comportamentos no portal, cada um por um dado próprio do
> canal e nunca pelo nome do canal.

| Dado do canal | Efeito no portal |
|---|---|
| **Desconto máximo %** | Teto do desconto do canal do cliente, aplicado em todos os preços de venda. |
| **Condição de Pagamento Fixa** | Vazia: o cliente escolhe. Preenchida: a forma é imposta e o modal de pagamento não aparece (ver [Forma de pagamento](#pagamento)). |
| **Bônus (pedido bonificado) %** | Maior que zero: a cada venda nova, brinde selecionável de X% da venda (ver [Bônus do canal](#bonificacao)). |

- Os três dados são independentes: mudar o nome do canal, o bônus ou a condição não altera os outros.

---

## 22. Segurança e fonte de verdade <a name="seguranca"></a>

### Regra definida
> A tela só mostra prévias. Toda regra de negócio é aplicada e conferida pelo sistema ao gravar, a
> partir dos próprios cadastros, e nunca de valores enviados pela tela.

O sistema, ao gravar um pedido, **confere ou recalcula**:

- [ ] que o usuário é um cliente e que o pedido (na edição) é da empresa ativa e está no Comercial;
- [ ] que cada produto existe e está ativo;
- [ ] o preço de tabela na moeda do cliente e os descontos de cliente e canal;
- [ ] o % de campanha de cada item, pelas campanhas vigentes (ignorando o % da tela);
- [ ] o tipo do pedido: só é bonificação MA se o cliente tem aprovação e saldo no mês;
- [ ] o saldo MA e o registro MA do próprio cliente;
- [ ] a forma de pagamento: obrigatória na venda, a do canal quando fixa, e Pix só em R$;
- [ ] o desconto Pix (5% do total recalculado);
- [ ] o crédito: só em R$, só créditos aprovados do cliente e nunca acima do limite;
- [ ] os limites dos brindes selecionáveis e do bônus do canal;
- [ ] a empresa escolhida na troca de CNPJ, que precisa ser do grupo e estar ativa;
- [ ] o endereço de retorno, que precisa ser interno do portal;
- [ ] a regra de senha em toda definição de senha.

---

## 23. Informações que o sistema precisa guardar <a name="dados"></a>

> Lista conceitual do que precisa ser guardado para as regras deste documento funcionarem. A forma
> de guardar (tabelas, campos, serviços) é decisão do sistema.

- **Cliente:** código, razão social, CNPJ/CPF, e-mail de login (único), senha (sem texto puro), indicação de senha temporária, idioma, moeda, canal de venda, desconto do cliente, desconto do canal, supervisor, percentual MA, endereço, telefones e status.
- **Grupo de empresas:** quais clientes pertencem ao mesmo grupo.
- **Canal de venda:** nome, desconto máximo, condição de pagamento fixa e bônus (pedido bonificado) %.
- **Produto:** código, código de barras, linha, nome por idioma, múltiplo de venda, status, preço de tabela por moeda, preço Network e IPI.
- **Pedido:** número, tipo (venda ou bonificação), data e hora, cliente, supervisor, moeda, cotação, status, forma de pagamento, desconto Pix, crédito aplicado, observação e referência à venda de origem (no bonificado).
- **Item do pedido:** produto, Quantidade Total, valor e % de campanha.
- **Histórico do pedido:** pedido, usuário, tipo de usuário, ação, status anterior, status novo, detalhes e data e hora.
- **Crédito:** cliente, descrição, data, valor, valor utilizado e histórico de aprovação.
- **Uso de crédito:** pedido, crédito e valor abatido.
- **Bônus MA do mês:** cliente, mês de referência, faturamento do mês anterior, percentual, valor, valor utilizado e histórico de aprovação e cancelamento.
- **Sequência de número de pedido:** último número usado em cada mês, sem repetição mesmo com gravações simultâneas.
- **Título a receber:** cliente, documento, valor, desconto, emissão, vencimento, pagamento e situação.
- **Cotação do dia:** taxa de US$ e € para R$, usada na criação dos pedidos.
- **Carrinho salvo:** no próprio navegador do cliente, por empresa.

---

## 24. Transição de dados existentes <a name="transicao"></a>

> Regras para implantar este conceito sobre uma base que já tem pedidos, senhas e créditos.

- **Número do pedido:** pedidos já existentes **mantêm o número antigo**, que pode estar impresso em documentos ou citado em outros sistemas. Só os pedidos novos usam `PAAMMNNNNN`.
- **Senhas:** as senhas atuais que não seguem a regra **continuam valendo**. A regra só é exigida na próxima troca, e ninguém é bloqueado no login. Passar a guardar a senha sem texto puro exige converter as senhas atuais.
- **Crédito sem registro de uso:** um pedido antigo que usou crédito não sabe de quais créditos o valor saiu. Na edição dele, o crédito aplicado volta aos créditos do cliente **começando pelo último consumido** (do mais novo para o mais antigo, entre os que têm valor utilizado).
- **Pix em moeda estrangeira:** um pedido antigo em US$ ou € que já tem Pix **fica como está**. A equipe interna ajusta manualmente se precisar. A regra "só R$" vale para pedidos novos.
- **Canal de exportação:** o canal que hoje é reconhecido como exportação pelo nome recebe, na implantação, os dados que reproduzem o comportamento atual: bônus de 5%, condição de pagamento fixa "A Vista" e, na visão do Financeiro, sem cálculo de Accademia. Os demais canais ficam com bônus 0 e condição vazia.
- **% de campanha:** itens já gravados mantêm o % de campanha da época, até serem alterados numa edição.
- **Bônus MA:** pedidos MA já gravados não mudam. Valores utilizados que estejam inconsistentes precisam de correção manual.

---

## 25. Catálogo de mensagens <a name="mensagens"></a>

| Situação | Mensagem |
|---|---|
| Pedido de outro cliente ou inexistente | "Pedido não encontrado." |
| Sair | "Deseja realmente sair?" |
| Avançar com carrinho vazio | "Adicione pelo menos um produto ao carrinho." |
| Gravação sem item válido | "Adicione ao menos um produto ao carrinho." |
| Venda sem forma de pagamento | "Selecione uma forma de pagamento para continuar." |
| Crédito sem diferença disponível | "Neste pedido não há diferença disponível…" |
| Falha na gravação | "Erro: {mensagem}" |
| Pedido MA acima do saldo | "O valor do pedido (X) ultrapassa o saldo disponível de Bônus MA (Y)." |
| Pedido MA sem bônus | "Você não possui Bônus MA disponível." |
| Aviso mensal MA | "Bônus de Material de Apoio Disponível!" ("Não" / "Sim, utilizar agora") |
| Edição de pedido não permitida | "Pedido não disponível para edição." |
| Pedido atingiu campanha | "Campanha atingida!" ("Voltar" / "Continuar") |
| Tela de escolha de brinde | "Escolha seus produtos bônus" · "Selecionado: x / limite" · "Limite excedido" |
| Pular a escolha de brinde | "Concluir sem escolher bônus? Você não poderá selecionar depois." |
| Brinde gerado | "Você foi bonificado!" |
| Carrinho salvo | "Você tem N produto(s) salvos no carrinho…" ("Continuar pedido") |
| Campanha por faixas | "Faltam X para liberar Y% OFF" |
| Campanha com mesmas quantidades | "As quantidades das condições precisam ser iguais" |
| Lista de pedidos vazia | "Nenhum pedido encontrado." |
| Rodapé de Meus Pedidos | "N pedido(s) encontrado(s)." |
| Lista de títulos vazia | "Nenhum título encontrado." |
| Perfil | "Para alterar seus dados, entre em contato com o suporte." |
| Senha fora da regra | "A senha deve ter no mínimo 6 caracteres, com pelo menos 1 letra, 1 número e 1 caractere especial." |
| Senha vazia | "Informe a nova senha." |
| Confirmação diferente | "As senhas não conferem." |
| Senha trocada | "Senha alterada com sucesso!" |
| Troca de empresa inválida | "Seleção inválida." · "Empresa não encontrada." |

Todas as mensagens existem em português, inglês e espanhol, conforme o idioma do cliente.

---

## Critérios de Aceite

**Acesso e grupo de empresas**

- [ ] Dado um usuário interno logado, quando abre uma tela do portal do cliente, então é mandado para o login ou para o seu ambiente.
- [ ] Dado o cliente A logado, quando abre o endereço de um pedido do cliente B, então vê "Pedido não encontrado." e volta para Meus Pedidos.
- [ ] Dado um cliente com senha temporária, quando entra, então precisa definir uma nova senha antes de usar qualquer tela.
- [ ] Dado um cliente cujo grupo tem 2 empresas ativas, quando faz login, então escolhe a empresa antes do dashboard.
- [ ] Dado a troca de empresa, quando o envio traz uma empresa fora do grupo, então aparece "Seleção inválida." e a sessão não muda.
- [ ] Dado a troca de empresa com retorno para um site externo, quando confirmada, então o cliente é levado ao dashboard.
- [ ] Dado um cliente com idioma inglês, quando abre o portal, então todos os textos aparecem em inglês, e os produtos sem nome em inglês aparecem em português.

**Catálogo, preço e carrinho**

- [ ] Dado um produto com múltiplo 12, quando o cliente digita 2, então a Quantidade Total é 24 e o item é gravado com 24 unidades.
- [ ] Dado um cliente com desconto de 5%, canal com 3% e um produto de R$ 100,00, quando abre o Novo Pedido, então o preço unitário é R$ 92,00.
- [ ] Dado um item de R$ 92,00 líquido com 10% de campanha, quando o pedido é gravado, então o valor unitário do item é R$ 82,80.
- [ ] Dado um produto inativo, quando o cliente abre o Novo Pedido, então ele não aparece no catálogo, e um envio com esse produto é ignorado na gravação.
- [ ] Dado um carrinho com itens e o navegador fechado, quando o cliente volta ao Novo Pedido, então os itens e quantidades são restaurados.
- [ ] Dado um carrinho salvo na empresa A, quando o cliente troca para a empresa B, então o carrinho de B não tem os itens de A.
- [ ] Dado um carrinho salvo, quando o cliente abre uma edição de pedido ou o pedido MA, então o carrinho salvo não é carregado.
- [ ] Dada uma falha ao gravar o pedido, quando o cliente volta ao Novo Pedido, então o carrinho tem os mesmos itens e a mensagem de erro aparece.
- [ ] Dado um pedido gravado com sucesso, quando a confirmação abre, então o carrinho salvo daquela empresa está vazio.
- [ ] Dado um clique duplo em enviar, quando o pedido é processado, então só um pedido é gravado.

**Campanhas**

- [ ] Dado um pedido que atinge uma campanha, quando o cliente clica em enviar, então vê "Campanha atingida!" com os benefícios e só envia ao clicar em "Continuar".
- [ ] Dado um % de campanha enviado pela tela num item que nenhuma campanha cobre, quando o pedido é gravado, então o item fica com 0% de campanha.
- [ ] Dado um item coberto por campanhas de 10% e 15%, quando o pedido é gravado, então o item recebe 15%.
- [ ] Dado um item gravado com 12% de campanha e a campanha depois alterada para 8%, quando o pedido é editado sem mudar a quantidade do item, então ele mantém 12%. Mudando a quantidade, recebe 8%.

**Pagamento e crédito**

- [ ] Dada uma venda sem forma de pagamento, quando o cliente tenta finalizar, então vê "Selecione uma forma de pagamento para continuar." e nada é enviado. Um envio sem forma é recusado pelo sistema.
- [ ] Dada uma venda em R$ de R$ 1.000,00 com Pix, quando é gravada, então o desconto Pix é R$ 50,00 e o valor dos itens não muda.
- [ ] Dado um cliente em US$ num canal sem condição fixa, quando abre o pagamento, então vê só as três opções de boleto e não vê o bloco de crédito.
- [ ] Dado um envio de pedido em US$ com Pix e crédito, quando o sistema grava, então recusa o Pix e não aplica crédito.
- [ ] Dado um canal com condição fixa "A Vista", quando o cliente desse canal chega ao resumo, então vê "Finalizar Pedido" sem o modal, e o pedido é gravado com "A Vista".
- [ ] Dado um canal com condição fixa "Boleto 30 dias", quando a equipe interna lança um pedido para um cliente desse canal, então o pedido é gravado com "Boleto 30 dias".
- [ ] Dado um canal com Pix fixo e um cliente em R$, quando a venda de R$ 1.000,00 é gravada, então o desconto Pix é R$ 50,00. Com um cliente em US$, ele volta a escolher entre os boletos.
- [ ] Dado um canal sem condição fixa, mesmo que o nome contenha "export", quando o cliente chega ao resumo, então vê o modal de pagamento.
- [ ] Dado um pedido em R$ de R$ 1.000,00 com NF de R$ 800,00, Pix e R$ 500,00 de crédito, quando o cliente liga o crédito e finaliza, então confirma o uso de R$ 150,00, e o Total a Pagar é R$ 800,00.
- [ ] Dado um pedido com NF maior ou igual ao total menos o Pix, quando o cliente liga o crédito, então vê o alerta de que não há diferença disponível e o crédito é desligado.
- [ ] Dados dois créditos aprovados, o mais antigo com saldo de R$ 100,00, quando um pedido usa R$ 150,00, então o mais antigo é zerado, o mais novo é abatido em R$ 50,00 e ficam dois registros de uso do pedido (R$ 100,00 e R$ 50,00).
- [ ] Dado um crédito lançado e ainda não aprovado, quando o cliente abre o pagamento, então esse crédito não aparece nem entra no disponível.

**Gravação e número**

- [ ] Dado um pedido de 3 produtos, quando é gravado, então é um único pedido com 3 itens, um só número, status Comercial e o histórico "Pedido criado pelo cliente".
- [ ] Dado que o último pedido de dezembro de 2026 foi `P261200041` (de qualquer origem), quando um novo pedido é gravado em dezembro de 2026, então recebe `P261200042`.
- [ ] Dado o primeiro pedido criado em janeiro de 2027, quando é gravado, então recebe `P270100001`.
- [ ] Dados dois pedidos gravados ao mesmo tempo, quando os números são gerados, então os dois recebem números diferentes.
- [ ] Dada uma venda nova que gera um brinde de campanha, quando os dois são gravados, então o bonificado recebe o número seguinte ao da venda.
- [ ] Dado um pedido antigo com número no formato anterior, quando é editado, então mantém o número.
- [ ] Dado um erro ao gravar o 3º de 5 itens, quando a gravação falha, então nenhum item, desconto Pix, crédito, registro de uso, saldo MA ou histórico daquele pedido fica gravado.
- [ ] Dada uma venda gravada cuja bonificação falha, quando o fluxo termina, então a venda continua gravada.
- [ ] Dada uma venda em US$, quando é gravada, então guarda a cotação do dia, e mudar o câmbio depois não altera essa cotação. Uma venda em R$ ou uma bonificação não guarda cotação.

**Bonificação no fechamento**

- [ ] Dada uma venda nova que atinge uma campanha de brinde selecionável, quando é gravada, então o cliente vai para "Escolha seus produtos bônus" antes da confirmação.
- [ ] Dada a tela de escolha com o limite excedido em um cartão, quando o cliente tenta confirmar, então "Confirmar bônus" fica desabilitado, e um envio acima do limite é recusado pelo sistema.
- [ ] Dada a tela de escolha, quando o cliente clica em Pular e confirma, então nenhum brinde é criado e ele vai para a confirmação.
- [ ] Dada a tela de escolha já concluída, quando o cliente recarrega a página, então vai para Meus Pedidos sem poder escolher de novo.
- [ ] Dado um canal com bônus de 5% e uma venda nova de US$ 2.000,00, quando é gravada, então o cliente pode escolher US$ 100,00 em produtos ativos, com preços em US$.
- [ ] Dado um canal com bônus 0% e nome contendo "export", quando o cliente faz uma venda nova, então nenhum bônus do canal é oferecido.
- [ ] Dada a edição de uma venda, quando é salva, então nenhum brinde nem bônus do canal é gerado.

**Bônus MA**

- [ ] Dado um Bônus MA aprovado no mês, 3% de MA e R$ 10.000,00 faturados no mês anterior, sem uso, quando o cliente abre o dashboard, então o card e o menu mostram R$ 300,00 e o aviso aparece uma única vez naquela sessão no mês.
- [ ] Dado um saldo MA de R$ 300,00 em novembro, sem uso, quando chega dezembro sem nova aprovação, então o card e o botão Bônus MA não aparecem.
- [ ] Dado um saldo de R$ 300,00, quando o cliente monta um pedido MA de R$ 350,00, então vê a mensagem de saldo ultrapassado e não avança. Um envio alterado com esse valor é recusado pelo sistema, e nada é gravado.
- [ ] Dado um cliente sem aprovação MA no mês, quando o sistema recebe um pedido de bonificação MA, então recusa com "Você não possui Bônus MA disponível." e nada é gravado.
- [ ] Dado um envio de pedido MA que aponta para o bônus de outro cliente, quando o pedido é gravado, então só o bônus do próprio cliente é alterado.
- [ ] Dado um pedido MA de R$ 200,00, quando o cliente o edita para R$ 250,00, então o valor utilizado no mês aumenta R$ 50,00.
- [ ] Dado o pedido MA, quando o cliente o monta, então só vê a aba Material de Apoio, sem campanhas e sem forma de pagamento, e o pedido é gravado como bonificação pelo preço Network.

**Edição**

- [ ] Dado um pedido no Financeiro, quando o cliente abre o detalhe, então o botão Editar Pedido não aparece, e tentar abrir a edição mostra "Pedido não disponível para edição.".
- [ ] Dado um pedido no Comercial com 3 itens, quando o cliente zera um item e salva, então o pedido fica com 2 itens.
- [ ] Dado um pedido com a observação "Entregar pela manhã", quando o cliente abre a edição, então o campo Observação vem com esse texto.
- [ ] Dado um pedido com R$ 150,00 de crédito, quando o cliente edita e o novo limite é R$ 100,00, então os R$ 150,00 voltam aos créditos de origem e o cliente pode aplicar até R$ 100,00.
- [ ] Dado um pedido com crédito, quando o cliente exclui na edição o item em que o crédito estava e reaplica o crédito, então o crédito continua registrado no pedido.
- [ ] Dado um pedido antigo com R$ 80,00 de crédito e sem registro de uso, quando é editado, então os R$ 80,00 voltam aos créditos do cliente começando pelo último consumido.

**Listagens, detalhe e PDF**

- [ ] Dados 2 pedidos do cliente (um com 3 itens), quando ele abre Meus Pedidos, então vê 2 linhas, uma com a marca "3 itens".
- [ ] Dado um pedido em Faturamento e outro Faturado, quando o cliente filtra "Aguardando Faturamento", então só o primeiro aparece. Filtrando "Faturado", só o segundo aparece.
- [ ] Dado um pedido em Faturamento, quando o cliente abre o detalhe, então vê "Pedido aprovado, aguardando faturamento." com ícone de relógio.
- [ ] Dado um pedido com Pix e crédito, quando o cliente abre o detalhe, então vê o Total a Pagar, o valor bruto riscado e as linhas de Crédito e Pix.
- [ ] Dado um pedido feito em R$ por um cliente que depois passou para US$, quando ele abre o PDF, então os valores aparecem em R$.
- [ ] Dado um pedido recém-gravado, quando a confirmação abre, então a impressão começa sozinha. Aberto pelo detalhe, não começa.
- [ ] Dado um título vencido, quando o cliente abre o Financeiro, então a linha aparece em vermelho e entra no card Vencido pelo valor líquido.

**Senha**

- [ ] Dado o perfil, quando o cliente salva "abc123" (sem caractere especial), então vê a mensagem da regra de senha e a senha não muda.
- [ ] Dado o perfil, quando o cliente salva "abc12!" com a confirmação igual, então a senha é trocada.
- [ ] Dado um usuário interno na troca obrigatória, quando informa "a1!b2" (5 caracteres), então a troca é recusada com a mesma mensagem.
- [ ] Dado um cliente cuja senha atual é "1234", quando faz login, então entra normalmente, sem troca obrigatória.
- [ ] Dada qualquer senha gravada, quando a base é consultada, então a senha não aparece em texto puro.

---

## Pontos em aberto <a name="em-aberto"></a>

> Ainda não decididos. O sistema não deve fixar uma regra para eles sem a decisão do negócio.

- [ ] **Dashboard:** os cards de pedidos e os "Últimos Pedidos" contam **pedidos** (como Meus Pedidos) ou **itens**?
- [ ] **Dashboard:** os pedidos em **Faturamento** entram em "Em Andamento" ou ganham um card próprio?
- [ ] **Dashboard:** o card "Cancelados" inclui os pedidos **Reprovados** e os **Cancelados**, ou só um deles?
- [ ] **Dashboard:** em "Últimos Pedidos", o valor de um pedido em US$ ou € aparece na moeda do pedido ou convertido para R$?
- [ ] **Bônus MA:** quais produtos podem entrar num pedido MA? Depende da regra de produto "pode ser vendido / pode ser bonificado", que será definida junto com a separação por canais de venda. Até lá, o pedido MA usa os produtos das linhas de Material de Apoio.
- [ ] **Meus Pedidos:** o filtro "Cancelado" deve trazer os pedidos Reprovados e os Cancelados? O cliente vê os dois com o mesmo rótulo, "Cancelado".
- [ ] **Preço sem a moeda do cliente:** o que fazer com um produto que não tem preço de tabela na moeda do cliente? Não vender a esse cliente, ou usar um preço de reserva (qual)?

---

## Índice de Decisões

- **Acesso:** só o cliente; tudo pela empresa ativa; isolamento total; tema claro; idioma e moeda do cliente — [Ir](#acesso)
- **Grupo de empresas:** escolha no login e troca na sessão, conferidas pelo sistema; retorno só para endereço interno — [Ir](#grupo)
- **Senha:** 6+ caracteres, letra, número e caractere especial, para todos os usuários; nunca em texto puro — [Ir](#senha)
- **Ciclo de vida:** Comercial → Financeiro → Faturamento → Faturado; Reprovado e Cancelado aparecem como "Cancelado"; edição só no Comercial — [Ir](#status)
- **Catálogo:** só produtos ativos; abas por linha; quantidade em múltiplos; preço da moeda com desconto de cliente + canal; campanha por último, multiplicativa — [Ir](#catalogo)
- **Campanhas:** quadro de progresso; modal "Campanha atingida!"; maior % por item, calculado pelo sistema; edição preserva itens sem mudança de quantidade — [Ir](#campanhas)
- **Carrinho:** salvo no navegador por empresa; fora da edição e do MA; apagado só após gravação com sucesso — [Ir](#carrinho)
- **Pagamento:** obrigatório na venda; Pix 5% sobre o total; Pix e crédito só em R$; condição fixa pelo canal — [Ir](#pagamento)
- **Crédito:** só aprovados; limite = (total − NF) − Pix; mais antigo primeiro; registro de uso por pedido e crédito — [Ir](#credito)
- **Cálculo:** itens → total → Pix → crédito → Total a Pagar — [Ir](#calculo)
- **Gravação:** tudo-ou-nada; número `PAAMMNNNNN` por pedido, sequência mensal única no sistema; bonificação fora do bloco — [Ir](#gravacao)
- **Bonificação:** só em venda nova; brinde fixo automático; escolha com limite conferido; Pular sem volta; bônus do canal = X% da venda na moeda do cliente — [Ir](#bonificacao)
- **Bônus MA:** % do faturamento do mês anterior; vale só no mês; pedido de bonificação pelo Network; tudo conferido pelo sistema — [Ir](#bonus-ma)
- **Edição:** só no Comercial; observação preenchida; crédito devolvido e reescolhido; sem bonificação nova — [Ir](#edicao)
- **Meus Pedidos:** um por pedido; filtro por etapa, com Faturamento e Faturado separados — [Ir](#meus-pedidos)
- **Detalhe e PDF:** na moeda gravada no pedido; Campanhas Atingidas informativas; impressão automática só após o pedido — [Ir](#detalhe)
- **Financeiro e Dashboard:** em desenvolvimento — [Ir](#financeiro)
- **Transição:** números antigos mantidos; senhas atuais valem até a troca; crédito antigo devolvido do último consumido — [Ir](#transicao)

---

## Changelog

| Versão | Data | O que mudou |
|---|---|---|
| 1 | 2026-12-08 | Criação. Conceito extraído de `09-portal-cliente-spec.md` v5, sem referências a arquivos, tabelas e funções do SisPed nem ao comportamento atual a ser corrigido. Incluídos o cálculo passo a passo, a tabela de status, as regras do canal usadas pelo portal, a lista de verificações do sistema, as informações a guardar, a transição de dados e o catálogo de mensagens. Ficam 7 pontos em aberto: os 5 do spec (4 do Dashboard e os produtos do pedido MA) e 2 encontrados nesta revisão (filtro "Cancelado" de Meus Pedidos e preço de produto sem a moeda do cliente). |
