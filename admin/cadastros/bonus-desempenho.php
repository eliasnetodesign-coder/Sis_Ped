<?php
require_once __DIR__ . '/../../config.php';
$u = usuario();

// Acesso: Comercial (e equivalentes) + Financeiro
$tiposComercial  = ['comercial', 'supervisor', 'tecnologia da informacao'];
$tiposFinanceiro = ['financeiro', 'tecnologia da informacao'];
if (!$u || !in_array($u['tipo'], array_merge($tiposComercial, $tiposFinanceiro))) {
    flash('danger', 'Acesso restrito.');
    header('Location: ' . BASE_URL . '/admin/dashboard.php');
    exit;
}
$isComercial  = in_array($u['tipo'], $tiposComercial);
$isFinanceiro = in_array($u['tipo'], $tiposFinanceiro);

// Calcula o valor do BD (faturamento faturado do trimestre x % bônus do cliente)
function bdCalcValor($cliId, $tri, $ano) {
    $m1 = ($tri - 1) * 3 + 1;
    $m3 = $tri * 3;
    $dIni = sprintf('%04d-%02d-01', $ano, $m1);
    $dFim = date('Y-m-t', mktime(0, 0, 0, $m3, 1, $ano));
    $stmt = db()->prepare("
        SELECT CAST(c.bonus_desempenho AS DECIMAL(10,2)) AS pct,
               COALESCE(SUM(CASE WHEN p.status='faturado' AND COALESCE(p.data_faturamento, p.data_pedido) BETWEEN ? AND ? THEN p.valor_total * (CASE WHEN p.moeda <> 'BRL' AND p.cotacao > 0 THEN p.cotacao ELSE 1 END) ELSE 0 END), 0) AS fat
        FROM clientes c
        LEFT JOIN pedidos p ON p.cliente_id = c.id
        WHERE c.id = ?
        GROUP BY c.id
    ");
    $stmt->execute([$dIni, $dFim, $cliId]);
    $r = $stmt->fetch();
    if (!$r) return 0.0;
    return round((float)$r['fat'] * (float)$r['pct'] / 100, 2);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['acao'] ?? '', ['aprovado', 'reprovado'])) {
    $cliId = (int)$_POST['cliente_id'];
    $pTri  = (int)$_POST['tri'];
    $pAno  = (int)$_POST['ano'];
    $acao  = $_POST['acao'];
    $motivo = mb_substr(trim((string)($_POST['motivo'] ?? '')), 0, 255);
    $etapa = $_POST['etapa'] === 'financeiro' ? 'financeiro' : 'comercial';

    // Valida permissão para a etapa
    $permitido = ($etapa === 'comercial' && $isComercial) || ($etapa === 'financeiro' && $isFinanceiro);

    // Usuário supervisor só age sobre os próprios clientes
    if ($permitido && $u['tipo'] === 'supervisor') {
        $sv = db()->prepare('SELECT COALESCE(supervisor, vendedor) FROM clientes WHERE id = ?');
        $sv->execute([$cliId]);
        if ((string)$sv->fetchColumn() !== (string)$u['nome']) $permitido = false;
    }

    // Etapa Financeiro exige aprovação prévia do Comercial
    if ($permitido && $etapa === 'financeiro') {
        $cl = db()->prepare("SELECT acao FROM bonus_desempenho_logs WHERE cliente_id=? AND trimestre=? AND ano=? AND etapa='comercial' ORDER BY id DESC LIMIT 1");
        $cl->execute([$cliId, $pTri, $pAno]);
        if ($cl->fetchColumn() !== 'aprovado') $permitido = false;
    }

    // Só se aprova depois do fim do trimestre (reprovar pode a qualquer momento)
    $trimestreAberto = $acao === 'aprovado' && date('Y-m-d') <= date('Y-m-t', mktime(0, 0, 0, max(1, min(4, $pTri)) * 3, 1, $pAno));
    if ($permitido && $acao === 'reprovado' && $motivo === '') {
        flash('danger', 'Informe o motivo da reprovação.');
    } elseif ($permitido && $trimestreAberto) {
        flash('danger', 'O trimestre ainda não terminou: a aprovação só é liberada após o último dia do período.');
    } elseif ($permitido) {
        // Aprovação do Comercial congela o Valor BD (faturamento do trimestre × %BD nesse momento)
        $valorCongelado = ($etapa === 'comercial' && $acao === 'aprovado') ? bdCalcValor($cliId, $pTri, $pAno) : null;
        db()->prepare('INSERT INTO bonus_desempenho_logs (cliente_id, trimestre, ano, acao, etapa, usuario_nome, valor_bd, motivo) VALUES (?,?,?,?,?,?,?,?)')
           ->execute([$cliId, $pTri, $pAno, $acao, $etapa, $u['nome'], $valorCongelado, $acao === 'reprovado' ? $motivo : null]);

        // Comercial desfaz/refaz a decisão depois do Financeiro: o crédito segue a decisão (spec bonus-desempenho-spec.md#credito)
        if ($etapa === 'comercial') {
            $descBDc = 'BD ' . [1=>'1º', 2=>'2º', 3=>'3º', 4=>'4º'][$pTri] . 'TRI ' . $pAno;
            $exC = db()->prepare('SELECT id FROM creditos WHERE cliente_id=? AND descricao=? LIMIT 1');
            $exC->execute([$cliId, $descBDc]);
            $credC = $exC->fetchColumn();
            if ($credC) {
                $ultC = db()->prepare('SELECT acao FROM creditos_logs WHERE credito_id=? ORDER BY id DESC LIMIT 1');
                $ultC->execute([$credC]);
                $ultCred = $ultC->fetchColumn();
                if ($acao === 'reprovado' && $ultCred !== 'reprovado') {
                    // Reprovou no Comercial com crédito ativo: oculta o crédito da área do cliente
                    db()->prepare('INSERT INTO creditos_logs (credito_id, acao, usuario_nome) VALUES (?,?,?)')
                       ->execute([(int)$credC, 'reprovado', $u['nome']]);
                } elseif ($acao === 'aprovado' && $ultCred === 'reprovado') {
                    // Reaprovou no Comercial: reativa o crédito só se o Financeiro continua aprovado
                    $fl = db()->prepare("SELECT acao FROM bonus_desempenho_logs WHERE cliente_id=? AND trimestre=? AND ano=? AND etapa='financeiro' ORDER BY id DESC LIMIT 1");
                    $fl->execute([$cliId, $pTri, $pAno]);
                    if ($fl->fetchColumn() === 'aprovado') {
                        db()->prepare('INSERT INTO creditos_logs (credito_id, acao, usuario_nome) VALUES (?,?,?)')
                           ->execute([(int)$credC, 'aprovado', $u['nome']]);
                    }
                }
            }
        }

        // Aprovação final do Financeiro: gera/atualiza o crédito visível na área do cliente
        if ($etapa === 'financeiro') {
            $mesesRom = [1=>'1º', 2=>'2º', 3=>'3º', 4=>'4º'];
            $descBD   = 'BD ' . $mesesRom[$pTri] . 'TRI ' . $pAno;
            $hoje     = date('Y-m-d');

            $exStmt = db()->prepare('SELECT id, valor_utilizado FROM creditos WHERE cliente_id=? AND descricao=? LIMIT 1');
            $exStmt->execute([$cliId, $descBD]);
            $ex = $exStmt->fetch();

            if ($acao === 'aprovado') {
                // Valor aprovado pelo Comercial (congelado); logs antigos sem valor recalculam no ato
                $vc = db()->prepare("SELECT valor_bd FROM bonus_desempenho_logs WHERE cliente_id=? AND trimestre=? AND ano=? AND etapa='comercial' AND acao='aprovado' ORDER BY id DESC LIMIT 1");
                $vc->execute([$cliId, $pTri, $pAno]);
                $vcv = $vc->fetchColumn();
                $valor = ($vcv !== false && $vcv !== null) ? round((float)$vcv, 2) : bdCalcValor($cliId, $pTri, $pAno);
                if ($ex) {
                    // Não reduz abaixo do que já foi utilizado
                    db()->prepare("UPDATE creditos SET valor=GREATEST(?, valor_utilizado), data=?, status='ativo' WHERE id=?")
                       ->execute([$valor, $hoje, $ex['id']]);
                    $credId = (int)$ex['id'];
                } else {
                    db()->prepare('INSERT INTO creditos (cliente_id, descricao, observacao_interna, valor, data, usuario_id) VALUES (?,?,?,?,?,?)')
                       ->execute([$cliId, $descBD, 'Gerado automaticamente pelo Bônus de Desempenho.', $valor, $hoje, $u['id']]);
                    $credId = (int)db()->lastInsertId();
                }
                db()->prepare('INSERT INTO creditos_logs (credito_id, acao, usuario_nome) VALUES (?,?,?)')
                   ->execute([$credId, 'aprovado', $u['nome']]);
            } elseif ($acao === 'reprovado' && $ex) {
                // Oculta o crédito da área do cliente registrando log de reprovação
                db()->prepare('INSERT INTO creditos_logs (credito_id, acao, usuario_nome) VALUES (?,?,?)')
                   ->execute([(int)$ex['id'], 'reprovado', $u['nome']]);
            }
        }
    } else {
        flash('danger', 'Você não tem permissão para esta ação nesta etapa.');
    }

    header('Location: ' . BASE_URL . '/admin/cadastros/bonus-desempenho.php?tri=' . $pTri . '&ano=' . $pAno);
    exit;
}

$anoAtual = (int)date('Y');
$triAtual  = (int)ceil(date('n') / 3);

$ano = isset($_GET['ano']) ? (int)$_GET['ano'] : $anoAtual;
$tri = isset($_GET['tri']) ? (int)$_GET['tri'] : $triAtual;
if ($tri < 1) $tri = 1;
if ($tri > 4) $tri = 4;

$mes1 = ($tri - 1) * 3 + 1;
$mes2 = ($tri - 1) * 3 + 2;
$mes3 =  $tri      * 3;

$dtIni = sprintf('%04d-%02d-01', $ano, $mes1);
$dtFim = date('Y-m-t', mktime(0, 0, 0, $mes3, 1, $ano));
$podeAprovar = date('Y-m-d') > $dtFim; // aprovação só depois do fim do trimestre

$mesesAbr = ['Jan','Fev','Mar','Abr','Mai','Jun','Jul','Ago','Set','Out','Nov','Dez'];
$nomeMes1 = $mesesAbr[$mes1 - 1];
$nomeMes2 = $mesesAbr[$mes2 - 1];
$nomeMes3 = $mesesAbr[$mes3 - 1];

$rows = db()->prepare("
    SELECT
        c.id, c.codigo_cliente, c.razao_social, COALESCE(c.supervisor, c.vendedor) AS supervisor,
        cv.canal,
        c.desconto_cliente,
        CAST(c.bonus_desempenho AS DECIMAL(10,2)) AS bonus_pct,
        COALESCE(SUM(CASE WHEN MONTH(COALESCE(p.data_faturamento, p.data_pedido)) = ? AND p.status = 'faturado' THEN p.valor_total * (CASE WHEN p.moeda <> 'BRL' AND p.cotacao > 0 THEN p.cotacao ELSE 1 END) ELSE 0 END), 0) AS fat_mes1,
        COALESCE(SUM(CASE WHEN MONTH(COALESCE(p.data_faturamento, p.data_pedido)) = ? AND p.status = 'faturado' THEN p.valor_total * (CASE WHEN p.moeda <> 'BRL' AND p.cotacao > 0 THEN p.cotacao ELSE 1 END) ELSE 0 END), 0) AS fat_mes2,
        COALESCE(SUM(CASE WHEN MONTH(COALESCE(p.data_faturamento, p.data_pedido)) = ? AND p.status = 'faturado' THEN p.valor_total * (CASE WHEN p.moeda <> 'BRL' AND p.cotacao > 0 THEN p.cotacao ELSE 1 END) ELSE 0 END), 0) AS fat_mes3,
        COALESCE(m.meta_cliente, 0) AS meta,
        COALESCE(cr_avg.media_atrasos, 0) AS media_atrasos
    FROM clientes c
    LEFT JOIN canal_venda cv ON cv.id = c.canal_venda_id
    LEFT JOIN pedidos p ON p.cliente_id = c.id AND YEAR(COALESCE(p.data_faturamento, p.data_pedido)) = ?
    LEFT JOIN metas m ON m.cliente_id = c.id AND m.trimestre = ? AND m.ano = ?
    LEFT JOIN (
        SELECT cliente_id, ROUND(AVG(DATEDIFF(data_pagamento, data_vencimento)), 1) AS media_atrasos
        FROM contas_receber
        WHERE data_pagamento IS NOT NULL AND data_pagamento > data_vencimento
          AND data_vencimento BETWEEN ? AND ?
        GROUP BY cliente_id
    ) cr_avg ON cr_avg.cliente_id = c.id
    WHERE ((c.bonus_desempenho > 0 AND c.status = 'ativo')
           OR EXISTS (SELECT 1 FROM bonus_desempenho_logs bl WHERE bl.cliente_id = c.id AND bl.trimestre = ? AND bl.ano = ?))" . ($u['tipo'] === 'supervisor' ? ' AND COALESCE(c.supervisor, c.vendedor) = ?' : '') . "
    GROUP BY c.id
    ORDER BY c.razao_social
");
$rowsParams = [$mes1, $mes2, $mes3, $ano, $tri, $ano, $dtIni, $dtFim, $tri, $ano];
if ($u['tipo'] === 'supervisor') $rowsParams[] = $u['nome'];
$rows->execute($rowsParams);
$rows = $rows->fetchAll();

// Último log por cliente e etapa no trimestre/ano selecionado
$logsStmt = db()->prepare("
    SELECT l1.cliente_id, l1.etapa, l1.acao, l1.usuario_nome, l1.created_at, l1.valor_bd, l1.motivo
    FROM bonus_desempenho_logs l1
    INNER JOIN (
        SELECT cliente_id, etapa, MAX(id) AS max_id
        FROM bonus_desempenho_logs
        WHERE trimestre = ? AND ano = ?
        GROUP BY cliente_id, etapa
    ) l2 ON l2.cliente_id = l1.cliente_id AND l2.etapa = l1.etapa AND l2.max_id = l1.id
");
$logsStmt->execute([$tri, $ano]);
$logCom = [];
$logFin = [];
foreach ($logsStmt->fetchAll() as $l) {
    if ($l['etapa'] === 'financeiro') $logFin[$l['cliente_id']] = $l;
    else                             $logCom[$l['cliente_id']] = $l;
}

$totalFat1   = array_sum(array_column($rows, 'fat_mes1'));
$totalFat2   = array_sum(array_column($rows, 'fat_mes2'));
$totalFat3   = array_sum(array_column($rows, 'fat_mes3'));
$totalFat    = $totalFat1 + $totalFat2 + $totalFat3;
$totalMeta   = array_sum(array_column($rows, 'meta'));
// Valor BD exibido: o valor congelado na aprovação do Comercial; sem aprovação (ou log antigo sem valor), o cálculo ao vivo
foreach ($rows as &$rw) {
    $cl = $logCom[$rw['id']] ?? null;
    $live = ($rw['fat_mes1'] + $rw['fat_mes2'] + $rw['fat_mes3']) * $rw['bonus_pct'] / 100;
    $rw['bd_congelado'] = $cl && $cl['acao'] === 'aprovado' && $cl['valor_bd'] !== null;
    $rw['valor_bd_live'] = $live;
    $rw['valor_bd_exib'] = $rw['bd_congelado'] ? (float)$cl['valor_bd'] : $live;
}
unset($rw);
$totalBonus  = array_sum(array_column($rows, 'valor_bd_exib'));

$triAnteriorTri = $tri - 1 <= 0 ? 4      : $tri - 1;
$triAnteriorAno = $tri - 1 <= 0 ? $ano-1 : $ano;
$triProximoTri  = $tri + 1 > 4  ? 1      : $tri + 1;
$triProximoAno  = $tri + 1 > 4  ? $ano+1 : $ano;

$pageTitle = 'Bônus de Desempenho';
require_once LAYOUT_PATH . '/header.php';
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <h4 class="fw-bold mb-0"><i class="bi bi-trophy me-2"></i>Bônus de Desempenho</h4>
</div>

<!-- Filtros + Navegação -->
<div class="card shadow-sm border-0 mb-4">
    <div class="card-body py-3">
        <form method="GET" class="row g-2 align-items-end">
            <div class="col-auto">
                <label class="form-label fw-semibold small mb-1">Trimestre</label>
                <select name="tri" class="form-select form-select-sm" style="width:110px" onchange="this.form.submit()">
                    <option value="1" <?= $tri===1?'selected':'' ?>>1ºTRI</option>
                    <option value="2" <?= $tri===2?'selected':'' ?>>2ºTRI</option>
                    <option value="3" <?= $tri===3?'selected':'' ?>>3ºTRI</option>
                    <option value="4" <?= $tri===4?'selected':'' ?>>4ºTRI</option>
                </select>
            </div>
            <div class="col-auto">
                <label class="form-label fw-semibold small mb-1">Ano</label>
                <input type="number" name="ano" class="form-control form-control-sm" style="width:90px" value="<?= $ano ?>">
            </div>
            <div class="col-auto">
                <button type="submit" class="btn btn-sm btn-primary"><i class="bi bi-search me-1"></i>Consultar</button>
            </div>
            <div class="col-auto ms-auto d-flex gap-2 flex-wrap">
                <a href="?tri=<?= $triAnteriorTri ?>&ano=<?= $triAnteriorAno ?>" class="btn btn-sm btn-outline-secondary">
                    <i class="bi bi-chevron-left"></i> Trimestre Anterior
                </a>
                <?php if ($ano < $anoAtual || ($ano === $anoAtual && $tri < $triAtual)): ?>
                <a href="?tri=<?= $triProximoTri ?>&ano=<?= $triProximoAno ?>" class="btn btn-sm btn-outline-secondary">
                    Próximo <i class="bi bi-chevron-right"></i>
                </a>
                <?php endif; ?>
                <?php if ($tri !== $triAtual || $ano !== $anoAtual): ?>
                <a href="?" class="btn btn-sm btn-outline-primary">Trimestre Vigente</a>
                <?php endif; ?>
            </div>
        </form>
    </div>
</div>

<!-- Cards resumo -->
<div class="row g-3 mb-4">
    <div class="col-6 col-xl-3">
        <div class="card border-0 shadow-sm border-start border-4 border-primary">
            <div class="card-body">
                <div class="text-muted small fw-semibold text-uppercase">Período</div>
                <div class="fw-bold text-primary"><?= $tri ?>ºTRI / <?= $ano ?></div>
                <div class="text-muted small"><?= $nomeMes1 ?> – <?= $nomeMes3 ?></div>
            </div>
        </div>
    </div>
    <div class="col-6 col-xl-3">
        <div class="card border-0 shadow-sm border-start border-4 border-info">
            <div class="card-body">
                <div class="text-muted small fw-semibold text-uppercase">Clientes</div>
                <div class="fw-bold text-info display-6"><?= count($rows) ?></div>
            </div>
        </div>
    </div>
    <div class="col-6 col-xl-3">
        <div class="card border-0 shadow-sm border-start border-4 border-success">
            <div class="card-body">
                <div class="text-muted small fw-semibold text-uppercase">Total Faturado</div>
                <div class="fw-bold text-success"><?= moedaBR($totalFat) ?></div>
            </div>
        </div>
    </div>
    <div class="col-6 col-xl-3">
        <div class="card border-0 shadow-sm border-start border-4 border-warning">
            <div class="card-body">
                <div class="text-muted small fw-semibold text-uppercase">Total Bônus</div>
                <div class="fw-bold" style="color:#c8880a"><?= moedaBR($totalBonus) ?></div>
            </div>
        </div>
    </div>
</div>

<!-- Tabela -->
<div class="card shadow-sm border-0">
    <div class="card-header bg-white fw-semibold">
        <i class="bi bi-table me-2"></i><?= $tri ?>ºTRI/<?= $ano ?> &nbsp;
        <span class="text-muted small"><?= $nomeMes1 ?> · <?= $nomeMes2 ?> · <?= $nomeMes3 ?></span>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
        <table class="table table-hover table-sm mb-0" style="font-size:.85rem">
            <thead class="table-light">
                <tr>
                    <th class="text-center" style="white-space:nowrap">Código</th>
                    <th style="white-space:nowrap">Cliente</th>
                    <th style="white-space:nowrap">Supervisor</th>
                    <th class="text-center" style="white-space:nowrap">Canal</th>
                    <th class="text-center" style="white-space:nowrap">Desconto</th>
                    <th class="text-end" style="white-space:nowrap"><?= $nomeMes1 ?></th>
                    <th class="text-end" style="white-space:nowrap"><?= $nomeMes2 ?></th>
                    <th class="text-end" style="white-space:nowrap"><?= $nomeMes3 ?></th>
                    <th class="text-end" style="white-space:nowrap">Total Faturado</th>
                    <th class="text-end" style="white-space:nowrap">Meta</th>
                    <th class="text-center" style="white-space:nowrap">%BD</th>
                    <th class="text-end" style="white-space:nowrap">Valor BD</th>
                    <th class="text-center" style="white-space:nowrap">Méd. Atrasos</th>
                    <th class="text-center" style="white-space:nowrap">1. Comercial</th>
                    <th class="text-center" style="white-space:nowrap">2. Financeiro</th>
                </tr>
            </thead>
            <tbody>
            <?php if ($rows): foreach ($rows as $r):
                $fatTotal = $r['fat_mes1'] + $r['fat_mes2'] + $r['fat_mes3'];
                $valorBD  = $r['valor_bd_exib'];
            ?>
                <tr>
                    <td class="text-center"><span class="badge bg-secondary"><?= e($r['codigo_cliente']) ?></span></td>
                    <td class="fw-semibold"><?= e($r['razao_social']) ?></td>
                    <td class="text-muted"><?= e($r['supervisor'] ?: '—') ?></td>
                    <td class="text-center"><?= $r['canal'] ? '<span class="badge bg-light text-dark border">'.e($r['canal']).'</span>' : '<span class="text-muted">—</span>' ?></td>
                    <td class="text-center"><?= number_format($r['desconto_cliente'], 2) ?>%</td>
                    <td class="text-end"><?= $r['fat_mes1'] > 0 ? moedaBR($r['fat_mes1']) : '<span class="text-muted">—</span>' ?></td>
                    <td class="text-end"><?= $r['fat_mes2'] > 0 ? moedaBR($r['fat_mes2']) : '<span class="text-muted">—</span>' ?></td>
                    <td class="text-end"><?= $r['fat_mes3'] > 0 ? moedaBR($r['fat_mes3']) : '<span class="text-muted">—</span>' ?></td>
                    <td class="text-end fw-semibold"><?= moedaBR($fatTotal) ?></td>
                    <td class="text-end"><?= $r['meta'] > 0 ? moedaBR($r['meta']) : '<span class="text-muted">—</span>' ?></td>
                    <td class="text-center"><span class="badge bg-primary"><?= number_format($r['bonus_pct'], 2) ?>%</span></td>
                    <td class="text-end fw-semibold text-success">
                        <?= moedaBR($valorBD) ?>
                        <?php if ($r['bd_congelado']): ?>
                        <i class="bi bi-snow2 text-info ms-1" title="Valor congelado na aprovação do Comercial<?= abs($r['valor_bd_live'] - $valorBD) >= 0.01 ? ' — o faturamento atual daria ' . moedaBR($r['valor_bd_live']) : '' ?>"></i>
                        <?php endif; ?>
                    </td>
                    <td class="text-center">
                        <?php if ($r['media_atrasos'] > 0): ?>
                            <span class="badge bg-<?= $r['media_atrasos'] > 30 ? 'danger' : ($r['media_atrasos'] > 10 ? 'warning text-dark' : 'secondary') ?>">
                                <?= number_format($r['media_atrasos'], 1) ?> dias
                            </span>
                        <?php else: ?>
                            <span class="text-muted">—</span>
                        <?php endif; ?>
                    </td>
                    <?php
                        $cLog  = $logCom[$r['id']] ?? null;
                        $fLog  = $logFin[$r['id']] ?? null;
                        $cAcao = $cLog['acao'] ?? null;
                        $fAcao = $fLog['acao'] ?? null;
                    ?>
                    <!-- Etapa 1: Comercial -->
                    <td class="text-center" style="min-width:155px">
                        <?php if ($cLog): ?>
                            <span class="badge bg-<?= $cAcao==='aprovado'?'success':'danger' ?>">
                                <?= $cAcao==='aprovado' ? 'Aprovado' : 'Reprovado' ?>
                            </span>
                            <div class="small text-muted"><?= e($cLog['usuario_nome']) ?> · <?= date('d/m/Y H:i', strtotime($cLog['created_at'])) ?></div>
                            <?php if ($cAcao === 'reprovado' && !empty($cLog['motivo'])): ?><div class="small text-danger">Motivo: <?= e($cLog['motivo']) ?></div><?php endif; ?>
                        <?php endif; ?>
                        <?php if ($isComercial): ?>
                            <div class="d-flex gap-1 flex-nowrap justify-content-center mt-1">
                                <?php if ($cAcao !== 'aprovado' && $podeAprovar): ?>
                                <form method="POST" class="d-inline">
                                    <input type="hidden" name="cliente_id" value="<?= $r['id'] ?>">
                                    <input type="hidden" name="tri" value="<?= $tri ?>">
                                    <input type="hidden" name="ano" value="<?= $ano ?>">
                                    <input type="hidden" name="etapa" value="comercial">
                                    <input type="hidden" name="acao" value="aprovado">
                                    <button class="btn btn-xs btn-outline-primary" style="padding:.2rem .5rem;font-size:.75rem" title="Aprovar (Comercial)">
                                        <i class="bi bi-check-lg"></i>
                                    </button>
                                </form>
                                <?php endif; ?>
                                <?php if ($cAcao !== 'reprovado'): ?>
                                <form method="POST" class="d-inline" onsubmit="return pedirMotivo(this)">
                                    <input type="hidden" name="cliente_id" value="<?= $r['id'] ?>">
                                    <input type="hidden" name="tri" value="<?= $tri ?>">
                                    <input type="hidden" name="ano" value="<?= $ano ?>">
                                    <input type="hidden" name="etapa" value="comercial">
                                    <input type="hidden" name="acao" value="reprovado">
                                    <input type="hidden" name="motivo" value="">
                                    <button class="btn btn-xs btn-outline-danger" style="padding:.2rem .5rem;font-size:.75rem" title="Reprovar (Comercial)">
                                        <i class="bi bi-x-lg"></i>
                                    </button>
                                </form>
                                <?php endif; ?>
                            </div>
                        <?php elseif (!$cLog): ?>
                            <span class="text-muted small">Pendente</span>
                        <?php endif; ?>
                    </td>
                    <!-- Etapa 2: Financeiro (habilitado só após aprovação do Comercial) -->
                    <td class="text-center" style="min-width:155px">
                        <?php if ($cAcao === 'reprovado'): ?>
                            <span class="text-muted small"><i class="bi bi-slash-circle me-1"></i>Reprovado no Comercial</span>
                        <?php elseif ($cAcao !== 'aprovado'): ?>
                            <span class="text-muted small"><i class="bi bi-lock me-1"></i>Aguardando Comercial</span>
                        <?php else: ?>
                            <?php if ($fLog): ?>
                                <span class="badge bg-<?= $fAcao==='aprovado'?'success':'danger' ?>">
                                    <?= $fAcao==='aprovado' ? 'Aprovado' : 'Reprovado' ?>
                                </span>
                                <?php if ($fAcao==='aprovado'): ?>
                                    <div class="small text-success"><i class="bi bi-coin me-1"></i>Crédito gerado</div>
                                <?php endif; ?>
                                <div class="small text-muted"><?= e($fLog['usuario_nome']) ?> · <?= date('d/m/Y H:i', strtotime($fLog['created_at'])) ?></div>
                                <?php if ($fAcao === 'reprovado' && !empty($fLog['motivo'])): ?><div class="small text-danger">Motivo: <?= e($fLog['motivo']) ?></div><?php endif; ?>
                            <?php endif; ?>
                            <?php if ($isFinanceiro): ?>
                                <div class="d-flex gap-1 flex-nowrap justify-content-center mt-1">
                                    <?php if ($fAcao !== 'aprovado' && $podeAprovar): ?>
                                    <form method="POST" class="d-inline">
                                        <input type="hidden" name="cliente_id" value="<?= $r['id'] ?>">
                                        <input type="hidden" name="tri" value="<?= $tri ?>">
                                        <input type="hidden" name="ano" value="<?= $ano ?>">
                                        <input type="hidden" name="etapa" value="financeiro">
                                        <input type="hidden" name="acao" value="aprovado">
                                        <button class="btn btn-xs btn-outline-primary" style="padding:.2rem .5rem;font-size:.75rem" title="Aprovar (Financeiro)">
                                            <i class="bi bi-check-lg"></i>
                                        </button>
                                    </form>
                                    <?php endif; ?>
                                    <?php if ($fAcao !== 'reprovado'): ?>
                                    <form method="POST" class="d-inline" onsubmit="return pedirMotivo(this)">
                                        <input type="hidden" name="cliente_id" value="<?= $r['id'] ?>">
                                        <input type="hidden" name="tri" value="<?= $tri ?>">
                                        <input type="hidden" name="ano" value="<?= $ano ?>">
                                        <input type="hidden" name="etapa" value="financeiro">
                                        <input type="hidden" name="acao" value="reprovado">
                                    <input type="hidden" name="motivo" value="">
                                        <button class="btn btn-xs btn-outline-danger" style="padding:.2rem .5rem;font-size:.75rem" title="Reprovar (Financeiro)">
                                            <i class="bi bi-x-lg"></i>
                                        </button>
                                    </form>
                                    <?php endif; ?>
                                </div>
                            <?php elseif (!$fLog): ?>
                                <span class="text-muted small">Pendente</span>
                            <?php endif; ?>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; else: ?>
                <tr><td colspan="15" class="text-center text-muted py-4">Nenhum cliente elegível para este período.</td></tr>
            <?php endif; ?>
            </tbody>
            <?php if ($rows): ?>
            <tfoot class="table-light fw-bold">
                <tr>
                    <td colspan="5" class="text-start">Total</td>
                    <td class="text-end"><?= moedaBR($totalFat1) ?></td>
                    <td class="text-end"><?= moedaBR($totalFat2) ?></td>
                    <td class="text-end"><?= moedaBR($totalFat3) ?></td>
                    <td class="text-end"><?= moedaBR($totalFat) ?></td>
                    <td class="text-end"><?= moedaBR($totalMeta) ?></td>
                    <td></td>
                    <td class="text-end text-success"><?= moedaBR($totalBonus) ?></td>
                    <td colspan="3"></td>
                </tr>
            </tfoot>
            <?php endif; ?>
        </table>
        </div>
    </div>
</div>
<script>
// Reprovar exige motivo (até 255 caracteres); o servidor também valida
function pedirMotivo(form) {
    var m = prompt('Motivo da reprovação (obrigatório):');
    if (m === null || m.trim() === '') { if (m !== null) alert('Informe o motivo da reprovação.'); return false; }
    form.motivo.value = m.trim().substring(0, 255);
    return true;
}
</script>
<?php require_once LAYOUT_PATH . '/footer.php'; ?>
