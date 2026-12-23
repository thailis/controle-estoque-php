<?php
// portal_avisos.php — Avisos de entrega enviados pelos fornecedores no Portal.
// Aprovar = igual ao "Confirmar entrega": Quantidade Recebida = quantidade da NF e Data
// Recebida = data de entrega informada. Entrega parcial com "Sim, haverá restante": a linha
// fica com a quantidade entregue e é criada uma linha NOVA com o saldo na data da previsão
// (mesma PO, processo, planta, preço e pedido original). Com "Não": só grava o recebido.
// Depois o comprador confere e finaliza (Atendido) na Programação, como hoje.
require_once 'conexao.php';
require_once 'auth.php';
exigirLogin();

function ha(mixed $v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
}
function na(mixed $v, int $d = 0): string
{
    return number_format((float) $v, $d, ',', '.');
}
function da(?string $d): string
{
    return $d ? date('d/m/Y', strtotime(substr($d, 0, 10))) : '—';
}

$temOrigem = (bool) mysqli_query($conn, "SHOW COLUMNS FROM programacao LIKE 'origem'")->num_rows;
$quem = mb_substr(trim(nomeUsuarioLogado()), 0, 100);
$agora = (new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d H:i:s');

// XML original da NF (download)
if (isset($_GET['xml'])) {
    $idX = (int) $_GET['xml'];
    $st = mysqli_prepare($conn, "SELECT nf_chave, nf_numero, xml FROM portal_aviso WHERE id = ?");
    mysqli_stmt_bind_param($st, 'i', $idX);
    mysqli_stmt_execute($st);
    $lx = mysqli_fetch_assoc(mysqli_stmt_get_result($st));
    mysqli_stmt_close($st);
    if (!$lx) { http_response_code(404); exit('Não encontrado.'); }
    header('Content-Type: application/xml; charset=UTF-8');
    header('Content-Disposition: attachment; filename="NF-' . preg_replace('/\W/', '', (string) ($lx['nf_chave'] ?: $lx['nf_numero'])) . '.xml"');
    echo $lx['xml'];
    exit;
}

$msg = null;
$erro = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    exigirComprador();
    $idA = (int) ($_POST['id'] ?? 0);
    $acao = (string) ($_POST['acao'] ?? '');
    mysqli_begin_transaction($conn);
    try {
        $statusEsperado = $acao === 'estornar' ? 'aprovado' : 'pendente';
        $st = mysqli_prepare($conn, "SELECT * FROM portal_aviso WHERE id = ? AND status = ? FOR UPDATE");
        mysqli_stmt_bind_param($st, 'is', $idA, $statusEsperado);
        mysqli_stmt_execute($st);
        $aviso = mysqli_fetch_assoc(mysqli_stmt_get_result($st));
        mysqli_stmt_close($st);
        if (!$aviso) {
            throw new RuntimeException('Aviso não encontrado ou já analisado.');
        }
        if (ehProducao()) {
            $st = mysqli_prepare($conn, "SELECT DISTINCT TRIM(p.codigo_componente) AS c FROM portal_aviso_item i
                JOIN programacao p ON p.id = i.programacao_id WHERE i.aviso_id = ?");
            mysqli_stmt_bind_param($st, 'i', $idA);
            mysqli_stmt_execute($st);
            foreach (mysqli_fetch_all(mysqli_stmt_get_result($st), MYSQLI_ASSOC) as $cProd) {
                if (!componenteLiberadoCompradorBom((string) $cProd['c'])) {
                    throw new RuntimeException(mensagemCompradorBom((string) $cProd['c']));
                }
            }
            mysqli_stmt_close($st);
        }
        if ($acao === 'recusar') {
            $motivo = mb_substr(trim((string) ($_POST['motivo'] ?? '')), 0, 255);
            if ($motivo === '') {
                throw new RuntimeException('Informe o motivo da recusa (o fornecedor vê).');
            }
            $st = mysqli_prepare($conn, "UPDATE portal_aviso SET status = 'recusado', motivo_recusa = ?, analisado_por = ?, analisado_em = ? WHERE id = ?");
            mysqli_stmt_bind_param($st, 'sssi', $motivo, $quem, $agora, $idA);
            mysqli_stmt_execute($st);
            mysqli_stmt_close($st);
            $msg = 'NF ' . $aviso['nf_numero'] . ' recusada. Nada mudou na Programação.';
        } elseif ($acao === 'aprovar') {
            // Itens agrupados por linha da Programação
            $st = mysqli_prepare($conn, "SELECT programacao_id, SUM(quantidade) AS q, MAX(havera_restante) AS rest, MAX(previsao_restante) AS prev
                FROM portal_aviso_item WHERE aviso_id = ? GROUP BY programacao_id");
            mysqli_stmt_bind_param($st, 'i', $idA);
            mysqli_stmt_execute($st);
            $porLinha = mysqli_fetch_all(mysqli_stmt_get_result($st), MYSQLI_ASSOC);
            mysqli_stmt_close($st);
            $stLinha = mysqli_prepare($conn, "SELECT * FROM programacao WHERE id = ? FOR UPDATE");
            // CORREÇÃO: no UPDATE o banco aplica as atribuições da esquerda pra direita e cada uma
            // já enxerga o valor NOVO das anteriores. Antes "quantidade = recebido" vinha primeiro e
            // quantidade_pedida = COALESCE(quantidade_pedida, quantidade) gravava o RECEBIDO como
            // quantidade pedida. Agora os campos do pedido original são gravados antes.
            // fornecedor_sap vazio ('') também conta como sem fornecedor.
            $stUpParcial = mysqli_prepare($conn, "UPDATE programacao SET pedido_original_id = COALESCE(pedido_original_id, id), data_pedida = COALESCE(data_pedida, data),
                quantidade_pedida = COALESCE(quantidade_pedida, quantidade), quantidade = ?, quantidade_recebida = ?, data_recebida = ?,
                fornecedor_sap = COALESCE(NULLIF(TRIM(fornecedor_sap), ''), ?) WHERE id = ?");
            $stUpRecebido = mysqli_prepare($conn, "UPDATE programacao SET pedido_original_id = COALESCE(pedido_original_id, id), data_pedida = COALESCE(data_pedida, data),
                quantidade_pedida = COALESCE(quantidade_pedida, quantidade), quantidade_recebida = ?, data_recebida = ?,
                fornecedor_sap = COALESCE(NULLIF(TRIM(fornecedor_sap), ''), ?) WHERE id = ?");
            $stNova = mysqli_prepare($conn, "INSERT INTO programacao (codigo_componente, po, processo, data, quantidade, preco, moeda, planta,
                pedido_original_id, data_pedida, quantidade_pedida, fornecedor_sap) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $stItemRest = mysqli_prepare($conn, "UPDATE portal_aviso_item SET linha_restante_id = ? WHERE aviso_id = ? AND programacao_id = ?");
            $criadas = 0;
            foreach ($porLinha as $pl) {
                $idL = (int) $pl['programacao_id'];
                mysqli_stmt_bind_param($stLinha, 'i', $idL);
                mysqli_stmt_execute($stLinha);
                $l = mysqli_fetch_assoc(mysqli_stmt_get_result($stLinha));
                if (!$l) {
                    throw new RuntimeException('A linha ' . $idL . ' não existe mais na Programação.');
                }
                if ((int) ($l['atendido'] ?? 0) === 1) {
                    throw new RuntimeException('A linha do ' . $l['codigo_componente'] . ' (PO ' . $l['po'] . ') já está Atendida — recuse este aviso ou ajuste na Programação.');
                }
                $entregue = (float) $pl['q'];
                $recebidoAntes = (float) ($l['quantidade_recebida'] ?? 0);
                $saldoAntes = (float) $l['quantidade'] - $recebidoAntes;
                $novoRecebido = round($recebidoAntes + $entregue, 4);
                $sapLinha = (string) $aviso['fornecedor_sap'];
                $dataEnt = (string) $aviso['data_entrega'];
                if ($entregue < $saldoAntes - 0.0001 && (int) $pl['rest'] === 1 && !empty($pl['prev'])) {
                    // Parcial com restante: a linha fica com o entregue; o saldo vai para uma linha nova
                    mysqli_stmt_bind_param($stUpParcial, 'ddssi', $novoRecebido, $novoRecebido, $dataEnt, $sapLinha, $idL);
                    mysqli_stmt_execute($stUpParcial);
                    $resto = round($saldoAntes - $entregue, 4);
                    $orig = (int) ($l['pedido_original_id'] ?: $l['id']);
                    $dataPed = (string) ($l['data_pedida'] ?: $l['data']);
                    $qtdPed = (float) ($l['quantidade_pedida'] ?: $l['quantidade']);
                    $preco = $l['preco'] !== null ? (float) $l['preco'] : null;
                    $prev = (string) $pl['prev'];
                    mysqli_stmt_bind_param($stNova, 'ssssddssisds', $l['codigo_componente'], $l['po'], $l['processo'], $prev, $resto, $preco,
                        $l['moeda'], $l['planta'], $orig, $dataPed, $qtdPed, $sapLinha);
                    mysqli_stmt_execute($stNova);
                    $novaId = (int) mysqli_stmt_insert_id($stNova);
                    if ($novaId > 0 && $temOrigem) {
                        mysqli_query($conn, "UPDATE programacao SET origem = 'portal' WHERE id = " . $novaId);
                    }
                    mysqli_stmt_bind_param($stItemRest, 'iii', $novaId, $idA, $idL);
                    mysqli_stmt_execute($stItemRest);
                    $criadas++;
                } elseif ($entregue < $saldoAntes - 0.0001 && $pl['rest'] !== null && (int) $pl['rest'] === 0) {
                    // Parcial com "Não, não haverá restante": FECHA o saldo da linha (quantidade =
                    // recebido). Ela sai das opções do portal e o fornecedor não consegue mandar outra
                    // NF pra ela. Quantidade e data PEDIDAS ficam guardadas (quantidade_pedida / data_pedida).
                    mysqli_stmt_bind_param($stUpParcial, 'ddssi', $novoRecebido, $novoRecebido, $dataEnt, $sapLinha, $idL);
                    mysqli_stmt_execute($stUpParcial);
                } else {
                    // Completa ou acima do saldo
                    mysqli_stmt_bind_param($stUpRecebido, 'dssi', $novoRecebido, $dataEnt, $sapLinha, $idL);
                    mysqli_stmt_execute($stUpRecebido);
                }
            }
            $st = mysqli_prepare($conn, "UPDATE portal_aviso SET status = 'aprovado', analisado_por = ?, analisado_em = ? WHERE id = ?");
            mysqli_stmt_bind_param($st, 'ssi', $quem, $agora, $idA);
            mysqli_stmt_execute($st);
            mysqli_stmt_close($st);
            $msg = 'NF ' . $aviso['nf_numero'] . ' aprovada: Quantidade/Data Recebida preenchidas em ' . count($porLinha) . ' linha(s)'
                . ($criadas ? ', ' . $criadas . ' linha(s) de restante criada(s)' : '') . '. Confira e finalize na Programação.';
        } elseif ($acao === 'estornar') {
            // Desfaz a aprovação (ex.: NF cancelada): tira o recebido da NF das linhas, devolve o
            // saldo da linha de restante pra linha original e exclui o restante. Linha Atendida
            // (já no estoque) ou restante que já teve recebimento: bloqueia — ajustar à mão.
            $motivo = mb_substr(trim((string) ($_POST['motivo'] ?? '')), 0, 255);
            if ($motivo === '') {
                throw new RuntimeException('Informe o motivo do estorno (o fornecedor vê).');
            }
            $st = mysqli_prepare($conn, "SELECT programacao_id, SUM(quantidade) AS q, MAX(linha_restante_id) AS rest_id
                FROM portal_aviso_item WHERE aviso_id = ? GROUP BY programacao_id");
            mysqli_stmt_bind_param($st, 'i', $idA);
            mysqli_stmt_execute($st);
            $porLinha = mysqli_fetch_all(mysqli_stmt_get_result($st), MYSQLI_ASSOC);
            mysqli_stmt_close($st);
            $stLinha = mysqli_prepare($conn, "SELECT * FROM programacao WHERE id = ? FOR UPDATE");
            $plano = [];
            foreach ($porLinha as $pl) {
                $idL = (int) $pl['programacao_id'];
                mysqli_stmt_bind_param($stLinha, 'i', $idL);
                mysqli_stmt_execute($stLinha);
                $l = mysqli_fetch_assoc(mysqli_stmt_get_result($stLinha));
                if (!$l) {
                    throw new RuntimeException('A linha ' . $idL . ' não existe mais na Programação — ajuste à mão.');
                }
                if ((int) ($l['atendido'] ?? 0) === 1) {
                    throw new RuntimeException('A linha do ' . $l['codigo_componente'] . ' (PO ' . $l['po'] . ') já está Atendida (no estoque). Um Administrador precisa voltar ela para Pendente na Programação; depois estorne.');
                }
                $resto = null;
                $idRest = (int) ($pl['rest_id'] ?? 0);
                if ($idRest > 0) {
                    mysqli_stmt_bind_param($stLinha, 'i', $idRest);
                    mysqli_stmt_execute($stLinha);
                    $resto = mysqli_fetch_assoc(mysqli_stmt_get_result($stLinha)) ?: null;
                    if ($resto && ((int) ($resto['atendido'] ?? 0) === 1 || (float) ($resto['quantidade_recebida'] ?? 0) > 0)) {
                        throw new RuntimeException('A linha de restante do ' . $l['codigo_componente'] . ' (PO ' . $l['po'] . ') já teve recebimento — ajuste à mão na Programação.');
                    }
                }
                $plano[] = [$l, (float) $pl['q'], $resto];
            }
            $stZera = mysqli_prepare($conn, "UPDATE programacao SET quantidade = ?, quantidade_recebida = NULL, data_recebida = NULL WHERE id = ?");
            $stRec = mysqli_prepare($conn, "UPDATE programacao SET quantidade = ?, quantidade_recebida = ? WHERE id = ?");
            $stDel = mysqli_prepare($conn, "DELETE FROM programacao WHERE id = ? AND COALESCE(atendido, 0) = 0");
            $excluidas = 0;
            foreach ($plano as [$l, $q, $resto]) {
                $idL = (int) $l['id'];
                $novaQtd = round((float) $l['quantidade'] + ($resto ? (float) $resto['quantidade'] : 0), 4);
                $novoRec = round((float) ($l['quantidade_recebida'] ?? 0) - $q, 4);
                if ($novoRec <= 0.0001) {
                    mysqli_stmt_bind_param($stZera, 'di', $novaQtd, $idL);
                    mysqli_stmt_execute($stZera);
                } else {
                    mysqli_stmt_bind_param($stRec, 'ddi', $novaQtd, $novoRec, $idL);
                    mysqli_stmt_execute($stRec);
                }
                if ($resto) {
                    $idRest = (int) $resto['id'];
                    mysqli_stmt_bind_param($stDel, 'i', $idRest);
                    mysqli_stmt_execute($stDel);
                    $excluidas += mysqli_stmt_affected_rows($stDel) > 0 ? 1 : 0;
                }
            }
            $st = mysqli_prepare($conn, "UPDATE portal_aviso SET status = 'cancelado', motivo_recusa = ?, analisado_por = ?, analisado_em = ? WHERE id = ?");
            mysqli_stmt_bind_param($st, 'sssi', $motivo, $quem, $agora, $idA);
            mysqli_stmt_execute($st);
            mysqli_stmt_close($st);
            $msg = 'NF ' . $aviso['nf_numero'] . ' estornada: recebido retirado de ' . count($plano) . ' linha(s)'
                . ($excluidas ? ', ' . $excluidas . ' linha(s) de restante excluída(s) (saldo voltou pra linha original)' : '') . '. O fornecedor vê como Cancelado.';
        }
        mysqli_commit($conn);
    } catch (Throwable $e) {
        mysqli_rollback($conn);
        $erro = $e instanceof RuntimeException ? $e->getMessage() : 'Erro ao gravar: ' . $e->getMessage();
        if (!$e instanceof RuntimeException) { error_log('portal_avisos: ' . $e->getMessage()); }
    }
    if ($erro === null) {
        header('Location: portal_avisos.php?msg=' . urlencode((string) $msg));
        exit;
    }
}
if (isset($_GET['msg']) && $_GET['msg'] !== '') { $msg = (string) $_GET['msg']; }

$filtro = in_array($_GET['status'] ?? '', ['aprovado', 'recusado', 'cancelado'], true) ? $_GET['status'] : 'pendente';
$avisos = [];
$itens = [];
$st = mysqli_prepare($conn, "SELECT a.*, f.company, u.nome AS usuario_nome FROM portal_aviso a
    LEFT JOIN fornecedores f ON TRIM(f.sap) = a.fornecedor_sap LEFT JOIN portal_usuario u ON u.id = a.usuario_id
    WHERE a.status = ? ORDER BY a.id " . ($filtro === 'pendente' ? 'ASC' : 'DESC LIMIT 100'));
mysqli_stmt_bind_param($st, 's', $filtro);
mysqli_stmt_execute($st);
$avisos = mysqli_fetch_all(mysqli_stmt_get_result($st), MYSQLI_ASSOC);
mysqli_stmt_close($st);
if ($avisos) {
    $ids = array_map(fn($a) => (int) $a['id'], $avisos);
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $st = mysqli_prepare($conn, "SELECT i.*, p.po, p.codigo_componente, p.planta, p.data, p.quantidade AS qtd_linha, p.quantidade_recebida, COALESCE(p.atendido, 0) AS atendido
        FROM portal_aviso_item i LEFT JOIN programacao p ON p.id = i.programacao_id WHERE i.aviso_id IN ($ph) ORDER BY i.aviso_id, i.nf_item, i.id");
    mysqli_stmt_bind_param($st, str_repeat('i', count($ids)), ...$ids);
    mysqli_stmt_execute($st);
    foreach (mysqli_fetch_all(mysqli_stmt_get_result($st), MYSQLI_ASSOC) as $i) { $itens[(int) $i['aviso_id']][] = $i; }
    mysqli_stmt_close($st);
}
$contagem = [];
$res = mysqli_query($conn, "SELECT status, COUNT(*) AS n FROM portal_aviso GROUP BY status");
while ($res && ($c = mysqli_fetch_assoc($res))) { $contagem[$c['status']] = (int) $c['n']; }
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Avisos de entrega (Portal)</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="assets/dashboard.css" rel="stylesheet">
    <style>
        .dashboard-container { max-width: 98vw !important; }
        .aviso { background: #fff; border: 1px solid #dfe6ee; border-radius: 12px; padding: 14px 16px; margin-bottom: 16px; }
        .aviso td, .aviso th { font-size: .85rem; vertical-align: middle; }
    </style>
</head>
<body>
    <header class="topbar">
        <div class="container-fluid dashboard-container d-flex flex-wrap align-items-center justify-content-between gap-3">
            <div>
                <span class="eyebrow">Supply Chain • Portal do Fornecedor</span>
                <h1>Avisos de entrega</h1>
                <p class="mb-0">NFs informadas pelos fornecedores — aprovar preenche o recebido na Programação</p>
            </div>
            <nav class="d-flex flex-wrap gap-2">
                <a class="btn btn-light btn-sm" href="index.php">🏠 Dashboard</a>
                <a class="btn btn-outline-light btn-sm" href="programacao.php">Programação</a>
                <?php if (ehAdministrador()): ?><a class="btn btn-outline-light btn-sm" href="portal_usuarios.php">Logins do portal</a><?php endif; ?>
                <?php $nAvisosPortal = (int) ($contagem['pendente'] ?? 0); ?>
                <a class="btn btn-sm <?php echo $nAvisosPortal > 0 ? 'btn-warning fw-bold' : 'btn-outline-light'; ?>" href="/portal/" target="_blank" title="Abrir o Portal do Fornecedor (nova aba)">🔔 Portal<?php echo $nAvisosPortal > 0 ? ' (' . $nAvisosPortal . ')' : ''; ?></a>
            </nav>
        </div>
    </header>
    <main class="container-fluid dashboard-container py-4">
        <?php if ($msg): ?><div class="alert alert-success py-2"><?php echo ha($msg); ?></div><?php endif; ?>
        <?php if ($erro): ?><div class="alert alert-danger py-2">❌ <?php echo ha($erro); ?></div><?php endif; ?>
        <div class="btn-group mb-3">
            <?php foreach (['pendente' => '⏳ Aguardando', 'aprovado' => '✅ Aprovados', 'recusado' => '❌ Recusados', 'cancelado' => '🚫 Cancelados'] as $s => $rot): ?>
                <a class="btn btn-sm <?php echo $filtro === $s ? 'btn-dark' : 'btn-outline-dark'; ?>" href="?status=<?php echo $s; ?>"><?php echo $rot; ?> (<?php echo (int) ($contagem[$s] ?? 0); ?>)</a>
            <?php endforeach; ?>
        </div>
        <?php if (!$avisos): ?><p class="text-muted">Nenhum aviso <?php echo $filtro === 'pendente' ? 'aguardando' : $filtro; ?>.</p><?php endif; ?>

        <?php foreach ($avisos as $a): $idA = (int) $a['id'];
            $podeAgir = ehComprador();
            if ($podeAgir && ehProducao()) {
                foreach ($itens[$idA] ?? [] as $iChk) {
                    if (!componenteLiberadoCompradorBom((string) ($iChk['codigo_componente'] ?? ''))) { $podeAgir = false; break; }
                }
            } ?>
            <section class="aviso">
                <div class="d-flex flex-wrap justify-content-between gap-2 mb-2">
                    <div>
                        <strong><?php echo ha($a['company'] ?: $a['fornecedor_sap']); ?></strong> · NF <strong><?php echo ha($a['nf_numero'] . '/' . $a['nf_serie']); ?></strong>
                        · emissão <?php echo da($a['nf_emissao']); ?> · <strong>entrega <?php echo da($a['data_entrega']); ?></strong>
                        <div class="small text-muted">Enviado por <?php echo ha($a['usuario_nome'] ?: '—'); ?> em <?php echo ha(date('d/m/Y H:i', strtotime($a['enviado_em']))); ?>
                            · <a href="?xml=<?php echo $idA; ?>">baixar XML</a>
                            <?php if ($a['analisado_por']): ?> · analisado por <?php echo ha($a['analisado_por']); ?> em <?php echo ha(date('d/m/Y H:i', strtotime($a['analisado_em']))); ?><?php endif; ?>
                            <?php if ($a['motivo_recusa']): ?> · motivo: <?php echo ha($a['motivo_recusa']); ?><?php endif; ?></div>
                    </div>
                    <?php if ($filtro === 'pendente' && ehComprador() && !$podeAgir): ?>
                        <span class="badge bg-light text-dark border align-self-start" title="<?php echo ha(mensagemCompradorBom()); ?>">🔒 Só consulta: tem item de outro comprador</span>
                    <?php endif; ?>
                    <?php if ($filtro === 'pendente' && $podeAgir): ?>
                        <div class="d-flex flex-wrap gap-2 align-items-start">
                            <form method="POST" onsubmit="return confirm('Aprovar a NF <?php echo ha($a['nf_numero']); ?>? Preenche Quantidade e Data Recebida na Programação (e cria as linhas de restante).');">
                                <input type="hidden" name="id" value="<?php echo $idA; ?>"><input type="hidden" name="acao" value="aprovar">
                                <button class="btn btn-success btn-sm">✅ Aprovar</button>
                            </form>
                            <form method="POST" class="d-flex gap-1">
                                <input type="hidden" name="id" value="<?php echo $idA; ?>"><input type="hidden" name="acao" value="recusar">
                                <input name="motivo" class="form-control form-control-sm" placeholder="motivo da recusa" required style="width:220px">
                                <button class="btn btn-outline-danger btn-sm">Recusar</button>
                            </form>
                        </div>
                    <?php endif; ?>
                    <?php if ($filtro === 'aprovado' && $podeAgir): ?>
                        <form method="POST" class="d-flex gap-1 align-items-start" onsubmit="return confirm('Estornar a NF <?php echo ha($a['nf_numero']); ?>? Tira o recebido dela da Programação e exclui as linhas de restante criadas (se ainda não tiveram recebimento). Linha já Atendida bloqueia.');">
                            <input type="hidden" name="id" value="<?php echo $idA; ?>"><input type="hidden" name="acao" value="estornar">
                            <input name="motivo" class="form-control form-control-sm" placeholder="motivo (ex.: NF cancelada)" required style="width:220px">
                            <button class="btn btn-outline-danger btn-sm" title="Desfaz a aprovação (ex.: NF cancelada)">↩️ Estornar</button>
                        </form>
                    <?php endif; ?>
                </div>
                <?php if ($a['alertas']): ?><div class="alert alert-warning py-1 px-2 small mb-2">⚠️ <?php echo ha($a['alertas']); ?></div><?php endif; ?>
                <div class="table-responsive">
                    <table class="table table-sm mb-0">
                        <thead class="table-light"><tr><th>Item NF</th><th>Na NF</th><th class="text-end">Qtd NF</th><th class="text-end">Valor un.</th><th>Linha do pedido</th><th class="text-end">Qtd linha</th><th class="text-end">Já recebido</th><th>Data linha</th><th>Restante</th></tr></thead>
                        <tbody>
                        <?php foreach ($itens[$idA] ?? [] as $i): ?>
                            <tr>
                                <td><?php echo (int) $i['nf_item']; ?></td>
                                <td class="small"><?php echo ha($i['codigo_nf'] . ' · ' . $i['descricao_nf']); ?><?php if ($i['xped']): ?><div class="text-muted">pedido na NF: <?php echo ha($i['xped']); ?></div><?php endif; ?></td>
                                <td class="text-end fw-bold"><?php echo na($i['quantidade'], 2); ?> <?php echo ha($i['unidade']); ?></td>
                                <td class="text-end"><?php echo na($i['valor_unitario'], 4); ?></td>
                                <td><?php if ($i['codigo_componente'] !== null): ?><strong><?php echo ha($i['codigo_componente']); ?></strong> · PO <?php echo ha($i['po']); ?> · <?php echo ha($i['planta'] ?: '—'); ?><?php if ((int) $i['atendido'] === 1): ?> <span class="badge bg-secondary">Atendida</span><?php endif; ?><?php else: ?><span class="text-danger">linha <?php echo (int) $i['programacao_id']; ?> não existe mais</span><?php endif; ?></td>
                                <td class="text-end"><?php echo na($i['qtd_linha']); ?></td>
                                <td class="text-end"><?php echo $i['quantidade_recebida'] !== null ? na($i['quantidade_recebida']) : '—'; ?></td>
                                <td><?php echo da($i['data']); ?></td>
                                <td class="small"><?php
                                    if ($i['havera_restante'] === null) { echo 'entrega completa'; }
                                    elseif ((int) $i['havera_restante'] === 1) { echo 'Sim, previsão ' . da($i['previsao_restante']) . ($i['linha_restante_id'] ? ' (linha ' . (int) $i['linha_restante_id'] . ')' : ''); }
                                    else { echo 'Não — finaliza com o entregue'; } ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        <?php endforeach; ?>
    </main>
</body>
</html>
