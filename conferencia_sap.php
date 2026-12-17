<?php
// conferencia_sap.php — Conferência do estoque do MRP com o export do SAP
// ---------------------------------------------------------------------------
// Sobe o export de estoque do SAP (XLSX ou CSV, como sai do SAP). Para cada
// MATERIAL soma "Utilização livre" + "Em ctrl.qualidade" de TODAS as plantas e
// depósitos (linhas com "Estoque especial" preenchido — O / V — ficam de fora).
// Compara com o TOTAL do estoque do MRP do componente e classifica:
//   % = |SAP − MRP| ÷ MRP   (MRP = 0 e SAP > 0 → 100%)
//   até 4%          → OK
//   de 4% a 30%     → Ajustar  (vem marcado)
//   de 30% a 60%    → Analisar (vem desmarcado)
//   acima de 60%    → última entrada (Programação recebida/Atendida) de hoje até
//                     15 dias atrás = "Entrada não lançada?"; mais antiga (ou sem
//                     entrada) = "Recontagem"
// "Aplicar ajustes marcados" grava a diferença no estoque do MRP (origem
// ajuste_sap), na planta onde o SAP tem mais estoque — o total do MRP fica igual
// ao do SAP. Tudo fica guardado na tabela conferencia_sap (histórico).
require_once 'conexao.php';
require_once __DIR__ . '/mrp_calculo.php';        // tabelaTemColunaMrp(), normalizarPlantaMrp(), condicaoPlantaEdiBomSql()
require_once __DIR__ . '/edi_historico_lib.php';  // lerPlanilhaEdi() (xlsx/csv), normalizarCabecalhoEdi()
require_once 'auth.php';
exigirLogin();
exigirComprador();

const SAP_LIMITE_OK = 4.0;
const SAP_LIMITE_AJUSTAR = 30.0;
const SAP_LIMITE_ANALISAR = 60.0;
const SAP_DIAS_ENTRADA_RECENTE = 15;

function hs(mixed $v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
}

function numBr(mixed $v, int $dec = 0): string
{
    return number_format((float) $v, $dec, ',', '.');
}

// Número da planilha: XLSX já vem "cru" (3036 / 173.238); CSV do SAP vem no
// formato BR (3.036 / 173,238).
function numeroPlanilhaSap(string $valor, bool $xlsx): float
{
    $valor = trim($valor);
    if ($valor === '') {
        return 0.0;
    }
    if ($xlsx && is_numeric($valor)) {
        return (float) $valor;
    }
    if (str_contains($valor, ',')) {
        $valor = str_replace(['.', ','], ['', '.'], $valor);
    } elseif (preg_match('/^-?\d{1,3}(\.\d{3})+$/', $valor)) {
        $valor = str_replace('.', '', $valor);
    }
    return is_numeric($valor) ? (float) $valor : 0.0;
}

// "PO X · PROCESSO · qtd N" (gravado na importação) → partes separadas
function partesUltimaEntrada(?string $info): array
{
    $saida = ['po' => '', 'processo' => '', 'qtd' => ''];
    foreach (array_map('trim', explode('·', (string) $info)) as $parte) {
        if ($parte === '') { continue; }
        if (str_starts_with($parte, 'PO ')) { $saida['po'] = trim(substr($parte, 3)); }
        elseif (str_starts_with($parte, 'qtd ')) { $saida['qtd'] = trim(substr($parte, 4)); }
        else { $saida['processo'] = $parte; }
    }
    return $saida;
}

// Muitos projetos: os 2 primeiros + "… +N" (todos no title)
function resumoLista(string $lista, int $max = 2): string
{
    $itens = array_values(array_filter(array_map('trim', explode(',', $lista)), fn($i) => $i !== ''));
    if (!$itens) { return '—'; }
    return implode(', ', array_slice($itens, 0, $max)) . (count($itens) > $max ? ', … +' . (count($itens) - $max) : '');
}

$classes = [
    'recontagem' => ['🔴 Recontagem', 'danger', 'Acima de ' . (int) SAP_LIMITE_ANALISAR . '% e a última entrada tem mais de ' . SAP_DIAS_ENTRADA_RECENTE . ' dias (ou não tem): pedir recontagem'],
    'entrada'    => ['🟠 Entrada não lançada?', 'warning', 'Acima de ' . (int) SAP_LIMITE_ANALISAR . '% e houve entrada nos últimos ' . SAP_DIAS_ENTRADA_RECENTE . ' dias: provavelmente esqueceram de lançar'],
    'analisar'   => ['🟡 Analisar', 'warning', 'De ' . (int) SAP_LIMITE_AJUSTAR . '% a ' . (int) SAP_LIMITE_ANALISAR . '%: decidir se ajusta'],
    'ajustar'    => ['🟢 Ajustar', 'success', 'De ' . (int) SAP_LIMITE_OK . '% a ' . (int) SAP_LIMITE_AJUSTAR . '%: ajuste sugerido'],
    'ok'         => ['✅ OK', 'secondary', 'Até ' . (int) SAP_LIMITE_OK . '%: sem ação'],
];

$temTabela = tabelaTemColunaMrp($conn, 'conferencia_sap', 'lote');
$hoje = new DateTimeImmutable('today', new DateTimeZone('America/Sao_Paulo'));
$hojeTxt = $hoje->format('Y-m-d');
$usuario = mb_substr(trim((string) nomeUsuarioLogado()), 0, 100);
$agora = (new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d H:i:s');
$mensagens = [];
$erro = null;

// ---------- Importar o export do SAP ----------
if ($temTabela && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'importar' && isset($_FILES['arquivo'])) {
    $nomeArq = (string) ($_FILES['arquivo']['name'] ?? '');
    $ehXlsx = strtolower(pathinfo($nomeArq, PATHINFO_EXTENSION)) === 'xlsx';
    if ($_FILES['arquivo']['error'] !== UPLOAD_ERR_OK) {
        $erro = 'Erro no upload do arquivo.';
    } else {
        $lido = lerPlanilhaEdi($_FILES['arquivo']['tmp_name'], $nomeArq);
        if (isset($lido['erro'])) {
            $erro = $lido['erro'];
        } else {
            $cab = array_map(fn($c) => normalizarCabecalhoEdi((string) $c), $lido['cabecalho']);
            $col = fn(array $nomes) => (function () use ($nomes, $cab) {
                foreach ($nomes as $n) {
                    $p = array_search($n, $cab, true);
                    if ($p !== false) { return $p; }
                }
                return null;
            })();
            $cMat = $col(['material']);
            // Export do SAP em português OU inglês (depende do idioma do usuário no SAP)
            $cLivre = $col(['utilizacao livre', 'unrestricted', 'unrestricted use']);
            $cQc = $col(['em ctrl qualidade', 'em controle de qualidade', 'in quality insp', 'in quality inspection', 'quality inspection']);
            $cEsp = $col(['estoque especial', 'special stock']);
            $cTexto = $col(['texto breve de material', 'texto breve material', 'material description']);
            if ($cMat === null || $cLivre === null) {
                $erro = 'Não achei as colunas "Material" e "Utilização livre" (ou "Unrestricted", no SAP em inglês) no arquivo — confira se é o export de estoque do SAP.';
            } else {
                // Soma por material: livre + controle de qualidade, todas as plantas e depósitos
                $sapTotal = [];
                $sapTexto = [];
                $sapPorCentro = [];
                $cCentro = $col(['centro', 'plant']);
                $especiaisFora = 0;
                foreach ($lido['linhas'] as $l) {
                    $mat = mb_strtoupper(trim((string) ($l[$cMat] ?? '')), 'UTF-8');
                    if ($mat === '') { continue; }
                    if ($cEsp !== null && trim((string) ($l[$cEsp] ?? '')) !== '') { $especiaisFora++; continue; }
                    $qtd = numeroPlanilhaSap((string) ($l[$cLivre] ?? ''), $ehXlsx)
                        + ($cQc !== null ? numeroPlanilhaSap((string) ($l[$cQc] ?? ''), $ehXlsx) : 0.0);
                    $sapTotal[$mat] = ($sapTotal[$mat] ?? 0.0) + $qtd;
                    if ($cTexto !== null && !isset($sapTexto[$mat])) { $sapTexto[$mat] = trim((string) ($l[$cTexto] ?? '')); }
                    if ($cCentro !== null) {
                        $centro = normalizarPlantaMrp((string) ($l[$cCentro] ?? ''));
                        if ($centro !== '') { $sapPorCentro[$mat][$centro] = ($sapPorCentro[$mat][$centro] ?? 0.0) + $qtd; }
                    }
                }

                // Só componentes da BOM (MRP ≠ N)
                $bom = [];
                $resBom = mysqli_query($conn, "SELECT TRIM(codigo_componente) AS c, MAX(NULLIF(TRIM(descricao), '')) AS d, MAX(NULLIF(TRIM(planta), '')) AS p
                    FROM bomnova WHERE codigo_componente IS NOT NULL AND TRIM(codigo_componente) <> '' AND (mrp IS NULL OR UPPER(TRIM(mrp)) <> 'N')
                    GROUP BY TRIM(codigo_componente)");
                while ($resBom && ($lb = mysqli_fetch_assoc($resBom))) {
                    $bom[mb_strtoupper((string) $lb['c'], 'UTF-8')] = ['codigo' => (string) $lb['c'], 'descricao' => (string) ($lb['d'] ?? ''), 'planta' => (string) ($lb['p'] ?? '')];
                }
                $codigos = [];
                foreach (array_keys($sapTotal) as $matU) {
                    if (isset($bom[$matU])) { $codigos[$bom[$matU]['codigo']] = $matU; }
                }

                // MRP: total do estoque (todas as plantas e origens, igual à tela Estoque)
                $mrpTotal = [];
                $mrpPorPlanta = [];
                $ultimaEntrada = [];
                $ediAtrasado = [];
                $condPlantaEdi = condicaoPlantaEdiBomSql($conn);
                foreach (array_chunk(array_keys($codigos), 400) as $bloco) {
                    $bloco = array_map('strval', $bloco);
                    $ph = implode(',', array_fill(0, count($bloco), '?'));
                    $tp = str_repeat('s', count($bloco));

                    $st = mysqli_prepare($conn, "SELECT TRIM(codigo_componente) AS c, COALESCE(NULLIF(TRIM(planta), ''), '') AS p, SUM(COALESCE(CAST(estoque AS DECIMAL(18,4)), 0)) AS q
                        FROM estoque WHERE TRIM(codigo_componente) IN ($ph) GROUP BY TRIM(codigo_componente), COALESCE(NULLIF(TRIM(planta), ''), '')");
                    mysqli_stmt_bind_param($st, $tp, ...$bloco);
                    mysqli_stmt_execute($st);
                    foreach (mysqli_fetch_all(mysqli_stmt_get_result($st), MYSQLI_ASSOC) as $le) {
                        $mrpTotal[$le['c']] = ($mrpTotal[$le['c']] ?? 0.0) + (float) $le['q'];
                        if ($le['p'] !== '') { $mrpPorPlanta[$le['c']][$le['p']] = ($mrpPorPlanta[$le['c']][$le['p']] ?? 0.0) + (float) $le['q']; }
                    }
                    mysqli_stmt_close($st);

                    // Última entrada: Programação recebida ou Atendida, até hoje
                    $temRec = tabelaTemColunaMrp($conn, 'programacao', 'data_recebida');
                    $exprData = $temRec ? 'COALESCE(data_recebida, data)' : 'data';
                    $exprQtd = tabelaTemColunaMrp($conn, 'programacao', 'quantidade_recebida') ? 'CASE WHEN COALESCE(quantidade_recebida, 0) > 0 THEN quantidade_recebida ELSE quantidade END' : 'quantidade';
                    $st = mysqli_prepare($conn, "SELECT TRIM(codigo_componente) AS c, $exprData AS d, TRIM(COALESCE(po, '')) AS po, TRIM(COALESCE(processo, '')) AS proc, $exprQtd AS q
                        FROM programacao
                        WHERE TRIM(codigo_componente) IN ($ph) AND (COALESCE(atendido, 0) = 1" . ($temRec ? ' OR data_recebida IS NOT NULL' : '') . ") AND $exprData <= ?
                        ORDER BY $exprData DESC, id DESC");
                    mysqli_stmt_bind_param($st, $tp . 's', ...array_merge($bloco, [$hojeTxt]));
                    mysqli_stmt_execute($st);
                    foreach (mysqli_fetch_all(mysqli_stmt_get_result($st), MYSQLI_ASSOC) as $lp) {
                        if (!isset($ultimaEntrada[$lp['c']])) { $ultimaEntrada[$lp['c']] = $lp; }
                    }
                    mysqli_stmt_close($st);

                    // EDI pendente com data passada (ainda não baixado no MRP)
                    $st = mysqli_prepare($conn, "SELECT TRIM(b.codigo_componente) AS c,
                            SUM(COALESCE(CAST(e.quantidade AS DECIMAL(18,4)), 0) * COALESCE(CAST(NULLIF(REPLACE(TRIM(b.consumo), ',', '.'), '') AS DECIMAL(18,6)), 0)) AS q
                        FROM bomnova b JOIN edi e ON TRIM(b.material) = TRIM(e.material){$condPlantaEdi}
                        WHERE TRIM(b.codigo_componente) IN ($ph) AND (b.mrp IS NULL OR UPPER(TRIM(b.mrp)) <> 'N')
                          AND COALESCE(e.atendido, 0) = 0 AND e.data_inicio < ?
                        GROUP BY TRIM(b.codigo_componente)");
                    mysqli_stmt_bind_param($st, $tp . 's', ...array_merge($bloco, [$hojeTxt]));
                    mysqli_stmt_execute($st);
                    foreach (mysqli_fetch_all(mysqli_stmt_get_result($st), MYSQLI_ASSOC) as $ld) {
                        $ediAtrasado[$ld['c']] = (float) $ld['q'];
                    }
                    mysqli_stmt_close($st);
                }

                // Classifica e grava o lote
                $lote = date('YmdHis');
                $limiteEntrada = $hoje->modify('-' . SAP_DIAS_ENTRADA_RECENTE . ' days')->format('Y-m-d');
                $linhasGravar = [];
                foreach ($codigos as $codigo => $matU) {
                    $codigo = (string) $codigo;
                    $mrp = round($mrpTotal[$codigo] ?? 0.0, 4);
                    $sap = round($sapTotal[$matU], 4);
                    if (abs($mrp) < 0.0001 && abs($sap) < 0.0001) { continue; }
                    $dif = $sap - $mrp;
                    $pct = abs($mrp) > 0.0001 ? abs($dif) / abs($mrp) * 100 : 100.0;
                    $ue = $ultimaEntrada[$codigo] ?? null;
                    $ueData = $ue ? substr((string) $ue['d'], 0, 10) : null;
                    if ($pct <= SAP_LIMITE_OK) {
                        $classe = 'ok';
                    } elseif ($pct <= SAP_LIMITE_AJUSTAR) {
                        $classe = 'ajustar';
                    } elseif ($pct <= SAP_LIMITE_ANALISAR) {
                        $classe = 'analisar';
                    } else {
                        $classe = ($ueData !== null && $ueData >= $limiteEntrada) ? 'entrada' : 'recontagem';
                    }
                    // Planta do ajuste: onde o SAP tem mais estoque; senão, onde o MRP tem mais; senão, a da BOM
                    $plantaAjuste = '';
                    foreach ([$sapPorCentro[$matU] ?? [], $mrpPorPlanta[$codigo] ?? []] as $mapaPl) {
                        if ($mapaPl) { arsort($mapaPl); $plantaAjuste = (string) array_key_first($mapaPl); break; }
                    }
                    if ($plantaAjuste === '') { $plantaAjuste = normalizarPlantaMrp($bom[$matU]['planta'] ?? ''); }
                    $ueInfo = $ue ? trim(($ue['po'] !== '' ? 'PO ' . $ue['po'] : '') . ($ue['proc'] !== '' ? ' · ' . $ue['proc'] : '') . ' · qtd ' . numBr($ue['q']), ' ·') : null;
                    $linhasGravar[] = [
                        $lote, $agora, $usuario, mb_substr($nomeArq, 0, 255), $codigo,
                        mb_substr($bom[$matU]['descricao'] !== '' ? $bom[$matU]['descricao'] : ($sapTexto[$matU] ?? ''), 0, 255),
                        $plantaAjuste !== '' ? $plantaAjuste : null,
                        (string) $mrp, (string) $sap, (string) round($dif, 4), (string) round($pct, 2), $classe,
                        $ueData, $ueInfo !== null ? mb_substr($ueInfo, 0, 255) : null, (string) round($ediAtrasado[$codigo] ?? 0.0, 4),
                    ];
                }
                if (empty($linhasGravar)) {
                    $erro = 'Nenhum componente da BOM encontrado no arquivo.';
                } else {
                    mysqli_begin_transaction($conn);
                    try {
                        foreach (array_chunk($linhasGravar, 300) as $loteIns) {
                            $sql = 'INSERT INTO conferencia_sap (lote, criado_em, usuario, arquivo, codigo_componente, descricao, planta_ajuste, estoque_mrp, estoque_sap, diferenca, pct, classe, ultima_entrada, ultima_entrada_info, edi_atrasado) VALUES '
                                . implode(', ', array_fill(0, count($loteIns), '(' . implode(',', array_fill(0, 15, '?')) . ')'));
                            $vals = array_merge(...$loteIns);
                            $st = mysqli_prepare($conn, $sql);
                            mysqli_stmt_bind_param($st, str_repeat('s', count($vals)), ...$vals);
                            mysqli_stmt_execute($st);
                            mysqli_stmt_close($st);
                        }
                        mysqli_commit($conn);
                    } catch (Throwable $e) {
                        mysqli_rollback($conn);
                        $erro = 'Erro ao gravar a conferência: ' . $e->getMessage();
                    }
                    if ($erro === null) {
                        header('Location: conferencia_sap.php?' . http_build_query(['lote' => $lote, 'imp' => count($linhasGravar), 'esp' => $especiaisFora, 'fora' => count($sapTotal) - count($codigos)]));
                        exit;
                    }
                }
            }
        }
    }
}

// ---------- Aplicar ajustes marcados ----------
if ($temTabela && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'aplicar') {
    $loteAp = preg_replace('/\D/', '', (string) ($_POST['lote'] ?? ''));
    $ids = array_values(array_filter(array_map('intval', (array) ($_POST['ids'] ?? [])), fn($i) => $i > 0));
    $aplicados = 0;
    if ($ids) {
        $stSel = mysqli_prepare($conn, "SELECT id, codigo_componente, descricao, planta_ajuste, estoque_sap FROM conferencia_sap WHERE id = ? AND lote = ? AND acao IS NULL");
        $stMrp = mysqli_prepare($conn, "SELECT SUM(COALESCE(CAST(estoque AS DECIMAL(18,4)), 0)) AS q FROM estoque WHERE TRIM(codigo_componente) = ?");
        $stIns = mysqli_prepare($conn, "INSERT INTO estoque (codigo_componente, descricao, estoque, planta, origem) VALUES (?, ?, ?, ?, 'ajuste_sap')");
        $stUp = mysqli_prepare($conn, "UPDATE conferencia_sap SET acao = 'ajustado', acao_por = ?, acao_em = ?, ajuste_qtd = ? WHERE id = ?");
        mysqli_begin_transaction($conn);
        try {
            foreach ($ids as $idAp) {
                mysqli_stmt_bind_param($stSel, 'is', $idAp, $loteAp);
                mysqli_stmt_execute($stSel);
                $lc = mysqli_fetch_assoc(mysqli_stmt_get_result($stSel));
                if (!$lc) { continue; }
                // Recalcula o MRP AGORA (pode ter mudado desde a importação): o total fica = SAP
                $codAp = (string) $lc['codigo_componente'];
                mysqli_stmt_bind_param($stMrp, 's', $codAp);
                mysqli_stmt_execute($stMrp);
                $mrpAgora = (float) (mysqli_fetch_assoc(mysqli_stmt_get_result($stMrp))['q'] ?? 0);
                $delta = round((float) $lc['estoque_sap'] - $mrpAgora, 4);
                if (abs($delta) > 0.0001) {
                    $plAp = $lc['planta_ajuste'] !== null && $lc['planta_ajuste'] !== '' ? (string) $lc['planta_ajuste'] : null;
                    $descAp = (string) ($lc['descricao'] ?? '');
                    mysqli_stmt_bind_param($stIns, 'ssds', $codAp, $descAp, $delta, $plAp);
                    mysqli_stmt_execute($stIns);
                }
                mysqli_stmt_bind_param($stUp, 'ssdi', $usuario, $agora, $delta, $idAp);
                mysqli_stmt_execute($stUp);
                $aplicados++;
            }
            mysqli_commit($conn);
        } catch (Throwable $e) {
            mysqli_rollback($conn);
            header('Location: conferencia_sap.php?' . http_build_query(['lote' => $loteAp, 'erro_ap' => $e->getMessage()]));
            exit;
        }
    }
    header('Location: conferencia_sap.php?' . http_build_query(['lote' => $loteAp, 'classe' => (string) ($_POST['classe_atual'] ?? ''), 'aplicados' => $aplicados]));
    exit;
}

// ---------- Lote em tela ----------
$lotes = [];
$lote = preg_replace('/\D/', '', (string) ($_GET['lote'] ?? ''));
$classeFiltro = (string) ($_GET['classe'] ?? '');
if (!isset($classes[$classeFiltro]) && $classeFiltro !== 'todas') { $classeFiltro = ''; }
$linhas = [];
$contagem = array_fill_keys(array_keys($classes), 0);
if ($temTabela) {
    $resL = mysqli_query($conn, "SELECT lote, MIN(criado_em) AS criado_em, MAX(usuario) AS usuario, MAX(arquivo) AS arquivo, COUNT(*) AS n,
            SUM(CASE WHEN classe IN ('ajustar', 'analisar', 'entrada', 'recontagem') THEN 1 ELSE 0 END) AS divergentes,
            SUM(CASE WHEN acao = 'ajustado' THEN 1 ELSE 0 END) AS ajustados
        FROM conferencia_sap GROUP BY lote ORDER BY lote DESC LIMIT 15");
    while ($resL && ($l = mysqli_fetch_assoc($resL))) { $lotes[] = $l; }
    if ($lote === '' && $lotes) { $lote = (string) $lotes[0]['lote']; }
    if ($lote !== '') {
        $st = mysqli_prepare($conn, "SELECT * FROM conferencia_sap WHERE lote = ?");
        mysqli_stmt_bind_param($st, 's', $lote);
        mysqli_stmt_execute($st);
        $todasLinhas = mysqli_fetch_all(mysqli_stmt_get_result($st), MYSQLI_ASSOC);
        mysqli_stmt_close($st);
        foreach ($todasLinhas as $l) { $contagem[$l['classe']] = ($contagem[$l['classe']] ?? 0) + 1; }
        $ordem = array_flip(array_keys($classes));
        $linhas = array_values(array_filter($todasLinhas, fn($l) => $classeFiltro === 'todas' || ($classeFiltro === '' ? $l['classe'] !== 'ok' : $l['classe'] === $classeFiltro)));
        usort($linhas, fn($a, $b) => [$ordem[$a['classe']] ?? 9, -(float) $a['pct']] <=> [$ordem[$b['classe']] ?? 9, -(float) $b['pct']]);
    }
}
// Comprador e Projeto de cada componente (da BOM, na hora)
$infoBom = [];
$codigosTela = array_values(array_unique(array_map(fn($l) => (string) $l['codigo_componente'], $linhas)));
foreach (array_chunk($codigosTela, 400) as $blocoB) {
    $phB = implode(',', array_fill(0, count($blocoB), '?'));
    $stB = mysqli_prepare($conn, "SELECT TRIM(codigo_componente) AS c,
            GROUP_CONCAT(DISTINCT NULLIF(TRIM(comprador), '') ORDER BY TRIM(comprador) SEPARATOR ', ') AS comprador,
            GROUP_CONCAT(DISTINCT NULLIF(TRIM(projeto), '') ORDER BY TRIM(projeto) SEPARATOR ', ') AS projeto,
            GROUP_CONCAT(DISTINCT NULLIF(TRIM(fornecedor), '') ORDER BY TRIM(fornecedor) SEPARATOR ', ') AS fornecedor
        FROM bomnova WHERE TRIM(codigo_componente) IN ($phB) AND (mrp IS NULL OR UPPER(TRIM(mrp)) <> 'N')
        GROUP BY TRIM(codigo_componente)");
    mysqli_stmt_bind_param($stB, str_repeat('s', count($blocoB)), ...$blocoB);
    mysqli_stmt_execute($stB);
    foreach (mysqli_fetch_all(mysqli_stmt_get_result($stB), MYSQLI_ASSOC) as $lb) {
        $infoBom[$lb['c']] = ['comprador' => (string) ($lb['comprador'] ?? ''), 'projeto' => (string) ($lb['projeto'] ?? ''), 'fornecedor' => (string) ($lb['fornecedor'] ?? '')];
    }
    mysqli_stmt_close($stB);
}

// ---------- Exportar CSV (o que está filtrado na tela) ----------
if (($_GET['exportar'] ?? '') === 'csv' && $temTabela && $lote !== '') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="conferencia-sap-' . $lote . ($classeFiltro !== '' ? '-' . $classeFiltro : '') . '.csv"');
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Componente', 'Descrição', 'Fornecedor', 'Comprador', 'Projeto', 'Estoque MRP', 'Estoque SAP', 'Diferença (SAP − MRP)', '%', 'Classificação', 'Última entrada', 'Qtd da entrada', 'Última PO', 'Último processo', 'EDI pendente atrasado', 'Situação'], ';', '"', '');
    foreach ($linhas as $l) {
        $pe = partesUltimaEntrada($l['ultima_entrada_info'] ?? '');
        $ib = $infoBom[(string) $l['codigo_componente']] ?? ['comprador' => '', 'projeto' => '', 'fornecedor' => ''];
        fputcsv($out, [
            $l['codigo_componente'], $l['descricao'], $ib['fornecedor'], $ib['comprador'], $ib['projeto'], numBr($l['estoque_mrp'], 2), numBr($l['estoque_sap'], 2), numBr($l['diferenca'], 2),
            numBr($l['pct'], 2) . '%', strip_tags($classes[$l['classe']][0] ?? $l['classe']),
            $l['ultima_entrada'] ? date('d/m/Y', strtotime($l['ultima_entrada'])) : '', $pe['qtd'], $pe['po'], $pe['processo'],
            numBr($l['edi_atrasado'], 2), $l['acao'] === 'ajustado' ? 'Ajustado por ' . $l['acao_por'] : '',
        ], ';', '"', '');
    }
    fclose($out);
    exit;
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Conferência com SAP</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="assets/dashboard.css" rel="stylesheet">
    <style>
        .dashboard-container { max-width: 98vw !important; }
        .tabela-sap td, .tabela-sap th { vertical-align: middle; white-space: nowrap; }
        .tabela-sap td.desc { max-width: 280px; overflow: hidden; text-overflow: ellipsis; }
        .tabela-sap .num { text-align: right; }
        .tabela-sap tr.linha-marcada td { background: #f0faf3; }
        .filtro-classe .btn { font-size: .8rem; }
    </style>
</head>
<body>
    <header class="topbar">
        <div class="container-fluid dashboard-container d-flex flex-wrap align-items-center justify-content-between gap-3">
            <div>
                <span class="eyebrow">Supply Chain • Planejamento de materiais</span>
                <h1>Conferência com SAP</h1>
                <p class="mb-0">Estoque do MRP × export do SAP (Utilização livre + Em ctrl. qualidade, total de todas as plantas)</p>
            </div>
            <nav class="d-flex flex-wrap gap-2" aria-label="Ações do sistema">
                <a class="btn btn-light btn-sm" href="index.php">🏠 Dashboard</a>
                <a class="btn btn-outline-light btn-sm" href="estoque.php">Estoque</a>
                <a class="btn btn-outline-light btn-sm" href="programacao.php">Programação</a>
                <a class="btn btn-outline-light btn-sm" href="edi.php">EDI</a>
                <a class="btn btn-outline-light btn-sm" href="evolucao_geral.php">Evolução geral</a>
            </nav>
        </div>
    </header>

    <main class="container-fluid dashboard-container py-4">
        <?php if (!$temTabela): ?>
            <div class="alert alert-warning">
                Falta criar a tabela de histórico no banco. Rode uma vez:
<pre class="mb-0 mt-2 small">CREATE TABLE controle_mrp.conferencia_sap (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  lote VARCHAR(20) NOT NULL,
  criado_em DATETIME NOT NULL,
  usuario VARCHAR(100) NULL,
  arquivo VARCHAR(255) NULL,
  codigo_componente VARCHAR(60) NOT NULL,
  descricao VARCHAR(255) NULL,
  planta_ajuste VARCHAR(10) NULL,
  estoque_mrp DECIMAL(18,4) NULL,
  estoque_sap DECIMAL(18,4) NULL,
  diferenca DECIMAL(18,4) NULL,
  pct DECIMAL(10,2) NULL,
  classe VARCHAR(20) NULL,
  ultima_entrada DATE NULL,
  ultima_entrada_info VARCHAR(255) NULL,
  edi_atrasado DECIMAL(18,4) NULL,
  acao VARCHAR(20) NULL,
  acao_por VARCHAR(100) NULL,
  acao_em DATETIME NULL,
  ajuste_qtd DECIMAL(18,4) NULL,
  KEY idx_lote (lote),
  KEY idx_componente (codigo_componente)
);</pre>
            </div>
        <?php endif; ?>

        <?php if ($erro): ?><div class="alert alert-danger py-2">❌ <?php echo hs($erro); ?></div><?php endif; ?>
        <?php if (isset($_GET['imp'])): ?>
            <div class="alert alert-success py-2">✅ Conferência feita: <?php echo (int) $_GET['imp']; ?> componente(s) da BOM comparados.
                <?php if ((int) ($_GET['fora'] ?? 0) > 0): ?><?php echo (int) $_GET['fora']; ?> material(is) do arquivo não estão na BOM (ignorados).<?php endif; ?>
                <?php if ((int) ($_GET['esp'] ?? 0) > 0): ?><?php echo (int) $_GET['esp']; ?> linha(s) de estoque especial (O / V) ficaram de fora.<?php endif; ?></div>
        <?php endif; ?>
        <?php if (isset($_GET['aplicados'])): ?><div class="alert alert-success py-2">✅ <?php echo (int) $_GET['aplicados']; ?> ajuste(s) aplicado(s) no estoque do MRP (origem "ajuste SAP").</div><?php endif; ?>
        <?php if (isset($_GET['erro_ap'])): ?><div class="alert alert-danger py-2">❌ Nada foi ajustado: <?php echo hs($_GET['erro_ap']); ?></div><?php endif; ?>

        <?php if ($temTabela): ?>
        <section class="filter-panel mb-4">
            <form method="POST" enctype="multipart/form-data" class="row g-2 align-items-end">
                <input type="hidden" name="acao" value="importar">
                <div class="col-12 col-md-6">
                    <label class="form-label">Export de estoque do SAP (XLSX ou CSV, do jeito que sai do SAP)</label>
                    <input type="file" name="arquivo" accept=".xlsx,.csv" class="form-control" required>
                </div>
                <div class="col-12 col-md-2 d-grid">
                    <button class="btn btn-primary" type="submit">📋 Conferir</button>
                </div>
                <div class="col-12">
                    <small class="text-muted">
                        Soma <strong>Utilização livre + Em ctrl.qualidade</strong> de todas as plantas e depósitos (linhas com Estoque especial O / V ficam de fora) e compara com o <strong>total</strong> do estoque do MRP.
                        <strong>%</strong> = diferença ÷ estoque do MRP.
                        Até <?php echo (int) SAP_LIMITE_OK; ?>% = OK · <?php echo (int) SAP_LIMITE_OK; ?>–<?php echo (int) SAP_LIMITE_AJUSTAR; ?>% = Ajustar · <?php echo (int) SAP_LIMITE_AJUSTAR; ?>–<?php echo (int) SAP_LIMITE_ANALISAR; ?>% = Analisar ·
                        acima de <?php echo (int) SAP_LIMITE_ANALISAR; ?>%: entrada nos últimos <?php echo SAP_DIAS_ENTRADA_RECENTE; ?> dias = Entrada não lançada?, senão = Recontagem.
                    </small>
                </div>
            </form>
        </section>

        <?php if ($lotes): ?>
        <details class="table-card mb-4 p-3"<?php echo $lote === '' ? ' open' : ''; ?>>
            <summary class="fw-bold" style="cursor:pointer">🕑 Histórico de conferências</summary>
            <div class="table-responsive mt-2">
                <table class="table table-sm mb-0">
                    <thead><tr><th>Data</th><th>Quem</th><th>Arquivo</th><th class="text-end">Componentes</th><th class="text-end">Divergentes</th><th class="text-end">Ajustados</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($lotes as $lt): ?>
                        <tr class="<?php echo (string) $lt['lote'] === $lote ? 'table-primary' : ''; ?>">
                            <td><?php echo hs(date('d/m/Y H:i', strtotime((string) $lt['criado_em']))); ?></td>
                            <td><?php echo hs($lt['usuario'] ?: '—'); ?></td>
                            <td><?php echo hs($lt['arquivo'] ?: '—'); ?></td>
                            <td class="text-end"><?php echo (int) $lt['n']; ?></td>
                            <td class="text-end"><?php echo (int) $lt['divergentes']; ?></td>
                            <td class="text-end"><?php echo (int) $lt['ajustados']; ?></td>
                            <td><a href="?lote=<?php echo urlencode((string) $lt['lote']); ?>">abrir</a></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </details>
        <?php endif; ?>

        <?php if ($lote !== ''): ?>
        <form method="POST" id="form-ajustes">
            <input type="hidden" name="acao" value="aplicar">
            <input type="hidden" name="lote" value="<?php echo hs($lote); ?>">
            <input type="hidden" name="classe_atual" value="<?php echo hs($classeFiltro); ?>">
            <section class="table-card">
                <div class="table-toolbar flex-wrap gap-2">
                    <div>
                        <span class="eyebrow text-primary">Resultado</span>
                        <h2>Conferência de <?php echo hs(DateTimeImmutable::createFromFormat('YmdHis', $lote) ? DateTimeImmutable::createFromFormat('YmdHis', $lote)->format('d/m/Y H:i') : $lote); ?></h2>
                        <div class="btn-group btn-group-sm filtro-classe mt-1" role="group">
                            <a class="btn <?php echo $classeFiltro === '' ? 'btn-dark' : 'btn-outline-dark'; ?>" href="?lote=<?php echo urlencode($lote); ?>">Divergentes (<?php echo array_sum($contagem) - $contagem['ok']; ?>)</a>
                            <?php foreach ($classes as $cl => [$rot, $cor]): ?>
                                <a class="btn <?php echo $classeFiltro === $cl ? 'btn-' . $cor : 'btn-outline-' . $cor; ?>" href="?lote=<?php echo urlencode($lote); ?>&classe=<?php echo $cl; ?>"><?php echo hs($rot); ?> (<?php echo (int) $contagem[$cl]; ?>)</a>
                            <?php endforeach; ?>
                            <a class="btn <?php echo $classeFiltro === 'todas' ? 'btn-secondary' : 'btn-outline-secondary'; ?>" href="?lote=<?php echo urlencode($lote); ?>&classe=todas">Todas (<?php echo array_sum($contagem); ?>)</a>
                        </div>
                    </div>
                    <div class="d-flex flex-wrap gap-2 align-items-center">
                        <span class="small text-muted" id="contador-ajuste"></span>
                        <button type="submit" class="btn btn-success btn-sm" id="btn-aplicar">✅ Aplicar ajustes marcados</button>
                        <a class="btn btn-outline-primary btn-sm" href="?lote=<?php echo urlencode($lote); ?>&classe=<?php echo urlencode($classeFiltro); ?>&exportar=csv">Exportar CSV</a>
                    </div>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm table-hover tabela-sap mb-0">
                        <thead>
                            <tr>
                                <th class="text-center"><input type="checkbox" id="marcar-todas" title="Marcar todas"></th>
                                <th>Componente</th>
                                <th>Descrição</th>
                                <th title="Da BOM">Fornecedor</th>
                                <th title="Da BOM">Comprador</th>
                                <th title="Da BOM">Projeto</th>
                                <th class="num">Estoque MRP</th>
                                <th class="num">Estoque SAP</th>
                                <th class="num" title="SAP − MRP: positivo = SAP tem mais">Diferença</th>
                                <th class="num" title="Diferença ÷ estoque do MRP">%</th>
                                <th>Classificação</th>
                                <th title="Última entrada recebida/Atendida na Programação">Última entrada</th>
                                <th title="PO / Processo da última entrada">Última PO / Processo</th>
                                <th class="num" title="Demanda do EDI com data passada ainda Pendente (não baixada no MRP) — deixa o MRP maior que o SAP">EDI atrasado</th>
                                <th>Situação</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php if (empty($linhas)): ?>
                            <tr><td colspan="15" class="text-center text-muted py-4">Nenhum componente nesta classificação.</td></tr>
                        <?php endif; ?>
                        <?php foreach ($linhas as $l):
                            $jaAjustado = $l['acao'] === 'ajustado';
                            $marcadoPadrao = !$jaAjustado && $l['classe'] === 'ajustar';
                            [$rotCl, $corCl, $ajudaCl] = $classes[$l['classe']] ?? [$l['classe'], 'secondary', ''];
                            $dif = (float) $l['diferenca'];
                            $ueRecente = $l['ultima_entrada'] && $l['classe'] === 'entrada'; ?>
                            <tr class="<?php echo $marcadoPadrao ? 'linha-marcada' : ''; ?>">
                                <td class="text-center">
                                    <?php if (!$jaAjustado && $l['classe'] !== 'ok'): ?>
                                        <input type="checkbox" name="ids[]" value="<?php echo (int) $l['id']; ?>" class="js-ajuste" <?php echo $marcadoPadrao ? 'checked' : ''; ?> title="Ajustar o MRP para o total do SAP">
                                    <?php endif; ?>
                                </td>
                                <td><a href="detalhe_componente.php?codigo=<?php echo urlencode((string) $l['codigo_componente']); ?>"><strong><?php echo hs($l['codigo_componente']); ?></strong></a></td>
                                <td class="desc" title="<?php echo hs($l['descricao']); ?>"><?php echo hs($l['descricao'] ?: '—'); ?></td>
                                <?php $ib = $infoBom[(string) $l['codigo_componente']] ?? ['comprador' => '', 'projeto' => '', 'fornecedor' => '']; ?>
                                <td title="<?php echo hs($ib['fornecedor']); ?>" style="cursor:help"><?php echo hs(resumoLista($ib['fornecedor'])); ?></td>
                                <td title="<?php echo hs($ib['comprador']); ?>"><?php echo hs($ib['comprador'] !== '' ? $ib['comprador'] : '—'); ?></td>
                                <td title="<?php echo hs($ib['projeto']); ?>" style="cursor:help"><?php echo hs(resumoLista($ib['projeto'])); ?></td>
                                <td class="num"><?php echo numBr($l['estoque_mrp']); ?></td>
                                <td class="num"><?php echo numBr($l['estoque_sap']); ?></td>
                                <td class="num fw-bold <?php echo $dif < 0 ? 'text-danger' : ($dif > 0 ? 'text-success' : ''); ?>"><?php echo ($dif > 0 ? '+' : '') . numBr($dif); ?></td>
                                <td class="num"><?php echo numBr($l['pct'], 2); ?>%</td>
                                <td><span class="badge bg-<?php echo $corCl; ?>-subtle text-dark border" title="<?php echo hs($ajudaCl); ?>"><?php echo hs($rotCl); ?></span></td>
                                <?php $pe = partesUltimaEntrada($l['ultima_entrada_info'] ?? ''); ?>
                                <td class="<?php echo $ueRecente ? 'fw-bold text-warning-emphasis' : ''; ?>">
                                    <?php if ($l['ultima_entrada']): ?>
                                        <?php echo hs(date('d/m/Y', strtotime((string) $l['ultima_entrada']))); ?>
                                        <?php if ($pe['qtd'] !== ''): ?><small class="d-block text-muted">qtd <?php echo hs($pe['qtd']); ?></small><?php endif; ?>
                                    <?php else: ?><span class="text-muted">—</span><?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($pe['po'] === '' && $pe['processo'] === ''): ?><span class="text-muted">—</span><?php endif; ?>
                                    <?php if ($pe['po'] !== ''): ?><div><span class="text-muted small">PO</span> <?php echo hs($pe['po']); ?></div><?php endif; ?>
                                    <?php if ($pe['processo'] !== ''): ?><div><span class="text-muted small">Proc.</span> <?php echo hs($pe['processo']); ?></div><?php endif; ?>
                                </td>
                                <td class="num <?php echo (float) $l['edi_atrasado'] > 0 ? 'text-danger fw-bold' : 'text-muted'; ?>"><?php echo (float) $l['edi_atrasado'] > 0 ? numBr($l['edi_atrasado']) : '—'; ?></td>
                                <td class="small">
                                    <?php if ($jaAjustado): ?>
                                        ✅ Ajustado (<?php echo ((float) $l['ajuste_qtd'] > 0 ? '+' : '') . numBr($l['ajuste_qtd']); ?><?php echo $l['planta_ajuste'] ? ' na ' . hs($l['planta_ajuste']) : ''; ?>) por <?php echo hs($l['acao_por'] ?: '—'); ?> em <?php echo hs(date('d/m H:i', strtotime((string) $l['acao_em']))); ?>
                                    <?php else: ?><span class="text-muted">—</span><?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        </form>
        <?php endif; ?>
        <?php endif; ?>
    </main>
    <script>
        (function () {
            const form = document.getElementById('form-ajustes');
            if (!form) return;
            const caixas = Array.from(form.querySelectorAll('input.js-ajuste'));
            const todas = document.getElementById('marcar-todas');
            const contador = document.getElementById('contador-ajuste');
            const botao = document.getElementById('btn-aplicar');
            const atualizar = () => {
                const n = caixas.filter((c) => c.checked).length;
                contador.textContent = n + ' marcada(s)';
                botao.disabled = n === 0;
                caixas.forEach((c) => c.closest('tr').classList.toggle('linha-marcada', c.checked));
                if (todas) { todas.checked = n > 0 && n === caixas.length; todas.indeterminate = n > 0 && n < caixas.length; }
            };
            caixas.forEach((c) => c.addEventListener('change', atualizar));
            if (todas) todas.addEventListener('change', () => { caixas.forEach((c) => { c.checked = todas.checked; }); atualizar(); });
            form.addEventListener('submit', (e) => {
                const n = caixas.filter((c) => c.checked).length;
                if (!confirm('Ajustar ' + n + ' componente(s)? O estoque do MRP de cada um passa a ser o total do SAP (fica um lançamento "ajuste SAP" no histórico do estoque).')) e.preventDefault();
            });
            atualizar();
        })();
    </script>
</body>
</html>
