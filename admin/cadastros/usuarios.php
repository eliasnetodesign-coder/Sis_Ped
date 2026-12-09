<?php
require_once __DIR__ . '/../../config.php';
requireAdmin();
$eu = usuario(); // quem está operando a tela

// Tipos de acesso (valor armazenado x rótulo). Só os quatro primeiros entram no portal admin; os outros
// sete continuam no banco (ENUM) mas não são oferecidos na escolha (ver docs/cadastros/usuarios-spec.md#perfis).
$TIPOS_ACESSO = [
    'comercial'                => 'Comercial',
    'financeiro'               => 'Financeiro',
    'supervisor'               => 'Supervisor',
    'tecnologia da informacao' => 'Tecnologia da Informação',
    'recursos humanos'         => 'Recursos Humanos',
    'marketing'                => 'Marketing',
    'diretoria'                => 'Diretoria',
    'centro tecnico'           => 'Centro Técnico',
    'contabilidade'            => 'Contabilidade',
    'recepcao'                 => 'Recepção',
    'expedicao'                => 'Expedição',
];
$TIPOS_ESCOLHA = array_intersect_key($TIPOS_ACESSO, array_flip(['comercial', 'financeiro', 'supervisor', 'tecnologia da informacao']));

// Quantos clientes ativos estão na carteira do supervisor (carteira = COALESCE(supervisor, vendedor) = nome)
function usuarioCarteira($nome) {
    $st = db()->prepare("SELECT COUNT(*) FROM clientes WHERE status = 'ativo' AND COALESCE(supervisor, vendedor) = ?");
    $st->execute([(string)$nome]);
    return (int)$st->fetchColumn();
}

// Histórico de alterações (usuario_nome é gravado junto: o registro pode mudar de nome depois)
function usuarioLog($alvoId, $alvoNome, $acao, $detalhes = '') {
    global $eu;
    db()->prepare('INSERT INTO usuarios_logs (usuario_id, usuario_nome, autor_nome, acao, detalhes) VALUES (?,?,?,?,?)')
        ->execute([(int)$alvoId, $alvoNome, $eu['nome'] ?? '—', $acao, $detalhes]);
}

$ROT_CAMPOS = ['codigo' => 'Código', 'nome' => 'Nome', 'email' => 'E-mail', 'departamento' => 'Departamento',
               'divisao_vendas' => 'Divisão de Vendas', 'tipo_acesso' => 'Tipo de Acesso', 'tipo_usuario' => 'Tipo de Usuário',
               'celular' => 'Celular', 'ramal' => 'Ramal', 'status' => 'Status'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $a = $_POST['action'] ?? '';
    try {
        $campos = ['codigo' => $_POST['codigo'] ?? '', 'nome' => $_POST['nome'] ?? '', 'email' => $_POST['email'] ?? '',
                   'departamento' => $_POST['departamento'] ?? '', 'divisao_vendas' => $_POST['divisao_vendas'] ?? '',
                   'tipo_acesso' => $_POST['tipo_acesso'] ?? '', 'tipo_usuario' => $_POST['tipo_usuario'] ?? '',
                   'celular' => $_POST['celular'] ?? '', 'ramal' => $_POST['ramal'] ?? '', 'status' => $_POST['status'] ?? ''];
        $senhaNova = (string)($_POST['senha'] ?? '');
        // Senha definida pelo administrador: mínimo de 8 caracteres
        if ($senhaNova !== '' && mb_strlen($senhaNova) < 8) throw new Exception('A senha deve ter no mínimo 8 caracteres.');

        if ($a === 'criar') {
            if ($senhaNova === '') throw new Exception('Senha obrigatória.');
            usuarioEmailDeCliente($campos['email']);
            $d = array_values($campos);
            $d[] = senhaHash($senhaNova);
            db()->prepare('INSERT INTO usuarios (codigo,nome,email,departamento,divisao_vendas,tipo_acesso,tipo_usuario,celular,ramal,status,senha,senha_temporaria) VALUES (?,?,?,?,?,?,?,?,?,?,?,1)')->execute($d);
            usuarioLog((int)db()->lastInsertId(), $campos['nome'], 'criou',
                'Perfil: ' . ($TIPOS_ACESSO[$campos['tipo_acesso']] ?? $campos['tipo_acesso']) . ' | Tipo de Usuário: ' . $campos['tipo_usuario']);
            flash('success', 'Usuário criado! Ele deverá trocar a senha no primeiro acesso.');
        } elseif ($a === 'editar') {
            $id = (int)$_POST['id'];
            $ant = db()->prepare('SELECT * FROM usuarios WHERE id=?');
            $ant->execute([$id]);
            $ant = $ant->fetch();
            if (!$ant) throw new Exception('Usuário não encontrado.');
            // Supervisor com clientes na carteira não pode ser renomeado, inativado nem mudar de perfil
            if ($ant['tipo_acesso'] === 'supervisor'
                && ($campos['nome'] !== (string)$ant['nome'] || $campos['tipo_acesso'] !== 'supervisor'
                    || ($campos['status'] === 'inativo' && $ant['status'] === 'ativo'))) {
                $n = usuarioCarteira($ant['nome']);
                if ($n > 0) throw new Exception('Este supervisor ainda tem ' . $n . ' cliente' . ($n > 1 ? 's' : '') . ' na carteira. Reatribua os clientes antes de alterar o nome, o perfil ou o status.');
            }
            if (strcasecmp($campos['email'], (string)$ant['email']) !== 0) usuarioEmailDeCliente($campos['email']);
            $d = array_values($campos);
            $d[] = $id;
            db()->prepare('UPDATE usuarios SET codigo=?,nome=?,email=?,departamento=?,divisao_vendas=?,tipo_acesso=?,tipo_usuario=?,celular=?,ramal=?,status=? WHERE id=?')->execute($d);
            $alt = [];
            foreach ($campos as $k => $v) {
                if ((string)$ant[$k] !== (string)$v) {
                    $fmt = function ($x) use ($k, $TIPOS_ACESSO) { return $k === 'tipo_acesso' ? ($TIPOS_ACESSO[$x] ?? $x) : $x; };
                    $alt[] = $ROT_CAMPOS[$k] . ': "' . $fmt($ant[$k]) . '" → "' . $fmt($v) . '"';
                }
            }
            if ($senhaNova !== '') {
                // Senha definida pelo administrador vale só até o primeiro acesso
                db()->prepare('UPDATE usuarios SET senha=?, senha_temporaria=1 WHERE id=?')->execute([senhaHash($senhaNova), $id]);
                $alt[] = 'senha redefinida';
            }
            if ($alt) usuarioLog($id, $campos['nome'], 'editou', implode(' | ', $alt));
            flash('success', 'Usuário atualizado!' . ($senhaNova !== '' ? ' Ele deverá trocar a senha no próximo acesso.' : ''));
        } elseif ($a === 'excluir') {
            // "Excluir" inativa: o registro e o histórico são preservados
            $uid = (int)$_POST['id'];
            if ($uid === (int)$eu['id']) throw new Exception('Não é possível excluir o próprio usuário.');
            $ant = db()->prepare('SELECT nome, tipo_acesso, status FROM usuarios WHERE id=?');
            $ant->execute([$uid]);
            $ant = $ant->fetch();
            if (!$ant) throw new Exception('Usuário não encontrado.');
            if ($ant['tipo_acesso'] === 'supervisor') {
                $n = usuarioCarteira($ant['nome']);
                if ($n > 0) throw new Exception('Este supervisor ainda tem ' . $n . ' cliente' . ($n > 1 ? 's' : '') . ' na carteira. Reatribua os clientes antes de inativá-lo.');
            }
            db()->prepare("UPDATE usuarios SET status='inativo' WHERE id=?")->execute([$uid]);
            if ($ant['status'] !== 'inativo') usuarioLog($uid, $ant['nome'], 'inativou');
            flash('success', 'Usuário inativado.');
        } elseif ($a === 'reativar') {
            $uid = (int)$_POST['id'];
            $ant = db()->prepare('SELECT nome, status FROM usuarios WHERE id=?');
            $ant->execute([$uid]);
            $ant = $ant->fetch();
            if (!$ant) throw new Exception('Usuário não encontrado.');
            db()->prepare("UPDATE usuarios SET status='ativo' WHERE id=?")->execute([$uid]);
            if ($ant['status'] !== 'ativo') usuarioLog($uid, $ant['nome'], 'reativou');
            flash('success', 'Usuário reativado.');
        }
    } catch (Exception $e) { flash('danger', 'Erro: ' . $e->getMessage()); }
    header('Location: ' . BASE_URL . '/admin/cadastros/usuarios.php' . (($_POST['ver'] ?? '') === 'inativo' ? '?status=inativo' : '')); exit;
}

// Recusa e-mail que já pertence a um cliente (o login procura clientes primeiro; o usuário nunca entraria)
function usuarioEmailDeCliente($email) {
    if (trim((string)$email) === '') return;
    $st = db()->prepare('SELECT COUNT(*) FROM clientes WHERE LOWER(email) = LOWER(?)');
    $st->execute([trim($email)]);
    if ((int)$st->fetchColumn() > 0) throw new Exception('Este e-mail já é usado por um cliente.');
}

$verInativos = ($_GET['status'] ?? '') === 'inativo';
$st = db()->prepare('SELECT * FROM usuarios WHERE status = ? ORDER BY nome');
$st->execute([$verInativos ? 'inativo' : 'ativo']);
$usuarios = $st->fetchAll();

// Últimas 100 alterações
$historico = db()->query('SELECT usuario_nome, autor_nome, acao, detalhes, created_at FROM usuarios_logs ORDER BY id DESC LIMIT 100')->fetchAll();

$pageTitle = 'Cadastro de Usuários';
require_once LAYOUT_PATH . '/header.php';
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <h4 class="fw-bold mb-0"><i class="bi bi-person-badge me-2"></i>Cadastro de Usuários</h4>
    <div class="d-flex gap-2">
        <?php if ($verInativos): ?>
        <a class="btn btn-outline-secondary" href="usuarios.php"><i class="bi bi-arrow-left me-1"></i>Ver ativos</a>
        <?php else: ?>
        <a class="btn btn-outline-secondary" href="usuarios.php?status=inativo"><i class="bi bi-archive me-1"></i>Ver inativos</a>
        <?php endif; ?>
        <button class="btn btn-outline-secondary" data-bs-toggle="modal" data-bs-target="#modalHistorico"><i class="bi bi-clock-history me-1"></i>Histórico</button>
        <?php if (!$verInativos): ?>
        <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#modal" onclick="novoReg()"><i class="bi bi-plus-lg me-1"></i>Novo Usuário</button>
        <?php endif; ?>
    </div>
</div>
<div class="card shadow-sm border-0"><div class="card-body p-0"><div class="table-responsive">
<table class="table table-hover mb-0">
    <thead class="table-light"><tr><th>Código</th><th>Nome</th><th>E-mail</th><th>Departamento</th><th>Tipo de Acesso</th><th>Celular</th><th>Status</th><th>Ações</th></tr></thead>
    <tbody>
    <?php if ($usuarios): foreach ($usuarios as $u): ?>
        <tr>
            <td><?= e($u['codigo']) ?></td>
            <td><strong><?= e($u['nome']) ?></strong></td>
            <td><small><?= e($u['email']) ?></small></td>
            <td><?= e($u['departamento']) ?></td>
            <?php $badgeColor = $u['tipo_acesso']==='comercial'?'primary':($u['tipo_acesso']==='supervisor'?'success':($u['tipo_acesso']==='financeiro'?'warning':'secondary')); ?>
            <td><span class="badge bg-<?= $badgeColor ?>"><?= e($TIPOS_ACESSO[$u['tipo_acesso']] ?? ucfirst($u['tipo_acesso'])) ?></span></td>
            <td><?= e($u['celular']) ?></td>
            <td><?= statusBadge($u['status']) ?></td>
            <td>
                <?php if ($verInativos): ?>
                <form method="POST" class="d-inline"><input type="hidden" name="action" value="reativar"><input type="hidden" name="ver" value="inativo"><input type="hidden" name="id" value="<?= $u['id'] ?>"><button class="btn btn-sm btn-outline-success" title="Reativar"><i class="bi bi-arrow-counterclockwise"></i></button></form>
                <?php else: ?>
                <button class="btn btn-sm btn-outline-primary" onclick="editarReg(<?= htmlspecialchars(json_encode(array_diff_key($u, ['senha' => 1])),ENT_QUOTES) ?>)"><i class="bi bi-pencil"></i></button>
                <form method="POST" class="d-inline" onsubmit="return confirm('Excluir este usuário? Ele será inativado (o histórico é preservado).')"><input type="hidden" name="action" value="excluir"><input type="hidden" name="id" value="<?= $u['id'] ?>"><button class="btn btn-sm btn-outline-danger" title="Excluir"><i class="bi bi-trash"></i></button></form>
                <?php endif; ?>
            </td>
        </tr>
    <?php endforeach; else: ?>
        <tr><td colspan="8" class="text-center text-muted py-4"><?= $verInativos ? 'Nenhum usuário inativo.' : 'Nenhum usuário cadastrado.' ?></td></tr>
    <?php endif; ?>
    </tbody>
</table></div></div></div>

<div class="modal fade" id="modal" tabindex="-1"><div class="modal-dialog modal-lg modal-dialog-scrollable"><div class="modal-content">
    <form method="POST">
        <input type="hidden" name="action" id="fa" value="criar"><input type="hidden" name="id" id="fi">
        <div class="modal-header"><h5 class="modal-title fw-bold" id="mt">Novo Usuário</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
        <div class="modal-body">
            <div class="row g-3">
                <div class="col-md-3"><label class="form-label fw-semibold">Código</label><input type="text" name="codigo" id="f_cod" class="form-control"></div>
                <div class="col-md-9"><label class="form-label fw-semibold">Nome <span class="text-danger">*</span></label><input type="text" name="nome" id="f_nome" class="form-control" required></div>
                <div class="col-md-6"><label class="form-label fw-semibold">E-mail <span class="text-danger">*</span></label><input type="email" name="email" id="f_email" class="form-control" required></div>
                <div class="col-md-6"><label class="form-label fw-semibold">Senha <small class="text-muted">(em branco para manter; mínimo 8)</small></label>
                    <div class="input-group"><input type="password" name="senha" id="f_senha" class="form-control" autocomplete="new-password" minlength="8"><button type="button" class="btn btn-outline-secondary" onclick="var i=document.getElementById('f_senha');i.type=i.type==='password'?'text':'password'" title="Mostrar/ocultar"><i class="bi bi-eye"></i></button></div>
                    <small class="text-muted">Ele terá que trocar a senha no primeiro acesso.</small></div>
                <div class="col-md-4"><label class="form-label fw-semibold">Departamento</label><input type="text" name="departamento" id="f_dep" class="form-control"></div>
                <div class="col-md-4"><label class="form-label fw-semibold">Divisão de Vendas</label><input type="text" name="divisao_vendas" id="f_div" class="form-control"></div>
                <div class="col-md-4"><label class="form-label fw-semibold">Tipo de Acesso <span class="text-danger">*</span></label>
                    <select name="tipo_acesso" id="f_tipo" class="form-select" required>
                        <?php foreach ($TIPOS_ESCOLHA as $val => $lbl): ?>
                        <option value="<?= e($val) ?>"><?= e($lbl) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-4"><label class="form-label fw-semibold">Tipo de Usuário</label>
                    <select name="tipo_usuario" id="f_tusr" class="form-select">
                        <option value="Interno">Interno</option>
                        <option value="Externo">Externo</option>
                    </select>
                    <small class="text-muted">Externo exige verificação por WhatsApp fora do IP autorizado.</small>
                </div>
                <div class="col-md-4"><label class="form-label fw-semibold">Celular</label><input type="text" name="celular" id="f_tel" class="form-control" placeholder="(11) 99999-9999"></div>
                <div class="col-md-2"><label class="form-label fw-semibold">Ramal</label><input type="text" name="ramal" id="f_ramal" class="form-control"></div>
                <div class="col-md-2"><label class="form-label fw-semibold">Status</label><select name="status" id="f_status" class="form-select"><option value="ativo">Ativo</option><option value="inativo">Inativo</option></select></div>
            </div>
        </div>
        <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button><button type="submit" class="btn btn-primary"><i class="bi bi-save me-1"></i>Salvar</button></div>
    </form>
</div></div></div>
<!-- Modal Histórico -->
<div class="modal fade" id="modalHistorico" tabindex="-1"><div class="modal-dialog modal-xl modal-dialog-scrollable"><div class="modal-content">
    <div class="modal-header"><h5 class="modal-title fw-bold"><i class="bi bi-clock-history me-2"></i>Histórico de alterações</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
    <div class="modal-body p-0">
        <?php if (!$historico): ?>
        <div class="text-center text-muted py-4 small">Nenhuma alteração registrada ainda.</div>
        <?php else: ?>
        <table class="table table-sm table-hover mb-0" style="font-size:.85rem">
            <thead class="table-light"><tr><th class="ps-3">Data</th><th>Feito por</th><th>Usuário</th><th>Ação</th><th>Detalhes</th></tr></thead>
            <tbody>
            <?php foreach ($historico as $h): ?>
            <tr><td class="ps-3 text-nowrap"><?= date('d/m/Y H:i', strtotime($h['created_at'])) ?></td><td><?= e($h['autor_nome']) ?></td><td><?= e($h['usuario_nome']) ?></td><td class="text-nowrap"><?= e($h['acao']) ?></td><td class="text-muted"><?= e($h['detalhes']) ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <div class="small text-muted px-3 py-2">Mostrando as últimas 100 alterações.</div>
        <?php endif; ?>
    </div>
</div></div></div>
<script>
var _tiposRotulos = <?= json_encode($TIPOS_ACESSO, JSON_UNESCAPED_UNICODE) ?>;
// Perfis fora da lista de escolha (sem acesso ao portal) só aparecem ao editar quem já os tem
function limpaExtra(){var s=document.getElementById('f_tipo');Array.prototype.slice.call(s.options).forEach(function(o){if(o.dataset.extra)s.removeChild(o);});}
function novoReg(){limpaExtra();document.getElementById('mt').textContent='Novo Usuário';document.getElementById('fa').value='criar';document.getElementById('fi').value='';['cod','nome','email','senha','dep','div','tel','ramal'].forEach(function(f){document.getElementById('f_'+f).value='';});document.getElementById('f_tipo').value='comercial';document.getElementById('f_tusr').value='Interno';document.getElementById('f_status').value='ativo';}
function editarReg(d){document.getElementById('mt').textContent='Editar Usuário';document.getElementById('fa').value='editar';document.getElementById('fi').value=d.id;document.getElementById('f_cod').value=d.codigo||'';document.getElementById('f_nome').value=d.nome||'';document.getElementById('f_email').value=d.email||'';document.getElementById('f_senha').value='';document.getElementById('f_dep').value=d.departamento||'';document.getElementById('f_div').value=d.divisao_vendas||'';limpaExtra();var sel=document.getElementById('f_tipo');if(d.tipo_acesso&&!Array.prototype.some.call(sel.options,function(o){return o.value===d.tipo_acesso;})){var ex=new Option((_tiposRotulos[d.tipo_acesso]||d.tipo_acesso)+' (sem acesso ao portal)',d.tipo_acesso);ex.dataset.extra='1';sel.add(ex);}sel.value=d.tipo_acesso||'comercial';document.getElementById('f_tusr').value=d.tipo_usuario||'Interno';document.getElementById('f_tel').value=d.celular||'';document.getElementById('f_ramal').value=d.ramal||'';document.getElementById('f_status').value=d.status||'ativo';new bootstrap.Modal(document.getElementById('modal')).show();}
</script>
<?php require_once LAYOUT_PATH . '/footer.php'; ?>
