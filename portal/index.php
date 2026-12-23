<?php
// portal/index.php — Portal do Fornecedor: pedidos em aberto e histórico de entregas.
// Linhas da Programação COM PO das empresas (códigos SAP) do login. Fornecedor da linha:
// coluna programacao.fornecedor_sap; se vazia, o da BOM quando o componente tem um
// fornecedor só (ligado pelo "Nome na BOM" do cadastro de fornecedores).
require_once __DIR__ . '/auth_portal.php';
$sessao = portalExigirLogin($conn);
$usuario = $sessao['usuario'];
$empresas = $sessao['empresas'];

$aba = ($_GET['aba'] ?? '') === 'historico' ? 'historico' : 'aberto';
$empresaFiltro = (string) ($_GET['empresa'] ?? '');
if (!isset($empresas[$empresaFiltro])) {
    $empresaFiltro = '';
}
$busca = trim((string) ($_GET['busca'] ?? ''));
// Filtro de mês (AAAA-MM): Pedidos em aberto = pela Data; Finalizadas = pela data de recebimento
$mes = trim((string) ($_GET['mes'] ?? ''));
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $mes)) { $mes = ''; }
$saps = $empresaFiltro !== '' ? [$empresaFiltro] : array_map('strval', array_keys($empresas));
$hoje = new DateTimeImmutable('today', new DateTimeZone('America/Sao_Paulo'));

$linhas = [];
$grupos = [];
$avisosPendentes = [];
if ($saps) {
    $ph = implode(',', array_fill(0, count($saps), '?'));
    $cond = $aba === 'aberto'
        ? 'COALESCE(p.atendido, 0) = 0'
        : "COALESCE(p.atendido, 0) = 1 AND COALESCE(p.data_recebida, p.data) >= '" . $hoje->modify('-180 days')->format('Y-m-d') . "'";
    $params = $saps;
    $tipos = str_repeat('s', count($saps));
    $condBusca = '';
    if ($busca !== '') {
        $condBusca = " AND (UPPER(TRIM(p.po)) LIKE ? OR UPPER(TRIM(p.codigo_componente)) LIKE ? OR UPPER(COALESCE(bi.descricao, '')) LIKE ? OR UPPER(COALESCE(bi.pn, '')) LIKE ?)";
        $t = '%' . mb_strtoupper($busca, 'UTF-8') . '%';
        array_push($params, $t, $t, $t, $t);
        $tipos .= 'ssss';
    }
    if ($mes !== '') {
        $colMes = $aba === 'aberto' ? 'p.data' : 'COALESCE(p.data_recebida, p.data)';
        $condBusca .= " AND $colMes >= ? AND $colMes < ?";
        array_push($params, $mes . '-01', date('Y-m-d', strtotime($mes . '-01 +1 month')));
        $tipos .= 'ss';
    }
    $sql = "SELECT p.id, COALESCE(p.pedido_original_id, p.id) AS pedido_original, TRIM(p.po) AS po,
                   TRIM(COALESCE(p.planta, '')) AS planta, TRIM(p.codigo_componente) AS componente,
                   p.data, COALESCE(p.data_pedida, p.data) AS data_pedida,
                   p.quantidade, COALESCE(p.quantidade_pedida, p.quantidade) AS quantidade_pedida,
                   p.quantidade_recebida, p.data_recebida, p.preco, p.moeda,
                   COALESCE(NULLIF(TRIM(p.fornecedor_sap), ''), TRIM(fa.sap)) AS sap_linha,
                   bi.descricao, bi.pn, bi.comprador
            FROM programacao p
            LEFT JOIN (SELECT TRIM(codigo_componente) AS c, MAX(UPPER(TRIM(fornecedor))) AS f
                       FROM bomnova WHERE fornecedor IS NOT NULL AND TRIM(fornecedor) <> ''
                         AND TRIM(codigo_componente) NOT IN (SELECT TRIM(codigo_componente) FROM componente_fornecedor_alt WHERE codigo_componente IS NOT NULL)
                       GROUP BY TRIM(codigo_componente)
                       HAVING COUNT(DISTINCT UPPER(TRIM(fornecedor))) = 1) bu ON bu.c = TRIM(p.codigo_componente)
            LEFT JOIN fornecedores fa ON NULLIF(TRIM(p.fornecedor_sap), '') IS NULL AND UPPER(TRIM(fa.nome_bom)) = bu.f
            LEFT JOIN (SELECT TRIM(codigo_componente) AS c, MAX(NULLIF(TRIM(descricao), '')) AS descricao,
                              MAX(NULLIF(TRIM(pn), '')) AS pn,
                              GROUP_CONCAT(DISTINCT NULLIF(TRIM(comprador), '') SEPARATOR ', ') AS comprador
                       FROM bomnova GROUP BY TRIM(codigo_componente)) bi ON bi.c = TRIM(p.codigo_componente)
            WHERE TRIM(COALESCE(p.po, '')) <> '' AND $cond
              AND COALESCE(NULLIF(TRIM(p.fornecedor_sap), ''), TRIM(fa.sap)) IN ($ph) $condBusca
            ORDER BY " . ($aba === 'aberto' ? 'p.data, p.po, p.codigo_componente' : 'COALESCE(p.data_recebida, p.data) DESC, p.po') . "
            LIMIT 1000";
    $st = mysqli_prepare($conn, $sql);
    mysqli_stmt_bind_param($st, $tipos, ...$params);
    mysqli_stmt_execute($st);
    $linhas = mysqli_fetch_all(mysqli_stmt_get_result($st), MYSQLI_ASSOC);
    mysqli_stmt_close($st);

    // Resumo do pedido original (todas as entregas do grupo, abertas e fechadas)
    $idsGrupo = array_values(array_unique(array_map(fn($l) => (int) $l['pedido_original'], $linhas)));
    foreach (array_chunk($idsGrupo, 500) as $bloco) {
        $phG = implode(',', array_fill(0, count($bloco), '?'));
        $st = mysqli_prepare($conn, "SELECT COALESCE(pedido_original_id, id) AS g, COUNT(*) AS n,
                SUM(CASE WHEN COALESCE(atendido, 0) = 1 OR COALESCE(quantidade_recebida, 0) > 0
                         THEN COALESCE(NULLIF(quantidade_recebida, 0), quantidade) ELSE 0 END) AS entregue
            FROM programacao WHERE COALESCE(pedido_original_id, id) IN ($phG) GROUP BY COALESCE(pedido_original_id, id)");
        mysqli_stmt_bind_param($st, str_repeat('i', count($bloco)), ...$bloco);
        mysqli_stmt_execute($st);
        foreach (mysqli_fetch_all(mysqli_stmt_get_result($st), MYSQLI_ASSOC) as $g) {
            $grupos[(int) $g['g']] = $g;
        }
        mysqli_stmt_close($st);
    }

    // Linhas com aviso de entrega aguardando a Yapp
    $idsLinhas = array_map(fn($l) => (int) $l['id'], $linhas);
    foreach (array_chunk($idsLinhas, 500) as $bloco) {
        $phA = implode(',', array_fill(0, count($bloco), '?'));
        $st = mysqli_prepare($conn, "SELECT i.programacao_id, a.nf_numero, SUM(i.quantidade) AS q
            FROM portal_aviso_item i JOIN portal_aviso a ON a.id = i.aviso_id
            WHERE a.status = 'pendente' AND i.programacao_id IN ($phA)
            GROUP BY i.programacao_id, a.nf_numero");
        mysqli_stmt_bind_param($st, str_repeat('i', count($bloco)), ...$bloco);
        mysqli_stmt_execute($st);
        foreach (mysqli_fetch_all(mysqli_stmt_get_result($st), MYSQLI_ASSOC) as $a) {
            $avisosPendentes[(int) $a['programacao_id']][] = 'NF ' . $a['nf_numero'] . ' · ' . pnum($a['q']);
        }
        mysqli_stmt_close($st);
    }
    // Pedidos em aberto: some a linha já entregue (recebido = quantidade da linha, ou nada mais
    // a entregar do pedido) que não tem aviso aguardando a Yapp. Ela só falta ser finalizada
    // (Atendido) pelo comprador e vai pra aba Entregas finalizadas.
    if ($aba === 'aberto') {
        $linhas = array_values(array_filter($linhas, function ($l) use ($grupos, $avisosPendentes) {
            if (!empty($avisosPendentes[(int) $l['id']])) { return true; }
            $g = $grupos[(int) $l['pedido_original']] ?? ['entregue' => 0];
            $saldo = (float) $l['quantidade_pedida'] - (float) $g['entregue'];
            $recebido = (float) ($l['quantidade_recebida'] ?? 0);
            $linhaEntregue = $recebido > 0 && $recebido >= (float) $l['quantidade'] - 0.0001;
            return !($saldo <= 0.0001 || $linhaEntregue);
        }));
    }
}
$variasEmpresas = count($empresas) > 1;
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Portal do Fornecedor | Yapp</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        body { background: #f5f8fb; }
        .topo { background: #14213d; color: #fff; }
        .topo img { height: 34px; background: #fff; border-radius: 6px; padding: 2px 6px; }
        /* Larguras fixas por coluna (colgroup): espaço distribuído, sem vãos enormes */
        .tabela { table-layout: fixed; width: 100%; }
        .tabela td, .tabela th { white-space: nowrap; vertical-align: middle; font-size: .88rem; padding: .55rem .75rem; overflow: hidden; text-overflow: ellipsis; }
        .tabela td.desc { white-space: normal; }
        .num { text-align: right; }
        /* Cabeçalho e conteúdo centralizados na coluna (Descrição fica à esquerda) */
        .tabela th, .tabela td, .tabela .num { text-align: center; }
        .tabela th.th-desc, .tabela td.desc { text-align: left; }
        .grupo { font-size: .72rem; color: #6c7a89; }
    </style>
</head>
<body>
    <header class="topo py-3 mb-4">
        <div class="container-fluid px-4 d-flex flex-wrap align-items-center justify-content-between gap-2">
            <div class="d-flex align-items-center gap-3">
                <img src="/assets/logo_yapp.jpeg" alt="Yapp">
                <div>
                    <div class="small text-white-50 text-uppercase">Portal do Fornecedor</div>
                    <div class="fw-bold"><?php echo ph(implode(' · ', array_map(fn($e) => $e['company'], $empresas)) ?: 'Sem empresa liberada'); ?></div>
                </div>
            </div>
            <div class="small">
                <?php echo ph($usuario['nome']); ?> · <a class="link-light" href="logout.php">Sair</a>
            </div>
        </div>
    </header>

    <main class="container-fluid px-4 pb-5">
        <?php if (!$empresas): ?>
            <div class="alert alert-warning">Seu login ainda não tem nenhuma empresa liberada. Fale com o comprador da Yapp.</div>
        <?php else: ?>
        <div class="d-flex flex-wrap align-items-end justify-content-between gap-3 mb-3">
            <ul class="nav nav-pills">
                <li class="nav-item"><a class="nav-link <?php echo $aba === 'aberto' ? 'active' : ''; ?>" href="?aba=aberto&amp;empresa=<?php echo urlencode($empresaFiltro); ?>">Pedidos em aberto</a></li>
                <li class="nav-item"><a class="nav-link <?php echo $aba === 'historico' ? 'active' : ''; ?>" href="?aba=historico&amp;empresa=<?php echo urlencode($empresaFiltro); ?>">Entregas finalizadas (180 dias)</a></li>
            </ul>
            <form method="GET" class="d-flex flex-wrap gap-2 align-items-end">
                <input type="hidden" name="aba" value="<?php echo ph($aba); ?>">
                <?php if ($variasEmpresas): ?>
                    <select name="empresa" class="form-select form-select-sm" style="width:auto">
                        <option value="">Todas as empresas</option>
                        <?php foreach ($empresas as $sap => $e): ?><option value="<?php echo ph($sap); ?>" <?php echo $empresaFiltro === (string) $sap ? 'selected' : ''; ?>><?php echo ph($e['company']); ?></option><?php endforeach; ?>
                    </select>
                <?php endif; ?>
                <input type="month" name="mes" value="<?php echo ph($mes); ?>" class="form-control form-control-sm" style="width:auto" title="Mês (Pedidos em aberto: pela Data · Finalizadas: pela data de recebimento). Vazio = todos" onchange="this.form.submit()">
                <input name="busca" value="<?php echo ph($busca); ?>" class="form-control form-control-sm" placeholder="PO, componente, PN ou descrição" style="width:260px">
                <button class="btn btn-sm btn-primary">Buscar</button>
                <?php if ($aba === 'aberto' && is_file(__DIR__ . '/entrega.php')): ?>
                    <a class="btn btn-sm btn-success" href="entrega.php" title="Enviar o XML da NF e informar a entrega">📄 Informar entrega (XML)</a>
                <?php endif; ?>
            </form>
        </div>

        <div class="card border-0 shadow-sm">
            <div class="table-responsive">
                <table class="table table-sm table-hover mb-0 tabela">
                    <colgroup>
                        <?php if ($variasEmpresas): ?><col style="width:11%"><?php endif; ?>
                        <col style="width:13%"><!-- PO -->
                        <col style="width:10%"><!-- Componente -->
                        <col style="width:10%"><!-- PN -->
                        <col style="width:25%"><!-- Descrição -->
                        <col style="width:8%"><!-- Planta -->
                        <col style="width:8%"><!-- Quantidade -->
                        <col style="width:8%"><!-- Saldo / Recebido -->
                        <col style="width:8%"><!-- Data -->
                        <?php if ($aba === 'aberto'): ?><col style="width:10%"><!-- Aviso --><?php endif; ?>
                    </colgroup>
                    <thead class="table-light">
                        <tr>
                            <?php if ($variasEmpresas): ?><th>Empresa</th><?php endif; ?>
                            <th>PO</th>
                            <th>Componente Yapp</th>
                            <th>PN</th>
                            <th class="th-desc">Descrição</th>
                            <th class="text-center">Planta</th>
                            <th class="num" title="Quantidade do pedido original">Quantidade</th>
                            <?php if ($aba === 'aberto'): ?>
                                <th class="num" title="Quanto falta entregar do pedido">Saldo</th>
                                <th class="text-center">Data</th>
                            <?php else: ?>
                                <th class="num">Recebido</th>
                                <th class="text-center">Recebido em</th>
                            <?php endif; ?>
                            <?php if ($aba === 'aberto'): ?><th>Aviso enviado</th><?php endif; ?>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if (!$linhas): ?>
                        <tr><td colspan="14" class="text-center text-muted py-4"><?php echo $aba === 'aberto' ? 'Nenhum pedido em aberto.' : 'Nenhuma entrega finalizada nos últimos 180 dias.'; ?></td></tr>
                    <?php endif; ?>
                    <?php foreach ($linhas as $l):
                        $g = $grupos[(int) $l['pedido_original']] ?? ['n' => 1, 'entregue' => 0];
                        $recebido = (float) ($l['quantidade_recebida'] ?? 0);
                        // Quantidade = pedido original; Saldo = quanto falta do pedido (original − já entregue no grupo)
                        $saldo = max(0.0, (float) $l['quantidade_pedida'] - (float) $g['entregue']);
                        $atrasada = $aba === 'aberto' && $l['data'] < $hoje->format('Y-m-d'); ?>
                        <tr>
                            <?php if ($variasEmpresas): ?><td><?php echo ph($empresas[(string) $l['sap_linha']]['company'] ?? $l['sap_linha']); ?></td><?php endif; ?>
                            <td><?php echo ph($l['po']); ?></td>
                            <td><strong><?php echo ph($l['componente']); ?></strong></td>
                            <td><?php echo ph($l['pn'] ?: '—'); ?></td>
                            <td class="desc"><?php echo ph($l['descricao'] ?: '—'); ?></td>
                            <td class="text-center"><?php echo ph($l['planta'] ?: '—'); ?></td>
                            <td class="num"><?php echo pnum($l['quantidade_pedida']); ?></td>
                            <?php if ($aba === 'aberto'): ?>
                                <td class="num fw-bold"><?php echo pnum($saldo); ?><?php if ((int) $g['n'] > 1 || $recebido > 0): ?><div class="grupo">entregue <?php echo pnum($g['entregue']); ?></div><?php endif; ?></td>
                                <td class="text-center <?php echo $atrasada ? 'text-danger fw-bold' : ''; ?>"><?php echo pdata($l['data']); ?><?php if ($atrasada): ?><div class="grupo text-danger">atrasada</div><?php endif; ?></td>
                            <?php else: ?>
                                <td class="num"><?php echo pnum($recebido > 0 ? $recebido : $l['quantidade']); ?></td>
                                <td class="text-center"><?php echo pdata($l['data_recebida'] ?: $l['data']); ?></td>
                            <?php endif; ?>
                            <?php if ($aba === 'aberto'): ?>
                                <td class="small"><?php echo !empty($avisosPendentes[(int) $l['id']]) ? '<span class="badge bg-warning-subtle text-dark border">⏳ ' . ph(implode(' | ', $avisosPendentes[(int) $l['id']])) . '</span>' : ''; ?></td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <p class="text-muted small mt-2"><?php echo count($linhas); ?> linha(s)<?php echo count($linhas) >= 1000 ? ' — mostrando as 1.000 primeiras, use a busca' : ''; ?>. ⏳ = entrega já informada, aguardando confirmação da Yapp.</p>
        <?php endif; ?>
    </main>
</body>
</html>
