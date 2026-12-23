<?php
// importacao/follow.php
//
// Listagem geral de rastreio logístico (follow) — mostra TUDO, pendente e já
// integrado ao MRP, diferente do confirmar_entrega.php (que só mostra pendências).
// Layout segue o mesmo padrão visual das telas do MRP: cabeçalho com gradiente,
// barra de busca/filtro, tabela paginada.
require_once 'conexao.php';
require_once __DIR__ . '/auth_importacao.php'; // exige login (o mesmo do MRP)

function h(mixed $valor): string
{
    return htmlspecialchars((string) $valor, ENT_QUOTES, 'UTF-8');
}

function numeroBr($valor, int $decimais = 0): string
{
    return $valor === null ? '—' : number_format((float) $valor, $decimais, ',', '.');
}

function dataBr(?string $data): string
{
    if ($data === null || $data === '') {
        return '—';
    }
    $obj = DateTimeImmutable::createFromFormat('!Y-m-d', $data);
    return $obj ? $obj->format('d/m/Y') : $data;
}

// Aceita dd/mm/aaaa (o que o usuário digita) ou aaaa-mm-dd (formato nativo do
// <input type="date">). Devolve sempre aaaa-mm-dd (formato que o banco espera).
function parseDataFollow(string $valor): ?string
{
    $valor = trim($valor);
    if ($valor === '') {
        return null;
    }
    foreach (['Y-m-d', 'd/m/Y'] as $formato) {
        $obj = DateTimeImmutable::createFromFormat('!' . $formato, $valor);
        if ($obj !== false) {
            return $obj->format('Y-m-d');
        }
    }
    return null;
}

// Condição nunca é digitada — é sempre calculada comparando HOJE (data da
// consulta) com a data prevista. O que importa é quanto tempo já passou
// desde a data esperada (hoje − prevista), não o contrário:
//   - hoje ainda não chegou na prevista (ou é o próprio dia dela)  -> "Em tempo"
//   - hoje já passou da prevista, até 7 dias depois                -> "Atenção"
//   - hoje já passou da prevista há mais de 7 dias                 -> "Atrasado"
//   - sem data prevista cadastrada                                 -> sem condição (—)
// "hoje" nunca é fixo — é sempre a data em que a página é carregada, então a
// classificação de cada linha desliza sozinha conforme os dias passam.
function calcularCondicaoFollow(?string $prevista): ?string
{
    if ($prevista === null || $prevista === '') {
        return null;
    }
    $dataPrevista = DateTimeImmutable::createFromFormat('!Y-m-d', $prevista);
    if (!$dataPrevista) {
        return null;
    }
    $hoje = new DateTimeImmutable('today');
    // Positivo quando hoje é DEPOIS da prevista (atrasado); negativo/zero quando
    // hoje ainda não chegou (ou é igual) na prevista.
    $diasAtraso = (int) $dataPrevista->diff($hoje)->format('%r%a');

    if ($diasAtraso <= 0) {
        return 'em tempo';
    }
    if ($diasAtraso <= 7) {
        return 'atencao';
    }
    return 'atrasado';
}

$mensagens = [];

// ---------- Edição inline (duplo clique) ----------
// Identifica a linha por "id". Campos calculados (condição) ou que vêm de
// outra tabela (componente, status ligado ao processo) não entram aqui.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'ajax_editar_campo') {
    header('Content-Type: application/json; charset=UTF-8');

    $id = (int) ($_POST['id'] ?? 0);
    $campo = (string) ($_POST['campo'] ?? '');
    $valor = trim((string) ($_POST['valor'] ?? ''));

    // Agente: o valor continua guardado em processos.ffw (não mudou de lugar no
    // banco). Editar aqui grava o FFW em TODAS as linhas daquele processo.
    if ($id > 0 && $campo === 'agente') {
        try {
            $stmtProc = mysqli_prepare($conn, "SELECT processo FROM follow WHERE id = ?");
            mysqli_stmt_bind_param($stmtProc, 'i', $id);
            mysqli_stmt_execute($stmtProc);
            $linhaProc = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtProc));
            mysqli_stmt_close($stmtProc);
            if (!$linhaProc) {
                echo json_encode(['ok' => false, 'erro' => 'Embarque não encontrado.']);
                exit;
            }
            $agenteSalvo = $valor === '' ? null : $valor;
            $stmtAg = mysqli_prepare($conn, "UPDATE processos SET ffw = ? WHERE UPPER(TRIM(processo)) = UPPER(TRIM(?))");
            mysqli_stmt_bind_param($stmtAg, 'ss', $agenteSalvo, $linhaProc['processo']);
            mysqli_stmt_execute($stmtAg);
            mysqli_stmt_close($stmtAg);
        } catch (Throwable $erroAgente) {
            echo json_encode(['ok' => false, 'erro' => 'Não foi possível salvar: ' . $erroAgente->getMessage()]);
            exit;
        }
        echo json_encode(['ok' => true, 'exibido' => $agenteSalvo ?? '—']);
        exit;
    }

    // Tipo (ex.: 40 HC): continua guardado em processos.tipo, igual ao Agente.
    // Editar aqui grava o Tipo em TODAS as linhas daquele processo.
    if ($id > 0 && $campo === 'tipo') {
        try {
            $stmtProc = mysqli_prepare($conn, "SELECT processo FROM follow WHERE id = ?");
            mysqli_stmt_bind_param($stmtProc, 'i', $id);
            mysqli_stmt_execute($stmtProc);
            $linhaProc = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtProc));
            mysqli_stmt_close($stmtProc);
            if (!$linhaProc) {
                echo json_encode(['ok' => false, 'erro' => 'Embarque não encontrado.']);
                exit;
            }
            $tipoSalvo = $valor === '' ? null : $valor;
            $stmtTp = mysqli_prepare($conn, "UPDATE processos SET tipo = ? WHERE UPPER(TRIM(processo)) = UPPER(TRIM(?))");
            mysqli_stmt_bind_param($stmtTp, 'ss', $tipoSalvo, $linhaProc['processo']);
            mysqli_stmt_execute($stmtTp);
            mysqli_stmt_close($stmtTp);
        } catch (Throwable $erroTipo) {
            echo json_encode(['ok' => false, 'erro' => 'Não foi possível salvar: ' . $erroTipo->getMessage()]);
            exit;
        }
        echo json_encode(['ok' => true, 'exibido' => $tipoSalvo ?? '—']);
        exit;
    }

    $camposTexto = ['origem', 'destino', 'armador', 'trk', 'requerente', 'obs'];
    // ETA e Prevista NÃO entram mais aqui — viraram sempre calculadas (mesma
    // fórmula do cadastro manual: ETA = ETD + Transit dias, Prevista = ETA +
    // 7 dias) e travadas contra edição direta por duplo clique.
    $camposData = ['pickup', 'etd', 'efetiva'];
    $camposNumero = ['ft_dias', 'transit_dias'];

    if ($id <= 0 || (!in_array($campo, $camposTexto, true) && !in_array($campo, $camposData, true) && !in_array($campo, $camposNumero, true))) {
        echo json_encode(['ok' => false, 'erro' => 'Requisição inválida.']);
        exit;
    }

    if (in_array($campo, $camposData, true)) {
        $valorSalvo = $valor === '' ? null : parseDataFollow($valor);
        if ($valor !== '' && $valorSalvo === null) {
            echo json_encode(['ok' => false, 'erro' => 'Data inválida. Use dd/mm/aaaa.']);
            exit;
        }
        $exibido = dataBr($valorSalvo);
    } elseif (in_array($campo, $camposNumero, true)) {
        if ($valor === '') {
            $valorSalvo = null;
        } elseif (ctype_digit($valor)) {
            $valorSalvo = (int) $valor;
        } else {
            echo json_encode(['ok' => false, 'erro' => 'Use um número inteiro de dias.']);
            exit;
        }
        $exibido = $valorSalvo === null ? '—' : (string) $valorSalvo;
    } else {
        $valorSalvo = $valor === '' ? null : $valor;
        $exibido = $valorSalvo ?? '—';
    }

    // Erro do banco volta como mensagem (em vez de quebrar a resposta e aparecer
    // só "Erro de conexão ao salvar" na tela, sem dizer o motivo).
    try {
        $stmt = mysqli_prepare($conn, "UPDATE follow SET `$campo` = ? WHERE id = ?");
        mysqli_stmt_bind_param($stmt, 'si', $valorSalvo, $id);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
    } catch (Throwable $erroSalvar) {
        error_log('Follow: erro ao salvar ' . $campo . ': ' . $erroSalvar->getMessage());
        echo json_encode(['ok' => false, 'erro' => 'Não foi possível salvar: ' . $erroSalvar->getMessage()]);
        exit;
    }

    $resposta = ['ok' => true, 'exibido' => $exibido];

    // ETD ou Transit mudaram -> ETA e Prevista têm que ser recalculadas e
    // regravadas no banco (não só mostradas na tela), pra ficarem certas
    // mesmo depois de um F5. Mesma fórmula do cadastro manual.
    if ($campo === 'etd' || $campo === 'transit_dias') {
        $stmtLinha = mysqli_prepare($conn, "SELECT etd, transit_dias FROM follow WHERE id = ?");
        mysqli_stmt_bind_param($stmtLinha, 'i', $id);
        mysqli_stmt_execute($stmtLinha);
        $linhaAtualDatas = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtLinha));
        mysqli_stmt_close($stmtLinha);

        $novaEta = null;
        $novaPrevista = null;
        if (!empty($linhaAtualDatas['etd'])) {
            $dataEtd = DateTimeImmutable::createFromFormat('!Y-m-d', $linhaAtualDatas['etd']);
            if ($dataEtd) {
                $transitAtual = (int) ($linhaAtualDatas['transit_dias'] ?? 0);
                $dataEta = $dataEtd->modify("+{$transitAtual} days");
                $novaEta = $dataEta->format('Y-m-d');
                $novaPrevista = $dataEta->modify('+7 days')->format('Y-m-d');
            }
        }

        $stmtRecalcula = mysqli_prepare($conn, "UPDATE follow SET eta = ?, prevista = ? WHERE id = ?");
        mysqli_stmt_bind_param($stmtRecalcula, 'ssi', $novaEta, $novaPrevista, $id);
        mysqli_stmt_execute($stmtRecalcula);
        mysqli_stmt_close($stmtRecalcula);

        $resposta['etaRecalculada'] = dataBr($novaEta);
        $resposta['previstaRecalculada'] = dataBr($novaPrevista);
    }

    echo json_encode($resposta);
    exit;
}

// ---------- Trocar o processo do embarque (duplo clique na coluna Processo) ----------
//  - código que JÁ EXISTE em Processos: só este embarque passa pra esse processo
//    (corrige embarque lançado no processo errado). Bloqueia se o processo de
//    destino já tiver outro embarque em aberto (1 por processo).
//  - código que NÃO existe: renomeia o processo inteiro — Processos, Follow,
//    Pagamento e Comparativos (igual à troca em Processos). Bloqueia se o
//    processo tiver linha finalizada.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'ajax_trocar_processo') {
    header('Content-Type: application/json; charset=UTF-8');
    $idT = (int) ($_POST['id'] ?? 0);
    $novoT = mb_strtoupper(trim((string) ($_POST['valor'] ?? '')), 'UTF-8');
    $stmtT = mysqli_prepare($conn, "SELECT processo, status FROM follow WHERE id = ?");
    mysqli_stmt_bind_param($stmtT, 'i', $idT);
    mysqli_stmt_execute($stmtT);
    $linhaT = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtT));
    mysqli_stmt_close($stmtT);
    if (!$linhaT) {
        echo json_encode(['ok' => false, 'erro' => 'Embarque não encontrado.']);
        exit;
    }
    $atualT = trim((string) $linhaT['processo']);
    $atualUpT = mb_strtoupper($atualT, 'UTF-8');
    if ($novoT === '' || $novoT === $atualUpT) {
        echo json_encode(['ok' => true, 'sem_mudanca' => true, 'exibido' => $atualT]);
        exit;
    }
    // O código novo já existe em Processos?
    $stmtE = mysqli_prepare($conn, "SELECT TRIM(processo) AS processo FROM processos WHERE UPPER(TRIM(processo)) = ? LIMIT 1");
    mysqli_stmt_bind_param($stmtE, 's', $novoT);
    mysqli_stmt_execute($stmtE);
    $existeT = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtE));
    mysqli_stmt_close($stmtE);
    try {
        if ($existeT) {
            $destinoT = (string) $existeT['processo'];
            $stmtD = mysqli_prepare($conn, "SELECT COUNT(*) AS n FROM follow WHERE UPPER(TRIM(processo)) = ? AND COALESCE(status, 'aberto') <> 'fechado' AND id <> ?");
            mysqli_stmt_bind_param($stmtD, 'si', $novoT, $idT);
            mysqli_stmt_execute($stmtD);
            $abertoD = (int) (mysqli_fetch_assoc(mysqli_stmt_get_result($stmtD))['n'] ?? 0);
            mysqli_stmt_close($stmtD);
            if ($abertoD > 0) {
                echo json_encode(['ok' => false, 'erro' => "O processo $destinoT já tem um embarque em aberto no Follow (1 por processo)."]);
                exit;
            }
            $stmtU = mysqli_prepare($conn, "UPDATE follow SET processo = ? WHERE id = ?");
            mysqli_stmt_bind_param($stmtU, 'si', $destinoT, $idT);
            mysqli_stmt_execute($stmtU);
            mysqli_stmt_close($stmtU);
            echo json_encode(['ok' => true, 'exibido' => $destinoT, 'msg' => "Embarque passou para o processo $destinoT."]);
            exit;
        }
        // Não existe: renomeia o processo inteiro
        $stmtF = mysqli_prepare($conn, "SELECT SUM(CASE WHEN LOWER(TRIM(COALESCE(status, ''))) = 'finalizado' THEN 1 ELSE 0 END) AS fin FROM processos WHERE UPPER(TRIM(processo)) = ?");
        mysqli_stmt_bind_param($stmtF, 's', $atualUpT);
        mysqli_stmt_execute($stmtF);
        $finT = (int) (mysqli_fetch_assoc(mysqli_stmt_get_result($stmtF))['fin'] ?? 0);
        mysqli_stmt_close($stmtF);
        if ($finT > 0) {
            echo json_encode(['ok' => false, 'erro' => "O processo $atualT tem linha finalizada em Processos — o código não pode mais ser trocado."]);
            exit;
        }
        mysqli_begin_transaction($conn);
        foreach (['processos', 'follow', 'pagamento', 'comparativos'] as $tabT) {
            try {
                $stmtR = mysqli_prepare($conn, "UPDATE `$tabT` SET processo = ? WHERE UPPER(TRIM(processo)) = ?");
                mysqli_stmt_bind_param($stmtR, 'ss', $novoT, $atualUpT);
                mysqli_stmt_execute($stmtR);
                mysqli_stmt_close($stmtR);
            } catch (Throwable $eTab) {
                if (in_array($tabT, ['processos', 'follow'], true)) { throw $eTab; }
                error_log("Trocar processo em $tabT: " . $eTab->getMessage()); // tabela opcional
            }
        }
        mysqli_commit($conn);
        echo json_encode(['ok' => true, 'exibido' => $novoT, 'msg' => "Processo $atualT renomeado para $novoT (Processos, Follow e Pagamento)."]);
    } catch (Throwable $eT) {
        @mysqli_rollback($conn);
        echo json_encode(['ok' => false, 'erro' => 'Não foi possível trocar o processo: ' . $eT->getMessage()]);
    }
    exit;
}

// ---------- Exclusão via AJAX ----------
// Mesma exclusão de baixo, só que sem reload — devolve JSON e o JS remove a
// linha na hora, mantendo a posição de rolagem da página (não precisa de
// reload nem de restaurar scroll via sessionStorage).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'ajax_excluir_follow') {
    header('Content-Type: application/json; charset=UTF-8');
    $idExcluir = (int) ($_POST['id_excluir'] ?? 0);
    if ($idExcluir <= 0) {
        echo json_encode(['ok' => false, 'erro' => 'Registro inválido.']);
        exit;
    }
    $stmtExcluir = mysqli_prepare($conn, "DELETE FROM follow WHERE id = ?");
    mysqli_stmt_bind_param($stmtExcluir, 'i', $idExcluir);
    mysqli_stmt_execute($stmtExcluir);
    $linhasAfetadas = mysqli_stmt_affected_rows($stmtExcluir);
    mysqli_stmt_close($stmtExcluir);
    echo json_encode(['ok' => $linhasAfetadas > 0]);
    exit;
}

// ---------- Exclusão (fallback sem JS) ----------
// Remove só da tabela follow — não mexe em processos, pagamento, nem no
// estoque do MRP (mesmo que esse embarque já tivesse sido integrado antes,
// o histórico que já foi gravado no MRP permanece intacto).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'excluir_follow') {
    $idExcluir = (int) ($_POST['id_excluir'] ?? 0);
    if ($idExcluir > 0) {
        $stmtExcluir = mysqli_prepare($conn, "DELETE FROM follow WHERE id = ?");
        mysqli_stmt_bind_param($stmtExcluir, 'i', $idExcluir);
        mysqli_stmt_execute($stmtExcluir);
        mysqli_stmt_close($stmtExcluir);
    }
    $paginaVolta = (int) ($_POST['pagina_atual'] ?? 1);
    $buscaVolta = (string) ($_POST['busca_atual'] ?? '');
    $statusFiltroVolta = (string) ($_POST['status_atual'] ?? 'aberto');
    $condicaoFiltroVolta = (string) ($_POST['condicao_atual'] ?? 'todos');
    header('Location: follow.php?pagina=' . $paginaVolta . '&busca=' . urlencode($buscaVolta) . '&status=' . urlencode($statusFiltroVolta) . '&condicao=' . urlencode($condicaoFiltroVolta) . '&fornecedor=' . urlencode((string) ($_POST['fornecedor_atual'] ?? '')) . '&categoria=' . urlencode((string) ($_POST['categoria_atual'] ?? '')) . '&excluido=1');
    exit;
}

// ---------- Cadastro manual de embarque ----------
// Só permite vincular a um processo JÁ EXISTENTE em "processos" — não dá pra
// criar um Follow "solto". O componente/descrição NUNCA são digitados aqui:
// são sempre puxados ao vivo da tabela processos (por isso nem aparecem como
// campo de formulário — só como preview, via JS, e reconferidos no servidor).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'cadastro_manual_follow') {
    $processoEscolhido = trim($_POST['processo_manual'] ?? '');

    if ($processoEscolhido === '') {
        $mensagens[] = '❌ Digite um processo já cadastrado em Processos.';
    } else {
        // O processo agora é DIGITADO (sem diferenciar maiúscula/minúscula):
        // procura em Processos e usa o código exatamente como está cadastrado lá.
        $stmtCheck = mysqli_prepare($conn, "SELECT TRIM(processo) AS processo FROM processos WHERE UPPER(TRIM(processo)) = UPPER(?) LIMIT 1");
        mysqli_stmt_bind_param($stmtCheck, 's', $processoEscolhido);
        mysqli_stmt_execute($stmtCheck);
        $linhaCheck = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtCheck));
        mysqli_stmt_close($stmtCheck);
        $existeProcesso = (bool) $linhaCheck;
        if ($existeProcesso) {
            $processoEscolhido = (string) $linhaCheck['processo'];
        }

        // Trava contra duplicar: "processos" tem uma linha por componente
        // dentro do mesmo processo, mas o Follow deve ter só 1 linha por
        // processo (independente de quantos componentes ele tenha). Aqui
        // barra um segundo cadastro manual pro mesmo processo enquanto o
        // primeiro ainda estiver em aberto (só depois de "fechado" — ou seja,
        // já confirmado em confirmar_entrega.php — é que faria sentido um
        // novo embarque para o mesmo processo, ex.: reposição).
        $stmtDuplicado = mysqli_prepare($conn, "SELECT COUNT(*) AS total FROM follow WHERE processo = ? AND status <> 'fechado'");
        mysqli_stmt_bind_param($stmtDuplicado, 's', $processoEscolhido);
        mysqli_stmt_execute($stmtDuplicado);
        $jaTemEmAberto = (int) mysqli_fetch_assoc(mysqli_stmt_get_result($stmtDuplicado))['total'] > 0;
        mysqli_stmt_close($stmtDuplicado);

        if (!$existeProcesso) {
            $mensagens[] = "❌ O processo \"$processoEscolhido\" não existe em Processos. Cadastre ele lá primeiro.";
        } elseif ($jaTemEmAberto) {
            $mensagens[] = "❌ O processo \"$processoEscolhido\" já tem um embarque em aberto no Follow — 1 processo por linha. Edite o embarque existente em vez de cadastrar outro.";
        } else {
            $stmt = mysqli_prepare($conn, "
                INSERT INTO follow (processo, origem, destino, transit_dias, ft_dias, armador, trk, pickup, etd, eta, prevista, efetiva, requerente, status)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $origem = trim($_POST['origem_manual'] ?? '') ?: null;
            $destino = trim($_POST['destino_manual'] ?? '') ?: null;
            $transitDias = trim($_POST['transit_dias_manual'] ?? '');
            $transitDias = $transitDias !== '' ? (int) $transitDias : null;
            $ftDias = trim($_POST['ft_dias_manual'] ?? '');
            $ftDias = $ftDias !== '' ? (int) $ftDias : null;
            $armador = trim($_POST['armador_manual'] ?? '') ?: null;
            $trk = trim($_POST['trk_manual'] ?? '') ?: null;
            $pickup = parseDataFollow($_POST['pickup_manual'] ?? '');
            $etd = parseDataFollow($_POST['etd_manual'] ?? '');
            $eta = parseDataFollow($_POST['eta_manual'] ?? '');
            $prevista = parseDataFollow($_POST['prevista_manual'] ?? '');
            $efetiva = parseDataFollow($_POST['efetiva_manual'] ?? '');
            $requerente = trim($_POST['requerente_manual'] ?? '') ?: null;
            // Condição não é mais digitada — sempre calculada a partir da data
            // prevista (ver calcularCondicaoFollow), então nem entra no INSERT.
            // Status não é mais digitado — todo embarque novo nasce "aberto".
            // Só vira "fechado" quando confirmado na tela confirmar_entrega.php
            // (que também alimenta o estoque do MRP nesse momento).
            $status = 'aberto';

            mysqli_stmt_bind_param(
                $stmt, 'sssiisssssssss',
                $processoEscolhido, $origem, $destino, $transitDias, $ftDias, $armador, $trk,
                $pickup, $etd, $eta, $prevista, $efetiva, $requerente, $status
            );
            if (mysqli_stmt_execute($stmt)) {
                $mensagens[] = "✅ Embarque do processo \"$processoEscolhido\" cadastrado.";
                // Agente preenchido → grava no FFW de todas as linhas do processo.
                // Em branco → mantém o FFW que já estava cadastrado.
                $agenteManual = trim($_POST['agente_manual'] ?? '');
                if ($agenteManual !== '') {
                    $stmtAg = mysqli_prepare($conn, "UPDATE processos SET ffw = ? WHERE UPPER(TRIM(processo)) = UPPER(TRIM(?))");
                    mysqli_stmt_bind_param($stmtAg, 'ss', $agenteManual, $processoEscolhido);
                    mysqli_stmt_execute($stmtAg);
                    mysqli_stmt_close($stmtAg);
                }
                // Tipo preenchido → grava em todas as linhas do processo (em branco mantém o atual)
                $tipoManual = trim($_POST['tipo_manual'] ?? '');
                if ($tipoManual !== '') {
                    $stmtTp = mysqli_prepare($conn, "UPDATE processos SET tipo = ? WHERE UPPER(TRIM(processo)) = UPPER(TRIM(?))");
                    mysqli_stmt_bind_param($stmtTp, 'ss', $tipoManual, $processoEscolhido);
                    mysqli_stmt_execute($stmtTp);
                    mysqli_stmt_close($stmtTp);
                }
            } else {
                $mensagens[] = '❌ Erro ao cadastrar: ' . mysqli_stmt_error($stmt);
            }
            mysqli_stmt_close($stmt);
        }
    }
}

// Lista de processos existentes, pra popular o <select> do cadastro manual —
// já traz componente/descrição junto, pro preview automático via JS. "processos"
// tem uma linha por componente dentro do mesmo processo (igual explicado na
// consulta do Follow mais abaixo), então agrupa por processo aqui também —
// senão o mesmo processo aparecia repetido no <select>, uma vez pra cada
// componente cadastrado nele.
// "codigo_componente"/"descricao" aqui já vêm resumidos (só o primeiro + contagem),
// pra caber na linha do <select> — um processo com muitos componentes gerava uma
// lista gigante e quebrava o layout do dropdown. O preview ao lado (que tem mais
// espaço, é um campo de texto normal) mostra a lista completa, guardada à parte
// em "todos_componentes"/"todas_descricoes".
$processosDisponiveis = [];
$resProcessos = mysqli_query($conn, "
    SELECT processo,
        MIN(NULLIF(TRIM(codigo_componente), '')) AS codigo_componente,
        COUNT(DISTINCT NULLIF(TRIM(codigo_componente), '')) AS total_componentes,
        GROUP_CONCAT(DISTINCT NULLIF(TRIM(codigo_componente), '') ORDER BY codigo_componente SEPARATOR ', ') AS todos_componentes,
        GROUP_CONCAT(DISTINCT NULLIF(TRIM(descricao), '') ORDER BY descricao SEPARATOR ', ') AS todas_descricoes,
        GROUP_CONCAT(DISTINCT NULLIF(TRIM(ffw), '') SEPARATOR ', ') AS agente_atual,
        GROUP_CONCAT(DISTINCT NULLIF(TRIM(tipo), '') SEPARATOR ', ') AS tipo_atual
    FROM processos
    GROUP BY processo
    ORDER BY processo
");
while ($linhaProc = mysqli_fetch_assoc($resProcessos)) {
    $processosDisponiveis[] = $linhaProc;
}

$porPagina = 50;
$pagina = isset($_GET['pagina']) ? max(1, (int) $_GET['pagina']) : 1;
$offset = ($pagina - 1) * $porPagina;

$busca = isset($_GET['busca']) ? trim($_GET['busca']) : '';
// Padrão ao entrar na tela: só embarques EM ABERTO (não fechados e cujo
// processo não está cancelado) — inclui "Aguardando confirmação".
$filtroStatus = isset($_GET['status']) ? trim($_GET['status']) : 'aberto'; // aberto | todos | pendente | integrado
$filtroCondicao = isset($_GET['condicao']) ? trim($_GET['condicao']) : 'todos'; // todos | em_tempo | atencao | atrasado
// Categoria vem de Processos (tooling / project / other...)
// Sem diferenciar maiúscula/minúscula: "Release", "release" e "RELEASE" viram uma opção só (RELEASE)
$filtroCategoria = mb_strtoupper(trim($_GET['categoria'] ?? ''), 'UTF-8');
$categoriasDisponiveis = [];
$resCategorias = mysqli_query($conn, "SELECT DISTINCT UPPER(TRIM(categoria)) AS categoria FROM processos WHERE categoria IS NOT NULL AND TRIM(categoria) <> '' ORDER BY 1");
if ($resCategorias) {
    while ($l = mysqli_fetch_assoc($resCategorias)) { $categoriasDisponiveis[] = $l['categoria']; }
}
// Ordem da lista: pela Prevista (o filtro de Mês/Data foi trocado pelo de Fornecedor)
$filtroMesBase = 'prevista';

// Filtro de Fornecedor (vem de Processos — um processo pode ter mais de um)
$filtroFornecedor = trim($_GET['fornecedor'] ?? '');
$fornecedoresDisponiveis = [];
$resFornecedores = mysqli_query($conn, "SELECT DISTINCT TRIM(fornecedor) AS fornecedor FROM processos WHERE fornecedor IS NOT NULL AND TRIM(fornecedor) <> '' ORDER BY fornecedor");
if ($resFornecedores) {
    while ($l = mysqli_fetch_assoc($resFornecedores)) { $fornecedoresDisponiveis[] = $l['fornecedor']; }
}

// Agente = FFW (agente de carga) cadastrado em Processos pro processo
$sqlAgente = "(SELECT GROUP_CONCAT(DISTINCT NULLIF(TRIM(pag.ffw), '') SEPARATOR ', ') FROM processos pag WHERE pag.processo = f.processo)";
// Tipo (ex.: 40 HC) = coluna tipo de Processos (o dado continua lá, só é mostrado/editado aqui)
$sqlTipo = "(SELECT GROUP_CONCAT(DISTINCT NULLIF(TRIM(ptp.tipo), '') SEPARATOR ', ') FROM processos ptp WHERE ptp.processo = f.processo)";

$condicoes = [];
$params = [];
$tipos = '';

if ($busca !== '') {
    // Sem diferenciar maiúscula/minúscula (LOWER dos dois lados); inclui o Agente (FFW)
    $condicoes[] = "(LOWER(f.processo) LIKE ? OR LOWER(COALESCE(f.trk, '')) LIKE ? OR LOWER(COALESCE(f.armador, '')) LIKE ?
        OR LOWER(COALESCE(f.requerente, '')) LIKE ?
        OR EXISTS (SELECT 1 FROM processos pb WHERE pb.processo = f.processo AND LOWER(COALESCE(pb.ffw, '')) LIKE ?))";
    $like = '%' . mb_strtolower($busca, 'UTF-8') . '%';
    array_push($params, $like, $like, $like, $like, $like);
    $tipos .= 'sssss';
}
if ($filtroStatus === 'aberto') {
    $condicoes[] = "COALESCE(f.status, 'aberto') <> 'fechado'
        AND COALESCE(LOWER(TRIM((SELECT status FROM processos WHERE processo = f.processo LIMIT 1))), 'aberto') <> 'cancelado'";
} elseif ($filtroStatus === 'pendente') {
    $condicoes[] = "f.integrado_mrp = 0";
} elseif ($filtroStatus === 'integrado') {
    $condicoes[] = "f.integrado_mrp = 1";
}
// Mesma regra de calcularCondicaoFollow(), só que em SQL, pra poder filtrar
// antes da paginação. DATEDIFF(CURDATE(), prevista) = hoje − prevista =
// quantos dias já passaram da data esperada (positivo = atrasado).
if ($filtroCondicao === 'em_tempo') {
    $condicoes[] = "f.prevista IS NOT NULL AND DATEDIFF(CURDATE(), f.prevista) <= 0";
} elseif ($filtroCondicao === 'atencao') {
    $condicoes[] = "f.prevista IS NOT NULL AND DATEDIFF(CURDATE(), f.prevista) BETWEEN 1 AND 7";
} elseif ($filtroCondicao === 'atrasado') {
    $condicoes[] = "f.prevista IS NOT NULL AND DATEDIFF(CURDATE(), f.prevista) > 7";
}

if ($filtroCategoria !== '') {
    $condicoes[] = "EXISTS (SELECT 1 FROM processos pcat WHERE pcat.processo = f.processo AND UPPER(TRIM(pcat.categoria)) = ?)";
    $params[] = $filtroCategoria;
    $tipos .= 's';
}

if ($filtroFornecedor !== '') {
    $condicoes[] = "EXISTS (SELECT 1 FROM processos pforn WHERE pforn.processo = f.processo AND TRIM(pforn.fornecedor) = ?)";
    $params[] = $filtroFornecedor;
    $tipos .= 's';
}

$where = !empty($condicoes) ? ('WHERE ' . implode(' AND ', $condicoes)) : '';

// Ordem: da data mais antiga (no topo) pra mais recente (no fim). Usa a data
// escolhida no filtro "Data" (Prevista por padrão); se o embarque não tiver
// essa data, usa a primeira que tiver (Prevista, ETA, ETD, Efetiva, Pickup).
// Embarques sem nenhuma data vão pro final.
$ordemData = "COALESCE(f.`$filtroMesBase`, f.prevista, f.eta, f.etd, f.efetiva, f.pickup)";

// ---------- Exportar CSV (mesmos filtros da tela, todas as páginas) ----------
if (($_GET['exportar'] ?? '') === 'csv') {
    $stmtExp = mysqli_prepare($conn, "
        SELECT f.*,
            (SELECT status FROM processos WHERE processo = f.processo LIMIT 1) AS status_processo,
            $sqlAgente AS agente,
            $sqlTipo AS tipo,
            (SELECT MAX(categoria) FROM processos WHERE processo = f.processo) AS categoria_processo
        FROM follow f
        $where
        ORDER BY $ordemData IS NULL, $ordemData ASC, f.criado_em ASC
    ");
    if (!empty($params)) {
        mysqli_stmt_bind_param($stmtExp, $tipos, ...$params);
    }
    mysqli_stmt_execute($stmtExp);
    $resExp = mysqli_stmt_get_result($stmtExp);

    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="follow-' . date('Y-m-d-His') . '.csv"');
    echo "\xEF\xBB\xBF";
    $saida = fopen('php://output', 'w');
    fputcsv($saida, ['Status', 'Process', 'Agent', 'Transit (days)', 'ETD', 'ETA BR', 'Forecast (YAPP)', 'Remarks', 'Category'], ';', '"', '');
    // Datas no formato americano (mm/dd/yyyy)
    $dataCsv = fn($d) => ($d === null || $d === '' || substr((string) $d, 0, 10) === '0000-00-00') ? '' : date('m/d/Y', strtotime((string) $d));
    // Remarks: traduz as frases mais comuns da OBS pro inglês (o resto fica como foi digitado)
    $traduzirObs = function (string $t): string {
        $mapa = [
            '/\baguardando\s+confirma[cç][aã]o\s+de\s+chegada\b/iu' => 'Awaiting arrival confirmation',
            '/\bchegada\s+confirmada\b/iu' => 'Arrival confirmed',
            '/\baguardando\s+(nf|nota\s+fiscal)\b/iu' => 'Awaiting invoice (Nota Fiscal)',
            '/\baguardando\s+embarque\b/iu' => 'Awaiting shipment',
            '/\baguardando\s+(coleta|retirada|pick\s*up)\b/iu' => 'Awaiting pickup',
            '/\baguardando\s+retorno\s+d[oae]s?\b/iu' => 'awaiting feedback from',
            '/\baguardando\s+retorno\b/iu' => 'awaiting feedback',
            '/\bdesembara[cç]o(\s+aduaneiro)?\b/iu' => 'Customs clearance',
            '/\bem\s+tr[aâ]nsito\b/iu' => 'In transit',
            '/\bem\s+cota[cç][aã]o\b/iu' => 'Under quotation',
            '/\bem\s+produ[cç][aã]o\b/iu' => 'In production',
            '/\bno\s+mar\b/iu' => 'On sea',
            '/\bentregue\b/iu' => 'Delivered',
            '/\bchegou\b/iu' => 'Arrived',
            '/\baguardando\b/iu' => 'Awaiting',
        ];
        return trim((string) preg_replace(array_keys($mapa), array_values($mapa), $t));
    };
    while ($r = mysqli_fetch_assoc($resExp)) {
        // Mesmas regras de Status da tabela, em inglês
        $statusFollowCsv = $r['status'] ?: 'aberto';
        $temEfetivaCsv = !empty($r['efetiva']);
        if (strtolower(trim((string) ($r['status_processo'] ?? ''))) === 'cancelado') {
            $statusCsv = 'Cancelled';
        } elseif ($statusFollowCsv === 'fechado') {
            $statusCsv = 'Closed';
        } elseif ($temEfetivaCsv) {
            $statusCsv = 'Awaiting confirmation';
        } else {
            $statusCsv = 'Open';
        }
        // Category: tooling = TOOLING; project/other/release = COMPONENT
        $categoriaCsv = strtolower(trim((string) ($r['categoria_processo'] ?? ''))) === 'tooling' ? 'TOOLING' : 'COMPONENT';
        fputcsv($saida, [
            $statusCsv, $r['processo'], $r['agente'] ?? '', $r['transit_dias'] ?? '',
            $dataCsv($r['etd'] ?? null), $dataCsv($r['prevista'] ?? null), $dataCsv($r['efetiva'] ?? null),
            $traduzirObs((string) ($r['obs'] ?? '')), $categoriaCsv,
        ], ';', '"', '');
    }
    fclose($saida);
    exit;
}

// Total pra paginação
$sqlTotal = "SELECT COUNT(*) AS total FROM follow f $where";
$stmtTotal = mysqli_prepare($conn, $sqlTotal);
if (!empty($params)) {
    mysqli_stmt_bind_param($stmtTotal, $tipos, ...$params);
}
mysqli_stmt_execute($stmtTotal);
$total = (int) mysqli_fetch_assoc(mysqli_stmt_get_result($stmtTotal))['total'];
mysqli_stmt_close($stmtTotal);
$totalPaginas = max(1, (int) ceil($total / $porPagina));

// Total de pendentes, pra mostrar no cabeçalho independente do filtro aplicado
$totalPendentes = (int) mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) AS total FROM follow WHERE integrado_mrp = 0"))['total'];

// Subconsulta em vez de LEFT JOIN: "processos" tem uma linha por
// componente/item dentro do mesmo processo (um processo pode ter vários
// componentes), então um JOIN direto duplicava cada linha do Follow uma vez
// pra cada componente cadastrado naquele processo. O toggle de status em
// processos.php atualiza TODAS as linhas daquele processo de uma vez (UPDATE
// ... WHERE processo = ?), então todas elas sempre têm o mesmo status — por
// isso um LIMIT 1 aqui já garante um valor único e correto por processo.
$sql = "
    SELECT f.*,
        (SELECT status FROM processos WHERE processo = f.processo LIMIT 1) AS status_processo,
        $sqlAgente AS agente,
        $sqlTipo AS tipo
    FROM follow f
    $where
    ORDER BY $ordemData IS NULL, $ordemData ASC, f.criado_em ASC
    LIMIT ? OFFSET ?
";
$stmt = mysqli_prepare($conn, $sql);
if (!empty($params)) {
    mysqli_stmt_bind_param($stmt, $tipos . 'ii', ...array_merge($params, [$porPagina, $offset]));
} else {
    mysqli_stmt_bind_param($stmt, 'ii', $porPagina, $offset);
}
mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);

$rows = [];
while ($row = mysqli_fetch_assoc($result)) {
    $rows[] = $row;
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Follow | Controle de Importação</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="assets/dashboard.css" rel="stylesheet">
    <style>
        /* Larguras fixas só nesta tabela — mesma causa/solução do "buraco" já
           corrigido em confirmar_entrega.php: sem isso, o navegador redistribui
           o espaço sobrante conforme o texto de cada linha muda (Origem,
           Destino, Armador, Requerente são texto livre de tamanho variável),
           desencaixando as colunas de uma linha pra outra. Travando aqui (sem
           mexer no dashboard.css, compartilhado com Processos/Pagamento/
           Confirmar entrega) cada coluna fica com largura previsível e só
           Requerente absorve o espaço que sobra. */
        /* Mesma largura de Processos (o dashboard.css trava em 1780px) */
        .dashboard-container { max-width: 98vw; }
        .table-follow { table-layout: fixed; }
        .table-follow th:nth-child(1), .table-follow td:nth-child(1) { width: 150px; }
        .table-follow th:nth-child(2), .table-follow td:nth-child(2) { width: 150px; }
        .table-follow th:nth-child(3), .table-follow td:nth-child(3) { width: 120px; }
        .table-follow th:nth-child(4), .table-follow td:nth-child(4) { width: 120px; }
        .table-follow th:nth-child(5), .table-follow td:nth-child(5) { width: 130px; }
        .table-follow th:nth-child(6), .table-follow td:nth-child(6) { width: 150px; } /* Agente */
        .table-follow th:nth-child(7), .table-follow td:nth-child(7) { width: 90px; } /* Tipo */
        .table-follow th:nth-child(8), .table-follow td:nth-child(8) { width: 140px; }
        .table-follow th:nth-child(9), .table-follow td:nth-child(9) { width: 90px; }
        .table-follow th:nth-child(10), .table-follow td:nth-child(10) { width: 90px; }
        .table-follow th:nth-child(11), .table-follow td:nth-child(11) { width: 100px; } /* Pickup */
        .table-follow th:nth-child(12), .table-follow td:nth-child(12) { width: 100px; }
        .table-follow th:nth-child(13), .table-follow td:nth-child(13) { width: 100px; }
        .table-follow th:nth-child(14), .table-follow td:nth-child(14) { width: 100px; }
        .table-follow th:nth-child(15), .table-follow td:nth-child(15) { width: 100px; }
        .table-follow th:nth-child(16), .table-follow td:nth-child(16) { width: 160px; }
        .table-follow th:nth-child(17), .table-follow td:nth-child(17) { width: 130px; }
        .table-follow th:nth-child(18), .table-follow td:nth-child(18) { width: 220px; } /* OBS */
        .table-follow th:nth-child(19), .table-follow td:nth-child(19) { width: 80px; }
        .table-follow td.celula-processo { cursor: cell; }
        .table-follow td.celula-processo:hover { background: #eef4fb; box-shadow: inset 0 0 0 1px #b9d3ef; }
        .table-follow td.col-obs { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        /* tudo centralizado: conteúdo alinhado com o cabeçalho */
        .table-follow th, .table-follow td { text-align: center !important; vertical-align: middle; }
        .table-follow td.celula-editavel input { text-align: center; }
        .table-follow td.celula-editavel {
            overflow-wrap: break-word;
        }
        /* Mesmo ajuste feito em confirmar_entrega.php: sem isso, o navegador
           usa vertical-align: baseline por padrão, então células com texto
           quebrando em duas linhas alinham diferente das que têm texto numa
           linha só, dando a impressão de linha "desencaixada". */
        .table-follow td, .table-follow th { vertical-align: middle; }
    </style>
</head>
<body>
    <header class="topbar">
        <div class="container-fluid dashboard-container d-flex flex-wrap align-items-center justify-content-between gap-3">
            <div>
                <span class="eyebrow">Controle de Importação • Rastreio logístico</span>
                <h1>Follow</h1>
                <p class="mb-0">IAP - Importação Avançada em Planilhas</p>
            </div>
            <nav class="d-flex flex-wrap gap-2" aria-label="Ações do sistema">
                <a class="btn btn-light btn-sm" href="follow.php">Follow</a>
                <a class="btn btn-outline-light btn-sm" href="processos.php">Processos</a>
                <a class="btn btn-outline-light btn-sm" href="pagamento.php">Pagamento</a>
                <a class="btn btn-outline-light btn-sm" href="confirmar_entrega.php">Confirmar entrega</a>
                <a class="btn btn-outline-light btn-sm" href="comparativos.php">Comparativos</a>
                <a class="btn btn-outline-light btn-sm" href="documentos.php" title="Commercial Invoice + Packing List">📄 CI / PL</a>
                <a class="btn btn-outline-light btn-sm" href="release.php">🚚 Release</a>
                <a class="btn btn-outline-light btn-sm" href="parametros_importacao.php">⚙️ Parâmetros</a>
            </nav>
        </div>
    </header>

    <main class="container-fluid dashboard-container py-4">

        <?php if (isset($_GET['excluido'])): ?>
            <div class="alert alert-success">✅ Embarque excluído do Follow.</div>
        <?php endif; ?>

        <?php if (!empty($mensagens)): ?>
            <div class="alert alert-info">
                <?php foreach ($mensagens as $msg): ?>
                    <div><?php echo h($msg); ?></div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <section class="filter-panel mb-4">
            <details>
                <summary class="fw-bold" style="cursor:pointer;">➕ Novo embarque (cadastro manual)</summary>
                <form method="POST" class="row g-3 mt-3">
                    <input type="hidden" name="acao" value="cadastro_manual_follow">

                    <div class="col-md-4">
                        <label class="form-label">Processo *</label>
                        <input type="text" name="processo_manual" id="processo_manual" class="form-control" required autocomplete="off"
                               list="lista-processos-follow" placeholder="Digite o processo (ex.: y26a1p0027)" oninput="atualizarPreviewProcesso()">
                        <datalist id="lista-processos-follow">
                            <?php foreach ($processosDisponiveis as $p): ?><option value="<?php echo h($p['processo']); ?>"><?php endforeach; ?>
                        </datalist>
                        <small class="text-muted" id="processo_manual_aviso"></small>
                        <?php if (empty($processosDisponiveis)): ?>
                            <small class="text-danger">Nenhum processo cadastrado ainda — <a href="processos.php">cadastre um processo primeiro</a>.</small>
                        <?php endif; ?>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">Componente (puxado do processo)</label>
                        <input type="text" id="preview_componente" class="form-control" disabled placeholder="—">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">Descrição (puxado do processo)</label>
                        <input type="text" id="preview_descricao" class="form-control" disabled placeholder="—">
                    </div>

                    <div class="col-12"><hr class="my-1"></div>

                    <div class="col-md-3">
                        <label class="form-label">Origem</label>
                        <input type="text" name="origem_manual" class="form-control">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label">Destino</label>
                        <input type="text" name="destino_manual" class="form-control">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label">FT (dias)</label>
                        <input type="text" name="ft_dias_manual" class="form-control">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label" title="Transit time (dias)">TT</label>
                        <input type="text" name="transit_dias_manual" id="transit_dias_manual" class="form-control" oninput="calcularDatasFollow()">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label">Armador</label>
                        <input type="text" name="armador_manual" class="form-control">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label">Agente <small class="text-muted">(em branco mantém o atual)</small></label>
                        <input type="text" name="agente_manual" id="agente_manual" class="form-control">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label">Tipo <small class="text-muted">(em branco mantém o atual)</small></label>
                        <input type="text" name="tipo_manual" id="tipo_manual" class="form-control" placeholder="Ex.: 40 HC">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label">Rastreio (TRK)</label>
                        <input type="text" name="trk_manual" class="form-control">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label">Requerente</label>
                        <input type="text" name="requerente_manual" class="form-control">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label">Pickup</label>
                        <input type="text" name="pickup_manual" class="form-control" placeholder="dd/mm/aaaa">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label">ETD</label>
                        <input type="text" name="etd_manual" id="etd_manual" class="form-control" placeholder="dd/mm/aaaa" oninput="calcularDatasFollow()">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label">ETA <small class="text-muted">(ETD + TT)</small></label>
                        <input type="text" id="eta_manual_display" class="form-control" readonly placeholder="—">
                        <input type="hidden" name="eta_manual" id="eta_manual">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label">Prevista <small class="text-muted">(ETA + 7d)</small></label>
                        <input type="text" id="prevista_manual_display" class="form-control" readonly placeholder="—">
                        <input type="hidden" name="prevista_manual" id="prevista_manual">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label">Efetiva <small class="text-muted">(só quando chegar)</small></label>
                        <input type="text" name="efetiva_manual" class="form-control" placeholder="dd/mm/aaaa">
                    </div>

                    <div class="col-md-2">
                        <button type="submit" class="btn btn-primary w-100">Salvar</button>
                    </div>
                </form>
            </details>
        </section>

        <section class="filter-panel mb-4">
            <div class="section-heading">
                <div>
                    <span class="eyebrow text-primary">Filtros</span>
                    <h2>Buscar embarques</h2>
                </div>
            </div>
            <form method="GET" class="row g-3 align-items-end">
                <div class="col-md-3">
                    <label class="form-label">Processo, rastreio, armador, agente ou requerente</label>
                    <input type="text" name="busca" class="form-control" value="<?php echo h($busca); ?>" placeholder="Ex.: yp0000, msc ou agente">
                </div>
                <div class="col-md-2">
                    <label class="form-label">Status</label>
                    <select name="status" class="form-select">
                        <option value="aberto" <?php echo $filtroStatus === 'aberto' ? 'selected' : ''; ?>>Em aberto</option>
                        <option value="todos" <?php echo $filtroStatus === 'todos' ? 'selected' : ''; ?>>Todos</option>
                        <option value="pendente" <?php echo $filtroStatus === 'pendente' ? 'selected' : ''; ?>>Pendentes de integração</option>
                        <option value="integrado" <?php echo $filtroStatus === 'integrado' ? 'selected' : ''; ?>>Já integrados ao MRP</option>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label">Condição</label>
                    <select name="condicao" class="form-select">
                        <option value="todos" <?php echo $filtroCondicao === 'todos' ? 'selected' : ''; ?>>Todas</option>
                        <option value="em_tempo" <?php echo $filtroCondicao === 'em_tempo' ? 'selected' : ''; ?>>Em tempo</option>
                        <option value="atencao" <?php echo $filtroCondicao === 'atencao' ? 'selected' : ''; ?>>Atenção</option>
                        <option value="atrasado" <?php echo $filtroCondicao === 'atrasado' ? 'selected' : ''; ?>>Atrasado</option>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label">Categoria</label>
                    <select name="categoria" class="form-select">
                        <option value="">Todas</option>
                        <?php foreach ($categoriasDisponiveis as $cat): ?>
                            <option value="<?php echo h($cat); ?>" <?php echo $filtroCategoria === $cat ? 'selected' : ''; ?>><?php echo h($cat); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label">Fornecedor</label>
                    <select name="fornecedor" class="form-select" onchange="this.form.submit()">
                        <option value="">Todos</option>
                        <?php foreach ($fornecedoresDisponiveis as $forn): ?>
                            <option value="<?php echo h($forn); ?>" <?php echo $filtroFornecedor === $forn ? 'selected' : ''; ?>><?php echo h($forn); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3 d-flex gap-2">
                    <button type="submit" class="btn btn-primary w-100">Buscar</button>
                    <a href="follow.php?status=todos" class="btn btn-outline-secondary">Limpar</a>
                    <a href="?<?php echo h(http_build_query(['busca' => $busca, 'status' => $filtroStatus, 'condicao' => $filtroCondicao, 'categoria' => $filtroCategoria, 'fornecedor' => $filtroFornecedor, 'exportar' => 'csv'])); ?>" class="btn btn-outline-primary text-nowrap" title="Exporta tudo o que está filtrado (todas as páginas)">Exportar CSV</a>
                </div>
            </form>
        </section>

        <section class="table-card">
            <div class="table-toolbar">
                <div>
                    <span class="eyebrow text-primary">Resultado</span>
                    <h2>Embarques</h2>
                    <p id="contador-embarques"><?php echo numeroBr($total); ?> encontrado(s)</p>
                </div>
            </div>
            <div class="table-responsive">
                <table class="table mrp-table table-follow mb-0" style="min-width: 2230px;">
                    <thead>
                        <tr>
                            <th>Status</th>
                            <th>Processo</th>
                            <th>Origem</th>
                            <th>Destino</th>
                            <th>Armador</th>
                            <th title="Agente de carga (FFW) — duplo clique para editar">Agente</th>
                            <th title="Tipo (ex.: 40 HC) — duplo clique para editar; grava em todas as linhas do processo">Tipo</th>
                            <th>Rastreio (TRK)</th>
                            <th>FT (dias)</th>
                            <th title="Transit time (dias)">TT</th>
                            <th title="Data de coleta no fornecedor — duplo clique para editar">Pickup</th>
                            <th>ETD</th>
                            <th>ETA</th>
                            <th>Prevista</th>
                            <th>Efetiva</th>
                            <th>Requerente</th>
                            <th>Condição</th>
                            <th>OBS</th>
                            <th>Excluir</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($rows)): ?>
                            <tr><td colspan="19" class="empty-state">Nenhum embarque encontrado.</td></tr>
                        <?php else: ?>
                            <?php foreach ($rows as $r): ?>
                                <?php
                                    $id = (int) $r['id'];
                                    $statusFollow = $r['status'] ?: 'aberto';
                                    $temEfetivaFollow = !empty($r['efetiva']);
                                    // Status unificado: se o processo estiver cancelado, isso
                                    // SOBREPÕE o status do follow (mesmo que já estivesse fechado).
                                    // O follow só vira "fechado" quando alguém clica em Confirmar
                                    // em confirmar_entrega.php (isso é o que grava a Programação
                                    // no MRP) — preencher a Efetiva aqui no Follow é só o primeiro
                                    // passo, ainda pendente dessa confirmação. Por isso, com
                                    // Efetiva já preenchida mas ainda não fechado, mostra
                                    // "Aguardando confirmação" em vez do genérico "Aberto" — é
                                    // exatamente a janela que confirmar_entrega.php espera pra
                                    // liberar o botão "Confirmar" daquela tela.
                                    $statusProcessoValor = strtolower(trim((string) ($r['status_processo'] ?? 'aberto')));
                                    if ($statusProcessoValor === 'cancelado') {
                                        $statusTexto = 'Cancelado'; $statusClasseUnificada = 'status-critico';
                                    } elseif ($statusFollow === 'fechado') {
                                        $statusTexto = 'Fechado'; $statusClasseUnificada = 'status-ok';
                                    } elseif ($temEfetivaFollow) {
                                        $statusTexto = 'Aguardando confirmação'; $statusClasseUnificada = 'status-atencao';
                                    } else {
                                        $statusTexto = 'Aberto'; $statusClasseUnificada = 'status-atencao';
                                    }
                                    // Condição só faz sentido enquanto o embarque ainda está em
                                    // trânsito (comparando hoje com a data prevista). Assim que a
                                    // Efetiva é preenchida, a entrega já aconteceu de verdade —
                                    // mesmo que a confirmação formal em confirmar_entrega.php (que
                                    // fecha o follow e lança no MRP) ainda não tenha sido feita —
                                    // então a condição já vira "Finalizada" em vez de continuar
                                    // calculando em tempo/atenção/atrasado a partir da prevista.
                                    if ($statusFollow === 'fechado' || $temEfetivaFollow) {
                                        $condicaoClasse = 'status-ok';
                                        $condicaoTexto = 'Finalizada';
                                    } else {
                                        $condicaoCalc = calcularCondicaoFollow($r['prevista']);
                                        $condicaoClasse = ['em tempo' => 'status-ok', 'atencao' => 'status-atencao', 'atrasado' => 'status-critico'][$condicaoCalc] ?? 'status-sem_demanda';
                                        $condicaoTexto = ['em tempo' => 'Em tempo', 'atencao' => 'Atenção', 'atrasado' => 'Atrasado'][$condicaoCalc] ?? '—';
                                    }
                                ?>
                                <tr>
                                    <td>
                                        <span class="status-badge <?php echo $statusClasseUnificada; ?>" title="<?php echo $statusProcessoValor === 'cancelado' ? 'Processo cancelado em Processos' : ($statusFollow === 'fechado' ? 'Fechado e integrado ao MRP em ' . h($r['integrado_em'] ?? '') : 'Fecha automaticamente ao confirmar a entrega'); ?>"><?php echo h($statusTexto); ?></span>
                                    </td>
                                    <td class="celula-processo" data-id="<?php echo $id; ?>" title="Duplo clique para trocar o processo"><span class="component-code"><?php echo h($r['processo']); ?></span></td>
                                    <td class="celula-editavel" data-id="<?php echo $id; ?>" data-campo="origem" data-valor-bruto="<?php echo h($r['origem'] ?? ''); ?>"><?php echo h($r['origem'] ?: '—'); ?></td>
                                    <td class="celula-editavel" data-id="<?php echo $id; ?>" data-campo="destino" data-valor-bruto="<?php echo h($r['destino'] ?? ''); ?>"><?php echo h($r['destino'] ?: '—'); ?></td>
                                    <td class="celula-editavel" data-id="<?php echo $id; ?>" data-campo="armador" data-valor-bruto="<?php echo h($r['armador'] ?? ''); ?>"><?php echo h($r['armador'] ?: '—'); ?></td>
                                    <td class="celula-editavel" data-id="<?php echo $id; ?>" data-campo="agente" data-valor-bruto="<?php echo h($r['agente'] ?? ''); ?>" title="Duplo clique para editar — grava em todas as linhas do processo"><?php echo h(($r['agente'] ?? '') !== '' ? $r['agente'] : '—'); ?></td>
                                    <td class="celula-editavel" data-id="<?php echo $id; ?>" data-campo="tipo" data-valor-bruto="<?php echo h($r['tipo'] ?? ''); ?>" title="Duplo clique para editar — grava em todas as linhas do processo"><?php echo h(($r['tipo'] ?? '') !== '' ? $r['tipo'] : '—'); ?></td>
                                    <td class="celula-editavel" data-id="<?php echo $id; ?>" data-campo="trk" data-valor-bruto="<?php echo h($r['trk'] ?? ''); ?>"><?php echo h($r['trk'] ?: '—'); ?></td>
                                    <td class="celula-editavel text-end" data-id="<?php echo $id; ?>" data-campo="ft_dias" data-valor-bruto="<?php echo $r['ft_dias'] !== null ? h((string) $r['ft_dias']) : ''; ?>"><?php echo $r['ft_dias'] !== null ? h((string) $r['ft_dias']) : '—'; ?></td>
                                    <td class="celula-editavel text-end" data-id="<?php echo $id; ?>" data-campo="transit_dias" data-valor-bruto="<?php echo $r['transit_dias'] !== null ? h((string) $r['transit_dias']) : ''; ?>"><?php echo $r['transit_dias'] !== null ? h((string) $r['transit_dias']) : '—'; ?></td>
                                    <td class="celula-editavel" data-id="<?php echo $id; ?>" data-campo="pickup" data-valor-bruto="<?php echo !empty($r['pickup']) ? h(dataBr($r['pickup'])) : ''; ?>"><?php echo dataBr($r['pickup'] ?? null); ?></td>
                                    <td class="celula-editavel" data-id="<?php echo $id; ?>" data-campo="etd" data-valor-bruto="<?php echo $r['etd'] ? h(dataBr($r['etd'])) : ''; ?>"><?php echo dataBr($r['etd']); ?></td>
                                    <td class="col-eta text-muted" title="Calculado automaticamente: ETD + TT (dias) — edite o ETD ou o TT pra mudar isso"><?php echo dataBr($r['eta']); ?></td>
                                    <td class="col-prevista text-muted" title="Calculado automaticamente: ETA + 7 dias — edite o ETD ou o TT pra mudar isso"><?php echo dataBr($r['prevista']); ?></td>
                                    <td class="celula-editavel" data-id="<?php echo $id; ?>" data-campo="efetiva" data-valor-bruto="<?php echo $r['efetiva'] ? h(dataBr($r['efetiva'])) : ''; ?>"><?php echo dataBr($r['efetiva']); ?></td>
                                    <td class="celula-editavel" data-id="<?php echo $id; ?>" data-campo="requerente" data-valor-bruto="<?php echo h($r['requerente'] ?? ''); ?>"><?php echo h($r['requerente'] ?: '—'); ?></td>
                                    <td><span class="status-badge <?php echo $condicaoClasse; ?>"><?php echo h($condicaoTexto); ?></span></td>
                                    <td class="celula-editavel col-obs" data-id="<?php echo $id; ?>" data-campo="obs" data-valor-bruto="<?php echo h($r['obs'] ?? ''); ?>" title="<?php echo h($r['obs'] ?? ''); ?>"><?php echo h(($r['obs'] ?? '') !== '' ? $r['obs'] : '—'); ?></td>
                                    <td>
                                        <form method="POST" class="m-0 form-excluir-follow">
                                            <input type="hidden" name="acao" value="excluir_follow">
                                            <input type="hidden" name="id_excluir" value="<?php echo $id; ?>">
                                            <input type="hidden" name="pagina_atual" value="<?php echo $pagina; ?>">
                                            <input type="hidden" name="busca_atual" value="<?php echo h($busca); ?>">
                                            <input type="hidden" name="status_atual" value="<?php echo h($filtroStatus); ?>">
                                            <input type="hidden" name="condicao_atual" value="<?php echo h($filtroCondicao); ?>">
                                            <input type="hidden" name="fornecedor_atual" value="<?php echo h($filtroFornecedor); ?>">
                                            <input type="hidden" name="categoria_atual" value="<?php echo h($filtroCategoria); ?>">
                                            <button type="submit" class="btn btn-outline-danger btn-sm" title="Excluir do Follow">✕</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <?php if ($totalPaginas > 1): ?>
                <div class="pagination-bar">
                    <span>Página <?php echo $pagina; ?> de <?php echo $totalPaginas; ?></span>
                    <nav>
                        <ul class="pagination pagination-sm mb-0">
                            <?php for ($p = 1; $p <= $totalPaginas; $p++): ?>
                                <li class="page-item <?php echo $p === $pagina ? 'active' : ''; ?>">
                                    <a class="page-link" href="?pagina=<?php echo $p; ?>&busca=<?php echo urlencode($busca); ?>&status=<?php echo urlencode($filtroStatus); ?>&condicao=<?php echo urlencode($filtroCondicao); ?>&fornecedor=<?php echo urlencode($filtroFornecedor); ?>&categoria=<?php echo urlencode($filtroCategoria); ?>"><?php echo $p; ?></a>
                                </li>
                            <?php endfor; ?>
                        </ul>
                    </nav>
                </div>
            <?php endif; ?>
        </section>

        <footer class="dashboard-footer">Controle de Importação — site independente do MRP, integração via processo controlado.</footer>
    </main>
    <script>
        // Ao escolher um processo no <select>, mostra o componente/descrição
        // que já estão cadastrados nele — não precisa (nem dá) pra redigitar.
        // Processo digitado (sem diferenciar maiúscula/minúscula) → mostra o
        // componente/descrição cadastrados nele em Processos.
        const PROCESSOS_FOLLOW = <?php
            $mapaProcFollow = [];
            foreach ($processosDisponiveis as $p) {
                $mapaProcFollow[mb_strtoupper(trim((string) $p['processo']), 'UTF-8')] = ['c' => (string) ($p['todos_componentes'] ?? ''), 'd' => (string) ($p['todas_descricoes'] ?? ''), 'a' => (string) ($p['agente_atual'] ?? ''), 't' => (string) ($p['tipo_atual'] ?? '')];
            }
            echo json_encode($mapaProcFollow, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
        ?>;
        function atualizarPreviewProcesso() {
            const digitado = document.getElementById('processo_manual').value.trim().toUpperCase();
            const achado = PROCESSOS_FOLLOW[digitado];
            document.getElementById('preview_componente').value = achado ? (achado.c || '—') : '—';
            document.getElementById('preview_descricao').value = achado ? (achado.d || '—') : '—';
            // Mostra o agente que já está cadastrado (só como dica, não preenche)
            document.getElementById('agente_manual').placeholder = achado && achado.a ? 'Atual: ' + achado.a : '';
            document.getElementById('tipo_manual').placeholder = achado && achado.t ? 'Atual: ' + achado.t : 'Ex.: 40 HC';
            document.getElementById('processo_manual_aviso').textContent =
                digitado === '' ? '' : (achado ? '✓ processo encontrado' : 'processo não encontrado em Processos');
        }

        function formatarDataBrJs(iso) {
            const [y, m, d] = iso.split('-');
            return `${d}/${m}/${y}`;
        }

        // Converte texto "dd/mm/aaaa" num objeto Date. Devolve null se não
        // reconhecer o formato (campo vazio, incompleto, ou ainda sendo digitado).
        function parseDataBrJs(texto) {
            const partes = String(texto || '').trim().split('/');
            if (partes.length !== 3) return null;
            const [d, m, a] = partes.map(p => parseInt(p, 10));
            if (!d || !m || !a || String(a).length !== 4) return null;
            const data = new Date(a, m - 1, d);
            // Confere que a data existe de verdade (ex.: rejeita 31/02/2026)
            if (data.getFullYear() !== a || data.getMonth() !== m - 1 || data.getDate() !== d) return null;
            return data;
        }

        // ETA = ETD + Transit (dias). Prevista = ETA + 7 dias. Os dois são
        // sempre calculados — nunca digitados diretamente pelo usuário.
        function calcularDatasFollow() {
            const etdTexto = document.getElementById('etd_manual').value; // dd/mm/aaaa
            const transitValor = parseInt(document.getElementById('transit_dias_manual').value, 10) || 0;

            const campoEtaOculto = document.getElementById('eta_manual');
            const campoEtaVisivel = document.getElementById('eta_manual_display');
            const campoPrevistaOculto = document.getElementById('prevista_manual');
            const campoPrevistaVisivel = document.getElementById('prevista_manual_display');

            const etdData = parseDataBrJs(etdTexto);
            if (!etdData) {
                campoEtaOculto.value = '';
                campoEtaVisivel.value = '';
                campoPrevistaOculto.value = '';
                campoPrevistaVisivel.value = '';
                return;
            }

            const etaData = new Date(etdData);
            etaData.setDate(etaData.getDate() + transitValor);
            const etaIso = etaData.toISOString().slice(0, 10);
            campoEtaOculto.value = etaIso;
            campoEtaVisivel.value = formatarDataBrJs(etaIso);

            const previstaData = new Date(etaData);
            previstaData.setDate(previstaData.getDate() + 7);
            const previstaIso = previstaData.toISOString().slice(0, 10);
            campoPrevistaOculto.value = previstaIso;
            campoPrevistaVisivel.value = formatarDataBrJs(previstaIso);
        }
    </script>
    <script>
        window.INLINE_EDIT_ENDPOINT = 'follow.php';
        window.INLINE_EDIT_ACAO = 'ajax_editar_campo';
    </script>
    <script src="assets/inline-edit.js"></script>
    <script>
        // ETA e Prevista não são mais editáveis por duplo clique — são sempre
        // recalculadas (o servidor já regrava as duas no banco, ver
        // ajax_editar_campo). Aqui só atualiza as duas células na tela na
        // hora, sem precisar recarregar a página, refazendo a mesma conta em
        // JS (ETA = ETD + Transit dias, Prevista = ETA + 7 dias) a partir do
        // valor que acabou de ser salvo na própria linha.
        document.addEventListener('inline-edit:salvo', function (evento) {
            const campo = evento.detail && evento.detail.campo;
            if (campo !== 'etd' && campo !== 'transit_dias') return;
            const linha = evento.target.closest('tr');
            if (!linha) return;
            const celEtd = linha.querySelector('[data-campo="etd"]');
            const celTransit = linha.querySelector('[data-campo="transit_dias"]');
            const celEta = linha.querySelector('.col-eta');
            const celPrevista = linha.querySelector('.col-prevista');
            if (!celEtd || !celTransit || !celEta || !celPrevista) return;

            const etdData = parseDataBrJs(celEtd.dataset.valorBruto);
            if (!etdData) {
                celEta.textContent = '—';
                celPrevista.textContent = '—';
                return;
            }
            const transitValor = parseInt(celTransit.dataset.valorBruto, 10) || 0;

            const etaData = new Date(etdData);
            etaData.setDate(etaData.getDate() + transitValor);
            celEta.textContent = formatarDataBrJs(etaData.toISOString().slice(0, 10));

            const previstaData = new Date(etaData);
            previstaData.setDate(previstaData.getDate() + 7);
            celPrevista.textContent = formatarDataBrJs(previstaData.toISOString().slice(0, 10));
        });
    </script>
    <script>
        // Duplo clique na coluna Processo: troca o processo do embarque.
        // Código que já existe em Processos = só este embarque muda de processo;
        // código novo = renomeia o processo inteiro (Processos, Follow, Pagamento).
        const PROCESSOS_EXISTENTES = new Set(Object.keys(PROCESSOS_FOLLOW));
        document.addEventListener('dblclick', function (e) {
            const celula = e.target.closest('.table-follow td.celula-processo');
            if (!celula || celula.querySelector('input')) return;
            const span = celula.querySelector('.component-code');
            const antigo = (span ? span.textContent : '').trim();
            const htmlOriginal = celula.innerHTML;
            const input = document.createElement('input');
            input.type = 'text';
            input.value = antigo;
            input.className = 'form-control form-control-sm';
            input.setAttribute('list', 'lista-processos-follow');
            celula.innerHTML = '';
            celula.appendChild(input);
            input.focus();
            input.select();
            let resolvido = false;
            const voltar = () => { celula.innerHTML = htmlOriginal; };
            const salvar = () => {
                if (resolvido) return;
                resolvido = true;
                const novo = input.value.trim().toUpperCase();
                if (!novo || novo === antigo.toUpperCase()) { voltar(); return; }
                const msg = PROCESSOS_EXISTENTES.has(novo)
                    ? 'Passar este embarque do processo ' + antigo + ' para o processo ' + novo + ' (que já existe em Processos)?'
                    : 'O processo ' + novo + ' não existe — RENOMEAR o processo ' + antigo + ' para ' + novo + '?\n\nVale para Processos (todas as linhas), Follow e Pagamento.';
                if (!confirm(msg)) { voltar(); return; }
                input.disabled = true;
                fetch('follow.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: new URLSearchParams({ acao: 'ajax_trocar_processo', id: celula.dataset.id, valor: novo }).toString(),
                })
                    .then((r) => r.json())
                    .then((json) => {
                        if (!json.ok) { voltar(); alert(json.erro || 'Não foi possível trocar o processo.'); return; }
                        // Agente, Tipo e Status vêm do processo: recarrega mantendo a posição
                        sessionStorage.setItem('follow_scroll', String(window.scrollY));
                        location.reload();
                    })
                    .catch(() => { voltar(); alert('Erro de conexão. Tente de novo.'); });
            };
            input.addEventListener('blur', salvar);
            input.addEventListener('keydown', (ev) => {
                if (ev.key === 'Enter') { ev.preventDefault(); input.blur(); }
                else if (ev.key === 'Escape') { ev.preventDefault(); resolvido = true; voltar(); }
            });
        });
        window.addEventListener('DOMContentLoaded', function () {
            const s = sessionStorage.getItem('follow_scroll');
            if (s !== null) { window.scrollTo(0, parseInt(s, 10) || 0); sessionStorage.removeItem('follow_scroll'); }
        });
    </script>
    <script>
        // Exclusão via AJAX: em vez de recarregar a página (o que perdia a
        // posição de rolagem), remove só a linha na hora, mantendo tudo o
        // resto do jeito que estava — filtros, página, e principalmente onde
        // o usuário estava olhando na tabela.
        document.addEventListener('submit', function (evento) {
            const formulario = evento.target;
            if (!formulario.matches('.form-excluir-follow')) {
                return;
            }
            evento.preventDefault();

            if (!confirm('Excluir este embarque do Follow? Isso não afeta o Processo nem o estoque do MRP.')) {
                return;
            }

            const idExcluir = formulario.querySelector('[name="id_excluir"]').value;
            const botao = formulario.querySelector('button[type="submit"]');
            if (botao) { botao.disabled = true; }

            fetch(window.INLINE_EDIT_ENDPOINT, {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: 'acao=ajax_excluir_follow&id_excluir=' + encodeURIComponent(idExcluir)
            })
                .then((resposta) => resposta.json())
                .then((dados) => {
                    if (!dados.ok) {
                        alert(dados.erro || 'Não foi possível excluir esse embarque.');
                        if (botao) { botao.disabled = false; }
                        return;
                    }
                    const linha = formulario.closest('tr');
                    if (linha) { linha.remove(); }

                    const contador = document.getElementById('contador-embarques');
                    if (contador) {
                        const numeroAtual = parseInt(contador.textContent.replace(/\D/g, ''), 10) || 0;
                        contador.textContent = Math.max(0, numeroAtual - 1) + ' encontrado(s)';
                    }
                })
                .catch(() => {
                    alert('Erro de conexão ao excluir. Tente novamente.');
                    if (botao) { botao.disabled = false; }
                });
        });
    </script>
</body>
</html>
