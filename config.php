<?php
if (session_status() === PHP_SESSION_NONE) session_start();

define('DB_HOST', 'mariadb');
define('DB_NAME', 'sis_ped');
define('DB_USER', 'sis_ped_user');
define('DB_PASS', 'WFZ9STR344a1EbRDVzZf');
define('BASE_URL', '');
define('EMPRESA_UF', 'SP'); // UF da empresa — define ICMS local x interestadual no detalhamento fiscal
define('ASSETS_URL', BASE_URL . '/assets');
define('LAYOUT_PATH', __DIR__ . '/layout');

// Segurança de acesso — usuários do tipo "Externo" só dispensam verificação
// quando logam a partir deste IP. Fora dele, exige código por WhatsApp (2FA).
define('IP_LIBERADO', '201.6.128.102');
define('WHATSAPP_REMETENTE', '11 99982-5523'); // número que envia a verificação
define('WHATSAPP_CODIGO_VALIDADE', 600);        // validade do código, em segundos (10 min)

// Sistema Itallian Hairtech (A&M) — usado por "Importa Pedido" para localizar
// pedidos já lançados lá e trazer os itens (Código A&M + Qtd) para o SisPed.
// AEM_URL_ALT é o endereço alternativo (DDNS direto no servidor), usado automaticamente
// via aemBaseUrl() quando o endereço principal não responde.
define('AEM_URL',     'https://sistema.itallianhairtech.com.br');
define('AEM_URL_ALT', 'http://italliansp.ddns.com.br:3000');
define('AEM_LOGIN', 'I003');
define('AEM_SENHA', 'Itallian142');

function dd(...$vars)
{
    echo '<style>
        pre {
            background-color: #2d2d2d;
            color: #ccc;
            padding: 15px;
            border-radius: 8px;
            overflow-x: auto;
            font-family: monospace;
            white-space: pre-wrap;
            word-wrap: break-word;
        }
    </style>';

    foreach ($vars as $var) {
        echo '<pre>';
        var_dump($var);
        echo '</pre>';
    }

    //die();
}

/**
 * Base da URL do sistema A&M a usar nesta requisição: testa AEM_URL (endereço principal) com
 * timeout curto e, se não responder (fora do ar, rede etc.), cai para AEM_URL_ALT (DDNS direto
 * no servidor). Resultado cacheado em memória (static) — só testa uma vez por requisição, mesmo
 * chamando as funções do A&M várias vezes (ex.: analiseFinanceiraAEM faz dezenas de chamadas).
 */
function aemBaseUrl(): string {
    static $resolvida = null;
    if ($resolvida !== null) return $resolvida;
    if (!function_exists('curl_init')) return AEM_URL;

    $ch = curl_init(AEM_URL . '/cgi-bin/ITF/ITF.EXE');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_NOBODY         => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT        => 6,
        CURLOPT_SSL_VERIFYPEER => true,
    ]);
    curl_exec($ch);
    $semErro = (curl_errno($ch) === 0);
    curl_close($ch);

    $resolvida = $semErro ? AEM_URL : AEM_URL_ALT;
    return $resolvida;
}

/**
 * UFs do cadastro de NCM (sigla => nome exibido), na ordem do formulário. `SP-LR` é a linha de
 * ICMS de São Paulo para clientes Lucro Real/Presumido (não é uma UF; ver ncm-spec.md#estados).
 */
function ncmUfNomes(): array {
    return [
        'AC'=>'Acre','AL'=>'Alagoas','AM'=>'Amazonas','AP'=>'Amapá','BA'=>'Bahia','CE'=>'Ceará',
        'DF'=>'Distrito Federal','ES'=>'Espírito Santo','GO'=>'Goiás','MA'=>'Maranhão','MG'=>'Minas Gerais',
        'MS'=>'Mato Grosso do Sul','MT'=>'Mato Grosso','PA'=>'Pará','PB'=>'Paraíba','PE'=>'Pernambuco',
        'PI'=>'Piauí','PR'=>'Paraná','RJ'=>'Rio de Janeiro','RN'=>'Rio Grande do Norte','RO'=>'Rondônia',
        'RR'=>'Roraima','RS'=>'Rio Grande do Sul','SC'=>'Santa Catarina','SE'=>'Sergipe','SP'=>'São Paulo',
        'SP-LR'=>'São Paulo (Lucro Real/Presumido)','TO'=>'Tocantins',
    ];
}

/** Grafia antiga (nome gravado em ncm_estados.estado antes da sigla) => sigla. Usado só na migração. */
function ncmUfNomesLegado(): array {
    return [
        'Acre'=>'AC','Alagoas'=>'AL','Amazonas'=>'AM','Amapa'=>'AP','Bahia'=>'BA','Ceará'=>'CE',
        'Distrito Federal'=>'DF','Espirito Santo'=>'ES','Goias'=>'GO','Maranhão'=>'MA','Minas Gerais'=>'MG',
        'Mato Grosso Sul'=>'MS','Mato Grosso'=>'MT','Para'=>'PA','Paraíba'=>'PB','Pernanbuco'=>'PE',
        'Piauí'=>'PI','Paraná'=>'PR','Rio de Janeiro'=>'RJ','Rio Grande Norte'=>'RN','Rondônia'=>'RO',
        'Roraima'=>'RR','Rio Grande Sul'=>'RS','Santa Catarina'=>'SC','Sergipe'=>'SE','São Paulo'=>'SP',
        'São Paulo (LR/LP)'=>'SP-LR','Tocantins'=>'TO',
    ];
}

/**
 * Senhas (clientes.senha / usuarios.senha): guardadas como hash (`password_hash`). Contas antigas ainda
 * podem ter a senha em texto puro; ela é aceita no login e regravada como hash ao acertar (migração gradual).
 */
/**
 * Regra da senha escolhida pelo próprio usuário (troca obrigatória e Meu Perfil):
 * mínimo 6 caracteres, com 1 letra, 1 número e 1 caractere especial (autenticacao-spec#senha).
 * Devolve a mensagem de erro (já traduzida) ou null se a senha passa.
 */
function senhaRegraErro(string $senha): ?string {
    if (mb_strlen($senha) < 6 || !preg_match('/[A-Za-z]/', $senha)
        || !preg_match('/[0-9]/', $senha) || !preg_match('/[^A-Za-z0-9]/', $senha)) {
        return t('A senha deve ter no mínimo 6 caracteres, com pelo menos 1 letra, 1 número e 1 caractere especial.');
    }
    return null;
}

function senhaHash(string $senha, int $cost = 10): string {
    return password_hash($senha, PASSWORD_BCRYPT, ['cost' => $cost]);
}

/** true quando o valor guardado já é um hash gerado por password_hash(). */
function senhaEhHash(string $guardada): bool {
    $info = password_get_info($guardada);
    return $info['algo'] !== null && $info['algo'] !== 0;
}

/**
 * Confere a senha informada com a da linha de `clientes`/`usuarios` e, se acertar, migra o legado
 * (texto puro ou hash com custo antigo) para o hash atual. $row precisa trazer `id` e `senha`.
 */
function senhaConfere(string $tabela, array $row, string $informada): bool {
    if (!in_array($tabela, ['clientes', 'usuarios'], true)) return false;
    $guardada = (string)($row['senha'] ?? '');
    if ($guardada === '' || $informada === '') return false;
    if (senhaEhHash($guardada)) {
        if (!password_verify($informada, $guardada)) return false;
        if (!password_needs_rehash($guardada, PASSWORD_BCRYPT, ['cost' => 10])) return true;
    } elseif (!hash_equals($guardada, $informada)) {
        return false;
    }
    try {
        db()->prepare("UPDATE $tabela SET senha = ? WHERE id = ?")->execute([senhaHash($informada), (int)$row['id']]);
    } catch (Throwable $e) { /* não bloqueia o login se a regravação falhar */ }
    return true;
}

function db() {
    static $pdo = null;
    if ($pdo === null) {
        try {
            $pdo = new PDO(
                'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
                DB_USER, DB_PASS,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                 PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
            );
            try { $pdo->exec("ALTER TABLE pedidos ADD COLUMN lote_id VARCHAR(40) NULL"); } catch (PDOException $e) {}
            try { $pdo->exec("ALTER TABLE clientes MODIFY COLUMN email VARCHAR(255) NULL DEFAULT NULL"); } catch (PDOException $e) {}
            try { $pdo->exec("ALTER TABLE configuracoes MODIFY COLUMN valor TEXT NULL"); } catch (PDOException $e) {}
            try { $pdo->exec("UPDATE clientes SET email = NULL WHERE email = ''"); } catch (PDOException $e) {}
            try { $pdo->exec("ALTER TABLE tabela_precos ADD COLUMN preco_network DECIMAL(10,2) NULL DEFAULT NULL"); } catch (PDOException $e) {}
            try { $pdo->exec("ALTER TABLE tabela_precos ADD COLUMN preco_auxiliar DECIMAL(10,2) NULL DEFAULT NULL"); } catch (PDOException $e) {}
            try { $pdo->exec("ALTER TABLE pedidos ADD COLUMN desconto_campanha DECIMAL(5,2) NULL DEFAULT NULL"); } catch (PDOException $e) {}
            try { $pdo->exec("ALTER TABLE produtos ADD COLUMN desc_cliente_pt TEXT NULL"); } catch (PDOException $e) {}
            try { $pdo->exec("ALTER TABLE produtos ADD COLUMN desc_cliente_en TEXT NULL"); } catch (PDOException $e) {}
            try { $pdo->exec("ALTER TABLE produtos ADD COLUMN desc_cliente_es TEXT NULL"); } catch (PDOException $e) {}
            try { $pdo->exec("CREATE TABLE IF NOT EXISTS bonus_ma_logs (
                id              INT AUTO_INCREMENT PRIMARY KEY,
                cliente_id      INT NOT NULL,
                mes             TINYINT NOT NULL,
                ano             SMALLINT NOT NULL,
                acao            ENUM('aprovado','reprovado') NOT NULL,
                usuario_nome    VARCHAR(100),
                created_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_cliente_mes_ano (cliente_id, mes, ano)
            )"); } catch (PDOException $e) {}
            try { $pdo->exec("ALTER TABLE bonus_ma_logs ADD COLUMN valor_utilizado DECIMAL(10,2) NOT NULL DEFAULT 0"); } catch (PDOException $e) {}
            try { $pdo->exec("ALTER TABLE bonus_ma_logs ADD COLUMN valor_ma DECIMAL(12,2) NULL DEFAULT NULL"); } catch (PDOException $e) {}
            try { $pdo->exec("ALTER TABLE bonus_ma_logs ADD COLUMN motivo VARCHAR(255) NULL DEFAULT NULL"); } catch (PDOException $e) {}
            try { $pdo->exec("ALTER TABLE creditos ADD COLUMN status ENUM('ativo','inativo') NOT NULL DEFAULT 'ativo'"); } catch (PDOException $e) {}
            try { $pdo->exec("ALTER TABLE pedidos ADD COLUMN forma_pagamento VARCHAR(60) NULL DEFAULT NULL"); } catch (PDOException $e) {}
            try { $pdo->exec("CREATE TABLE IF NOT EXISTS creditos (
                id                  INT AUTO_INCREMENT PRIMARY KEY,
                cliente_id          INT NOT NULL,
                descricao           VARCHAR(255) NOT NULL,
                observacao_interna  TEXT,
                valor               DECIMAL(12,2) NOT NULL,
                data                DATE NOT NULL,
                usuario_id          INT NULL,
                created_at          TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_cliente (cliente_id)
            )"); } catch (PDOException $e) {}
            try { $pdo->exec("CREATE TABLE IF NOT EXISTS creditos_logs (
                id           INT AUTO_INCREMENT PRIMARY KEY,
                credito_id   INT NOT NULL,
                acao         ENUM('aprovado','reprovado') NOT NULL,
                usuario_nome VARCHAR(100),
                created_at   TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_credito (credito_id)
            )"); } catch (PDOException $e) {}
            try { $pdo->exec("ALTER TABLE creditos_logs ADD COLUMN motivo VARCHAR(255) NULL"); } catch (PDOException $e) {}
            try { $pdo->exec("CREATE TABLE IF NOT EXISTS creditos_edicoes (
                id           INT AUTO_INCREMENT PRIMARY KEY,
                credito_id   INT NOT NULL,
                usuario_nome VARCHAR(100),
                alteracoes   TEXT NOT NULL,
                created_at   TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_credito (credito_id)
            )"); } catch (PDOException $e) {}
            try { $pdo->exec("ALTER TABLE creditos ADD COLUMN valor_utilizado DECIMAL(12,2) NOT NULL DEFAULT 0"); } catch (PDOException $e) {}
            try { $pdo->exec("ALTER TABLE pedidos ADD COLUMN credito_utilizado DECIMAL(12,2) NULL DEFAULT NULL"); } catch (PDOException $e) {}
            try { $pdo->exec("ALTER TABLE pedidos ADD COLUMN credito_devolvido DECIMAL(12,2) NULL DEFAULT NULL"); } catch (PDOException $e) {}
            try { $pdo->exec("ALTER TABLE pedidos ADD COLUMN desconto_pagamento DECIMAL(12,2) NULL DEFAULT NULL"); } catch (PDOException $e) {}
            try { $pdo->exec("ALTER TABLE clientes ADD COLUMN email VARCHAR(120) NULL DEFAULT NULL"); } catch (PDOException $e) {}
            try { $pdo->exec("ALTER TABLE clientes ADD COLUMN senha VARCHAR(255) NULL DEFAULT NULL"); } catch (PDOException $e) {}
            try { $pdo->exec("ALTER TABLE pedidos MODIFY COLUMN status ENUM('comercial','financeiro','faturamento','faturado','cancelado','reprovado') DEFAULT 'comercial'"); } catch (PDOException $e) {}
            try { $pdo->exec("ALTER TABLE usuarios MODIFY COLUMN tipo_acesso ENUM('comercial','financeiro','supervisor','tecnologia da informacao','recursos humanos','marketing','diretoria','centro tecnico','contabilidade','recepcao','expedicao') NOT NULL DEFAULT 'comercial'"); } catch (PDOException $e) {}
            try { $pdo->exec("ALTER TABLE clientes ADD COLUMN desconto_canal DECIMAL(10,4) DEFAULT 0"); } catch (PDOException $e) {}
            try { $pdo->exec("ALTER TABLE campanhas ADD COLUMN canal_venda_id INT NULL"); } catch (PDOException $e) {}
            try { $pdo->exec("ALTER TABLE clientes ADD COLUMN supervisor VARCHAR(100) NULL"); } catch (PDOException $e) {}
            try { $pdo->exec("UPDATE clientes SET supervisor = vendedor WHERE supervisor IS NULL AND vendedor IS NOT NULL"); } catch (PDOException $e) {}
            try { $pdo->exec("ALTER TABLE pedidos ADD COLUMN supervisor VARCHAR(100) NULL"); } catch (PDOException $e) {}
            try { $pdo->exec("UPDATE pedidos SET supervisor = vendedor WHERE supervisor IS NULL AND vendedor IS NOT NULL"); } catch (PDOException $e) {}
            try { $pdo->exec("CREATE TABLE IF NOT EXISTS grupo_empresas (
                id         INT AUTO_INCREMENT PRIMARY KEY,
                nome       VARCHAR(120) NOT NULL,
                descricao  TEXT,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            )"); } catch (PDOException $e) {}
            try { $pdo->exec("CREATE TABLE IF NOT EXISTS grupo_empresas_clientes (
                id        INT AUTO_INCREMENT PRIMARY KEY,
                grupo_id  INT NOT NULL,
                cliente_id INT NOT NULL,
                UNIQUE KEY uq_grupo_cliente (grupo_id, cliente_id)
            )"); } catch (PDOException $e) {}
            try { $pdo->exec("CREATE TABLE IF NOT EXISTS grupo_empresas_logs (
                id           INT AUTO_INCREMENT PRIMARY KEY,
                grupo_id     INT NULL,
                grupo_nome   VARCHAR(120) NOT NULL,
                usuario_nome VARCHAR(100),
                acao         VARCHAR(30) NOT NULL,
                detalhes     TEXT,
                created_at   TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_grupo (grupo_id)
            )"); } catch (PDOException $e) {}
            try { $pdo->exec("CREATE TABLE IF NOT EXISTS usuarios_logs (
                id           INT AUTO_INCREMENT PRIMARY KEY,
                usuario_id   INT NOT NULL,
                usuario_nome VARCHAR(100) NOT NULL,
                autor_nome   VARCHAR(100),
                acao         VARCHAR(30) NOT NULL,
                detalhes     TEXT,
                created_at   TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_usuario (usuario_id)
            )"); } catch (PDOException $e) {}
            // Um cliente pertence a no máximo um grupo (falha em silêncio se já houver duplicados)
            try { $pdo->exec("ALTER TABLE grupo_empresas_clientes ADD UNIQUE KEY uq_cliente (cliente_id)"); } catch (PDOException $e) {}
            try { $pdo->exec("CREATE TABLE IF NOT EXISTS impostos_empresas (
                id         INT AUTO_INCREMENT PRIMARY KEY,
                nome       VARCHAR(120) NOT NULL,
                cnpj       VARCHAR(20)  NOT NULL,
                irpj       DECIMAL(5,2) NOT NULL DEFAULT 0,
                csll       DECIMAL(5,2) NOT NULL DEFAULT 0,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            )"); } catch (PDOException $e) {}
            try { $pdo->exec("ALTER TABLE impostos_empresas ADD COLUMN iss DECIMAL(5,2) NOT NULL DEFAULT 0 AFTER csll"); } catch (PDOException $e) {}
            // Impostos (spec cadastros/impostos-spec.md): exclusão vira inativação; a Network passa a ser a empresa
            // marcada como principal (em vez de achada pelo nome); histórico de alterações.
            try { $pdo->exec("ALTER TABLE impostos_empresas ADD COLUMN status ENUM('ativo','inativo') NOT NULL DEFAULT 'ativo'"); } catch (PDOException $e) {}
            try {
                $pdo->exec("ALTER TABLE impostos_empresas ADD COLUMN principal TINYINT(1) NOT NULL DEFAULT 0");
                // Só roda na criação da coluna: marca a empresa hoje tratada como Network (1ª, em ordem alfabética,
                // com "net" no nome; senão a 1ª da lista).
                $idNet = $pdo->query("SELECT id FROM impostos_empresas WHERE nome LIKE '%net%' ORDER BY nome LIMIT 1")->fetchColumn();
                if (!$idNet) $idNet = $pdo->query("SELECT id FROM impostos_empresas ORDER BY nome LIMIT 1")->fetchColumn();
                if ($idNet) $pdo->prepare("UPDATE impostos_empresas SET principal = 1 WHERE id = ?")->execute([$idNet]);
            } catch (PDOException $e) {}
            // Numeração dos pedidos (PAAMMNNNNN): sequência por mês, atômica (spec pedidos/pedido-admin-spec.md#novo)
            try { $pdo->exec("CREATE TABLE IF NOT EXISTS pedido_numeracao (
                ym     CHAR(4) NOT NULL PRIMARY KEY,
                ultimo INT NOT NULL DEFAULT 0
            )"); } catch (PDOException $e) {}
            // Descontos de cliente e canal congelados no pedido ao faturar (spec pedidos/descontos-spec.md#cliente-canal).
            // Na criação das colunas, os pedidos já faturados recebem uma cópia dos percentuais de hoje do cliente.
            try {
                $pdo->exec("ALTER TABLE pedidos ADD COLUMN desc_cliente_pct DECIMAL(10,4) NULL DEFAULT NULL");
                $pdo->exec("ALTER TABLE pedidos ADD COLUMN desc_canal_pct DECIMAL(10,4) NULL DEFAULT NULL");
                $pdo->exec("UPDATE pedidos p JOIN clientes c ON c.id = p.cliente_id
                            SET p.desc_cliente_pct = COALESCE(c.desconto_cliente, 0), p.desc_canal_pct = COALESCE(c.desconto_canal, 0)
                            WHERE p.status = 'faturado'");
            } catch (PDOException $e) {}
            try { $pdo->exec("CREATE TABLE IF NOT EXISTS impostos_logs (
                id           INT AUTO_INCREMENT PRIMARY KEY,
                empresa_id   INT NOT NULL,
                empresa_nome VARCHAR(120) NOT NULL,
                autor_nome   VARCHAR(100),
                acao         VARCHAR(30) NOT NULL,
                detalhes     TEXT,
                created_at   TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_empresa (empresa_id)
            )"); } catch (PDOException $e) {}
            // Alíquotas congeladas no pedido ao faturar (a margem do faturado não muda mais com o cadastro).
            // Na criação da coluna, os pedidos já faturados recebem uma cópia das alíquotas de hoje.
            try {
                $pdo->exec("ALTER TABLE pedidos ADD COLUMN aliquotas_json TEXT NULL DEFAULT NULL");
                $snap = json_encode($pdo->query("SELECT nome, irpj, csll, iss, principal FROM impostos_empresas WHERE status = 'ativo' ORDER BY nome")->fetchAll(PDO::FETCH_ASSOC));
                $pdo->prepare("UPDATE pedidos SET aliquotas_json = ? WHERE status = 'faturado' AND aliquotas_json IS NULL")->execute([$snap]);
            } catch (PDOException $e) {}
            // Preços e alíquotas fiscais congelados por item ao faturar (spec pedidos/margem-fiscal-spec.md#congelado).
            // Na criação da coluna, os itens já faturados recebem uma cópia dos valores de hoje.
            try {
                $pdo->exec("ALTER TABLE pedidos ADD COLUMN fiscal_json TEXT NULL DEFAULT NULL");
                foreach ($pdo->query("SELECT MIN(id) AS id, lote_id FROM pedidos WHERE status = 'faturado' GROUP BY COALESCE(lote_id, CAST(id AS CHAR))")->fetchAll(PDO::FETCH_ASSOC) as $fr) {
                    congelarFiscalItens((int)$fr['id'], $fr['lote_id'] ?: null);
                }
            } catch (Throwable $e) {}
            try { $pdo->exec("ALTER TABLE ncm ADD COLUMN pis_accademia DECIMAL(10,4) NULL DEFAULT 0 AFTER cofins"); } catch (PDOException $e) {}
            try { $pdo->exec("ALTER TABLE ncm ADD COLUMN cofins_accademia DECIMAL(10,4) NULL DEFAULT 0 AFTER pis_accademia"); } catch (PDOException $e) {}
            // Data de faturamento do pedido (usada na apuração do Bônus de Desempenho). Histórico: data do log de
            // "faturado" quando existe; senão a data do pedido. Idempotente (só preenche o que está vazio).
            try { $pdo->exec("ALTER TABLE pedidos ADD COLUMN data_faturamento DATE NULL DEFAULT NULL"); } catch (PDOException $e) {}
            try {
                $pdo->exec("UPDATE pedidos p SET p.data_faturamento = COALESCE(
                    (SELECT DATE(MIN(l.created_at)) FROM pedido_logs l WHERE l.numero_pedido = p.numero_pedido AND l.status_depois = 'faturado'),
                    p.data_pedido) WHERE p.status = 'faturado' AND p.data_faturamento IS NULL");
            } catch (PDOException $e) {}
            try { $pdo->exec("ALTER TABLE bonus_desempenho_logs ADD COLUMN motivo VARCHAR(255) NULL DEFAULT NULL"); } catch (PDOException $e) {}
            // Bônus de Desempenho: valor congelado na aprovação do Comercial (spec bonus-desempenho-spec.md#credito)
            try { $pdo->exec("ALTER TABLE bonus_desempenho_logs ADD COLUMN valor_bd DECIMAL(12,2) NULL DEFAULT NULL"); } catch (PDOException $e) {}
            // Tabela de preços: exclusão vira inativação (soft delete) — spec cadastros/tabela-precos-spec.md#exclusao
            try { $pdo->exec("ALTER TABLE tabela_precos ADD COLUMN status ENUM('ativo','inativo') NOT NULL DEFAULT 'ativo'"); } catch (PDOException $e) {}
            // NCM: exclusão vira inativação (soft delete) — spec cadastros/ncm-spec.md#excluir
            try { $pdo->exec("ALTER TABLE ncm ADD COLUMN status ENUM('ativo','inativo') NOT NULL DEFAULT 'ativo'"); } catch (PDOException $e) {}
            // NCM: ncm_estados.estado passa a guardar a SIGLA da UF (antes: nome por extenso). 'SP-LR' = linha
            // específica de SP para clientes Lucro Real/Presumido. Idempotente: só converte o que ainda é nome.
            try {
                $stUF = $pdo->prepare('UPDATE ncm_estados SET estado = ? WHERE estado = ?');
                foreach (ncmUfNomesLegado() as $nomeAntigo => $sigla) $stUF->execute([$sigla, $nomeAntigo]);
            } catch (PDOException $e) {}
            try { $pdo->exec("CREATE TABLE IF NOT EXISTS webhook_logs (
                id         INT AUTO_INCREMENT PRIMARY KEY,
                origem     VARCHAR(50)  NOT NULL,
                evento     VARCHAR(100) NOT NULL,
                status     VARCHAR(20)  NOT NULL,
                detalhe    TEXT,
                cliente_id INT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            )"); } catch (PDOException $e) {}
            try { $pdo->exec("CREATE TABLE IF NOT EXISTS pedido_logs (
                id            INT AUTO_INCREMENT PRIMARY KEY,
                pedido_id     INT          NOT NULL,
                numero_pedido VARCHAR(50)  NOT NULL,
                usuario_nome  VARCHAR(100),
                usuario_tipo  VARCHAR(30),
                acao          VARCHAR(120) NOT NULL,
                status_antes  VARCHAR(30),
                status_depois VARCHAR(30),
                detalhes      TEXT,
                created_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_pedido (pedido_id),
                INDEX idx_numero (numero_pedido)
            )"); } catch (PDOException $e) {}
            try { $pdo->exec("ALTER TABLE campanhas ADD COLUMN tipo VARCHAR(20) NOT NULL DEFAULT 'desconto'"); } catch (PDOException $e) {}
            try { $pdo->exec("CREATE TABLE IF NOT EXISTS campanha_bonificacao (
                id              INT AUTO_INCREMENT PRIMARY KEY,
                codigo_campanha VARCHAR(50) NOT NULL,
                produto_id      INT NOT NULL,
                quantidade      INT NOT NULL DEFAULT 1,
                KEY idx_camp_bonif (codigo_campanha)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"); } catch (PDOException $e) {}
            // Normaliza tipo_usuario para os valores Interno/Externo do controle de acesso
            try { $pdo->exec("UPDATE usuarios SET tipo_usuario = 'Interno' WHERE tipo_usuario IS NULL OR tipo_usuario NOT IN ('Interno','Externo')"); } catch (PDOException $e) {}
            // Renomeia a coluna de contato da tabela de usuários: telefone -> celular
            try { $pdo->exec("ALTER TABLE usuarios CHANGE COLUMN telefone celular VARCHAR(20)"); } catch (PDOException $e) {}
            // Migra a tabela de log de verificação: sms_logs -> whatsapp_logs (antes do CREATE abaixo)
            try { $pdo->exec("RENAME TABLE sms_logs TO whatsapp_logs"); } catch (PDOException $e) {}
            // Log das mensagens de verificação de acesso (2FA) enviadas via WhatsApp
            try { $pdo->exec("CREATE TABLE IF NOT EXISTS whatsapp_logs (
                id          INT AUTO_INCREMENT PRIMARY KEY,
                usuario_id  INT NULL,
                destino     VARCHAR(30) NOT NULL,
                remetente   VARCHAR(30) NOT NULL,
                mensagem    TEXT NOT NULL,
                ip_origem   VARCHAR(45) NULL,
                status      VARCHAR(20) NOT NULL DEFAULT 'enviado',
                created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_wa_usuario (usuario_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"); } catch (PDOException $e) {}
            try { $pdo->exec("ALTER TABLE pedidos ADD COLUMN moeda VARCHAR(10) NOT NULL DEFAULT 'BRL'"); } catch (PDOException $e) {}
            try { $pdo->exec("ALTER TABLE pedidos ADD COLUMN cotacao DECIMAL(10,4) NULL DEFAULT NULL"); } catch (PDOException $e) {}
            try { $pdo->exec("ALTER TABLE tabela_precos ADD COLUMN preco_dolar DECIMAL(10,2) NULL DEFAULT NULL"); } catch (PDOException $e) {}
            try { $pdo->exec("ALTER TABLE tabela_precos ADD COLUMN preco_euro DECIMAL(10,2) NULL DEFAULT NULL"); } catch (PDOException $e) {}
            try { $pdo->exec("CREATE TABLE IF NOT EXISTS configuracoes (
                chave      VARCHAR(60) PRIMARY KEY,
                valor      VARCHAR(255) NULL,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"); } catch (PDOException $e) {}
            // Cache das cotações de datas passadas (PTAX do BCB) usadas por cotacaoNaData()
            try { $pdo->exec("CREATE TABLE IF NOT EXISTS cotacao_historico (
                moeda      CHAR(3) NOT NULL,
                data       DATE NOT NULL,
                taxa       DECIMAL(12,6) NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (moeda, data)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"); } catch (PDOException $e) {}
            // Campanhas avançadas: condições combinadas (E), valor-alvo (OU) e bonificação selecionável
            try { $pdo->exec("CREATE TABLE IF NOT EXISTS campanha_condicoes (
                id              INT AUTO_INCREMENT PRIMARY KEY,
                codigo_campanha VARCHAR(50)  NOT NULL,
                criterio_tipo   VARCHAR(20)  NOT NULL,
                criterio_valor  VARCHAR(100) NOT NULL,
                quantidade      INT NOT NULL DEFAULT 0,
                KEY idx_camp_cond (codigo_campanha)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"); } catch (PDOException $e) {}
            try { $pdo->exec("ALTER TABLE campanhas ADD COLUMN valor_alvo DECIMAL(12,2) NULL DEFAULT NULL"); } catch (PDOException $e) {}
            try { $pdo->exec("ALTER TABLE campanhas ADD COLUMN bonif_modo VARCHAR(20) NOT NULL DEFAULT 'fixo'"); } catch (PDOException $e) {}
            try { $pdo->exec("ALTER TABLE campanhas ADD COLUMN bonif_limite_tipo VARCHAR(20) NULL DEFAULT NULL"); } catch (PDOException $e) {}
            try { $pdo->exec("ALTER TABLE campanhas ADD COLUMN bonif_limite_valor DECIMAL(12,2) NULL DEFAULT NULL"); } catch (PDOException $e) {}
            // Campanhas — reestruturação: status ativo, condição por quantidade OU valor,
            // condição por produto, alvo explícito do desconto e pool selecionável por categoria.
            try { $pdo->exec("ALTER TABLE campanhas ADD COLUMN ativo TINYINT NOT NULL DEFAULT 1"); } catch (PDOException $e) {}
            try { $pdo->exec("ALTER TABLE campanhas ADD COLUMN bonif_selec_modo VARCHAR(20) NOT NULL DEFAULT 'produtos'"); } catch (PDOException $e) {}
            // Operador entre as condições da campanha: E (todas) ou OU (qualquer uma).
            try { $pdo->exec("ALTER TABLE campanhas ADD COLUMN cond_operador VARCHAR(3) NOT NULL DEFAULT 'E'"); } catch (PDOException $e) {}
            // Observação da campanha: quando preenchida, substitui o texto da condição nas telas de pedido.
            try { $pdo->exec("ALTER TABLE campanhas ADD COLUMN observacao TEXT NULL DEFAULT NULL"); } catch (PDOException $e) {}
            // Observação para o A&M: texto levado ao campo "Obs" do pedido no A&M pelo "Importa Pedido"
            // quando a campanha é atingida ("{pct}" vira o % atingido). Diferente de "observacao" (cliente).
            try { $pdo->exec("ALTER TABLE campanhas ADD COLUMN obs_am VARCHAR(255) NULL DEFAULT NULL"); } catch (PDOException $e) {}
            // Mínimo TOTAL das condições (soma dos itens de todas as condições, qtd ou valor),
            // independente do mínimo de cada condição. NULL = não usa.
            try { $pdo->exec("ALTER TABLE campanhas ADD COLUMN cond_total_modo VARCHAR(20) NULL DEFAULT NULL"); } catch (PDOException $e) {}
            try { $pdo->exec("ALTER TABLE campanhas ADD COLUMN cond_total_min DECIMAL(12,2) NULL DEFAULT NULL"); } catch (PDOException $e) {}
            // Forma do desconto: 'fixo' (% padrão / % por alvo) ou 'faixas' (faixas escalonadas das condições).
            try { $pdo->exec("ALTER TABLE campanhas ADD COLUMN desconto_modo VARCHAR(10) NOT NULL DEFAULT 'fixo'"); } catch (PDOException $e) {}
            // Período de vigência da campanha (NULL = sem limite naquele lado).
            try { $pdo->exec("ALTER TABLE campanhas ADD COLUMN data_inicio DATE NULL DEFAULT NULL"); } catch (PDOException $e) {}
            try { $pdo->exec("ALTER TABLE campanhas ADD COLUMN data_fim DATE NULL DEFAULT NULL"); } catch (PDOException $e) {}
            // Mesmas quantidades: no pedido final todas as condições precisam somar a mesma quantidade.
            try { $pdo->exec("ALTER TABLE campanhas ADD COLUMN cond_mesma_qtd TINYINT NOT NULL DEFAULT 0"); } catch (PDOException $e) {}
            // Aplicação da campanha: 'canal' (canal de venda / todos) ou 'clientes' (só os clientes listados).
            try { $pdo->exec("ALTER TABLE campanhas ADD COLUMN aplicacao VARCHAR(10) NOT NULL DEFAULT 'canal'"); } catch (PDOException $e) {}
            try { $pdo->exec("CREATE TABLE IF NOT EXISTS campanha_clientes (
                id              INT AUTO_INCREMENT PRIMARY KEY,
                codigo_campanha VARCHAR(50) NOT NULL,
                cliente_id      INT NOT NULL,
                KEY idx_camp_cli (codigo_campanha),
                KEY idx_camp_cli_cliente (cliente_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"); } catch (PDOException $e) {}
            // ID da campanha: número único e fixo por campanha (não muda ao editar nem ao renomear).
            try { $pdo->exec("ALTER TABLE campanhas ADD COLUMN campanha_num INT NULL DEFAULT NULL"); } catch (PDOException $e) {}
            try {
                $semNum = $pdo->query("SELECT codigo_campanha FROM campanhas WHERE campanha_num IS NULL GROUP BY codigo_campanha ORDER BY MIN(id)")->fetchAll(PDO::FETCH_COLUMN);
                if ($semNum) {
                    $num = (int)$pdo->query("SELECT COALESCE(MAX(campanha_num), 0) FROM campanhas")->fetchColumn();
                    $upNum = $pdo->prepare("UPDATE campanhas SET campanha_num = ? WHERE codigo_campanha = ?");
                    foreach ($semNum as $codSem) $upNum->execute([++$num, $codSem]);
                }
            } catch (PDOException $e) {}
            // Canais de venda da campanha (aplicação "canal"): nenhum = todos os canais.
            // campanhas.canal_venda_id guarda só o 1º canal (compatibilidade).
            try { $pdo->exec("CREATE TABLE IF NOT EXISTS campanha_canais (
                id              INT AUTO_INCREMENT PRIMARY KEY,
                codigo_campanha VARCHAR(50) NOT NULL,
                canal_venda_id  INT NOT NULL,
                KEY idx_camp_canal (codigo_campanha)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"); } catch (PDOException $e) {}
            try { $pdo->exec("ALTER TABLE campanha_condicoes ADD COLUMN criterio_modo VARCHAR(20) NOT NULL DEFAULT 'quantidade'"); } catch (PDOException $e) {}
            try { $pdo->exec("ALTER TABLE campanha_condicoes ADD COLUMN valor_min DECIMAL(12,2) NULL DEFAULT NULL"); } catch (PDOException $e) {}
            // Condição = filtro composto (linha E grupo E subgrupo E produto). Ex.: "linha X do grupo Y".
            try { $pdo->exec("ALTER TABLE campanha_condicoes ADD COLUMN cond_linha VARCHAR(100) NULL DEFAULT NULL"); } catch (PDOException $e) {}
            try { $pdo->exec("ALTER TABLE campanha_condicoes ADD COLUMN cond_grupo VARCHAR(100) NULL DEFAULT NULL"); } catch (PDOException $e) {}
            try { $pdo->exec("ALTER TABLE campanha_condicoes ADD COLUMN cond_subgrupo VARCHAR(100) NULL DEFAULT NULL"); } catch (PDOException $e) {}
            try { $pdo->exec("ALTER TABLE campanha_condicoes ADD COLUMN cond_produto_id INT NULL DEFAULT NULL"); } catch (PDOException $e) {}
            // Margem de negociação do canal = teto do Desconto Comercial aplicável no pedido.
            try { $pdo->exec("ALTER TABLE canal_venda ADD COLUMN margem_negociacao DECIMAL(10,4) NOT NULL DEFAULT 0"); } catch (PDOException $e) {}
            // Classificação do canal: Network ou Network / Accademia.
            try { $pdo->exec("ALTER TABLE canal_venda ADD COLUMN network_tipo VARCHAR(30) NOT NULL DEFAULT 'Network'"); } catch (PDOException $e) {}
            // Descontos extras por item do pedido: Comercial (limitado pela margem de negociação) e Diretoria (sem limite).
            try { $pdo->exec("ALTER TABLE pedidos ADD COLUMN desconto_comercial DECIMAL(10,4) NOT NULL DEFAULT 0"); } catch (PDOException $e) {}
            try { $pdo->exec("ALTER TABLE pedidos ADD COLUMN desconto_diretoria DECIMAL(10,4) NOT NULL DEFAULT 0"); } catch (PDOException $e) {}
            try { $pdo->exec("CREATE TABLE IF NOT EXISTS campanha_desconto_alvo (
                id              INT AUTO_INCREMENT PRIMARY KEY,
                codigo_campanha VARCHAR(50)  NOT NULL,
                alvo_tipo       VARCHAR(20)  NOT NULL,
                alvo_valor      VARCHAR(100) NOT NULL,
                KEY idx_camp_desc_alvo (codigo_campanha)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"); } catch (PDOException $e) {}
            // Alvo do desconto = filtro composto (linha E grupo E subgrupo E produto), igual às condições.
            try { $pdo->exec("ALTER TABLE campanha_desconto_alvo ADD COLUMN alvo_linha VARCHAR(100) NULL DEFAULT NULL"); } catch (PDOException $e) {}
            try { $pdo->exec("ALTER TABLE campanha_desconto_alvo ADD COLUMN alvo_grupo VARCHAR(100) NULL DEFAULT NULL"); } catch (PDOException $e) {}
            try { $pdo->exec("ALTER TABLE campanha_desconto_alvo ADD COLUMN alvo_subgrupo VARCHAR(100) NULL DEFAULT NULL"); } catch (PDOException $e) {}
            try { $pdo->exec("ALTER TABLE campanha_desconto_alvo ADD COLUMN alvo_produto_id INT NULL DEFAULT NULL"); } catch (PDOException $e) {}
            // % de desconto próprio do alvo (NULL = usa o % padrão da campanha).
            try { $pdo->exec("ALTER TABLE campanha_desconto_alvo ADD COLUMN desconto DECIMAL(10,4) NULL DEFAULT NULL"); } catch (PDOException $e) {}
            // Desconto por faixas da CONDIÇÃO: a faixa 1 é a própria campanha (mínimos das condições,
            // mínimo total e % padrão); as faixas 2..N guardam o % e os mínimos mais altos.
            try { $pdo->exec("CREATE TABLE IF NOT EXISTS campanha_faixas (
                id              INT AUTO_INCREMENT PRIMARY KEY,
                codigo_campanha VARCHAR(50) NOT NULL,
                faixa           INT NOT NULL,
                percentual      DECIMAL(10,4) NOT NULL DEFAULT 0,
                total_min       DECIMAL(12,2) NULL DEFAULT NULL,
                KEY idx_camp_faixas (codigo_campanha)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"); } catch (PDOException $e) {}
            // Mínimo de cada condição (pela ordem da condição, 0..n) em cada faixa 2..N
            try { $pdo->exec("CREATE TABLE IF NOT EXISTS campanha_faixa_minimos (
                id              INT AUTO_INCREMENT PRIMARY KEY,
                codigo_campanha VARCHAR(50) NOT NULL,
                faixa           INT NOT NULL,
                cond_idx        INT NOT NULL,
                minimo          DECIMAL(12,2) NOT NULL DEFAULT 0,
                KEY idx_camp_faixa_min (codigo_campanha)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"); } catch (PDOException $e) {}
            try { $pdo->exec("CREATE TABLE IF NOT EXISTS campanha_bonif_pool (
                id              INT AUTO_INCREMENT PRIMARY KEY,
                codigo_campanha VARCHAR(50)  NOT NULL,
                alvo_tipo       VARCHAR(20)  NOT NULL,
                alvo_valor      VARCHAR(100) NOT NULL,
                KEY idx_camp_bonif_pool (codigo_campanha)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"); } catch (PDOException $e) {}
            try { $pdo->exec("ALTER TABLE metas ADD UNIQUE KEY cliente_trimestre_ano_unique (cliente_id, trimestre, ano)"); } catch (PDOException $e) {}
            // Regime tributário do cliente, usado no cálculo de impostos/margens.
            try { $pdo->exec("ALTER TABLE clientes ADD COLUMN regime_tributario ENUM('Simples Nacional','Lucro Real','Lucro Presumido') NULL DEFAULT NULL"); } catch (PDOException $e) {}

            // Log de liberações de pedido feitas pelo SisPed no sistema A&M (botão "Liberar" na
            // Análise Financeira — ver liberarPedidoAEM() em config.php).
            try { $pdo->exec("CREATE TABLE IF NOT EXISTS liberacoes_am_logs (
                id             INT AUTO_INCREMENT PRIMARY KEY,
                sid_ped        VARCHAR(20) NOT NULL,
                numero_pedido  VARCHAR(20) NULL,
                codigo_cliente VARCHAR(20) NULL,
                cliente_nome   VARCHAR(180) NULL,
                usuario_id     INT NULL,
                usuario_nome   VARCHAR(100) NULL,
                status         ENUM('liberado','erro','pulado_avista') NOT NULL,
                resposta       TEXT NULL,
                created_at     TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                KEY idx_sid_ped (sid_ped),
                KEY idx_created (created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"); } catch (PDOException $e) {}

            // Log de gravação do % Diretoria de itens direto no pedido do A&M
            // (botão "Importa Pedido BF" — ver aplicarDescontoDiretoriaAEM() em config.php).
            try { $pdo->exec("CREATE TABLE IF NOT EXISTS descontos_diretoria_am_logs (
                id             INT AUTO_INCREMENT PRIMARY KEY,
                numero_pedido  VARCHAR(20) NULL,
                sid_ped        VARCHAR(20) NULL,
                pedido_interno VARCHAR(20) NULL,
                pedido_sisped  INT NULL,
                usuario_id     INT NULL,
                usuario_nome   VARCHAR(100) NULL,
                itens          TEXT NULL,
                status         ENUM('gravado','parcial','erro') NOT NULL,
                mensagem       TEXT NULL,
                resposta       MEDIUMTEXT NULL,
                created_at     TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                KEY idx_numero (numero_pedido),
                KEY idx_created (created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"); } catch (PDOException $e) {}
            // "Print" (HTML completo) da aba Validar — a tela com o botão Conclui Pedido — e da resposta do Conclui.
            try { $pdo->exec("ALTER TABLE descontos_diretoria_am_logs ADD COLUMN IF NOT EXISTS html_validar MEDIUMTEXT NULL, ADD COLUMN IF NOT EXISTS html_conclui MEDIUMTEXT NULL"); } catch (PDOException $e) {}

            // Campanhas "Beauty" do check 5 da Análise Financeira A&M — independente do
            // módulo de campanhas do pedido local (tabela `campanhas`); ver campanhas-am-dados.php.
            try { $pdo->exec("CREATE TABLE IF NOT EXISTS campanhas_am (
                id            INT AUTO_INCREMENT PRIMARY KEY,
                nome          VARCHAR(120) NOT NULL,
                tipo          ENUM('desconto','bonificacao') NOT NULL DEFAULT 'desconto',
                criterio      ENUM('quantidade','valor') NOT NULL DEFAULT 'quantidade',
                unidade       VARCHAR(20) NULL,
                observacoes   TEXT NULL,
                ativo         TINYINT NOT NULL DEFAULT 1,
                ordem         INT NOT NULL DEFAULT 0,
                created_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"); } catch (PDOException $e) {}
            // Canal de venda a que a campanha se aplica (Distribuidor = "Pedido Accademia SIM"
            // no Cadastro de Distribuidores do A&M; Varejo = NAO; "todos" vale para os dois).
            try { $pdo->exec("ALTER TABLE campanhas_am ADD COLUMN canal ENUM('todos','distribuidor','varejo') NOT NULL DEFAULT 'todos'"); } catch (PDOException $e) {}
            // Sigla usada no campo "Obs" do pedido no A&M quando a campanha é atingida
            // (ex.: "color" -> "Desc 13% color"). Vazio = campanha não entra no Obs.
            try { $pdo->exec("ALTER TABLE campanhas_am ADD COLUMN sigla_obs VARCHAR(30) NULL"); } catch (PDOException $e) {}
            // 1 = só concede o desconto quando TODOS os produtos da campanha estão no pedido
            // (qualquer quantidade de cada um); 0 = basta um deles.
            try { $pdo->exec("ALTER TABLE campanhas_am ADD COLUMN exige_todos_produtos TINYINT NOT NULL DEFAULT 0"); } catch (PDOException $e) {}
            try { $pdo->exec("CREATE TABLE IF NOT EXISTS campanhas_am_produtos (
                id             INT AUTO_INCREMENT PRIMARY KEY,
                campanha_id    INT NOT NULL,
                codigo_produto VARCHAR(30) NOT NULL,
                produto_nome   VARCHAR(180) NULL,
                KEY idx_campanha (campanha_id),
                KEY idx_codigo (codigo_produto)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"); } catch (PDOException $e) {}
            try { $pdo->exec("CREATE TABLE IF NOT EXISTS campanhas_am_faixas (
                id           INT AUTO_INCREMENT PRIMARY KEY,
                campanha_id  INT NOT NULL,
                minimo       DECIMAL(12,2) NOT NULL DEFAULT 0,
                maximo       DECIMAL(12,2) NULL,
                percentual   DECIMAL(6,2) NOT NULL DEFAULT 0,
                KEY idx_campanha (campanha_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"); } catch (PDOException $e) {}
            try { $pdo->exec("CREATE TABLE IF NOT EXISTS campanhas_am_bonificacao (
                id                   INT AUTO_INCREMENT PRIMARY KEY,
                campanha_id          INT NOT NULL,
                qtd_base             INT NOT NULL DEFAULT 1,
                produto_bonus_codigo VARCHAR(30) NOT NULL,
                produto_bonus_nome   VARCHAR(180) NULL,
                qtd_bonus            INT NOT NULL DEFAULT 1,
                KEY idx_campanha (campanha_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"); } catch (PDOException $e) {}
            try { $pdo->exec("CREATE TABLE IF NOT EXISTS campanhas_am_fora (
                id             INT AUTO_INCREMENT PRIMARY KEY,
                codigo_produto VARCHAR(30) NOT NULL,
                produto_nome   VARCHAR(180) NULL,
                UNIQUE KEY uq_codigo (codigo_produto)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"); } catch (PDOException $e) {}
            // Compras de matéria-prima / material de embalagem importadas da "Listagem Resumida"
            // do A&M (relatório Custos de MP e Embalagem — ver custosInsumosLerXlsx()).
            try { $pdo->exec("CREATE TABLE IF NOT EXISTS custos_insumos_importacoes (
                id            INT AUTO_INCREMENT PRIMARY KEY,
                tipo          ENUM('mp','emb') NOT NULL,
                empresa       VARCHAR(150) NULL,
                periodo_ini   DATE NULL,
                periodo_fim   DATE NULL,
                arquivo       VARCHAR(200) NULL,
                linhas        INT NOT NULL DEFAULT 0,
                substituidas  INT NOT NULL DEFAULT 0,
                usuario_id    INT NULL,
                usuario_nome  VARCHAR(100) NULL,
                created_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"); } catch (PDOException $e) {}
            try { $pdo->exec("CREATE TABLE IF NOT EXISTS custos_insumos_compras (
                id                INT AUTO_INCREMENT PRIMARY KEY,
                importacao_id     INT NULL,
                tipo              ENUM('mp','emb') NOT NULL,
                empresa           VARCHAR(150) NULL,
                insumo_codigo     VARCHAR(30) NOT NULL,
                insumo_nome       VARCHAR(200) NULL,
                data              DATE NOT NULL,
                valor_unitario    DECIMAL(16,6) NOT NULL DEFAULT 0,
                quantidade        DECIMAL(16,4) NOT NULL DEFAULT 0,
                unidade           VARCHAR(10) NULL,
                nf                VARCHAR(30) NULL,
                fornecedor_codigo VARCHAR(30) NULL,
                fornecedor_nome   VARCHAR(200) NULL,
                KEY idx_tipo_data (tipo, data),
                KEY idx_insumo (insumo_codigo),
                KEY idx_fornecedor (fornecedor_codigo)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"); } catch (PDOException $e) {}
            // Observação livre por movimento (relatório Custos de MP e Embalagem) — preservada na reimportação.
            try { $pdo->exec("ALTER TABLE custos_insumos_compras ADD COLUMN observacao TEXT NULL, ADD COLUMN obs_usuario VARCHAR(100) NULL, ADD COLUMN obs_em DATETIME NULL"); } catch (PDOException $e) {}
            // Log de alterações das observações. Guarda a identificação do movimento por extenso (o id da compra muda
            // quando a planilha é reimportada), o texto anterior e o novo, quem alterou e quando.
            try { $pdo->exec("CREATE TABLE IF NOT EXISTS custos_insumos_obs_log (
                id                INT AUTO_INCREMENT PRIMARY KEY,
                compra_id         INT NULL,
                tipo              ENUM('mp','emb') NOT NULL,
                insumo_codigo     VARCHAR(30) NOT NULL,
                insumo_nome       VARCHAR(255) NULL,
                data_compra       DATE NULL,
                nf                VARCHAR(30) NULL,
                fornecedor_codigo VARCHAR(30) NULL,
                fornecedor_nome   VARCHAR(255) NULL,
                acao              ENUM('incluida','alterada','removida') NOT NULL,
                obs_anterior      TEXT NULL,
                obs_nova          TEXT NULL,
                usuario_id        INT NULL,
                usuario_nome      VARCHAR(100) NULL,
                criado_em         DATETIME NOT NULL,
                KEY idx_tipo_em (tipo, criado_em),
                KEY idx_insumo (insumo_codigo),
                KEY idx_compra (compra_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"); } catch (PDOException $e) {}
            // Cadastro de materiais (planilha do A&M): classificação da coluna P, usada como filtro do relatório.
            try { $pdo->exec("CREATE TABLE IF NOT EXISTS custos_insumos_cadastro (
                tipo          ENUM('mp','emb') NOT NULL,
                insumo_codigo VARCHAR(30) NOT NULL,
                insumo_nome   VARCHAR(200) NULL,
                grupo         VARCHAR(150) NOT NULL DEFAULT '',
                rotulo        VARCHAR(100) NULL,
                PRIMARY KEY (tipo, insumo_codigo),
                KEY idx_grupo (tipo, grupo)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"); } catch (PDOException $e) {}
            // Listas de insumos nomeadas pelo usuário (relatório Custos de MP e Embalagem): servem de filtro do relatório.
            try { $pdo->exec("CREATE TABLE IF NOT EXISTS custos_insumos_listas (
                id            INT AUTO_INCREMENT PRIMARY KEY,
                tipo          ENUM('mp','emb') NOT NULL,
                nome          VARCHAR(120) NOT NULL,
                usuario_id    INT NULL,
                usuario_nome  VARCHAR(100) NULL,
                criado_em     DATETIME NOT NULL,
                atualizado_em DATETIME NOT NULL,
                KEY idx_tipo (tipo, nome)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"); } catch (PDOException $e) {}
            try { $pdo->exec("CREATE TABLE IF NOT EXISTS custos_insumos_lista_itens (
                lista_id      INT NOT NULL,
                insumo_codigo VARCHAR(30) NOT NULL,
                PRIMARY KEY (lista_id, insumo_codigo)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"); } catch (PDOException $e) {}
            try {
                if ((int)$pdo->query('SELECT COUNT(*) FROM campanhas_am')->fetchColumn() === 0) {
                    campanhasAmSeedInicial($pdo);
                }
            } catch (PDOException $e) {}
        } catch (PDOException $e) {
            die('Erro de conexão com o banco de dados. <a href="' . BASE_URL . '/install.php">Clique aqui para configurar.</a>');
        }
    }
    return $pdo;
}

function e($s) {
    return htmlspecialchars((string)($s ?? ''), ENT_QUOTES, 'UTF-8');
}

/**
 * Idioma corrente da ÁREA DO CLIENTE (pt|en|es). Resolve a partir do idioma
 * cadastrado no cliente logado; para admin/visitante retorna sempre 'pt'.
 * Cacheado por requisição (uma consulta por cliente). Os produtos têm tradução
 * própria nos cadastros e NÃO usam este idioma.
 */
function idiomaAtual(): string {
    static $cache = [];
    $u = usuario();
    if (!$u || ($u['tipo'] ?? '') !== 'cliente') return 'pt';
    $id = (int)($u['id'] ?? 0);
    if (!array_key_exists($id, $cache)) {
        $idi = 'pt';
        try {
            $st = db()->prepare('SELECT idioma FROM clientes WHERE id = ?');
            $st->execute([$id]);
            $v = strtolower(substr((string)$st->fetchColumn(), 0, 2));
            if ($v === 'en' || $v === 'es') $idi = $v;
        } catch (PDOException $e) { /* mantém pt */ }
        $cache[$id] = $idi;
    }
    return $cache[$id];
}

/** Código de idioma para o atributo <html lang="..."> da área do cliente. */
function htmlLang(): string {
    switch (idiomaAtual()) {
        case 'en': return 'en';
        case 'es': return 'es';
        default:   return 'pt-BR';
    }
}

/**
 * Traduz uma string da área do cliente. A própria frase em PT é a chave:
 * em 'pt' retorna a frase original; em 'en'/'es' busca no dicionário lang.php
 * e cai de volta para a frase PT quando não há tradução. Aceita placeholders
 * sprintf opcionais: t('Olá, %s', $nome).
 */
function t(string $pt, ...$args): string {
    static $dict = null;
    if ($dict === null) {
        $f = __DIR__ . '/lang.php';
        $dict = is_file($f) ? (require $f) : [];
    }
    $lang = idiomaAtual();
    $s = ($lang !== 'pt' && isset($dict[$lang][$pt])) ? $dict[$lang][$pt] : $pt;
    if ($args) $s = vsprintf($s, $args);
    return $s;
}

/** Igual a t(), mas já escapa para HTML (htmlspecialchars). */
function et(string $pt, ...$args): string {
    return e(t($pt, ...$args));
}

function usuario() {
    static $validado = false;
    $u = $_SESSION['usuario'] ?? null;
    // Usuário interno: confere uma vez por requisição se continua ativo e com o mesmo perfil
    // (inativar ou trocar o perfil derruba a sessão aberta). Clientes do portal ficam de fora.
    if ($u && !$validado && ($u['tipo'] ?? '') !== 'cliente') {
        $validado = true;
        try {
            $st = db()->prepare('SELECT status, tipo_acesso FROM usuarios WHERE id = ?');
            $st->execute([(int)($u['id'] ?? 0)]);
            $row = $st->fetch();
            if (!$row || $row['status'] !== 'ativo' || $row['tipo_acesso'] !== $u['tipo']) {
                unset($_SESSION['usuario']);
                flash('warning', 'Seu acesso foi alterado ou desativado. Entre novamente.');
                return null;
            }
        } catch (Throwable $e) { /* falha de banco não derruba a sessão */ }
    }
    return $_SESSION['usuario'] ?? null;
}

function requireLogin() {
    if (!usuario()) {
        header('Location: ' . BASE_URL . '/login.php');
        exit;
    }
}

function requireAdmin() {
    $u = usuario();
    if (!$u || !in_array($u['tipo'], ['comercial', 'financeiro', 'supervisor', 'tecnologia da informacao'])) {
        header('Location: ' . BASE_URL . '/login.php');
        exit;
    }
}

function requireComercial() {
    $u = usuario();
    if (!$u || !in_array($u['tipo'], ['comercial', 'supervisor', 'tecnologia da informacao'])) {
        flash('danger', 'Acesso restrito ao módulo Comercial.');
        header('Location: ' . BASE_URL . '/admin/dashboard.php');
        exit;
    }
}

function requireCliente() {
    $u = usuario();
    if (!$u || $u['tipo'] !== 'cliente') {
        header('Location: ' . BASE_URL . '/login.php');
        exit;
    }
}

function getConfig($chave, $default = null) {
    static $cache = null;
    if ($cache === null) {
        $cache = [];
        try {
            foreach (db()->query('SELECT chave, valor FROM configuracoes')->fetchAll() as $r) {
                $cache[$r['chave']] = $r['valor'];
            }
        } catch (PDOException $e) { /* tabela ainda não existe */ }
    }
    return array_key_exists($chave, $cache) && $cache[$chave] !== null && $cache[$chave] !== ''
        ? $cache[$chave] : $default;
}

function setConfig($chave, $valor) {
    db()->prepare('INSERT INTO configuracoes (chave, valor) VALUES (?, ?)
                   ON DUPLICATE KEY UPDATE valor = VALUES(valor)')
        ->execute([$chave, $valor]);
}

/**
 * Busca a cotação USD/EUR (em BRL) na AwesomeAPI. Retorna
 * ['usd'=>float, 'eur'=>float, 'data'=>string] ou null em caso de falha.
 */
function buscarCotacaoAPI() {
    $url = 'https://economia.awesomeapi.com.br/json/last/USD-BRL,EUR-BRL';
    $raw = false;
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_SSL_VERIFYPEER => false,
        ]);
        $raw = curl_exec($ch);
        curl_close($ch);
    }
    if ($raw === false) $raw = @file_get_contents($url);
    $d = $raw ? json_decode($raw, true) : null;
    if (!$d || empty($d['USDBRL']['bid']) || empty($d['EURBRL']['bid'])) return null;
    return [
        'usd'  => (float)$d['USDBRL']['bid'],
        'eur'  => (float)$d['EURBRL']['bid'],
        'data' => $d['USDBRL']['create_date'] ?? null,
    ];
}

/**
 * Localiza, no sistema Itallian Hairtech (A&M), o pedido cujo campo "Número
 * do Pedido do Cliente" bate com $numero (módulo Vendas > Consulta/Reimprime),
 * e devolve o cliente, o tipo de venda e os itens (Código A&M + Qtd já final,
 * %Negociação = nosso Desc. Comercial, %Diretoria = nosso Desc. Diretoria)
 * lançados lá. Usado por "Importa Pedido" (admin/pedidos.php).
 * Retorna ['ok'=>bool,'erro'=>?string,'clienteNome','clienteCnpj','tipoVenda',
 *          'pedidoInterno','numero','formaPagto' (coluna "Forma Pagto" do grid de
 *          busca), 'isAVista' (true quando "00 - A Vista" — aciona 5% de desconto,
 *          igual ao recurso de desconto Pix), 'descontoCanalAEM' (coluna "%Descto"
 *          do detalhe do pedido = nosso "Desconto do Canal"), 'descontoClienteAEM'
 *          (coluna "%Descto ST" = nosso "Desconto do Cliente"), 'pedidoAccademia'
 *          (coluna "Pedido Accademia" do Cadastro de Distribuidores — 'SIM'|'NAO'|null —
 *          SIM define o Canal de Venda do cliente como "Distribuidor", NAO como "Varejo"),
 *          'creditoUtilizadoAEM' (coluna "Credito Utilizado" do mesmo grid de busca —
 *          crédito do cliente já abatido do pedido lá no A&M; a importação lança essa
 *          quantia como concessão de crédito do cliente, já consumida por este pedido),
 *          'obs' (coluna "Obs" do grid Consulta/Reimprime), 'ehBf' (true quando o Obs
 *          começa com "BF" — pedido de campanha, usado pelo "Importa Pedido BF"),
 *          'itens'=>[['codigoAEM','nomeProduto','qtd','descComercial','descDiretoria','valorTotal'],...]].
 */
function buscarPedidoAEM(string $numero): array {
    $numero = preg_replace('/\D/', '', $numero);
    if ($numero === '') return ['ok' => false, 'erro' => 'Informe um número de pedido válido.'];
    if (!function_exists('curl_init')) return ['ok' => false, 'erro' => 'Extensão cURL indisponível no servidor.'];

    $chamar = function (string $path, ?array $postFields) {
        $ch = curl_init(aemBaseUrl() . $path);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_SSL_VERIFYPEER => true,
        ];
        if ($postFields !== null) {
            $opts[CURLOPT_POST]       = true;
            $opts[CURLOPT_POSTFIELDS] = http_build_query($postFields);
        }
        curl_setopt_array($ch, $opts);
        $resp = curl_exec($ch);
        curl_close($ch);
        return $resp === false ? '' : $resp;
    };

    // 1) Login — a sessão do A&M trafega via o parâmetro LNKTRANSPORTE, não por cookie.
    $loginHtml = $chamar('/cgi-bin/ITF/ITF.EXE', [
        'SubMenu'           => 'FROTA',
        'TxtLgloginUsuario' => AEM_LOGIN,
        'PwdLgloginSenha'   => AEM_SENHA,
    ]);
    if (!preg_match('/LNKTRANSPORTE=([0-9A-Za-z]+)/', $loginHtml, $m)) {
        return ['ok' => false, 'erro' => 'Não foi possível autenticar no sistema A&M.'];
    }
    $token = $m[1];

    // 2) Busca no grid "Consulta/Reimprime Pedidos" (Vendas) pelo Número do Pedido do Cliente.
    // O período padrão da tela é só o mês corrente — abrimos para 01/01/2000 até hoje.
    $buscaHtml = $chamar('/cgi-bin/ITF/PD0301.EXE', [
        'LNKTRANSPORTE' => $token,
        'SubOpcao'      => '',
        'SubForm'       => '',
        'TxtPedCliente' => $numero,
        'TxtNumero'     => '',
        'TxtDiaInicio'  => '01', 'TxtMesInicio' => '01', 'TxtAnoInicio' => '2000',
        'TxtDiaFim'     => date('d'), 'TxtMesFim' => date('m'), 'TxtAnoFim' => date('Y'),
        'SelVendedor'   => '', 'TxtCodDist' => '', 'TxtDistrib' => '', 'TxtProduto' => '',
    ]);
    preg_match_all('/PD0303\.EXE\?LNKTRANSPORTE=[0-9A-Za-z]+&SidPed=(\d+)/', $buscaHtml, $mm);
    $sids = array_values(array_unique($mm[1] ?? []));
    if (count($sids) === 0) return ['ok' => false, 'erro' => 'Pedido não encontrado no sistema A&M.'];
    if (count($sids) > 1)  return ['ok' => false, 'erro' => 'Mais de um pedido encontrado com esse número — confira no sistema A&M.'];
    $sidPed = $sids[0];

    // Coluna "Forma Pagto" (14ª <TD> da linha) do próprio grid de busca — "00 - A Vista"
    // significa pagamento à vista e aciona o desconto de 5% (mesmo recurso do "Pix").
    // Coluna "Codigo" (8ª <TD>) identifica o cliente/distribuidor — usada a seguir para
    // consultar o Cadastro de Distribuidores. Coluna "Credito Utilizado" (11ª <TD>) traz
    // o valor de crédito do cliente já abatido do pedido lá no A&M.
    $parseValorBR = function ($cell) {
        preg_match('/[\d.,]+/', (string)$cell, $mm);
        return isset($mm[0]) ? (float)str_replace(['.', ','], ['', '.'], $mm[0]) : 0.0;
    };
    $formaPagto = '';
    $codigoClienteAEM = '';
    $creditoUtilizadoAEM = 0.0;
    $obsPedido = '';
    preg_match_all('/<TR[^>]*>(.*?)<\/TR>/is', $buscaHtml, $rowsBusca);
    foreach ($rowsBusca[1] as $rowHtml) {
        if (strpos($rowHtml, 'SidPed=' . $sidPed) === false) continue;
        preg_match_all('/<TD[^>]*>(.*?)<\/TD>/is', $rowHtml, $cellsBuscaM);
        $cellsBusca = array_map(function ($c) {
            return trim(html_entity_decode(strip_tags($c), ENT_QUOTES, 'UTF-8'));
        }, $cellsBuscaM[1] ?? []);
        if (isset($cellsBusca[14])) $formaPagto = $cellsBusca[14];
        if (isset($cellsBusca[7]))  $codigoClienteAEM = $cellsBusca[7];
        if (isset($cellsBusca[10])) $creditoUtilizadoAEM = $parseValorBR($cellsBusca[10]);
        // "Obs" do pedido = célula logo após a "Forma Pagto" ("00 - A Vista", "71B - 30/60/90DD"…).
        // Mesmo critério do módulo Análise Financeira: pedido de campanha começa com "BF".
        foreach ($cellsBusca as $ix => $cel) {
            if (preg_match('/^\d+[A-Za-z]?\s*-\s*\S/', $cel)) { $obsPedido = $cellsBusca[$ix + 1] ?? ''; break; }
        }
        break;
    }
    preg_match('/^(\d+)/', $formaPagto, $mfp);
    $isAVista = (($mfp[1] ?? '') === '00') && (stripos($formaPagto, 'vista') !== false);

    // Cadastro de Distribuidores (Cadastro > Cadastro de Distribuidores, CL200.EXE): localiza
    // a linha pelo "Codigo" (2ª <TD>) e lê a coluna "Pedido Accademia" (última <TD>, SIM/NAO) —
    // usada para definir o Canal de Venda do cliente no SisPed (SIM=Distribuidor, NAO=Varejo).
    $pedidoAccademia = null;
    if ($codigoClienteAEM !== '') {
        $distribHtml = $chamar('/cgi-bin/ITF/CL200.EXE', [
            'LNKTRANSPORTE' => $token,
            'HidMenu'       => 'CLMENU.EXE',
            'SubMenu'       => 'FROTA',
        ]);
        // Página com milhares de linhas — localiza os limites do <TBODY> com strpos (não regex,
        // que estoura o backtrack limit do PCRE ao varrer um documento desse tamanho).
        $posTabela = strpos($distribHtml, 'id="tabela"');
        if ($posTabela === false) $posTabela = strpos($distribHtml, "id='tabela'");
        $posTBody = $posTabela !== false ? strpos($distribHtml, '<TBODY>', $posTabela) : false;
        $posTBodyFim = $posTBody !== false ? strpos($distribHtml, '</TBODY>', $posTBody) : false;
        if ($posTBody !== false && $posTBodyFim !== false) {
            $tbodyDist = substr($distribHtml, $posTBody + 7, $posTBodyFim - $posTBody - 7);
            preg_match_all('/<TR[^>]*>(.*?)<\/TR>/is', $tbodyDist, $distRows);
            foreach ($distRows[1] as $rowHtml) {
                preg_match_all('/<TD[^>]*>(.*?)<\/TD>/is', $rowHtml, $cellsDistM);
                $cellsDist = array_map(function ($c) {
                    return trim(html_entity_decode(strip_tags($c), ENT_QUOTES, 'UTF-8'));
                }, $cellsDistM[1] ?? []);
                if (count($cellsDist) < 18) continue;
                // O último dígito do "Codigo" identifica a loja (mesmo cliente pode ter
                // mais de uma) — compara só os 5 primeiros dígitos dos dois lados.
                if (substr($cellsDist[1], 0, 5) === substr($codigoClienteAEM, 0, 5)) {
                    $pedidoAccademia = strtoupper($cellsDist[17]);
                    break;
                }
            }
        }
    }

    // 3) Detalhe do pedido (coluna "Pedido Interno" do grid de busca).
    $raw = $chamar('/cgi-bin/ITF/PD0303.EXE?LNKTRANSPORTE=' . $token . '&SidPed=' . $sidPed, null);
    if ($raw === '') return ['ok' => false, 'erro' => 'Falha ao consultar o detalhe do pedido no A&M.'];
    $html = @mb_convert_encoding($raw, 'UTF-8', 'ISO-8859-1');
    if ($html === false || $html === '') $html = $raw;

    preg_match('/Cliente:\s*<\/FONT>\s*<\/TD>\s*<TD[^>]*>\s*<FONT[^>]*>\s*<b>\s*([^<]*?)\s*<\/b>/is', $html, $mc);
    $clienteNome = trim(preg_replace('/^\d+\s+/', '', trim($mc[1] ?? '')));

    preg_match('/CNPJ:\s*<\/FONT>\s*<\/TD>\s*<TD[^>]*>\s*<FONT[^>]*>\s*<b>\s*([^<]*?)\s*<\/b>/is', $html, $mj);
    $clienteCnpj = preg_replace('/\D/', '', trim($mj[1] ?? ''));

    preg_match('/Pedido Interno\s+([\d.]+)\s+(\d{2}\/\d{2}\/\d{4})\s+([A-Z])-/is', $html, $mt);
    $pedidoInterno = $mt[1] ?? null;
    $tipoVenda = (isset($mt[3]) && strtoupper($mt[3]) === 'B') ? 'bonificacao' : 'venda';

    // Tabela de itens (div id="itens"): Seq, Código DZYON (rótulo da própria coluna no A&M), Catalogo, Nome do Produto, ST,
    // Preço Tabela, %Descto, %Descto ST, Valor Unitário, %Negociação, Valor Negociado,
    // %Diretoria, Qtd, Valor Líquido, Valor Total.
    if (!preg_match('/id=["\']itens["\'].*?<TBODY>(.*?)<\/TBODY>/is', $html, $mBody)) {
        return ['ok' => false, 'erro' => 'Não foi possível ler os itens do pedido no A&M.'];
    }
    preg_match_all('/<TR[^>]*>(.*?)<\/TR>/is', $mBody[1], $rows);
    $parsePct = function ($cell) {
        preg_match('/[\d,]+/', $cell, $mm);
        return isset($mm[0]) ? (float)str_replace(',', '.', $mm[0]) : 0.0;
    };
    $itens = [];
    $descontoCanalAEM = 0.0;
    $descontoClienteAEM = 0.0;
    foreach ($rows[1] as $rowHtml) {
        preg_match_all('/<TD[^>]*>(.*?)<\/TD>/is', $rowHtml, $cellsM);
        $cells = array_map(function ($c) {
            return trim(html_entity_decode(strip_tags($c), ENT_QUOTES, 'UTF-8'));
        }, $cellsM[1] ?? []);
        if (count($cells) < 13) continue;
        if (!$itens) {
            // %Descto (col 6) = nosso "Desconto do Canal"; %Descto ST (col 7) = nosso "Desconto do Cliente".
            $descontoCanalAEM   = $parsePct($cells[6]);
            $descontoClienteAEM = $parsePct($cells[7]);
        }
        $itens[] = [
            'codigoAEM' => $cells[1],
            'nomeProduto' => $cells[3],
            'qtd'         => (int)preg_replace('/\D/', '', $cells[12]),
            // %Negociação (col 9) = nosso "Desc. Comercial"; %Diretoria (col 11) = nosso "Desc. Diretoria".
            'descComercial' => $parsePct($cells[9]),
            'descDiretoria' => $parsePct($cells[11]),
            // Valor Total do item (col 14) — usado pela análise de campanha do "Importa Pedido BF".
            'valorTotal'  => $parseValorBR($cells[14] ?? ''),
        ];
    }
    if (!$itens) return ['ok' => false, 'erro' => 'Pedido encontrado, mas sem itens no A&M.'];

    return [
        'ok'                 => true,
        'erro'               => null,
        'clienteNome'        => $clienteNome,
        'clienteCnpj'        => $clienteCnpj,
        'tipoVenda'          => $tipoVenda,
        'pedidoInterno'      => $pedidoInterno,
        'numero'             => $numero,
        'formaPagto'         => $formaPagto,
        'isAVista'           => $isAVista,
        'descontoCanalAEM'   => $descontoCanalAEM,
        'descontoClienteAEM' => $descontoClienteAEM,
        'pedidoAccademia'    => $pedidoAccademia,
        'creditoUtilizadoAEM' => $creditoUtilizadoAEM,
        'obs'                => $obsPedido,
        'ehBf'               => (strtoupper(substr(trim($obsPedido), 0, 2)) === 'BF'),
        'itens'              => $itens,
    ];
}

/**
 * Pedidos do A&M no período nas situações pedidas (padrão só "FC - Faturado"), com o detalhe de cada um.
 * Somente leitura; usado pelo relatório admin/relatorios/margem-am-faturados.php, que calcula a margem
 * sem gravar nada no SisPed.
 *
 * - "FC - Faturado" vem da tela de faturados: Vendas > "Consulta/Reimprime Pedidos" do grupo Faturados
 *   (PD030F -> PD0301F, detalhe PD0303F). Período = data do FATURAMENTO, valor = valor faturado e
 *   itens/quantidades = os faturados (produto em falta sai do pedido ou vem com qtd menor — é o correto).
 * - As demais situações ("AB - Liberado para o faturamento", "AC - Liberado para o financeiro",
 *   "SA - Bloqueado"…) vêm de Vendas > "Consulta/Reimprime" (PD030 -> PD0301, RdbSel=V, detalhe PD0303),
 *   com período pela data do pedido.
 * Entram os pedidos "PED" e "MAT". Supervisor = o do CADASTRO do cliente (coluna "Vend Cad" do grid de
 * faturados; nas demais situações, coluna "Vend" do Cadastro de Distribuidores CL200), com o nome da
 * coluna "Usuário" de Acesso > "Cadastra Usuários do Sistema" (FJ001U), buscado pelo código (S070…).
 *
 * Grid PD0301F: Pedido Interno ("PED 00930318"), Pedido Cliente, Data (faturamento), Emis, Vend Ped,
 * Vend Cad, Tipo, Codigo, Cliente, Valor Pedido, Valor Credito, Status, Boleto, Forma Pagto, Obs.
 * Grid PD0301: S, PedidoCliente ("PED nnn"), PedidoInterno, Data, Emis, VendPed, Tipo, Codigo, Cliente,
 * ValorPedido, CreditoUtilizado, Situação, Altera, Forma Pagto, Obs, MA.
 * Nos dois, as posições são contadas a partir da célula "PED/MAT nnn" (a 1ª célula de algumas linhas
 * traz um onclick com HTML dentro, que desloca a contagem). Os itens do detalhe são lidos pelo título
 * das colunas (o PD0303F tem a coluna "Lote" a mais).
 *
 * 'divergencias' (textos; vazio = ok): item cujo Valor Líquido não fecha com Preço Tabela e os
 * percentuais (%Descto + %Descto ST somados, depois %Negociação e %Diretoria em cascata) ou pedido cujo
 * Valor Total dos itens difere de Σ Qtd × Valor Líquido — o relatório lista esses pedidos à parte e
 * não os soma.
 *
 * @param string $dataIni aaaa-mm-dd
 * @param string $dataFim aaaa-mm-dd (limitada a hoje)
 * @param array  $filtros 'cliente' => trecho do nome ou código do A&M; 'bf' => '1' só BF | '0' só não-BF;
 *                        'situacoes' => códigos de 2 letras da coluna Situação (padrão ['FC'])
 * @return array ['ok'=>bool,'erro'=>?string,'pedidos'=>[['numero','tipo' (PED|MAT),'pedido_interno','sid_ped',
 *               'fonte' (faturado|pedido),'data' (faturamento no FC; pedido nas demais),'data_pedido',
 *               'codigo','cliente','vendedor_cod','vendedor' (nome do supervisor do cadastro),'cliente_nome',
 *               'cnpj','uf','cidade','valor_pedido','credito_utilizado','situacao','situacao_cod','forma',
 *               'is_a_vista','obs','eh_bf','pedido_accademia','itens'=>[['codigo','nome','pct_descto',
 *               'pct_descto_st','pct_negociacao','pct_diretoria','qtd','valor_total','preco_tabela' (coluna
 *               "Preço Tabela" do A&M)],...],'divergencias'=>[...],'descto_zerado','erro'=>?string], ...]]
 *               — mais recentes primeiro.
 */
function pedidosFaturadosAEM(string $dataIni, string $dataFim, array $filtros = []): array {
    $falha = fn($msg) => ['ok' => false, 'erro' => $msg, 'pedidos' => []];
    if (!function_exists('curl_init')) return $falha('Extensão cURL indisponível no servidor.');
    $ti = strtotime($dataIni);
    $tf = strtotime($dataFim);
    if (!$ti || !$tf || $ti > $tf) return $falha('Período inválido.');
    $tf = min($tf, strtotime(date('Y-m-d')));
    if ($ti > $tf) return ['ok' => true, 'erro' => null, 'pedidos' => []];
    $filtroCliente = mb_strtolower(trim((string)($filtros['cliente'] ?? '')));
    $filtroBf      = (string)($filtros['bf'] ?? '');
    // Situações a trazer = código de 2 letras antes do " - " na coluna Situação ("FC - Faturado" -> FC).
    $situacoes = array_values(array_filter(array_map('strtoupper', (array)($filtros['situacoes'] ?? ['FC'])),
        fn($s) => preg_match('/^[A-Z]{2}$/', $s)));
    if (!$situacoes) $situacoes = ['FC'];
    $outras = array_values(array_diff($situacoes, ['FC']));

    $chamar = function (string $path, array $post) {
        $ch = curl_init(aemBaseUrl() . $path);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 45, CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_USERAGENT => 'Mozilla/5.0', CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post),
        ]);
        $r = curl_exec($ch);
        curl_close($ch);
        return $r === false ? '' : (@mb_convert_encoding($r, 'UTF-8', 'ISO-8859-1') ?: $r);
    };
    $txt = function ($h) {
        $s = str_replace("\xC2\xA0", ' ', html_entity_decode(strip_tags((string)$h), ENT_QUOTES, 'UTF-8'));
        return trim(preg_replace('/\s+/', ' ', $s));
    };
    $num = function ($s) {
        $s = preg_replace('/[^\d.,-]/', '', (string)$s);
        return $s === '' ? 0.0 : (float)str_replace(['.', ','], ['', '.'], $s);
    };
    // Título de coluna sem acento/espaço ("% Descto ST" -> "%desctost", "Usuário" -> "usuario").
    $chave = fn($h) => preg_replace('/[^a-z%]/', '', strtr(mb_strtolower($txt($h), 'UTF-8'),
        ['á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'é' => 'e', 'ê' => 'e', 'í' => 'i', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ú' => 'u', 'ç' => 'c']));
    $fmt = fn($v) => number_format((float)$v, 2, ',', '.');
    $periodo = [
        'TxtDiaInicio' => date('d', $ti), 'TxtMesInicio' => date('m', $ti), 'TxtAnoInicio' => date('Y', $ti),
        'TxtDiaFim' => date('d', $tf), 'TxtMesFim' => date('m', $tf), 'TxtAnoFim' => date('Y', $tf),
    ];

    // 1) Login.
    $loginHtml = $chamar('/cgi-bin/ITF/ITF.EXE', ['SubMenu' => 'FROTA', 'TxtLgloginUsuario' => AEM_LOGIN, 'PwdLgloginSenha' => AEM_SENHA]);
    if (!preg_match('/LNKTRANSPORTE=([0-9A-Za-z]+)/', $loginHtml, $m)) return $falha('Não foi possível autenticar no sistema A&M.');
    $token = $m[1];

    // 2) Nome dos supervisores: Acesso > "Cadastra Usuários do Sistema" (FJ001U) — Código (S070) => Usuário.
    //    A lista já vem inteira (liberados e bloqueados). Página grande: limites por strpos, não regex.
    $usuarios = [];
    $chamar('/cgi-bin/ITF/LOGIN.EXE', ['LNKTRANSPORTE' => $token, 'TxtTransac' => '0010']);
    $uHtml = $chamar('/cgi-bin/ITF/FJ001U.EXE', ['LNKTRANSPORTE' => $token, 'HidMenu' => 'TRMENU.EXE', 'SubMenu' => 'FROTA']);
    $posH = stripos($uHtml, '<THEAD>');
    $posB = $posH !== false ? stripos($uHtml, '<TBODY>', $posH) : false;
    $posE = $posB !== false ? stripos($uHtml, '</TBODY>', $posB) : false;
    if ($posE !== false) {
        preg_match_all('/<T[HD]\b[^>]*>(.*?)<\/T[HD]>/is', substr($uHtml, $posH, $posB - $posH), $uh);
        $uCols = array_map($chave, $uh[1]);
        $iNome = array_search('usuario', $uCols, true);
        $iCod  = array_search('codigo', $uCols, true);
        if ($iNome !== false && $iCod !== false) {
            preg_match_all('/<TR\b[^>]*>(.*?)<\/TR>/is', substr($uHtml, $posB + 7, $posE - $posB - 7), $ur);
            foreach ($ur[1] as $tr) {
                preg_match_all('/<TD\b[^>]*>(.*?)<\/TD>/is', $tr, $ud);
                $cod  = $txt($ud[1][$iCod] ?? '');
                $nome = $txt($ud[1][$iNome] ?? '');
                if ($cod !== '' && $nome !== '' && !isset($usuarios[$cod])) $usuarios[$cod] = $nome;
            }
        }
    }

    // 3) Cadastro de Distribuidores (CL200) por Codigo: "Pedido Accademia" (SIM/NAO, pelos 5 primeiros
    //    dígitos — define o canal do cálculo, Distribuidor/Varejo, mesma regra do "Importa Pedido") e "Vend"
    //    (supervisor do cadastro, usado nas situações que não vêm do grid de faturados).
    $mapAccademia = []; $mapVend = []; $mapVend5 = [];
    $distribHtml = $chamar('/cgi-bin/ITF/CL200.EXE', ['LNKTRANSPORTE' => $token, 'HidMenu' => 'CLMENU.EXE', 'SubMenu' => 'FROTA']);
    $posTab = strpos($distribHtml, 'id="tabela"');
    if ($posTab === false) $posTab = strpos($distribHtml, "id='tabela'");
    $posDB = $posTab !== false ? strpos($distribHtml, '<TBODY>', $posTab) : false;
    $posDE = $posDB !== false ? strpos($distribHtml, '</TBODY>', $posDB) : false;
    if ($posDB !== false && $posDE !== false) {
        preg_match_all('/<TR[^>]*>(.*?)<\/TR>/is', substr($distribHtml, $posDB + 7, $posDE - $posDB - 7), $dRows);
        foreach ($dRows[1] as $rowHtml) {
            preg_match_all('/<TD[^>]*>(.*?)<\/TD>/is', $rowHtml, $dc);
            $cd = array_map($txt, $dc[1]);
            if (count($cd) < 18) continue;
            $key = substr($cd[1], 0, 5);
            if ($key === '') continue;
            $mapAccademia[$key] = strtoupper($cd[17]);
            if ($cd[3] !== '') {
                $mapVend[$cd[1]] = $cd[3];
                $mapVend5[$key]  = $mapVend5[$key] ?? $cd[3];
            }
        }
    }
    unset($uHtml, $distribHtml);

    // Supervisor do cadastro: código (do grid ou, sem ele, do CL200) => nome do usuário no A&M.
    $supervisor = function (string $cod, string $codigoCliente, string $nomeGrid) use ($usuarios, $mapVend, $mapVend5): array {
        if ($cod === '') $cod = $mapVend[$codigoCliente] ?? ($mapVend5[substr($codigoCliente, 0, 5)] ?? '');
        return $cod === '' ? ['', $nomeGrid] : [$cod, $usuarios[$cod] ?? $cod];
    };
    // Filtros de cliente e BF; devolve null quando o pedido fica fora, senão se é BF (Obs começa com "BF").
    $passa = function (string $codigo, string $cliente, string $obs) use ($filtroCliente, $filtroBf): ?bool {
        if ($filtroCliente !== '' && mb_strpos(mb_strtolower($codigo . ' ' . $cliente), $filtroCliente) === false) return null;
        $ehBf = strtoupper(substr(trim($obs), 0, 2)) === 'BF';
        if (($filtroBf === '1' && !$ehBf) || ($filtroBf === '0' && $ehBf)) return null;
        return $ehBf;
    };
    // Linhas do grid (SidPed, células, posição da célula "PED/MAT nnn"); null = página sem <TBODY>.
    $linhasGrid = function (string $grid) use ($txt): ?array {
        $posB = stripos($grid, '<TBODY>');
        $posE = $posB !== false ? stripos($grid, '</TBODY>', $posB) : false;
        if ($posB === false || $posE === false) return null;
        preg_match_all('/<TR\b[^>]*>(.*?)<\/TR>/is', substr($grid, $posB + 7, $posE - $posB - 7), $trs);
        $out = [];
        foreach ($trs[1] as $tr) {
            if (!preg_match('/SidPed=(\d+)/', $tr, $ms)) continue;
            preg_match_all('/<TD\b[^>]*>(.*?)<\/TD>/is', $tr, $tds);
            $c = array_map($txt, $tds[1]);
            foreach ($c as $ix => $cel) {
                if (preg_match('/^(PED|MAT)\s*(\d+)/i', $cel, $mp)) { $out[] = [$ms[1], $c, $ix, strtoupper($mp[1]), $mp[2]]; break; }
            }
        }
        return $out;
    };
    // Detalhe do pedido (PD0303 / PD0303F): cliente, CNPJ, UF, data do pedido e itens (lidos pelo título da coluna).
    // $faturado = PD0303F, onde "Valor Unitário" é o preço FATURADO (no PD0303 é o do pedido, após %Descto/%Descto ST).
    $lerDetalhe = function (array &$p, string $det, bool $faturado) use ($txt, $num, $chave, $fmt) {
        if (!preg_match('/id=["\']itens["\'](.*?)<TBODY>(.*?)<\/TBODY>/is', $det, $mBody)) {
            $p['erro'] = 'detalhe do pedido não lido';
            return;
        }
        if (preg_match('/Cliente:\s*<\/FONT>\s*<\/TD>\s*<TD[^>]*>\s*<FONT[^>]*>\s*<b>\s*([^<]*?)\s*<\/b>/is', $det, $mc)) {
            $p['cliente_nome'] = trim(preg_replace('/^\d+\s+/', '', $txt($mc[1])));
        }
        if (preg_match('/CNPJ:\s*<\/FONT>\s*<\/TD>\s*<TD[^>]*>\s*<FONT[^>]*>\s*<b>\s*([^<]*?)\s*<\/b>/is', $det, $mj)) {
            $p['cnpj'] = $txt($mj[1]);
        }
        if (preg_match('/CEP\/Cidade\/UF:\s*<\/FONT>\s*<\/TD>\s*<TD[^>]*>\s*<FONT[^>]*>\s*<b>\s*(\d*)\s*(.*?)\s+([A-Z]{2})\s*<\/b>/is', $det, $mu)) {
            $p['cidade'] = $txt($mu[2]);
            $p['uf']     = strtoupper($mu[3]);
        }
        if (preg_match('/Pedido Interno\s+[\d.]+\s+(\d{2})\/(\d{2})\/(\d{4})/i', $det, $mdp)) {
            $p['data_pedido'] = "{$mdp[3]}-{$mdp[2]}-{$mdp[1]}";
        }
        preg_match_all('/<T[HD]\b[^>]*>(.*?)<\/T[HD]>/is', $mBody[1], $mh);
        $ix = array_flip(array_map($chave, $mh[1]));
        // PD0303F de pedido de exportação: Seq, Código DZYON, Catalogo, Lote, Nome do Produto, Vr Unitário Dolar,
        // Vr Total Dolar, Qtd, Vr Unitário, Vr Total — sem Preço Tabela nem percentuais; valores em R$.
        $exportacao = !isset($ix['valortotal']) && isset($ix['vrtotal']);
        if ($exportacao) {
            $ix['valortotal']    = $ix['vrtotal'];
            $ix['valorunitario'] = $ix['vrunitario'] ?? null;
        }
        $minCelulas = $exportacao ? count($mh[1]) : 13;
        if (!isset($ix['codigodzyon'], $ix['qtd'], $ix['valortotal'])) {
            // Sem títulos legíveis: layout fixo do PD0303 (sem a coluna "Lote").
            $ix = ['codigodzyon' => 1, 'nomedoproduto' => 3, 'precotabela' => 5, '%descto' => 6, '%desctost' => 7, 'valorunitario' => 8,
                   '%negociacao' => 9, 'valornegociado' => 10, '%diretoria' => 11, 'qtd' => 12, 'valorliquido' => 13, 'valortotal' => 14];
        }
        $col = fn(array $ic, string $k) => isset($ix[$k]) ? ($ic[$ix[$k]] ?? '') : '';
        $itDiv = []; $somaTotal = 0.0; $somaLiq = 0.0;
        preg_match_all('/<TR[^>]*>(.*?)<\/TR>/is', $mBody[2], $itrs);
        foreach ($itrs[1] as $itrHtml) {
            preg_match_all('/<TD[^>]*>(.*?)<\/TD>/is', $itrHtml, $itds);
            $ic = array_map($txt, $itds[1]);
            if (count($ic) < $minCelulas) continue;
            $it = [
                'codigo'         => $col($ic, 'codigodzyon'),
                'nome'           => $col($ic, 'nomedoproduto'),
                'pct_descto'     => $num($col($ic, '%descto')),
                'pct_descto_st'  => $num($col($ic, '%desctost')),
                'pct_negociacao' => $num($col($ic, '%negociacao')),
                'pct_diretoria'  => $num($col($ic, '%diretoria')),
                'qtd'            => (int)round($num($col($ic, 'qtd'))),   // PD0303F traz "6,00"
                'valor_total'    => $num($col($ic, 'valortotal')),
            ];
            $preco = $num($col($ic, 'precotabela'));
            $vLiq  = $num($col($ic, 'valorliquido'));
            // Exportação: o preço é o Vr Unitário em R$ faturado (Vr Total ÷ Qtd, a tela arredonda em 2 casas) e
            // entra como Preço Tabela do pedido, sem descontos.
            if ($exportacao && $it['qtd'] > 0) $preco = $it['valor_total'] / $it['qtd'];
            // Item com %Descto mas Valor Unitário do pedido = Preço Tabela (ex.: Amazon, Accademia): o preço já vem
            // líquido e o desconto não foi aplicado — considera %Descto 0 (regra do usuário). No PD0303F o Valor
            // Unitário é o faturado; o do pedido sai do Valor Negociado ÷ (1 − %Negociação).
            $vUnitPed = $faturado
                ? ($it['pct_negociacao'] < 100 ? $num($col($ic, 'valornegociado')) / (1 - $it['pct_negociacao'] / 100) : 0.0)
                : $num($col($ic, 'valorunitario'));
            if ($it['pct_descto'] > 0 && $preco > 0 && abs($vUnitPed - $preco) <= max(0.01, $preco * 0.002)) {
                $it['pct_descto'] = 0.0;
                $p['descto_zerado']++;
            }
            $it['preco_tabela'] = $preco;   // base do cálculo de margem no lugar do preço padrão do SisPed
            // Valores crus do A&M, para a conferência das divergências no relatório.
            $it['valor_unitario']  = $num($col($ic, 'valorunitario'));
            $it['valor_negociado'] = $num($col($ic, 'valornegociado'));
            $it['valor_liquido']   = $vLiq;
            $it['liquido_calc']    = null;    // Valor Líquido pelos percentuais (null = sem preço/valor para conferir)
            $it['diverge']         = false;
            // Conferência: Preço Tabela × (1 − %Descto − %Descto ST) × (1 − %Negociação) × (1 − %Diretoria) = Valor Líquido.
            if ($preco > 0 && $vLiq > 0) {
                $calc = $preco * (1 - min(100, $it['pct_descto'] + $it['pct_descto_st']) / 100)
                      * (1 - $it['pct_negociacao'] / 100) * (1 - $it['pct_diretoria'] / 100);
                $it['liquido_calc'] = round($calc, 4);
                if (abs($calc - $vLiq) > max(0.02, $vLiq * 0.003)) {
                    $it['diverge'] = true;
                    $itDiv[] = $it['codigo'] . ' (Valor Líquido ' . $fmt($vLiq) . ', pelos % daria ' . $fmt($calc) . ')';
                }
            }
            $p['itens'][] = $it;
            $somaTotal += $it['valor_total'];
            $somaLiq   += $it['qtd'] * $vLiq;
        }
        if (!$p['itens']) { $p['erro'] = 'pedido sem itens no A&M'; return; }
        if ($itDiv) {
            $p['divergencias'][] = count($itDiv) . ' item(ns) em que Preço Tabela e percentuais não fecham com o Valor Líquido: '
                . implode('; ', array_slice($itDiv, 0, 3)) . (count($itDiv) > 3 ? '…' : '');
        }
        if ($somaLiq > 0 && abs($somaTotal - $somaLiq) > max(1.0, $somaLiq * 0.005)) {
            $p['divergencias'][] = 'Valor Total dos itens R$ ' . $fmt($somaTotal) . ' × Qtd × Valor Líquido R$ ' . $fmt($somaLiq)
                . ' (' . sprintf('%+.1f', ($somaTotal / $somaLiq - 1) * 100) . '%)';
        }
    };
    $vazio = ['cliente_nome' => '', 'cnpj' => '', 'uf' => '', 'cidade' => '', 'itens' => [], 'divergencias' => [], 'descto_zerado' => 0, 'erro' => null];

    $pedidos = [];

    // 4) Demais situações (AB/AC/SA…): Vendas > "Consulta/Reimprime" > "Pesquisar Pedidos" (PD0301) +
    //    detalhe PD0303 — período pela data do pedido, só vendas (RdbSel=V), sem os flags de "Aguardando…".
    if ($outras) {
        $chamar('/cgi-bin/ITF/LOGIN.EXE', ['LNKTRANSPORTE' => $token, 'TxtTransac' => '0163']);
        $chamar('/cgi-bin/ITF/PD030.EXE', ['LNKTRANSPORTE' => $token, 'HidMenu' => 'VDMENU.EXE', 'SubMenu' => 'FROTA']);
        $grid = $chamar('/cgi-bin/ITF/PD0301.EXE', [
            'LNKTRANSPORTE' => $token, 'SubOpcao' => '', 'SubForm' => '', 'TxtPedCliente' => '', 'TxtNumero' => '',
            'SelVendedor' => '', 'TxtCodDist' => '', 'TxtDistrib' => '', 'status' => '', 'TxtProduto' => '', 'RdbSel' => 'V',
        ] + $periodo);
        $linhas = $linhasGrid($grid);
        if ($linhas === null && stripos($grid, 'PedidoCliente') === false) return $falha('Não foi possível ler o grid Consulta/Reimprime do A&M.');
        $ini = count($pedidos);
        foreach ($linhas ?? [] as [$sid, $c, $a, $tipo, $nro]) {
            $situacao = $c[$a + 10] ?? '';
            if (!preg_match('/^([A-Z]{2})\s*-/i', $situacao, $msit) || !in_array(strtoupper($msit[1]), $outras, true)) continue;
            $codigo      = $c[$a + 6] ?? '';
            $clienteGrid = $c[$a + 7] ?? '';
            // Forma Pagto = 1ª célula após a Situação no formato "00 - A Vista" / "71B - 30/60/90DD"; Obs = a seguinte.
            $forma = ''; $obs = '';
            for ($k = $a + 11, $n = count($c); $k < $n; $k++) {
                if (preg_match('/^\d+[A-Za-z]?\s*-\s*\S/', $c[$k])) { $forma = $c[$k]; $obs = $c[$k + 1] ?? ''; break; }
            }
            $ehBf = $passa($codigo, $clienteGrid, $obs);
            if ($ehBf === null) continue;
            preg_match('/(\d{2})\/(\d{2})\/(\d{4})/', $c[$a + 2] ?? '', $md);
            preg_match('/^(\d+)/', $forma, $mfp);
            [$vCod, $vNome] = $supervisor('', $codigo, $c[$a + 4] ?? '');
            $data = $md ? "{$md[3]}-{$md[2]}-{$md[1]}" : null;
            $pedidos[] = [
                'numero' => ltrim($nro, '0'), 'tipo' => $tipo, 'pedido_interno' => $c[$a + 1] ?? '', 'sid_ped' => $sid,
                'fonte' => 'pedido', 'data' => $data, 'data_pedido' => $data,
                'codigo' => $codigo, 'cliente' => $clienteGrid, 'vendedor_cod' => $vCod, 'vendedor' => $vNome,
                'valor_pedido' => $num($c[$a + 8] ?? ''), 'credito_utilizado' => $num($c[$a + 9] ?? ''),
                'situacao' => $situacao, 'situacao_cod' => strtoupper($msit[1]), 'forma' => $forma,
                'is_a_vista' => (($mfp[1] ?? '') === '00') && stripos($forma, 'vista') !== false,
                'obs' => $obs, 'eh_bf' => $ehBf, 'pedido_accademia' => $mapAccademia[substr($codigo, 0, 5)] ?? null,
            ] + $vazio;
        }
        for ($i = $ini, $n = count($pedidos); $i < $n; $i++) {
            $lerDetalhe($pedidos[$i], $chamar('/cgi-bin/ITF/PD0303.EXE', ['LNKTRANSPORTE' => $token, 'SidPed' => $pedidos[$i]['sid_ped']]), false);
        }
    }

    // 5) "FC - Faturado": Vendas > "Consulta/Reimprime Pedidos" (grupo Faturados, PD030F -> PD0301F) + detalhe
    //    PD0303F. O SidPed deste grid só vale no PD0303F (no PD0303 abre outro pedido).
    if (in_array('FC', $situacoes, true)) {
        $chamar('/cgi-bin/ITF/LOGIN.EXE', ['LNKTRANSPORTE' => $token, 'TxtTransac' => '0693']);
        $chamar('/cgi-bin/ITF/PD030F.EXE', ['LNKTRANSPORTE' => $token, 'HidMenu' => 'VDMENU.EXE', 'SubMenu' => 'FROTA']);
        $grid = $chamar('/cgi-bin/ITF/PD0301F.EXE', [
            'LNKTRANSPORTE' => $token, 'SubOpcao' => '', 'SubForm' => '', 'TxtPedCliente' => '', 'TxtNumero' => '',
            'SelVendedor' => '', 'TxtCodDist' => '', 'TxtDistrib' => '', 'status' => '', 'TxtProduto' => '', 'SelForma' => '', 'RdbSel' => 'V',
        ] + $periodo);
        $linhas = $linhasGrid($grid);
        if ($linhas === null && stripos($grid, 'Pedidos Faturados') === false) return $falha('Não foi possível ler o grid de pedidos faturados do A&M.');
        $ini = count($pedidos);
        foreach ($linhas ?? [] as [$sid, $c, $a, $tipo, $nro]) {
            if (stripos($c[$a + 11] ?? '', 'fatur') === false) continue;
            $codigo      = $c[$a + 7] ?? '';
            $clienteGrid = $c[$a + 8] ?? '';
            $forma       = $c[$a + 13] ?? '';
            $obs         = $c[$a + 14] ?? '';
            $ehBf = $passa($codigo, $clienteGrid, $obs);
            if ($ehBf === null) continue;
            preg_match('/(\d{2})\/(\d{2})\/(\d{4})/', $c[$a + 2] ?? '', $md);
            preg_match('/^(\d+)/', $forma, $mfp);
            [$vCod, $vNome] = $supervisor($c[$a + 5] ?? '', $codigo, '');
            $pedidos[] = [
                'numero' => ltrim(preg_replace('/\D/', '', $c[$a + 1] ?? ''), '0'), 'tipo' => $tipo,
                'pedido_interno' => number_format((int)$nro, 0, '', '.'), 'sid_ped' => $sid,
                'fonte' => 'faturado', 'data' => $md ? "{$md[3]}-{$md[2]}-{$md[1]}" : null, 'data_pedido' => null,
                'codigo' => $codigo, 'cliente' => $clienteGrid, 'vendedor_cod' => $vCod, 'vendedor' => $vNome,
                'valor_pedido' => $num($c[$a + 9] ?? ''), 'credito_utilizado' => $num($c[$a + 10] ?? ''),
                'situacao' => 'FC - Faturado', 'situacao_cod' => 'FC', 'forma' => $forma,
                'is_a_vista' => (($mfp[1] ?? '') === '00') && stripos($forma, 'vista') !== false,
                'obs' => $obs, 'eh_bf' => $ehBf, 'pedido_accademia' => $mapAccademia[substr($codigo, 0, 5)] ?? null,
            ] + $vazio;
        }
        for ($i = $ini, $n = count($pedidos); $i < $n; $i++) {
            $lerDetalhe($pedidos[$i], $chamar('/cgi-bin/ITF/PD0303F.EXE', ['LNKTRANSPORTE' => $token, 'SidPed' => $pedidos[$i]['sid_ped']]), true);
        }
    }

    usort($pedidos, fn($x, $y) => [$y['data'], $y['pedido_interno']] <=> [$x['data'], $x['pedido_interno']]);
    return ['ok' => true, 'erro' => null, 'pedidos' => $pedidos];
}

/**
 * Tabela "Estados com ST" (percentual de ST por UF) usada na análise financeira.
 * Guardada em `configuracoes` (chave `st_estados`, JSON) e editável pela tela
 * Financeiro > Análise Financeira. Cada item: UF => [nome, com_academia, sem_academia].
 * O percentual só se aplica "quando o DI ou Loja reclamam"; caso contrário fica sem ST.
 */
function stEstadosPadrao(): array {
    $base = [
        'AC' => ['Acre', 0, 0],                'AL' => ['Alagoas', 13, 13],
        'AP' => ['Amapá', 5, 13],              'AM' => ['Amazonas', 0, 0],
        'BA' => ['Bahia', 0, 0],               'CE' => ['Ceará', 0, 0],
        'ES' => ['Espírito Santo', 0, 0],      'GO' => ['Goiás', 0, 0],
        'MA' => ['Maranhão', 0, 0],            'MT' => ['Mato Grosso', 5, 13],
        'MS' => ['Mato Grosso do Sul', 0, 0],  'MG' => ['Minas Gerais', 8, 13],
        'PA' => ['Pará', 0, 0],                'PB' => ['Paraíba', 0, 0],
        'PR' => ['Paraná', 5, 13],             'PE' => ['Pernambuco', 0, 0],
        'PI' => ['Piauí', 0, 0],               'RJ' => ['Rio de Janeiro', 8, 13],
        'RN' => ['Rio Grande do Norte', 0, 0], 'RS' => ['Rio Grande do Sul', 8, 13],
        'RO' => ['Rondônia', 0, 0],            'RR' => ['Roraima', 0, 0],
        'SC' => ['Santa Catarina', 0, 0],      'SP' => ['São Paulo', 5, 13],
        'SE' => ['Sergipe', 0, 0],             'TO' => ['Tocantins', 0, 0],
        'DF' => ['Distrito Federal', 0, 0],
    ];
    $out = [];
    foreach ($base as $uf => $r) {
        $out[$uf] = ['nome' => $r[0], 'com_academia' => (float)$r[1], 'sem_academia' => (float)$r[2]];
    }
    return $out;
}

function stEstadosTabela(): array {
    $out  = stEstadosPadrao();
    $json = getConfig('st_estados');
    if ($json) {
        $d = json_decode($json, true);
        if (is_array($d)) {
            foreach ($out as $uf => &$def) {
                // formato compacto salvo: {"UF":[com,sem]}; aceita também {"UF":{"com_academia":..}}
                if (isset($d[$uf])) {
                    $v = $d[$uf];
                    if (array_key_exists(0, (array)$v)) {
                        $def['com_academia'] = (float)$v[0];
                        $def['sem_academia'] = (float)$v[1];
                    } else {
                        if (isset($v['com_academia'])) $def['com_academia'] = (float)$v['com_academia'];
                        if (isset($v['sem_academia'])) $def['sem_academia'] = (float)$v['sem_academia'];
                    }
                }
            }
            unset($def);
        }
    }
    return $out;
}

function stEstadosSalvar(array $tabela): void {
    $pad = stEstadosPadrao();
    $delta = [];
    foreach ($pad as $uf => $def) {
        $c = isset($tabela[$uf]['com_academia']) ? max(0.0, (float)str_replace(',', '.', $tabela[$uf]['com_academia'])) : $def['com_academia'];
        $s = isset($tabela[$uf]['sem_academia']) ? max(0.0, (float)str_replace(',', '.', $tabela[$uf]['sem_academia'])) : $def['sem_academia'];
        // guarda só o que difere do padrão (mantém o JSON pequeno)
        if (abs($c - $def['com_academia']) > 0.0001 || abs($s - $def['sem_academia']) > 0.0001) {
            $delta[$uf] = [$c + 0, $s + 0];
        }
    }
    setConfig('st_estados', $delta ? json_encode($delta) : '');
}

/**
 * Popula campanhas_am/campanhas_am_produtos/campanhas_am_faixas/campanhas_am_bonificacao/
 * campanhas_am_fora a partir de campanhas-am-dados.php — só roda quando campanhas_am está
 * vazia (chamado de db(), logo depois de criar as tabelas). Depois disso a edição é feita
 * pela tela (botão "Campanhas" em admin/financeiro/analise-financeira.php).
 */
function campanhasAmSeedInicial(PDO $pdo): void {
    $arq = __DIR__ . '/campanhas-am-dados.php';
    if (!is_file($arq)) return;
    $dados = require $arq;
    if (!is_array($dados) || empty($dados['campanhas'])) return;

    $insCamp  = $pdo->prepare('INSERT INTO campanhas_am (nome,tipo,criterio,canal,unidade,sigla_obs,exige_todos_produtos,observacoes,ativo,ordem) VALUES (?,?,?,?,?,?,?,?,1,?)');
    $insFaixa = $pdo->prepare('INSERT INTO campanhas_am_faixas (campanha_id,minimo,maximo,percentual) VALUES (?,?,?,?)');
    $insProd  = $pdo->prepare('INSERT INTO campanhas_am_produtos (campanha_id,codigo_produto,produto_nome) VALUES (?,?,?)');
    $insBonif = $pdo->prepare('INSERT INTO campanhas_am_bonificacao (campanha_id,qtd_base,produto_bonus_codigo,produto_bonus_nome,qtd_bonus) VALUES (?,?,?,?,?)');

    foreach ($dados['campanhas'] as $ordem => $c) {
        $insCamp->execute([$c['nome'], $c['tipo'], $c['criterio'], $c['canal'] ?? 'todos', $c['unidade'] ?? null, $c['sigla_obs'] ?? null, (int)($c['exige_todos_produtos'] ?? 0), $c['observacoes'] ?? null, $ordem]);
        $campId = (int)$pdo->lastInsertId();
        foreach ($c['faixas'] ?? [] as $f) $insFaixa->execute([$campId, $f[0], $f[1], $f[2]]);
        foreach ($c['produtos'] ?? [] as $p) $insProd->execute([$campId, $p[0], $p[1]]);
        foreach ($c['bonificacao'] ?? [] as $b) $insBonif->execute([$campId, $b['qtd_base'], $b['produto_bonus_codigo'], $b['produto_bonus_nome'], $b['qtd_bonus']]);
    }

    $insFora = $pdo->prepare('INSERT IGNORE INTO campanhas_am_fora (codigo_produto,produto_nome) VALUES (?,?)');
    foreach ($dados['fora_campanha'] ?? [] as $p) $insFora->execute([$p[0], $p[1]]);
}

/** Lista todas as campanhas_am com faixas/produtos/bonificação aninhados (para a tela editável e para campanhasAmAvaliarPedido()). */
function campanhasAmListar(): array {
    $rows = db()->query('SELECT * FROM campanhas_am ORDER BY ordem, id')->fetchAll();
    $ids = array_column($rows, 'id');
    $faixasPor = []; $produtosPor = []; $bonifPor = [];
    if ($ids) {
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $fq = db()->prepare("SELECT * FROM campanhas_am_faixas WHERE campanha_id IN ($ph) ORDER BY minimo");
        $fq->execute($ids);
        foreach ($fq->fetchAll() as $f) $faixasPor[$f['campanha_id']][] = $f;

        $pq = db()->prepare("SELECT * FROM campanhas_am_produtos WHERE campanha_id IN ($ph) ORDER BY id");
        $pq->execute($ids);
        foreach ($pq->fetchAll() as $p) $produtosPor[$p['campanha_id']][] = $p;

        $bq = db()->prepare("SELECT * FROM campanhas_am_bonificacao WHERE campanha_id IN ($ph) ORDER BY id");
        $bq->execute($ids);
        foreach ($bq->fetchAll() as $b) $bonifPor[$b['campanha_id']][] = $b;
    }
    foreach ($rows as &$r) {
        $r['faixas']      = $faixasPor[$r['id']] ?? [];
        $r['produtos']    = $produtosPor[$r['id']] ?? [];
        $r['bonificacao'] = $bonifPor[$r['id']] ?? [];
    }
    unset($r);
    return $rows;
}

/** Lista os produtos cadastrados como "fora de campanha" (campanhas_am_fora). */
function campanhasAmForaLista(): array {
    return db()->query('SELECT * FROM campanhas_am_fora ORDER BY produto_nome')->fetchAll();
}

/**
 * Monta o texto do campo "Obs" do pedido no A&M a partir das campanhas atingidas, no formato
 * "BF-Desc 13% color, Desc 10% Desco": o prefixo "BF" seguido de uma entrada por campanha que
 * concedeu desconto, usando a "Sigla no Obs" cadastrada na campanha (campanhas_am.sigla_obs).
 * Campanha sem sigla, ou que não atingiu faixa nenhuma (0%), fica de fora.
 *
 * @param array  $campanhasAtingidas saída de campanhasAmAvaliarPedido()['campanhas_atingidas']
 * @param string $prefixo            prefixo do Obs (padrão "BF")
 * @return string texto pronto para o Obs; só o prefixo quando nenhuma campanha rendeu desconto.
 */
function campanhasAmTextoObs(array $campanhasAtingidas, string $prefixo = 'BF'): string {
    $siglas = [];
    foreach (campanhasAmListar() as $c) $siglas[(int)$c['id']] = trim((string)($c['sigla_obs'] ?? ''));

    $partes = [];
    foreach ($campanhasAtingidas as $ca) {
        $pct = (float)($ca['percentual_esperado'] ?? 0);
        if ($pct <= 0.005) continue;                                  // campanha sem faixa atingida
        $sigla = $siglas[(int)($ca['campanha_id'] ?? 0)] ?? '';
        if ($sigla === '') continue;                                  // campanha sem sigla cadastrada
        $partes[] = 'Desc ' . rtrim(rtrim(number_format($pct, 2, ',', ''), '0'), ',') . '% ' . $sigla;
    }
    return $partes ? $prefixo . '-' . implode(', ', $partes) : $prefixo;
}

/** Acha, entre as faixas de uma campanha ([id,minimo,maximo,percentual]), a de maior "minimo" que $valor ainda atinge (null = nenhuma faixa atingida). */
function campanhasAmFaixaPara(array $faixas, float $valor): ?array {
    $ordenadas = $faixas;
    usort($ordenadas, fn($a, $b) => (float)$a['minimo'] <=> (float)$b['minimo']);
    $achou = null;
    foreach ($ordenadas as $f) {
        if ($valor + 0.0001 >= (float)$f['minimo']) $achou = $f; else break;
    }
    return $achou;
}

/**
 * Check 5 (Campanhas): confere os itens de UM pedido do A&M contra as campanhas "Beauty"
 * cadastradas em campanhas_am. Regra combinada com o usuário:
 *  - Campanhas tipo "desconto" têm faixas por quantidade OU valor agregado dos produtos da
 *    sua lista presentes no pedido; a faixa atingida define o %Diretoria "esperado" — só o
 *    campo %Diretoria do item é comparado (não %Negociação).
 *  - Item que não pertence a nenhuma campanha e tem %Diretoria > 0, ou que pertence a uma
 *    campanha mas tem %Diretoria acima do esperado pela faixa atingida, é sinalizado como
 *    "fora de campanha".
 *  - Campanhas tipo "bonificacao" (ex.: Camp 6): a cada N unidades do produto gatilho no
 *    MESMO pedido, confere se a quantidade correspondente do produto de bonificação também
 *    está presente no pedido.
 *
 * @param array  $itens itens do pedido (PD0303): [['codigo','nome','qtd','pct_diretoria','valor_total',...], ...]
 * @param string $canal canal do cliente ('distribuidor'|'varejo'); só entram as campanhas desse
 *                      canal e as marcadas como 'todos'.
 * @return array ['campanhas_atingidas'=>[...], 'itens_fora_campanha'=>[...], 'tem_item_fora_campanha'=>bool,
 *                'bonificacoes'=>[...], 'check_campanha'=>bool]
 */
function campanhasAmAvaliarPedido(array $itens, string $canal = 'todos'): array {
    static $todas = null, $porCanal = [];
    if ($todas === null) $todas = campanhasAmListar();

    // Campanhas válidas para o canal do pedido (as de canal "todos" valem sempre) + mapa
    // codigo_produto => campanha_id desse canal — cacheados por canal, já que o mesmo produto
    // pode estar em campanhas diferentes de Distribuidor e Varejo.
    if (!isset($porCanal[$canal])) {
        $campanhas = array_values(array_filter($todas, function ($c) use ($canal) {
            $cc = $c['canal'] ?? 'todos';
            return $cc === 'todos' || $cc === $canal;
        }));
        $mapa = [];
        foreach ($campanhas as $c) {
            if (empty($c['ativo'])) continue;
            foreach ($c['produtos'] as $p) $mapa[$p['codigo_produto']] = $c['id'];
        }
        $porCanal[$canal] = ['campanhas' => $campanhas, 'mapa' => $mapa];
    }
    $campanhas    = $porCanal[$canal]['campanhas'];
    $mapaCampanha = $porCanal[$canal]['mapa'];

    $porId = [];
    foreach ($campanhas as $c) $porId[$c['id']] = $c;

    // 1) Agrega qtd/valor por campanha, a partir dos itens deste pedido.
    $agQtd = []; $agValor = []; $itensPorCampanha = [];
    foreach ($itens as $it) {
        $campId = $mapaCampanha[$it['codigo'] ?? ''] ?? null;
        if ($campId === null || $porId[$campId]['tipo'] !== 'desconto') continue;
        $agQtd[$campId]   = ($agQtd[$campId] ?? 0) + (int)($it['qtd'] ?? 0);
        $agValor[$campId] = ($agValor[$campId] ?? 0) + (float)($it['valor_total'] ?? 0);
        $itensPorCampanha[$campId][] = $it;
    }

    // 2) Para cada campanha com item presente, acha a faixa atingida e o % esperado.
    // Campanha com "exige todos os produtos" (ex.: Camp 4 Distribuidor) só concede desconto
    // quando TODOS os produtos da lista estão no pedido — a quantidade de cada um não importa.
    $percEsperado = []; $campanhasAtingidas = [];
    foreach ($itensPorCampanha as $campId => $itensC) {
        $c = $porId[$campId];
        $agregado = $c['criterio'] === 'valor' ? ($agValor[$campId] ?? 0) : ($agQtd[$campId] ?? 0);

        // Falta produto -> não concede. Quantidades diferentes entre os produtos -> concede
        // assim mesmo, só marca o alerta (quem confere decide se aceita).
        $faltantes = []; $qtdPorProduto = []; $qtdsDiferentes = false;
        if (!empty($c['exige_todos_produtos'])) {
            foreach ($itensC as $ic) {
                $q = (int)($ic['qtd'] ?? 0);
                if ($q > 0) $qtdPorProduto[$ic['codigo']] = ($qtdPorProduto[$ic['codigo']] ?? 0) + $q;
            }
            foreach ($c['produtos'] as $p) {
                if (empty($qtdPorProduto[$p['codigo_produto']])) {
                    $faltantes[] = $p['produto_nome'] ? $p['codigo_produto'] . ' - ' . $p['produto_nome'] : $p['codigo_produto'];
                }
            }
            if (!$faltantes) $qtdsDiferentes = (count(array_unique($qtdPorProduto)) > 1);
        }

        $faixa = $faltantes ? null : campanhasAmFaixaPara($c['faixas'], $agregado);
        $percEsperado[$campId] = $faixa ? (float)$faixa['percentual'] : 0.0;
        $campanhasAtingidas[] = [
            'campanha_id' => $campId, 'nome' => $c['nome'], 'unidade' => $c['unidade'], 'criterio' => $c['criterio'],
            'agregado' => $agregado, 'percentual_esperado' => $percEsperado[$campId], 'faixa' => $faixa, 'itens' => $itensC,
            'pct_por_codigo' => array_fill_keys(array_map(fn($ic) => (string)$ic['codigo'], $itensC), $percEsperado[$campId]),
            'exige_todos_produtos'  => !empty($c['exige_todos_produtos']),
            'produtos_faltantes'    => $faltantes,
            'qtd_por_produto'       => $qtdPorProduto,
            'quantidades_diferentes'=> $qtdsDiferentes,
        ];
    }

    // 3) Sinaliza itens com %Diretoria acima do esperado (sem campanha = esperado 0).
    $itensForaCampanha = [];
    foreach ($itens as $it) {
        $diretoria = (float)($it['pct_diretoria'] ?? 0);
        if ($diretoria <= 0.005) continue;
        $campId = $mapaCampanha[$it['codigo'] ?? ''] ?? null;
        if ($campId === null) {
            $itensForaCampanha[] = $it + ['motivo' => 'sem_campanha', 'percentual_esperado' => 0.0, 'campanha_nome' => null];
            continue;
        }
        $c = $porId[$campId];
        if ($c['tipo'] !== 'desconto') continue;
        $pctEsp = $percEsperado[$campId] ?? 0.0;
        if ($diretoria > $pctEsp + 0.01) {
            $itensForaCampanha[] = $it + ['motivo' => 'acima_da_faixa', 'percentual_esperado' => $pctEsp, 'campanha_nome' => $c['nome']];
        }
    }

    // 4) Bonificação (ex.: Camp 6): a cada N un. do produto gatilho, confere a qtd do produto de bonificação no mesmo pedido.
    $qtdPorCodigo = [];
    foreach ($itens as $it) $qtdPorCodigo[$it['codigo'] ?? ''] = ($qtdPorCodigo[$it['codigo'] ?? ''] ?? 0) + (int)($it['qtd'] ?? 0);
    $bonificacoes = [];
    foreach ($campanhas as $c) {
        if ($c['tipo'] !== 'bonificacao' || empty($c['ativo'])) continue;
        $qtdTrigger = 0;
        foreach ($c['produtos'] as $p) $qtdTrigger += $qtdPorCodigo[$p['codigo_produto']] ?? 0;
        if ($qtdTrigger <= 0) continue;
        foreach ($c['bonificacao'] as $b) {
            $base = max(1, (int)$b['qtd_base']);
            $mult = intdiv($qtdTrigger, $base);
            if ($mult <= 0) continue;
            $esperado   = $mult * (int)$b['qtd_bonus'];
            $encontrado = $qtdPorCodigo[$b['produto_bonus_codigo']] ?? 0;
            $bonificacoes[] = [
                'campanha_id' => $c['id'], 'nome' => $c['nome'], 'qtd_trigger' => $qtdTrigger, 'mult' => $mult,
                'produto_bonus_codigo' => $b['produto_bonus_codigo'], 'produto_bonus_nome' => $b['produto_bonus_nome'],
                'qtd_bonus_esperada' => $esperado, 'qtd_bonus_encontrada' => $encontrado, 'ok' => $encontrado >= $esperado,
            ];
        }
    }
    $bonifOk = true;
    foreach ($bonificacoes as $b) if (!$b['ok']) $bonifOk = false;

    return [
        'campanhas_atingidas'    => $campanhasAtingidas,
        'itens_fora_campanha'    => $itensForaCampanha,
        'tem_item_fora_campanha' => (bool)$itensForaCampanha,
        'bonificacoes'           => $bonificacoes,
        'check_campanha'         => !$itensForaCampanha && $bonifOk,
    ];
}

/**
 * Check 4 (Campanhas) da Análise Financeira: confere os itens de UM pedido do A&M contra as
 * campanhas ATIVAS do módulo Comercial > Campanhas (tabelas campanhas / campanha_condicoes /
 * campanha_faixas / campanha_desconto_alvo / campanha_bonificacao) — o mesmo motor usado nos
 * pedidos do SisPed (ctxCampanha() + campanhaFaixaAtingida()/avaliarCampanhaTrigger()).
 *  - Produto do A&M -> produtos.codigo_produto (linha/grupo/subgrupo do SisPed). O critério
 *    "valor" das condições usa o "Valor Total" do item no A&M (já com os descontos).
 *  - % esperado do item = maior desconto das campanhas de desconto acionadas cujo alvo bate no
 *    item (faixas: o % da maior faixa atingida). Só o %Diretoria do item é comparado.
 *  - Item com %Diretoria > esperado (+0,01) é sinalizado: 'sem_campanha' (nenhuma campanha
 *    acionada cobre o item), 'acima_da_faixa' ou 'nao_cadastrado' (código fora do SisPed).
 *  - Bonificação FIXA acionada: confere no MESMO pedido a qtd dos produtos de brinde
 *    (campanha_bonificacao × multiplicador); esses itens de brinde não passam pela regra do
 *    %Diretoria. Bonificação selecionável não é conferida (o brinde é escolhido no pedido).
 *
 * @param array       $itens   itens do PD0303: ['codigo','nome','pct_diretoria','qtd',...]
 * @param string|null $dataRef data (Y-m-d) para a vigência das campanhas (ex.: data do pedido); null = hoje
 * @param array       $incluirInativas códigos de campanhas desativadas que também entram (ver campanhasAgrupadas())
 * @return array mesmo formato de campanhasAmAvaliarPedido()
 */
function campanhasComercialAvaliarPedido(array $itens, int $canalVendaId, int $clienteId = 0, ?string $dataRef = null, array $incluirInativas = []): array {
    static $prodPorCodigo = null;
    if ($prodPorCodigo === null) {
        $prodPorCodigo = [];
        $sql = "SELECT p.id, p.codigo_produto, p.descricao_pt, p.linha, p.grupo, p.subgrupo,
                       COALESCE(t.preco_padrao, p.vendas_varejo, 0) AS preco
                FROM produtos p LEFT JOIN tabela_precos t ON t.produto_id = p.id AND t.status = 'ativo'
                ORDER BY (p.status = 'ativo') DESC, p.id";
        foreach (db()->query($sql)->fetchAll() as $p) {
            $cod = trim((string)$p['codigo_produto']);
            if ($cod !== '' && !isset($prodPorCodigo[$cod])) $prodPorCodigo[$cod] = $p;
        }
    }

    // Itens do pedido no formato do motor de campanhas (só os que existem no SisPed).
    // Critério "valor": usa o "Valor Total" do item no próprio pedido do A&M (como no modelo
    // antigo campanhas_am) — preço unitário = Valor Total ÷ Qtd; sem esse dado, tabela do SisPed.
    $itensVenda = []; $itensMap = [];
    foreach ($itens as $k => $it) {
        $p = $prodPorCodigo[trim((string)($it['codigo'] ?? ''))] ?? null;
        if (!$p) continue;
        $q = (int)($it['qtd'] ?? 0);
        $vAem = $it['valor_total'] ?? $it['valorTotal'] ?? null;
        $itensMap[$k] = [
            'produto_id' => (int)$p['id'], 'qtd' => $q,
            'linha' => $p['linha'], 'grupo' => $p['grupo'], 'subgrupo' => $p['subgrupo'],
            'preco' => ($vAem !== null && $q > 0) ? (float)$vAem / $q : (float)$p['preco'],
        ];
        $itensVenda[] = $itensMap[$k];
    }
    $ctx = ctxCampanha($itensVenda, $canalVendaId, $clienteId);

    $agrupadas = campanhasAgrupadas($dataRef, $incluirInativas);   // vigência na data do pedido quando informada
    $prodNome = [];
    foreach ($prodPorCodigo as $p) $prodNome[(int)$p['id']] = $p['descricao_pt'] ?: $p['codigo_produto'];

    // Detalhe por condição de uma campanha (num nível/faixa): o que o pedido comprou x o mínimo
    // exigido, e quais itens do pedido entram em cada condição. Para exibir na tela.
    $detalharCondicoes = function (array $rowsNv, array $condsNv) use ($ctx, $itens, $itensMap, $prodNome): array {
        $out = []; $filtros = []; $qtds = [];
        foreach ($condsNv as $c) {
            $f = condFiltro($c);
            if (!filtroValido($f)) continue;
            $filtros[] = $f;
            $ehValor = ($c['criterio_modo'] ?? 'quantidade') === 'valor';
            $min = $ehValor ? (float)($c['valor_min'] ?? 0) : (float)($c['quantidade'] ?? 0);
            $totQ = 0; $totV = 0.0; $its = [];
            foreach ($itensMap as $k => $iv) {
                if (!itemMatchFiltro(['id' => $iv['produto_id']] + $iv, $f)) continue;
                $totQ += $iv['qtd']; $totV += $iv['qtd'] * $iv['preco'];
                $its[] = ['codigo' => $itens[$k]['codigo'] ?? '', 'nome' => $itens[$k]['nome'] ?? '', 'qtd' => $iv['qtd']];
            }
            $atingido = $ehValor ? $totV : $totQ;
            $qtds[] = $totQ;
            $out[] = ['rotulo' => rotuloFiltro($f, $prodNome), 'criterio' => $ehValor ? 'valor' : 'quantidade',
                      'atingido' => $atingido, 'minimo' => $min, 'ok' => $min <= 0 || $atingido + 0.0001 >= $min, 'itens' => $its];
        }
        if ($tot = campanhaTotalCond($rowsNv)) {
            $sm = campanhaSomaFiltros($ctx['itens'], $filtros, $tot['modo']);
            $out[] = ['rotulo' => 'Total da campanha', 'criterio' => $tot['modo'], 'atingido' => $sm, 'minimo' => $tot['min'],
                      'ok' => $sm + 0.0001 >= $tot['min'], 'itens' => []];
        }
        if ((int)($rowsNv[0]['cond_mesma_qtd'] ?? 0) && count($qtds) >= 2) {
            $out[] = ['rotulo' => 'Quantidades iguais entre as condições', 'criterio' => 'quantidade',
                      'atingido' => 0, 'atingido_txt' => implode(' · ', $qtds) . ' un.', 'minimo' => 0,
                      'ok' => campanhaQtdsIguais($rowsNv, $qtds), 'itens' => []];
        }
        return $out;
    };

    // 1) Campanhas de desconto acionadas -> lista de [pct, alvos] por campanha. As não acionadas
    //    em que o pedido tem algum produto vão para $campanhasNaoAtingidas (com o que faltou).
    $descontos = []; $campanhasAtingidas = []; $campanhasNaoAtingidas = [];
    foreach ($agrupadas as $code => $g) {
        $rows = $g['rows'];
        if (($rows[0]['tipo'] ?? 'desconto') !== 'desconto') continue;
        $nivel = campanhaFaixaAtingida((string)$code, $rows, $g['conds'], $ctx);
        if (!$nivel) {
            if (!$g['conds'] || !campanhaValeParaCliente($rows[0], $canalVendaId, $clienteId)) continue;
            $cond = $detalharCondicoes($rows, $g['conds']);
            if (!array_filter($cond, fn($c) => $c['itens'])) continue;    // pedido sem nenhum produto da campanha
            $campanhasNaoAtingidas[] = [
                'nome' => (string)$code, 'operador' => campanhaOperador($rows),
                'percentual' => (float)($rows[0]['desconto'] ?? 0), 'condicoes' => $cond,
            ];
            continue;
        }
        $ehFaixas = ($rows[0]['desconto_modo'] ?? 'fixo') === 'faixas';
        $alvos = $g['conds'] ? alvosDescontoCampanha((string)$code, $nivel['trigger']['gruposAlvo']) : $nivel['trigger']['gruposAlvo'];
        $porAlvo = [];
        foreach ($alvos as $ga) {
            $pct = !$ehFaixas && isset($ga['desconto']) && $ga['desconto'] !== null ? (float)$ga['desconto'] : (float)$nivel['pct'];
            $porAlvo[] = ['pct' => $pct, 'alvo' => $ga];
        }
        $descontos[$code] = $porAlvo;

        $itensC = []; $pctCod = []; $agQ = 0; $agV = 0.0;
        foreach ($itensMap as $k => $iv) {
            $pIt = null;   // maior % entre os alvos desta campanha que cobrem o item
            foreach ($porAlvo as $pa) {
                if (itemBateGruposAlvo(['id' => $iv['produto_id']] + $iv, [$pa['alvo']])) $pIt = max($pIt ?? 0.0, $pa['pct']);
            }
            if ($pIt === null) continue;
            $itensC[] = $itens[$k]; $agQ += $iv['qtd']; $agV += $iv['qtd'] * $iv['preco'];
            $cod = trim((string)($itens[$k]['codigo'] ?? ''));
            $pctCod[$cod] = max($pctCod[$cod] ?? 0.0, $pIt);
        }
        $total = campanhaTotalCond($nivel['rows']);
        $criterio = $total['modo'] ?? (($g['conds'][0]['criterio_modo'] ?? 'quantidade') === 'valor' ? 'valor' : 'quantidade');
        $pcts = array_column($porAlvo, 'pct');
        $campanhasAtingidas[] = [
            'campanha_id' => (string)$code, 'nome' => (string)$code,
            'unidade' => $criterio === 'valor' ? '' : 'un.', 'criterio' => $criterio,
            'agregado' => $criterio === 'valor' ? $agV : $agQ,
            'percentual_esperado' => $pcts ? max($pcts) : (float)$nivel['pct'],
            'faixa' => $ehFaixas ? (int)$nivel['faixa'] : null, 'itens' => $itensC, 'pct_por_codigo' => $pctCod,
            'operador' => campanhaOperador($rows), 'condicoes' => $detalharCondicoes($nivel['rows'], $nivel['conds']),
            'obs_am' => trim((string)($rows[0]['obs_am'] ?? '')),
        ];
    }

    // 2) Bonificação fixa acionada: brinde esperado no mesmo pedido.
    $qtdPorPid = [];
    foreach ($itensMap as $iv) $qtdPorPid[$iv['produto_id']] = ($qtdPorPid[$iv['produto_id']] ?? 0) + $iv['qtd'];
    $bonificacoes = []; $pidsBrinde = [];
    $bp = db()->prepare('SELECT produto_id, quantidade FROM campanha_bonificacao WHERE codigo_campanha = ?');
    foreach ($agrupadas as $code => $g) {
        if (($g['rows'][0]['tipo'] ?? 'desconto') !== 'bonificacao' || ($g['rows'][0]['bonif_modo'] ?? 'fixo') !== 'fixo') continue;
        $r = avaliarCampanhaTrigger($g['rows'], $g['conds'], $ctx);
        if (!$r['acionada']) continue;
        $mult = max(1, (int)$r['mult']);
        $filtros = array_values(array_filter(array_map('condFiltro', $g['conds']), 'filtroValido'));
        $qtdTrigger = $filtros ? (int)campanhaSomaFiltros($ctx['itens'], $filtros, 'quantidade') : $mult;
        $bp->execute([$code]);
        foreach ($bp->fetchAll() as $b) {
            $pid = (int)$b['produto_id']; $esperado = (int)$b['quantidade'] * $mult;
            if (!$pid || $esperado <= 0) continue;
            $pidsBrinde[$pid] = true;
            $codBonus = '';
            foreach ($prodPorCodigo as $c => $p) if ((int)$p['id'] === $pid) { $codBonus = $c; break; }
            $encontrado = $qtdPorPid[$pid] ?? 0;
            $bonificacoes[] = [
                'campanha_id' => (string)$code, 'nome' => (string)$code, 'qtd_trigger' => $qtdTrigger, 'mult' => $mult,
                'produto_bonus_codigo' => $codBonus, 'produto_bonus_nome' => $prodNome[$pid] ?? '',
                'qtd_bonus_esperada' => $esperado, 'qtd_bonus_encontrada' => $encontrado, 'ok' => $encontrado >= $esperado,
            ];
        }
    }

    // 3) % esperado de cada item (maior desconto das campanhas acionadas que cobrem o item)
    //    x %Diretoria aplicado no A&M.
    $itensForaCampanha = []; $esperadoPorCodigo = [];
    foreach ($itens as $k => $it) {
        $codIt = trim((string)($it['codigo'] ?? ''));
        $pctEsp = 0.0; $campNome = null;
        if (isset($itensMap[$k])) {
            $iv = $itensMap[$k];
            foreach ($descontos as $code => $porAlvo) {
                foreach ($porAlvo as $pa) {
                    if ($pa['pct'] > $pctEsp && itemBateGruposAlvo(['id' => $iv['produto_id']] + $iv, [$pa['alvo']])) {
                        $pctEsp = $pa['pct']; $campNome = (string)$code;
                    }
                }
            }
            $esperadoPorCodigo[$codIt] = ['pct' => $pctEsp, 'campanha' => $campNome, 'brinde' => isset($pidsBrinde[$iv['produto_id']])];
        }
        $diretoria = (float)($it['pct_diretoria'] ?? 0);
        if ($diretoria <= 0.005) continue;
        if (!isset($itensMap[$k])) {
            $itensForaCampanha[] = $it + ['motivo' => 'nao_cadastrado', 'percentual_esperado' => 0.0, 'campanha_nome' => null];
            continue;
        }
        if (isset($pidsBrinde[$itensMap[$k]['produto_id']])) continue;
        if ($diretoria > $pctEsp + 0.01) {
            // Produto de uma campanha que o pedido não atingiu -> aponta qual (explica o "0%").
            $campNaoAting = null;
            if ($campNome === null) {
                foreach ($campanhasNaoAtingidas as $cn) {
                    foreach ($cn['condicoes'] as $cc) {
                        foreach ($cc['itens'] as $ci) if ($ci['codigo'] === $codIt) { $campNaoAting = $cn['nome']; break 3; }
                    }
                }
            }
            $itensForaCampanha[] = $it + [
                'motivo' => $campNome !== null ? 'acima_da_faixa' : ($campNaoAting !== null ? 'campanha_nao_atingida' : 'sem_campanha'),
                'campanha_nao_atingida' => $campNaoAting,
                'percentual_esperado' => $pctEsp, 'campanha_nome' => $campNome,
            ];
        }
    }

    $bonifOk = true;
    foreach ($bonificacoes as $b) if (!$b['ok']) $bonifOk = false;
    return [
        'campanhas_atingidas'    => $campanhasAtingidas,
        'itens_fora_campanha'    => $itensForaCampanha,
        'tem_item_fora_campanha' => (bool)$itensForaCampanha,
        'bonificacoes'           => $bonificacoes,
        'check_campanha'         => !$itensForaCampanha && $bonifOk,
        // codigo A&M => ['pct' => % esperado, 'campanha' => nome|null, 'brinde' => bool] (só itens no SisPed)
        'esperado_por_codigo'    => $esperadoPorCodigo,
        // campanhas de desconto não atingidas em que o pedido tem algum produto (com o detalhe por condição)
        'campanhas_nao_atingidas' => $campanhasNaoAtingidas,
    ];
}

/**
 * Texto do campo "Obs" do pedido no A&M a partir das campanhas do Comercial atingidas: junta a
 * "Observação para o A&M" (campanhas.obs_am) de cada campanha com desconto, separadas por ", ";
 * "{pct}" no texto vira o % atingido (ex.: "Desc {pct} color" -> "Desc 12% color").
 * null = nenhuma campanha atingida tem o campo preenchido (não mexe no Obs do A&M).
 * @param array $campanhasAtingidas saída de campanhasComercialAvaliarPedido()['campanhas_atingidas']
 */
function campanhasComercialTextoObsAM(array $campanhasAtingidas): ?string {
    $partes = [];
    foreach ($campanhasAtingidas as $ca) {
        $obs = trim((string)($ca['obs_am'] ?? ''));
        $pct = (float)($ca['percentual_esperado'] ?? 0);
        if ($obs === '' || $pct <= 0.005) continue;
        $partes[] = str_replace('{pct}', rtrim(rtrim(number_format($pct, 2, ',', ''), '0'), ',') . '%', $obs);
    }
    return $partes ? implode(', ', array_unique($partes)) : null;
}

/**
 * Importa Pedido: mantém só as campanhas atingidas que o usuário marcou no modal.
 * @param array      $campanhasAtingidas saída de campanhas(Am|Comercial)AvaliarPedido()['campanhas_atingidas']
 * @param array|null $ids                campanha_id marcados (null = todas)
 */
function campanhasFiltrarSelecionadas(array $campanhasAtingidas, ?array $ids): array {
    if ($ids === null) return $campanhasAtingidas;
    $ids = array_map('strval', $ids);
    return array_values(array_filter($campanhasAtingidas, fn($ca) => in_array((string)$ca['campanha_id'], $ids, true)));
}

/** % Diretoria por código A&M = maior % entre as campanhas atingidas que cobrem o item (item fora delas não aparece). */
function campanhasPctPorCodigo(array $campanhasAtingidas): array {
    $out = [];
    foreach ($campanhasAtingidas as $ca) {
        foreach ($ca['pct_por_codigo'] ?? [] as $cod => $pct) $out[$cod] = max($out[$cod] ?? 0.0, (float)$pct);
    }
    return $out;
}

/** Canal de venda (canal_venda.id) de um pedido do A&M: "Pedido Accademia" SIM = Distribuidor, NAO = Varejo; sem o dado, $fallback. */
function canalVendaIdAEM(?string $pedidoAccademia, int $fallback = 0): int {
    if ($pedidoAccademia !== 'SIM' && $pedidoAccademia !== 'NAO') return $fallback;
    $st = db()->prepare('SELECT id FROM canal_venda WHERE canal = ? LIMIT 1');
    $st->execute([$pedidoAccademia === 'SIM' ? 'Distribuidor' : 'Varejo']);
    return (int)($st->fetchColumn() ?: $fallback);
}

/**
 * Análise financeira (sob demanda, sem gravar nada) dos pedidos aguardando
 * liberação no sistema Itallian Hairtech (A&M). Reproduz o roteiro manual:
 *
 *   Vendas > Aprovação > "Pedidos Aguardando liberação" > Buscar Pedidos
 *     -> lê o bloco "Pedidos" (colunas Numero, Tipo, Data, Codigo, Cliente,
 *        Valor, Credito Utilizado, Saldo A Pagar, Simulador Network,
 *        Simulador Accademia, %Dscto Avista, Simulador Descto).
 *
 *   Para cada "Codigo" do grid: Cheques Recebidos > "Detalhe do Conta Corrente",
 *     campo "Codigo Distribuidor" = Codigo sem o 1o e o ultimo digito (o ultimo
 *     digito e a filial; a conta corrente/limite e no nivel do distribuidor).
 *     -> le "Limite de Credito" e a tabela de Atrasos (linhas 01-Network,
 *        04-Accademia e Total).
 *
 *   Para cada pedido (link "Numero" -> PD0303): lê o cabeçalho (Cidade/UF) e o
 *     grid de itens (%Descto, %Descto ST, %Negociação, %Diretoria, Qtd).
 *
 * Conferências (avaliação individual por cliente/Codigo):
 *   1) Atrasos no Conta Corrente -> linha Total da coluna "Atrasos" == 0.
 *   2) Limite de Crédito         -> [soma (Simulador Network + Simulador Descto) das
 *                                   linhas Tipo "V" que NÃO são À Vista]
 *                                   + ["Total Geral" do cliente — painel Pedidos + Cheques +
 *                                   Acordos + Cursos que a própria tela "Pedidos Aguardando
 *                                   liberação" (PD0506->PD050P) mostra quando filtrada pelo
 *                                   Codigo Distribuidor]
 *                                   deve caber em "Limite de Credito". Pedido com Forma
 *                                   "00 - ... A Vista" não consome limite (passa direto).
 *   3) ST por Estado             -> % Descto ST aplicado no pedido (maior entre os
 *                                   itens) NÃO pode ser maior que o da tabela
 *                                   stEstadosTabela() para a UF do pedido. Coluna
 *                                   "com Academia" quando o Cadastro de Distribuidores
 *                                   (CL200) marca PedidoAccademia = SIM para o Codigo;
 *                                   senão "sem Academia". null = UF fora da tabela.
 *   4) Campanhas                 -> todos os pedidos são avaliados contra as campanhas ativas do
 *                                   Comercial > Campanhas (campanhasComercialAvaliarPedido()): o
 *                                   %Diretoria de cada item não pode passar do % da campanha de
 *                                   desconto acionada que cobre o item (sem campanha = esperado 0;
 *                                   faixas = % da maior faixa atingida); bonificação fixa acionada
 *                                   confere a qtd do brinde no mesmo pedido. Canal: "Pedido
 *                                   Accademia" SIM = Distribuidor, NAO = Varejo.
 * Um pedido fica "conforme" (marcado por padrão) quando passa nos 4 requisitos.
 *
 * @param string|null $dataInicio dd/mm/aaaa (padrao: 01/01 do ano corrente)
 * @param string|null $dataFim    dd/mm/aaaa (padrao: 31/12 do ano corrente)
 * @return array ['ok'=>bool,'erro'=>?string,'gerado_em'=>string,'periodo'=>[ini,fim],
 *                'linhas'=>[...grid...],'analises'=>[codigo=>[...dados+checks...]]]
 */
function analiseFinanceiraAEM(?string $dataInicio = null, ?string $dataFim = null, int $concorrencia = 1): array {
    if (!function_exists('curl_init')) {
        return ['ok' => false, 'erro' => 'Extensão cURL indisponível no servidor.'];
    }

    $ano        = (int)date('Y');
    $dataInicio = $dataInicio ?: ('01/01/' . $ano);
    $dataFim    = $dataFim    ?: ('31/12/' . $ano);
    $datPix     = date('01/m/Y', strtotime('first day of next month'));

    $chamar = function (string $path, ?array $postFields) {
        $ch = curl_init(aemBaseUrl() . $path);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 45,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_USERAGENT      => 'Mozilla/5.0',
        ];
        if ($postFields !== null) {
            $opts[CURLOPT_POST]       = true;
            $opts[CURLOPT_POSTFIELDS] = http_build_query($postFields);
        }
        curl_setopt_array($ch, $opts);
        $resp = curl_exec($ch);
        curl_close($ch);
        return $resp === false ? '' : $resp;
    };
    $txt = function ($h) {
        return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags((string)$h), ENT_QUOTES, 'UTF-8')));
    };
    $num = function ($s) {
        $s = preg_replace('/[^\d.,-]/', '', (string)$s);
        return $s === '' ? 0.0 : (float)str_replace(['.', ','], ['', '.'], $s);
    };

    // 1) Login — a sessão do A&M trafega via o parâmetro LNKTRANSPORTE.
    $loginHtml = $chamar('/cgi-bin/ITF/ITF.EXE', [
        'SubMenu'           => 'FROTA',
        'TxtLgloginUsuario' => AEM_LOGIN,
        'PwdLgloginSenha'   => AEM_SENHA,
    ]);
    if (!preg_match('/LNKTRANSPORTE=([0-9A-Za-z]+)/', $loginHtml, $m)) {
        return ['ok' => false, 'erro' => 'Não foi possível autenticar no sistema A&M.'];
    }
    $token = $m[1];

    // 2) Grid "Pedidos Aguardando liberação" (Vendas > Aprovação, PD0506 -> PD050P).
    $chamar('/cgi-bin/ITF/LOGIN.EXE',  ['LNKTRANSPORTE' => $token, 'TxtTransac' => '0277']);
    $chamar('/cgi-bin/ITF/PD0506.EXE', ['LNKTRANSPORTE' => $token, 'HidMenu' => 'VDMENU.EXE', 'SubMenu' => 'FROTA']);
    $gridHtml = $chamar('/cgi-bin/ITF/PD050P.EXE', [
        'LNKTRANSPORTE' => $token,
        'TxtPedido'     => '', 'TxtCodDist' => '', 'TxtDistrib' => '', 'status' => '',
        'TxtDataInicio' => $dataInicio, 'TxtDataFim' => $dataFim, 'TxtDatPix' => $datPix,
    ]);
    if ($gridHtml === '') return ['ok' => false, 'erro' => 'Falha ao consultar o grid de pedidos no A&M.'];
    $gridHtml = @mb_convert_encoding($gridHtml, 'UTF-8', 'ISO-8859-1') ?: $gridHtml;

    // Só o bloco "Pedidos": linhas com o link javascript:monta(pedidoInterno,codigo).
    preg_match_all('/<TBODY>(.*?)<\/TBODY>/is', $gridHtml, $tbodies);
    $rowsHtml = '';
    foreach ($tbodies[1] as $chunk) {
        if (stripos($chunk, 'javascript:monta(') !== false) $rowsHtml .= $chunk;
    }
    preg_match_all('/<TR\b[^>]*>(.*?)<\/TR>/is', $rowsHtml, $trs);

    $cols = ['numero', 'acao', 'tipo', 'data', 'codigo', 'cliente', 'valor', 'credito_utilizado',
             'saldo_a_pagar', 'sim_network', 'sim_accademia', 'pct_dscto_avista', 'sim_descto', 'atraso_col', 'forma'];
    $linhas = [];
    foreach ($trs[1] as $trHtml) {
        preg_match_all('/<TD\b[^>]*>(.*?)<\/TD>/is', $trHtml, $tds);
        if (count($tds[1]) < 13) continue;
        $row = [];
        foreach ($tds[1] as $i => $cell) {
            $row[$cols[$i] ?? ('c' . $i)] = $txt($cell);
        }
        // nome completo do cliente vem no title="" da 6a célula (a visível é truncada).
        if (preg_match('/title="([^"]*)"/i', $tds[1][5] ?? '', $mt)) {
            $row['cliente_completo'] = $txt($mt[1]);
        } else {
            $row['cliente_completo'] = $row['cliente'] ?? '';
        }
        if (preg_match("/monta\('(\d+)','(\d+)'\)/", $trHtml, $mm)) $row['pedido_interno'] = $mm[1];
        $row['tipo'] = strtoupper($row['tipo'] ?? '');
        // Checagem 4: forma de pagamento "00 - A Vista" — no grid de "Aguardando liberação" a
        // célula vem com um traço antes do "00" (ex.: "- 00 - A Vista"), por isso o [\s-]* inicial.
        $row['forma'] = $row['forma'] ?? '';
        $row['is_a_vista'] = (bool)preg_match('/^[\s-]*00\s*-/', $row['forma'])
                             && stripos($row['forma'], 'vista') !== false;
        $linhas[] = $row;
    }

    // Agrupa pelo cliente = 5 primeiros dígitos do Codigo (o 6º é a filial/CNPJ), pra juntar
    // na mesma análise os pedidos de todos os CNPJs do cliente (ex.: 135861 e 135862 -> 13586).
    // Cada linha mantém o próprio 'codigo' completo.
    $porCodigo = [];
    foreach ($linhas as $row) $porCodigo[substr((string)$row['codigo'], 0, 5)][] = $row;

    // Cadastro de Distribuidores (CL200) — coluna "PedidoAccademia" (SIM/NAO) por
    // Codigo. Página grande (>800 KB): baixa uma vez e monta o mapa first5 => SIM/NAO.
    // O último dígito do Codigo é a filial, então a chave é os 5 primeiros dígitos.
    $mapAccademia = [];
    $distribHtml = $chamar('/cgi-bin/ITF/CL200.EXE', [
        'LNKTRANSPORTE' => $token, 'HidMenu' => 'CLMENU.EXE', 'SubMenu' => 'FROTA',
    ]);
    $distribHtml = @mb_convert_encoding($distribHtml, 'UTF-8', 'ISO-8859-1') ?: $distribHtml;
    $posTab = strpos($distribHtml, 'id="tabela"');
    if ($posTab === false) $posTab = strpos($distribHtml, "id='tabela'");
    $posB = $posTab !== false ? strpos($distribHtml, '<TBODY>', $posTab) : false;
    $posE = $posB !== false ? strpos($distribHtml, '</TBODY>', $posB) : false;
    if ($posB !== false && $posE !== false) {
        preg_match_all('/<TR[^>]*>(.*?)<\/TR>/is', substr($distribHtml, $posB + 7, $posE - $posB - 7), $dRows);
        foreach ($dRows[1] as $rowHtml) {
            preg_match_all('/<TD[^>]*>(.*?)<\/TD>/is', $rowHtml, $dc);
            $cd = array_map($txt, $dc[1]);
            if (count($cd) < 18) continue;
            $key = substr($cd[1], 0, 5);
            if ($key !== '') $mapAccademia[$key] = (strtoupper($cd[17]) === 'SIM');
        }
    }

    // 3) "Detalhe do Conta Corrente" (Cheques Recebidos, CX130) por Codigo.
    $chamar('/cgi-bin/ITF/LOGIN.EXE', ['LNKTRANSPORTE' => $token, 'TxtTransac' => '0632']);
    $chamar('/cgi-bin/ITF/CX130.EXE', ['LNKTRANSPORTE' => $token, 'HidMenu' => 'CKMENU.EXE', 'SubMenu' => 'FROTA']);
    // "Consulta/Reimprime" (Vendas, PD030 -> PD0301) — usado por pedido pra ler a coluna "Obs"
    // do grid (gate do Check 5: só roda a análise de campanha quando Obs começa com "BF").
    $chamar('/cgi-bin/ITF/LOGIN.EXE', ['LNKTRANSPORTE' => $token, 'TxtTransac' => '0163']);
    $chamar('/cgi-bin/ITF/PD030.EXE', ['LNKTRANSPORTE' => $token, 'HidMenu' => 'VDMENU.EXE', 'SubMenu' => 'FROTA']);

    // Várias chamadas ao A&M em paralelo (curl_multi, até $conc conexões abertas ao mesmo tempo).
    // $reqs = [chave => [path, postFields]] → [chave => html]. Resposta vazia (falha de rede/timeout)
    // ou que não passa em $valido(chave, html) é refeita uma vez de forma sequencial.
    $chamarVarios = function (array $reqs, int $conc, ?callable $valido = null) use ($chamar) {
        $out = []; $fila = $reqs; $ativos = [];
        $mh = curl_multi_init();
        $hid = function ($ch) { return is_object($ch) ? spl_object_id($ch) : (int)$ch; };
        $add = function () use (&$fila, &$ativos, $mh, $hid) {
            $k = array_key_first($fila);
            [$path, $post] = $fila[$k];
            unset($fila[$k]);
            $ch = curl_init(aemBaseUrl() . $path);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 45,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_USERAGENT      => 'Mozilla/5.0',
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => http_build_query($post),
            ]);
            curl_multi_add_handle($mh, $ch);
            $ativos[$hid($ch)] = $k;
        };
        while ($fila && count($ativos) < max(1, $conc)) $add();
        while ($ativos) {
            curl_multi_exec($mh, $rodando);
            while ($info = curl_multi_info_read($mh)) {
                $ch = $info['handle'];
                $k  = $ativos[$hid($ch)];
                $resp = curl_multi_getcontent($ch);
                $out[$k] = ($info['result'] === CURLE_OK && $resp !== null) ? (string)$resp : '';
                curl_multi_remove_handle($mh, $ch);
                curl_close($ch);
                unset($ativos[$hid($ch)]);
                if ($fila) $add();
            }
            if ($ativos && curl_multi_select($mh, 1.0) === -1) usleep(10000);
        }
        curl_multi_close($mh);
        foreach ($reqs as $k => [$path, $post]) {
            $html = $out[$k] ?? '';
            if ($html === '' || ($valido && !$valido($k, $html))) $out[$k] = $chamar($path, $post);
        }
        return $out;
    };
    // Filas que precisam de ordem (estado da sessão A&M): $filas = [idFila => [chave => [path, post]]].
    // Uma requisição por fila de cada vez, filas em paralelo entre si. Mesma regra de refazer de $chamarVarios.
    $chamarPorSessao = function (array $filas, ?callable $valido = null) use ($chamar) {
        $out = []; $ativos = [];
        $mh = curl_multi_init();
        $hid = function ($ch) { return is_object($ch) ? spl_object_id($ch) : (int)$ch; };
        $add = function ($f) use (&$filas, &$ativos, $mh, $hid) {
            if (empty($filas[$f])) return;
            $k = array_key_first($filas[$f]);
            [$path, $post] = $filas[$f][$k];
            unset($filas[$f][$k]);
            $ch = curl_init(aemBaseUrl() . $path);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 45,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_USERAGENT      => 'Mozilla/5.0',
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => http_build_query($post),
            ]);
            curl_multi_add_handle($mh, $ch);
            $ativos[$hid($ch)] = [$f, $k, $path, $post];
        };
        $todas = [];
        foreach ($filas as $f => $reqs) { $todas += $reqs; $add($f); }
        while ($ativos) {
            curl_multi_exec($mh, $rodando);
            while ($info = curl_multi_info_read($mh)) {
                $ch = $info['handle'];
                [$f, $k] = $ativos[$hid($ch)];
                $resp = curl_multi_getcontent($ch);
                $out[$k] = ($info['result'] === CURLE_OK && $resp !== null) ? (string)$resp : '';
                curl_multi_remove_handle($mh, $ch);
                curl_close($ch);
                unset($ativos[$hid($ch)]);
                $add($f);
            }
            if ($ativos && curl_multi_select($mh, 1.0) === -1) usleep(10000);
        }
        curl_multi_close($mh);
        foreach ($todas as $k => [$path, $post]) {
            $html = $out[$k] ?? '';
            if ($html === '' || ($valido && !$valido($k, $html))) $out[$k] = $chamar($path, $post);
        }
        return $out;
    };

    // Pré-busca de tudo que depende só do Codigo/pedido — antes era sequencial dentro do loop
    // (3 chamadas por código + 2 por pedido) e com o ano inteiro passava dos 120s do nginx.
    // Total Geral (PD050P filtrado) por código, em sequência; depois, em paralelo, Conta Corrente
    // (CX130) por código e detalhe (PD0303) e "Obs" (PD0301) por pedido; por fim Instruções (VD0302),
    // que precisa do distribuidor que vem no CX130.
    $reqs = []; $reqsTg = [];
    foreach ($porCodigo as $codigo => $rows) {
        $codDist = strlen((string)$codigo) > 1 ? substr((string)$codigo, 1) : (string)$codigo;
        $reqsTg["tg|$codigo"] = ['/cgi-bin/ITF/PD050P.EXE', [
            'LNKTRANSPORTE' => $token,
            'TxtPedido' => '', 'TxtCodDist' => $codDist, 'TxtDistrib' => '', 'status' => '',
            'TxtDataInicio' => $dataInicio, 'TxtDataFim' => $dataFim, 'TxtDatPix' => $datPix,
        ]];
        $reqs["cc|$codigo"] = ['/cgi-bin/ITF/CX130.EXE', [
            'LNKTRANSPORTE' => $token,
            'SubCampo' => '', 'SubOpcao' => 'detalhe', 'SubKey' => '', 'SubKeyTitulos' => '',
            'TxtCodDist' => $codDist, 'TxtDistrib' => '', 'status' => '',
            'TxtDataInicio' => '01/01/2020', 'TxtDataFim' => $dataFim, 'ChkZerado' => 'on',
        ]];
        foreach ($rows as $i => $r) {
            $reqs["det|$codigo|$i"] = ['/cgi-bin/ITF/PD0303.EXE', [
                'LNKTRANSPORTE' => $token, 'SidPed' => $r['pedido_interno'] ?? '',
            ]];
            $numeroBusca = preg_replace('/\D/', '', $r['numero'] ?? '');
            if ($numeroBusca !== '') {
                $reqs["obs|$codigo|$i"] = ['/cgi-bin/ITF/PD0301.EXE', [
                    'LNKTRANSPORTE' => $token, 'SubOpcao' => '', 'SubForm' => '',
                    'TxtPedCliente' => $numeroBusca, 'TxtNumero' => '',
                    'TxtDiaInicio' => '01', 'TxtMesInicio' => '01', 'TxtAnoInicio' => '2000',
                    'TxtDiaFim' => date('d'), 'TxtMesFim' => date('m'), 'TxtAnoFim' => date('Y'),
                    'SelVendedor' => '', 'TxtCodDist' => '', 'TxtDistrib' => '', 'status' => '',
                    'TxtProduto' => '',
                ]];
            }
        }
    }
    // PD050P filtrado fica SEQUENCIAL dentro de uma sessão: em paralelo na mesma sessão o A&M devolveu
    // a tela sem o painel do cliente (Total Geral/Supervisor/Segmento vazios) — o filtro TxtCodDist é
    // estado da sessão. Como são ~3,5s por cliente (28 clientes ≈ 95s, estourava os 120s do nginx),
    // distribui os códigos em várias SESSÕES (logins) independentes: sequencial em cada uma, sessões
    // em paralelo entre si. Sessão extra que não autenticar só fica de fora (os códigos vão pras outras).
    $tokensTg = [$token];
    for ($s = 1; $s < min($concorrencia, 4, count($reqsTg)); $s++) {
        $lh = $chamar('/cgi-bin/ITF/ITF.EXE', ['SubMenu' => 'FROTA', 'TxtLgloginUsuario' => AEM_LOGIN, 'PwdLgloginSenha' => AEM_SENHA]);
        if (!preg_match('/LNKTRANSPORTE=([0-9A-Za-z]+)/', $lh, $ml2)) continue;
        $chamar('/cgi-bin/ITF/LOGIN.EXE',  ['LNKTRANSPORTE' => $ml2[1], 'TxtTransac' => '0277']);
        $chamar('/cgi-bin/ITF/PD0506.EXE', ['LNKTRANSPORTE' => $ml2[1], 'HidMenu' => 'VDMENU.EXE', 'SubMenu' => 'FROTA']);
        $tokensTg[] = $ml2[1];
    }
    $filas = []; $n = 0;
    foreach ($reqsTg as $k => [$path, $post]) {
        $s = $n++ % count($tokensTg);
        $post['LNKTRANSPORTE'] = $tokensTg[$s];
        $filas[$s][$k] = [$path, $post];
    }
    $pre = $chamarPorSessao($filas, function ($k, $html) { return stripos($html, 'Total Geral') !== false; });
    $pre += $chamarVarios($reqs, $concorrencia, function ($k, $html) {
        switch (strtok($k, '|')) {
            case 'cc':  return stripos($html, 'TxtDistrib') !== false;
            case 'det': return stripos($html, 'itens') !== false;
            case 'obs': return stripos($html, '<TBODY>') !== false;
        }
        return true;
    });
    $reqs = [];
    foreach ($porCodigo as $codigo => $rows) {
        $ccPre = @mb_convert_encoding($pre["cc|$codigo"], 'UTF-8', 'ISO-8859-1') ?: $pre["cc|$codigo"];
        preg_match('/id=TxtDistrib[^>]*value="([^"]*)"/i', $ccPre, $md);
        $distribuidorCc = $txt($md[1] ?? '');
        if ($distribuidorCc !== '') {
            $reqs["vd|$codigo"] = ['/cgi-bin/ITF/VD0302.EXE', ['LNKTRANSPORTE' => $token, 'SidCodigo' => $distribuidorCc]];
        }
    }
    $pre += $chamarVarios($reqs, $concorrencia);

    $stTab = stEstadosTabela();
    $canaisPorNome = [];
    foreach (db()->query('SELECT id, canal FROM canal_venda')->fetchAll() as $cv) $canaisPorNome[mb_strtolower(trim($cv['canal']))] = (int)$cv['id'];
    $analises = [];
    foreach ($porCodigo as $codigo => $rows) {
        // "Codigo Distribuidor" = Codigo sem o 1o e o ultimo digito (ex.: 141801 -> 4180); aqui
        // $codigo já é o de 5 dígitos (sem a filial), então só tira o 1o.
        $codDist = strlen((string)$codigo) > 1 ? substr((string)$codigo, 1) : (string)$codigo;

        // "Total Geral" do cliente (Pedidos + Cheques + Acordos + Cursos) — painel que a própria
        // tela "Pedidos Aguardando liberação" (PD0506->PD050P) mostra quando filtrada pelo Codigo
        // Distribuidor (mesma tela/sessão já aberta acima; só refaz o POST com TxtCodDist).
        $totGeralHtml = $pre["tg|$codigo"];
        $totGeralHtml = @mb_convert_encoding($totGeralHtml, 'UTF-8', 'ISO-8859-1') ?: $totGeralHtml;
        $totalGeral = 0.0;
        if (preg_match('/id="?total"?[^>]*>\s*Total Geral.*?<b>\s*R?\$?\s*([\d.,]+)\s*<\/b>/is', $totGeralHtml, $mtg)) {
            $totalGeral = $num($mtg[1]);
        }
        // "Supervisor" e "Segmento" do cliente — só aparecem no painel dessa mesma tela filtrada
        // (não vêm no Detalhe do Conta Corrente abaixo).
        preg_match('/Supervisor:\s*<b>(.*?)<\/b>/is', $totGeralHtml, $msup);
        preg_match('/Segmento\.?:\s*<b>(.*?)<\/b>/is', $totGeralHtml, $mseg);
        $supervisor = $txt($msup[1] ?? '');
        $segmento   = $txt($mseg[1] ?? '');

        $cc = $pre["cc|$codigo"];
        $cc = @mb_convert_encoding($cc, 'UTF-8', 'ISO-8859-1') ?: $cc;

        preg_match('/id=TxtDistrib[^>]*value="([^"]*)"/i', $cc, $md);
        preg_match('/Canal Venda:\s*<b>(.*?)<\/b>/is', $cc, $mcv);
        preg_match('/Limite de Credito:\s*<br>\s*<b>(.*?)<\/b>/is', $cc, $ml);
        $limiteTxt  = $txt($ml[1] ?? '');
        $limiteNum  = $num($limiteTxt);
        $distribuidorCc = $txt($md[1] ?? '');

        // Grid "Instrução"/"Histórico de Instruções" (Vendas > ..., VD0302) — mesmo link
        // "Consultar Instruções" da tela "Pedidos Aguardando liberação"; acessível direto na
        // sessão CX130 já aberta acima, sem handshake de LOGIN.EXE extra.
        $instrucoes = [];
        if ($distribuidorCc !== '') {
            $vdHtml = $pre["vd|$codigo"] ?? '';
            $vdHtml = @mb_convert_encoding($vdHtml, 'UTF-8', 'ISO-8859-1') ?: $vdHtml;
            if (preg_match('/id="historico"[^>]*>.*?<TABLE[^>]*>(.*?)<\/TABLE>/is', $vdHtml, $mhist)) {
                preg_match_all('/<TR[^>]*onClick="hi\(this\)"[^>]*>(.*?)<\/TR>/is', $mhist[1], $hrows);
                foreach ($hrows[1] as $hrow) {
                    preg_match_all('/<TD[^>]*>(.*?)<\/TD>/is', $hrow, $hc);
                    $hcell = array_map($txt, $hc[1]);
                    if (count($hcell) < 3) continue;
                    $instrucoes[] = ['data' => $hcell[0], 'texto' => $hcell[1], 'usuario' => $hcell[2]];
                }
            }
        }

        $atrasos = ['network' => null, 'accademia' => null, 'total' => 0.0];
        $boletosRows = [];
        if (preg_match('/<div id=boletos>(.*?)<\/div>/is', $cc, $mb)) {
            preg_match_all('/<tr[^>]*>(.*?)<\/tr>/is', $mb[1], $btr);
            foreach ($btr[1] as $rowHtml) {
                preg_match_all('/<t[dh][^>]*>(.*?)<\/t[dh]>/is', $rowHtml, $bc);
                $cells = array_map($txt, $bc[1]);
                if (!$cells || $cells[0] === '' || stripos($cells[0], 'empresa') !== false) continue;
                $boletosRows[] = $cells;
                $emp = strtolower($cells[0]);
                if (strpos($emp, 'network') !== false)  $atrasos['network']   = $num($cells[2] ?? 0);
                if (strpos($emp, 'accademia') !== false) $atrasos['accademia'] = $num($cells[2] ?? 0);
                if (strpos($emp, 'total') !== false)     $atrasos['total']     = $num($cells[2] ?? 0);
            }
        }

        $somaNetworkV = 0.0; $somaDesctoV = 0.0; $somaVNaoAvista = 0.0; $tipos = [];
        foreach ($rows as $r) {
            $tipos[] = $r['tipo'];
            if ($r['tipo'] === 'V') {
                $sn = $num($r['sim_network']);
                $sd = $num($r['sim_descto']);
                $somaNetworkV += $sn;
                $somaDesctoV  += $sd;
                // Check 2: pedido À Vista não consome limite de crédito.
                if (empty($r['is_a_vista'])) $somaVNaoAvista += $sn + $sd;
            }
        }
        $somaV = $somaNetworkV + $somaDesctoV;

        // 1) Atrasos no Conta Corrente.
        $checkSemAtraso = ($atrasos['total'] <= 0.005);
        // 2) Limite de Crédito — (pedidos V aguardando que NÃO são À Vista) + (Total Geral do
        //    cliente: Pedidos + Cheques + Acordos + Cursos) deve caber no limite.
        $check2Base        = $somaVNaoAvista + $totalGeral;
        $semFinanciar      = ($check2Base <= 0.005);
        $checkDentroLimite = $semFinanciar ? true : ($limiteNum > 0 && $check2Base <= $limiteNum + 0.005);

        // "Com Academia" vem do Cadastro de Distribuidores (coluna PedidoAccademia SIM/NAO),
        // no nível do Codigo (5 primeiros dígitos). null = Codigo não achado no cadastro.
        $accademiaFlag = $mapAccademia[substr((string)$codigo, 0, 5)] ?? null;
        $comAcademia   = ($accademiaFlag === true);
        $stCol         = $comAcademia ? 'com_academia' : 'sem_academia';
        // Canal de venda p/ as campanhas do Comercial: "Pedido Accademia" SIM = Distribuidor,
        // NAO = Varejo (mesma leitura do ST); sem o dado, o canal do cliente local pelo código.
        $canalVendaId = $accademiaFlag === null ? 0 : (int)($canaisPorNome[$comAcademia ? 'distribuidor' : 'varejo'] ?? 0);
        // Cliente local pelo código (campanhas para clientes específicos e fallback do canal)
        $cq = db()->prepare('SELECT id, canal_venda_id FROM clientes WHERE codigo_cliente = ? LIMIT 1');
        $cq->execute([preg_replace('/\D/', '', (string)($rows[0]['codigo'] ?? ''))]);
        $cliLocal = $cq->fetch() ?: [];
        $clienteIdLocal = (int)($cliLocal['id'] ?? 0);
        if (!$canalVendaId) $canalVendaId = (int)($cliLocal['canal_venda_id'] ?? 0);

        // 3) ST por Estado e 4) Campanhas — detalhe de cada pedido (PD0303).
        $qtdAVista = 0; $qtdStOk = 0; $qtdStAval = 0;
        $temItemDesctoST = false; $temItemForaCampanha = false;
        $resumoCampanhas = []; // campanha_id => ['nome','criterio','unidade','agregado'] — soma entre os pedidos do código
        foreach ($rows as $i => $r) {
            $rows[$i]['com_academia']       = $comAcademia;
            $rows[$i]['accademia_cadastro'] = $accademiaFlag === null ? null : ($accademiaFlag ? 'SIM' : 'NAO');

            $det = $pre["det|$codigo|$i"];
            $det = @mb_convert_encoding($det, 'UTF-8', 'ISO-8859-1') ?: $det;

            $uf = ''; $cidade = '';
            if (preg_match('/CEP\/Cidade\/UF:\s*<\/FONT>\s*<\/TD>\s*<TD[^>]*>\s*<FONT[^>]*>\s*<b>\s*(\d*)\s*(.*?)\s+([A-Z]{2})\s*<\/b>/is', $det, $mu)) {
                $cidade = $txt($mu[2]); $uf = strtoupper($mu[3]);
            }
            $rows[$i]['uf'] = $uf;
            $rows[$i]['cidade'] = $cidade;

            $itensTodos = []; $itensDiretoria = []; $itensDesctoST = []; $maxDesctoST = 0.0;
            if (preg_match('/id=["\']itens["\'].*?<TBODY>(.*?)<\/TBODY>/is', $det, $mBody)) {
                preg_match_all('/<TR[^>]*>(.*?)<\/TR>/is', $mBody[1], $itrs);
                foreach ($itrs[1] as $itrHtml) {
                    preg_match_all('/<TD[^>]*>(.*?)<\/TD>/is', $itrHtml, $itds);
                    $ic = array_map($txt, $itds[1]);
                    if (count($ic) < 13) continue;
                    $item = [
                        'codigo'         => $ic[1],
                        'nome'           => $ic[3],
                        'pct_descto'     => $num($ic[6]),
                        'pct_descto_st'  => $num($ic[7]),
                        'pct_negociacao' => $num($ic[9]),
                        'pct_diretoria'  => $num($ic[11]),
                        'qtd'            => (int)preg_replace('/\D/', '', $ic[12]),
                        'valor_total'    => $num($ic[14] ?? 0),
                    ];
                    $itensTodos[] = $item;
                    if ($item['pct_descto_st'] > $maxDesctoST) $maxDesctoST = $item['pct_descto_st'];
                    if ($item['pct_diretoria'] > 0.005) $itensDiretoria[] = $item;
                    if ($item['pct_descto_st'] > 0.005) $itensDesctoST[]  = $item;
                }
            }
            $rows[$i]['itens_am']        = $itensTodos;
            $rows[$i]['itens_diretoria'] = $itensDiretoria;
            $rows[$i]['itens_descto_st'] = $itensDesctoST;
            $rows[$i]['tem_diretoria']   = (bool)$itensDiretoria;
            $rows[$i]['tem_descto_st']   = (bool)$itensDesctoST;
            if ($itensDesctoST)  $temItemDesctoST  = true;

            // Coluna "Obs" do grid "Consulta/Reimprime" (PD0301) para ESTE pedido — só
            // informativa (não é mais filtro do check de campanhas: todo pedido é avaliado).
            $obsPedido = ''; $ehBf = false;
            $numeroBusca = preg_replace('/\D/', '', $r['numero'] ?? '');
            if ($numeroBusca !== '') {
                $obsHtml = $pre["obs|$codigo|$i"] ?? '';
                $obsHtml = @mb_convert_encoding($obsHtml, 'UTF-8', 'ISO-8859-1') ?: $obsHtml;
                if (preg_match('/<TBODY>(.*?)<\/TBODY>/is', $obsHtml, $mob)) {
                    preg_match_all('/<TR[^>]*>(.*?)<\/TR>/is', $mob[1], $orows);
                    $achou = null;
                    foreach ($orows[1] as $orow) {
                        preg_match_all('/<TD[^>]*>(.*?)<\/TD>/is', $orow, $oc);
                        $ocell = array_map($txt, $oc[1]);
                        if (count($ocell) < 13) continue;
                        // Confere pelo SidPed (link "Pedido Interno") quando houver mais de um
                        // resultado pro mesmo número; senão fica com a primeira linha achada.
                        if (!empty($r['pedido_interno']) && strpos($orow, 'SidPed=' . $r['pedido_interno']) === false) {
                            if ($achou === null) $achou = $ocell;
                            continue;
                        }
                        $achou = $ocell;
                        break;
                    }
                    // "Obs" é a célula logo após a "Forma Pagto" (ex.: "00 - A Vista", "71B -
                    // 30/60/90DD") — a posição fixa a partir do fim varia conforme "Situação"/
                    // "Altera"/"MA" renderizam ou não célula própria em cada linha.
                    if ($achou !== null) {
                        foreach ($achou as $ix => $cel) {
                            if (preg_match('/^\d+[A-Za-z]?\s*-\s*\S/', $cel)) { $obsPedido = $achou[$ix + 1] ?? ''; break; }
                        }
                    }
                }
                $ehBf = (strtoupper(substr(trim($obsPedido), 0, 2)) === 'BF');
            }
            $rows[$i]['obs']    = $obsPedido;
            $rows[$i]['eh_bf']  = $ehBf;

            // Check 4: itens do pedido x campanhas ativas do Comercial > Campanhas — todos os
            // pedidos são avaliados (sem filtro "BF").
            $avCampanha = campanhasComercialAvaliarPedido($itensTodos, $canalVendaId, $clienteIdLocal);
            $rows[$i]['campanhas_atingidas']    = $avCampanha['campanhas_atingidas'];
            $rows[$i]['itens_fora_campanha']    = $avCampanha['itens_fora_campanha'];
            $rows[$i]['tem_item_fora_campanha'] = $avCampanha['tem_item_fora_campanha'];
            $rows[$i]['bonificacoes_campanha']  = $avCampanha['bonificacoes'];
            $rows[$i]['campanhas_nao_atingidas'] = $avCampanha['campanhas_nao_atingidas'];
            $rows[$i]['check_campanha']         = $avCampanha['check_campanha'];
            // Conta como "problema" tanto item com %Diretoria fora da campanha quanto bonificação
            // que não bateu — os dois fazem o check 4 falhar.
            if (!$avCampanha['check_campanha']) $temItemForaCampanha = true;
            foreach ($avCampanha['campanhas_atingidas'] as $ca) {
                $cid = $ca['campanha_id'];
                if (!isset($resumoCampanhas[$cid])) {
                    $resumoCampanhas[$cid] = ['nome' => $ca['nome'], 'criterio' => $ca['criterio'], 'unidade' => $ca['unidade'],
                                              'agregado' => 0.0, 'percentual' => 0.0, 'faixa' => null];
                }
                $resumoCampanhas[$cid]['agregado'] += $ca['agregado'];
                // Campanha avaliada pedido a pedido: o resumo mostra o maior % / faixa atingidos.
                if ($ca['percentual_esperado'] > $resumoCampanhas[$cid]['percentual']) $resumoCampanhas[$cid]['percentual'] = $ca['percentual_esperado'];
                if ($ca['faixa'] !== null && $ca['faixa'] > (int)$resumoCampanhas[$cid]['faixa']) $resumoCampanhas[$cid]['faixa'] = $ca['faixa'];
            }

            $stEsperado = ($uf && isset($stTab[$uf])) ? $stTab[$uf][$stCol] : null;
            $rows[$i]['st_coluna']       = $comAcademia ? 'com' : 'sem';
            $rows[$i]['st_esperado']     = $stEsperado;
            $rows[$i]['st_estado_nome']  = ($uf && isset($stTab[$uf])) ? $stTab[$uf]['nome'] : '';
            $rows[$i]['descto_st_pedido'] = $maxDesctoST;
            // Check 3: % Descto ST aplicado no pedido não pode ser MAIOR que o da tabela do estado.
            $checkStPedido = ($stEsperado === null) ? null : ($maxDesctoST <= $stEsperado + 0.01);
            $rows[$i]['check_st'] = $checkStPedido;
            if ($checkStPedido !== null) { $qtdStAval++; if ($checkStPedido) $qtdStOk++; }

            if (!empty($r['is_a_vista'])) $qtdAVista++;
            // Check 2 por pedido: À Vista sempre passa; senão depende do limite do Codigo.
            $check2Pedido = !empty($r['is_a_vista']) ? true : $checkDentroLimite;
            $rows[$i]['check_limite'] = $check2Pedido;
            // "conforme" (marcado por padrão) = atende os 4 requisitos.
            $rows[$i]['conforme'] = ($checkSemAtraso && $check2Pedido && $checkStPedido !== false && $avCampanha['check_campanha']);
        }

        // ST no nível do Codigo: ok se todos os pedidos avaliáveis passaram.
        $checkStCodigo  = ($qtdStAval === 0) ? true : ($qtdStOk === $qtdStAval);
        $aprovadoCodigo = ($checkSemAtraso && $checkDentroLimite && $checkStCodigo && !$temItemForaCampanha);

        // Codigos completos (6 dígitos = CNPJs/filiais) e nomes que caíram neste cliente.
        $codigosFiliais = array_values(array_unique(array_column($rows, 'codigo')));
        sort($codigosFiliais);
        $nomesFiliais = [];
        foreach ($rows as $r) $nomesFiliais[$r['codigo']] = $nomesFiliais[$r['codigo']] ?? ($r['cliente_completo'] ?? '');
        ksort($nomesFiliais);

        $analises[(string)$codigo] = [
            'codigo'              => (string)$codigo,
            'codigos_filiais'     => $codigosFiliais,
            'nomes_filiais'       => $nomesFiliais,
            'codigo_distribuidor' => $codDist,
            'distribuidor_cc'     => $distribuidorCc,
            'canal_venda'         => $txt($mcv[1] ?? ''),
            'supervisor'          => $supervisor,
            'segmento'            => $segmento,
            'instrucoes'          => $instrucoes,
            'cliente'             => $rows[0]['cliente_completo'] ?? '',
            'com_academia'        => $comAcademia,
            'accademia_cadastro'  => $accademiaFlag === null ? null : ($accademiaFlag ? 'SIM' : 'NAO'),
            'linhas'              => $rows,
            'tipos'               => $tipos,
            'limite_txt'          => $limiteTxt,
            'limite_num'          => $limiteNum,
            'soma_network_v'      => $somaNetworkV,
            'soma_descto_v'       => $somaDesctoV,
            'soma_v'              => $somaV,
            'soma_v_nao_avista'   => $somaVNaoAvista,
            'total_geral_cliente' => $totalGeral,
            'check2_base'         => $check2Base,
            'sem_financiar'       => $semFinanciar,
            'atrasos'             => $atrasos,
            'boletos_rows'        => $boletosRows,
            'check_sem_atraso'    => $checkSemAtraso,
            'check_dentro_limite' => $checkDentroLimite,
            'check_st_codigo'     => $checkStCodigo,
            'pedidos_total'       => count($rows),
            'pedidos_a_vista'     => $qtdAVista,
            'pedidos_st_ok'       => $qtdStOk,
            'pedidos_st_avaliados'=> $qtdStAval,
            'tem_item_descto_st'  => $temItemDesctoST,
            'tem_item_fora_campanha' => $temItemForaCampanha,
            'campanhas_resumo'    => array_values($resumoCampanhas),
            'aprovado'            => $aprovadoCodigo,
        ];
    }

    return [
        'ok'        => true,
        'erro'      => null,
        'gerado_em' => date('d/m/Y H:i'),
        'periodo'   => [$dataInicio, $dataFim],
        'linhas'    => $linhas,
        'analises'  => $analises,
    ];
}

/**
 * Libera UM pedido no sistema A&M (Vendas > Pedidos Aguardando liberação, botão "Liberar
 * Pedido" da coluna Ação — reproduz o mesmo endpoint/parâmetros do clique manual no A&M):
 *  1) Login (ITF.EXE) -> token curto.
 *  2) Abre a tela "Pedidos Aguardando liberação" (PD0506 -> PD050P) — necessário pra capturar,
 *     do próprio HTML renderizado, o LNKTRANSPORTE "longo" que o A&M embute no JS da tela
 *     (diferente do token curto usado em links de navegação — os endpoints de ação exigem esse
 *     valor tal como veio) e o campo AreaPedido (textarea somente-leitura com a lista de SidPed
 *     do grid, que a tela também envia nesse POST).
 *  3) POST em PD0509.EXE {LNKTRANSPORTE=<longo>, SubKey=$sidPed, SubOpcao='individual',
 *     AreaPedido, AreaTexto=''} — mesma chamada da função JS `libera(ky,'individual',obj)`.
 * Sempre refaz login + reabre a tela antes de liberar (não usa cache), pra garantir um
 * LNKTRANSPORTE válido no momento da chamada, e confere que o SidPed está mesmo no grid atual
 * antes de enviar (evita liberar em cima de uma tela desatualizada).
 *
 * IMPORTANTE: essa função grava de verdade no A&M (ação real, não é simulação). O formato exato
 * da resposta de sucesso/erro do PD0509.EXE não foi validado em produção — 'ok'=>true aqui
 * significa só que a chamada foi enviada e respondeu algo; 'resposta' guarda o corpo cru
 * devolvido pelo A&M para conferência manual (fica gravado no log de liberações).
 *
 * @return array ['ok'=>bool,'erro'=>?string,'resposta'=>?string]
 */
function liberarPedidoAEM(string $sidPed): array {
    $sidPed = trim($sidPed);
    if ($sidPed === '') return ['ok' => false, 'erro' => 'SidPed vazio.', 'resposta' => null];
    if (!function_exists('curl_init')) return ['ok' => false, 'erro' => 'Extensão cURL indisponível no servidor.', 'resposta' => null];

    $chamar = function (string $path, ?array $postFields) {
        $ch = curl_init(aemBaseUrl() . $path);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_USERAGENT      => 'Mozilla/5.0',
        ];
        if ($postFields !== null) {
            $opts[CURLOPT_POST]       = true;
            $opts[CURLOPT_POSTFIELDS] = http_build_query($postFields);
        }
        curl_setopt_array($ch, $opts);
        $resp = curl_exec($ch);
        curl_close($ch);
        return $resp === false ? '' : $resp;
    };

    $loginHtml = $chamar('/cgi-bin/ITF/ITF.EXE', [
        'SubMenu' => 'FROTA', 'TxtLgloginUsuario' => AEM_LOGIN, 'PwdLgloginSenha' => AEM_SENHA,
    ]);
    if (!preg_match('/LNKTRANSPORTE=([0-9A-Za-z]+)/', $loginHtml, $m)) {
        return ['ok' => false, 'erro' => 'Não foi possível autenticar no sistema A&M.', 'resposta' => null];
    }
    $token = $m[1];

    $chamar('/cgi-bin/ITF/LOGIN.EXE',  ['LNKTRANSPORTE' => $token, 'TxtTransac' => '0277']);
    $chamar('/cgi-bin/ITF/PD0506.EXE', ['LNKTRANSPORTE' => $token, 'HidMenu' => 'VDMENU.EXE', 'SubMenu' => 'FROTA']);
    $gridHtml = $chamar('/cgi-bin/ITF/PD050P.EXE', [
        'LNKTRANSPORTE' => $token,
        'TxtPedido'     => '', 'TxtCodDist' => '', 'TxtDistrib' => '', 'status' => '',
        'TxtDataInicio' => date('01/01/Y'), 'TxtDataFim' => date('31/12/Y'),
        'TxtDatPix'     => date('01/m/Y', strtotime('first day of next month')),
    ]);
    if ($gridHtml === '') return ['ok' => false, 'erro' => 'Falha ao abrir a tela de pedidos aguardando liberação no A&M.', 'resposta' => null];
    $gridHtml = @mb_convert_encoding($gridHtml, 'UTF-8', 'ISO-8859-1') ?: $gridHtml;

    // LNKTRANSPORTE "longo" embutido no JS da própria tela (diferente do token curto do login) —
    // os endpoints de ação (PD0509.EXE) exigem exatamente esse valor.
    if (!preg_match('/function\s+libera\(ky,opc,obj\)\s*\{\s*\$\.post\("\/cgi-bin\/ITF\/PD0509\.EXE",\{\s*LNKTRANSPORTE:\s*"([^"]*)"/s', $gridHtml, $mlt)) {
        return ['ok' => false, 'erro' => 'Não foi possível localizar o token de sessão da tela de liberação no A&M (layout da tela pode ter mudado).', 'resposta' => null];
    }
    $longToken = $mlt[1];

    $areaPedido = '';
    if (preg_match('/id=AreaPedido[^>]*>([^<]*)</i', $gridHtml, $map)) $areaPedido = html_entity_decode($map[1], ENT_QUOTES, 'UTF-8');

    // Confere que o SidPed realmente está no grid atual antes de liberar.
    if (strpos($gridHtml, "libera('" . $sidPed . "'") === false) {
        return ['ok' => false, 'erro' => 'Pedido não encontrado na tela de "Aguardando liberação" do A&M no momento (já liberado, cancelado, ou fora do período padrão da tela).', 'resposta' => null];
    }

    $resp = $chamar('/cgi-bin/ITF/PD0509.EXE', [
        'LNKTRANSPORTE' => $longToken, 'SubKey' => $sidPed, 'SubOpcao' => 'individual',
        'AreaPedido' => $areaPedido, 'AreaTexto' => '',
    ]);
    if ($resp === '') return ['ok' => false, 'erro' => 'Sem resposta do A&M ao liberar o pedido.', 'resposta' => null];
    $resp = @mb_convert_encoding($resp, 'UTF-8', 'ISO-8859-1') ?: $resp;

    return ['ok' => true, 'erro' => null, 'resposta' => $resp];
}

/**
 * Campos que o navegador enviaria ao submeter o <FORM id|name=$form> de uma tela do A&M:
 * inputs (radio/checkbox só se marcados), selects (opção selecionada ou a 1ª) e textareas.
 * O HTML do A&M mistura atributos com/sem aspas (value="x", value=56).
 */
function aemCamposForm(string $html, string $form): array {
    if (!preg_match('/<FORM\b[^>]*\b(?:id|name)\s*=\s*["\']?' . preg_quote($form, '/') . '\b[^>]*>(.*?)(?:<\/FORM>|$)/is', $html, $mf)) return [];
    $attrs = function (string $tag): array {
        preg_match_all('/([a-zA-Z_:-]+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+)))?/', $tag, $ma, PREG_SET_ORDER);
        $a = [];
        foreach ($ma as $x) $a[strtolower($x[1])] = html_entity_decode(($x[2] ?? '') . ($x[3] ?? '') . ($x[4] ?? ''), ENT_QUOTES, 'UTF-8');
        return $a;
    };
    $campos = [];
    preg_match_all('/<INPUT\b([^>]*)>/i', $mf[1], $mi);
    foreach ($mi[1] as $tag) {
        $a = $attrs($tag);
        if (($a['name'] ?? '') === '') continue;
        $tipo = strtolower($a['type'] ?? 'text');
        if (in_array($tipo, ['button', 'submit', 'reset', 'image', 'file'], true)) continue;
        if (in_array($tipo, ['radio', 'checkbox'], true) && !array_key_exists('checked', $a)) continue;
        $campos[$a['name']] = $a['value'] ?? ($tipo === 'checkbox' || $tipo === 'radio' ? 'on' : '');
    }
    preg_match_all('/<SELECT\b([^>]*)>(.*?)<\/SELECT>/is', $mf[1], $ms, PREG_SET_ORDER);
    foreach ($ms as $s) {
        $a = $attrs($s[1]);
        if (($a['name'] ?? '') === '') continue;
        preg_match_all('/<OPTION\b([^>]*)>([^<]*)/i', $s[2], $mo, PREG_SET_ORDER);
        $val = null;
        foreach ($mo as $o) {
            $ao = $attrs($o[1]);
            $v  = $ao['value'] ?? trim(html_entity_decode($o[2], ENT_QUOTES, 'UTF-8'));
            if ($val === null || array_key_exists('selected', $ao)) $val = $v;
            if (array_key_exists('selected', $ao)) break;
        }
        $campos[$a['name']] = $val ?? '';
    }
    preg_match_all('/<TEXTAREA\b([^>]*)>(.*?)<\/TEXTAREA>/is', $mf[1], $mt, PREG_SET_ORDER);
    foreach ($mt as $t) {
        $a = $attrs($t[1]);
        if (($a['name'] ?? '') !== '') $campos[$a['name']] = html_entity_decode($t[2], ENT_QUOTES, 'UTF-8');
    }
    return $campos;
}

/**
 * O pedido (nº interno do A&M) está no "Resumo dos Pedidos Colocados"? (Vendas > GE080 -> "Gerar
 * relatório" = GE0801 -> clique no vendedor = GE0802 {SubDia='<vendedor>', SubTipo='Vendedor'}.)
 * É o critério do Comercial para "pedido concluído": pedido aberto em "Altera" e não concluído some
 * desse relatório até alguém Validar + Concluir. Usa sessão própria (login novo), para não trocar a
 * transação da sessão que está editando o pedido.
 *
 * @param string  $pedInterno nº interno (ex.: 931591 ou 931.591)
 * @param string  $data       data do pedido dd/mm/aaaa (período do relatório = esse dia)
 * @param ?string $vendCod    código do vendedor (ex.: S074); null/não listado = procura em todos do dia
 * @return ?bool  null = não foi possível consultar o relatório
 */
function aemPedidoNoResumoColocados(string $pedInterno, string $data, ?string $vendCod = null): ?bool {
    $pedInterno = preg_replace('/\D/', '', $pedInterno);
    if ($pedInterno === '' || !preg_match('#^(\d{2})/(\d{2})/(\d{4})$#', $data, $md)) return null;
    $chamar = function (string $path, array $post) {
        $ch = curl_init(aemBaseUrl() . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 45, CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_USERAGENT => 'Mozilla/5.0', CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)]);
        $r = curl_exec($ch); curl_close($ch);
        return $r === false ? '' : (@mb_convert_encoding($r, 'UTF-8', 'ISO-8859-1') ?: $r);
    };
    $login = $chamar('/cgi-bin/ITF/ITF.EXE', ['SubMenu' => 'FROTA', 'TxtLgloginUsuario' => AEM_LOGIN, 'PwdLgloginSenha' => AEM_SENHA]);
    if (!preg_match('/LNKTRANSPORTE=([0-9A-Za-z]+)/', $login, $m)) return null;
    $chamar('/cgi-bin/ITF/LOGIN.EXE', ['LNKTRANSPORTE' => $m[1], 'TxtTransac' => '0671']);
    $campos = aemCamposForm($chamar('/cgi-bin/ITF/GE080.EXE', ['LNKTRANSPORTE' => $m[1], 'HidMenu' => 'VDMENU.EXE', 'SubMenu' => 'FROTA']), 'GE080');
    if (!isset($campos['LNKTRANSPORTE'])) return null;
    $campos = array_merge($campos, ['TxtDiaInicio' => $md[1], 'TxtMesInicio' => $md[2], 'TxtAnoInicio' => $md[3],
        'TxtDiaFim' => $md[1], 'TxtMesFim' => $md[2], 'TxtAnoFim' => $md[3], 'SelVendedor' => '']);
    $resumo = $chamar('/cgi-bin/ITF/GE0801.EXE', $campos);
    $form   = aemCamposForm($resumo, 'GE0801');
    if (!isset($form['LNKTRANSPORTE'])) return null;

    preg_match_all("/detalhe\('([^']*)','Vendedor'\)/", $resumo, $mv);
    $vends = array_values(array_unique($mv[1]));
    if ($vendCod !== null && $vendCod !== '') {
        $doVend = array_values(array_filter($vends, fn($v) => stripos(ltrim($v), $vendCod) === 0));
        if ($doVend) $vends = $doVend;
    }
    $alvo = '/(?<![\d.])' . preg_quote(number_format((int)$pedInterno, 0, '', '.'), '/') . '(?![\d,])/';
    foreach ($vends as $v) {
        $det = $chamar('/cgi-bin/ITF/GE0802.EXE', ['SubDia' => html_entity_decode($v, ENT_QUOTES, 'UTF-8'), 'SubTipo' => 'Vendedor'] + $form);
        if (preg_match($alvo, strip_tags($det))) return true;
    }
    return false;
}

/**
 * Grava o % Diretoria de itens direto no pedido do sistema A&M, reproduzindo o
 * caminho manual: Vendas > "Consulta/Reimprime" (flag "Exibir os Pedidos Aguardando
 * no Comercial") > "Altera" na linha do pedido > aba "Itens" (edita a coluna
 * "% Diretoria" de cada item) > aba "Validar" > "Conclui Pedido".
 *
 * Endpoints revertidos da tela (2026-09):
 *   ITF.EXE (login) -> LOGIN.EXE {TxtTransac=0163} -> PD030.EXE (abre a tela).
 *   PD0301.EXE {TxtPedCliente=<numero>, RdbSel=V, Chk01=on} -> grid; a linha traz o
 *     SidPed (link PD0303), o "Pedido Cliente" (PED nnn) e o link javascript:altera(SidPed).
 *   altera(): POST CT0051.EXE {SidPed, + campos do form PD0301} -> abre o editor (form VD350).
 *   aba Itens:  POST VD350.EXE {SubOpcao=SubTela=itens, SubKeyPedcads=SidPed, SubPedido=PED,...}
 *     -> div#itens; cada célula editável tem onClick="alteravalor('<SidPed><seq3>','<cpo>',this)"
 *        (cpo 01=Quantidade, 05=%Negociação, 06=%Diretoria). O HTML traz o LNKTRANSPORTE "longo".
 *   editar campo: POST VD35012.EXE {LNKTRANSPORTE=<longo>, TxtValorAlt=<valor BR>, SubKey=<SidPed><seq3>, SubCampo='06'}.
 *   aba Validar: POST VD350.EXE {SubOpcao=SubTela=validar,...} -> "Pedido NNN Validada com Sucesso" | erros.
 *   Conclui Pedido: href="javascript:impressao('<SidPed>','02')" -> submete o form VD350 INTEIRO da aba
 *     Validar para PD0306.EXE com HidKey=SidPed, SubLogo='02'. O form traz o LNKTRANSPORTE "longo" e
 *     RdbCP=P (Cotação/Pedido) — sem eles o A&M responde "ERRO 0142 Cotacao ou Pedido inexistente".
 *     Resposta OK = "Aguarde... Processando" + window.open('/mpdf/pdf_aem/PDF….php') (o PDF do pedido,
 *     não usado aqui). Situações no grid: VD Em digitação -> SA Bloqueado (aguardando o Comercial, com
 *     Altera) -> AC Lib. financeiro -> AB Lib. faturamento -> FC Faturado. O Conclui NÃO tira o pedido
 *     de SA (visto em 2026-09-14, pedido 188752); só VD indicaria que não concluiu.
 *   Confirmação (critério do Comercial): o pedido aberto em "Altera" SOME do "Resumo dos Pedidos
 *     Colocados" e volta após o Conclui -> aemPedidoNoResumoColocados(), até 3 tentativas.
 *
 * IMPORTANTE: grava de verdade no A&M. `$concluir=false` para antes do "Conclui Pedido"
 * (as edições de item já ficam salvas; só não re-submete o pedido para aprovação).
 *
 * Quando $obsNova é informado, grava também o campo "Obs" do pedido (célula "Obs" do grid
 * Consulta/Reimprime: onClick exibe2('<SidPed>') -> obs() -> POST PD0311.EXE {SubKey=<SidPed>,
 * AreaObs=<texto>}). O A&M SUBSTITUI o conteúdo do campo pelo texto enviado (não acrescenta).
 *
 * @param string  $numero       "Número do Pedido do Cliente" (o mesmo do Importa Pedido).
 * @param array   $pctPorCodigo [codigoAEM => %Diretoria]; item não citado recebe 0.
 * @param bool    $concluir     se true, executa "Conclui Pedido" ao final (quando a validação passa).
 * @param ?string $obsNova      novo texto do campo "Obs" no A&M (null = não mexe no Obs).
 * @return array ['ok'=>bool,'erro'=>?string,'status'=>'gravado'|'parcial'|'erro','sid_ped'=>?string,
 *                'pedido_interno'=>?string,'pedido_cliente'=>?string,'itens'=>[...],'validacao'=>?string,
 *                'concluido'=>bool,'obs_gravada'=>?bool,'obs_texto'=>?string,'resposta'=>string]
 */
function aplicarDescontoDiretoriaAEM(string $numero, array $pctPorCodigo, bool $concluir = true, ?string $obsNova = null): array {
    $numero = preg_replace('/\D/', '', $numero);
    $falha = fn($msg, $extra = []) => array_merge(['ok' => false, 'erro' => $msg, 'status' => 'erro', 'sid_ped' => null,
        'pedido_interno' => null, 'pedido_cliente' => null, 'itens' => [], 'validacao' => null, 'concluido' => false,
        'obs_gravada' => null, 'obs_texto' => $obsNova, 'resposta' => ''], $extra);
    if ($numero === '') return $falha('Número de pedido inválido.');
    if (!function_exists('curl_init')) return $falha('Extensão cURL indisponível no servidor.');

    $log = '';
    $chamar = function (string $path, ?array $post) use (&$log) {
        $ch = curl_init(aemBaseUrl() . $path);
        $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 45, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_USERAGENT => 'Mozilla/5.0'];
        if ($post !== null) { $o[CURLOPT_POST] = true; $o[CURLOPT_POSTFIELDS] = http_build_query($post); }
        curl_setopt_array($ch, $o);
        $r = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
        $r = $r === false ? '' : (@mb_convert_encoding($r, 'UTF-8', 'ISO-8859-1') ?: $r);
        $log .= "\n### $path [$code] " . strlen($r) . "b\n";
        return $r;
    };

    // 1) Login curto.
    $loginHtml = $chamar('/cgi-bin/ITF/ITF.EXE', ['SubMenu' => 'FROTA', 'TxtLgloginUsuario' => AEM_LOGIN, 'PwdLgloginSenha' => AEM_SENHA]);
    if (!preg_match('/LNKTRANSPORTE=([0-9A-Za-z]+)/', $loginHtml, $m)) return $falha('Falha ao autenticar no A&M.', ['resposta' => $log]);
    $tok = $m[1];

    // 2) Abre Vendas > Consulta/Reimprime e busca o pedido com o flag "Aguardando no Comercial" (Chk01).
    $anoIni = (string)((int)date('Y') - 1);
    $chamar('/cgi-bin/ITF/LOGIN.EXE', ['LNKTRANSPORTE' => $tok, 'TxtTransac' => '0163']);
    $chamar('/cgi-bin/ITF/PD030.EXE', ['LNKTRANSPORTE' => $tok, 'HidMenu' => 'VDMENU.EXE', 'SubMenu' => 'FROTA']);
    $gridParams = [
        'LNKTRANSPORTE' => $tok, 'SubOpcao' => '', 'SubForm' => '',
        'TxtPedCliente' => $numero, 'TxtNumero' => '',
        'TxtDiaInicio' => '01', 'TxtMesInicio' => '01', 'TxtAnoInicio' => $anoIni,
        'TxtDiaFim' => date('d'), 'TxtMesFim' => date('m'), 'TxtAnoFim' => date('Y'),
        'SelVendedor' => '', 'TxtCodDist' => '', 'TxtDistrib' => '', 'status' => '',
        'TxtProduto' => '', 'RdbSel' => 'V', 'Chk01' => 'on',
    ];
    $grid = $chamar('/cgi-bin/ITF/PD0301.EXE', $gridParams);
    if (!preg_match('/<TBODY>(.*?)<\/TBODY>/is', $grid, $mb)) return $falha('Não foi possível ler o grid Consulta/Reimprime do A&M.', ['resposta' => $log]);
    preg_match_all('/<TR\b[^>]*>(.*?)<\/TR>/is', $mb[1], $trs);
    $sidPed = ''; $pedInterno = ''; $pedCliente = ''; $subCliente = ''; $dataPed = ''; $linhasCom = 0;
    foreach ($trs[1] as $tr) {
        if (!preg_match("/javascript:altera\('(\d+)'\)/", $tr, $ma)) continue;   // só linhas editáveis (Aguardando Comercial)
        $linhasCom++;
        $sidPed = $ma[1];
        $plain  = trim(preg_replace('/\s+/', ' ', strip_tags($tr)));
        if (preg_match('#\b(\d{2}/\d{2}/\d{4})\b#', $plain, $mdp)) $dataPed = $mdp[1];   // 1ª data da linha = data do pedido
        if (preg_match('#>\s*([\d.]+)\s*<IMG#i', $tr, $mpi)) $pedInterno = preg_replace('/\D/', '', $mpi[1]);
        if (preg_match('/PED\s+(\d+)/i', $plain, $mpc)) $pedCliente = $mpc[1];
        if (preg_match('/fichacadastral\(\x27?(\d+)/', $tr, $mfc)) $subCliente = $mfc[1];
    }
    if ($linhasCom === 0) return $falha('Pedido não está entre os "Aguardando no Comercial" do A&M (já aprovado/cancelado ou fora do período).', ['resposta' => $log]);
    if ($linhasCom > 1) return $falha('Mais de um pedido "Aguardando no Comercial" com esse número no A&M — ajuste manualmente.', ['resposta' => $log]);
    if ($pedCliente === '') $pedCliente = $numero;

    // 2.1) Campo "Obs" do pedido — feito aqui, antes de validar/concluir, enquanto o pedido
    // ainda está "Aguardando no Comercial". O A&M substitui o texto inteiro pelo enviado.
    $obsGravada = null;
    if ($obsNova !== null && $obsNova !== '') {
        $rObs = $chamar('/cgi-bin/ITF/PD0311.EXE', ['LNKTRANSPORTE' => $tok, 'SubKey' => $sidPed, 'AreaObs' => $obsNova]);
        $rObsTxt = trim(preg_replace('/\s+/', ' ', strip_tags($rObs)));
        $obsGravada = ($rObs !== '') && !preg_match('/erro|inv[aá]lid|permiss|negad/i', $rObsTxt);
        $log .= "\n### OBS enviada: {$obsNova}\n### OBS resposta: " . mb_substr($rObsTxt, 0, 300) . "\n";
    }

    // 3) "Altera" -> abre o editor (form VD350).
    $ctHtml = $chamar('/cgi-bin/ITF/CT0051.EXE', [
        'LNKTRANSPORTE' => $tok, 'HidKey' => '', 'HidCliente' => '', 'SidPed' => $sidPed, 'SidCodigo' => '',
        'SubKey' => '', 'SubKey2' => '', 'SubKeyCliente' => '', 'SubTela' => '', 'SubOpcao' => '',
        'TxtDiaInicio' => '01', 'TxtMesInicio' => '01', 'TxtAnoInicio' => $anoIni,
        'TxtDiaFim' => date('d'), 'TxtMesFim' => date('m'), 'TxtAnoFim' => date('Y'),
        'TxtNumero' => '', 'TxtPedCliente' => $numero, 'TxtDistrib' => '', 'RdbSel' => 'V',
        'Chk01' => 'on', 'Chk02' => '', 'Chk03' => '', 'Chk04' => '',
        'TxtCliente' => '', 'TxtProduto' => '', 'SelVendedor' => '',
    ]);

    // 4) Aba "Itens".
    $vd350base = [
        'LNKTRANSPORTE' => $tok, 'SubCampo' => '', 'SubTelaAnterior' => '', 'SubCliente' => $subCliente,
        'SubKeyAlt' => '', 'SubKeyPedcads' => $sidPed, 'SubPedido' => $pedCliente, 'SubKeyProduto' => '',
        'SubKeyPeditem' => '', 'SubLogo' => '', 'HidKey' => '', 'SubTipo' => 'V', 'status' => '',
    ];
    // Como o clique na aba "Itens": submete o form VD350 da tela do Altera (LNKTRANSPORTE longo, ...).
    $formCt    = aemCamposForm($ctHtml, 'VD350');
    $itensHtml = $chamar('/cgi-bin/ITF/VD350.EXE', isset($formCt['LNKTRANSPORTE'])
        ? array_merge($formCt, ['SubOpcao' => 'itens', 'SubTela' => 'itens'])
        : $vd350base + ['SubOpcao' => 'itens', 'SubTela' => 'itens']);
    if (!preg_match('/id=LNKTRANSPORTE\s+name=LNKTRANSPORTE\s+size=800\s+type=hidden\s+value="([^"]*)"/i', $itensHtml, $mlt)) {
        return $falha('Não foi possível obter o token de sessão do editor de itens no A&M.', ['sid_ped' => $sidPed, 'pedido_interno' => $pedInterno, 'pedido_cliente' => $pedCliente, 'resposta' => $log]);
    }
    $longTok = $mlt[1];

    // Itens: div#itens; a célula de %Diretoria tem onClick="alteravalor('<SidPed><seq3>','06',this)".
    // Colunas: Seq,Código,Descrição,PreçoTabela,%Descto,%DesctoST,VrUnit,%Negociação,VrNegociado,%Diretoria,Qtd,...
    $itensGrid = [];
    $regiao = $itensHtml;
    if (preg_match('/id="itens".*/is', $itensHtml, $mreg)) $regiao = $mreg[0];
    preg_match_all('/<TR\b[^>]*onmouseover[^>]*>(.*?)<\/TR>/is', $regiao, $itr);
    foreach ($itr[1] as $rowH) {
        if (!preg_match("/alteravalor\('(\d+)','06'/", $rowH, $mk)) continue;
        preg_match_all('/<TD\b[^>]*>(.*?)<\/TD>/is', $rowH, $tds);
        $cells = array_map(fn($c) => trim(html_entity_decode(strip_tags($c), ENT_QUOTES, 'UTF-8')), $tds[1]);
        $seq = '';
        if (preg_match('/value="(\d+)"/', $tds[1][0] ?? '', $ms)) $seq = $ms[1];
        $diretAtual = 0.0;
        if (isset($cells[9]) && preg_match('/([\d,]+)/', $cells[9], $md)) $diretAtual = (float)str_replace(',', '.', $md[1]);
        $itensGrid[] = ['key' => $mk[1], 'seq' => $seq, 'codigo' => $cells[1] ?? '', 'diretoria_atual' => $diretAtual];
    }
    if (!$itensGrid) return $falha('Não foi possível ler os itens do pedido no editor do A&M.', ['sid_ped' => $sidPed, 'pedido_interno' => $pedInterno, 'pedido_cliente' => $pedCliente, 'resposta' => $log]);

    // 5) Edita o % Diretoria de cada item que precisa mudar.
    $detItens = []; $erros = []; $mudancas = 0;
    foreach ($itensGrid as $ig) {
        $alvo  = round((float)($pctPorCodigo[$ig['codigo']] ?? 0), 2);
        $mudou = abs($alvo - $ig['diretoria_atual']) > 0.01;
        $item  = ['codigo' => $ig['codigo'], 'seq' => $ig['seq'], 'de' => $ig['diretoria_atual'], 'para' => $alvo, 'aplicado' => !$mudou, 'resposta' => $mudou ? null : 'sem alteração'];
        if ($mudou) {
            $mudancas++;
            $r = $chamar('/cgi-bin/ITF/VD35012.EXE', [
                'LNKTRANSPORTE' => $longTok, 'TxtValorAlt' => number_format($alvo, 2, ',', ''),
                'SubKey' => $ig['key'], 'SubCampo' => '06', 'ChkAplica' => '', 'Selecionados' => '',
            ]);
            $rTxt   = trim(preg_replace('/\s+/', ' ', strip_tags($r)));
            $falhou = ($r === '') || (bool)preg_match('/erro|inv[aá]lid|permiss|negad|n[aã]o\s+pode|excede|ultrapass/i', $rTxt);
            $item['aplicado'] = !$falhou;
            $item['resposta'] = mb_substr($rTxt, 0, 300);
            if ($falhou) $erros[] = "Item {$ig['codigo']}: " . ($rTxt === '' ? 'sem resposta' : mb_substr($rTxt, 0, 120));
        }
        $detItens[] = $item;
    }

    // 6) Aba "Validar".
    // Clique na aba "Validar" estando na aba Itens: o navegador submete o form VD350 DA ABA ITENS
    // (LNKTRANSPORTE longo, SubTelaAnterior='itens', TxtVendedor, TxtFinDscto, ...). Até 14/09 ia o
    // $vd350base (token curto, SubTelaAnterior vazio): o A&M dizia "Validada com Sucesso", mas o pedido
    // não voltava ao "Resumo dos Pedidos Colocados" (logs #156/#158) — suspeita de a navegação não
    // efetivar as edições da aba Itens.
    $formItens = aemCamposForm($itensHtml, 'VD350');
    $valHtml   = $chamar('/cgi-bin/ITF/VD350.EXE', isset($formItens['LNKTRANSPORTE'])
        ? array_merge($formItens, ['SubOpcao' => 'validar', 'SubTela' => 'validar'])
        : $vd350base + ['SubOpcao' => 'validar', 'SubTela' => 'validar']);
    $log .= "\n### abas como o navegador: Itens via form do Altera=" . (isset($formCt['LNKTRANSPORTE']) ? 'sim' : 'não')
          . ', Validar via form da aba Itens=' . (isset($formItens['LNKTRANSPORTE']) ? 'sim' : 'não') . "\n";
    $validado  = (bool)preg_match('/Validad[ao]\s+com\s+Sucesso/i', $valHtml);
    $valResumo = mb_substr(trim(preg_replace('/\s+/', ' ', strip_tags(preg_replace('#<(script|style)\b.*?</\1>#is', ' ', $valHtml)))), 0, 500);

    // 7) "Conclui Pedido" (só se pediu, a validação passou e nenhuma edição falhou): igual ao
    // impressao(key,logo) da tela — submete o form VD350 da própria aba Validar (LNKTRANSPORTE
    // longo, RdbCP=P, ...) com HidKey/SubLogo do link. Antes (2026-09-03 a 09-14) mandava só o
    // $vd350base (token curto, sem RdbCP) e o A&M respondia "ERRO 0142 Cotacao ou Pedido inexistente".
    $concluido = false; $concluiResp = '';
    if ($concluir && $validado && !$erros) {
        $campos = aemCamposForm($valHtml, 'VD350');
        if (!isset($campos['LNKTRANSPORTE'])) {   // form não encontrado: monta o equivalente
            $campos = ['LNKTRANSPORTE' => $longTok] + $vd350base + ['SubOpcao' => 'validar', 'SubTela' => 'validar', 'SubTelaAnterior' => 'validar', 'RdbCP' => 'P'];
        }
        $imp = preg_match("/impressao\('(\d+)','(\d+)'\)/", $valHtml, $mi) ? $mi : [null, $sidPed, '02'];
        $campos['HidKey']  = $imp[1];
        $campos['SubLogo'] = $imp[2];
        $log .= "\n### CONCLUI campos: " . implode(',', array_keys($campos))
              . " | HidKey={$campos['HidKey']} SubLogo={$campos['SubLogo']} RdbCP=" . ($campos['RdbCP'] ?? '-')
              . ' LNKTRANSPORTE=' . strlen((string)$campos['LNKTRANSPORTE']) . "ch\n";

        $concluiResp = $chamar('/cgi-bin/ITF/PD0306.EXE', $campos);
        $concluiTxt  = trim(strip_tags(preg_replace('#<(script|style)\b.*?</\1>#is', ' ', $concluiResp)));
        $concluiErro = ($concluiResp === '') || (bool)preg_match('/erro|inv[aá]lid|permiss/i', $concluiTxt);
        // Sucesso = o mesmo que o navegador recebe: "Aguarde... Processando" + window.open do PDF do pedido.
        $pdfConclui  = preg_match("#window\.open\('([^']+)'#", $concluiResp, $mp) ? $mp[1] : null;
        $processou   = !$concluiErro && ($pdfConclui !== null || stripos($concluiTxt, 'Processando') !== false);

        // Situação do pedido no grid. Ele CONTINUA "SA - Bloqueado" (aguardando o Comercial, com
        // Altera): o Conclui fecha a digitação, não aprova. Só "VD - Em digitação" = não concluiu.
        $situacao = null;
        if ($processou) {
            $chamar('/cgi-bin/ITF/PD030.EXE', ['LNKTRANSPORTE' => $tok, 'HidMenu' => 'VDMENU.EXE', 'SubMenu' => 'FROTA']);
            $gridPos = $chamar('/cgi-bin/ITF/PD0301.EXE', $gridParams);
            if (preg_match('/<TBODY>(.*?)<\/TBODY>/is', $gridPos, $mgp)) {
                preg_match_all('/<TR\b[^>]*>(.*?)<\/TR>/is', $mgp[1], $trp);
                foreach ($trp[1] as $tr) {
                    if (strpos($tr, "'" . $sidPed . "'") === false
                        && !preg_match('/PED\s+' . preg_quote($pedCliente, '/') . '\b/', strip_tags($tr))) continue;
                    preg_match_all('/<TD\b[^>]*>(.*?)<\/TD>/is', $tr, $tdp);
                    foreach ($tdp[1] as $td) {
                        $x = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($td), ENT_QUOTES, 'UTF-8')));
                        if (preg_match('/^[A-Z0-9]{2} - \S/u', $x)) { $situacao = $x; break 2; }
                    }
                }
            }
        }
        // Critério do Comercial: o pedido volta ao "Resumo dos Pedidos Colocados" (some dele enquanto
        // está alterado e não concluído). Espera a tela "Aguarde... Processando" e confere até 3x
        // (3 s entre elas — o import inteiro precisa caber nos 120 s do nginx).
        $noResumo = null; $tentativas = 0;
        if ($processou && $pedInterno !== '' && $dataPed !== '') {
            $vendCod = preg_match('/^\s*([A-Z0-9]{2,5})\s*-/', (string)($campos['TxtVendedor'] ?? ''), $mvc) ? $mvc[1] : null;
            while ($tentativas < 3) {
                $tentativas++;
                sleep(3);
                $noResumo = aemPedidoNoResumoColocados($pedInterno, $dataPed, $vendCod);
                if ($noResumo !== false) break;   // achou, ou não deu para consultar
            }
        }
        $concluido = $processou && strpos((string)$situacao, 'VD') !== 0 && $noResumo !== false;
        $log .= "\n### CONCLUI resultado: " . ($concluido ? 'concluído' : 'falhou')
              . ' | Resumo dos Pedidos Colocados: ' . ($noResumo === null ? 'não verificado'
                    : ($noResumo ? "sim (tentativa {$tentativas})" : "NÃO apareceu após {$tentativas} tentativas"))
              . ' | situação no A&M: ' . ($situacao ?? 'não lida') . ($pdfConclui ? " | PDF {$pdfConclui}" : '')
              . ($concluiErro ? ' | resposta com erro' : '') . "\n";
    }

    $aplicadosOk = count(array_filter($detItens, fn($d) => $d['de'] != $d['para'] && $d['aplicado']));
    if (!$erros && $validado) $status = 'gravado';
    elseif ($aplicadosOk > 0)  $status = 'parcial';
    else                       $status = 'erro';

    return [
        'ok'             => ($status === 'gravado'),
        'erro'           => $erros ? implode(' | ', $erros) : ($validado ? null : 'Validação do pedido no A&M não passou: ' . $valResumo),
        'status'         => $status,
        'sid_ped'        => $sidPed,
        'pedido_interno' => $pedInterno,
        'pedido_cliente' => $pedCliente,
        'itens'          => $detItens,
        'validacao'      => $valResumo,
        'concluido'      => $concluido,
        'obs_gravada'    => $obsGravada,
        'obs_texto'      => $obsNova,
        'resposta'       => $log . "\n\n=== VALIDAR ===\n" . $valResumo . "\n\n=== CONCLUI ===\n" . mb_substr(trim(strip_tags($concluiResp)), 0, 3000),
        'html_validar'   => $valHtml,       // tela Validar (antes do Conclui Pedido), p/ o Log de Descontos A&M
        'html_conclui'   => $concluiResp,
    ];
}

/**
 * Cotação "do dia" para a moeda informada (em BRL). Registra/usa um cache
 * diário em `configuracoes` (cotacao_usd, cotacao_eur, cotacao_data) para não
 * consultar a API repetidamente. Retorna null para BRL/moeda desconhecida.
 */
function cotacaoDia($moeda) {
    static $loaded = false, $usd = 0.0, $eur = 0.0;
    $moeda = strtoupper((string)$moeda);
    if ($moeda !== 'USD' && $moeda !== 'EUR') return null;

    if (!$loaded) {
        $loaded = true;
        $hoje = date('Y-m-d');
        if (getConfig('cotacao_data') === $hoje) {
            $usd = (float)getConfig('cotacao_usd', 0);
            $eur = (float)getConfig('cotacao_eur', 0);
        }
        if ($usd <= 0 || $eur <= 0) {
            $api = buscarCotacaoAPI();
            if ($api) {
                $usd = $api['usd'];
                $eur = $api['eur'];
                setConfig('cotacao_usd', $usd);
                setConfig('cotacao_eur', $eur);
                setConfig('cotacao_data', $hoje);
                setConfig('cotacao_atualizado', $api['data'] ?: date('Y-m-d H:i:s'));
            } else {
                // Falha na API: usa o último valor conhecido (mesmo de outro dia)
                if ($usd <= 0) $usd = (float)getConfig('cotacao_usd', 0);
                if ($eur <= 0) $eur = (float)getConfig('cotacao_eur', 0);
            }
        }
    }
    $r = $moeda === 'USD' ? $usd : $eur;
    return $r > 0 ? $r : null;
}

/**
 * Cotação para EXIBIÇÃO da conversão de um pedido em moeda estrangeira.
 * Usa a cotação gravada no pedido; se ausente (pedidos antigos criados quando a
 * API falhou), cai para a cotação do dia / última conhecida. Retorna
 * ['taxa'=>float, 'fallback'=>bool] ou null quando não se aplica
 * (moeda BRL ou nenhuma taxa disponível).
 */
/**
 * Cotação (R$ por 1 USD/EUR) de uma DATA PASSADA: PTAX de fechamento do Banco Central, taxa de compra, do último
 * dia útil até a data (fim de semana/feriado = dia útil anterior). Data de hoje ou futura → cotacaoDia().
 * Guarda em cotacao_historico (a PTAX de um dia passado não muda). null quando não há cotação (BCB fora do ar).
 */
function cotacaoNaData($moeda, $data): ?float {
    static $mem = [];
    $moeda = strtoupper((string)$moeda);
    if ($moeda !== 'USD' && $moeda !== 'EUR') return null;
    $ts = strtotime((string)$data);
    if ($ts === false) return null;
    $data = date('Y-m-d', $ts);
    if ($data >= date('Y-m-d')) return cotacaoDia($moeda);
    $k = $moeda . '|' . $data;
    if (array_key_exists($k, $mem)) return $mem[$k];

    $q = db()->prepare('SELECT taxa FROM cotacao_historico WHERE moeda = ? AND data = ?');
    $q->execute([$moeda, $data]);
    $t = $q->fetchColumn();
    if ($t !== false && (float)$t > 0) return $mem[$k] = (float)$t;

    // Busca os 10 dias até a data (cobre feriados emendados) e guarda todos os dias com fechamento.
    $url = 'https://olinda.bcb.gov.br/olinda/servico/PTAX/versao/v1/odata/'
         . 'CotacaoMoedaPeriodo(moeda=@moeda,dataInicial=@dataInicial,dataFinalCotacao=@dataFinalCotacao)'
         . '?@moeda=' . rawurlencode("'" . $moeda . "'")
         . '&@dataInicial=' . rawurlencode("'" . date('m-d-Y', strtotime('-10 days', $ts)) . "'")
         . '&@dataFinalCotacao=' . rawurlencode("'" . date('m-d-Y', $ts) . "'")
         . '&$format=json&$select=cotacaoCompra,dataHoraCotacao,tipoBoletim';
    $raw = false;
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10]);
        $raw = curl_exec($ch);
        if (curl_getinfo($ch, CURLINFO_HTTP_CODE) !== 200) $raw = false;
        curl_close($ch);
    }
    if ($raw === false) $raw = @file_get_contents($url);
    $d = $raw ? json_decode($raw, true) : null;
    $fech = []; // 'Y-m-d' => taxa de fechamento
    foreach (($d['value'] ?? []) as $v) {
        if (($v['tipoBoletim'] ?? '') !== 'Fechamento' || (float)($v['cotacaoCompra'] ?? 0) <= 0) continue;
        $fech[substr((string)$v['dataHoraCotacao'], 0, 10)] = (float)$v['cotacaoCompra'];
    }
    $fech = array_filter($fech, fn($dia) => $dia <= $data, ARRAY_FILTER_USE_KEY);
    if (!$fech) return $mem[$k] = null;   // sem resposta: não guarda, tenta de novo na próxima requisição
    ksort($fech);
    $fech[$data] = end($fech);           // a própria data (fim de semana/feriado = último dia útil)
    $ins = db()->prepare('INSERT IGNORE INTO cotacao_historico (moeda, data, taxa) VALUES (?, ?, ?)');
    foreach ($fech as $dia => $taxa) $ins->execute([$moeda, $dia, $taxa]);
    return $mem[$k] = $fech[$data];
}

function cotacaoExibicaoPedido($moeda, $cotacaoPedido): ?array {
    if (strtoupper((string)$moeda) === 'BRL') return null;
    $c = (float)$cotacaoPedido;
    if ($c > 0) return ['taxa' => $c, 'fallback' => false];
    $fb = (float)(cotacaoDia($moeda) ?? 0);
    return $fb > 0 ? ['taxa' => $fb, 'fallback' => true] : null;
}

/**
 * Coluna de preço da tabela_precos a usar conforme a moeda do cliente.
 * Bonificação sempre usa preco_network (independente de moeda).
 */
function colPrecoMoeda($moeda, $bonificacao = false) {
    if ($bonificacao) return 't.preco_network';
    switch (strtoupper((string)$moeda)) {
        case 'USD': return 't.preco_dolar';
        case 'EUR': return 't.preco_euro';
        default:    return 't.preco_padrao';
    }
}

function flash($type, $msg) {
    $_SESSION['flash'] = ['type' => $type, 'msg' => $msg];
}

function getFlash() {
    $f = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $f;
}

/**
 * Retorna o IP real do cliente, considerando proxies/balanceadores.
 */
function ipCliente() {
    foreach (['HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP'] as $h) {
        if (!empty($_SERVER[$h])) {
            $ip = trim(explode(',', $_SERVER[$h])[0]); // primeiro IP da cadeia
            if (filter_var($ip, FILTER_VALIDATE_IP)) return $ip;
        }
    }
    return $_SERVER['REMOTE_ADDR'] ?? '';
}

/**
 * Mascara um telefone para exibição, deixando visíveis apenas os 2 últimos dígitos.
 * Ex.: (11) 99982-5523 -> (••) •••••-••23
 */
function mascararTelefone($tel) {
    $d = preg_replace('/\D+/', '', (string)$tel);
    if (strlen($d) < 2) return '•••••';
    $fim = substr($d, -2);
    return str_repeat('•', max(0, strlen($d) - 2)) . $fim;
}

/**
 * Envia um código de verificação por WhatsApp para o número informado.
 *
 * Ponto único de integração com a API de WhatsApp. Hoje registra o envio em
 * `whatsapp_logs` (e em logs/whatsapp.log) para funcionar em ambiente sem
 * provedor. Para ativar de verdade (WhatsApp Cloud API da Meta, Twilio,
 * Z-API, etc.), implemente a chamada HTTP no bloco indicado e retorne
 * true/false conforme o resultado.
 *
 * @return bool true se o envio foi aceito.
 */
function enviarWhatsappCodigo($telefone, string $codigo, ?int $usuarioId = null): bool {
    $destino = preg_replace('/\D+/', '', (string)$telefone);
    if (strlen($destino) < 10) return false; // número inválido
    // Normaliza para padrão internacional do Brasil (55 + DDD + número)
    $destinoIntl = (strpos($destino, '55') === 0 && strlen($destino) >= 12) ? $destino : '55' . $destino;

    $mensagem = "Sis_Ped: seu codigo de verificacao de acesso e {$codigo}. "
              . "Valido por " . (WHATSAPP_CODIGO_VALIDADE / 60) . " minutos. Nao compartilhe.";

    $ok = false;
    try {
        // ───────────────────────────────────────────────────────────────
        // INTEGRAÇÃO COM A API DE WHATSAPP (substituir pelo provedor real)
        // Remetente configurado: WHATSAPP_REMETENTE (= '11 99982-5523').
        // Ex. (WhatsApp Cloud API):
        //   $ch = curl_init("https://graph.facebook.com/v20.0/{PHONE_NUMBER_ID}/messages");
        //   curl_setopt_array($ch, [
        //     CURLOPT_RETURNTRANSFER => true,
        //     CURLOPT_POST => true,
        //     CURLOPT_HTTPHEADER => ["Authorization: Bearer {TOKEN}", "Content-Type: application/json"],
        //     CURLOPT_POSTFIELDS => json_encode([
        //       "messaging_product" => "whatsapp",
        //       "to" => $destinoIntl,
        //       "type" => "text",
        //       "text" => ["body" => $mensagem],
        //     ]),
        //   ]);
        //   $resp = curl_exec($ch); $http = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
        //   $ok = ($http >= 200 && $http < 300);
        // Enquanto não há provedor, consideramos o envio aceito e registramos
        // o código no log para permitir o teste do fluxo em desenvolvimento.
        // ───────────────────────────────────────────────────────────────
        $ok = true;

        $logDir = __DIR__ . '/logs';
        if (!is_dir($logDir)) @mkdir($logDir, 0775, true);
        @file_put_contents(
            $logDir . '/whatsapp.log',
            date('Y-m-d H:i:s') . " | de " . WHATSAPP_REMETENTE . " | para {$destinoIntl} | {$mensagem}" . PHP_EOL,
            FILE_APPEND
        );
    } catch (\Throwable $e) {
        $ok = false;
    }

    try {
        db()->prepare('INSERT INTO whatsapp_logs (usuario_id,destino,remetente,mensagem,ip_origem,status) VALUES (?,?,?,?,?,?)')
            ->execute([$usuarioId, $destinoIntl, WHATSAPP_REMETENTE, $mensagem, ipCliente(), $ok ? 'enviado' : 'falha']);
    } catch (PDOException $e) {}

    return $ok;
}

function simboloMoeda($moeda) {
    switch (strtoupper((string)$moeda)) {
        case 'USD': return 'US$';
        case 'EUR': return '€';
        default:    return 'R$';
    }
}

/**
 * Moeda "corrente" da requisição. Páginas que exibem um único pedido podem
 * chamar moedaCorrente('USD') uma vez para que todos os moedaBR() seguintes
 * usem o símbolo correto sem precisar passar a moeda em cada chamada.
 */
function moedaCorrente($set = null) {
    static $cur = 'BRL';
    if ($set !== null) $cur = strtoupper((string)$set) ?: 'BRL';
    return $cur;
}

/**
 * Número formatado conforme o idioma (spec pedidos/i18n-spec.md#formatacao): cliente EN → 1,234.56;
 * PT, ES e todo o admin → 1.234,56 (idiomaAtual() é 'pt' para quem não é cliente).
 */
function numCli($v, int $dec = 2): string {
    return idiomaAtual() === 'en' ? number_format((float)$v, $dec, '.', ',') : number_format((float)$v, $dec, ',', '.');
}

/** Percentual com até 2 casas, sem zeros à direita (5 → "5", 2,5 → "2,5" / "2.5"), conforme o idioma. */
function pctCli($v): string {
    $sep = idiomaAtual() === 'en' ? '.' : ',';
    return rtrim(rtrim(numCli($v, 2), '0'), $sep);
}

/** Locale para formatação em JavaScript (toLocaleString). */
function localeNumero(): string {
    return idiomaAtual() === 'en' ? 'en-US' : 'pt-BR';
}

function moedaBR($v, $moeda = null) {
    return simboloMoeda($moeda ?? moedaCorrente()) . ' ' . numCli($v, 2);
}

/** Data conforme o idioma: dd/mm/aaaa; cliente EN → "11 Dec 2026" (sem ambiguidade entre dia e mês). */
function dataBR($d) {
    if (!$d) return '-';
    return date(idiomaAtual() === 'en' ? 'd M Y' : 'd/m/Y', strtotime($d));
}

/** Data e hora conforme o idioma: dd/mm/aaaa HH:MM; cliente EN → "11 Dec 2026 14:30". */
function dataHoraBR($d = null) {
    $ts = $d === null ? time() : strtotime($d);
    if (!$ts) return '-';
    return date(idiomaAtual() === 'en' ? 'd M Y H:i' : 'd/m/Y H:i', $ts);
}

/**
 * Nome do produto para o CLIENTE logado: desc_cliente_{idioma} do cadastro quando preenchido; senão o nome
 * recebido (gravado no pedido / descricao_pt). Para usuários internos devolve o nome recebido, sem mudança.
 * Spec pedidos/i18n-spec.md#produto.
 */
function nomeProdutoCliente($produtoId, $nome): string {
    static $mapa = null;
    $u = usuario();
    if (!$u || ($u['tipo'] ?? '') !== 'cliente') return (string)$nome;
    if ($mapa === null) {
        $col = 'desc_cliente_' . idiomaAtual(); // pt|en|es (valores fixos)
        $mapa = [];
        foreach (db()->query("SELECT id, $col AS n FROM produtos WHERE $col IS NOT NULL AND TRIM($col) <> ''")->fetchAll() as $r) {
            $mapa[(int)$r['id']] = trim($r['n']);
        }
    }
    return $mapa[(int)$produtoId] ?? (string)$nome;
}

function statusBadge($s) {
    $map = [
        'comercial'   => ['primary',   'Aguardando Comercial'],
        'financeiro'  => ['warning',   'Aguardando Financeiro'],
        'faturamento' => ['info',      'Aguardando Faturamento'],
        'faturado'    => ['success',   'Faturado'],
        'cancelado'   => ['danger',    'Cancelado'],
        'reprovado'   => ['danger',    'Cancelado'],
        'ativo'       => ['success',   'Ativo'],
        'inativo'     => ['secondary', 'Inativo'],
        'aberto'      => ['warning',   'Aberto'],
        'pago'        => ['success',   'Pago'],
        'vencido'     => ['danger',    'Vencido'],
        'aprovado'    => ['success',   'Aprovado'],
        'pendente'    => ['secondary', 'Pendente'],
    ];
    [$cls, $label] = $map[$s] ?? ['secondary', ucfirst($s)];
    return '<span class="badge bg-' . $cls . '">' . e(t($label)) . '</span>';
}

/**
 * Carrega todas as campanhas agrupadas por código, já com suas condições (E).
 * @return array  codigo => ['rows'=>[...campanhas], 'conds'=>[...campanha_condicoes]]
 */
/**
 * Filtro SQL das campanhas que participam da avaliação: ativas e dentro do período
 * de vigência (data_inicio/data_fim NULL = sem limite). $alias = alias da tabela campanhas.
 */
function campanhaVigenteSql(string $alias = '', ?string $data = null): string {
    $p = $alias !== '' ? $alias . '.' : '';
    // $data = data de referência da vigência (ex.: data do pedido); sem ela, hoje.
    $hoje = ($data !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $data)) ? $data : date('Y-m-d');
    return "COALESCE({$p}ativo,1) = 1 AND ({$p}data_inicio IS NULL OR {$p}data_inicio <= '$hoje') AND ({$p}data_fim IS NULL OR {$p}data_fim >= '$hoje')";
}

function campanhasAgrupadas(?string $dataRef = null, array $incluirInativas = []): array {
    // Só campanhas ativas e vigentes (em $dataRef; sem ela, hoje) participam da avaliação (ativo ausente = legado = ativo).
    // $incluirInativas = códigos de campanhas DESATIVADAS que entram mesmo assim (ainda respeitando as datas de vigência)
    // — usado no relatório de margem quando o Obs do pedido no A&M cita a campanha (margemSepararCampanha()).
    $where = campanhaVigenteSql('', $dataRef);
    $params = [];
    if ($incluirInativas) {
        $ref = ($dataRef !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dataRef)) ? $dataRef : date('Y-m-d');
        $where = "($where) OR (codigo_campanha IN (" . implode(',', array_fill(0, count($incluirInativas), '?')) . ")"
               . " AND (data_inicio IS NULL OR data_inicio <= '$ref') AND (data_fim IS NULL OR data_fim >= '$ref'))";
        $params = array_values($incluirInativas);
    }
    try { $st = db()->prepare('SELECT * FROM campanhas WHERE ' . $where); $st->execute($params); $rows = $st->fetchAll(); }
    catch (PDOException $e) { $rows = db()->query("SELECT * FROM campanhas")->fetchAll(); }
    $conds = [];
    try {
        $conds = db()->query("SELECT codigo_campanha, criterio_tipo, criterio_valor, quantidade, criterio_modo, valor_min,
                                     cond_linha, cond_grupo, cond_subgrupo, cond_produto_id
                              FROM campanha_condicoes ORDER BY id")->fetchAll();
    } catch (PDOException $e) {
        try {
            $conds = db()->query("SELECT codigo_campanha, criterio_tipo, criterio_valor, quantidade, criterio_modo, valor_min
                                  FROM campanha_condicoes")->fetchAll();
        } catch (PDOException $e2) {
            try { $conds = db()->query("SELECT codigo_campanha, criterio_tipo, criterio_valor, quantidade FROM campanha_condicoes")->fetchAll(); }
            catch (PDOException $e3) { $conds = []; }
        }
    }

    $g = [];
    foreach ($rows as $r) $g[$r['codigo_campanha']]['rows'][] = $r;
    foreach ($g as $k => &$v) $v['conds'] = [];
    unset($v);
    foreach ($conds as $c) if (isset($g[$c['codigo_campanha']])) $g[$c['codigo_campanha']]['conds'][] = $c;
    return $g;
}

/**
 * Alvos onde o desconto da campanha incide. Usa os alvos explícitos de
 * campanha_desconto_alvo se houver; senão, devolve os grupos do gatilho.
 * @param array $gruposAlvo  fallback ['tipo','valor']
 * @return array  [['tipo','valor'], ...]  (formato consumido por itemBateGruposAlvo)
 */
function alvosDescontoCampanha(string $codigo, array $gruposAlvo): array {
    try {
        $st = db()->prepare("SELECT alvo_tipo, alvo_valor, alvo_linha, alvo_grupo, alvo_subgrupo, alvo_produto_id, desconto
                              FROM campanha_desconto_alvo WHERE codigo_campanha = ?");
        $st->execute([$codigo]);
        $alvos = array_map(fn($a) => alvoFiltro($a), $st->fetchAll());
        if ($alvos) return $alvos;
    } catch (PDOException $e) {
        try {
            $st = db()->prepare("SELECT alvo_tipo, alvo_valor FROM campanha_desconto_alvo WHERE codigo_campanha = ?");
            $st->execute([$codigo]);
            $alvos = array_map(fn($a) => ['tipo' => $a['alvo_tipo'], 'valor' => trim($a['alvo_valor'])], $st->fetchAll());
            if ($alvos) return $alvos;
        } catch (PDOException $e2) { /* tabela ainda não existe */ }
    }
    return $gruposAlvo;
}

/**
 * Constrói o contexto de avaliação de campanhas a partir dos itens de uma venda.
 * Cada item: ['produto_id','qtd','linha','grupo','subgrupo','preco'(unit, opcional)].
 */
function ctxCampanha(array $itensVenda, int $canalVendaId, int $clienteId = 0): array {
    $totL = $totG = $totS = $totProd = []; $valorTotal = 0.0;
    $valL = $valG = $valS = $valProd = [];
    $itens = [];
    foreach ($itensVenda as $it) {
        $q = (int)($it['qtd'] ?? 0); if ($q <= 0) continue;
        $preco = (float)($it['preco'] ?? 0);
        $val   = $q * $preco;
        $pid = (int)($it['produto_id'] ?? 0);
        $l = trim($it['linha'] ?? ''); $g = trim($it['grupo'] ?? ''); $s = trim($it['subgrupo'] ?? '');
        if ($pid) { $totProd[$pid] = ($totProd[$pid] ?? 0) + $q; $valProd[$pid] = ($valProd[$pid] ?? 0) + $val; }
        if ($l) { $totL[$l] = ($totL[$l] ?? 0) + $q; $valL[$l] = ($valL[$l] ?? 0) + $val; }
        if ($g) { $totG[$g] = ($totG[$g] ?? 0) + $q; $valG[$g] = ($valG[$g] ?? 0) + $val; }
        if ($s) { $totS[$s] = ($totS[$s] ?? 0) + $q; $valS[$s] = ($valS[$s] ?? 0) + $val; }
        $valorTotal += $val;
        // item normalizado para avaliar condições compostas (linha E grupo E ...)
        $itens[] = ['id' => $pid, 'qtd' => $q, 'linha' => $l, 'grupo' => $g, 'subgrupo' => $s, 'valor' => $val];
    }
    return [
        'totaisLinha'    => $totL,
        'totaisGrupo'    => $totG,
        'totaisSubgrupo' => $totS,
        'qtdPorProduto'  => $totProd,
        'valoresLinha'    => $valL,
        'valoresGrupo'    => $valG,
        'valoresSubgrupo' => $valS,
        'valorPorProduto' => $valProd,
        'valorTotal'     => $valorTotal,
        'itens'          => $itens,
        'canalVendaId'   => $canalVendaId,
        'clienteId'      => $clienteId,
    ];
}

/**
 * Clientes específicos das campanhas com aplicação "clientes" (cache por requisição).
 * @return array codigo_campanha => [cliente_id => true]
 */
function campanhasClientes(): array {
    static $cache = null;
    if ($cache !== null) return $cache;
    $cache = [];
    try {
        foreach (db()->query('SELECT codigo_campanha, cliente_id FROM campanha_clientes')->fetchAll() as $r) {
            $cache[$r['codigo_campanha']][(int)$r['cliente_id']] = true;
        }
    } catch (PDOException $e) { /* tabela ainda não existe */ }
    return $cache;
}

/**
 * Canais de venda das campanhas (cache por requisição).
 * @return array codigo_campanha => [canal_venda_id, ...]
 */
function campanhasCanais(): array {
    static $cache = null;
    if ($cache !== null) return $cache;
    $cache = [];
    try {
        foreach (db()->query('SELECT codigo_campanha, canal_venda_id FROM campanha_canais ORDER BY id')->fetchAll() as $r) {
            $cache[$r['codigo_campanha']][] = (int)$r['canal_venda_id'];
        }
    } catch (PDOException $e) { /* tabela ainda não existe */ }
    return $cache;
}

/**
 * Canais de venda a que a campanha se aplica ([] = todos). Campanhas antigas, sem linhas em
 * campanha_canais, usam o canal único de campanhas.canal_venda_id.
 */
function campanhaCanaisIds(array $row): array {
    $canais = campanhasCanais()[$row['codigo_campanha'] ?? ''] ?? [];
    if (!$canais && (int)($row['canal_venda_id'] ?? 0)) $canais = [(int)$row['canal_venda_id']];
    return $canais;
}

/**
 * A campanha vale para este pedido? Aplicação "clientes": só os clientes listados (o canal
 * não importa); aplicação "canal": sem canal = todos, com canais = só clientes desses canais.
 */
function campanhaValeParaCliente(array $row, int $canalVendaId, int $clienteId): bool {
    if (($row['aplicacao'] ?? 'canal') === 'clientes') {
        return $clienteId > 0 && isset(campanhasClientes()[$row['codigo_campanha'] ?? ''][$clienteId]);
    }
    $canais = campanhaCanaisIds($row);
    return !$canais || in_array($canalVendaId, $canais, true);
}

/**
 * Mínimo TOTAL das condições da campanha: ['modo'=>'quantidade'|'valor','min'=>float] ou null.
 */
function campanhaTotalCond(array $rows): ?array {
    $modo = $rows[0]['cond_total_modo'] ?? null;
    $min  = (float)($rows[0]['cond_total_min'] ?? 0);
    if (!in_array($modo, ['quantidade', 'valor'], true) || $min <= 0) return null;
    return ['modo' => $modo, 'min' => $min];
}

/**
 * Faixas 2..N das campanhas com desconto escalonado (cache por requisição).
 * @return array codigo => [faixa => ['pct'=>float,'total_min'=>?float,'mins'=>[cond_idx=>float]]]
 */
function campanhasFaixas(): array {
    static $cache = null;
    if ($cache !== null) return $cache;
    $cache = [];
    try {
        foreach (db()->query("SELECT codigo_campanha, faixa, percentual, total_min FROM campanha_faixas ORDER BY faixa")->fetchAll() as $f) {
            $cache[$f['codigo_campanha']][(int)$f['faixa']] = [
                'pct' => (float)$f['percentual'],
                'total_min' => $f['total_min'] !== null ? (float)$f['total_min'] : null,
                'mins' => [],
            ];
        }
        foreach (db()->query("SELECT codigo_campanha, faixa, cond_idx, minimo FROM campanha_faixa_minimos")->fetchAll() as $m) {
            if (isset($cache[$m['codigo_campanha']][(int)$m['faixa']])) {
                $cache[$m['codigo_campanha']][(int)$m['faixa']]['mins'][(int)$m['cond_idx']] = (float)$m['minimo'];
            }
        }
    } catch (PDOException $e) { $cache = []; }
    return $cache;
}

/**
 * Níveis (faixas) de uma campanha: a faixa 1 é a campanha como cadastrada; as faixas 2..N
 * trocam os mínimos das condições, o mínimo total e o %. Campanha sem faixas = 1 nível.
 * @return array [['faixa'=>int,'pct'=>float,'rows'=>[...],'conds'=>[...]], ...] (faixa 1 primeiro)
 */
function campanhaNiveisFaixa(string $code, array $rows, array $conds): array {
    $niveis = [['faixa' => 1, 'pct' => (float)($rows[0]['desconto'] ?? 0), 'rows' => $rows, 'conds' => $conds]];
    if (($rows[0]['desconto_modo'] ?? 'fixo') !== 'faixas') return $niveis;
    foreach (campanhasFaixas()[$code] ?? [] as $k => $fx) {
        $r = $rows; $c = array_values($conds);
        if ($fx['total_min'] !== null) $r[0]['cond_total_min'] = $fx['total_min'];
        foreach ($c as $i => &$cd) {
            if (!array_key_exists($i, $fx['mins'])) continue;
            if (($cd['criterio_modo'] ?? 'quantidade') === 'valor') $cd['valor_min'] = $fx['mins'][$i];
            else $cd['quantidade'] = (int)$fx['mins'][$i];
        }
        unset($cd);
        $niveis[] = ['faixa' => $k, 'pct' => $fx['pct'], 'rows' => $r, 'conds' => $c];
    }
    return $niveis;
}

/**
 * Faixas de uma campanha no formato usado pelo JS das telas de pedido.
 * @param array  $condsJs condições já no formato JS ([..., 'modo','qtd','valorMin']), na ordem da campanha
 * @param ?array $total   mínimo total da faixa 1 (campanhaTotalCond) ou null
 * @return array|null [['faixa'=>1,'pct'=>..,'total'=>..,'conds'=>[...]], ...] ou null se a campanha não usa faixas
 */
function campanhaNiveisJs(string $code, array $row, array $condsJs, ?array $total): ?array {
    if (($row['tipo'] ?? 'desconto') !== 'desconto' || ($row['desconto_modo'] ?? 'fixo') !== 'faixas') return null;
    $condsJs = array_values($condsJs);
    $niveis = [['faixa' => 1, 'pct' => (float)$row['desconto'], 'total' => $total, 'conds' => $condsJs]];
    foreach (campanhasFaixas()[$code] ?? [] as $k => $fx) {
        $c = $condsJs;
        foreach ($c as $i => &$cd) {
            if (!array_key_exists($i, $fx['mins'])) continue;
            if (($cd['modo'] ?? 'quantidade') === 'valor') $cd['valorMin'] = $fx['mins'][$i];
            else $cd['qtd'] = (int)$fx['mins'][$i];
        }
        unset($cd);
        $t = $total && $fx['total_min'] !== null ? ['modo' => $total['modo'], 'min' => $fx['total_min']] : $total;
        $niveis[] = ['faixa' => $k, 'pct' => $fx['pct'], 'total' => $t, 'conds' => $c];
    }
    return $niveis;
}

/**
 * Maior faixa atingida de uma campanha (de cima para baixo). Sem faixas = a própria campanha.
 * @return array|null ['faixa','pct','rows','conds','trigger'=>avaliarCampanhaTrigger()] ou null
 */
function campanhaFaixaAtingida(string $code, array $rows, array $conds, array $ctx): ?array {
    foreach (array_reverse(campanhaNiveisFaixa($code, $rows, $conds)) as $nv) {
        $r = avaliarCampanhaTrigger($nv['rows'], $nv['conds'], $ctx);
        if ($r['acionada']) return $nv + ['trigger' => $r];
    }
    return null;
}

/** Soma qtd ou valor dos itens do contexto que batem em QUALQUER um dos filtros (sem contar em dobro). */
function campanhaSomaFiltros(array $itens, array $filtros, string $criterio): float {
    $tot = 0.0;
    foreach ($itens as $it) {
        foreach ($filtros as $f) {
            if (itemMatchFiltro($it, $f)) { $tot += $criterio === 'valor' ? (float)$it['valor'] : (int)$it['qtd']; break; }
        }
    }
    return $tot;
}

/**
 * Regra "mesmas quantidades" da campanha: true se a campanha não a usa ou se todas as
 * quantidades somadas por condição ($qtds) são iguais.
 */
function campanhaQtdsIguais(array $rows, array $qtds): bool {
    if (!(int)($rows[0]['cond_mesma_qtd'] ?? 0) || count($qtds) < 2) return true;
    return count(array_unique($qtds)) === 1;
}

/**
 * Operador entre as condições da campanha: 'E' (todas) ou 'OU' (qualquer uma).
 */
function campanhaOperador(array $rows): string {
    return strtoupper((string)($rows[0]['cond_operador'] ?? 'E')) === 'OU' ? 'OU' : 'E';
}

/**
 * Avalia o gatilho de UMA campanha contra o contexto da venda.
 * Novo modelo (tem condições): conforme o operador da campanha, TODAS (E) ou
 * QUALQUER UMA (OU) das condições precisa ser atingida. No OU, o multiplicador
 * é o maior entre as condições atingidas e só elas viram grupos-alvo.
 * Condição com mínimo 0 é só filtro (conta para o mínimo total, sem exigência própria).
 * Mínimo TOTAL (opcional): soma dos itens de todas as condições; é exigido além do E/OU.
 * Mesmas quantidades (cond_mesma_qtd, só no E): além dos mínimos, todas as condições
 * precisam somar exatamente a mesma quantidade no pedido.
 * Cada condição pode exigir uma quantidade mínima OU um valor mínimo (somado
 * dentro da própria categoria/produto da condição). Modelo legado (sem
 * condições): produtos somados / categoria, como historicamente.
 *
 * @return array ['acionada'=>bool, 'mult'=>int, 'gruposAlvo'=>[['tipo','valor'],...]]
 */
function avaliarCampanhaTrigger(array $rows, array $conds, array $ctx): array {
    $vazio = ['acionada' => false, 'mult' => 0, 'gruposAlvo' => []];
    if (!$rows) return $vazio;
    if (!campanhaValeParaCliente($rows[0], (int)($ctx['canalVendaId'] ?? 0), (int)($ctx['clienteId'] ?? 0))) return $vazio;

    // ---- Novo modelo: condições combinadas (E); cada condição é um filtro
    //      composto (linha E grupo E subgrupo E produto) com mínimo por qtd OU valor ----
    if ($conds) {
        $itens = $ctx['itens'] ?? [];
        $ou = campanhaOperador($rows) === 'OU';
        $temMinimo = false;
        $gruposAlvo = [];
        $gruposAtingidos = [];
        $allMet = true;
        $minMult = PHP_INT_MAX;
        $maxMult = 0;
        $qtdsCond = [];
        foreach ($conds as $c) {
            $f = condFiltro($c);
            if (!filtroValido($f)) { $allMet = false; continue; }
            $gruposAlvo[] = $f;
            // Soma qtd/valor dos itens que satisfazem TODO o filtro da condição
            $totQ = 0; $totV = 0.0;
            foreach ($itens as $it) {
                if (!itemMatchFiltro($it, $f)) continue;
                $totQ += (int)$it['qtd']; $totV += (float)$it['valor'];
            }
            $qtdsCond[] = $totQ;
            $m = 0;
            $ehValor = ($c['criterio_modo'] ?? 'quantidade') === 'valor';
            $minCond = $ehValor ? (float)($c['valor_min'] ?? 0) : (int)$c['quantidade'];
            if ($minCond <= 0) { $gruposAtingidos[] = $f; continue; }   // só filtro (vale o mínimo total)
            $temMinimo = true;
            if ($ehValor) {
                if ($totV >= $minCond) $m = (int)floor($totV / $minCond);
            } else {
                if ($totQ >= $minCond) $m = intdiv($totQ, (int)$minCond);
            }
            if ($m >= 1) {
                $minMult = min($minMult, $m);
                $maxMult = max($maxMult, $m);
                $gruposAtingidos[] = $f;
            } else {
                $allMet = false;
            }
        }
        // Mínimo total (soma dos itens de todas as condições)
        $multTotal = PHP_INT_MAX;
        $total = campanhaTotalCond($rows);
        if ($total) {
            $soma = campanhaSomaFiltros($itens, $gruposAlvo, $total['modo']);
            if ($soma + 0.0001 < $total['min']) return ['acionada' => false, 'mult' => 0, 'gruposAlvo' => $gruposAlvo];
            $multTotal = (int)floor(($soma + 0.0001) / $total['min']);
        } elseif (!$temMinimo) {
            return ['acionada' => false, 'mult' => 0, 'gruposAlvo' => $gruposAlvo];   // sem nenhum mínimo
        }
        if (!$gruposAlvo) return ['acionada' => false, 'mult' => 0, 'gruposAlvo' => []];
        if ($ou) {
            if ($temMinimo && $maxMult < 1) return ['acionada' => false, 'mult' => 0, 'gruposAlvo' => $gruposAlvo];
            $mult = min($temMinimo ? $maxMult : PHP_INT_MAX, $multTotal);
            return ['acionada' => true, 'mult' => $mult, 'gruposAlvo' => $gruposAtingidos];
        }
        if ($allMet && !campanhaQtdsIguais($rows, $qtdsCond)) $allMet = false;
        if ($allMet) {
            $mult = min($minMult, $multTotal);
            if ($mult >= 1) return ['acionada' => true, 'mult' => $mult, 'gruposAlvo' => $gruposAlvo];
        }
        return ['acionada' => false, 'mult' => 0, 'gruposAlvo' => $gruposAlvo];
    }

    // ---- Modelo legado ----
    $min = (int)($rows[0]['quantidade'] ?? 0);
    if ($min <= 0) return $vazio;
    $prodIds = array_values(array_unique(array_filter(array_map(fn($r) => (int)$r['produto_id'], $rows))));
    if ($prodIds) {
        $qtdRef = 0;
        foreach ($prodIds as $pid) $qtdRef += $ctx['qtdPorProduto'][$pid] ?? 0;
        if ($qtdRef < $min) return $vazio;
        $ga = array_map(fn($pid) => ['tipo' => 'produto', 'valor' => $pid], $prodIds);
        return ['acionada' => true, 'mult' => intdiv($qtdRef, $min), 'gruposAlvo' => $ga];
    }
    $mult = 0; $ga = [];
    foreach ($rows as $r) {
        $cL = trim(preg_replace('/\d+/', '', $r['linha']    ?? ''));
        $cG = trim(preg_replace('/\d+/', '', $r['grupo']    ?? ''));
        $cS = trim(preg_replace('/\d+/', '', $r['subgrupo'] ?? ''));
        if ($cL)      { $t = $ctx['totaisLinha'][$cL]    ?? 0; $crit = ['tipo' => 'linha',    'valor' => $cL]; }
        elseif ($cG)  { $t = $ctx['totaisGrupo'][$cG]    ?? 0; $crit = ['tipo' => 'grupo',    'valor' => $cG]; }
        elseif ($cS)  { $t = $ctx['totaisSubgrupo'][$cS] ?? 0; $crit = ['tipo' => 'subgrupo', 'valor' => $cS]; }
        else continue;
        if ($t >= $min) { $mult = max($mult, intdiv($t, $min)); $ga[] = $crit; }
    }
    if ($mult >= 1) return ['acionada' => true, 'mult' => $mult, 'gruposAlvo' => $ga];
    return $vazio;
}

/**
 * Filtro composto de uma condição: ['linha','grupo','subgrupo','produto'] (cada um
 * opcional). Usa as colunas cond_* novas; cai para criterio_tipo/criterio_valor (legado).
 */
function condFiltro(array $c): array {
    $f = [
        'linha'    => isset($c['cond_linha'])    && trim($c['cond_linha'])    !== '' ? trim($c['cond_linha'])    : null,
        'grupo'    => isset($c['cond_grupo'])    && trim($c['cond_grupo'])    !== '' ? trim($c['cond_grupo'])    : null,
        'subgrupo' => isset($c['cond_subgrupo']) && trim($c['cond_subgrupo']) !== '' ? trim($c['cond_subgrupo']) : null,
        'produto'  => !empty($c['cond_produto_id']) ? (int)$c['cond_produto_id'] : null,
    ];
    if (!filtroValido($f)) {  // legado (sem colunas cond_*): usa criterio único
        $tipo = $c['criterio_tipo'] ?? ''; $val = trim($c['criterio_valor'] ?? '');
        if ($tipo === 'produto') $f['produto'] = (int)$val;
        elseif (in_array($tipo, ['linha', 'grupo', 'subgrupo'], true)) $f[$tipo] = $val;
    }
    return $f;
}

/**
 * Filtro composto de um alvo de desconto: ['linha','grupo','subgrupo','produto'] (cada um
 * opcional). Usa as colunas alvo_* novas; cai para alvo_tipo/alvo_valor (legado, critério único).
 */
function alvoFiltro(array $a): array {
    $f = [
        'linha'    => isset($a['alvo_linha'])    && trim($a['alvo_linha'])    !== '' ? trim($a['alvo_linha'])    : null,
        'grupo'    => isset($a['alvo_grupo'])    && trim($a['alvo_grupo'])    !== '' ? trim($a['alvo_grupo'])    : null,
        'subgrupo' => isset($a['alvo_subgrupo']) && trim($a['alvo_subgrupo']) !== '' ? trim($a['alvo_subgrupo']) : null,
        'produto'  => !empty($a['alvo_produto_id']) ? (int)$a['alvo_produto_id'] : null,
    ];
    if (!filtroValido($f)) {  // legado (sem colunas alvo_*): usa tipo/valor único
        $tipo = $a['alvo_tipo'] ?? ''; $val = trim($a['alvo_valor'] ?? '');
        if ($tipo === 'produto') $f['produto'] = (int)$val;
        elseif (in_array($tipo, ['linha', 'grupo', 'subgrupo'], true)) $f[$tipo] = $val;
    }
    // % próprio do alvo (null = usa o % padrão da campanha)
    $f['desconto'] = isset($a['desconto']) && $a['desconto'] !== null && $a['desconto'] !== '' ? (float)$a['desconto'] : null;
    return $f;
}

/** Normaliza um alvo {tipo,valor} (legado) OU filtro composto para o formato de filtro. */
function alvoParaFiltro(array $a): array {
    if (isset($a['tipo'])) {
        $f = ['linha' => null, 'grupo' => null, 'subgrupo' => null, 'produto' => null];
        if ($a['tipo'] === 'produto') $f['produto'] = (int)$a['valor'];
        elseif (in_array($a['tipo'], ['linha', 'grupo', 'subgrupo'], true)) $f[$a['tipo']] = trim($a['valor']);
        return $f;
    }
    return [
        'linha'    => isset($a['linha'])    && $a['linha']    !== '' ? trim($a['linha'])    : null,
        'grupo'    => isset($a['grupo'])    && $a['grupo']    !== '' ? trim($a['grupo'])    : null,
        'subgrupo' => isset($a['subgrupo']) && $a['subgrupo'] !== '' ? trim($a['subgrupo']) : null,
        'produto'  => !empty($a['produto']) ? (int)$a['produto'] : null,
    ];
}

/** Um filtro é válido se ao menos um campo está definido. */
function filtroValido(array $f): bool {
    return $f['linha'] !== null || $f['grupo'] !== null || $f['subgrupo'] !== null || $f['produto'] !== null;
}

/** Item satisfaz TODOS os campos definidos do filtro (E). O id do produto pode vir como 'id' ou 'produto_id'. */
function itemMatchFiltro(array $prod, array $f): bool {
    if (!filtroValido($f)) return false;
    $pid = (int)($prod['produto_id'] ?? $prod['id'] ?? 0);
    if ($f['produto']  !== null && $pid !== $f['produto']) return false;
    if ($f['linha']    !== null && trim($prod['linha']    ?? '') !== $f['linha'])    return false;
    if ($f['grupo']    !== null && trim($prod['grupo']    ?? '') !== $f['grupo'])    return false;
    if ($f['subgrupo'] !== null && trim($prod['subgrupo'] ?? '') !== $f['subgrupo']) return false;
    return true;
}

/** Indica se um produto bate em algum alvo (filtro composto ou critério legado). */
function itemBateGruposAlvo(array $prod, array $gruposAlvo): bool {
    foreach ($gruposAlvo as $ga) {
        if (itemMatchFiltro($prod, alvoParaFiltro($ga))) return true;
    }
    return false;
}

/** Rótulo legível de um filtro composto (linha · grupo · subgrupo · produto). */
function rotuloFiltro(array $f, array $prodNome = []): string {
    $parts = [];
    if (!empty($f['linha']))    $parts[] = 'Linha '    . $f['linha'];
    if (!empty($f['grupo']))    $parts[] = 'Grupo '    . $f['grupo'];
    if (!empty($f['subgrupo'])) $parts[] = 'Subgrupo ' . $f['subgrupo'];
    if (!empty($f['produto']))  $parts[] = 'Produto '  . ($prodNome[(int)$f['produto']] ?? ('#' . $f['produto']));
    return implode(' · ', $parts);
}

/**
 * Resumo das campanhas ATINGIDAS por um contexto de venda (para exibição em
 * telas de pedido — cliente e admin). Reúne desconto/bônus, alvos e detalhe do
 * gatilho de cada campanha acionada.
 * @return array [['codigo','tipo','desconto','bonus'=>[],'alvo','detalhe','mult'], ...]
 */
function campanhasAtingidasResumo(array $ctxCamp): array {
    $prodNome = [];
    foreach (db()->query('SELECT id, codigo_produto, descricao_pt FROM produtos')->fetchAll() as $p) {
        $prodNome[(int)$p['id']] = nomeProdutoCliente($p['id'], $p['descricao_pt'] ?: $p['codigo_produto']);
    }
    $bonifMap = [];
    foreach (db()->query("SELECT cb.codigo_campanha, cb.quantidade, cb.produto_id, p.descricao_pt, p.codigo_produto
        FROM campanha_bonificacao cb JOIN produtos p ON p.id = cb.produto_id ORDER BY cb.id")->fetchAll() as $b) {
        $bonifMap[$b['codigo_campanha']][] = (int)$b['quantidade'] . 'x ' . nomeProdutoCliente($b['produto_id'], $b['descricao_pt'] ?: $b['codigo_produto']);
    }

    $itens = $ctxCamp['itens'] ?? [];
    $out = [];
    foreach (campanhasAgrupadas() as $code => $g) {
        $rows = $g['rows']; $conds = $g['conds'];
        $res  = avaliarCampanhaTrigger($rows, $conds, $ctxCamp);
        if (!$res['acionada']) continue;

        $alvos = [];
        foreach ($res['gruposAlvo'] as $ga) $alvos[] = rotuloFiltro(alvoParaFiltro($ga), $prodNome);

        $nivel = null;
        if ($conds && ($rows[0]['tipo'] ?? 'desconto') === 'desconto' && ($rows[0]['desconto_modo'] ?? 'fixo') === 'faixas') {
            $nivel = campanhaFaixaAtingida((string)$code, $rows, $conds, $ctxCamp);
            if ($nivel) { $rows = $nivel['rows']; $conds = $nivel['conds']; }
        }
        if ($conds) {
            $partes = [];
            foreach ($conds as $c) {
                $f = condFiltro($c);
                $tq = 0; $tv = 0.0;
                foreach ($itens as $it) { if (itemMatchFiltro($it, $f)) { $tq += (int)$it['qtd']; $tv += (float)$it['valor']; } }
                $partes[] = ($c['criterio_modo'] ?? 'quantidade') === 'valor'
                    ? rotuloFiltro($f, $prodNome) . ': ' . moedaBR($tv) . '/' . moedaBR((float)($c['valor_min'] ?? 0))
                    : rotuloFiltro($f, $prodNome) . ': ' . $tq . '/' . (int)$c['quantidade'] . ' un.';
            }
            $detalhe = implode(' · ' . campanhaOperador($rows) . ' · ', $partes);
            if ($tot = campanhaTotalCond($rows)) {
                $fs = array_values(array_filter(array_map('condFiltro', $conds), 'filtroValido'));
                $sm = campanhaSomaFiltros($itens, $fs, $tot['modo']);
                $detalhe .= ' · Total: ' . ($tot['modo'] === 'valor' ? moedaBR($sm) . '/' . moedaBR($tot['min']) : (int)$sm . '/' . (int)$tot['min'] . ' un.');
            }
        } else {
            $min = (int)($rows[0]['quantidade'] ?? 0);
            $detalhe = 'atingido ' . ($res['mult'] * $min) . ' un. (mín. ' . $min . ')';
        }

        $descResumo = $nivel ? $nivel['pct'] : (float)$rows[0]['desconto'];
        if ($nivel) $detalhe = 'Faixa ' . $nivel['faixa'] . ' · ' . $detalhe;
        $out[] = [
            'codigo'   => $code,
            'tipo'     => $rows[0]['tipo'] ?? 'desconto',
            'desconto' => $descResumo,
            'bonus'    => $bonifMap[$code] ?? [],
            'alvo'     => implode(', ', array_unique($alvos)),
            'detalhe'  => $detalhe,
            'mult'     => (int)$res['mult'],
        ];
    }
    return $out;
}

/**
 * Campanhas de DESCONTO do NOVO modelo (com condições) que foram acionadas.
 * O modelo legado continua sendo avaliado item a item nas telas de pedido.
 * Cada alvo explícito com % próprio vira uma entrada separada; os alvos sem %
 * próprio (ou os grupos do gatilho, quando não há alvo explícito) usam o % padrão.
 * Desconto por faixas: usa o % da maior faixa atingida (o % por alvo é ignorado).
 * @return array  [['desconto'=>float,'gruposAlvo'=>[['tipo','valor'],...]], ...]
 */
function avaliarCampanhasDescontoAvancadas(array $ctx): array {
    $out = [];
    foreach (campanhasAgrupadas() as $code => $g) {
        if (empty($g['conds'])) continue;                                  // só novo modelo
        if (($g['rows'][0]['tipo'] ?? 'desconto') !== 'desconto') continue;
        $ehFaixas = ($g['rows'][0]['desconto_modo'] ?? 'fixo') === 'faixas';
        // Faixas: vale a MAIOR faixa cujas condições foram atingidas; o % dela vai para os alvos
        $nivel = campanhaFaixaAtingida((string)$code, $g['rows'], $g['conds'], $ctx);
        if (!$nivel) continue;
        $r = $nivel['trigger'];
        $padrao = $nivel['pct'];
        $porPct = [];
        foreach (alvosDescontoCampanha((string)$code, $r['gruposAlvo']) as $ga) {
            $pct = !$ehFaixas && isset($ga['desconto']) && $ga['desconto'] !== null ? (float)$ga['desconto'] : $padrao;
            if ($pct <= 0) continue;
            $porPct[(string)$pct][] = $ga;
        }
        foreach ($porPct as $pct => $grupos) $out[] = ['desconto' => (float)$pct, 'gruposAlvo' => $grupos];
    }
    return $out;
}

/**
 * Cria um pedido bonificado (lote separado, sem cotação).
 * @param array $bonusAcc  produto_id => quantidade
 * @param array $precoById produto_id => preço unitário usado na seleção (na moeda do
 *                         cliente). Quando informado, grava o item com esse preço — o
 *                         MESMO mostrado ao cliente; senão usa o preço Network (bônus
 *                         automático/MA).
 * @return array  itens criados: ['produto_id','descricao','quantidade','pedido_id']
 */
function criarPedidoBonificado(int $clienteId, string $supervisor, string $dataPedido, array $bonusAcc, string $obs, array $precoById = []): array {
    if (!$bonusAcc) return [];
    $lote = uniqid('LB', true);
    $num  = proximoNumeroPedido();
    $moedaCli = db()->prepare('SELECT moeda FROM clientes WHERE id = ?');
    $moedaCli->execute([$clienteId]);
    $moedaCli = $moedaCli->fetchColumn() ?: 'BRL';
    $cotacaoCli = null; // não converte: o valor já é gravado na moeda do cliente.
    $ins  = db()->prepare('INSERT INTO pedidos (numero_pedido,tipo_venda,data_pedido,cliente_id,produto_id,supervisor,codigo_barra,descricao_produto,quantidade_total,valor_total,status,observacoes,lote_id,moeda,cotacao) VALUES (?,?,?,?,?,?,?,?,?,?,"comercial",?,?,?,?)');
    $criados = [];
    foreach ($bonusAcc as $pid => $q) {
        $q = (int)$q; if ($q <= 0) continue;
        $pr = db()->prepare('SELECT p.descricao_pt, p.codigo_barra, COALESCE(t.preco_network, p.vendas_varejo, 0) AS preco
                             FROM produtos p LEFT JOIN tabela_precos t ON t.produto_id = p.id AND t.status = \'ativo\'
                             WHERE p.id = ? AND p.status = "ativo"');
        $pr->execute([(int)$pid]); $pr = $pr->fetch();
        if (!$pr) continue;
        // Usa o preço efetivamente exibido na seleção (moeda do cliente) quando informado.
        $precoUnit = array_key_exists((int)$pid, $precoById) ? (float)$precoById[(int)$pid] : (float)$pr['preco'];
        $valor = $q * $precoUnit;
        $ins->execute([$num, 'bonificacao', $dataPedido, $clienteId, (int)$pid, $supervisor, $pr['codigo_barra'], $pr['descricao_pt'], $q, $valor, $obs, $lote, $moedaCli, $cotacaoCli]);
        $criados[] = ['produto_id' => (int)$pid, 'descricao' => $pr['descricao_pt'], 'quantidade' => $q, 'pedido_id' => (int)db()->lastInsertId()];
    }
    if (!$criados) return [];

    try {
        db()->prepare('INSERT INTO pedido_logs (pedido_id,numero_pedido,usuario_nome,usuario_tipo,acao,status_antes,status_depois,detalhes) VALUES (?,?,?,?,?,?,?,?)')
            ->execute([$criados[0]['pedido_id'], $num, 'Sistema', 'sistema', 'Bonificação gerada por campanha', null, 'comercial', $obs]);
    } catch (PDOException $e) {}

    return $criados;
}

/**
 * Cria um pedido novo a partir de itens localizados no sistema A&M (Itallian)
 * — usado por "Importa Pedido" (admin/pedidos.php). Espera itens já mapeados
 * (produto_id resolvido batendo o Código A&M com produtos.codigo_produto) e a quantidade já
 * final (o A&M já considera os múltiplos — não multiplica de novo aqui).
 * O preço/desconto usado é o do próprio SisPed (mesma fórmula de "Adicionar
 * Produto" em admin/pedido.php), não o valor mostrado no A&M — exceto o Desc.
 * Comercial/Diretoria, trazidos do A&M (%Negociação/%Diretoria) e aplicados
 * em cascata sobre o desconto de cliente/canal, igual a recalcularValorItem().
 * Quando $descontoAVista é true (Forma Pagto "00 - A Vista" no grid do A&M), aplica
 * o mesmo desconto de 5% sobre o total do pedido usado para pagamento via Pix
 * (ver recalcularDescontoPix() em admin/pedido.php), gravado em desconto_pagamento
 * no primeiro item do lote.
 * @param array $itens [['produto_id'=>int,'qtd'=>int,'desconto_comercial'=>float,'desconto_diretoria'=>float], ...]
 * @return array ['numero_pedido'=>string,'primeiro_id'=>int,'criados'=>int]
 */
function criarPedidoImportadoAEM(int $clienteId, string $tipoVenda, array $itens, ?string $numeroBusca = null, ?string $formaPagto = null, bool $descontoAVista = false, bool $ehBF = false): array {
    if (!$itens) throw new Exception('Nenhum item para importar.');
    $cli = db()->prepare('SELECT supervisor, vendedor, moeda, desconto_cliente, desconto_canal FROM clientes WHERE id = ?');
    $cli->execute([$clienteId]);
    $cli = $cli->fetch();
    if (!$cli) throw new Exception('Cliente não encontrado.');

    $tipoVenda  = $tipoVenda === 'bonificacao' ? 'bonificacao' : 'venda';
    $moeda      = $cli['moeda'] ?: 'BRL';
    $dCliente   = (float)($cli['desconto_cliente'] ?? 0);
    $dCanal     = (float)($cli['desconto_canal'] ?? 0);
    $descCliCanal = min(100, $dCliente + $dCanal);
    $supervisor = $cli['supervisor'] ?: ($cli['vendedor'] ?: '');
    $colPreco   = colPrecoMoeda($moeda, $tipoVenda === 'bonificacao');

    $lote_id       = uniqid('LA', true);
    $numero_pedido = proximoNumeroPedido();
    $data          = date('Y-m-d');
    $tagBF         = $ehBF ? ' (BF)' : '';
    $obs           = $numeroBusca ? ('Importado do sistema A&M' . $tagBF . ' — Pedido Nº ' . $numeroBusca) : ('Importado do sistema A&M' . $tagBF);
    $multiLote     = count($itens) > 1;

    $prodStmt = db()->prepare("SELECT p.descricao_pt, p.codigo_barra, COALESCE($colPreco, p.vendas_varejo, 0) AS preco
                                FROM produtos p LEFT JOIN tabela_precos t ON t.produto_id = p.id AND t.status = 'ativo'
                                WHERE p.id = ? AND p.status = 'ativo'");
    $ins = db()->prepare('INSERT INTO pedidos (numero_pedido,tipo_venda,data_pedido,cliente_id,produto_id,supervisor,codigo_barra,descricao_produto,quantidade_total,valor_total,status,observacoes,lote_id,moeda,desconto_comercial,desconto_diretoria,forma_pagamento) VALUES (?,?,?,?,?,?,?,?,?,?,"comercial",?,?,?,?,?,?)');

    $criados = [];
    foreach ($itens as $it) {
        $produtoId = (int)($it['produto_id'] ?? 0);
        $qtd       = max(1, (int)($it['qtd'] ?? 0));
        if (!$produtoId) continue;
        $prodStmt->execute([$produtoId]);
        $prod = $prodStmt->fetch();
        if (!$prod) continue;
        $dComercial  = (float)($it['desconto_comercial'] ?? 0);
        $dDiretoria  = (float)($it['desconto_diretoria'] ?? 0);
        // Comercial e Diretoria entram em cascata (um sobre o resultado do outro), não somados.
        $fatorComDir = (1 - min(100, $dComercial) / 100) * (1 - min(100, $dDiretoria) / 100);
        // Bonificação vale quantidade × preço Network ($prod['preco'] já é o preço Network quando bonificação)
        $valor_total = $tipoVenda === 'bonificacao' ? $qtd * (float)$prod['preco']
                     : $qtd * (float)$prod['preco'] * (1 - $descCliCanal / 100) * $fatorComDir;
        $ins->execute([$numero_pedido, $tipoVenda, $data, $clienteId, $produtoId, $supervisor, $prod['codigo_barra'], $prod['descricao_pt'], $qtd, $valor_total, $obs, $multiLote ? $lote_id : null, $moeda, $dComercial, $dDiretoria, $formaPagto]);
        $criados[] = (int)db()->lastInsertId();
    }
    if (!$criados) throw new Exception('Nenhum item pôde ser importado.');

    if ($descontoAVista) {
        $totalStmt = db()->prepare('SELECT valor_total, tipo_venda FROM pedidos WHERE ' . ($multiLote ? 'lote_id = ?' : 'id = ?'));
        $totalStmt->execute([$multiLote ? $lote_id : $criados[0]]);
        $totalPedido = 0.0;
        foreach ($totalStmt->fetchAll() as $tp) {
            if ($tp['tipo_venda'] === 'bonificacao') continue;
            $totalPedido += (float)$tp['valor_total'];
        }
        $descontoPagamento = round($totalPedido * 0.05, 2);
        if ($descontoPagamento > 0) {
            db()->prepare('UPDATE pedidos SET desconto_pagamento = ? WHERE id = ?')->execute([$descontoPagamento, $criados[0]]);
        }
    }

    try {
        db()->prepare('INSERT INTO pedido_logs (pedido_id,numero_pedido,usuario_nome,usuario_tipo,acao,status_antes,status_depois,detalhes) VALUES (?,?,?,?,?,?,?,?)')
            ->execute([$criados[0], $numero_pedido, usuario()['nome'] ?? 'Sistema', usuario()['tipo'] ?? 'sistema', 'Pedido importado do sistema A&M' . $tagBF, null, 'comercial', $obs]);
    } catch (PDOException $e) {}

    return ['numero_pedido' => $numero_pedido, 'primeiro_id' => $criados[0], 'criados' => count($criados)];
}

/** Empresas ativas do cadastro de Impostos (ordem alfabética), com a marca de empresa principal (Network). */
function impostosEmpresasAtivas(): array {
    return db()->query("SELECT nome, irpj, csll, iss, principal FROM impostos_empresas WHERE status = 'ativo' ORDER BY nome")->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Congela no pedido (e em todo o seu lote) as alíquotas das empresas de hoje e os descontos de cliente e canal. Chamada ao FATURAR:
 * daí em diante a margem do pedido usa essa cópia e não muda mais com o cadastro de Impostos.
 */
function congelarAliquotasPedido(int $pedidoId, $loteId = null): void {
    $json = json_encode(impostosEmpresasAtivas());
    if ($loteId) db()->prepare('UPDATE pedidos SET aliquotas_json = ? WHERE lote_id = ?')->execute([$json, $loteId]);
    else         db()->prepare('UPDATE pedidos SET aliquotas_json = ? WHERE id = ?')->execute([$json, $pedidoId]);
    // Também congela os descontos de cliente e canal do cliente daquele momento
    $sql = 'UPDATE pedidos p JOIN clientes c ON c.id = p.cliente_id
            SET p.desc_cliente_pct = COALESCE(c.desconto_cliente, 0), p.desc_canal_pct = COALESCE(c.desconto_canal, 0)
            WHERE ' . ($loteId ? 'p.lote_id = ?' : 'p.id = ?');
    db()->prepare($sql)->execute([$loteId ?: $pedidoId]);
    // E, por item, os preços e as alíquotas fiscais (spec pedidos/margem-fiscal-spec.md#congelado)
    congelarFiscalItens($pedidoId, $loteId);
}

/** Valida CNPJ (14 dígitos com dígitos verificadores corretos); aceita com ou sem máscara. */
function cnpjValido($cnpj): bool {
    $c = preg_replace('/\D/', '', (string)$cnpj);
    if (strlen($c) !== 14 || preg_match('/^(\d)\1{13}$/', $c)) return false;
    foreach ([12, 13] as $n) {
        $soma = 0; $pos = $n - 7;
        for ($i = $n; $i >= 1; $i--) { $soma += (int)$c[$n - $i] * $pos--; if ($pos < 2) $pos = 9; }
        $dv = ($soma % 11) < 2 ? 0 : 11 - ($soma % 11);
        if ((int)$c[$n] !== $dv) return false;
    }
    return true;
}

/** Campos fiscais de cada item congelados ao faturar (pedidos.fiscal_json). */
const FISCAL_ITEM_CAMPOS = ['preco_padrao', 'preco_moeda', 'preco_network', 'icms', 'ipi', 'pis', 'cofins', 'pis_accademia', 'cofins_accademia'];

/**
 * Linha de ncm_estados e tipo do ICMS para a UF/regime do cliente: [chave ou null, é local?].
 * SP com Lucro Real/Presumido usa a linha 'SP-LR'.
 */
function icmsChaveUF(string $uf, string $regime): array {
    $uf = strtoupper(trim($uf));
    $chave = isset(ncmUfNomes()[$uf]) ? $uf : null;
    if ($uf === 'SP' && in_array($regime, ['Lucro Real', 'Lucro Presumido'], true)) $chave = 'SP-LR';
    return [$chave, $uf !== '' && $uf === EMPRESA_UF];
}

/**
 * Dados de produto, preços e alíquotas fiscais (NCM + ICMS da UF) de hoje, por produto_id.
 * 'preco_moeda' = preço na moeda do pedido (0 se não houver); 'icms' = null quando não há linha para a UF.
 */
function fiscalProdutosAoVivo(array $prodIds, string $moeda, ?string $ufChave, bool $ehLocal): array {
    $prodIds = array_values(array_unique(array_filter(array_map('intval', $prodIds))));
    if (!$prodIds) return [];
    $colPreco = colPrecoMoeda($moeda);
    $ph = implode(',', array_fill(0, count($prodIds), '?'));
    $pq = db()->prepare("SELECT pr.id, pr.codigo_produto, pr.ncm_id, pr.linha, pr.grupo, pr.subgrupo,
                                COALESCE($colPreco, pr.vendas_varejo) AS preco_unit,
                                COALESCE($colPreco, 0)           AS preco_moeda,
                                COALESCE(t.preco_padrao, 0)      AS preco_padrao,
                                COALESCE(t.preco_network, 0)     AS preco_network,
                                n.ipi, n.pis, n.cofins, n.pis_accademia, n.cofins_accademia, n.ncm AS ncm_codigo
                         FROM produtos pr
                         LEFT JOIN tabela_precos t ON t.produto_id = pr.id
                         LEFT JOIN ncm n           ON n.id = pr.ncm_id
                         WHERE pr.id IN ($ph)");
    $pq->execute($prodIds);
    $out = [];
    foreach ($pq->fetchAll() as $pr) {
        if (!isset($out[(int)$pr['id']])) { $pr['icms'] = null; $out[(int)$pr['id']] = $pr; }
    }
    if ($ufChave) {
        $ncmIds = array_values(array_unique(array_filter(array_column($out, 'ncm_id'))));
        if ($ncmIds) {
            $ph = implode(',', array_fill(0, count($ncmIds), '?'));
            $iq = db()->prepare("SELECT ncm_id, icms_local, icms_interestadual FROM ncm_estados WHERE estado = ? AND ncm_id IN ($ph)");
            $iq->execute(array_merge([$ufChave], $ncmIds));
            $icms = [];
            foreach ($iq->fetchAll() as $ir) $icms[$ir['ncm_id']] = (float)($ehLocal ? $ir['icms_local'] : $ir['icms_interestadual']);
            foreach ($out as &$o) { if ($o['ncm_id'] && isset($icms[$o['ncm_id']])) $o['icms'] = $icms[$o['ncm_id']]; }
            unset($o);
        }
    }
    return $out;
}

/**
 * Congela em cada item do pedido (ou do lote) os preços e as alíquotas fiscais de hoje (pedidos.fiscal_json).
 * Chamada ao FATURAR (via congelarAliquotasPedido) e no backfill da migração.
 */
function congelarFiscalItens(int $pedidoId, $loteId = null): void {
    $q = db()->prepare('SELECT p.id, p.produto_id, p.moeda, c.estado, c.regime_tributario
                        FROM pedidos p LEFT JOIN clientes c ON c.id = p.cliente_id
                        WHERE ' . ($loteId ? 'p.lote_id = ?' : 'p.id = ?'));
    $q->execute([$loteId ?: $pedidoId]);
    $rows = $q->fetchAll();
    if (!$rows) return;
    $moeda = strtoupper((string)($rows[0]['moeda'] ?? 'BRL')) ?: 'BRL';
    [$ufChave, $ehLocal] = icmsChaveUF((string)($rows[0]['estado'] ?? ''), (string)($rows[0]['regime_tributario'] ?? ''));
    $info = fiscalProdutosAoVivo(array_column($rows, 'produto_id'), $moeda, $ufChave, $ehLocal);
    $up = db()->prepare('UPDATE pedidos SET fiscal_json = ? WHERE id = ?');
    foreach ($rows as $r) {
        $pr = $info[(int)$r['produto_id']] ?? [];
        $snap = [];
        foreach (FISCAL_ITEM_CAMPOS as $k) {
            $v = $pr[$k] ?? null;
            $snap[$k] = ($k === 'icms' && $v === null) ? null : (float)($v ?? 0);
        }
        $up->execute([json_encode($snap), $r['id']]);
    }
}

/**
 * Cálculo consolidado da MARGEM de um pedido (waterfall: preço padrão -> descontos -> crédito
 * -> impostos por empresa -> custo MP -> custos fixos) + detalhamento fiscal.
 *
 * Extraído de admin/pedido.php (era código inline dos modais "Detalhamento Fiscal" e "Margem")
 * para virar fonte única, reutilizada pelos relatórios de margem. O consumidor faz
 * `extract(calcularMargemPedido($id))` e continua usando os mesmos nomes de variável.
 *
 * Chaves úteis para relatórios:
 *   impTotalBase   = Σ (preço padrão × qtd)  — valor de tabela dos produtos
 *   impTotalFinal  = margem final (R$)        impMargemPct = impTotalFinal / impTotalBase × 100
 *   impDeltaDescontos / impDeltaCredito / impDeltaNet / impDeltaImpostos / impDeltaMP /
 *   impDeltaDespesas = dedução de cada etapa do waterfall (valores negativos)
 *   impItens[] = waterfall por item;  fiscalItens[] / fiscalTot = detalhamento fiscal
 *
 * @return array  vazio se o pedido não existir.
 */
function calcularMargemPedido(int $pedidoId): array {
    $pedido = db()->prepare("
        SELECT p.*, c.razao_social, c.email AS cliente_email,
               c.desconto_cliente, c.desconto_canal, c.estado AS cliente_uf, c.cidade AS cliente_cidade,
               c.canal_venda_id AS cliente_canal_id, c.regime_tributario AS cliente_regime,
               cv.canal AS canal_venda, cv.margem_negociacao, cv.network_tipo,
               pr.codigo_produto, pr.multiplo, pr.linha, pr.grupo, pr.subgrupo,
               COALESCE(t.preco_padrao, pr.vendas_varejo) AS preco_unit
        FROM pedidos p
        LEFT JOIN clientes c      ON c.id  = p.cliente_id
        LEFT JOIN canal_venda cv  ON cv.id = c.canal_venda_id
        LEFT JOIN produtos pr     ON pr.id = p.produto_id
        LEFT JOIN tabela_precos t ON t.produto_id = pr.id
        WHERE p.id = ?");
    $pedido->execute([$pedidoId]);
    $pedido = $pedido->fetch();
    if (!$pedido) return [];

    $loteId = $pedido['lote_id'] ?: null;
    $stmtItens = db()->prepare("SELECT p.* FROM pedidos p WHERE " . ($loteId ? 'p.lote_id = ?' : 'p.id = ?') . " ORDER BY p.id");
    $stmtItens->execute([$loteId ?: $pedidoId]);
    $itensPedido = $stmtItens->fetchAll();

    $creditoUsadoAdmin = 0.0;
    if ($pedido['lote_id']) {
        $cuAdm = db()->prepare('SELECT credito_utilizado FROM pedidos WHERE lote_id = ? AND credito_utilizado > 0 LIMIT 1');
        $cuAdm->execute([$pedido['lote_id']]);
        $creditoUsadoAdmin = (float)($cuAdm->fetchColumn() ?: 0);
    } else {
        $creditoUsadoAdmin = (float)($pedido['credito_utilizado'] ?? 0);
    }

    // Desconto de pagamento (Pix 5%)
    $descontoPixAdmin = 0.0;
    if ($pedido['lote_id']) {
        $dpAdm = db()->prepare('SELECT desconto_pagamento FROM pedidos WHERE lote_id = ? AND desconto_pagamento > 0 LIMIT 1');
        $dpAdm->execute([$pedido['lote_id']]);
        $descontoPixAdmin = (float)($dpAdm->fetchColumn() ?: 0);
    } else {
        $descontoPixAdmin = (float)($pedido['desconto_pagamento'] ?? 0);
    }

    return calcularMargemItens($pedido, $itensPedido, $creditoUsadoAdmin, $descontoPixAdmin);
}

/**
 * Núcleo de calcularMargemPedido(): o mesmo waterfall de margem + detalhamento fiscal, mas a
 * partir de dados em memória — não lê a tabela `pedidos`. Usado também por
 * calcularMargemPedidoAEM() (relatório de pedidos faturados no A&M, que não existem no SisPed).
 *
 * @param array $pedido      cabeçalho: moeda, data_pedido, tipo_venda, desconto_cliente, desconto_canal,
 *                           cliente_uf, cliente_regime, cliente_canal_id, margem_negociacao, network_tipo
 * @param array $itensPedido itens no formato das linhas de `pedidos`: produto_id, descricao_produto,
 *                           quantidade_total, valor_total, desconto_comercial, desconto_diretoria, desconto_campanha
 * @param float $creditoUsadoAdmin crédito do cliente abatido do pedido (R$)
 * @param float $descontoPixAdmin  desconto de pagamento à vista/Pix (R$); > 0 aciona o Desconto Financeiro
 */
function calcularMargemItens(array $pedido, array $itensPedido, float $creditoUsadoAdmin = 0.0, float $descontoPixAdmin = 0.0): array {
    $valorTotalGeral = array_sum(array_column($itensPedido, 'valor_total'));
    $margemNegociacao = (float)($pedido['margem_negociacao'] ?? 0);

    // Moeda estrangeira (exportação): valor por produto = preço na moeda do pedido × cotação do pedido (sem ela, a do dia),
    // e sem impostos do NCM (spec pedidos/margem-fiscal-spec.md#exportacao).
    $moedaPedido  = strtoupper((string)($pedido['moeda'] ?? 'BRL')) ?: 'BRL';
    $estrangeira  = $moedaPedido !== 'BRL';
    $cotacaoMargem = 0.0;
    if ($estrangeira) {
        $cx = cotacaoExibicaoPedido($moedaPedido, $pedido['cotacao'] ?? 0);
        $cotacaoMargem = $cx ? (float)$cx['taxa'] : 0.0;
    }

    // UF / regime do cliente → linha de ncm_estados e ICMS local x interestadual
    $UF_NOME       = ncmUfNomes(); // sigla => nome; ncm_estados.estado guarda a sigla
    $clienteUF     = strtoupper(trim($pedido['cliente_uf'] ?? ''));
    $clienteRegime = $pedido['cliente_regime'] ?? '';
    [$ufNome, $ehLocal] = icmsChaveUF($clienteUF, $clienteRegime);
    $icmsTipoLabel = $estrangeira ? 'Exportação (sem ICMS)'
        : ($clienteUF === '' ? '—' : ($ehLocal ? 'Local (' . $clienteUF . ')' : 'Interestadual (' . EMPRESA_UF . '→' . $clienteUF . ')'));

    // Produto / tabela de preços / NCM / ICMS de cada item, ao vivo — uma consulta só, por produto_id.
    $prodIds  = array_values(array_unique(array_filter(array_map('intval', array_column($itensPedido, 'produto_id')))));
    $prodInfo = fiscalProdutosAoVivo($prodIds, $moedaPedido, $ufNome, $ehLocal);
    // Pedido faturado: preços e alíquotas fiscais congelados no item ao faturar (pedidos.fiscal_json).
    $faturadoFiscal = ($pedido['status'] ?? '') === 'faturado';

    $fiscalRaw = []; $itensCamp = []; $impRaw = [];
    $avisoIcms = []; $avisoNetwork = []; $avisoPrecoMoeda = [];
    foreach ($itensPedido as $it) {
        $pr = $prodInfo[(int)($it['produto_id'] ?? 0)] ?? [];
        $fx = $pr; // valores fiscais efetivos do item
        if ($faturadoFiscal && !empty($it['fiscal_json'])) {
            $snapIt = json_decode($it['fiscal_json'], true);
            if (is_array($snapIt)) {
                foreach (FISCAL_ITEM_CAMPOS as $k) if (array_key_exists($k, $snapIt)) $fx[$k] = $snapIt[$k];
            }
        }
        $codProd = $pr['codigo_produto'] ?? ($it['descricao_produto'] ?? '?');
        if ($estrangeira) {
            if ((float)($fx['preco_moeda'] ?? 0) <= 0) $avisoPrecoMoeda[] = $codProd;
            $vp = (float)($fx['preco_moeda'] ?? 0) * $cotacaoMargem;
            $fx['preco_padrao'] = $vp; $fx['preco_network'] = $vp;
            foreach (['icms', 'ipi', 'pis', 'cofins', 'pis_accademia', 'cofins_accademia'] as $k) $fx[$k] = 0;
        } else {
            if ($clienteUF !== '' && ($fx['icms'] ?? null) === null) $avisoIcms[] = $pr['ncm_codigo'] ?? ('sem NCM: ' . $codProd);
            if ((float)($fx['preco_network'] ?? 0) <= 0) $avisoNetwork[] = $codProd;
        }
        $fiscalRaw[] = [
            'descricao_produto' => $it['descricao_produto'] ?? null, 'quantidade_total' => $it['quantidade_total'] ?? 0,
            'codigo_produto' => $pr['codigo_produto'] ?? null, 'ncm_id' => $pr['ncm_id'] ?? null,
            'preco_unit' => $fx['preco_network'] ?? 0,
            'icms' => $fx['icms'] ?? null,
            'ipi' => $fx['ipi'] ?? null, 'pis' => $fx['pis'] ?? null, 'cofins' => $fx['cofins'] ?? null,
            'ncm_codigo' => $pr['ncm_codigo'] ?? null,
        ];
        // Itens com categoria e preço (para checar gatilho das campanhas).
        $itensCamp[] = [
            'produto_id' => (int)($it['produto_id'] ?? 0),
            'qtd'        => (int)($it['quantidade_total'] ?? 0),
            'linha'      => $pr['linha'] ?? null,
            'grupo'      => $pr['grupo'] ?? null,
            'subgrupo'   => $pr['subgrupo'] ?? null,
            'preco'      => (float)($pr['preco_unit'] ?? 0),
        ];
        $impRaw[] = [
            'id' => $it['id'] ?? null, 'produto_id' => $it['produto_id'] ?? null,
            'descricao_produto' => $it['descricao_produto'] ?? null, 'quantidade_total' => $it['quantidade_total'] ?? 0,
            'codigo_produto' => $pr['codigo_produto'] ?? null, 'ncm_id' => $pr['ncm_id'] ?? null,
            'desconto_comercial' => $it['desconto_comercial'] ?? null, 'desconto_diretoria' => $it['desconto_diretoria'] ?? null,
            'desconto_campanha' => $it['desconto_campanha'] ?? null,
            // 'preco_tabela_aem' (pedidos lidos do A&M): o "Preço Tabela" do próprio pedido substitui o preço padrão do SisPed.
            'preco_padrao' => isset($it['preco_tabela_aem']) ? (float)$it['preco_tabela_aem'] : ($fx['preco_padrao'] ?? 0),
            'preco_network' => $fx['preco_network'] ?? 0,
            'icms' => (float)($fx['icms'] ?? 0),
            'ipi' => $fx['ipi'] ?? null, 'pis' => $fx['pis'] ?? null, 'cofins' => $fx['cofins'] ?? null,
            'pis_accademia' => $fx['pis_accademia'] ?? null, 'cofins_accademia' => $fx['cofins_accademia'] ?? null,
        ];
    }

    // ===== Detalhamento fiscal (preço Network + impostos do NCM) =====
    $icmsByNcm = []; // mantido por compatibilidade (o ICMS agora vem resolvido em cada item)
    $fiscalItens = [];
    $fiscalTot   = ['item'=>0,'icms'=>0,'ipi'=>0,'pis'=>0,'cofins'=>0];
    foreach ($fiscalRaw as $r) {
        $qtd   = (int)$r['quantidade_total'];
        $unit  = (float)$r['preco_unit'];
        $total = $qtd * $unit;
        $ipiA  = (float)($r['ipi'] ?? 0);
        $pisA  = (float)($r['pis'] ?? 0);
        $cofA  = (float)($r['cofins'] ?? 0);
        $icmsA = (float)($r['icms'] ?? 0);
        $vIcms = $total * $icmsA / 100;
        $vIpi  = $total * $ipiA  / 100;
        $vPis  = $total * $pisA  / 100;
        $vCof  = $total * $cofA  / 100;
        $fiscalItens[] = [
            'codigo' => $r['codigo_produto'], 'descricao' => $r['descricao_produto'],
            'ncm' => $r['ncm_codigo'], 'qtd' => $qtd, 'unit' => $unit, 'total' => $total,
            'icms_v' => $vIcms, 'icms_a' => $icmsA, 'ipi_v' => $vIpi, 'ipi_a' => $ipiA,
            'pis_v' => $vPis, 'pis_a' => $pisA, 'cofins_v' => $vCof, 'cofins_a' => $cofA,
        ];
        $fiscalTot['item']  += $total; $fiscalTot['icms'] += $vIcms; $fiscalTot['ipi'] += $vIpi;
        $fiscalTot['pis']   += $vPis;  $fiscalTot['cofins'] += $vCof;
    }

    // ===== Descontos aplicados e campanhas atingidas (informativo) =====
    // Pedido faturado usa os descontos de cliente e canal gravados ao faturar; os demais usam os de hoje do cliente.
    $congelado     = ($pedido['status'] ?? '') === 'faturado' && ($pedido['desc_cliente_pct'] ?? null) !== null;
    $descCliente   = (float)($congelado ? $pedido['desc_cliente_pct'] : ($pedido['desconto_cliente'] ?? 0));
    $descCanal     = (float)($congelado ? ($pedido['desc_canal_pct'] ?? 0) : ($pedido['desconto_canal'] ?? 0));
    $pedidoCanalId = (int)($pedido['cliente_canal_id'] ?? 0);
    $ehBonifPedido = ($pedido['tipo_venda'] ?? 'venda') === 'bonificacao';

    $ctxCamp = ctxCampanha($itensCamp, $pedidoCanalId, (int)($pedido['cliente_id'] ?? 0));
    $campanhasAtingidas = campanhasAtingidasResumo($ctxCamp);

    $totalAPagarAdmin = max(0, $valorTotalGeral - $descontoPixAdmin - $creditoUsadoAdmin);

    // ===== Impostos por Empresa (waterfall: preço padrão → descontos → impostos por empresa → custo MP → custos fixos) =====
    // Pedido faturado usa a cópia das alíquotas gravada ao faturar; os demais usam o cadastro de hoje (empresas ativas).
    $impEmpresas = null;
    if (($pedido['status'] ?? '') === 'faturado' && !empty($pedido['aliquotas_json'])) {
        $snapImp = json_decode($pedido['aliquotas_json'], true);
        if (is_array($snapImp)) $impEmpresas = $snapImp;
    }
    if ($impEmpresas === null) $impEmpresas = impostosEmpresasAtivas();

    // Custo MP: busca no módulo "Custos dos Produtos" pela competência (mês/ano) da criação do pedido.
    $competenciaPedido = date('Y-m-01', strtotime($pedido['data_pedido']));
    $custosMP = [];
    $produtoIdsImp = array_values(array_unique(array_filter(array_column($impRaw, 'produto_id'))));
    if ($produtoIdsImp) {
        $ph = implode(',', array_fill(0, count($produtoIdsImp), '?'));
        $cmpStmt = db()->prepare("SELECT produto_id, custo FROM custos_produtos WHERE competencia = ? AND produto_id IN ($ph)");
        $cmpStmt->execute(array_merge([$competenciaPedido], $produtoIdsImp));
        foreach ($cmpStmt->fetchAll() as $cm) $custosMP[(int)$cm['produto_id']] = (float)$cm['custo'];
    }

    // Custo Fixo (%): cadastrado no módulo "Custos dos Produtos" pela competência (mês/ano) da criação do pedido.
    $cfStmt = db()->prepare('SELECT percentual FROM custos_fixos WHERE competencia = ?');
    $cfStmt->execute([$competenciaPedido]);
    $cfVal = $cfStmt->fetchColumn();
    $custoFixoAchado = $cfVal !== false && $cfVal !== null;
    $custoFixoPct = (float)($cfVal ?: 0);

    // Empresa principal ("Network": recebe os impostos do NCM do produto + seus próprios IRPJ/CSLL/ISS);
    // as demais empresas cadastradas entram em blocos subsequentes, só com seus próprios impostos.
    $empNet = null;
    foreach ($impEmpresas as $ie) { if (!empty($ie['principal'])) { $empNet = $ie; break; } }
    if (!$empNet && $impEmpresas) $empNet = $impEmpresas[0]; // sem marca (não deveria ocorrer): a 1ª da lista
    $outrasEmpresas = array_values(array_filter($impEmpresas, function ($ie) use ($empNet) {
        return $ie !== $empNet;
    }));

    // Canal "Network / Accademia" calcula também o bloco das demais empresas (ex.: Accademia);
    // canal só "Network" não tem esse desdobramento e o imposto Network passa a incidir sobre o Resultado após Descontos.
    $temAccademia = stripos((string)($pedido['network_tipo'] ?? 'Network'), 'accademia') !== false;
    if (!$temAccademia) $outrasEmpresas = [];

    // 1ª passada: descontos em cascata (mesma lógica de recalcularValorItem) de cada item, para
    // achar o "Total após Descontos" do pedido — base do percentual de Crédito Aplicado (abaixo).
    $impPre = [];
    foreach ($impRaw as $r) {
        $precoPadrao = (float)$r['preco_padrao'];
        $qtd = (int)($r['quantidade_total'] ?? 0);

        // Descontos em cascata (mesma lógica de recalcularValorItem): canal + cliente primeiro
        // (base = valor por produto), depois comercial + diretoria sobre esse resultado; campanha é multiplicativa por último.
        $vCanal   = $precoPadrao * $descCanal / 100;
        $vCliente = $precoPadrao * $descCliente / 100;
        $resAposCliCanal = $precoPadrao - $vCanal - $vCliente;
        // % efetivo de comercial + diretoria em cascata (ex.: 5% e 10% => 14,5%, não 15%)
        $descPedidoPct = (1 - (1 - min(100, (float)$r['desconto_comercial']) / 100)
                            * (1 - min(100, (float)$r['desconto_diretoria']) / 100)) * 100;
        $vPedido  = $resAposCliCanal * $descPedidoPct / 100;
        $resDescCascata = $resAposCliCanal - $vPedido;
        $descCampanhaPct = (float)($r['desconto_campanha'] ?? 0);
        $vCampanha = $descCampanhaPct > 0 ? $resDescCascata * $descCampanhaPct / 100 : 0;
        $resAposDescontos = $resDescCascata - $vCampanha;

        $impPre[] = compact('r', 'precoPadrao', 'qtd', 'vCanal', 'vCliente', 'descPedidoPct', 'vPedido', 'descCampanhaPct', 'vCampanha', 'resAposDescontos');
    }

    // Crédito Aplicado (concessão de crédito do cliente, importada do A&M ou do módulo Concessão de
    // Créditos): valor absoluto do pedido, convertido em percentual sobre o Total após Descontos e
    // aplicado a cada item nessa mesma proporção — mesma mecânica do Desconto Financeiro (% sobre o
    // Resultado após Descontos), já que o crédito não tem vínculo com nenhum produto específico.
    $impTotalAposDescontos = array_sum(array_map(fn($p) => $p['resAposDescontos'] * $p['qtd'], $impPre));
    $pctCreditoGeral = ($creditoUsadoAdmin > 0 && $impTotalAposDescontos > 0)
        ? $creditoUsadoAdmin / $impTotalAposDescontos * 100 : 0.0;

    $impItens = [];
    foreach ($impPre as $p) {
        extract($p);

        // Crédito Aplicado do item = % Crédito Geral sobre o Resultado após Descontos deste item.
        // O resultado (Resultado após Crédito) passa a ser a base dos impostos a seguir — a base
        // tributável do item já sai reduzida do crédito concedido ao cliente.
        $vCredito = $resAposDescontos * $pctCreditoGeral / 100;
        $resAposCredito = $resAposDescontos - $vCredito;

        // Bloco da empresa Network: ICMS (por NCM + UF do cliente) + impostos do NCM do produto + impostos próprios da empresa.
        // Canal "Network / Accademia": percentuais sobre o "Preço Network" da tabela de preços (independente dos descontos do pedido).
        // Canal só "Network" (sem desdobramento para outras empresas): percentuais sobre o Resultado após Crédito.
        $icmsPct = (float)$r['icms'];
        $netTaxes  = [];
        $ipiNetPct = (float)($r['ipi'] ?? 0);
        // Canal só "Network": base não é mais direto o Resultado após Crédito, e sim esse valor
        // "por dentro" do IPI do NCM (Resultado após Crédito / (1 + IPI%)) — isola o valor sem o IPI embutido.
        $netBaseLabel = $temAccademia ? 'Preço Network' : 'Resultado após Crédito ÷ (1 + IPI)';
        $netBase   = $temAccademia ? (float)($r['preco_network'] ?? 0) : $resAposCredito / (1 + $ipiNetPct / 100);
        $ipiNetVal = $netBase * $ipiNetPct / 100;
        $icmsNetVal = $netBase * $icmsPct / 100;
        // PIS/COFINS incidem sobre a base do imposto Network já deduzida do ICMS (mesmo cálculo do canal "Network"
        // aplicado sobre a base do canal "Network / Accademia", que continua sendo o Preço Network).
        $pisCofinsBase = $netBase - $icmsNetVal;
        if ($empNet) {
            $netTaxes[] = ['label' => $estrangeira ? 'ICMS (exportação)' : 'ICMS ' . ($clienteUF ?: '—') . ' ' . ($ehLocal ? 'Local' : 'Interestadual'), 'pct' => $icmsPct, 'val' => $icmsNetVal];
            $netTaxes[] = ['label' => 'IPI',    'pct' => $ipiNetPct,                   'val' => $ipiNetVal];
            $netTaxes[] = ['label' => 'PIS',    'pct' => (float)($r['pis'] ?? 0),      'val' => $pisCofinsBase * (float)($r['pis'] ?? 0) / 100];
            $netTaxes[] = ['label' => 'COFINS', 'pct' => (float)($r['cofins'] ?? 0),   'val' => $pisCofinsBase * (float)($r['cofins'] ?? 0) / 100];
            $netTaxes[] = ['label' => 'IRPJ',   'pct' => (float)$empNet['irpj'],       'val' => $netBase * (float)$empNet['irpj'] / 100];
            $netTaxes[] = ['label' => 'CSLL',   'pct' => (float)$empNet['csll'],       'val' => $netBase * (float)$empNet['csll'] / 100];
            $netTaxes[] = ['label' => 'ISS',    'pct' => (float)$empNet['iss'],        'val' => $netBase * (float)$empNet['iss'] / 100];
        }
        $netTotal   = array_sum(array_column($netTaxes, 'val'));
        $resAposNet = $resAposCredito - $netTotal;

        // Base de cálculo das demais empresas (ex.: Accademia) = Resultado após Crédito - Preço Network - IPI Network.
        // Se o resultado for negativo, desconsidera o cálculo (base = 0, sem impostos nesse bloco).
        $baseOutras = $resAposCredito - $netBase - $ipiNetVal;
        if ($baseOutras < 0) $baseOutras = 0;

        // Blocos das demais empresas (em sequência): impostos próprios + PIS/COFINS específicos da empresa (cadastrados no NCM)
        $blocosOutros = [];
        $baseAtual = $resAposNet;
        foreach ($outrasEmpresas as $oe) {
            // PIS/COFINS por empresa: Network usa n.pis/n.cofins; as demais usam n.pis_accademia/n.cofins_accademia
            // (únicos campos de PIS/COFINS cadastrados no NCM além dos da Network).
            $pisPct  = (float)($r['pis_accademia'] ?? 0);
            $cofPct  = (float)($r['cofins_accademia'] ?? 0);
            $taxes = [
                ['label' => 'PIS',    'pct' => $pisPct,             'val' => $baseOutras * $pisPct / 100],
                ['label' => 'COFINS', 'pct' => $cofPct,             'val' => $baseOutras * $cofPct / 100],
                ['label' => 'IRPJ',   'pct' => (float)$oe['irpj'],  'val' => $baseOutras * (float)$oe['irpj'] / 100],
                ['label' => 'CSLL',   'pct' => (float)$oe['csll'],  'val' => $baseOutras * (float)$oe['csll'] / 100],
                ['label' => 'ISS',    'pct' => (float)$oe['iss'],   'val' => $baseOutras * (float)$oe['iss'] / 100],
            ];
            $t = array_sum(array_column($taxes, 'val'));
            $blocosOutros[] = ['nome' => $oe['nome'], 'taxes' => $taxes, 'total' => $t];
            $baseAtual -= $t;
        }
        $resAposImpostos = $baseAtual;

        // Base para Custos Fixos = valor por produto - desconto canal - desconto cliente (sem o desconto do pedido)
        $baseCF = $precoPadrao - $vCanal - $vCliente;

        // Custo MP (matéria-prima) = custo cadastrado no módulo "Custos dos Produtos" para a competência do pedido.
        $custoMPAchado = isset($custosMP[(int)($r['produto_id'] ?? 0)]);
        $custoMP       = $custosMP[(int)($r['produto_id'] ?? 0)] ?? 0.0;
        $resAposMP     = $resAposImpostos - $custoMP;

        // Custos Fixos (%) = percentual cadastrado no módulo "Custos dos Produtos" aplicado sobre a baseCF.
        $vCF = $baseCF * $custoFixoPct / 100;

        // Desconto Financeiro: todo pedido à vista (Pix, desconto de 5%), de qualquer canal.
        // Percentual sobre o Resultado após Crédito.
        $descFinanceiroPct = $descontoPixAdmin > 0 ? 5.0 : 0.0;
        $vDescFinanceiro    = $resAposCredito * $descFinanceiroPct / 100;
        $resultadoIni       = $resAposMP - $vCF - $vDescFinanceiro;

        $impItens[] = [
            'codigo' => $r['codigo_produto'], 'descricao' => $r['descricao_produto'],
            'qtd' => $qtd,
            'custoMP' => $custoMP, 'custoMPAchado' => $custoMPAchado, 'resAposMP' => $resAposMP, 'resultadoIni' => $resultadoIni,
            'custoFixoPct' => $custoFixoPct, 'vCF' => $vCF,
            'descFinanceiroPct' => $descFinanceiroPct, 'vDescFinanceiro' => $vDescFinanceiro,
            'precoPadrao' => $precoPadrao,
            'descCanalPct' => $descCanal, 'vCanal' => $vCanal,
            'descClientePct' => $descCliente, 'vCliente' => $vCliente,
            'descPedidoPct' => $descPedidoPct, 'vPedido' => $vPedido,
            'descComercialPct' => (float)$r['desconto_comercial'], 'descDiretoriaPct' => (float)$r['desconto_diretoria'],
            'descCampanhaPct' => $descCampanhaPct, 'vCampanha' => $vCampanha,
            'resAposDescontos' => $resAposDescontos,
            'pctCredito' => $pctCreditoGeral, 'vCredito' => $vCredito, 'resAposCredito' => $resAposCredito,
            'precoNetwork' => $netBase, 'netBaseLabel' => $netBaseLabel, 'ipiNetPct' => $ipiNetPct,
            'icmsNetVal' => $icmsNetVal, 'pisCofinsBase' => $pisCofinsBase, 'temAccademia' => $temAccademia,
            'netNome' => $empNet['nome'] ?? null, 'netTaxes' => $netTaxes, 'netTotal' => $netTotal,
            'resAposNet' => $resAposNet,
            'baseOutras' => $baseOutras,
            'blocosOutros' => $blocosOutros,
            'resAposImpostos' => $resAposImpostos,
            'baseCF' => $baseCF,
        ];
    }
    $impTotalFinal = array_sum(array_map(fn($it) => $it['resultadoIni'] * $it['qtd'], $impItens));
    $impTotalBase  = array_sum(array_map(fn($it) => $it['precoPadrao']    * $it['qtd'], $impItens));
    $impMargemPct  = $impTotalBase > 0 ? $impTotalFinal / $impTotalBase * 100 : 0;

    // Totais por etapa do waterfall (soma de todos os produtos), para o resumo no topo do modal de Margem.
    // Cada linha (exceto a primeira e a Margem Total) mostra a soma dos negativos (deduções) daquela etapa.
    $impTotalProdutos  = $impTotalBase;
    $impDeltaDescontos = -array_sum(array_map(fn($it) => ($it['vCanal'] + $it['vCliente'] + $it['vPedido'] + $it['vCampanha']) * $it['qtd'], $impItens));
    $impDeltaCredito   = -array_sum(array_map(fn($it) => $it['vCredito'] * $it['qtd'], $impItens));
    $impDeltaNet       = -array_sum(array_map(fn($it) => $it['netTotal'] * $it['qtd'], $impItens));
    $impDeltaImpostos  = -array_sum(array_map(fn($it) => array_sum(array_column($it['blocosOutros'], 'total')) * $it['qtd'], $impItens));
    $impDeltaMP        = -array_sum(array_map(fn($it) => $it['custoMP'] * $it['qtd'], $impItens));
    $impDeltaDespesas  = -array_sum(array_map(fn($it) => ($it['vCF'] + $it['vDescFinanceiro']) * $it['qtd'], $impItens));
    // Abertura de "impDeltaDescontos" por tipo (Canal/Cliente/Comercial+Diretoria/Campanha) e do
    // Desconto Financeiro isolado de "impDeltaDespesas" (que também soma custo fixo) — usado no
    // bloco "Descontos Aplicados" do relatório de margem.
    $impDeltaCanal      = -array_sum(array_map(fn($it) => $it['vCanal']    * $it['qtd'], $impItens));
    $impDeltaCliente    = -array_sum(array_map(fn($it) => $it['vCliente']  * $it['qtd'], $impItens));
    $impDeltaComercial  = -array_sum(array_map(fn($it) => $it['vPedido']   * $it['qtd'], $impItens));
    $impDeltaCampanha   = -array_sum(array_map(fn($it) => $it['vCampanha'] * $it['qtd'], $impItens));
    $impDeltaFinanceiro = -array_sum(array_map(fn($it) => $it['vDescFinanceiro'] * $it['qtd'], $impItens));

    // Avisos de cadastro faltando (spec pedidos/margem-fiscal-spec.md#avisos): o cálculo segue com 0.
    $avisosFiscal = [];
    if ($estrangeira) {
        if ($cotacaoMargem <= 0) $avisosFiscal[] = 'Sem cotação de ' . $moedaPedido . ' (nem no pedido, nem a do dia): valores convertidos ficam zerados.';
        if ($avisoPrecoMoeda) $avisosFiscal[] = 'Sem preço em ' . $moedaPedido . ' na tabela: ' . implode(', ', array_unique($avisoPrecoMoeda)) . '.';
    } else {
        if ($clienteUF === '') $avisosFiscal[] = 'Cliente sem UF no cadastro: ICMS considerado 0.';
        if ($avisoIcms) $avisosFiscal[] = 'Sem ICMS cadastrado para ' . ($ufNome ?: $clienteUF) . ' no NCM ' . implode(', ', array_unique($avisoIcms)) . ': ICMS considerado 0.';
        if ($avisoNetwork) $avisosFiscal[] = 'Sem preço Network na tabela: ' . implode(', ', array_unique($avisoNetwork)) . '.';
    }
    $avisosMargem = $avisosFiscal;
    if (!$custoFixoAchado) $avisosMargem[] = 'Sem Custos Fixos cadastrado para ' . date('m/Y', strtotime($competenciaPedido)) . ': considerado 0%.';
    $semMP = count(array_filter($impItens, fn($it) => !$it['custoMPAchado']));
    if ($semMP) $avisosMargem[] = 'Sem Custo MP para ' . date('m/Y', strtotime($competenciaPedido)) . ' em ' . $semMP . ' ' . ($semMP === 1 ? 'item' : 'itens') . ': considerado 0.';

    return compact(
        'avisosFiscal', 'avisosMargem', 'estrangeira', 'cotacaoMargem', 'moedaPedido', 'custoFixoAchado',
        'clienteUF', 'clienteRegime', 'ufNome', 'ehLocal', 'icmsTipoLabel', 'UF_NOME',
        'fiscalRaw', 'icmsByNcm', 'fiscalItens', 'fiscalTot',
        'descCliente', 'descCanal', 'pedidoCanalId', 'ehBonifPedido', 'itensCamp', 'ctxCamp', 'campanhasAtingidas',
        'creditoUsadoAdmin', 'descontoPixAdmin', 'totalAPagarAdmin', 'competenciaPedido',
        'impRaw', 'impEmpresas', 'custosMP', 'custoFixoPct', 'empNet', 'outrasEmpresas', 'temAccademia',
        'impPre', 'impTotalAposDescontos', 'pctCreditoGeral', 'impItens',
        'impTotalFinal', 'impTotalBase', 'impMargemPct',
        'impTotalProdutos', 'impDeltaDescontos', 'impDeltaCredito', 'impDeltaNet', 'impDeltaImpostos', 'impDeltaMP', 'impDeltaDespesas',
        'impDeltaCanal', 'impDeltaCliente', 'impDeltaComercial', 'impDeltaCampanha', 'impDeltaFinanceiro'
    );
}

/**
 * Margem de um pedido FATURADO do A&M (item de pedidosFaturadosAEM()) — que não existe no SisPed:
 * monta em memória o mesmo pedido que o "Importa Pedido" criaria e roda calcularMargemItens().
 * Não grava nada. Regras iguais às do Importa Pedido (admin/pedidos.php + criarPedidoImportadoAEM()):
 *  - %Descto do 1º item = Desconto do Canal; %Descto ST = Desconto do Cliente;
 *    %Negociação = Desc. Comercial; %Diretoria = Desc. Diretoria (em cascata);
 *  - canal: "Pedido Accademia" SIM = Distribuidor, NAO = Varejo (sem o dado: canal do cadastro local);
 *  - produto pelo codigo_produto (ativo); preço, NCM e custo MP vêm dos cadastros do SisPed;
 *  - "00 - A Vista" = desconto de pagamento de 5%; "Credito Utilizado" do grid = crédito aplicado.
 * UF: a do detalhe do pedido no A&M (senão a do cadastro); regime tributário: cadastro local (por CNPJ).
 *
 * @return array retorno de calcularMargemItens() + 'nao_mapeados' (itens sem produto no SisPed),
 *               'canal_nome', 'cliente_id' (cliente local achado pelo CNPJ, ou null)
 */
function calcularMargemPedidoAEM(array $p): array {
    static $canais = null;
    if ($canais === null) $canais = db()->query('SELECT id, canal, network_tipo, margem_negociacao FROM canal_venda')->fetchAll();

    $cli  = null;
    $cnpj = preg_replace('/\D/', '', (string)($p['cnpj'] ?? ''));
    if (trim($cnpj, '0') !== '') {
        $cq = db()->prepare("SELECT id, estado, regime_tributario, canal_venda_id, moeda FROM clientes
                             WHERE REPLACE(REPLACE(REPLACE(cnpj,'.',''),'/',''),'-','') = ? LIMIT 1");
        $cq->execute([$cnpj]);
        $cli = $cq->fetch() ?: null;
    }
    // Cliente do exterior (CNPJ zerado/vazio): pelo código do A&M.
    if (!$cli && ($cod = preg_replace('/\D/', '', (string)($p['codigo'] ?? ''))) !== '') {
        $cq = db()->prepare('SELECT id, estado, regime_tributario, canal_venda_id, moeda FROM clientes WHERE codigo_cliente = ? LIMIT 1');
        $cq->execute([$cod]);
        $cli = $cq->fetch() ?: null;
    }
    $flagAcc   = $p['pedido_accademia'] ?? null;
    $nomeCanal = $flagAcc === 'SIM' ? 'Distribuidor' : ($flagAcc === 'NAO' ? 'Varejo' : null);
    $canal = null;
    foreach ($canais as $cv) {
        $bate = $nomeCanal !== null ? $cv['canal'] === $nomeCanal : ($cli && (int)$cv['id'] === (int)$cli['canal_venda_id']);
        if ($bate) { $canal = $cv; break; }
    }

    $itensAem    = $p['itens'] ?? [];
    $descCanal   = (float)($itensAem[0]['pct_descto'] ?? 0);
    $descCliente = (float)($itensAem[0]['pct_descto_st'] ?? 0);
    $moeda       = ($cli['moeda'] ?? '') ?: 'BRL';
    // Exportação: o pedido do A&M não traz cotação → a da data do pedido (PTAX), não a do dia.
    $dataCotacao = ($p['data_pedido'] ?? null) ?: (($p['data'] ?? null) ?: date('Y-m-d'));
    $pedido = [
        'moeda'             => $moeda,
        'cotacao'           => $moeda !== 'BRL' ? cotacaoNaData($moeda, $dataCotacao) : null,
        'lote_id'           => null,
        'data_pedido'       => $p['data'] ?: date('Y-m-d'),
        'tipo_venda'        => 'venda',
        'desconto_cliente'  => $descCliente,
        'desconto_canal'    => $descCanal,
        'cliente_uf'        => ($p['uf'] ?? '') ?: ($cli['estado'] ?? ''),
        'cliente_regime'    => $cli['regime_tributario'] ?? '',
        'cliente_canal_id'  => $canal['id'] ?? 0,
        'cliente_id'        => (int)($cli['id'] ?? 0),
        'margem_negociacao' => $canal['margem_negociacao'] ?? 0,
        'network_tipo'      => $canal['network_tipo'] ?? null,
    ];

    // Produtos pelo código do A&M + preço (mesma coluna/fallback de criarPedidoImportadoAEM()).
    $colPreco   = colPrecoMoeda($moeda);
    $prodPorCod = [];
    $codigos = array_values(array_unique(array_filter(array_column($itensAem, 'codigo'))));
    if ($codigos) {
        $ph = implode(',', array_fill(0, count($codigos), '?'));
        $pq = db()->prepare("SELECT p.id, p.codigo_produto, p.descricao_pt, COALESCE($colPreco, p.vendas_varejo, 0) AS preco
                             FROM produtos p LEFT JOIN tabela_precos t ON t.produto_id = p.id
                             WHERE p.status = 'ativo' AND p.codigo_produto IN ($ph) ORDER BY p.id");
        $pq->execute($codigos);
        foreach ($pq->fetchAll() as $pr) {
            if (!isset($prodPorCod[$pr['codigo_produto']])) $prodPorCod[$pr['codigo_produto']] = $pr;
        }
    }

    $descCliCanal = min(100, $descCliente + $descCanal);
    $itens = []; $naoMapeados = [];
    foreach ($itensAem as $it) {
        $pr = $prodPorCod[$it['codigo']] ?? null;
        if (!$pr) { $naoMapeados[] = $it['codigo'] . ' - ' . $it['nome']; continue; }
        $qtd  = max(1, (int)$it['qtd']);
        $dCom = (float)$it['pct_negociacao'];
        $dDir = (float)$it['pct_diretoria'];
        // Comercial e Diretoria em cascata, igual a criarPedidoImportadoAEM().
        $fatorComDir = (1 - min(100, $dCom) / 100) * (1 - min(100, $dDir) / 100);
        // Preço de partida = "Preço Tabela" do pedido no A&M (clientes com tabela própria, ex.: Amazon); sem ele,
        // o preço do cadastro do SisPed. NCM/impostos e custo MP continuam vindo do SisPed.
        $precoAem = (float)($it['preco_tabela'] ?? 0);
        $preco    = $precoAem > 0 ? $precoAem : (float)$pr['preco'];
        $itens[] = [
            'id' => null, 'produto_id' => (int)$pr['id'], 'descricao_produto' => $pr['descricao_pt'],
            'quantidade_total' => $qtd, 'desconto_comercial' => $dCom, 'desconto_diretoria' => $dDir, 'desconto_campanha' => 0,
            'valor_total' => $qtd * $preco * (1 - $descCliCanal / 100) * $fatorComDir,
        ] + ($precoAem > 0 ? ['preco_tabela_aem' => $precoAem] : []);
    }
    $descontoPix = !empty($p['is_a_vista']) ? round(array_sum(array_column($itens, 'valor_total')) * 0.05, 2) : 0.0;

    return calcularMargemItens($pedido, $itens, (float)($p['credito_utilizado'] ?? 0), $descontoPix) + [
        'nao_mapeados' => $naoMapeados,
        'canal_nome'   => $canal['canal'] ?? null,
        'cliente_id'   => $cli ? (int)$cli['id'] : null,
    ];
}

/**
 * Campanhas DESATIVADAS do Comercial cujo texto "Observação para o A&M" (campanhas.obs_am) aparece no Obs do pedido.
 * "{pct}" do texto casa com qualquer percentual (ex.: "Desc. {pct} color/oxis" ~ "Desc. 8% color/oxis"); compara sem
 * diferenciar maiúsculas, acentos e espaços. Campanha sem obs_am (ou apagada do cadastro) não tem como ser reconhecida.
 * @return string[] códigos (codigo_campanha)
 */
function campanhasInativasCitadasNoObs(string $obs): array {
    static $inativas = null;
    // minúsculas, sem acentos, sem pontuação (. , ; :) e com espaços simples — "Desc, 20% Lavatório." ~ "desc 20% lavatorio"
    $norm = function (string $t): string {
        $t = mb_strtolower($t, 'UTF-8');
        $t = strtr($t, ['á'=>'a','à'=>'a','â'=>'a','ã'=>'a','ä'=>'a','é'=>'e','ê'=>'e','è'=>'e','ë'=>'e','í'=>'i','ì'=>'i','î'=>'i','ï'=>'i',
                        'ó'=>'o','ò'=>'o','ô'=>'o','õ'=>'o','ö'=>'o','ú'=>'u','ù'=>'u','û'=>'u','ü'=>'u','ç'=>'c']);
        $t = preg_replace('/[.,;:]+/u', ' ', $t);
        $t = preg_replace('/\s*%/u', '%', $t);
        return trim(preg_replace('/\s+/u', ' ', $t));
    };
    if ($inativas === null) {
        $inativas = [];
        try {
            $rows = db()->query("SELECT codigo_campanha, MAX(obs_am) AS obs_am FROM campanhas
                                 GROUP BY codigo_campanha HAVING MAX(COALESCE(ativo,1)) = 0")->fetchAll();
        } catch (PDOException $e) { $rows = []; }
        foreach ($rows as $r) {
            $txt = $norm((string)$r['obs_am']);
            if ($txt === '') continue;
            $rx = str_replace([preg_quote('{pct}', '/'), ' '], ['\d+(?:[.,]\d+)?%', '\s*'], preg_quote($txt, '/'));
            $inativas[(string)$r['codigo_campanha']] = ['txt' => $txt, 'rx' => '/' . $rx . '/u'];
        }
    }
    if (!$inativas || trim($obs) === '') return [];
    $o = $norm($obs);
    // O grid do A&M corta o Obs em 50 caracteres: no Obs cortado, o fim pode ser só o começo do texto da campanha
    // ("... Desc. 20% lavato"). Aceita quando o pedaço final tem pelo menos 10 caracteres.
    $cortado = mb_strlen(trim($obs), 'UTF-8') >= 48;
    preg_match_all('/\d+(?:[.,]\d+)?%/u', $o, $mp);
    $out = [];
    foreach ($inativas as $cod => $c) {
        if (preg_match($c['rx'], $o) === 1) { $out[] = $cod; continue; }
        if (!$cortado) continue;
        $variantes = strpos($c['txt'], '{pct}') !== false
            ? array_map(fn($pct) => str_replace('{pct}', $pct, $c['txt']), array_unique($mp[0]))
            : [$c['txt']];
        foreach ($variantes as $v) {
            for ($k = mb_strlen($v, 'UTF-8') - 1; $k >= 10; $k--) {
                $pre = mb_substr($v, 0, $k, 'UTF-8');
                if (mb_substr($o, -$k, null, 'UTF-8') === $pre) { $out[] = $cod; continue 3; }
            }
        }
    }
    return $out;
}

/**
 * Separa, num pedido do A&M, o % Diretoria de cada item em CAMPANHA x DIRETORIA "real" (extra).
 * O A&M só tem o % Diretoria; o SisPed confere qual seria o % da campanha:
 *  - pedido com "BF" no Obs  -> campanhas antigas (campanhas_am, campanhasAmAvaliarPedido());
 *  - demais                  -> Comercial > Campanhas (campanhasComercialAvaliarPedido()), com a vigência
 *                               na DATA DO PEDIDO (não na de hoje); campanha DESATIVADA também entra quando o
 *                               Obs do pedido cita o texto dela (campanhasInativasCitadasNoObs()).
 * Por item (cascata, igual ao waterfall): fator = (1 − %Negociação) × (1 − %Campanha) × (1 − %Dir. extra), com
 *   %Campanha    = menor entre o % Diretoria e o % da faixa atingida (brinde de bonificação = todo o % Diretoria);
 *   %Dir. extra  = 1 − (1 − %Diretoria) ÷ (1 − %Campanha)   (0 quando o % Diretoria não passa da faixa).
 * Os R$ dividem o vPedido do waterfall (Comercial + Campanha + Dir. extra = vPedido) — a margem não muda.
 *
 * @param array $p pedido de pedidosFaturadosAEM() (itens, eh_bf, pedido_accademia, data/data_pedido, obs)
 * @param array $m retorno de calcularMargemPedidoAEM($p)
 * @return array 'itens' (alinhado com $m['impItens']: pct_dir, pct_esperado, campanha, pct_camp, pct_extra,
 *               v_comercial, v_campanha, v_extra, abaixo), 'tot' [comercial, campanha, extra] (R$),
 *               'abaixo'/'com_extra' (nº de itens), 'campanhas' [nome => %], 'obs_esperada' (?string), 'obs_ok' (?bool),
 *               'via_obs' (campanhas desativadas que valeram por estarem citadas no Obs),
 *               'ok'/'acima'/'sem_campanha' (nº de itens por situação; item: 'situacao' ok|abaixo|acima|sem_campanha|null)
 */
function margemSepararCampanha(array $p, array $m): array {
    $dataRef = ($p['data_pedido'] ?? null) ?: (($p['data'] ?? null) ?: null);
    $esperado = [];      // codigo => ['pct' => %, 'campanha' => nome|null, 'brinde' => bool]
    $campanhas = [];     // nome => % (só as atingidas com desconto)
    $obsEsperada = null;
    $viaObs = [];        // campanhas desativadas que entraram por estarem citadas no Obs
    if (!empty($p['eh_bf'])) {
        $av = campanhasAmAvaliarPedido($p['itens'] ?? [], ($p['pedido_accademia'] ?? null) === 'SIM' ? 'distribuidor' : 'varejo');
    } else {
        // Campanha desativada citada no Obs do A&M entra na avaliação (com as regras do cadastro: produtos, condições, faixa).
        $viaObs = campanhasInativasCitadasNoObs((string)($p['obs'] ?? ''));
        $av = campanhasComercialAvaliarPedido($p['itens'] ?? [], (int)($m['pedidoCanalId'] ?? 0), (int)($m['cliente_id'] ?? 0), $dataRef, $viaObs);
        $obsEsperada = campanhasComercialTextoObsAM($av['campanhas_atingidas']);
        foreach ($av['esperado_por_codigo'] ?? [] as $cod => $ep) {
            if (!empty($ep['brinde'])) $esperado[(string)$cod] = ['pct' => 0.0, 'campanha' => $ep['campanha'], 'brinde' => true];
        }
    }
    foreach ($av['campanhas_atingidas'] as $ca) {
        if ((float)$ca['percentual_esperado'] <= 0.005) continue;
        $campanhas[(string)$ca['nome']] = (float)$ca['percentual_esperado'];
        foreach ($ca['pct_por_codigo'] ?? [] as $cod => $pct) {
            $cod = (string)$cod;
            if ((float)$pct > ($esperado[$cod]['pct'] ?? -1) || !empty($esperado[$cod]['brinde'])) {
                $esperado[$cod] = ['pct' => (float)$pct, 'campanha' => (string)$ca['nome'], 'brinde' => !empty($esperado[$cod]['brinde'])];
            }
        }
    }

    $itens = []; $tot = ['comercial' => 0.0, 'campanha' => 0.0, 'extra' => 0.0]; $abaixo = 0; $comExtra = 0;
    $cont = ['ok' => 0, 'acima' => 0, 'sem_campanha' => 0];
    foreach ($m['impItens'] ?? [] as $it) {
        $q    = (int)$it['qtd'];
        $base = (float)$it['precoPadrao'] - (float)$it['vCanal'] - (float)$it['vCliente'];
        $com  = min(100.0, (float)($it['descComercialPct'] ?? 0));
        $dir  = min(100.0, (float)($it['descDiretoriaPct'] ?? 0));
        $ep   = $esperado[(string)$it['codigo']] ?? ['pct' => 0.0, 'campanha' => null, 'brinde' => false];
        $esp  = $ep['brinde'] ? $dir : (float)$ep['pct'];
        $camp = min($dir, $esp);
        $extra = ($dir > $camp + 0.005 && $camp < 100) ? (1 - (1 - $dir / 100) / (1 - $camp / 100)) * 100 : 0.0;
        $vCom   = $base * $com / 100;
        $vCamp  = $base * (1 - $com / 100) * $camp / 100 + (float)$it['vCampanha'];   // + desconto_campanha (0 nos pedidos do A&M)
        $vExtra = $base * (1 - $com / 100) * (1 - $camp / 100) * $extra / 100;
        $abx = !$ep['brinde'] && $esp > 0.005 && $dir < $esp - 0.01;
        // Situação do item: ok = % Diretoria igual à faixa; abaixo = deu menos que a faixa; acima = passou da faixa;
        // sem_campanha = % Diretoria sem campanha atingida (tudo extra); null = sem % Diretoria e sem campanha.
        $situacao = $abx ? 'abaixo'
            : ($esp > 0.005 ? ($extra > 0.005 ? 'acima' : 'ok')
            : ($dir > 0.005 ? 'sem_campanha' : null));
        if (isset($cont[$situacao])) $cont[$situacao]++;
        $itens[] = [
            'situacao' => $situacao,
            'pct_dir' => $dir, 'pct_esperado' => $esp, 'campanha' => $ep['campanha'], 'brinde' => $ep['brinde'],
            'pct_camp' => $camp, 'pct_extra' => $extra,
            'v_comercial' => $vCom, 'v_campanha' => $vCamp, 'v_extra' => $vExtra, 'abaixo' => $abx,
        ];
        $tot['comercial'] += $vCom * $q; $tot['campanha'] += $vCamp * $q; $tot['extra'] += $vExtra * $q;
        if ($abx) $abaixo++;
        if ($extra > 0.005) $comExtra++;
    }

    // Conferência com o Obs do A&M: o texto das campanhas ("Observação para o A&M") deveria estar lá.
    $obsOk = null;
    if ($obsEsperada !== null) {
        $norm = fn($s) => preg_replace('/\s+/', ' ', mb_strtolower(trim((string)$s), 'UTF-8'));
        $obsOk = true;
        foreach (explode(', ', $obsEsperada) as $parte) {
            if ($parte !== '' && mb_strpos($norm($p['obs'] ?? ''), $norm($parte), 0, 'UTF-8') === false) { $obsOk = false; break; }
        }
    }

    return ['itens' => $itens, 'tot' => $tot, 'abaixo' => $abaixo, 'com_extra' => $comExtra,
            'ok' => $cont['ok'], 'acima' => $cont['acima'], 'sem_campanha' => $cont['sem_campanha'],
            'campanhas' => $campanhas, 'obs_esperada' => $obsEsperada, 'obs_ok' => $obsOk,
            // desativadas citadas no Obs E atingidas no pedido (as citadas mas não atingidas ficam de fora)
            'via_obs' => array_values(array_intersect($viaObs, array_keys($campanhas)))];
}

/**
 * Gera o pedido bonificado das campanhas de bonificação FIXA acionadas pela venda.
 * Bonificação selecionável é tratada à parte (ver detectarBonificacaoSelecionavel()).
 *
 * @param array $itensVenda  itens da venda: ['produto_id','qtd','linha','grupo','subgrupo','preco']
 * @return array  itens bonificados criados
 */
function gerarBonificacaoCampanha(int $clienteId, int $canalVendaId, string $supervisor, string $dataPedido, array $itensVenda, ?string $refNumero = null): array {
    $ctx = ctxCampanha($itensVenda, $canalVendaId, $clienteId);
    $bonusAcc = [];
    $codigosAcionados = [];
    foreach (campanhasAgrupadas() as $code => $g) {
        if (($g['rows'][0]['tipo'] ?? 'desconto') !== 'bonificacao') continue;
        if (($g['rows'][0]['bonif_modo'] ?? 'fixo') !== 'fixo') continue;   // selecionável é à parte
        $r = avaliarCampanhaTrigger($g['rows'], $g['conds'], $ctx);
        if (!$r['acionada']) continue;
        $mult = max(1, (int)$r['mult']);

        $bp = db()->prepare("SELECT produto_id, quantidade FROM campanha_bonificacao WHERE codigo_campanha = ?");
        $bp->execute([$code]);
        $temBonus = false;
        foreach ($bp->fetchAll() as $b) {
            $pid = (int)$b['produto_id']; $q = (int)$b['quantidade'] * $mult;
            if ($pid && $q > 0) { $bonusAcc[$pid] = ($bonusAcc[$pid] ?? 0) + $q; $temBonus = true; }
        }
        if ($temBonus) $codigosAcionados[] = $code;
    }
    if (!$bonusAcc) return [];

    $obs = 'Bonificação automática de campanha' . ($refNumero ? ' (ref. ' . $refNumero . ')' : '')
         . ($codigosAcionados ? ' — ' . implode(', ', $codigosAcionados) : '');
    return criarPedidoBonificado($clienteId, $supervisor, $dataPedido, $bonusAcc, $obs);
}

/** Formata uma linha de produto para o pool de bonificação selecionável. */
function _bonifProdRow(array $p): array {
    return [
        'id'        => (int)$p['id'],
        'codigo'    => $p['codigo_produto'],
        'descricao' => nomeProdutoCliente($p['id'], $p['descricao_pt']),
        'preco'     => (float)$p['preco'],
        'multiplo'  => max(1.0, (float)($p['multiplo'] ?? 1)),
    ];
}

/** Pool de bônus selecionável pela lista fixa (campanha_bonificacao). */
function poolProdutosBonifLista(string $codigo): array {
    $lp = db()->prepare("SELECT p.id, p.codigo_produto, p.descricao_pt, p.multiplo,
                                COALESCE(t.preco_network, p.vendas_varejo, 0) AS preco
                         FROM campanha_bonificacao cb
                         JOIN produtos p ON p.id = cb.produto_id
                         LEFT JOIN tabela_precos t ON t.produto_id = p.id AND t.status = 'ativo'
                         WHERE cb.codigo_campanha = ? AND p.status = 'ativo' ORDER BY p.descricao_pt");
    $lp->execute([$codigo]);
    return array_map('_bonifProdRow', $lp->fetchAll());
}

/** Pool de bônus selecionável por categoria/produto (campanha_bonif_pool). */
function poolProdutosBonifCategoria(string $codigo): array {
    try {
        $ap = db()->prepare("SELECT alvo_tipo, alvo_valor FROM campanha_bonif_pool WHERE codigo_campanha = ?");
        $ap->execute([$codigo]);
        $alvos = $ap->fetchAll();
    } catch (PDOException $e) { return []; }
    if (!$alvos) return [];

    $cond = []; $params = [];
    foreach ($alvos as $a) {
        $val = trim($a['alvo_valor']);
        switch ($a['alvo_tipo']) {
            case 'linha':    $cond[] = 'p.linha = ?';    $params[] = $val; break;
            case 'grupo':    $cond[] = 'p.grupo = ?';    $params[] = $val; break;
            case 'subgrupo': $cond[] = 'p.subgrupo = ?'; $params[] = $val; break;
            case 'produto':  $cond[] = 'p.id = ?';       $params[] = (int)$val; break;
        }
    }
    if (!$cond) return [];
    $sql = "SELECT p.id, p.codigo_produto, p.descricao_pt, p.multiplo,
                   COALESCE(t.preco_network, p.vendas_varejo, 0) AS preco
            FROM produtos p
            LEFT JOIN tabela_precos t ON t.produto_id = p.id AND t.status = 'ativo'
            WHERE p.status = 'ativo' AND (" . implode(' OR ', $cond) . ") ORDER BY p.descricao_pt";
    $st = db()->prepare($sql);
    $st->execute($params);
    return array_map('_bonifProdRow', $st->fetchAll());
}

/**
 * Detecta campanhas de bonificação SELECIONÁVEL acionadas pela venda. Não cria
 * pedido: retorna a lista de campanhas para o cliente escolher os bônus no
 * fechamento (até o limite de quantidade ou valor, multiplicado por mult).
 *
 * @return array  [['codigo'=>, 'mult'=>, 'limite_tipo'=>'quantidade'|'valor',
 *                  'limite'=>float, 'produtos'=>[['id','codigo','descricao','preco']...]], ...]
 */
function detectarBonificacaoSelecionavel(array $itensVenda, int $canalVendaId, int $clienteId = 0): array {
    $ctx = ctxCampanha($itensVenda, $canalVendaId, $clienteId);
    $out = [];
    foreach (campanhasAgrupadas() as $code => $g) {
        if (($g['rows'][0]['tipo'] ?? 'desconto') !== 'bonificacao') continue;
        if (($g['rows'][0]['bonif_modo'] ?? 'fixo') !== 'selecionavel') continue;
        $r = avaliarCampanhaTrigger($g['rows'], $g['conds'], $ctx);
        if (!$r['acionada']) continue;
        $mult = max(1, (int)$r['mult']);

        // Pool de produtos elegíveis: por categoria (campanha_bonif_pool) ou
        // pela lista fixa de produtos (campanha_bonificacao).
        $selModo = ($g['rows'][0]['bonif_selec_modo'] ?? 'produtos') === 'categoria' ? 'categoria' : 'produtos';
        $produtos = $selModo === 'categoria'
            ? poolProdutosBonifCategoria((string)$code)
            : poolProdutosBonifLista((string)$code);
        if (!$produtos) continue;

        $limiteTipo = ($g['rows'][0]['bonif_limite_tipo'] ?? 'quantidade') === 'valor' ? 'valor' : 'quantidade';
        $limite     = (float)($g['rows'][0]['bonif_limite_valor'] ?? 0) * $mult;
        if ($limite <= 0) continue;
        $out[] = [
            'codigo'      => $code,
            'mult'        => $mult,
            'limite_tipo' => $limiteTipo,
            'limite'      => $limite,
            'moeda'       => 'BRL', // campanhas regulares usam preço Network (BRL)
            'produtos'    => $produtos,
        ];
    }
    return $out;
}

/** Percentual do bonus de exportacao sobre o valor da venda. */
define('BONUS_EXPORTACAO_PCT', 5.0);

/** Indica se o canal de venda informado e o de Exportacao (pelo nome do canal). */
function canalEhExportacao(int $canalVendaId): bool {
    if ($canalVendaId <= 0) return false;
    static $cache = [];
    if (!array_key_exists($canalVendaId, $cache)) {
        $nome = '';
        try {
            $st = db()->prepare('SELECT canal FROM canal_venda WHERE id = ?');
            $st->execute([$canalVendaId]);
            $nome = (string)$st->fetchColumn();
        } catch (PDOException $e) { /* sem canal */ }
        $cache[$canalVendaId] = (stripos($nome, 'export') !== false);
    }
    return $cache[$canalVendaId];
}

/**
 * Bonus de exportacao: 5% (BONUS_EXPORTACAO_PCT) do valor da venda para o cliente
 * escolher entre TODOS os produtos ativos. Respeita a MOEDA do cliente: o valor base
 * e os precos dos produtos sao na moeda informada (BRL/USD/EUR), usando a coluna de
 * preco correspondente (colPrecoMoeda). Retorna uma "campanha selecionavel" no mesmo
 * formato de detectarBonificacaoSelecionavel() (com a chave 'moeda'), ou [] quando o
 * limite e zero ou nao ha produtos com preco.
 */
function bonusExportacaoSelecionavel(float $valorBase, string $moeda = 'BRL'): array {
    $limite = round($valorBase * (BONUS_EXPORTACAO_PCT / 100), 2);
    if ($limite <= 0) return [];
    $col = colPrecoMoeda($moeda); // t.preco_padrao | t.preco_dolar | t.preco_euro
    // USD/EUR: só o preço na moeda (Network e varejo estão em R$ e seriam lidos como US$/€);
    // BRL: preço padrão, senão Network, senão varejo (canal-venda-spec#bonus-exportacao)
    $precoSql = strtoupper($moeda) === 'BRL'
        ? "COALESCE($col, t.preco_network, p.vendas_varejo, 0)"
        : "COALESCE($col, 0)";
    $rows = db()->query("SELECT p.id, p.codigo_produto, p.descricao_pt, p.multiplo,
                                $precoSql AS preco
                         FROM produtos p
                         LEFT JOIN tabela_precos t ON t.produto_id = p.id AND t.status = 'ativo'
                         WHERE p.status = 'ativo' ORDER BY p.descricao_pt")->fetchAll();
    $produtos = [];
    foreach ($rows as $p) {
        $preco = (float)$p['preco'];
        if ($preco <= 0) continue;   // sem preco nao da para bonificar por valor
        $produtos[] = [
            'id'        => (int)$p['id'],
            'codigo'    => $p['codigo_produto'],
            'descricao' => nomeProdutoCliente($p['id'], $p['descricao_pt']),
            'preco'     => $preco,
            'multiplo'  => max(1.0, (float)($p['multiplo'] ?? 1)),
        ];
    }
    if (!$produtos) return [];
    return [
        'codigo'      => 'EXPORTACAO ' . rtrim(rtrim(number_format(BONUS_EXPORTACAO_PCT, 2, ',', '.'), '0'), ',') . '%',
        'mult'        => 1,
        'limite_tipo' => 'valor',
        'limite'      => $limite,
        'moeda'       => strtoupper($moeda),
        'produtos'    => $produtos,
    ];
}

/**
 * Lê a "Listagem Resumida" de compras do A&M (Matéria Prima ou Materiais de Embalagem) em .xlsx.
 * Layout: linha 2 = empresa ("005 - NETWORK ..."), linha 3 = "Tipo: <tipo> De: dd/mm/aaaa Até: dd/mm/aaaa";
 * depois blocos "Produto | <cód> - <nome>", cabeçalho "Data | Valor Unitário | Quantidade | Unidade | NF | Empresa"
 * e as compras (Data = número de série do Excel; Empresa = fornecedor "<cód> - <nome>").
 * Retorna ['tipo'=>'mp'|'emb'|null, 'empresa', 'ini', 'fim', 'linhas'=>[...], 'avisos'=>[...]] ou lança Exception.
 */
/**
 * Lê a 1ª planilha de um .xlsx (ZipArchive + SimpleXML, sem lib) e devolve as linhas como
 * [nº da linha => [índice da coluna (A = 0) => valor em texto]]. Linhas vazias não vêm.
 */
function xlsxLerLinhas(string $path): array {
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) throw new Exception('Arquivo não é um .xlsx válido.');
    $ss = [];
    if (($xml = $zip->getFromName('xl/sharedStrings.xml')) !== false) {
        $sx = simplexml_load_string($xml);
        foreach ($sx->si as $si) {
            $txt = isset($si->t) ? (string)$si->t : '';
            if (isset($si->r)) { $txt = ''; foreach ($si->r as $r) $txt .= (string)$r->t; }
            $ss[] = $txt;
        }
    }
    $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
    if ($sheet === false) {   // exportações que não nomeiam a 1ª planilha como sheet1.xml
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $n = $zip->getNameIndex($i);
            if (preg_match('#^xl/worksheets/[^/]+\.xml$#', $n)) { $sheet = $zip->getFromName($n); break; }
        }
    }
    $zip->close();
    if ($sheet === false) throw new Exception('Planilha não encontrada no arquivo.');
    $sx = simplexml_load_string($sheet);

    $colIdx = function (string $ref): int {
        $n = 0;
        foreach (str_split(preg_replace('/\d+/', '', $ref)) as $ch) $n = $n * 26 + ord($ch) - 64;
        return $n - 1;
    };
    $linhas = [];
    foreach ($sx->sheetData->row as $row) {
        $c = [];
        foreach ($row->c as $cell) {
            $t = (string)$cell['t'];
            $v = $t === 'inlineStr' ? (string)$cell->is->t : (string)$cell->v;
            if ($t === 's') $v = $ss[(int)$v] ?? '';
            if (($v = trim($v)) !== '') $c[$colIdx((string)$cell['r'])] = $v;
        }
        if ($c) $linhas[(int)$row['r']] = $c;
    }
    return $linhas;
}

function custosInsumosLerXlsx(string $path): array {
    $codNome = function (string $s): array {
        $s = trim(preg_replace('/\s+/u', ' ', $s));
        return preg_match('/^(\S+)\s*-\s*(.*)$/u', $s, $m) ? [$m[1], trim($m[2])] : ['', $s];
    };
    $dataBr = fn($s) => preg_match('#(\d{2})/(\d{2})/(\d{4})#', $s, $m) ? "$m[3]-$m[2]-$m[1]" : null;

    $res = ['tipo' => null, 'empresa' => null, 'ini' => null, 'fim' => null, 'linhas' => [], 'avisos' => []];
    $insumo = null;
    foreach (xlsxLerLinhas($path) as $rowNum => $c) {
        $a = $c[0] ?? '';
        if (preg_match('/^Tipo:\s*(.*?)\s+De:\s*(\S+)\s+At[ée]:\s*(\S+)/iu', $a, $m)) {
            $tipoTxt = mb_strtolower($m[1]);
            $res['tipo'] = strpos($tipoTxt, 'embalag') !== false ? 'emb' : (strpos($tipoTxt, 'mat') !== false ? 'mp' : null);
            $res['ini'] = $dataBr($m[2]);
            $res['fim'] = $dataBr($m[3]);
            continue;
        }
        if ($res['empresa'] === null && preg_match('/^\d+\s*-\s*\S/u', $a) && !isset($c[1])) { $res['empresa'] = $a; continue; }
        if (mb_strtolower($a) === 'produto') { $insumo = $codNome($c[1] ?? ''); continue; }
        if (mb_strtolower($a) === 'data') continue;
        if (!$insumo) continue;

        if (is_numeric($a)) $data = gmdate('Y-m-d', ((int)$a - 25569) * 86400);
        else $data = $dataBr($a);
        $vu  = $c[1] ?? '';
        $qtd = $c[2] ?? '';
        if (!$data || !is_numeric($vu) || !is_numeric($qtd)) {
            $res['avisos'][] = 'Linha ' . $rowNum . ' ignorada (data/valor/quantidade inválidos).';
            continue;
        }
        [$fCod, $fNome] = $codNome($c[5] ?? '');
        $res['linhas'][] = [
            'insumo_codigo' => $insumo[0], 'insumo_nome' => $insumo[1], 'data' => $data,
            'valor_unitario' => round((float)$vu, 6), 'quantidade' => round((float)$qtd, 4),
            'unidade' => mb_strtoupper($c[3] ?? ''), 'nf' => $c[4] ?? '',
            'fornecedor_codigo' => $fCod, 'fornecedor_nome' => $fNome,
        ];
    }
    if (!$res['tipo']) throw new Exception('Não encontrei a linha "Tipo: ... De: ... Até: ..." — o arquivo não parece a Listagem Resumida de Matéria Prima ou Materiais de Embalagem do A&M.');
    if (!$res['linhas']) throw new Exception('Nenhuma compra encontrada no arquivo.');
    if (!$res['ini'] || !$res['fim']) {
        $datas = array_column($res['linhas'], 'data');
        $res['ini'] = min($datas); $res['fim'] = max($datas);
    }
    return $res;
}

/**
 * Grava o resultado de custosInsumosLerXlsx(). Reimportação: apaga as compras do mesmo tipo/empresa
 * dentro do período do arquivo (De/Até) e grava as novas — importar a mesma listagem de novo não duplica.
 */
function custosInsumosImportar(array $dados, string $arquivo): array {
    $pdo = db();
    $u = usuario();
    $pdo->beginTransaction();
    try {
        // Observações dos movimentos que serão substituídos: guardadas pela chave natural da linha (+ nº da ocorrência,
        // pois a mesma NF pode ter linhas idênticas) e devolvidas às linhas equivalentes do arquivo novo.
        $obsKey = fn(array $l, int $n) => implode('|', [$l['insumo_codigo'], $l['data'], (string)$l['nf'], (string)$l['fornecedor_codigo'],
                                                         (string)$l['unidade'], number_format((float)$l['quantidade'], 4, '.', ''),
                                                         number_format((float)$l['valor_unitario'], 6, '.', ''), $n]);
        $st = $pdo->prepare('SELECT id, insumo_codigo, data, nf, fornecedor_codigo, unidade, quantidade, valor_unitario, observacao, obs_usuario, obs_em
                             FROM custos_insumos_compras WHERE tipo = ? AND COALESCE(empresa,"") = ? AND data BETWEEN ? AND ? ORDER BY id');
        $st->execute([$dados['tipo'], (string)$dados['empresa'], $dados['ini'], $dados['fim']]);
        $obsAnt = []; $occ = [];
        foreach ($st->fetchAll() as $l) {
            $k0 = $obsKey($l, 0); $n = $occ[$k0] = ($occ[$k0] ?? 0) + 1;
            if (($l['observacao'] ?? '') !== '') $obsAnt[$obsKey($l, $n)] = [$l['observacao'], $l['obs_usuario'], $l['obs_em'], (int)$l['id']];
        }
        $del = $pdo->prepare('DELETE FROM custos_insumos_compras WHERE tipo = ? AND COALESCE(empresa,"") = ? AND data BETWEEN ? AND ?');
        $del->execute([$dados['tipo'], (string)$dados['empresa'], $dados['ini'], $dados['fim']]);
        $subst = $del->rowCount();
        $pdo->prepare('INSERT INTO custos_insumos_importacoes (tipo, empresa, periodo_ini, periodo_fim, arquivo, linhas, substituidas, usuario_id, usuario_nome)
                       VALUES (?,?,?,?,?,?,?,?,?)')
            ->execute([$dados['tipo'], $dados['empresa'], $dados['ini'], $dados['fim'], mb_substr($arquivo, 0, 200),
                       count($dados['linhas']), $subst, $u['id'] ?? null, $u['nome'] ?? null]);
        $impId = (int)$pdo->lastInsertId();
        $ins = $pdo->prepare('INSERT INTO custos_insumos_compras (importacao_id, tipo, empresa, insumo_codigo, insumo_nome, data, valor_unitario,
                                  quantidade, unidade, nf, fornecedor_codigo, fornecedor_nome, observacao, obs_usuario, obs_em)
                               VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $occ = []; $relog = [];
        foreach ($dados['linhas'] as $l) {
            $k0 = $obsKey($l, 0); $n = $occ[$k0] = ($occ[$k0] ?? 0) + 1;
            $o = $obsAnt[$obsKey($l, $n)] ?? [null, null, null, 0];
            $ins->execute([$impId, $dados['tipo'], $dados['empresa'], $l['insumo_codigo'], $l['insumo_nome'], $l['data'], $l['valor_unitario'],
                           $l['quantidade'], $l['unidade'], $l['nf'], $l['fornecedor_codigo'], $l['fornecedor_nome'], $o[0], $o[1], $o[2]]);
            if ($o[3]) $relog[$o[3]] = (int)$pdo->lastInsertId();
        }
        // O log de observações aponta para o id da compra: acompanha o movimento para o id novo.
        $upLog = $pdo->prepare('UPDATE custos_insumos_obs_log SET compra_id = ? WHERE compra_id = ?');
        foreach ($relog as $old => $new) $upLog->execute([$new, $old]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return ['importacao_id' => $impId, 'linhas' => count($dados['linhas']), 'substituidas' => $subst];
}

/** Coluna da planilha de cadastro usada como classificação dos insumos (P = 16ª coluna). */
const CUSTOS_CADASTRO_COLUNA = 15;

/**
 * Lê a planilha de cadastro de materiais (exportada do A&M) e tira, de cada material, o código e o valor
 * da coluna P (classificação usada como filtro no relatório de custos). O layout não é fixo: a coluna do
 * código é a que mais casa com os códigos já importados nas compras (aceita "601351" ou "601351 - NOME");
 * o rótulo do filtro é o cabeçalho da coluna P (última linha de texto acima dos dados).
 * Retorna ['rotulo', 'linhas' => [['insumo_codigo', 'insumo_nome', 'grupo'], ...]] ou lança Exception.
 */
function custosInsumosLerCadastroXlsx(string $path): array {
    $rows = xlsxLerLinhas($path);
    $colP = CUSTOS_CADASTRO_COLUNA;
    $cod = fn($v) => preg_match('/^(\d{3,})(?:\.0+)?(?:\s*-\s*(.*))?$/u', trim((string)$v), $m) ? [$m[1], trim($m[2] ?? '')] : null;

    $conhecidos = array_flip(db()->query('SELECT DISTINCT insumo_codigo FROM custos_insumos_compras')->fetchAll(PDO::FETCH_COLUMN));
    $acertos = [];
    foreach ($rows as $c) {
        foreach ($c as $i => $v) {
            if ($i === $colP || !($k = $cod($v))) continue;
            $acertos[$i] = ($acertos[$i] ?? 0) + (isset($conhecidos[$k[0]]) ? 1000 : 1);   // casar com compra pesa mais
        }
    }
    if (!$acertos) throw new Exception('Não encontrei uma coluna com códigos de material na planilha.');
    arsort($acertos);
    $colCod = array_key_first($acertos);

    // Coluna do nome: cabeçalho "Descrição"/"Nome"/"Material" na linha de cabeçalho (se houver).
    $res = ['rotulo' => null, 'linhas' => []];
    $colNome = null; $cab = [];
    foreach ($rows as $c) {
        $k = $cod($c[$colCod] ?? '');
        if (!$k) {
            if (!$res['linhas']) $cab = $c;   // última linha sem código antes dos dados = cabeçalho
            continue;
        }
        if ($colNome === null) {
            $colNome = false;
            foreach ($cab as $i => $v) if ($i !== $colCod && preg_match('/descri|nome|material|produto/iu', $v)) { $colNome = $i; break; }
            $res['rotulo'] = isset($cab[$colP]) && !is_numeric($cab[$colP]) ? mb_substr($cab[$colP], 0, 100) : null;
        }
        $res['linhas'][$k[0]] = [
            'insumo_codigo' => $k[0],
            'insumo_nome'   => mb_substr($k[1] !== '' ? $k[1] : ($colNome !== false ? ($c[$colNome] ?? '') : ''), 0, 200),
            // "60008  608-BISNAGA" → "BISNAGA" (o A&M põe os códigos do sub grupo na frente do nome)
            'grupo'         => mb_substr(preg_replace('/^(\d+\s+)?\d+\s*-\s*/u', '', trim(preg_replace('/\s+/u', ' ', $c[$colP] ?? ''))), 0, 150),
        ];
    }
    if (!$res['linhas']) throw new Exception('Nenhum material encontrado na planilha de cadastro.');
    if (!array_filter(array_column($res['linhas'], 'grupo'), 'strlen')) {
        throw new Exception('A coluna P está vazia em todas as linhas — confira se é a planilha de cadastro de materiais.');
    }
    $res['linhas'] = array_values($res['linhas']);
    return $res;
}

/**
 * Grava o cadastro lido por custosInsumosLerCadastroXlsx(). Substitui o cadastro inteiro do tipo
 * (a planilha é a lista completa de materiais). Registra em custos_insumos_importacoes com empresa = "CADASTRO".
 */
function custosInsumosImportarCadastro(string $tipo, array $dados, string $arquivo): array {
    $pdo = db();
    $u = usuario();
    $pdo->beginTransaction();
    try {
        $del = $pdo->prepare('DELETE FROM custos_insumos_cadastro WHERE tipo = ?');
        $del->execute([$tipo]);
        $subst = $del->rowCount();
        $ins = $pdo->prepare('INSERT INTO custos_insumos_cadastro (tipo, insumo_codigo, insumo_nome, grupo, rotulo) VALUES (?,?,?,?,?)');
        foreach ($dados['linhas'] as $l) $ins->execute([$tipo, $l['insumo_codigo'], $l['insumo_nome'], $l['grupo'], $dados['rotulo']]);
        $pdo->prepare('INSERT INTO custos_insumos_importacoes (tipo, empresa, arquivo, linhas, substituidas, usuario_id, usuario_nome)
                       VALUES (?,?,?,?,?,?,?)')
            ->execute([$tipo, 'CADASTRO', mb_substr($arquivo, 0, 200), count($dados['linhas']), $subst, $u['id'] ?? null, $u['nome'] ?? null]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    $st = $pdo->prepare('SELECT COUNT(DISTINCT c.insumo_codigo) FROM custos_insumos_compras c
                         JOIN custos_insumos_cadastro k ON k.tipo = c.tipo AND k.insumo_codigo = c.insumo_codigo WHERE c.tipo = ?');
    $st->execute([$tipo]);
    return ['linhas' => count($dados['linhas']), 'com_compra' => (int)$st->fetchColumn(),
            'grupos' => count(array_unique(array_filter(array_column($dados['linhas'], 'grupo'), 'strlen')))];
}

/**
 * Devolve $valor ao saldo dos créditos do cliente, na ordem inversa do consumo (do mais recente ao mais
 * antigo), e retorna quanto foi de fato devolvido (limitado ao que estava utilizado).
 */
function devolverCreditoCliente(int $clienteId, float $valor): float {
    $pdo = db();
    $restante = $valor; $devolvido = 0.0;
    $iniciouTx = !$pdo->inTransaction();
    if ($iniciouTx) $pdo->beginTransaction();
    try {
        $cs = $pdo->prepare('SELECT id, valor_utilizado FROM creditos WHERE cliente_id = ? AND valor_utilizado > 0 ORDER BY data DESC, id DESC FOR UPDATE');
        $cs->execute([$clienteId]);
        foreach ($cs->fetchAll() as $c) {
            if ($restante <= 0.001) break;
            $tira = min($restante, (float)$c['valor_utilizado']);
            $pdo->prepare('UPDATE creditos SET valor_utilizado = valor_utilizado - ? WHERE id = ?')->execute([$tira, $c['id']]);
            $restante  -= $tira;
            $devolvido += $tira;
        }
        if ($iniciouTx) $pdo->commit();
    } catch (Throwable $e) {
        if ($iniciouTx && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    return $devolvido;
}

/**
 * Limite do crédito de um pedido/lote: (valor do pedido em R$ − NF) − desconto Pix, nunca negativo.
 * NF = Σ qtd × preço Network × (1 + IPI/100). Chamar DEPOIS de recalcularDescontoPix().
 */
function limiteCreditoPedido(int $anyId): float {
    $st = db()->prepare('SELECT lote_id FROM pedidos WHERE id = ?');
    $st->execute([$anyId]);
    $lote = $st->fetchColumn();
    $where = $lote ? 'p.lote_id = ?' : 'p.id = ?';
    $q = db()->prepare("SELECT COALESCE(SUM(p.valor_total * (CASE WHEN p.moeda <> 'BRL' AND p.cotacao > 0 THEN p.cotacao ELSE 1 END)),0) AS total,
            COALESCE(SUM(p.quantidade_total * COALESCE(t.preco_network,0) * (1 + COALESCE(n.ipi,0)/100)),0) AS nf,
            COALESCE(SUM(COALESCE(p.desconto_pagamento,0)),0) AS pix
        FROM pedidos p
        LEFT JOIN produtos pr     ON pr.id = p.produto_id
        LEFT JOIN tabela_precos t ON t.produto_id = pr.id
        LEFT JOIN ncm n           ON n.id = pr.ncm_id
        WHERE $where");
    $q->execute([$lote ?: $anyId]);
    $r = $q->fetch();
    return round(max(0, (float)$r['total'] - (float)$r['nf'] - (float)$r['pix']), 2);
}

/**
 * Revalida o crédito aplicado ao pedido/lote: se passou do limite (ver limiteCreditoPedido), reduz o crédito
 * ao limite e devolve a diferença ao saldo do cliente. Retorna null se nada mudou, ou
 * ['antes'=>, 'depois'=>, 'devolvido'=>].
 */
function ajustarCreditoPedido(int $anyId): ?array {
    $pdo = db();
    $st = $pdo->prepare('SELECT lote_id, cliente_id FROM pedidos WHERE id = ?');
    $st->execute([$anyId]);
    $ped = $st->fetch();
    if (!$ped) return null;
    if ($ped['lote_id']) {
        $q = $pdo->prepare('SELECT id, credito_utilizado FROM pedidos WHERE lote_id = ? AND credito_utilizado > 0 AND credito_devolvido IS NULL LIMIT 1');
        $q->execute([$ped['lote_id']]);
    } else {
        $q = $pdo->prepare('SELECT id, credito_utilizado FROM pedidos WHERE id = ? AND credito_utilizado > 0 AND credito_devolvido IS NULL');
        $q->execute([$anyId]);
    }
    $linha = $q->fetch();
    if (!$linha) return null;
    $antes  = (float)$linha['credito_utilizado'];
    $limite = limiteCreditoPedido($anyId);
    if ($antes <= $limite + 0.001) return null;

    $depois = $limite;
    $iniciouTx = !$pdo->inTransaction();
    if ($iniciouTx) $pdo->beginTransaction();
    try {
        $devolvido = devolverCreditoCliente((int)$ped['cliente_id'], $antes - $depois);
        $pdo->prepare('UPDATE pedidos SET credito_utilizado = ? WHERE id = ?')->execute([$depois > 0.001 ? $depois : null, $linha['id']]);
        if ($iniciouTx) $pdo->commit();
    } catch (Throwable $e) {
        if ($iniciouTx && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    return ['antes' => $antes, 'depois' => $depois, 'devolvido' => $devolvido];
}

/**
 * Próximo número de pedido: PAAMMNNNNN (P + ano 2 dígitos + mês 2 dígitos + sequência de 5 dígitos que volta a
 * 00001 todo mês). Atômico e sem repetição; um número por lote (spec pedidos/pedido-admin-spec.md#novo).
 */
function proximoNumeroPedido(): string {
    $pdo = db();
    $ym = date('ym');
    $pdo->prepare('INSERT INTO pedido_numeracao (ym, ultimo) VALUES (?, LAST_INSERT_ID(1)) ON DUPLICATE KEY UPDATE ultimo = LAST_INSERT_ID(ultimo + 1)')->execute([$ym]);
    $n = (int)$pdo->lastInsertId();
    if ($n > 99999) throw new Exception('Limite de 99.999 pedidos no mês atingido.');
    return 'P' . $ym . str_pad((string)$n, 5, '0', STR_PAD_LEFT);
}

/** O usuário atual pode ver/agir neste pedido? Supervisor só nos clientes da própria carteira; os demais perfis em todos. */
function pedidoVisivelAoUsuario(int $pedidoId): bool {
    $u = usuario();
    if (!$u) return false;
    if (($u['tipo'] ?? '') !== 'supervisor') return true;
    $st = db()->prepare('SELECT 1 FROM pedidos p JOIN clientes c ON c.id = p.cliente_id WHERE p.id = ? AND COALESCE(c.supervisor, c.vendedor) = ?');
    $st->execute([$pedidoId, $u['nome']]);
    return (bool)$st->fetchColumn();
}

/**
 * Devolve ao saldo do cliente o crédito que um pedido cancelado/reprovado usou.
 * O consumo é FIFO (mais antigo primeiro) e não guarda quais créditos cada pedido abateu;
 * por isso a devolução desfaz o consumo na ordem inversa (crédito mais novo com uso primeiro).
 * Idempotente: pedidos.credito_devolvido marca o valor já devolvido (credito_utilizado é mantido como histórico).
 * Retorna o valor devolvido (0 se não havia crédito a devolver).
 */
function devolverCreditoPedido(int $pedidoId): float {
    $pdo = db();
    $st = $pdo->prepare('SELECT lote_id, cliente_id FROM pedidos WHERE id = ?');
    $st->execute([$pedidoId]);
    $ped = $st->fetch();
    if (!$ped) return 0.0;

    // O crédito fica gravado no primeiro item do lote (ou no próprio pedido, se não houver lote)
    if ($ped['lote_id']) {
        $q = $pdo->prepare('SELECT id, credito_utilizado FROM pedidos WHERE lote_id = ? AND credito_utilizado > 0 AND credito_devolvido IS NULL LIMIT 1');
        $q->execute([$ped['lote_id']]);
    } else {
        $q = $pdo->prepare('SELECT id, credito_utilizado FROM pedidos WHERE id = ? AND credito_utilizado > 0 AND credito_devolvido IS NULL');
        $q->execute([$pedidoId]);
    }
    $linha = $q->fetch();
    if (!$linha) return 0.0;

    $restante = (float)$linha['credito_utilizado'];
    $devolvido = 0.0;
    $iniciouTx = !$pdo->inTransaction();
    if ($iniciouTx) $pdo->beginTransaction();
    try {
        $devolvido = devolverCreditoCliente((int)$ped['cliente_id'], $restante);
        $pdo->prepare('UPDATE pedidos SET credito_devolvido = ? WHERE id = ?')->execute([$devolvido, $linha['id']]);
        if ($iniciouTx) $pdo->commit();
    } catch (Throwable $e) {
        if ($iniciouTx && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    return $devolvido;
}
