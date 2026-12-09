<?php
require_once __DIR__ . '/../../config.php';
$u = usuario();

// Acesso: Comercial lança/exclui; Financeiro aprova/reprova; TI faz tudo
$tiposLancar  = ['comercial', 'supervisor', 'tecnologia da informacao'];
$tiposAprovar = ['financeiro', 'tecnologia da informacao'];
if (!$u || !in_array($u['tipo'], array_merge($tiposLancar, $tiposAprovar))) {
    flash('danger', 'Acesso restrito.');
    header('Location: ' . BASE_URL . '/admin/dashboard.php');
    exit;
}
$podeLancar  = in_array($u['tipo'], $tiposLancar);
$podeAprovar = in_array($u['tipo'], $tiposAprovar);
$ehSupervisor = $u['tipo'] === 'supervisor'; // supervisor só age sobre os próprios clientes

// O cliente pertence ao supervisor logado? (COALESCE(supervisor, vendedor) = nome)
function clienteDoSupervisor($cliId, $nome) {
    $sv = db()->prepare('SELECT COALESCE(supervisor, vendedor) FROM clientes WHERE id = ?');
    $sv->execute([(int)$cliId]);
    return (string)$sv->fetchColumn() === (string)$nome;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $a = $_POST['action'] ?? '';
    try {
        if (in_array($a, ['criar', 'editar', 'excluir', 'reativar']) && !$podeLancar) {
            flash('danger', 'Você não tem permissão para esta ação.');
        } elseif (in_array($a, ['aprovado', 'reprovado']) && !$podeAprovar) {
            flash('danger', 'Apenas o Financeiro aprova ou reprova créditos.');
        } elseif ($ehSupervisor && $a === 'criar' && !clienteDoSupervisor($_POST['cliente_id'] ?? 0, $u['nome'])) {
            flash('danger', 'Você só pode conceder créditos aos seus próprios clientes.');
        } elseif ($ehSupervisor && in_array($a, ['editar', 'excluir', 'reativar']) && !clienteDoSupervisor(
            db()->query('SELECT cliente_id FROM creditos WHERE id=' . (int)($_POST['id'] ?? 0))->fetchColumn(), $u['nome'])) {
            flash('danger', 'Você só pode gerenciar créditos dos seus próprios clientes.');
        } elseif ($a === 'criar') {
            $cliId = (int)($_POST['cliente_id'] ?? 0);
            $desc  = mb_substr(trim((string)($_POST['descricao'] ?? '')), 0, 255);
            $valor = (float)str_replace(',', '.', (string)($_POST['valor'] ?? 0));
            $data  = (string)($_POST['data'] ?? '');
            $dt    = DateTime::createFromFormat('Y-m-d', $data);
            $stCl  = db()->prepare("SELECT status FROM clientes WHERE id = ?");
            $stCl->execute([$cliId]);
            $stCliente = $stCl->fetchColumn();
            if ($stCliente === false) {
                flash('danger', 'Cliente não encontrado.');
            } elseif ($stCliente !== 'ativo') {
                flash('danger', 'Cliente inativo: só clientes ativos recebem crédito.');
            } elseif ($valor <= 0) {
                flash('danger', 'O valor do crédito deve ser maior que zero.');
            } elseif (!$dt || $dt->format('Y-m-d') !== $data) {
                flash('danger', 'Data inválida.');
            } else {
                db()->prepare('INSERT INTO creditos (cliente_id, descricao, observacao_interna, valor, data, usuario_id) VALUES (?,?,?,?,?,?)')
                   ->execute([$cliId, $desc, trim((string)($_POST['observacao_interna'] ?? '')), $valor, $data, $u['id']]);
                flash('success', 'Crédito concedido com sucesso!');
            }
        } elseif ($a === 'editar') {
            $stE = db()->prepare("SELECT cr.descricao, cr.observacao_interna, cr.valor, cr.status, COALESCE(cr.valor_utilizado,0) AS usado,
                (SELECT acao FROM creditos_logs WHERE credito_id = cr.id ORDER BY id DESC LIMIT 1) AS ult_acao
                FROM creditos cr WHERE cr.id = ?");
            $stE->execute([(int)($_POST['id'] ?? 0)]);
            $ce = $stE->fetch();
            $novoValor = round((float)str_replace(',', '.', (string)($_POST['valor'] ?? 0)), 2);
            $valorMudou = $ce && abs($novoValor - (float)$ce['valor']) > 0.001;
            if (!$ce) {
                flash('danger', 'Crédito não encontrado.');
            } elseif ($ce['status'] !== 'ativo') {
                flash('danger', 'Crédito inativo: reative antes de editar.');
            } elseif ($ce['ult_acao'] === 'aprovado') {
                flash('danger', 'Crédito aprovado não pode ser editado; peça ao Financeiro para reprová-lo antes.');
            } elseif (preg_match('/^BD [1-4]ºTRI \d{4}$/u', (string)$ce['descricao'])) {
                flash('danger', 'Crédito do Bônus de Desempenho não pode ser editado aqui (é gerado pelo BD).');
            } elseif ($valorMudou && (float)$ce['usado'] > 0) {
                flash('danger', 'Este crédito já foi utilizado em um pedido: o valor não pode ser alterado.');
            } elseif ($valorMudou && $novoValor <= 0) {
                flash('danger', 'O valor do crédito deve ser maior que zero.');
            } else {
                $novaDesc = mb_substr(trim((string)($_POST['descricao'] ?? '')), 0, 255);
                $novaObs  = trim((string)($_POST['observacao_interna'] ?? ''));
                $novoVal  = $valorMudou ? $novoValor : (float)$ce['valor'];
                // Histórico: só o que mudou, com valores antes/depois
                $alt = [];
                if ($novaDesc !== (string)$ce['descricao']) $alt['descricao'] = [(string)$ce['descricao'], $novaDesc];
                if ($novaObs !== (string)$ce['observacao_interna']) $alt['observacao_interna'] = [(string)$ce['observacao_interna'], $novaObs];
                if ($valorMudou) $alt['valor'] = [(float)$ce['valor'], $novoVal];
                if (!$alt) {
                    flash('info', 'Nada foi alterado.');
                } else {
                    $pdo = db();
                    $iniciouTx = !$pdo->inTransaction();
                    if ($iniciouTx) $pdo->beginTransaction();
                    try {
                        $pdo->prepare('UPDATE creditos SET descricao = ?, observacao_interna = ?, valor = ? WHERE id = ?')
                            ->execute([$novaDesc, $novaObs, $novoVal, (int)$_POST['id']]);
                        $pdo->prepare('INSERT INTO creditos_edicoes (credito_id, usuario_nome, alteracoes) VALUES (?,?,?)')
                            ->execute([(int)$_POST['id'], $u['nome'], json_encode($alt, JSON_UNESCAPED_UNICODE)]);
                        if ($iniciouTx) $pdo->commit();
                    } catch (Throwable $e2) { if ($iniciouTx && $pdo->inTransaction()) $pdo->rollBack(); throw $e2; }
                    flash('success', 'Crédito atualizado.');
                }
            }
        } elseif ($a === 'excluir') {
            $chk = db()->prepare('SELECT COALESCE(valor_utilizado,0) FROM creditos WHERE id=?');
            $chk->execute([(int)$_POST['id']]);
            $ultLog = db()->prepare('SELECT acao FROM creditos_logs WHERE credito_id=? ORDER BY id DESC LIMIT 1');
            $ultLog->execute([(int)$_POST['id']]);
            if ((float)$chk->fetchColumn() > 0) {
                flash('danger', 'Este crédito já foi utilizado em um pedido e não pode ser excluído.');
            } elseif ($ultLog->fetchColumn() === 'aprovado') {
                flash('danger', 'Este crédito está aprovado e não pode ser excluído; peça ao Financeiro para reprová-lo antes.');
            } else {
                // Exclusão = inativação: o crédito e seus logs são preservados
                db()->prepare("UPDATE creditos SET status='inativo' WHERE id=?")->execute([(int)$_POST['id']]);
                flash('success', 'Crédito inativado.');
            }
        } elseif ($a === 'reativar') {
            db()->prepare("UPDATE creditos SET status='ativo' WHERE id=?")->execute([(int)$_POST['id']]);
            flash('success', 'Crédito reativado.');
        } elseif (in_array($a, ['aprovado', 'reprovado'])) {
            $stc = db()->prepare('SELECT status FROM creditos WHERE id=?');
            $stc->execute([(int)$_POST['id']]);
            $motivo = mb_substr(trim((string)($_POST['motivo'] ?? '')), 0, 255);
            if ($stc->fetchColumn() !== 'ativo') {
                flash('danger', 'Crédito inativo: reative antes de aprovar ou reprovar.');
            } elseif ($a === 'reprovado' && $motivo === '') {
                flash('danger', 'Informe o motivo da reprovação.');
            } else {
                db()->prepare('INSERT INTO creditos_logs (credito_id, acao, usuario_nome, motivo) VALUES (?,?,?,?)')
                   ->execute([(int)$_POST['id'], $a, $u['nome'], $a === 'reprovado' ? $motivo : null]);
            }
        }
    } catch (Exception $e) { flash('danger', 'Erro: ' . $e->getMessage()); }
    header('Location: ' . BASE_URL . '/admin/cadastros/concessao-creditos.php?' . http_build_query(array_filter(['dt_ini'=>$_POST['dt_ini']??'','dt_fim'=>$_POST['dt_fim']??'','q'=>$_POST['q']??'','status'=>$_POST['status']??'']))); exit;
}

$busca     = $_GET['q']      ?? '';
$dt_inicio = $_GET['dt_ini'] ?? date('Y-m-01');
$dt_fim    = $_GET['dt_fim'] ?? date('Y-m-t');

$verInativos = ($_GET['status'] ?? '') === 'inativo';
$conditions = ['DATE(cr.data) BETWEEN ? AND ?', 'cr.status = ?'];
$params     = [$dt_inicio, $dt_fim, $verInativos ? 'inativo' : 'ativo'];
if ($ehSupervisor) { $conditions[] = 'COALESCE(c.supervisor, c.vendedor) = ?'; $params[] = $u['nome']; }
if ($busca) { $conditions[] = '(c.razao_social LIKE ? OR c.codigo_cliente LIKE ?)'; $params[] = "%$busca%"; $params[] = "%$busca%"; }
$where = 'WHERE ' . implode(' AND ', $conditions);

$creditos = db()->prepare("
    SELECT cr.*,
           c.razao_social, c.codigo_cliente,
           u.nome AS usuario_nome,
           COALESCE(cr_avg.media_atrasos, 0) AS media_atrasos,
           lg.acao AS log_acao, lg.usuario_nome AS log_usuario, lg.created_at AS log_at, lg.motivo AS log_motivo,
           ed.usuario_nome AS ed_usuario, ed.created_at AS ed_at, ed.alteracoes AS ed_alt, ed_n.qtd AS ed_qtd
    FROM creditos cr
    JOIN clientes c ON c.id = cr.cliente_id
    LEFT JOIN usuarios u ON u.id = cr.usuario_id
    LEFT JOIN (
        SELECT cliente_id, ROUND(AVG(DATEDIFF(data_pagamento, data_vencimento)), 1) AS media_atrasos
        FROM contas_receber
        WHERE data_pagamento IS NOT NULL AND data_pagamento > data_vencimento
          AND data_vencimento >= DATE_SUB(CURDATE(), INTERVAL 1 MONTH)
        GROUP BY cliente_id
    ) cr_avg ON cr_avg.cliente_id = c.id
    LEFT JOIN (
        SELECT l1.credito_id, l1.acao, l1.usuario_nome, l1.created_at, l1.motivo
        FROM creditos_logs l1
        INNER JOIN (SELECT credito_id, MAX(id) AS max_id FROM creditos_logs GROUP BY credito_id) l2
            ON l2.credito_id = l1.credito_id AND l2.max_id = l1.id
    ) lg ON lg.credito_id = cr.id
    LEFT JOIN (SELECT credito_id, COUNT(*) AS qtd, MAX(id) AS max_id FROM creditos_edicoes GROUP BY credito_id) ed_n ON ed_n.credito_id = cr.id
    LEFT JOIN creditos_edicoes ed ON ed.id = ed_n.max_id
    $where
    ORDER BY cr.data DESC, cr.created_at DESC
");
$creditos->execute($params);
$creditos = $creditos->fetchAll();

// Totais por situação (último log): aprovado / reprovado / pendente (sem log)
$totSit = ['aprovado' => 0.0, 'pendente' => 0.0, 'reprovado' => 0.0];
foreach ($creditos as $cr0) $totSit[$cr0['log_acao'] ?: 'pendente'] += (float)$cr0['valor'];
$stCli = db()->prepare('SELECT id, codigo_cliente, razao_social FROM clientes WHERE status="ativo"' . ($ehSupervisor ? ' AND COALESCE(supervisor, vendedor) = ?' : '') . ' ORDER BY razao_social');
$stCli->execute($ehSupervisor ? [$u['nome']] : []);
$clientes = $stCli->fetchAll();

$pageTitle = 'Concessão de Créditos';
require_once LAYOUT_PATH . '/header.php';
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <h4 class="fw-bold mb-0"><i class="bi bi-coin me-2"></i>Concessão de Créditos</h4>
    <div class="d-flex gap-2">
        <?php if ($verInativos): ?>
        <a class="btn btn-outline-secondary" href="concessao-creditos.php"><i class="bi bi-arrow-left me-1"></i>Ver ativos</a>
        <?php else: ?>
        <a class="btn btn-outline-secondary" href="concessao-creditos.php?status=inativo"><i class="bi bi-archive me-1"></i>Ver inativos</a>
        <?php if ($podeLancar): ?>
        <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#modal" onclick="novoReg()">
            <i class="bi bi-plus-lg me-1"></i>Conceder Crédito
        </button>
        <?php endif; ?>
        <?php endif; ?>
    </div>
</div>

<!-- Filtros -->
<form method="GET" class="card shadow-sm border-0 mb-4">
    <?php if ($verInativos): ?><input type="hidden" name="status" value="inativo"><?php endif; ?>
    <div class="card-body py-3">
        <div class="row g-2 align-items-end">
            <div class="col-md-3">
                <label class="form-label fw-semibold small mb-1">Buscar cliente</label>
                <input type="text" name="q" class="form-control form-control-sm" placeholder="Nome ou código..." value="<?= e($busca) ?>">
            </div>
            <div class="col-md-2">
                <label class="form-label fw-semibold small mb-1">Data inicial</label>
                <input type="date" name="dt_ini" class="form-control form-control-sm" value="<?= e($dt_inicio) ?>">
            </div>
            <div class="col-md-2">
                <label class="form-label fw-semibold small mb-1">Data final</label>
                <input type="date" name="dt_fim" class="form-control form-control-sm" value="<?= e($dt_fim) ?>">
            </div>
            <div class="col-auto">
                <button type="submit" class="btn btn-sm btn-primary"><i class="bi bi-search me-1"></i>Filtrar</button>
                <a href="?" class="btn btn-sm btn-outline-secondary ms-1">Limpar</a>
            </div>
            <?php if ($creditos): ?>
            <div class="col-auto ms-auto">
                <span class="fw-semibold text-success me-3" title="Créditos com último log 'aprovado'">Aprovados: <?= moedaBR($totSit['aprovado']) ?></span>
                <span class="small text-muted me-3" title="Sem log (aguardando o Financeiro)">Pendentes: <?= moedaBR($totSit['pendente']) ?></span>
                <span class="small text-muted" title="Créditos com último log 'reprovado'">Reprovados: <?= moedaBR($totSit['reprovado']) ?></span>
            </div>
            <?php endif; ?>
        </div>
    </div>
</form>

<!-- Tabela -->
<div class="card shadow-sm border-0">
    <div class="card-body p-0">
        <div class="table-responsive">
        <table class="table table-hover table-sm mb-0" style="font-size:.85rem">
            <thead class="table-light">
                <tr>
                    <th>Data</th>
                    <th>Código</th>
                    <th>Cliente</th>
                    <th>Crédito Referente</th>
                    <th>Observação Interna</th>
                    <th class="text-center">Média de Atraso</th>
                    <th class="text-end">Valor do Crédito</th>
                    <th>Solicitante</th>
                    <th>Ações</th>
                    <th>Log</th>
                </tr>
            </thead>
            <tbody>
            <?php if ($creditos): foreach ($creditos as $cr): ?>
                <tr>
                    <td><?= dataBR($cr['data']) ?></td>
                    <td><span class="badge bg-secondary"><?= e($cr['codigo_cliente']) ?></span></td>
                    <td class="fw-semibold"><?= e($cr['razao_social']) ?></td>
                    <td class="text-muted small"><?= e($cr['descricao'] ?: '—') ?></td>
                    <td class="text-muted small" style="max-width:180px">
                        <?php if ($cr['observacao_interna']): ?>
                            <span title="<?= e($cr['observacao_interna']) ?>" style="display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden">
                                <?= e($cr['observacao_interna']) ?>
                            </span>
                        <?php else: ?>—<?php endif; ?>
                    </td>
                    <td class="text-center">
                        <?php if ($cr['media_atrasos'] > 0): ?>
                            <span class="badge bg-<?= $cr['media_atrasos'] > 30 ? 'danger' : ($cr['media_atrasos'] > 10 ? 'warning text-dark' : 'secondary') ?>">
                                <?= number_format($cr['media_atrasos'], 1) ?> dias
                            </span>
                        <?php else: ?>
                            <span class="text-muted">—</span>
                        <?php endif; ?>
                    </td>
                    <td class="text-end fw-semibold text-success"><?= moedaBR($cr['valor']) ?></td>
                    <td class="text-muted small"><?= e($cr['usuario_nome'] ?: '—') ?></td>
                    <td>
                        <div class="d-flex gap-1 flex-nowrap">
                            <?php if ($verInativos): ?>
                            <?php if ($podeLancar): ?>
                            <form method="POST" class="d-inline">
                                <input type="hidden" name="action" value="reativar">
                                <input type="hidden" name="id" value="<?= $cr['id'] ?>">
                                <input type="hidden" name="dt_ini" value="<?= e($dt_inicio) ?>">
                                <input type="hidden" name="dt_fim" value="<?= e($dt_fim) ?>">
                                <input type="hidden" name="q" value="<?= e($busca) ?>">
                                <input type="hidden" name="status" value="inativo">
                                <button class="btn btn-xs btn-outline-success" style="padding:.2rem .5rem;font-size:.75rem" title="Reativar"><i class="bi bi-arrow-counterclockwise"></i></button>
                            </form>
                            <?php endif; ?>
                            <?php else: ?>
                            <?php if ($podeAprovar && $cr['log_acao'] !== 'aprovado'): ?>
                            <form method="POST" class="d-inline">
                                <input type="hidden" name="action" value="aprovado">
                                <input type="hidden" name="id" value="<?= $cr['id'] ?>">
                                <input type="hidden" name="dt_ini" value="<?= e($dt_inicio) ?>">
                                <input type="hidden" name="dt_fim" value="<?= e($dt_fim) ?>">
                                <input type="hidden" name="q" value="<?= e($busca) ?>">
                                <input type="hidden" name="status" value="">
                                <button class="btn btn-xs btn-outline-primary" style="padding:.2rem .5rem;font-size:.75rem" title="Aprovar">
                                    <i class="bi bi-check-lg"></i>
                                </button>
                            </form>
                            <?php endif; ?>
                            <?php if ($podeAprovar && $cr['log_acao'] !== 'reprovado'): ?>
                            <form method="POST" class="d-inline" onsubmit="return pedirMotivo(this)">
                                <input type="hidden" name="action" value="reprovado">
                                <input type="hidden" name="motivo" value="">
                                <input type="hidden" name="id" value="<?= $cr['id'] ?>">
                                <input type="hidden" name="dt_ini" value="<?= e($dt_inicio) ?>">
                                <input type="hidden" name="dt_fim" value="<?= e($dt_fim) ?>">
                                <input type="hidden" name="q" value="<?= e($busca) ?>">
                                <button class="btn btn-xs btn-outline-danger" style="padding:.2rem .5rem;font-size:.75rem" title="Reprovar">
                                    <i class="bi bi-x-lg"></i>
                                </button>
                            </form>
                            <?php endif; ?>
                            <?php $jaUsado = (float)($cr['valor_utilizado'] ?? 0) > 0; ?>
                            <?php if ($podeLancar && $cr['log_acao'] !== 'aprovado' && !preg_match('/^BD [1-4]ºTRI \d{4}$/u', (string)$cr['descricao'])): ?>
                            <button type="button" class="btn btn-xs btn-outline-primary" style="padding:.2rem .5rem;font-size:.75rem" title="Editar"
                                    data-bs-toggle="modal" data-bs-target="#modalEdit"
                                    data-id="<?= $cr['id'] ?>" data-desc="<?= e($cr['descricao']) ?>" data-obs="<?= e($cr['observacao_interna']) ?>"
                                    data-valor="<?= e(number_format((float)$cr['valor'], 2, '.', '')) ?>" data-usado="<?= $jaUsado ? 1 : 0 ?>"
                                    onclick="editarReg(this)">
                                <i class="bi bi-pencil"></i>
                            </button>
                            <?php endif; ?>
                            <?php if (!$podeLancar): ?>
                            <?php elseif ($jaUsado || $cr['log_acao'] === 'aprovado'): ?>
                                <button class="btn btn-xs btn-outline-secondary disabled" disabled
                                        style="padding:.2rem .5rem;font-size:.75rem"
                                        title="<?= $jaUsado ? 'Crédito já utilizado — não pode ser excluído' : 'Crédito aprovado — só o Financeiro pode reprová-lo; depois dá para excluir' ?>">
                                    <i class="bi bi-trash"></i>
                                </button>
                            <?php else: ?>
                            <form method="POST" class="d-inline" onsubmit="return confirm('Excluir este crédito? Ele será inativado (o histórico é preservado).')">
                                <input type="hidden" name="action" value="excluir">
                                <input type="hidden" name="id" value="<?= $cr['id'] ?>">
                                <input type="hidden" name="dt_ini" value="<?= e($dt_inicio) ?>">
                                <input type="hidden" name="dt_fim" value="<?= e($dt_fim) ?>">
                                <input type="hidden" name="q" value="<?= e($busca) ?>">
                                <button class="btn btn-xs btn-outline-secondary" style="padding:.2rem .5rem;font-size:.75rem" title="Excluir">
                                    <i class="bi bi-trash"></i>
                                </button>
                            </form>
                            <?php endif; ?>
                            <?php endif; // inativos ?>
                        </div>
                    </td>
                    <td style="min-width:160px">
                        <?php if ($cr['log_acao']): ?>
                            <span class="badge bg-<?= $cr['log_acao']==='aprovado'?'success':'danger' ?> mb-1">
                                <?= $cr['log_acao']==='aprovado' ? 'Aprovado' : 'Reprovado' ?>
                            </span><br>
                            <span class="small text-muted"><?= e($cr['log_usuario']) ?></span><br>
                            <span class="small text-muted"><?= date('d/m/Y H:i', strtotime($cr['log_at'])) ?></span>
                            <?php if ($cr['log_acao'] === 'reprovado' && !empty($cr['log_motivo'])): ?><div class="small text-danger">Motivo: <?= e($cr['log_motivo']) ?></div><?php endif; ?>
                        <?php else: ?>
                            <span class="text-muted small">—</span>
                        <?php endif; ?>
                        <?php if (!empty($cr['ed_at'])):
                            $rot = ['descricao' => 'Referente', 'observacao_interna' => 'Observação', 'valor' => 'Valor'];
                            $linhasEd = [];
                            foreach ((array)json_decode($cr['ed_alt'], true) as $campo => $par) {
                                $fmt = function ($v) use ($campo) { return $campo === 'valor' ? moedaBR($v) : ($v === '' ? '(vazio)' : $v); };
                                $linhasEd[] = ($rot[$campo] ?? $campo) . ': ' . $fmt($par[0]) . ' → ' . $fmt($par[1]);
                            } ?>
                        <div class="small text-muted mt-1" style="cursor:help" title="<?= e('Última edição — ' . implode(' | ', $linhasEd)) ?>">
                            <i class="bi bi-pencil-square me-1"></i>Editado por <?= e($cr['ed_usuario']) ?> em <?= date('d/m/Y H:i', strtotime($cr['ed_at'])) ?><?= (int)$cr['ed_qtd'] > 1 ? ' (' . (int)$cr['ed_qtd'] . ' edições)' : '' ?>
                        </div>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; else: ?>
                <tr><td colspan="10" class="text-center text-muted py-4"><?= $verInativos ? 'Nenhum crédito inativo para o período.' : 'Nenhum crédito encontrado para o período.' ?></td></tr>
            <?php endif; ?>
            </tbody>
        </table>
        </div>
    </div>
</div>

<!-- Modal -->
<div class="modal fade" id="modal" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <form method="POST" onsubmit="if(!document.getElementById('f_cli').value){document.getElementById('f_cli_txt').focus();return false;}">
                <input type="hidden" name="action" value="criar">
                <div class="modal-header">
                    <h5 class="modal-title fw-bold"><i class="bi bi-coin me-2"></i>Conceder Crédito</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-3">
                        <div class="col-12">
                            <label class="form-label fw-semibold">Cliente <span class="text-danger">*</span></label>
                            <input type="hidden" name="cliente_id" id="f_cli">
                            <div class="position-relative">
                                <input type="text" id="f_cli_txt" class="form-control" placeholder="Buscar por nome ou código..." autocomplete="off">
                                <div id="f_cli_drop" class="border rounded bg-white shadow-sm position-absolute w-100"
                                     style="display:none;max-height:200px;overflow-y:auto;z-index:1060">
                                    <?php foreach ($clientes as $c): ?>
                                    <div class="px-3 py-2 cli-opt" style="cursor:pointer;font-size:.9rem"
                                         onmouseover="this.style.background='#f0f4f2'" onmouseout="this.style.background=''"
                                         data-id="<?= $c['id'] ?>"
                                         data-label="<?= e($c['codigo_cliente'] . ' — ' . $c['razao_social']) ?>"
                                         data-search="<?= e(mb_strtolower($c['codigo_cliente'] . ' ' . $c['razao_social'])) ?>">
                                        <span class="badge bg-secondary me-1" style="font-size:.7rem"><?= e($c['codigo_cliente']) ?></span><?= e($c['razao_social']) ?>
                                    </div>
                                    <?php endforeach; ?>
                                    <div id="f_cli_empty" class="px-3 py-2 text-muted small" style="display:none">Nenhum resultado.</div>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-8">
                            <label class="form-label fw-semibold">Crédito Referente</label>
                            <input type="text" name="descricao" id="f_desc" class="form-control" placeholder="Ex: Bônus de desempenho Q2/2026">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-semibold">Data <span class="text-danger">*</span></label>
                            <input type="date" name="data" id="f_data" class="form-control" value="<?= date('Y-m-d') ?>" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold">Valor do Crédito (R$) <span class="text-danger">*</span></label>
                            <input type="number" step="0.01" min="0.01" name="valor" id="f_val" class="form-control" required>
                        </div>
                        <div class="col-12">
                            <label class="form-label fw-semibold">Observação Interna</label>
                            <textarea name="observacao_interna" id="f_obs" class="form-control" rows="2" placeholder="Observações internas sobre este crédito..."></textarea>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button>
                    <button type="submit" class="btn btn-primary"><i class="bi bi-save me-1"></i>Salvar</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Modal de edição -->
<div class="modal fade" id="modalEdit" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <form method="POST">
                <input type="hidden" name="action" value="editar">
                <input type="hidden" name="id" id="e_id">
                <input type="hidden" name="dt_ini" value="<?= e($dt_inicio) ?>">
                <input type="hidden" name="dt_fim" value="<?= e($dt_fim) ?>">
                <input type="hidden" name="q" value="<?= e($busca) ?>">
                <div class="modal-header">
                    <h5 class="modal-title fw-bold"><i class="bi bi-pencil me-2"></i>Editar Crédito</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label fw-semibold">Crédito Referente</label>
                        <input type="text" name="descricao" id="e_desc" class="form-control" maxlength="255">
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-semibold">Valor do Crédito (R$) <span class="text-danger">*</span></label>
                        <input type="number" step="0.01" min="0.01" name="valor" id="e_val" class="form-control" required>
                        <div class="form-text" id="e_val_aviso" style="display:none">Crédito já utilizado em pedido: o valor não pode ser alterado.</div>
                    </div>
                    <div>
                        <label class="form-label fw-semibold">Observação Interna</label>
                        <textarea name="observacao_interna" id="e_obs" class="form-control" rows="2"></textarea>
                    </div>
                    <div class="form-text mt-2">Cliente e data não podem ser alterados; para isso, exclua e lance de novo.</div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button>
                    <button type="submit" class="btn btn-primary"><i class="bi bi-save me-1"></i>Salvar</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
function editarReg(btn) {
    var d = btn.dataset;
    document.getElementById('e_id').value   = d.id;
    document.getElementById('e_desc').value = d.desc;
    document.getElementById('e_obs').value  = d.obs;
    document.getElementById('e_val').value  = d.valor;
    document.getElementById('e_val').readOnly = d.usado === '1';
    document.getElementById('e_val_aviso').style.display = d.usado === '1' ? '' : 'none';
}
// Reprovar exige motivo (até 255 caracteres); o servidor também valida
function pedirMotivo(form) {
    var m = prompt('Motivo da reprovação (obrigatório):');
    if (m === null || m.trim() === '') { if (m !== null) alert('Informe o motivo da reprovação.'); return false; }
    form.motivo.value = m.trim().substring(0, 255);
    return true;
}
function novoReg() {
    document.getElementById('f_cli').value     = '';
    document.getElementById('f_cli_txt').value = '';
    document.getElementById('f_desc').value    = '';
    document.getElementById('f_data').value    = '<?= date('Y-m-d') ?>';
    document.getElementById('f_val').value     = '';
    document.getElementById('f_obs').value     = '';
}

(function() {
    var txt   = document.getElementById('f_cli_txt');
    var hid   = document.getElementById('f_cli');
    var drop  = document.getElementById('f_cli_drop');
    var empty = document.getElementById('f_cli_empty');
    var opts  = drop.querySelectorAll('.cli-opt');

    function filter(q) {
        var n = 0;
        opts.forEach(function(o) {
            var show = !q || o.dataset.search.indexOf(q) !== -1;
            o.style.display = show ? '' : 'none';
            if (show) n++;
        });
        empty.style.display = n === 0 ? '' : 'none';
    }
    txt.addEventListener('focus', function() { filter(txt.value.toLowerCase()); drop.style.display = ''; });
    txt.addEventListener('input', function() { hid.value = ''; filter(txt.value.toLowerCase()); drop.style.display = ''; });
    txt.addEventListener('blur',  function() { setTimeout(function() { drop.style.display = 'none'; }, 200); });
    drop.addEventListener('mousedown', function(e) {
        var o = e.target.closest('.cli-opt');
        if (!o) return;
        hid.value = o.dataset.id;
        txt.value = o.dataset.label;
        drop.style.display = 'none';
    });
}());
</script>
<?php require_once LAYOUT_PATH . '/footer.php'; ?>
