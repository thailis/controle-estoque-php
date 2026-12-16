<?php
// excesso.php — Controle (excesso e obsolescência) + Fim de projeto
//
// 1) PROJETOS / VOLUMES (tabela projeto_volume): uma linha por SAP PN (= material da BOM/EDI)
//    com OEM, projeto, modelo, SOP, EOP, Lifecycle volume etc. Anos/Annual/Monthly/Weekly/Daily
//    são calculados. Fim = último dia do mês do EOP (SOP/EOP em mm/aaaa) e vale no MRP inteiro (condicaoFimProjetoSql /
//    carregarFimProjetoComponentes em mrp_calculo.php): demanda do EDI do material depois do
//    fim é ignorada e componente só de materiais encerrados não tem compra depois do fim.
//    Coluna Tipo: vem da BOM pelo SAP PN (mesma regra do EDI — Tipo da linha do próprio
//    material; senão o que mais aparece). O digitado/editado (coluna descricao) tem prioridade;
//    vazio → Tipo da BOM.
// Duplo clique edita: todos os campos digitados de Projetos, o texto das notas, a quantidade
// do defeito e o nº do processo/PO. Os calculados (Anos, volumes, Estoque, A chegar) não.
// 2) LISTA: SÓ os componentes com nota ativa (lançada no quadro "Nova nota" — tem que ser
//    item da BOM). Pra cada um mostra estoque, cobertura e a situação:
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

// SOP/EOP em mês/ano: colunas sop_mes / eop_mes (DATE, dia 01). sop/eop (ano) continuam gravados juntos.
$tabelaVolOk = tabelaTemColunaMrp($conn, 'projeto_volume', 'sap_pn') && tabelaTemColunaMrp($conn, 'projeto_volume', 'eop_mes');
// Campos digitados (os volumes por ano/mês/semana/dia são calculados)
const VOL_CAMPOS = [
    'oem' => ['OEM', 60], 'projeto' => ['Projeto', 100], 'modelo' => ['Modelo', 100], 'item' => ['Item', 100],
    'oem_pn' => ['OEM PN', 60], 'sap_pn' => ['SAP PN', 40], 'descricao' => ['Tipo', 255], // coluna descricao no banco = Tipo na tela
    'sop' => ['SOP', 7], 'eop' => ['EOP', 7], 'lifecycle_volume' => ['Lifecycle Volume', 20],
    'pm' => ['PM', 100], 'engenheiro' => ['Engenheiro', 100],
];

// Quantidade: sem casas se for inteira; senão até 2 casas (ex.: 12,5)
function nxq($v): string
{
    $f = (float) $v;
    return abs($f - round($f)) < 0.0001 ? nx($f) : rtrim(rtrim(nx($f, 2), '0'), ',');
}
function numeroBr(string $v): ?float
{
    $v = trim($v);
    if ($v === '') { return null; }
    // Formato brasileiro: ponto = milhar, vírgula = decimal (ex.: 1.500,05). Ponto fora do
    // padrão de milhar (ex.: "1.5") é recusado — antes virava 15.
    $v = str_replace(' ', '', $v);
    if (!preg_match('/^-?(\d+|\d{1,3}(\.\d{3})+)(,\d+)?$/', $v)) { return null; }
    return (float) str_replace(['.', ','], ['', '.'], $v);
}
// 'AAAA-MM-01' → 'MM/AAAA'
function mesAnoBr(?string $d): string
{
    return ($d !== null && preg_match('/^(\d{4})-(\d{2})/', $d, $m)) ? $m[2] . '/' . $m[1] : '';
}
// Anos = (EOP − SOP em meses) ÷ 12; Annual = Lifecycle ÷ Anos; Monthly = Annual ÷ 12; Weekly = Annual ÷ 48; Daily = Monthly ÷ 24
function volumesCalculados(array $l): array
{
    $anos = null;
    if (!empty($l['sop_mes']) && !empty($l['eop_mes'])) {
        [$sa, $sm] = array_map('intval', explode('-', substr((string) $l['sop_mes'], 0, 7)));
        [$ea, $em] = array_map('intval', explode('-', substr((string) $l['eop_mes'], 0, 7)));
        $anos = (($ea * 12 + $em) - ($sa * 12 + $sm) + 1) / 12; // conta o mês do SOP e o do EOP (01 a 12/2026 = 12 meses)
    }
    $life = $l['lifecycle_volume'] !== null ? (float) $l['lifecycle_volume'] : null;
    $anual = ($anos !== null && $anos > 0 && $life !== null) ? $life / $anos : null;
    return [
        'anos' => $anos, 'anual' => $anual,
        'mensal' => $anual !== null ? $anual / 12 : null,
        'semanal' => $anual !== null ? $anual / 48 : null,
        'diario' => $anual !== null ? $anual / 12 / 24 : null,
    ];
}
// Tipo da BOM por material (mesma regra do EDI): o Tipo da linha em que o componente é o
// próprio material; senão o Tipo que mais aparece nas linhas daquele material.
function tiposBomPorMaterial(mysqli $conn, array $materiais): array
{
    $materiais = array_values(array_unique(array_filter(array_map(fn($m) => trim((string) $m), $materiais), fn($m) => $m !== '')));
    if (empty($materiais) || !tabelaTemColunaMrp($conn, 'bomnova', 'tipo')) {
        return [];
    }
    $tanque = [];
    $contagem = [];
    foreach (array_chunk($materiais, 400) as $bloco) {
        $ph = implode(',', array_fill(0, count($bloco), '?'));
        $stmt = mysqli_prepare($conn, "SELECT TRIM(material) AS m, TRIM(codigo_componente) AS c, TRIM(COALESCE(tipo, '')) AS t
            FROM bomnova WHERE TRIM(material) IN ($ph)");
        mysqli_stmt_bind_param($stmt, str_repeat('s', count($bloco)), ...$bloco);
        mysqli_stmt_execute($stmt);
        foreach (mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC) as $l) {
            if ($l['t'] === '') { continue; }
            if ($l['c'] === $l['m']) { $tanque[$l['m']] = $l['t']; }
            $contagem[$l['m']][$l['t']] = ($contagem[$l['m']][$l['t']] ?? 0) + 1;
        }
        mysqli_stmt_close($stmt);
    }
    $tipos = [];
    foreach ($materiais as $m) {
        if (isset($tanque[$m])) {
            $tipos[$m] = $tanque[$m];
        } elseif (!empty($contagem[$m])) {
            arsort($contagem[$m]);
            $tipos[$m] = (string) array_key_first($contagem[$m]);
        }
    }
    return $tipos;
}
// Valida/normaliza um campo; retorna [valor, erro]
function valorCampoVolume(string $campo, string $valor): array
{
    $valor = trim(preg_replace('/\s+/', ' ', $valor));
    if ($campo === 'sop' || $campo === 'eop') {
        // mm/aaaa (aceita m/aaaa e mm-aaaa) → 'AAAA-MM-01'
        if ($valor === '') { return [null, null]; }
        if (!preg_match('/^(\d{1,2})\s*[\/\-.]\s*(\d{4})$/', $valor, $m) || (int) $m[1] < 1 || (int) $m[1] > 12 || (int) $m[2] < 2000 || (int) $m[2] > 2100) {
            return [null, 'Use mês/ano: mm/aaaa (ex.: 03/2026).'];
        }
        return [sprintf('%04d-%02d-01', (int) $m[2], (int) $m[1]), null];
    }
    if ($campo === 'lifecycle_volume') {
        if ($valor === '') { return [null, null]; }
        $n = numeroBr($valor);
        return ($n !== null && $n >= 0) ? [$n, null] : [null, 'Volume inválido — use o formato 1.500,05 (vírgula para decimal).'];
    }
    if ($campo === 'sap_pn' && $valor === '') { return [null, 'SAP PN é obrigatório.']; }
    return [$valor === '' ? null : mb_substr($valor, 0, VOL_CAMPOS[$campo][1]), null];
}
$tabelaNotaOk = tabelaTemColunaMrp($conn, 'componente_nota', 'tipo');
// Coluna referencia: NULL = componente; 'processo' / 'po' = nota livre (não mexe no MRP)
$colRefNotaOk = $tabelaNotaOk && tabelaTemColunaMrp($conn, 'componente_nota', 'referencia');
const NOTA_REFS = ['processo' => 'Processo', 'po' => 'PO'];
// Coluna finalizado: nota finalizada fica na lista mas perde o efeito (defeito volta pro estoque, parado volta a sugerir compra)
$colFinOk = $tabelaNotaOk && tabelaTemColunaMrp($conn, 'componente_nota', 'finalizado');

// ---------- Situação da nota: Pendente ⇄ Finalizado (por nota) ----------
if ($colFinOk && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'alternar_situacao_nota') {
    exigirComprador();
    $codNota = trim((string) ($_POST['codigo'] ?? ''));
    $idNota = (int) ($_POST['id'] ?? 0);
    $voltaQs = (string) ($_POST['voltar'] ?? '');
    $autor = mb_substr(trim(nomeUsuarioLogado()), 0, 100);
    $agoraSp = (new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d H:i:s');
    $stmtN = mysqli_prepare($conn, "UPDATE componente_nota
        SET finalizado_em = CASE WHEN COALESCE(finalizado, 0) = 1 THEN NULL ELSE ? END,
            finalizado_por = CASE WHEN COALESCE(finalizado, 0) = 1 THEN NULL ELSE ? END,
            finalizado = CASE WHEN COALESCE(finalizado, 0) = 1 THEN 0 ELSE 1 END -- por último: o MySQL/TiDB aplica o SET em ordem
        WHERE id = ? AND TRIM(codigo_componente) = ? AND ativo = 1");
    mysqli_stmt_bind_param($stmtN, 'ssis', $agoraSp, $autor, $idNota, $codNota);
    mysqli_stmt_execute($stmtN);
    mysqli_stmt_close($stmtN);
    header('Location: excesso.php' . ($voltaQs !== '' ? '?' . $voltaQs : '') . '#c-' . rawurlencode($codNota));
    exit;
}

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
    // Processo / PO: texto livre, só nota (sem BOM, sem efeito no MRP)
    $refNota = (string) ($_POST['referencia'] ?? 'componente');
    if (isset(NOTA_REFS[$refNota])) {
        $txtNota = mb_substr(trim((string) ($_POST['texto'] ?? '')), 0, 2000);
        $codNota = mb_substr(trim(preg_replace('/\s+/', ' ', $codNota)), 0, 40);
        if (!$colRefNotaOk || $codNota === '' || $txtNota === '') {
            header('Location: ' . $volta . (str_contains($volta, '?') ? '&' : '?') . 'nota=' . ($colRefNotaOk ? 'erro' : 'sem_coluna'));
            exit;
        }
        $autor = mb_substr(trim(nomeUsuarioLogado()), 0, 100);
        $agoraSp = (new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d H:i:s');
        $plNull = null;
        $qtdNull = null;
        $tipoLivre = 'nota';
        $stmtN = mysqli_prepare($conn, "INSERT INTO componente_nota (codigo_componente, referencia, planta, tipo, quantidade, texto, criado_por, criado_em, ativo) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1)");
        mysqli_stmt_bind_param($stmtN, 'ssssdsss', $codNota, $refNota, $plNull, $tipoLivre, $qtdNull, $txtNota, $autor, $agoraSp);
        mysqli_stmt_execute($stmtN);
        mysqli_stmt_close($stmtN);
        header('Location: ' . $volta . '#notas-livres');
        exit;
    }
    $tipoNota = (string) ($_POST['tipo_nota'] ?? 'nota');
    if (!in_array($tipoNota, ['nota', 'defeito', 'parado'], true)) { $tipoNota = 'nota'; }
    $txtNota = mb_substr(trim((string) ($_POST['texto'] ?? '')), 0, 2000);
    $qtdTxt = str_replace(' ', '', trim((string) ($_POST['quantidade'] ?? ''))); // formato brasileiro: 1.500,05
    $qtdNota = $tipoNota === 'defeito' && preg_match('/^(\d+|\d{1,3}(\.\d{3})+)(,\d+)?$/', $qtdTxt) ? (float) str_replace(['.', ','], ['', '.'], $qtdTxt) : null; // "1.5" é recusado (antes virava 15)
    if ($codNota === '' || $txtNota === '' || ($tipoNota === 'defeito' && ($qtdNota === null || $qtdNota <= 0))) {
        header('Location: ' . $volta . (str_contains($volta, '?') ? '&' : '?') . 'nota=erro#c-' . rawurlencode($codNota));
        exit;
    }
    // Só item da BOM (MRP ≠ N); grava com o código exatamente como está na BOM
    $stmtBom = mysqli_prepare($conn, "SELECT TRIM(codigo_componente) AS c FROM bomnova WHERE UPPER(TRIM(codigo_componente)) = UPPER(?) AND (mrp IS NULL OR UPPER(TRIM(mrp)) <> 'N') LIMIT 1");
    mysqli_stmt_bind_param($stmtBom, 's', $codNota);
    mysqli_stmt_execute($stmtBom);
    $codBom = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtBom))['c'] ?? null;
    mysqli_stmt_close($stmtBom);
    if ($codBom === null) {
        header('Location: ' . $volta . (str_contains($volta, '?') ? '&' : '?') . 'nota=fora_bom&cod=' . rawurlencode($codNota));
        exit;
    }
    $codNota = (string) $codBom;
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

// ---------- Projetos / volumes: buscar na BOM pelo SAP PN (material) ou OEM PN (modelo) ----------
// Prefere a linha do próprio material (componente = material), que é a do conjunto.
// Linha da BOM pelo SAP PN (material) ou OEM PN (modelo): sap_pn, oem_pn, projeto, descricao (= Tipo). null se não achar.
function dadosBomVolume(mysqli $conn, string $sapB, string $oemB): ?array
{
    $sapB = trim($sapB);
    $oemB = trim($oemB);
    if ($sapB === '' && $oemB === '') { return null; }
    $sqlB = "SELECT TRIM(material) AS sap_pn, TRIM(COALESCE(modelo, '')) AS oem_pn, TRIM(COALESCE(projeto, '')) AS projeto, COALESCE(descricao, '') AS descricao
        FROM bomnova WHERE " . ($sapB !== '' ? "TRIM(material) = ?" : "UPPER(TRIM(modelo)) = UPPER(?)") . "
        ORDER BY CASE WHEN TRIM(codigo_componente) = TRIM(material) THEN 0 ELSE 1 END, CASE WHEN mrp IS NULL OR UPPER(TRIM(mrp)) <> 'N' THEN 0 ELSE 1 END
        LIMIT 1";
    $stmtB = mysqli_prepare($conn, $sqlB);
    $valB = $sapB !== '' ? $sapB : $oemB;
    mysqli_stmt_bind_param($stmtB, 's', $valB);
    mysqli_stmt_execute($stmtB);
    $lB = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtB));
    mysqli_stmt_close($stmtB);
    if (!$lB) { return null; }
    // Campo Tipo: o Tipo da BOM (igual ao EDI); sem Tipo na BOM, a 1ª linha da descrição
    $tipoB = tiposBomPorMaterial($conn, [$lB['sap_pn']])[$lB['sap_pn']] ?? '';
    $lB['descricao'] = $tipoB !== '' ? $tipoB : trim(preg_split('/\R/', (string) $lB['descricao'])[0] ?? '');
    return $lB;
}
if (($_GET['ajax'] ?? '') === 'bom_material') {
    header('Content-Type: application/json; charset=UTF-8');
    $lB = dadosBomVolume($conn, (string) ($_GET['sap_pn'] ?? ''), (string) ($_GET['oem_pn'] ?? ''));
    echo json_encode($lB ? ['ok' => true] + $lB : ['ok' => false]);
    exit;
}

// ---------- Projetos / volumes: incluir / excluir ----------
if ($tabelaVolOk && $_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['acao'] ?? '', ['salvar_volume', 'excluir_volume'], true)) {
    exigirComprador();
    if ($_POST['acao'] === 'excluir_volume') {
        $idV = (int) ($_POST['id'] ?? 0);
        $stmt = mysqli_prepare($conn, "DELETE FROM projeto_volume WHERE id = ?");
        mysqli_stmt_bind_param($stmt, 'i', $idV);
        mysqli_stmt_execute($stmt);
        header('Location: excesso.php?vol=excluido');
        exit;
    }
    $vals = [];
    foreach (array_keys(VOL_CAMPOS) as $campo) {
        [$v, $errV] = valorCampoVolume($campo, (string) ($_POST[$campo] ?? ''));
        if ($errV !== null) { header('Location: excesso.php?vol=erro&msg=' . rawurlencode($errV)); exit; }
        $vals[$campo] = $v;
    }
    if ($vals['sop'] !== null && $vals['eop'] !== null && $vals['eop'] < $vals['sop']) {
        header('Location: excesso.php?vol=erro&msg=' . rawurlencode('EOP não pode ser antes do SOP.'));
        exit;
    }
    $stmt = mysqli_prepare($conn, "SELECT id FROM projeto_volume WHERE TRIM(sap_pn) = ? LIMIT 1");
    mysqli_stmt_bind_param($stmt, 's', $vals['sap_pn']);
    mysqli_stmt_execute($stmt);
    $jaTem = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    if ($jaTem) {
        header('Location: excesso.php?vol=erro&msg=' . rawurlencode('O SAP PN ' . $vals['sap_pn'] . ' já está na lista — edite com duplo clique.'));
        exit;
    }
    $autor = mb_substr(trim(nomeUsuarioLogado()), 0, 100);
    $agoraSp = (new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d H:i:s');
    $sopAno = $vals['sop'] !== null ? (int) substr($vals['sop'], 0, 4) : null;
    $eopAno = $vals['eop'] !== null ? (int) substr($vals['eop'], 0, 4) : null;
    $stmt = mysqli_prepare($conn, "INSERT INTO projeto_volume (oem, projeto, modelo, item, oem_pn, sap_pn, descricao, sop, eop, sop_mes, eop_mes, lifecycle_volume, pm, engenheiro, atualizado_em, atualizado_por)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    mysqli_stmt_bind_param($stmt, 'sssssssiissdssss', $vals['oem'], $vals['projeto'], $vals['modelo'], $vals['item'], $vals['oem_pn'], $vals['sap_pn'], $vals['descricao'],
        $sopAno, $eopAno, $vals['sop'], $vals['eop'], $vals['lifecycle_volume'], $vals['pm'], $vals['engenheiro'], $agoraSp, $autor);
    mysqli_stmt_execute($stmt);
    header('Location: excesso.php?vol=ok#vol-' . rawurlencode((string) $vals['sap_pn']));
    exit;
}

// ---------- Notas: editar com duplo clique (texto, quantidade do defeito, nº do processo/PO) ----------
// Usa a mesma ação do inline-edit da página; o campo diz o que é.
if ($tabelaNotaOk && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'ajax_editar_volume'
    && in_array($_POST['campo'] ?? '', ['nota_texto', 'nota_qtd', 'livre_numero'], true)) {
    header('Content-Type: application/json; charset=UTF-8');
    if (!ehComprador()) {
        echo json_encode(['ok' => false, 'erro' => 'Você está como Visualizador e não pode editar.']);
        exit;
    }
    $idN = (int) ($_POST['id'] ?? 0);
    $campoN = (string) $_POST['campo'];
    $valorN = trim(preg_replace('/\s+/', ' ', (string) ($_POST['valor'] ?? '')));
    if ($campoN === 'nota_texto') {
        if ($valorN === '') { echo json_encode(['ok' => false, 'erro' => 'A nota não pode ficar vazia.']); exit; }
        $valorN = mb_substr($valorN, 0, 2000);
        $stmt = mysqli_prepare($conn, "UPDATE componente_nota SET texto = ? WHERE id = ? AND ativo = 1");
        mysqli_stmt_bind_param($stmt, 'si', $valorN, $idN);
        $exib = $valorN;
    } elseif ($campoN === 'nota_qtd') {
        $q = numeroBr($valorN);
        if ($q === null || $q <= 0) { echo json_encode(['ok' => false, 'erro' => 'Quantidade inválida — use o formato 1.500,05 (vírgula para decimal).']); exit; }
        $stmt = mysqli_prepare($conn, "UPDATE componente_nota SET quantidade = ? WHERE id = ? AND ativo = 1 AND tipo = 'defeito'");
        mysqli_stmt_bind_param($stmt, 'di', $q, $idN);
        $exib = nxq($q);
    } else {
        if (!$colRefNotaOk || $valorN === '') { echo json_encode(['ok' => false, 'erro' => 'Informe o número.']); exit; }
        $valorN = mb_substr($valorN, 0, 40);
        $stmt = mysqli_prepare($conn, "UPDATE componente_nota SET codigo_componente = ? WHERE id = ? AND ativo = 1 AND referencia IN ('processo', 'po')");
        mysqli_stmt_bind_param($stmt, 'si', $valorN, $idN);
        $exib = $valorN;
    }
    mysqli_stmt_execute($stmt);
    echo json_encode(['ok' => true, 'exibido' => $exib]);
    exit;
}

// ---------- Projetos / volumes: editar com duplo clique ----------
if ($tabelaVolOk && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'ajax_editar_volume') {
    header('Content-Type: application/json; charset=UTF-8');
    if (!ehComprador()) {
        echo json_encode(['ok' => false, 'erro' => 'Você está como Visualizador e não pode editar.']);
        exit;
    }
    $idV = (int) ($_POST['id'] ?? 0);
    $campo = (string) ($_POST['campo'] ?? '');
    if ($idV <= 0 || !isset(VOL_CAMPOS[$campo])) {
        echo json_encode(['ok' => false, 'erro' => 'Requisição inválida.']);
        exit;
    }
    [$v, $errV] = valorCampoVolume($campo, (string) ($_POST['valor'] ?? ''));
    if ($errV !== null) { echo json_encode(['ok' => false, 'erro' => $errV]); exit; }
    $stmt = mysqli_prepare($conn, "SELECT sop_mes AS sop, eop_mes AS eop FROM projeto_volume WHERE id = ?");
    mysqli_stmt_bind_param($stmt, 'i', $idV);
    mysqli_stmt_execute($stmt);
    $atual = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    if (!$atual) { echo json_encode(['ok' => false, 'erro' => 'Linha não encontrada.']); exit; }
    $sopN = $campo === 'sop' ? $v : ($atual['sop'] !== null ? substr((string) $atual['sop'], 0, 10) : null);
    $eopN = $campo === 'eop' ? $v : ($atual['eop'] !== null ? substr((string) $atual['eop'], 0, 10) : null);
    if ($sopN !== null && $eopN !== null && $eopN < $sopN) { echo json_encode(['ok' => false, 'erro' => 'EOP não pode ser antes do SOP.']); exit; }
    if ($campo === 'sap_pn') {
        $stmt = mysqli_prepare($conn, "SELECT id FROM projeto_volume WHERE TRIM(sap_pn) = ? AND id <> ? LIMIT 1");
        mysqli_stmt_bind_param($stmt, 'si', $v, $idV);
        mysqli_stmt_execute($stmt);
        $dup = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);
        if ($dup) { echo json_encode(['ok' => false, 'erro' => 'Esse SAP PN já está em outra linha.']); exit; }
    }
    $autor = mb_substr(trim(nomeUsuarioLogado()), 0, 100);
    $agoraSp = (new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d H:i:s');
    if (in_array($campo, ['sop', 'eop'], true)) {
        // grava o mês (sop_mes/eop_mes) e o ano junto (sop/eop)
        $anoV = $v !== null ? (int) substr($v, 0, 4) : null;
        $stmt = mysqli_prepare($conn, "UPDATE projeto_volume SET {$campo}_mes = ?, {$campo} = ?, atualizado_em = ?, atualizado_por = ? WHERE id = ?");
        mysqli_stmt_bind_param($stmt, 'sissi', $v, $anoV, $agoraSp, $autor, $idV);
    } else {
        $tipoV = $campo === 'lifecycle_volume' ? 'd' : 's';
        $stmt = mysqli_prepare($conn, "UPDATE projeto_volume SET {$campo} = ?, atualizado_em = ?, atualizado_por = ? WHERE id = ?");
        mysqli_stmt_bind_param($stmt, $tipoV . 'ssi', $v, $agoraSp, $autor, $idV);
    }
    mysqli_stmt_execute($stmt);
    $exibido = $v === null ? '—' : ($campo === 'lifecycle_volume' ? nx($v) : (in_array($campo, ['sop', 'eop'], true) ? mesAnoBr($v) : (string) $v));
    // Mudou SAP PN ou OEM PN → atualiza sozinho os outros campos que vêm da BOM
    // (SAP PN/OEM PN, Projeto; Tipo fica vazio = passa a mostrar o Tipo da BOM)
    if (in_array($campo, ['sap_pn', 'oem_pn'], true) && $v !== null) {
        $bomV = dadosBomVolume($conn, $campo === 'sap_pn' ? (string) $v : '', $campo === 'oem_pn' ? (string) $v : '');
        if ($bomV) {
            $novoSap = $campo === 'sap_pn' ? (string) $v : (string) $bomV['sap_pn'];
            // OEM PN mudou e o material achado já está em outra linha → não troca o SAP PN
            $stmt = mysqli_prepare($conn, "SELECT id FROM projeto_volume WHERE TRIM(sap_pn) = ? AND id <> ? LIMIT 1");
            mysqli_stmt_bind_param($stmt, 'si', $novoSap, $idV);
            mysqli_stmt_execute($stmt);
            $dupSap = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
            mysqli_stmt_close($stmt);
            if ($dupSap) { $novoSap = null; }
            $novoOem = $campo === 'oem_pn' ? (string) $v : ($bomV['oem_pn'] !== '' ? $bomV['oem_pn'] : null);
            $novoProj = $bomV['projeto'] !== '' ? $bomV['projeto'] : null;
            $stmt = mysqli_prepare($conn, "UPDATE projeto_volume SET sap_pn = COALESCE(?, sap_pn), oem_pn = COALESCE(?, oem_pn), projeto = COALESCE(?, projeto), descricao = NULL WHERE id = ?");
            mysqli_stmt_bind_param($stmt, 'sssi', $novoSap, $novoOem, $novoProj, $idV);
            mysqli_stmt_execute($stmt);
        }
    }
    echo json_encode(['ok' => true, 'exibido' => $exibido]);
    exit;
}

$hoje = new DateTimeImmutable('today');
$limite6 = $hoje->modify('+' . EXCESSO_MESES . ' months')->format('Y-m-d');
$tipoFiltro = (string) ($_GET['tipo'] ?? 'todos');
if (!in_array($tipoFiltro, ['todos', 'nota', 'defeito', 'parado'], true)) { $tipoFiltro = 'todos'; }
$busca = trim((string) ($_GET['busca'] ?? ''));
$fornFiltro = trim((string) ($_GET['fornecedor'] ?? ''));

$erro = null;
$linhas = [];
$notasLivres = [];
$comp = [];
$volumes = [];
$tipoBomVol = [];
$materiaisBom = [];
$modelosBom = [];
$fornecedoresLista = [];
try {
    // Projetos / volumes (SAP PN = material da BOM)
    if ($tabelaVolOk) {
        $res = mysqli_query($conn, "SELECT * FROM projeto_volume ORDER BY oem, projeto, modelo, sap_pn");
        while ($res && ($l = mysqli_fetch_assoc($res))) { $volumes[] = $l; }
        $tipoBomVol = tiposBomPorMaterial($conn, array_column($volumes, 'sap_pn'));
    }
    $res = mysqli_query($conn, "SELECT DISTINCT TRIM(material) AS m FROM bomnova WHERE material IS NOT NULL AND TRIM(material) <> '' AND (mrp IS NULL OR UPPER(TRIM(mrp)) <> 'N') ORDER BY m");
    while ($res && ($l = mysqli_fetch_assoc($res))) { $materiaisBom[(string) $l['m']] = true; }
    $res = mysqli_query($conn, "SELECT DISTINCT TRIM(modelo) AS m FROM bomnova WHERE modelo IS NOT NULL AND TRIM(modelo) <> '' ORDER BY m");
    while ($res && ($l = mysqli_fetch_assoc($res))) { $modelosBom[(string) $l['m']] = true; }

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
    $res = mysqli_query($conn, "SELECT TRIM(codigo_componente) AS c, SUM(CASE WHEN COALESCE(quantidade_recebida, 0) > 0 THEN quantidade_recebida ELSE quantidade END) AS q FROM programacao WHERE (atendido = 0 OR atendido IS NULL) GROUP BY TRIM(codigo_componente)");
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

    $notas = carregarNotasComponentes($conn); // só notas de componente
    $notasLivres = [];
    if ($colRefNotaOk) {
        $res = mysqli_query($conn, "SELECT id, TRIM(codigo_componente) AS ref_codigo, referencia, texto, criado_por, criado_em FROM componente_nota
            WHERE ativo = 1 AND referencia IN ('processo', 'po') ORDER BY criado_em DESC");
        while ($res && ($l = mysqli_fetch_assoc($res))) {
            if ($busca !== '' && stripos($l['ref_codigo'] . ' ' . $l['texto'], $busca) === false) { continue; }
            if (!in_array($tipoFiltro, ['todos', 'nota'], true)) { continue; }
            $notasLivres[] = $l;
        }
    }
    // Notas de componente do Controle (pendentes E finalizadas). O MRP só usa as pendentes
    // (carregarNotasComponentes); aqui as finalizadas continuam aparecendo, com o botão verde.
    $notasCtl = [];
    $resN = mysqli_query($conn, "SELECT id, TRIM(codigo_componente) AS c, tipo, quantidade, texto, criado_por, criado_em"
        . ($colFinOk ? ", COALESCE(finalizado, 0) AS finalizado, finalizado_em, finalizado_por" : ", 0 AS finalizado, NULL AS finalizado_em, NULL AS finalizado_por")
        . " FROM componente_nota WHERE ativo = 1"
        . ($colRefNotaOk ? " AND (referencia IS NULL OR TRIM(referencia) = '' OR referencia = 'componente')" : '')
        . " ORDER BY criado_em DESC");
    while ($resN && ($l = mysqli_fetch_assoc($resN))) {
        $c = (string) $l['c'];
        $notasCtl[$c] ??= ['defeito' => 0.0, 'parado' => false, 'notas' => []];
        if ((int) $l['finalizado'] === 0) {
            if ($l['tipo'] === 'defeito') { $notasCtl[$c]['defeito'] += (float) $l['quantidade']; }
            if ($l['tipo'] === 'parado') { $notasCtl[$c]['parado'] = true; }
        }
        $notasCtl[$c]['notas'][] = $l;
    }
    $notas = $notasCtl;
    $fimComp = carregarFimProjetoComponentes($conn);

    // Substituição: o código antigo é consumido pelo novo → soma no novo e sai da lista
    $subs = carregarSubstituicoes($conn);
    foreach (array_keys($notas) as $c) {
        $c = (string) $c;
        if (empty($notas[$c]['notas']) || !isset($comp[$c])) { continue; } // só com nota ativa e na BOM
        $est = $estoque[$c] ?? 0.0;
        $pr = $prog[$c] ?? 0.0;
        $antigos = codigosAntigosDe($subs, $c);
        foreach ($antigos as $a) { $est += $estoque[$a] ?? 0.0; $pr += $prog[$a] ?? 0.0; }
        $defeito = (float) ($notas[$c]['defeito'] ?? 0);
        $est -= $defeito; // defeito PENDENTE fica fora do estoque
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
        $tiposNota = array_values(array_unique(array_map(fn($n) => (string) $n['tipo'], $notas[$c]['notas'])));
        if ($tipoFiltro !== 'todos' && !in_array($tipoFiltro, $tiposNota, true)) { continue; }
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
            'tipos_nota' => $tiposNota,
            'pendentes' => count(array_filter($notas[$c]['notas'], fn($n) => (int) $n['finalizado'] === 0)),
        ];
    }
    // Quem tem nota pendente primeiro; depois pelo código
    usort($linhas, fn($a, $b) => [$b['pendentes'] > 0, $a['codigo']] <=> [$a['pendentes'] > 0, $b['codigo']]);
} catch (Throwable $e) {
    error_log('excesso.php: ' . $e->getMessage());
    $erro = 'Não foi possível carregar os dados.';
}

// Totais por moeda
$totais = [];
$contagem = ['nota' => 0, 'defeito' => 0, 'parado' => 0];
foreach ($linhas as $l) {
    foreach ($l['tipos_nota'] as $t) { $contagem[$t] = ($contagem[$t] ?? 0) + 1; }
    $totais[$l['moeda']]['parado'] = ($totais[$l['moeda']]['parado'] ?? 0) + (float) ($l['valor_parado'] ?? 0);
    $totais[$l['moeda']]['sobra'] = ($totais[$l['moeda']]['sobra'] ?? 0) + (float) ($l['valor_sobra'] ?? 0);
}

// Exportar CSV de Projetos e volumes (com os calculados)
if (($_GET['exportar'] ?? '') === 'volumes' && $erro === null && $tabelaVolOk) {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="projetos-volumes-' . date('Y-m-d') . '.csv"');
    echo "\xEF\xBB\xBF";
    $o = fopen('php://output', 'w');
    fputcsv($o, ['OEM', 'Projeto', 'Modelo', 'Item', 'OEM PN', 'SAP PN', 'Tipo', 'SOP', 'EOP', 'Anos de projeto', 'Lifecycle Volume', 'Annual Volume', 'Monthly Volume', 'Weekly Volume', 'Daily Volume', 'PM', 'Engenheiro'], ';', '"', '');
    foreach ($volumes as $v) {
        $calc = volumesCalculados($v);
        $tipoG = trim((string) ($v['descricao'] ?? ''));
        fputcsv($o, [$v['oem'], $v['projeto'], $v['modelo'], $v['item'], $v['oem_pn'], $v['sap_pn'],
            $tipoG !== '' ? $tipoG : ($tipoBomVol[trim((string) $v['sap_pn'])] ?? ''),
            mesAnoBr($v['sop_mes'] ?? null), mesAnoBr($v['eop_mes'] ?? null),
            $calc['anos'] !== null ? nx($calc['anos'], 1) : '', $v['lifecycle_volume'] !== null ? nx($v['lifecycle_volume']) : '',
            $calc['anual'] !== null ? nx($calc['anual']) : '', $calc['mensal'] !== null ? nx($calc['mensal']) : '',
            $calc['semanal'] !== null ? nx($calc['semanal']) : '', $calc['diario'] !== null ? nx($calc['diario']) : '',
            $v['pm'], $v['engenheiro']], ';', '"', '');
    }
    fclose($o);
    exit;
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
            $l['fim'] ? date('d/m/Y', strtotime($l['fim'])) : '', implode(' | ', array_map(fn($n) => ((int) $n['finalizado'] === 1 ? '[finalizado] ' : '[pendente] ') . $n['tipo'] . ': ' . $n['texto'], $l['notas']))], ';', '"', '');
    }
    fclose($o);
    exit;
}
$rotTipo = ['obsoleto' => ['Obsoleto', 'danger', 'Estoque sem nenhuma demanda pendente no EDI'], 'excesso' => ['Excesso', 'warning', 'Estoque acima da demanda dos próximos ' . EXCESSO_MESES . ' meses'], 'sobra_fim' => ['Sobra no fim', 'secondary', 'Vai sobrar no fim do projeto (estoque + a chegar − consumo até o fim)'], ];
$rotNotaTipo = ['nota' => '📝 Nota', 'defeito' => '⚠ Defeito', 'parado' => '⏸ Parado'];
$qsBase = $_GET;
unset($qsBase['vol'], $qsBase['msg'], $qsBase['nota'], $qsBase['cod']);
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
        .tabela-exc td.col-nota-tipo { min-width: 90px; }
        .tabela-exc td.col-nota, .tabela-exc th.col-nota { width: 100%; min-width: 320px; white-space: normal; }
        .tabela-exc .btn-sit { font-size: .72rem; padding: 2px 8px; white-space: nowrap; }
        .tabela-exc tr.linha-comp > td { border-top: 2px solid #dee2e6; }
        .tabela-exc .nota-ativa { max-width: 360px; margin-bottom: 2px; white-space: normal; }
        /* Projetos e volumes: largura pelo conteúdo, espaço igual entre colunas, título quebra em 2 linhas */
        .tabela-vol { width: auto; min-width: 100%; }
        .tabela-vol th { white-space: normal; line-height: 1.15; vertical-align: bottom; min-width: 64px; }
        .tabela-vol td, .tabela-vol th { padding: 6px 14px !important; }
        .tabela-vol th.text-end, .tabela-vol td.text-end { text-align: right; }
        .tabela-vol td.desc { max-width: 240px; }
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
        <?php if (($_GET['nota'] ?? '') === 'fora_bom'): ?><div class="alert alert-danger py-2">❌ O componente <strong><?php echo hx($_GET['cod'] ?? ''); ?></strong> não está na BOM (ou está com MRP = N). A nota não foi salva.</div><?php endif; ?>
        <?php if (($_GET['nota'] ?? '') === 'sem_coluna'): ?><div class="alert alert-warning py-2">Falta a coluna <code>referencia</code> em <code>componente_nota</code> — rode o SQL e tente de novo.</div><?php endif; ?>
        <?php if (($_GET['nota'] ?? '') === 'erro'): ?><div class="alert alert-danger py-2">Escreva a nota (e a quantidade, se for Defeito, no formato 1.500,05 — vírgula para decimal).</div><?php endif; ?>
        <?php if (($_GET['vol'] ?? '') === 'ok'): ?><div class="alert alert-success py-2">✅ Linha salva — o fim (último dia do mês do EOP) já vale no Planejamento, Dashboard, Detalhe e Evolução.</div><?php endif; ?>
        <?php if (($_GET['vol'] ?? '') === 'erro'): ?><div class="alert alert-danger py-2"><?php echo hx($_GET['msg'] ?? 'Confira os campos.'); ?></div><?php endif; ?>
        <?php if (($_GET['vol'] ?? '') === 'excluido'): ?><div class="alert alert-secondary py-2">Linha excluída.</div><?php endif; ?>

        <?php if ($tabelaNotaOk): ?>
        <section class="table-card mb-4">
            <div class="table-toolbar">
                <div>
                    <span class="eyebrow text-primary">Incluir na lista</span>
                    <h2>Nova nota</h2>
                    <p>Componente: só item da BOM — Defeito tira a quantidade do estoque do MRP; Parado não sugere compra (o consumo continua contando). Processo / PO: nota livre, só informativa (não mexe no MRP).</p>
                </div>
            </div>
            <form method="POST" class="row g-2 align-items-end px-3 pb-3" id="form-nota-nova">
                <input type="hidden" name="acao" value="salvar_nota_controle">
                <input type="hidden" name="voltar" value="<?php echo hx(http_build_query($qsBase)); ?>">
                <div class="col-6 col-md-1">
                    <label class="form-label small mb-1">Referência</label>
                    <select name="referencia" class="form-select form-select-sm js-ref-nota">
                        <option value="componente">Componente</option>
                        <?php foreach (NOTA_REFS as $rv => $rr): ?><option value="<?php echo hx($rv); ?>"><?php echo hx($rr); ?></option><?php endforeach; ?>
                    </select>
                </div>
                <div class="col-6 col-md-2">
                    <label class="form-label small mb-1 js-rot-codigo">Componente</label>
                    <input type="text" name="codigo" list="lista-comp-nota" class="form-control form-control-sm js-codigo-nota" required autocomplete="off" placeholder="Código da BOM">
                    <datalist id="lista-comp-nota"><?php foreach ($comp as $cL => $iL): ?><option value="<?php echo hx($cL); ?>"><?php echo hx($iL['descricao']); ?></option><?php endforeach; ?></datalist>
                </div>
                <div class="col-6 col-md-2 js-bloco-tipo">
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
                    <h2><?php echo count($linhas); ?> componente(s) com nota</h2>
                    <p>Só os componentes incluídos em "Nova nota". Situação por nota: 🟡 Pendente ⇄ ✅ Finalizado (finalizado: defeito volta pro estoque do MRP, parado volta a sugerir compra). ✕ tira a nota da lista. Estoque já sem o que está em Defeito. Demanda = EDI pendente × consumo da BOM, sem o que é depois do fim do projeto.</p>
                </div>
                <div class="d-flex gap-2">
                    <form method="GET" class="d-flex gap-2">
                        <select class="form-select form-select-sm" name="tipo" title="Tipo">
                            <option value="todos">Tipo nota: todos</option>
                            <?php foreach ($rotNotaTipo as $t => $rt): ?><option value="<?php echo hx($t); ?>" <?php echo $tipoFiltro === $t ? 'selected' : ''; ?>><?php echo hx($rt); ?> (<?php echo (int) $contagem[$t]; ?>)</option><?php endforeach; ?>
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
                            <th title="Clique pra alternar. Finalizado: defeito volta pro estoque do MRP, parado volta a sugerir compra, nota só fica marcada">Situação</th><th>Código</th><th>Descrição</th><th>Fornecedor</th><th>Projeto</th>
                            <th class="text-end">Estoque</th><th class="text-end" title="Programação em aberto (ainda vai chegar)">A chegar</th>
                            <th>Tipo nota</th><th class="col-nota">Nota</th><th></th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($linhas)): ?>
                        <tr><td colspan="10" class="empty-state">Nenhum componente com nota ativa<?php echo $tipoFiltro !== 'todos' || $busca !== '' || $fornFiltro !== '' ? ' nesse filtro' : ' — inclua em "Nova nota" acima'; ?>.</td></tr>
                    <?php else: foreach ($linhas as $l): $nN = max(1, count($l['notas'])); foreach (array_values($l['notas']) as $iN => $n): $fin = (int) $n['finalizado'] === 1; ?>
                        <tr<?php echo $iN === 0 ? ' id="c-' . hx($l['codigo']) . '" class="linha-comp"' : ''; ?>>
                            <td class="col-sit">
                                <?php if ($colFinOk): ?>
                                <form method="POST" class="m-0">
                                    <input type="hidden" name="acao" value="alternar_situacao_nota">
                                    <input type="hidden" name="codigo" value="<?php echo hx($l['codigo']); ?>">
                                    <input type="hidden" name="id" value="<?php echo (int) $n['id']; ?>">
                                    <input type="hidden" name="voltar" value="<?php echo hx(http_build_query($qsBase)); ?>">
                                    <button type="submit" class="btn btn-sm <?php echo $fin ? 'btn-success' : 'btn-warning'; ?> btn-sit"
                                        title="<?php echo hx($fin ? 'Finalizado' . ($n['finalizado_por'] ? ' por ' . $n['finalizado_por'] : '') . ($n['finalizado_em'] ? ' em ' . date('d/m/Y', strtotime((string) $n['finalizado_em'])) : '') . ' — clique pra voltar a Pendente' : ($n['tipo'] === 'defeito' ? 'Clique pra finalizar: a quantidade volta pro estoque do MRP' : ($n['tipo'] === 'parado' ? 'Clique pra finalizar: volta a sugerir compra no Planejamento' : 'Clique pra finalizar a nota'))); ?>"><?php echo $fin ? '✅ Finalizado' : '🟡 Pendente'; ?></button>
                                </form>
                                <?php else: ?><span class="text-muted small" title="Falta a coluna finalizado em componente_nota">—</span><?php endif; ?>
                            </td>
                            <?php if ($iN === 0): $rs = $nN > 1 ? ' rowspan="' . $nN . '"' : ''; ?>
                            <td<?php echo $rs; ?>><strong><?php echo hx($l['codigo']); ?></strong><?php if ($l['antigos']): ?> <small class="text-muted">(+<?php echo hx(implode(', ', $l['antigos'])); ?>)</small><?php endif; ?></td>
                            <td<?php echo $rs; ?> class="desc" title="<?php echo hx($l['descricao']); ?>"><?php echo hx($l['descricao']); ?></td>
                            <td<?php echo $rs; ?> class="forn" title="<?php echo hx($l['fornecedores']); ?>"><?php echo hx($l['fornecedores'] ?: '—'); ?></td>
                            <td<?php echo $rs; ?> class="proj" title="<?php echo hx($l['projetos']); ?>"><?php echo hx($l['projetos'] ?: '—'); ?></td>
                            <td<?php echo $rs; ?> class="text-end"><?php echo nx($l['estoque']); ?><?php if ($l['defeito'] > 0): ?><small class="d-block text-danger">−<?php echo nx($l['defeito']); ?> defeito</small><?php endif; ?></td>
                            <td<?php echo $rs; ?> class="text-end"><?php echo $l['programado'] > 0 ? nx($l['programado']) : '—'; ?></td>
                            <?php endif; ?>
                            <td class="col-nota-tipo<?php echo $fin ? ' text-muted' : ''; ?>"><span class="small"><?php echo hx($rotNotaTipo[$n['tipo']] ?? $n['tipo']); ?></span><?php if ($n['tipo'] === 'defeito'): ?> <span class="small celula-editavel" data-id="<?php echo (int) $n['id']; ?>" data-campo="nota_qtd" data-valor-bruto="<?php echo hx(nxq($n['quantidade'])); ?>" title="Duplo clique para editar a quantidade"><?php echo hx(nxq($n['quantidade'])); ?></span><?php endif; ?></td>
                            <td class="col-nota<?php echo $fin ? ' text-muted' : ''; ?>">
                                <span class="small celula-editavel" data-id="<?php echo (int) $n['id']; ?>" data-campo="nota_texto" data-valor-bruto="<?php echo hx($n['texto']); ?>" title="<?php echo hx(($n['criado_por'] ?: '') . ' · ' . date('d/m/Y', strtotime((string) $n['criado_em'])) . ' — duplo clique para editar'); ?>"><?php echo hx($n['texto']); ?></span>
                                <form method="POST" class="d-inline m-0" onsubmit="return confirm('Tirar esta nota da lista?<?php echo !$fin && $n['tipo'] === 'defeito' ? ' A quantidade volta pro estoque do MRP.' : (!$fin && $n['tipo'] === 'parado' ? ' O componente volta a ter sugestão de compra.' : ''); ?>');">
                                    <input type="hidden" name="acao" value="encerrar_nota_controle">
                                    <input type="hidden" name="codigo" value="<?php echo hx($l['codigo']); ?>">
                                    <input type="hidden" name="id" value="<?php echo (int) $n['id']; ?>">
                                    <input type="hidden" name="voltar" value="<?php echo hx(http_build_query($qsBase)); ?>">
                                    <button type="submit" class="btn btn-link btn-sm p-0 ms-1 text-danger text-decoration-none" title="Tirar da lista">✕</button>
                                </form>
                            </td>
                            <?php if ($iN === 0): ?>
                            <td<?php echo $rs; ?>><a class="btn btn-outline-primary btn-sm" href="detalhe_componente.php?codigo=<?php echo urlencode($l['codigo']); ?>">Detalhe</a></td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <?php if ($colRefNotaOk): ?>
        <section class="table-card mt-4" id="notas-livres">
            <div class="table-toolbar">
                <div>
                    <span class="eyebrow text-primary">Nota livre</span>
                    <h2><?php echo count($notasLivres); ?> nota(s) por Processo / PO</h2>
                    <p>Só informativas — não mexem no MRP. Encerrar (✕) tira da lista.</p>
                </div>
            </div>
            <div class="table-responsive">
                <table class="table tabela-exc align-middle mb-0">
                    <thead><tr><th>Referência</th><th>Número</th><th>Nota</th><th>Por</th><th>Em</th><th></th></tr></thead>
                    <tbody>
                    <?php if (empty($notasLivres)): ?>
                        <tr><td colspan="6" class="empty-state">Nenhuma nota por Processo / PO.</td></tr>
                    <?php else: foreach ($notasLivres as $n): ?>
                        <tr>
                            <td><span class="badge bg-secondary"><?php echo hx(NOTA_REFS[$n['referencia']] ?? $n['referencia']); ?></span></td>
                            <td class="celula-editavel" data-id="<?php echo (int) $n['id']; ?>" data-campo="livre_numero" data-valor-bruto="<?php echo hx($n['ref_codigo']); ?>" title="Duplo clique para editar"><strong><?php echo hx($n['ref_codigo']); ?></strong></td>
                            <td class="col-nota celula-editavel" data-id="<?php echo (int) $n['id']; ?>" data-campo="nota_texto" data-valor-bruto="<?php echo hx($n['texto']); ?>" title="Duplo clique para editar"><?php echo hx($n['texto']); ?></td>
                            <td><?php echo hx($n['criado_por'] ?: '—'); ?></td>
                            <td><?php echo hx(date('d/m/Y', strtotime((string) $n['criado_em']))); ?></td>
                            <td>
                                <form method="POST" class="m-0" onsubmit="return confirm('Encerrar esta nota?');">
                                    <input type="hidden" name="acao" value="encerrar_nota_controle">
                                    <input type="hidden" name="codigo" value="<?php echo hx($n['ref_codigo']); ?>">
                                    <input type="hidden" name="id" value="<?php echo (int) $n['id']; ?>">
                                    <input type="hidden" name="voltar" value="<?php echo hx(http_build_query($qsBase)); ?>">
                                    <button type="submit" class="btn btn-link btn-sm p-0 text-danger text-decoration-none" title="Encerrar nota">✕</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
        <?php endif; ?>

        <section class="table-card mt-4">
            <div class="table-toolbar">
                <div>
                    <span class="eyebrow text-primary">Projetos</span>
                    <h2>Projetos e volumes</h2>
                    <p>SAP PN = material da BOM/EDI. SOP e EOP em mm/aaaa. Fim do projeto = último dia do mês do EOP: depois disso a demanda do EDI desse material não conta, e componente usado só em materiais encerrados não recebe compra depois do fim. Anos, Annual, Monthly, Weekly e Daily são calculados. Duplo clique na célula para editar.</p>
                </div>
            </div>
            <?php if (!$tabelaVolOk): ?>
                <div class="alert alert-warning mx-3">A tabela <code>projeto_volume</code> (com as colunas <code>sop_mes</code> e <code>eop_mes</code>) ainda não está no banco — rode o SQL.</div>
            <?php else: ?>
            <!-- Igual à tela Estoque: botão abre o cadastro; abaixo, a busca livre -->
            <div class="card p-2 mx-3 mb-2 barra-vol">
                <div class="d-flex flex-wrap align-items-center gap-2">
                    <button type="button" class="btn btn-sm btn-outline-secondary" id="btn-entrada-vol">➕ Entrada manual</button>
                </div>
                <div id="painel-entrada-vol" class="px-2 pb-2"<?php echo ($_GET['vol'] ?? '') === 'erro' ? '' : ' hidden'; ?>>
                    <div class="small fw-bold mt-2 mb-2">➕ Entrada manual (novo projeto)</div>
            <form method="POST" class="row g-2 align-items-end" id="form-volume">
                <input type="hidden" name="acao" value="salvar_volume">
                <?php foreach (VOL_CAMPOS as $campo => [$rotulo, $tam]): ?>
                <div class="<?php echo in_array($campo, ['sop', 'eop'], true) ? 'col-3 col-md-1' : ($campo === 'descricao' ? 'col-12 col-md-3' : 'col-6 col-md-2'); ?>">
                    <label class="form-label small mb-1"><?php echo hx($rotulo); ?></label>
                    <input type="text" name="<?php echo hx($campo); ?>" class="form-control form-control-sm"<?php echo $campo === 'sap_pn' ? ' list="lista-materiais" required autocomplete="off"' : ($campo === 'oem_pn' ? ' list="lista-modelos" autocomplete="off"' : ''); ?><?php echo in_array($campo, ['sop', 'eop'], true) ? ' inputmode="numeric" maxlength="7" placeholder="mm/aaaa" pattern="\d{1,2}/\d{4}" title="mm/aaaa" autocomplete="off" data-mes-ano="1"' : ''; ?><?php echo $campo === 'lifecycle_volume' ? ' inputmode="decimal"' : ''; ?><?php echo $campo === 'descricao' ? ' placeholder="Vem da BOM pelo SAP PN"' : ''; ?>>
                </div>
                <?php endforeach; ?>
                <datalist id="lista-materiais"><?php foreach (array_keys($materiaisBom) as $m): ?><option value="<?php echo hx($m); ?>"><?php endforeach; ?></datalist>
                <datalist id="lista-modelos"><?php foreach (array_keys($modelosBom) as $m): ?><option value="<?php echo hx($m); ?>"><?php endforeach; ?></datalist>
                <div class="col-12 small text-muted js-bom-msg"></div>
                <div class="col-12 col-md-auto d-grid">
                    <button class="btn btn-primary btn-sm" type="submit">Incluir</button>
                </div>
            </form>
                </div>
            </div>
            <div class="card p-2 mx-3 mb-3">
                <div class="row g-2 align-items-center">
                    <div class="col-auto flex-grow-1">
                        <input type="search" id="busca-vol" class="form-control" placeholder="Buscar em qualquer coluna — OEM, projeto, modelo, SAP PN, tipo, PM, engenheiro…" autocomplete="off">
                    </div>
                    <div class="col-auto d-flex align-items-center gap-2">
                        <small class="text-muted" id="busca-vol-info"></small>
                        <button type="button" class="btn btn-outline-secondary" id="limpar-busca-vol">Limpar</button>
                        <a href="?exportar=volumes" class="btn btn-outline-primary">Exportar CSV</a>
                    </div>
                </div>
            </div>
            <div class="table-responsive">
                <table class="table table-sm tabela-exc tabela-vol mb-0" id="tabela-vol">
                    <thead><tr>
                        <th>OEM</th><th>Projeto</th><th>Modelo</th><th>Item</th><th>OEM PN</th><th>SAP PN</th><th title="Tipo da BOM pelo SAP PN (igual ao EDI)">Tipo</th>
                        <th class="text-center">SOP</th><th class="text-center" title="Fim = último dia do mês do EOP">EOP</th><th class="text-center" title="(EOP − SOP em meses + 1) ÷ 12 — conta o mês do SOP e o do EOP">Anos de projeto</th>
                        <th class="text-end">Lifecycle Volume</th><th class="text-end" title="Lifecycle ÷ Anos">Annual Volume</th><th class="text-end" title="Annual ÷ 12">Monthly Volume</th>
                        <th class="text-end" title="Annual ÷ 48">Weekly Volume</th><th class="text-end" title="Monthly ÷ 24">Daily Volume</th><th>PM</th><th>Engenheiro</th><th></th>
                    </tr></thead>
                    <tbody>
                    <?php if (empty($volumes)): ?>
                        <tr><td colspan="18" class="text-muted">Nenhum projeto cadastrado.</td></tr>
                    <?php else: foreach ($volumes as $v): $calc = volumesCalculados($v); $idV = (int) $v['id'];
                        $cel = function (string $campo, string $classe = '') use ($v, $idV): string {
                            $bruto = (string) ($v[$campo] ?? '');
                            if ($campo === 'lifecycle_volume' && $v[$campo] !== null) { $bruto = nx($v[$campo]); }
                            if ($campo === 'sop' || $campo === 'eop') { $bruto = mesAnoBr($v[$campo . '_mes'] ?? null); }
                            $exib = $bruto === '' ? '—' : $bruto;
                            return '<td class="celula-editavel ' . $classe . '" data-id="' . $idV . '" data-campo="' . hx($campo) . '" data-valor-bruto="' . hx($bruto) . '" title="Duplo clique para editar">' . hx($exib) . '</td>';
                        };
                        $tipoBomLinha = $tipoBomVol[trim((string) $v['sap_pn'])] ?? ''; ?>
                        <tr id="vol-<?php echo hx($v['sap_pn']); ?>">
                            <?php echo $cel('oem') . $cel('projeto') . $cel('modelo') . $cel('item') . $cel('oem_pn'); ?>
                            <td class="celula-editavel" data-id="<?php echo $idV; ?>" data-campo="sap_pn" data-valor-bruto="<?php echo hx($v['sap_pn']); ?>" title="Duplo clique para editar"><strong><?php echo hx($v['sap_pn']); ?></strong><?php if (!isset($materiaisBom[trim((string) $v['sap_pn'])])): ?> <span class="badge bg-warning-subtle text-dark border" title="Nenhuma linha da BOM com esse material — confira o código">não está na BOM</span><?php endif; ?></td>
                            <?php // Tipo: o digitado/editado vale; vazio → Tipo da BOM. Duplo clique edita; apagar volta pro da BOM.
                            $tipoGravado = trim((string) ($v['descricao'] ?? '')); $tipoExib = $tipoGravado !== '' ? $tipoGravado : $tipoBomLinha; ?>
                            <td class="celula-editavel desc" data-id="<?php echo $idV; ?>" data-campo="descricao" data-valor-bruto="<?php echo hx($tipoGravado); ?>" title="<?php echo hx($tipoExib . ($tipoGravado === '' && $tipoBomLinha !== '' ? ' (da BOM)' : '') . ' — duplo clique para editar; deixe vazio pra usar o Tipo da BOM'); ?>"><?php echo hx($tipoExib !== '' ? $tipoExib : '—'); ?></td>
                            <?php echo $cel('sop', 'text-center') . $cel('eop', 'text-center'); ?>
                            <td class="text-center"><?php echo $calc['anos'] !== null ? (abs($calc['anos'] - round($calc['anos'])) < 0.001 ? (int) round($calc['anos']) : nx($calc['anos'], 1)) : '—'; ?></td>
                            <?php echo $cel('lifecycle_volume', 'text-end'); ?>
                            <td class="text-end"><?php echo $calc['anual'] !== null ? nx($calc['anual']) : '—'; ?></td>
                            <td class="text-end"><?php echo $calc['mensal'] !== null ? nx($calc['mensal']) : '—'; ?></td>
                            <td class="text-end"><?php echo $calc['semanal'] !== null ? nx($calc['semanal']) : '—'; ?></td>
                            <td class="text-end"><?php echo $calc['diario'] !== null ? nx($calc['diario']) : '—'; ?></td>
                            <?php echo $cel('pm') . $cel('engenheiro'); ?>
                            <td>
                                <form method="POST" class="m-0" onsubmit="return confirm('Excluir o SAP PN <?php echo hx($v['sap_pn']); ?>? A demanda depois do EOP volta a contar.');">
                                    <input type="hidden" name="acao" value="excluir_volume">
                                    <input type="hidden" name="id" value="<?php echo $idV; ?>">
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
    </main>
    <script>
        // Defeito pede a quantidade
        document.querySelectorAll('.js-tipo-nota').forEach((sel) => {
            const f = document.getElementById(sel.getAttribute('form'));
            const q = f ? f.querySelector('.js-qtd-nota') : null;
            const at = () => { if (q) { q.style.display = sel.value === 'defeito' ? '' : 'none'; q.required = sel.value === 'defeito'; } };
            sel.addEventListener('change', at); at();
        });
        // Referência Processo / PO: texto livre, só Nota (esconde Tipo/Qtd e a lista da BOM)
        document.querySelectorAll('.js-ref-nota').forEach((ref) => {
            const f = ref.closest('form');
            const cod = f.querySelector('.js-codigo-nota');
            const rot = f.querySelector('.js-rot-codigo');
            const bloco = f.querySelector('.js-bloco-tipo');
            const tipo = f.querySelector('.js-tipo-nota');
            const qtd = f.querySelector('.js-qtd-nota');
            const at = () => {
                const livre = ref.value !== 'componente';
                rot.textContent = livre ? (ref.value === 'po' ? 'Nº da PO' : 'Nº do processo') : 'Componente';
                cod.placeholder = livre ? 'Texto livre' : 'Código da BOM';
                if (livre) { cod.removeAttribute('list'); } else { cod.setAttribute('list', 'lista-comp-nota'); }
                bloco.style.display = livre ? 'none' : '';
                if (livre) { tipo.value = 'nota'; tipo.dispatchEvent(new Event('change')); }
                if (qtd) { qtd.closest('div').style.display = livre ? 'none' : ''; }
            };
            ref.addEventListener('change', at); at();
        });
        // Projetos e volumes: digitou SAP PN (material) ou OEM PN (modelo da BOM) → puxa da BOM
        // SAP PN, OEM PN, Projeto e Descrição. Só preenche campo vazio ou que ele mesmo preencheu.
        (() => {
            const f = document.getElementById('form-volume');
            if (!f) return;
            const msg = f.querySelector('.js-bom-msg');
            const preencher = (nome, valor) => {
                const inp = f.querySelector('[name="' + nome + '"]');
                if (!inp || !valor) return;
                if (inp.value.trim() === '' || inp.dataset.auto === '1') { inp.value = valor; inp.dataset.auto = '1'; }
            };
            const buscar = (campo) => {
                const inp = f.querySelector('[name="' + campo + '"]');
                const v = inp.value.trim();
                if (v === '' || inp.dataset.auto === '1') return;
                fetch('excesso.php?ajax=bom_material&' + campo + '=' + encodeURIComponent(v))
                    .then((r) => r.json())
                    .then((d) => {
                        if (!d.ok) { msg.textContent = 'Não achei ' + (campo === 'sap_pn' ? 'esse SAP PN (material)' : 'esse OEM PN (modelo)') + ' na BOM.'; return; }
                        msg.textContent = 'Dados puxados da BOM — confira antes de incluir.';
                        ['sap_pn', 'oem_pn', 'projeto', 'descricao'].forEach((c) => { if (c !== campo) preencher(c, d[c]); });
                    })
                    .catch(() => {});
            };
            ['sap_pn', 'oem_pn'].forEach((campo) => {
                const inp = f.querySelector('[name="' + campo + '"]');
                inp.addEventListener('input', () => { inp.dataset.auto = '0'; });
                inp.addEventListener('change', () => buscar(campo));
            });
        })();
        // SOP/EOP: mm/aaaa — coloca a barra sozinho
        document.querySelectorAll('[data-mes-ano]').forEach((inp) => {
            inp.addEventListener('input', () => {
                const n = inp.value.replace(/\D/g, '').slice(0, 6);
                inp.value = n.length > 2 ? n.slice(0, 2) + '/' + n.slice(2) : n;
            });
        });
        // Busca livre em Projetos e volumes: qualquer coluna, sem diferença de maiúscula/minúscula nem acento.
        // Filtra na hora, sem recarregar; o texto fica guardado na URL (#) pra sobreviver ao recarregar depois de editar.
        (() => {
            const inp = document.getElementById('busca-vol');
            const tab = document.getElementById('tabela-vol');
            if (!inp || !tab) return;
            const info = document.getElementById('busca-vol-info');
            const norm = (t) => t.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
            const linhas = Array.from(tab.querySelectorAll('tbody tr')).filter((tr) => tr.id && tr.id.startsWith('vol-'));
            const filtrar = () => {
                const termos = norm(inp.value.trim()).split(/\s+/).filter(Boolean);
                let n = 0;
                linhas.forEach((tr) => {
                    const txt = norm(tr.textContent);
                    const ok = termos.every((t) => txt.includes(t));
                    tr.style.display = ok ? '' : 'none';
                    if (ok) n++;
                });
                info.textContent = termos.length ? n + ' de ' + linhas.length : '';
                history.replaceState(null, '', termos.length ? '#busca=' + encodeURIComponent(inp.value.trim()) : location.pathname + location.search);
            };
            const m = location.hash.match(/^#busca=(.*)$/);
            if (m) { inp.value = decodeURIComponent(m[1]); }
            inp.addEventListener('input', filtrar);
            document.getElementById('limpar-busca-vol')?.addEventListener('click', () => { inp.value = ''; filtrar(); inp.focus(); });
            filtrar();
        })();
        // Botão "Entrada manual" abre/fecha o cadastro de projeto
        (() => {
            const b = document.getElementById('btn-entrada-vol');
            const p = document.getElementById('painel-entrada-vol');
            if (!b || !p) return;
            const at = () => b.classList.toggle('active', !p.hidden);
            b.addEventListener('click', () => { p.hidden = !p.hidden; at(); });
            at();
        })();
        window.INLINE_EDIT_ENDPOINT = 'excesso.php';
        window.INLINE_EDIT_ACAO = 'ajax_editar_volume';
        // Depois de salvar, recarrega pra refazer Anos/Annual/Monthly/Weekly/Daily
        document.addEventListener('inline-edit:salvo', () => { setTimeout(() => window.location.reload(), 500); });
    </script>
    <script src="assets/inline-edit.js"></script>
</body>
</html>
