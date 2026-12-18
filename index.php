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

// Monta o texto exibido no badge de status. Pra "atenção", detalha o motivo
// (chegada programada em breve, perto do mínimo, ou os dois) em vez de mostrar
// só "Atenção" genérico — o filtro e a contagem continuam agrupados como
// "atencao" por trás, isso é só o texto mostrado na tela.
function rotuloBadge(array $linha, array $rotulosStatus): string
{
    if ($linha['status'] !== 'atencao') {
        return $rotulosStatus[$linha['status']];
    }
    return match ($linha['atencao_motivo'] ?? null) {
        'chegada' => 'Atenção · Chegada em breve',
        'minimo' => 'Atenção · Perto do mínimo',
        'ambos' => 'Atenção · Chegada + Mínimo',
        default => 'Atenção',
    };
}

// Classifica o componente dentro da janela de curto prazo (hoje até hoje+diasJanela),
// usando os limites Min/Max (em dias de cobertura) convertidos em quantidade através da
// demanda "local" (próximos 60 dias a partir de hoje — não o horizonte inteiro, pra não
// diluir a taxa com demanda distante e gerar alarme falso ou nunca alertar excesso).
//
// Estoque de segurança: piso calculado automaticamente (ver calcularEstoqueSegurancaQtd)
// que nunca deveria ser furado em condições normais. O gatilho de "crítico" dispara
// quando o saldo projetado cai abaixo desse piso, não só quando fica negativo — ou seja,
// soa ANTES do estoque realmente zerar. Se o cálculo resultar em 0 (sem setup cadastrado,
// por exemplo), o comportamento é idêntico ao de antes (piso = 0).
function calcularStatusJanela(
    float $estoqueAtual,
    array $programacaoPorData,
    array $demandaPorData,
    DateTimeImmutable $hoje,
    int $diasJanela,
    int $minDias,
    int $maxDias,
    float $segurancaQtd = 0.0
): array {
    $hojeChave = $hoje->format('Y-m-d');

    $entradaAtrasada = 0.0;
    foreach ($programacaoPorData as $d => $q) {
        if ($d < $hojeChave) { $entradaAtrasada += $q; }
    }
    $saidaAtrasada = 0.0;
    foreach ($demandaPorData as $d => $q) {
        if ($d < $hojeChave) { $saidaAtrasada += $q; }
    }

    $saldoInicial = $estoqueAtual + $entradaAtrasada - $saidaAtrasada;

    // Guarda o saldo e a demanda de CADA dia (não só o min/max), pra poder recalcular o
    // piso do Estoque Mínimo/Máximo a partir do dia exato do pior/melhor ponto — ver
    // comentário mais abaixo, onde isso é usado.
    $saldoPorDia = [];
    $demandaPorDia = [];
    $saldoAnterior = $saldoInicial;
    $cursor = $hoje;
    $fimJanela = $hoje->modify("+{$diasJanela} days");
    $i = 0;
    while ($cursor <= $fimJanela) {
        $chave = $cursor->format('Y-m-d');
        $entrada = $programacaoPorData[$chave] ?? 0.0;
        $saida = $demandaPorData[$chave] ?? 0.0;
        $saldoAnterior = $saldoAnterior + $entrada - $saida;
        $saldoPorDia[$i] = $saldoAnterior;
        $demandaPorDia[$i] = $saida;
        $i++;
        $cursor = $cursor->modify('+1 day');
    }
    $n = $i;

    // Min/Max saldo — o saldo de "antes de hoje" (com atrasado já líquido) também entra
    // como candidato, igual ao comportamento original; se o mínimo/máximo acabar sendo
    // esse valor inicial, usa o dia 0 (hoje) como referência pro cálculo dinâmico abaixo.
    $minSaldo = $saldoInicial;
    $maxSaldo = $saldoInicial;
    $iMinSaldo = 0;
    $iMaxSaldo = 0;
    for ($k = 0; $k < $n; $k++) {
        if ($saldoPorDia[$k] < $minSaldo) { $minSaldo = $saldoPorDia[$k]; $iMinSaldo = $k; }
        if ($saldoPorDia[$k] > $maxSaldo) { $maxSaldo = $saldoPorDia[$k]; $iMaxSaldo = $k; }
    }

    // Prefixo de demanda pra somar rápido "quanto de demanda existe do dia k em diante".
    $prefixoDemanda = array_fill(0, $n + 1, 0.0);
    for ($k = 0; $k < $n; $k++) {
        $prefixoDemanda[$k + 1] = $prefixoDemanda[$k] + $demandaPorDia[$k];
    }

    // Min/Max em quantidade = demanda JÁ CONHECIDA dentro dos respectivos períodos, contada
    // a partir do dia do PRÓPRIO pior/melhor ponto — não mais fixo a partir de hoje. Contar
    // a partir de hoje inflava o piso quando um evento grande de demanda caía dentro da
    // janela de Min dias: o saldo logo depois desse evento (mesmo positivo e já coberto)
    // parecia "abaixo do mínimo" só porque aquele evento fazia parte da conta do próprio piso.
    $fimMin = min($n, $iMinSaldo + $minDias);
    $minQtd = $prefixoDemanda[$fimMin] - $prefixoDemanda[$iMinSaldo];
    $fimMax = min($n, $iMaxSaldo + $maxDias);
    $maxQtd = $prefixoDemanda[$fimMax] - $prefixoDemanda[$iMaxSaldo];

    // Piso unificado com o Planejamento de Compras (ver mrp_calculo.php): soma a demanda
    // da janela do Estoque Mínimo com o Estoque de Segurança, em vez de tratar os dois como
    // limiares separados (o que antes fazia esta tela "acender o farol" em pontos diferentes
    // do Planejamento para o mesmo componente).
    $piso = $minQtd + $segurancaQtd;

    if ($minSaldo < $piso) {
        // Antes de marcar "crítico" (precisa de uma NOVA compra urgente), verifica se o
        // déficit já está coberto por programação pendente (pedido já feito, só não chegou
        // ainda). Se a soma da programação futura (ainda não recebida) cobrir o quanto o
        // saldo cairia abaixo do piso, o problema é só de timing/atraso da entrega — vira
        // "atenção" (acompanhar/cobrar fornecedor), não "compra urgente". Se nem toda a
        // programação pendente é suficiente pra cobrir o déficit, continua "crítico": falta
        // comprar mais além do que já está a caminho.
        $deficit = $piso - $minSaldo;
        $programacaoPendenteQtd = 0.0;
        foreach ($programacaoPorData as $d => $q) {
            if ($d >= $hojeChave) {
                $programacaoPendenteQtd += $q;
            }
        }
        $status = $programacaoPendenteQtd >= $deficit ? 'atencao' : 'critico';
    } elseif ($maxQtd > 0 && $maxSaldo > $maxQtd) {
        $status = 'excesso';
    } else {
        $status = 'ok';
    }

    return ['status' => $status, 'min_saldo' => $minSaldo, 'max_saldo' => $maxSaldo, 'min_qtd' => $minQtd, 'max_qtd' => $maxQtd, 'seguranca_qtd' => $segurancaQtd];
}

function vincularParametros(mysqli_stmt $stmt, string $tipos, array &$parametros): void
{
    if ($tipos === '') {
        return;
    }

    $referencias = [$tipos];
    foreach ($parametros as $indice => $valor) {
        $referencias[] = &$parametros[$indice];
    }
    call_user_func_array([$stmt, 'bind_param'], $referencias);
}

function opcoesDistintas(mysqli $conn, string $coluna): array
{
    $permitidas = ['fornecedor', 'projeto'];
    if (!in_array($coluna, $permitidas, true)) {
        return [];
    }

    $sql = "SELECT DISTINCT TRIM($coluna) AS valor
            FROM bomnova
            WHERE $coluna IS NOT NULL AND TRIM($coluna) <> ''
            ORDER BY valor";
    $resultado = mysqli_query($conn, $sql);
    $opcoes = [];
    while ($linha = mysqli_fetch_assoc($resultado)) {
        $opcoes[] = $linha['valor'];
    }
    return $opcoes;
}

function urlCom(array $alteracoes = []): string
{
    $parametros = $_GET;
    foreach ($alteracoes as $chave => $valor) {
        if ($valor === null || $valor === '') {
            unset($parametros[$chave]);
        } else {
            $parametros[$chave] = $valor;
        }
    }
    return '?' . http_build_query($parametros);
}

$busca = trim($_GET['busca'] ?? '');
$fornecedor = trim($_GET['fornecedor'] ?? '');
$projeto = trim($_GET['projeto'] ?? '');
$statusFiltro = $_GET['status'] ?? 'critico';
$statusPermitidos = ['todos', 'critico', 'atencao', 'excesso', 'planejar', 'ok', 'sem_demanda', 'sem_parametro'];
if (!in_array($statusFiltro, $statusPermitidos, true)) {
    $statusFiltro = 'critico';
}

// Janela fixa de análise: sempre de hoje até hoje + 90 dias. Não é mais um filtro
// manual de semana — o dashboard sempre olha só pro curto prazo relevante.
$hojeDashboard = new DateTimeImmutable('today');
$fimJanelaDashboard = $hojeDashboard->modify('+90 days');

$porPagina = (int) ($_GET['por_pagina'] ?? 50);
if (!in_array($porPagina, [25, 50, 100], true)) {
    $porPagina = 50;
}
$pagina = max(1, (int) ($_GET['pagina'] ?? 1));

$ordenacao = $_GET['ordenar'] ?? 'saldo';
$direcao = strtolower($_GET['direcao'] ?? 'asc') === 'desc' ? 'desc' : 'asc';
$colunasOrdenacao = ['codigo', 'descricao', 'fornecedores', 'materiais', 'estoque', 'demanda', 'necessidade', 'saldo', 'status'];
if (!in_array($ordenacao, $colunasOrdenacao, true)) {
    $ordenacao = 'saldo';
}

$erroDashboard = null;
$linhas = [];
$fornecedores = [];
$projetos = [];

try {
    mysqli_query($conn, 'SET SESSION group_concat_max_len = 8192');

    $fornecedores = opcoesDistintas($conn, 'fornecedor');
    $projetos = opcoesDistintas($conn, 'projeto');

    // Planejamento = N: não sugere compra, mas o consumo continua — o componente entra se tiver
    // pelo menos UMA linha com Planejamento ≠ N, e a demanda soma todas as linhas ativas.
    $condicoesBom = ["b.codigo_componente IS NOT NULL", "TRIM(b.codigo_componente) <> ''", "(b.mrp IS NULL OR UPPER(TRIM(b.mrp)) <> 'N')", "TRIM(b.codigo_componente) IN (SELECT TRIM(bp.codigo_componente) FROM bomnova bp WHERE (bp.mrp IS NULL OR UPPER(TRIM(bp.mrp)) <> 'N') AND (bp.planejamento IS NULL OR UPPER(TRIM(bp.planejamento)) <> 'N'))"];
    $condicoesEdi = ["CAST(e.quantidade AS DECIMAL(18,4)) > 0", "(e.atendido = 0 OR e.atendido IS NULL)"];
    $parametros = [];
    $tipos = '';

    // Janela fixa: só considera demanda com data de início entre hoje e hoje+90 dias.
    $condicoesEdi[] = 'e.data_inicio BETWEEN ? AND ?';
    $parametros[] = $hojeDashboard->format('Y-m-d');
    $parametros[] = $fimJanelaDashboard->format('Y-m-d');
    $tipos .= 'ss';

    if ($fornecedor !== '') {
        $condicoesBom[] = 'TRIM(b.fornecedor) = ?';
        $parametros[] = $fornecedor;
        $tipos .= 's';
    }
    if ($projeto !== '') {
        $condicoesBom[] = 'TRIM(b.projeto) = ?';
        $parametros[] = $projeto;
        $tipos .= 's';
    }
    if ($busca !== '') {
        $condicoesBom[] = '(TRIM(b.codigo_componente) LIKE ? OR b.descricao LIKE ? OR b.fornecedor LIKE ? OR TRIM(b.material) LIKE ?)';
        $termo = '%' . $busca . '%';
        array_push($parametros, $termo, $termo, $termo, $termo);
        $tipos .= 'ssss';
    }

    $sql = "SELECT
                dados.codigo_componente,
                dados.descricao,
                dados.fornecedores,
                dados.projetos,
                dados.materiais,
                dados.unidades,
                dados.materiais_atendidos,
                dados.semanas_demanda,
                dados.demanda_total,
                COALESCE(est.estoque_atual, 0) AS estoque_atual,
                CASE WHEN est.codigo_componente IS NULL THEN 0 ELSE 1 END AS estoque_cadastrado
            FROM (
                SELECT
                    TRIM(b.codigo_componente) AS codigo_componente,
                    MAX(COALESCE(NULLIF(TRIM(b.descricao), ''), 'Sem descrição')) AS descricao,
                    GROUP_CONCAT(DISTINCT NULLIF(TRIM(b.fornecedor), '') ORDER BY TRIM(b.fornecedor) SEPARATOR ', ') AS fornecedores,
                    GROUP_CONCAT(DISTINCT NULLIF(TRIM(b.projeto), '') ORDER BY TRIM(b.projeto) SEPARATOR ', ') AS projetos,
                    GROUP_CONCAT(DISTINCT NULLIF(TRIM(b.material), '') ORDER BY TRIM(b.material) SEPARATOR ', ') AS materiais,
                    GROUP_CONCAT(DISTINCT NULLIF(TRIM(b.um), '') ORDER BY TRIM(b.um) SEPARATOR ', ') AS unidades,
                    COUNT(DISTINCT TRIM(b.material)) AS materiais_atendidos,
                    COUNT(DISTINCT CASE
                        WHEN e.semana IS NOT NULL THEN CONCAT(e.ano, '-', LPAD(e.semana, 2, '0'))
                    END) AS semanas_demanda,
                    SUM(
                        COALESCE(CAST(e.quantidade AS DECIMAL(18,4)), 0)
                        * COALESCE(CAST(NULLIF(REPLACE(TRIM(b.consumo), ',', '.'), '') AS DECIMAL(18,6)), 0)
                    ) AS demanda_total
                FROM bomnova b
                LEFT JOIN edi e
                    ON TRIM(b.material) = TRIM(e.material){$condPlantaEdi}{$condFimProjeto}
                    AND " . implode(' AND ', $condicoesEdi) . "
                WHERE " . implode(' AND ', $condicoesBom) . "
                GROUP BY TRIM(b.codigo_componente)
            ) dados
            LEFT JOIN (
                SELECT
                    TRIM(codigo_componente) AS codigo_componente,
                    SUM(COALESCE(CAST(estoque AS DECIMAL(18,4)), 0)) AS estoque_atual
                FROM estoque
                WHERE codigo_componente IS NOT NULL AND TRIM(codigo_componente) <> ''
                GROUP BY TRIM(codigo_componente)
            ) est ON est.codigo_componente = dados.codigo_componente";

    $stmt = mysqli_prepare($conn, $sql);
    vincularParametros($stmt, $tipos, $parametros);
    mysqli_stmt_execute($stmt);
    $resultado = mysqli_stmt_get_result($stmt);

    // Notas do componente (Detalhe): DEFEITO sai do estoque; PARADO não sugere compra
    $notasIdx = carregarNotasComponentes($conn);
    $fimProjetoIdx = carregarFimProjetoComponentes($conn);
    $paramImpIdx = carregarParametrosImportacaoMrp();
    while ($linha = mysqli_fetch_assoc($resultado)) {
        $infoNotaIdx = $notasIdx[(string) $linha['codigo_componente']] ?? null;
        $linha['estoque_atual'] = (float) $linha['estoque_atual'] - (float) ($infoNotaIdx['defeito'] ?? 0);
        $linha['nota'] = textoNotasComponente($infoNotaIdx);
        $linha['defeito'] = (float) ($infoNotaIdx['defeito'] ?? 0);
        $linha['parado'] = !empty($infoNotaIdx['parado']);
        $linha['demanda_total'] = (float) $linha['demanda_total'];
        $linha['saldo_final'] = $linha['estoque_atual'] - $linha['demanda_total'];
        $linha['necessidade_compra'] = max(0, -$linha['saldo_final']);
        $linha['estoque_cadastrado'] = (bool) $linha['estoque_cadastrado'];

        if ($linha['demanda_total'] <= 0.000001) {
            $linha['status'] = 'sem_demanda';
        } elseif ($linha['saldo_final'] < 0) {
            $linha['status'] = 'critico';
        } elseif ($linha['estoque_atual'] <= ($linha['demanda_total'] * 1.20)) {
            $linha['status'] = 'atencao';
        } else {
            $linha['status'] = 'ok';
        }

        // Ainda não filtra pelo status aqui — isso só acontece depois de aplicar os
        // parâmetros de compra (quando existirem), que podem mudar o status final.
        $linhas[] = $linha;
    }
    mysqli_stmt_close($stmt);

    // ---------- Substituição de código (coluna "Substitui" da BOM) ----------
    // Mostra SÓ o componente novo: o antigo sai da lista e o estoque dele entra
    // no novo (é consumido primeiro). A demanda NÃO é somada — o antigo e o novo
    // atendem o mesmo material na BOM, então somar contaria a mesma demanda duas
    // vezes; vale a maior das duas. Programação pendente do antigo também entra
    // no novo (mais abaixo, no cálculo com parâmetros).
    $subs = carregarSubstituicoes($conn);
    $indicePorCodigo = [];
    foreach ($linhas as $i => $l) {
        $indicePorCodigo[(string) $l['codigo_componente']] = $i;
    }
    $antigosPorNovo = [];
    foreach ($linhas as $i => $l) {
        $codigoAntigo = (string) $l['codigo_componente'];
        $codigoNovo = codigoSubstitutoFinal($subs, $codigoAntigo);
        if ($codigoNovo === null) {
            continue;
        }
        if (isset($indicePorCodigo[$codigoNovo])) {
            $j = $indicePorCodigo[$codigoNovo];
            $linhas[$j]['estoque_atual'] += $l['estoque_atual'];
            $linhas[$j]['estoque_cadastrado'] = $linhas[$j]['estoque_cadastrado'] || $l['estoque_cadastrado'];
            $linhas[$j]['demanda_total'] = max($linhas[$j]['demanda_total'], $l['demanda_total']);
            $antigosPorNovo[$codigoNovo][] = $codigoAntigo;
        }
        unset($linhas[$i]); // o antigo nunca aparece sozinho
    }
    $linhas = array_values($linhas);
    // Código antigo que NÃO entrou na lista acima (busca filtrada por outro código, ou o
    // antigo está com MRP/Planejamento = N na BOM): o novo consome mesmo assim o estoque
    // e a programação dele — mesma regra do Planejamento, da Evolução e do Detalhe.
    $indiceNovo = [];
    foreach ($linhas as $i => $l) {
        $indiceNovo[(string) $l['codigo_componente']] = $i;
    }
    $antigosFora = [];
    foreach ($linhas as $l) {
        $codigoNovoF = (string) $l['codigo_componente'];
        foreach (codigosAntigosDe($subs, $codigoNovoF) as $antigoF) {
            $antigoF = (string) $antigoF;
            if (!in_array($antigoF, array_map('strval', $antigosPorNovo[$codigoNovoF] ?? []), true)) {
                $antigosPorNovo[$codigoNovoF][] = $antigoF;
                $antigosFora[$antigoF] = $codigoNovoF;
            }
        }
    }
    if ($antigosFora) {
        $codigosFora = array_map('strval', array_keys($antigosFora));
        $estoqueFora = [];
        $phFora = implode(',', array_fill(0, count($codigosFora), '?'));
        $stmtFora = mysqli_prepare($conn, "SELECT TRIM(codigo_componente) AS c, SUM(COALESCE(CAST(estoque AS DECIMAL(18,4)), 0)) AS q
            FROM estoque WHERE TRIM(codigo_componente) IN ($phFora) GROUP BY TRIM(codigo_componente)");
        mysqli_stmt_bind_param($stmtFora, str_repeat('s', count($codigosFora)), ...$codigosFora);
        mysqli_stmt_execute($stmtFora);
        foreach (mysqli_fetch_all(mysqli_stmt_get_result($stmtFora), MYSQLI_ASSOC) as $lf) {
            $estoqueFora[(string) $lf['c']] = (float) $lf['q'];
        }
        mysqli_stmt_close($stmtFora);
        foreach ($codigosFora as $antigoF) {
            $j = $indiceNovo[$antigosFora[$antigoF]];
            $linhas[$j]['estoque_atual'] += ($estoqueFora[$antigoF] ?? 0.0) - (float) ($notasIdx[$antigoF]['defeito'] ?? 0);
            if (isset($estoqueFora[$antigoF])) { $linhas[$j]['estoque_cadastrado'] = true; }
        }
    }
    foreach ($linhas as &$linhaSub) {
        $linhaSub['antigos'] = $antigosPorNovo[(string) $linhaSub['codigo_componente']] ?? [];
        if (!$linhaSub['antigos']) {
            continue;
        }
        // Recalcula o status simples com o estoque já somado
        $linhaSub['saldo_final'] = $linhaSub['estoque_atual'] - $linhaSub['demanda_total'];
        $linhaSub['necessidade_compra'] = max(0, -$linhaSub['saldo_final']);
        if ($linhaSub['demanda_total'] <= 0.000001) {
            $linhaSub['status'] = 'sem_demanda';
        } elseif ($linhaSub['saldo_final'] < 0) {
            $linhaSub['status'] = 'critico';
        } elseif ($linhaSub['estoque_atual'] <= ($linhaSub['demanda_total'] * 1.20)) {
            $linhaSub['status'] = 'atencao';
        } else {
            $linhaSub['status'] = 'ok';
        }
    }
    unset($linhaSub);

    // Verifica quais componentes têm os parâmetros de compra completos (MOQ, Frozen Zone,
    // Transit Time, Min/Max). Para esses, o status final vem da simulação precisa (dentro
    // da janela de 90 dias), não mais do cálculo agregado simples feito acima.
    $codigosCriticos = array_values(array_unique(array_map(
        fn($l) => $l['codigo_componente'],
        $linhas
    )));

    if (!empty($codigosCriticos)) {
        $placeholders = implode(',', array_fill(0, count($codigosCriticos), '?'));
        $tiposCodigos = str_repeat('s', count($codigosCriticos));

        $parametrosCompra = [];
        $stmtParam = mysqli_prepare($conn, "
            SELECT codigo_componente, moq, frozen_zone_dias, transit_time_dias, estoque_min_dias, estoque_max_dias, setup
            FROM parametros_compra
            WHERE TRIM(codigo_componente) IN ($placeholders)
              AND moq IS NOT NULL AND frozen_zone_dias IS NOT NULL AND transit_time_dias IS NOT NULL
              AND estoque_min_dias IS NOT NULL AND estoque_max_dias IS NOT NULL
        ");
        mysqli_stmt_bind_param($stmtParam, $tiposCodigos, ...$codigosCriticos);
        mysqli_stmt_execute($stmtParam);
        $resParam = mysqli_stmt_get_result($stmtParam);
        while ($p = mysqli_fetch_assoc($resParam)) {
            $parametrosCompra[trim($p['codigo_componente'])] = $p;
        }
        mysqli_stmt_close($stmtParam);

        if (!empty($parametrosCompra)) {
            $codigosComParametros = array_map('strval', array_keys($parametrosCompra));
            // Inclui os códigos antigos (substituídos) pra trazer a programação e a demanda deles
            foreach ($codigosComParametros as $codigoP) {
                foreach ($antigosPorNovo[$codigoP] ?? [] as $antigoP) {
                    $codigosComParametros[] = $antigoP;
                }
            }
            $codigosComParametros = array_values(array_unique($codigosComParametros));
            $placeholdersP = implode(',', array_fill(0, count($codigosComParametros), '?'));
            $tiposCodigosP = str_repeat('s', count($codigosComParametros));

            $programacaoPorComponenteMrp = [];
            // Recebido e ainda não Atendido: vale a quantidade/data RECEBIDAS
            $stmtProgMrp = mysqli_prepare($conn, "
                SELECT TRIM(codigo_componente) AS codigo_componente, COALESCE(data_recebida, data) AS data, SUM(CASE WHEN COALESCE(quantidade_recebida, 0) > 0 THEN quantidade_recebida ELSE quantidade END) AS quantidade
                FROM programacao
                WHERE TRIM(codigo_componente) IN ($placeholdersP)
                  AND (atendido = 0 OR atendido IS NULL)
                GROUP BY TRIM(codigo_componente), COALESCE(data_recebida, data)
            ");
            mysqli_stmt_bind_param($stmtProgMrp, $tiposCodigosP, ...$codigosComParametros);
            mysqli_stmt_execute($stmtProgMrp);
            $resProgMrp = mysqli_stmt_get_result($stmtProgMrp);
            while ($linhaProg = mysqli_fetch_assoc($resProgMrp)) {
                $programacaoPorComponenteMrp[$linhaProg['codigo_componente']][$linhaProg['data']] = (float) $linhaProg['quantidade'];
            }
            mysqli_stmt_close($stmtProgMrp);

            $demandaPorComponenteMrp = [];
            // Demanda por planta (só pra saber qual planta pesa mais — janelas de entrega)
            $demandaPlantaMrp = [];
            $exprPlantaDemIdx = $condPlantaEdi !== ''
                ? "COALESCE(NULLIF(TRIM(b.planta), ''), NULLIF(TRIM(e.planta), ''), '')"
                : (tabelaTemColunaMrp($conn, 'bomnova', 'planta') ? "COALESCE(NULLIF(TRIM(b.planta), ''), '')" : "''");
            $stmtDemandaMrp = mysqli_prepare($conn, "
                SELECT TRIM(b.codigo_componente) AS codigo_componente, e.data_inicio AS data, $exprPlantaDemIdx AS planta,
                       SUM(
                           COALESCE(CAST(e.quantidade AS DECIMAL(18,4)), 0)
                           * COALESCE(CAST(NULLIF(REPLACE(TRIM(b.consumo), ',', '.'), '') AS DECIMAL(18,6)), 0)
                       ) AS quantidade
                FROM bomnova b
                JOIN edi e ON TRIM(b.material) = TRIM(e.material){$condPlantaEdi}{$condFimProjeto}
                WHERE TRIM(b.codigo_componente) IN ($placeholdersP) AND (b.mrp IS NULL OR UPPER(TRIM(b.mrp)) <> 'N')
                  AND (e.atendido = 0 OR e.atendido IS NULL)
                GROUP BY TRIM(b.codigo_componente), e.data_inicio, $exprPlantaDemIdx
            ");
            mysqli_stmt_bind_param($stmtDemandaMrp, $tiposCodigosP, ...$codigosComParametros);
            mysqli_stmt_execute($stmtDemandaMrp);
            $resDemandaMrp = mysqli_stmt_get_result($stmtDemandaMrp);
            while ($linhaDem = mysqli_fetch_assoc($resDemandaMrp)) {
                $cDem = $linhaDem['codigo_componente'];
                $demandaPorComponenteMrp[$cDem][$linhaDem['data']] = ($demandaPorComponenteMrp[$cDem][$linhaDem['data']] ?? 0.0) + (float) $linhaDem['quantidade'];
                $plDem = normalizarPlantaMrp((string) $linhaDem['planta']);
                if ($plDem !== '') {
                    $demandaPlantaMrp[$cDem][$plDem] = ($demandaPlantaMrp[$cDem][$plDem] ?? 0.0) + (float) $linhaDem['quantidade'];
                }
            }
            foreach ($demandaPorComponenteMrp as $cDem => $datasDem) {
                ksort($demandaPorComponenteMrp[$cDem]);
            }
            mysqli_stmt_close($stmtDemandaMrp);

            // Junta o antigo no novo: programação SOMADA; demanda = a maior das duas
            // em cada data (o mesmo material não é contado duas vezes).
            foreach ($antigosPorNovo as $codigoNovoM => $antigosM) {
                foreach ($antigosM as $antigoM) {
                    foreach ($programacaoPorComponenteMrp[$antigoM] ?? [] as $dataM => $qtdM) {
                        $programacaoPorComponenteMrp[$codigoNovoM][$dataM] = ($programacaoPorComponenteMrp[$codigoNovoM][$dataM] ?? 0.0) + $qtdM;
                    }
                    foreach ($demandaPorComponenteMrp[$antigoM] ?? [] as $dataM => $qtdM) {
                        $demandaPorComponenteMrp[$codigoNovoM][$dataM] = max($demandaPorComponenteMrp[$codigoNovoM][$dataM] ?? 0.0, $qtdM);
                    }
                }
            }

            $hojeMrp = new DateTimeImmutable('today');
            $horizonteMrp = $hojeMrp->modify('+12 months'); // horizonte rolante (sempre 12 meses à frente de hoje)
            // Janelas de entrega do fornecedor (planta com mais demanda) — ver mrp_calculo.php
            $mapaJanelasMrp = carregarJanelasEntrega($conn, $horizonteMrp);

            foreach ($linhas as &$linhaRef) {
                $codigo = $linhaRef['codigo_componente'];
                if (!isset($parametrosCompra[$codigo])) {
                    // Sem os 5 parâmetros completos (MOQ, Frozen Zone, Transit Time, Min,
                    // Max), não dá pra rodar o cálculo preciso — sinaliza isso explicitamente
                    // em vez de mostrar um status impreciso. Só sinaliza quando existe demanda
                    // real; sem demanda nenhuma, "sem_demanda" já faz mais sentido.
                    if ($linhaRef['status'] !== 'sem_demanda') {
                        $linhaRef['status'] = 'sem_parametro';
                    }
                    continue;
                }
                $p = $parametrosCompra[$codigo];
                $plantasDem = $demandaPlantaMrp[$codigo] ?? [];
                arsort($plantasDem);
                $janelasComp = janelasDoComponente($mapaJanelasMrp, $linhaRef['fornecedores'] ?? '', (string) (array_key_first($plantasDem) ?? ''));
                $progComp = $programacaoPorComponenteMrp[$codigo] ?? [];
                $demComp = $demandaPorComponenteMrp[$codigo] ?? [];
                $setupComp = $p['setup'] !== null ? (float) $p['setup'] : 0.0;
                // Lote (unit pack da Importação = múltiplo, MOQ = mínimo) e fim de projeto
                $loteIdx = loteCompraMrp((float) $p['moq'], $paramImpIdx[$codigo] ?? null);
                $fimIdx = $fimProjetoIdx[$codigo] ?? null;
                $encerradoIdx = $fimIdx !== null && $fimIdx <= $hojeMrp->format('Y-m-d');
                $horizonteIdx = $encerradoIdx ? $horizonteMrp : horizonteComFimProjeto($horizonteMrp, $fimIdx);
                $horizonte90Idx = $encerradoIdx ? $hojeMrp->modify('+90 days') : horizonteComFimProjeto($hojeMrp->modify('+90 days'), $fimIdx);

                // Estoque de segurança calculado automaticamente (sem dias cadastrados
                // manualmente) — ver calcularEstoqueSegurancaQtd().
                $segurancaQtd = calcularEstoqueSegurancaQtd(
                    $demComp,
                    $hojeMrp,
                    (int) $p['frozen_zone_dias'],
                    (int) $p['transit_time_dias'],
                    $p['setup'] !== null ? (float) $p['setup'] : 0.0
                );

                // (1) Status do Dashboard: usa a MESMA lógica de "data sugerida de compra"
                // do Planejamento (considera MOQ, Frozen Zone, Transit Time e Min/Max via
                // segurancaQtd), só que com o horizonte de busca limitado aos 90 dias do
                // Dashboard (em vez dos 12 meses do Planejamento). Excesso continua vindo
                // da simulação de saldo simples (calcularStatusJanela).
                $janela = calcularStatusJanela(
                    $linhaRef['estoque_atual'],
                    $progComp,
                    $demComp,
                    $hojeMrp,
                    90,
                    (int) $p['estoque_min_dias'],
                    (int) $p['estoque_max_dias'],
                    $segurancaQtd
                );

                // Mesma função do Planejamento de Compras (mrp_calculo.php), com o
                // horizonte limitado aos 90 dias do Dashboard — pega só a PRIMEIRA parcela
                // sugerida, que é o que interessa pra classificar o status de curto prazo.
                $resultadoMrp90 = calcularParcelasCompraPlanejamento(
                    $linhaRef['estoque_atual'],
                    $progComp,
                    $demComp,
                    $hojeMrp,
                    $horizonte90Idx,
                    (float) $loteIdx['multiplo'],
                    (int) $p['frozen_zone_dias'],
                    (int) $p['transit_time_dias'],
                    (int) $p['estoque_min_dias'],
                    (int) $p['estoque_max_dias'],
                    $setupComp,
                    $segurancaQtd,
                    $janelasComp,
                    (float) $loteIdx['minimo']
                );
                $primeiraParcela90 = $resultadoMrp90['parcelas'][0] ?? null;
                $statusMrp90 = $primeiraParcela90 !== null
                    ? ['status' => $primeiraParcela90['status'], 'data' => $primeiraParcela90['data'], 'quantidade' => $primeiraParcela90['quantidade']]
                    : ['status' => 'ok', 'data' => null, 'quantidade' => 0.0];

                // Atenção passa a ser um alerta concreto, com dois motivos possíveis:
                // (a) já existe entrega programada chegando nos próximos 15 dias — vale
                //     acompanhar/cobrar o fornecedor pra garantir que chegue no prazo;
                // (b) o estoque está chegando perto do Mínimo cadastrado (dentro da janela
                //     de 90 dias) e ainda não existe nenhuma compra programada cobrindo isso.
                $limite15Dias = $hojeMrp->modify('+15 days')->format('Y-m-d');
                $hojeChaveDash = $hojeMrp->format('Y-m-d');
                $chegadaEm15Dias = false;
                foreach ($progComp as $dataProg => $qtdProg) {
                    if ($qtdProg > 0 && $dataProg >= $hojeChaveDash && $dataProg <= $limite15Dias) {
                        $chegadaEm15Dias = true;
                        break;
                    }
                }
                $pertoDoMinimoSemCompra = $janela['status'] === 'atencao';

                if ($janela['status'] === 'excesso') {
                    $linhaRef['status'] = 'excesso';
                } elseif ($statusMrp90['status'] === 'urgente') {
                    $linhaRef['status'] = 'critico';
                } elseif ($chegadaEm15Dias || $pertoDoMinimoSemCompra) {
                    $linhaRef['status'] = 'atencao';
                    if ($chegadaEm15Dias && $pertoDoMinimoSemCompra) {
                        $linhaRef['atencao_motivo'] = 'ambos';
                    } elseif ($chegadaEm15Dias) {
                        $linhaRef['atencao_motivo'] = 'chegada';
                    } else {
                        $linhaRef['atencao_motivo'] = 'minimo';
                    }
                } else {
                    $linhaRef['status'] = 'ok';
                }

                // DESEMPENHO: componente que não vai aparecer no filtro escolhido não precisa da
                // simulação de 12 meses (ela só alimenta a coluna Comprar e o "Planejar").
                // Só "ok" pode virar "planejar" depois daqui — por isso Todos/Planejar/OK calculam tudo.
                if (!in_array($statusFiltro, ['todos', 'planejar', 'ok'], true) && $linhaRef['status'] !== $statusFiltro) {
                    continue;
                }

                // (2) Data/quantidade sugerida (horizonte largo), só pra mostrar quando
                // fizer sentido (crítico ou atenção) — não muda o status, só informa. Usa a
                // mesma função do Planejamento de Compras, pegando a primeira parcela.
                $resultadoMrpLargo = calcularParcelasCompraPlanejamento(
                    $linhaRef['estoque_atual'],
                    $progComp,
                    $demComp,
                    $hojeMrp,
                    $horizonteIdx,
                    (float) $loteIdx['multiplo'],
                    (int) $p['frozen_zone_dias'],
                    (int) $p['transit_time_dias'],
                    (int) $p['estoque_min_dias'],
                    (int) $p['estoque_max_dias'],
                    $setupComp,
                    $segurancaQtd,
                    $janelasComp,
                    (float) $loteIdx['minimo']
                );
                $primeiraParcelaLarga = $resultadoMrpLargo['parcelas'][0] ?? null;
                $resultadoMrp = $primeiraParcelaLarga !== null
                    ? ['status' => $primeiraParcelaLarga['status'], 'data' => $primeiraParcelaLarga['data'], 'quantidade' => $primeiraParcelaLarga['quantidade']]
                    : ['status' => 'ok', 'data' => null, 'quantidade' => 0.0];
                // Parado (nota) ou projeto encerrado: não sugere compra (o status continua avisando o risco)
                if (!empty($linhaRef['parado']) || $encerradoIdx) {
                    $resultadoMrp = ['status' => 'ok', 'data' => null, 'quantidade' => 0.0];
                    $linhaRef['fim_projeto'] = $fimIdx;
                }
                $linhaRef['mrp_status'] = $resultadoMrp['status'];
                $linhaRef['mrp_data_sugerida'] = $resultadoMrp['data'];
                $linhaRef['mrp_quantidade_sugerida'] = $resultadoMrp['quantidade'];

                // A coluna "Comprar" passa a usar a quantidade do cálculo preciso (que
                // considera todo o horizonte, MOQ, programação etc.) em vez do cálculo
                // simples do período de 90 dias, que ficava zerado sempre que a necessidade
                // real estava fora dessa janela (ex.: itens em "Planejar"). Sempre atribui
                // (inclusive 0), pois se já existe programação cobrindo a necessidade, o
                // cálculo preciso é quem sabe disso — deixar o valor simples (sem considerar
                // programação) só quando o preciso for > 0 fazia a coluna ficar inflada.
                $linhaRef['necessidade_compra'] = $resultadoMrp['quantidade'];

                // A coluna "Saldo" também passa a considerar a programação pendente dentro da
                // janela de 90 dias do Dashboard, em vez de mostrar sempre estoque - demanda
                // (que ignorava pedidos de compra já colocados e ainda não recebidos).
                $limite90Dias = $hojeMrp->modify('+90 days')->format('Y-m-d');
                $programacaoDentroJanela = 0.0;
                foreach ($progComp as $dataProg => $qtdProg) {
                    if ($dataProg >= $hojeChaveDash && $dataProg <= $limite90Dias) {
                        $programacaoDentroJanela += (float) $qtdProg;
                    }
                }
                $linhaRef['saldo_final'] = $linhaRef['estoque_atual'] + $programacaoDentroJanela - $linhaRef['demanda_total'];

                // Se dentro dos 90 dias está tudo ok, mas existe uma necessidade real mais à
                // frente (fora da janela imediata), vira "Planejar" em vez de sumir como "ok".
                // Uma necessidade real e imediata (crítico/atenção/excesso) sempre tem prioridade.
                if ($linhaRef['status'] === 'ok' && $resultadoMrp['status'] === 'programada') {
                    $linhaRef['status'] = 'planejar';
                }
            }
            unset($linhaRef);
        }
    }

    // Filtro final: aplica o status escolhido (agora já é o status definitivo — para quem
    // tem parâmetros, veio da janela de 90 dias; para quem não tem, do cálculo agregado).
    $linhas = array_values(array_filter($linhas, function (array $l) use ($statusFiltro): bool {
        return $statusFiltro === 'todos' || $l['status'] === $statusFiltro;
    }));
} catch (Throwable $erro) {
    error_log('Erro no dashboard MRP: ' . $erro->getMessage());
    $erroDashboard = 'Não foi possível carregar os dados do MRP. Verifique a conexão e a estrutura das tabelas.';
}

$mapaOrdenacao = [
    'codigo' => 'codigo_componente',
    'descricao' => 'descricao',
    'fornecedores' => 'fornecedores',
    'materiais' => 'materiais_atendidos',
    'estoque' => 'estoque_atual',
    'demanda' => 'demanda_total',
    'necessidade' => 'necessidade_compra',
    'saldo' => 'saldo_final',
    'status' => 'status',
];
$campoOrdenacao = $mapaOrdenacao[$ordenacao];
usort($linhas, function (array $a, array $b) use ($campoOrdenacao, $direcao): int {
    $valorA = $a[$campoOrdenacao] ?? '';
    $valorB = $b[$campoOrdenacao] ?? '';
    $comparacao = is_numeric($valorA) && is_numeric($valorB)
        ? ((float) $valorA <=> (float) $valorB)
        : strnatcasecmp((string) $valorA, (string) $valorB);
    return $direcao === 'desc' ? -$comparacao : $comparacao;
});

$stats = [
    'total' => count($linhas),
    'critico' => 0,
    'atencao' => 0,
    'excesso' => 0,
    'planejar' => 0,
    'ok' => 0,
    'sem_demanda' => 0,
    'sem_parametro' => 0,
    'sem_estoque' => 0,
];
foreach ($linhas as $linha) {
    $stats[$linha['status']]++;
    if (!$linha['estoque_cadastrado']) {
        $stats['sem_estoque']++;
    }
}

if (($_GET['exportar'] ?? '') === 'csv' && $erroDashboard === null) {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="mrp-componentes-' . date('Y-m-d-His') . '.csv"');
    echo "\xEF\xBB\xBF";
    $saida = fopen('php://output', 'w');
    fputcsv($saida, ['Código do componente', 'Descrição', 'Fornecedor', 'Projetos', 'Itens atendidos', 'Quantidade de itens', 'U.M.', 'Estoque', 'Demanda', 'Necessidade de compra', 'Saldo projetado', 'Semanas', 'Status'], ';', '"', '');
    foreach ($linhas as $linha) {
        fputcsv($saida, [
            $linha['codigo_componente'],
            $linha['descricao'],
            $linha['fornecedores'],
            $linha['projetos'],
            $linha['materiais'],
            $linha['materiais_atendidos'],
            $linha['unidades'],
            numeroBr($linha['estoque_atual'], 4),
            numeroBr($linha['demanda_total'], 4),
            numeroBr($linha['necessidade_compra'], 4),
            numeroBr($linha['saldo_final'], 4),
            $linha['semanas_demanda'],
            $linha['status'],
        ], ';', '"', '');
    }
    fclose($saida);
    exit;
}

$totalPaginas = max(1, (int) ceil(max(1, count($linhas)) / $porPagina));
$pagina = min($pagina, $totalPaginas);
$linhasPagina = array_slice($linhas, ($pagina - 1) * $porPagina, $porPagina);

$rotulosStatus = [
    'critico' => 'Compra urgente',
    'atencao' => 'Atenção',
    'excesso' => 'Excesso',
    'planejar' => 'Planejar',
    'ok' => 'Estoque OK',
    'sem_demanda' => 'Sem demanda',
    'sem_parametro' => 'Sem parâmetro',
];

function cabecalhoOrdenavel(string $rotulo, string $coluna, string $ordenacaoAtual, string $direcaoAtual): string
{
    $novaDirecao = $ordenacaoAtual === $coluna && $direcaoAtual === 'asc' ? 'desc' : 'asc';
    $indicador = $ordenacaoAtual === $coluna ? ($direcaoAtual === 'asc' ? ' ↑' : ' ↓') : '';
    return '<a href="' . h(urlCom(['ordenar' => $coluna, 'direcao' => $novaDirecao, 'pagina' => 1])) . '">' . h($rotulo . $indicador) . '</a>';
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Dashboard MRP | Controle de Estoque</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="assets/dashboard.css" rel="stylesheet">
    <style>
        /* Tela larga, igual ao Estoque (98% da largura da janela) */
        .dashboard-container { max-width: 98vw !important; }

        /* Espaçamento da tabela: largura de cada coluna definida em % (colgroup
           abaixo), assim o espaço fica distribuído — nenhuma coluna gigante nem
           apertada. Textos longos quebram (Descrição/Projetos/Fornecedor) ou
           viram "..." (Itens atendidos). */
        .mrp-table { min-width: 1300px !important; table-layout: fixed; width: 100%; }
        .mrp-table th, .mrp-table td { padding: 10px 12px !important; vertical-align: middle; }
        .mrp-table thead th { white-space: normal; }
        .mrp-table td { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .mrp-table td.col-descricao, .mrp-table td.col-fornecedor, .mrp-table td.col-status { white-space: normal; }
        .mrp-table td.col-descricao .description-cell { display: block; min-width: 0; max-width: none; }
        /* Projetos: até 2 linhas; o que passar vira "..." (lista completa no mouse). */
        .mrp-table .projetos-cell {
            display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical;
            overflow: hidden; white-space: normal; line-height: 1.3; margin-top: 2px;
        }
        .mrp-table td.col-itens .materials-cell { display: block; overflow: hidden; text-overflow: ellipsis; }
        .mrp-table td.col-status .status-badge { white-space: normal; line-height: 1.25; }
        .mrp-table td.col-evolucao { overflow: visible; }
    </style>
</head>
<body>
    <header class="topbar">
        <div class="container-fluid dashboard-container d-flex flex-wrap align-items-center justify-content-between gap-3">
            <div>
                <span class="eyebrow">Supply Chain • Planejamento de materiais</span>
                <h1>Dashboard MRP</h1>
                <p class="mb-0">SAP - Site Avançado em Planilhas</p>
            </div>
            <nav class="d-flex flex-wrap gap-2" aria-label="Ações do sistema">
                <?php if (ehAdministrador()): ?>
                <a class="btn btn-outline-light btn-sm" href="usuarios.php">👤 Usuários</a>
                <?php endif; ?>
                <a class="btn btn-outline-light btn-sm" href="trocar_senha.php">🔑 Alterar senha</a>
                <a class="btn btn-outline-light btn-sm" href="logout.php">🚪 Sair</a>
                <a class="btn btn-light btn-sm" href="estoque.php">Estoque</a>
                <a class="btn btn-light btn-sm" href="edi.php">EDI</a>
                <a class="btn btn-light btn-sm" href="bomnova.php">BOM</a>
                <a class="btn btn-light btn-sm" href="programacao.php">Programação</a>
                <a class="btn btn-light btn-sm" href="parametros_compra.php">Parâmetros</a>
                <a class="btn btn-outline-light btn-sm" href="evolucao_geral.php">Evolução geral</a>
                <a class="btn btn-outline-light btn-sm" href="planejamento_compras.php">Planejamento de compras</a>
                <a class="btn btn-outline-light btn-sm" href="pedido_compra.php">📄 Pedido de Compra</a>
                <a class="btn btn-outline-light btn-sm" href="excesso.php">📦 Controle</a>
                <a class="btn btn-outline-light btn-sm" href="https://controle-estoque-php.onrender.com/importacao/follow.php" target="_blank">🚢 Importação</a>
                <?php
                // 🔔 Avisos de entrega do Portal do Fornecedor aguardando aprovação
                $nAvisosPortal = 0;
                try {
                    $rAvisosPortal = mysqli_query($conn, "SELECT COUNT(*) AS n FROM portal_aviso WHERE status = 'pendente'");
                    $nAvisosPortal = (int) (mysqli_fetch_assoc($rAvisosPortal)['n'] ?? 0);
                } catch (Throwable $e) {
                    $nAvisosPortal = 0;
                }
                ?>
                <a class="btn btn-sm <?php echo $nAvisosPortal > 0 ? 'btn-warning fw-bold' : 'btn-outline-light'; ?>" href="portal_avisos.php" title="Avisos de entrega do Portal do Fornecedor">🔔 Portal<?php echo $nAvisosPortal > 0 ? ' (' . $nAvisosPortal . ')' : ''; ?></a>
            </nav>
        </div>
    </header>

    <main class="container-fluid dashboard-container py-4">
        <?php if ($erroDashboard !== null): ?>
            <div class="alert alert-danger" role="alert"><?php echo h($erroDashboard); ?></div>
        <?php endif; ?>

        <section class="filter-panel" aria-labelledby="titulo-filtros">
            <div class="section-heading">
                <div>
                    <span class="eyebrow text-primary">Curto prazo</span>
                    <h2 id="titulo-filtros">Filtros da análise</h2>
                    <p class="mb-0 text-muted small">Sempre mostra a demanda de hoje (<?php echo h($hojeDashboard->format('d/m/Y')); ?>) até <?php echo h($fimJanelaDashboard->format('d/m/Y')); ?> (90 dias). Para períodos mais distantes, veja o <a href="planejamento_compras.php">Planejamento de Compras</a>.</p>
                </div>
                <a class="btn btn-outline-secondary btn-sm" href="index.php">Limpar filtros</a>
            </div>
            <form method="GET" class="row g-3 align-items-end">
                <div class="col-12 col-lg-4">
                    <label class="form-label" for="busca">Componente, material ou descrição</label>
                    <input class="form-control" id="busca" name="busca" value="<?php echo h($busca); ?>" placeholder="Ex.: ABC123 ou tubo">
                </div>
                <div class="col-6 col-md-3 col-lg-3">
                    <label class="form-label" for="fornecedor">Fornecedor</label>
                    <select class="form-select" id="fornecedor" name="fornecedor">
                        <option value="">Todos</option>
                        <?php foreach ($fornecedores as $opcao): ?>
                            <option value="<?php echo h($opcao); ?>" <?php echo $fornecedor === $opcao ? 'selected' : ''; ?>><?php echo h($opcao); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-6 col-md-3 col-lg-3">
                    <label class="form-label" for="projeto">Projeto</label>
                    <select class="form-select" id="projeto" name="projeto">
                        <option value="">Todos</option>
                        <?php foreach ($projetos as $opcao): ?>
                            <option value="<?php echo h($opcao); ?>" <?php echo $projeto === $opcao ? 'selected' : ''; ?>><?php echo h($opcao); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-6 col-md-3 col-lg-1">
                    <label class="form-label" for="status">Status</label>
                    <select class="form-select" id="status" name="status">
                        <option value="todos" <?php echo $statusFiltro === 'todos' ? 'selected' : ''; ?>>Todos</option>
                        <option value="critico" <?php echo $statusFiltro === 'critico' ? 'selected' : ''; ?>>Urgente</option>
                        <option value="atencao" <?php echo $statusFiltro === 'atencao' ? 'selected' : ''; ?>>Atenção</option>
                        <option value="excesso" <?php echo $statusFiltro === 'excesso' ? 'selected' : ''; ?>>Excesso</option>
                        <option value="planejar" <?php echo $statusFiltro === 'planejar' ? 'selected' : ''; ?>>Planejar</option>
                        <option value="ok" <?php echo $statusFiltro === 'ok' ? 'selected' : ''; ?>>OK</option>
                        <option value="sem_demanda" <?php echo $statusFiltro === 'sem_demanda' ? 'selected' : ''; ?>>Sem demanda</option>
                        <option value="sem_parametro" <?php echo $statusFiltro === 'sem_parametro' ? 'selected' : ''; ?>>Sem parâmetro</option>
                    </select>
                </div>
                <div class="col-6 col-md-3 col-lg-1 d-grid">
                    <button class="btn btn-primary" type="submit">Aplicar</button>
                </div>
            </form>
        </section>

        <section class="metrics-grid" aria-label="Indicadores do MRP">
            <article class="metric-card metric-neutral">
                <span class="metric-label">Componentes analisados</span>
                <strong><?php echo numeroBr($stats['total'], 0); ?></strong>
                <small>No período filtrado</small>
            </article>
            <article class="metric-card metric-danger">
                <span class="metric-label">Compra urgente</span>
                <strong><?php echo numeroBr($stats['critico'], 0); ?></strong>
                <small>Saldo projetado negativo</small>
            </article>
            <article class="metric-card metric-warning">
                <span class="metric-label">Em atenção</span>
                <strong><?php echo numeroBr($stats['atencao'], 0); ?></strong>
                <small>Abaixo do estoque mínimo</small>
            </article>
            <article class="metric-card metric-excesso">
                <span class="metric-label">Excesso</span>
                <strong><?php echo numeroBr($stats['excesso'], 0); ?></strong>
                <small>Acima do estoque máximo</small>
            </article>
            <article class="metric-card metric-info">
                <span class="metric-label">Sem estoque cadastrado</span>
                <strong><?php echo numeroBr($stats['sem_estoque'], 0); ?></strong>
                <small>Exige conferência da base</small>
            </article>
            <article class="metric-card metric-info">
                <span class="metric-label">Sem parâmetro</span>
                <strong><?php echo numeroBr($stats['sem_parametro'], 0); ?></strong>
                <small>Faltam MOQ, Frozen Zone, Transit Time, Min ou Max</small>
            </article>
        </section>

        <section class="table-card" aria-labelledby="titulo-componentes">
            <div class="table-toolbar">
                <div>
                    <span class="eyebrow text-primary">Plano de abastecimento</span>
                    <h2 id="titulo-componentes">Necessidade por componente</h2>
                    <p><?php echo numeroBr(count($linhas), 0); ?> componente(s) encontrado(s) • <?php echo numeroBr($stats['critico'], 0); ?> com necessidade de compra</p>
                </div>
                <div class="d-flex flex-wrap gap-2">
                    <a class="btn btn-outline-primary btn-sm" href="<?php echo h(urlCom(['exportar' => 'csv', 'pagina' => null])); ?>">Exportar CSV</a>
                    <form method="GET" class="d-flex align-items-center gap-2">
                        <?php foreach ($_GET as $chave => $valor): ?>
                            <?php if (!in_array($chave, ['por_pagina', 'pagina', 'exportar'], true)): ?>
                                <input type="hidden" name="<?php echo h($chave); ?>" value="<?php echo h($valor); ?>">
                            <?php endif; ?>
                        <?php endforeach; ?>
                        <label class="small text-muted text-nowrap" for="por_pagina">Linhas</label>
                        <select class="form-select form-select-sm" id="por_pagina" name="por_pagina" onchange="this.form.submit()">
                            <?php foreach ([25, 50, 100] as $quantidade): ?>
                                <option value="<?php echo $quantidade; ?>" <?php echo $porPagina === $quantidade ? 'selected' : ''; ?>><?php echo $quantidade; ?></option>
                            <?php endforeach; ?>
                        </select>
                    </form>
                </div>
            </div>

            <div class="status-legend" aria-label="Legenda de status">
                <span><i class="dot dot-danger"></i> Urgente: saldo ficaria negativo dentro de 90 dias</span>
                <span><i class="dot dot-warning"></i> Atenção: chegada programada nos próximos 15 dias, ou perto do Mínimo sem compra programada</span>
                <span><i class="dot dot-excesso"></i> Excesso: acima do estoque máximo configurado</span>
                <span><i class="dot dot-planejar"></i> Planejar: necessidade futura fora dos 90 dias</span>
                <span><i class="dot dot-success"></i> OK: dentro da faixa esperada</span>
                <span><i class="dot dot-muted"></i> Sem demanda no período</span>
                <span><i class="dot dot-parametro"></i> Sem parâmetro: faltam MOQ, Frozen Zone, Transit Time, Min ou Max cadastrados</span>
            </div>

            <div class="table-responsive">
                <table class="table mrp-table align-middle mb-0">
                    <colgroup>
                        <col style="width:8%"><!-- Código -->
                        <col style="width:20%"><!-- Descrição -->
                        <col style="width:9%"><!-- Fornecedor -->
                        <col style="width:12%"><!-- Itens atendidos -->
                        <col style="width:5%"><!-- Qtd. itens -->
                        <col style="width:4%"><!-- U.M. -->
                        <col style="width:6.5%"><!-- Estoque -->
                        <col style="width:6.5%"><!-- Demanda -->
                        <col style="width:6.5%"><!-- Comprar -->
                        <col style="width:6.5%"><!-- Saldo -->
                        <col style="width:9%"><!-- Status -->
                        <col style="width:7%"><!-- Evolução -->
                    </colgroup>
                    <thead>
                        <tr>
                            <th><?php echo cabecalhoOrdenavel('Código do componente', 'codigo', $ordenacao, $direcao); ?></th>
                            <th><?php echo cabecalhoOrdenavel('Descrição', 'descricao', $ordenacao, $direcao); ?></th>
                            <th><?php echo cabecalhoOrdenavel('Fornecedor', 'fornecedores', $ordenacao, $direcao); ?></th>
                            <th>Itens atendidos</th>
                            <th class="text-start"><?php echo cabecalhoOrdenavel('Qtd. itens', 'materiais', $ordenacao, $direcao); ?></th>
                            <th>U.M.</th>
                            <th class="text-end"><?php echo cabecalhoOrdenavel('Estoque', 'estoque', $ordenacao, $direcao); ?></th>
                            <th class="text-end"><?php echo cabecalhoOrdenavel('Demanda', 'demanda', $ordenacao, $direcao); ?></th>
                            <th class="text-end"><?php echo cabecalhoOrdenavel('Comprar', 'necessidade', $ordenacao, $direcao); ?></th>
                            <th class="text-end"><?php echo cabecalhoOrdenavel('Saldo', 'saldo', $ordenacao, $direcao); ?></th>
                            <th class="text-center"><?php echo cabecalhoOrdenavel('Status', 'status', $ordenacao, $direcao); ?></th>
                            <th>Evolução</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($linhasPagina)): ?>
                            <tr>
                                <td colspan="12" class="empty-state">Nenhum componente encontrado para os filtros selecionados.</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($linhasPagina as $linha): ?>
                                <tr class="row-<?php echo h($linha['status']); ?>">
                                    <td>
                                        <strong class="component-code"><?php echo h($linha['codigo_componente']); ?></strong>
                                        <?php if (!empty($linha['antigos'])): ?><span class="badge bg-warning-subtle text-dark border ms-1" title="Substitui <?php echo h(implode(', ', $linha['antigos'])); ?>: o estoque e as entradas do código antigo já estão somados aqui">↺ <?php echo h(implode(', ', $linha['antigos'])); ?></span><?php endif; ?>
                                        <?php if (($linha['nota'] ?? '') !== ''): ?><span class="badge bg-light text-dark border ms-1" title="<?php echo h($linha['nota']); ?>"><?php echo !empty($linha['parado']) ? '⏸ parado' : ($linha['defeito'] > 0 ? '📝 defeito −' . numeroBr($linha['defeito'], 0) : '📝 nota'); ?></span><?php endif; ?>
                                        <?php if (!empty($linha['fim_projeto'])): ?><span class="badge bg-light text-dark border ms-1" title="Projeto encerrado em <?php echo h(date('d/m/Y', strtotime($linha['fim_projeto']))); ?>: sem compra">🏁 encerrado</span><?php endif; ?>
                                    </td>
                                    <td class="col-descricao">
                                        <span class="description-cell"><?php echo h($linha['descricao']); ?></span>
                                        <?php if (!empty($linha['projetos'])): ?><small class="projetos-cell text-muted" title="<?php echo h($linha['projetos']); ?>">Projeto: <?php echo h($linha['projetos']); ?></small><?php endif; ?>
                                    </td>
                                    <td class="col-fornecedor"><?php echo h($linha['fornecedores'] ?: 'Não informado'); ?></td>
                                    <td class="col-itens"><span class="materials-cell" title="<?php echo h($linha['materiais']); ?>"><?php echo h($linha['materiais'] ?: 'Não informado'); ?></span></td>
                                    <td class="text-start"><?php echo numeroBr($linha['materiais_atendidos'], 0); ?></td>
                                    <td><?php echo h($linha['unidades'] ?: '-'); ?></td>
                                    <td class="text-end">
                                        <?php if ($linha['estoque_cadastrado']): ?>
                                            <?php echo numeroBr($linha['estoque_atual']); ?>
                                        <?php else: ?>
                                            <span class="missing-data">Não cadastrado</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-end"><?php echo numeroBr($linha['demanda_total']); ?></td>
                                    <td class="text-end purchase-value"><?php echo numeroBr($linha['necessidade_compra']); ?></td>
                                    <td class="text-end <?php echo $linha['saldo_final'] < 0 ? 'negative-balance' : ''; ?>"><?php echo numeroBr($linha['saldo_final']); ?></td>
                                    <td class="col-status text-center">
                                        <?php if ($linha['status'] === 'planejar' && ($linha['mrp_data_sugerida'] ?? null)): ?>
                                            <span class="status-badge status-planejar" title="Comprar em <?php echo h($linha['mrp_data_sugerida']->format('d/m/Y')); ?> • Quantidade sugerida: <?php echo numeroBr($linha['mrp_quantidade_sugerida']); ?>">Planejar</span>
                                        <?php else: ?>
                                            <span class="status-badge status-<?php echo h($linha['status']); ?>"><?php echo h(rotuloBadge($linha, $rotulosStatus)); ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="col-evolucao"><a class="btn btn-outline-primary btn-sm" href="detalhe_componente.php?codigo=<?php echo urlencode($linha['codigo_componente']); ?>">Ver evolução</a></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <?php if ($totalPaginas > 1): ?>
                <nav class="pagination-bar" aria-label="Paginação da tabela">
                    <span>Página <?php echo $pagina; ?> de <?php echo $totalPaginas; ?></span>
                    <div class="btn-group">
                        <a class="btn btn-outline-secondary btn-sm <?php echo $pagina <= 1 ? 'disabled' : ''; ?>" href="<?php echo h(urlCom(['pagina' => max(1, $pagina - 1)])); ?>">Anterior</a>
                        <a class="btn btn-outline-secondary btn-sm <?php echo $pagina >= $totalPaginas ? 'disabled' : ''; ?>" href="<?php echo h(urlCom(['pagina' => min($totalPaginas, $pagina + 1)])); ?>">Próxima</a>
                    </div>
                </nav>
            <?php endif; ?>
        </section>

        <footer class="dashboard-footer">
            Atualizado em <?php echo date('d/m/Y H:i'); ?> • Cálculo: demanda EDI × consumo da BOM
        </footer>
    </main>
</body>
</html>
