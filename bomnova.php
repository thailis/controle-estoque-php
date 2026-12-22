<?php
require_once 'conexao.php';
require_once __DIR__ . '/mrp_calculo.php'; // normalizarPlantaMrp(): mesma tradução de planta do EDI

require_once 'auth.php';
exigirLogin();
// Evita timeout do PHP em importações grandes; a lentidão real é de rede até o banco,
// não do processamento em si, então aumentamos a margem de segurança.
set_time_limit(300);

// Interpreta números em formato BR: "1.400" = 1400 (milhar), "1.234,56" = 1234.56.
// Sem isso, um consumo gravado como "1.400" seria lido depois como 1,4 na hora do
// cálculo (o banco interpreta "." como separador decimal, não de milhar).
function parseNumeroBr(string $valor): ?float
{
    $valor = trim($valor);
    if ($valor === '') {
        return null;
    }

    if (str_contains($valor, ',')) {
        $valor = str_replace('.', '', $valor);
        $valor = str_replace(',', '.', $valor);
    } elseif (substr_count($valor, '.') >= 1) {
        $partes = explode('.', $valor);
        $pareceMilhar = true;
        for ($i = 1; $i < count($partes); $i++) {
            if (strlen($partes[$i]) !== 3 || !ctype_digit($partes[$i])) {
                $pareceMilhar = false;
                break;
            }
        }
        if ($pareceMilhar) {
            $valor = str_replace('.', '', $valor);
        }
    }

    return is_numeric($valor) ? (float) $valor : null;
}

// Interpreta Net Price / IPI / PIS / COFINS / ICMS — diferente de parseNumeroBr(),
// aqui um ponto SEMPRE é separador decimal, nunca de milhar (esses campos não têm
// milhar: são % de 0 a 100, ou um preço unitário). Vírgula continua sendo decimal
// quando presente (e aí sim um ponto antes dela é milhar). Isso evita o valor
// digitado como "13.2000" virar 132000 por engano.
function parseNumeroBomnovaTax(string $valor): ?float
{
    $valor = trim($valor);
    if ($valor === '') {
        return null;
    }

    if (str_contains($valor, ',')) {
        $valor = str_replace('.', '', $valor);
        $valor = str_replace(',', '.', $valor);
    }

    return is_numeric($valor) ? (float) $valor : null;
}

// Calcula o Preço a partir do Net Price e dos impostos (IPI, PIS, COFINS, ICMS,
// digitados em %), seguindo o gross-up:
//   Preço = [ NetPrice ÷ (100% − (ICMS% + (PIS% − ICMS%×PIS%) + (COFINS% − ICMS%×COFINS%))) ] × (1 + IPI%)
// Sem Net Price não dá pra calcular nada (retorna null, exibido como "—").
// Impostos em branco contam como 0%. Se o denominador do gross-up zerar (ou ficar
// negativo/zero), a divisão não faz sentido, então também retorna null nesse caso
// extremo.
// Identificador interno da linha no TiDB (_tidb_rowid). A BOM não tem coluna
// id, e identificar a linha só pela combinação dos campos falha quando existem
// linhas repetidas (mesmo componente, projeto, consumo...): o UPDATE/DELETE
// "LIMIT 1" podia cair na linha errada — e, se ela já tinha o valor digitado,
// dava "Não achei essa linha exata". Com o rowid, cada linha é única.
// Vem do front como orig_rid (data-extra das células e inputs dos botões).
function ridLinhaBomnova(): int
{
    return (int) ($_POST['orig_rid'] ?? 0);
}

// Já existe OUTRA linha ATIVA (MRP ≠ N) com o mesmo Material + Componente + Planta?
// $ridIgnorar = a própria linha (não conta como duplicata dela mesma).
function existeDuplicataAtivaBomnova(mysqli $conn, string $material, string $componente, string $planta, int $ridIgnorar = 0): bool
{
    $sql = "SELECT 1 FROM bomnova WHERE UPPER(TRIM(COALESCE(material, ''))) = UPPER(?) AND UPPER(TRIM(COALESCE(codigo_componente, ''))) = UPPER(?) AND UPPER(TRIM(COALESCE(planta, ''))) = UPPER(?) AND (mrp IS NULL OR UPPER(TRIM(mrp)) <> 'N')"
        . ($ridIgnorar > 0 ? ' AND _tidb_rowid <> ' . (int) $ridIgnorar : '') . ' LIMIT 1';
    $stmt = mysqli_prepare($conn, $sql);
    $m = trim($material);
    $c = trim($componente);
    $p = trim($planta);
    mysqli_stmt_bind_param($stmt, 'sss', $m, $c, $p);
    mysqli_stmt_execute($stmt);
    $existe = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt)) !== null;
    mysqli_stmt_close($stmt);
    return $existe;
}

// Lê MRP/Planejamento atuais de UMA linha (pela mesma condição usada no UPDATE).
// Devolve [mrp, planejamento] já normalizados, ou null se a linha não existe.
function lerEstadoMrpBomnova(mysqli $conn, array $condicoes, array $valores): ?array
{
    $stmt = mysqli_prepare($conn, "SELECT mrp, planejamento FROM bomnova WHERE " . implode(' AND ', $condicoes) . " LIMIT 1");
    if (!empty($valores)) {
        mysqli_stmt_bind_param($stmt, str_repeat('s', count($valores)), ...$valores);
    }
    mysqli_stmt_execute($stmt);
    $linha = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    if (!$linha) {
        return null;
    }
    $mrp = strtoupper(trim((string) ($linha['mrp'] ?? '')));
    $mrp = $mrp === 'N' ? 'N' : 'S';
    $plan = strtoupper(trim((string) ($linha['planejamento'] ?? '')));
    $plan = $mrp === 'N' ? 'N' : ($plan === 'N' ? 'N' : 'S');
    return [$mrp, $plan];
}

// Nome de coluna do CSV "normalizado": minúsculo, sem acento e só letras/números.
// Ex.: "Net Price" / "NET_PRICE" / "net-price" -> "netprice"; "IPI %" -> "ipi";
// "Descrição" -> "descricao"; "U.M." -> "um".
function normalizarCabecalhoBomnova(string $nome): string
{
    $nome = mb_strtolower(trim($nome), 'UTF-8');
    $nome = strtr($nome, ['á'=>'a','à'=>'a','â'=>'a','ã'=>'a','ä'=>'a','é'=>'e','ê'=>'e','è'=>'e','í'=>'i','î'=>'i','ó'=>'o','ô'=>'o','õ'=>'o','ö'=>'o','ú'=>'u','û'=>'u','ü'=>'u','ç'=>'c']);
    return preg_replace('/[^a-z0-9]/', '', $nome);
}

function calcularPrecoBomnova(?string $netPriceTexto, ?string $ipiTexto, ?string $pisTexto, ?string $cofinsTexto, ?string $icmsTexto): ?float
{
    $netPrice = $netPriceTexto !== null ? parseNumeroBomnovaTax($netPriceTexto) : null;
    if ($netPrice === null) {
        return null;
    }
    $ipi = ($ipiTexto !== null ? parseNumeroBomnovaTax($ipiTexto) : null) ?? 0.0;
    $pis = ($pisTexto !== null ? parseNumeroBomnovaTax($pisTexto) : null) ?? 0.0;
    $cofins = ($cofinsTexto !== null ? parseNumeroBomnovaTax($cofinsTexto) : null) ?? 0.0;
    $icms = ($icmsTexto !== null ? parseNumeroBomnovaTax($icmsTexto) : null) ?? 0.0;

    $icmsFr = $icms / 100;
    $pisFr = $pis / 100;
    $cofinsFr = $cofins / 100;
    $ipiFr = $ipi / 100;

    $divisor = 1 - ($icmsFr + ($pisFr - $icmsFr * $pisFr) + ($cofinsFr - $icmsFr * $cofinsFr));
    if (abs($divisor) < 0.0000001) {
        return null;
    }

    return ($netPrice / $divisor) * (1 + $ipiFr);
}

// Exibe Net Price/IPI/PIS/COFINS/ICMS sempre em formato BR (vírgula decimal) na
// tela — o banco pode ter o valor gravado com ponto (ex.: "13.2000"), mas o
// resto do site (e o próprio Preço calculado) usa vírgula, então a exibição
// fica inconsistente se mostrarmos o dado cru direto da tabela. $casas define
// quantas casas decimais aparecem (Net Price: 4, IPI/PIS/COFINS: 2, ICMS: 0).
function formatarNumeroBomnovaTaxExibicao(?string $valor, int $casas = 4): string
{
    if ($valor === null || trim($valor) === '') {
        return '';
    }
    $numero = parseNumeroBomnovaTax($valor);
    return $numero !== null ? number_format($numero, $casas, ',', '.') : $valor;
}

// Casas decimais de exibição por campo: Net Price fica com 4 (precisa de mais
// precisão pro cálculo do Preço), IPI/PIS/COFINS com 2, ICMS com 0 (inteiro).
const BOMNOVA_CASAS_DECIMAIS = [
    'net_price' => 4,
    'ipi' => 2,
    'pis' => 2,
    'cofins' => 2,
    'icms' => 0,
];

// Valor padrão usado quando o campo está em branco no banco — PIS e COFINS
// quase sempre são 1,65% e 7,60% (regime não-cumulativo), então em vez de
// ficar em branco (e contar como 0% no cálculo do Preço), já mostra o valor
// padrão pronto na tela. Continua editável por duplo clique normalmente —
// isso só preenche o vazio, nunca sobrescreve um valor já gravado.
const BOMNOVA_VALOR_PADRAO = [
    'pis' => 1.65,
    'cofins' => 7.6,
];

// Aplica o valor padrão (BOMNOVA_VALOR_PADRAO) quando o campo vem vazio/nulo
// do banco. Usado tanto na exibição quanto no cálculo do Preço, pra manter
// os dois consistentes: o que aparece na tela é o mesmo valor usado na conta.
function aplicarValorPadraoBomnova(?string $valor, string $campo): ?string
{
    if ($valor !== null && trim($valor) !== '') {
        return $valor;
    }
    if (isset(BOMNOVA_VALOR_PADRAO[$campo])) {
        return (string) BOMNOVA_VALOR_PADRAO[$campo];
    }
    return $valor;
}

$mensagens = [];
$importados = 0;
$erros = 0;

// Alterna o MRP (S/N) de uma linha específica da BOM. Como a tabela "bomnova" não tem
// coluna id (confirmado via SHOW COLUMNS), a linha é identificada pela combinação de
// TODOS os outros campos ao mesmo tempo — não existe outro jeito de apontar "essa linha
// exata" sem um identificador único. COALESCE(...,'') trata NULL e string vazia como
// equivalentes na comparação, pra não depender de acertar exatamente NULL vs '' na
// hora de casar o valor. LIMIT 1 garante que, mesmo em um cenário raro de duas linhas
// idênticas em tudo, só uma é afetada por clique (não trava a página, só limita o
// alcance do clique único).
// Edição inline (duplo clique) de um campo por vez. Mesma limitação de sempre:
// sem coluna id na tabela, a linha só pode ser identificada pela combinação de
// TODOS os campos originais ao mesmo tempo (enviados pelo front como orig_*).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'ajax_editar_campo') {
    header('Content-Type: application/json; charset=UTF-8');
    if (!ehComprador()) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'erro' => 'Você está como Visualizador e não pode editar.']);
        exit;
    }

    $camposEditaveis = ['planta', 'projeto', 'material', 'tipo', 'fornecedor', 'codigo_componente', 'pn', 'descricao', 'consumo', 'um', 'net_price', 'ipi', 'pis', 'cofins', 'icms', 'moeda', 'modelo', 'substitui', 'ncm', 'comprador'];
    $campo = (string) ($_POST['campo'] ?? '');
    $novoValor = trim((string) ($_POST['valor'] ?? ''));

    if (!in_array($campo, $camposEditaveis, true)) {
        echo json_encode(['ok' => false, 'erro' => 'Requisição inválida.']);
        exit;
    }
    // Planta é obrigatória na BOM: não deixa apagar. Sigla vira código (GVT → 2401, AMC → 2403...).
    if ($campo === 'planta') { $novoValor = normalizarPlantaMrp($novoValor); }
    if ($campo === 'planta' && $novoValor === '') {
        echo json_encode(['ok' => false, 'erro' => 'A planta é obrigatória na BOM (ex.: 2401, 2402).']);
        exit;
    }
    // Trava de duplicata: mudar Planta, Material ou Componente não pode deixar a linha
    // igual a OUTRA linha ativa (mesmo Material + Componente + Planta).
    if (in_array($campo, ['planta', 'material', 'codigo_componente'], true) && ridLinhaBomnova() > 0) {
        $stmtAtual = mysqli_prepare($conn, 'SELECT material, codigo_componente, planta, mrp FROM bomnova WHERE _tidb_rowid = ' . ridLinhaBomnova());
        mysqli_stmt_execute($stmtAtual);
        $linhaAtual = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtAtual));
        mysqli_stmt_close($stmtAtual);
        if ($linhaAtual && strtoupper(trim((string) ($linhaAtual['mrp'] ?? ''))) !== 'N') {
            $linhaAtual[$campo] = $novoValor;
            if (existeDuplicataAtivaBomnova($conn, (string) $linhaAtual['material'], (string) $linhaAtual['codigo_componente'], (string) $linhaAtual['planta'], ridLinhaBomnova())) {
                echo json_encode(['ok' => false, 'erro' => 'Já existe outra linha ativa com esse Material + Componente + Planta. Ajuste o consumo nela em vez de duplicar.']);
                exit;
            }
        }
    }

    // Net Price e os impostos (%) são numéricos — normaliza pra sempre gravar/
    // exibir com 4 casas decimais, aceitando tanto "10,5" quanto "10.5" na
    // digitação. Vazio grava NULL (campo em branco, some do cálculo do Preço).
    $camposNumericosPercentuais = ['net_price', 'ipi', 'pis', 'cofins', 'icms'];
    $valorParaGravar = $novoValor;
    $valorParaExibir = $novoValor;
    if (in_array($campo, $camposNumericosPercentuais, true)) {
        if ($novoValor === '') {
            $valorParaGravar = null;
            $valorParaExibir = '';
        } else {
            $numeroEditado = parseNumeroBomnovaTax($novoValor);
            if ($numeroEditado === null) {
                echo json_encode(['ok' => false, 'erro' => 'Valor inválido.']);
                exit;
            }
            $casasDecimais = BOMNOVA_CASAS_DECIMAIS[$campo] ?? 4;
            $valorParaGravar = number_format($numeroEditado, $casasDecimais, '.', '');
            $valorParaExibir = number_format($numeroEditado, $casasDecimais, ',', '.');
        }
    }

    // Substitui: código antigo que esta linha (componente novo) substitui. Vazio = nenhum.
    if ($campo === 'substitui') {
        if ($novoValor === '') {
            $valorParaGravar = null;
        } elseif ($novoValor === trim((string) ($_POST['orig_codigo_componente'] ?? ''))) {
            echo json_encode(['ok' => false, 'erro' => 'O componente não pode substituir ele mesmo.']);
            exit;
        }
    }

    // Moeda: texto curto em maiúsculas (USD, EUR...). Apagar volta pro padrão BRL.
    if ($campo === 'moeda') {
        $moedaEditada = strtoupper($novoValor);
        if (mb_strlen($moedaEditada) > 10) {
            echo json_encode(['ok' => false, 'erro' => 'Moeda com no máximo 10 caracteres (ex.: USD).']);
            exit;
        }
        $valorParaGravar = $moedaEditada !== '' ? $moedaEditada : 'BRL';
        $valorParaExibir = $valorParaGravar;
    }

    // Consumo é número: aceita "1,5" ou "1.5" (ponto sozinho = decimal, nunca
    // milhar) e grava sempre com ponto, pra não dar erro/valor torto no banco.
    if ($campo === 'consumo') {
        if ($novoValor === '') {
            $valorParaGravar = null;
            $valorParaExibir = '';
        } else {
            $consumoEditado = parseNumeroBomnovaTax($novoValor);
            if ($consumoEditado === null) {
                echo json_encode(['ok' => false, 'erro' => 'Consumo inválido.']);
                exit;
            }
            $valorParaGravar = rtrim(rtrim(number_format($consumoEditado, 6, '.', ''), '0'), '.');
            $valorParaExibir = $valorParaGravar;
        }
    }

    $camposCompostos = ['planta', 'projeto', 'material', 'tipo', 'fornecedor', 'codigo_componente', 'pn', 'descricao', 'consumo', 'um'];
    $valoresOriginais = [];
    foreach ($camposCompostos as $c) {
        $valoresOriginais[] = (string) ($_POST['orig_' . $c] ?? '');
    }

    $condicoes = array_map(fn($c) => "COALESCE($c, '') = ?", $camposCompostos);
    $ridLinha = ridLinhaBomnova();
    $valoresChave = $valoresOriginais;
    if ($ridLinha > 0) {
        // id vai escrito direto no SQL (já é inteiro — seguro). Passado como
        // parâmetro (?), o TiDB não achava a linha.
        $condicoes = ['_tidb_rowid = ' . (int) $ridLinha];
        $valoresChave = [];
    }
    $sqlEditar = "UPDATE bomnova SET $campo = ? WHERE " . implode(' AND ', $condicoes) . " LIMIT 1";

    $stmtEditar = mysqli_prepare($conn, $sqlEditar);
    $tiposEditar = str_repeat('s', 1 + count($valoresChave));
    $parametrosEditar = array_merge([$valorParaGravar], $valoresChave);
    mysqli_stmt_bind_param($stmtEditar, $tiposEditar, ...$parametrosEditar);
    try {
        mysqli_stmt_execute($stmtEditar);
    } catch (Throwable $erroEditar) {
        mysqli_stmt_close($stmtEditar);
        echo json_encode(['ok' => false, 'erro' => 'Não foi possível salvar: ' . $erroEditar->getMessage()]);
        exit;
    }
    $linhasAfetadas = mysqli_stmt_affected_rows($stmtEditar);
    mysqli_stmt_close($stmtEditar);

    if ($linhasAfetadas === 0) {
        // 0 linhas alteradas também acontece quando o valor já era esse (ex.:
        // digitou "18" num campo que já tinha 18). Só é erro se a linha não existir.
        $stmtExiste = mysqli_prepare($conn, "SELECT 1 FROM bomnova WHERE " . implode(' AND ', $condicoes) . " LIMIT 1");
        if (!empty($valoresChave)) {
            mysqli_stmt_bind_param($stmtExiste, str_repeat('s', count($valoresChave)), ...$valoresChave);
        }
        mysqli_stmt_execute($stmtExiste);
        $linhaExiste = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtExiste)) !== null;
        mysqli_stmt_close($stmtExiste);
        if (!$linhaExiste) {
            echo json_encode(['ok' => false, 'erro' => 'Não achei essa linha exata (os dados podem ter mudado). Recarregue a página e tente de novo.']);
            exit;
        }
    }

    // Consumo faz parte da "chave" da linha: devolve o valor EXATAMENTE como o
    // banco guardou (ex.: 1.5 pode virar "1.5000" numa coluna decimal), pra tela
    // usar esse mesmo texto nas próximas edições/cliques da linha.
    if ($campo === 'consumo' && $valorParaGravar !== null && $ridLinha > 0) {
        $stmtRelido = mysqli_prepare($conn, "SELECT consumo FROM bomnova WHERE _tidb_rowid = " . (int) $ridLinha);
        mysqli_stmt_execute($stmtRelido);
        $consumoRelido = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtRelido))['consumo'] ?? null;
        mysqli_stmt_close($stmtRelido);
        if ($consumoRelido !== null) {
            $valorParaExibir = (string) $consumoRelido;
        }
    } elseif ($campo === 'consumo' && $valorParaGravar !== null) {
        $condRelida = [];
        $valoresRelidos = [];
        foreach ($camposCompostos as $i => $c) {
            if ($c === 'consumo') {
                $condRelida[] = 'consumo = ?';
                $valoresRelidos[] = $valorParaGravar;
            } else {
                $condRelida[] = "COALESCE($c, '') = ?";
                $valoresRelidos[] = $valoresOriginais[$i];
            }
        }
        $stmtRelido = mysqli_prepare($conn, "SELECT consumo FROM bomnova WHERE " . implode(' AND ', $condRelida) . " LIMIT 1");
        mysqli_stmt_bind_param($stmtRelido, str_repeat('s', count($valoresRelidos)), ...$valoresRelidos);
        mysqli_stmt_execute($stmtRelido);
        $consumoRelido = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtRelido))['consumo'] ?? null;
        mysqli_stmt_close($stmtRelido);
        if ($consumoRelido !== null) {
            $valorParaExibir = (string) $consumoRelido;
        }
    }

    // Modelo é do MATERIAL (ex.: 10000710 = 2GX 201021J): editar em uma linha
    // aplica em TODAS as linhas do mesmo material de uma vez, em vez de ter que
    // editar (e esperar salvar) linha por linha.
    $linhasMesmoMaterial = 0;
    $materialOriginal = trim((string) ($_POST['orig_material'] ?? ''));
    if ($campo === 'modelo' && $materialOriginal !== '') {
        $stmtModeloMaterial = mysqli_prepare($conn, "UPDATE bomnova SET modelo = ? WHERE TRIM(material) = ?");
        mysqli_stmt_bind_param($stmtModeloMaterial, 'ss', $valorParaGravar, $materialOriginal);
        mysqli_stmt_execute($stmtModeloMaterial);
        $linhasMesmoMaterial = max(0, mysqli_stmt_affected_rows($stmtModeloMaterial));
        mysqli_stmt_close($stmtModeloMaterial);
    }

    echo json_encode(['ok' => true, 'exibido' => $valorParaExibir, 'linhas_material' => $linhasMesmoMaterial]);
    exit;
}

// ---------- Toggle MRP / Planejamento via AJAX (sem recarregar a página) ----------
// Mesma regra dos handlers com reload logo abaixo, só que devolve JSON pra JS
// trocar as duas badges no lugar (MRP força Planejamento junto quando muda
// pra N, então o retorno já traz o estado das duas).
// Status da linha: alterna Project (laranja) ⇄ Handover (verde). Vazio = Project.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'ajax_toggle_status') {
    header('Content-Type: application/json; charset=UTF-8');
    if (!ehComprador()) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'erro' => 'Você está como Visualizador e não pode editar.']);
        exit;
    }
    $camposStatus = ['planta', 'projeto', 'material', 'tipo', 'fornecedor', 'codigo_componente', 'pn', 'descricao', 'consumo', 'um'];
    $valoresStatus = [];
    foreach ($camposStatus as $c) {
        $valoresStatus[] = (string) ($_POST['orig_' . $c] ?? '');
    }
    $condStatus = array_map(fn($c) => "COALESCE($c, '') = ?", $camposStatus);
    if (ridLinhaBomnova() > 0) {
        $condStatus = ['_tidb_rowid = ' . ridLinhaBomnova()];
        $valoresStatus = [];
    }
    $whereStatus = implode(' AND ', $condStatus);
    $stmtStatus = mysqli_prepare($conn, "UPDATE bomnova SET status = CASE WHEN LOWER(TRIM(COALESCE(status, ''))) = 'handover' THEN 'project' ELSE 'handover' END WHERE $whereStatus LIMIT 1");
    if (!empty($valoresStatus)) {
        mysqli_stmt_bind_param($stmtStatus, str_repeat('s', count($valoresStatus)), ...$valoresStatus);
    }
    try {
        mysqli_stmt_execute($stmtStatus);
    } catch (Throwable $erroStatus) {
        echo json_encode(['ok' => false, 'erro' => 'Não foi possível salvar: ' . $erroStatus->getMessage()]);
        exit;
    }
    mysqli_stmt_close($stmtStatus);

    $stmtLer = mysqli_prepare($conn, "SELECT status FROM bomnova WHERE $whereStatus LIMIT 1");
    if (!empty($valoresStatus)) {
        mysqli_stmt_bind_param($stmtLer, str_repeat('s', count($valoresStatus)), ...$valoresStatus);
    }
    mysqli_stmt_execute($stmtLer);
    $linhaLida = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtLer));
    mysqli_stmt_close($stmtLer);
    if (!$linhaLida) {
        echo json_encode(['ok' => false, 'erro' => 'Não achei essa linha no banco. Recarregue a página e tente de novo.']);
        exit;
    }
    $ehHandover = strtolower(trim((string) ($linhaLida['status'] ?? ''))) === 'handover';
    echo json_encode(['ok' => true, 'handover' => $ehHandover]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'ajax_toggle_mrp') {
    header('Content-Type: application/json; charset=UTF-8');
    if (!ehComprador()) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'erro' => 'Você está como Visualizador e não pode editar.']);
        exit;
    }

    $campos = ['planta', 'projeto', 'material', 'tipo', 'fornecedor', 'codigo_componente', 'pn', 'descricao', 'consumo', 'um'];
    $valoresOriginais = [];
    foreach ($campos as $campo) {
        $valoresOriginais[] = (string) ($_POST['orig_' . $campo] ?? '');
    }

    $mrpAtual = strtoupper(trim((string) ($_POST['mrp_atual'] ?? '')));
    $novoMrp = ($mrpAtual === 'N') ? 'S' : 'N';
    $novoPlanejamento = ($novoMrp === 'N') ? 'N' : 'S';
    // Reativar (N → S) não pode criar duplicata de outra linha ativa
    if ($novoMrp === 'S' && ridLinhaBomnova() > 0
        && existeDuplicataAtivaBomnova($conn, (string) ($_POST['orig_material'] ?? ''), (string) ($_POST['orig_codigo_componente'] ?? ''), (string) ($_POST['orig_planta'] ?? ''), ridLinhaBomnova())) {
        echo json_encode(['ok' => false, 'erro' => 'Não dá pra reativar: já existe outra linha ativa com esse Material + Componente + Planta. Ajuste o consumo nela.']);
        exit;
    }

    $condicoes = array_map(fn($campo) => "COALESCE($campo, '') = ?", $campos); if (ridLinhaBomnova() > 0) { $condicoes = ['_tidb_rowid = ' . ridLinhaBomnova()]; $valoresOriginais = []; }
    $sqlToggle = "UPDATE bomnova SET mrp = ?, planejamento = ? WHERE " . implode(' AND ', $condicoes) . " LIMIT 1";

    $stmtToggle = mysqli_prepare($conn, $sqlToggle);
    $tiposToggle = str_repeat('s', 2 + count($valoresOriginais));
    $parametrosToggle = array_merge([$novoMrp, $novoPlanejamento], $valoresOriginais);
    mysqli_stmt_bind_param($stmtToggle, $tiposToggle, ...$parametrosToggle);
    mysqli_stmt_execute($stmtToggle);
    $linhasAfetadas = mysqli_stmt_affected_rows($stmtToggle);
    mysqli_stmt_close($stmtToggle);

    // Relê o estado REAL da linha no banco (0 linhas alteradas também acontece
    // quando o valor gravado já era o novo — isso não é erro). A tela passa a
    // mostrar exatamente o que está no banco.
    $estadoReal = lerEstadoMrpBomnova($conn, $condicoes, $valoresOriginais);
    if ($estadoReal === null) {
        echo json_encode(['ok' => false, 'erro' => 'Não achei essa linha no banco' . (ridLinhaBomnova() > 0 ? ' (id ' . ridLinhaBomnova() . ')' : ' (a tela não enviou o id da linha)') . '. Recarregue a página e tente de novo.']);
        exit;
    }
    [$mrpReal, $planReal] = $estadoReal;

    echo json_encode([
        'ok' => true,
        'mrpTexto' => $mrpReal,
        'mrpClasse' => $mrpReal === 'N' ? 'badge-mrp-n' : 'badge-mrp-s',
        'planTexto' => $planReal,
        'planClasse' => $planReal === 'N' ? 'badge-mrp-n' : 'badge-mrp-s',
        'planBloqueado' => $mrpReal === 'N',
    ]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'ajax_toggle_planejamento') {
    header('Content-Type: application/json; charset=UTF-8');
    if (!ehComprador()) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'erro' => 'Você está como Visualizador e não pode editar.']);
        exit;
    }

    $campos = ['planta', 'projeto', 'material', 'tipo', 'fornecedor', 'codigo_componente', 'pn', 'descricao', 'consumo', 'um'];
    $valoresOriginais = [];
    foreach ($campos as $campo) {
        $valoresOriginais[] = (string) ($_POST['orig_' . $campo] ?? '');
    }

    $mrpAtualPlan = strtoupper(trim((string) ($_POST['mrp_atual'] ?? '')));
    $planejamentoAtual = strtoupper(trim((string) ($_POST['planejamento_atual'] ?? '')));

    if ($mrpAtualPlan === 'N') {
        echo json_encode(['ok' => false, 'erro' => 'MRP=N já força Planejamento=N — reabra o MRP primeiro pra poder mudar isso.']);
        exit;
    }

    $novoPlanejamentoToggle = ($planejamentoAtual === 'N') ? 'S' : 'N';
    $condicoes = array_map(fn($campo) => "COALESCE($campo, '') = ?", $campos); if (ridLinhaBomnova() > 0) { $condicoes = ['_tidb_rowid = ' . ridLinhaBomnova()]; $valoresOriginais = []; }
    $sqlToggle = "UPDATE bomnova SET planejamento = ? WHERE UPPER(TRIM(COALESCE(mrp, 'S'))) <> 'N' AND " . implode(' AND ', $condicoes) . " LIMIT 1";

    $stmtToggle = mysqli_prepare($conn, $sqlToggle);
    $tiposToggle = str_repeat('s', 1 + count($valoresOriginais));
    $parametrosToggle = array_merge([$novoPlanejamentoToggle], $valoresOriginais);
    mysqli_stmt_bind_param($stmtToggle, $tiposToggle, ...$parametrosToggle);
    mysqli_stmt_execute($stmtToggle);
    mysqli_stmt_close($stmtToggle);

    $estadoReal = lerEstadoMrpBomnova($conn, $condicoes, $valoresOriginais);
    if ($estadoReal === null) {
        echo json_encode(['ok' => false, 'erro' => 'Não achei essa linha no banco' . (ridLinhaBomnova() > 0 ? ' (id ' . ridLinhaBomnova() . ')' : ' (a tela não enviou o id da linha)') . '. Recarregue a página e tente de novo.']);
        exit;
    }
    [$mrpReal, $planReal] = $estadoReal;

    echo json_encode([
        'ok' => true,
        'mrpTexto' => $mrpReal,
        'mrpClasse' => $mrpReal === 'N' ? 'badge-mrp-n' : 'badge-mrp-s',
        'planTexto' => $planReal,
        'planClasse' => $planReal === 'N' ? 'badge-mrp-n' : 'badge-mrp-s',
        'planBloqueado' => $mrpReal === 'N',
    ]);
    exit;
}

// Exclui SÓ a linha exata do BOM (aquela combinação planta+projeto+material+
// ...+componente), identificada pela mesma combinação de todos os campos
// usada em editar/toggle (a tabela não tem coluna id). Não mexe em nenhuma
// outra tabela: pedido_compra e o histórico de compras guardam o código do
// componente como texto solto, sem vínculo com a linha do BOM, então
// continuam intactos. Programação e estoque também não são tocados. Se o
// componente tiver outras linhas (outros projetos/plantas), elas continuam
// normalmente — só o consumo dessa linha específica sai da soma usada em
// Planejamento de Compras e Evolução Geral, porque essa linha deixa de
// existir na tabela.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'excluir_linha_bomnova') {
    exigirComprador();
    $camposExcluir = ['planta', 'projeto', 'material', 'tipo', 'fornecedor', 'codigo_componente', 'pn', 'descricao', 'consumo', 'um'];
    $valoresOriginaisExcluir = [];
    foreach ($camposExcluir as $campo) {
        $valoresOriginaisExcluir[] = (string) ($_POST['orig_' . $campo] ?? '');
    }

    $condicoesExcluir = array_map(fn($campo) => "COALESCE($campo, '') = ?", $camposExcluir);
    if (ridLinhaBomnova() > 0) {
        $condicoesExcluir = ['_tidb_rowid = ' . ridLinhaBomnova()];
        $valoresOriginaisExcluir = [];
    }
    $sqlExcluirLinha = "DELETE FROM bomnova WHERE " . implode(' AND ', $condicoesExcluir) . " LIMIT 1";

    $stmtExcluirLinha = mysqli_prepare($conn, $sqlExcluirLinha);
    $tiposExcluirLinha = str_repeat('s', count($valoresOriginaisExcluir));
    if (!empty($valoresOriginaisExcluir)) {
        mysqli_stmt_bind_param($stmtExcluirLinha, $tiposExcluirLinha, ...$valoresOriginaisExcluir);
    }
    mysqli_stmt_execute($stmtExcluirLinha);
    $linhasAfetadasExcluir = mysqli_stmt_affected_rows($stmtExcluirLinha);
    mysqli_stmt_close($stmtExcluirLinha);

    $paginaVoltaExcluir = (int) ($_POST['pagina_atual'] ?? 1);
    $buscaVoltaExcluir = (string) ($_POST['busca_atual'] ?? '');
    $projetoVoltaExcluir = (string) ($_POST['projeto_atual'] ?? '');
    $fornecedorVoltaExcluir = (string) ($_POST['fornecedor_atual'] ?? '');
    $flagExcluir = $linhasAfetadasExcluir > 0 ? 'excluido=1' : 'excluir_erro=1';
    header('Location: bomnova.php?pagina=' . $paginaVoltaExcluir . '&busca=' . urlencode($buscaVoltaExcluir) . '&projeto=' . urlencode($projetoVoltaExcluir) . '&fornecedor=' . urlencode($fornecedorVoltaExcluir) . '&modelo=' . urlencode((string) ($_POST['modelo_atual'] ?? '')) . '&' . $flagExcluir);
    exit;
}

// ---------- Atualização em massa: excluir TODAS as linhas de um projeto ----------
// Apaga de uma vez todas as linhas da BOM que pertencem ao projeto escolhido no
// select. Diferente do botão de excluir linha-a-linha, aqui não há como
// identificar "a linha exata" (não faz sentido — é todo o projeto), então o
// filtro é direto por projeto = ?, sem LIMIT. Mesma regra de permissão
// (exigirComprador) e mesmas tabelas preservadas (Programação, Estoque, EDI e
// Pedido de Compra não guardam vínculo com a linha da BOM, então continuam
// intactos). A confirmação (nome do projeto + quantidade de linhas) acontece
// no JS antes do form ser enviado — aqui é só a exclusão em si.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'excluir_projeto_bomnova') {
    exigirComprador();
    $projetoExcluirMassa = trim((string) ($_POST['projeto_excluir'] ?? ''));
    $qtdExcluidosMassa = 0;
    if ($projetoExcluirMassa !== '') {
        $stmtExcluirProjeto = mysqli_prepare($conn, "DELETE FROM bomnova WHERE projeto = ?");
        mysqli_stmt_bind_param($stmtExcluirProjeto, 's', $projetoExcluirMassa);
        mysqli_stmt_execute($stmtExcluirProjeto);
        $qtdExcluidosMassa = mysqli_stmt_affected_rows($stmtExcluirProjeto);
        mysqli_stmt_close($stmtExcluirProjeto);
    }
    $flagProjetoMassa = $qtdExcluidosMassa > 0 ? ('projeto_excluido=' . $qtdExcluidosMassa) : 'projeto_excluir_erro=1';
    header('Location: bomnova.php?' . $flagProjetoMassa);
    exit;
}

// Ação em massa: MUDAR A PLANTA das linhas da BOM. Precisa de pelo menos um filtro
// (projeto e/ou componentes) pra nunca trocar a BOM inteira sem querer.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'mudar_planta_bomnova') {
    exigirComprador();
    $projetoPlanta = trim((string) ($_POST['projeto_planta'] ?? ''));
    $plantaDe = trim((string) ($_POST['planta_de'] ?? ''));
    $plantaPara = normalizarPlantaMrp((string) ($_POST['planta_para'] ?? ''));
    $componentesPlanta = array_values(array_filter(array_map('trim', preg_split('/[;,\s]+/', (string) ($_POST['componentes_planta'] ?? '')))));
    $qtdPlanta = 0;
    $erroPlanta = '';
    $listaDupPlanta = '';
    if ($plantaPara === '') {
        $erroPlanta = 'sem_nova';
    } elseif ($projetoPlanta === '' && empty($componentesPlanta)) {
        $erroPlanta = 'sem_filtro';
    } else {
        $condPlanta = [];
        $tiposPlanta = 's';
        $paramsPlanta = [$plantaPara];
        if ($projetoPlanta !== '') { $condPlanta[] = 'TRIM(projeto) = ?'; $tiposPlanta .= 's'; $paramsPlanta[] = $projetoPlanta; }
        if (!empty($componentesPlanta)) {
            $condPlanta[] = 'TRIM(codigo_componente) IN (' . implode(',', array_fill(0, count($componentesPlanta), '?')) . ')';
            $tiposPlanta .= str_repeat('s', count($componentesPlanta));
            array_push($paramsPlanta, ...$componentesPlanta);
        }
        if ($plantaDe === '(vazia)') {
            $condPlanta[] = "(planta IS NULL OR TRIM(planta) = '')";
        } elseif ($plantaDe !== '') {
            $condPlanta[] = 'TRIM(planta) = ?'; $tiposPlanta .= 's'; $paramsPlanta[] = $plantaDe;
        }
        // Trava de duplicata: confere ANTES de gravar se a troca deixaria duas linhas
        // ativas com o mesmo Material + Componente na planta nova (entre as escolhidas,
        // ou com uma linha que já está lá). Se deixar, não muda nada.
        $tiposFiltroPlanta = substr($tiposPlanta, 1);
        $paramsFiltroPlanta = array_slice($paramsPlanta, 1);
        $stmtAlvo = mysqli_prepare($conn, 'SELECT _tidb_rowid AS rid, TRIM(material) AS material, TRIM(codigo_componente) AS comp FROM bomnova WHERE ' . implode(' AND ', $condPlanta) . " AND (mrp IS NULL OR UPPER(TRIM(mrp)) <> 'N')");
        mysqli_stmt_bind_param($stmtAlvo, $tiposFiltroPlanta, ...$paramsFiltroPlanta);
        mysqli_stmt_execute($stmtAlvo);
        $linhasAlvo = mysqli_fetch_all(mysqli_stmt_get_result($stmtAlvo), MYSQLI_ASSOC);
        mysqli_stmt_close($stmtAlvo);
        $ridsAlvo = [];
        $chavesAlvo = [];
        $duplicadasPlanta = [];
        foreach ($linhasAlvo as $la) {
            $ridsAlvo[(int) $la['rid']] = true;
            $chaveAlvo = mb_strtoupper((string) $la['material'], 'UTF-8') . '|' . mb_strtoupper((string) $la['comp'], 'UTF-8');
            if (isset($chavesAlvo[$chaveAlvo])) {
                $duplicadasPlanta[$chaveAlvo] = $la['material'] . ' / ' . $la['comp'];
            }
            $chavesAlvo[$chaveAlvo] = $la['material'] . ' / ' . $la['comp'];
        }
        if (!empty($chavesAlvo)) {
            $stmtNaNova = mysqli_prepare($conn, "SELECT _tidb_rowid AS rid, TRIM(material) AS material, TRIM(codigo_componente) AS comp FROM bomnova WHERE UPPER(TRIM(COALESCE(planta, ''))) = UPPER(?) AND (mrp IS NULL OR UPPER(TRIM(mrp)) <> 'N')");
            mysqli_stmt_bind_param($stmtNaNova, 's', $plantaPara);
            mysqli_stmt_execute($stmtNaNova);
            foreach (mysqli_fetch_all(mysqli_stmt_get_result($stmtNaNova), MYSQLI_ASSOC) as $ln) {
                if (isset($ridsAlvo[(int) $ln['rid']])) {
                    continue; // faz parte da própria troca
                }
                $chaveNova = mb_strtoupper((string) $ln['material'], 'UTF-8') . '|' . mb_strtoupper((string) $ln['comp'], 'UTF-8');
                if (isset($chavesAlvo[$chaveNova])) {
                    $duplicadasPlanta[$chaveNova] = $chavesAlvo[$chaveNova];
                }
            }
            mysqli_stmt_close($stmtNaNova);
        }

        if (!empty($duplicadasPlanta)) {
            $erroPlanta = 'duplicada';
            $listaDupPlanta = implode('; ', array_slice(array_values($duplicadasPlanta), 0, 10)) . (count($duplicadasPlanta) > 10 ? '; …' : '');
        } else {
            $stmtPlanta = mysqli_prepare($conn, 'UPDATE bomnova SET planta = ? WHERE ' . implode(' AND ', $condPlanta));
            mysqli_stmt_bind_param($stmtPlanta, $tiposPlanta, ...$paramsPlanta);
            mysqli_stmt_execute($stmtPlanta);
            $qtdPlanta = mysqli_stmt_affected_rows($stmtPlanta);
            mysqli_stmt_close($stmtPlanta);
        }
    }
    header('Location: bomnova.php?' . ($erroPlanta !== '' ? 'planta_erro=' . $erroPlanta . ($erroPlanta === 'duplicada' ? '&planta_dup=' . urlencode($listaDupPlanta) : '') : 'planta_alterada=' . (int) $qtdPlanta . '&planta_para=' . urlencode($plantaPara)));
    exit;
}

// (Mantidos como fallback caso o JS não carregue — recarregam a página normalmente.)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'toggle_mrp') {
    exigirComprador();
    $campos = ['planta', 'projeto', 'material', 'tipo', 'fornecedor', 'codigo_componente', 'pn', 'descricao', 'consumo', 'um'];
    $valoresOriginais = [];
    foreach ($campos as $campo) {
        $valoresOriginais[] = (string) ($_POST['orig_' . $campo] ?? '');
    }

    $mrpAtual = strtoupper(trim((string) ($_POST['mrp_atual'] ?? '')));
    $novoMrp = ($mrpAtual === 'N') ? 'S' : 'N';
    // Regra obrigatória: MRP=N sempre força Planejamento=N junto. Ao reabrir
    // (voltar pra S), reseta Planejamento pra S também (estado "tudo normal"
    // por padrão — quem quiser desligar só o planejamento, faz isso depois,
    // com o botão de Planejamento).
    $novoPlanejamento = ($novoMrp === 'N') ? 'N' : 'S';
    // Reativar (N → S) não pode criar duplicata de outra linha ativa (mesma trava do clique normal)
    if ($novoMrp === 'S' && ridLinhaBomnova() > 0
        && existeDuplicataAtivaBomnova($conn, (string) ($_POST['orig_material'] ?? ''), (string) ($_POST['orig_codigo_componente'] ?? ''), (string) ($_POST['orig_planta'] ?? ''), ridLinhaBomnova())) {
        header('Location: bomnova.php?busca=' . urlencode((string) ($_POST['orig_codigo_componente'] ?? '')) . '&mrp_duplicada=1');
        exit;
    }

    $condicoes = array_map(fn($campo) => "COALESCE($campo, '') = ?", $campos); if (ridLinhaBomnova() > 0) { $condicoes = ['_tidb_rowid = ' . ridLinhaBomnova()]; $valoresOriginais = []; }
    $sqlToggle = "UPDATE bomnova SET mrp = ?, planejamento = ? WHERE " . implode(' AND ', $condicoes) . " LIMIT 1";

    $stmtToggle = mysqli_prepare($conn, $sqlToggle);
    $tiposToggle = str_repeat('s', 2 + count($valoresOriginais));
    $parametrosToggle = array_merge([$novoMrp, $novoPlanejamento], $valoresOriginais);
    mysqli_stmt_bind_param($stmtToggle, $tiposToggle, ...$parametrosToggle);
    mysqli_stmt_execute($stmtToggle);
    $linhasAfetadas = mysqli_stmt_affected_rows($stmtToggle);
    mysqli_stmt_close($stmtToggle);

    $paginaVolta = (int) ($_POST['pagina_atual'] ?? 1);
    $buscaVolta = (string) ($_POST['busca_atual'] ?? '');
    $projetoVolta = (string) ($_POST['projeto_atual'] ?? '');
    $fornecedorVolta = (string) ($_POST['fornecedor_atual'] ?? '');
    $flag = $linhasAfetadas > 0 ? 'mrp_ok' : 'mrp_erro';
    header('Location: bomnova.php?pagina=' . $paginaVolta . '&busca=' . urlencode($buscaVolta) . '&projeto=' . urlencode($projetoVolta) . '&fornecedor=' . urlencode($fornecedorVolta) . '&modelo=' . urlencode((string) ($_POST['modelo_atual'] ?? '')) . '&' . $flag . '=1');
    exit;
}

// Toggle do Planejamento (S/N) — só tem efeito quando MRP=S (se MRP=N, o
// planejamento já está travado em N pela regra acima, e essa ação nem deveria
// ser possível de clicar, mas a trava é reforçada aqui no servidor também).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'toggle_planejamento') {
    exigirComprador();
    $campos = ['planta', 'projeto', 'material', 'tipo', 'fornecedor', 'codigo_componente', 'pn', 'descricao', 'consumo', 'um'];
    $valoresOriginais = [];
    foreach ($campos as $campo) {
        $valoresOriginais[] = (string) ($_POST['orig_' . $campo] ?? '');
    }

    $mrpAtualPlan = strtoupper(trim((string) ($_POST['mrp_atual'] ?? '')));
    $planejamentoAtual = strtoupper(trim((string) ($_POST['planejamento_atual'] ?? '')));

    if ($mrpAtualPlan === 'N') {
        $flag = 'planejamento_bloqueado';
    } else {
        $novoPlanejamentoToggle = ($planejamentoAtual === 'N') ? 'S' : 'N';
        $condicoes = array_map(fn($campo) => "COALESCE($campo, '') = ?", $campos); if (ridLinhaBomnova() > 0) { $condicoes = ['_tidb_rowid = ' . ridLinhaBomnova()]; $valoresOriginais = []; }
        $sqlToggle = "UPDATE bomnova SET planejamento = ? WHERE mrp = 'S' AND " . implode(' AND ', $condicoes) . " LIMIT 1";

        $stmtToggle = mysqli_prepare($conn, $sqlToggle);
        $tiposToggle = str_repeat('s', 1 + count($valoresOriginais));
        $parametrosToggle = array_merge([$novoPlanejamentoToggle], $valoresOriginais);
        mysqli_stmt_bind_param($stmtToggle, $tiposToggle, ...$parametrosToggle);
        mysqli_stmt_execute($stmtToggle);
        $linhasAfetadas = mysqli_stmt_affected_rows($stmtToggle);
        mysqli_stmt_close($stmtToggle);
        $flag = $linhasAfetadas > 0 ? 'planejamento_ok' : 'planejamento_erro';
    }

    $paginaVolta = (int) ($_POST['pagina_atual'] ?? 1);
    $buscaVolta = (string) ($_POST['busca_atual'] ?? '');
    $projetoVolta = (string) ($_POST['projeto_atual'] ?? '');
    $fornecedorVolta = (string) ($_POST['fornecedor_atual'] ?? '');
    header('Location: bomnova.php?pagina=' . $paginaVolta . '&busca=' . urlencode($buscaVolta) . '&projeto=' . urlencode($projetoVolta) . '&fornecedor=' . urlencode($fornecedorVolta) . '&modelo=' . urlencode((string) ($_POST['modelo_atual'] ?? '')) . '&' . $flag . '=1');
    exit;
}

// ---------- Sincronizar Net Price / Moeda a partir da Programação ----------
// Para cada componente, pega na Programação a linha com Preço preenchido (> 0)
// e a data MAIS FUTURA (o pedido mais distante vale — ex.: hoje 0,05, mas há
// pedido pra jan/2027 com outro preço -> usa o de jan/2027). Empate na mesma
// data: vale a linha lançada por último. O Preço da Programação é NET (sem
// impostos), então vai direto pro Net Price; a Moeda vem junto (vazia = BRL).
// Atualiza TODAS as linhas da BOM daquele componente. Componente sem preço na
// Programação não é tocado (mantém o Net Price digitado à mão).
$resultadoSyncPreco = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'sincronizar_precos_programacao') {
    exigirComprador();
    $origemPrecos = "
        SELECT comp, preco, moeda, data FROM (
            SELECT TRIM(codigo_componente) AS comp,
                   ROUND(preco, 4) AS preco,
                   COALESCE(NULLIF(UPPER(TRIM(moeda)), ''), 'BRL') AS moeda,
                   data,
                   ROW_NUMBER() OVER (PARTITION BY TRIM(codigo_componente) ORDER BY data DESC, id DESC) AS ordem
            FROM programacao
            WHERE preco IS NOT NULL AND preco > 0
              AND codigo_componente IS NOT NULL AND TRIM(codigo_componente) <> ''
        ) t WHERE ordem = 1
    ";
    try {
        // Antes de gravar: lista o que vai mudar (pra mostrar no resumo)
        $resMudancas = mysqli_query($conn, "
            SELECT x.comp, x.preco, x.moeda, x.data,
                   MAX(b.net_price) AS net_antigo, MAX(COALESCE(b.moeda, '')) AS moeda_antiga
            FROM bomnova b
            JOIN ($origemPrecos) x ON TRIM(b.codigo_componente) = x.comp
            WHERE b.net_price IS NULL
               OR CAST(b.net_price AS DECIMAL(20,4)) <> x.preco
               OR COALESCE(UPPER(TRIM(b.moeda)), '') <> x.moeda
            GROUP BY x.comp, x.preco, x.moeda, x.data
            ORDER BY x.comp
        ");
        $mudancas = [];
        while ($m = mysqli_fetch_assoc($resMudancas)) { $mudancas[] = $m; }

        $resTotalComp = mysqli_query($conn, "
            SELECT COUNT(DISTINCT x.comp) AS total
            FROM bomnova b JOIN ($origemPrecos) x ON TRIM(b.codigo_componente) = x.comp
        ");
        $totalComponentesComPreco = (int) (mysqli_fetch_assoc($resTotalComp)['total'] ?? 0);

        mysqli_query($conn, "
            UPDATE bomnova b
            JOIN ($origemPrecos) x ON TRIM(b.codigo_componente) = x.comp
            SET b.net_price = x.preco, b.moeda = x.moeda
        ");
        $linhasBomAtualizadas = mysqli_affected_rows($conn);
        mysqli_commit($conn);

        $resultadoSyncPreco = [
            'ok' => true,
            'componentes' => $totalComponentesComPreco,
            'linhas' => $linhasBomAtualizadas,
            'mudancas' => $mudancas,
        ];
    } catch (Throwable $erroSyncPreco) {
        @mysqli_rollback($conn);
        $resultadoSyncPreco = ['ok' => false, 'erro' => $erroSyncPreco->getMessage()];
    }
}

// ---------- Inclusão manual de uma linha na BOM (além do CSV) ----------
// Preenche todas as colunas da BOM pela tela. Componente e Planta são obrigatórios.
// Números aceitam "1,5" ou "1.5" (ponto sozinho = decimal). Moeda vazia = BRL.
// MRP padrão S; MRP = N força Planejamento = N (mesma regra do resto da tela).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'inserir_manual_bomnova') {
    exigirComprador();
    $txt = function (string $campo): ?string {
        $v = trim((string) ($_POST[$campo] ?? ''));
        return $v !== '' ? $v : null;
    };
    $num = function (string $campo, ?bool &$invalido) {
        $v = trim((string) ($_POST[$campo] ?? ''));
        if ($v === '') { return null; }
        $n = parseNumeroBomnovaTax($v);
        if ($n === null) { $invalido = true; return null; }
        return rtrim(rtrim(number_format($n, 6, '.', ''), '0'), '.');
    };

    $invalido = false;
    $componenteNovo = $txt('m_codigo_componente');
    $consumoNovo = $num('m_consumo', $invalido);
    $netNovo = $num('m_net_price', $invalido);
    $ipiNovo = $num('m_ipi', $invalido);
    $pisNovo = $num('m_pis', $invalido);
    $cofinsNovo = $num('m_cofins', $invalido);
    $icmsNovo = $num('m_icms', $invalido);
    $moedaNovo = strtoupper((string) ($txt('m_moeda') ?? 'BRL'));
    $mrpNovo = strtoupper((string) ($_POST['m_mrp'] ?? 'S')) === 'N' ? 'N' : 'S';
    $planNovo = $mrpNovo === 'N' ? 'N' : (strtoupper((string) ($_POST['m_planejamento'] ?? 'S')) === 'N' ? 'N' : 'S');

    $flagInserir = 'inserir_erro=1';
    $buscaVoltaNovo = (string) ($componenteNovo ?? '');
    $plantaNovo = $txt('m_planta') !== null ? normalizarPlantaMrp((string) $txt('m_planta')) : null;
    if ($componenteNovo !== null && $plantaNovo === null) {
        // Planta obrigatória
        $flagInserir = 'inserir_sem_planta=1';
        $componenteNovo = null;
    } elseif ($componenteNovo !== null && $mrpNovo !== 'N') {
        // Trava: já existe linha ATIVA com o mesmo Material + Componente + Planta → não duplica
        $materialDup = (string) ($txt('m_material') ?? '');
        $stmtDup = mysqli_prepare($conn, "SELECT 1 FROM bomnova WHERE UPPER(TRIM(COALESCE(material, ''))) = UPPER(?) AND UPPER(TRIM(codigo_componente)) = UPPER(?) AND UPPER(TRIM(COALESCE(planta, ''))) = UPPER(?) AND (mrp IS NULL OR UPPER(TRIM(mrp)) <> 'N') LIMIT 1");
        mysqli_stmt_bind_param($stmtDup, 'sss', $materialDup, $componenteNovo, $plantaNovo);
        mysqli_stmt_execute($stmtDup);
        $jaExisteDup = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtDup)) !== null;
        mysqli_stmt_close($stmtDup);
        if ($jaExisteDup) {
            $flagInserir = 'inserir_duplicada=1';
            $componenteNovo = null;
        }
    }
    if ($componenteNovo !== null && !$invalido) {
        $stmtNovo = mysqli_prepare($conn, "
            INSERT INTO bomnova (planta, projeto, material, tipo, fornecedor, codigo_componente, pn, modelo, descricao,
                                 consumo, um, net_price, ipi, pis, cofins, icms, moeda, mrp, planejamento, ncm, comprador)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $valoresNovo = [
            $plantaNovo, $txt('m_projeto'), $txt('m_material'), $txt('m_tipo'), $txt('m_fornecedor'),
            $componenteNovo, $txt('m_pn'), $txt('m_modelo'), $txt('m_descricao'),
            $consumoNovo, $txt('m_um'), $netNovo, $ipiNovo, $pisNovo, $cofinsNovo, $icmsNovo,
            $moedaNovo, $mrpNovo, $planNovo, $txt('m_ncm'), $txt('m_comprador'),
        ];
        mysqli_stmt_bind_param($stmtNovo, str_repeat('s', count($valoresNovo)), ...$valoresNovo);
        try {
            mysqli_stmt_execute($stmtNovo);
            $flagInserir = 'inserido=1';
        } catch (Throwable $erroNovo) {
            error_log('Erro ao inserir linha manual na BOM: ' . $erroNovo->getMessage());
        }
        mysqli_stmt_close($stmtNovo);
    }

    // Volta filtrando pelo componente recém-incluído, pra conferir na hora
    header('Location: bomnova.php?busca=' . urlencode($buscaVoltaNovo) . '&' . $flagInserir);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['arquivo_csv'])) {
    exigirComprador();
    $arquivo = $_FILES['arquivo_csv']['tmp_name'];

    if ($_FILES['arquivo_csv']['error'] !== UPLOAD_ERR_OK) {
        $mensagens[] = "❌ Erro no upload do arquivo.";
    } else {
        $handle = fopen($arquivo, 'r');

        if ($handle === false) {
            $mensagens[] = "❌ Não foi possível abrir o arquivo.";
        } else {
            $primeiraLinha = fgets($handle);
            rewind($handle);
            $separador = (substr_count($primeiraLinha, ';') > substr_count($primeiraLinha, ',')) ? ';' : ',';

            $cabecalho = fgetcsv($handle, 0, $separador, '"', '\\');
            if ($cabecalho === false) {
                $mensagens[] = "❌ Arquivo vazio ou inválido.";
            } else {
                // O Excel costuma gravar um BOM (marcador invisível) na primeira célula do CSV.
                if (isset($cabecalho[0])) {
                    $cabecalho[0] = preg_replace('/^\xEF\xBB\xBF/', '', $cabecalho[0]);
                }

                $cabecalho = array_map(function($c) {
                    return strtolower(trim($c));
                }, $cabecalho);

                // ---------- TRAVA: toda linha precisa de Material, Componente, Descrição e
                // Quantidade (consumo). Confere o arquivo INTEIRO antes de gravar qualquer
                // coisa (e antes do "Limpar tabela") — se faltar em alguma linha, nada é importado.
                $posDepoisCabecalho = ftell($handle);
                $obrigatorios = [
                    'Material'   => ['material'],
                    'Planta'     => ['planta'],
                    'Componente' => ['codigo_componente', 'componente', 'codigo do componente', 'codigo componente', 'part number'],
                    'Descrição'  => ['descricao', 'description'],
                    'Quantidade' => ['consumo', 'quantidade'],
                ];
                $cabNormTrava = array_map(fn($c) => normalizarCabecalhoBomnova((string) $c), $cabecalho);
                $colunaTrava = [];
                $colunasAusentes = [];
                foreach ($obrigatorios as $rotuloTrava => $nomesTrava) {
                    $colunaTrava[$rotuloTrava] = null;
                    foreach ($nomesTrava as $nomeTrava) {
                        $posTrava = array_search(normalizarCabecalhoBomnova($nomeTrava), $cabNormTrava, true);
                        if ($posTrava !== false) { $colunaTrava[$rotuloTrava] = $posTrava; break; }
                    }
                    if ($colunaTrava[$rotuloTrava] === null) { $colunasAusentes[] = $rotuloTrava; }
                }
                $linhasComFalta = [];
                if (!$colunasAusentes) {
                    $numTrava = 1;
                    while (($linhaTrava = fgetcsv($handle, 0, $separador, '"', '\\')) !== false) {
                        $numTrava++;
                        if (count(array_filter($linhaTrava, fn($v) => trim((string) $v) !== '')) === 0) {
                            continue; // linha totalmente vazia: ignorada normalmente
                        }
                        $faltaNaLinha = [];
                        foreach ($colunaTrava as $rotuloTrava => $posTrava) {
                            $valorTrava = trim((string) ($linhaTrava[$posTrava] ?? ''));
                            if ($valorTrava === '' || ($rotuloTrava === 'Quantidade' && parseNumeroBr($valorTrava) === null)) {
                                $faltaNaLinha[] = $rotuloTrava;
                            }
                        }
                        if ($faltaNaLinha) {
                            $linhasComFalta[] = "linha $numTrava: falta " . implode(', ', $faltaNaLinha);
                        }
                    }
                    fseek($handle, $posDepoisCabecalho);
                }
                $csvBloqueado = false;
                if ($colunasAusentes) {
                    $csvBloqueado = true;
                    $mensagens[] = "❌ Importação bloqueada: o CSV não tem a(s) coluna(s) " . implode(', ', $colunasAusentes) . ". Nada foi importado.";
                } elseif ($linhasComFalta) {
                    $csvBloqueado = true;
                    $mensagens[] = "❌ Importação bloqueada: " . count($linhasComFalta) . " linha(s) sem Material, Planta, Componente, Descrição ou Quantidade. Corrija o arquivo e importe de novo — nada foi importado.";
                    foreach (array_slice($linhasComFalta, 0, 15) as $msgFalta) {
                        $mensagens[] = "⚠️ " . $msgFalta;
                    }
                    if (count($linhasComFalta) > 15) {
                        $mensagens[] = "… e mais " . (count($linhasComFalta) - 15) . " linha(s).";
                    }
                }

                // Coluna sem nome no cabeçalho: os valores dela são ignorados — avisa qual é
                $colunasSemNome = [];
                foreach ($cabecalho as $idxCab => $nomeCab) {
                    if (trim((string) $nomeCab) === '') { $colunasSemNome[] = $idxCab + 1; }
                }
                if (!$csvBloqueado && $colunasSemNome) {
                    $mensagens[] = "⚠️ Coluna(s) sem nome no cabeçalho (posição " . implode(', ', $colunasSemNome) . ") — os valores dela(s) foram ignorados. Se for a unidade, chame a coluna de U.M.";
                }

                if (!$csvBloqueado) {
                // (Opção "Limpar tabela antes de importar" removida: a importação só acrescenta linhas.)

                // Insere em lotes (várias linhas por comando INSERT) para reduzir o número
                // de viagens de rede até o banco — essencial em conexões de alta latência
                // como TiDB Cloud, onde 1 INSERT por linha pode causar timeout do gateway.
                $tamanhoLote = 200;
                $lote = [];

                $flushLote = function () use ($conn, &$lote, &$importados, &$erros, &$mensagens) {
                    if (empty($lote)) {
                        return;
                    }
                    $linhasSql = [];
                    foreach ($lote as $valores) {
                        $escapados = array_map(function ($v) use ($conn) {
                            return $v === null ? 'NULL' : "'" . mysqli_real_escape_string($conn, (string) $v) . "'";
                        }, $valores);
                        $linhasSql[] = '(' . implode(', ', $escapados) . ')';
                    }
                    $sql = "INSERT INTO bomnova (planta, projeto, material, tipo, fornecedor, codigo_componente, pn, descricao, consumo, um, net_price, ipi, pis, cofins, icms, moeda, modelo, mrp, planejamento, ncm, comprador) VALUES "
                        . implode(', ', $linhasSql);

                    if (mysqli_query($conn, $sql)) {
                        $importados += count($lote);
                    } else {
                        $erros += count($lote);
                        $mensagens[] = "⚠️ Erro ao inserir um lote de " . count($lote) . " linha(s): " . mysqli_error($conn);
                    }
                    $lote = [];
                };

                mysqli_autocommit($conn, false);

                $agrupadas = [];      // chave material|componente|planta|mrp => valores da linha
                $somadasArquivo = 0;  // linhas do arquivo somadas numa linha anterior
                $jaNaBom = [];        // combinações que já estavam na BOM (não gravadas)

                $linhaNum = 1;
                while (($linha = fgetcsv($handle, 0, $separador, '"', '\\')) !== false) {
                    $linhaNum++;

                    if (count(array_filter($linha, fn($v) => trim((string) $v) !== '')) === 0) {
                        continue; // linha totalmente vazia (comum no fim do CSV exportado do Excel)
                    }

                    if (count($linha) !== count($cabecalho)) {
                        $erros++;
                        $mensagens[] = "⚠️ Linha $linhaNum ignorada (número de colunas não confere).";
                        continue;
                    }

                    $dados = array_combine($cabecalho, $linha);
                    // Também indexa por nome "normalizado" (sem acento, espaço, %, ponto,
                    // sublinhado...) pra aceitar cabeçalhos como "Net Price", "NET_PRICE",
                    // "IPI %", "Descrição", "U.M." — inclusive o próprio CSV exportado
                    // por esta tela, que antes não era reconhecido na reimportação.
                    $dadosNorm = [];
                    foreach ($dados as $chaveCab => $valorCab) {
                        $dadosNorm[normalizarCabecalhoBomnova((string) $chaveCab)] = $valorCab;
                    }
                    $pegar = function (string ...$nomes) use ($dados, $dadosNorm) {
                        foreach ($nomes as $nome) {
                            if (array_key_exists($nome, $dados)) { return $dados[$nome]; }
                            $n = normalizarCabecalhoBomnova($nome);
                            if (array_key_exists($n, $dadosNorm)) { return $dadosNorm[$n]; }
                        }
                        return null;
                    };

                    $planta = isset($dados['planta']) && trim((string) $dados['planta']) !== '' ? normalizarPlantaMrp((string) $dados['planta']) : null;
                    $projeto = $dados['projeto'] ?? null;
                    $material = $dados['material'] ?? null;
                    $tipo = $dados['tipo'] ?? null;
                    $fornecedor = $dados['fornecedor'] ?? null;
                    $codigo_componente = $pegar('codigo_componente', 'componente', 'codigo do componente', 'codigo componente', 'part number');
                    $pn = $pegar('pn');
                    $descricao = $pegar('descricao', 'description');
                    $consumoBruto = $pegar('consumo', 'quantidade') ?? '';
                    $consumo = $consumoBruto !== '' ? parseNumeroBr((string) $consumoBruto) : null;
                    $um = $pegar('um', 'unidade');
                    // Net Price e os impostos (%) são opcionais no CSV — se não vierem,
                    // ficam em branco e podem ser digitados depois direto na tela.
                    $netPriceBruto = trim((string) ($pegar('net_price', 'net price', 'preco liquido', 'preco net') ?? ''));
                    $netPrice = $netPriceBruto !== '' ? parseNumeroBomnovaTax((string) $netPriceBruto) : null;
                    $ipiBruto = trim((string) ($pegar('ipi') ?? ''));
                    $ipi = $ipiBruto !== '' ? parseNumeroBomnovaTax((string) $ipiBruto) : null;
                    $pisBruto = trim((string) ($pegar('pis') ?? ''));
                    $pis = $pisBruto !== '' ? parseNumeroBomnovaTax((string) $pisBruto) : null;
                    $cofinsBruto = trim((string) ($pegar('cofins') ?? ''));
                    $cofins = $cofinsBruto !== '' ? parseNumeroBomnovaTax((string) $cofinsBruto) : null;
                    $icmsBruto = trim((string) ($pegar('icms') ?? ''));
                    $icms = $icmsBruto !== '' ? parseNumeroBomnovaTax((string) $icmsBruto) : null;
                    // Moeda opcional no CSV — sem ela (ou vazia), entra BRL.
                    $moeda = strtoupper(trim((string) ($pegar('moeda', 'currency') ?? '')));
                    $moeda = $moeda !== '' ? $moeda : 'BRL';
                    // Modelo opcional no CSV. Sem ele, fica vazio (preenchido pelo SQL de
                    // equivalência material -> modelo, ou por duplo clique).
                    $modelo = trim((string) ($pegar('modelo') ?? ''));
                    $modelo = $modelo !== '' ? $modelo : null;
                    // NCM opcional no CSV
                    $ncm = trim((string) ($pegar('ncm') ?? ''));
                    $ncm = $ncm !== '' ? $ncm : null;
                    // Comprador opcional no CSV
                    $comprador = trim((string) ($pegar('comprador', 'buyer') ?? ''));
                    $comprador = $comprador !== '' ? $comprador : null;
                    $mrp = $pegar('mrp');
                    if ($mrp !== null) {
                        $mrp = strtoupper(trim($mrp));
                    }
                    // Planejamento é opcional no CSV. Se mrp='N', é sempre forçado
                    // 'N' junto (não dá pra ter mrp=N com planejamento=S). Se mrp='S'
                    // e a coluna não vier no arquivo (ou vier com valor inválido),
                    // assume 'S' — comportamento igual ao que já existia antes dessa
                    // coluna existir.
                    $planejamentoBruto = $pegar('planejamento', 'plan');
                    $planejamento = $planejamentoBruto !== null ? strtoupper(trim($planejamentoBruto)) : null;
                    if ($mrp === 'N') {
                        $planejamento = 'N';
                    } elseif ($planejamento !== 'S' && $planejamento !== 'N') {
                        $planejamento = 'S';
                    }

                    // Mesmo Material + Componente + Planta repetido no arquivo: vira UMA linha
                    // só, com o consumo SOMADO (ex.: consumo 1 + consumo 1 = 2). Os outros campos
                    // vêm da 1ª linha (campo vazio é completado pelas linhas seguintes).
                    $valoresLinha = [$planta, $projeto, $material, $tipo, $fornecedor, $codigo_componente, $pn, $descricao, $consumo, $um, $netPrice, $ipi, $pis, $cofins, $icms, $moeda, $modelo, $mrp, $planejamento, $ncm, $comprador];
                    $chaveLinha = mb_strtoupper(trim((string) $material), 'UTF-8') . '|' . mb_strtoupper(trim((string) $codigo_componente), 'UTF-8') . '|' . mb_strtoupper(trim((string) $planta), 'UTF-8') . '|' . ($mrp === 'N' ? 'N' : 'S');
                    if (!isset($agrupadas[$chaveLinha])) {
                        $agrupadas[$chaveLinha] = $valoresLinha;
                    } else {
                        $agrupadas[$chaveLinha][8] = (float) $agrupadas[$chaveLinha][8] + (float) $consumo;
                        foreach ($valoresLinha as $iCampo => $vCampo) {
                            if ($iCampo !== 8 && ($agrupadas[$chaveLinha][$iCampo] === null || $agrupadas[$chaveLinha][$iCampo] === '') && $vCampo !== null && $vCampo !== '') {
                                $agrupadas[$chaveLinha][$iCampo] = $vCampo;
                            }
                        }
                        $somadasArquivo++;
                    }
                }

                // Já existe na BOM (linha ATIVA com o mesmo Material + Componente + Planta):
                // não grava de novo — senão a BOM ficaria com a linha duplicada.
                $existentesBom = [];
                $materiaisArquivoBom = array_values(array_unique(array_filter(array_map(fn($v) => trim((string) $v[2]), $agrupadas), fn($m) => $m !== '')));
                foreach (array_chunk($materiaisArquivoBom, 400) as $blocoMat) {
                    $phMat = implode(',', array_fill(0, count($blocoMat), '?'));
                    $stmtExist = mysqli_prepare($conn, "SELECT UPPER(TRIM(material)) AS m, UPPER(TRIM(codigo_componente)) AS c, UPPER(TRIM(COALESCE(planta, ''))) AS p FROM bomnova WHERE TRIM(material) IN ($phMat) AND (mrp IS NULL OR UPPER(TRIM(mrp)) <> 'N')");
                    mysqli_stmt_bind_param($stmtExist, str_repeat('s', count($blocoMat)), ...$blocoMat);
                    mysqli_stmt_execute($stmtExist);
                    foreach (mysqli_fetch_all(mysqli_stmt_get_result($stmtExist), MYSQLI_ASSOC) as $le) {
                        $existentesBom[$le['m'] . '|' . $le['c'] . '|' . $le['p'] . '|S'] = true;
                    }
                    mysqli_stmt_close($stmtExist);
                }
                foreach ($agrupadas as $chaveLinha => $valoresLinha) {
                    if (isset($existentesBom[$chaveLinha])) {
                        $jaNaBom[] = trim((string) $valoresLinha[2]) . ' / ' . trim((string) $valoresLinha[5]) . (trim((string) $valoresLinha[0]) !== '' ? ' (' . trim((string) $valoresLinha[0]) . ')' : '');
                        continue;
                    }
                    $lote[] = $valoresLinha;
                    if (count($lote) >= $tamanhoLote) {
                        $flushLote();
                    }
                }
                $flushLote();

                mysqli_commit($conn);
                mysqli_autocommit($conn, true);

                $mensagens[] = "✅ Importação concluída: $importados linha(s) importada(s), $erros erro(s).";
                if ($somadasArquivo > 0) {
                    $mensagens[] = "➕ $somadasArquivo linha(s) repetida(s) no arquivo (mesmo Material + Componente + Planta) foram juntadas numa linha só, com o consumo somado.";
                }
                if (!empty($jaNaBom)) {
                    $mensagens[] = "ℹ️ " . count($jaNaBom) . " linha(s) já estavam na BOM e não foram gravadas de novo (pra mudar consumo ou outro campo, use duplo clique na tela): " . implode('; ', array_slice($jaNaBom, 0, 20)) . (count($jaNaBom) > 20 ? '; …' : '') . '.';
                }
                } // fim do if (!$csvBloqueado)
            }
            fclose($handle);
        }
    }
}

$porPagina = 50;
$pagina = isset($_GET['pagina']) ? max(1, (int)$_GET['pagina']) : 1;
$offset = ($pagina - 1) * $porPagina;

$busca = isset($_GET['busca']) ? trim($_GET['busca']) : '';
$projetoFiltro = isset($_GET['projeto']) ? trim($_GET['projeto']) : '';
$fornecedorFiltro = isset($_GET['fornecedor']) ? trim($_GET['fornecedor']) : '';
$modeloFiltro = isset($_GET['modelo']) ? trim($_GET['modelo']) : '';

$condicoesWhere = [];
$params = [];
$tipos = '';

if ($busca !== '') {
    // Vários termos separados por ; , ou quebra de linha (ex.: colar uma lista de
    // componentes). Se for um termo só com espaços e todas as partes parecerem
    // códigos (letras/números com pelo menos um dígito), separa pelos espaços também.
    $termosBusca = array_values(array_filter(array_map('trim', preg_split('/[;,\r\n\t]+/', $busca)), 'strlen'));
    if (count($termosBusca) === 1 && preg_match('/\s/', $termosBusca[0])) {
        $partesEspaco = preg_split('/\s+/', $termosBusca[0]);
        $todasCodigos = true;
        foreach ($partesEspaco as $parteEspaco) {
            if (!preg_match('/^[A-Za-z0-9._\-\/]+$/', $parteEspaco) || !preg_match('/\d/', $parteEspaco)) {
                $todasCodigos = false;
                break;
            }
        }
        if ($todasCodigos) {
            $termosBusca = $partesEspaco;
        }
    }
    // Busca livre SEM diferenciar maiúscula/minúscula (o banco compara com
    // diferença por padrão — "7341-144b-00" não achava "7341-144B-00") e em
    // TODAS as colunas de texto da tela, inclusive PN, Tipo, Planta, Comprador,
    // Substitui e NCM (antes o PN nem entrava na busca).
    $colunasBuscaLivre = ['material', 'codigo_componente', 'pn', 'descricao', 'fornecedor', 'projeto', 'modelo', 'tipo', 'planta', 'comprador', 'substitui', 'ncm'];
    $condicoesBusca = [];
    foreach ($termosBusca as $termoBusca) {
        $condicoesBusca[] = '(' . implode(' OR ', array_map(fn($c) => "LOWER(COALESCE($c, '')) LIKE ?", $colunasBuscaLivre)) . ')';
        $buscaLike = '%' . mb_strtolower($termoBusca, 'UTF-8') . '%';
        foreach ($colunasBuscaLivre as $_c) {
            $params[] = $buscaLike;
            $tipos .= 's';
        }
    }
    if (!empty($condicoesBusca)) {
        $condicoesWhere[] = '(' . implode(' OR ', $condicoesBusca) . ')';
    }
}
if ($projetoFiltro !== '') {
    $condicoesWhere[] = "projeto = ?";
    $params[] = $projetoFiltro;
    $tipos .= 's';
}
if ($fornecedorFiltro !== '') {
    $condicoesWhere[] = "fornecedor = ?";
    $params[] = $fornecedorFiltro;
    $tipos .= 's';
}
if ($modeloFiltro !== '') {
    $condicoesWhere[] = "TRIM(modelo) = ?";
    $params[] = $modeloFiltro;
    $tipos .= 's';
}

$where = !empty($condicoesWhere) ? ('WHERE ' . implode(' AND ', $condicoesWhere)) : '';
$temFiltro = $where !== '';

// Listas pra popular os selects de Projeto e Fornecedor — sempre traz TODOS os
// valores distintos existentes na base (não filtra pelos filtros já aplicados),
// pra não esconder opção nenhuma do dropdown enquanto o usuário troca de filtro.
$projetosDisponiveis = [];
$resProjetosDisp = mysqli_query($conn, "SELECT DISTINCT projeto FROM bomnova WHERE projeto IS NOT NULL AND projeto <> '' ORDER BY projeto");
if ($resProjetosDisp) {
    while ($linhaProjeto = mysqli_fetch_assoc($resProjetosDisp)) {
        $projetosDisponiveis[] = $linhaProjeto['projeto'];
    }
}

// Quantidade de linhas da BOM por projeto — usado só pra avisar o usuário
// quantas linhas serão excluídas antes de confirmar a exclusão em massa.
$contagemPorProjetoBomnova = [];
$resContagemProjeto = mysqli_query($conn, "SELECT projeto, COUNT(*) AS qtd FROM bomnova WHERE projeto IS NOT NULL AND projeto <> '' GROUP BY projeto");
if ($resContagemProjeto) {
    while ($linhaContagem = mysqli_fetch_assoc($resContagemProjeto)) {
        $contagemPorProjetoBomnova[$linhaContagem['projeto']] = (int) $linhaContagem['qtd'];
    }
}
// Sugestões pra inclusão manual: plantas, materiais, tipos e U.M. já usados,
// e um mapa material -> (planta, projeto, tipo, modelo) pra pré-preencher.
$plantasDisponiveis = [];
$tiposDisponiveis = [];
$unidadesDisponiveis = [];
$dadosPorMaterial = [];
$resSugestoes = mysqli_query($conn, "
    SELECT TRIM(material) AS material, MAX(TRIM(planta)) AS planta, MAX(TRIM(projeto)) AS projeto,
           MAX(TRIM(tipo)) AS tipo, MAX(TRIM(modelo)) AS modelo
    FROM bomnova
    WHERE material IS NOT NULL AND TRIM(material) <> ''
    GROUP BY TRIM(material)
    ORDER BY TRIM(material)
");
if ($resSugestoes) {
    while ($l = mysqli_fetch_assoc($resSugestoes)) {
        $dadosPorMaterial[$l['material']] = ['planta' => $l['planta'] ?? '', 'projeto' => $l['projeto'] ?? '', 'tipo' => $l['tipo'] ?? '', 'modelo' => $l['modelo'] ?? ''];
    }
}
// Componente -> descrição (prefere linhas MRP ≠ N) e NCM já cadastrados, pra
// sugerir na inclusão manual quando o mesmo componente já existir na BOM.
$dadosPorComponente = [];
try {
    $resComp = mysqli_query($conn, "
        SELECT TRIM(codigo_componente) AS codigo,
               COALESCE(MAX(CASE WHEN mrp IS NULL OR UPPER(TRIM(mrp)) <> 'N' THEN NULLIF(TRIM(descricao), '') END), MAX(NULLIF(TRIM(descricao), ''))) AS descricao,
               MAX(NULLIF(TRIM(ncm), '')) AS ncm
        FROM bomnova
        WHERE codigo_componente IS NOT NULL AND TRIM(codigo_componente) <> ''
        GROUP BY TRIM(codigo_componente)
    ");
    while ($resComp && ($l = mysqli_fetch_assoc($resComp))) {
        $dadosPorComponente[$l['codigo']] = ['descricao' => $l['descricao'] ?? '', 'ncm' => $l['ncm'] ?? ''];
    }
} catch (Throwable $e) {
    error_log('BOM: sugestões de componente indisponíveis: ' . $e->getMessage());
}
foreach ([['planta', 'plantasDisponiveis'], ['tipo', 'tiposDisponiveis'], ['um', 'unidadesDisponiveis']] as [$col, $var]) {
    $res = mysqli_query($conn, "SELECT DISTINCT TRIM($col) AS v FROM bomnova WHERE $col IS NOT NULL AND TRIM($col) <> '' ORDER BY v");
    if ($res) {
        while ($l = mysqli_fetch_assoc($res)) { ${$var}[] = $l['v']; }
    }
}

$fornecedoresDisponiveis = [];
$resFornecedoresDisp = mysqli_query($conn, "SELECT DISTINCT fornecedor FROM bomnova WHERE fornecedor IS NOT NULL AND fornecedor <> '' ORDER BY fornecedor");
if ($resFornecedoresDisp) {
    while ($linhaFornecedor = mysqli_fetch_assoc($resFornecedoresDisp)) {
        $fornecedoresDisponiveis[] = $linhaFornecedor['fornecedor'];
    }
}

// Fornecedores pro FILTRO — se um Projeto estiver escolhido, só os fornecedores dele
// (a lista completa acima continua sendo usada na sugestão do cadastro manual).
$fornecedoresFiltro = $fornecedoresDisponiveis;
if ($projetoFiltro !== '') {
    $fornecedoresFiltro = [];
    $stmtFornFiltro = mysqli_prepare($conn, "SELECT DISTINCT fornecedor FROM bomnova WHERE fornecedor IS NOT NULL AND fornecedor <> '' AND projeto = ? ORDER BY fornecedor");
    mysqli_stmt_bind_param($stmtFornFiltro, 's', $projetoFiltro);
    mysqli_stmt_execute($stmtFornFiltro);
    $resFornFiltro = mysqli_stmt_get_result($stmtFornFiltro);
    while ($linhaFornFiltro = mysqli_fetch_assoc($resFornFiltro)) {
        $fornecedoresFiltro[] = $linhaFornFiltro['fornecedor'];
    }
    mysqli_stmt_close($stmtFornFiltro);
    if ($fornecedorFiltro !== '' && !in_array($fornecedorFiltro, $fornecedoresFiltro, true)) {
        $fornecedoresFiltro[] = $fornecedorFiltro; // mantém o escolhido visível mesmo se trocar o projeto
    }
}

// Modelos pro filtro — se um Projeto estiver escolhido, só os modelos dele.
$modelosDisponiveis = [];
$sqlModelosDisp = "SELECT DISTINCT TRIM(modelo) AS modelo FROM bomnova WHERE modelo IS NOT NULL AND TRIM(modelo) <> ''"
    . ($projetoFiltro !== '' ? " AND projeto = ?" : '') . " ORDER BY modelo";
$stmtModelosDisp = mysqli_prepare($conn, $sqlModelosDisp);
if ($projetoFiltro !== '') {
    mysqli_stmt_bind_param($stmtModelosDisp, 's', $projetoFiltro);
}
mysqli_stmt_execute($stmtModelosDisp);
$resModelosDisp = mysqli_stmt_get_result($stmtModelosDisp);
while ($linhaModelo = mysqli_fetch_assoc($resModelosDisp)) {
    $modelosDisponiveis[] = $linhaModelo['modelo'];
}
mysqli_stmt_close($stmtModelosDisp);
if ($modeloFiltro !== '' && !in_array($modeloFiltro, $modelosDisponiveis, true)) {
    $modelosDisponiveis[] = $modeloFiltro; // mantém o escolhido visível mesmo se trocar o projeto
}

$sqlTotal = "SELECT COUNT(*) AS total FROM bomnova $where";
if ($temFiltro) {
    $stmtTotal = mysqli_prepare($conn, $sqlTotal);
    mysqli_stmt_bind_param($stmtTotal, $tipos, ...$params);
    mysqli_stmt_execute($stmtTotal);
    $resultTotal = mysqli_stmt_get_result($stmtTotal);
} else {
    $resultTotal = mysqli_query($conn, $sqlTotal);
}
$total = mysqli_fetch_assoc($resultTotal)['total'];
$totalPaginas = max(1, ceil($total / $porPagina));

// Exportação CSV: traz TODOS os registros filtrados (ignora a paginação da tela)
if (($_GET['exportar'] ?? '') === 'csv') {
    $sqlExport = "SELECT planta, projeto, material, tipo, fornecedor, codigo_componente, pn, modelo, descricao, ncm, consumo, um, comprador, net_price, ipi, pis, cofins, icms, moeda, mrp, planejamento, status, substitui
                  FROM bomnova $where
                  ORDER BY projeto, material, codigo_componente";
    if ($temFiltro) {
        $stmtExport = mysqli_prepare($conn, $sqlExport);
        mysqli_stmt_bind_param($stmtExport, $tipos, ...$params);
        mysqli_stmt_execute($stmtExport);
        $resultExport = mysqli_stmt_get_result($stmtExport);
    } else {
        $resultExport = mysqli_query($conn, $sqlExport);
    }

    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="bomnova-' . date('Y-m-d-His') . '.csv"');
    echo "\xEF\xBB\xBF";
    $saida = fopen('php://output', 'w');
    // Mesma sequência do cabeçalho da tela (NCM, que não aparece na tela, vai no fim)
    fputcsv($saida, ['Status', 'Planta', 'Projeto', 'Material', 'Modelo', 'Tipo', 'Fornecedor', 'Componente', 'Substitui', 'PN', 'Descrição', 'Consumo', 'U.M.', 'Comprador', 'Net Price', 'IPI %', 'PIS %', 'COFINS %', 'ICMS %', 'Preço', 'Moeda', 'MRP', 'Planejamento', 'Parâmetros', 'NCM'], ';', '"', '');
    // Coluna "Parâmetros": componentes que já têm cadastro em Parâmetros de Compra
    $comParametroExport = [];
    try {
        $resParamExport = mysqli_query($conn, "SELECT DISTINCT TRIM(codigo_componente) AS c FROM parametros_compra");
        while ($lpe = mysqli_fetch_assoc($resParamExport)) {
            $comParametroExport[(string) $lpe['c']] = true;
        }
    } catch (Throwable $e) {
        // sem a tabela de parâmetros: coluna sai em branco
    }
    while ($linhaExport = mysqli_fetch_assoc($resultExport)) {
        $pisExport = aplicarValorPadraoBomnova($linhaExport['pis'] ?? null, 'pis');
        $cofinsExport = aplicarValorPadraoBomnova($linhaExport['cofins'] ?? null, 'cofins');
        $precoExport = calcularPrecoBomnova(
            $linhaExport['net_price'], $linhaExport['ipi'], $pisExport, $cofinsExport, $linhaExport['icms']
        );
        $statusExport = (function ($l) {
            $mrpE = strtoupper(trim((string) ($l['mrp'] ?? '')));
            $planE = strtoupper(trim((string) ($l['planejamento'] ?? '')));
            if ($planE !== 'S' && $planE !== 'N') { $planE = $mrpE === 'N' ? 'N' : 'S'; }
            if ($mrpE === 'N' && $planE === 'N') { return 'Inativo'; }
            return strtolower(trim((string) ($l['status'] ?? ''))) === 'handover' ? 'Handover' : 'Project';
        })($linhaExport);
        fputcsv($saida, [
            $statusExport,
            $linhaExport['planta'], $linhaExport['projeto'], $linhaExport['material'], $linhaExport['modelo'] ?? '',
            $linhaExport['tipo'], $linhaExport['fornecedor'], $linhaExport['codigo_componente'],
            $linhaExport['substitui'] ?? '', $linhaExport['pn'], $linhaExport['descricao'],
            $linhaExport['consumo'], $linhaExport['um'], $linhaExport['comprador'] ?? '',
            formatarNumeroBomnovaTaxExibicao($linhaExport['net_price'] ?? null, BOMNOVA_CASAS_DECIMAIS['net_price']),
            formatarNumeroBomnovaTaxExibicao($linhaExport['ipi'] ?? null, BOMNOVA_CASAS_DECIMAIS['ipi']),
            formatarNumeroBomnovaTaxExibicao($pisExport, BOMNOVA_CASAS_DECIMAIS['pis']),
            formatarNumeroBomnovaTaxExibicao($cofinsExport, BOMNOVA_CASAS_DECIMAIS['cofins']),
            formatarNumeroBomnovaTaxExibicao($linhaExport['icms'] ?? null, BOMNOVA_CASAS_DECIMAIS['icms']),
            $precoExport !== null ? number_format($precoExport, 4, ',', '') : '',
            ($linhaExport['moeda'] ?? '') !== '' ? $linhaExport['moeda'] : 'BRL',
            $linhaExport['mrp'], $linhaExport['planejamento'],
            trim((string) ($linhaExport['codigo_componente'] ?? '')) === ''
                ? ''
                : (isset($comParametroExport[trim((string) $linhaExport['codigo_componente'])]) ? 'Cadastrado' : 'Não cadastrado'),
            $linhaExport['ncm'] ?? '',
        ], ';', '"', '');
    }
    fclose($saida);
    exit;
}

$sql = "SELECT _tidb_rowid AS rid, planta, projeto, material, tipo, fornecedor, codigo_componente, pn, modelo, descricao, ncm, consumo, um, comprador, net_price, ipi, pis, cofins, icms, moeda, mrp, planejamento, status, substitui
        FROM bomnova $where
        ORDER BY projeto, material, codigo_componente
        LIMIT ? OFFSET ?";

$stmt = mysqli_prepare($conn, $sql);
if ($temFiltro) {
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

// Coluna "Parâmetros": componentes desta página que já têm cadastro em Parâmetros de Compra
$comParametroCompra = [];
$codigosPaginaBom = array_values(array_unique(array_filter(array_map(fn($r) => trim((string) ($r['codigo_componente'] ?? '')), $rows), fn($c) => $c !== '')));
if ($codigosPaginaBom) {
    try {
        $stmtParamBom = mysqli_prepare($conn, "SELECT DISTINCT TRIM(codigo_componente) AS c FROM parametros_compra WHERE TRIM(codigo_componente) IN (" . implode(',', array_fill(0, count($codigosPaginaBom), '?')) . ")");
        mysqli_stmt_bind_param($stmtParamBom, str_repeat('s', count($codigosPaginaBom)), ...$codigosPaginaBom);
        mysqli_stmt_execute($stmtParamBom);
        $resParamBom = mysqli_stmt_get_result($stmtParamBom);
        while ($lp = mysqli_fetch_assoc($resParamBom)) {
            $comParametroCompra[(string) $lp['c']] = true;
        }
        mysqli_stmt_close($stmtParamBom);
    } catch (Throwable $e) {
        // sem a tabela de parâmetros: coluna fica em branco
    }
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <title>📦 BOM</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        body { background: #f4f6f9; padding: 20px; }
        .card { border-radius: 15px; box-shadow: 0 2px 20px rgba(0,0,0,0.08); }
        .bg-primary { background: linear-gradient(135deg, #667eea 0%, #764ba2 100%) !important; }
        .table th { background: #f8f9fa; white-space: nowrap; }
        .table td { white-space: nowrap; }
        .badge-mrp-s { background: #eaf8f0; color: #247a4d; }
        .status-toggle-btn { cursor: pointer; min-width: 74px; font-size: .75rem; }
        .badge-status-project { background: #fd7e14; color: #fff; }
        .badge-status-handover { background: #2f9e44; color: #fff; }
        .badge-status-inativo { background: #adb5bd; color: #fff; cursor: not-allowed; }
        .badge-mrp-n { background: #fff0f0; color: #c53535; }
        .mrp-toggle-btn {
            cursor: pointer;
            font: inherit;
            transition: opacity 0.15s, transform 0.1s;
        }
        .mrp-toggle-btn:hover { opacity: 0.75; }
        .mrp-toggle-btn:active { transform: scale(0.95); }
        summary { cursor: pointer; font-weight: 700; color: #405164; }

        .btn-remover-linha {
            border: none;
            background: none;
            color: #c53535;
            font-size: 1.05rem;
            cursor: pointer;
            line-height: 1;
        }
        .btn-remover-linha:hover { color: #a12727; }

        /* Tabela principal da BOM: fonte um pouco menor e mais respiro entre
           as colunas (são ~20 colunas, ficavam coladas umas nas outras). */
        .tabela-bom { font-size: 0.8rem; }
        .tabela-bom th,
        .tabela-bom td {
            padding: 0.4rem 0.75rem;
            vertical-align: middle;
        }
        .tabela-bom th { font-size: 0.78rem; }
        .tabela-bom th:first-child,
        .tabela-bom td:first-child { padding-left: 0.5rem; }
        .tabela-bom .inline-edit-input { font-size: 0.8rem; }
        .tabela-bom .mrp-toggle-btn { font-size: 0.75rem; }
        /* Larguras fixas por coluna (no <colgroup> da tabela), pra o espaço ficar
           distribuído por igual. Texto maior que a coluna vira "…" e aparece
           inteiro passando o mouse. */
        .tabela-bom { table-layout: fixed; width: 100%; min-width: 2255px; }
        .tabela-bom th, .tabela-bom td { overflow: hidden; text-overflow: ellipsis; padding: 0.4rem 0.6rem; }
        /* Colunas curtas centralizadas (Status, Planta, Consumo, U.M., Moeda, MRP, Plan, Parâmetros, Excluir) */
        .tabela-bom th:nth-child(1), .tabela-bom td:nth-child(1),
        .tabela-bom th:nth-child(2), .tabela-bom td:nth-child(2),
        .tabela-bom th:nth-child(12), .tabela-bom td:nth-child(12),
        .tabela-bom th:nth-child(13), .tabela-bom td:nth-child(13),
        .tabela-bom th:nth-child(n+21), .tabela-bom td:nth-child(n+21):not(:only-child) { text-align: center; }
    </style>
</head>
<body>
    <div class="container-fluid" style="max-width: 98vw;">
        <nav class="d-flex flex-wrap gap-2 mb-3" aria-label="Navegação do sistema">
                <a class="btn btn-outline-secondary btn-sm" href="index.php">🏠 Dashboard</a>
            <a class="btn btn-outline-secondary btn-sm" href="estoque.php">Estoque</a>
            <a class="btn btn-outline-secondary btn-sm" href="edi.php">EDI</a>
            <a class="btn btn-outline-secondary btn-sm" href="bomnova.php">BOM</a>
            <a class="btn btn-outline-secondary btn-sm" href="programacao.php">Programação</a>
            <a class="btn btn-outline-secondary btn-sm" href="parametros_compra.php">Parâmetros</a>
            <a class="btn btn-outline-secondary btn-sm" href="evolucao_geral.php">Evolução geral</a>
            <a class="btn btn-outline-secondary btn-sm" href="planejamento_compras.php">Planejamento de compras</a>
            <a class="btn btn-outline-secondary btn-sm" href="pedido_compra.php">📄 Pedido de Compra</a>
            <a class="btn btn-outline-secondary btn-sm" href="excesso.php">📦 Controle</a>
        </nav>
        <div class="card bg-primary text-white px-4 py-3 mb-3">
            <div class="d-flex flex-wrap align-items-baseline gap-3">
                <h1 class="h4 m-0">📦 BOM</h1>
                <span><?php echo number_format($total, 0, ',', '.'); ?> registro(s) na base</span>
            </div>
        </div>

        <?php if (isset($_GET['mrp_ok'])): ?>
            <div class="alert alert-success alert-dismissible fade show" role="alert">
                ✅ MRP atualizado.
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Fechar"></button>
            </div>
        <?php elseif (isset($_GET['mrp_duplicada'])): ?>
            <div class="alert alert-warning alert-dismissible fade show" role="alert">
                ⚠️ Não dá pra reativar: já existe outra linha ativa com esse Material + Componente + Planta. Ajuste o consumo nela.
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Fechar"></button>
            </div>
        <?php elseif (isset($_GET['mrp_erro'])): ?>
            <div class="alert alert-warning alert-dismissible fade show" role="alert">
                ⚠️ Não encontrei essa linha exata pra atualizar (os dados podem ter mudado desde que a página carregou — recarregue e tente de novo).
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Fechar"></button>
            </div>
        <?php elseif (isset($_GET['planejamento_ok'])): ?>
            <div class="alert alert-success alert-dismissible fade show" role="alert">
                ✅ Planejamento atualizado.
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Fechar"></button>
            </div>
        <?php elseif (isset($_GET['planejamento_erro'])): ?>
            <div class="alert alert-warning alert-dismissible fade show" role="alert">
                ⚠️ Não encontrei essa linha exata pra atualizar (os dados podem ter mudado desde que a página carregou — recarregue e tente de novo).
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Fechar"></button>
            </div>
        <?php elseif (isset($_GET['planejamento_bloqueado'])): ?>
            <div class="alert alert-warning alert-dismissible fade show" role="alert">
                ⚠️ Esse componente está com MRP=N — Planejamento já está travado em N junto. Reabra o MRP primeiro se quiser mudar isso.
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Fechar"></button>
            </div>
        <?php elseif (isset($_GET['excluido'])): ?>
            <div class="alert alert-success alert-dismissible fade show" role="alert">
                ✅ Linha excluída do BOM.
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Fechar"></button>
            </div>
        <?php elseif (isset($_GET['projeto_excluido'])): ?>
            <div class="alert alert-success alert-dismissible fade show" role="alert">
                ✅ <?php echo (int) $_GET['projeto_excluido']; ?> linha(s) do projeto excluída(s) da BOM.
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Fechar"></button>
            </div>
        <?php elseif (isset($_GET['planta_alterada'])): ?>
            <div class="alert alert-success alert-dismissible fade show" role="alert">
                ✅ Planta alterada para <strong><?php echo htmlspecialchars((string) ($_GET['planta_para'] ?? '')); ?></strong> em <?php echo (int) $_GET['planta_alterada']; ?> linha(s) da BOM.
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Fechar"></button>
            </div>
        <?php elseif (isset($_GET['planta_erro'])): ?>
            <div class="alert alert-warning alert-dismissible fade show" role="alert">
                ⚠️ <?php
                    $codErroPlanta = (string) ($_GET['planta_erro'] ?? '');
                    if ($codErroPlanta === 'duplicada') {
                        echo 'Nada foi alterado: a troca deixaria linhas ativas repetidas (mesmo Material + Componente na planta nova). Resolva antes (some o consumo numa linha e exclua ou inative a outra): ' . htmlspecialchars((string) ($_GET['planta_dup'] ?? ''));
                    } elseif ($codErroPlanta === 'sem_nova') {
                        echo 'Informe a nova planta.';
                    } else {
                        echo 'Escolha um projeto e/ou informe os componentes — a planta não é trocada na BOM inteira.';
                    }
                ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Fechar"></button>
            </div>
        <?php elseif (isset($_GET['projeto_excluir_erro'])): ?>
            <div class="alert alert-warning alert-dismissible fade show" role="alert">
                ⚠️ Não encontrei nenhuma linha desse projeto pra excluir.
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Fechar"></button>
            </div>
        <?php elseif (isset($_GET['inserido'])): ?>
            <div class="alert alert-success alert-dismissible fade show" role="alert">
                ✅ Linha incluída na BOM (a lista abaixo já está filtrada por esse componente).
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Fechar"></button>
            </div>
        <?php elseif (isset($_GET['inserir_erro'])): ?>
            <div class="alert alert-danger alert-dismissible fade show" role="alert">
                ❌ Não foi possível incluir: o Componente é obrigatório e os campos numéricos (Consumo, Net Price, IPI, PIS, COFINS, ICMS) precisam ser números.
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Fechar"></button>
            </div>
        <?php elseif (isset($_GET['inserir_sem_planta'])): ?>
            <div class="alert alert-danger alert-dismissible fade show" role="alert">
                ❌ Planta obrigatória: informe a planta da linha (ex.: 2401, 2402). Nada foi incluído.
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Fechar"></button>
            </div>
        <?php elseif (isset($_GET['inserir_duplicada'])): ?>
            <div class="alert alert-warning alert-dismissible fade show" role="alert">
                ⚠️ Já existe uma linha ativa com esse Material + Componente + Planta (a lista abaixo está filtrada nela). Nada foi incluído — edite o consumo da linha existente com duplo clique.
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Fechar"></button>
            </div>
        <?php elseif (isset($_GET['excluir_erro'])): ?>
            <div class="alert alert-warning alert-dismissible fade show" role="alert">
                ⚠️ Não encontrei essa linha exata pra excluir (os dados podem ter mudado desde que a página carregou — recarregue e tente de novo).
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Fechar"></button>
            </div>
        <?php endif; ?>

        <!-- Barra de ações compacta: um botão abre cada painel logo abaixo (um de cada vez) -->
        <div class="card p-2 mb-3 barra-acoes-bom" data-aberto="<?php echo (isset($_GET['inserir_erro']) || isset($_GET['inserir_sem_planta'])) ? 'novo' : (!empty($mensagens) ? 'importar' : ((isset($_GET['projeto_excluido']) || isset($_GET['projeto_excluir_erro']) || isset($_GET['planta_alterada']) || isset($_GET['planta_erro'])) ? 'excluir' : '')); ?>">
            <div class="d-flex flex-wrap align-items-center gap-2">
                <button type="button" class="btn btn-sm btn-outline-primary btn-painel" data-painel="importar">📥 Importar CSV</button>
                <button type="button" class="btn btn-sm btn-outline-secondary btn-painel" data-painel="novo">➕ Nova linha</button>
                <button type="button" class="btn btn-sm btn-outline-warning btn-painel" data-painel="excluir">⚡ Ações em massa</button>
                <div class="ms-auto">
                <form method="POST" class="m-0" title="Net Price e Moeda = preço (net) do pedido com a data mais futura na Programação. Preço vazio ou 0 é ignorado." onsubmit="return confirm('Puxar da Programação o preço do pedido mais futuro de cada componente e gravar no Net Price e na Moeda da BOM? Componentes sem preço na Programação não são alterados.');">
                    <input type="hidden" name="acao" value="sincronizar_precos_programacao">
                    <button type="submit" class="btn btn-outline-secondary btn-sm">🔄 Sincronizar preços da Programação</button>
                </form>
                </div>
            </div>
            <?php if ($resultadoSyncPreco !== null): ?>
                <?php if ($resultadoSyncPreco['ok']): ?>
                    <div class="alert alert-success py-2 mt-3 mb-0">
                        ✅ <?php echo (int) $resultadoSyncPreco['componentes']; ?> componente(s) com preço na Programação conferido(s) —
                        <?php echo count($resultadoSyncPreco['mudancas']); ?> com valor novo
                        (<?php echo (int) $resultadoSyncPreco['linhas']; ?> linha(s) da BOM alterada(s)).
                        <?php if (!empty($resultadoSyncPreco['mudancas'])): ?>
                            <details class="mt-2">
                                <summary>Ver o que mudou</summary>
                                <table class="table table-sm mt-2 mb-0">
                                    <thead><tr><th>Componente</th><th class="text-end">Net Price antes</th><th class="text-end">Net Price agora</th><th>Moeda</th><th>Pedido de</th></tr></thead>
                                    <tbody>
                                        <?php foreach ($resultadoSyncPreco['mudancas'] as $m): ?>
                                            <tr>
                                                <td><?php echo htmlspecialchars($m['comp']); ?></td>
                                                <td class="text-end"><?php echo htmlspecialchars(formatarNumeroBomnovaTaxExibicao($m['net_antigo'] ?? null, BOMNOVA_CASAS_DECIMAIS['net_price']) ?: '—'); ?></td>
                                                <td class="text-end"><?php echo htmlspecialchars(formatarNumeroBomnovaTaxExibicao((string) $m['preco'], BOMNOVA_CASAS_DECIMAIS['net_price'])); ?></td>
                                                <td><?php echo htmlspecialchars(($m['moeda_antiga'] !== '' && $m['moeda_antiga'] !== $m['moeda'] ? $m['moeda_antiga'] . ' → ' : '') . $m['moeda']); ?></td>
                                                <td><?php echo $m['data'] ? htmlspecialchars((new DateTimeImmutable($m['data']))->format('d/m/Y')) : ''; ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </details>
                        <?php endif; ?>
                    </div>
                <?php else: ?>
                    <div class="alert alert-danger py-2 mt-3 mb-0">❌ Não foi possível sincronizar: <?php echo htmlspecialchars($resultadoSyncPreco['erro']); ?></div>
                <?php endif; ?>
            <?php endif; ?>
            <div class="painel-bom px-2 pb-2" data-painel="importar" hidden>

                <div class="mt-3">
                    <?php if (!empty($mensagens)): ?>
                    <div class="mb-3">
                        <?php foreach ($mensagens as $msg): ?>
                            <div><?php echo htmlspecialchars($msg); ?></div>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>

                    <form method="POST" enctype="multipart/form-data" class="row g-2 align-items-end">
                        <div class="col-12 col-md-10">
                            <label class="form-label">Arquivo CSV</label>
                            <input type="file" name="arquivo_csv" accept=".csv" class="form-control" required>
                        </div>
                        <div class="col-12 col-md-2">
                            <button type="submit" class="btn btn-primary w-100">Importar</button>
                        </div>
                    </form>

                    <hr>
                    <small class="text-muted">
                        <strong>Colunas do CSV</strong> (primeira linha = cabeçalho, qualquer ordem; maiúscula/minúscula, acento e espaço no nome não importam):<br>
                        <strong>Obrigatórias</strong> (em todas as linhas — se faltar em alguma, nada é importado): <code>material</code>, <code>planta</code>, <code>codigo_componente</code> (ou <code>componente</code> / <code>part number</code>), <code>descricao</code> (ou <code>description</code>) e <code>consumo</code> (ou <code>quantidade</code>).<br>
                        <strong>Opcionais:</strong> <code>projeto, tipo, fornecedor, pn, modelo, um</code> (ou <code>unidade</code>), <code>comprador</code> (ou <code>buyer</code>), <code>mrp, planejamento</code> (ou <code>plan</code>), <code>moeda, net_price, ipi, pis, cofins, icms</code>. Coluna sem nome no cabeçalho é ignorada.<br>
                        • <code>comprador</code>: nome do comprador do componente (aparece também no Processos de Importação).<br>
                        • <code>mrp</code>: <code>S</code> = ativo (conta na demanda) ou <code>N</code> = só histórico. Sem a coluna, entra como ativo. <code>planejamento</code>: <code>S</code> ou <code>N</code> (sem a coluna = <code>S</code>; com <code>mrp</code> = <code>N</code>, vira <code>N</code> sempre).<br>
                        • <code>moeda</code>: sem ela (ou vazia), entra <strong>BRL</strong>.<br>
                        • <code>net_price</code> (ou <code>Net Price</code>), <code>ipi, pis, cofins, icms</code> (aceita <code>IPI %</code> etc.): se não vierem, ficam em branco (PIS/COFINS vazios usam 1,65% / 7,60%). O <strong>Preço</strong> é sempre calculado, nunca importado.<br>
                        • <code>Status</code> (Project/Handover) e <code>Substitui</code> não vêm do CSV — são ajustados na tela.<br>
                        <strong>Atenção:</strong> a importação <strong>acrescenta</strong> linhas, não atualiza as que já existem. Pra corrigir uma coluna (ex.: comprador) em linhas que já estão na BOM, use duplo clique na tela — linha que já existe na BOM (mesmo Material + Componente + Planta) não é gravada de novo. Linhas repetidas <strong>no próprio arquivo</strong> viram uma linha só, com o consumo somado.<br>
                        O CSV exportado por esta tela pode ser reimportado. Números aceitam "1,5" ou "1.5". Separador: vírgula ou ponto e vírgula (detectado automaticamente).
                    </small>
                </div>
            </div>
            <div class="painel-bom px-2 pb-2" data-painel="novo" hidden>
                <div class="small fw-bold mt-2">➕ Nova linha (inclusão manual)</div>

                <form method="POST" class="row g-2 align-items-end mt-3" id="form-inclusao-bom">
                    <input type="hidden" name="acao" value="inserir_manual_bomnova">
                    <div class="col-6 col-md-2"><label class="form-label small mb-1">Material</label><input type="text" name="m_material" id="m_material" list="lista_bom_materiais" class="form-control form-control-sm" autocomplete="off"></div>
                    <div class="col-6 col-md-1"><label class="form-label small mb-1">Planta *</label><input type="text" name="m_planta" id="m_planta" list="lista_bom_plantas" class="form-control form-control-sm" autocomplete="off" required></div>
                    <div class="col-6 col-md-2"><label class="form-label small mb-1">Projeto</label><input type="text" name="m_projeto" id="m_projeto" list="lista_bom_projetos" class="form-control form-control-sm" autocomplete="off"></div>
                    <div class="col-6 col-md-3"><label class="form-label small mb-1">Tipo</label><input type="text" name="m_tipo" id="m_tipo" list="lista_bom_tipos" class="form-control form-control-sm" autocomplete="off"></div>
                    <div class="col-6 col-md-2"><label class="form-label small mb-1">Modelo</label><input type="text" name="m_modelo" id="m_modelo" class="form-control form-control-sm"></div>
                    <div class="col-6 col-md-2"><label class="form-label small mb-1">Fornecedor</label><input type="text" name="m_fornecedor" list="lista_bom_fornecedores" class="form-control form-control-sm" autocomplete="off"></div>

                    <div class="col-6 col-md-2"><label class="form-label small mb-1">Componente *</label><input type="text" name="m_codigo_componente" id="m_codigo_componente" list="lista_bom_componentes" class="form-control form-control-sm" autocomplete="off" required></div>
                    <div class="col-6 col-md-2"><label class="form-label small mb-1">PN</label><input type="text" name="m_pn" class="form-control form-control-sm"></div>
                    <div class="col-12 col-md-3"><label class="form-label small mb-1">Descrição</label><input type="text" name="m_descricao" id="m_descricao" class="form-control form-control-sm"></div>
                    <div class="col-6 col-md-1"><label class="form-label small mb-1">NCM</label><input type="text" name="m_ncm" id="m_ncm" class="form-control form-control-sm"></div>
                    <div class="col-4 col-md-1"><label class="form-label small mb-1">Consumo</label><input type="text" name="m_consumo" class="form-control form-control-sm text-end" placeholder="1"></div>
                    <div class="col-4 col-md-1"><label class="form-label small mb-1">U.M.</label><input type="text" name="m_um" list="lista_bom_unidades" class="form-control form-control-sm" placeholder="PC"></div>
                    <div class="col-4 col-md-1"><label class="form-label small mb-1">Comprador</label><input type="text" name="m_comprador" class="form-control form-control-sm"></div>
                    <div class="col-4 col-md-2"><label class="form-label small mb-1">Net Price</label><input type="text" name="m_net_price" class="form-control form-control-sm text-end" placeholder="0,0000"></div>

                    <div class="col-3 col-md-1"><label class="form-label small mb-1">IPI %</label><input type="text" name="m_ipi" class="form-control form-control-sm text-end"></div>
                    <div class="col-3 col-md-1"><label class="form-label small mb-1">PIS %</label><input type="text" name="m_pis" class="form-control form-control-sm text-end" placeholder="1,65"></div>
                    <div class="col-3 col-md-1"><label class="form-label small mb-1">COFINS %</label><input type="text" name="m_cofins" class="form-control form-control-sm text-end" placeholder="7,60"></div>
                    <div class="col-3 col-md-1"><label class="form-label small mb-1">ICMS %</label><input type="text" name="m_icms" class="form-control form-control-sm text-end"></div>
                    <div class="col-4 col-md-1"><label class="form-label small mb-1">Moeda</label><input type="text" name="m_moeda" class="form-control form-control-sm" placeholder="BRL" maxlength="10" style="text-transform: uppercase;"></div>
                    <div class="col-4 col-md-1"><label class="form-label small mb-1">MRP</label><select name="m_mrp" id="m_mrp" class="form-select form-select-sm"><option value="S">S</option><option value="N">N</option></select></div>
                    <div class="col-4 col-md-1"><label class="form-label small mb-1">Plan</label><select name="m_planejamento" id="m_planejamento" class="form-select form-select-sm"><option value="S">S</option><option value="N">N</option></select></div>
                    <div class="col-12 col-md-2"><button type="submit" class="btn btn-primary btn-sm w-100">Incluir na BOM</button></div>
                </form>
                <small class="text-muted d-block mt-2">Componente e Planta são obrigatórios. Se já existir linha ativa com o mesmo Material + Componente + Planta, a inclusão é recusada (edite a existente). Ao escolher um Material já existente, Planta, Projeto, Tipo e Modelo são sugeridos; ao digitar um Componente que já existe na BOM, Descrição e NCM são sugeridos (dá pra trocar). Moeda vazia = BRL; PIS/COFINS vazios seguem o padrão da tela. MRP = N força Plan = N.</small>
                <datalist id="lista_bom_componentes"><?php foreach (array_keys($dadosPorComponente) as $v): ?><option value="<?php echo htmlspecialchars((string) $v); ?>"><?php endforeach; ?></datalist>
                <datalist id="lista_bom_materiais"><?php foreach (array_keys($dadosPorMaterial) as $v): ?><option value="<?php echo htmlspecialchars((string) $v); ?>"><?php endforeach; ?></datalist>
                <datalist id="lista_bom_plantas"><?php foreach ($plantasDisponiveis as $v): ?><option value="<?php echo htmlspecialchars($v); ?>"><?php endforeach; ?></datalist>
                <datalist id="lista_bom_projetos"><?php foreach ($projetosDisponiveis as $v): ?><option value="<?php echo htmlspecialchars($v); ?>"><?php endforeach; ?></datalist>
                <datalist id="lista_bom_tipos"><?php foreach ($tiposDisponiveis as $v): ?><option value="<?php echo htmlspecialchars($v); ?>"><?php endforeach; ?></datalist>
                <datalist id="lista_bom_fornecedores"><?php foreach ($fornecedoresDisponiveis as $v): ?><option value="<?php echo htmlspecialchars($v); ?>"><?php endforeach; ?></datalist>
                <datalist id="lista_bom_unidades"><?php foreach ($unidadesDisponiveis as $v): ?><option value="<?php echo htmlspecialchars($v); ?>"><?php endforeach; ?></datalist>
                <script>
                    (function () {
                        const dados = <?php echo json_encode($dadosPorMaterial, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;
                        const material = document.getElementById('m_material');
                        // Pré-preenche só campos vazios — nunca sobrescreve o que foi digitado
                        material.addEventListener('change', function () {
                            const d = dados[material.value.trim()];
                            if (!d) return;
                            [['m_planta', 'planta'], ['m_projeto', 'projeto'], ['m_tipo', 'tipo'], ['m_modelo', 'modelo']].forEach(function ([id, chave]) {
                                const campo = document.getElementById(id);
                                if (campo && campo.value.trim() === '' && d[chave]) campo.value = d[chave];
                            });
                        });
                        // Componente que já existe na BOM: sugere Descrição e NCM (só nos campos vazios)
                        const dadosComp = <?php echo json_encode($dadosPorComponente, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;
                        const compo = document.getElementById('m_codigo_componente');
                        const sugerirComponente = function () {
                            const d = dadosComp[compo.value.trim()];
                            if (!d) return;
                            [['m_descricao', 'descricao'], ['m_ncm', 'ncm']].forEach(function ([id, chave]) {
                                const campo = document.getElementById(id);
                                if (campo && campo.value.trim() === '' && d[chave]) campo.value = d[chave];
                            });
                        };
                        compo.addEventListener('change', sugerirComponente);
                        compo.addEventListener('blur', sugerirComponente);
                        const mrp = document.getElementById('m_mrp');
                        const plan = document.getElementById('m_planejamento');
                        mrp.addEventListener('change', function () {
                            if (mrp.value === 'N') { plan.value = 'N'; plan.disabled = true; } else { plan.disabled = false; }
                        });
                        // select desabilitado não é enviado — reabilita antes de enviar (o servidor força N mesmo assim)
                        document.getElementById('form-inclusao-bom').addEventListener('submit', function () { plan.disabled = false; });
                    })();
                </script>
            </div>
            <div class="painel-bom px-2 pb-2" data-painel="excluir" hidden>
                <div class="small fw-bold text-warning-emphasis mt-2">🏭 Mudar a planta</div>
                <form method="POST" class="row g-2 align-items-end mt-1" id="form-mudar-planta">
                    <input type="hidden" name="acao" value="mudar_planta_bomnova">
                    <div class="col-12 col-md-3">
                        <label class="form-label small mb-1">Projeto</label>
                        <select name="projeto_planta" class="form-select form-select-sm">
                            <option value="">— qualquer projeto —</option>
                            <?php foreach ($projetosDisponiveis as $opcaoProjetoPlanta): ?>
                                <option value="<?php echo htmlspecialchars($opcaoProjetoPlanta); ?>"><?php echo htmlspecialchars($opcaoProjetoPlanta); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-12 col-md-3">
                        <label class="form-label small mb-1">Componente(s) <small class="text-muted">(opcional, separe com ;)</small></label>
                        <input type="text" name="componentes_planta" class="form-control form-control-sm" placeholder="Ex.: 12010877;12054352">
                    </div>
                    <div class="col-6 col-md-2">
                        <label class="form-label small mb-1">Planta atual</label>
                        <select name="planta_de" class="form-select form-select-sm">
                            <option value="">— qualquer —</option>
                            <option value="(vazia)">(vazia)</option>
                            <?php foreach ($plantasDisponiveis as $opcaoPlantaDe): ?>
                                <option value="<?php echo htmlspecialchars($opcaoPlantaDe); ?>"><?php echo htmlspecialchars($opcaoPlantaDe); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-6 col-md-2">
                        <label class="form-label small mb-1">Nova planta <span class="text-danger">*</span></label>
                        <input type="text" name="planta_para" class="form-control form-control-sm" list="lista_bom_plantas" placeholder="Ex.: 2401" required>
                    </div>
                    <div class="col-12 col-md-auto">
                        <button type="submit" class="btn btn-warning btn-sm">🏭 Mudar planta</button>
                    </div>
                    <div class="col-12">
                        <small class="text-muted">Troca a planta de todas as linhas que batem com os filtros (projeto, componentes e planta atual). Precisa de pelo menos um projeto ou componente. Se a troca deixar linhas ativas repetidas (mesmo Material + Componente na planta nova), nada é alterado.</small>
                    </div>
                </form>
                <script>
                    document.getElementById('form-mudar-planta').addEventListener('submit', function (e) {
                        const f = e.target;
                        if (!f.projeto_planta.value && !f.componentes_planta.value.trim()) {
                            e.preventDefault();
                            alert('Escolha um projeto e/ou informe os componentes.');
                            return;
                        }
                        const alvo = [f.projeto_planta.value ? 'projeto ' + f.projeto_planta.value : '', f.componentes_planta.value.trim() ? 'componentes ' + f.componentes_planta.value.trim() : '', f.planta_de.value ? 'planta atual ' + f.planta_de.value : ''].filter(Boolean).join(', ');
                        if (!confirm('Mudar a planta para "' + f.planta_para.value + '" nas linhas da BOM de: ' + alvo + '?')) { e.preventDefault(); }
                    });
                </script>
                <hr class="my-3">
                <div class="small fw-bold text-danger">⚠️ Excluir projeto inteiro da BOM</div>

                <div class="mt-3">
                    <form method="POST" class="row g-2 align-items-end" id="form-excluir-projeto">
                        <input type="hidden" name="acao" value="excluir_projeto_bomnova">
                        <div class="col-12 col-md-5">
                            <label class="form-label small mb-1">Projeto</label>
                            <select name="projeto_excluir" id="select_projeto_excluir" class="form-select" required>
                                <option value="">Selecione um projeto...</option>
                                <?php foreach ($projetosDisponiveis as $opcaoProjetoExcluir): ?>
                                    <?php $qtdProjetoExcluir = $contagemPorProjetoBomnova[$opcaoProjetoExcluir] ?? 0; ?>
                                    <option value="<?php echo htmlspecialchars($opcaoProjetoExcluir); ?>" data-qtd="<?php echo (int) $qtdProjetoExcluir; ?>">
                                        <?php echo htmlspecialchars($opcaoProjetoExcluir); ?> (<?php echo (int) $qtdProjetoExcluir; ?> linha<?php echo $qtdProjetoExcluir === 1 ? '' : 's'; ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-12 col-md-auto">
                            <button type="submit" class="btn btn-danger">🗑️ Excluir todas as linhas desse projeto</button>
                        </div>
                        <div class="col-12">
                            <small class="text-muted">
                                Apaga de uma vez <strong>todas</strong> as linhas da BOM com esse projeto — não tem volta.
                                Não mexe em Programação, Estoque, EDI nem Pedido de Compra (não têm vínculo com a linha da BOM).
                                Vai pedir confirmação digitando o nome do projeto antes de excluir.
                            </small>
                        </div>
                    </form>
                </div>
                <script>
                    (function () {
                        const form = document.getElementById('form-excluir-projeto');
                        form.addEventListener('submit', function (e) {
                            const select = document.getElementById('select_projeto_excluir');
                            const projeto = select.value;
                            if (!projeto) { e.preventDefault(); return; }
                            const opcao = select.options[select.selectedIndex];
                            const qtd = opcao ? (opcao.dataset.qtd || '0') : '0';
                            const confirmado = confirm(
                                'Isso vai excluir ' + qtd + ' linha(s) da BOM do projeto "' + projeto + '" — ação sem volta. Confirma?'
                            );
                            if (!confirmado) { e.preventDefault(); }
                        });
                    })();
                </script>
            </div>
        </div>
        <script>
            (function () {
                const barra = document.querySelector('.barra-acoes-bom');
                const abrir = (nome) => {
                    barra.querySelectorAll('.painel-bom').forEach((p) => { p.hidden = p.dataset.painel !== nome; });
                    barra.querySelectorAll('.btn-painel').forEach((b) => b.classList.toggle('active', b.dataset.painel === nome));
                };
                barra.querySelectorAll('.btn-painel').forEach((b) => b.addEventListener('click', () => {
                    abrir(b.classList.contains('active') ? '' : b.dataset.painel);
                }));
                if (barra.dataset.aberto) abrir(barra.dataset.aberto);
            })();
        </script>
        <div class="card p-2 mb-3">
            <form method="GET" class="row g-2 align-items-end">
                <div class="col-12 col-md flex-grow-1">
                    <label class="form-label small text-muted mb-1">Busca livre</label>
                    <input type="text" name="busca" class="form-control" placeholder="Buscar por qualquer coluna: material, componente, PN, descrição, fornecedor, projeto, modelo, comprador... (vários: separe com ;)" value="<?php echo htmlspecialchars($busca); ?>">
                </div>
                <div class="col-12 col-md-auto" style="min-width: 200px;">
                    <label class="form-label small text-muted mb-1">Projeto</label>
                    <select name="projeto" class="form-select" onchange="this.form.submit()" title="Ao trocar o projeto, a lista de Fornecedor e Modelo é atualizada">
                        <option value="">Todos</option>
                        <?php foreach ($projetosDisponiveis as $opcaoProjeto): ?>
                            <option value="<?php echo htmlspecialchars($opcaoProjeto); ?>" <?php echo $projetoFiltro === $opcaoProjeto ? 'selected' : ''; ?>><?php echo htmlspecialchars($opcaoProjeto); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-12 col-md-auto" style="min-width: 200px;">
                    <label class="form-label small text-muted mb-1">Fornecedor</label>
                    <select name="fornecedor" class="form-select">
                        <option value="">Todos</option>
                        <?php foreach ($fornecedoresFiltro as $opcaoFornecedor): ?>
                            <option value="<?php echo htmlspecialchars($opcaoFornecedor); ?>" <?php echo $fornecedorFiltro === $opcaoFornecedor ? 'selected' : ''; ?>><?php echo htmlspecialchars($opcaoFornecedor); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-12 col-md-auto" style="min-width: 180px;">
                    <label class="form-label small text-muted mb-1">Modelo</label>
                    <select name="modelo" class="form-select">
                        <option value="">Todos</option>
                        <?php foreach ($modelosDisponiveis as $opcaoModelo): ?>
                            <option value="<?php echo htmlspecialchars($opcaoModelo); ?>" <?php echo $modeloFiltro === $opcaoModelo ? 'selected' : ''; ?>><?php echo htmlspecialchars($opcaoModelo); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-12 col-md-auto">
                    <button type="submit" class="btn btn-primary">Buscar</button>
                    <a href="bomnova.php" class="btn btn-outline-secondary">Limpar</a>
                    <a href="?busca=<?php echo urlencode($busca); ?>&projeto=<?php echo urlencode($projetoFiltro); ?>&fornecedor=<?php echo urlencode($fornecedorFiltro); ?>&modelo=<?php echo urlencode($modeloFiltro); ?>&exportar=csv" class="btn btn-outline-primary">Exportar CSV</a>
                </div>
            </form>
        </div>

        <div class="card">
            <div class="card-body table-responsive">
                <table class="table table-hover table-sm tabela-bom">
                    <colgroup>
                        <col style="width: 80px"> <!-- Status -->
                        <col style="width: 70px"> <!-- Planta -->
                        <col style="width: 120px"> <!-- Projeto -->
                        <col style="width: 95px"> <!-- Material -->
                        <col style="width: 110px"> <!-- Modelo -->
                        <col style="width: 160px"> <!-- Tipo -->
                        <col style="width: 110px"> <!-- Fornecedor -->
                        <col style="width: 105px"> <!-- Componente -->
                        <col style="width: 85px"> <!-- Substitui -->
                        <col style="width: 105px"> <!-- PN -->
                        <col style="width: 190px"> <!-- Descrição -->
                        <col style="width: 85px"> <!-- Consumo -->
                        <col style="width: 55px"> <!-- U.M. -->
                        <col style="width: 95px"> <!-- Comprador -->
                        <col style="width: 90px"> <!-- Net Price -->
                        <col style="width: 65px"> <!-- IPI % -->
                        <col style="width: 65px"> <!-- PIS % -->
                        <col style="width: 80px"> <!-- COFINS % -->
                        <col style="width: 70px"> <!-- ICMS % -->
                        <col style="width: 80px"> <!-- Preço -->
                        <col style="width: 65px"> <!-- Moeda -->
                        <col style="width: 55px"> <!-- MRP -->
                        <col style="width: 55px"> <!-- Plan -->
                        <col style="width: 100px"> <!-- Parâmetros -->
                        <col style="width: 65px"> <!-- Excluir -->
                    </colgroup>
                    <thead>
                        <tr>
                            <th title="Clique no botão da linha pra alternar Project ⇄ Handover">Status</th>
                            <th>Planta</th>
                            <th>Projeto</th>
                            <th>Material</th>
                            <th>Modelo</th>
                            <th>Tipo</th>
                            <th>Fornecedor</th>
                            <th>Componente</th>
                            <th title="Código antigo que este componente substitui (duplo clique pra editar). O antigo para de gerar compra e o estoque dele é consumido primeiro.">Substitui</th>
                            <th>PN</th>
                            <th>Descrição</th>
                            <th class="text-center">Consumo</th>
                            <th>U.M.</th>
                            <th>Comprador</th>
                            <th class="text-end">Net Price</th>
                            <th class="text-end">IPI %</th>
                            <th class="text-end">PIS %</th>
                            <th class="text-end">COFINS %</th>
                            <th class="text-end">ICMS %</th>
                            <th class="text-end" title="Calculado automaticamente: [Net Price ÷ (100% − (ICMS% + (PIS% − ICMS%×PIS%) + (COFINS% − ICMS%×COFINS%)))] × (1 + IPI%)">Preço</th>
                            <th>Moeda</th>
                            <th>MRP</th>
                            <th title="Planejamento">Plan</th>
                            <th title="Se o componente já tem cadastro em Parâmetros de Compra">Parâmetros</th>
                            <th title="Excluir">Excluir</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($rows)): ?>
                            <tr><td colspan="25" class="text-center text-muted">Nenhum registro encontrado.</td></tr>
                        <?php else: ?>
                            <?php foreach ($rows as $row): ?>
                                <?php
                                    $mrp = strtoupper(trim((string) ($row['mrp'] ?? '')));
                                    $badgeClasse = $mrp === 'N' ? 'badge-mrp-n' : ($mrp === 'S' ? 'badge-mrp-s' : 'text-bg-secondary');
                                    $badgeTexto = $mrp !== '' ? $mrp : '—';
                                    $planejamento = strtoupper(trim((string) ($row['planejamento'] ?? '')));
                                    // Sem valor gravado ainda (linha antiga, pré-migração) — trata como
                                    // "S" quando mrp=S (comportamento igual ao que já era antes dessa
                                    // coluna existir), ou "N" quando mrp=N (força a regra).
                                    if ($planejamento !== 'S' && $planejamento !== 'N') {
                                        $planejamento = $mrp === 'N' ? 'N' : 'S';
                                    }
                                    $planBadgeClasse = $planejamento === 'N' ? 'badge-mrp-n' : 'badge-mrp-s';
                                ?>
                                <?php
                                    $contextoLinha = json_encode([
                                        'rid' => (string) ($row['rid'] ?? ''),
                                        'planta' => (string) ($row['planta'] ?? ''),
                                        'projeto' => (string) ($row['projeto'] ?? ''),
                                        'material' => (string) ($row['material'] ?? ''),
                                        'tipo' => (string) ($row['tipo'] ?? ''),
                                        'fornecedor' => (string) ($row['fornecedor'] ?? ''),
                                        'codigo_componente' => (string) ($row['codigo_componente'] ?? ''),
                                        'pn' => (string) ($row['pn'] ?? ''),
                                        'descricao' => (string) ($row['descricao'] ?? ''),
                                        'consumo' => (string) ($row['consumo'] ?? ''),
                                        'um' => (string) ($row['um'] ?? ''),
                                    ], JSON_HEX_APOS | JSON_HEX_QUOT);
                                ?>
                                <?php
                                    $ehHandover = strtolower(trim((string) ($row['status'] ?? ''))) === 'handover';
                                    // MRP = N e Plan = N → Inativo (sobrepõe o Status gravado, que fica guardado
                                    // e volta a aparecer se o MRP/Plan for reativado).
                                    $ehInativo = $mrp === 'N' && $planejamento === 'N';
                                    if ($ehInativo) {
                                        $statusClasse = 'badge-status-inativo';
                                        $statusTexto = 'Inativo';
                                    } else {
                                        $statusClasse = $ehHandover ? 'badge-status-handover' : 'badge-status-project';
                                        $statusTexto = $ehHandover ? 'Handover' : 'Project';
                                    }
                                ?>
                                <tr>
                                    <td>
                                        <button type="button" class="badge border-0 status-toggle-btn <?php echo $statusClasse; ?>" data-extra='<?php echo $contextoLinha; ?>' data-handover="<?php echo $ehHandover ? '1' : '0'; ?>" <?php echo $ehInativo ? 'disabled' : ''; ?> title="<?php echo $ehInativo ? 'Inativo: MRP e Plan estão em N' : 'Clique pra alternar entre Project e Handover'; ?>"><?php echo $statusTexto; ?></button>
                                    </td>
                                    <td class="celula-editavel" data-campo="planta" data-valor-bruto="<?php echo htmlspecialchars($row['planta'] ?? ''); ?>" data-extra='<?php echo $contextoLinha; ?>'><?php echo htmlspecialchars($row['planta'] ?? ''); ?></td>
                                    <td class="celula-editavel" data-campo="projeto" data-valor-bruto="<?php echo htmlspecialchars($row['projeto'] ?? ''); ?>" data-extra='<?php echo $contextoLinha; ?>'><?php echo htmlspecialchars($row['projeto'] ?? ''); ?></td>
                                    <td class="celula-editavel" data-campo="material" data-valor-bruto="<?php echo htmlspecialchars($row['material'] ?? ''); ?>" data-extra='<?php echo $contextoLinha; ?>'><?php echo htmlspecialchars($row['material'] ?? ''); ?></td>
                                    <td class="celula-editavel" data-campo="modelo" data-valor-bruto="<?php echo htmlspecialchars($row['modelo'] ?? ''); ?>" data-extra='<?php echo $contextoLinha; ?>' title="Duplo clique para editar"><?php echo htmlspecialchars($row['modelo'] ?? ''); ?></td>
                                    <td class="celula-editavel" data-campo="tipo" data-valor-bruto="<?php echo htmlspecialchars($row['tipo'] ?? ''); ?>" data-extra='<?php echo $contextoLinha; ?>'><?php echo htmlspecialchars($row['tipo'] ?? ''); ?></td>
                                    <td class="celula-editavel" data-campo="fornecedor" data-valor-bruto="<?php echo htmlspecialchars($row['fornecedor'] ?? ''); ?>" data-extra='<?php echo $contextoLinha; ?>'><?php echo htmlspecialchars($row['fornecedor'] ?? ''); ?></td>
                                    <td class="celula-editavel" data-campo="codigo_componente" data-valor-bruto="<?php echo htmlspecialchars($row['codigo_componente'] ?? ''); ?>" data-extra='<?php echo $contextoLinha; ?>'><strong><?php echo htmlspecialchars($row['codigo_componente'] ?? ''); ?></strong></td>
                                    <td class="celula-editavel" data-campo="substitui" data-valor-bruto="<?php echo htmlspecialchars($row['substitui'] ?? ''); ?>" data-extra='<?php echo $contextoLinha; ?>' title="Código antigo que este componente substitui — duplo clique para editar"><?php echo htmlspecialchars($row['substitui'] ?? ''); ?></td>
                                    <td class="celula-editavel" data-campo="pn" data-valor-bruto="<?php echo htmlspecialchars($row['pn'] ?? ''); ?>" data-extra='<?php echo $contextoLinha; ?>'><?php echo htmlspecialchars($row['pn'] ?? ''); ?></td>
                                    <td class="celula-editavel" data-campo="descricao" data-valor-bruto="<?php echo htmlspecialchars($row['descricao'] ?? ''); ?>" data-extra='<?php echo $contextoLinha; ?>'><?php echo htmlspecialchars($row['descricao'] ?? ''); ?></td>
                                                                        <td class="text-center celula-editavel" data-campo="consumo" data-valor-bruto="<?php echo htmlspecialchars($row['consumo'] ?? ''); ?>" data-extra='<?php echo $contextoLinha; ?>'><?php echo htmlspecialchars($row['consumo'] ?? ''); ?></td>
                                    <td class="celula-editavel" data-campo="um" data-valor-bruto="<?php echo htmlspecialchars($row['um'] ?? ''); ?>" data-extra='<?php echo $contextoLinha; ?>'><?php echo htmlspecialchars($row['um'] ?? ''); ?></td>
                                    <td class="celula-editavel" data-campo="comprador" data-valor-bruto="<?php echo htmlspecialchars($row['comprador'] ?? ''); ?>" data-extra='<?php echo $contextoLinha; ?>' title="Duplo clique para editar"><?php echo htmlspecialchars($row['comprador'] ?? ''); ?></td>
                                    <?php
                                        // PIS e COFINS: se vierem em branco do banco, usa o valor padrão
                                        // (1,65% e 7,60%) tanto na exibição quanto no cálculo do Preço.
                                        // Continua editável por duplo clique — o padrão só preenche o
                                        // vazio, nunca sobrescreve um valor já gravado na linha.
                                        $pisComPadrao = aplicarValorPadraoBomnova($row['pis'] ?? null, 'pis');
                                        $cofinsComPadrao = aplicarValorPadraoBomnova($row['cofins'] ?? null, 'cofins');
                                        $netPriceExibir = formatarNumeroBomnovaTaxExibicao($row['net_price'] ?? null, BOMNOVA_CASAS_DECIMAIS['net_price']);
                                        $ipiExibir = formatarNumeroBomnovaTaxExibicao($row['ipi'] ?? null, BOMNOVA_CASAS_DECIMAIS['ipi']);
                                        $pisExibir = formatarNumeroBomnovaTaxExibicao($pisComPadrao, BOMNOVA_CASAS_DECIMAIS['pis']);
                                        $cofinsExibir = formatarNumeroBomnovaTaxExibicao($cofinsComPadrao, BOMNOVA_CASAS_DECIMAIS['cofins']);
                                        $icmsExibir = formatarNumeroBomnovaTaxExibicao($row['icms'] ?? null, BOMNOVA_CASAS_DECIMAIS['icms']);
                                    ?>
                                    <td class="text-end celula-editavel" data-campo="net_price" data-valor-bruto="<?php echo htmlspecialchars($netPriceExibir); ?>" data-extra='<?php echo $contextoLinha; ?>' title="Duplo clique para editar"><?php echo htmlspecialchars($netPriceExibir); ?></td>
                                    <td class="text-end celula-editavel" data-campo="ipi" data-valor-bruto="<?php echo htmlspecialchars($ipiExibir); ?>" data-extra='<?php echo $contextoLinha; ?>' title="Duplo clique para editar"><?php echo htmlspecialchars($ipiExibir); ?></td>
                                    <td class="text-end celula-editavel" data-campo="pis" data-valor-bruto="<?php echo htmlspecialchars($pisExibir); ?>" data-extra='<?php echo $contextoLinha; ?>' title="Duplo clique para editar"><?php echo htmlspecialchars($pisExibir); ?></td>
                                    <td class="text-end celula-editavel" data-campo="cofins" data-valor-bruto="<?php echo htmlspecialchars($cofinsExibir); ?>" data-extra='<?php echo $contextoLinha; ?>' title="Duplo clique para editar"><?php echo htmlspecialchars($cofinsExibir); ?></td>
                                    <td class="text-end celula-editavel" data-campo="icms" data-valor-bruto="<?php echo htmlspecialchars($icmsExibir); ?>" data-extra='<?php echo $contextoLinha; ?>' title="Duplo clique para editar"><?php echo htmlspecialchars($icmsExibir); ?></td>
                                    <?php
                                        $precoLinha = calcularPrecoBomnova($row['net_price'] ?? null, $row['ipi'] ?? null, $pisComPadrao, $cofinsComPadrao, $row['icms'] ?? null);
                                    ?>
                                    <td class="text-end text-muted js-preco-bomnova" title="Calculado automaticamente: [Net Price ÷ (100% − (ICMS% + (PIS% − ICMS%×PIS%) + (COFINS% − ICMS%×COFINS%)))] × (1 + IPI%)"><?php echo $precoLinha !== null ? number_format($precoLinha, 4, ',', '.') : '—'; ?></td>
                                    <?php $moedaLinha = ($row['moeda'] ?? '') !== '' ? $row['moeda'] : 'BRL'; ?>
                                    <td class="celula-editavel" data-campo="moeda" data-valor-bruto="<?php echo htmlspecialchars($moedaLinha); ?>" data-extra='<?php echo $contextoLinha; ?>' title="Duplo clique para editar"><?php echo htmlspecialchars($moedaLinha); ?></td>
                                    <td>
                                        <form method="POST" class="d-inline m-0">
                                            <input type="hidden" name="acao" value="toggle_mrp">
                                            <input type="hidden" name="mrp_atual" value="<?php echo htmlspecialchars($mrp); ?>">
                                            <input type="hidden" name="pagina_atual" value="<?php echo $pagina; ?>">
                                            <input type="hidden" name="busca_atual" value="<?php echo htmlspecialchars($busca); ?>">
                                            <input type="hidden" name="projeto_atual" value="<?php echo htmlspecialchars($projetoFiltro); ?>">
                                            <input type="hidden" name="fornecedor_atual" value="<?php echo htmlspecialchars($fornecedorFiltro); ?>">
                                            <input type="hidden" name="modelo_atual" value="<?php echo htmlspecialchars($modeloFiltro); ?>">
                                            <input type="hidden" name="orig_rid" value="<?php echo htmlspecialchars((string) ($row['rid'] ?? '')); ?>">
                                            <input type="hidden" name="orig_planta" value="<?php echo htmlspecialchars($row['planta'] ?? ''); ?>">
                                            <input type="hidden" name="orig_projeto" value="<?php echo htmlspecialchars($row['projeto'] ?? ''); ?>">
                                            <input type="hidden" name="orig_material" value="<?php echo htmlspecialchars($row['material'] ?? ''); ?>">
                                            <input type="hidden" name="orig_tipo" value="<?php echo htmlspecialchars($row['tipo'] ?? ''); ?>">
                                            <input type="hidden" name="orig_fornecedor" value="<?php echo htmlspecialchars($row['fornecedor'] ?? ''); ?>">
                                            <input type="hidden" name="orig_codigo_componente" value="<?php echo htmlspecialchars($row['codigo_componente'] ?? ''); ?>">
                                            <input type="hidden" name="orig_pn" value="<?php echo htmlspecialchars($row['pn'] ?? ''); ?>">
                                            <input type="hidden" name="orig_descricao" value="<?php echo htmlspecialchars($row['descricao'] ?? ''); ?>">
                                            <input type="hidden" name="orig_consumo" value="<?php echo htmlspecialchars($row['consumo'] ?? ''); ?>">
                                            <input type="hidden" name="orig_um" value="<?php echo htmlspecialchars($row['um'] ?? ''); ?>">
                                            <button type="submit" class="badge border-0 mrp-toggle-btn <?php echo $badgeClasse; ?>" title="Clique pra alternar entre S (conta no cálculo) e N (só histórico, fica de fora do estoque/planejamento/evolução)">
                                                <?php echo htmlspecialchars($badgeTexto); ?>
                                            </button>
                                        </form>
                                    </td>
                                    <td>
                                        <?php
                                            // Sempre o mesmo botão (nunca troca pra <span>) — com MRP=N ele só
                                            // fica desabilitado. Isso permite o JS trocar texto/classe/estado
                                            // via AJAX sem precisar reconstruir a célula inteira.
                                            $planBloqueado = $mrp === 'N';
                                            $planTitle = $planBloqueado
                                                ? 'MRP=N já força Planejamento=N — reabra o MRP primeiro pra poder mudar isso'
                                                : "Clique pra alternar — 'N' tira o componente do Dashboard e do Planejamento de Compras, mas ele continua aparecendo na Evolução Geral";
                                        ?>
                                        <form method="POST" class="d-inline m-0">
                                            <input type="hidden" name="acao" value="toggle_planejamento">
                                            <input type="hidden" name="mrp_atual" value="<?php echo htmlspecialchars($mrp); ?>">
                                            <input type="hidden" name="planejamento_atual" value="<?php echo htmlspecialchars($planejamento); ?>">
                                            <input type="hidden" name="pagina_atual" value="<?php echo $pagina; ?>">
                                            <input type="hidden" name="busca_atual" value="<?php echo htmlspecialchars($busca); ?>">
                                            <input type="hidden" name="projeto_atual" value="<?php echo htmlspecialchars($projetoFiltro); ?>">
                                            <input type="hidden" name="fornecedor_atual" value="<?php echo htmlspecialchars($fornecedorFiltro); ?>">
                                            <input type="hidden" name="modelo_atual" value="<?php echo htmlspecialchars($modeloFiltro); ?>">
                                            <input type="hidden" name="orig_rid" value="<?php echo htmlspecialchars((string) ($row['rid'] ?? '')); ?>">
                                            <input type="hidden" name="orig_planta" value="<?php echo htmlspecialchars($row['planta'] ?? ''); ?>">
                                            <input type="hidden" name="orig_projeto" value="<?php echo htmlspecialchars($row['projeto'] ?? ''); ?>">
                                            <input type="hidden" name="orig_material" value="<?php echo htmlspecialchars($row['material'] ?? ''); ?>">
                                            <input type="hidden" name="orig_tipo" value="<?php echo htmlspecialchars($row['tipo'] ?? ''); ?>">
                                            <input type="hidden" name="orig_fornecedor" value="<?php echo htmlspecialchars($row['fornecedor'] ?? ''); ?>">
                                            <input type="hidden" name="orig_codigo_componente" value="<?php echo htmlspecialchars($row['codigo_componente'] ?? ''); ?>">
                                            <input type="hidden" name="orig_pn" value="<?php echo htmlspecialchars($row['pn'] ?? ''); ?>">
                                            <input type="hidden" name="orig_descricao" value="<?php echo htmlspecialchars($row['descricao'] ?? ''); ?>">
                                            <input type="hidden" name="orig_consumo" value="<?php echo htmlspecialchars($row['consumo'] ?? ''); ?>">
                                            <input type="hidden" name="orig_um" value="<?php echo htmlspecialchars($row['um'] ?? ''); ?>">
                                            <button type="submit" class="badge border-0 mrp-toggle-btn <?php echo $planBadgeClasse; ?>" <?php echo $planBloqueado ? 'disabled' : ''; ?> title="<?php echo htmlspecialchars($planTitle); ?>">
                                                <?php echo htmlspecialchars($planejamento); ?>
                                            </button>
                                        </form>
                                    </td>
                                    <?php $codParamBom = trim((string) ($row['codigo_componente'] ?? '')); ?>
                                    <td class="text-center">
                                        <?php if ($codParamBom === ''): ?>
                                            —
                                        <?php elseif (isset($comParametroCompra[$codParamBom])): ?>
                                            <a href="parametros_compra.php?busca=<?php echo urlencode($codParamBom); ?>" class="badge text-decoration-none" style="background:#eaf8f0; color:#247a4d;" title="Ver em Parâmetros de Compra">Cadastrado</a>
                                        <?php else: ?>
                                            <a href="parametros_compra.php?novo=<?php echo urlencode($codParamBom); ?>" class="badge text-decoration-none" style="background:#fff7df; color:#a96600;" title="Abrir o cadastro em Parâmetros de Compra já com este componente">Cadastrar</a>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <form method="POST" class="d-inline m-0" onsubmit="return confirm('Excluir esta linha do BOM? Apaga só esta combinação (planta/projeto/material). O histórico de compras não é afetado. Essa ação não pode ser desfeita.');">
                                            <input type="hidden" name="acao" value="excluir_linha_bomnova">
                                            <input type="hidden" name="pagina_atual" value="<?php echo $pagina; ?>">
                                            <input type="hidden" name="busca_atual" value="<?php echo htmlspecialchars($busca); ?>">
                                            <input type="hidden" name="projeto_atual" value="<?php echo htmlspecialchars($projetoFiltro); ?>">
                                            <input type="hidden" name="fornecedor_atual" value="<?php echo htmlspecialchars($fornecedorFiltro); ?>">
                                            <input type="hidden" name="modelo_atual" value="<?php echo htmlspecialchars($modeloFiltro); ?>">
                                            <input type="hidden" name="orig_rid" value="<?php echo htmlspecialchars((string) ($row['rid'] ?? '')); ?>">
                                            <input type="hidden" name="orig_planta" value="<?php echo htmlspecialchars($row['planta'] ?? ''); ?>">
                                            <input type="hidden" name="orig_projeto" value="<?php echo htmlspecialchars($row['projeto'] ?? ''); ?>">
                                            <input type="hidden" name="orig_material" value="<?php echo htmlspecialchars($row['material'] ?? ''); ?>">
                                            <input type="hidden" name="orig_tipo" value="<?php echo htmlspecialchars($row['tipo'] ?? ''); ?>">
                                            <input type="hidden" name="orig_fornecedor" value="<?php echo htmlspecialchars($row['fornecedor'] ?? ''); ?>">
                                            <input type="hidden" name="orig_codigo_componente" value="<?php echo htmlspecialchars($row['codigo_componente'] ?? ''); ?>">
                                            <input type="hidden" name="orig_pn" value="<?php echo htmlspecialchars($row['pn'] ?? ''); ?>">
                                            <input type="hidden" name="orig_descricao" value="<?php echo htmlspecialchars($row['descricao'] ?? ''); ?>">
                                            <input type="hidden" name="orig_consumo" value="<?php echo htmlspecialchars($row['consumo'] ?? ''); ?>">
                                            <input type="hidden" name="orig_um" value="<?php echo htmlspecialchars($row['um'] ?? ''); ?>">
                                            <button type="submit" class="btn-remover-linha" title="Excluir">✕</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="d-flex justify-content-between align-items-center mt-3">
            <div>
                <?php if ($pagina > 1): ?>
                    <a href="?pagina=<?php echo $pagina - 1; ?>&busca=<?php echo urlencode($busca); ?>&projeto=<?php echo urlencode($projetoFiltro); ?>&fornecedor=<?php echo urlencode($fornecedorFiltro); ?>&modelo=<?php echo urlencode($modeloFiltro); ?>" class="btn btn-outline-primary btn-sm">← Anterior</a>
                <?php endif; ?>
            </div>
            <div class="text-muted">Página <?php echo $pagina; ?> de <?php echo $totalPaginas; ?></div>
            <div>
                <?php if ($pagina < $totalPaginas): ?>
                    <a href="?pagina=<?php echo $pagina + 1; ?>&busca=<?php echo urlencode($busca); ?>&projeto=<?php echo urlencode($projetoFiltro); ?>&fornecedor=<?php echo urlencode($fornecedorFiltro); ?>&modelo=<?php echo urlencode($modeloFiltro); ?>" class="btn btn-outline-primary btn-sm">Próxima →</a>
                <?php endif; ?>
            </div>
        </div>

        <div class="text-center mt-4">
            <a href="index.php" class="btn btn-outline-secondary">Voltar ao Dashboard</a>
        </div>
    </div>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        // MRP e Planejamento agora trocam a badge por AJAX (sem recarregar a
        // página). Alternar o MRP também pode mudar o Planejamento junto (a
        // regra "MRP=N força Planejamento=N"), então o retorno do servidor
        // já traz o estado das duas badges pra atualizar as duas de uma vez.
        document.addEventListener('submit', function (evento) {
            const form = evento.target;
            const acaoInput = form.querySelector('input[name="acao"]');
            if (!acaoInput) return;
            const acao = acaoInput.value;

            if (acao !== 'toggle_mrp' && acao !== 'toggle_planejamento') {
                return;
            }

            evento.preventDefault();
            const dados = new URLSearchParams(new FormData(form));
            dados.set('acao', 'ajax_' + acao);

            fetch('bomnova.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: dados.toString(),
            })
                .then((resposta) => resposta.json())
                .then((json) => {
                    if (!json.ok) {
                        alert(json.erro || 'Não foi possível atualizar.');
                        return;
                    }
                    const linha = form.closest('tr');
                    if (!linha) return;

                    const formMrp = linha.querySelector('input[value="toggle_mrp"]')?.closest('form');
                    const formPlan = linha.querySelector('input[value="toggle_planejamento"]')?.closest('form');

                    if (formMrp) {
                        const botaoMrp = formMrp.querySelector('button');
                        botaoMrp.textContent = json.mrpTexto;
                        botaoMrp.classList.remove('badge-mrp-s', 'badge-mrp-n');
                        botaoMrp.classList.add(json.mrpClasse);
                        formMrp.querySelector('input[name="mrp_atual"]').value = json.mrpTexto;
                    }
                    if (formPlan) {
                        const botaoPlan = formPlan.querySelector('button');
                        botaoPlan.textContent = json.planTexto;
                        botaoPlan.classList.remove('badge-mrp-s', 'badge-mrp-n');
                        botaoPlan.classList.add(json.planClasse);
                        botaoPlan.disabled = json.planBloqueado;
                        botaoPlan.title = json.planBloqueado
                            ? 'MRP=N já força Planejamento=N — reabra o MRP primeiro pra poder mudar isso'
                            : "Clique pra alternar — 'N' tira o componente do Dashboard e do Planejamento de Compras, mas ele continua aparecendo na Evolução Geral";
                        formPlan.querySelector('input[name="mrp_atual"]').value = json.mrpTexto;
                        formPlan.querySelector('input[name="planejamento_atual"]').value = json.planTexto;
                    }
                    const botaoStatus = linha.querySelector('.status-toggle-btn');
                    if (botaoStatus && typeof atualizarBotaoStatus === 'function') {
                        atualizarBotaoStatus(botaoStatus, json.mrpTexto === 'N' && json.planTexto === 'N');
                    }
                })
                .catch(() => {
                    alert('Erro de conexão ao atualizar. Tente de novo.');
                });
        });
    </script>
    <script>
        // Pinta o botão de Status: Inativo (cinza, travado) quando MRP e Plan = N;
        // senão Project (laranja) ou Handover (verde), conforme o que está gravado.
        function atualizarBotaoStatus(botao, inativo) {
            const handover = botao.dataset.handover === '1';
            botao.classList.remove('badge-status-project', 'badge-status-handover', 'badge-status-inativo');
            if (inativo) {
                botao.classList.add('badge-status-inativo');
                botao.textContent = 'Inativo';
                botao.disabled = true;
                botao.title = 'Inativo: MRP e Plan estão em N';
            } else {
                botao.classList.add(handover ? 'badge-status-handover' : 'badge-status-project');
                botao.textContent = handover ? 'Handover' : 'Project';
                botao.disabled = false;
                botao.title = 'Clique pra alternar entre Project e Handover';
            }
        }

        // Status Project ⇄ Handover por AJAX (sem recarregar). A linha é achada
        // pelo id (rid) e pelos campos do contexto da linha (data-extra).
        document.addEventListener('click', function (evento) {
            const botao = evento.target.closest('.status-toggle-btn');
            if (!botao || botao.disabled) return;
            let contexto = {};
            try { contexto = JSON.parse(botao.dataset.extra || '{}'); } catch (e) { contexto = {}; }
            const dados = new URLSearchParams();
            dados.set('acao', 'ajax_toggle_status');
            Object.keys(contexto).forEach(function (chave) { dados.set('orig_' + chave, contexto[chave] ?? ''); });
            botao.disabled = true;
            fetch('bomnova.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: dados.toString(),
            })
                .then((r) => r.json())
                .then((json) => {
                    if (!json.ok) { alert(json.erro || 'Não foi possível atualizar.'); return; }
                    botao.dataset.handover = json.handover ? '1' : '0';
                    atualizarBotaoStatus(botao, false);
                })
                .catch(() => alert('Erro de conexão ao atualizar. Tente de novo.'))
                .finally(() => { if (!botao.classList.contains('badge-status-inativo')) botao.disabled = false; });
        });

        // Quando um campo-chave da linha é editado, o contexto do botão de Status
        // também precisa acompanhar (mesma ideia do data-extra das células).
        document.addEventListener('inline-edit:salvo', function (evento) {
            const campo = evento.detail && evento.detail.campo;
            const linha = evento.target.closest && evento.target.closest('tr');
            const botao = linha && linha.querySelector('.status-toggle-btn');
            const celula = linha && linha.querySelector('td[data-campo="' + campo + '"]');
            if (!botao || !celula) return;
            try {
                const contexto = JSON.parse(botao.dataset.extra || '{}');
                if (!(campo in contexto)) return;
                contexto[campo] = String(evento.detail.exibido ?? celula.textContent).trim();
                botao.dataset.extra = JSON.stringify(contexto);
            } catch (e) { /* ignora */ }
        });
    </script>
    <script>
        window.INLINE_EDIT_ENDPOINT = 'bomnova.php';
        window.INLINE_EDIT_ACAO = 'ajax_editar_campo';
    </script>
    <script src="assets/inline-edit.js"></script>
    <script>
        // Célula com texto cortado ("…"): mostra o texto inteiro ao passar o mouse
        // (só nas que não têm title próprio).
        window.addEventListener('DOMContentLoaded', function () {
            document.querySelectorAll('.tabela-bom tbody td').forEach(function (td) {
                if (!td.hasAttribute('title') && td.scrollWidth > td.clientWidth) {
                    td.title = td.textContent.trim();
                }
            });
        });
    </script>
    <script>
        // A BOM não tem coluna id: cada linha é achada no banco pela combinação
        // de Planta, Projeto, Material, Tipo, Fornecedor, Componente, PN,
        // Descrição, Consumo e U.M. Quando um DESSES campos é editado, a "chave"
        // da linha muda — então aqui atualiza, na mesma linha da tela, o contexto
        // (data-extra) das outras células e os campos orig_* dos botões (MRP,
        // Planejamento, Excluir). Sem isso, a 2ª edição/clique na mesma linha
        // dava "Não achei essa linha exata" até recarregar a página.
        // Modelo salvo numa linha → o servidor já aplicou em todas as linhas do
        // mesmo material; aqui só atualiza essas células na tela, sem recarregar.
        document.addEventListener('inline-edit:salvo', function (evento) {
            if (!evento.detail || evento.detail.campo !== 'modelo') return;
            const linha = evento.target.closest('tr');
            const celulaEditada = linha && linha.querySelector('td[data-campo="modelo"]');
            if (!celulaEditada) return;
            let material = '';
            try { material = String(JSON.parse(celulaEditada.dataset.extra || '{}').material || '').trim(); } catch (e) { return; }
            if (!material) return;
            const novoModelo = String(evento.detail.exibido ?? celulaEditada.textContent).trim();
            document.querySelectorAll('td[data-campo="modelo"]').forEach(function (celula) {
                if (celula === celulaEditada) return;
                try {
                    if (String(JSON.parse(celula.dataset.extra || '{}').material || '').trim() === material) {
                        celula.textContent = novoModelo;
                        celula.dataset.valorBruto = novoModelo;
                    }
                } catch (e) { /* ignora */ }
            });
        });

        document.addEventListener('inline-edit:salvo', function (evento) {
            const campo = evento.detail && evento.detail.campo;
            const camposChave = ['planta', 'projeto', 'material', 'tipo', 'fornecedor', 'codigo_componente', 'pn', 'descricao', 'consumo', 'um'];
            if (!camposChave.includes(campo)) return;
            const linha = evento.target.closest('tr');
            if (!linha) return;
            const celulaEditada = linha.querySelector('td[data-campo="' + campo + '"]');
            if (!celulaEditada) return;
            // "exibido" = valor como ficou gravado no banco (no Consumo pode ser
            // diferente do digitado, ex.: "1,5" -> "1.5000"); é esse que identifica a linha.
            const novoValor = String(evento.detail.exibido ?? celulaEditada.textContent).trim();
            celulaEditada.dataset.valorBruto = novoValor;

            linha.querySelectorAll('td[data-extra]').forEach(function (celula) {
                try {
                    const contexto = JSON.parse(celula.dataset.extra || '{}');
                    contexto[campo] = novoValor;
                    celula.dataset.extra = JSON.stringify(contexto);
                } catch (e) { /* contexto ilegível — deixa como está */ }
            });
            linha.querySelectorAll('input[name="orig_' + campo + '"]').forEach(function (input) {
                input.value = novoValor;
            });
        });
    </script>
    <script>
        // A edição por duplo clique (assets/inline-edit.js) só atualiza a célula
        // que foi editada — não sabe que o Preço de uma linha depende de outras
        // 5 células dela (Net Price, IPI, PIS, COFINS, ICMS). Por isso, esse
        // observer recalcula o Preço na hora, no navegador, sempre que qualquer
        // uma dessas 5 células muda de valor — usando a mesma fórmula do PHP.
        window.addEventListener('DOMContentLoaded', function () {
            function parseNumeroBr(texto) {
                if (texto === null || texto === undefined) return null;
                texto = texto.trim();
                if (texto === '' || texto === '—') return null;
                // Net Price/IPI/PIS/COFINS/ICMS nunca têm milhar aqui — um ponto sozinho
                // (sem vírgula) É o separador decimal, nunca deve ser removido. Só quando
                // há vírgula é que um ponto antes dela vira separador de milhar.
                const limpo = texto.includes(',')
                    ? texto.replace(/\./g, '').replace(',', '.')
                    : texto;
                const numero = parseFloat(limpo);
                return isNaN(numero) ? null : numero;
            }
            function formatarNumeroBr(numero) {
                return numero.toLocaleString('pt-BR', { minimumFractionDigits: 4, maximumFractionDigits: 4 });
            }
            document.querySelectorAll('tbody tr').forEach(function (linha) {
                const celulaNetPrice = linha.querySelector('td[data-campo="net_price"]');
                const celulaPreco = linha.querySelector('td.js-preco-bomnova');
                if (!celulaNetPrice || !celulaPreco) return;

                const celulaIpi = linha.querySelector('td[data-campo="ipi"]');
                const celulaPis = linha.querySelector('td[data-campo="pis"]');
                const celulaCofins = linha.querySelector('td[data-campo="cofins"]');
                const celulaIcms = linha.querySelector('td[data-campo="icms"]');

                function recalcular() {
                    const netPrice = parseNumeroBr(celulaNetPrice.textContent);
                    if (netPrice === null) {
                        celulaPreco.textContent = '—';
                        return;
                    }
                    const ipi = parseNumeroBr(celulaIpi ? celulaIpi.textContent : null) || 0;
                    const pis = parseNumeroBr(celulaPis ? celulaPis.textContent : null) || 0;
                    const cofins = parseNumeroBr(celulaCofins ? celulaCofins.textContent : null) || 0;
                    const icms = parseNumeroBr(celulaIcms ? celulaIcms.textContent : null) || 0;
                    const icmsFr = icms / 100;
                    const pisFr = pis / 100;
                    const cofinsFr = cofins / 100;
                    const ipiFr = ipi / 100;
                    // Gross-up: Preço = [NetPrice ÷ (100% − (ICMS% + (PIS% − ICMS%×PIS%) + (COFINS% − ICMS%×COFINS%)))] × (1 + IPI%)
                    const divisor = 1 - (icmsFr + (pisFr - icmsFr * pisFr) + (cofinsFr - icmsFr * cofinsFr));
                    if (Math.abs(divisor) < 0.0000001) {
                        celulaPreco.textContent = '—';
                        return;
                    }
                    const preco = (netPrice / divisor) * (1 + ipiFr);
                    celulaPreco.textContent = formatarNumeroBr(preco);
                }

                [celulaNetPrice, celulaIpi, celulaPis, celulaCofins, celulaIcms].forEach(function (celula) {
                    if (!celula) return;
                    new MutationObserver(recalcular).observe(celula, { childList: true, characterData: true, subtree: true });
                });
            });
        });
    </script>
    <script>
        // Exclusão recarrega a página (a linha some da tabela, então não há
        // linha pra manter na tela), mas guarda a posição do scroll antes de
        // enviar e restaura depois do reload, pra não voltar pro topo.
        document.addEventListener('submit', function (evento) {
            const form = evento.target;
            const acaoInput = form.querySelector('input[name="acao"]');
            if (acaoInput && acaoInput.value === 'excluir_linha_bomnova') {
                sessionStorage.setItem('bomnova_scroll', String(window.scrollY));
            }
        });
        window.addEventListener('DOMContentLoaded', function () {
            const scrollSalvo = sessionStorage.getItem('bomnova_scroll');
            if (scrollSalvo !== null) {
                window.scrollTo(0, parseInt(scrollSalvo, 10) || 0);
                sessionStorage.removeItem('bomnova_scroll');
            }
        });
    </script>
</body>
</html>