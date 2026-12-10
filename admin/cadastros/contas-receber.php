<?php
// Tela do Comercial descontinuada: existe uma única tela por assunto, a do Financeiro
// (docs/cadastros/contas-comercial-spec.md#destino). Nada é lido nem gravado aqui.
require_once __DIR__ . '/../../config.php';
$qs = ($_SERVER['QUERY_STRING'] ?? '') !== '' ? '?' . $_SERVER['QUERY_STRING'] : '';
header('Location: ' . BASE_URL . '/admin/financeiro/contas-receber.php' . $qs, true, 303);
exit;
