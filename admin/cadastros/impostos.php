<?php
require_once __DIR__ . '/../../config.php';
// Spec: cadastros/impostos-spec.md — comercial e TI alteram; supervisor e financeiro só consultam.
$u = usuario();
if (!$u || !in_array($u['tipo'], ['comercial', 'supervisor', 'financeiro', 'tecnologia da informacao'])) {
    flash('danger', 'Acesso restrito ao módulo Comercial.');
    header('Location: ' . BASE_URL . '/admin/dashboard.php'); exit;
}
$podeAlterar = in_array($u['tipo'], ['comercial', 'tecnologia da informacao']);

// Histórico de alterações (empresa_nome é gravado junto: o nome pode mudar depois)
function impostosLog($empresaId, $empresaNome, $acao, $detalhes = '') {
    global $u;
    db()->prepare('INSERT INTO impostos_logs (empresa_id, empresa_nome, autor_nome, acao, detalhes) VALUES (?,?,?,?,?)')
        ->execute([(int)$empresaId, $empresaNome, $u['nome'] ?? '—', $acao, $detalhes]);
}
function impostosPct($v) { return rtrim(rtrim(number_format((float)$v, 2, ',', '.'), '0'), ',') . '%'; }

// Lê e valida os campos do formulário (nome, CNPJ, IRPJ/CSLL/ISS). Lança Exception com mensagem clara.
// $ignoraId exclui a própria empresa da checagem de duplicidade (edição).
function impostosValidar(array $in, int $ignoraId): array {
    $nome = trim((string)($in['nome'] ?? ''));
    if ($nome === '') throw new Exception('Informe o nome da empresa.');
    if (mb_strlen($nome) > 120) throw new Exception('O nome da empresa pode ter no máximo 120 caracteres.');

    $cnpjDig = preg_replace('/\D/', '', (string)($in['cnpj'] ?? ''));
    if ($cnpjDig === '') throw new Exception('Informe o CNPJ da empresa.');
    if (!cnpjValido($cnpjDig)) throw new Exception('CNPJ inválido: informe 14 dígitos com os dígitos verificadores corretos.');

    // Duplicidade contra todas as empresas, inclusive as inativas
    foreach (db()->query('SELECT id, nome, cnpj, status FROM impostos_empresas')->fetchAll() as $o) {
        if ((int)$o['id'] === $ignoraId) continue;
        $quem = $o['status'] === 'inativo' ? ' (inativa — reative-a em "Ver inativos")' : '';
        if (mb_strtolower(trim($o['nome'])) === mb_strtolower($nome)) throw new Exception('Já existe uma empresa com este nome' . $quem . '.');
        if (preg_replace('/\D/', '', (string)$o['cnpj']) === $cnpjDig) throw new Exception('Já existe uma empresa com este CNPJ: ' . $o['nome'] . $quem . '.');
    }

    $pct = [];
    foreach (['irpj' => 'IRPJ', 'csll' => 'CSLL', 'iss' => 'ISS'] as $k => $rot) {
        $v = trim(str_replace(',', '.', (string)($in[$k] ?? '')));
        if ($v === '') $v = '0';
        if (!is_numeric($v)) throw new Exception("$rot deve ser um número entre 0 e 100.");
        $v = round((float)$v, 2);
        if ($v < 0 || $v > 100) throw new Exception("$rot deve estar entre 0 e 100.");
        $pct[$k] = $v;
    }
    return ['nome' => $nome, 'cnpj' => $cnpjDig, 'irpj' => $pct['irpj'], 'csll' => $pct['csll'], 'iss' => $pct['iss']];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $a   = $_POST['action'] ?? '';
    $ver = ($_POST['ver'] ?? '') === 'inativo';
    $pdo = db();
    try {
        if (!$podeAlterar) throw new Exception('Somente o Comercial e a TI alteram este cadastro.');
        $id = (int)($_POST['id'] ?? 0);
        $marcaPrincipal = !empty($_POST['principal']);

        if ($a === 'criar') {
            $d = impostosValidar($_POST, 0);
            $temPrincipal = (int)$pdo->query("SELECT COUNT(*) FROM impostos_empresas WHERE principal = 1 AND status = 'ativo'")->fetchColumn() > 0;
            $principal = $marcaPrincipal || !$temPrincipal; // a primeira empresa (ou sem principal) vira a principal
            $abriu = !$pdo->inTransaction() && $pdo->beginTransaction();
            try {
                if ($principal) $pdo->exec('UPDATE impostos_empresas SET principal = 0');
                $pdo->prepare('INSERT INTO impostos_empresas (nome,cnpj,irpj,csll,iss,principal) VALUES (?,?,?,?,?,?)')
                    ->execute([$d['nome'], $d['cnpj'], $d['irpj'], $d['csll'], $d['iss'], $principal ? 1 : 0]);
                impostosLog((int)$pdo->lastInsertId(), $d['nome'], 'criou',
                    'CNPJ ' . $d['cnpj'] . '; IRPJ ' . impostosPct($d['irpj']) . ', CSLL ' . impostosPct($d['csll']) . ', ISS ' . impostosPct($d['iss'])
                    . ($principal ? '; definida como empresa principal (Network)' : ''));
                if ($abriu) $pdo->commit();
            } catch (Throwable $t) { if ($abriu && $pdo->inTransaction()) $pdo->rollBack(); throw $t; }
            flash('success', 'Empresa criada!');

        } elseif ($a === 'editar') {
            $st = $pdo->prepare('SELECT * FROM impostos_empresas WHERE id = ?');
            $st->execute([$id]);
            $ant = $st->fetch();
            if (!$ant) throw new Exception('Empresa não encontrada.');
            if ($ant['status'] !== 'ativo') throw new Exception('Reative a empresa antes de editá-la.');
            $d = impostosValidar($_POST, $id);
            if ($ant['principal'] && !$marcaPrincipal) throw new Exception('Esta é a empresa principal (Network): para trocar, marque outra empresa como principal.');
            $tornaPrincipal = !$ant['principal'] && $marcaPrincipal;

            $mud = [];
            if ($ant['nome'] !== $d['nome'])  $mud[] = 'Nome: ' . $ant['nome'] . ' → ' . $d['nome'];
            if (preg_replace('/\D/', '', (string)$ant['cnpj']) !== $d['cnpj']) $mud[] = 'CNPJ: ' . $ant['cnpj'] . ' → ' . $d['cnpj'];
            foreach (['irpj' => 'IRPJ', 'csll' => 'CSLL', 'iss' => 'ISS'] as $k => $rot) {
                if (round((float)$ant[$k], 2) !== $d[$k]) $mud[] = $rot . ': ' . impostosPct($ant[$k]) . ' → ' . impostosPct($d[$k]);
            }
            if (!$mud && !$tornaPrincipal) { flash('info', 'Nenhuma alteração a gravar.'); }
            else {
                $abriu = !$pdo->inTransaction() && $pdo->beginTransaction();
                try {
                    if ($tornaPrincipal) {
                        $anterior = $pdo->query('SELECT id, nome FROM impostos_empresas WHERE principal = 1')->fetch();
                        $pdo->exec('UPDATE impostos_empresas SET principal = 0');
                        $pdo->prepare('UPDATE impostos_empresas SET principal = 1 WHERE id = ?')->execute([$id]);
                        impostosLog($id, $d['nome'], 'definiu principal',
                            'Passou a ser a empresa principal (Network)' . ($anterior ? '; antes: ' . $anterior['nome'] : ''));
                    }
                    if ($mud) {
                        $pdo->prepare('UPDATE impostos_empresas SET nome=?,cnpj=?,irpj=?,csll=?,iss=? WHERE id=?')
                            ->execute([$d['nome'], $d['cnpj'], $d['irpj'], $d['csll'], $d['iss'], $id]);
                        impostosLog($id, $d['nome'], 'editou', implode('; ', $mud));
                    }
                    if ($abriu) $pdo->commit();
                } catch (Throwable $t) { if ($abriu && $pdo->inTransaction()) $pdo->rollBack(); throw $t; }
                flash('success', 'Empresa atualizada!');
            }

        } elseif ($a === 'inativar' || $a === 'excluir') {
            $st = $pdo->prepare('SELECT * FROM impostos_empresas WHERE id = ?');
            $st->execute([$id]);
            $ant = $st->fetch();
            if (!$ant) throw new Exception('Empresa não encontrada.');
            if ($ant['status'] === 'inativo') throw new Exception('A empresa já está inativa.');
            if ($ant['principal']) throw new Exception('Não é possível inativar a empresa principal (Network): marque outra empresa como principal antes.');
            if ((int)$pdo->query("SELECT COUNT(*) FROM impostos_empresas WHERE status = 'ativo'")->fetchColumn() <= 1)
                throw new Exception('Não é possível inativar a última empresa ativa.');
            $pdo->prepare("UPDATE impostos_empresas SET status = 'inativo' WHERE id = ?")->execute([$id]);
            impostosLog($id, $ant['nome'], 'inativou');
            flash('success', 'Empresa inativada! Ela deixa de entrar na margem dos pedidos ainda não faturados.');

        } elseif ($a === 'reativar') {
            $st = $pdo->prepare('SELECT * FROM impostos_empresas WHERE id = ?');
            $st->execute([$id]);
            $ant = $st->fetch();
            if (!$ant) throw new Exception('Empresa não encontrada.');
            if ($ant['status'] !== 'inativo') throw new Exception('A empresa já está ativa.');
            $pdo->prepare("UPDATE impostos_empresas SET status = 'ativo' WHERE id = ?")->execute([$id]);
            impostosLog($id, $ant['nome'], 'reativou');
            flash('success', 'Empresa reativada!');
        }
    } catch (Exception $e) { flash('danger', $e->getMessage()); }
    header('Location: ' . BASE_URL . '/admin/cadastros/impostos.php' . ($ver ? '?status=inativo' : '')); exit;
}

$verInativos = ($_GET['status'] ?? '') === 'inativo';
$st = db()->prepare('SELECT * FROM impostos_empresas WHERE status = ? ORDER BY nome');
$st->execute([$verInativos ? 'inativo' : 'ativo']);
$empresas = $st->fetchAll();
$historico = db()->query('SELECT empresa_nome, autor_nome, acao, detalhes, created_at FROM impostos_logs ORDER BY id DESC LIMIT 100')->fetchAll();
$pageTitle = 'Impostos';
require_once LAYOUT_PATH . '/header.php';
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <h4 class="fw-bold mb-0"><i class="bi bi-percent me-2"></i>Impostos<?= $verInativos ? ' <small class="text-muted fs-6">— inativas</small>' : '' ?></h4>
    <div class="d-flex gap-2">
        <button class="btn btn-outline-secondary" data-bs-toggle="modal" data-bs-target="#modalHistorico"><i class="bi bi-clock-history me-1"></i>Histórico</button>
        <?php if ($verInativos): ?>
            <a class="btn btn-outline-secondary" href="impostos.php"><i class="bi bi-arrow-left me-1"></i>Voltar às ativas</a>
        <?php else: ?>
            <a class="btn btn-outline-secondary" href="impostos.php?status=inativo"><i class="bi bi-archive me-1"></i>Ver inativos</a>
            <?php if ($podeAlterar): ?>
            <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#modal" onclick="novoReg()"><i class="bi bi-plus-lg me-1"></i>Nova Empresa</button>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</div>
<?php if (!$podeAlterar): ?>
<div class="alert alert-info py-2 small"><i class="bi bi-eye me-1"></i>Somente consulta: apenas o Comercial e a TI alteram este cadastro.</div>
<?php endif; ?>
<div class="card shadow-sm border-0"><div class="card-body p-0"><div class="table-responsive">
<table class="table table-hover mb-0">
    <thead class="table-light"><tr><th>Nome</th><th>CNPJ</th><th>IRPJ</th><th>CSLL</th><th>ISS</th><?php if ($podeAlterar): ?><th>Ações</th><?php endif; ?></tr></thead>
    <tbody>
    <?php if ($empresas): foreach ($empresas as $c): ?>
        <tr class="<?= $verInativos ? 'text-muted' : '' ?>">
            <td><strong><?= e($c['nome']) ?></strong>
                <?php if ($c['principal']): ?><span class="badge bg-primary ms-1">Principal (Network)</span><?php endif; ?>
                <?php if ($c['status'] === 'inativo'): ?><span class="badge bg-secondary ms-1">Inativo</span><?php endif; ?></td>
            <td><?= e($c['cnpj']) ?></td>
            <td><span class="badge bg-info"><?= impostosPct($c['irpj']) ?></span></td>
            <td><span class="badge bg-info"><?= impostosPct($c['csll']) ?></span></td>
            <td><span class="badge bg-info"><?= impostosPct($c['iss']) ?></span></td>
            <?php if ($podeAlterar): ?>
            <td>
                <?php if ($c['status'] === 'ativo'): ?>
                <button class="btn btn-sm btn-outline-primary" title="Editar" onclick="editarReg(<?= htmlspecialchars(json_encode($c),ENT_QUOTES) ?>)"><i class="bi bi-pencil"></i></button>
                <?php if (!$c['principal']): ?>
                <form method="POST" class="d-inline" onsubmit="return confirm('Inativar empresa? Ela deixa de entrar na margem dos pedidos ainda não faturados (os faturados não mudam).')"><input type="hidden" name="action" value="inativar"><input type="hidden" name="id" value="<?= $c['id'] ?>"><button class="btn btn-sm btn-outline-danger" title="Inativar"><i class="bi bi-slash-circle"></i></button></form>
                <?php endif; ?>
                <?php else: ?>
                <form method="POST" class="d-inline"><input type="hidden" name="action" value="reativar"><input type="hidden" name="ver" value="inativo"><input type="hidden" name="id" value="<?= $c['id'] ?>"><button class="btn btn-sm btn-outline-success" title="Reativar"><i class="bi bi-arrow-counterclockwise"></i></button></form>
                <?php endif; ?>
            </td>
            <?php endif; ?>
        </tr>
    <?php endforeach; else: ?>
        <tr><td colspan="6" class="text-center text-muted py-4"><?= $verInativos ? 'Nenhuma empresa inativa.' : 'Nenhuma empresa cadastrada.' ?></td></tr>
    <?php endif; ?>
    </tbody>
</table>
</div></div></div>

<?php if ($podeAlterar): ?>
<div class="modal fade" id="modal" tabindex="-1"><div class="modal-dialog"><div class="modal-content">
    <form method="POST">
        <input type="hidden" name="action" id="fa" value="criar"><input type="hidden" name="id" id="fi">
        <div class="modal-header"><h5 class="modal-title fw-bold" id="mt">Nova Empresa</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
        <div class="modal-body">
            <div class="mb-3"><label class="form-label fw-semibold">Nome <span class="text-danger">*</span></label><input type="text" name="nome" id="f_nome" class="form-control" maxlength="120" required></div>
            <div class="mb-3"><label class="form-label fw-semibold">CNPJ <span class="text-danger">*</span></label><input type="text" name="cnpj" id="f_cnpj" class="form-control" placeholder="00.000.000/0000-00" required></div>
            <div class="mb-3"><label class="form-label fw-semibold">IRPJ (%)</label><input type="number" step="0.01" min="0" max="100" name="irpj" id="f_irpj" class="form-control" value="0"></div>
            <div class="mb-3"><label class="form-label fw-semibold">CSLL (%)</label><input type="number" step="0.01" min="0" max="100" name="csll" id="f_csll" class="form-control" value="0"></div>
            <div class="mb-3"><label class="form-label fw-semibold">ISS (%)</label><input type="number" step="0.01" min="0" max="100" name="iss" id="f_iss" class="form-control" value="0"></div>
            <div class="form-check">
                <input class="form-check-input" type="checkbox" name="principal" value="1" id="f_principal">
                <label class="form-check-label fw-semibold" for="f_principal">Empresa principal (Network)</label>
                <div class="form-text" id="f_principal_ajuda">Só uma empresa é a principal: ela recebe os impostos do NCM na margem dos pedidos. Marcar esta troca a principal atual.</div>
            </div>
        </div>
        <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button><button type="submit" class="btn btn-primary"><i class="bi bi-save me-1"></i>Salvar</button></div>
    </form>
</div></div></div>
<script>
function novoReg(){document.getElementById('mt').textContent='Nova Empresa';document.getElementById('fa').value='criar';document.getElementById('fi').value='';document.getElementById('f_nome').value='';document.getElementById('f_cnpj').value='';document.getElementById('f_irpj').value=0;document.getElementById('f_csll').value=0;document.getElementById('f_iss').value=0;var p=document.getElementById('f_principal');p.checked=false;p.dataset.era='0';}
function editarReg(d){document.getElementById('mt').textContent='Editar Empresa';document.getElementById('fa').value='editar';document.getElementById('fi').value=d.id;document.getElementById('f_nome').value=d.nome||'';document.getElementById('f_cnpj').value=d.cnpj||'';document.getElementById('f_irpj').value=d.irpj||0;document.getElementById('f_csll').value=d.csll||0;document.getElementById('f_iss').value=d.iss||0;var p=document.getElementById('f_principal');var ehP=(d.principal==1);p.checked=ehP;p.dataset.era=ehP?'1':'0';new bootstrap.Modal(document.getElementById('modal')).show();}
document.querySelector('#modal form').addEventListener('submit',function(e){var p=document.getElementById('f_principal');if(document.getElementById('fa').value==='editar'&&p.dataset.era==='1'&&!p.checked){e.preventDefault();alert('Esta é a empresa principal (Network): para trocar, marque outra empresa como principal.');}});
</script>
<?php endif; ?>

<!-- Modal Histórico -->
<div class="modal fade" id="modalHistorico" tabindex="-1">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fw-bold"><i class="bi bi-clock-history me-2"></i>Histórico de alterações</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-0">
                <?php if (!$historico): ?>
                <div class="text-center text-muted py-4 small">Nenhuma alteração registrada ainda.</div>
                <?php else: ?>
                <table class="table table-sm table-hover mb-0" style="font-size:.85rem">
                    <thead class="table-light"><tr><th class="ps-3">Data</th><th>Usuário</th><th>Empresa</th><th>Ação</th><th>Detalhes</th></tr></thead>
                    <tbody>
                    <?php foreach ($historico as $h): ?>
                    <tr>
                        <td class="ps-3 text-nowrap"><?= date('d/m/Y H:i', strtotime($h['created_at'])) ?></td>
                        <td><?= e($h['autor_nome']) ?></td>
                        <td><?= e($h['empresa_nome']) ?></td>
                        <td class="text-nowrap"><?= e($h['acao']) ?></td>
                        <td class="text-muted"><?= e($h['detalhes']) ?></td>
                    </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <div class="small text-muted px-3 py-2">Mostrando as últimas 100 alterações.</div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>
<?php require_once LAYOUT_PATH . '/footer.php'; ?>
