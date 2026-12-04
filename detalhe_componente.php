<?php
require_once 'conexao.php';
require_once 'mrp_calculo.php';
require_once 'substituicoes.php';

require_once 'auth.php';
exigirLogin();
// EDI x BOM pela planta (2401/2402) — ver condicaoPlantaEdiBomSql() em mrp_calculo.php
$condPlantaEdi = condicaoPlantaEdiBomSql($conn);
// Fim de projeto (tela Excesso): demanda do EDI depois do fim do projeto não conta
$condFimProjeto = condicaoFimProjetoSql($conn);

function h(mixed $valor): string
{
    return htmlspecialchars((string) $valor, ENT_QUOTES, 'UTF-8');
}

function numeroBr($valor, int $decimais = 2): string
{
    return number_format((float) $valor, $decimais, ',', '.');
}

$codigo = trim($_GET['codigo'] ?? '');
// Planta (2401/2402): só o estoque, a programação e o EDI daquela planta.
// Vazio = todas as plantas somadas.
$plantaSel = normalizarPlantaMrp((string) ($_GET['planta'] ?? ''));

// ---------- Notas do componente: salvar / encerrar ----------
// Tipos: nota (só aviso) · defeito (quantidade sai do estoque do MRP) · parado (não sugere compra)
$temTabelaNota = tabelaTemColunaMrp($conn, 'componente_nota', 'tipo');
if ($temTabelaNota && $_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['acao'] ?? '', ['salvar_nota', 'encerrar_nota'], true)) {
    exigirComprador();
    $codNota = trim((string) ($_POST['codigo'] ?? ''));
    $agoraSp = (new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d H:i:s');
    $voltaNota = 'detalhe_componente.php?codigo=' . urlencode($codNota) . ($plantaSel !== '' ? '&planta=' . urlencode($plantaSel) : '') . '#notas';
    if ($_POST['acao'] === 'salvar_nota') {
        $tipoNota = (string) ($_POST['tipo'] ?? 'nota');
        if (!in_array($tipoNota, ['nota', 'defeito', 'parado'], true)) { $tipoNota = 'nota'; }
        $txtNota = mb_substr(trim((string) ($_POST['texto'] ?? '')), 0, 2000);
        $qtdTxt = str_replace(['.', ','], ['', '.'], trim((string) ($_POST['quantidade'] ?? '')));
        $qtdNota = $tipoNota === 'defeito' && is_numeric($qtdTxt) ? (float) $qtdTxt : null;
        $plNota = normalizarPlantaMrp((string) ($_POST['planta_nota'] ?? ''));
        $plNota = $plNota !== '' ? $plNota : null;
        $autor = mb_substr(trim(nomeUsuarioLogado()), 0, 100);
        if ($codNota === '' || $txtNota === '' || ($tipoNota === 'defeito' && ($qtdNota === null || $qtdNota <= 0))) {
            header('Location: ' . str_replace('#notas', '&nota=erro#notas', $voltaNota));
            exit;
        }
        $stmtN = mysqli_prepare($conn, "INSERT INTO componente_nota (codigo_componente, planta, tipo, quantidade, texto, criado_por, criado_em, ativo) VALUES (?, ?, ?, ?, ?, ?, ?, 1)");
        mysqli_stmt_bind_param($stmtN, 'sssdsss', $codNota, $plNota, $tipoNota, $qtdNota, $txtNota, $autor, $agoraSp);
        mysqli_stmt_execute($stmtN);
        mysqli_stmt_close($stmtN);
    } else {
        $idNota = (int) ($_POST['id'] ?? 0);
        $autor = mb_substr(trim(nomeUsuarioLogado()), 0, 100);
        $stmtN = mysqli_prepare($conn, "UPDATE componente_nota SET ativo = 0, encerrado_em = ?, encerrado_por = ? WHERE id = ? AND TRIM(codigo_componente) = ?");
        mysqli_stmt_bind_param($stmtN, 'ssis', $agoraSp, $autor, $idNota, $codNota);
        mysqli_stmt_execute($stmtN);
        mysqli_stmt_close($stmtN);
    }
    header('Location: ' . $voltaNota);
    exit;
}

// Lista de componentes da BOM (MRP ≠ N) pra sugerir no campo de busca
$componentesLista = [];
$resLista = mysqli_query($conn, "
    SELECT TRIM(codigo_componente) AS codigo,
           COALESCE(MAX(CASE WHEN mrp IS NULL OR UPPER(TRIM(mrp)) <> 'N' THEN NULLIF(TRIM(descricao), '') END), MAX(NULLIF(TRIM(descricao), ''))) AS descricao
    FROM bomnova
    WHERE codigo_componente IS NOT NULL AND TRIM(codigo_componente) <> ''
    GROUP BY TRIM(codigo_componente)
    ORDER BY codigo
");
if ($resLista) {
    while ($l = mysqli_fetch_assoc($resLista)) {
        $componentesLista[$l['codigo']] = (string) ($l['descricao'] ?? '');
    }
}

if ($codigo === '') {
    // Sem componente informado: mostra só o campo de busca
    ?><!DOCTYPE html><html lang="pt-BR"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Evolução do estoque</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="assets/dashboard.css" rel="stylesheet"></head><body>
    <main class="container py-5" style="max-width:640px">
        <h1 class="h4 mb-3">Evolução do estoque</h1>
        <form method="GET" class="d-flex gap-2">
            <input class="form-control" name="codigo" list="lista-componentes-detalhe" placeholder="Digite o código do componente" autofocus required>
            <button class="btn btn-primary" type="submit">Ver</button>
        </form>
        <datalist id="lista-componentes-detalhe">
            <?php foreach ($componentesLista as $cod => $desc): ?><option value="<?php echo h($cod); ?>"><?php echo h($desc); ?></option><?php endforeach; ?>
        </datalist>
        <p class="mt-3"><a href="index.php">← Voltar ao Dashboard</a></p>
    </main></body></html><?php
    exit;
}

$hoje = new DateTimeImmutable('today');
// Horizonte rolante (hoje + 12 meses) — mesmo horizonte do Planejamento/MRP.
$dataLimite = $hoje->modify('+12 months');

// Substituição de código (coluna "Substitui" da BOM)
$subs = carregarSubstituicoes($conn);
$substituidoPor = codigoSubstitutoFinal($subs, $codigo);       // este código é antigo → foi trocado por...
$codigosAntigos = $substituidoPor === null ? codigosAntigosDe($subs, $codigo) : []; // este é o novo → consome...
$codigosGrupo = array_merge([$codigo], $codigosAntigos);
$estoquePorAntigo = [];

$erroDetalhe = null;
$infoComponente = ['descricao' => '', 'fornecedores' => '', 'projetos' => ''];
$estoqueAtual = 0.0;
$programacaoPorData = [];      // só linhas LIBERADAS — usada na tabela de saldo da tela
$programacaoTodasPorData = []; // liberadas + bloqueadas — usada na simulação de compra (igual ao Planejamento)
$entradasBloqueadas = 0.0;
$demandaPorData = [];
$parametrosCompra = null;
$parcelasSugeridas = [];
$saldoComSugestaoPorData = [];
$janelasDet = [];        // janelas de entrega do fornecedor (vazio = entrega livre)
$plantaJanelaDet = '';
$segurancaQtd = 0.0;
$defeitoDet = 0.0;
$atrasoBaixadoDet = 0.0;
$minimoAntesDet = ['dias' => 0];
$paradoDet = false;
$fimProjetoDet = null;
$encerradoDet = false;
$estoqueMinQtd = 0.0;
$estoqueMaxQtd = 0.0;

// Plantas da BOM do componente (2+ plantas = dá pra ver por planta)
$plantasComp = [];
if ($codigo !== '' && tabelaTemColunaMrp($conn, 'bomnova', 'planta')) {
    $stmtPl = mysqli_prepare($conn, "SELECT DISTINCT TRIM(planta) AS planta FROM bomnova
        WHERE TRIM(codigo_componente) = ? AND NULLIF(TRIM(planta), '') IS NOT NULL
          AND (mrp IS NULL OR UPPER(TRIM(mrp)) <> 'N')");
    mysqli_stmt_bind_param($stmtPl, 's', $codigo);
    mysqli_stmt_execute($stmtPl);
    foreach (mysqli_fetch_all(mysqli_stmt_get_result($stmtPl), MYSQLI_ASSOC) as $lp) {
        $pl = normalizarPlantaMrp($lp['planta']);
        if ($pl !== '') { $plantasComp[$pl] = true; }
    }
    mysqli_stmt_close($stmtPl);
    $plantasComp = array_map('strval', array_keys($plantasComp));
    sort($plantasComp, SORT_STRING);
}
if (count($plantasComp) < 2 || !in_array($plantaSel, $plantasComp, true)) {
    $plantaSel = '';
}
// Mesma regra do Planejamento: valor sem planta (ou de planta fora da BOM)
// entra na planta de menor código.
$entraNaPlanta = function (?string $planta) use ($plantaSel, $plantasComp): bool {
    if ($plantaSel === '') { return true; }
    $pl = normalizarPlantaMrp($planta);
    if (!in_array($pl, $plantasComp, true)) { $pl = $plantasComp[0]; }
    return $pl === $plantaSel;
};

try {
    $stmtInfo = mysqli_prepare($conn, "
        SELECT
            MAX(COALESCE(NULLIF(TRIM(descricao), ''), 'Sem descrição')) AS descricao,
            GROUP_CONCAT(DISTINCT NULLIF(TRIM(fornecedor), '') ORDER BY TRIM(fornecedor) SEPARATOR ', ') AS fornecedores,
            GROUP_CONCAT(DISTINCT NULLIF(TRIM(projeto), '') ORDER BY TRIM(projeto) SEPARATOR ', ') AS projetos,
            SUM(CASE WHEN planejamento IS NULL OR UPPER(TRIM(planejamento)) <> 'N' THEN 1 ELSE 0 END) AS linhas_planejar
        FROM bomnova
        WHERE TRIM(codigo_componente) = ? AND (mrp IS NULL OR UPPER(TRIM(mrp)) <> 'N')
        " . ($plantaSel !== '' ? "AND TRIM(planta) = ?" : '') . "
    ");
    if ($plantaSel !== '') {
        mysqli_stmt_bind_param($stmtInfo, 'ss', $codigo, $plantaSel);
    } else {
        mysqli_stmt_bind_param($stmtInfo, 's', $codigo);
    }
    mysqli_stmt_execute($stmtInfo);
    $resInfo = mysqli_stmt_get_result($stmtInfo);
    $linhaInfo = mysqli_fetch_assoc($resInfo);
    if ($linhaInfo) {
        $infoComponente = $linhaInfo;
    }
    mysqli_stmt_close($stmtInfo);

    // Com substituição, o estoque/programação/demanda dos códigos antigos entram
    // junto com os deste componente ($codigosGrupo = este + antigos).
    $phGrupo = implode(',', array_fill(0, count($codigosGrupo), '?'));
    $tiposGrupo = str_repeat('s', count($codigosGrupo));

    // Planta do estoque: a da linha; baixa de EDI sem planta usa a planta do evento EDI
    $temPlantaEdi = tabelaTemColunaMrp($conn, 'edi', 'planta');
    $exprPlantaEst = $temPlantaEdi
        ? "COALESCE(NULLIF(TRIM(s.planta), ''), CASE WHEN COALESCE(s.origem, '') IN ('demanda_edi', 'reversao_edi') THEN NULLIF(TRIM(ed.planta), '') END, '')"
        : "COALESCE(NULLIF(TRIM(s.planta), ''), '')";
    $joinEdiEst = $temPlantaEdi ? "LEFT JOIN edi ed ON s.origem_edi_id IS NOT NULL AND ed._tidb_rowid = s.origem_edi_id" : '';
    $stmtEstoque = mysqli_prepare($conn, "
        SELECT TRIM(s.codigo_componente) AS codigo, $exprPlantaEst AS planta,
               SUM(COALESCE(CAST(s.estoque AS DECIMAL(18,4)), 0)) AS estoque_atual
        FROM estoque s
        $joinEdiEst
        WHERE TRIM(s.codigo_componente) IN ($phGrupo)
        GROUP BY TRIM(s.codigo_componente), $exprPlantaEst
    ");
    mysqli_stmt_bind_param($stmtEstoque, $tiposGrupo, ...$codigosGrupo);
    mysqli_stmt_execute($stmtEstoque);
    $resEstoque = mysqli_stmt_get_result($stmtEstoque);
    while ($linhaEst = mysqli_fetch_assoc($resEstoque)) {
        if (!$entraNaPlanta($linhaEst['planta'])) { continue; }
        $estoqueAtual += (float) $linhaEst['estoque_atual'];
        if ((string) $linhaEst['codigo'] !== $codigo) {
            $estoquePorAntigo[(string) $linhaEst['codigo']] = ($estoquePorAntigo[(string) $linhaEst['codigo']] ?? 0.0) + (float) $linhaEst['estoque_atual'];
        }
    }
    mysqli_stmt_close($stmtEstoque);

    // Notas: DEFEITO sai do estoque (desta planta, se a nota tiver planta)
    $notasDet = carregarNotasComponentes($conn);
    $defeitoDet = 0.0;
    foreach ($codigosGrupo as $codGrupoNota) {
        foreach ($notasDet[$codGrupoNota]['defeito_planta'] ?? [] as $plNotaD => $qNotaD) {
            if ($entraNaPlanta((string) $plNotaD)) { $defeitoDet += $qNotaD; }
        }
    }
    $estoqueAtual -= $defeitoDet;
    $paradoDet = !empty($notasDet[$codigo]['parado']);
    $fimProjetoDet = carregarFimProjetoComponentes($conn)[$codigo] ?? null;
    $encerradoDet = $fimProjetoDet !== null && $fimProjetoDet <= $hoje->format('Y-m-d');

    // Programação de entradas futuras (chegadas previstas), somadas por data.
    // Já recebido (Confirmar entrega) e ainda não Atendido: vale a quantidade/data RECEBIDAS.
    $exprPlantaProg = tabelaTemColunaMrp($conn, 'programacao', 'planta') ? "COALESCE(NULLIF(TRIM(planta), ''), '')" : "''";
    $stmtProg = mysqli_prepare($conn, "
        SELECT COALESCE(data_recebida, data) AS data, $exprPlantaProg AS planta,
               SUM(CASE WHEN COALESCE(bloqueado, 0) = 0 THEN COALESCE(quantidade_recebida, quantidade) ELSE 0 END) AS quantidade,
               SUM(COALESCE(quantidade_recebida, quantidade)) AS quantidade_todas
        FROM programacao
        WHERE TRIM(codigo_componente) IN ($phGrupo)
          AND (atendido = 0 OR atendido IS NULL)
        GROUP BY COALESCE(data_recebida, data), $exprPlantaProg
    ");
    mysqli_stmt_bind_param($stmtProg, $tiposGrupo, ...$codigosGrupo);
    mysqli_stmt_execute($stmtProg);
    $resProg = mysqli_stmt_get_result($stmtProg);
    while ($linha = mysqli_fetch_assoc($resProg)) {
        if (!$entraNaPlanta($linha['planta'])) { continue; }
        $programacaoPorData[$linha['data']] = ($programacaoPorData[$linha['data']] ?? 0.0) + (float) $linha['quantidade'];
        $programacaoTodasPorData[$linha['data']] = ($programacaoTodasPorData[$linha['data']] ?? 0.0) + (float) $linha['quantidade_todas'];
        $entradasBloqueadas += (float) $linha['quantidade_todas'] - (float) $linha['quantidade'];
    }
    ksort($programacaoPorData);
    ksort($programacaoTodasPorData);
    mysqli_stmt_close($stmtProg);

    // Demanda do EDI (quantidade EDI × consumo da BOM), na data de início de cada semana
    // Planta da demanda: a da linha da BOM (sem planta na BOM → a do EDI)
    $exprPlantaDem = $condPlantaEdi !== ''
        ? "COALESCE(NULLIF(TRIM(b.planta), ''), NULLIF(TRIM(e.planta), ''), '')"
        : (tabelaTemColunaMrp($conn, 'bomnova', 'planta') ? "COALESCE(NULLIF(TRIM(b.planta), ''), '')" : "''");
    $stmtDemanda = mysqli_prepare($conn, "
        SELECT e.data_inicio AS data, $exprPlantaDem AS planta,
               SUM(
                   COALESCE(CAST(e.quantidade AS DECIMAL(18,4)), 0)
                   * COALESCE(CAST(NULLIF(REPLACE(TRIM(b.consumo), ',', '.'), '') AS DECIMAL(18,6)), 0)
               ) AS quantidade
        FROM bomnova b
        JOIN edi e ON TRIM(b.material) = TRIM(e.material){$condPlantaEdi}{$condFimProjeto}
        WHERE TRIM(b.codigo_componente) IN ($phGrupo) AND (b.mrp IS NULL OR UPPER(TRIM(b.mrp)) <> 'N')
          AND (e.atendido = 0 OR e.atendido IS NULL)
        GROUP BY e.data_inicio, $exprPlantaDem
    ");
    mysqli_stmt_bind_param($stmtDemanda, $tiposGrupo, ...$codigosGrupo);
    mysqli_stmt_execute($stmtDemanda);
    $resDemanda = mysqli_stmt_get_result($stmtDemanda);
    $demandaPorPlantaDet = [];
    while ($linha = mysqli_fetch_assoc($resDemanda)) {
        if (!$entraNaPlanta($linha['planta'])) { continue; }
        $demandaPorData[$linha['data']] = ($demandaPorData[$linha['data']] ?? 0.0) + (float) $linha['quantidade'];
        $plDet = normalizarPlantaMrp((string) $linha['planta']);
        if ($plDet !== '') { $demandaPorPlantaDet[$plDet] = ($demandaPorPlantaDet[$plDet] ?? 0.0) + (float) $linha['quantidade']; }
    }
    ksort($demandaPorData);
    mysqli_stmt_close($stmtDemanda);

    // Parâmetros de compra do componente (MOQ, Lead Time, Estoque Mínimo/Máximo, setup) —
    // usados pra simular "o que aconteceria se você comprasse agora", igual ao Planejamento
    // de Compras, mas sem precisar registrar nada na tabela "programacao". Só entra em ação
    // se os 5 parâmetros obrigatórios estiverem preenchidos (mesma regra do Planejamento).
    $stmtParam = mysqli_prepare($conn, "
        SELECT moq, frozen_zone_dias, transit_time_dias, estoque_min_dias, estoque_max_dias, setup, congelamento_dias
        FROM parametros_compra
        WHERE TRIM(codigo_componente) = ?
          AND moq IS NOT NULL AND frozen_zone_dias IS NOT NULL AND transit_time_dias IS NOT NULL
          AND estoque_min_dias IS NOT NULL AND estoque_max_dias IS NOT NULL
        LIMIT 1
    ");
    mysqli_stmt_bind_param($stmtParam, 's', $codigo);
    mysqli_stmt_execute($stmtParam);
    $resParam = mysqli_stmt_get_result($stmtParam);
    $linhaParam = mysqli_fetch_assoc($resParam);
    if ($linhaParam) {
        $parametrosCompra = $linhaParam;
    }
    mysqli_stmt_close($stmtParam);
} catch (Throwable $erro) {
    error_log('Erro no detalhe do componente: ' . $erro->getMessage());
    $erroDetalhe = 'Não foi possível carregar os dados deste componente. Verifique se a tabela "programacao" já foi criada (veja sql_programacao.sql).';
}

// Firmado / pode alterar na linha "Entrada programada" (ver classificarFrozenZone em
// mrp_calculo.php): o pedido FIRMA quando começa a produzir = chegada − Transit Time −
// Lead Time, e segue firmado até chegar. Amarelo = firmado (chegada até hoje + LT + TT),
// laranja = ainda dá pra alterar, branco = sem pedido. O "Checar" não aparece aqui
// (só na Programação). Não entra no cálculo da compra.
$congelamentoDias = ($parametrosCompra !== null && $parametrosCompra['congelamento_dias'] !== null)
    ? (int) $parametrosCompra['congelamento_dias'] : null;
$leadFz = $parametrosCompra !== null ? (int) $parametrosCompra['frozen_zone_dias'] : 0;
$transitFz = $parametrosCompra !== null ? (int) $parametrosCompra['transit_time_dias'] : 0;
$limiteFrozen = $parametrosCompra !== null ? $hoje->modify('+' . ($leadFz + $transitFz) . ' days') : null;

// Monta a projeção dia a dia: saldo(dia) = saldo(dia anterior) + entrada do dia - saída do dia
// O ponto de partida (hoje) usa o estoque físico atual como saldo "anterior", já somando
// movimentos com data anterior a hoje (atrasados), que senão ficariam fora do intervalo exibido.
$dias = [];
if ($erroDetalhe === null) {
    $hojeChave = $hoje->format('Y-m-d');
    $entradaAtrasada = 0.0;
    foreach ($programacaoPorData as $dataMov => $qtd) {
        if ($dataMov < $hojeChave) {
            $entradaAtrasada += $qtd;
        }
    }
    $saidaAtrasada = 0.0;
    foreach ($demandaPorData as $dataMov => $qtd) {
        if ($dataMov < $hojeChave) {
            $saidaAtrasada += $qtd;
        }
    }

    $saldoAnterior = $estoqueAtual + $entradaAtrasada - $saidaAtrasada;
    $cursor = $hoje;
    while ($cursor <= $dataLimite) {
        $chave = $cursor->format('Y-m-d');
        $entrada = $programacaoPorData[$chave] ?? 0.0;
        $saida = $demandaPorData[$chave] ?? 0.0;
        $saldo = $saldoAnterior + $entrada - $saida;

        $dias[] = [
            'data' => $cursor,
            'entrada' => $entrada,
            'saida' => $saida,
            'saldo' => $saldo,
        ];

        $saldoAnterior = $saldo;
        $cursor = $cursor->modify('+1 day');
    }

    // Prévia "e se eu comprasse agora": roda o MESMO cálculo do Planejamento de Compras
    // (calcularParcelasCompraPlanejamento, em mrp_calculo.php), mas só pra este componente
    // e sem gravar nada — é uma simulação, não uma programação real. O horizonte usa 12
    // meses rolantes (igual ao Planejamento) pra achar a real data de necessidade, mesmo
    // que a tabela exibida (Evolução do Estoque) use o mesmo horizonte ($dataLimite,
    // hoje + 12 meses rolantes).
    // Planejamento = N em TODAS as linhas da BOM: o consumo aparece no saldo, mas não há sugestão de compra
    $semPlanejamento = (int) ($infoComponente['linhas_planejar'] ?? 1) === 0;
    if ($parametrosCompra !== null && $substituidoPor === null && !$semPlanejamento && !$paradoDet && !$encerradoDet) {
        $setupComp = $parametrosCompra['setup'] !== null ? (float) $parametrosCompra['setup'] : 0.0;
        $segurancaQtd = calcularEstoqueSegurancaQtd(
            $demandaPorData,
            $hoje,
            (int) $parametrosCompra['frozen_zone_dias'],
            (int) $parametrosCompra['transit_time_dias'],
            $setupComp
        );

        // Estoque Mínimo/Máximo convertidos de "dias" pra quantidade, pra mostrar na tela —
        // mesma conta que o Planejamento de Compras faz internamente (soma a demanda dos
        // próximos N dias a partir de hoje), só que fixada em "hoje" em vez de recalculada
        // dia a dia dentro da simulação. É um retrato do "quanto isso representa agora",
        // não o valor exato usado em cada dia da simulação (que muda com a demanda).
        $hojeChaveInfo = $hoje->format('Y-m-d');
        $fimJanelaMinInfo = $hoje->modify('+' . (int) $parametrosCompra['estoque_min_dias'] . ' days')->format('Y-m-d');
        foreach ($demandaPorData as $dataMov => $qtd) {
            if ($dataMov >= $hojeChaveInfo && $dataMov < $fimJanelaMinInfo) {
                $estoqueMinQtd += $qtd;
            }
        }
        $fimJanelaMaxInfo = $hoje->modify('+' . (int) $parametrosCompra['estoque_max_dias'] . ' days')->format('Y-m-d');
        foreach ($demandaPorData as $dataMov => $qtd) {
            if ($dataMov >= $hojeChaveInfo && $dataMov < $fimJanelaMaxInfo) {
                $estoqueMaxQtd += $qtd;
            }
        }

        $horizontePreview = horizonteComFimProjeto($hoje->modify('+12 months'), $fimProjetoDet);
        $loteDet = loteCompraMrp((float) $parametrosCompra['moq'], carregarParametrosImportacaoMrp()[$codigo] ?? null);
        // Janela de entrega do fornecedor: planta escolhida; em "Todas", a de maior demanda
        arsort($demandaPorPlantaDet);
        $plantaJanelaDet = $plantaSel !== '' ? $plantaSel : (string) (array_key_first($demandaPorPlantaDet) ?? ($plantasComp[0] ?? ''));
        $janelasDet = janelasDoComponente(carregarJanelasEntrega($conn, $horizontePreview), $infoComponente['fornecedores'] ?? '', $plantaJanelaDet);
        $resultadoPreview = calcularParcelasCompraPlanejamento(
            $estoqueAtual,
            $programacaoTodasPorData, // bloqueadas entram: o Planejamento/MRP não muda com o bloqueio
            $demandaPorData,
            $hoje,
            $horizontePreview,
            (float) $loteDet['multiplo'],
            (int) $parametrosCompra['frozen_zone_dias'],
            (int) $parametrosCompra['transit_time_dias'],
            (int) $parametrosCompra['estoque_min_dias'],
            (int) $parametrosCompra['estoque_max_dias'],
            $setupComp,
            $segurancaQtd,
            $janelasDet,
            (float) $loteDet['minimo']
        );
        $parcelasSugeridas = $resultadoPreview['parcelas'];
        $atrasoBaixadoDet = (float) ($resultadoPreview['atraso_baixado'] ?? 0);
        $minimoAntesDet = $resultadoPreview['minimo_antes_chegada'] ?? ['dias' => 0];
        $saldoComSugestaoPorData = $resultadoPreview['saldo_por_dia'];
    }
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Evolução do estoque | <?php echo h($codigo); ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="assets/dashboard.css" rel="stylesheet">
    <style>
        .evolucao-table { border-collapse: separate; border-spacing: 0; font-size: .8rem; }
        .evolucao-table th, .evolucao-table td {
            padding: 8px 10px;
            text-align: right;
            white-space: nowrap;
            border-bottom: 1px solid #e9eef3;
            border-right: 1px solid #f0f3f6;
        }
        .evolucao-table thead th {
            position: sticky;
            background: #f5f8fb;
            z-index: 2;
        }
        .evolucao-table thead tr:nth-child(1) th { top: 0; height: 16px; padding: 2px 10px; }
        .evolucao-table thead tr:nth-child(2) th { top: 18px; }
        .evolucao-table thead tr:nth-child(3) th { top: 53px; }
        .evolucao-table th:first-child,
        .evolucao-table td:first-child {
            position: sticky;
            left: 0;
            z-index: 3;
            text-align: left;
            background: #f5f8fb;
            min-width: 190px;
            box-shadow: 2px 0 0 #dce4ec;
        }
        .evolucao-table thead th:first-child { z-index: 4; }
        .col-evento { background: #eaf8ee; }
        .col-hoje { background: #fff7c4 !important; }
        .linha-saldo td { font-weight: 750; }
        .saldo-negativo { color: #c53535; }
        .valor-vazio { color: #b7c1cb; }
        .dot-edi {
            display: inline-block;
            width: 10px;
            height: 10px;
            border-radius: 50%;
            background: #2f9e44;
            margin-right: 3px;
            vertical-align: middle;
        }
        .scroll-wrapper { max-height: 70vh; overflow: auto; border: 1px solid #dce4ec; border-radius: 12px; }
        .linha-sugestao td { font-weight: 750; color: #1c6e2d; border-top: 2px dashed #2f9e44; }
        .linha-sugestao td.saldo-negativo { color: #c53535; }
        .col-compra-sugerida { background: #e4f7e9 !important; }
        /* Frozen Zone na linha "Entrada programada" (vence o amarelo-claro de hoje / verde de EDI) */
        .evolucao-table td.entrada-congelada { background: #ffe600 !important; font-weight: 750; color: #3d3500; }
        .evolucao-table td.entrada-alteravel { background: #ffb366 !important; font-weight: 750; color: #4a2600; }
        /* Compra sugerida: largura toda, espaço dividido igualmente entre as 5 colunas
           (20% cada), cabeçalho e conteúdo centralizados em cada coluna. */
        .tabela-compra-sugerida { width: 100%; table-layout: fixed; }
        .tabela-compra-sugerida th, .tabela-compra-sugerida td { width: 20%; padding: 10px 12px; text-align: center; white-space: nowrap; vertical-align: middle; }
        /* Dias cobertos: quantos dias o saldo do dia aguenta a demanda dali pra frente */
        .linha-dias-cobertos td { font-weight: 750; background: #fffbe6; }
        .linha-dias-cobertos td.dias-abaixo-min { color: #c53535; }
        .legenda-frozen span { display: inline-block; width: 14px; height: 14px; border-radius: 3px; vertical-align: middle; margin: 0 4px 0 12px; }
    </style>
</head>
<body>
    <header class="topbar">
        <div class="container-fluid dashboard-container d-flex flex-wrap align-items-center justify-content-between gap-3">
            <div>
                <span class="eyebrow">Supply Chain • Planejamento de materiais</span>
                <h1>Evolução do estoque</h1>
                <p class="mb-0">Saldo projetado dia a dia até <?php echo h($dataLimite->format('d/m/Y')); ?></p>
            </div>
            <nav class="d-flex flex-wrap gap-2" aria-label="Ações do sistema">
                <a class="btn btn-light btn-sm" href="index.php">🏠 Dashboard</a>
                <a class="btn btn-outline-light btn-sm" href="estoque.php">Estoque</a>
                <a class="btn btn-outline-light btn-sm" href="edi.php">EDI</a>
                <a class="btn btn-outline-light btn-sm" href="bomnova.php">BOM</a>
                <a class="btn btn-outline-light btn-sm" href="programacao.php">Programação</a>
                <a class="btn btn-outline-light btn-sm" href="parametros_compra.php">Parâmetros</a>
                <a class="btn btn-outline-light btn-sm" href="evolucao_geral.php">Evolução geral</a>
                <a class="btn btn-outline-light btn-sm" href="planejamento_compras.php">Planejamento de compras</a>
                <a class="btn btn-outline-light btn-sm" href="pedido_compra.php">📄 Pedido de Compra</a>
            </nav>
        </div>
    </header>

    <main class="container-fluid dashboard-container py-4">
        <?php if ($erroDetalhe !== null): ?>
            <div class="alert alert-danger" role="alert"><?php echo h($erroDetalhe); ?></div>
        <?php else: ?>

        <section class="filter-panel mb-4">
            <div class="d-flex flex-wrap justify-content-between align-items-start gap-3">
                <div>
                    <span class="eyebrow text-primary">Componente</span>
                    <h2 class="mb-2"><?php echo h($codigo); ?><?php if ($plantaSel !== ''): ?> <span class="badge bg-primary align-middle">Planta <?php echo h($plantaSel); ?></span><?php endif; ?></h2>
                    <?php if (count($plantasComp) >= 2): ?>
                        <div class="btn-group btn-group-sm" role="group" aria-label="Planta">
                            <a class="btn <?php echo $plantaSel === '' ? 'btn-primary' : 'btn-outline-primary'; ?>" href="?codigo=<?php echo urlencode($codigo); ?>" title="Todas as plantas somadas">Todas</a>
                            <?php foreach ($plantasComp as $plOp): ?>
                                <a class="btn <?php echo $plantaSel === $plOp ? 'btn-primary' : 'btn-outline-primary'; ?>" href="?codigo=<?php echo urlencode($codigo); ?>&planta=<?php echo urlencode($plOp); ?>" title="Só estoque, programação e EDI da planta <?php echo h($plOp); ?>"><?php echo h($plOp); ?></a>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
                <form method="GET" class="d-flex gap-2" style="min-width:320px">
                    <input class="form-control form-control-sm" name="codigo" list="lista-componentes-detalhe" placeholder="Ver outro componente..." autocomplete="off" required>
                    <button class="btn btn-primary btn-sm" type="submit">Ver</button>
                </form>
                <datalist id="lista-componentes-detalhe">
                    <?php foreach ($componentesLista as $cod => $desc): ?><option value="<?php echo h($cod); ?>"><?php echo h($desc); ?></option><?php endforeach; ?>
                </datalist>
            </div>
            <p class="mb-1"><strong>Descrição:</strong> <?php echo h($infoComponente['descricao'] ?: '—'); ?></p>
            <p class="mb-1"><strong>Fornecedor(es):</strong> <?php echo h($infoComponente['fornecedores'] ?: 'Não informado'); ?></p>
            <p class="mb-1"><strong>Projeto(s):</strong> <?php echo h($infoComponente['projetos'] ?: '—'); ?></p>
            <?php if ($plantaSel !== ''): ?><p class="mb-1 text-primary"><strong>Visão da planta <?php echo h($plantaSel); ?>:</strong> estoque, programação e EDI só desta planta<?php echo $plantaSel === ($plantasComp[0] ?? '') ? ' (inclui o que está sem planta)' : ''; ?>.</p><?php endif; ?>
            <p class="mb-0"><strong>Estoque físico atual (hoje):</strong> <?php echo numeroBr($estoqueAtual); ?><?php if (!empty($codigosAntigos)): ?> <small class="text-muted">(inclui <?php echo h(implode(', ', $codigosAntigos)); ?>)</small><?php endif; ?><?php if ($defeitoDet > 0): ?> <small class="text-danger">(já sem <?php echo numeroBr($defeitoDet, 0); ?> em defeito — ver Notas)</small><?php endif; ?></p>
            <?php if ($fimProjetoDet !== null): ?><p class="mb-0 mt-1">🏁 <strong>Fim do projeto:</strong> <?php echo h(date('d/m/Y', strtotime($fimProjetoDet))); ?> — demanda depois dessa data não conta e não há compra com chegada depois dela (<a href="excesso.php">Excesso</a>).</p><?php endif; ?>
        </section>

        <?php
            // Notas do componente (ativas e histórico)
            $notasTela = [];
            if ($temTabelaNota) {
                $stmtNL = mysqli_prepare($conn, "SELECT id, COALESCE(TRIM(planta), '') AS planta, tipo, quantidade, texto, criado_por, criado_em, ativo, encerrado_em, encerrado_por FROM componente_nota WHERE TRIM(codigo_componente) = ? ORDER BY ativo DESC, criado_em DESC LIMIT 50");
                mysqli_stmt_bind_param($stmtNL, 's', $codigo);
                mysqli_stmt_execute($stmtNL);
                $notasTela = mysqli_fetch_all(mysqli_stmt_get_result($stmtNL), MYSQLI_ASSOC);
                mysqli_stmt_close($stmtNL);
            }
            $rotNota = ['nota' => ['📝 Nota', 'secondary'], 'defeito' => ['⚠ Defeito', 'danger'], 'parado' => ['⏸ Parado', 'warning']];
            $ativasNota = array_filter($notasTela, fn($n) => (int) $n['ativo'] === 1);
        ?>
        <details class="table-card mb-4 p-3" id="notas" <?php echo (!empty($ativasNota) || isset($_GET['nota'])) ? 'open' : ''; ?>>
            <summary class="fw-bold" style="cursor:pointer">📝 Notas do componente<?php if (!empty($ativasNota)): ?> <span class="badge bg-primary"><?php echo count($ativasNota); ?> ativa(s)</span><?php endif; ?></summary>
            <?php if (!$temTabelaNota): ?>
                <div class="alert alert-warning mt-2 mb-0">A tabela <code>componente_nota</code> ainda não foi criada no banco.</div>
            <?php else: ?>
                <?php if (($_GET['nota'] ?? '') === 'erro'): ?><div class="alert alert-danger py-2 mt-2">Escreva a nota (e a quantidade, se for Defeito).</div><?php endif; ?>
                <form method="POST" class="row g-2 align-items-end mt-1">
                    <input type="hidden" name="acao" value="salvar_nota">
                    <input type="hidden" name="codigo" value="<?php echo h($codigo); ?>">
                    <div class="col-6 col-md-2">
                        <label class="form-label small mb-1">Tipo</label>
                        <select name="tipo" class="form-select form-select-sm" id="tipo-nota">
                            <option value="nota">📝 Nota (só aviso)</option>
                            <option value="defeito">⚠ Defeito (tira do estoque)</option>
                            <option value="parado">⏸ Parado (não comprar)</option>
                        </select>
                    </div>
                    <div class="col-6 col-md-2" id="campo-qtd-nota" style="display:none">
                        <label class="form-label small mb-1">Qtd com defeito</label>
                        <input type="text" name="quantidade" class="form-control form-control-sm" inputmode="decimal">
                    </div>
                    <?php if (count($plantasComp) >= 2): ?>
                    <div class="col-6 col-md-1">
                        <label class="form-label small mb-1">Planta</label>
                        <select name="planta_nota" class="form-select form-select-sm">
                            <option value="">—</option>
                            <?php foreach ($plantasComp as $plOp): ?><option value="<?php echo h($plOp); ?>" <?php echo $plantaSel === $plOp ? 'selected' : ''; ?>><?php echo h($plOp); ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <?php endif; ?>
                    <div class="col-12 col-md">
                        <label class="form-label small mb-1">Nota</label>
                        <input type="text" name="texto" maxlength="2000" class="form-control form-control-sm" placeholder="Ex.: lote 2311 com rebarba, aguardando análise do fornecedor" required>
                    </div>
                    <div class="col-6 col-md-auto d-grid">
                        <button class="btn btn-primary btn-sm" type="submit">Salvar nota</button>
                    </div>
                </form>
                <?php if (!empty($notasTela)): ?>
                <div class="table-responsive mt-3">
                    <table class="table table-sm align-middle mb-0">
                        <thead><tr><th>Tipo</th><th class="text-end">Qtd</th><th class="text-center">Planta</th><th>Nota</th><th>Quem / quando</th><th></th></tr></thead>
                        <tbody>
                        <?php foreach ($notasTela as $n): $ativa = (int) $n['ativo'] === 1; ?>
                            <tr class="<?php echo $ativa ? '' : 'text-muted'; ?>">
                                <td><span class="badge bg-<?php echo h($rotNota[$n['tipo']][1] ?? 'secondary'); ?><?php echo $ativa ? '' : '-subtle text-dark'; ?>"><?php echo h($rotNota[$n['tipo']][0] ?? $n['tipo']); ?></span></td>
                                <td class="text-end"><?php echo $n['quantidade'] !== null ? numeroBr($n['quantidade'], 0) : ''; ?></td>
                                <td class="text-center"><?php echo h($n['planta'] ?: '—'); ?></td>
                                <td style="white-space:pre-wrap"><?php echo h($n['texto']); ?></td>
                                <td class="small"><?php echo h(($n['criado_por'] ?: '—') . ' · ' . date('d/m/Y H:i', strtotime((string) $n['criado_em']))); ?><?php if (!$ativa && $n['encerrado_em']): ?><br>encerrada <?php echo h(date('d/m/Y', strtotime((string) $n['encerrado_em'])) . ($n['encerrado_por'] ? ' por ' . $n['encerrado_por'] : '')); ?><?php endif; ?></td>
                                <td>
                                    <?php if ($ativa): ?>
                                    <form method="POST" class="m-0" onsubmit="return confirm('Encerrar esta nota? <?php echo $n['tipo'] === 'defeito' ? 'A quantidade volta pro estoque do MRP.' : ($n['tipo'] === 'parado' ? 'O componente volta a ter sugestão de compra.' : ''); ?>');">
                                        <input type="hidden" name="acao" value="encerrar_nota">
                                        <input type="hidden" name="codigo" value="<?php echo h($codigo); ?>">
                                        <input type="hidden" name="id" value="<?php echo (int) $n['id']; ?>">
                                        <button class="btn btn-outline-secondary btn-sm" type="submit">Encerrar</button>
                                    </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
                <script>
                    (function () {
                        const t = document.getElementById('tipo-nota'), c = document.getElementById('campo-qtd-nota');
                        if (t && c) { const f = () => { c.style.display = t.value === 'defeito' ? '' : 'none'; }; t.addEventListener('change', f); f(); }
                    })();
                </script>
            <?php endif; ?>
        </details>

        <?php if ($entradasBloqueadas > 0): ?>
            <div class="alert alert-danger" role="alert">
                ⛔ <strong><?php echo numeroBr($entradasBloqueadas, 0); ?></strong> peça(s) de entradas programadas estão <strong>Bloqueadas</strong> na <a href="programacao.php?busca=<?php echo urlencode($codigo); ?>">Programação</a> e não entram no saldo abaixo.
                A compra sugerida (mesma lógica do Planejamento) continua considerando essas chegadas.
            </div>
        <?php endif; ?>

        <?php if ($substituidoPor !== null): ?>
            <div class="alert alert-warning" role="alert">
                🔁 Este código foi <strong>substituído por <a href="detalhe_componente.php?codigo=<?php echo urlencode($substituidoPor); ?>"><?php echo h($substituidoPor); ?></a></strong> na BOM.
                Ele não gera sugestão de compra — o saldo dele é consumido primeiro pelo <?php echo h($substituidoPor); ?>.
            </div>
        <?php elseif (!empty($codigosAntigos)): ?>
            <div class="alert alert-warning" role="alert">
                🔁 Substitui
                <?php foreach ($codigosAntigos as $i => $antigo): ?><?php echo $i > 0 ? ', ' : ''; ?><a href="detalhe_componente.php?codigo=<?php echo urlencode($antigo); ?>"><strong><?php echo h($antigo); ?></strong></a> (estoque <?php echo numeroBr($estoquePorAntigo[$antigo] ?? 0, 0); ?>)<?php endforeach; ?>.
                O estoque, as entradas programadas e a demanda do código antigo já estão somados abaixo — a compra do <?php echo h($codigo); ?> só aparece depois que esse saldo for consumido.
            </div>
        <?php endif; ?>

        <?php if ($substituidoPor !== null): ?>
        <?php elseif ($paradoDet): ?>
            <div class="alert alert-warning" role="alert">
                ⏸ Este componente está marcado como <strong>Parado</strong> nas <a href="#notas">Notas</a>: o consumo aparece no saldo abaixo,
                mas o sistema não sugere compra até a nota ser encerrada.
            </div>
        <?php elseif ($encerradoDet): ?>
            <div class="alert alert-secondary" role="alert">
                🏁 O(s) projeto(s) deste componente terminaram em <?php echo h(date('d/m/Y', strtotime($fimProjetoDet))); ?>: sem sugestão de compra.
                O que sobrar no estoque aparece em <a href="excesso.php">Excesso e obsolescência</a>.
            </div>
        <?php elseif ($semPlanejamento): ?>
            <div class="alert alert-secondary" role="alert">
                Este componente está com <strong>Planejamento = N</strong> na BOM: o consumo aparece no saldo abaixo,
                mas o sistema não sugere compra.
            </div>
        <?php elseif ($parametrosCompra === null): ?>
            <div class="alert alert-secondary" role="alert">
                Este componente não tem os 5 parâmetros de compra preenchidos (MOQ, Lead Time, Transit Time,
                Estoque Mínimo e Estoque Máximo) em <a href="parametros_compra.php">Parâmetros de Compra</a>,
                então não é possível simular o efeito de uma compra sugerida aqui.
            </div>
        <?php else: ?>
            <section class="metrics-grid mb-4" aria-label="Parâmetros de compra e estoque">
                <article class="metric-card metric-neutral">
                    <span class="metric-label">Estoque atual</span>
                    <strong><?php echo numeroBr($estoqueAtual, 0); ?></strong>
                    <small>Físico, hoje</small>
                </article>
                <article class="metric-card metric-info">
                    <span class="metric-label">Estoque mínimo</span>
                    <strong><?php echo numeroBr($estoqueMinQtd, 0); ?></strong>
                    <small><?php echo (int) $parametrosCompra['estoque_min_dias']; ?> dias de demanda</small>
                </article>
                <article class="metric-card metric-warning">
                    <span class="metric-label">Estoque de segurança</span>
                    <strong><?php echo numeroBr($segurancaQtd, 0); ?></strong>
                    <small>Calculado automaticamente</small>
                </article>
                <article class="metric-card metric-excesso">
                    <span class="metric-label">Estoque máximo</span>
                    <strong><?php echo numeroBr($estoqueMaxQtd, 0); ?></strong>
                    <small><?php echo (int) $parametrosCompra['estoque_max_dias']; ?> dias de demanda</small>
                </article>
                <article class="metric-card metric-neutral">
                    <span class="metric-label">Frozen Zone</span>
                    <strong><?php echo $parametrosCompra['congelamento_dias'] !== null ? (int) $parametrosCompra['congelamento_dias'] : '—'; ?></strong>
                    <small><?php echo ($congelamentoDias !== null ? 'dias a partir do início da produção' : 'não cadastrado em Parâmetros') . ' • firmadas: chegadas até ' . h($limiteFrozen->format('d/m/Y')); ?></small>
                </article>
                <article class="metric-card metric-neutral">
                    <span class="metric-label">Lead Time total</span>
                    <strong><?php echo (int) $parametrosCompra['frozen_zone_dias'] + (int) $parametrosCompra['transit_time_dias']; ?></strong>
                    <small>Lead Time (<?php echo (int) $parametrosCompra['frozen_zone_dias']; ?>) + Transit Time (<?php echo (int) $parametrosCompra['transit_time_dias']; ?>)</small>
                </article>
            </section>

        <?php if (($minimoAntesDet['dias'] ?? 0) > 0 && $atrasoBaixadoDet <= 0): ?>
            <div class="alert alert-warning py-2" role="alert">
                ⚠ O saldo fica abaixo do Estoque Mínimo a partir de <strong><?php echo h(date('d/m/Y', strtotime($minimoAntesDet['primeiro']))); ?></strong>
                (<?php echo (int) $minimoAntesDet['dias']; ?> dia(s)) antes da primeira compra possível chegar (hoje + Lead Time + Transit Time<?php echo !empty($janelasDet) ? ' e a janela do fornecedor' : ''; ?>)<?php echo !empty($minimoAntesDet['zera']) ? ', chegando a <strong>zerar</strong>' : ''; ?>.
                Só a programação já colocada (ou uma entrega fora do prazo normal) resolve esse período.
            </div>
        <?php endif; ?>
        <?php if ($atrasoBaixadoDet > 0): ?>
            <div class="alert alert-warning py-2" role="alert">
                ⚠ <strong><?php echo numeroBr($atrasoBaixadoDet, 0); ?></strong> de demanda fica descoberta antes da primeira compra possível chegar (hoje + Lead Time + Transit Time).
                Ela não é reposta: a compra sugerida cobre só a demanda dali em diante.
            </div>
        <?php endif; ?>
        <?php if (empty($parcelasSugeridas)): ?>
            <div class="alert alert-success" role="alert">
                Com a programação já colocada, nenhuma compra nova é necessária nos próximos 12 meses — o saldo
                não fica abaixo do Estoque Mínimo + Segurança em nenhum momento.
            </div>
        <?php else: ?>
            <section class="table-card mb-4">
                <div class="table-toolbar">
                    <div>
                        <span class="eyebrow text-primary">Simulação</span>
                        <h2>Compra sugerida (prévia, ainda não registrada)</h2>
                        <p>Mesma lógica do <a href="planejamento_compras.php">Planejamento de Compras</a> — a linha
                            tracejada verde na tabela abaixo mostra o efeito dessa compra no saldo, sem precisar
                            registrar nada em Programação.</p>
                    </div>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm mb-0 tabela-compra-sugerida">
                        <thead>
                            <tr>
                                <th>Status</th>
                                <th>Data sugerida do pedido</th>
                                <th>Data de necessidade (recebimento)</th>
                                <th>Quantidade</th>
                                <th title="Quantos dias essa compra dura contra a demanda, a partir da data de necessidade (recebimento)">Dias (programação)</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($parcelasSugeridas as $p): ?>
                                <tr>
                                    <td>
                                        <?php if ($p['status'] === 'urgente'): ?>
                                            <span class="badge bg-danger">Urgente</span>
                                        <?php else: ?>
                                            <span class="badge bg-secondary">Programada</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><?php echo h($p['data']->format('d/m/Y')); ?></td>
                                    <td><?php echo h($p['data_necessidade']->format('d/m/Y')); ?><?php if (!empty($janelasDet)): ?> <small class="text-primary" title="<?php echo h('Fornecedor com janela de entrega na planta ' . $plantaJanelaDet . (!empty($p['janela_ajustada']) ? ': necessidade em ' . $p['data_necessidade_sem_janela']->format('d/m/Y') . ', chegada na janela ' . (($p['janela_direcao'] ?? '') === 'depois' ? (int) $p['janela_dias'] . ' dia(s) DEPOIS' . (($p['janela_descoberto'] ?? '') === 'falta' ? ' — saldo NEGATIVO até a chegada' : (($p['janela_descoberto'] ?? '') === 'abaixo_minimo' ? ' — abaixo do Estoque Mínimo até a chegada' : '')) : 'antes') : '')); ?>"><?php echo ($p['janela_direcao'] ?? '') === 'depois' ? '🗓+' . (int) $p['janela_dias'] . 'd' : '🗓'; ?></small><?php endif; ?></td>
                                    <td><?php echo numeroBr($p['quantidade'], 0); ?></td>
                                    <td><?php echo h(textoDiasCobertura(diasDeCobertura($demandaPorData, $p['data_necessidade'], (float) $p['quantidade']))); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        <?php endif; ?>
        <?php endif; ?>

        <section class="table-card">
            <div class="table-toolbar">
                <div>
                    <span class="eyebrow text-primary">Projeção</span>
                    <h2>Saldo dia a dia</h2>
                    <p class="legenda-frozen">De <?php echo h($hoje->format('d/m/Y')); ?> até <?php echo h($dataLimite->format('d/m/Y')); ?> • coluna amarela-clara = hoje
                        <?php if ($limiteFrozen !== null): ?>
                            • Entrada programada:
                            <span style="background:#ffe600"></span>firmada (já começou a produzir: chegadas até <?php echo h($limiteFrozen->format('d/m/Y')); ?>)
                            <span style="background:#ffb366"></span>pode alterar
                        <?php endif; ?>
                    </p>
                </div>
            </div>
            <div class="scroll-wrapper">
                <table class="evolucao-table mb-0">
                    <thead>
                        <tr>
                            <th></th>
                            <?php foreach ($dias as $dia): ?>
                                <th class="linha-marcador <?php echo $dia['data']->format('Y-m-d') === $hoje->format('Y-m-d') ? 'col-hoje' : ''; ?>">
                                    <?php if ($dia['saida'] > 0): ?><span class="dot-edi" title="Tem demanda EDI nesta data"></span><?php endif; ?>
                                </th>
                            <?php endforeach; ?>
                        </tr>
                        <tr>
                            <th>Semana</th>
                            <?php foreach ($dias as $dia): ?>
                                <?php
                                    $classesCab = [];
                                    if ($dia['saida'] > 0) { $classesCab[] = 'col-evento'; }
                                    if ($dia['data']->format('Y-m-d') === $hoje->format('Y-m-d')) { $classesCab[] = 'col-hoje'; }
                                ?>
                                <th class="<?php echo h(implode(' ', $classesCab)); ?>">
                                    <?php echo $dia['data']->format('W'); ?>
                                </th>
                            <?php endforeach; ?>
                        </tr>
                        <tr>
                            <th>Data</th>
                            <?php foreach ($dias as $dia): ?>
                                <?php
                                    $classesCab = [];
                                    if ($dia['saida'] > 0) { $classesCab[] = 'col-evento'; }
                                    if ($dia['data']->format('Y-m-d') === $hoje->format('Y-m-d')) { $classesCab[] = 'col-hoje'; }
                                ?>
                                <th class="<?php echo h(implode(' ', $classesCab)); ?>">
                                    <?php echo $dia['data']->format('d/m/Y'); ?>
                                </th>
                            <?php endforeach; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td>Entrada programada</td>
                            <?php foreach ($dias as $dia): ?>
                                <?php
                                    $classesCel = [];
                                    $tituloEntrada = '';
                                    if ($dia['saida'] > 0) { $classesCel[] = 'col-evento'; }
                                    if ($dia['data']->format('Y-m-d') === $hoje->format('Y-m-d')) { $classesCel[] = 'col-hoje'; }
                                    if ($dia['entrada'] != 0 && $limiteFrozen !== null) {
                                        $fzEntrada = classificarFrozenZone($dia['data'], $hoje, $leadFz, $transitFz, $congelamentoDias);
                                        $classesCel[] = $fzEntrada['situacao'] === 'firmado' ? 'entrada-congelada' : 'entrada-alteravel';
                                        $tituloEntrada = $fzEntrada['situacao'] === 'firmado'
                                            ? 'Firmado — já começou a produzir em ' . $fzEntrada['inicio_producao']->format('d/m/Y') . ', não pode alterar'
                                            : 'Pode alterar — firma em ' . $fzEntrada['inicio_producao']->format('d/m/Y') . ' (chegada − ' . $transitFz . 'd TT − ' . $leadFz . 'd LT)';
                                    }
                                ?>
                                <td class="<?php echo h(implode(' ', $classesCel)); ?>"<?php if ($tituloEntrada !== ''): ?> title="<?php echo h($tituloEntrada); ?>"<?php endif; ?>>
                                    <?php echo $dia['entrada'] != 0 ? numeroBr($dia['entrada'], 0) : '<span class="valor-vazio">—</span>'; ?>
                                </td>
                            <?php endforeach; ?>
                        </tr>
                        <tr>
                            <td>Saída (demanda EDI)</td>
                            <?php foreach ($dias as $dia): ?>
                                <?php
                                    $classesCel = [];
                                    if ($dia['saida'] > 0) { $classesCel[] = 'col-evento'; }
                                    if ($dia['data']->format('Y-m-d') === $hoje->format('Y-m-d')) { $classesCel[] = 'col-hoje'; }
                                ?>
                                <td class="<?php echo h(implode(' ', $classesCel)); ?>">
                                    <?php echo $dia['saida'] > 0 ? numeroBr($dia['saida'], 0) : '<span class="valor-vazio">—</span>'; ?>
                                </td>
                            <?php endforeach; ?>
                        </tr>
                        <tr class="linha-saldo">
                            <td>Saldo projetado</td>
                            <?php foreach ($dias as $dia): ?>
                                <?php
                                    $classes = [];
                                    if ($dia['saida'] > 0) {
                                        $classes[] = 'col-evento';
                                    }
                                    if ($dia['data']->format('Y-m-d') === $hoje->format('Y-m-d')) {
                                        $classes[] = 'col-hoje';
                                    }
                                    if ($dia['saldo'] < 0) {
                                        $classes[] = 'saldo-negativo';
                                    }
                                ?>
                                <td class="<?php echo h(implode(' ', $classes)); ?>"><?php echo numeroBr($dia['saldo'], 0); ?></td>
                            <?php endforeach; ?>
                        </tr>
                        <?php if (!empty($parcelasSugeridas)): ?>
                        <?php
                            // Datas em que uma parcela sugerida ficaria disponível (usadas só
                            // pra destacar a coluna correspondente nesta linha extra).
                            $datasDisponibilidade = [];
                            foreach ($parcelasSugeridas as $p) {
                                $datasDisponibilidade[$p['data_disponibilidade']->format('Y-m-d')] = true;
                            }
                        ?>
                        <tr class="linha-sugestao" title="Saldo simulado se a(s) compra(s) sugerida(s) acima fossem colocadas agora">
                            <td>Saldo com compra sugerida</td>
                            <?php foreach ($dias as $dia): ?>
                                <?php
                                    $chaveDia = $dia['data']->format('Y-m-d');
                                    $classes = [];
                                    if ($dia['saida'] > 0) {
                                        $classes[] = 'col-evento';
                                    }
                                    if ($chaveDia === $hoje->format('Y-m-d')) {
                                        $classes[] = 'col-hoje';
                                    }
                                    if (isset($datasDisponibilidade[$chaveDia])) {
                                        $classes[] = 'col-compra-sugerida';
                                    }
                                    $saldoSugerido = $saldoComSugestaoPorData[$chaveDia] ?? $dia['saldo'];
                                    if ($saldoSugerido < 0) {
                                        $classes[] = 'saldo-negativo';
                                    }
                                ?>
                                <td class="<?php echo h(implode(' ', $classes)); ?>"><?php echo numeroBr($saldoSugerido, 0); ?></td>
                            <?php endforeach; ?>
                        </tr>
                        <?php endif; ?>
                        <?php
                            // Dias cobertos — mesma regra da planilha:
                            //   =ARREDONDAR.PARA.BAIXO(Estoque / (MÉDIA(EDI das próximas 5 semanas) / 5))
                            // ou seja, saldo do dia ÷ consumo médio por DIA ÚTIL das 5 semanas seguintes
                            // (soma da demanda dos próximos 35 dias ÷ 5 semanas ÷ 5 dias úteis).
                            // Saldo = "Saldo com compra sugerida" (ou "Saldo projetado" se não houver
                            // sugestão). Sem demanda nas 5 semanas seguintes = "—" (SEERRO da planilha).
                            // Vermelho = abaixo do Estoque Mínimo (dias) cadastrado.
                            $minDiasCobertura = $parametrosCompra !== null ? (int) $parametrosCompra['estoque_min_dias'] : 0;
                        ?>
                        <tr class="linha-dias-cobertos" title="Saldo do dia ÷ consumo médio por dia útil das 5 semanas seguintes (mesma fórmula da planilha)">
                            <td>Dias cobertos</td>
                            <?php foreach ($dias as $dia): ?>
                                <?php
                                    $chaveDia = $dia['data']->format('Y-m-d');
                                    $saldoBase = (float) ($saldoComSugestaoPorData[$chaveDia] ?? $dia['saldo']);
                                    $iniJanela = $dia['data']->modify('+1 day')->format('Y-m-d');
                                    $fimJanela = $dia['data']->modify('+35 days')->format('Y-m-d');
                                    $demanda5Semanas = 0.0;
                                    foreach ($demandaPorData as $dataDem => $qtdDem) {
                                        if ($dataDem >= $iniJanela && $dataDem <= $fimJanela) {
                                            $demanda5Semanas += $qtdDem;
                                        }
                                    }
                                    $consumoDiaUtil = $demanda5Semanas / 5 / 5;
                                    $diasCob = $consumoDiaUtil > 0 ? (int) ($saldoBase / $consumoDiaUtil) : null; // (int) = arredonda pra baixo (em direção ao zero)
                                    $classes = [];
                                    if ($dia['saida'] > 0) { $classes[] = 'col-evento'; }
                                    if ($chaveDia === $hoje->format('Y-m-d')) { $classes[] = 'col-hoje'; }
                                    if ($diasCob !== null && $minDiasCobertura > 0 && $diasCob < $minDiasCobertura) { $classes[] = 'dias-abaixo-min'; }
                                ?>
                                <td class="<?php echo h(implode(' ', $classes)); ?>"><?php echo $diasCob === null ? '<span class="valor-vazio">—</span>' : number_format($diasCob, 0, ',', '.'); ?></td>
                            <?php endforeach; ?>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <?php endif; ?>
    </main>
</body>
</html>
