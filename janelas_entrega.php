<?php
// janelas_entrega.php — Janelas de entrega dos fornecedores
// Alguns fornecedores só entregam em semanas definidas. O Planejamento/Detalhe/Dashboard
// colocam a chegada da compra na última janela ATÉ a data de necessidade
// (data da janela = CHEGADA na Yapp). De onde vem a janela (nessa prioridade):
//   1) REGRA cadastrada aqui: "a cada N semanas a partir de dd/mm" — gera as datas sozinha;
//   2) planilha importada (opcional), com o padrão repetido depois da última data;
//   3) APRENDIDA do histórico de entregas recebidas (Programação), sem cadastro nenhum.
// Fornecedor/planta sem nada disso entrega a qualquer momento.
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
$tabelaRegraOk = tabelaTemColunaMrp($conn, 'janela_regra', 'intervalo_semanas');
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

// ---------- Regra: editar com duplo clique (intervalo ou 1ª janela) ----------
if ($tabelaRegraOk && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'ajax_editar_regra') {
    header('Content-Type: application/json; charset=UTF-8');
    if (!ehComprador()) {
        echo json_encode(['ok' => false, 'erro' => 'Você está como Visualizador e não pode editar.']);
        exit;
    }
    [$fEd, $pEd] = array_pad(explode('|', (string) ($_POST['id'] ?? ''), 2), 2, '');
    $campoEd = (string) ($_POST['campo'] ?? '');
    $valorEd = trim((string) ($_POST['valor'] ?? ''));
    if ($campoEd === 'intervalo') {
        $sem = (int) preg_replace('/\D/', '', $valorEd);
        if ($sem < 1 || $sem > 26) {
            echo json_encode(['ok' => false, 'erro' => 'Informe de 1 a 26 semanas.']);
            exit;
        }
        $stmt = mysqli_prepare($conn, "UPDATE janela_regra SET intervalo_semanas = ? WHERE UPPER(TRIM(fornecedor)) = UPPER(?) AND TRIM(planta) = ?");
        mysqli_stmt_bind_param($stmt, 'iss', $sem, $fEd, $pEd);
        $exibido = 'a cada ' . $sem . ' semana' . ($sem > 1 ? 's' : '');
    } elseif ($campoEd === 'inicio') {
        $dt = DateTimeImmutable::createFromFormat('!d/m/Y', $valorEd) ?: DateTimeImmutable::createFromFormat('!d/m/y', $valorEd) ?: DateTimeImmutable::createFromFormat('!Y-m-d', $valorEd);
        if (!$dt) {
            echo json_encode(['ok' => false, 'erro' => 'Data inválida. Use dd/mm/aaaa.']);
            exit;
        }
        $dIni = $dt->format('Y-m-d');
        $stmt = mysqli_prepare($conn, "UPDATE janela_regra SET data_inicio = ? WHERE UPPER(TRIM(fornecedor)) = UPPER(?) AND TRIM(planta) = ?");
        mysqli_stmt_bind_param($stmt, 'sss', $dIni, $fEd, $pEd);
        $exibido = $dt->format('d/m/Y');
    } else {
        echo json_encode(['ok' => false, 'erro' => 'Requisição inválida.']);
        exit;
    }
    mysqli_stmt_execute($stmt);
    echo json_encode(['ok' => true, 'exibido' => $exibido]);
    exit;
}

// ---------- Regra: salvar / excluir ----------
if ($tabelaRegraOk && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'salvar_regra') {
    exigirComprador();
    $f = trim(preg_replace('/\s+/', ' ', (string) ($_POST['fornecedor'] ?? '')));
    $pl = normalizarPlantaMrp((string) ($_POST['planta'] ?? ''));
    $sem = (int) ($_POST['intervalo'] ?? 0);
    // Aceita dd/mm/aaaa (campo da tela) ou aaaa-mm-dd (botão "Fixar como regra")
    $iniTxt = trim((string) ($_POST['inicio'] ?? ''));
    $ini = DateTimeImmutable::createFromFormat('!d/m/Y', $iniTxt) ?: DateTimeImmutable::createFromFormat('!Y-m-d', $iniTxt);
    if ($ini && $ini->format('d/m/Y') !== $iniTxt && $ini->format('Y-m-d') !== $iniTxt) { $ini = false; } // ex.: 31/02 não vale
    if ($f === '' || $pl === '' || $sem < 1 || $sem > 26 || !$ini) {
        header('Location: janelas_entrega.php?regra=erro');
        exit;
    }
    $f = mb_strtoupper($f, 'UTF-8');
    $d = $ini->format('Y-m-d');
    $stmt = mysqli_prepare($conn, "DELETE FROM janela_regra WHERE UPPER(TRIM(fornecedor)) = ? AND TRIM(planta) = ?");
    mysqli_stmt_bind_param($stmt, 'ss', $f, $pl);
    mysqli_stmt_execute($stmt);
    $stmt = mysqli_prepare($conn, "INSERT INTO janela_regra (fornecedor, planta, intervalo_semanas, data_inicio) VALUES (?, ?, ?, ?)");
    mysqli_stmt_bind_param($stmt, 'ssis', $f, $pl, $sem, $d);
    mysqli_stmt_execute($stmt);
    header('Location: janelas_entrega.php?regra=ok');
    exit;
}
if ($tabelaRegraOk && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'excluir_regra') {
    exigirComprador();
    $f = trim((string) ($_POST['fornecedor'] ?? ''));
    $pl = trim((string) ($_POST['planta'] ?? ''));
    $stmt = mysqli_prepare($conn, "DELETE FROM janela_regra WHERE UPPER(TRIM(fornecedor)) = UPPER(?) AND TRIM(planta) = ?");
    mysqli_stmt_bind_param($stmt, 'ss', $f, $pl);
    mysqli_stmt_execute($stmt);
    header('Location: janelas_entrega.php?regra=excluida');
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
$regras = [];
if ($tabelaRegraOk) {
    $res = mysqli_query($conn, "SELECT TRIM(fornecedor) AS fornecedor, TRIM(planta) AS planta, intervalo_semanas, data_inicio FROM janela_regra ORDER BY fornecedor, planta");
    while ($res && ($l = mysqli_fetch_assoc($res))) { $regras[chaveJanelaEntrega($l['fornecedor'], $l['planta'])] = $l; }
}
$aprendidas = aprenderJanelasHistorico($conn, $hoje);
$chavesPlanilha = [];
foreach (array_keys($grupos) as $g) { [$fg, $pg] = explode('|', $g, 2); $chavesPlanilha[chaveJanelaEntrega($fg, $pg)] = true; }
// Fornecedores da BOM, pra avisar nome que não bate
$fornecedoresBom = [];
$resF = mysqli_query($conn, "SELECT DISTINCT UPPER(TRIM(fornecedor)) AS f FROM bomnova WHERE fornecedor IS NOT NULL AND TRIM(fornecedor) <> ''");
while ($resF && ($l = mysqli_fetch_assoc($resF))) { $fornecedoresBom[$l['f']] = true; }

$nomePlanta = ['2401' => 'GVT', '2402' => 'GRU', '2403' => 'AMC', '2404' => 'CMC'];
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Janelas de entrega</title>
    <link href="assets/bootstrap.min.css" rel="stylesheet">
    <link href="assets/dashboard.css" rel="stylesheet">
    <style>
        .dashboard-container { max-width: 98vw !important; }
        .tabela-janelas td, .tabela-janelas th { text-align: center; vertical-align: middle; white-space: nowrap; }
        .tabela-janelas td.text-start, .tabela-janelas th.text-start { text-align: left; }
        .jan { display: inline-block; padding: 2px 6px; margin: 1px; border-radius: 6px; font-size: .74rem; background: #e7f0ff; color: #1d3f72; }
        .jan.proj { background: #f3f4f6; color: #6b7280; border: 1px dashed #c3c8cf; }
        /* "Próximas janelas" e o ✕ ocupam só o necessário: o espaço que sobra vai pras
           primeiras colunas, então tudo anda pra direita e não fica buraco antes do ✕ */
        .tabela-janelas th:nth-last-child(-n+2):not(:only-child),
        .tabela-janelas td:nth-last-child(-n+2):not(:only-child) { width: 1%; }
        .tabela-janelas td:last-child:not(:only-child) { padding-left: 16px; }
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
        <?php if (!$tabelaRegraOk): ?>
            <div class="alert alert-warning">A tabela <code>janela_regra</code> ainda não foi criada no banco. Rode o SQL de criação e recarregue a página.</div>
        <?php endif; ?>

        <?php foreach ($mensagens as $m): ?><div class="alert alert-success py-2"><?php echo hj($m); ?></div><?php endforeach; ?>
        <?php if ($erro): ?><div class="alert alert-danger py-2">❌ <?php echo hj($erro); ?></div><?php endif; ?>
        <?php if (isset($_GET['excluido'])): ?><div class="alert alert-secondary py-2">Janelas de <?php echo hj($_GET['excluido']); ?> excluídas.</div><?php endif; ?>
        <?php if (($_GET['regra'] ?? '') === 'ok'): ?><div class="alert alert-success py-2">✅ Regra salva — as janelas já valem no Planejamento.</div><?php endif; ?>
        <?php if (($_GET['regra'] ?? '') === 'erro'): ?><div class="alert alert-danger py-2">❌ Preencha fornecedor, planta, intervalo (1 a 26 semanas) e a data da primeira janela.</div><?php endif; ?>
        <?php if (($_GET['regra'] ?? '') === 'excluida'): ?><div class="alert alert-secondary py-2">Regra excluída.</div><?php endif; ?>

        <?php if ($tabelaRegraOk): ?>
        <section class="table-card mb-4">
            <div class="table-toolbar">
                <div>
                    <span class="eyebrow text-primary">1 · Regras (prioridade)</span>
                    <h2>Janela por regra — cadastre uma vez, as datas se geram sozinhas</h2>
                    <p>Ex.: COOPER · 2402 · a cada 2 semanas · a partir de 07/12/2026 → 07/12, 21/12, 04/01… para sempre.</p>
                </div>
            </div>
            <form method="POST" class="row g-2 align-items-end px-3 pb-3">
                <input type="hidden" name="acao" value="salvar_regra">
                <div class="col-12 col-md-3">
                    <label class="form-label small mb-1">Fornecedor (como na BOM)</label>
                    <input type="text" name="fornecedor" list="lista-fornecedores-bom" class="form-control form-control-sm" required>
                </div>
                <div class="col-6 col-md-2">
                    <label class="form-label small mb-1">Planta</label>
                    <select name="planta" class="form-select form-select-sm" required>
                        <?php foreach ($nomePlanta as $cod => $nome): ?><option value="<?php echo hj($cod); ?>"><?php echo hj($cod . ' — ' . $nome); ?></option><?php endforeach; ?>
                    </select>
                </div>
                <div class="col-6 col-md-2">
                    <label class="form-label small mb-1">A cada (semanas)</label>
                    <input type="number" name="intervalo" min="1" max="26" value="2" class="form-control form-control-sm" required>
                </div>
                <div class="col-6 col-md-2">
                    <label class="form-label small mb-1">Primeira janela (chegada)</label>
                    <input type="text" name="inicio" class="form-control form-control-sm js-data-br" placeholder="dd/mm/aaaa" maxlength="10" inputmode="numeric" pattern="\d{2}/\d{2}/\d{4}" title="dd/mm/aaaa" autocomplete="off" required>
                </div>
                <div class="col-6 col-md-2 d-grid">
                    <button class="btn btn-primary btn-sm" type="submit">Salvar regra</button>
                </div>
            </form>
            <datalist id="lista-fornecedores-bom"><?php foreach (array_keys($fornecedoresBom) as $fb): ?><option value="<?php echo hj($fb); ?>"><?php endforeach; ?></datalist>
            <div class="table-responsive">
                <table class="table tabela-janelas mb-0">
                    <thead><tr><th class="text-start">Fornecedor</th><th>Planta</th><th title="Duplo clique para editar">Intervalo ✎</th><th title="Duplo clique para editar">A partir de ✎</th><th class="text-start">Próximas janelas</th><th></th></tr></thead>
                    <tbody>
                    <?php if (empty($regras)): ?>
                        <tr><td colspan="6" class="text-muted">Nenhuma regra cadastrada.</td></tr>
                    <?php else: foreach ($regras as $r):
                        $proxR = gerarJanelasRegra(substr((string) $r['data_inicio'], 0, 10), (int) $r['intervalo_semanas'], $hoje, $fim); ?>
                        <tr>
                            <td class="text-start"><strong><?php echo hj($r['fornecedor']); ?></strong><?php if (!isset($fornecedoresBom[mb_strtoupper($r['fornecedor'], 'UTF-8')])): ?> <span class="badge bg-warning-subtle text-dark border" title="Esse nome não aparece na coluna Fornecedor da BOM — a regra não vai ser usada até o nome bater">não está na BOM</span><?php endif; ?></td>
                            <td><?php echo hj($r['planta']); ?></td>
                            <?php $idRegra = $r['fornecedor'] . '|' . $r['planta']; ?>
                            <td class="celula-editavel" data-id="<?php echo hj($idRegra); ?>" data-campo="intervalo" data-valor-bruto="<?php echo (int) $r['intervalo_semanas']; ?>" title="Duplo clique para editar (semanas)">a cada <?php echo (int) $r['intervalo_semanas']; ?> semana<?php echo (int) $r['intervalo_semanas'] > 1 ? 's' : ''; ?></td>
                            <td class="celula-editavel" data-id="<?php echo hj($idRegra); ?>" data-campo="inicio" data-valor-bruto="<?php echo hj(date('d/m/Y', strtotime((string) $r['data_inicio']))); ?>" title="Duplo clique para editar (dd/mm/aaaa) — qualquer janela já conhecida serve de referência"><?php echo hj(date('d/m/Y', strtotime((string) $r['data_inicio']))); ?></td>
                            <td class="text-start"><?php foreach (array_slice($proxR, 0, 10) as $d): ?><span class="jan"><?php echo hj(date('d/m/y', strtotime($d))); ?></span><?php endforeach; ?></td>
                            <td>
                                <form method="POST" class="m-0" onsubmit="return confirm('Excluir a regra de <?php echo hj($r['fornecedor'] . ' ' . $r['planta']); ?>?');">
                                    <input type="hidden" name="acao" value="excluir_regra">
                                    <input type="hidden" name="fornecedor" value="<?php echo hj($r['fornecedor']); ?>">
                                    <input type="hidden" name="planta" value="<?php echo hj($r['planta']); ?>">
                                    <button class="btn btn-outline-danger btn-sm" type="submit" title="Excluir regra">✕</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
        <?php endif; ?>

        <section class="table-card mb-4">
            <div class="table-toolbar">
                <div>
                    <span class="eyebrow text-primary">3 · Aprendidas do histórico (automático)</span>
                    <h2><?php echo count($aprendidas); ?> fornecedor/planta com janela descoberta pelas entregas recebidas</h2>
                    <p>Últimos 6 meses de Programação recebida/Atendida, por fornecedor (BOM) e planta. Só entra com 4+ semanas de entrega e intervalo regular (60%+). Regra ou planilha do mesmo fornecedor/planta têm prioridade.</p>
                </div>
            </div>
            <div class="table-responsive">
                <table class="table tabela-janelas mb-0">
                    <thead><tr><th class="text-start">Fornecedor</th><th>Planta</th><th>Intervalo</th><th>Entregas</th><th>Regularidade</th><th class="text-start">Próximas janelas</th><th></th></tr></thead>
                    <tbody>
                    <?php if (empty($aprendidas)): ?>
                        <tr><td colspan="7" class="text-muted">Nenhum padrão regular encontrado ainda (precisa de entregas recebidas na Programação).</td></tr>
                    <?php else: foreach ($aprendidas as $chave => $a):
                        [$fa, $pa] = explode('|', $chave, 2);
                        $proxA = gerarJanelasRegra($a['ancora'], $a['passo'], $hoje, $fim);
                        $sobreposta = isset($regras[$chave]) ? 'regra' : (isset($chavesPlanilha[$chave]) ? 'planilha' : ''); ?>
                        <tr class="<?php echo $sobreposta ? 'text-muted' : ''; ?>">
                            <td class="text-start"><strong><?php echo hj($fa); ?></strong><?php if ($sobreposta): ?> <span class="badge bg-light text-secondary border" title="Não está valendo: a <?php echo hj($sobreposta); ?> tem prioridade">usando <?php echo hj($sobreposta); ?></span><?php endif; ?></td>
                            <td><?php echo hj($pa); ?></td>
                            <td>a cada <?php echo (int) $a['passo']; ?> semanas</td>
                            <td><?php echo (int) $a['entregas']; ?></td>
                            <td><?php echo (int) $a['regular']; ?>%</td>
                            <td class="text-start"><?php foreach (array_slice($proxA, 0, 8) as $d): ?><span class="jan proj"><?php echo hj(date('d/m/y', strtotime($d))); ?></span><?php endforeach; ?></td>
                            <td>
                                <?php if ($tabelaRegraOk && !isset($regras[$chave])): ?>
                                <form method="POST" class="m-0">
                                    <input type="hidden" name="acao" value="salvar_regra">
                                    <input type="hidden" name="fornecedor" value="<?php echo hj($fa); ?>">
                                    <input type="hidden" name="planta" value="<?php echo hj($pa); ?>">
                                    <input type="hidden" name="intervalo" value="<?php echo (int) $a['passo']; ?>">
                                    <input type="hidden" name="inicio" value="<?php echo hj($a['ancora']); ?>">
                                    <button class="btn btn-outline-primary btn-sm" type="submit" title="Transforma em regra fixa (deixa de depender do histórico)">Fixar como regra</button>
                                </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <details class="mb-4">
            <summary class="fw-bold mb-2" style="cursor:pointer">2 · Planilha de janelas (opcional)</summary>
        <?php if (!$tabelaOk): ?>
            <div class="alert alert-warning">A tabela <code>janela_entrega</code> ainda não foi criada no banco.</div>
        <?php else: ?>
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
                        Formato: <strong>1ª linha</strong> = planta de cada coluna (GVT = 2401, GRU/GUA = 2402, AMC = 2403, CMC = 2404);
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
                    <span class="eyebrow text-primary">Importadas da planilha</span>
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
                            <td><?php echo hj($pl); ?></td>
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
        </details>
    </main>
    <script>
        // Data dd/mm/aaaa: coloca as barras sozinho enquanto digita
        document.querySelectorAll('.js-data-br').forEach((inp) => {
            inp.addEventListener('input', () => {
                const n = inp.value.replace(/\D/g, '').slice(0, 8);
                inp.value = n.length > 4 ? n.slice(0, 2) + '/' + n.slice(2, 4) + '/' + n.slice(4) : (n.length > 2 ? n.slice(0, 2) + '/' + n.slice(2) : n);
            });
        });
        window.INLINE_EDIT_ENDPOINT = 'janelas_entrega.php';
        window.INLINE_EDIT_ACAO = 'ajax_editar_regra';
        // Depois de salvar, recarrega pra atualizar as próximas janelas
        document.addEventListener('inline-edit:salvo', () => { setTimeout(() => window.location.reload(), 500); });
    </script>
    <script src="assets/inline-edit.js"></script>
</body>
</html>
