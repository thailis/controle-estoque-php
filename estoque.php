<?php
require_once 'conexao.php';
require_once __DIR__ . '/mrp_calculo.php'; // condicaoPlantaEdiBomSql()

require_once 'auth.php';
exigirLogin();
set_time_limit(300);

// Interpreta números em formato BR: "1.400" = 1400 (milhar), "1.234,56" = 1234.56,
// "1234,5" = 1234.5. Se o ponto sozinho não parecer um agrupamento de milhar
// (grupos de exatamente 3 dígitos), é tratado como separador decimal mesmo.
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

function normalizarTextoEstoque(string $texto): string
{
    $texto = mb_strtolower(trim($texto), 'UTF-8');
    $mapa = [
        'á' => 'a', 'à' => 'a', 'ã' => 'a', 'â' => 'a', 'ä' => 'a',
        'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
        'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i',
        'ó' => 'o', 'ò' => 'o', 'õ' => 'o', 'ô' => 'o', 'ö' => 'o',
        'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u',
        'ç' => 'c',
    ];
    return strtr($texto, $mapa);
}

$mensagens = [];
$importados = 0;
$erros = 0;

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

            $cabecalhoOriginal = fgetcsv($handle, 0, $separador, '"', '\\');
            if ($cabecalhoOriginal === false) {
                $mensagens[] = "❌ Arquivo vazio ou inválido.";
            } else {
                // O Excel costuma gravar um BOM (marcador invisível) na primeira célula do CSV.
                if (isset($cabecalhoOriginal[0])) {
                    $cabecalhoOriginal[0] = preg_replace('/^\xEF\xBB\xBF/', '', $cabecalhoOriginal[0]);
                }

                $cabecalho = array_map('normalizarTextoEstoque', $cabecalhoOriginal);

                $idxCodigo = null;
                $idxDescricao = null;
                $idxEstoqueTotal = null;

                foreach ([
                           'codigo_componente',
                           'componente',
                           'codigo do componente',
                           'codigo componente',
                            'cod componente',
                            'codigo_do_componente'
                ] as $candidato) {
                    $pos = array_search($candidato, $cabecalho, true);
                    if ($pos !== false) { $idxCodigo = $pos; break; }
                }
                $idxDescricao = array_search('descricao', $cabecalho, true);
                $idxEstoqueTotal = array_search('estoque', $cabecalho, true);

                // Qualquer coluna que não seja codigo/descricao/estoque é tratada como
                // uma coluna de planta (ex.: "2401", "2403"), usando o texto original
                // do cabeçalho (sem normalizar) como identificador da planta.
                // Colunas que o próprio "Exportar CSV" desta tela gera e que NÃO são
                // planta — ignoradas pra o CSV exportado poder ser reimportado sem
                // virar estoque falso. "Sem planta" vira estoque sem planta (NULL).
                $colunasIgnoradas = ['total', 'demanda', 'mrp', 'atendidos', 'fornecedor'];
                $colunasPlanta = [];
                foreach ($cabecalhoOriginal as $indice => $nomeOriginal) {
                    if ($indice === $idxCodigo || $indice === $idxDescricao || $indice === $idxEstoqueTotal) {
                        continue;
                    }
                    if (in_array($cabecalho[$indice], $colunasIgnoradas, true)) {
                        continue;
                    }
                    if ($cabecalho[$indice] === 'sem planta' || $cabecalho[$indice] === 'ajustes') {
                        $colunasPlanta[$indice] = null;
                        continue;
                    }
                    $nomeLimpo = trim($nomeOriginal);
                    if ($nomeLimpo === '') {
                        continue;
                    }
                    $colunasPlanta[$indice] = $nomeLimpo;
                }

                if ($idxCodigo === null) {
                    $mensagens[] = "❌ Não encontrei a coluna do componente. Use 'codigo_componente' no cabeçalho.";
                } else {
                if (isset($_POST['limpar_tabela'])) {
                    // Limpa o estoque, mas MANTÉM as baixas dos EDIs atendidos (coluna
                    // "Atendidos") — elas não vêm no CSV e não podem sumir.
                    mysqli_query($conn, "DELETE FROM estoque WHERE COALESCE(origem, '') NOT IN ('demanda_edi', 'reversao_edi')");
                    $mensagens[] = "🗑️ Estoque limpo antes da importação (baixas dos EDIs atendidos mantidas).";
                }

                $tamanhoLote = 200;
                $lote = [];

                // Descrição vem SEMPRE da BOM (a coluna "descricao" do CSV, se vier, é ignorada).
                $descricoesBomCsv = [];
                $resDescBomCsv = mysqli_query($conn, "SELECT TRIM(codigo_componente) AS c, MAX(NULLIF(TRIM(descricao), '')) AS d FROM bomnova WHERE codigo_componente IS NOT NULL GROUP BY TRIM(codigo_componente)");
                if ($resDescBomCsv) {
                    while ($ld = mysqli_fetch_assoc($resDescBomCsv)) {
                        $descricoesBomCsv[(string) $ld['c']] = (string) ($ld['d'] ?? '');
                    }
                }

                $flushLote = function () use ($conn, &$lote, &$importados, &$erros, &$mensagens) {
                    if (empty($lote)) {
                        return;
                    }
                    $linhasSql = [];
                    foreach ($lote as $valores) {
                        [$cod, $desc, $est, $planta] = $valores;
                        $plantaSql = $planta === null ? 'NULL' : "'" . mysqli_real_escape_string($conn, (string) $planta) . "'";
                        $linhasSql[] = "('" . mysqli_real_escape_string($conn, (string) $cod) . "', '"
                            . mysqli_real_escape_string($conn, (string) $desc) . "', " . (float) $est . ", " . $plantaSql . ")";
                    }
                    $sql = "INSERT INTO estoque (codigo_componente, descricao, estoque, planta) VALUES " . implode(', ', $linhasSql);

                    if (mysqli_query($conn, $sql)) {
                        $importados += count($lote);
                    } else {
                        $erros += count($lote);
                        $mensagens[] = "⚠️ Erro ao inserir um lote de " . count($lote) . " linha(s): " . mysqli_error($conn);
                    }
                    $lote = [];
                };

                mysqli_autocommit($conn, false);

                $linhaNum = 1;
                while (($linha = fgetcsv($handle, 0, $separador, '"', '\\')) !== false) {
                    $linhaNum++;

                    if (count(array_filter($linha, fn($v) => trim((string) $v) !== '')) === 0) {
                        continue;
                    }

                    if (count($linha) !== count($cabecalho)) {
                        $erros++;
                        $mensagens[] = "⚠️ Linha $linhaNum ignorada (número de colunas não confere).";
                        continue;
                    }

                    $codigo_componente = trim((string) ($linha[$idxCodigo] ?? ''));
                    if ($codigo_componente === '') {
                        $erros++;
                        $mensagens[] = "⚠️ Linha $linhaNum ignorada: componente vazio.";
                        continue;
                    }
                    $descricao = $descricoesBomCsv[$codigo_componente] ?? '';

                    $gravouAlgumaPlanta = false;
                    foreach ($colunasPlanta as $indice => $nomePlanta) {
                        $valorBruto = trim((string) ($linha[$indice] ?? ''));
                        if ($valorBruto === '') {
                            continue; // planta sem valor nessa linha, pula sem erro
                        }
                        $valor = parseNumeroBr($valorBruto);
                        if ($valor === null) {
                            $erros++;
                            $mensagens[] = "⚠️ Linha $linhaNum, planta '" . ($nomePlanta ?? 'Sem planta') . "': valor '$valorBruto' inválido.";
                            continue;
                        }
                        $lote[] = [$codigo_componente, $descricao, $valor, $nomePlanta];
                        $gravouAlgumaPlanta = true; // (nomePlanta null = coluna "Sem planta")

                        if (count($lote) >= $tamanhoLote) {
                            $flushLote();
                        }
                    }

                    // Sem nenhuma coluna de planta preenchida: usa a coluna "estoque" total,
                    // como no formato simples de sempre (sem planta definida).
                    if (!$gravouAlgumaPlanta && $idxEstoqueTotal !== null) {
                        $estoqueBruto = (string) ($linha[$idxEstoqueTotal] ?? '0');
                        $estoque = parseNumeroBr($estoqueBruto) ?? 0;
                        $lote[] = [$codigo_componente, $descricao, $estoque, null];

                        if (count($lote) >= $tamanhoLote) {
                            $flushLote();
                        }
                    }
                }
                $flushLote();

                mysqli_commit($conn);
                mysqli_autocommit($conn, true);

                $mensagens[] = "✅ Importação concluída: $importados linha(s) importada(s), $erros erro(s).";
                }
            }
            fclose($handle);
        }
    }
}

function h(mixed $valor): string
{
    return htmlspecialchars((string) $valor, ENT_QUOTES, 'UTF-8');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'ajax_editar_campo') {
    header('Content-Type: application/json; charset=UTF-8');
    if (!ehComprador()) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'erro' => 'Você está como Visualizador e não pode editar.']);
        exit;
    }

    $codigoAjuste = trim((string) ($_POST['id'] ?? ''));
    $plantaChave = trim((string) ($_POST['campo'] ?? ''));
    $valorTexto = trim((string) ($_POST['valor'] ?? ''));

    if ($codigoAjuste === '' || $plantaChave === '') {
        echo json_encode(['ok' => false, 'erro' => 'Requisição inválida.']);
        exit;
    }

    $novoValor = parseNumeroBr($valorTexto);
    if ($novoValor === null) {
        echo json_encode(['ok' => false, 'erro' => 'Valor inválido.']);
        exit;
    }

    // Mesma lógica do formulário de ajuste: recalcula o valor ATUAL somado
    // daquela planta específica, direto no servidor, e grava só a diferença
    // como uma linha de ajuste — nunca sobrescreve o histórico.
    $stmtAtual = mysqli_prepare($conn, "
        SELECT SUM(COALESCE(CAST(estoque AS DECIMAL(18,4)), 0)) AS valor
        FROM estoque
        WHERE codigo_componente = ? AND COALESCE(NULLIF(TRIM(planta), ''), 'SEM_PLANTA') = ?
          AND COALESCE(origem, '') NOT IN ('demanda_edi', 'reversao_edi')
    ");
    mysqli_stmt_bind_param($stmtAtual, 'ss', $codigoAjuste, $plantaChave);
    mysqli_stmt_execute($stmtAtual);
    $valorAtual = (float) (mysqli_fetch_assoc(mysqli_stmt_get_result($stmtAtual))['valor'] ?? 0);
    mysqli_stmt_close($stmtAtual);

    $delta = $novoValor - $valorAtual;

    if (abs($delta) > 0.0001) {
        $stmtDescAtual = mysqli_prepare($conn, "SELECT COALESCE(
                (SELECT MAX(NULLIF(TRIM(descricao), '')) FROM bomnova WHERE TRIM(codigo_componente) = TRIM(?)),
                (SELECT MAX(descricao) FROM estoque WHERE codigo_componente = ?)
            ) AS descricao");
        mysqli_stmt_bind_param($stmtDescAtual, 'ss', $codigoAjuste, $codigoAjuste);
        mysqli_stmt_execute($stmtDescAtual);
        $descricaoParaAjuste = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtDescAtual))['descricao'] ?? null;
        mysqli_stmt_close($stmtDescAtual);

        $plantaReal = $plantaChave === 'SEM_PLANTA' ? null : $plantaChave;
        $stmtAjuste = mysqli_prepare($conn, "
            INSERT INTO estoque (codigo_componente, descricao, estoque, planta, origem)
            VALUES (?, ?, ?, ?, 'ajuste_manual')
        ");
        mysqli_stmt_bind_param($stmtAjuste, 'ssds', $codigoAjuste, $descricaoParaAjuste, $delta, $plantaReal);
        mysqli_stmt_execute($stmtAjuste);
        mysqli_stmt_close($stmtAjuste);
    }

    echo json_encode(['ok' => true, 'exibido' => number_format($novoValor, 2, ',', '.')]);
    exit;
}

// Exclui um componente inteiro da tela de estoque — apaga TODAS as linhas
// (todas as plantas, todo o histórico de ajustes) daquele codigo_componente
// na tabela "estoque". A tela é agrupada por componente (soma de todas as
// plantas), então excluir aqui remove o componente inteiro dessa janela.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'excluir_componente_estoque') {
    exigirComprador();
    $codigoExcluir = trim((string) ($_POST['codigo'] ?? ''));
    if ($codigoExcluir !== '') {
        $stmtExcluirEstoque = mysqli_prepare($conn, "DELETE FROM estoque WHERE codigo_componente = ?");
        mysqli_stmt_bind_param($stmtExcluirEstoque, 's', $codigoExcluir);
        mysqli_stmt_execute($stmtExcluirEstoque);
        mysqli_stmt_close($stmtExcluirEstoque);
    }

    $paginaVoltaExcluir = (int) ($_POST['pagina_atual'] ?? 1);
    $buscaVoltaExcluir = (string) ($_POST['busca_atual'] ?? '');
    header('Location: estoque.php?pagina=' . $paginaVoltaExcluir . '&busca=' . urlencode($buscaVoltaExcluir) . '&excluido=1');
    exit;
}

// ---------- Ajuste manual de estoque ----------
// A tabela "estoque" funciona como livro-razão (várias linhas por componente/
// planta, somadas na tela). Por isso, "editar" aqui NUNCA sobrescreve nem
// apaga linha nenhuma — em vez disso, insere uma linha de AJUSTE com a
// DIFERENÇA entre o valor atual (soma) e o valor novo desejado, marcada com
// origem = "ajuste_manual". Isso preserva o histórico completo (de onde veio
// cada entrada) e continua permitindo auditoria depois.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'editar_estoque_ajuste') {
    exigirComprador();
    $codigoAjuste = trim($_POST['codigo_componente_editado'] ?? '');
    if ($codigoAjuste === '') {
        $mensagens[] = '❌ Componente inválido pra ajuste.';
    } else {
        // Recalcula os valores ATUAIS (somados) por planta, direto no servidor —
        // nunca confia em nenhum valor "atual" que tenha vindo escondido do
        // formulário, pra não correr risco de calcular o ajuste errado se o
        // estoque tiver mudado entre a página carregar e o clique em Salvar.
        $atuais = [];
        $stmtAtual = mysqli_prepare($conn, "
            SELECT COALESCE(NULLIF(TRIM(planta), ''), 'SEM_PLANTA') AS planta_chave,
                   SUM(COALESCE(CAST(estoque AS DECIMAL(18,4)), 0)) AS valor
            FROM estoque
            WHERE codigo_componente = ?
              AND COALESCE(origem, '') NOT IN ('demanda_edi', 'reversao_edi')
            GROUP BY COALESCE(NULLIF(TRIM(planta), ''), 'SEM_PLANTA')
        ");
        mysqli_stmt_bind_param($stmtAtual, 's', $codigoAjuste);
        mysqli_stmt_execute($stmtAtual);
        $resAtual = mysqli_stmt_get_result($stmtAtual);
        while ($linhaAtual = mysqli_fetch_assoc($resAtual)) {
            $atuais[$linhaAtual['planta_chave']] = (float) $linhaAtual['valor'];
        }
        mysqli_stmt_close($stmtAtual);

        // Descrição não é editável aqui — usa a que já existe no componente,
        // só pra a linha de ajuste ficar legível se alguém consultar o banco.
        $stmtDescAtual = mysqli_prepare($conn, "SELECT COALESCE(
                (SELECT MAX(NULLIF(TRIM(descricao), '')) FROM bomnova WHERE TRIM(codigo_componente) = TRIM(?)),
                (SELECT MAX(descricao) FROM estoque WHERE codigo_componente = ?)
            ) AS descricao");
        mysqli_stmt_bind_param($stmtDescAtual, 'ss', $codigoAjuste, $codigoAjuste);
        mysqli_stmt_execute($stmtDescAtual);
        $descricaoParaAjuste = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtDescAtual))['descricao'] ?? null;
        mysqli_stmt_close($stmtDescAtual);

        $ajustesFeitos = 0;
        $valoresPostados = $_POST['planta_valor'] ?? [];

        foreach ($valoresPostados as $plantaChave => $valorTexto) {
            $novoValor = parseNumeroBr((string) $valorTexto) ?? 0.0;
            $valorAtual = $atuais[$plantaChave] ?? 0.0;
            $delta = $novoValor - $valorAtual;

            if (abs($delta) > 0.0001) {
                $plantaReal = $plantaChave === 'SEM_PLANTA' ? null : $plantaChave;
                $stmtAjuste = mysqli_prepare($conn, "
                    INSERT INTO estoque (codigo_componente, descricao, estoque, planta, origem)
                    VALUES (?, ?, ?, ?, 'ajuste_manual')
                ");
                mysqli_stmt_bind_param($stmtAjuste, 'ssds', $codigoAjuste, $descricaoParaAjuste, $delta, $plantaReal);
                mysqli_stmt_execute($stmtAjuste);
                mysqli_stmt_close($stmtAjuste);
                $ajustesFeitos++;
            }
        }

        $paginaVolta = (int) ($_POST['pagina_atual'] ?? 1);
        $buscaVolta = (string) ($_POST['busca_atual'] ?? '');
        $flag = $ajustesFeitos > 0 ? 'ajustado=1' : 'sem_mudanca=1';
        header('Location: estoque.php?pagina=' . $paginaVolta . '&busca=' . urlencode($buscaVolta) . '&' . $flag . '#linha-' . urlencode($codigoAjuste));
        exit;
    }
}

// ---------- Entrada manual (novo componente ou nova quantidade) ----------
// Grava UMA linha nova no livro-razão do estoque, com origem 'entrada_manual'.
// Se o componente já existir, a quantidade é SOMADA ao que já tem naquela
// planta (não substitui). Descrição em branco = puxa da BOM.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'inserir_manual_estoque') {
    exigirComprador();
    $codigoNovo = trim((string) ($_POST['codigo_componente'] ?? ''));
    $descricaoNova = trim((string) ($_POST['descricao'] ?? ''));
    $plantaNova = trim((string) ($_POST['planta'] ?? ''));
    $quantidadeNova = parseNumeroBr((string) ($_POST['quantidade'] ?? ''));

    if ($codigoNovo === '' || $quantidadeNova === null) {
        header('Location: estoque.php?erro_manual=1');
        exit;
    }

    // Componente da BOM: a descrição é SEMPRE a da BOM (o que for digitado só vale
    // para componente que não está na BOM).
    $stmtSoBom = mysqli_prepare($conn, "SELECT MAX(NULLIF(TRIM(descricao), '')) AS descricao FROM bomnova WHERE TRIM(codigo_componente) = ?");
    mysqli_stmt_bind_param($stmtSoBom, 's', $codigoNovo);
    mysqli_stmt_execute($stmtSoBom);
    $descricaoDaBom = (string) (mysqli_fetch_assoc(mysqli_stmt_get_result($stmtSoBom))['descricao'] ?? '');
    mysqli_stmt_close($stmtSoBom);
    if ($descricaoDaBom !== '') {
        $descricaoNova = $descricaoDaBom;
    }

    if ($descricaoNova === '') {
        $stmtDescBom = mysqli_prepare($conn, "
            SELECT COALESCE(
                (SELECT MAX(NULLIF(TRIM(descricao), '')) FROM bomnova WHERE TRIM(codigo_componente) = ?),
                (SELECT MAX(NULLIF(TRIM(descricao), '')) FROM estoque WHERE TRIM(codigo_componente) = ?)
            ) AS descricao
        ");
        mysqli_stmt_bind_param($stmtDescBom, 'ss', $codigoNovo, $codigoNovo);
        mysqli_stmt_execute($stmtDescBom);
        $descricaoNova = (string) (mysqli_fetch_assoc(mysqli_stmt_get_result($stmtDescBom))['descricao'] ?? '');
        mysqli_stmt_close($stmtDescBom);
    }

    $plantaReal = ($plantaNova === '' || $plantaNova === 'SEM_PLANTA') ? null : $plantaNova;
    $stmtNovo = mysqli_prepare($conn, "
        INSERT INTO estoque (codigo_componente, descricao, estoque, planta, origem)
        VALUES (?, ?, ?, ?, 'entrada_manual')
    ");
    mysqli_stmt_bind_param($stmtNovo, 'ssds', $codigoNovo, $descricaoNova, $quantidadeNova, $plantaReal);
    mysqli_stmt_execute($stmtNovo);
    mysqli_stmt_close($stmtNovo);

    header('Location: estoque.php?busca=' . urlencode($codigoNovo) . '&inserido=1#linha-' . urlencode($codigoNovo));
    exit;
}

// Descrição do estoque = descrição da BOM. Grava no banco a descrição atual da BOM
// em todas as linhas do estoque cujo componente está na BOM (só as que estão
// diferentes). Componente que não está na BOM mantém a descrição que já tinha.
// Mesma regra da tela: prefere a descrição das linhas com MRP <> 'N'.
function sincronizarDescricaoEstoqueComBom(mysqli $conn): int
{
    $sql = "
        UPDATE estoque e
        JOIN (
            SELECT TRIM(codigo_componente) AS codigo,
                   COALESCE(
                       MAX(CASE WHEN mrp IS NULL OR UPPER(TRIM(mrp)) <> 'N' THEN NULLIF(TRIM(descricao), '') END),
                       MAX(NULLIF(TRIM(descricao), ''))
                   ) AS descricao
            FROM bomnova
            WHERE codigo_componente IS NOT NULL AND TRIM(codigo_componente) <> ''
            GROUP BY TRIM(codigo_componente)
        ) b ON b.codigo = TRIM(e.codigo_componente)
        SET e.descricao = b.descricao
        WHERE b.descricao IS NOT NULL
          AND (e.descricao IS NULL OR e.descricao <> b.descricao)
    ";
    try {
        if (mysqli_query($conn, $sql)) {
            return (int) mysqli_affected_rows($conn);
        }
    } catch (Throwable $erroSync) {
        error_log('Sincronizar descrição estoque x BOM: ' . $erroSync->getMessage());
    }
    return 0;
}
$descricoesAtualizadas = sincronizarDescricaoEstoqueComBom($conn);

$porPagina = 50;
$pagina = isset($_GET['pagina']) ? max(1, (int)$_GET['pagina']) : 1;
$offset = ($pagina - 1) * $porPagina;

$busca = isset($_GET['busca']) ? trim($_GET['busca']) : '';
$editandoCodigo = trim($_GET['editar'] ?? '');

$where = '';
$params = [];
$tipos = '';

if ($busca !== '') {
    // Filtra o COMPONENTE inteiro (todas as linhas dele), não só as linhas cuja
    // descrição bate — senão o Total ficava parcial ao buscar por descrição.
    // Busca pela descrição também olha a da BOM (pra achar quem não tem descrição no estoque)
    // Aceita VÁRIOS termos de uma vez, separados por ; , ou quebra de linha
    // (ex.: "12058499; 12058500"). Códigos separados só por espaço também
    // funcionam ("12058499 12058500") — mas texto de descrição com espaço
    // ("Strap 2") continua sendo uma busca só.
    $termosBusca = array_values(array_filter(array_map('trim', preg_split('/[;,\r\n\t]+/', $busca)), fn($t) => $t !== ''));
    if (count($termosBusca) === 1 && str_contains($termosBusca[0], ' ')) {
        $partes = preg_split('/\s+/', $termosBusca[0]);
        $todasCodigo = true;
        foreach ($partes as $parte) {
            if (!preg_match('/^[A-Za-z0-9.\-]+$/', $parte) || !preg_match('/\d/', $parte)) { $todasCodigo = false; break; }
        }
        if ($todasCodigo) { $termosBusca = $partes; }
    }
    $termosBusca = array_values(array_unique($termosBusca));
    $clausulas = [];
    foreach ($termosBusca as $termo) {
        $clausulas[] = "(e.codigo_componente IN (SELECT codigo_componente FROM estoque WHERE codigo_componente LIKE ? OR descricao LIKE ?)
              OR TRIM(e.codigo_componente) IN (SELECT TRIM(codigo_componente) FROM bomnova WHERE descricao LIKE ?))";
        $buscaLike = "%$termo%";
        array_push($params, $buscaLike, $buscaLike, $buscaLike);
        $tipos .= 'sss';
    }
    $where = 'WHERE ' . implode(' OR ', $clausulas);
}

// Lista de plantas existentes na base (vira uma coluna por planta na tabela)
$plantas = [];
// "Recebido" não é mais coluna: a Programação só manda para o estoque com a planta preenchida.
$resPlantas = mysqli_query($conn, "SELECT DISTINCT planta FROM estoque WHERE planta IS NOT NULL AND TRIM(planta) <> '' AND UPPER(TRIM(planta)) <> 'RECEBIDO' ORDER BY planta");
while ($linhaPlanta = mysqli_fetch_assoc($resPlantas)) {
    $plantas[] = $linhaPlanta['planta'];
}
// Plantas que aparecem SEMPRE como coluna (mesmo sem nenhum valor ainda),
// pra poder lançar estoque nelas direto com duplo clique.
$plantasFixas = ['2402', '2403', '2404'];
$plantas = array_values(array_unique(array_merge(array_map('trim', $plantas), $plantasFixas)));
sort($plantas, SORT_NATURAL);

// Componentes da BOM, pra sugerir no campo da entrada manual
$componentesBom = [];
$resCompBom = mysqli_query($conn, "SELECT TRIM(codigo_componente) AS codigo, MAX(NULLIF(TRIM(descricao), '')) AS descricao FROM bomnova WHERE codigo_componente IS NOT NULL AND TRIM(codigo_componente) <> '' GROUP BY TRIM(codigo_componente) ORDER BY codigo");
if ($resCompBom) {
    while ($linhaCompBom = mysqli_fetch_assoc($resCompBom)) {
        $componentesBom[$linhaCompBom['codigo']] = (string) ($linhaCompBom['descricao'] ?? '');
    }
}

// Existe alguma linha sem planta definida? (formato simples antigo, sem quebra por planta)
// "Sem planta" agora = só o que NÃO é EDI (ajustes manuais, CSV sem planta).
// As baixas de EDI confirmados ficam na coluna própria "Atendidos".
$resSemPlanta = mysqli_query($conn, "SELECT COUNT(*) AS total FROM estoque WHERE (planta IS NULL OR TRIM(planta) = '') AND COALESCE(origem, '') NOT IN ('demanda_edi', 'reversao_edi')");
$temSemPlanta = (int) (mysqli_fetch_assoc($resSemPlanta)['total'] ?? 0) > 0;

// Total de componentes distintos (para paginação)
$sqlTotal = "SELECT COUNT(DISTINCT e.codigo_componente) AS total FROM estoque e $where";
if ($busca !== '') {
    $stmtTotal = mysqli_prepare($conn, $sqlTotal);
    mysqli_stmt_bind_param($stmtTotal, $tipos, ...$params);
    mysqli_stmt_execute($stmtTotal);
    $resultTotal = mysqli_stmt_get_result($stmtTotal);
} else {
    $resultTotal = mysqli_query($conn, $sqlTotal);
}
$total = mysqli_fetch_assoc($resultTotal)['total'];
$totalPaginas = max(1, ceil($total / $porPagina));

// Soma geral de estoque (todas as plantas), útil pra ter noção geral da base
$sqlSoma = "SELECT SUM(COALESCE(CAST(e.estoque AS DECIMAL(18,4)), 0)) AS soma FROM estoque e $where";
if ($busca !== '') {
    $stmtSoma = mysqli_prepare($conn, $sqlSoma);
    mysqli_stmt_bind_param($stmtSoma, $tipos, ...$params);
    mysqli_stmt_execute($stmtSoma);
    $resultSoma = mysqli_stmt_get_result($stmtSoma);
} else {
    $resultSoma = mysqli_query($conn, $sqlSoma);
}
$somaEstoque = (float) (mysqli_fetch_assoc($resultSoma)['soma'] ?? 0);

// Monta uma linha por componente, com descrição, total (soma de todas as plantas) e status MRP
function montarSqlComponentes(string $where): string
{
    // Descrição: a da BOM manda (se renomear na BOM, muda aqui na hora). A
    // gravada no estoque só aparece pra componente que não está na BOM.
    return "SELECT e.codigo_componente,
                   COALESCE(MAX(bom.descricao), MAX(NULLIF(TRIM(e.descricao), ''))) AS descricao,
                   SUM(COALESCE(CAST(e.estoque AS DECIMAL(18,4)), 0)) AS total,
                   MAX(bom.tem_ativo) AS tem_ativo,
                   MAX(bom.total_linhas) AS total_linhas,
                   MAX(bom.fornecedores) AS fornecedores
            FROM estoque e
            LEFT JOIN (
                SELECT TRIM(codigo_componente) AS codigo_componente,
                       MAX(CASE WHEN mrp IS NULL OR TRIM(mrp) = '' OR UPPER(TRIM(mrp)) <> 'N' THEN 1 ELSE 0 END) AS tem_ativo,
                       COUNT(*) AS total_linhas,
                       GROUP_CONCAT(DISTINCT NULLIF(TRIM(fornecedor), '') ORDER BY TRIM(fornecedor) SEPARATOR ', ') AS fornecedores,
                       COALESCE(
                           MAX(CASE WHEN mrp IS NULL OR UPPER(TRIM(mrp)) <> 'N' THEN NULLIF(TRIM(descricao), '') END),
                           MAX(NULLIF(TRIM(descricao), ''))
                       ) AS descricao
                FROM bomnova
                GROUP BY TRIM(codigo_componente)
            ) bom ON bom.codigo_componente = TRIM(e.codigo_componente)
            $where
            GROUP BY e.codigo_componente";
}

// Demanda PENDENTE por componente: EDIs ainda NÃO atendidos × consumo da BOM.
// Mesma explosão usada em edi.php ao marcar Atendido: casa pelo MATERIAL do
// EDI e só considera linhas da BOM com MRP <> 'N'. Os EDIs já atendidos NÃO
// entram aqui — eles já foram baixados do estoque (linhas 'demanda_edi', na
// coluna "Sem planta"), então entrar de novo seria descontar duas vezes.
// Se a BOM tiver linhas repetidas do mesmo componente no mesmo material,
// usa o maior consumo (não soma as repetições).
function demandaPendentePorComponente(mysqli $conn, array $codigos): array
{
    $codigosTrim = array_values(array_unique(array_filter(array_map(fn($c) => trim((string) $c), $codigos), fn($c) => $c !== '')));
    if (empty($codigosTrim)) {
        return [];
    }
    $placeholders = implode(',', array_fill(0, count($codigosTrim), '?'));
    // EDI x BOM pela planta (2401/2402): EDI da 2401 só soma na linha da BOM da 2401
    $condPlantaEdi = condicaoPlantaEdiBomSql($conn);
    $plantaSel = $condPlantaEdi !== '' ? "COALESCE(TRIM(planta), '')" : "''";
    $stmt = mysqli_prepare($conn, "
        SELECT b.codigo_componente,
               SUM(COALESCE(CAST(e.quantidade AS DECIMAL(18,4)), 0) * b.consumo) AS demanda
        FROM edi e
        JOIN (
            SELECT TRIM(material) AS material,
                   TRIM(codigo_componente) AS codigo_componente,
                   {$plantaSel} AS planta,
                   MAX(COALESCE(CAST(NULLIF(REPLACE(TRIM(consumo), ',', '.'), '') AS DECIMAL(18,6)), 0)) AS consumo
            FROM bomnova
            WHERE (mrp IS NULL OR UPPER(TRIM(mrp)) <> 'N')
              AND TRIM(codigo_componente) IN ($placeholders)
            GROUP BY TRIM(material), TRIM(codigo_componente), {$plantaSel}
        ) b ON b.material = TRIM(e.material){$condPlantaEdi}
        WHERE (e.atendido = 0 OR e.atendido IS NULL)
          AND b.consumo > 0
        GROUP BY b.codigo_componente
    ");
    mysqli_stmt_bind_param($stmt, str_repeat('s', count($codigosTrim)), ...$codigosTrim);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $mapa = [];
    while ($linha = mysqli_fetch_assoc($res)) {
        $mapa[$linha['codigo_componente']] = (float) $linha['demanda'];
    }
    mysqli_stmt_close($stmt);
    return $mapa;
}

function statusMrp(?int $totalLinhas, ?int $temAtivo): array
{
    if ($totalLinhas === null) {
        return ['badge-mrp-none', 'Não cadastrado'];
    }
    if ((int) $temAtivo === 1) {
        return ['badge-mrp-s', 'S'];
    }
    return ['badge-mrp-n', 'N'];
}

// Exportação CSV: traz TODOS os componentes filtrados (ignora a paginação da tela)
if (($_GET['exportar'] ?? '') === 'csv') {
    $sqlExport = montarSqlComponentes($where) . " ORDER BY e.codigo_componente";
    if ($busca !== '') {
        $stmtExport = mysqli_prepare($conn, $sqlExport);
        mysqli_stmt_bind_param($stmtExport, $tipos, ...$params);
        mysqli_stmt_execute($stmtExport);
        $resultExport = mysqli_stmt_get_result($stmtExport);
    } else {
        $resultExport = mysqli_query($conn, $sqlExport);
    }

    $componentesExport = [];
    while ($linha = mysqli_fetch_assoc($resultExport)) {
        $componentesExport[$linha['codigo_componente']] = $linha;
    }

    $porPlantaExport = [];
    $demandaExport = [];
    if (!empty($componentesExport)) {
        $codigos = array_keys($componentesExport);
        $placeholders = implode(',', array_fill(0, count($codigos), '?'));
        $tiposCodigos = str_repeat('s', count($codigos));
        $stmtPlanta = mysqli_prepare($conn, "
            SELECT codigo_componente, CASE WHEN COALESCE(origem, '') IN ('demanda_edi', 'reversao_edi') THEN '__ATENDIDOS__' ELSE COALESCE(NULLIF(TRIM(planta), ''), '') END AS planta,
                   SUM(COALESCE(CAST(estoque AS DECIMAL(18,4)), 0)) AS valor
            FROM estoque
            WHERE codigo_componente IN ($placeholders)
            GROUP BY codigo_componente, CASE WHEN COALESCE(origem, '') IN ('demanda_edi', 'reversao_edi') THEN '__ATENDIDOS__' ELSE COALESCE(NULLIF(TRIM(planta), ''), '') END
        ");
        mysqli_stmt_bind_param($stmtPlanta, $tiposCodigos, ...$codigos);
        mysqli_stmt_execute($stmtPlanta);
        $resPlantaExport = mysqli_stmt_get_result($stmtPlanta);
        while ($linha = mysqli_fetch_assoc($resPlantaExport)) {
            $porPlantaExport[$linha['codigo_componente']][$linha['planta']] = (float) $linha['valor'];
        }

        $demandaPendenteExport = demandaPendentePorComponente($conn, $codigos);
        foreach ($codigos as $cod) {
            $demandaExport[$cod] = $demandaPendenteExport[trim((string) $cod)] ?? 0.0;
        }
    }

    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="estoque-' . date('Y-m-d-His') . '.csv"');
    echo "\xEF\xBB\xBF";
    $saida = fopen('php://output', 'w');

    $cabecalhoCsv = ['Componente', 'Descrição', 'Fornecedor'];
    foreach ($plantas as $p) { $cabecalhoCsv[] = $p; }
    if ($temSemPlanta) { $cabecalhoCsv[] = 'Ajustes'; }
    $cabecalhoCsv[] = 'Atendidos';
    $cabecalhoCsv[] = 'Total';
    $cabecalhoCsv[] = 'Demanda';
    $cabecalhoCsv[] = 'MRP';
    fputcsv($saida, $cabecalhoCsv, ';', '"', '');

    foreach ($componentesExport as $codigo => $linha) {
        [, $mrpTexto] = statusMrp($linha['total_linhas'] !== null ? (int) $linha['total_linhas'] : null, $linha['tem_ativo'] !== null ? (int) $linha['tem_ativo'] : null);
        $linhaCsv = [$codigo, $linha['descricao'], $linha['fornecedores'] ?? ''];
        // Estoque vem do banco com ponto decimal (ex.: 1234.5600). O Excel em português
        // espera vírgula decimal e lê o ponto como separador de milhar, concatenando os
        // dígitos (1234.5600 vira 12.345.600). Formatando aqui com vírgula e sem
        // separador de milhar, o Excel-BR lê certo.
        foreach ($plantas as $p) {
            $valorPlanta = $porPlantaExport[$codigo][$p] ?? null;
            $linhaCsv[] = $valorPlanta !== null ? number_format($valorPlanta, 2, ',', '') : '';
        }
        if ($temSemPlanta) {
            $valorSemPlanta = $porPlantaExport[$codigo][''] ?? null;
            $linhaCsv[] = $valorSemPlanta !== null ? number_format($valorSemPlanta, 2, ',', '') : '';
        }
        $atendidosCsv = -($porPlantaExport[$codigo]['__ATENDIDOS__'] ?? 0.0);
        $linhaCsv[] = number_format($atendidosCsv, 2, ',', '');
        $linhaCsv[] = number_format((float) $linha['total'], 2, ',', '');
        $linhaCsv[] = number_format($demandaExport[$codigo] ?? 0.0, 2, ',', '');
        $linhaCsv[] = $mrpTexto;
        fputcsv($saida, $linhaCsv, ';', '"', '');
    }
    fclose($saida);
    exit;
}

$sql = montarSqlComponentes($where) . " ORDER BY e.codigo_componente LIMIT ? OFFSET ?";
$stmt = mysqli_prepare($conn, $sql);
if ($busca !== '') {
    mysqli_stmt_bind_param($stmt, $tipos . 'ii', ...array_merge($params, [$porPagina, $offset]));
} else {
    mysqli_stmt_bind_param($stmt, 'ii', $porPagina, $offset);
}
mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);

$componentes = [];
while ($row = mysqli_fetch_assoc($result)) {
    $componentes[$row['codigo_componente']] = $row;
}

// Busca o detalhamento por planta só dos componentes desta página
$porPlanta = [];
// Demanda = EDIs ainda NÃO atendidos × consumo da BOM (ver
// demandaPendentePorComponente) — só INFORMATIVA. O Total continua sendo o
// estoque físico (plantas + sem planta): a demanda só é baixada do estoque
// quando o EDI é confirmado (Atendido), nunca antes.
$demandaPorComponente = [];
if (!empty($componentes)) {
    $codigos = array_keys($componentes);
    $placeholders = implode(',', array_fill(0, count($codigos), '?'));
    $tiposCodigos = str_repeat('s', count($codigos));
    $stmtPlanta = mysqli_prepare($conn, "
        SELECT codigo_componente, CASE WHEN COALESCE(origem, '') IN ('demanda_edi', 'reversao_edi') THEN '__ATENDIDOS__' ELSE COALESCE(NULLIF(TRIM(planta), ''), '') END AS planta,
               SUM(COALESCE(CAST(estoque AS DECIMAL(18,4)), 0)) AS valor
        FROM estoque
        WHERE codigo_componente IN ($placeholders)
        GROUP BY codigo_componente, CASE WHEN COALESCE(origem, '') IN ('demanda_edi', 'reversao_edi') THEN '__ATENDIDOS__' ELSE COALESCE(NULLIF(TRIM(planta), ''), '') END
    ");
    mysqli_stmt_bind_param($stmtPlanta, $tiposCodigos, ...$codigos);
    mysqli_stmt_execute($stmtPlanta);
    $resPlantaPagina = mysqli_stmt_get_result($stmtPlanta);
    while ($linha = mysqli_fetch_assoc($resPlantaPagina)) {
        $porPlanta[$linha['codigo_componente']][$linha['planta']] = (float) $linha['valor'];
    }

    $demandaPendente = demandaPendentePorComponente($conn, $codigos);
    foreach ($codigos as $cod) {
        $demandaPorComponente[$cod] = $demandaPendente[trim((string) $cod)] ?? 0.0;
    }
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <title>🏷️ Estoque</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        body { background: #f4f6f9; padding: 20px; }
        .card { border-radius: 15px; box-shadow: 0 2px 20px rgba(0,0,0,0.08); }
        .bg-primary { background: linear-gradient(135deg, #667eea 0%, #764ba2 100%) !important; }
        .table th { background: #f8f9fa; white-space: nowrap; }
        .table td { white-space: nowrap; }
        .badge-mrp-s { background: #eaf8f0; color: #247a4d; }
        .badge-mrp-n { background: #fff0f0; color: #c53535; }
        .badge-mrp-none { background: #eef2f5; color: #637485; }
        .col-total { font-weight: 750; background: #f8f9fa; }

        /* Espaçamento da tabela: larguras fixas (table-layout: fixed). Todas as
           colunas de números têm a MESMA largura; a Descrição fica com o espaço
           que sobra (texto longo vira "..." e aparece inteiro ao passar o mouse). */
        .tabela-estoque { table-layout: fixed; width: 100%; min-width: 1550px; }
        .tabela-estoque th, .tabela-estoque td { padding: 8px 12px; vertical-align: middle; overflow: hidden; text-overflow: ellipsis; }
        .tabela-estoque .col-componente { width: 140px; }
        .tabela-estoque .col-descricao { width: 320px; }
        .tabela-estoque .col-fornecedor { width: 150px; }
        .tabela-estoque th.text-end { width: 110px; }
        .tabela-estoque .col-mrp { width: 110px; text-align: center; }
        .tabela-estoque .col-excluir { width: 80px; text-align: center; }
        .tabela-estoque tbody tr:nth-child(even) { background: #fbfcfd; }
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
                <h1 class="h4 m-0">🏷️ Estoque</h1>
                <span><?php echo number_format($total, 0, ',', '.'); ?> componente(s) na base • soma geral do estoque (todas as plantas): <?php echo number_format($somaEstoque, 2, ',', '.'); ?></span>
            </div>
        </div>

        <?php if (!empty($descricoesAtualizadas)): ?>
            <div class="alert alert-info py-2">🔄 Descrição atualizada pela BOM em <?php echo number_format($descricoesAtualizadas, 0, ',', '.'); ?> linha(s) do estoque.</div>
        <?php endif; ?>
        <?php if (isset($_GET['ajustado'])): ?>
            <div class="alert alert-success">✅ Estoque ajustado com sucesso.</div>
        <?php elseif (isset($_GET['sem_mudanca'])): ?>
            <div class="alert alert-secondary">Nada foi alterado (os valores digitados já eram os mesmos).</div>
        <?php elseif (isset($_GET['excluido'])): ?>
            <div class="alert alert-success">✅ Componente excluído do estoque.</div>
        <?php elseif (isset($_GET['inserido'])): ?>
            <div class="alert alert-success">✅ Entrada manual gravada no estoque.</div>
        <?php elseif (isset($_GET['erro_manual'])): ?>
            <div class="alert alert-danger">❌ Informe o componente e uma quantidade válida.</div>
        <?php endif; ?>

        <!-- Barra de ações compacta: um botão abre cada painel logo abaixo (um de cada vez) -->
        <div class="card p-2 mb-3 barra-acoes-estoque" data-aberto="<?php echo !empty($mensagens) ? 'importar' : (isset($_GET['erro_manual']) ? 'manual' : ''); ?>">
            <div class="d-flex flex-wrap align-items-center gap-2">
                <button type="button" class="btn btn-sm btn-outline-primary btn-painel" data-painel="importar">📥 Importar CSV</button>
                <button type="button" class="btn btn-sm btn-outline-secondary btn-painel" data-painel="manual">➕ Entrada manual</button>
                <a class="btn btn-sm btn-outline-success" href="conferencia_sap.php" title="Confere o estoque do MRP com o export do SAP (Utilização livre + Em ctrl. qualidade)">📋 Conferência</a>
            </div>
            <div class="painel-estoque px-2 pb-2" data-painel="importar" hidden>

                <div class="mt-3">
                    <?php if (!empty($mensagens)): ?>
                        <div class="mb-3">
                            <?php foreach ($mensagens as $msg): ?>
                                <div><?php echo h($msg); ?></div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>

                    <form method="POST" enctype="multipart/form-data" class="row g-2 align-items-end">
                        <div class="col-12 col-md-6">
                            <label class="form-label">Arquivo CSV</label>
                            <input type="file" name="arquivo_csv" accept=".csv" class="form-control" required>
                        </div>
                        <div class="col-12 col-md-4">
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" name="limpar_tabela" id="limpar_tabela">
                                <label class="form-check-label" for="limpar_tabela">
                                    Limpar tabela antes de importar <small class="text-muted">(mantém a coluna Atendidos)</small>
                                </label>
                            </div>
                        </div>
                        <div class="col-12 col-md-2">
                            <button type="submit" class="btn btn-primary w-100">Importar</button>
                        </div>
                    </form>

                    <hr>
                    <small class="text-muted">
                        <strong>Formato simples</strong> (uma linha por componente):<br>
                        <code>codigo_componente, estoque</code><br><br>
                        <strong>Formato por planta</strong> (uma coluna de estoque por planta, como no Excel):<br>
                        <code>codigo_componente, 2401, 2402, 2403, ...</code><br>
                        A <strong>descrição vem da BOM</strong> — não precisa (nem adianta) mandar no CSV; se vier uma coluna <code>descricao</code>, ela é ignorada.<br>
                        Qualquer coluna que não seja <code>codigo_componente</code>, <code>descricao</code> ou <code>estoque</code> é tratada como uma planta — exceto <code>Fornecedor</code>, <code>Total</code>, <code>Atendidos</code>, <code>Demanda</code> e <code>MRP</code> (ignoradas) e <code>Ajustes</code>/<code>Sem planta</code> (estoque sem planta). Assim o próprio CSV exportado por esta tela pode ser reimportado. A coluna <code>estoque</code> (total) não é gravada nesse formato — o sistema soma sozinho o valor de todas as plantas.<br><br>
                        Números aceitam formato "1234.56" ou "1.234,56". Separador: vírgula ou ponto e vírgula (detectado automaticamente).
                    </small>
                </div>
            </div>
            <div class="painel-estoque px-2 pb-2" data-painel="manual" hidden>
                <div class="small fw-bold mt-2 mb-2">➕ Entrada manual (novo componente)</div>

            <form method="POST" class="row g-2 align-items-end">
                <input type="hidden" name="acao" value="inserir_manual_estoque">
                <div class="col-12 col-md-2">
                    <label class="form-label small mb-1">Componente</label>
                    <input type="text" name="codigo_componente" id="manual_componente" class="form-control form-control-sm" list="lista-componentes-bom" autocomplete="off" placeholder="Ex.: 12000586" required>
                    <datalist id="lista-componentes-bom">
                        <?php foreach ($componentesBom as $codBom => $descBom): ?>
                            <option value="<?php echo h($codBom); ?>"><?php echo h($descBom); ?></option>
                        <?php endforeach; ?>
                    </datalist>
                </div>
                <div class="col-12 col-md-4">
                    <label class="form-label small mb-1">Descrição</label>
                    <input type="text" name="descricao" id="manual_descricao" class="form-control form-control-sm" placeholder="Em branco = puxa da BOM">
                </div>
                <div class="col-6 col-md-2">
                    <label class="form-label small mb-1">Planta</label>
                    <select name="planta" class="form-select form-select-sm">
                        <?php foreach ($plantas as $p): ?>
                            <option value="<?php echo h($p); ?>"><?php echo h($p); ?></option>
                        <?php endforeach; ?>
                        <option value="SEM_PLANTA" <?php echo empty($plantas) ? 'selected' : ''; ?>>Sem planta (Ajustes)</option>
                    </select>
                </div>
                <div class="col-6 col-md-2">
                    <label class="form-label small mb-1">Quantidade</label>
                    <input type="text" name="quantidade" class="form-control form-control-sm text-end" placeholder="Ex.: 1.500" required>
                </div>
                <div class="col-12 col-md-2">
                    <button type="submit" class="btn btn-primary btn-sm w-100">Adicionar</button>
                </div>
            </form>
            <small class="text-muted mt-2">Se o componente já estiver no estoque, a quantidade é <strong>somada</strong> ao que já existe naquela planta.</small>
            </div>
        </div>
        <script>
            (function () {
                const barra = document.querySelector('.barra-acoes-estoque');
                const abrir = (nome) => {
                    barra.querySelectorAll('.painel-estoque').forEach((p) => { p.hidden = p.dataset.painel !== nome; });
                    barra.querySelectorAll('.btn-painel').forEach((b) => b.classList.toggle('active', b.dataset.painel === nome));
                };
                barra.querySelectorAll('.btn-painel').forEach((b) => b.addEventListener('click', () => {
                    abrir(b.classList.contains('active') ? '' : b.dataset.painel);
                }));
                if (barra.dataset.aberto) abrir(barra.dataset.aberto);
            })();
        </script>
        <div class="card p-2 mb-3">
            <form method="GET" class="row g-2">
                <div class="col-auto flex-grow-1">
                    <input type="text" name="busca" class="form-control" placeholder="Buscar por componente ou descrição — vários: 12058499; 12058500" value="<?php echo h($busca); ?>">
                </div>
                <div class="col-auto">
                    <button type="submit" class="btn btn-primary">Buscar</button>
                    <a href="estoque.php" class="btn btn-outline-secondary">Limpar</a>
                    <a href="?busca=<?php echo urlencode($busca); ?>&exportar=csv" class="btn btn-outline-primary">Exportar CSV</a>
                </div>
            </form>
        </div>

        <div class="card">
            <div class="card-body table-responsive">
                <table class="table table-hover table-sm tabela-estoque">
                    <thead>
                        <tr>
                            <th class="col-componente">Componente</th>
                            <th class="col-descricao">Descrição</th>
                            <th class="col-fornecedor" title="Da BOM">Fornecedor</th>
                            <?php foreach ($plantas as $p): ?>
                                <th class="text-end" title="Estoque da planta <?php echo h($p); ?> — duplo clique na célula para editar"><?php echo h($p); ?></th>
                            <?php endforeach; ?>
                            <?php if ($temSemPlanta): ?>
                                <th class="text-end" title="Ajustes manuais e estoque importado sem planta (não inclui EDIs).">Ajustes</th>
                            <?php endif; ?>
                            <th class="text-end" title="Consumo dos EDIs CONFIRMADOS (Atendido): quantidade do EDI × consumo da BOM. Reabrir um EDI tira o valor dele daqui. É subtraído do Total.">Atendidos</th>
                            <th class="text-end col-total" title="Estoque das plantas + Ajustes − Atendidos">Total</th>
                            <th class="text-end" title="Previsão: EDIs ainda NÃO confirmados × consumo da BOM. Só pra visualizar — NÃO é descontada do Total.">Demanda</th>
                            <th class="col-mrp">MRP</th>
                            <th class="col-excluir" title="Excluir">Excluir</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($componentes)): ?>
                            <tr><td colspan="<?php echo 8 + count($plantas) + ($temSemPlanta ? 1 : 0); ?>" class="text-center text-muted">Nenhum registro encontrado.</td></tr>
                        <?php else: ?>
                            <?php foreach ($componentes as $codigo => $linha): ?>
                                <?php
                                    [$badgeClasse, $badgeTexto] = statusMrp(
                                        $linha['total_linhas'] !== null ? (int) $linha['total_linhas'] : null,
                                        $linha['tem_ativo'] !== null ? (int) $linha['tem_ativo'] : null
                                    );
                                    $emEdicao = $editandoCodigo !== '' && $editandoCodigo === (string) $codigo;
                                    $linkVoltar = 'estoque.php?pagina=' . $pagina . '&busca=' . urlencode($busca);
                                    // Componente e Descrição ficam FORA do formulário (não editáveis) —
                                    // o colspan cobre só as colunas de planta + Total + MRP.
                                    $colspanEdicao = 2 + count($plantas) + ($temSemPlanta ? 1 : 0);
                                    $demandaLinha = $demandaPorComponente[$codigo] ?? 0.0;
                                ?>
                                <tr id="linha-<?php echo h($codigo); ?>">
                                    <td><strong><?php echo h($codigo); ?></strong></td>
                                    <td class="col-descricao" title="<?php echo h($linha['descricao'] ?? ''); ?>"><?php echo h($linha['descricao'] ?? ''); ?></td>
                                    <td class="col-fornecedor" title="<?php echo h($linha['fornecedores'] ?? ''); ?>"><?php echo h(($linha['fornecedores'] ?? '') !== '' ? $linha['fornecedores'] : '—'); ?></td>

                                    <?php foreach ($plantas as $p): ?>
                                        <?php $valorPlanta = $porPlanta[$codigo][$p] ?? 0.0; ?>
                                        <td class="text-end celula-editavel js-parcela" data-id="<?php echo h($codigo); ?>" data-campo="<?php echo h($p); ?>" data-valor-bruto="<?php echo number_format($valorPlanta, 2, ',', ''); ?>" title="Duplo clique para editar"><?php echo isset($porPlanta[$codigo][$p]) ? number_format($valorPlanta, 2, ',', '.') : '—'; ?></td>
                                    <?php endforeach; ?>
                                    <?php if ($temSemPlanta): ?>
                                        <?php $valorSemPlanta = $porPlanta[$codigo][''] ?? 0.0; ?>
                                        <td class="text-end celula-editavel js-parcela" data-id="<?php echo h($codigo); ?>" data-campo="SEM_PLANTA" data-valor-bruto="<?php echo number_format($valorSemPlanta, 2, ',', ''); ?>" title="Duplo clique para editar"><?php echo isset($porPlanta[$codigo]['']) ? number_format($valorSemPlanta, 2, ',', '.') : '—'; ?></td>
                                    <?php endif; ?>
                                    <?php $atendidosLinha = -($porPlanta[$codigo]['__ATENDIDOS__'] ?? 0.0); ?>
                                    <td class="text-end js-atendidos" data-atendidos="<?php echo h((string) $atendidosLinha); ?>" title="Consumo dos EDIs confirmados (Atendido)"><?php echo abs($atendidosLinha) > 0.0001 ? number_format($atendidosLinha, 2, ',', '.') : '—'; ?></td>
                                    <td class="text-end col-total"><?php echo number_format((float) $linha['total'], 2, ',', '.'); ?></td>
                                    <td class="text-end text-muted js-demanda" title="Previsão — não é descontada do Total"><?php echo $demandaLinha > 0 ? number_format($demandaLinha, 2, ',', '.') : '—'; ?></td>
                                    <td class="col-mrp"><span class="badge <?php echo $badgeClasse; ?>"><?php echo h($badgeTexto); ?></span></td>
                                    <td class="col-excluir">
                                        <form method="POST" class="m-0" onsubmit="return confirm('Excluir este componente do estoque? Remove TODAS as linhas dele (todas as plantas). Essa ação não pode ser desfeita.');">
                                            <input type="hidden" name="acao" value="excluir_componente_estoque">
                                            <input type="hidden" name="codigo" value="<?php echo h($codigo); ?>">
                                            <input type="hidden" name="pagina_atual" value="<?php echo $pagina; ?>">
                                            <input type="hidden" name="busca_atual" value="<?php echo h($busca); ?>">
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
                    <a href="?pagina=<?php echo $pagina - 1; ?>&busca=<?php echo urlencode($busca); ?>" class="btn btn-outline-primary btn-sm">← Anterior</a>
                <?php endif; ?>
            </div>
            <div class="text-muted">Página <?php echo $pagina; ?> de <?php echo $totalPaginas; ?></div>
            <div>
                <?php if ($pagina < $totalPaginas): ?>
                    <a href="?pagina=<?php echo $pagina + 1; ?>&busca=<?php echo urlencode($busca); ?>" class="btn btn-outline-primary btn-sm">Próxima →</a>
                <?php endif; ?>
            </div>
        </div>

        <div class="text-center mt-4">
            <a href="index.php" class="btn btn-outline-secondary">Voltar ao Dashboard</a>
        </div>
    </div>
    <script>
        // Entrada manual: ao escolher um componente da BOM, já preenche a
        // descrição (se o campo estiver vazio) pra conferir antes de salvar.
        (function () {
            const descricoesBom = <?php echo json_encode($componentesBom, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;
            const campoComp = document.getElementById('manual_componente');
            const campoDesc = document.getElementById('manual_descricao');
            if (!campoComp || !campoDesc) return;
            campoComp.addEventListener('change', function () {
                const desc = descricoesBom[campoComp.value.trim()];
                if (desc && campoDesc.value.trim() === '') campoDesc.value = desc;
            });
        })();
    </script>
    <script>
        window.INLINE_EDIT_ENDPOINT = 'estoque.php';
        window.INLINE_EDIT_ACAO = 'ajax_editar_campo';
    </script>
    <script src="assets/inline-edit.js"></script>
    <script>
        // O Total nunca é editado manualmente — ele é sempre a soma das colunas
        // de estoque da própria linha menos Atendidos (a Demanda pendente não entra). Como a edição por duplo
        // clique só atualiza a célula editada (sem recarregar a página), esse
        // listener recalcula o Total daquela linha na hora, assim que qualquer
        // planta é salva com sucesso.
        document.addEventListener('inline-edit:salvo', (evento) => {
            const linha = evento.target.closest('tr');
            if (!linha) return;

            const totalCel = linha.querySelector('.col-total');
            if (!totalCel) return;

            // Aceita "1234,56", "1.234,56" e "1234.56" (valor como foi digitado)
            // Mesma regra do parseNumeroBr() do servidor: com vírgula, ponto é
            // milhar ("1.234,56"); sem vírgula, "4.259" (grupos de 3 dígitos após
            // o ponto) também é milhar = 4259; senão o ponto é decimal ("2.5").
            function paraNumero(texto) {
                texto = String(texto || '0').trim();
                if (texto.includes(',')) {
                    texto = texto.replace(/\./g, '').replace(',', '.');
                } else if (texto.includes('.')) {
                    const partes = texto.split('.');
                    const pareceMilhar = partes.slice(1).every((p) => /^\d{3}$/.test(p));
                    if (pareceMilhar) {
                        texto = partes.join('');
                    }
                }
                const n = parseFloat(texto);
                return isNaN(n) ? 0 : n;
            }

            let soma = 0;
            linha.querySelectorAll('td.js-parcela').forEach((celula) => {
                soma += paraNumero(celula.dataset.valorBruto);
            });
            const celAtendidos = linha.querySelector('td.js-atendidos');
            if (celAtendidos) {
                soma -= parseFloat(celAtendidos.dataset.atendidos || '0') || 0;
            }

            totalCel.textContent = soma.toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        });
    </script>
    <script>
        // Exclusão recarrega a página (o componente some da tabela, então não
        // há linha pra manter na tela), mas guarda a posição do scroll antes
        // de enviar e restaura depois do reload, pra não voltar pro topo.
        document.addEventListener('submit', function (evento) {
            const form = evento.target;
            const acaoInput = form.querySelector('input[name="acao"]');
            if (acaoInput && acaoInput.value === 'excluir_componente_estoque') {
                sessionStorage.setItem('estoque_scroll', String(window.scrollY));
            }
        });
        window.addEventListener('DOMContentLoaded', function () {
            const scrollSalvo = sessionStorage.getItem('estoque_scroll');
            if (scrollSalvo !== null) {
                window.scrollTo(0, parseInt(scrollSalvo, 10) || 0);
                sessionStorage.removeItem('estoque_scroll');
            }
        });
    </script>
    <script>
        // Fallback pra garantir o scroll até a linha certa — a âncora (#linha-x)
        // já deveria fazer isso sozinha, mas algumas combinações de navegador/
        // cabeçalho fixo não respeitam isso direito. Isso força o scroll de
        // verdade, centralizando a linha na tela em vez de jogar ela pro topo.
        if (window.location.hash) {
            const alvo = document.querySelector(window.location.hash);
            if (alvo) {
                alvo.scrollIntoView({ block: 'center' });
            }
        }
    </script>
</body>
</html>
