<?php
require_once __DIR__ . '/../config.php';
requireCliente();
$u = usuario();

// Modo Bônus MA: filtra linhas e força tipo_venda = bonificacao
$MA_LINHAS = ['MAT APOIO ITALLIAN - BRINDE', 'MAT APOIO ITALLIAN - VENDIDO'];
$modoMA    = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $itens           = $_POST['itens'] ?? [];
    $obs_geral       = trim($_POST['observacoes'] ?? '');
    $editarId        = (int)($_POST['editar_id'] ?? 0);
    $tipoVenda       = (isset($_POST['modo']) && $_POST['modo'] === 'ma_bonus') ? 'bonificacao' : 'venda';
    $formaPagamento  = trim($_POST['forma_pagamento'] ?? '');
    $creditoAplicado = $editarId > 0 ? 0.0 : max(0.0, (float)($_POST['credito_aplicado'] ?? 0));

    $cli = db()->prepare('SELECT c.* FROM clientes c WHERE c.id = ?');
    $cli->execute([$u['id']]);
    $cli = $cli->fetch();

    // Canal de Exportação: condição de pagamento fixa "A Vista" (não é perguntada ao cliente)
    if ($tipoVenda !== 'bonificacao' && canalEhExportacao((int)($cli['canal_venda_id'] ?? 0))) {
        $formaPagamento = 'A Vista';
    }

    // Forma de pagamento obrigatória (exceto pedidos de bonificação MA)
    if ($tipoVenda !== 'bonificacao' && $formaPagamento === '') {
        flash('danger', t('Selecione uma forma de pagamento para continuar.'));
        header('Location: ' . BASE_URL . '/cliente/novo-pedido.php' . ($editarId ? '?editar=' . $editarId : ''));
        exit;
    }

    // Bonificação: sem desconto de canal/cliente; demais vendas aplicam desconto
    $desconto = ($tipoVenda === 'bonificacao')
        ? 0.0
        : ((float)($cli['desconto_cliente'] ?? 0) + (float)($cli['desconto_canal'] ?? 0)) / 100;
    // Bonificação usa a tabela Network; venda normal usa a coluna conforme a moeda do cliente
    $colPreco = colPrecoMoeda($cli['moeda'] ?? 'BRL', $tipoVenda === 'bonificacao');
    // Bonificação usa preço network (BRL); não converte. Demais usam a cotação do dia.
    $cotacaoPedido = ($tipoVenda === 'bonificacao') ? null : cotacaoDia($cli['moeda'] ?? 'BRL');
    $data          = date('Y-m-d');
    $campanhas_all = db()->query('SELECT codigo_campanha, produto_id, linha, grupo, subgrupo, canal_venda_id, quantidade, desconto FROM campanhas WHERE ' . campanhaVigenteSql())->fetchAll();
    $canalVendaId  = (int)($cli['canal_venda_id'] ?? 0);
    $criados         = 0;
    $ids_criados     = [];
    $processedIds    = [];
    $loteMap         = [];
    $existingCampanha = [];
    $existingLote    = null;

    try {
        if ($editarId > 0) {
            $orig = db()->prepare('SELECT id, lote_id, produto_id FROM pedidos WHERE id = ? AND cliente_id = ? AND status = "comercial"');
            $orig->execute([$editarId, $u['id']]);
            $orig = $orig->fetch();
            if (!$orig) throw new Exception(t('Pedido não disponível para edição.'));
            $existingLote = $orig['lote_id'] ?: null;
            if ($existingLote) {
                $loteItems = db()->prepare('SELECT id, produto_id, desconto_campanha FROM pedidos WHERE lote_id = ? AND cliente_id = ?');
                $loteItems->execute([$existingLote, $u['id']]);
                foreach ($loteItems->fetchAll() as $li) {
                    $loteMap[(int)$li['produto_id']]          = (int)$li['id'];
                    $existingCampanha[(int)$li['produto_id']] = (float)($li['desconto_campanha'] ?? 0);
                }
            } else {
                $stmt2 = db()->prepare('SELECT desconto_campanha FROM pedidos WHERE id = ?');
                $stmt2->execute([$editarId]);
                $row2 = $stmt2->fetch();
                $loteMap[(int)$orig['produto_id']]          = $editarId;
                $existingCampanha[(int)$orig['produto_id']] = (float)($row2['desconto_campanha'] ?? 0);
            }
        }

        $lote_id = $existingLote ?: uniqid('L', true);
        // Um número por lote (PAAMMNNNNN): na edição, o pedido mantém o número que já tem
        $numLote = null;
        if ($editarId > 0) {
            $nq = db()->prepare('SELECT numero_pedido FROM pedidos WHERE id = ?');
            $nq->execute([$editarId]);
            $numLote = $nq->fetchColumn() ?: null;
        }
        if (!$numLote) $numLote = proximoNumeroPedido();

        // Passagem 1: coletar todos os itens válidos e calcular totais por linha/grupo/subgrupo
        $items_data     = [];
        $totaisLinha    = [];
        $totaisGrupo    = [];
        $totaisSubgrupo = [];
        foreach ($itens as $pid => $item) {
            $qtd = max(0, (int)($item['quantidade'] ?? 0));
            if ($qtd <= 0) continue;
            $produto_id = (int)($item['produto_id'] ?? $pid);
            $stmtP = db()->prepare("SELECT p.*, COALESCE($colPreco, p.vendas_varejo) as preco FROM produtos p LEFT JOIN tabela_precos t ON t.produto_id = p.id AND t.status = 'ativo' WHERE p.id = ? AND p.status = \"ativo\"");
            $stmtP->execute([$produto_id]);
            $prod = $stmtP->fetch();
            if (!$prod) continue;
            $items_data[] = ['produto_id' => $produto_id, 'qtd' => $qtd, 'prod' => $prod];
            $l = trim($prod['linha']    ?? ''); if ($l) $totaisLinha[$l]    = ($totaisLinha[$l]    ?? 0) + $qtd;
            $g = trim($prod['grupo']    ?? ''); if ($g) $totaisGrupo[$g]    = ($totaisGrupo[$g]    ?? 0) + $qtd;
            $s = trim($prod['subgrupo'] ?? ''); if ($s) $totaisSubgrupo[$s] = ($totaisSubgrupo[$s] ?? 0) + $qtd;
        }

        // Soma das quantidades pedidas por produto e por campanha de produtos
        // (campanha com vários produtos: o mínimo considera a soma de todos eles)
        $qtdPorProduto = [];
        foreach ($items_data as $it) $qtdPorProduto[$it['produto_id']] = ($qtdPorProduto[$it['produto_id']] ?? 0) + $it['qtd'];
        $totaisCampanha = [];
        foreach ($campanhas_all as $camp) {
            if (!$camp['produto_id']) continue;
            $cod = $camp['codigo_campanha'];
            $totaisCampanha[$cod] = ($totaisCampanha[$cod] ?? 0) + ($qtdPorProduto[(int)$camp['produto_id']] ?? 0);
        }

        // Campanhas de desconto do novo modelo (condições E, qtd OU valor por categoria)
        $ctxCamp = ctxCampanha(array_map(fn($it) => [
            'produto_id' => $it['produto_id'], 'qtd' => $it['qtd'],
            'linha' => $it['prod']['linha'] ?? '', 'grupo' => $it['prod']['grupo'] ?? '', 'subgrupo' => $it['prod']['subgrupo'] ?? '',
            'preco' => (float)$it['prod']['preco'],
        ], $items_data), $canalVendaId, (int)$u['id']);
        $descAvancados = avaliarCampanhasDescontoAvancadas($ctxCamp);

        // Passagem 2: gravar cada item aplicando desconto de campanha com base nos totais
        foreach ($items_data as $it) {
            $produto_id  = $it['produto_id'];
            $qtd         = $it['qtd'];
            $prod        = $it['prod'];
            $valor_total = $qtd * (float)$prod['preco'] * (1 - $desconto);

            $isExistingItem = ($editarId > 0 && isset($loteMap[$produto_id]));

            if ($isExistingItem) {
                // Preserva o desconto de campanha já gravado — não recalcula para itens existentes
                $campDesc = $existingCampanha[$produto_id] ?? 0;
            } else {
                // Item novo na edição ou pedido novo: calcula campanha a partir dos totais
                $campDescJS = (float)($itens[$produto_id]['camp_desc'] ?? 0);
                $campDesc   = 0;
                foreach ($campanhas_all as $camp) {
                    if ((int)$camp['quantidade'] <= 0) continue;
                    if ($camp['canal_venda_id'] && (int)$camp['canal_venda_id'] !== $canalVendaId) continue;
                    if ($camp['produto_id'] && (int)$camp['produto_id'] !== $produto_id) continue;
                    if (!$camp['produto_id']) {
                        $cLinha    = trim(preg_replace('/\d+/', '', $camp['linha']    ?? ''));
                        $cGrupo    = trim(preg_replace('/\d+/', '', $camp['grupo']    ?? ''));
                        $cSubgrupo = trim(preg_replace('/\d+/', '', $camp['subgrupo'] ?? ''));
                        if ($cLinha) {
                            if ($cLinha !== trim($prod['linha'] ?? '')) continue;
                            $qtdRef = $totaisLinha[$cLinha] ?? 0;
                        } elseif ($cGrupo) {
                            if ($cGrupo !== trim($prod['grupo'] ?? '')) continue;
                            $qtdRef = $totaisGrupo[$cGrupo] ?? 0;
                        } elseif ($cSubgrupo) {
                            if ($cSubgrupo !== trim($prod['subgrupo'] ?? '')) continue;
                            $qtdRef = $totaisSubgrupo[$cSubgrupo] ?? 0;
                        } else {
                            $qtdRef = $qtd;
                        }
                    } else {
                        // Campanha por produto: usa a soma das quantidades de todos os produtos da campanha
                        $qtdRef = $totaisCampanha[$camp['codigo_campanha']] ?? $qtd;
                    }
                    if ($qtdRef < (int)$camp['quantidade']) continue;
                    if ((float)$camp['desconto'] > $campDesc) $campDesc = (float)$camp['desconto'];
                }
                // Se PHP não detectou campanha mas JS detectou, valida e usa o valor do JS
                if ($campDescJS > $campDesc) {
                    $validDesc = array_column($campanhas_all, 'desconto');
                    if (in_array(number_format($campDescJS, 4), array_map(fn($d) => number_format((float)$d, 4), $validDesc))) {
                        $campDesc = $campDescJS;
                    }
                }
                // Campanhas de desconto do novo modelo: desconto incide nos itens dos grupos da condição
                foreach ($descAvancados as $ac) {
                    if ($ac['desconto'] > $campDesc && itemBateGruposAlvo($prod, $ac['gruposAlvo'])) {
                        $campDesc = $ac['desconto'];
                    }
                }
            }

            if ($campDesc > 0) $valor_total *= (1 - $campDesc / 100);

            if ($editarId > 0 && isset($loteMap[$produto_id])) {
                db()->prepare('UPDATE pedidos SET produto_id=?,descricao_produto=?,codigo_barra=?,quantidade_total=?,valor_total=?,observacoes=?,lote_id=?,desconto_campanha=?,forma_pagamento=? WHERE id=? AND cliente_id=?')
                    ->execute([$produto_id, $prod['descricao_pt'], $prod['codigo_barra'], $qtd, $valor_total, $obs_geral, $lote_id, $campDesc ?: null, $formaPagamento ?: null, $loteMap[$produto_id], $u['id']]);
                $processedIds[] = $loteMap[$produto_id];
                $ids_criados[]  = $loteMap[$produto_id];
            } else {
                $num = $numLote;
                db()->prepare('INSERT INTO pedidos (numero_pedido,tipo_venda,data_pedido,cliente_id,produto_id,supervisor,codigo_barra,descricao_produto,quantidade_total,valor_total,status,observacoes,lote_id,desconto_campanha,forma_pagamento,moeda,cotacao) VALUES (?,?,?,?,?,?,?,?,?,?,"comercial",?,?,?,?,?,?)')
                    ->execute([$num,$tipoVenda,$data,$u['id'],$produto_id,$cli['supervisor']??$cli['vendedor']??'',$prod['codigo_barra'],$prod['descricao_pt'],$qtd,$valor_total,$obs_geral,$lote_id,$campDesc ?: null,$formaPagamento ?: null,$cli['moeda'] ?? 'BRL',$cotacaoPedido]);
                $newId = (int)db()->lastInsertId();
                $processedIds[] = $newId;
                $ids_criados[]  = $newId;
            }
            $criados++;
        }

        if ($editarId > 0) {
            foreach ($loteMap as $mapPid => $mapPedId) {
                if (!in_array($mapPedId, $processedIds)) {
                    db()->prepare('DELETE FROM pedidos WHERE id = ? AND cliente_id = ?')->execute([$mapPedId, $u['id']]);
                }
            }
        }

        if ($criados > 0) {
            if ($tipoVenda === 'bonificacao') {
                $maLogIdPost         = (int)($_POST['ma_log_id'] ?? 0);
                $maOriginalTotalPost = (float)($_POST['ma_original_total'] ?? 0);
                if ($maLogIdPost > 0) {
                    $ph = implode(',', array_fill(0, count($ids_criados), '?'));
                    $sumStmt = db()->prepare("SELECT COALESCE(SUM(valor_total),0) FROM pedidos WHERE id IN ($ph)");
                    $sumStmt->execute($ids_criados);
                    $novoTotal = (float)$sumStmt->fetchColumn();
                    $delta     = $novoTotal - $maOriginalTotalPost;
                    if (abs($delta) > 0.001) {
                        db()->prepare('UPDATE bonus_ma_logs SET valor_utilizado = valor_utilizado + ? WHERE id = ?')
                            ->execute([$delta, $maLogIdPost]);
                    }
                }
            }

            // Total bruto do pedido (soma dos itens)
            $phT = implode(',', array_fill(0, count($ids_criados), '?'));
            $totBrStmt = db()->prepare("SELECT COALESCE(SUM(valor_total * (CASE WHEN moeda <> 'BRL' AND cotacao > 0 THEN cotacao ELSE 1 END)),0) FROM pedidos WHERE id IN ($phT)");
            $totBrStmt->execute($ids_criados);
            $totalPedido = (float)$totBrStmt->fetchColumn();

            // Total na moeda do cliente (sem conversão) — usado só para exibir o cálculo do bônus
            $totMoStmt = db()->prepare("SELECT COALESCE(SUM(valor_total),0) FROM pedidos WHERE id IN ($phT)");
            $totMoStmt->execute($ids_criados);
            $totalPedidoMoeda = (float)$totMoStmt->fetchColumn();

            // Detalhamento fiscal (NF) = Σ qtd × preço Network × (1 + IPI/100). O crédito só pode ser usado
            // sobre a diferença (valor do pedido − NF); o excedente fica para outro pedido.
            $nfStmt = db()->prepare("SELECT COALESCE(SUM(p.quantidade_total * COALESCE(t.preco_network,0) * (1 + COALESCE(n.ipi,0)/100)),0)
                FROM pedidos p
                LEFT JOIN produtos pr     ON pr.id = p.produto_id
                LEFT JOIN tabela_precos t ON t.produto_id = pr.id
                LEFT JOIN ncm n           ON n.id = pr.ncm_id
                WHERE p.id IN ($phT)");
            $nfStmt->execute($ids_criados);
            $nfPedido   = (float)$nfStmt->fetchColumn();
            $difCredito = max(0, $totalPedido - $nfPedido);

            // Desconto Pix: 5% sobre o valor total do pedido (somente venda via Pix).
            $isPix       = ($tipoVenda === 'venda' && strcasecmp($formaPagamento, 'Pix') === 0);
            $descontoPix = $isPix ? round($totalPedido * 0.05, 2) : 0.0;

            // Crédito limitado à diferença (pedido − NF) MENOS o desconto Pix. O excedente fica para outro pedido.
            $limiteCredito   = max(0, $difCredito - $descontoPix);
            $creditoAplicado = $creditoAplicado > 0.001 ? min($creditoAplicado, $limiteCredito) : 0.0;
            db()->prepare('UPDATE pedidos SET desconto_pagamento = NULL WHERE lote_id = ?')->execute([$lote_id]);
            if ($descontoPix > 0) {
                db()->prepare('UPDATE pedidos SET desconto_pagamento = ? WHERE id = ?')
                    ->execute([$descontoPix, $ids_criados[0]]);
            }

            // Grava o crédito utilizado e deduz dos créditos aprovados (FIFO)
            if ($creditoAplicado > 0.001) {
                // Grava o crédito utilizado no primeiro item do lote (abate só o total)
                db()->prepare('UPDATE pedidos SET credito_utilizado = ? WHERE id = ?')
                    ->execute([$creditoAplicado, $ids_criados[0]]);

                // Deduz FIFO dos créditos aprovados
                $credsStmt = db()->prepare("
                    SELECT cr.id, cr.valor - COALESCE(cr.valor_utilizado,0) AS saldo
                    FROM creditos cr
                    LEFT JOIN (
                        SELECT l1.credito_id, l1.acao
                        FROM creditos_logs l1
                        INNER JOIN (SELECT credito_id, MAX(id) AS max_id FROM creditos_logs GROUP BY credito_id) l2
                            ON l2.credito_id = l1.credito_id AND l2.max_id = l1.id
                    ) lg ON lg.credito_id = cr.id
                    WHERE cr.cliente_id = ? AND lg.acao = 'aprovado' AND cr.status = 'ativo'
                      AND cr.valor > COALESCE(cr.valor_utilizado,0)
                    ORDER BY cr.data ASC, cr.id ASC
                ");
                $credsStmt->execute([$u['id']]);
                $restante = $creditoAplicado;
                foreach ($credsStmt->fetchAll() as $cred) {
                    if ($restante <= 0.001) break;
                    $deduzir  = min($restante, (float)$cred['saldo']);
                    db()->prepare('UPDATE creditos SET valor_utilizado = COALESCE(valor_utilizado,0) + ? WHERE id = ?')
                        ->execute([$deduzir, $cred['id']]);
                    $restante -= $deduzir;
                }
            }

            // Grava log de criação/edição pelo cliente
            $logNumRow = db()->prepare('SELECT numero_pedido FROM pedidos WHERE id = ? LIMIT 1');
            $logNumRow->execute([$ids_criados[0]]);
            $logNumPed = $logNumRow->fetchColumn() ?: "#{$ids_criados[0]}";
            $logAcao   = $editarId > 0 ? 'Pedido editado pelo cliente' : 'Pedido criado pelo cliente';
            $logAntes  = $editarId > 0 ? 'comercial' : null;
            $logDet    = array_filter([
                $formaPagamento  ? 'Pagamento: ' . $formaPagamento : '',
                $creditoAplicado > 0.001 ? 'Crédito utilizado: R$ ' . number_format($creditoAplicado, 2, ',', '.') : '',
            ]);
            db()->prepare('INSERT INTO pedido_logs (pedido_id,numero_pedido,usuario_nome,usuario_tipo,acao,status_antes,status_depois,detalhes) VALUES (?,?,?,?,?,?,?,?)')
                ->execute([$ids_criados[0], $logNumPed, $u['nome'] ?? ($cli['razao_social'] ?? ''), 'cliente', $logAcao, $logAntes, 'comercial', implode(' | ', $logDet)]);

            // Bonificação automática de campanha (apenas em vendas novas)
            unset($_SESSION['bonus_aviso']);
            unset($_SESSION['bonus_selecionavel']);
            if ($tipoVenda === 'venda' && $editarId === 0) {
                $itensVenda = array_map(function ($it) {
                    return [
                        'produto_id' => $it['produto_id'],
                        'qtd'        => $it['qtd'],
                        'linha'      => $it['prod']['linha']    ?? '',
                        'grupo'      => $it['prod']['grupo']    ?? '',
                        'subgrupo'   => $it['prod']['subgrupo'] ?? '',
                        'preco'      => (float)$it['prod']['preco'],
                    ];
                }, $items_data);
                try {
                    $bonus = gerarBonificacaoCampanha($u['id'], $canalVendaId, $cli['supervisor'] ?? $cli['vendedor'] ?? '', $data, $itensVenda, $logNumPed);
                    if ($bonus) {
                        $_SESSION['bonus_aviso'] = array_map(fn($b) => $b['quantidade'] . 'x ' . nomeProdutoCliente($b['produto_id'] ?? 0, $b['descricao']), $bonus);
                    }
                    // Bonificação selecionável: cliente escolhe os bônus antes do PDF
                    $selec = detectarBonificacaoSelecionavel($itensVenda, $canalVendaId, (int)$u['id']);
                    // Canal de Exportação: 5% do valor da venda para o cliente escolher
                    // entre todos os produtos ativos (bônus selecionável por valor, em BRL)
                    if (canalEhExportacao($canalVendaId)) {
                        // Bônus de exportação na MOEDA do cliente: base e preços na moeda do pedido
                        $moedaCli = $cli['moeda'] ?? 'BRL';
                        $expBonus = bonusExportacaoSelecionavel($totalPedidoMoeda, $moedaCli);
                        if ($expBonus) {
                            // Dados do cálculo para o pop-up (mesma moeda do pedido)
                            $expBonus['pct']        = BONUS_EXPORTACAO_PCT;
                            $expBonus['base_exib']  = $totalPedidoMoeda;
                            $expBonus['bonus_exib'] = $expBonus['limite']; // 5% já na moeda do cliente
                            $selec[] = $expBonus;
                        }
                    }
                    if ($selec) {
                        $_SESSION['bonus_selecionavel'] = [
                            'campanhas'  => $selec,
                            'cliente_id' => (int)$u['id'],
                            'supervisor' => $cli['supervisor'] ?? $cli['vendedor'] ?? '',
                            'data'       => $data,
                            'ref'        => $logNumPed,
                            'pdf_ids'    => $ids_criados,
                            'retorno'    => BASE_URL . '/cliente/pedido-pdf.php',
                        ];
                        header('Location: ' . BASE_URL . '/cliente/bonificacao-selecionavel.php'); exit;
                    }
                } catch (Exception $e) { /* bônus não deve impedir a confirmação da venda */ }
            }

            $_SESSION['pdf_pedidos_ids'] = $ids_criados;
            header('Location: ' . BASE_URL . '/cliente/pedido-pdf.php'); exit;
        } else {
            flash('warning', t('Adicione ao menos um produto ao carrinho.'));
        }
    } catch (Exception $e) {
        flash('danger', t('Erro:') . ' ' . $e->getMessage());
    }
    header('Location: ' . BASE_URL . '/cliente/meus-pedidos.php'); exit;
}

$cli_data = db()->prepare('SELECT desconto_cliente, desconto_canal, canal_venda_id, idioma, moeda FROM clientes WHERE id = ?');
$cli_data->execute([$u['id']]);
$cli_data     = $cli_data->fetch();
// Canal de Exportação: condição de pagamento fixa "A Vista" (não exibe o modal de pagamento)
$ehExportacao = canalEhExportacao((int)($cli_data['canal_venda_id'] ?? 0));

// Bonificação: por URL (?modo=ma_bonus) ou ao editar um pedido de bonificação
$bonifFlag = (isset($_GET['modo']) && $_GET['modo'] === 'ma_bonus');
if (!$bonifFlag && !empty($_GET['editar'])) {
    $tvStmt = db()->prepare('SELECT tipo_venda FROM pedidos WHERE id = ? AND cliente_id = ?');
    $tvStmt->execute([(int)$_GET['editar'], $u['id']]);
    $bonifFlag = ($tvStmt->fetchColumn() === 'bonificacao');
}
// Bonificação não aplica desconto de canal/cliente
$desconto_pct = $bonifFlag ? 0.0 : (float)($cli_data['desconto_cliente'] ?? 0) + (float)($cli_data['desconto_canal'] ?? 0);

// Crédito aprovado disponível para o cliente
$creditoStmt = db()->prepare("
    SELECT cr.id, cr.descricao, cr.valor,
           COALESCE(cr.valor_utilizado, 0) AS valor_utilizado,
           GREATEST(cr.valor - COALESCE(cr.valor_utilizado, 0), 0) AS saldo
    FROM creditos cr
    LEFT JOIN (
        SELECT l1.credito_id, l1.acao
        FROM creditos_logs l1
        INNER JOIN (SELECT credito_id, MAX(id) AS max_id FROM creditos_logs GROUP BY credito_id) l2
            ON l2.credito_id = l1.credito_id AND l2.max_id = l1.id
    ) lg ON lg.credito_id = cr.id
    WHERE cr.cliente_id = ? AND lg.acao = 'aprovado' AND cr.status = 'ativo'
      AND cr.valor > COALESCE(cr.valor_utilizado, 0)
    ORDER BY cr.data ASC, cr.id ASC
");
$creditoStmt->execute([$u['id']]);
$creditosDisponiveis = $creditoStmt->fetchAll();
$creditoDisponivel   = array_sum(array_column($creditosDisponiveis, 'saldo'));

$colPrecoExib = colPrecoMoeda($cli_data['moeda'] ?? 'BRL', $bonifFlag);
$simboloCli   = simboloMoeda($cli_data['moeda'] ?? 'BRL');
$produtos = db()->query("SELECT p.id, p.codigo_produto, p.codigo_barra, p.descricao_pt, p.multiplo, p.linha, p.grupo, p.subgrupo, p.desc_cliente_pt, p.desc_cliente_en, p.desc_cliente_es,
    COALESCE($colPrecoExib, p.vendas_varejo, 0) as preco,
    COALESCE(t.preco_network, 0) as preco_net, COALESCE(n.ipi, 0) as ipi_ncm
    FROM produtos p
    LEFT JOIN tabela_precos t ON t.produto_id = p.id AND t.status = 'ativo'
    LEFT JOIN ncm n ON n.id = p.ncm_id
    WHERE p.status = \"ativo\" ORDER BY p.linha, p.descricao_pt")->fetchAll();
$idiomaCliente = $cli_data['idioma'] ?? 'pt';

$campanhas = db()->query('SELECT c.*, p.descricao_pt FROM campanhas c LEFT JOIN produtos p ON p.id = c.produto_id WHERE ' . campanhaVigenteSql('c') . ' ORDER BY c.codigo_campanha')
    ->fetchAll();
// Filtra campanhas para mostrar apenas as do canal do cliente (ou sem canal) — ou, nas
// campanhas para clientes específicos, só se este cliente estiver na lista
$cliCanalId = (int)($cli_data['canal_venda_id'] ?? 0);
$campanhas  = array_filter($campanhas, fn($c) => campanhaValeParaCliente($c, $cliCanalId, (int)$u['id']));

// Produtos bonificados por campanha (para exibir nos chips de campanhas de bonificação)
$bonifByCode = [];     // com "Nx" (modo fixo)
$bonifNomesByCode = []; // só nomes (modo selecionável)
$bonifRawByCode = [];   // [{qtd, nome}] (modo fixo) — para multiplicar pelo mult no aviso
foreach (db()->query('SELECT cb.codigo_campanha, cb.quantidade, cb.produto_id, p.descricao_pt, p.codigo_produto
    FROM campanha_bonificacao cb JOIN produtos p ON p.id = cb.produto_id ORDER BY cb.id')->fetchAll() as $b) {
    $nome = nomeProdutoCliente($b['produto_id'], $b['descricao_pt'] ?: $b['codigo_produto']);
    $bonifByCode[$b['codigo_campanha']][]      = (int)$b['quantidade'] . 'x ' . $nome;
    $bonifNomesByCode[$b['codigo_campanha']][] = $nome;
    $bonifRawByCode[$b['codigo_campanha']][]   = ['qtd' => (int)$b['quantidade'], 'nome' => $nome];
}

// Condições combinadas (E) por código de campanha — cada uma é um filtro composto
$condByCode = [];
try { $condRows = db()->query('SELECT codigo_campanha, criterio_tipo, criterio_valor, quantidade, criterio_modo, valor_min, cond_linha, cond_grupo, cond_subgrupo, cond_produto_id FROM campanha_condicoes ORDER BY id')->fetchAll(); }
catch (PDOException $e) {
    try { $condRows = db()->query('SELECT codigo_campanha, criterio_tipo, criterio_valor, quantidade, criterio_modo, valor_min FROM campanha_condicoes ORDER BY id')->fetchAll(); }
    catch (PDOException $e2) { $condRows = db()->query('SELECT codigo_campanha, criterio_tipo, criterio_valor, quantidade FROM campanha_condicoes ORDER BY id')->fetchAll(); }
}
foreach ($condRows as $cc) {
    $f = condFiltro($cc);
    $condByCode[$cc['codigo_campanha']][] = [
        'linha'     => $f['linha'] ?? '',
        'grupo'     => $f['grupo'] ?? '',
        'subgrupo'  => $f['subgrupo'] ?? '',
        'produto'   => $f['produto'] ?? 0,
        'modo'      => ($cc['criterio_modo'] ?? 'quantidade') === 'valor' ? 'valor' : 'quantidade',
        'quantidade'=> (int)$cc['quantidade'],
        'valor_min' => (float)($cc['valor_min'] ?? 0),
    ];
}

// Alvos explícitos do desconto por código de campanha
$alvoByCode = [];
try {
    $alvoRows = db()->query('SELECT codigo_campanha, alvo_tipo, alvo_valor, alvo_linha, alvo_grupo, alvo_subgrupo, alvo_produto_id, desconto
        FROM campanha_desconto_alvo ORDER BY id')->fetchAll();
} catch (PDOException $e) {
    try { $alvoRows = db()->query('SELECT codigo_campanha, alvo_tipo, alvo_valor FROM campanha_desconto_alvo ORDER BY id')->fetchAll(); }
    catch (PDOException $e2) { $alvoRows = []; }
}
foreach ($alvoRows as $al) $alvoByCode[$al['codigo_campanha']][] = alvoFiltro($al);

// Nome legível de produtos referenciados em condições/alvos
$prodNomeById = [];
foreach (db()->query('SELECT id, codigo_produto, descricao_pt FROM produtos')->fetchAll() as $p) {
    $prodNomeById[(int)$p['id']] = nomeProdutoCliente($p['id'], $p['descricao_pt'] ?: $p['codigo_produto']);
}

// Agrupa campanhas por código (uma campanha pode ter vários alvos: produtos/linha/grupo/subgrupo)
$campGroup = [];
foreach ($campanhas as $c) {
    $code = $c['codigo_campanha'];
    if (!isset($campGroup[$code])) {
        $campGroup[$code] = [
            'codigo_campanha'    => $code,
            'tipo'               => $c['tipo'] ?? 'desconto',
            'desconto'           => $c['desconto'],
            'quantidade'         => $c['quantidade'],
            'valor_alvo'         => $c['valor_alvo'] ?? null,
            'bonif_modo'         => $c['bonif_modo'] ?? 'fixo',
            'bonif_limite_tipo'  => $c['bonif_limite_tipo'] ?? 'quantidade',
            'bonif_limite_valor' => $c['bonif_limite_valor'] ?? null,
            'cond_operador'      => campanhaOperador([$c]),
            'observacao'         => trim((string)($c['observacao'] ?? '')),
            'total'              => campanhaTotalCond([$c]),
            'faixas'             => (($c['tipo'] ?? 'desconto') === 'desconto' && ($c['desconto_modo'] ?? 'fixo') === 'faixas')
                                    ? (campanhasFaixas()[$code] ?? []) : null,
            'row'                => $c,
            'alvos'              => [],
        ];
    }
    $alvo = ($c['descricao_pt'] ? nomeProdutoCliente($c['produto_id'], $c['descricao_pt']) : null)
        ?? ($c['linha']    ? t('Linha')    . ' ' . trim($c['linha'])    : null)
        ?? ($c['grupo']    ? t('Grupo')    . ' ' . trim($c['grupo'])    : null)
        ?? ($c['subgrupo'] ? t('Subgrupo') . ' ' . trim($c['subgrupo']) : t('Todos os produtos'));
    if (!in_array($alvo, $campGroup[$code]['alvos'], true)) $campGroup[$code]['alvos'][] = $alvo;
}

// Texto do gatilho: condição composta (linha + grupo + ...) com qtd OU valor mínimo
$critTexto = function($cd) use ($prodNomeById) {
    $parts = [];
    if (!empty($cd['linha']))    $parts[] = t('Linha')    . ' ' . $cd['linha'];
    if (!empty($cd['grupo']))    $parts[] = t('Grupo')    . ' ' . $cd['grupo'];
    if (!empty($cd['subgrupo'])) $parts[] = t('Subgrupo') . ' ' . $cd['subgrupo'];
    if (!empty($cd['produto']))  $parts[] = t('Produto')  . ' ' . ($prodNomeById[(int)$cd['produto']] ?? ('#' . $cd['produto']));
    $ehVal = ($cd['modo'] ?? 'quantidade') === 'valor';
    if (($ehVal ? (float)($cd['valor_min'] ?? 0) : (int)$cd['quantidade']) <= 0) return implode(' · ', $parts);
    $alvo = $ehVal
        ? '≥ ' . moedaBR((float)($cd['valor_min'] ?? 0))
        : '≥ ' . (int)$cd['quantidade'] . ' ' . t('un.');
    return implode(' · ', $parts) . ' ' . $alvo;
};
// Texto do mínimo total das condições
$totalTexto = fn($tot) => $tot ? t('Total') . ' ≥ ' . ($tot['modo'] === 'valor' ? moedaBR($tot['min']) : (int)$tot['min'] . ' ' . t('un.')) : '';
// Rótulo curto de uma condição (o filtro mais específico), usado em "faltam 40 un. de ..."
$condRotulo = function($cd) use ($prodNomeById) {
    if (!empty($cd['produto']))  return $prodNomeById[(int)$cd['produto']] ?? ('#' . $cd['produto']);
    foreach (['subgrupo', 'grupo', 'linha'] as $k) if (!empty($cd[$k])) return ltrim($cd[$k], '- ');
    return '';
};
foreach ($campGroup as $code => &$g) {
    $conds = $condByCode[$code] ?? [];
    // Condições no formato do JS + níveis das faixas escalonadas (null = sem faixas)
    $g['condsJs'] = array_values(array_map(fn($c) => [
        'linha'    => $c['linha'], 'grupo' => $c['grupo'], 'subgrupo' => $c['subgrupo'], 'produto' => (int)($c['produto'] ?: 0),
        'modo'     => $c['modo'] ?? 'quantidade',
        'qtd'      => (int)$c['quantidade'],
        'valorMin' => (float)($c['valor_min'] ?? 0),
        'rotulo'   => $condRotulo($c),
    ], $conds));
    $g['niveis'] = $conds ? campanhaNiveisJs((string)$code, $g['row'], $g['condsJs'], $g['total']) : null;
    if ($g['observacao'] !== '') {
        $g['gatilho'] = $g['observacao'];   // observação da campanha substitui o texto da condição
    } elseif ($conds) {
        $g['gatilho'] = implode(' ' . t($g['cond_operador']) . ' ', array_map($critTexto, $conds))
                      . ($g['total'] ? ' · ' . $totalTexto($g['total']) : '');
    } elseif ((float)$g['valor_alvo'] > 0 && $g['alvos'] === [t('Todos os produtos')]) {
        $g['gatilho'] = t('Valor ≥') . ' ' . moedaBR((float)$g['valor_alvo']);
    } else {
        $g['gatilho'] = implode(', ', $g['alvos']) . ' · ' . t('a partir de') . ' ' . (int)$g['quantidade'] . ' ' . t('un.');
    }
}
unset($g);

// Dados do benefício de cada campanha (para o pop-up de "campanha atingida").
// limite/quantidades são por mult=1; o JS multiplica pelo mult atingido.
$campInfoJs = [];
foreach ($campGroup as $code => $c) {
    $ehBonif = ($c['tipo'] === 'bonificacao');
    $ehSelec = $ehBonif && (($c['bonif_modo'] ?? 'fixo') === 'selecionavel');
    $campInfoJs[$code] = [
        'tipo'       => $ehBonif ? 'bonificacao' : 'desconto',
        'modo'       => $ehBonif ? ($ehSelec ? 'selecionavel' : 'fixo') : '',
        'gatilho'    => $c['gatilho'] ?? '',
        'pct'        => pctCli((float)$c['desconto']),
        'faixas'     => $c['faixas'] !== null,
        'limiteTipo' => ($c['bonif_limite_tipo'] ?? 'quantidade') === 'valor' ? 'valor' : 'quantidade',
        'limiteBase' => (float)($c['bonif_limite_valor'] ?? 0),
        'nomes'      => array_values($bonifNomesByCode[$code] ?? []),
        'brindes'    => array_values($bonifRawByCode[$code] ?? []),
    ];
}

$MA_MERGE = ['MAT APOIO ITALLIAN - BRINDE', 'MAT APOIO ITALLIAN - VENDIDO'];
$porLinha = [];
foreach ($produtos as $p) {
    $linha = trim($p['linha'] ?? '');
    $linha = $linha !== '' ? $linha : 'Outros';
    if (in_array($linha, $MA_MERGE, true)) $linha = 'MATERIAL DE APOIO';
    $porLinha[$linha][] = $p;
}
ksort($porLinha);

$editarId      = (int)($_GET['editar'] ?? 0);
$editarPedido  = null;
$editarPedidos = [];
if ($editarId) {
    $stmt = db()->prepare('SELECT * FROM pedidos WHERE id = ? AND cliente_id = ? AND status = "comercial"');
    $stmt->execute([$editarId, $u['id']]);
    $editarPedido = $stmt->fetch();
    if (!$editarPedido) {
        flash('warning', t('Pedido não disponível para edição.'));
        header('Location: ' . BASE_URL . '/cliente/meus-pedidos.php'); exit;
    }
    if ($editarPedido['lote_id']) {
        $stmtLote = db()->prepare('SELECT * FROM pedidos WHERE lote_id = ? AND cliente_id = ?');
        $stmtLote->execute([$editarPedido['lote_id'], $u['id']]);
        $editarPedidos = $stmtLote->fetchAll();
    } else {
        $editarPedidos = [$editarPedido];
    }
}

// modoMA: pela URL (?modo=ma_bonus) ou editando um pedido de bonificação
$modoMA          = (isset($_GET['modo']) && $_GET['modo'] === 'ma_bonus')
                || ($editarId && !empty($editarPedidos) && ($editarPedidos[0]['tipo_venda'] ?? '') === 'bonificacao');
$maSaldo         = 0.0;
$maLogId         = 0;
$maOriginalTotal = 0.0;
if ($modoMA) {
    $porLinha = array_filter($porLinha, fn($k) => $k === 'MATERIAL DE APOIO', ARRAY_FILTER_USE_KEY);
    $_mn2 = (int)date('n'); $_ay2 = (int)date('Y');
    // Aprovação gravada no mês atual; faturamento base = mês anterior
    $_mp2 = $_mn2===1?12:$_mn2-1; $_ap2 = $_mn2===1?$_ay2-1:$_ay2;
    $_di2 = sprintf('%04d-%02d-01',$_ap2,$_mp2);
    $_df2 = date('Y-m-t',mktime(0,0,0,$_mp2,1,$_ap2));
    $maStmt = db()->prepare("
        SELECT l.id AS log_id, COALESCE(l.valor_utilizado,0) AS valor_utilizado, l.valor_ma,
               c.material_apoio,
               COALESCE((SELECT SUM(valor_total * (CASE WHEN moeda <> 'BRL' AND cotacao > 0 THEN cotacao ELSE 1 END)) FROM pedidos
                         WHERE cliente_id=c.id AND status='faturado'
                         AND DATE(COALESCE(data_faturamento, data_pedido)) BETWEEN ? AND ?),0) AS fat
        FROM clientes c
        LEFT JOIN bonus_ma_logs l ON l.id=(
            SELECT MAX(id) FROM bonus_ma_logs
            WHERE cliente_id=c.id AND mes=? AND ano=? AND acao='aprovado'
        )
        WHERE c.id=?
    ");
    $maStmt->execute([$_di2,$_df2,$_mn2,$_ay2,$u['id']]);
    $maRow = $maStmt->fetch();
    if ($maRow && $maRow['log_id'] && (int)$maRow['material_apoio']>0) {
        $valorTotalMA    = $maRow['valor_ma'] !== null ? (float)$maRow['valor_ma'] : (float)$maRow['fat'] * (int)$maRow['material_apoio'] / 100;
        // Na edição, devolve o valor original ao saldo para que o cliente possa reeditar livremente
        $maOriginalTotal = $editarId && !empty($editarPedidos)
            ? (float)array_sum(array_column($editarPedidos, 'valor_total')) : 0.0;
        $maSaldo = max(0.0, $valorTotalMA - (float)$maRow['valor_utilizado'] + $maOriginalTotal);
        $maLogId = (int)$maRow['log_id'];
    }
}
$linhas = array_keys($porLinha);

$pageTitle = $editarId ? t('Editar Pedido') : t('Novo Pedido');
require_once LAYOUT_PATH . '/header.php';
?>

<form id="formPedido" method="POST">
<?php if ($editarId): ?><input type="hidden" name="editar_id" value="<?= $editarId ?>"><?php endif; ?>
<?php if ($modoMA): ?>
<input type="hidden" name="modo" value="ma_bonus">
<input type="hidden" name="ma_log_id" value="<?= $maLogId ?>">
<input type="hidden" name="ma_original_total" value="<?= number_format($maOriginalTotal, 2, '.', '') ?>">
<?php endif; ?>

<!-- ══ ETAPA 1 ══════════════════════════════════════════════ -->
<div id="step1">

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <div>
        <h4 class="fw-bold mb-0">
            <i class="bi bi-<?= $editarId ? 'pencil-square' : 'plus-circle' ?> me-2 text-primary"></i>
            <?= $editarId ? t('Editar Pedido') . ' — ' . e($editarPedido['numero_pedido']) : t('Novo Pedido') ?>
        </h4>
        <small class="text-muted"><?= et('Informe as quantidades e clique em Carrinho para avançar') ?></small>
    </div>
    <div class="d-flex align-items-center gap-2">
        <span id="headerTotal" class="fw-bold text-primary" style="display:none;font-size:1.05rem"></span>
        <button type="button" class="btn btn-primary position-relative px-4"
                data-bs-toggle="offcanvas" data-bs-target="#offCarrinho">
            <i class="bi bi-cart3 me-2"></i><?= et('Carrinho') ?>
            <span class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger"
                  id="cartBadge" style="display:none">0</span>
        </button>
    </div>
</div>

<div class="pedido-sticky-top">
<style>
/* Observação/condição da campanha com apelo de venda (chips e pop-up de campanha atingida) */
.camp-obs {
    position: relative; overflow: hidden;
    display: flex; align-items: flex-start; gap: .4rem;
    font-size: .84rem; font-weight: 700; line-height: 1.3; letter-spacing: .01em;
    color: #fff; text-shadow: 0 1px 1px rgba(0,0,0,.25);
    background: linear-gradient(135deg, #ff7a00 0%, #ff3d3d 100%);
    border-radius: .5rem; padding: .4rem .65rem;
    box-shadow: 0 2px 8px rgba(255, 70, 30, .35);
}
.camp-obs .bi { font-size: 1rem; line-height: 1.2; color: #ffe066; animation: campObsPulse 1.6s ease-in-out infinite; }
/* Quadro de campanhas: grade de cartões, condições excedentes recolhidas, quadro recolhível */
.campanhas-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(320px, 1fr)); gap: .5rem; }
.camp-chip { background: #f8fffe; min-width: 0; }
.camp-chip .min-w-0 { min-width: 0; }
.camp-chip .camp-obs { font-size: .78rem; padding: .3rem .55rem; }
.camp-progress .camp-bar-extra { display: none; }
.camp-progress.aberto .camp-bar-extra { display: block; }
.camp-ver-mais { font-size: .7rem; margin-top: -.15rem; }
.camp-ver-mais .vm-menos, .camp-progress.aberto .camp-ver-mais .vm-mais { display: none; }
.camp-progress.aberto .camp-ver-mais .vm-menos { display: inline; }
#campBox .cb-exp, #campBox.recolhido .cb-rec { display: none; }
#campBox.recolhido .cb-exp { display: inline; }
#campBox.recolhido .campanhas-grid { display: none; }
/* Faixas escalonadas: marcas das faixas em cada barra de condição + frase do que falta */
.camp-bar-fx { margin-bottom: .35rem !important; }
.camp-bar-fx .progress { position: relative; overflow: visible; height: 7px !important; background: #e3e9e5; }
.camp-bar-fx .fx-marcas { position: relative; height: 1.05rem; }
.camp-bar-fx .fx-tick  { position: absolute; top: -9px; width: 2px; height: 9px; margin-left: -1px; background: #adb5bd; }
.camp-bar-fx .fx-marca { position: absolute; top: 1px; font-size: .62rem; line-height: 1; color: #8a949b; white-space: nowrap; }
.camp-bar-fx .fx-marca b { font-size: .7rem; color: #6c757d; }
.camp-bar-fx .fx-tick.ok { background: #198754; }
.camp-bar-fx .fx-marca.ok, .camp-bar-fx .fx-marca.ok b { color: #198754; }
.camp-bar-fx .fx-tick.prox { background: #d63384; }
.camp-bar-fx .fx-marca.prox, .camp-bar-fx .fx-marca.prox b { color: #d63384; }
.camp-regua { margin-top: .35rem; padding: .35rem .55rem; border-radius: .5rem; background: #f3fbf6; border: 1px solid #cdebd8; }
.camp-regua .rg-msg { font-size: .74rem; color: #146c43; }
.camp-regua .rg-msg strong { color: #d63384; }
/* brilho que atravessa a faixa, chamando o olhar sem atrapalhar a leitura */
.camp-obs::after {
    content: ''; position: absolute; top: 0; left: -60%; width: 40%; height: 100%;
    background: linear-gradient(100deg, transparent, rgba(255,255,255,.45), transparent);
    transform: skewX(-20deg); animation: campObsBrilho 3.2s ease-in-out infinite;
}
@keyframes campObsBrilho { 0%, 60% { left: -60%; } 100% { left: 130%; } }
@keyframes campObsPulse  { 0%, 100% { transform: scale(1); } 50% { transform: scale(1.18); } }
@media (prefers-reduced-motion: reduce) {
    .camp-obs::after, .camp-obs .bi { animation: none; }
}
</style>
<?php if ($campanhas && !$modoMA): ?>
<div class="mb-3 px-3 py-2 rounded-3 border bg-white shadow-sm campanhas-box" id="campBox">
    <div class="d-flex align-items-center gap-2 camp-box-topo">
        <i class="bi bi-megaphone-fill text-primary"></i>
        <span class="fw-semibold text-primary small text-uppercase"><?= et('Campanhas Ativas') ?></span>
        <span class="badge rounded-pill text-bg-light border"><?= count($campGroup) ?></span>
        <span class="badge rounded-pill bg-success d-none" id="campAtingidasQtd"></span>
        <button type="button" class="btn btn-sm btn-link ms-auto p-0 text-decoration-none small" id="campBoxToggle" onclick="campBoxAlternar()">
            <span class="cb-rec"><?= et('Recolher') ?> <i class="bi bi-chevron-up"></i></span>
            <span class="cb-exp"><?= et('Mostrar') ?> <i class="bi bi-chevron-down"></i></span>
        </button>
    </div>
    <div class="campanhas-grid mt-2">
        <?php
        $renderBarras = function($c) use ($condByCode, $prodNomeById) {
            $conds = $condByCode[$c['codigo_campanha']] ?? [];
            $valorAlvo = (float)($c['valor_alvo'] ?? 0);
            if (!$conds && $valorAlvo <= 0) return '';
            // condição sem mínimo próprio é só filtro (entra no total) — sem barra
            $conds = array_filter($conds, fn($cd) => (($cd['modo'] ?? 'quantidade') === 'valor' ? (float)($cd['valor_min'] ?? 0) : (int)$cd['quantidade']) > 0);
            $h = '<div class="camp-progress mt-1" data-codigo="' . e($c['codigo_campanha']) . '" data-op="' . e($c['cond_operador'] ?? 'E') . '" style="min-width:230px">';
            $maxVis = 3;   // condições visíveis; as demais ficam em "ver mais"
            $pos = 0;
            foreach ($conds as $ci => $cd) {
                $parts = []; $curto = [];
                if (!empty($cd['linha']))    { $parts[] = t('Linha')    . ' ' . $cd['linha'];    $curto[] = $cd['linha']; }
                if (!empty($cd['grupo']))    { $parts[] = t('Grupo')    . ' ' . $cd['grupo'];    $curto[] = $cd['grupo']; }
                if (!empty($cd['subgrupo'])) { $parts[] = t('Subgrupo') . ' ' . $cd['subgrupo']; $curto[] = $cd['subgrupo']; }
                if (!empty($cd['produto']))  { $n = $prodNomeById[(int)$cd['produto']] ?? ('#' . $cd['produto']); $parts[] = t('Produto') . ' ' . $n; $curto[] = $n; }
                $lbl   = implode(' · ', array_map(fn($x) => ltrim($x, '- '), $curto));
                $tip   = implode(' · ', $parts);
                $extra = $pos++ >= $maxVis;
                $ehVal = ($cd['modo'] ?? 'quantidade') === 'valor';
                $meta  = $ehVal ? (float)($cd['valor_min'] ?? 0) : (int)$cd['quantidade'];
                $txt   = $ehVal ? (moedaBR(0) . '/' . moedaBR($meta)) : ('0/' . (int)$meta);
                $h .= '<div class="camp-bar mb-1' . ($c['niveis'] ? ' camp-bar-fx' : '') . ($extra ? ' camp-bar-extra' : '') . '" title="' . e($tip) . '" data-idx="' . $ci . '" data-linha="' . e($cd['linha']) . '" data-grupo="' . e($cd['grupo']) . '" data-subgrupo="' . e($cd['subgrupo']) . '" data-produto="' . (int)($cd['produto'] ?: 0) . '" data-meta="' . $meta . '" data-modo="' . ($ehVal ? 'valor' : 'qtd') . '">'
                    . '<div class="d-flex justify-content-between gap-2" style="font-size:.68rem"><span class="text-truncate">' . e($lbl) . '</span><span class="bar-txt text-nowrap">' . $txt . '</span></div>'
                    . '<div class="progress" style="height:5px"><div class="progress-bar ' . ($ehVal ? 'bg-info' : 'bg-warning') . '" style="width:0%"></div></div>'
                    . ($c['niveis'] ? '<div class="fx-marcas"></div>' : '')
                    . '</div>';
            }
            if ($pos > $maxVis) {
                $h .= '<button type="button" class="btn btn-link btn-sm p-0 camp-ver-mais" onclick="this.closest(\'.camp-progress\').classList.toggle(\'aberto\')">'
                    . '<span class="vm-mais">+ ' . et('ver mais') . ' ' . ($pos - $maxVis) . '</span><span class="vm-menos">' . et('ver menos') . '</span></button>';
            }
            if ($tot = $c['total']) {
                $ehVal = $tot['modo'] === 'valor';
                $h .= '<div class="camp-bar mb-1' . ($c['niveis'] ? ' camp-bar-fx' : '') . '" data-tipo="total" data-meta="' . $tot['min'] . '" data-modo="' . ($ehVal ? 'valor' : 'qtd') . '">'
                    . '<div class="d-flex justify-content-between fw-semibold" style="font-size:.68rem"><span>Σ ' . et('Total das condições') . '</span><span class="bar-txt">' . ($ehVal ? moedaBR(0) . '/' . moedaBR($tot['min']) : '0/' . (int)$tot['min']) . '</span></div>'
                    . '<div class="progress" style="height:5px"><div class="progress-bar ' . ($ehVal ? 'bg-info' : 'bg-warning') . '" style="width:0%"></div></div>'
                    . ($c['niveis'] ? '<div class="fx-marcas"></div>' : '')
                    . '</div>';
            }
            // Mesmas quantidades: aviso quando as condições somam quantidades diferentes
            if ((int)($c['row']['cond_mesma_qtd'] ?? 0) === 1) {
                $h .= '<div class="camp-mesma-aviso text-danger fw-semibold d-none" style="font-size:.68rem"><i class="bi bi-exclamation-triangle me-1"></i>' . et('As quantidades das condições precisam ser iguais') . '</div>';
            }
            // Faixas: o que falta para a próxima (as marcas das faixas ficam em cada barra acima)
            if ($c['niveis']) $h .= '<div class="camp-regua"><div class="rg-msg"></div></div>';
            if ($valorAlvo > 0) {
                $h .= '<div class="camp-bar mb-1" data-tipo="valor" data-meta="' . $valorAlvo . '" data-modo="valor">'
                    . '<div class="d-flex justify-content-between" style="font-size:.68rem"><span>' . ($conds ? t('ou Valor') : t('Valor')) . '</span><span class="bar-txt">' . moedaBR(0) . '/' . moedaBR($valorAlvo) . '</span></div>'
                    . '<div class="progress" style="height:5px"><div class="progress-bar bg-info" style="width:0%"></div></div>'
                    . '</div>';
            }
            return $h . '</div>';
        };
        foreach ($campGroup as $c):
            $ehBonif = $c['tipo'] === 'bonificacao';
            $ehSelec = $ehBonif && ($c['bonif_modo'] ?? 'fixo') === 'selecionavel';
            $pct = pctCli((float)$c['desconto']);
            $limiteTxt = ($c['bonif_limite_tipo'] ?? '') === 'valor'
                ? moedaBR((float)$c['bonif_limite_valor'])
                : ((int)$c['bonif_limite_valor'] . ' ' . t('un.'));
        ?>
        <div class="camp-chip d-flex align-items-start gap-2 border rounded-3 px-2 py-2">
            <?php if ($ehBonif): ?>
            <span class="badge bg-warning text-dark fs-6 fw-bold px-2"><i class="bi bi-gift"></i></span>
            <div class="flex-grow-1 min-w-0" style="line-height:1.3">
                <div class="fw-semibold" style="font-size:.82rem"><?= e($c['codigo_campanha']) ?> <span class="camp-mult badge bg-success ms-1" style="display:none"><i class="bi bi-check-lg me-1"></i><?= et('atingida') ?></span></div>
                <?php if ($c['gatilho'] !== ''): ?>
                <div class="camp-obs my-1"><i class="bi bi-fire"></i><span><?= e($c['gatilho']) ?></span></div>
                <?php endif; ?>
                <div class="fw-semibold" style="font-size:.74rem;color:#c8880a">
                    <?php if ($ehSelec): ?>
                    <i class="bi bi-hand-index me-1"></i><?= et('Você escolhe (até %s):', e($limiteTxt)) ?> <?= e(implode(', ', $bonifNomesByCode[$c['codigo_campanha']] ?? ['—'])) ?>
                    <?php else: ?>
                    <i class="bi bi-gift-fill me-1"></i><?= et('Brinde:') ?> <?= e(implode(', ', $bonifByCode[$c['codigo_campanha']] ?? ['—'])) ?>
                    <?php endif; ?>
                </div>
                <?= $renderBarras($c) ?>
            </div>
            <?php else: ?>
            <div class="flex-grow-1 min-w-0" style="line-height:1.3">
                <div class="fw-semibold" style="font-size:.82rem"><?= e($c['codigo_campanha']) ?> <span class="camp-mult badge bg-success ms-1" style="display:none"><i class="bi bi-check-lg me-1"></i><?= et('atingida') ?></span></div>
                <?php if ($c['gatilho'] !== ''): ?>
                <div class="camp-obs my-1"><i class="bi bi-fire"></i><span><?= e($c['gatilho']) ?></span></div>
                <?php endif; ?>
                <?= $renderBarras($c) ?>
            </div>
            <?php endif; ?>
        </div>
        <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>

<?php if ($modoMA): ?>
<div class="alert alert-success border-success mb-3 d-flex align-items-center justify-content-between gap-3">
    <div class="d-flex align-items-center gap-3">
        <i class="bi bi-gift-fill fs-4 text-success"></i>
        <div>
            <strong><?= et('Pedido de Bônus de Material de Apoio') ?></strong><br>
            <span class="small"><?= et('Apenas linhas de Material de Apoio disponíveis. Tipo de venda:') ?> <strong><?= et('Bonificação') ?></strong>.</span>
        </div>
    </div>
    <div class="text-end flex-shrink-0">
        <div class="text-muted small fw-semibold"><?= et('Saldo disponível') ?></div>
        <div class="fw-bold fs-5 text-success" id="maSaldoDisplay"><?= moedaBR($maSaldo) ?></div>
    </div>
</div>
<?php endif; ?>

<div class="d-flex align-items-center gap-3 mb-0">
    <h6 class="mb-0 text-muted fw-semibold text-uppercase small"><i class="bi bi-grid me-1"></i><?= et('Linhas') ?></h6>
    <input type="text" id="filtroProduto" class="form-control form-control-sm ms-auto"
           style="max-width:220px" placeholder="<?= et('Filtrar produto...') ?>">
</div>

<ul class="nav nav-tabs mt-2 mb-0 flex-nowrap"
    style="overflow-x:auto;overflow-y:hidden;scrollbar-width:none;white-space:nowrap">
    <?php foreach ($linhas as $i => $linha):
        $tid = 'tab-' . preg_replace('/\W+/', '_', strtolower($linha));
    ?>
    <li class="nav-item flex-shrink-0">
        <button class="nav-link <?= $i === 0 ? 'active' : '' ?> text-nowrap"
                type="button" data-bs-toggle="tab" data-bs-target="#pane-<?= $tid ?>">
            <?= e($linha) ?>
            <span class="badge bg-primary ms-1 tab-badge" id="badge-<?= $tid ?>" style="display:none">0</span>
        </button>
    </li>
    <?php endforeach; ?>
</ul>
</div><!-- /pedido-sticky-top -->

<div class="tab-content border border-top-0 rounded-bottom mb-4">
    <?php foreach ($linhas as $i => $linha):
        $tid = 'tab-' . preg_replace('/\W+/', '_', strtolower($linha));
    ?>
    <div class="tab-pane fade <?= $i === 0 ? 'show active' : '' ?>" id="pane-<?= $tid ?>">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th><?= et('Código') ?></th>
                        <th><?= et('Cod. Barras') ?></th>
                        <th><?= et('Produto') ?></th>
                        <th class="text-end"><?= et('Preço Unit.') ?></th>
                        <th class="text-center"><?= et('Múlt.') ?></th>
                        <th class="text-center" style="width:100px"><?= et('Quantidade') ?></th>
                        <th class="text-center" style="width:140px"><?= et('Quantidade Total') ?></th>
                        <th class="text-end"><?= et('Total') ?> <?= e($simboloCli) ?></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($porLinha[$linha] as $p):
                    $pid      = (int)$p['id'];
                    $multiplo = (float)($p['multiplo'] ?? 0);
                    $multiplo = $multiplo > 0 ? $multiplo : 1;
                    $preco    = (float)$p['preco'];
                    $precoExib = $desconto_pct > 0 ? $preco * (1 - $desconto_pct/100) : $preco;
                    $dc = trim($p['desc_cliente_' . $idiomaCliente] ?? ''); // nome no idioma do cliente (spec pedidos/i18n-spec.md#produto)
                ?>
                <tr class="produto-row"
                    data-pid="<?= $pid ?>"
                    data-preco="<?= e($precoExib) ?>"
                    data-net="<?= e((float)($p['preco_net'] ?? 0)) ?>"
                    data-ipi="<?= e((float)($p['ipi_ncm'] ?? 0)) ?>"
                    data-nome="<?= e($dc ?: $p['descricao_pt']) ?>"
                    data-nome-pt="<?= e($p['descricao_pt']) ?>"
                    data-codigo="<?= e($p['codigo_produto']) ?>"
                    data-barra="<?= e($p['codigo_barra'] ?? '') ?>"
                    data-linha="<?= e($p['linha'] ?? '') ?>"
                    data-grupo="<?= e($p['grupo'] ?? '') ?>"
                    data-subgrupo="<?= e($p['subgrupo'] ?? '') ?>"
                    data-multiplo="<?= $multiplo ?>"
                    data-tab="<?= $tid ?>">
                    <td class="text-muted small"><?= e($p['codigo_produto']) ?></td>
                    <td class="text-muted small"><?= e($p['codigo_barra'] ?: '—') ?></td>
                    <td class="fw-semibold"><?= e($dc ?: $p['descricao_pt']) ?></td>
                    <td class="text-end text-muted small preco-unit-col" data-preco-fmt="<?= $precoExib > 0 ? e($simboloCli . ' ' . numCli($precoExib, 2)) : '—' ?>">
                        <?= $precoExib > 0 ? e($simboloCli) . ' ' . numCli($precoExib, 2) : '—' ?>
                    </td>
                    <td class="text-center">
                        <?php if ($multiplo > 1): ?>
                        <span class="badge bg-light text-dark border"><?= numCli($multiplo, 0) ?></span>
                        <?php else: ?>
                        <span class="text-muted small">—</span>
                        <?php endif; ?>
                    </td>
                    <td class="text-center">
                        <input type="hidden" name="itens[<?= $pid ?>][produto_id]" value="<?= $pid ?>">
                        <input type="hidden" name="itens[<?= $pid ?>][quantidade]" class="qtd-hidden" value="0">
                        <input type="number" class="form-control form-control-sm text-center qtd-visual mx-auto"
                               style="width:80px" min="0" value="0" oninput="atualizarQtd(this)">
                    </td>
                    <td class="text-center fw-semibold qtd-total-col">—</td>
                    <td class="text-end fw-semibold text-primary row-total">—</td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php endforeach; ?>
</div>

</div><!-- /step1 -->

<!-- ══ ETAPA 2 ══════════════════════════════════════════════ -->
<div id="step2" style="display:none">

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <div>
        <h4 class="fw-bold mb-0"><i class="bi bi-clipboard-check me-2 text-primary"></i><?= et('Resumo do Pedido') ?></h4>
        <small class="text-muted"><?= et('Confira os itens e finalize') ?></small>
    </div>
    <button type="button" class="btn btn-outline-secondary" onclick="voltarStep1()">
        <i class="bi bi-arrow-left me-1"></i><?= et('Voltar aos produtos') ?>
    </button>
</div>

<div id="resumoConteudo" class="mb-4"></div>

<div class="card border-0 shadow-sm mb-4">
    <div class="card-body p-4">
        <label class="form-label fw-semibold"><?= et('Observação (opcional)') ?></label>
        <textarea class="form-control" name="observacoes" rows="2"
                  placeholder="<?= et('Instruções especiais, prazo, etc.') ?>"></textarea>
    </div>
</div>

<input type="hidden" name="forma_pagamento" id="formaPagamento" value="<?= $ehExportacao ? 'A Vista' : '' ?>">
<input type="hidden" name="credito_aplicado" id="creditoAplicadoInput" value="0">

<div class="d-flex justify-content-end">
<?php if ($modoMA || $ehExportacao): ?>
    <button type="button" class="btn btn-success btn-lg px-5" id="btnFinalizarDireto">
        <i class="bi bi-check-lg me-2"></i><?= et('Finalizar Pedido') ?>
    </button>
<?php else: ?>
    <button type="button" class="btn btn-primary btn-lg px-5" id="btnAvancarPagamento">
        <i class="bi bi-arrow-right me-2"></i><?= et('Avançar para Pagamento') ?>
    </button>
<?php endif; ?>
</div>

</div><!-- /step2 -->

<!-- ══ MODAL: forma de pagamento ══════════════════════════ -->
<div class="modal fade" id="modalPagamento" tabindex="-1" data-bs-backdrop="static" data-bs-keyboard="false">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow">
            <div class="modal-header border-0 pb-0">
                <h5 class="modal-title fw-bold">
                    <i class="bi bi-credit-card-2-front me-2 text-primary"></i><?= et('Forma de Pagamento') ?>
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" id="btnFecharModalPagto"></button>
            </div>
            <div class="modal-body pt-2">
                <p class="text-muted small mb-3"><?= et('Selecione como deseja pagar este pedido:') ?></p>
                <div class="d-grid gap-2" id="opcoesPagamento">

                    <label class="pagto-card d-flex align-items-center gap-3 p-3 border rounded-3"
                           style="cursor:pointer;transition:all .15s">
                        <input type="radio" class="form-check-input flex-shrink-0 mt-0"
                               name="pagamento_sel" value="Pix">
                        <span class="fs-4 text-success"><i class="bi bi-qr-code-scan"></i></span>
                        <div class="flex-grow-1">
                            <div class="fw-semibold d-flex align-items-center gap-2">
                                Pix
                                <span class="badge bg-success"><?= et('5% de desconto') ?></span>
                            </div>
                            <div class="text-muted small"><?= et('Pagamento à vista instantâneo — ganhe') ?> <strong><?= et('5% de desconto') ?></strong></div>
                        </div>
                    </label>

                    <label class="pagto-card d-flex align-items-center gap-3 p-3 border rounded-3"
                           style="cursor:pointer;transition:all .15s">
                        <input type="radio" class="form-check-input flex-shrink-0 mt-0"
                               name="pagamento_sel" value="Boleto 30 Dias">
                        <span class="fs-4 text-primary"><i class="bi bi-calendar-check"></i></span>
                        <div>
                            <div class="fw-semibold"><?= et('Boleto 30 Dias') ?></div>
                            <div class="text-muted small"><?= et('1 parcela — vencimento em 30 dias') ?></div>
                        </div>
                    </label>

                    <label class="pagto-card d-flex align-items-center gap-3 p-3 border rounded-3"
                           style="cursor:pointer;transition:all .15s">
                        <input type="radio" class="form-check-input flex-shrink-0 mt-0"
                               name="pagamento_sel" value="Boleto 30/60 Dias">
                        <span class="fs-4 text-primary"><i class="bi bi-calendar2-range"></i></span>
                        <div>
                            <div class="fw-semibold"><?= et('Boleto 30/60 Dias') ?></div>
                            <div class="text-muted small"><?= et('2 parcelas — 30 e 60 dias') ?></div>
                        </div>
                    </label>

                    <label class="pagto-card d-flex align-items-center gap-3 p-3 border rounded-3"
                           style="cursor:pointer;transition:all .15s">
                        <input type="radio" class="form-check-input flex-shrink-0 mt-0"
                               name="pagamento_sel" value="Boleto 30/60/90 Dias">
                        <span class="fs-4 text-primary"><i class="bi bi-calendar3-range"></i></span>
                        <div>
                            <div class="fw-semibold"><?= et('Boleto 30/60/90 Dias') ?></div>
                            <div class="text-muted small"><?= et('3 parcelas — 30, 60 e 90 dias') ?></div>
                        </div>
                    </label>

                </div>
                <div class="alert alert-danger py-2 mt-2 mb-0" id="pagtoErro" style="display:none">
                    <i class="bi bi-exclamation-triangle me-1"></i><?= et('Selecione uma forma de pagamento para continuar.') ?>
                </div>
                <div class="alert alert-success py-2 mt-2 mb-0" id="pixDescInfo" style="display:none">
                    <i class="bi bi-qr-code-scan me-1"></i><?= et('Pagamento via') ?> <strong>Pix</strong>: <?= et('desconto de') ?> <strong>5%</strong>
                    (<strong id="pixDescValor"></strong>) <?= et('sobre o valor total do pedido.') ?>
                </div>

                <?php if ($creditoDisponivel > 0): ?>
                <div class="border-top pt-3 mt-3">
                    <p class="small text-muted mb-2 fw-semibold"><?= et('CRÉDITO DISPONÍVEL') ?></p>
                    <!-- Lançamentos individuais -->
                    <div class="mb-2" style="max-height:110px;overflow-y:auto">
                        <?php foreach ($creditosDisponiveis as $cr): ?>
                        <div class="d-flex justify-content-between align-items-center px-2 py-1 rounded mb-1" style="background:#f8f9fa;font-size:.82rem">
                            <span class="text-muted"><i class="bi bi-tag me-1"></i><?= e($cr['descricao'] ?: '—') ?></span>
                            <span class="fw-semibold text-success text-nowrap ms-2"><?= moedaBR($cr['saldo']) ?></span>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <label class="d-flex align-items-center justify-content-between gap-3 p-3 border rounded-3 bg-warning bg-opacity-10"
                           style="cursor:pointer" for="chkUsarCredito">
                        <div class="d-flex align-items-center gap-3">
                            <span class="fs-4 text-warning"><i class="bi bi-coin"></i></span>
                            <div>
                                <div class="fw-semibold"><?= et('Usar crédito no pedido') ?></div>
                                <div class="text-muted small"><?= et('Total disponível:') ?> <strong class="text-success"><?= moedaBR($creditoDisponivel) ?></strong></div>
                            </div>
                        </div>
                        <div class="form-check form-switch mb-0 ms-2">
                            <input class="form-check-input" type="checkbox" role="switch"
                                   id="chkUsarCredito" style="width:2.5em;height:1.4em">
                        </div>
                    </label>
                    <div id="creditoAvisoBox" class="mt-2 p-2 rounded small" style="display:none;background:#f0fdf4;border:1px solid #bbf7d0">
                        <i class="bi bi-check-circle-fill text-success me-1"></i>
                        <?= et('Será aplicado') ?> <strong id="creditoValorTexto"></strong> <?= et('de crédito neste pedido.') ?>
                    </div>
                </div>
                <?php endif; ?>
            </div>
            <div class="modal-footer border-0 pt-0">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">
                    <i class="bi bi-arrow-left me-1"></i><?= et('Voltar') ?>
                </button>
                <button type="button" class="btn btn-success btn-lg px-5" id="btnFinalizarPedido">
                    <i class="bi bi-check-lg me-2"></i><?= et('Finalizar Pedido') ?>
                </button>
            </div>
        </div>
    </div>
</div>

<!-- ══ MODAL: aviso de campanha atingida ══════════════════ -->
<?php if ($campanhas && !$modoMA): ?>
<div class="modal fade" id="modalCampanhaAviso" tabindex="-1" data-bs-backdrop="static" data-bs-keyboard="false">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow">
            <div class="modal-header border-0 bg-success bg-opacity-10">
                <h5 class="modal-title fw-bold">
                    <i class="bi bi-trophy-fill me-2 text-warning"></i><?= et('Campanha atingida!') ?>
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <p class="text-muted small mb-3"><?= et('Seu pedido atingiu a(s) campanha(s) abaixo. Confira os benefícios a que você tem direito:') ?></p>
                <div id="campanhaAvisoLista"></div>
            </div>
            <div class="modal-footer border-0">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">
                    <i class="bi bi-arrow-left me-1"></i><?= et('Voltar') ?>
                </button>
                <button type="button" class="btn btn-success px-4" id="btnConfirmarCampanhaAviso">
                    <i class="bi bi-check-lg me-1"></i><?= et('Continuar') ?>
                </button>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- ══ OFFCANVAS: carrinho ════════════════════════════════── -->
<div class="offcanvas offcanvas-end" tabindex="-1" id="offCarrinho"
     style="width:400px;max-width:100vw">
    <div class="offcanvas-header border-bottom">
        <h5 class="offcanvas-title"><i class="bi bi-cart3 me-2 text-primary"></i><?= et('Carrinho') ?></h5>
        <button type="button" class="btn-close" data-bs-dismiss="offcanvas"></button>
    </div>
    <div class="offcanvas-body d-flex flex-column p-0">
        <div id="carrinhoItens" class="flex-grow-1 overflow-auto px-3 py-2"></div>
        <div class="border-top px-3 pt-3 pb-3 bg-white">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <span class="fw-semibold"><?= et('Total') ?></span>
                <span class="fw-bold fs-5 text-primary" id="carrinhoTotal"><?= e($simboloCli) ?> 0,00</span>
            </div>
            <button type="button" class="btn btn-primary w-100 btn-lg" id="btnAvancar">
                <i class="bi bi-arrow-right me-2"></i><?= et('Avançar') ?>
            </button>
            <button type="button" class="btn btn-outline-danger w-100 mt-2" id="btnLimparCarrinho">
                <i class="bi bi-trash me-1"></i><?= et('Limpar Carrinho') ?>
            </button>
        </div>
    </div>
</div>

</form>

<script>
var _cartKey           = 'sis_ped_cart_<?= (int)$u['id'] ?>';
var _maSaldo           = <?= $modoMA ? number_format($maSaldo, 2, '.', '') : 'Infinity' ?>;
var _modoMA            = <?= $modoMA ? 'true' : 'false' ?>;
var _ehExportacao      = <?= $ehExportacao ? 'true' : 'false' ?>;
var _creditoDisponivel = <?= number_format($creditoDisponivel, 2, '.', '') ?>;
var _LOC = <?= json_encode(localeNumero()) ?>; // formato de números conforme o idioma (spec pedidos/i18n-spec.md#formatacao)

// Traduções para os textos gerados em JavaScript (idioma do cliente)
var T = {
    nenhumProduto:   <?= json_encode(t('Nenhum produto adicionado.')) ?>,
    informeQtd:      <?= json_encode(t('Informe as quantidades na lista.')) ?>,
    un:              <?= json_encode(t('un.')) ?>,
    confirmLimpar:   <?= json_encode(t('Deseja remover todos os produtos do carrinho?')) ?>,
    addPeloMenos:    <?= json_encode(t('Adicione pelo menos um produto ao carrinho.')) ?>,
    maExcedeAvancar: <?= json_encode(t('O valor do pedido (%1) ultrapassa o saldo disponível de Bônus MA (%2).')) ?>,
    maExcedeResumo:  <?= json_encode(t('O valor do pedido (%1) ultrapassa o saldo de Bônus MA (%2).')) ?>,
    reduzProdutos:   <?= json_encode(t('Reduza a quantidade dos produtos para continuar.')) ?>,
    reduzQtd:        <?= json_encode(t('Reduza a quantidade para continuar.')) ?>,
    subtotal:        <?= json_encode(t('Subtotal')) ?>,
    subtotalDP:      <?= json_encode(t('Subtotal:')) ?>,
    codigo:          <?= json_encode(t('Código')) ?>,
    codBarras:       <?= json_encode(t('Cod. Barras')) ?>,
    produto:         <?= json_encode(t('Produto')) ?>,
    precoUnit:       <?= json_encode(t('Preço Unit.')) ?>,
    mult:            <?= json_encode(t('Múlt.')) ?>,
    quantidade:      <?= json_encode(t('Quantidade')) ?>,
    quantidadeTotal: <?= json_encode(t('Quantidade<br>Total')) ?>,
    total:           <?= json_encode(t('Total')) ?>,
    totalGeral:      <?= json_encode(t('Total Geral')) ?>,
    processando:     <?= json_encode(t('Processando...')) ?>,
    credSemDif:      <?= json_encode(t('Neste pedido não há diferença disponível entre o valor do pedido e o detalhamento fiscal%1, portanto não é possível aplicar crédito. O pedido seguirá sem uso de crédito.')) ?>,
    credPixConsid:   <?= json_encode(t(' (já considerando o desconto Pix)')) ?>,
    credConfirm:     <?= json_encode(t("Você tem %1 de crédito, mas neste pedido só pode usar %2 (diferença entre o valor do pedido e o detalhamento fiscal%3).\n\nDeseja usar %2 e manter %4 para outro pedido?")) ?>,
    credJaPix:       <?= json_encode(t(', já descontado o Pix')) ?>,
    descontoDe:      <?= json_encode(t('Desconto de')) ?>,
    brinde:          <?= json_encode(t('Brinde:')) ?>,
    escolhaEntre:    <?= json_encode(t('Escolha entre:')) ?>,
    voceRecebe:      <?= json_encode(t('Você recebe')) ?>,
    podeEscolherAte: <?= json_encode(t('Você pode escolher até')) ?>,
    campAtingidaNx:  <?= json_encode(t('campanha atingida %1×')) ?>,
    un:              <?= json_encode(t('un.')) ?>,
    faixa:           <?= json_encode(t('Faixa')) ?>,
    campAtingidas:   <?= json_encode(t('%1 atingida(s)')) ?>,
    de:              <?= json_encode(t('de')) ?>,
    e:               <?= json_encode(t('E')) ?>,
    ou:              <?= json_encode(t('OU')) ?>,
    noTotal:         <?= json_encode(t('no total')) ?>,
    rgFaltam:        <?= json_encode(t('Faltam %1 para liberar %2% OFF')) ?>,
    rgJaTem:         <?= json_encode(t('Você já tem %1% OFF')) ?>,
    rgMais:          <?= json_encode(t('mais %1 e sobe para %2% OFF')) ?>,
    rgMaximo:        <?= json_encode(t('Desconto máximo atingido: %1% OFF')) ?>,
    qtdsIguais:      <?= json_encode(t('As quantidades das condições precisam ser iguais')) ?>
};
function campEscHtml(v) { return String(v == null ? '' : v).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;'); }
function _tfmt(str, map) {
    Object.keys(map).forEach(function (k) { str = str.split(k).join(map[k]); });
    return str;
}

function salvarCarrinho() {
    if (_modoMA) return;
    var items = {};
    document.querySelectorAll('.produto-row').forEach(function(row) {
        var vis = parseInt(row.querySelector('.qtd-visual').value) || 0;
        if (vis > 0) items[row.dataset.pid] = vis;
    });
    if (Object.keys(items).length > 0) {
        localStorage.setItem(_cartKey, JSON.stringify(items));
    } else {
        localStorage.removeItem(_cartKey);
    }
}

function restaurarCarrinho() {
    if (_modoMA) return;
    var saved = localStorage.getItem(_cartKey);
    if (!saved) return;
    try {
        var items = JSON.parse(saved);
        var restaurados = 0;
        Object.keys(items).forEach(function(pid) {
            var row = document.querySelector('.produto-row[data-pid="' + pid + '"]');
            if (!row) return;
            var vis    = parseInt(items[pid]) || 0;
            var mult   = parseFloat(row.dataset.multiplo) || 1;
            var actual = Math.round(vis * mult);
            if (vis < 1) return;
            row.querySelector('.qtd-visual').value          = vis;
            row.querySelector('.qtd-hidden').value          = actual;
            row.querySelector('.qtd-total-col').textContent = actual;
            restaurados++;
        });
        recalcularTodas();
        atualizar();
    } catch(e) {
        localStorage.removeItem(_cartKey);
    }
}

var _campanhas = <?= json_encode(array_values(array_map(function($c) {
    return [
        'codigo'     => $c['codigo_campanha'],
        'produto_id' => $c['produto_id'] ? (int)$c['produto_id'] : null,
        'linha'      => trim(preg_replace('/\d+/', '', $c['linha']    ?? '')),
        'grupo'      => trim(preg_replace('/\d+/', '', $c['grupo']    ?? '')),
        'subgrupo'   => trim(preg_replace('/\d+/', '', $c['subgrupo'] ?? '')),
        'quantidade' => (int)$c['quantidade'],
        'desconto'   => (float)$c['desconto'],
    ];
}, $campanhas))) ?>;

// Campanhas de DESCONTO do novo modelo (condições E, cada uma por qtd OU valor) — espelha o PHP.
// O desconto incide nos alvos explícitos (se houver) ou nos itens das condições.
var _campCondicoes = <?= json_encode(array_values(array_filter(array_map(function ($code, $g) use ($condByCode, $alvoByCode) {
    if (($g['tipo'] ?? 'desconto') !== 'desconto') return null;
    $conds = $condByCode[$code] ?? [];
    if (!$conds) return null; // só novo modelo (com condições)
    return [
        'codigo'   => (string)$code,
        'desconto' => (float)$g['desconto'],
        'total'    => $g['total'],
        'niveis'   => $g['niveis'],
        'ou'       => ($g['cond_operador'] ?? 'E') === 'OU',
        'mesma'    => (int)($g['row']['cond_mesma_qtd'] ?? 0) === 1,
        'conds'    => $g['condsJs'],
        'alvos'    => array_map(fn($a) => [
            'linha' => $a['linha'], 'grupo' => $a['grupo'], 'subgrupo' => $a['subgrupo'], 'produto' => (int)($a['produto'] ?: 0),
            'desconto' => $a['desconto'] ?? null,
        ], $alvoByCode[$code] ?? []),
    ];
}, array_keys($campGroup), array_values($campGroup))))) ?>;

// Gatilho de TODAS as campanhas com barra (desconto e bonificação): condições E/OU, mínimo total,
// faixas e valor-alvo legado — usado nas barras/réguas e na detecção de campanha atingida.
var _campTriggers = <?= json_encode((object)array_map(fn($g) => [
    'ou'        => ($g['cond_operador'] ?? 'E') === 'OU',
    'mesma'     => (int)($g['row']['cond_mesma_qtd'] ?? 0) === 1,
    'total'     => $g['total'],
    'valorAlvo' => (float)($g['valor_alvo'] ?? 0),
    'niveis'    => $g['niveis'],
    'conds'     => $g['condsJs'],
], $campGroup), JSON_UNESCAPED_UNICODE) ?>;

// Campanhas por produto: código -> lista de produto_id (para somar a quantidade mínima)
var _campProdIds = {};
_campanhas.forEach(function(c) {
    if (c.produto_id !== null) (_campProdIds[c.codigo] = _campProdIds[c.codigo] || []).push(c.produto_id);
});

// Benefício de cada campanha (código -> {tipo, beneficio, gatilho}) para o pop-up de campanha atingida
var _campInfo = <?= json_encode($campInfoJs, JSON_UNESCAPED_UNICODE) ?>;

var _simbolo = <?= json_encode(simboloMoeda($cli_data['moeda'] ?? 'BRL')) ?>;
function fmtBRL(v) {
    return _simbolo + ' ' + v.toLocaleString(_LOC, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

// Item (it.pid/linha/grupo/subgrupo) satisfaz TODOS os campos definidos do filtro composto (E)
function _matchFiltro(it, f) {
    var temFiltro = false;
    if (f.produto)  { temFiltro = true; if (parseInt(it.pid) !== parseInt(f.produto)) return false; }
    if (f.linha)    { temFiltro = true; if ((it.linha || '')    !== f.linha)    return false; }
    if (f.grupo)    { temFiltro = true; if ((it.grupo || '')    !== f.grupo)    return false; }
    if (f.subgrupo) { temFiltro = true; if ((it.subgrupo || '') !== f.subgrupo) return false; }
    return temFiltro;
}
// Normaliza um alvo {tipo,valor} (explícito) OU filtro composto para o formato de filtro
function _alvoFiltro(a) {
    if (a.tipo) {
        var f = {};
        if (a.tipo === 'produto') f.produto = parseInt(a.valor);
        else f[a.tipo] = a.valor;
        return f;
    }
    return a;
}

// Soma qtd ou valor dos itens que batem em QUALQUER filtro (sem contar em dobro)
function _campSomaFiltros(itens, filtros, criterio) {
    var tot = 0;
    itens.forEach(function(it) {
        if (filtros.some(function(f) { return _matchFiltro(it, f); })) tot += criterio === 'valor' ? it.val : it.qtd;
    });
    return tot;
}
// Gatilho de uma campanha do novo modelo — espelha avaliarCampanhaTrigger (PHP).
// Condição com mínimo 0 é só filtro; o mínimo total (se houver) é exigido além do E/OU.
// "Mesmas quantidades" (c.mesma, só no E): todas as condições precisam somar a mesma quantidade.
function _campQtdsIguais(c, itens) {
    if (!c.mesma || !c.conds || c.conds.length < 2) return true;
    var qs = c.conds.map(function(cd) { return _campSomaFiltros(itens, [cd], 'quantidade'); });
    return qs.every(function(q) { return q === qs[0]; });
}
function _campAvaliar(c, itens) {
    var nao = { acionada: false, mult: 0, atingidas: [] };
    if (!c.conds || !c.conds.length) return nao;
    var temMin = false, allMet = true, atingidas = [], minMult = Infinity, maxMult = 0;
    c.conds.forEach(function(cd) {
        var q = 0, v = 0;
        itens.forEach(function(it) { if (_matchFiltro(it, cd)) { q += it.qtd; v += it.val; } });
        var porValor = (cd.modo || 'quantidade') === 'valor';
        var min = porValor ? cd.valorMin : cd.qtd;
        if (!(min > 0)) { atingidas.push(cd); return; }
        temMin = true;
        var m = Math.floor((porValor ? v : q) / min);
        if (m >= 1) { atingidas.push(cd); minMult = Math.min(minMult, m); maxMult = Math.max(maxMult, m); }
        else allMet = false;
    });
    var multTotal = Infinity;
    if (c.total) {
        var soma = _campSomaFiltros(itens, c.conds, c.total.modo);
        if (soma + 0.0001 < c.total.min) return nao;
        multTotal = Math.floor((soma + 0.0001) / c.total.min);
    } else if (!temMin) return nao;
    if (c.ou) {
        if (temMin && maxMult < 1) return nao;
        return { acionada: true, mult: Math.min(temMin ? maxMult : Infinity, multTotal), atingidas: atingidas };
    }
    if (!allMet || !_campQtdsIguais(c, itens)) return nao;
    var mult = Math.min(minMult, multTotal);
    return mult >= 1 ? { acionada: true, mult: mult, atingidas: c.conds } : nao;
}
// Maior faixa atingida (campanha sem faixas = um nível só, com o % padrão). Espelha campanhaFaixaAtingida (PHP).
function _campNivel(c, itens) {
    var niveis = c.niveis || [{ faixa: 1, pct: c.desconto, total: c.total, conds: c.conds }];
    for (var i = niveis.length - 1; i >= 0; i--) {
        var nv = niveis[i];
        var av = _campAvaliar({ ou: c.ou, mesma: c.mesma, total: nv.total, conds: nv.conds }, itens);
        if (av.acionada) return { faixa: nv.faixa, pct: nv.pct, av: av, conds: nv.conds, idx: i };
    }
    return null;
}
// Multiplicador atingido de uma campanha (condições; senão valor-alvo legado)
function _campMult(code, itens, valorTotal) {
    var trg = _campTriggers[code];
    if (!trg) return 0;
    var mult = _campAvaliar(trg, itens).mult;
    if (!mult && trg.valorAlvo > 0 && valorTotal >= trg.valorAlvo) mult = Math.floor(valorTotal / trg.valorAlvo);
    return mult;
}

function recalcularTodas() {
    // Soma quantidades e valores por linha, grupo, subgrupo e por produto + lista de itens
    var totLinha = {}, totGrupo = {}, totSub = {}, totProd = {}, valorTotal = 0;
    var valLinha = {}, valGrupo = {}, valSub = {}, valProd = {}, itens = [];
    document.querySelectorAll('.produto-row').forEach(function(row) {
        var actual = parseInt(row.querySelector('.qtd-hidden').value) || 0;
        var pid = parseInt(row.dataset.pid);
        var val = actual * (parseFloat(row.dataset.preco) || 0);
        var l = row.dataset.linha    || '';
        var g = row.dataset.grupo    || '';
        var s = row.dataset.subgrupo || '';
        if (l) { totLinha[l] = (totLinha[l] || 0) + actual; valLinha[l] = (valLinha[l] || 0) + val; }
        if (g) { totGrupo[g] = (totGrupo[g] || 0) + actual; valGrupo[g] = (valGrupo[g] || 0) + val; }
        if (s) { totSub[s]   = (totSub[s]   || 0) + actual; valSub[s]   = (valSub[s]   || 0) + val; }
        totProd[pid] = (totProd[pid] || 0) + actual;
        valProd[pid] = (valProd[pid] || 0) + val;
        valorTotal += val;
        if (actual > 0) itens.push({ pid: pid, qtd: actual, val: val, linha: l, grupo: g, subgrupo: s });
    });
    atualizarBarrasCampanha(itens, valorTotal);

    // Soma por campanha de produtos (legado: mínimo considera todos os produtos da campanha)
    var totCamp = {};
    Object.keys(_campProdIds).forEach(function(cod) {
        var soma = 0;
        _campProdIds[cod].forEach(function(pid) { soma += (totProd[pid] || 0); });
        totCamp[cod] = soma;
    });

    // Campanhas de desconto do novo modelo: aciona se TODAS (E) ou QUALQUER UMA (OU)
    // das condições for atingida (cada condição é um filtro composto, mínimo por qtd OU
    // valor). Espelha avaliarCampanhaTrigger no PHP. Os alvos (explícitos ou as próprias
    // condições — no OU, só as atingidas) definem em quais itens o desconto incide.
    var descAvancados = [];
    _campCondicoes.forEach(function(c) {
        var nv = _campNivel(c, itens);
        if (!nv) return;
        var atingidas = nv.av.atingidas;
        // Faixas escalonadas: o % da maior faixa atingida vai para os alvos (ou itens das condições)
        if (c.niveis) {
            if (nv.pct > 0) descAvancados.push({ desconto: nv.pct, alvos: (c.alvos && c.alvos.length ? c.alvos : (c.ou ? atingidas : nv.conds)) });
            return;
        }
        // Alvo com % próprio vira entrada separada; os demais (ou as condições) usam o % padrão
        if (c.alvos && c.alvos.length) {
            c.alvos.forEach(function(a) {
                var pct = (a.desconto !== null && a.desconto !== undefined) ? a.desconto : c.desconto;
                if (pct > 0) descAvancados.push({ desconto: pct, alvos: [a] });
            });
        } else if (c.desconto > 0) {
            descAvancados.push({ desconto: c.desconto, alvos: (c.ou ? atingidas : c.conds) });
        }
    });

    // Aplica desconto a cada linha
    document.querySelectorAll('.produto-row').forEach(function(row) {
        var pid      = parseInt(row.dataset.pid);
        var actual   = parseInt(row.querySelector('.qtd-hidden').value) || 0;
        var linha    = row.dataset.linha    || '';
        var grupo    = row.dataset.grupo    || '';
        var subgrupo = row.dataset.subgrupo || '';
        var precoBase = parseFloat(row.dataset.preco) || 0;

        var campDesc;
        if (row.dataset.campLocked === '1') {
            // Item já existente no pedido: usa o desconto gravado no banco
            campDesc = parseFloat(row.dataset.campDesc) || 0;
        } else {
            campDesc = 0;
            _campanhas.forEach(function(c) {
                if (c.quantidade <= 0) return;
                var qtdRef;
                if (c.produto_id !== null) {
                    if (c.produto_id !== pid) return;
                    qtdRef = (totCamp[c.codigo] !== undefined) ? totCamp[c.codigo] : actual;
                } else if (c.linha) {
                    if (c.linha !== linha) return;
                    qtdRef = totLinha[linha] || 0;
                } else if (c.grupo) {
                    if (c.grupo !== grupo) return;
                    qtdRef = totGrupo[grupo] || 0;
                } else if (c.subgrupo) {
                    if (c.subgrupo !== subgrupo) return;
                    qtdRef = totSub[subgrupo] || 0;
                } else {
                    qtdRef = actual;
                }
                if (qtdRef < c.quantidade) return;
                if (c.desconto > campDesc) campDesc = c.desconto;
            });
            // Novo modelo: desconto incide nos alvos (explícitos ou as próprias condições)
            var itemRow = { pid: pid, linha: linha, grupo: grupo, subgrupo: subgrupo };
            descAvancados.forEach(function(ac) {
                if (ac.desconto <= campDesc) return;
                var bate = ac.alvos.some(function(a) { return _matchFiltro(itemRow, _alvoFiltro(a)); });
                if (bate) campDesc = ac.desconto;
            });
            row.dataset.campDesc = campDesc;
        }

        var preco = campDesc > 0 ? precoBase * (1 - campDesc / 100) : precoBase;
        var precoCell = row.querySelector('.preco-unit-col');
        if (precoCell) {
            if (campDesc > 0) {
                precoCell.innerHTML = precoCampanhaHTML(precoCell.dataset.precoFmt, fmtBRL(preco), campDesc);
            } else {
                precoCell.textContent = precoCell.dataset.precoFmt;
            }
        }
        if (actual > 0) {
            row.querySelector('.row-total').innerHTML = fmtBRL(actual * preco)
                + (campDesc > 0 ? ' <span class="badge bg-success ms-1">-' + campDesc + '%</span>' : '');
        } else {
            row.querySelector('.row-total').textContent = '—';
        }
    });
}

// Preço com desconto de campanha: original riscado acima, preço final + badge abaixo.
function precoCampanhaHTML(origFmt, finalFmt, desc) {
    return '<div class="text-muted text-decoration-line-through lh-1" style="font-size:.75em">' + origFmt + '</div>'
        + '<div class="lh-sm"><span class="fw-semibold text-success">' + finalFmt + '</span>'
        + ' <span class="badge bg-success ms-1" style="font-size:.7em">-' + desc + '%</span></div>';
}

// Atualiza as barras de progresso, as réguas de faixas e o selo "atingida" das campanhas.
// Cada condição (barra sem data-tipo) mostra qtd OU valor da própria categoria; data-tipo='total'
// é o mínimo total das condições; data-tipo='valor' (legado) é a alternativa por valor total.
var _campFaixaAtual = {}; // código -> {faixa, pct} (maior faixa atingida, p/ o pop-up)
function _campFmtMeta(v, porValor) { return porValor ? fmtBRL(Math.round(v * 100) / 100) : (Math.round(v) + ' ' + T.un); }
function _campFmtPct(v) { return (Math.round(v * 100) / 100).toLocaleString(_LOC, { maximumFractionDigits: 2 }); }
// Recolher/mostrar o quadro de campanhas (preferência guardada neste navegador)
function campBoxAlternar(forcar) {
    var box = document.getElementById('campBox');
    if (!box) return;
    var rec = typeof forcar === 'boolean' ? forcar : !box.classList.contains('recolhido');
    box.classList.toggle('recolhido', rec);
    try { localStorage.setItem('sisped.campBoxRecolhido', rec ? '1' : '0'); } catch (e) {}
    window.dispatchEvent(new Event('resize'));   // reposiciona o cabeçalho fixo da tabela
}
try { if (localStorage.getItem('sisped.campBoxRecolhido') === '1') campBoxAlternar(true); } catch (e) {}

function atualizarBarrasCampanha(itens, valorTotal) {
    itens = itens || [];
    _campFaixaAtual = {};
    var qtdAtingidas = 0;
    document.querySelectorAll('.camp-progress').forEach(function(box) {
        var code = box.dataset.codigo, trg = _campTriggers[code];
        // Faixas: as barras mostram o caminho até a PRÓXIMA faixa (ou a última, se já atingida)
        var nv = trg && trg.niveis ? _campNivel(trg, itens) : null;
        var idxAt = nv ? nv.idx : -1;
        var alvoNv = trg && trg.niveis ? trg.niveis[Math.min(idxAt + 1, trg.niveis.length - 1)] : null;
        if (nv) _campFaixaAtual[code] = { faixa: nv.faixa, pct: nv.pct };
        box.querySelectorAll('.camp-bar').forEach(function(bar) {
            var tipo = bar.dataset.tipo || '';
            var porValor = (bar.dataset.modo === 'valor');
            var meta = parseFloat(bar.dataset.meta) || 0;
            if (alvoNv && tipo === 'total' && alvoNv.total) meta = alvoNv.total.min;
            else if (alvoNv && !tipo && bar.dataset.idx !== undefined) {
                var cdA = alvoNv.conds[parseInt(bar.dataset.idx)];
                if (cdA) meta = porValor ? cdA.valorMin : cdA.qtd;
            }
            var atual = 0;
            if (tipo === 'valor') {
                atual = valorTotal;
            } else if (tipo === 'total') {
                atual = trg ? _campSomaFiltros(itens, trg.conds, porValor ? 'valor' : 'quantidade') : 0;
            } else {
                // filtro composto da condição
                var f = { linha: bar.dataset.linha || '', grupo: bar.dataset.grupo || '', subgrupo: bar.dataset.subgrupo || '', produto: parseInt(bar.dataset.produto) || 0 };
                itens.forEach(function(it) { if (_matchFiltro(it, f)) atual += porValor ? it.val : it.qtd; });
            }
            var done = meta > 0 && atual >= meta;
            var pct  = meta > 0 ? Math.min(100, atual / meta * 100) : 0;
            var marcas = bar.querySelector('.fx-marcas');
            if (marcas && trg && trg.niveis) {
                // mínimo desta linha em cada faixa; a barra vai de 0 até o da última faixa
                var mins = trg.niveis.map(function(lv) {
                    if (tipo === 'total') return lv.total ? lv.total.min : 0;
                    var cdL = lv.conds[parseInt(bar.dataset.idx)];
                    return cdL ? (porValor ? cdL.valorMin : cdL.qtd) : 0;
                });
                var topo = Math.max.apply(null, mins) || 1;
                pct = Math.min(100, atual / topo * 100);
                marcas.innerHTML = trg.niveis.map(function(lv, i) {
                    if (!(mins[i] > 0)) return '';
                    var left = Math.min(100, mins[i] / topo * 100);
                    var cls = (atual + 0.0001 >= mins[i] ? ' ok' : '') + (i === idxAt + 1 ? ' prox' : '');
                    var pos = left >= 99.5 ? 'translateX(-100%)' : (left < 6 ? 'none' : 'translateX(-50%)');
                    return '<span class="fx-tick' + cls + '" style="left:' + left + '%"></span>'
                         + '<span class="fx-marca' + cls + '" style="left:' + left + '%;transform:' + pos + '"><b>' + _campFmtPct(lv.pct) + '%</b> '
                         + (porValor ? fmtBRL(mins[i]) : Math.round(mins[i])) + '</span>';
                }).join('');
            }
            var pb   = bar.querySelector('.progress-bar');
            pb.style.width = pct.toFixed(0) + '%';
            pb.classList.toggle('bg-success', done);
            var txt = bar.querySelector('.bar-txt');
            if (porValor) {
                pb.classList.toggle('bg-info', !done);
                txt.textContent = fmtBRL(Math.round(atual * 100) / 100) + ' / ' + fmtBRL(meta);
            } else {
                pb.classList.toggle('bg-warning', !done);
                txt.textContent = Math.round(atual) + ' / ' + Math.round(meta);
            }
        });

        var mult = _campMult(code, itens, valorTotal);
        var avisoMq = box.querySelector('.camp-mesma-aviso');
        if (avisoMq) avisoMq.classList.toggle('d-none', !trg || _campQtdsIguais(trg, itens) || !_campSomaFiltros(itens, trg.conds, 'quantidade'));

        // Régua das faixas: passos atingidos + o que falta para a próxima
        var rg = box.querySelector('.camp-regua');
        if (rg && trg && trg.niveis) {
            var ultimo = trg.niveis.length - 1;
            var msg;
            if (idxAt === ultimo) {
                msg = '<i class="bi bi-trophy-fill me-1"></i><strong>' + _tfmt(T.rgMaximo, { '%1': _campFmtPct(nv.pct) }) + '</strong>';
            } else {
                // o que falta em cada condição (e no total) para a próxima faixa
                var faltas = [];
                alvoNv.conds.forEach(function(cd) {
                    var porV = (cd.modo || 'quantidade') === 'valor', min = porV ? cd.valorMin : cd.qtd;
                    if (!(min > 0)) return;
                    var at = _campSomaFiltros(itens, [cd], porV ? 'valor' : 'quantidade');
                    if (at + 0.0001 < min) faltas.push(_campFmtMeta(min - at, porV) + (cd.rotulo ? ' ' + T.de + ' ' + campEscHtml(cd.rotulo) : ''));
                });
                if (alvoNv.total) {
                    var porVT = alvoNv.total.modo === 'valor';
                    var atT = _campSomaFiltros(itens, alvoNv.conds, alvoNv.total.modo);
                    if (atT + 0.0001 < alvoNv.total.min) faltas.push(_campFmtMeta(alvoNv.total.min - atT, porVT) + ' ' + T.noTotal);
                }
                var faltaTxt = faltas.join(trg.ou ? ' ' + T.ou + ' ' : ' ' + T.e + ' ');
                if (!faltas.length) {
                    // mínimos da próxima faixa atingidos, mas as quantidades das condições diferem
                    msg = (idxAt >= 0 ? '<i class="bi bi-check-circle-fill me-1"></i>' + _tfmt(T.rgJaTem, { '%1': _campFmtPct(nv.pct) }) + ' · ' : '')
                        + '<i class="bi bi-exclamation-triangle-fill me-1"></i><strong>' + T.qtdsIguais + '</strong>';
                } else if (idxAt < 0) msg = '<i class="bi bi-arrow-up-circle-fill me-1"></i><strong>' + _tfmt(T.rgFaltam, { '%1': faltaTxt, '%2': _campFmtPct(alvoNv.pct) }) + '</strong>';
                else msg = '<i class="bi bi-check-circle-fill me-1"></i>' + _tfmt(T.rgJaTem, { '%1': _campFmtPct(nv.pct) })
                         + ' · <strong>' + _tfmt(T.rgMais, { '%1': faltaTxt, '%2': _campFmtPct(alvoNv.pct) }) + '</strong>';
            }
            rg.querySelector('.rg-msg').innerHTML = msg;
        }
        var chip = box.closest('.camp-chip');
        var badge = chip ? chip.querySelector('.camp-mult') : null;
        if (badge) badge.style.display = mult >= 1 ? '' : 'none';   // só indica que foi atingida (sem nº de vezes)
        if (mult >= 1) qtdAtingidas++;
    });
    var cnt = document.getElementById('campAtingidasQtd');
    if (cnt) {
        cnt.textContent = _tfmt(T.campAtingidas, { '%1': qtdAtingidas });
        cnt.classList.toggle('d-none', qtdAtingidas === 0);
    }
}

function atualizarQtd(visualInput) {
    var row      = visualInput.closest('.produto-row');
    var pid      = parseInt(row.dataset.pid);
    var multiplo = parseFloat(row.dataset.multiplo) || 1;
    var visual   = parseInt(visualInput.value) || 0;
    var actual   = Math.round(visual * multiplo);
    row.querySelector('.qtd-hidden').value          = actual;
    row.querySelector('.qtd-total-col').textContent = actual > 0 ? actual : '—';
    recalcularTodas();
    salvarCarrinho();
    atualizar();
}

function getItens() {
    var itens = [];
    document.querySelectorAll('.produto-row').forEach(function(row) {
        var actual = parseInt(row.querySelector('.qtd-hidden').value) || 0;
        if (actual > 0) {
            var pid       = parseInt(row.dataset.pid);
            var linha     = row.dataset.linha    || '';
            var visual    = parseInt(row.querySelector('.qtd-visual').value) || 0;
            var multiplo  = parseFloat(row.dataset.multiplo) || 1;
            var precoBase = parseFloat(row.dataset.preco) || 0;
            var campDesc  = parseFloat(row.dataset.campDesc) || 0;
            var preco     = campDesc > 0 ? precoBase * (1 - campDesc / 100) : precoBase;
            itens.push({
                pid:       pid,
                nome:      row.dataset.nome,
                codigo:    row.dataset.codigo,
                barra:     row.dataset.barra  || '',
                linha:     linha,
                preco:     preco,
                precoBase: precoBase,
                campDesc:  campDesc,
                visual:    visual,
                multiplo:  multiplo,
                qtd:       actual,
                sub:       preco * actual,
                net:       parseFloat(row.dataset.net) || 0,
                ipi:       parseFloat(row.dataset.ipi) || 0,
                tab:       row.dataset.tab
            });
        }
    });
    return itens;
}

function atualizar() {
    var itens  = getItens();
    var badges = {};
    itens.forEach(function(i) { badges[i.tab] = (badges[i.tab] || 0) + 1; });
    var total  = itens.reduce(function(a, i) { return a + i.sub; }, 0);

    document.querySelectorAll('.produto-row').forEach(function(row) {
        row.classList.toggle('table-primary', parseInt(row.querySelector('.qtd-hidden').value) > 0);
    });

    var totalVisual = itens.reduce(function(a, i) { return a + i.visual; }, 0);
    var cb = document.getElementById('cartBadge');
    cb.textContent   = totalVisual;
    cb.style.display = totalVisual > 0 ? '' : 'none';

    document.querySelectorAll('.tab-badge').forEach(function(b) {
        var cnt = badges[b.id.replace('badge-', '')] || 0;
        b.textContent   = cnt;
        b.style.display = cnt > 0 ? '' : 'none';
    });

    document.getElementById('carrinhoTotal').textContent = fmtBRL(total);

    var ht = document.getElementById('headerTotal');
    if (total > 0) { ht.textContent = fmtBRL(total); ht.style.display = ''; }
    else           { ht.style.display = 'none'; }

    var el = document.getElementById('carrinhoItens');
    if (itens.length === 0) {
        el.innerHTML = '<div class="text-center text-muted py-5">'
            + '<i class="bi bi-cart3 display-4 d-block mb-3 opacity-25"></i>'
            + T.nenhumProduto + '<br><small>' + T.informeQtd + '</small></div>';
    } else {
        el.innerHTML = itens.map(function(i) {
            var qtdDesc   = i.multiplo > 1
                ? i.visual + ' × ' + i.multiplo + ' = ' + i.qtd + ' ' + T.un
                : i.qtd + ' ' + T.un;
            var campBadge = i.campDesc > 0
                ? ' <span class="badge bg-success">-' + i.campDesc + '%</span>' : '';
            return '<div class="d-flex justify-content-between align-items-start py-2 border-bottom">'
                + '<div style="max-width:65%"><div class="fw-semibold small lh-sm">' + i.nome + campBadge + '</div>'
                + '<div class="text-muted" style="font-size:.78rem">' + qtdDesc
                + ' × ' + fmtBRL(i.preco) + '</div></div>'
                + '<div class="fw-bold text-primary small">' + fmtBRL(i.sub) + '</div></div>';
        }).join('');
    }
}

document.getElementById('btnLimparCarrinho').addEventListener('click', function() {
    if (!confirm(T.confirmLimpar)) return;
    document.querySelectorAll('.produto-row').forEach(function(row) {
        var inp = row.querySelector('input[type="number"]');
        if (inp) { inp.value = 0; inp.dispatchEvent(new Event('input')); }
    });
    localStorage.removeItem(_cartKey);
    atualizarCarrinho();
});

document.getElementById('btnAvancar').addEventListener('click', function() {
    var itens = getItens();
    if (itens.length === 0) {
        alert(T.addPeloMenos);
        return;
    }

    if (isFinite(_maSaldo)) {
        var totalMA = itens.reduce(function(a, i) { return a + i.sub; }, 0);
        if (totalMA > _maSaldo + 0.01) {
            alert(_tfmt(T.maExcedeAvancar, { '%1': fmtBRL(totalMA), '%2': fmtBRL(_maSaldo) }) + '\n' + T.reduzProdutos);
            return;
        }
    }

    gerarResumo();
    var oc = bootstrap.Offcanvas.getInstance(document.getElementById('offCarrinho'));
    if (oc) oc.hide();
    document.getElementById('step1').style.display = 'none';
    document.getElementById('step2').style.display = '';
    window.scrollTo({ top: 0, behavior: 'smooth' });
});

function gerarResumo() {
    var itens = getItens();
    if (itens.length === 0) { voltarStep1(); return; }

    var grupos = {};
    itens.forEach(function(i) {
        if (!grupos[i.linha]) grupos[i.linha] = [];
        grupos[i.linha].push(i);
    });

    var total = 0;
    var html  = '';
    Object.keys(grupos).sort().forEach(function(linha) {
        var linhaTotal = 0;
        var rows = grupos[linha].map(function(i) {
            linhaTotal += i.sub;
            total      += i.sub;
            var campBadge = i.campDesc > 0
                ? ' <span class="badge bg-success ms-1" style="font-size:.7em">-' + i.campDesc + '%</span>' : '';
            return '<tr>'
                + '<td class="text-muted small ps-3">'  + (i.codigo || '—') + '</td>'
                + '<td class="text-muted small">'        + (i.barra  || '—') + '</td>'
                + '<td class="fw-semibold">'              + i.nome + campBadge + '</td>'
                + '<td class="text-end small pe-3">'      + (i.campDesc > 0
                    ? precoCampanhaHTML(fmtBRL(i.precoBase), fmtBRL(i.preco), i.campDesc)
                    : fmtBRL(i.preco)) + '</td>'
                + '<td class="text-center small">'        + (i.multiplo > 1 ? i.multiplo : '—') + '</td>'
                + '<td class="text-center" style="width:100px">'
                + '<input type="number" class="form-control form-control-sm text-center resumo-qtd-input mx-auto" '
                + 'value="' + i.visual + '" min="0" step="1" data-pid="' + i.pid + '" style="width:68px">'
                + '</td>'
                + '<td class="text-center small fw-semibold">' + i.qtd + '</td>'
                + '<td class="text-end fw-semibold text-primary pe-3">' + fmtBRL(i.sub) + '</td>'
                + '</tr>';
        }).join('');

        html += '<div class="card border-0 shadow-sm mb-3">'
            + '<div class="card-header bg-white d-flex justify-content-between align-items-center py-2">'
            + '<span class="fw-bold"><i class="bi bi-tag me-2 text-primary"></i>' + linha + '</span>'
            + '<span class="text-muted small">' + T.subtotalDP + ' <strong class="text-primary">' + fmtBRL(linhaTotal) + '</strong></span>'
            + '</div><div class="table-responsive"><table class="table table-sm table-hover align-middle mb-0">'
            + '<thead class="table-light"><tr>'
            + '<th class="small ps-3" style="white-space:nowrap">' + T.codigo + '</th>'
            + '<th class="small" style="white-space:nowrap">' + T.codBarras + '</th>'
            + '<th class="small">' + T.produto + '</th>'
            + '<th class="text-end small pe-3" style="white-space:nowrap">' + T.precoUnit + '</th>'
            + '<th class="text-center small" style="white-space:nowrap">' + T.mult + '</th>'
            + '<th class="text-center small" style="white-space:nowrap">' + T.quantidade + '</th>'
            + '<th class="text-center small" style="white-space:nowrap">' + T.quantidadeTotal + '</th>'
            + '<th class="text-end small pe-3" style="white-space:nowrap">' + T.total + ' ' + _simbolo + '</th>'
            + '</tr></thead><tbody>' + rows + '</tbody>'
            + '<tfoot class="table-light"><tr><td colspan="7" class="text-end fw-semibold small pe-3">' + T.subtotal + ' ' + linha + '</td>'
            + '<td class="text-end fw-bold text-primary pe-3">' + fmtBRL(linhaTotal) + '</td>'
            + '</tr></tfoot></table></div></div>';
    });

    html += '<div class="card border-0 shadow-sm mb-4">'
        + '<div class="card-body d-flex justify-content-between align-items-center py-3">'
        + '<span class="fw-bold fs-5">' + T.totalGeral + '</span>'
        + '<span class="fw-bold fs-4 text-primary">' + fmtBRL(total) + '</span>'
        + '</div></div>';

    document.getElementById('resumoConteudo').innerHTML = html;
}

document.getElementById('resumoConteudo').addEventListener('change', function(e) {
    if (!e.target.classList.contains('resumo-qtd-input')) return;
    var pid    = parseInt(e.target.dataset.pid);
    var row    = document.querySelector('.produto-row[data-pid="' + pid + '"]');
    if (!row) return;

    var visual = Math.max(0, parseInt(e.target.value) || 0);
    var mult   = parseFloat(row.dataset.multiplo) || 1;
    var actual = Math.round(visual * mult);

    row.querySelector('.qtd-visual').value          = visual;
    row.querySelector('.qtd-hidden').value          = actual;
    row.querySelector('.qtd-total-col').textContent = actual > 0 ? actual : '—';

    recalcularTodas();
    salvarCarrinho();

    if (isFinite(_maSaldo)) {
        var totalMA = getItens().reduce(function(a, i) { return a + i.sub; }, 0);
        if (totalMA > _maSaldo + 0.01) {
            alert(_tfmt(T.maExcedeResumo, { '%1': fmtBRL(totalMA), '%2': fmtBRL(_maSaldo) }) + '\n' + T.reduzQtd);
            // Reverte
            var visAntes = parseInt(row.querySelector('.qtd-visual').value) || 0;
            var actAntes = Math.round(visAntes * mult);
            row.querySelector('.qtd-hidden').value          = actAntes;
            row.querySelector('.qtd-total-col').textContent = actAntes > 0 ? actAntes : '—';
            recalcularTodas();
            salvarCarrinho();
        }
    }

    gerarResumo();
});

function voltarStep1() {
    document.getElementById('step2').style.display = 'none';
    document.getElementById('step1').style.display = '';
    window.scrollTo({ top: 0, behavior: 'smooth' });
}

document.getElementById('filtroProduto').addEventListener('input', function() {
    var q = this.value.trim().toLowerCase();

    if (q === '') {
        document.querySelectorAll('.produto-row').forEach(function(row) {
            row.style.display = '';
        });
        var firstTab = document.querySelector('.nav-link[data-bs-toggle="tab"]');
        if (firstTab && !firstTab.classList.contains('active')) firstTab.click();
        return;
    }

    var firstMatchTab = null;
    document.querySelectorAll('.produto-row').forEach(function(row) {
        var match = row.dataset.nome.toLowerCase().indexOf(q) !== -1
                 || (row.dataset.nomePt && row.dataset.nomePt.toLowerCase().indexOf(q) !== -1)
                 || (row.dataset.codigo && row.dataset.codigo.toLowerCase().indexOf(q) !== -1)
                 || (row.dataset.barra  && row.dataset.barra.toLowerCase().indexOf(q) !== -1);
        row.style.display = match ? '' : 'none';
        if (match && !firstMatchTab) firstMatchTab = row.dataset.tab;
    });

    if (firstMatchTab) {
        var tabBtn = document.querySelector('[data-bs-target="#pane-' + firstMatchTab + '"]');
        if (tabBtn && !tabBtn.classList.contains('active')) tabBtn.click();
    }
});

function _submeterPedido(btnSpinner) {
    btnSpinner.disabled = true;
    btnSpinner.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>' + T.processando;
    recalcularTodas();
    document.querySelectorAll('.produto-row').forEach(function(row) {
        var campDesc = parseFloat(row.dataset.campDesc) || 0;
        if (campDesc > 0) {
            var pid = row.dataset.pid;
            var inp = document.createElement('input');
            inp.type  = 'hidden';
            inp.name  = 'itens[' + pid + '][camp_desc]';
            inp.value = campDesc;
            document.getElementById('formPedido').appendChild(inp);
        }
    });
    localStorage.removeItem(_cartKey);
    document.getElementById('formPedido').submit();
}

// ── Aviso de campanha atingida ──────────────────────────────────────
// Avalia, com as quantidades atuais, quais campanhas (desconto/bonificação) foram atingidas.
// Espelha a lógica de recalcularTodas (legado por quantidade) e atualizarBarrasCampanha (condições E / valor-alvo).
function campanhasAtingidas() {
    if (_modoMA) return [];
    var totLinha = {}, totGrupo = {}, totSub = {}, totProd = {}, itens = [], valorTotal = 0;
    document.querySelectorAll('.produto-row').forEach(function(row) {
        var actual = parseInt(row.querySelector('.qtd-hidden').value) || 0;
        if (actual <= 0) return;
        var pid = parseInt(row.dataset.pid);
        var val = actual * (parseFloat(row.dataset.preco) || 0);
        var l = row.dataset.linha || '', g = row.dataset.grupo || '', s = row.dataset.subgrupo || '';
        if (l) totLinha[l] = (totLinha[l] || 0) + actual;
        if (g) totGrupo[g] = (totGrupo[g] || 0) + actual;
        if (s) totSub[s]   = (totSub[s]   || 0) + actual;
        totProd[pid] = (totProd[pid] || 0) + actual;
        valorTotal += val;
        itens.push({ pid: pid, qtd: actual, val: val, linha: l, grupo: g, subgrupo: s });
    });
    var totCamp = {};
    Object.keys(_campProdIds).forEach(function(cod) {
        var soma = 0; _campProdIds[cod].forEach(function(pid) { soma += (totProd[pid] || 0); });
        totCamp[cod] = soma;
    });

    var ating = {}; // código -> mult atingido (>=1)
    function _marca(code, mult) { if (mult >= 1) ating[code] = Math.max(ating[code] || 0, mult); }
    // Legado: campanhas por quantidade (produto/linha/grupo/subgrupo), sem barra de progresso
    _campanhas.forEach(function(c) {
        if (c.quantidade <= 0) return;
        var qtdRef;
        if (c.produto_id !== null) qtdRef = (totCamp[c.codigo] !== undefined) ? totCamp[c.codigo] : 0;
        else if (c.linha)          qtdRef = totLinha[c.linha] || 0;
        else if (c.grupo)          qtdRef = totGrupo[c.grupo] || 0;
        else if (c.subgrupo)       qtdRef = totSub[c.subgrupo] || 0;
        else                       qtdRef = 0;
        if (qtdRef >= c.quantidade) _marca(c.codigo, Math.floor(qtdRef / c.quantidade));
    });
    // Novo modelo (condições E/OU, mínimo total) e valor-alvo legado
    Object.keys(_campTriggers).forEach(function(code) { _marca(code, _campMult(code, itens, valorTotal)); });

    var res = [];
    Object.keys(ating).forEach(function(code) {
        if (_campInfo[code]) res.push({ codigo: code, info: _campInfo[code], mult: ating[code] });
    });
    return res;
}

// Formata um valor monetário do bônus (sempre em R$/Network, como na tela de bonificação)
function _fmtBonusBRL(v) {
    return 'R$ ' + v.toLocaleString(_LOC, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}
// Monta as linhas (benefício + quanto poderá utilizar) de uma campanha atingida
function _beneficioCampanha(c) {
    var info = c.info, mult = c.mult || 1, linhas = [];
    if (info.tipo !== 'bonificacao') {
        var fxAt = info.faixas ? _campFaixaAtual[c.codigo] : null;
        if (fxAt) {
            linhas.push('<div class="small fw-semibold" style="color:#c8880a">' + T.descontoDe + ' ' + _campFmtPct(fxAt.pct) + '% (' + T.faixa + ' ' + fxAt.faixa + ')</div>');
            return linhas;
        }
        linhas.push('<div class="small fw-semibold" style="color:#c8880a">' + T.descontoDe + ' ' + info.pct + '%</div>');
        return linhas;
    }
    if (info.modo === 'selecionavel') {
        var lim   = (parseFloat(info.limiteBase) || 0) * mult;
        var limTxt = info.limiteTipo === 'valor' ? _fmtBonusBRL(lim) : (lim + ' ' + T.un);
        if ((info.nomes || []).length) {
            linhas.push('<div class="small" style="color:#c8880a">' + T.escolhaEntre + ' ' + info.nomes.join(', ') + '</div>');
        }
        linhas.push('<div class="small fw-bold text-success"><i class="bi bi-hand-index me-1"></i>' + T.podeEscolherAte + ' ' + limTxt + '</div>');
    } else {
        var totUn = 0;
        var brindes = (info.brindes || []).map(function(b) { var q = b.qtd * mult; totUn += q; return q + 'x ' + b.nome; });
        if (brindes.length) {
            linhas.push('<div class="small" style="color:#c8880a">' + T.brinde + ' ' + brindes.join(', ') + '</div>');
        }
        linhas.push('<div class="small fw-bold text-success"><i class="bi bi-gift-fill me-1"></i>' + T.voceRecebe + ' ' + totUn + ' ' + T.un + '</div>');
    }
    return linhas;
}

var _campanhaAvisoOnConfirm = null;
function mostrarAvisoCampanha(list, onConfirm) {
    var alvo    = document.getElementById('campanhaAvisoLista');
    var modalEl = document.getElementById('modalCampanhaAviso');
    if (!alvo || !modalEl) { onConfirm(); return; }
    alvo.innerHTML = list.map(function(c) {
        var icon = c.info.tipo === 'bonificacao' ? 'bi-gift-fill text-warning' : 'bi-percent text-success';
        return '<div class="d-flex gap-2 align-items-start py-2 border-bottom">'
            + '<i class="bi ' + icon + ' fs-5"></i>'
            + '<div class="flex-grow-1"><div class="fw-semibold">' + c.codigo + '</div>'
            + (c.info.gatilho ? '<div class="camp-obs my-1"><i class="bi bi-fire"></i><span>' + String(c.info.gatilho).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;') + '</span></div>' : '')
            + _beneficioCampanha(c).join('') + '</div></div>';
    }).join('');
    _campanhaAvisoOnConfirm = onConfirm;
    bootstrap.Modal.getOrCreateInstance(modalEl).show();
}
var _btnConfAviso = document.getElementById('btnConfirmarCampanhaAviso');
if (_btnConfAviso) {
    _btnConfAviso.addEventListener('click', function() {
        bootstrap.Modal.getOrCreateInstance(document.getElementById('modalCampanhaAviso')).hide();
        var f = _campanhaAvisoOnConfirm; _campanhaAvisoOnConfirm = null;
        if (typeof f === 'function') f();
    });
}

if (_modoMA || _ehExportacao) {
    // Modo MA e canal de Exportação: finaliza direto, sem selecionar forma de pagamento.
    // Exportação tem condição de pagamento fixa "A Vista".
    document.getElementById('btnFinalizarDireto').addEventListener('click', function() {
        var btn = this;
        var finalizar = function() {
            if (_ehExportacao) document.getElementById('formaPagamento').value = 'A Vista';
            _submeterPedido(btn);
        };
        var ating = campanhasAtingidas();
        if (ating.length > 0) mostrarAvisoCampanha(ating, finalizar);
        else finalizar();
    });
} else {
    // Resumo: o Pix (5%) incide sobre o valor total do pedido; o crédito é limitado à diferença (pedido − NF) menos o Pix.
    function _totalPedido() { return getItens().reduce(function(a,i){ return a+i.sub; }, 0); }
    // Detalhamento fiscal (NF) = Σ qtd × preço Network × (1 + IPI/100)
    function _nfPedido() { return getItens().reduce(function(a,i){ return a + (i.qtd * i.net * (1 + i.ipi/100)); }, 0); }
    // Diferença bruta (pedido − detalhamento fiscal), antes de descontar o Pix
    function _baseDif() { return Math.max(0, Math.round((_totalPedido() - _nfPedido()) * 100) / 100); }
    function _calcResumo() {
        var total   = _totalPedido();
        var baseDif = _baseDif();
        var chk     = document.getElementById('chkUsarCredito');
        var usar    = !!(chk && chk.checked && _creditoDisponivel > 0);
        var sel     = document.querySelector('input[name="pagamento_sel"]:checked');
        var isPix   = !!(sel && sel.value === 'Pix');

        // Desconto Pix: 5% sobre o valor total do pedido.
        var pix    = isPix ? Math.round(total * 0.05 * 100) / 100 : 0;
        // Limite de crédito = diferença (pedido − NF) MENOS o desconto Pix.
        var limite = Math.max(0, Math.round((baseDif - pix) * 100) / 100);
        var credito = usar ? Math.min(_creditoDisponivel, limite) : 0;
        return { total: total, baseDif: baseDif, limite: limite, credito: credito, pix: pix, liquido: Math.max(0, total - credito - pix) };
    }
    function atualizarAvisoCredito() {
        var chk = document.getElementById('chkUsarCredito');
        var box = document.getElementById('creditoAvisoBox');
        if (!chk || !box) return;
        if (!chk.checked) { box.style.display = 'none'; return; }
        var r = _calcResumo();
        var txt = '<strong>' + fmtBRL(r.credito) + '</strong> de crédito. ';
        if (r.pix > 0) txt += 'Desconto Pix: <strong>' + fmtBRL(r.pix) + '</strong>. ';
        txt += 'Total a pagar: <strong>' + fmtBRL(r.liquido) + '</strong>';
        document.getElementById('creditoValorTexto').innerHTML = txt;
        box.style.display = '';
    }
    function atualizarAvisoPix() {
        var r   = _calcResumo();
        var box = document.getElementById('pixDescInfo');
        if (box) {
            if (r.pix > 0) { document.getElementById('pixDescValor').textContent = fmtBRL(r.pix); box.style.display = ''; }
            else box.style.display = 'none';
        }
    }

    // Avançar para pagamento: abre o modal de seleção de forma de pagamento
    document.getElementById('btnAvancarPagamento').addEventListener('click', function() {
        bootstrap.Modal.getOrCreateInstance(document.getElementById('modalPagamento')).show();
    });

    // Destaca opção selecionada no modal
    document.getElementById('opcoesPagamento').addEventListener('change', function() {
        document.querySelectorAll('.pagto-card').forEach(function(card) {
            var radio = card.querySelector('input[type="radio"]');
            card.classList.toggle('pagto-selected', radio.checked);
        });
        document.getElementById('pagtoErro').style.display = 'none';
        atualizarAvisoPix();
        atualizarAvisoCredito();
    });

    // Limpa seleção ao fechar o modal pelo X ou Voltar
    document.getElementById('modalPagamento').addEventListener('hidden.bs.modal', function() {
        document.querySelectorAll('input[name="pagamento_sel"]').forEach(function(r) { r.checked = false; });
        document.querySelectorAll('.pagto-card').forEach(function(c) {
            c.classList.remove('pagto-selected');
        });
        document.getElementById('pagtoErro').style.display = 'none';
        var _pixBox = document.getElementById('pixDescInfo'); if (_pixBox) _pixBox.style.display = 'none';
        var _credBox = document.getElementById('creditoAvisoBox'); if (_credBox) _credBox.style.display = 'none';
    });

    document.getElementById('btnFinalizarPedido').addEventListener('click', function() {
        var sel = document.querySelector('input[name="pagamento_sel"]:checked');
        if (!sel) {
            document.getElementById('pagtoErro').style.display = '';
            return;
        }
        document.getElementById('formaPagamento').value = sel.value;

        // Validação do crédito no momento de finalizar — só agora a forma de pagamento (e portanto
        // o desconto Pix) é conhecida, e o limite de crédito desconta o Pix.
        var chk = document.getElementById('chkUsarCredito');
        if (chk && chk.checked && _creditoDisponivel > 0) {
            var r = _calcResumo();
            if (r.limite <= 0) {
                alert(_tfmt(T.credSemDif, { '%1': (r.pix > 0 ? T.credPixConsid : '') }));
                chk.checked = false;
                atualizarAvisoCredito();
                return;
            }
            if (_creditoDisponivel > r.limite + 0.001) {
                var resto = Math.round((_creditoDisponivel - r.limite) * 100) / 100;
                var ok = confirm(_tfmt(T.credConfirm, {
                    '%1': fmtBRL(_creditoDisponivel),
                    '%2': fmtBRL(r.limite),
                    '%3': (r.pix > 0 ? T.credJaPix : ''),
                    '%4': fmtBRL(resto)
                }));
                if (!ok) { return; }
            }
            document.getElementById('creditoAplicadoInput').value = r.credito.toFixed(2);
        }

        var btn = this;
        var ating = campanhasAtingidas();
        // Após escolher a forma de pagamento, avisa sobre a campanha atingida antes de fechar o pedido
        if (ating.length > 0) {
            var modalEl = document.getElementById('modalPagamento');
            modalEl.addEventListener('hidden.bs.modal', function _h() {
                modalEl.removeEventListener('hidden.bs.modal', _h);
                mostrarAvisoCampanha(ating, function() { _submeterPedido(btn); });
            });
            bootstrap.Modal.getOrCreateInstance(modalEl).hide();
            return;
        }
        document.getElementById('btnFecharModalPagto').disabled = true;
        _submeterPedido(btn);
    });

    // Toggle crédito: apenas atualiza o aviso; a validação do limite ocorre ao finalizar o pedido,
    // quando a forma de pagamento (e o desconto Pix) já está definida.
    var _chkCred = document.getElementById('chkUsarCredito');
    if (_chkCred) {
        _chkCred.addEventListener('change', atualizarAvisoCredito);
    }
}

var _preFill = <?= !empty($editarPedidos) ? json_encode(array_map(function($p) {
    return [
        'produto_id'        => (int)$p['produto_id'],
        'qtd'               => (int)$p['quantidade_total'],
        'desconto_campanha' => (float)($p['desconto_campanha'] ?? 0),
    ];
}, $editarPedidos)) : 'null' ?>;
if (_preFill) {
    _preFill.forEach(function(item) {
        var _row = document.querySelector('.produto-row[data-pid="' + item.produto_id + '"]');
        if (_row) {
            var _mult = parseFloat(_row.dataset.multiplo) || 1;
            var _vis  = _mult > 1 ? Math.round(item.qtd / _mult) : item.qtd;
            if (_vis < 1) _vis = 1;
            _row.querySelector('.qtd-visual').value          = _vis;
            _row.querySelector('.qtd-hidden').value          = item.qtd;
            _row.querySelector('.qtd-total-col').textContent = item.qtd;
            _row.dataset.campDesc   = item.desconto_campanha || 0;
            _row.dataset.campLocked = '1';
        }
    });
    if (_preFill.length > 0) {
        var _firstRow = document.querySelector('.produto-row[data-pid="' + _preFill[0].produto_id + '"]');
        if (_firstRow) {
            var _tab = _firstRow.dataset.tab;
            var _btn = document.querySelector('[data-bs-target="#pane-' + _tab + '"]');
            if (_btn) _btn.click();
            setTimeout(function() { _firstRow.scrollIntoView({ behavior: 'smooth', block: 'center' }); }, 200);
        }
    }
}
if (!_preFill) restaurarCarrinho();
recalcularTodas();
atualizar();

// Mede a altura do bloco fixo (campanhas + abas) p/ posicionar o cabeçalho da tabela logo abaixo
function ajustarOffsetSticky() {
    var el = document.querySelector('.pedido-sticky-top');
    document.documentElement.style.setProperty('--pedido-sticky-h', (el ? el.offsetHeight : 0) + 'px');
}
ajustarOffsetSticky();
window.addEventListener('load', ajustarOffsetSticky);
window.addEventListener('resize', ajustarOffsetSticky);
</script>
<?php require_once LAYOUT_PATH . '/footer.php'; ?>
