<?php
// janelas_entrega.php — Janelas de entrega dos fornecedores
// Alguns fornecedores só entregam em semanas definidas. Aqui se importa a planilha
// de janelas (1ª linha = planta GVT/GRU, 2ª = fornecedor, depois Semana | Data | X…)
// e o Planejamento/Detalhe/Dashboard passam a colocar a chegada da compra na última
// janela ATÉ a data de necessidade. Data da janela = CHEGADA na Yapp.
// Fornecedor/planta fora da lista entrega a qualquer momento.
// Depois da última data importada, o padrão se repete sozinho (intervalo mais comum).
require_once 'conexao.php';
require_once __DIR__ . '/mrp_calculo.php';
require_once __DIR__ . '/edi_historico_lib.php'; // lerPlanilhaEdi() (xlsx/csv), parseDataPlanilhaEdi()
require_once 'auth.php';
exigirLogin();

function hj(mixed $v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
}

$tabelaOk = tabelaTemColunaMrp($conn, 'janela_entrega', 'data');
$mensagens = [];
$erro = null;

// ---------- Importar planilha ----------
if ($tabelaOk && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'importar' && isset($_FILES['arquivo'])) {
    exigirComprador();
    if ($_FILES['arquivo']['error'] !== UPLOAD_ERR_OK) {
        $erro = 'Erro no upload do arquivo.';
    } else {
        $lido = lerPlanilhaEdi($_FILES['arquivo']['tmp_name'], (string) $_FILES['arquivo']['name']);
        if (isset($lido['erro'])) {
            $erro = $lido['erro'];
        } else {
            $todas = array_merge([$lido['cabecalho']], $lido['linhas']);
            // Linha dos fornecedores = a que tem "Data" (e "Semana"); a de cima = plantas
            $iForn = null;
            foreach (array_slice($todas, 0, 5, true) as $i => $l) {
                foreach ($l as $cel) {
                    if (normalizarCabecalhoEdi((string) $cel) === 'data') { $iForn = $i; break 2; }
                }
            }
            if ($iForn === null) {
                $erro = 'Não encontrei a linha de cabeçalho com a coluna "Data" (e os fornecedores ao lado).';
            } else {
                $linhaForn = $todas[$iForn];
                $linhaPlanta = $iForn > 0 ? $todas[$iForn - 1] : [];
                $colData = null;
                $colunas = []; // índice => [fornecedor, planta]
                $semPlanta = [];
                foreach ($linhaForn as $idx => $cel) {
                    $nome = trim(preg_replace('/\s+/', ' ', (string) $cel));
                    $chaveCab = normalizarCabecalhoEdi($nome);
                    if ($chaveCab === 'data') { $colData = $idx; continue; }
                    if ($nome === '' || $chaveCab === 'semana') { continue; }
                    $planta = normalizarPlantaMrp((string) ($linhaPlanta[$idx] ?? ''));
                    if ($planta === '') { $semPlanta[] = $nome; continue; }
                    $colunas[$idx] = [$nome, $planta];
                }
                if (!empty($semPlanta)) {
                    $erro = 'Fornecedor(es) sem planta na linha de cima (GVT/GRU): ' . implode(', ', array_unique($semPlanta)) . '. Nada foi importado.';
                } elseif ($colData === null || empty($colunas)) {
                    $erro = 'Não encontrei a coluna Data ou nenhum fornecedor.';
                } else {
                    $janelas = []; // "forn|planta" => [datas]
                    foreach ($colunas as [$f, $pl]) { $janelas[$f . '|' . $pl] = []; }
                    $linhasSemData = 0;
                    foreach (array_slice($todas, $iForn + 1) as $l) {
                        $dataObj = parseDataPlanilhaEdi((string) ($l[$colData] ?? ''));
                        $temX = false;
                        foreach ($colunas as $idx => $_) {
                            if (strtoupper(trim((string) ($l[$idx] ?? ''))) === 'X') { $temX = true; break; }
                        }
                        if (!$dataObj) { if ($temX) { $linhasSemData++; } continue; }
                        foreach ($colunas as $idx => [$f, $pl]) {
                            if (strtoupper(trim((string) ($l[$idx] ?? ''))) === 'X') {
                                $janelas[$f . '|' . $pl][] = $dataObj->format('Y-m-d');
                            }
                        }
                    }
                    // Substitui as janelas dos fornecedor/planta que vieram no arquivo
                    mysqli_begin_transaction($conn);
                    try {
                        $stmtDel = mysqli_prepare($conn, "DELETE FROM janela_entrega WHERE UPPER(TRIM(fornecedor)) = UPPER(?) AND TRIM(planta) = ?");
                        $stmtIns = mysqli_prepare($conn, "INSERT INTO janela_entrega (fornecedor, planta, data) VALUES (?, ?, ?)");
                        $total = 0;
                        foreach ($janelas as $chave => $datas) {
                            [$f, $pl] = explode('|', $chave, 2);
                            mysqli_stmt_bind_param($stmtDel, 'ss', $f, $pl);
                            mysqli_stmt_execute($stmtDel);
                            foreach (array_unique($datas) as $d) {
                                mysqli_stmt_bind_param($stmtIns, 'sss', $f, $pl, $d);
                                mysqli_stmt_execute($stmtIns);
                                $total++;
                            }
                        }
                        mysqli_commit($conn);
                        $mensagens[] = "✅ $total janela(s) importada(s) de " . count($janelas) . ' fornecedor/planta.';
                        if ($linhasSemData > 0) {
                            $mensagens[] = "⚠️ $linhasSemData linha(s) com X mas sem data válida foram ignoradas.";
                        }
                    } catch (Throwable $e) {
                        mysqli_rollback($conn);
                        $erro = 'Erro ao gravar: ' . $e->getMessage();
                    }
                }
            }
        }
    }
}

// ---------- Excluir janelas de um fornecedor/planta ----------
if ($tabelaOk && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'excluir') {
    exigirComprador();
    $f = trim((string) ($_POST['fornecedor'] ?? ''));
    $pl = trim((string) ($_POST['planta'] ?? ''));
    $stmt = mysqli_prepare($conn, "DELETE FROM janela_entrega WHERE UPPER(TRIM(fornecedor)) = UPPER(?) AND TRIM(planta) = ?");
    mysqli_stmt_bind_param($stmt, 'ss', $f, $pl);
    mysqli_stmt_execute($stmt);
    header('Location: janelas_entrega.php?excluido=' . urlencode($f . ' ' . $pl));
    exit;
}

// ---------- Lista ----------
$hoje = new DateTimeImmutable('today');
$fim = $hoje->modify('+12 months');
$grupos = [];
if ($tabelaOk) {
    $res = mysqli_query($conn, "SELECT TRIM(fornecedor) AS fornecedor, TRIM(planta) AS planta, data FROM janela_entrega ORDER BY fornecedor, planta, data");
    while ($res && ($l = mysqli_fetch_assoc($res))) {
        $grupos[$l['fornecedor'] . '|' . $l['planta']][] = substr((string) $l['data'], 0, 10);
    }
}
// Fornecedores da BOM, pra avisar nome que não bate
$fornecedoresBom = [];
$resF = mysqli_query($conn, "SELECT DISTINCT UPPER(TRIM(fornecedor)) AS f FROM bomnova WHERE fornecedor IS NOT NULL AND TRIM(fornecedor) <> ''");
while ($resF && ($l = mysqli_fetch_assoc($resF))) { $fornecedoresBom[$l['f']] = true; }

$nomePlanta = ['2401' => 'GVT', '2402' => 'GRU', '2403' => 'Americana', '2404' => 'Camaçari'];
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Janelas de entrega</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="assets/dashboard.css" rel="stylesheet">
    <style>
        .dashboard-container { max-width: 98vw !important; }
        .tabela-janelas td, .tabela-janelas th { text-align: center; vertical-align: middle; white-space: nowrap; }
        .tabela-janelas td.text-start, .tabela-janelas th.text-start { text-align: left; }
        .jan { display: inline-block; padding: 2px 6px; margin: 1px; border-radius: 6px; font-size: .74rem; background: #e7f0ff; color: #1d3f72; }
        .jan.proj { background: #f3f4f6; color: #6b7280; border: 1px dashed #c3c8cf; }
    </style>
</head>
<body>
    <header class="topbar">
        <div class="container-fluid dashboard-container d-flex flex-wrap align-items-center justify-content-between gap-3">
            <div>
                <span class="eyebrow">Supply Chain • Planejamento de materiais</span>
                <h1>Janelas de entrega</h1>
                <p class="mb-0">Semanas em que cada fornecedor entrega, por planta (data = chegada na Yapp)</p>
            </div>
            <nav class="d-flex flex-wrap gap-2" aria-label="Ações do sistema">
                <a class="btn btn-light btn-sm" href="index.php">🏠 Dashboard</a>
                <a class="btn btn-outline-light btn-sm" href="planejamento_compras.php">Planejamento de compras</a>
                <a class="btn btn-outline-light btn-sm" href="parametros_compra.php">Parâmetros</a>
                <a class="btn btn-outline-light btn-sm" href="programacao.php">Programação</a>
                <a class="btn btn-outline-light btn-sm" href="evolucao_geral.php">Evolução geral</a>
            </nav>
        </div>
    </header>

    <main class="container-fluid dashboard-container py-4">
        <?php if (!$tabelaOk): ?>
            <div class="alert alert-warning">A tabela <code>janela_entrega</code> ainda não foi criada no banco. Rode o SQL de criação e recarregue a página.</div>
        <?php else: ?>

        <?php foreach ($mensagens as $m): ?><div class="alert alert-success py-2"><?php echo hj($m); ?></div><?php endforeach; ?>
        <?php if ($erro): ?><div class="alert alert-danger py-2">❌ <?php echo hj($erro); ?></div><?php endif; ?>
        <?php if (isset($_GET['excluido'])): ?><div class="alert alert-secondary py-2">Janelas de <?php echo hj($_GET['excluido']); ?> excluídas.</div><?php endif; ?>

        <section class="filter-panel mb-4">
            <form method="POST" enctype="multipart/form-data" class="row g-2 align-items-end">
                <input type="hidden" name="acao" value="importar">
                <div class="col-12 col-md-6">
                    <label class="form-label">Planilha de janelas (XLSX ou CSV)</label>
                    <input type="file" name="arquivo" accept=".xlsx,.csv" class="form-control" required>
                </div>
                <div class="col-12 col-md-2 d-grid">
                    <button class="btn btn-primary" type="submit">Importar</button>
                </div>
                <div class="col-12">
                    <small class="text-muted">
                        Formato: <strong>1ª linha</strong> = planta de cada coluna (GVT = 2401, GRU/GUA = 2402);
                        <strong>2ª linha</strong> = Semana | Data | nome do fornecedor (igual à BOM); depois uma linha por semana com
                        <strong>X</strong> nas semanas de entrega. Importar de novo substitui as janelas dos fornecedores/plantas do arquivo
                        (os outros ficam como estão). Depois da última data, o sistema repete o intervalo mais comum de cada fornecedor.
                        Fornecedor que não está aqui entrega a qualquer momento.
                    </small>
                </div>
            </form>
        </section>

        <section class="table-card">
            <div class="table-toolbar">
                <div>
                    <span class="eyebrow text-primary">Cadastradas</span>
                    <h2><?php echo count($grupos); ?> fornecedor/planta com janela</h2>
                    <p>Próximas janelas a partir de hoje — <span class="jan">importada</span> <span class="jan proj">repetida automaticamente</span></p>
                </div>
            </div>
            <div class="table-responsive">
                <table class="table tabela-janelas mb-0">
                    <thead>
                        <tr>
                            <th class="text-start">Fornecedor</th>
                            <th>Planta</th>
                            <th>Intervalo</th>
                            <th>Última importada</th>
                            <th class="text-start">Próximas janelas</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($grupos)): ?>
                        <tr><td colspan="6" class="text-muted">Nenhuma janela cadastrada — importe a planilha acima.</td></tr>
                    <?php else: foreach ($grupos as $chave => $datas):
                        [$f, $pl] = explode('|', $chave, 2);
                        $todas = projetarJanelasEntrega($datas, $fim);
                        $importadas = array_flip($datas);
                        $ultima = end($datas);
                        $proximas = array_values(array_filter($todas, fn($d) => $d >= $hoje->format('Y-m-d')));
                        $passo = count($todas) > count($datas) ? (int) round((strtotime($todas[count($datas)]) - strtotime($ultima)) / 86400 / 7) : null;
                        $naBom = isset($fornecedoresBom[mb_strtoupper($f, 'UTF-8')]);
                    ?>
                        <tr>
                            <td class="text-start"><strong><?php echo hj($f); ?></strong><?php if (!$naBom): ?> <span class="badge bg-warning-subtle text-dark border" title="Esse nome não aparece na coluna Fornecedor da BOM — a janela não vai ser usada até o nome bater">não está na BOM</span><?php endif; ?></td>
                            <td><?php echo hj($pl . (isset($nomePlanta[$pl]) ? ' — ' . $nomePlanta[$pl] : '')); ?></td>
                            <td><?php echo $passo ? 'a cada ' . $passo . ' semana' . ($passo > 1 ? 's' : '') : '—'; ?></td>
                            <td><?php echo hj(date('d/m/Y', strtotime($ultima))); ?></td>
                            <td class="text-start">
                                <?php foreach (array_slice($proximas, 0, 10) as $d): ?><span class="jan<?php echo isset($importadas[$d]) ? '' : ' proj'; ?>"><?php echo hj(date('d/m/y', strtotime($d))); ?></span><?php endforeach; ?>
                                <?php if (empty($proximas)): ?><span class="text-muted">—</span><?php endif; ?>
                            </td>
                            <td>
                                <form method="POST" class="m-0" onsubmit="return confirm('Excluir as janelas de <?php echo hj($f . ' ' . $pl); ?>? Ele passa a entregar a qualquer momento.');">
                                    <input type="hidden" name="acao" value="excluir">
                                    <input type="hidden" name="fornecedor" value="<?php echo hj($f); ?>">
                                    <input type="hidden" name="planta" value="<?php echo hj($pl); ?>">
                                    <button class="btn btn-outline-danger btn-sm" type="submit" title="Excluir janelas">✕</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
        <?php endif; ?>
    </main>
</body>
</html>
