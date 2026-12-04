<?php
// excesso.php — Controle (excesso e obsolescência) + Fim de projeto
//
// 1) FIM DE PROJETO (tabela projeto_fim): projeto da BOM + data de término. Vale no MRP
//    inteiro (ver condicaoFimProjetoSql / carregarFimProjetoComponentes em mrp_calculo.php):
//    demanda do EDI depois do fim é ignorada e componente só de projetos encerrados não
//    tem compra com chegada depois do fim.
// 2) LISTA: componente com estoque e
//    - OBSOLETO: nenhuma demanda pendente no EDI (já descontado o que é depois do fim);
//    - EXCESSO: estoque acima da demanda dos próximos 6 meses (cobertura > 6 meses);
//    - SOBRA NO FIM: projeto(s) com fim cadastrado e estoque + programação em aberto
//      maior que o consumo até o fim — é o que vai ficar parado.
//    Valor = quantidade × Net Price da BOM (na moeda da BOM).
require_once 'conexao.php';
require_once __DIR__ . '/mrp_calculo.php';
require_once 'substituicoes.php';
require_once 'auth.php';
exigirLogin();

const EXCESSO_MESES = 6;

function hx(mixed $v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
}
function nx($v, int $d = 0): string
{
    return number_format((float) $v, $d, ',', '.');
}

$tabelaFimOk = tabelaTemColunaMrp($conn, 'projeto_fim', 'data_fim');
$tabelaNotaOk = tabelaTemColunaMrp($conn, 'componente_nota', 'tipo');

// ---------- Encerrar nota (volta o estoque do defeito / volta a sugerir compra) ----------
if ($tabelaNotaOk && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'encerrar_nota_controle') {
    exigirComprador();
    $codNota = trim((string) ($_POST['codigo'] ?? ''));
    $idNota = (int) ($_POST['id'] ?? 0);
    $voltaQs = (string) ($_POST['voltar'] ?? '');
    $autor = mb_substr(trim(nomeUsuarioLogado()), 0, 100);
    $agoraSp = (new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d H:i:s');
    $stmtN = mysqli_prepare($conn, "UPDATE componente_nota SET ativo = 0, encerrado_em = ?, encerrado_por = ? WHERE id = ? AND TRIM(codigo_componente) = ?");
    mysqli_stmt_bind_param($stmtN, 'ssis', $agoraSp, $autor, $idNota, $codNota);
    mysqli_stmt_execute($stmtN);
    mysqli_stmt_close($stmtN);
    header('Location: excesso.php' . ($voltaQs !== '' ? '?' . $voltaQs : '') . '#c-' . rawurlencode($codNota));
    exit;
}

// ---------- Nota do componente direto da lista (mesma tabela das Notas do Detalhe) ----------
if ($tabelaNotaOk && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'salvar_nota_controle') {
    exigirComprador();
    $codNota = trim((string) ($_POST['codigo'] ?? ''));
    $voltaQs = (string) ($_POST['voltar'] ?? '');
    $volta = 'excesso.php' . ($voltaQs !== '' ? '?' . $voltaQs : '');
    $tipoNota = (string) ($_POST['tipo_nota'] ?? 'nota');
    if (!in_array($tipoNota, ['nota', 'defeito', 'parado'], true)) { $tipoNota = 'nota'; }
    $txtNota = mb_substr(trim((string) ($_POST['texto'] ?? '')), 0, 2000);
    $qtdTxt = str_replace(['.', ','], ['', '.'], trim((string) ($_POST['quantidade'] ?? '')));
    $qtdNota = $tipoNota === 'defeito' && is_numeric($qtdTxt) ? (float) $qtdTxt : null;
    if ($codNota === '' || $txtNota === '' || ($tipoNota === 'defeito' && ($qtdNota === null || $qtdNota <= 0))) {
        header('Location: ' . $volta . (str_contains($volta, '?') ? '&' : '?') . 'nota=erro#c-' . rawurlencode($codNota));
        exit;
    }
    $autor = mb_substr(trim(nomeUsuarioLogado()), 0, 100);
    $agoraSp = (new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d H:i:s');
    $plNull = null;
    $stmtN = mysqli_prepare($conn, "INSERT INTO componente_nota (codigo_componente, planta, tipo, quantidade, texto, criado_por, criado_em, ativo) VALUES (?, ?, ?, ?, ?, ?, ?, 1)");
    mysqli_stmt_bind_param($stmtN, 'sssdsss', $codNota, $plNull, $tipoNota, $qtdNota, $txtNota, $autor, $agoraSp);
    mysqli_stmt_execute($stmtN);
    mysqli_stmt_close($stmtN);
    header('Location: ' . $volta . '#c-' . rawurlencode($codNota));
    exit;
}

// ---------- Fim de projeto: salvar / excluir ----------
if ($tabelaFimOk && $_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['acao'] ?? '', ['salvar_fim', 'excluir_fim'], true)) {
    exigirComprador();
    $proj = trim(preg_replace('/\s+/', ' ', (string) ($_POST['projeto'] ?? '')));
    if ($_POST['acao'] === 'salvar_fim') {
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', (string) ($_POST['data_fim'] ?? ''));
        if ($proj === '' || !$dt) {
            header('Location: excesso.php?fim=erro');
            exit;
        }
        $d = $dt->format('Y-m-d');
        // Grava com o nome exato da BOM (se bater sem diferença de maiúscula/minúscula)
        $stmtNome = mysqli_prepare($conn, "SELECT TRIM(projeto) AS p FROM bomnova WHERE UPPER(TRIM(projeto)) = UPPER(?) LIMIT 1");
        mysqli_stmt_bind_param($stmtNome, 's', $proj);
        mysqli_stmt_execute($stmtNome);
        $proj = (string) (mysqli_fetch_assoc(mysqli_stmt_get_result($stmtNome))['p'] ?? $proj);
        mysqli_stmt_close($stmtNome);
        $stmt = mysqli_prepare($conn, "DELETE FROM projeto_fim WHERE UPPER(TRIM(projeto)) = UPPER(?)");
        mysqli_stmt_bind_param($stmt, 's', $proj);
        mysqli_stmt_execute($stmt);
        $stmt = mysqli_prepare($conn, "INSERT INTO projeto_fim (projeto, data_fim) VALUES (?, ?)");
        mysqli_stmt_bind_param($stmt, 'ss', $proj, $d);
        mysqli_stmt_execute($stmt);
        header('Location: excesso.php?fim=ok');
    } else {
        $stmt = mysqli_prepare($conn, "DELETE FROM projeto_fim WHERE UPPER(TRIM(projeto)) = UPPER(?)");
        mysqli_stmt_bind_param($stmt, 's', $proj);
        mysqli_stmt_execute($stmt);
        header('Location: excesso.php?fim=excluido');
    }
    exit;
}

$hoje = new DateTimeImmutable('today');
$limite6 = $hoje->modify('+' . EXCESSO_MESES . ' months')->format('Y-m-d');
$tipoFiltro = (string) ($_GET['tipo'] ?? 'todos');
if (!in_array($tipoFiltro, ['todos', 'obsoleto', 'excesso', 'sobra_fim', 'com_nota'], true)) { $tipoFiltro = 'todos'; }
$busca = trim((string) ($_GET['busca'] ?? ''));
$fornFiltro = trim((string) ($_GET['fornecedor'] ?? ''));

$erro = null;
$linhas = [];
$comp = [];
$projetosBom = [];
$fins = [];
$fornecedoresLista = [];
try {
    // Projetos da BOM (com nº de componentes) e fins cadastrados
    $res = mysqli_query($conn, "SELECT TRIM(projeto) AS projeto, COUNT(DISTINCT TRIM(codigo_componente)) AS n FROM bomnova
        WHERE projeto IS NOT NULL AND TRIM(projeto) <> '' AND (mrp IS NULL OR UPPER(TRIM(mrp)) <> 'N') GROUP BY TRIM(projeto) ORDER BY projeto");
    while ($res && ($l = mysqli_fetch_assoc($res))) { $projetosBom[mb_strtoupper($l['projeto'], 'UTF-8')] = $l; }
    if ($tabelaFimOk) {
        $res = mysqli_query($conn, "SELECT TRIM(projeto) AS projeto, data_fim FROM projeto_fim ORDER BY data_fim, projeto");
        while ($res && ($l = mysqli_fetch_assoc($res))) { $fins[] = $l; }
    }

    // Componentes (MRP ≠ N) com fornecedor, projetos e preço
    $res = mysqli_query($conn, "SELECT TRIM(codigo_componente) AS c,
            MAX(COALESCE(NULLIF(TRIM(descricao), ''), '')) AS descricao,
            GROUP_CONCAT(DISTINCT NULLIF(TRIM(fornecedor), '') ORDER BY TRIM(fornecedor) SEPARATOR ', ') AS fornecedores,
            GROUP_CONCAT(DISTINCT NULLIF(TRIM(projeto), '') ORDER BY TRIM(projeto) SEPARATOR ', ') AS projetos,
            MAX(CAST(NULLIF(REPLACE(TRIM(net_price), ',', '.'), '') AS DECIMAL(20,6))) AS preco,
            MAX(COALESCE(NULLIF(TRIM(moeda), ''), '')) AS moeda,
            MAX(COALESCE(NULLIF(TRIM(um), ''), '')) AS um
        FROM bomnova
        WHERE codigo_componente IS NOT NULL AND TRIM(codigo_componente) <> '' AND (mrp IS NULL OR UPPER(TRIM(mrp)) <> 'N')
        GROUP BY TRIM(codigo_componente)");
    $comp = [];
    while ($res && ($l = mysqli_fetch_assoc($res))) { $comp[(string) $l['c']] = $l; }
    foreach ($comp as $l) {
        foreach (array_map('trim', explode(',', (string) $l['fornecedores'])) as $f) { if ($f !== '') { $fornecedoresLista[$f] = true; } }
    }
    $fornecedoresLista = array_keys($fornecedoresLista);
    sort($fornecedoresLista);

    // Estoque, programação em aberto e demanda (todas as plantas)
    $estoque = [];
    $res = mysqli_query($conn, "SELECT TRIM(codigo_componente) AS c, SUM(COALESCE(CAST(estoque AS DECIMAL(18,4)), 0)) AS q FROM estoque WHERE codigo_componente IS NOT NULL GROUP BY TRIM(codigo_componente)");
    while ($res && ($l = mysqli_fetch_assoc($res))) { $estoque[(string) $l['c']] = (float) $l['q']; }
    $prog = [];
    $res = mysqli_query($conn, "SELECT TRIM(codigo_componente) AS c, SUM(COALESCE(quantidade_recebida, quantidade)) AS q FROM programacao WHERE (atendido = 0 OR atendido IS NULL) GROUP BY TRIM(codigo_componente)");
    while ($res && ($l = mysqli_fetch_assoc($res))) { $prog[(string) $l['c']] = (float) $l['q']; }
    $condPlanta = condicaoPlantaEdiBomSql($conn);
    $condFim = condicaoFimProjetoSql($conn);
    $stmt = mysqli_prepare($conn, "SELECT TRIM(b.codigo_componente) AS c,
            SUM(COALESCE(CAST(e.quantidade AS DECIMAL(18,4)), 0) * COALESCE(CAST(NULLIF(REPLACE(TRIM(b.consumo), ',', '.'), '') AS DECIMAL(18,6)), 0)) AS total,
            SUM(CASE WHEN e.data_inicio <= ? THEN COALESCE(CAST(e.quantidade AS DECIMAL(18,4)), 0) * COALESCE(CAST(NULLIF(REPLACE(TRIM(b.consumo), ',', '.'), '') AS DECIMAL(18,6)), 0) ELSE 0 END) AS seis,
            MAX(e.data_inicio) AS ultima
        FROM bomnova b
        JOIN edi e ON TRIM(b.material) = TRIM(e.material){$condPlanta}{$condFim}
        WHERE (b.mrp IS NULL OR UPPER(TRIM(b.mrp)) <> 'N') AND (e.atendido = 0 OR e.atendido IS NULL)
        GROUP BY TRIM(b.codigo_componente)");
    mysqli_stmt_bind_param($stmt, 's', $limite6);
    mysqli_stmt_execute($stmt);
    $dem = [];
    $r = mysqli_stmt_get_result($stmt);
    while ($l = mysqli_fetch_assoc($r)) { $dem[(string) $l['c']] = $l; }
    mysqli_stmt_close($stmt);

    $notas = carregarNotasComponentes($conn);
    $fimComp = carregarFimProjetoComponentes($conn);

    // Substituição: o código antigo é consumido pelo novo → soma no novo e sai da lista
    $subs = carregarSubstituicoes($conn);
    foreach (array_keys($comp) as $c) {
        $c = (string) $c;
        if (codigoSubstitutoFinal($subs, $c) !== null) { continue; }
        $est = $estoque[$c] ?? 0.0;
        $pr = $prog[$c] ?? 0.0;
        $antigos = codigosAntigosDe($subs, $c);
        foreach ($antigos as $a) { $est += $estoque[$a] ?? 0.0; $pr += $prog[$a] ?? 0.0; }
        $defeito = (float) ($notas[$c]['defeito'] ?? 0);
        $est -= $defeito; // defeito fica fora (está nas Notas do componente)
        $demTotal = (float) ($dem[$c]['total'] ?? 0);
        $dem6 = (float) ($dem[$c]['seis'] ?? 0);
        $fim = $fimComp[$c] ?? null;
        $tipos = [];
        $qtdParada = 0.0;
        if ($est > 0.0001 && $demTotal <= 0.0001) {
            $tipos[] = 'obsoleto';
            $qtdParada = $est;
        } elseif ($est > $dem6 + 0.0001 && $est > 0.0001) {
            $tipos[] = 'excesso';
            $qtdParada = $est - $dem6;
        }
        $sobraFim = $fim !== null ? $est + $pr - $demTotal : 0.0;
        if ($fim !== null && $sobraFim > 0.0001) { $tipos[] = 'sobra_fim'; }
        if (!empty($notas[$c]['notas'])) { $tipos[] = 'com_nota'; } // nota ativa: sempre aparece (pra ver/encerrar)
        if (empty($tipos)) { continue; }
        if ($tipoFiltro !== 'todos' && !in_array($tipoFiltro, $tipos, true)) { continue; }
        $info = $comp[$c];
        if ($busca !== '' && stripos($c . ' ' . $info['descricao'], $busca) === false) { continue; }
        if ($fornFiltro !== '' && !in_array($fornFiltro, array_map('trim', explode(',', (string) $info['fornecedores'])), true)) { continue; }
        $mediaMes = $dem6 / EXCESSO_MESES;
        $preco = $info['preco'] !== null ? (float) $info['preco'] : null;
        $linhas[] = [
            'codigo' => $c, 'descricao' => $info['descricao'], 'fornecedores' => $info['fornecedores'], 'projetos' => $info['projetos'],
            'um' => $info['um'], 'moeda' => $info['moeda'] ?: '—', 'preco' => $preco,
            'estoque' => $est, 'defeito' => $defeito, 'programado' => $pr, 'dem_total' => $demTotal, 'dem6' => $dem6,
            'ultima' => $dem[$c]['ultima'] ?? null,
            'cobertura' => $mediaMes > 0 ? $est / $mediaMes : null,
            'tipos' => $tipos, 'qtd_parada' => $qtdParada, 'valor_parado' => $preco !== null ? $qtdParada * $preco : null,
            'fim' => $fim, 'sobra_fim' => $sobraFim, 'valor_sobra' => $preco !== null && $sobraFim > 0 ? $sobraFim * $preco : null,
            'antigos' => $antigos, 'parado' => !empty($notas[$c]['parado']),
            'notas' => $notas[$c]['notas'] ?? [],
        ];
    }
    usort($linhas, fn($a, $b) => [max($b['valor_parado'] ?? 0, $b['valor_sobra'] ?? 0), $a['codigo']] <=> [max($a['valor_parado'] ?? 0, $a['valor_sobra'] ?? 0), $b['codigo']]);
} catch (Throwable $e) {
    error_log('excesso.php: ' . $e->getMessage());
    $erro = 'Não foi possível carregar os dados.';
}

// Totais por moeda
$totais = [];
$contagem = ['obsoleto' => 0, 'excesso' => 0, 'sobra_fim' => 0, 'com_nota' => 0];
foreach ($linhas as $l) {
    foreach ($l['tipos'] as $t) { $contagem[$t]++; }
    $totais[$l['moeda']]['parado'] = ($totais[$l['moeda']]['parado'] ?? 0) + (float) ($l['valor_parado'] ?? 0);
    $totais[$l['moeda']]['sobra'] = ($totais[$l['moeda']]['sobra'] ?? 0) + (float) ($l['valor_sobra'] ?? 0);
}

if (($_GET['exportar'] ?? '') === 'csv' && $erro === null) {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="controle-estoque-parado-' . date('Y-m-d') . '.csv"');
    echo "\xEF\xBB\xBF";
    $o = fopen('php://output', 'w');
    fputcsv($o, ['Componente', 'Descricao', 'Fornecedor', 'Projeto', 'Tipo', 'Estoque', 'Defeito', 'A chegar', 'Demanda 6 meses', 'Demanda total EDI', 'Cobertura (meses)', 'Qtd parada', 'Moeda', 'Net price', 'Valor parado', 'Fim projeto', 'Notas'], ';', '"', '');
    foreach ($linhas as $l) {
        fputcsv($o, [$l['codigo'], $l['descricao'], $l['fornecedores'], $l['projetos'], implode(' + ', $l['tipos']), nx($l['estoque']), nx($l['defeito']), nx($l['programado']), nx($l['dem6']), nx($l['dem_total']),
            $l['cobertura'] !== null ? nx($l['cobertura'], 1) : 'sem demanda', nx($l['qtd_parada']), $l['moeda'], $l['preco'] !== null ? nx($l['preco'], 4) : '', $l['valor_parado'] !== null ? nx($l['valor_parado'], 2) : '',
            $l['fim'] ? date('d/m/Y', strtotime($l['fim'])) : '', implode(' | ', array_map(fn($n) => $n['tipo'] . ': ' . $n['texto'], $l['notas']))], ';', '"', '');
    }
    fclose($o);
    exit;
}
$rotTipo = ['obsoleto' => ['Obsoleto', 'danger', 'Estoque sem nenhuma demanda pendente no EDI'], 'excesso' => ['Excesso', 'warning', 'Estoque acima da demanda dos próximos ' . EXCESSO_MESES . ' meses'], 'sobra_fim' => ['Sobra no fim', 'secondary', 'Vai sobrar no fim do projeto (estoque + a chegar − consumo até o fim)'], 'com_nota' => ['Com nota', 'info', 'Tem nota ativa (Nota / Defeito / Parado)']];
$qsBase = $_GET;
unset($qsBase['fim'], $qsBase['nota']);
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Controle</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="assets/dashboard.css" rel="stylesheet">
    <style>
        .dashboard-container { max-width: 98vw !important; }
        /* Colunas mais juntas (menos espaço lateral) */
        .tabela-exc td, .tabela-exc th { white-space: nowrap; vertical-align: middle; font-size: .8rem; padding: 6px 8px !important; }
        .tabela-exc th { font-size: .74rem; }
        /* Texto longo vira "..." e aparece inteiro passando o mouse */
        .tabela-exc td.desc { max-width: 220px; overflow: hidden; text-overflow: ellipsis; }
        .tabela-exc td.forn { max-width: 130px; overflow: hidden; text-overflow: ellipsis; }
        .tabela-exc td.proj { max-width: 180px; overflow: hidden; text-overflow: ellipsis; }
        .tabela-exc td.col-nota-tipo { min-width: 120px; }
        .tabela-exc td.col-nota { min-width: 280px; max-width: 360px; white-space: normal; }
        .tabela-exc .nota-ativa { max-width: 360px; margin-bottom: 2px; white-space: normal; }
    </style>
</head>
<body>
    <header class="topbar">
        <div class="container-fluid dashboard-container d-flex flex-wrap align-items-center justify-content-between gap-3">
            <div>
                <span class="eyebrow">Supply Chain • Estoque parado</span>
                <h1>Controle</h1>
                <p class="mb-0">O que está parado hoje, o que vai sobrar no fim dos projetos e quanto vale</p>
            </div>
            <nav class="d-flex flex-wrap gap-2">
                <a class="btn btn-light btn-sm" href="index.php">🏠 Dashboard</a>
                <a class="btn btn-outline-light btn-sm" href="planejamento_compras.php">Planejamento de compras</a>
                <a class="btn btn-outline-light btn-sm" href="estoque.php">Estoque</a>
                <a class="btn btn-outline-light btn-sm" href="bomnova.php">BOM</a>
            </nav>
        </div>
    </header>

    <main class="container-fluid dashboard-container py-4">
        <?php if ($erro): ?><div class="alert alert-danger"><?php echo hx($erro); ?></div><?php endif; ?>
        <?php if (($_GET['nota'] ?? '') === 'erro'): ?><div class="alert alert-danger py-2">Escreva a nota (e a quantidade, se for Defeito).</div><?php endif; ?>
        <?php if (($_GET['fim'] ?? '') === 'ok'): ?><div class="alert alert-success py-2">✅ Fim de projeto salvo — já vale no Planejamento, Dashboard, Detalhe e Evolução.</div><?php endif; ?>
        <?php if (($_GET['fim'] ?? '') === 'erro'): ?><div class="alert alert-danger py-2">Escolha o projeto e a data de fim.</div><?php endif; ?>
        <?php if (($_GET['fim'] ?? '') === 'excluido'): ?><div class="alert alert-secondary py-2">Fim de projeto excluído.</div><?php endif; ?>

        <section class="table-card mb-4">
            <div class="table-toolbar">
                <div>
                    <span class="eyebrow text-primary">Fim de projeto</span>
                    <h2>Término dos projetos</h2>
                    <p>Depois da data de fim, a demanda do EDI daquele projeto não conta mais. Componente usado só em projetos encerrados não recebe compra com chegada depois do fim.</p>
                </div>
            </div>
            <?php if (!$tabelaFimOk): ?>
                <div class="alert alert-warning mx-3">A tabela <code>projeto_fim</code> ainda não foi criada no banco.</div>
            <?php else: ?>
            <form method="POST" class="row g-2 align-items-end px-3 pb-3">
                <input type="hidden" name="acao" value="salvar_fim">
                <div class="col-12 col-md-4">
                    <label class="form-label small mb-1">Projeto (da BOM)</label>
                    <input type="text" name="projeto" list="lista-projetos" class="form-control form-control-sm" required>
                    <datalist id="lista-projetos"><?php foreach ($projetosBom as $p): ?><option value="<?php echo hx($p['projeto']); ?>"><?php endforeach; ?></datalist>
                </div>
                <div class="col-6 col-md-2">
                    <label class="form-label small mb-1">Data de fim</label>
                    <input type="date" name="data_fim" class="form-control form-control-sm" required>
                </div>
                <div class="col-6 col-md-2 d-grid">
                    <button class="btn btn-primary btn-sm" type="submit">Salvar</button>
                </div>
            </form>
            <div class="table-responsive">
                <table class="table table-sm mb-0">
                    <thead><tr><th>Projeto</th><th class="text-center">Fim</th><th class="text-center">Componentes na BOM</th><th class="text-center">Situação</th><th></th></tr></thead>
                    <tbody>
                    <?php if (empty($fins)): ?>
                        <tr><td colspan="5" class="text-muted">Nenhum fim de projeto cadastrado.</td></tr>
                    <?php else: foreach ($fins as $f): $pb = $projetosBom[mb_strtoupper($f['projeto'], 'UTF-8')] ?? null; $passou = $f['data_fim'] <= $hoje->format('Y-m-d'); ?>
                        <tr>
                            <td><strong><?php echo hx($f['projeto']); ?></strong><?php if (!$pb): ?> <span class="badge bg-warning-subtle text-dark border" title="Nenhuma linha da BOM com esse projeto — confira o nome">não está na BOM</span><?php endif; ?></td>
                            <td class="text-center"><?php echo hx(date('d/m/Y', strtotime($f['data_fim']))); ?></td>
                            <td class="text-center"><?php echo $pb ? (int) $pb['n'] : '—'; ?></td>
                            <td class="text-center"><?php echo $passou ? '<span class="badge bg-secondary">encerrado</span>' : '<span class="badge bg-success-subtle text-dark border">termina em ' . (int) $hoje->diff(new DateTimeImmutable($f['data_fim']))->days . ' dias</span>'; ?></td>
                            <td>
                                <form method="POST" class="m-0" onsubmit="return confirm('Excluir o fim do projeto <?php echo hx($f['projeto']); ?>? A demanda depois da data volta a contar.');">
                                    <input type="hidden" name="acao" value="excluir_fim">
                                    <input type="hidden" name="projeto" value="<?php echo hx($f['projeto']); ?>">
                                    <button class="btn btn-outline-danger btn-sm" type="submit">✕</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </section>


        <?php if ($tabelaNotaOk): ?>
        <section class="table-card mb-4">
            <div class="table-toolbar">
                <div>
                    <span class="eyebrow text-primary">Nota de qualquer componente</span>
                    <h2>Nova nota</h2>
                    <p>Pra componente que não aparece na lista abaixo. Defeito tira a quantidade do estoque do MRP; Parado não sugere compra (o consumo continua contando).</p>
                </div>
            </div>
            <form method="POST" class="row g-2 align-items-end px-3 pb-3" id="form-nota-nova">
                <input type="hidden" name="acao" value="salvar_nota_controle">
                <input type="hidden" name="voltar" value="<?php echo hx(http_build_query(array_merge($qsBase, ['tipo' => 'com_nota']))); ?>">
                <div class="col-6 col-md-2">
                    <label class="form-label small mb-1">Componente</label>
                    <input type="text" name="codigo" list="lista-comp-nota" class="form-control form-control-sm" required>
                    <datalist id="lista-comp-nota"><?php foreach ($comp as $cL => $iL): ?><option value="<?php echo hx($cL); ?>"><?php echo hx($iL['descricao']); ?></option><?php endforeach; ?></datalist>
                </div>
                <div class="col-6 col-md-2">
                    <label class="form-label small mb-1">Tipo</label>
                    <select name="tipo_nota" class="form-select form-select-sm js-tipo-nota" form="form-nota-nova">
                        <option value="nota">📝 Nota</option>
                        <option value="defeito">⚠ Defeito</option>
                        <option value="parado">⏸ Parado</option>
                    </select>
                </div>
                <div class="col-4 col-md-1">
                    <label class="form-label small mb-1">Qtd</label>
                    <input type="text" name="quantidade" class="form-control form-control-sm js-qtd-nota" inputmode="decimal">
                </div>
                <div class="col-8 col-md">
                    <label class="form-label small mb-1">Nota</label>
                    <input type="text" name="texto" maxlength="2000" class="form-control form-control-sm" required>
                </div>
                <div class="col-12 col-md-auto d-grid">
                    <button class="btn btn-primary btn-sm" type="submit">Salvar nota</button>
                </div>
            </form>
        </section>
        <?php endif; ?>

        <section class="table-card">
            <div class="table-toolbar">
                <div>
                    <span class="eyebrow text-primary">Lista</span>
                    <h2><?php echo count($linhas); ?> componente(s)</h2>
                    <p>Ordenado pelo maior valor. Estoque já sem o que está em Defeito (Notas). Demanda = EDI pendente × consumo da BOM, sem o que é depois do fim do projeto.</p>
                </div>
                <div class="d-flex gap-2">
                    <form method="GET" class="d-flex gap-2">
                        <select class="form-select form-select-sm" name="tipo" title="Tipo">
                            <option value="todos">Tipo: todos</option>
                            <?php foreach ($rotTipo as $t => $rt): ?><option value="<?php echo hx($t); ?>" <?php echo $tipoFiltro === $t ? 'selected' : ''; ?>><?php echo hx($rt[0]); ?> (<?php echo (int) $contagem[$t]; ?>)</option><?php endforeach; ?>
                        </select>
                        <input class="form-control form-control-sm" name="busca" value="<?php echo hx($busca); ?>" placeholder="Código ou descrição">
                        <select class="form-select form-select-sm" name="fornecedor">
                            <option value="">Fornecedor: todos</option>
                            <?php foreach ($fornecedoresLista as $f): ?><option value="<?php echo hx($f); ?>" <?php echo $fornFiltro === $f ? 'selected' : ''; ?>><?php echo hx($f); ?></option><?php endforeach; ?>
                        </select>
                        <button class="btn btn-primary btn-sm" type="submit">Filtrar</button>
                    </form>
                    <a class="btn btn-outline-primary btn-sm" href="?<?php echo hx(http_build_query(array_merge($qsBase, ['exportar' => 'csv']))); ?>">Exportar CSV</a>
                </div>
            </div>
            <div class="table-responsive">
                <table class="table tabela-exc align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Tipo</th><th>Código</th><th>Descrição</th><th>Fornecedor</th><th>Projeto</th>
                            <th class="text-end">Estoque</th><th class="text-end" title="Programação em aberto (ainda vai chegar)">A chegar</th>
                            <th class="text-end">Demanda <?php echo EXCESSO_MESES; ?>m</th><th class="text-end" title="Estoque ÷ média mensal da demanda dos próximos <?php echo EXCESSO_MESES; ?> meses">Cobertura</th>
                            <th class="text-end" title="Obsoleto: todo o estoque. Excesso: estoque − demanda <?php echo EXCESSO_MESES; ?> meses">Qtd parada</th>
                            <th class="text-end">Net price</th><th class="text-end">Valor parado</th>
                            <th class="text-center">Fim projeto</th><th title="Nota do componente (a mesma do Detalhe)">Tipo nota</th><th>Nota</th><th></th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($linhas)): ?>
                        <tr><td colspan="17" class="empty-state">Nada parado com esse filtro.</td></tr>
                    <?php else: foreach ($linhas as $l): ?>
                        <tr id="c-<?php echo hx($l['codigo']); ?>">
                            <td><?php foreach ($l['tipos'] as $t): ?><span class="badge bg-<?php echo hx($rotTipo[$t][1]); ?> me-1" title="<?php echo hx($rotTipo[$t][2]); ?>"><?php echo hx($rotTipo[$t][0]); ?></span><?php endforeach; ?></td>
                            <td><strong><?php echo hx($l['codigo']); ?></strong><?php if ($l['antigos']): ?> <small class="text-muted">(+<?php echo hx(implode(', ', $l['antigos'])); ?>)</small><?php endif; ?><?php if ($l['parado']): ?> <span class="badge bg-light text-dark border">⏸</span><?php endif; ?></td>
                            <td class="desc" title="<?php echo hx($l['descricao']); ?>"><?php echo hx($l['descricao']); ?></td>
                            <td class="forn" title="<?php echo hx($l['fornecedores']); ?>"><?php echo hx($l['fornecedores'] ?: '—'); ?></td>
                            <td class="proj" title="<?php echo hx($l['projetos']); ?>"><?php echo hx($l['projetos'] ?: '—'); ?></td>
                            <td class="text-end"><?php echo nx($l['estoque']); ?><?php if ($l['defeito'] > 0): ?><small class="d-block text-danger">−<?php echo nx($l['defeito']); ?> defeito</small><?php endif; ?></td>
                            <td class="text-end"><?php echo $l['programado'] > 0 ? nx($l['programado']) : '—'; ?></td>
                            <td class="text-end"><?php echo nx($l['dem6']); ?></td>
                            <td class="text-end"><?php echo $l['cobertura'] !== null ? nx($l['cobertura'], 1) . ' m' : '<span class="text-muted">sem demanda</span>'; ?></td>
                            <td class="text-end"><strong><?php echo $l['qtd_parada'] > 0 ? nx($l['qtd_parada']) : '—'; ?></strong></td>
                            <td class="text-end"><?php echo $l['preco'] !== null ? hx($l['moeda']) . ' ' . nx($l['preco'], 4) : '<span class="text-muted" title="Sem Net Price na BOM">—</span>'; ?></td>
                            <td class="text-end"><strong><?php echo $l['valor_parado'] !== null && $l['qtd_parada'] > 0 ? hx($l['moeda']) . ' ' . nx($l['valor_parado'], 2) : '—'; ?></strong></td>
                            <td class="text-center"><?php echo $l['fim'] ? hx(date('d/m/Y', strtotime($l['fim']))) : '—'; ?></td>
                            <?php $fNota = 'fn-' . md5($l['codigo']); ?>
                            <td class="col-nota-tipo">
                                <?php if ($tabelaNotaOk): ?>
                                <select name="tipo_nota" form="<?php echo $fNota; ?>" class="form-select form-select-sm js-tipo-nota">
                                    <option value="nota">📝 Nota</option>
                                    <option value="defeito">⚠ Defeito</option>
                                    <option value="parado">⏸ Parado</option>
                                </select>
                                <?php endif; ?>
                            </td>
                            <td class="col-nota">
                                <?php foreach ($l['notas'] as $n): ?>
                                    <div class="small text-truncate nota-ativa" title="<?php echo hx(($n['criado_por'] ?: '') . ' · ' . date('d/m/Y', strtotime((string) $n['criado_em'])) . ': ' . $n['texto']); ?>">
                                        <span class="badge <?php echo $n['tipo'] === 'defeito' ? 'bg-danger' : ($n['tipo'] === 'parado' ? 'bg-warning text-dark' : 'bg-secondary'); ?>"><?php echo $n['tipo'] === 'defeito' ? '⚠ ' . nx($n['quantidade']) : ($n['tipo'] === 'parado' ? '⏸' : '📝'); ?></span>
                                        <?php echo hx($n['texto']); ?>
                                        <?php if ($tabelaNotaOk): ?>
                                        <form method="POST" class="d-inline m-0" onsubmit="return confirm('Encerrar esta nota? <?php echo $n['tipo'] === 'defeito' ? 'A quantidade volta pro estoque do MRP.' : ($n['tipo'] === 'parado' ? 'O componente volta a ter sugestão de compra.' : ''); ?>');">
                                            <input type="hidden" name="acao" value="encerrar_nota_controle">
                                            <input type="hidden" name="codigo" value="<?php echo hx($l['codigo']); ?>">
                                            <input type="hidden" name="id" value="<?php echo (int) $n['id']; ?>">
                                            <input type="hidden" name="voltar" value="<?php echo hx(http_build_query($qsBase)); ?>">
                                            <button type="submit" class="btn btn-link btn-sm p-0 text-danger text-decoration-none" title="Encerrar nota">✕</button>
                                        </form>
                                        <?php endif; ?>
                                    </div>
                                <?php endforeach; ?>
                                <?php if ($tabelaNotaOk): ?>
                                <form method="POST" id="<?php echo $fNota; ?>" class="d-flex gap-1 m-0">
                                    <input type="hidden" name="acao" value="salvar_nota_controle">
                                    <input type="hidden" name="codigo" value="<?php echo hx($l['codigo']); ?>">
                                    <input type="hidden" name="voltar" value="<?php echo hx(http_build_query($qsBase)); ?>">
                                    <input type="text" name="quantidade" class="form-control form-control-sm js-qtd-nota" placeholder="qtd" inputmode="decimal" style="width:70px;display:none">
                                    <input type="text" name="texto" class="form-control form-control-sm" placeholder="Escrever nota…" maxlength="2000" required>
                                    <button class="btn btn-primary btn-sm" type="submit" title="Salvar nota">💾</button>
                                </form>
                                <?php endif; ?>
                            </td>
                            <td><a class="btn btn-outline-primary btn-sm" href="detalhe_componente.php?codigo=<?php echo urlencode($l['codigo']); ?>">Detalhe</a></td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
    </main>
    <script>
        // Defeito pede a quantidade
        document.querySelectorAll('.js-tipo-nota').forEach((sel) => {
            const f = document.getElementById(sel.getAttribute('form'));
            const q = f ? f.querySelector('.js-qtd-nota') : null;
            const at = () => { if (q) { q.style.display = sel.value === 'defeito' ? '' : 'none'; q.required = sel.value === 'defeito'; } };
            sel.addEventListener('change', at); at();
        });
    </script>
</body>
</html>
