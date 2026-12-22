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

function opcoesDistintasPlanejamento(mysqli $conn, string $coluna): array
{
    $permitidas = ['fornecedor', 'projeto'];
    if (!in_array($coluna, $permitidas, true)) {
        return [];
    }
    $sql = "SELECT DISTINCT TRIM($coluna) AS valor FROM bomnova WHERE $coluna IS NOT NULL AND TRIM($coluna) <> '' ORDER BY valor";
    $resultado = mysqli_query($conn, $sql);
    $opcoes = [];
    while ($linha = mysqli_fetch_assoc($resultado)) {
        $opcoes[] = $linha['valor'];
    }
    return $opcoes;
}

function urlComPlanejamento(array $alteracoes = []): string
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

// ---------- ⚠️ Atenção — fora do lead time: Aceitar / Ignorar / Desfazer ----------
// Tabela atencao_decisao guarda quem clicou e quando (log). A decisão mais recente de cada
// componente+planta vale. Aceitar = cria a linha na Programação (data = "Chegar até",
// quantidade = só a falta, Comprador = login) e abre a Programação nela pra pôr a PO.
// Ignorar = só marca; vale até a situação mudar (falta maior ou ruptura mais cedo).
$temTabelaAtencao = tabelaTemColunaMrp($conn, 'atencao_decisao', 'acao');
if ($temTabelaAtencao && $_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['acao'] ?? '', ['atencao_aceitar', 'atencao_ignorar', 'atencao_desfazer'], true)) {
    exigirComprador();
    $queryVoltaAt = (string) ($_POST['query_atual'] ?? '');
    $codAt = trim((string) ($_POST['codigo'] ?? ''));
    $plantaAt = trim((string) ($_POST['planta'] ?? ''));
    $dataAtObj = DateTimeImmutable::createFromFormat('!Y-m-d', (string) ($_POST['data_ruptura'] ?? ''));
    $faltaAt = (float) ($_POST['falta'] ?? 0);
    $loginAt = function_exists('nomeUsuarioLogado') ? trim(nomeUsuarioLogado()) : '';
    if ($loginAt === '') { $loginAt = trim((string) ($_SESSION['usuario_nome'] ?? '')); }
    $loginAt = mb_substr($loginAt, 0, 100);
    $agoraAt = (new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d H:i:s');
    $flashAt = 'erro';
    $idProgAt = null;
    if ($codAt !== '' && $dataAtObj && ($_POST['acao'] === 'atencao_desfazer' || $faltaAt > 0)) {
        $dataAt = $dataAtObj->format('Y-m-d');
        if ($_POST['acao'] !== 'atencao_desfazer' && !componenteLiberadoCompradorBom($codAt)) {
            $flashAt = 'comprador_bom';
        } elseif ($_POST['acao'] === 'atencao_aceitar') {
            if ($plantaAt === '' || str_contains($plantaAt, ',')) {
                $flashAt = 'sem_planta';
            } else {
                $stmtA = mysqli_prepare($conn, "INSERT INTO programacao (codigo_componente, data, quantidade, moeda, planta) VALUES (?, ?, ?, 'BRL', ?)");
                mysqli_stmt_bind_param($stmtA, 'ssds', $codAt, $dataAt, $faltaAt, $plantaAt);
                mysqli_stmt_execute($stmtA);
                $idProgAt = (int) mysqli_stmt_insert_id($stmtA);
                mysqli_stmt_close($stmtA);
                if ($idProgAt > 0 && tabelaTemColunaMrp($conn, 'programacao', 'origem')) {
                    mysqli_query($conn, "UPDATE programacao SET origem = 'planejamento' WHERE id = " . $idProgAt);
                }
                if ($idProgAt > 0 && $loginAt !== '' && tabelaTemColunaMrp($conn, 'programacao', 'criado_por')) {
                    $stmtCp = mysqli_prepare($conn, "UPDATE programacao SET criado_por = ? WHERE id = ?");
                    mysqli_stmt_bind_param($stmtCp, 'si', $loginAt, $idProgAt);
                    mysqli_stmt_execute($stmtCp);
                    mysqli_stmt_close($stmtCp);
                }
                $flashAt = 'aceito';
            }
        } else {
            $flashAt = $_POST['acao'] === 'atencao_ignorar' ? 'ignorado' : 'desfeito';
        }
        if ($flashAt !== 'sem_planta' && $flashAt !== 'comprador_bom') {
            $acaoGravar = ['atencao_aceitar' => 'aceitar', 'atencao_ignorar' => 'ignorar', 'atencao_desfazer' => 'desfazer'][$_POST['acao']];
            $stmtD = mysqli_prepare($conn, "INSERT INTO atencao_decisao (codigo_componente, planta, data_ruptura, falta, acao, usuario, criado_em, programacao_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
            mysqli_stmt_bind_param($stmtD, 'sssdsssi', $codAt, $plantaAt, $dataAt, $faltaAt, $acaoGravar, $loginAt, $agoraAt, $idProgAt);
            mysqli_stmt_execute($stmtD);
            mysqli_stmt_close($stmtD);
        }
    }
    if ($flashAt === 'aceito' && $idProgAt > 0) {
        header('Location: programacao.php?' . http_build_query(['filtro' => '', 'ids' => (string) $idProgAt, 'flash' => 'planej_ok', 'pl_n' => 1, 'pl_dup' => 0, 'pl_sp' => 0]));
        exit;
    }
    $qAt = [];
    parse_str($queryVoltaAt, $qAt);
    unset($qAt['at']);
    header('Location: planejamento_compras.php?' . http_build_query(array_merge($qAt, ['at' => $flashAt])) . '#atencao');
    exit;
}

// ---------- Simular / Confirmar / Limpar simulação ----------
// Simular: grava as sugestões marcadas em "programacao_simulada" (por usuário). Elas
//   aparecem em VERDE só na Evolução geral — não entram na Programação nem no cálculo.
// Confirmar: cria as linhas na Programação (componente, data de entrega, quantidade e
//   planta do Planejamento; fornecedor vem da BOM pelo componente) e tira da simulação.
// Limpar simulação: apaga a simulação do usuário logado.
$usuarioIdSim = (int) ($_SESSION['usuario_id'] ?? 0);
$temTabelaSimulacao = tabelaTemColunaMrp($conn, 'programacao_simulada', 'usuario_id');
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['acao'] ?? '', ['simular', 'confirmar', 'limpar_simulacao'], true)) {
    $acaoSim = (string) $_POST['acao'];
    $destinoSim = ($_POST['voltar'] ?? '') === 'evolucao_geral' ? 'evolucao_geral.php' : 'planejamento_compras.php';
    $queryVolta = [];
    parse_str((string) ($_POST['query_atual'] ?? ''), $queryVolta);
    foreach (['sim', 'sim_n', 'sim_dup', 'sim_sp'] as $chaveFlash) { unset($queryVolta[$chaveFlash]); }

    // Itens marcados: "componente|planta|data(Y-m-d)|quantidade"
    $itensSim = [];
    // Planta digitada na linha (coluna "Planta destino"): vale a que o usuário colocar
    $plantasDestino = (array) ($_POST['planta_dest'] ?? []);
    foreach ((array) ($_POST['sel'] ?? []) as $chaveSel => $valorSel) {
        [$cSel, $pSel, $dSel, $qSel] = array_pad(explode('|', (string) $valorSel, 4), 4, '');
        $pDigitada = trim((string) ($plantasDestino[$chaveSel] ?? ''));
        if ($pDigitada !== '') { $pSel = $pDigitada; }
        $cSel = trim($cSel);
        $dataSel = DateTimeImmutable::createFromFormat('!Y-m-d', trim($dSel));
        $qtdSel = (float) $qSel;
        if ($cSel === '' || !$dataSel || $qtdSel <= 0) { continue; }
        // Produção: só componentes em que ela é a compradora na BOM
        if (!componenteLiberadoCompradorBom($cSel)) { $foraCompradorSim = ($foraCompradorSim ?? 0) + 1; continue; }
        $itensSim[] = ['codigo' => $cSel, 'planta' => trim($pSel), 'data' => $dataSel->format('Y-m-d'), 'quantidade' => $qtdSel];
    }

    $flashSim = ['sim' => 'erro'];
    try {
        if ($acaoSim === 'limpar_simulacao') {
            if ($temTabelaSimulacao && $usuarioIdSim > 0) {
                $stmtLimpa = mysqli_prepare($conn, "DELETE FROM programacao_simulada WHERE usuario_id = ?");
                mysqli_stmt_bind_param($stmtLimpa, 'i', $usuarioIdSim);
                mysqli_stmt_execute($stmtLimpa);
                $flashSim = ['sim' => 'limpa', 'sim_n' => max(0, mysqli_stmt_affected_rows($stmtLimpa))];
                mysqli_stmt_close($stmtLimpa);
            } else {
                $flashSim = ['sim' => 'sem_tabela'];
            }
        } elseif (empty($itensSim)) {
            $flashSim = ['sim' => 'nada'];
        } elseif ($acaoSim === 'simular') {
            if (!$temTabelaSimulacao || $usuarioIdSim <= 0) {
                $flashSim = ['sim' => 'sem_tabela'];
            } else {
                // Mesma sugestão simulada de novo (componente + planta + data) substitui a anterior
                $stmtDelSim = mysqli_prepare($conn, "DELETE FROM programacao_simulada WHERE usuario_id = ? AND TRIM(codigo_componente) = ? AND data = ? AND TRIM(COALESCE(planta, '')) = ?");
                $stmtInsSim = mysqli_prepare($conn, "INSERT INTO programacao_simulada (usuario_id, codigo_componente, planta, data, quantidade) VALUES (?, ?, ?, ?, ?)");
                foreach ($itensSim as $it) {
                    $plantaSim = $it['planta'] !== '' ? $it['planta'] : null;
                    mysqli_stmt_bind_param($stmtDelSim, 'isss', $usuarioIdSim, $it['codigo'], $it['data'], $it['planta']);
                    mysqli_stmt_execute($stmtDelSim);
                    mysqli_stmt_bind_param($stmtInsSim, 'isssd', $usuarioIdSim, $it['codigo'], $plantaSim, $it['data'], $it['quantidade']);
                    mysqli_stmt_execute($stmtInsSim);
                }
                mysqli_stmt_close($stmtDelSim);
                mysqli_stmt_close($stmtInsSim);
                $flashSim = ['sim' => 'simulado', 'sim_n' => count($itensSim)];
            }
        } else { // confirmar
            exigirComprador();
            $temOrigem = tabelaTemColunaMrp($conn, 'programacao', 'origem');
            $temCriadoPor = tabelaTemColunaMrp($conn, 'programacao', 'criado_por');
            $loginConfirma = function_exists('nomeUsuarioLogado') ? trim(nomeUsuarioLogado()) : '';
            if ($loginConfirma === '') { $loginConfirma = trim((string) ($_SESSION['usuario_nome'] ?? '')); }
            $loginConfirma = mb_substr($loginConfirma, 0, 100);
            $stmtExiste = mysqli_prepare($conn, "
                SELECT id FROM programacao
                WHERE TRIM(codigo_componente) = ? AND data = ?
                  AND TRIM(COALESCE(po, '')) = '' AND TRIM(COALESCE(processo, '')) = ''
                  AND TRIM(COALESCE(planta, '')) = ?
                  AND COALESCE(atendido, 0) = 0
                LIMIT 1
            ");
            $stmtInsProg = mysqli_prepare($conn, "INSERT INTO programacao (codigo_componente, data, quantidade, moeda, planta) VALUES (?, ?, ?, 'BRL', ?)");
            $criadas = 0; $duplicadas = 0; $semPlanta = 0;
            $idsConfirmados = []; // criadas + as que já existiam (pra abrir a Programação filtrada nelas)
            // Tira da simulação do usuário o mesmo componente + data, QUALQUER planta
            // (a planta pode ter sido trocada entre Simular e Confirmar)
            $stmtTiraSim = ($temTabelaSimulacao && $usuarioIdSim > 0)
                ? mysqli_prepare($conn, "DELETE FROM programacao_simulada WHERE usuario_id = ? AND TRIM(codigo_componente) = ? AND data = ?")
                : null;
            mysqli_begin_transaction($conn);
            foreach ($itensSim as $it) {
                // Programação exige UMA planta (componente em 2+ plantas sem linha por planta fica de fora)
                if ($it['planta'] === '' || str_contains($it['planta'], ',')) { $semPlanta++; continue; }
                // Confirmada (criada agora ou já existente na Programação) = sai da simulação,
                // senão a Evolução soma duas vezes (Programação + verde)
                if ($stmtTiraSim) {
                    mysqli_stmt_bind_param($stmtTiraSim, 'iss', $usuarioIdSim, $it['codigo'], $it['data']);
                    mysqli_stmt_execute($stmtTiraSim);
                }
                mysqli_stmt_bind_param($stmtExiste, 'sss', $it['codigo'], $it['data'], $it['planta']);
                mysqli_stmt_execute($stmtExiste);
                $linhaJaExiste = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtExiste));
                if ($linhaJaExiste) { $duplicadas++; $idsConfirmados[] = (int) $linhaJaExiste['id']; continue; }
                mysqli_stmt_bind_param($stmtInsProg, 'ssds', $it['codigo'], $it['data'], $it['quantidade'], $it['planta']);
                mysqli_stmt_execute($stmtInsProg);
                $idNovoProg = (int) mysqli_stmt_insert_id($stmtInsProg);
                $criadas++;
                if ($idNovoProg > 0) { $idsConfirmados[] = $idNovoProg; }
                if ($idNovoProg > 0 && $temOrigem) {
                    mysqli_query($conn, "UPDATE programacao SET origem = 'planejamento' WHERE id = " . $idNovoProg);
                }
                if ($idNovoProg > 0 && $temCriadoPor && $loginConfirma !== '') {
                    $stmtCp = mysqli_prepare($conn, "UPDATE programacao SET criado_por = ? WHERE id = ?");
                    mysqli_stmt_bind_param($stmtCp, 'si', $loginConfirma, $idNovoProg);
                    mysqli_stmt_execute($stmtCp);
                    mysqli_stmt_close($stmtCp);
                }
            }
            mysqli_commit($conn);
            if ($stmtTiraSim) { mysqli_stmt_close($stmtTiraSim); }
            mysqli_stmt_close($stmtExiste);
            mysqli_stmt_close($stmtInsProg);
            $flashSim = ['sim' => 'confirmado', 'sim_n' => $criadas, 'sim_dup' => $duplicadas, 'sim_sp' => $semPlanta];
            // Abre a Programação já filtrada nas linhas confirmadas, pra preencher a PO
            if (!empty($idsConfirmados)) {
                header('Location: programacao.php?' . http_build_query([
                    'filtro' => '',
                    'ids'    => implode(',', array_slice(array_unique($idsConfirmados), 0, 400)),
                    'flash'  => 'planej_ok',
                    'pl_n'   => $criadas,
                    'pl_dup' => $duplicadas,
                    'pl_sp'  => $semPlanta,
                ]));
                exit;
            }
        }
    } catch (Throwable $erroSim) {
        try { mysqli_rollback($conn); } catch (Throwable $e) { /* nada a desfazer */ }
        error_log('Simular/confirmar planejamento: ' . $erroSim->getMessage());
        $flashSim = ['sim' => 'erro'];
    }
    header('Location: ' . $destinoSim . '?' . http_build_query(array_merge($queryVolta, $flashSim)));
    exit;
}

// ---------- Embarques (importação): soma CBM por fornecedor + data de chegada ----------
// Capacidade ÚTIL aproximada (m³) — o volume interno nominal é ~33 / 67 / 76.
const CONTAINERS_M3 = ["20'" => 28.0, "40'" => 58.0, "40'HC" => 68.0];
function agruparEmbarquesPlanejamento(array $resultados): array
{
    $g = [];
    foreach ($resultados as $r) {
        if (empty($r['param_imp'])) { continue; }
        $forn = trim((string) $r['fornecedores']) !== '' ? (string) $r['fornecedores'] : 'Sem fornecedor';
        $ch = $forn . '|' . $r['data']->format('Y-m-d');
        $g[$ch] ??= ['fornecedor' => $forn, 'data' => $r['data'], 'cbm' => 0.0, 'packs' => 0, 'kg' => 0.0, 'itens' => [], 'sem_medida' => []];
        $pi = $r['param_imp'];
        if ($r['cbm'] === null) {
            $g[$ch]['sem_medida'][$r['codigo_componente']] = true;
        } else {
            $g[$ch]['cbm'] += $r['cbm'];
            $g[$ch]['packs'] += (int) $r['packs'];
        }
        if (!empty($pi['g_weight']) && $r['packs']) {
            $g[$ch]['kg'] += $r['packs'] * $pi['g_weight'];
        } elseif (!empty($pi['peso'])) {
            $g[$ch]['kg'] += $r['quantidade'] * $pi['peso'];
        }
        $g[$ch]['itens'][] = $r['codigo_componente'] . (!empty($r['planta_dividida']) ? ' ' . $r['planta'] : '') . ' (' . number_format((float) $r['quantidade'], 0, ',', '.') . ($r['cbm'] !== null ? ' · ' . number_format($r['cbm'], 2, ',', '.') . ' m³' : ' · sem medidas') . ')';
    }
    uasort($g, fn($a, $b) => [$a['fornecedor'], $a['data']] <=> [$b['fornecedor'], $b['data']]);
    return $g;
}

// ---------- Foto diária das sugestões (tabela planejamento_foto) ----------
// Guarda 1 foto por dia (a última, só quando a tela está SEM filtro) e compara as
// sugestões de agora com a foto do último dia anterior. Pareia as parcelas de cada
// componente pela ordem (1ª com 1ª...).
function compararFotoPlanejamento(mysqli $conn, array $fotoAtual, DateTimeImmutable $hoje, array $codigosVisiveis, array $programacaoBruta, bool $salvar): array
{
    $saida = ['data_ref' => null, 'itens' => [], 'sem_tabela' => false];
    if (!tabelaTemColunaMrp($conn, 'planejamento_foto', 'quantidade')) {
        $saida['sem_tabela'] = true;
        return $saida;
    }
    $hojeTxt = $hoje->format('Y-m-d');
    try {
        $stmt = mysqli_prepare($conn, "SELECT MAX(data) AS d FROM planejamento_foto WHERE data < ?");
        mysqli_stmt_bind_param($stmt, 's', $hojeTxt);
        mysqli_stmt_execute($stmt);
        $dRef = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt))['d'] ?? null;
        mysqli_stmt_close($stmt);
        $anterior = [];
        if ($dRef) {
            $saida['data_ref'] = new DateTimeImmutable($dRef);
            $stmt = mysqli_prepare($conn, "SELECT TRIM(codigo_componente) AS c, COALESCE(TRIM(planta), '') AS p, data_entrega, quantidade FROM planejamento_foto WHERE data = ? ORDER BY codigo_componente, planta, seq");
            mysqli_stmt_bind_param($stmt, 's', $dRef);
            mysqli_stmt_execute($stmt);
            $res = mysqli_stmt_get_result($stmt);
            while ($l = mysqli_fetch_assoc($res)) {
                $anterior[$l['c'] . '|' . $l['p']][] = [$l['data_entrega'], (float) $l['quantidade']];
            }
            mysqli_stmt_close($stmt);
        }
        $visiveis = array_flip($codigosVisiveis);
        if ($dRef) {
            $chaves = array_unique(array_merge(array_keys($fotoAtual), array_keys($anterior)));
            sort($chaves);
            foreach ($chaves as $ch) {
                [$cod, $pl] = explode('|', $ch, 2);
                // Com filtro, só compara quem está na tela; sem filtro, mostra também quem saiu
                if (!isset($visiveis[$cod]) && !$salvar) { continue; }
                $atual = $fotoAtual[$ch] ?? [];
                $antes = $anterior[$ch] ?? [];
                for ($i = 0; $i < max(count($atual), count($antes)); $i++) {
                    $a = $atual[$i] ?? null;
                    $b = $antes[$i] ?? null;
                    $item = ['codigo' => $cod, 'planta' => $pl, 'antes' => $b, 'agora' => $a, 'tipo' => '', 'detalhe' => ''];
                    if ($a && !$b) {
                        $item['tipo'] = 'nova';
                    } elseif ($b && !$a) {
                        $item['tipo'] = 'saiu';
                        // Saiu porque virou Programação? (entrada em aberto até 10 dias da data)
                        foreach ($programacaoBruta[$cod] ?? [] as $datasPl) {
                            foreach ($datasPl as $dtP => $qP) {
                                if ($qP > 0 && abs((strtotime($dtP) - strtotime($b[0])) / 86400) <= 10) { $item['tipo'] = 'confirmada'; break 2; }
                            }
                        }
                    } else {
                        $dif = (int) round((strtotime($a[0]) - strtotime($b[0])) / 86400);
                        $difQ = $a[1] - $b[1];
                        if ($dif === 0 && abs($difQ) < 0.0001) { continue; }
                        $partes = [];
                        if ($dif < 0) { $partes[] = 'antecipou ' . (-$dif) . ' dia(s)'; }
                        if ($dif > 0) { $partes[] = 'adiou ' . $dif . ' dia(s)'; }
                        if ($difQ > 0.0001) { $partes[] = 'quantidade +' . number_format($difQ, 0, ',', '.'); }
                        if ($difQ < -0.0001) { $partes[] = 'quantidade ' . number_format($difQ, 0, ',', '.'); }
                        $item['tipo'] = $dif < 0 ? 'antecipou' : ($dif > 0 ? 'adiou' : 'quantidade');
                        $item['detalhe'] = implode(' · ', $partes);
                    }
                    $saida['itens'][] = $item;
                }
            }
        }
        if ($salvar) {
            // Monta as linhas da foto de hoje
            $linhasFoto = [];
            foreach ($fotoAtual as $ch => $parcelasFoto) {
                [$cod, $pl] = explode('|', $ch, 2);
                foreach ($parcelasFoto as $seq => $pf) {
                    $linhasFoto[] = [$cod, $pl, (int) $seq, $pf[0], round((float) $pf[1], 4)];
                }
            }
            // Só regrava se mudou desde a última gravação de hoje (1 leitura em vez de
            // apagar e inserir tudo a cada acesso)
            $stmtHoje = mysqli_prepare($conn, "SELECT TRIM(codigo_componente) AS c, COALESCE(TRIM(planta), '') AS p, seq, data_entrega, quantidade FROM planejamento_foto WHERE data = ? ORDER BY codigo_componente, planta, seq");
            mysqli_stmt_bind_param($stmtHoje, 's', $hojeTxt);
            mysqli_stmt_execute($stmtHoje);
            $jaGravada = [];
            foreach (mysqli_fetch_all(mysqli_stmt_get_result($stmtHoje), MYSQLI_ASSOC) as $lh) {
                $jaGravada[] = $lh['c'] . '|' . $lh['p'] . '|' . (int) $lh['seq'] . '|' . substr((string) $lh['data_entrega'], 0, 10) . '|' . round((float) $lh['quantidade'], 4);
            }
            mysqli_stmt_close($stmtHoje);
            $novaFoto = array_map(fn($l) => implode('|', $l), $linhasFoto);
            sort($jaGravada);
            sort($novaFoto);
            if ($jaGravada !== $novaFoto) {
                mysqli_begin_transaction($conn);
                $stmtDel = mysqli_prepare($conn, "DELETE FROM planejamento_foto WHERE data = ? OR data < ?");
                $limite = $hoje->modify('-60 days')->format('Y-m-d');
                mysqli_stmt_bind_param($stmtDel, 'ss', $hojeTxt, $limite);
                mysqli_stmt_execute($stmtDel);
                mysqli_stmt_close($stmtDel);
                // INSERT em lotes de 400 linhas (1 ida ao banco por lote — o banco fica
                // longe do Render, linha a linha deixava a tela lenta)
                foreach (array_chunk($linhasFoto, 400) as $lote) {
                    $sqlLote = "INSERT INTO planejamento_foto (data, codigo_componente, planta, seq, data_entrega, quantidade) VALUES "
                        . implode(', ', array_fill(0, count($lote), '(?, ?, ?, ?, ?, ?)'));
                    $tiposLote = str_repeat('sssisd', count($lote));
                    $valoresLote = [];
                    foreach ($lote as $l) {
                        array_push($valoresLote, $hojeTxt, $l[0], $l[1], $l[2], $l[3], $l[4]);
                    }
                    $stmtIns = mysqli_prepare($conn, $sqlLote);
                    mysqli_stmt_bind_param($stmtIns, $tiposLote, ...$valoresLote);
                    mysqli_stmt_execute($stmtIns);
                    mysqli_stmt_close($stmtIns);
                }
                mysqli_commit($conn);
            }
        }
    } catch (Throwable $e) {
        try { mysqli_rollback($conn); } catch (Throwable $e2) { /* nada */ }
        error_log('Foto do planejamento: ' . $e->getMessage());
    }
    return $saida;
}

$busca = trim($_GET['busca'] ?? '');
$fornecedor = trim($_GET['fornecedor'] ?? '');
$projeto = trim($_GET['projeto'] ?? '');
$meses = (int) ($_GET['meses'] ?? 5);
if (!in_array($meses, [3, 5, 6, 12], true)) {
    $meses = 5;
}

$hoje = new DateTimeImmutable('today');
$fimJanela = $hoje->modify("+$meses months");
$horizonteCalculo = $hoje->modify('+12 months'); // horizonte rolante (sempre 12 meses à frente de hoje) pra achar a real data de necessidade

$erroPlanejamento = null;
$embarques = [];
$mudancas = ['data_ref' => null, 'itens' => [], 'sem_tabela' => false];
$resultados = [];
$paradosPlanej = [];     // nota "Parado" ativa: sem sugestão
$encerradosPlanej = [];  // todos os projetos do componente já terminaram
$atencaoPlanej = [];     // falta (saldo negativo) antes da 1ª compra possível chegar — compra normal não resolve
$fotoAtual = [];         // sugestões de hoje (pra "O que mudou")
$fornecedores = [];
$projetos = [];

try {
    $fornecedores = opcoesDistintasPlanejamento($conn, 'fornecedor');
    $projetos = opcoesDistintasPlanejamento($conn, 'projeto');

    $condicoes = [
        "b.codigo_componente IS NOT NULL", "TRIM(b.codigo_componente) <> ''",
        "(b.mrp IS NULL OR UPPER(TRIM(b.mrp)) <> 'N')",
        // Planejamento = N na linha da BOM: não sugere compra, mas o consumo continua.
        // Entra o componente que tem pelo menos UMA linha com Planejamento ≠ N; a demanda
        // soma TODAS as linhas ativas (MRP ≠ N), inclusive as com Planejamento = N.
        "TRIM(b.codigo_componente) IN (SELECT TRIM(bp.codigo_componente) FROM bomnova bp WHERE (bp.mrp IS NULL OR UPPER(TRIM(bp.mrp)) <> 'N') AND (bp.planejamento IS NULL OR UPPER(TRIM(bp.planejamento)) <> 'N'))",
    ];
    $parametros = [];
    $tipos = '';
    // Busca LIVRE, sem diferenciar maiúscula/minúscula: componente, material, descrição,
    // fornecedor, projeto, comprador, PN e planta (qualquer linha da BOM do componente).
    // Vários termos separados por ; , ou quebra de linha (ex.: colar uma coluna do Excel)
    // mostram o que bate com QUALQUER um. Espaço faz parte do termo (ex.: "CIE JARDIM").
    // Filtra pelo componente inteiro (IN), pra não cortar fornecedores/projetos das outras linhas.
    if ($busca !== '') {
        $termosBusca = array_values(array_unique(array_filter(array_map('trim', preg_split('/[;,\r\n\t]+/', $busca)), fn($t) => $t !== '')));
        $colunasBusca = [];
        foreach (['codigo_componente', 'material', 'descricao', 'fornecedor', 'projeto', 'comprador', 'pn', 'planta'] as $colBusca) {
            if (tabelaTemColunaMrp($conn, 'bomnova', $colBusca)) { $colunasBusca[] = $colBusca; }
        }
        if ($termosBusca && $colunasBusca) {
            $partesBusca = [];
            foreach ($termosBusca as $termoBusca) {
                $partesBusca[] = '(' . implode(' OR ', array_map(fn($c) => "UPPER(COALESCE(bs.$c, '')) LIKE ?", $colunasBusca)) . ')';
                $termoLike = '%' . mb_strtoupper($termoBusca, 'UTF-8') . '%';
                foreach ($colunasBusca as $_c) { $parametros[] = $termoLike; $tipos .= 's'; }
            }
            $condicoes[] = 'TRIM(b.codigo_componente) IN (SELECT TRIM(bs.codigo_componente) FROM bomnova bs WHERE ' . implode(' OR ', $partesBusca) . ')';
        }
    }
    if ($fornecedor !== '') {
        $condicoes[] = 'TRIM(b.fornecedor) = ?';
        $parametros[] = $fornecedor;
        $tipos .= 's';
    }
    if ($projeto !== '') {
        $condicoes[] = 'TRIM(b.projeto) = ?';
        $parametros[] = $projeto;
        $tipos .= 's';
    }

    // Só entra no planejamento quem tem os 5 parâmetros de compra preenchidos
    $sqlComponentes = "SELECT
            TRIM(b.codigo_componente) AS codigo_componente,
            MAX(COALESCE(NULLIF(TRIM(b.descricao), ''), 'Sem descrição')) AS descricao,
            GROUP_CONCAT(DISTINCT NULLIF(TRIM(b.fornecedor), '') ORDER BY TRIM(b.fornecedor) SEPARATOR ', ') AS fornecedores,
            GROUP_CONCAT(DISTINCT NULLIF(TRIM(b.projeto), '') ORDER BY TRIM(b.projeto) SEPARATOR ', ') AS projetos,
            GROUP_CONCAT(DISTINCT NULLIF(TRIM(b.comprador), '') ORDER BY TRIM(b.comprador) SEPARATOR ', ') AS compradores,
            COUNT(DISTINCT NULLIF(TRIM(b.planta), '')) AS qtd_plantas,
            MAX(NULLIF(TRIM(b.planta), '')) AS planta,
            MAX(p.moq) AS moq,
            MAX(p.frozen_zone_dias) AS frozen_zone_dias,
            MAX(p.transit_time_dias) AS transit_time_dias,
            MAX(p.estoque_min_dias) AS estoque_min_dias,
            MAX(p.estoque_max_dias) AS estoque_max_dias,
            MAX(p.setup) AS setup
        FROM bomnova b
        INNER JOIN parametros_compra p
            ON TRIM(p.codigo_componente) = TRIM(b.codigo_componente)
            AND p.moq IS NOT NULL AND p.frozen_zone_dias IS NOT NULL AND p.transit_time_dias IS NOT NULL
            AND p.estoque_min_dias IS NOT NULL AND p.estoque_max_dias IS NOT NULL
        WHERE " . implode(' AND ', $condicoes) . "
        GROUP BY TRIM(b.codigo_componente)
        ORDER BY TRIM(b.codigo_componente)";

    $stmtComponentes = mysqli_prepare($conn, $sqlComponentes);
    if ($tipos !== '') {
        mysqli_stmt_bind_param($stmtComponentes, $tipos, ...$parametros);
    }
    mysqli_stmt_execute($stmtComponentes);
    $resComponentes = mysqli_stmt_get_result($stmtComponentes);
    $componentes = [];
    // Produção: só vê os componentes em que é a compradora na BOM (Evolução/Detalhe continuam com tudo)
    $restricaoCompradorPlanej = componentesLiberadosCompradorBom() !== null;
    while ($linha = mysqli_fetch_assoc($resComponentes)) {
        if (!componenteLiberadoCompradorBom((string) $linha['codigo_componente'])) { continue; }
        $componentes[$linha['codigo_componente']] = $linha;
    }
    mysqli_stmt_close($stmtComponentes);

    // Substituição de código (coluna "Substitui" da BOM): o código antigo não gera
    // compra; estoque, entradas programadas e demanda dele entram no cálculo do novo.
    $subs = carregarSubstituicoes($conn);
    $antigosPorComponente = [];
    foreach (array_keys($componentes) as $codigoSub) {
        if (codigoSubstitutoFinal($subs, (string) $codigoSub) !== null) {
            unset($componentes[$codigoSub]);
            continue;
        }
        $antigosSub = codigosAntigosDe($subs, (string) $codigoSub);
        if ($antigosSub) {
            $antigosPorComponente[(string) $codigoSub] = $antigosSub;
        }
    }

    if (!empty($componentes)) {
        $codigos = array_map('strval', array_keys($componentes));
        foreach ($antigosPorComponente as $antigosSub) {
            foreach ($antigosSub as $antigoSub) {
                $codigos[] = $antigoSub;
            }
        }
        $codigos = array_values(array_unique($codigos));
        $placeholders = implode(',', array_fill(0, count($codigos), '?'));
        $tiposCodigos = str_repeat('s', count($codigos));

        // Sugestão POR PLANTA: componente em 2+ plantas na BOM vira uma linha por
        // planta, cada uma com o estoque, a programação e o EDI só daquela planta.
        // O que não tem planta (ajustes, programação ou baixa de EDI sem planta)
        // entra na planta de menor código. Componente de uma planta só (ou sem
        // planta na BOM) continua numa linha, com o estoque geral.
        // (Pra voltar ao estoque geral pra todos, troque $sugestaoPorPlanta para false.)
        // Agora a compra é calculada pelo TOTAL (todas as plantas somadas) e a coluna
        // Planta mostra quanto da demanda é de cada planta (ex.: 2401: 60% · 2402: 40%).
        $sugestaoPorPlanta = false;
        $plantasPorComponente = [];
        $sqlPlantasBom = tabelaTemColunaMrp($conn, 'bomnova', 'planta')
            ? "SELECT DISTINCT TRIM(codigo_componente) AS codigo_componente, TRIM(planta) AS planta
               FROM bomnova
               WHERE TRIM(codigo_componente) IN ($placeholders) AND NULLIF(TRIM(planta), '') IS NOT NULL
                 AND (mrp IS NULL OR UPPER(TRIM(mrp)) <> 'N')"
            : null;
        if ($sqlPlantasBom !== null) {
            $stmtPl = mysqli_prepare($conn, $sqlPlantasBom);
            mysqli_stmt_bind_param($stmtPl, $tiposCodigos, ...$codigos);
            mysqli_stmt_execute($stmtPl);
            $resPl = mysqli_stmt_get_result($stmtPl);
            while ($linha = mysqli_fetch_assoc($resPl)) {
                $pl = normalizarPlantaMrp($linha['planta']);
                if ($pl !== '') {
                    $plantasPorComponente[$linha['codigo_componente']][$pl] = true;
                }
            }
            mysqli_stmt_close($stmtPl);
        }
        foreach ($plantasPorComponente as $cod => $pls) {
            $lista = array_map('strval', array_keys($pls));
            sort($lista, SORT_STRING);
            $plantasPorComponente[$cod] = $lista;
        }
        // Em qual linha (planta) do componente NOVO cai um valor com planta $planta.
        // '' = componente de uma planta só (linha única).
        $chavePlanta = function (string $codigoNovo, ?string $planta) use (&$plantasPorComponente, $sugestaoPorPlanta): string {
            $lista = $plantasPorComponente[$codigoNovo] ?? [];
            if (!$sugestaoPorPlanta || count($lista) < 2) {
                return '';
            }
            $pl = normalizarPlantaMrp($planta);
            return in_array($pl, $lista, true) ? $pl : $lista[0];
        };

        // Estoque por planta. Baixa de EDI (Atendidos) vai pra planta gravada na
        // linha; se estiver sem planta, usa a planta do evento EDI (origem_edi_id).
        $temPlantaEdi = tabelaTemColunaMrp($conn, 'edi', 'planta');
        $exprPlantaEstoque = $temPlantaEdi
            ? "COALESCE(NULLIF(TRIM(s.planta), ''), CASE WHEN COALESCE(s.origem, '') IN ('demanda_edi', 'reversao_edi') THEN NULLIF(TRIM(ed.planta), '') END, '')"
            : "COALESCE(NULLIF(TRIM(s.planta), ''), '')";
        $joinEdiEstoque = $temPlantaEdi ? "LEFT JOIN edi ed ON s.origem_edi_id IS NOT NULL AND ed._tidb_rowid = s.origem_edi_id" : '';
        $estoqueBruto = [];
        $stmtEst = mysqli_prepare($conn, "
            SELECT TRIM(s.codigo_componente) AS codigo_componente, $exprPlantaEstoque AS planta,
                   SUM(COALESCE(CAST(s.estoque AS DECIMAL(18,4)), 0)) AS estoque_atual
            FROM estoque s
            $joinEdiEstoque
            WHERE TRIM(s.codigo_componente) IN ($placeholders)
            GROUP BY TRIM(s.codigo_componente), $exprPlantaEstoque
        ");
        mysqli_stmt_bind_param($stmtEst, $tiposCodigos, ...$codigos);
        mysqli_stmt_execute($stmtEst);
        $resEst = mysqli_stmt_get_result($stmtEst);
        while ($linha = mysqli_fetch_assoc($resEst)) {
            $estoqueBruto[$linha['codigo_componente']][(string) $linha['planta']] = ($estoqueBruto[$linha['codigo_componente']][(string) $linha['planta']] ?? 0.0) + (float) $linha['estoque_atual'];
        }
        mysqli_stmt_close($stmtEst);

        // Notas do componente (Detalhe): DEFEITO sai do estoque (a compra repõe)
        $notasComp = carregarNotasComponentes($conn);
        foreach ($codigos as $codNota) {
            foreach ($notasComp[$codNota]['defeito_planta'] ?? [] as $plNota => $qNota) {
                $estoqueBruto[$codNota][$plNota] = ($estoqueBruto[$codNota][$plNota] ?? 0.0) - $qNota;
            }
        }
        $fimProjetoComp = carregarFimProjetoComponentes($conn);
        $paramImp = carregarParametrosImportacaoMrp();

        $temPlantaProg = tabelaTemColunaMrp($conn, 'programacao', 'planta');
        $exprPlantaProg = $temPlantaProg ? "COALESCE(NULLIF(TRIM(planta), ''), '')" : "''";
        // Programação BLOQUEADA continua contando como entrada: o Planejamento considera
        // que ela vai chegar (só a Evolução/Detalhe deixam de mostrar no saldo).
        $programacaoBruta = [];
        // Já recebido (Confirmar entrega) e ainda não marcado Atendido: vale a quantidade
        // e a data RECEBIDAS (linha criada pela confirmação nasce com quantidade = 0).
        $stmtProg = mysqli_prepare($conn, "
            SELECT TRIM(codigo_componente) AS codigo_componente, $exprPlantaProg AS planta, COALESCE(data_recebida, data) AS data, SUM((CASE WHEN COALESCE(quantidade_recebida, 0) > 0 THEN quantidade_recebida ELSE quantidade END)) AS quantidade
            FROM programacao
            WHERE TRIM(codigo_componente) IN ($placeholders)
              AND (atendido = 0 OR atendido IS NULL)
            GROUP BY TRIM(codigo_componente), $exprPlantaProg, COALESCE(data_recebida, data)
        ");
        mysqli_stmt_bind_param($stmtProg, $tiposCodigos, ...$codigos);
        mysqli_stmt_execute($stmtProg);
        $resProg = mysqli_stmt_get_result($stmtProg);
        while ($linha = mysqli_fetch_assoc($resProg)) {
            $programacaoBruta[$linha['codigo_componente']][(string) $linha['planta']][$linha['data']] = (float) $linha['quantidade'];
        }
        mysqli_stmt_close($stmtProg);

        // Demanda pela planta da linha da BOM (sem planta na BOM → planta do EDI)
        $exprPlantaDem = $condPlantaEdi !== ''
            ? "COALESCE(NULLIF(TRIM(b.planta), ''), NULLIF(TRIM(e.planta), ''), '')"
            : (tabelaTemColunaMrp($conn, 'bomnova', 'planta') ? "COALESCE(NULLIF(TRIM(b.planta), ''), '')" : "''");
        $demandaBruta = [];
        $stmtDemanda = mysqli_prepare($conn, "
            SELECT TRIM(b.codigo_componente) AS codigo_componente, $exprPlantaDem AS planta, e.data_inicio AS data,
                   SUM(
                       COALESCE(CAST(e.quantidade AS DECIMAL(18,4)), 0)
                       * COALESCE(CAST(NULLIF(REPLACE(TRIM(b.consumo), ',', '.'), '') AS DECIMAL(18,6)), 0)
                   ) AS quantidade
            FROM bomnova b
            JOIN edi e ON TRIM(b.material) = TRIM(e.material){$condPlantaEdi}{$condFimProjeto}
            WHERE TRIM(b.codigo_componente) IN ($placeholders) AND (b.mrp IS NULL OR UPPER(TRIM(b.mrp)) <> 'N')
              AND (e.atendido = 0 OR e.atendido IS NULL)
            GROUP BY TRIM(b.codigo_componente), $exprPlantaDem, e.data_inicio
        ");
        mysqli_stmt_bind_param($stmtDemanda, $tiposCodigos, ...$codigos);
        mysqli_stmt_execute($stmtDemanda);
        $resDemanda = mysqli_stmt_get_result($stmtDemanda);
        while ($linha = mysqli_fetch_assoc($resDemanda)) {
            $demandaBruta[$linha['codigo_componente']][(string) $linha['planta']][$linha['data']] = (float) $linha['quantidade'];
        }
        mysqli_stmt_close($stmtDemanda);

        // Monta as linhas de cálculo: [codigo novo][chave da planta]. Os códigos
        // antigos (Substitui) somam na planta correspondente do código novo.
        $estoquePorLinha = [];
        $programacaoPorLinha = [];
        $demandaPorLinha = [];
        foreach (array_keys($componentes) as $codigoNovo) {
            $codigoNovo = (string) $codigoNovo;
            $chaves = $plantasPorComponente[$codigoNovo] ?? [];
            foreach ($sugestaoPorPlanta && count($chaves) >= 2 ? $chaves : [''] as $ch) {
                $estoquePorLinha[$codigoNovo][$ch] = 0.0;
                $programacaoPorLinha[$codigoNovo][$ch] = [];
                $demandaPorLinha[$codigoNovo][$ch] = [];
            }
            foreach (array_merge([$codigoNovo], $antigosPorComponente[$codigoNovo] ?? []) as $codOrigem) {
                foreach ($estoqueBruto[$codOrigem] ?? [] as $pl => $qtd) {
                    $ch = $chavePlanta($codigoNovo, (string) $pl);
                    $estoquePorLinha[$codigoNovo][$ch] += $qtd;
                }
                foreach ($programacaoBruta[$codOrigem] ?? [] as $pl => $datas) {
                    $ch = $chavePlanta($codigoNovo, (string) $pl);
                    foreach ($datas as $dt => $qtd) {
                        $programacaoPorLinha[$codigoNovo][$ch][$dt] = ($programacaoPorLinha[$codigoNovo][$ch][$dt] ?? 0.0) + $qtd;
                    }
                }
                // Demanda: antigo e novo atendem o mesmo material na BOM — vale a MAIOR
                // em cada data (somar contaria a mesma demanda duas vezes). Mesma regra do
                // Dashboard, da Evolução geral e do Detalhe.
                $demandaOrigem = [];
                foreach ($demandaBruta[$codOrigem] ?? [] as $pl => $datas) {
                    $ch = $chavePlanta($codigoNovo, (string) $pl);
                    foreach ($datas as $dt => $qtd) {
                        $demandaOrigem[$ch][$dt] = ($demandaOrigem[$ch][$dt] ?? 0.0) + $qtd;
                    }
                }
                foreach ($demandaOrigem as $ch => $datas) {
                    foreach ($datas as $dt => $qtd) {
                        $demandaPorLinha[$codigoNovo][$ch][$dt] = (string) $codOrigem === $codigoNovo
                            ? ($demandaPorLinha[$codigoNovo][$ch][$dt] ?? 0.0) + $qtd
                            : max($demandaPorLinha[$codigoNovo][$ch][$dt] ?? 0.0, $qtd);
                    }
                }
            }
            foreach ($programacaoPorLinha[$codigoNovo] as $ch => $datas) {
                ksort($programacaoPorLinha[$codigoNovo][$ch]);
            }
            foreach ($demandaPorLinha[$codigoNovo] as $ch => $datas) {
                ksort($demandaPorLinha[$codigoNovo][$ch]);
            }
        }

        // Participação de cada planta na demanda (EDI × BOM) até o fim do horizonte de
        // cálculo (12 meses, inclui a demanda em atraso). Demanda sem planta (ou de
        // planta fora da BOM) conta na planta de menor código — mesma regra de antes.
        $limiteParticipacao = $horizonteCalculo->format('Y-m-d');
        $participacaoPlanta = [];
        foreach (array_keys($componentes) as $codigoPart) {
            $codigoPart = (string) $codigoPart;
            $listaPl = $plantasPorComponente[$codigoPart] ?? [];
            if (count($listaPl) < 2) { continue; }
            $somaPl = array_fill_keys($listaPl, 0.0);
            $datasPl = array_fill_keys($listaPl, []);
            foreach (array_merge([$codigoPart], $antigosPorComponente[$codigoPart] ?? []) as $codOrigemPart) {
                foreach ($demandaBruta[$codOrigemPart] ?? [] as $plBruta => $datasPart) {
                    $plNorm = normalizarPlantaMrp((string) $plBruta);
                    if (!in_array($plNorm, $listaPl, true)) { $plNorm = $listaPl[0]; }
                    foreach ($datasPart as $dtPart => $qtdPart) {
                        if ($dtPart <= $limiteParticipacao && $qtdPart > 0) { $somaPl[$plNorm] += $qtdPart; }
                        $datasPl[$plNorm][$dtPart] = ($datasPl[$plNorm][$dtPart] ?? 0.0) + $qtdPart;
                    }
                }
            }
            foreach ($datasPl as $plK => $dK) { ksort($datasPl[$plK]); }
            $totalPl = array_sum($somaPl);
            $pctPl = [];
            foreach ($somaPl as $plKey => $qPl) {
                $pctPl[$plKey] = $totalPl > 0 ? (int) round($qPl / $totalPl * 100) : 0;
            }
            // Planta principal (maior demanda) = planta usada ao Confirmar na Programação
            $principalPl = $listaPl[0];
            foreach ($somaPl as $plKey => $qPl) {
                if ($qPl > $somaPl[$principalPl]) { $principalPl = $plKey; }
            }
            $participacaoPlanta[$codigoPart] = [
                'texto' => implode(' · ', array_map(fn($k) => $k . ': ' . $pctPl[$k] . '%', $listaPl)),
                'qtd' => $somaPl,
                'datas' => $datasPl,
                'total' => $totalPl,
                'principal' => $totalPl > 0 ? $principalPl : '',
            ];
        }

        // Janelas de entrega dos fornecedores (tela Janelas de entrega) — ver mrp_calculo.php
        $mapaJanelas = carregarJanelasEntrega($conn, $horizonteCalculo);

        foreach ($componentes as $codigo => $comp) {
          $codigo = (string) $codigo;
          $infoNota = $notasComp[$codigo] ?? null;
          if (!empty($infoNota['parado'])) {
              $paradosPlanej[$codigo] = ['descricao' => $comp['descricao'], 'texto' => textoNotasComponente($infoNota)];
              continue;
          }
          $fimProj = $fimProjetoComp[$codigo] ?? null;
          if ($fimProj !== null && $fimProj <= $hoje->format('Y-m-d')) {
              $encerradosPlanej[$codigo] = ['descricao' => $comp['descricao'], 'fim' => $fimProj];
              continue;
          }
          $horizonteComp = horizonteComFimProjeto($horizonteCalculo, $fimProj);
          // Lote: unit pack da Importação = múltiplo, MOQ = mínimo (sem unit pack: MOQ = múltiplo)
          $loteComp = loteCompraMrp((float) $comp['moq'], $paramImp[$codigo] ?? null);
          $multiPlanta = count($estoquePorLinha[$codigo]) >= 2;
          foreach ($estoquePorLinha[$codigo] as $chaveLinha => $estoqueLinha) {
            $chaveLinha = (string) $chaveLinha;
            $comp['estoque_atual'] = $estoqueLinha;
            $demandaLinha = $demandaPorLinha[$codigo][$chaveLinha];
            $programacaoLinha = $programacaoPorLinha[$codigo][$chaveLinha];
            $setupComp = $comp['setup'] !== null ? (float) $comp['setup'] : 0.0;

            // Estoque de segurança calculado automaticamente (sem dias cadastrados
            // manualmente) — ver calcularEstoqueSegurancaQtd().
            $segurancaQtd = calcularEstoqueSegurancaQtd(
                $demandaLinha,
                $hoje,
                (int) $comp['frozen_zone_dias'],
                (int) $comp['transit_time_dias'],
                $setupComp
            );

            // Planta que define a janela: a da linha; componente em 2+ plantas = a de maior demanda
            $plantaJanela = $chaveLinha !== '' ? $chaveLinha
                : (($participacaoPlanta[$codigo]['principal'] ?? '') !== '' ? $participacaoPlanta[$codigo]['principal']
                : (($plantasPorComponente[$codigo] ?? [''])[0] ?? ''));
            $janelasComp = janelasDoComponente($mapaJanelas, $comp['fornecedores'] ?? '', $plantaJanela);

            $resultadoCalculo = calcularParcelasCompraPlanejamento(
                (float) $comp['estoque_atual'],
                $programacaoLinha,
                $demandaLinha,
                $hoje,
                $horizonteComp,
                (float) $loteComp['multiplo'],
                (int) $comp['frozen_zone_dias'],
                (int) $comp['transit_time_dias'],
                (int) $comp['estoque_min_dias'],
                (int) $comp['estoque_max_dias'],
                $setupComp,
                $segurancaQtd,
                $janelasComp,
                (float) $loteComp['minimo']
            );
            $parcelas = $resultadoCalculo['parcelas'];
            foreach ($parcelas as $pFoto) {
                $fotoAtual[$codigo . '|' . $chaveLinha][] = [$pFoto['data_necessidade']->format('Y-m-d'), (float) $pFoto['quantidade']];
            }

            // ⚠️ Atenção — fora do lead time: demanda que fica descoberta (saldo negativo) antes da
            // 1ª compra possível chegar (hoje + Lead Time + Transit Time). Entra mesmo sem parcela sugerida.
            $faltaForaLt = (float) ($resultadoCalculo['atraso_baixado'] ?? 0);
            if ($faltaForaLt > 0.0001) {
                $leadAt = (int) $comp['frozen_zone_dias'] + (int) $comp['transit_time_dias'];
                // "Chegar até (sem ruptura)": 1º dia com saldo negativo = estoque + programação − demanda,
                // sem Lead Time nem outro parâmetro. Atrasados (data < hoje) contam hoje.
                $hojeChaveAt = $hoje->format('Y-m-d');
                $saldoAt = (float) $comp['estoque_atual'];
                foreach ($programacaoLinha as $dAt => $qAt) { if ($dAt < $hojeChaveAt) { $saldoAt += (float) $qAt; } }
                foreach ($demandaLinha as $dAt => $qAt) { if ($dAt < $hojeChaveAt) { $saldoAt -= (float) $qAt; } }
                $rupturaAt = $hoje;
                for ($dia = $hoje, $kAt = 0; $kAt <= 400; $kAt++, $dia = $dia->modify('+1 day')) {
                    $chAt = $dia->format('Y-m-d');
                    $saldoAt += (float) ($programacaoLinha[$chAt] ?? 0) - (float) ($demandaLinha[$chAt] ?? 0);
                    if ($saldoAt < -0.0001) { $rupturaAt = $dia; break; }
                }
                $atencaoPlanej[] = [
                    'ruptura' => $rupturaAt,
                    'codigo' => $codigo,
                    'planta' => $multiPlanta ? $chaveLinha : implode(', ', $plantasPorComponente[$codigo] ?? []),
                    'descricao' => $comp['descricao'],
                    'fornecedores' => $comp['fornecedores'] ?? '',
                    'projetos' => (string) ($comp['projetos'] ?? ''),
                    'compradores' => (string) ($comp['compradores'] ?? ''),
                    'falta' => $faltaForaLt,
                    'chegada' => $hoje->modify('+' . $leadAt . ' days'),
                    'lead' => $leadAt,
                    'estoque' => (float) $comp['estoque_atual'],
                ];
            }

            if (empty($parcelas)) {
                continue;
            }
            // Coluna Planta: plantas da BOM do componente (ex.: 2401, 2402)
            $plantaLinha = $multiPlanta ? $chaveLinha : implode(', ', $plantasPorComponente[$codigo] ?? []);

            $totalParcelas = count($parcelas);
            // Dias de estoque: quanto o estoque de hoje dura contra a demanda (inclui a atrasada)
            $diasEstoque = diasDeCobertura($demandaLinha, $hoje, (float) $comp['estoque_atual'], true);

            // Só entra na lista a parcela que precisa de ação dentro da janela de meses
            // escolhida (urgente sempre entra, mesmo com data "sugerida" = hoje). O número
            // da parcela (ex.: 2/5) reflete a posição dela no total do horizonte de 12
            // meses, mesmo que só uma parte apareça filtrada na tela.
            foreach ($parcelas as $indice => $p) {
                if ($p['status'] !== 'urgente' && $p['data_necessidade'] > $fimJanela) {
                    continue;
                }

                // Data pra ENVIAR o pedido ao fornecedor:
                //  - Urgente (em atraso) → a data da consulta (hoje; amanhã será amanhã)
                //  - Planejar → data de entrega − Lead Time (frozen zone) − Transit Time
                $leadTotalDias = (int) $comp['frozen_zone_dias'] + (int) $comp['transit_time_dias'];
                if ($p['status'] === 'urgente') {
                    $dataPedido = $hoje;
                } else {
                    $dataPedido = $p['data_necessidade']->modify("-{$leadTotalDias} days");
                    if ($dataPedido < $hoje) {
                        $dataPedido = $hoje;
                    }
                }

                $linhaResultado = [
                    'codigo_componente' => $codigo,
                    'data_pedido' => $dataPedido,
                    'lead_total_dias' => $leadTotalDias,
                    'descricao' => $comp['descricao'],
                    'fornecedores' => $comp['fornecedores'],
                    'projetos' => $comp['projetos'],
                    'compradores' => $comp['compradores'] ?? '',
                    // Planta da linha (componente em 2+ plantas = uma linha por planta)
                    'planta' => $plantaLinha,
                    'por_planta' => $multiPlanta,
                    // Demanda por planta (compra calculada pelo total)
                    'participacao' => $participacaoPlanta[$codigo]['texto'] ?? '',
                    'participacao_qtd' => $participacaoPlanta[$codigo]['qtd'] ?? [],
                    'planta_principal' => $participacaoPlanta[$codigo]['principal'] ?? '',
                    'estoque_atual' => (float) $comp['estoque_atual'],
                    'antigos' => $antigosPorComponente[$codigo] ?? [],
                    'status' => $p['status'],
                    // Mostra a DATA DE NECESSIDADE (quando o saldo ficaria negativo/abaixo
                    // do estoque de segurança), não mais a data sugerida de compra (que é
                    // a necessidade menos lead time + transit time). Quem quiser saber
                    // quando fazer o pedido, já vê o Lead Time/Transit Time em Parâmetros
                    // de Compra e pode subtrair — aqui o foco passa a ser "quando falta".
                    'data' => $p['data_necessidade'],
                    'recalculada' => $p['recalculada'] ?? false,
                    'data_original' => $p['data_necessidade_original'] ?? null,
                    'quantidade' => $p['quantidade'],
                    'quantidade_base' => $p['quantidade_base'],
                    'setup' => $p['setup'],
                    'moq' => (float) $loteComp['multiplo'],
                    'lote_minimo' => (float) $loteComp['minimo'],
                    'lote_origem' => $loteComp['origem'],
                    'moq_cadastrado' => (float) $comp['moq'],
                    'param_imp' => $paramImp[$codigo] ?? null,
                    'nota' => textoNotasComponente($infoNota),
                    'defeito' => (float) ($infoNota['defeito'] ?? 0),
                    'fim_projeto' => $fimProj,
                    'ajustada_30_dias' => $p['ajustada_30_dias'] ?? false,
                    'atraso_nao_reposto' => (float) ($p['atraso_nao_reposto'] ?? 0.0),
                    'janela_ajustada' => !empty($p['janela_ajustada']),
                    'sem_janela' => !empty($p['sem_janela_possivel']),
                    'janela_direcao' => (string) ($p['janela_direcao'] ?? ''),
                    'janela_dias' => (int) ($p['janela_dias'] ?? 0),
                    'janela_descoberto' => (string) ($p['janela_descoberto'] ?? ''),
                    'acima_maximo' => (string) ($p['acima_maximo'] ?? ''),
                    'data_sem_janela' => $p['data_necessidade_sem_janela'] ?? null,
                    'tem_janela' => !empty($janelasComp),
                    'planta_janela' => $plantaJanela,
                    'estoque_seguranca_qtd' => $segurancaQtd,
                    'dias_estoque' => $diasEstoque,
                    // Dias (programação): quanto SÓ a compra sugerida dura contra a demanda,
                    // a partir da data de entrega (a regra dos 30 dias usa a mesma conta)
                    'dias_forecast' => diasDeCobertura($demandaLinha, $p['data_necessidade'], (float) $p['quantidade']),
                    'parcela' => $indice + 1,
                    'total_parcelas' => $totalParcelas,
                ];

                // Componente em 2+ plantas: a compra é calculada pelo TOTAL e depois
                // DIVIDIDA numa linha por planta, na proporção da demanda de cada uma
                // (12 meses). A divisão é feita em lotes do MOQ (cada linha fica múltipla
                // do MOQ e a soma das linhas = a sugestão total). Planta sem parte fica de fora.
                $partPl = $participacaoPlanta[$codigo] ?? null;
                if ($partPl !== null && $partPl['total'] > 0) {
                    $qtdTotalSug = (float) $p['quantidade'];
                    $loteSug = (float) $loteComp['multiplo'] > 0 ? (float) $loteComp['multiplo'] : 1.0;
                    $lotesTotal = (int) round($qtdTotalSug / $loteSug);
                    $restoSug = $qtdTotalSug - $lotesTotal * $loteSug; // sobra se não for múltiplo exato
                    $lotesPl = [];
                    $fracPl = [];
                    foreach ($partPl['qtd'] as $plK => $qPl) {
                        $exato = $lotesTotal * $qPl / $partPl['total'];
                        $lotesPl[$plK] = (int) floor($exato);
                        $fracPl[$plK] = $exato - $lotesPl[$plK];
                    }
                    arsort($fracPl);
                    $faltam = $lotesTotal - array_sum($lotesPl);
                    foreach (array_keys($fracPl) as $plK) {
                        if ($faltam <= 0) { break; }
                        $lotesPl[$plK]++;
                        $faltam--;
                    }
                    $principalSug = $partPl['principal'];
                    foreach ($lotesPl as $plK => $nLotes) {
                        $qPlanta = $nLotes * $loteSug + ($plK === $principalSug ? $restoSug : 0.0);
                        if ($qPlanta <= 0.0001) { continue; }
                        $linhaPl = $linhaResultado;
                        $linhaPl['planta'] = (string) $plK;
                        $linhaPl['planta_dividida'] = true;
                        $linhaPl['quantidade_total'] = $qtdTotalSug;
                        $linhaPl['quantidade'] = $qPlanta;
                        $linhaPl['quantidade_base'] = $qtdTotalSug > 0 ? $p['quantidade_base'] * $qPlanta / $qtdTotalSug : 0.0;
                        $linhaPl['dias_forecast'] = diasDeCobertura($partPl['datas'][$plK] ?? [], $p['data_necessidade'], $qPlanta);
                        $linhaPl['participacao'] = '';
                        // Parte de outra planta: entrega na janela do fornecedor DESSA planta
                        if ((string) $plK !== (string) $plantaJanela) {
                            $janelasPl = janelasDoComponente($mapaJanelas, $comp['fornecedores'] ?? '', (string) $plK);
                            $linhaPl['tem_janela'] = !empty($janelasPl);
                            $linhaPl['planta_janela'] = (string) $plK;
                            $linhaPl['janela_ajustada'] = false;
                            if (!empty($janelasPl)) {
                                $minimoPl = $hoje->modify('+' . $leadTotalDias . ' days')->format('Y-m-d');
                                $dataPl = ajustarDataNaJanela($janelasPl, $p['data_necessidade']->format('Y-m-d'), $minimoPl);
                                if ($dataPl !== $p['data_necessidade']->format('Y-m-d')) {
                                    $linhaPl['janela_ajustada'] = true;
                                    $linhaPl['data_sem_janela'] = $p['data_necessidade'];
                                    $linhaPl['data'] = new DateTimeImmutable($dataPl);
                                    if ($p['status'] !== 'urgente') {
                                        $linhaPl['data_pedido'] = max($hoje, $linhaPl['data']->modify("-{$leadTotalDias} days"));
                                    }
                                }
                            }
                        }
                        $resultados[] = $linhaPl;
                    }
                } else {
                    $resultados[] = $linhaResultado;
                }
            }
          }
        }

        usort($resultados, function ($a, $b) {
            if ($a['status'] === 'urgente' && $b['status'] !== 'urgente') return -1;
            if ($b['status'] === 'urgente' && $a['status'] !== 'urgente') return 1;
            return [$a['data_pedido'], $a['data'], $a['codigo_componente'], $a['planta']] <=> [$b['data_pedido'], $b['data'], $b['codigo_componente'], $b['planta']];
        });

        // CBM de cada sugestão (Parâmetros de Importação): PACK = qtd ÷ unit pack; CBM = PACK × L×W×H/1.000.000
        foreach ($resultados as &$rCbm) {
            $rCbm['cbm'] = cbmQuantidadeMrp($rCbm['param_imp'], (float) $rCbm['quantidade']);
            $rCbm['packs'] = !empty($rCbm['param_imp']['unit_pack']) ? ceil(round($rCbm['quantidade'] / $rCbm['param_imp']['unit_pack'], 6)) : null;
        }
        unset($rCbm);
        // Painel de Embarques (CBM por fornecedor/chegada) removido por enquanto — o CBM continua em cada sugestão.
        // Decisões (Aceitar/Ignorar) — a mais recente de cada componente+planta
        if ($temTabelaAtencao && !empty($atencaoPlanej)) {
            $decisoesAt = [];
            $resD = mysqli_query($conn, "SELECT TRIM(codigo_componente) AS c, TRIM(COALESCE(planta, '')) AS p, data_ruptura, falta, acao, usuario, criado_em
                FROM atencao_decisao ORDER BY criado_em, id");
            while ($resD && ($l = mysqli_fetch_assoc($resD))) { $decisoesAt[$l['c'] . '|' . $l['p']] = $l; }
            foreach ($atencaoPlanej as &$aAt) {
                $dAt = $decisoesAt[$aAt['codigo'] . '|' . $aAt['planta']] ?? null;
                $aAt['decisao'] = null;
                $aAt['decisao_antiga'] = null;
                if ($dAt && $dAt['acao'] !== 'desfazer') {
                    // Vale enquanto a situação não piorar: falta não aumentou e ruptura não ficou mais cedo
                    $mesma = $aAt['falta'] <= (float) $dAt['falta'] + 0.5 && $aAt['ruptura']->format('Y-m-d') >= substr((string) $dAt['data_ruptura'], 0, 10);
                    if ($mesma) { $aAt['decisao'] = $dAt; } else { $aAt['decisao_antiga'] = $dAt; }
                }
            }
            unset($aAt);
        }
        // Pendentes primeiro (maior falta no topo); ignorados/aceitos no fim
        usort($atencaoPlanej, fn($a, $b) => [!empty($a['decisao']), $b['falta']] <=> [!empty($b['decisao']), $a['falta']]);

        // "O que mudou desde o último dia": compara as sugestões de hoje com a última foto
        $mudancas = compararFotoPlanejamento($conn, $fotoAtual, $hoje, array_map('strval', array_keys($componentes)), $programacaoBruta, $busca === '' && $fornecedor === '' && $projeto === '' && !$restricaoCompradorPlanej);
    }

    // Exportação CSV: usa os mesmos resultados já calculados e filtrados
    if (($_GET['exportar'] ?? '') === 'csv') {
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="planejamento-compras-' . date('Y-m-d-His') . '.csv"');
        echo "\xEF\xBB\xBF";
        $saida = fopen('php://output', 'w');
        // Cabeçalho pensado pra REIMPORTAR direto na Programação (Importar CSV),
        // sem editar nada: "Componente", "Data" e "Quantidade" são exatamente os
        // nomes que a importação da Programação reconhece. Planta vem da BOM (se o
        // componente for de uma planta só). PO e Processo vão em
        // branco — preencha se já souber (a importação aceita as duas colunas).
        // As demais colunas são só informativas e a importação ignora.
        // Só pode haver UMA coluna com "Quantidade" no nome (a importação pareia
        // a quantidade com a coluna "Data").
        fputcsv($saida, ['Componente', 'Description', 'Supplier', 'Project name', 'Buyer', 'Current Stock', 'Stock days', 'Quantidade', 'Forecast days', 'Setup (%)', 'Order date', 'Data', 'PO', 'Processo', 'Planta', 'Status'], ';', '"', '');
        foreach ($resultados as $r) {
            fputcsv($saida, [
                $r['codigo_componente'],
                $r['descricao'],
                $r['fornecedores'],
                $r['projetos'],
                $r['compradores'],
                numeroBr($r['estoque_atual'], 0),
                textoDiasCobertura($r['dias_estoque']),
                numeroBr($r['quantidade'], 0),
                textoDiasCobertura($r['dias_forecast']),
                $r['setup'] > 0 ? numeroBr($r['setup'], 0) : '',
                // Order date: data pra enviar o pedido (informativa — a importação da Programação usa "Data")
                $r['data_pedido']->format('d/m/Y'),
                $r['data']->format('d/m/Y'),
                '',
                '',
                // Reimportação na Programação aceita uma planta só: com 2+ plantas fica em branco
                // 2+ plantas: em branco (preencha a planta onde vai receber)
                strpos($r['planta'], ',') === false ? $r['planta'] : '',
                $r['status'] === 'urgente' ? 'Urgente' : 'Planejar',
            ], ';', '"', '');
        }
        fclose($saida);
        exit;
    }
} catch (Throwable $erro) {
    error_log('Erro no planejamento de compras: ' . $erro->getMessage());
    $erroPlanejamento = 'Não foi possível carregar o planejamento. Verifique se a tabela "parametros_compra" já foi criada.';
}
// Simulação do usuário logado: pra marcar as linhas já simuladas e mostrar o contador
$simuladasUsuario = [];
$totalSimuladas = 0;
if ($temTabelaSimulacao && $usuarioIdSim > 0) {
    try {
        $stmtSimLe = mysqli_prepare($conn, "SELECT TRIM(codigo_componente) AS c, TRIM(COALESCE(planta, '')) AS p, data, SUM(quantidade) AS q FROM programacao_simulada WHERE usuario_id = ? GROUP BY TRIM(codigo_componente), TRIM(COALESCE(planta, '')), data");
        mysqli_stmt_bind_param($stmtSimLe, 'i', $usuarioIdSim);
        mysqli_stmt_execute($stmtSimLe);
        foreach (mysqli_fetch_all(mysqli_stmt_get_result($stmtSimLe), MYSQLI_ASSOC) as $ls) {
            $simuladasUsuario[$ls['c'] . '|' . $ls['p'] . '|' . $ls['data']] = (float) $ls['q'];
        }
        mysqli_stmt_close($stmtSimLe);
        $totalSimuladas = count($simuladasUsuario);
    } catch (Throwable $e) {
        $simuladasUsuario = [];
    }
}
$queryAtualSim = http_build_query(array_diff_key($_GET, array_flip(['sim', 'sim_n', 'sim_dup', 'sim_sp', 'exportar'])));
$avisoSim = null;
switch ($_GET['sim'] ?? '') {
    case 'simulado': $avisoSim = ['success', '🟢 ' . (int) ($_GET['sim_n'] ?? 0) . ' sugestão(ões) simulada(s) — veja em verde na <a class="alert-link" href="evolucao_geral.php?simulados=1">Evolução geral</a> (já filtrada só nos simulados). Não entram na Programação.']; break;
    case 'limpa': $avisoSim = ['secondary', 'Simulação limpa (' . (int) ($_GET['sim_n'] ?? 0) . ' linha(s) removida(s)).']; break;
    case 'confirmado':
        $txtConf = '✅ ' . (int) ($_GET['sim_n'] ?? 0) . ' linha(s) criada(s) na <a class="alert-link" href="programacao.php">Programação</a>.';
        if ((int) ($_GET['sim_dup'] ?? 0) > 0) { $txtConf .= ' ' . (int) $_GET['sim_dup'] . ' já existia(m) na Programação (mesmo componente, planta e data) e não foi(ram) duplicada(s).'; }
        if ((int) ($_GET['sim_sp'] ?? 0) > 0) { $txtConf .= ' ⚠️ ' . (int) $_GET['sim_sp'] . ' ficou(aram) de fora sem planta — digite a planta na linha (embaixo da caixinha) e confirme de novo.'; }
        $avisoSim = [((int) ($_GET['sim_sp'] ?? 0) > 0 ? 'warning' : 'success'), $txtConf];
        break;
    case 'nada': $avisoSim = ['warning', 'Marque pelo menos uma linha (caixinha depois da Data de entrega).']; break;
    case 'sem_tabela': $avisoSim = ['danger', 'A tabela de simulação ainda não foi criada no banco (programacao_simulada). Rode o SQL de criação e tente de novo.']; break;
    case 'erro': $avisoSim = ['danger', 'Não foi possível concluir a ação. Tente de novo.']; break;
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Planejamento de Compras</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="assets/dashboard.css" rel="stylesheet">
    <style>
        .status-urgente { color: #c53535; background: #fff0f0; }
        .status-programada { color: #a96600; background: #fff7df; }
        .mes-divisor td { background: #f5f8fb; font-weight: 750; color: #405164; }

        /* Esta tela tem menos colunas que o dashboard principal, então a largura
           mínima de 1460px herdada de .mrp-table sobra e vira um vão vazio na tela.
           Reduz só aqui (sem alterar dashboard.css, usado também no Dashboard) e
           trava a largura das colunas de texto, com reticências para texto longo. */
        .mrp-table { min-width: 1100px; }
        /* Tela larga, igual à Programação (98% da largura da janela) */
        .dashboard-container { max-width: 98vw !important; }
        .mrp-table td:nth-child(7), .mrp-table th:nth-child(7) { max-width: 160px; overflow: hidden; text-overflow: ellipsis; text-align: center; }
        .mrp-table td:nth-child(4), .mrp-table th:nth-child(4) { max-width: 260px; overflow: hidden; text-overflow: ellipsis; }
        .mrp-table td:nth-child(5), .mrp-table th:nth-child(5) { max-width: 160px; overflow: hidden; text-overflow: ellipsis; text-align: center; }
        .mrp-table td:nth-child(6), .mrp-table th:nth-child(6) { max-width: 200px; overflow: hidden; text-overflow: ellipsis; text-align: center; }

        /* Quantidade sugerida: o número precisa ficar sempre na mesma posição, com ou
           sem o badge de setup — senão a coluna centraliza o bloco inteiro (número +
           badge) e o número "pula" de lugar entre linhas. Fixa a largura do número e
           projeta o badge pra fora (posição absoluta), sem afetar o centro do número. */
        .qtd-sugerida-wrap { position: relative; display: inline-block; min-width: 56px; text-align: right; }
        .qtd-sugerida-num { display: inline-block; }
        .qtd-sugerida-badge {
            position: absolute;
            left: 100%;
            top: 50%;
            transform: translateY(-50%);
            margin-left: 6px;
            white-space: nowrap;
        }
        /* Seleção pra Simular / Confirmar */
        .col-sel { width: 44px; text-align: center; }
        .col-sel { width: 74px; }
        .col-sel input[type=checkbox] { width: 18px; height: 18px; cursor: pointer; }
        .col-sel .input-planta-dest { width: 64px; margin: 0 auto; font-size: .75rem; }
        tr.linha-marcada td { background: #f0faf3; }
        .badge-simulada { background: #2f9e44; color: #fff; font-weight: 700; font-size: .68rem; }
        .barra-sim { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
        /* Compras necessárias: larguras fixas por coluna (colgroup), espaçamento igual */
        .tabela-planej { table-layout: fixed; width: 100%; min-width: 1500px; }
        .tabela-planej th { white-space: normal; }
        /* Tudo centralizado (menos "Enviar pedido até"): colunas misturando esquerda e centro
           deixavam vãos irregulares. Descrição/Fornecedor/Projeto/Comprador numa linha só, com "…" */
        .tabela-planej th:nth-child(n+2), .tabela-planej td:nth-child(n+2) { text-align: center; }
        .tabela-planej td:nth-child(n+4):nth-child(-n+7) { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .tabela-planej td:nth-child(3) .d-table { margin-left: auto; margin-right: auto; }
        .tabela-planej .qtd-sugerida-wrap { text-align: center; min-width: 0; }
        /* Botão Ver evolução numa linha só (em 100% de zoom quebrava em duas e encostava no Status) */
        .tabela-planej td:last-child .btn { white-space: nowrap; padding: 3px 8px; font-size: .75rem; line-height: 1.3; }
        .tabela-planej td:nth-last-child(2) .badge, .tabela-planej td:nth-last-child(2) span { white-space: nowrap; }
    </style>
</head>
<body>
    <header class="topbar">
        <div class="container-fluid dashboard-container d-flex flex-wrap align-items-center justify-content-between gap-3">
            <div>
                <span class="eyebrow">Supply Chain • Planejamento de materiais</span>
                <h1>Planejamento de Compras</h1>
                <p class="mb-0">Calendário de compras sugeridas com base nos parâmetros cadastrados</p>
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
                <a class="btn btn-outline-light btn-sm" href="janelas_entrega.php">🗓 Janelas de entrega</a>
                <a class="btn btn-outline-light btn-sm" href="excesso.php">📦 Controle</a>
            </nav>
        </div>
    </header>

    <main class="container-fluid dashboard-container py-4">
        <?php if ($erroPlanejamento !== null): ?>
            <div class="alert alert-danger" role="alert"><?php echo h($erroPlanejamento); ?></div>
        <?php else: ?>

        <section class="filter-panel mb-4">
            <div class="section-heading">
                <div>
                    <span class="eyebrow text-primary">Filtros</span>
                    <h2>Escolha o período e o escopo</h2>
                </div>
                <a class="btn btn-outline-secondary btn-sm" href="planejamento_compras.php">Limpar filtros</a>
            </div>
            <form method="GET" class="row g-3 align-items-end">
                <div class="col-12 col-lg-4">
                    <label class="form-label" for="busca">Busca livre</label>
                    <input class="form-control" id="busca" name="busca" value="<?php echo h($busca); ?>" placeholder="Ex.: 12057429 ou clip — vários: 12057429; 12058499"
                        title="Procura em componente, material, descrição, fornecedor, projeto, comprador, PN e planta, sem diferenciar maiúscula/minúscula. Vários termos: separe por ; ou vírgula.">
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
                    <label class="form-label" for="meses">Meses</label>
                    <select class="form-select" id="meses" name="meses">
                        <?php foreach ([3, 5, 6, 12] as $m): ?>
                            <option value="<?php echo $m; ?>" <?php echo $meses === $m ? 'selected' : ''; ?>><?php echo $m; ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-6 col-md-3 col-lg-1 d-grid">
                    <button class="btn btn-primary" type="submit">Aplicar</button>
                </div>
            </form>
        </section>

        <?php if (componentesLiberadosCompradorBom() !== null): ?>
            <div class="alert alert-info py-2 small">🔒 Acesso Produção: aparecem só os componentes em que você é o <strong>Comprador na BOM</strong><?php echo nomesCompradorBomUsuario() ? ' (' . h(implode(', ', nomesCompradorBomUsuario())) . ')' : ' — seu usuário ainda não tem esse nome configurado (peça a um Administrador em Usuários)'; ?>. Na Evolução geral e no Detalhe você continua vendo todos.</div>
        <?php endif; ?>
        <?php if ($avisoSim !== null): ?>
            <div class="alert alert-<?php echo h($avisoSim[0]); ?> py-2" role="alert"><?php echo $avisoSim[1]; ?></div>
        <?php endif; ?>

        <?php
            // ---- O que mudou desde o último dia ----
            $rotMud = ['nova' => ['🆕 Nova compra', 'success'], 'saiu' => ['✖ Saiu da sugestão', 'danger'], 'confirmada' => ['✅ Virou Programação', 'secondary'],
                       'antecipou' => ['⏪ Antecipou', 'warning'], 'adiou' => ['⏩ Adiou', 'info'], 'quantidade' => ['± Quantidade', 'primary']];
            $limiteMud = $fimJanela->format('Y-m-d');
            $itensMud = array_values(array_filter($mudancas['itens'], function ($m) use ($limiteMud) {
                $d = $m['agora'][0] ?? $m['antes'][0] ?? '';
                return $d !== '' && $d <= $limiteMud;
            }));
            $contaMud = [];
            foreach ($itensMud as $m) { $contaMud[$m['tipo']] = ($contaMud[$m['tipo']] ?? 0) + 1; }
        ?>
        <?php if ($mudancas['sem_tabela']): ?>
            <div class="alert alert-warning py-2">"O que mudou" ainda não está ativo: falta criar a tabela <code>planejamento_foto</code> no banco.</div>
        <?php elseif ($mudancas['data_ref'] === null): ?>
            <div class="alert alert-light border py-2 small">🕑 <strong>O que mudou:</strong> a primeira foto das sugestões foi guardada hoje — a partir do próximo dia esta tela mostra o que mudou.</div>
        <?php else: ?>
        <details class="table-card mb-4 p-3">
            <summary class="fw-bold" style="cursor:pointer">
                O que mudou desde <?php echo h($mudancas['data_ref']->format('d/m/Y')); ?>
                <?php if (empty($itensMud)): ?><span class="text-muted fw-normal">— nada mudou nos próximos <?php echo $meses; ?> meses</span><?php endif; ?>
                <?php foreach ($contaMud as $tipoM => $nM): ?><span class="badge bg-<?php echo h($rotMud[$tipoM][1]); ?>-subtle text-dark border ms-1"><?php echo h($rotMud[$tipoM][0]); ?>: <?php echo (int) $nM; ?></span><?php endforeach; ?>
            </summary>
            <?php if (!empty($itensMud)): ?>
            <div class="table-responsive mt-2">
                <table class="table table-sm align-middle mb-0">
                    <thead><tr><th>Mudança</th><th>Código</th><th class="text-center">Planta</th><th class="text-center">Antes (entrega · qtd)</th><th class="text-center">Agora (entrega · qtd)</th><th>Detalhe</th></tr></thead>
                    <tbody>
                    <?php foreach ($itensMud as $m):
                        $motivoSaiu = '';
                        if ($m['tipo'] === 'saiu') {
                            if (isset($paradosPlanej[$m['codigo']])) { $motivoSaiu = 'componente marcado como Parado'; }
                            elseif (isset($encerradosPlanej[$m['codigo']])) { $motivoSaiu = 'projeto encerrado'; }
                            else { $motivoSaiu = 'estoque/programação/EDI já cobrem'; }
                        } ?>
                        <tr>
                            <td><span class="badge bg-<?php echo h($rotMud[$m['tipo']][1]); ?>-subtle text-dark border"><?php echo h($rotMud[$m['tipo']][0]); ?></span></td>
                            <td><a href="detalhe_componente.php?codigo=<?php echo urlencode($m['codigo']); ?>"><strong><?php echo h($m['codigo']); ?></strong></a></td>
                            <td class="text-center"><?php echo h($m['planta'] ?: '—'); ?></td>
                            <td class="text-center"><?php echo $m['antes'] ? h(date('d/m/Y', strtotime($m['antes'][0])) . ' · ' . numeroBr($m['antes'][1], 0)) : '—'; ?></td>
                            <td class="text-center"><?php echo $m['agora'] ? h(date('d/m/Y', strtotime($m['agora'][0])) . ' · ' . numeroBr($m['agora'][1], 0)) : '—'; ?></td>
                            <td class="small text-muted"><?php echo h($m['detalhe'] ?: $motivoSaiu); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </details>
        <?php endif; ?>

        <?php if (!empty($paradosPlanej) || !empty($encerradosPlanej)): ?>
            <div class="alert alert-secondary py-2 small">
                <?php if (!empty($paradosPlanej)): ?>
                    <div>⏸ <strong><?php echo count($paradosPlanej); ?> componente(s) Parado(s)</strong> — sem sugestão de compra (nota no Detalhe):
                    <?php foreach ($paradosPlanej as $cP => $iP): ?><a class="me-2" href="detalhe_componente.php?codigo=<?php echo urlencode((string) $cP); ?>" title="<?php echo h($iP['texto']); ?>"><?php echo h((string) $cP); ?></a><?php endforeach; ?></div>
                <?php endif; ?>
                <?php if (!empty($encerradosPlanej)): ?>
                    <div>🏁 <strong><?php echo count($encerradosPlanej); ?> componente(s) de projeto(s) encerrado(s)</strong> — sem compra:
                    <?php foreach ($encerradosPlanej as $cP => $iP): ?><a class="me-2" href="detalhe_componente.php?codigo=<?php echo urlencode((string) $cP); ?>" title="Fim do projeto: <?php echo h(date('d/m/Y', strtotime($iP['fim']))); ?>"><?php echo h((string) $cP); ?></a><?php endforeach; ?></div>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <style>
            /* Atenção: colunas com largura dividida; texto longo vira "…" e aparece inteiro no mouse */
            .tabela-atencao { table-layout: fixed; width: 100%; min-width: 1100px; }
            .tabela-atencao td.cel-corta { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
            .tabela-atencao td, .tabela-atencao th { padding-left: 8px; padding-right: 8px; }
            /* Linha fica azul ao passar o mouse — igual à tabela "Compras necessárias" (.mrp-table) */
            .tabela-atencao tbody tr:hover > * { background: #f7faff; }
        </style>
        <?php if (!empty($atencaoPlanej)):
            $pendAt = count(array_filter($atencaoPlanej, fn($a) => empty($a['decisao']))); ?>
        <details class="table-card mb-4 p-3" id="atencao"<?php echo isset($_GET['at']) ? ' open' : ''; ?>>
            <summary class="fw-bold" style="cursor:pointer">⚠️ Atenção — fora do lead time</summary>
            <?php $msgAt = ['ignorado' => ['secondary', 'Marcado como ignorado.'], 'desfeito' => ['secondary', 'Decisão desfeita — voltou a pendente.'], 'sem_planta' => ['warning', 'Componente em mais de uma planta sem planta definida: lance pela Programação.'], 'comprador_bom' => ['warning', mensagemCompradorBom()], 'erro' => ['danger', 'Não foi possível registrar.']][$_GET['at'] ?? ''] ?? null;
            if ($msgAt): ?><div class="alert alert-<?php echo $msgAt[0]; ?> py-1 px-2 mt-2 mb-0 small"><?php echo h($msgAt[1]); ?></div><?php endif; ?>
            <?php if (!$temTabelaAtencao): ?><div class="alert alert-warning py-1 px-2 mt-2 mb-0 small">Falta criar a tabela <code>atencao_decisao</code> no banco para usar Aceitar / Ignorar.</div><?php endif; ?>
            <p class="small text-muted mt-2 mb-2"><?php echo count($atencaoPlanej); ?> componente(s) com saldo negativo antes da primeira compra possível chegar (hoje + Lead Time + Transit Time)<?php echo $pendAt < count($atencaoPlanej) ? ' — ' . $pendAt . ' pendente(s)' : ''; ?>. <strong>Chegar até</strong> = 1º dia com saldo negativo (estoque + programação − demanda). <strong>Aceitar</strong> cria a linha na Programação (só a falta, nessa data) e abre a Programação pra pôr a PO. <strong>Ignorar</strong> vale até a situação mudar (falta maior ou ruptura mais cedo).</p>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0 tabela-atencao">
                    <colgroup>
                        <col style="width:8%"><col style="width:5%"><col style="width:17%"><col style="width:10%"><col style="width:12%"><col style="width:8%">
                        <col style="width:7%"><col style="width:7%"><col style="width:10%"><col style="width:16%">
                    </colgroup>
                    <thead><tr><th>Componente</th><th class="text-center">Planta</th><th>Descrição</th><th>Fornecedor</th><th>Projeto</th><th>Comprador</th><th class="text-end">Estoque</th><th class="text-end" title="Demanda sem cobertura antes da 1ª chegada possível">Falta</th><th class="text-center" title="1º dia em que o saldo fica negativo — data-limite pra chegar sem ruptura">Chegar até (sem ruptura)</th><th class="text-center">Ação</th></tr></thead>
                    <tbody>
                    <?php foreach ($atencaoPlanej as $a): $decAt = $a['decisao'] ?? null; ?>
                        <tr class="<?php echo $decAt ? 'text-muted' : ''; ?>">
                            <td><a href="detalhe_componente.php?codigo=<?php echo urlencode($a['codigo']); ?>"><strong><?php echo h($a['codigo']); ?></strong></a></td>
                            <td class="text-center"><?php echo h($a['planta'] !== '' ? $a['planta'] : '—'); ?></td>
                            <td class="cel-corta" title="<?php echo h($a['descricao']); ?>"><?php echo h($a['descricao']); ?></td>
                            <td class="cel-corta" title="<?php echo h($a['fornecedores']); ?>"><?php echo h($a['fornecedores'] !== '' ? $a['fornecedores'] : '—'); ?></td>
                            <td class="cel-corta" title="<?php echo h($a['projetos']); ?>"><?php echo h($a['projetos'] !== '' ? $a['projetos'] : '—'); ?></td>
                            <td class="cel-corta" title="<?php echo h($a['compradores']); ?>"><?php echo h($a['compradores'] !== '' ? $a['compradores'] : '—'); ?></td>
                            <td class="text-end"><?php echo numeroBr($a['estoque'], 0); ?></td>
                            <td class="text-end fw-bold <?php echo $decAt ? '' : 'text-danger'; ?>">−<?php echo numeroBr($a['falta'], 0); ?></td>
                            <td class="text-center"><?php echo h($a['ruptura']->format('d/m/Y')); ?></td>
                            <td class="text-center">
                                <?php if ($decAt): ?>
                                    <span class="small"><?php echo $decAt['acao'] === 'ignorar' ? '🚫 Ignorado' : '✅ Aceito'; ?> por <strong><?php echo h($decAt['usuario'] ?: '—'); ?></strong> em <?php echo h(date('d/m/Y H:i', strtotime((string) $decAt['criado_em']))); ?></span>
                                    <form method="POST" class="d-inline m-0 ms-1">
                                        <input type="hidden" name="acao" value="atencao_desfazer">
                                        <input type="hidden" name="query_atual" value="<?php echo h($queryAtualSim); ?>">
                                        <input type="hidden" name="codigo" value="<?php echo h($a['codigo']); ?>">
                                        <input type="hidden" name="planta" value="<?php echo h($a['planta']); ?>">
                                        <input type="hidden" name="data_ruptura" value="<?php echo h($a['ruptura']->format('Y-m-d')); ?>">
                                        <input type="hidden" name="falta" value="<?php echo h((string) $a['falta']); ?>">
                                        <button type="submit" class="btn btn-link btn-sm p-0" title="Volta a pendente (a linha da Programação, se aceita, continua lá)">Desfazer</button>
                                    </form>
                                <?php elseif ($temTabelaAtencao): ?>
                                    <?php if (!empty($a['decisao_antiga'])): ?><small class="d-block text-warning" title="<?php echo h(($a['decisao_antiga']['acao'] === 'ignorar' ? 'Ignorado' : 'Aceito') . ' por ' . $a['decisao_antiga']['usuario'] . ' em ' . date('d/m/Y', strtotime((string) $a['decisao_antiga']['criado_em'])) . ' com falta ' . numeroBr($a['decisao_antiga']['falta'], 0)); ?>">situação mudou</small><?php endif; ?>
                                    <?php foreach (['atencao_aceitar' => ['✅ Aceitar', 'btn-outline-success', 'Criar na Programação ' . numeroBr($a['falta'], 0) . ' para ' . $a['ruptura']->format('d/m/Y') . '?'], 'atencao_ignorar' => ['🚫 Ignorar', 'btn-outline-secondary', '']] as $acAt => [$rotAt, $clsAt, $confAt]): ?>
                                    <form method="POST" class="d-inline m-0"<?php echo $confAt !== '' ? ' onsubmit="return confirm(' . h(json_encode($confAt)) . ');"' : ''; ?>>
                                        <input type="hidden" name="acao" value="<?php echo $acAt; ?>">
                                        <input type="hidden" name="query_atual" value="<?php echo h($queryAtualSim); ?>">
                                        <input type="hidden" name="codigo" value="<?php echo h($a['codigo']); ?>">
                                        <input type="hidden" name="planta" value="<?php echo h($a['planta']); ?>">
                                        <input type="hidden" name="data_ruptura" value="<?php echo h($a['ruptura']->format('Y-m-d')); ?>">
                                        <input type="hidden" name="falta" value="<?php echo h((string) round($a['falta'], 4)); ?>">
                                        <button type="submit" class="btn btn-sm <?php echo $clsAt; ?> py-0 px-2"><?php echo $rotAt; ?></button>
                                    </form>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </details>
        <?php endif; ?>

        <form method="POST" id="form-simulacao" action="planejamento_compras.php">
        <input type="hidden" name="query_atual" value="<?php echo h($queryAtualSim); ?>">
        <section class="table-card">
            <div class="table-toolbar">
                <div>
                    <span class="eyebrow text-primary">Calendário</span>
                    <h2>Compras necessárias nos próximos <?php echo $meses; ?> meses</h2>
                    <p><?php echo count($resultados); ?> componente(s) precisam de ação • de <?php echo h($hoje->format('d/m/Y')); ?> até <?php echo h($fimJanela->format('d/m/Y')); ?></p>
                </div>
                <div class="barra-sim">
                    <span class="small text-muted" id="contador-sel">0 marcada(s)</span>
                    <button type="submit" name="acao" value="simular" class="btn btn-success btn-sm js-precisa-sel" disabled title="Mostra as linhas marcadas em verde na Evolução geral (só pra você). Não entra na Programação.">🟢 Simular</button>
                    <button type="submit" name="acao" value="confirmar" class="btn btn-primary btn-sm js-precisa-sel" disabled title="Cria as linhas marcadas na Programação (componente, data de entrega, quantidade e planta)">✅ Confirmar na Programação</button>
                    <?php if ($totalSimuladas > 0): ?>
                        <a class="btn btn-outline-success btn-sm" href="evolucao_geral.php?simulados=1" title="Abre a Evolução geral só com os componentes simulados">🟢 Ver simulados</a>
                        <button type="submit" name="acao" value="limpar_simulacao" class="btn btn-outline-secondary btn-sm" formnovalidate title="Apaga a sua simulação">Limpar simulação (<?php echo (int) $totalSimuladas; ?>)</button>
                    <?php endif; ?>
                    <a class="btn btn-outline-primary btn-sm" href="<?php echo h(urlComPlanejamento(['exportar' => 'csv'])); ?>">Exportar CSV</a>
                </div>
            </div>

            <div class="table-responsive">
                <table class="table mrp-table align-middle mb-0 tabela-planej">
                    <colgroup>
                        <col style="width:7%">   <!-- Enviar pedido até -->
                        <col style="width:4.5%"> <!-- Planta -->
                        <col style="width:7.5%"> <!-- Código -->
                        <col style="width:10%">  <!-- Descrição -->
                        <col style="width:7.5%"> <!-- Fornecedor -->
                        <col style="width:7.5%"> <!-- Projeto -->
                        <col style="width:6%">   <!-- Comprador -->
                        <col style="width:5.5%"> <!-- Estoque -->
                        <col style="width:6%">   <!-- Dias (estoque) -->
                        <col style="width:7%">   <!-- Quantidade sugerida -->
                        <col style="width:6.5%"> <!-- Dias (programação) -->
                        <col style="width:7%">   <!-- Data de entrega -->
                        <col style="width:5%">   <!-- Seleção -->
                        <col style="width:6%">   <!-- Status -->
                        <col style="width:7%">   <!-- Evolução -->
                    </colgroup>
                    <thead>
                        <tr>
                            <th title="Urgente: hoje (data da consulta). Planejar: data de entrega − Lead Time − Transit Time">Enviar pedido até</th>
                            <th class="text-center" title="Compra calculada pelo total. Componente em 2+ plantas: uma linha por planta, com a parte da demanda de cada uma">Planta</th>
                            <th>Código</th>
                            <th>Descrição</th>
                            <th>Fornecedor</th>
                            <th>Projeto</th>
                            <th title="Da BOM">Comprador</th>
                            <th class="text-center">Estoque</th>
                            <th class="text-center" title="Quantos dias o estoque de hoje dura contra a demanda (EDI × BOM), contando a demanda em atraso">Dias (estoque)</th>
                            <th class="text-center">Quantidade sugerida</th>
                            <th class="text-center" title="Quantos dias só a compra sugerida dura contra a demanda, a partir da data de entrega (parcelas abaixo de 30 dias são juntadas com a próxima)">Dias (programação)</th>
                            <th class="text-center" title="Quando o material precisa chegar (data de necessidade)">Data de entrega</th>
                            <th class="col-sel" title="Marcar todas"><input type="checkbox" id="marcar-todas" aria-label="Marcar todas"></th>
                            <th class="text-center">Status</th>
                            <th class="text-center">Evolução</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($resultados)): ?>
                            <tr><td colspan="15" class="empty-state">Nenhuma compra necessária no período — ou nenhum componente com parâmetros cadastrados ainda.</td></tr>
                        <?php else: ?>
                            <?php $mesAtual = null; ?>
                            <?php foreach ($resultados as $r): ?>
                                <?php
                                    $mesLabel = $r['status'] === 'urgente' ? 'URGENTE' : 'Enviar pedido em ' . ucfirst($r['data_pedido']->format('m/Y'));
                                    if ($mesLabel !== $mesAtual):
                                        $mesAtual = $mesLabel;
                                ?>
                                    <tr class="mes-divisor"><td colspan="15"><?php echo h($mesLabel); ?></td></tr>
                                <?php endif; ?>
                                <tr>
                                    <?php /* Sempre mostra a data de necessidade, mesmo quando "urgente" — o badge de Status já
                                             diferencia a urgência; esconder a data aqui só tirava informação de quem olha a tela. */ ?>
                                    <td title="<?php echo $r['status'] === 'urgente' ? 'Urgente: enviar hoje' : 'Entrega − ' . (int) $r['lead_total_dias'] . ' dias (Lead Time + Transit Time)'; ?>">
                                        <strong class="<?php echo $r['status'] === 'urgente' ? 'text-danger' : ''; ?>"><?php echo h($r['data_pedido']->format('d/m/Y')); ?></strong>
                                        <?php if ($r['status'] === 'urgente'): ?><small class="d-block text-danger">enviar hoje</small><?php endif; ?>
                                    </td>
                                    <?php
                                        $tituloPlanta = 'Sem planta na BOM';
                                        if (!empty($r['planta_dividida'])) {
                                            $partesTit = [];
                                            foreach ($r['participacao_qtd'] as $plT => $qT) { $partesTit[] = $plT . ': ' . numeroBr($qT, 0); }
                                            $tituloPlanta = 'Compra calculada pelo TOTAL (' . numeroBr($r['quantidade_total'], 0) . ') e dividida pela demanda de cada planta nos próximos 12 meses — '
                                                . implode(' · ', $partesTit) . '. Ao Confirmar, vale a planta do campo da linha (dá pra trocar).';
                                        } elseif ($r['planta'] !== '') {
                                            $tituloPlanta = 'Planta da BOM';
                                        }
                                    ?>
                                    <td class="text-center" title="<?php echo h($tituloPlanta); ?>">
                                        <?php if ($r['planta'] !== ''): ?><strong><?php echo h($r['planta']); ?></strong><?php else: ?><span class="text-muted">—</span><?php endif; ?>
                                    </td>
                                    <td>
                                        <strong class="component-code"><?php echo h($r['codigo_componente']); ?></strong>
                                        <?php if (!empty($r['antigos'])): ?>
                                            <span class="badge bg-warning-subtle text-dark border d-table mt-1" title="Substitui <?php echo h(implode(', ', $r['antigos'])); ?>: o estoque e as entradas do código antigo já estão somados aqui e são consumidos primeiro">consome <?php echo h(implode(', ', $r['antigos'])); ?></span>
                                        <?php endif; ?>
                                        <?php if ($r['nota'] !== ''): ?>
                                            <span class="badge bg-light text-dark border d-table mt-1" title="<?php echo h($r['nota']); ?>">📝 <?php echo $r['defeito'] > 0 ? 'defeito −' . numeroBr($r['defeito'], 0) : 'nota'; ?></span>
                                        <?php endif; ?>
                                        <?php // Badge 🏁 só se o fim do projeto cai nos próximos 6 meses (hoje + 6 meses); o cálculo continua usando o fim sempre
                                        if (!empty($r['fim_projeto']) && $r['fim_projeto'] <= $hoje->modify('+6 months')->format('Y-m-d')): ?>
                                            <span class="badge bg-light text-dark border d-table mt-1" title="Todos os projetos deste componente terminam em <?php echo h(date('d/m/Y', strtotime($r['fim_projeto']))); ?>: não compra para depois disso">🏁 fim <?php echo h(date('d/m/y', strtotime($r['fim_projeto']))); ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td title="<?php echo h($r['descricao']); ?>"><?php echo h($r['descricao']); ?></td>
                                    <td title="<?php echo h($r['fornecedores'] ?: 'Não informado'); ?>"><?php echo h($r['fornecedores'] ?: 'Não informado'); ?></td>
                                    <?php
                                        // Muitos projetos: mostra os 2 primeiros + "… +N"; todos aparecem ao passar o mouse
                                        $listaProj = array_values(array_filter(array_map('trim', explode(',', (string) $r['projetos'])), fn($pj) => $pj !== ''));
                                        $textoProj = $listaProj ? implode(', ', array_slice($listaProj, 0, 2)) . (count($listaProj) > 2 ? ', … +' . (count($listaProj) - 2) : '') : '—';
                                    ?>
                                    <td title="<?php echo h($r['projetos'] ?: '—'); ?>" style="cursor:help"><?php echo h($textoProj); ?></td>
                                    <td title="<?php echo h($r['compradores'] ?: '—'); ?>"><?php echo h($r['compradores'] ?: '—'); ?></td>
                                    <td class="text-center"<?php if ($r['por_planta']): ?> title="Estoque da planta <?php echo h($r['planta']); ?>"<?php endif; ?>><?php echo numeroBr($r['estoque_atual'], 0); ?></td>
                                    <td class="text-center"><?php echo h(textoDiasCobertura($r['dias_estoque'])); ?></td>
                                    <td class="text-center" title="Necessidade: <?php echo numeroBr($r['quantidade_base'], 0); ?><?php if ($r['setup'] > 0): ?> + <?php echo numeroBr($r['setup'], 0); ?>% de setup<?php endif; ?><?php if ($r['ajustada_30_dias']): ?> (aumentada pra cobrir 30 dias: adiar causaria falta)<?php endif; ?><?php if ($r['atraso_nao_reposto'] > 0): ?> • ATENÇÃO: <?php echo numeroBr($r['atraso_nao_reposto'], 0); ?> de demanda em atraso NÃO foi incluída (fica negativa na Evolução)<?php endif; ?><?php if ($r['lote_origem'] === 'unit_pack'): ?> → múltiplo do unit pack (<?php echo numeroBr($r['moq'], 0); ?>, Parâmetros de Importação), mínimo <?php echo numeroBr($r['lote_minimo'], 0); ?><?php if ($r['moq_cadastrado'] > 0): ?> (MOQ <?php echo numeroBr($r['moq_cadastrado'], 0); ?>)<?php endif; ?><?php elseif ($r['moq'] > 0): ?> → arredondado pro múltiplo do MOQ (<?php echo numeroBr($r['moq'], 0); ?>)<?php endif; ?><?php if (!empty($r['planta_dividida'])): ?> • parte da planta <?php echo h($r['planta']); ?> no total de <?php echo numeroBr($r['quantidade_total'], 0); ?><?php endif; ?><?php if ($r['acima_maximo'] === 'abastecimento'): ?> • ACIMA DO MÁXIMO por abastecimento: só o Máximo deixaria faltar ou furar o Estoque Mínimo antes da próxima compra poder chegar<?php elseif ($r['acima_maximo'] === 'lote'): ?> • ACIMA DO MÁXIMO só pelo lote do fornecedor (MOQ / unit pack)<?php endif; ?>">
                                        <span class="qtd-sugerida-wrap">
                                            <span class="qtd-sugerida-num"><?php echo numeroBr($r['quantidade'], 0); ?></span>
                                            <?php if ($r['setup'] > 0): ?><span class="badge bg-light text-secondary border qtd-sugerida-badge">+<?php echo numeroBr($r['setup'], 0); ?>%</span><?php endif; ?>
                                            <?php if ($r['acima_maximo'] !== ''): ?><small class="d-block text-warning" style="font-size:.68rem" title="<?php echo $r['acima_maximo'] === 'lote' ? 'Passou do Estoque Máximo só pelo lote do fornecedor (MOQ / unit pack)' : 'Passou do Estoque Máximo pra não faltar / manter o Estoque Mínimo até a próxima compra'; ?>">↑ máx (<?php echo $r['acima_maximo'] === 'lote' ? 'lote' : 'abastec.'; ?>)</small><?php endif; ?>
                                            <?php if ($r['cbm'] !== null): ?><small class="d-block text-muted" style="font-size:.68rem" title="<?php echo h(numeroBr($r['packs'], 0) . ' pack(s) × ' . numeroBr($r['param_imp']['cbm_pack'], 4) . ' m³'); ?>"><?php echo numeroBr($r['cbm'], 2); ?> m³</small><?php endif; ?>
                                        </span>
                                    </td>
                                    <td class="text-center"><?php echo h(textoDiasCobertura($r['dias_forecast'])); ?></td>
                                    <td class="text-center">
                                        <?php echo h($r['data']->format('d/m/Y')); ?>
                                        <?php if (!empty($r['tem_janela']) && !empty($r['sem_janela'])): ?>
                                            <small class="d-block text-danger" style="font-size:.68rem" title="O fornecedor trabalha com janela, mas não existe janela possível até essa data (regra/planilha/histórico acabam antes). Confirme a data com o fornecedor.">🗓 sem janela possível</small>
                                        <?php elseif (!empty($r['tem_janela'])): ?>
                                            <?php
                                                $txtJan = 'Fornecedor com janela de entrega na planta ' . ($r['planta_janela'] ?? '');
                                                if (!empty($r['janela_ajustada']) && $r['data_sem_janela']) {
                                                    $txtJan .= ': necessidade em ' . $r['data_sem_janela']->format('d/m/Y') . ', chegada na janela de ' . $r['data']->format('d/m/Y')
                                                        . ($r['janela_direcao'] === 'depois' ? ' — ' . $r['janela_dias'] . ' dia(s) DEPOIS (não havia janela possível antes)' : ' (' . $r['janela_dias'] . ' dia(s) antes)');
                                                    if ($r['janela_descoberto'] === 'falta') { $txtJan .= '. ATENÇÃO: o saldo fica NEGATIVO até a chegada — negocie entrega fora da janela ou antecipe.'; }
                                                    elseif ($r['janela_descoberto'] === 'abaixo_minimo') { $txtJan .= '. O saldo fica abaixo do Estoque Mínimo até a chegada (sem faltar).'; }
                                                } else {
                                                    $txtJan .= ': a data já cai numa janela';
                                                }
                                                $depoisJan = !empty($r['janela_ajustada']) && $r['janela_direcao'] === 'depois';
                                            ?>
                                            <small class="d-block <?php echo $depoisJan ? ($r['janela_descoberto'] === 'falta' ? 'text-danger fw-bold' : 'text-warning') : 'text-primary'; ?>" style="font-size:.68rem" title="<?php echo h($txtJan); ?>">🗓 <?php echo $depoisJan ? 'janela +' . (int) $r['janela_dias'] . 'd' . ($r['janela_descoberto'] === 'falta' ? ' · falta' : ($r['janela_descoberto'] === 'abaixo_minimo' ? ' · abaixo mín.' : '')) : 'janela'; ?></small>
                                        <?php endif; ?>
                                    </td>
                                    <?php
                                        // Planta usada ao Confirmar: só quando é UMA planta
                                        // Planta destino: vem preenchida só quando a BOM tem UMA planta; com 2+ plantas
                                        // fica em branco pra você digitar onde vai receber (ex.: 2403)
                                        $plantaSel = strpos((string) $r['planta'], ',') === false ? (string) $r['planta'] : '';
                                        $chaveSimLinha = $r['codigo_componente'] . '|' . $plantaSel . '|' . $r['data']->format('Y-m-d');
                                        $idxSel = isset($idxSel) ? $idxSel + 1 : 0;
                                        $valorSel = $r['codigo_componente'] . '|' . $plantaSel . '|' . $r['data']->format('Y-m-d') . '|' . round((float) $r['quantidade'], 4);
                                        $jaSimulada = isset($simuladasUsuario[$chaveSimLinha]);
                                    ?>
                                    <td class="col-sel">
                                        <input type="checkbox" name="sel[<?php echo (int) $idxSel; ?>]" value="<?php echo h($valorSel); ?>" class="js-sel" aria-label="Selecionar <?php echo h($r['codigo_componente']); ?>"
                                            title="Marcar para Simular ou Confirmar">
                                        <input type="text" name="planta_dest[<?php echo (int) $idxSel; ?>]" value="<?php echo h($plantaSel); ?>" class="form-control form-control-sm mt-1 px-1 text-center input-planta-dest"
                                            placeholder="planta" maxlength="20" title="Planta onde o material vai ser recebido (usada ao Confirmar na Programação). Pode ser outra da BOM, ex.: 2403.">
                                        <?php if ($jaSimulada): ?><span class="badge badge-simulada d-block mt-1" title="Já está na sua simulação (verde na Evolução geral)">simulada</span><?php endif; ?>
                                    </td>
                                    <td class="text-center"><span class="status-badge status-<?php echo h($r['status']); ?>" <?php if ($r['estoque_seguranca_qtd'] > 0): ?>title="Estoque de segurança calculado: <?php echo numeroBr($r['estoque_seguranca_qtd'], 0); ?> unidades"<?php endif; ?>><?php echo $r['status'] === 'urgente' ? 'Urgente' : 'Planejar'; ?></span></td>
                                    <td class="text-center"><a class="btn btn-outline-primary btn-sm" href="detalhe_componente.php?codigo=<?php echo urlencode($r['codigo_componente']); ?><?php echo $r['por_planta'] ? '&amp;planta=' . urlencode($r['planta']) : ''; ?>">Ver evolução</a></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
        </form>

        <?php endif; ?>
    </main>
    <script>
        // Seleção: Marcar todas, contador e botões habilitados só com algo marcado
        (function () {
            const form = document.getElementById('form-simulacao');
            if (!form) return;
            const caixas = Array.from(form.querySelectorAll('input.js-sel'));
            const todas = document.getElementById('marcar-todas');
            const contador = document.getElementById('contador-sel');
            const atualizar = function () {
                const n = caixas.filter((c) => c.checked).length;
                contador.textContent = n + ' marcada(s)';
                form.querySelectorAll('.js-precisa-sel').forEach((b) => { b.disabled = n === 0; });
                caixas.forEach((c) => c.closest('tr').classList.toggle('linha-marcada', c.checked));
                if (todas) { todas.checked = n > 0 && n === caixas.length; todas.indeterminate = n > 0 && n < caixas.length; }
            };
            caixas.forEach((c) => c.addEventListener('change', atualizar));
            // Enter na planta não envia o formulário; digitar a planta já marca a linha
            form.querySelectorAll('.input-planta-dest').forEach((inp) => {
                inp.addEventListener('keydown', (ev) => { if (ev.key === 'Enter') ev.preventDefault(); });
                inp.addEventListener('input', () => {
                    const cx = inp.parentElement.querySelector('input.js-sel');
                    if (cx && inp.value.trim() !== '' && !cx.checked) { cx.checked = true; atualizar(); }
                });
            });
            if (todas) todas.addEventListener('change', () => { caixas.forEach((c) => { c.checked = todas.checked; }); atualizar(); });
            form.addEventListener('submit', function (e) {
                const acao = e.submitter ? e.submitter.value : '';
                const n = caixas.filter((c) => c.checked).length;
                const msg = {
                    simular: 'Simular ' + n + ' linha(s)? Elas aparecem em verde na Evolução geral (só pra você) e NÃO entram na Programação.',
                    confirmar: 'Criar ' + n + ' linha(s) na Programação com a data de entrega, a quantidade e a planta do Planejamento?',
                    limpar_simulacao: 'Apagar toda a sua simulação?'
                }[acao];
                if (acao === 'confirmar') {
                    const semPlanta = caixas.filter((c) => c.checked && !c.parentElement.querySelector('.input-planta-dest').value.trim()).length;
                    if (semPlanta > 0) { alert(semPlanta + ' linha(s) marcada(s) sem planta. Digite a planta onde vai receber (embaixo da caixinha) antes de confirmar.'); e.preventDefault(); return; }
                }
                if (msg && !confirm(msg)) e.preventDefault();
            });
            atualizar();
        })();
    </script>
</body>
</html>
