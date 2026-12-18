<?php
require_once 'conexao.php';
require_once 'mrp_calculo.php';

require_once 'auth.php';
exigirLogin();
set_time_limit(300);

$mensagens = [];
$importados = 0;
$atualizados = 0;
$ignorados = 0;
$erros = 0;

// Origem / sincronização de cada linha (colunas origem, sync_em, sync_acao).
// Se o SQL ainda não foi rodado, tudo isso é simplesmente ignorado.
function programacaoTemColunasSync(mysqli $conn): bool
{
    static $tem = null;
    if ($tem === null) {
        $res = @mysqli_query($conn, "SHOW COLUMNS FROM programacao LIKE 'sync_em'");
        $tem = $res && mysqli_num_rows($res) > 0;
    }
    return $tem;
}

function marcarOrigemProgramacao(mysqli $conn, int $id, string $origem): void
{
    if ($id <= 0 || !programacaoTemColunasSync($conn)) {
        return;
    }
    $stmt = mysqli_prepare($conn, "UPDATE programacao SET origem = ? WHERE id = ?");
    mysqli_stmt_bind_param($stmt, 'si', $origem, $id);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
}

// ---------- Comprador = login de quem incluiu a linha (coluna criado_por) ----------
// Mesmas chaves de sessão usadas no histórico do EDI (usuarioAtualEdi).
if (!function_exists('loginUsuarioLogado')) {
    function loginUsuarioLogado(): ?string
    {
        // Só LÊ a sessão (o auth.php já fechou a gravação com session_write_close;
        // $_SESSION continua legível). Usa o mesmo helper do auth.php: usuario_nome.
        if (function_exists('nomeUsuarioLogado') && trim(nomeUsuarioLogado()) !== '') {
            return mb_substr(trim(nomeUsuarioLogado()), 0, 100);
        }
        foreach (['usuario_nome', 'nome', 'usuario', 'login', 'email'] as $chave) {
            if (!empty($_SESSION[$chave]) && is_string($_SESSION[$chave])) {
                return mb_substr(trim($_SESSION[$chave]), 0, 100);
            }
        }
        return null;
    }
}

// true se a tabela programacao já tem a coluna criado_por (rode o ALTER TABLE uma vez)
function programacaoTemCriadoPor(mysqli $conn): bool
{
    static $tem = null;
    if ($tem === null) {
        try {
            $res = @mysqli_query($conn, "SHOW COLUMNS FROM programacao LIKE 'criado_por'");
            $tem = $res && mysqli_num_rows($res) > 0;
        } catch (Throwable $e) {
            $tem = false;
        }
    }
    return $tem;
}

// Grava quem incluiu a linha (só se ainda estiver vazio — nunca sobrescreve).
function marcarCriadoPorProgramacao(mysqli $conn, int $id, ?string $login = null): void
{
    $login = $login ?? loginUsuarioLogado();
    if ($id <= 0 || $login === null || $login === '' || !programacaoTemCriadoPor($conn)) {
        return;
    }
    $stmt = mysqli_prepare($conn, "UPDATE programacao SET criado_por = ? WHERE id = ? AND (criado_por IS NULL OR TRIM(criado_por) = '')");
    mysqli_stmt_bind_param($stmt, 'si', $login, $id);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
}

function parseDataProgramacao(string $valor): ?string
{
    $valor = trim($valor);
    if ($valor === '') {
        return null;
    }

    $formatos = ['d/m/Y', 'Y-m-d', 'd-m-Y'];
    foreach ($formatos as $formato) {
        $data = DateTimeImmutable::createFromFormat('!' . $formato, $valor);
        if ($data instanceof DateTimeImmutable) {
            // Ano com 2 dígitos (ex.: 13/11/26 vinha como 13/11/0026) → 2026
            $ano = (int) $data->format('Y');
            if ($ano < 100) {
                $data = $data->setDate($ano + 2000, (int) $data->format('m'), (int) $data->format('d'));
            }
            return $data->format('Y-m-d');
        }
    }
    return null;
}

// Formata sempre como dd/mm/aaaa — usada pra pré-preencher o campo de edição
// (que agora é texto simples, não mais <input type="date">, justamente pra
// não depender do formato que o navegador escolhe mostrar).
function formatarDataBrProgramacao(?string $data): string
{
    if ($data === null || $data === '') {
        return '';
    }
    $obj = DateTimeImmutable::createFromFormat('!Y-m-d', $data);
    return $obj ? $obj->format('d/m/Y') : $data;
}

function normalizarTexto(string $texto): string
{
    // Limpa o que costuma vir "escondido" no cabeçalho do Excel: marcador BOM,
    // espaço não-quebrável, espaços duplos e ":" no final.
    $texto = str_replace(["\xEF\xBB\xBF", "\xC2\xA0"], ['', ' '], $texto);
    $texto = preg_replace('/\s+/u', ' ', $texto) ?? $texto;
    $texto = rtrim(trim($texto), ':');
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

function parseQuantidade(string $valor): ?float
{
    $valor = trim($valor);
    if ($valor === '') {
        return null;
    }
    if (str_contains($valor, ',')) {
        $valor = str_replace('.', '', $valor);
        $valor = str_replace(',', '.', $valor);
    } elseif (substr_count($valor, '.') >= 1) {
        // Só ponto, sem vírgula: só remove como milhar se todos os grupos após
        // o primeiro ponto tiverem exatamente 3 dígitos (ex.: "1.400", "45.000").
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

// Localiza a coluna do código do componente (aceita "componente" ou "codigo_componente")
function localizarColunaComponente(array $cabecalhoNormalizado): ?int
{
    $candidatos = [
    'codigo_componente',
    'componente',
    'sap',
    'codigo sap',
    'codigo do componente',
    'codigo componente',
    'cod componente',
    'codigo_do_componente'
];
    foreach ($candidatos as $candidato) {
        $indice = array_search($candidato, $cabecalhoNormalizado, true);
        if ($indice !== false) {
            return $indice;
        }
    }
    return null;
}

// Detecta pares [indice_data, indice_quantidade]: qualquer coluna cujo cabeçalho contenha
// "quantidade" é pareada com a coluna imediatamente anterior (a data daquela programação).
// Isso cobre tanto o formato simples (codigo_componente, data, quantidade) quanto o formato
// largo da planilha (Programação 1, Quantidade, Programação 2, Quantidade 2, ...).
// Coluna de quantidade PEDIDA (ignora "quantidade recebida" e "importado", que
// vêm na exportação da própria Programação).
function ehColunaQuantidade(string $nome): bool
{
    if (str_contains($nome, 'recebid') || str_contains($nome, 'importad')) {
        return false;
    }
    return str_contains($nome, 'quantidade')
        || in_array($nome, ['qtd', 'qtde', 'qty', 'quant', 'quantity', 'quantidade pedida'], true);
}

function detectarParesDataQuantidade(array $cabecalhoNormalizado): array
{
    // Formato simples (uma única coluna de quantidade): procura a coluna de data
    // PELO NOME, em qualquer posição — antes exigia que a data viesse logo antes
    // da quantidade, e um arquivo "componente, quantidade, preco, processo, data"
    // tentava ler o código do componente como data.
    $colunasQtd = array_keys(array_filter($cabecalhoNormalizado, fn($n) => ehColunaQuantidade($n)));
    if (count($colunasQtd) === 1) {
        foreach (['data', 'data programacao', 'data_programacao', 'programacao', 'data entrega', 'data_entrega', 'entrega', 'date', 'eta', 'data prevista', 'previsao'] as $nomeData) {
            $indiceData = array_search($nomeData, $cabecalhoNormalizado, true);
            if ($indiceData !== false) {
                return [[$indiceData, $colunasQtd[0]]];
            }
        }
        // Qualquer outra coluna com "data"/"date" no nome (menos data recebida / original)
        foreach ($cabecalhoNormalizado as $indice => $nome) {
            if ((str_contains($nome, 'data') || str_contains($nome, 'date'))
                && !str_contains($nome, 'recebid') && !str_contains($nome, 'original')) {
                return [[$indice, $colunasQtd[0]]];
            }
        }
    }

    $pares = [];
    foreach ($cabecalhoNormalizado as $indice => $nome) {
        if ($indice > 0 && ehColunaQuantidade($nome)) {
            $pares[] = [$indice - 1, $indice];
        }
    }
    return $pares;
}

// Coluna de Preço associada a um par [data, quantidade]: opcional — se a
// coluna logo depois da Quantidade tiver "preco" no nome (ex.: "Preço",
// "Preço 2"...), ela é pareada com aquele lançamento. Cobre tanto o formato
// simples (codigo_componente, processo, data, quantidade, preco) quanto o
// largo (Programação 1, Quantidade, Preço, Programação 2, Quantidade 2,
// Preço 2...). Sem essa coluna, o Preço fica em branco — dá pra editar
// depois direto na tela (duplo clique) ou puxar no Pedido de Compra.
function detectarColunaPreco(array $cabecalhoNormalizado, int $indiceQtd): ?int
{
    // Formato simples (só uma coluna "preco"): aceita em qualquer posição.
    $colunasPreco = array_keys(array_filter($cabecalhoNormalizado, fn($n) => str_contains($n, 'preco')));
    $colunasQtd = array_keys(array_filter($cabecalhoNormalizado, fn($n) => str_contains($n, 'quantidade')));
    if (count($colunasPreco) === 1 && count($colunasQtd) === 1) {
        return $colunasPreco[0];
    }
    $proximo = $indiceQtd + 1;
    if (isset($cabecalhoNormalizado[$proximo]) && str_contains($cabecalhoNormalizado[$proximo], 'preco')) {
        return $proximo;
    }
    return null;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['arquivo_csv'])) {
    exigirComprador();
    $arquivo = $_FILES['arquivo_csv']['tmp_name'];
    // Única opção de importação: adicionar sem duplicar. Chave = Componente + Processo
    // e/ou PO + DATA: se já existe linha nessa mesma data, a QUANTIDADE dela é
    // atualizada com a da planilha; data diferente = outra entrega do mesmo pedido,
    // entra como linha nova.
    $modo = 'sem_duplicar';

    if ($_FILES['arquivo_csv']['error'] !== UPLOAD_ERR_OK) {
        $mensagens[] = "❌ Erro no upload do arquivo.";
    } else {
        // Normaliza a quebra de linha: CSV salvo no Excel do Mac ("CSV Macintosh")
        // usa só \r, e o PHP lia o arquivo inteiro como uma linha só (0 importadas).
        $conteudoCsv = @file_get_contents($arquivo);
        $handle = false;
        if ($conteudoCsv !== false) {
            $conteudoCsv = preg_replace("/\r\n?/", "\n", $conteudoCsv);
            $handle = fopen('php://temp', 'r+');
            fwrite($handle, $conteudoCsv);
            rewind($handle);
        }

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

                $cabecalho = array_map('normalizarTexto', $cabecalhoOriginal);

                $indiceComponente = localizarColunaComponente($cabecalho);
                $paresDataQuantidade = detectarParesDataQuantidade($cabecalho);
                $indiceProcesso = array_search('processo', $cabecalho, true);
                if ($indiceProcesso === false) {
                    $indiceProcesso = null;
                }
                // Coluna "po" opcional (PO do pedido — casa com o PO de Processos
                // do site de Importação na hora de confirmar entrega)
                $indicePo = array_search('po', $cabecalho, true);
                if ($indicePo === false) {
                    $indicePo = null;
                }
                // Coluna "moeda" opcional (ex.: USD, BRL, EUR) — vale pra todos os
                // lançamentos daquela linha da planilha
                $indiceMoeda = array_search('moeda', $cabecalho, true);
                if ($indiceMoeda === false) {
                    $indiceMoeda = null;
                }
                // Coluna "planta" OBRIGATÓRIA — onde o material vai ser recebido (sem planta
                // a linha não pode virar estoque e entra na planta errada no cálculo)
                $indicePlanta = null;
                foreach (['planta', 'plant', 'plan'] as $nomePlanta) {
                    $achouPlanta = array_search($nomePlanta, $cabecalho, true);
                    if ($achouPlanta !== false) {
                        $indicePlanta = $achouPlanta;
                        break;
                    }
                }

                // Mostra quais colunas foram reconhecidas (a ordem no arquivo não importa)
                $letraColImp = fn($i) => $i === null ? '—' : chr(65 + (int) $i);
                $mensagens[] = 'ℹ️ Colunas reconhecidas — Componente: ' . $letraColImp($indiceComponente)
                    . ' · Data: ' . (isset($paresDataQuantidade[0]) ? $letraColImp($paresDataQuantidade[0][0]) : '—')
                    . ' · Quantidade: ' . (isset($paresDataQuantidade[0]) ? $letraColImp($paresDataQuantidade[0][1]) : '—')
                    . ' · PO: ' . $letraColImp($indicePo) . ' · Processo: ' . $letraColImp($indiceProcesso)
                    . ' · Planta: ' . $letraColImp($indicePlanta) . ' · Moeda: ' . $letraColImp($indiceMoeda);

                if ($indiceComponente === null) {
                    $mensagens[] = "❌ Não encontrei a coluna do componente. Use 'componente' ou 'codigo_componente' no cabeçalho.";
                } elseif (empty($paresDataQuantidade)) {
                    $mensagens[] = "❌ Não encontrei nenhuma coluna de quantidade (ex.: 'quantidade', 'quantidade 2'...).";
                } elseif ($indicePlanta === null) {
                    $mensagens[] = "❌ Não encontrei a coluna Planta (obrigatória). Inclua uma coluna 'planta' (ex.: 2401, 2402) e importe de novo — nada foi importado.";
                } else {
                // "Substituir tudo" (apagava a programação inteira) foi removido de propósito
                // — mesmo que alguém force modo=substituir, nada é apagado aqui.

                $stmtInsert = mysqli_prepare($conn, "INSERT INTO programacao (codigo_componente, po, processo, data, quantidade, preco, moeda, planta) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
                // Planta só é atualizada quando o CSV traz o valor (vazio não apaga a gravada)
                $stmtUpdatePlanta = mysqli_prepare($conn, "UPDATE programacao SET planta = ? WHERE id = ?");
                // Chave de "já existe": Componente + Data + PO + Processo (vazio = vazio).
                // Mesmo componente e data, mas com outro PO ou processo, é outro pedido → entra.
                $idsInseridosNestaImportacao = [];
                // Chave: Componente + Processo e/ou PO + DATA (só junta com linha da mesma
                // data — filtro logo abaixo, no laço das candidatas; data diferente = nova entrega).
                //  - com Processo na planilha: linha do mesmo processo (qualquer PO), ou sem
                //    processo e com a mesma PO;
                //  - só com PO: linha com a mesma PO (sem processo, ou qualquer processo);
                //  - sem Processo e sem PO: vale a regra antiga (Componente + Data).
                // Várias candidatas (entrega dividida): primeiro a de mesma data, depois a de
                // mesma PO, depois a mais antiga — e cada linha do banco só é usada uma vez
                // por importação (Programação 1, 2, 3... casam com linhas diferentes).
                $stmtVerifica = mysqli_prepare($conn, "
                    SELECT id, data, quantidade, COALESCE(atendido, 0) AS atendido FROM programacao
                    WHERE TRIM(codigo_componente) = ?
                      AND (
                            (? <> '' AND UPPER(TRIM(COALESCE(processo, ''))) = UPPER(?))
                         OR (? <> '' AND TRIM(COALESCE(po, '')) = ? AND (? = '' OR TRIM(COALESCE(processo, '')) = ''))
                         OR (? = '' AND ? = '' AND TRIM(COALESCE(processo, '')) = '' AND TRIM(COALESCE(po, '')) = '' AND data = ?)
                      )
                    ORDER BY (data = ?) DESC, (TRIM(COALESCE(po, '')) = ?) DESC, id
                ");
                $stmtAtualizaData = mysqli_prepare($conn, "UPDATE programacao SET data = ?, quantidade = ? WHERE id = ? AND COALESCE(atendido, 0) = 0");
                $stmtSomaQtd = mysqli_prepare($conn, "UPDATE programacao SET quantidade = COALESCE(quantidade, 0) + ? WHERE id = ? AND COALESCE(atendido, 0) = 0");
                $somaNoArquivo = []; // chave componente|data|processo|po|planta => id gravado (null = não mexe)
                $somadas = 0;
                $idsUsadosNestaImportacao = [];
                $datasAtualizadas = 0;
                $stmtUpdate = mysqli_prepare($conn, "UPDATE programacao SET quantidade = ? WHERE id = ?");
                // Só usada quando o CSV traz uma coluna de Preço pareada com aquele
                // lançamento — atualiza a quantidade e o preço juntos, sem apagar o
                // preço já gravado quando o CSV não traz essa coluna pra aquele par.
                $stmtUpdateComPreco = mysqli_prepare($conn, "UPDATE programacao SET quantidade = ?, preco = ? WHERE id = ?");

                mysqli_autocommit($conn, false);

                $linhaNum = 1;
                while (($linha = fgetcsv($handle, 0, $separador, '"', '\\')) !== false) {
                    $linhaNum++;

                    if (count(array_filter($linha, fn($v) => trim((string) $v) !== '')) === 0) {
                        continue;
                    }

                    // Linha com menos colunas que o cabeçalho (células vazias no fim) é
                    // completada; com mais, as sobras são ignoradas — não descarta mais a linha.
                    $linha = array_slice(array_pad($linha, count($cabecalho), ''), 0, count($cabecalho));

                    $codigoComponente = trim($linha[$indiceComponente] ?? '');
                    if ($codigoComponente === '') {
                        $erros++;
                        $mensagens[] = "⚠️ Linha $linhaNum ignorada: componente vazio.";
                        continue;
                    }
                    // Produção: só importa componentes em que é a compradora na BOM
                    if (!componenteLiberadoCompradorBom($codigoComponente)) {
                        $foraCompradorCsv[$codigoComponente] = true;
                        continue;
                    }
                    $processoLinha = $indiceProcesso !== null ? trim($linha[$indiceProcesso] ?? '') : '';
                    $processoLinha = $processoLinha !== '' ? $processoLinha : null;
                    $poLinha = $indicePo !== null ? trim($linha[$indicePo] ?? '') : '';
                    $poLinha = $poLinha !== '' ? $poLinha : null;
                    $moedaLinha = $indiceMoeda !== null ? strtoupper(trim($linha[$indiceMoeda] ?? '')) : '';
                    // Sem moeda na planilha -> BRL (padrão). A confirmação de entrega no
                    // site de Importação substitui depois pela moeda do processo.
                    $moedaLinha = $moedaLinha !== '' ? $moedaLinha : 'BRL';
                    $plantaLinha = $indicePlanta !== null ? trim($linha[$indicePlanta] ?? '') : '';
                    $plantaLinha = $plantaLinha !== '' ? $plantaLinha : null;
                    // Planta obrigatória: linha sem planta é recusada (não entra na Programação)
                    if ($plantaLinha === null) {
                        $erros++;
                        $mensagens[] = "⚠️ Linha $linhaNum recusada ($codigoComponente): Planta em branco — preencha a planta e importe de novo.";
                        continue;
                    }

                    // Uma linha da planilha pode gerar várias entradas de programação
                    // (Programação 1, Programação 2, Programação 3...).
                    foreach ($paresDataQuantidade as [$indiceData, $indiceQtd]) {
                        $dataBruta = trim($linha[$indiceData] ?? '');
                        $quantidadeBruta = trim($linha[$indiceQtd] ?? '');

                        // Par vazio (ex.: componente não tem "Programação 3") — pula sem contar erro.
                        if ($dataBruta === '' && $quantidadeBruta === '') {
                            continue;
                        }

                        $data = parseDataProgramacao($dataBruta);
                        if ($data === null) {
                            $erros++;
                            $mensagens[] = "⚠️ Linha $linhaNum, coluna " . ($indiceData + 1) . ": data '$dataBruta' inválida (use DD/MM/AAAA ou AAAA-MM-DD).";
                            continue;
                        }
                        // Data retroativa (antes de hoje) não entra — nem como linha nova,
                        // nem atualizando a data de uma linha que já existe.
                        $hojeImportacao = (new DateTimeImmutable('today', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d');
                        if ($data < $hojeImportacao && !ehAdministrador()) { // Administrador importa retroativo
                            $erros++;
                            $retroativas = ($retroativas ?? 0) + 1;
                            $mensagens[] = "⚠️ Linha $linhaNum ($codigoComponente): data " . (new DateTimeImmutable($data))->format('d/m/Y') . " é retroativa (antes de hoje) — não foi importada.";
                            continue;
                        }

                        $quantidade = parseQuantidade($quantidadeBruta);
                        if ($quantidade === null) {
                            $erros++;
                            $mensagens[] = "⚠️ Linha $linhaNum, coluna " . ($indiceQtd + 1) . ": quantidade '$quantidadeBruta' inválida.";
                            continue;
                        }

                        // Preço é opcional — se a coluna não existir pra esse par, ou vier
                        // vazia, fica NULL (editável depois direto na tela). Se vier
                        // preenchida mas inválida, avisa e segue sem travar a linha.
                        $indicePreco = detectarColunaPreco($cabecalho, $indiceQtd);
                        $preco = null;
                        if ($indicePreco !== null) {
                            $precoBruto = trim($linha[$indicePreco] ?? '');
                            if ($precoBruto !== '') {
                                $preco = parseQuantidade($precoBruto);
                                if ($preco === null) {
                                    $erros++;
                                    $mensagens[] = "⚠️ Linha $linhaNum, coluna " . ($indicePreco + 1) . ": preço '$precoBruto' inválido — lançamento seguiu sem preço.";
                                }
                            }
                        }

                        // Mesmo componente + mesma data (+ mesmo Processo/PO e planta) repetido NO
                        // PRÓPRIO ARQUIVO: a quantidade é SOMADA na linha que já foi gravada nesta
                        // importação, em vez de virar outra linha.
                        $chaveSomaArquivo = mb_strtoupper(trim($codigoComponente) . '|' . $data . '|' . trim((string) ($processoLinha ?? '')) . '|' . trim((string) ($poLinha ?? '')) . '|' . trim((string) ($plantaLinha ?? '')), 'UTF-8');
                        if (array_key_exists($chaveSomaArquivo, $somaNoArquivo)) {
                            $idSoma = $somaNoArquivo[$chaveSomaArquivo];
                            if ($idSoma !== null) {
                                mysqli_stmt_bind_param($stmtSomaQtd, 'di', $quantidade, $idSoma);
                                mysqli_stmt_execute($stmtSomaQtd);
                                if (mysqli_stmt_affected_rows($stmtSomaQtd) > 0) { $somadas++; }
                            } else {
                                $ignorados++;
                            }
                            continue;
                        }

                        $idExistente = null;
                        $linhaExistente = null;
                        if ($modo === 'sem_duplicar' || $modo === 'atualizar') {
                            $poChave = (string) ($poLinha ?? '');
                            $processoChave = (string) ($processoLinha ?? '');
                            mysqli_stmt_bind_param($stmtVerifica, "sssssssssss",
                                $codigoComponente,
                                $processoChave, $processoChave,
                                $poChave, $poChave, $processoChave,
                                $processoChave, $poChave, $data,
                                $data, $poChave);
                            mysqli_stmt_execute($stmtVerifica);
                            // Primeira candidata ainda não usada nesta importação (linhas
                            // inseridas agora também não contam: repetida no próprio arquivo entra)
                            foreach (mysqli_fetch_all(mysqli_stmt_get_result($stmtVerifica), MYSQLI_ASSOC) as $cand) {
                                $idCand = (int) $cand['id'];
                                if (isset($idsUsadosNestaImportacao[$idCand]) || isset($idsInseridosNestaImportacao[$idCand])) {
                                    continue;
                                }
                                // Só junta com linha da MESMA data; data diferente = outra entrega
                                if (substr((string) $cand['data'], 0, 10) !== $data) {
                                    continue;
                                }
                                $linhaExistente = $cand;
                                $idExistente = $idCand;
                                break;
                            }
                        }

                        if ($modo === 'sem_duplicar' && $idExistente !== null) {
                            $idsUsadosNestaImportacao[$idExistente] = true;
                            // Já existe: atualiza a DATA e a QUANTIDADE (se mudaram). Atendida não
                            // muda; Produção não mexe em linha de outro usuário.
                            $mesmaData = substr((string) $linhaExistente['data'], 0, 10) === $data;
                            $mesmaQtd = abs((float) $linhaExistente['quantidade'] - (float) $quantidade) < 0.0001;
                            $podeMexer = (int) $linhaExistente['atendido'] !== 1 && bloqueioProducaoLinha($conn, $idExistente) === null;
                            // Próximas linhas iguais do arquivo somam nesta (se puder mexer nela)
                            $somaNoArquivo[$chaveSomaArquivo] = $podeMexer ? $idExistente : null;
                            if (($mesmaData && $mesmaQtd) || (int) $linhaExistente['atendido'] === 1) {
                                $ignorados++;
                                continue;
                            }
                            if (bloqueioProducaoLinha($conn, $idExistente) !== null) {
                                $ignorados++;
                                $ignoradosProducao = ($ignoradosProducao ?? 0) + 1;
                                continue;
                            }
                            mysqli_stmt_bind_param($stmtAtualizaData, 'sdi', $data, $quantidade, $idExistente);
                            mysqli_stmt_execute($stmtAtualizaData);
                            if (mysqli_stmt_affected_rows($stmtAtualizaData) > 0) {
                                $datasAtualizadas++;
                            } else {
                                $ignorados++;
                            }
                            continue;
                        }

                        if ($modo === 'atualizar' && $idExistente !== null) {
                            // Produção não atualiza linha de outro usuário pela planilha
                            if (bloqueioProducaoLinha($conn, (int) $idExistente) !== null) {
                                $ignorados++;
                                $ignoradosProducao = ($ignoradosProducao ?? 0) + 1;
                                continue;
                            }
                            if ($preco !== null) {
                                mysqli_stmt_bind_param($stmtUpdateComPreco, "ddi", $quantidade, $preco, $idExistente);
                                $sucessoUpdate = mysqli_stmt_execute($stmtUpdateComPreco);
                                $erroUpdate = mysqli_stmt_error($stmtUpdateComPreco);
                            } else {
                                mysqli_stmt_bind_param($stmtUpdate, "di", $quantidade, $idExistente);
                                $sucessoUpdate = mysqli_stmt_execute($stmtUpdate);
                                $erroUpdate = mysqli_stmt_error($stmtUpdate);
                            }
                            if ($sucessoUpdate && $plantaLinha !== null) {
                                mysqli_stmt_bind_param($stmtUpdatePlanta, "si", $plantaLinha, $idExistente);
                                mysqli_stmt_execute($stmtUpdatePlanta);
                            }
                            if ($sucessoUpdate) {
                                $atualizados++;
                            } else {
                                $erros++;
                                $mensagens[] = "⚠️ Erro ao atualizar linha $linhaNum: " . $erroUpdate;
                            }
                            continue;
                        }

                        mysqli_stmt_bind_param($stmtInsert, "ssssddss", $codigoComponente, $poLinha, $processoLinha, $data, $quantidade, $preco, $moedaLinha, $plantaLinha);
                        if (mysqli_stmt_execute($stmtInsert)) {
                            $importados++;
                            $idNovoImportado = (int) mysqli_stmt_insert_id($stmtInsert);
                            $idsInseridosNestaImportacao[$idNovoImportado] = true;
                            $somaNoArquivo[$chaveSomaArquivo] = $idNovoImportado;
                            marcarOrigemProgramacao($conn, $idNovoImportado, 'csv');
                            marcarCriadoPorProgramacao($conn, $idNovoImportado);
                        } else {
                            $erros++;
                            $mensagens[] = "⚠️ Erro na linha $linhaNum: " . mysqli_stmt_error($stmtInsert);
                        }
                    }
                }

                mysqli_commit($conn);
                mysqli_autocommit($conn, true);

                mysqli_stmt_close($stmtInsert);
                mysqli_stmt_close($stmtVerifica);
                mysqli_stmt_close($stmtAtualizaData);
                mysqli_stmt_close($stmtSomaQtd);
                mysqli_stmt_close($stmtUpdate);
                mysqli_stmt_close($stmtUpdateComPreco);

                if (!empty($foraCompradorCsv)) {
                    $mensagens[] = '🔒 ' . count($foraCompradorCsv) . ' componente(s) de outro comprador na BOM não importado(s) (acesso Produção): ' . implode(', ', array_slice(array_keys($foraCompradorCsv), 0, 20)) . (count($foraCompradorCsv) > 20 ? '…' : '') . '.';
                }
                $resumo = "✅ Importação concluída: $importados inserida(s)";
                if ($atualizados > 0) $resumo .= ", $atualizados atualizada(s)";
                if ($somadas > 0) $resumo .= ", $somadas linha(s) repetida(s) no arquivo (mesmo componente e data) somada(s) na quantidade";
                if ($datasAtualizadas > 0) $resumo .= ", $datasAtualizadas atualizada(s) com a data/quantidade da planilha (já existiam)";
                if ($ignorados > 0) $resumo .= ", $ignorados ignorada(s) (já existiam com a mesma data e quantidade, ou Atendidas" . (!empty($ignoradosProducao) ? "; $ignoradosProducao delas de outro usuário — Produção só atualiza as próprias linhas" : '') . ")";
                $resumo .= ", $erros erro(s).";
                $mensagens[] = $resumo;
                }
            }
            fclose($handle);
        }
    }
}

// Alternar o status "atendido" de uma programação. Ao marcar como atendido, a
// quantidade é somada automaticamente ao estoque físico (nova linha em "estoque",
// vinculada via origem_programacao_id). Ao reabrir, a mesma linha de estoque é
// removida — desfaz a entrada sem deixar resíduo, mesmo que o estoque tenha
// mudado depois por outros motivos.
//
// Versão AJAX: mesma lógica de negócio acima, mas responde em JSON pra
// atualizar o botão e as células editáveis (data/quantidade) sem recarregar
// a página.
// ---------- Status Liberado / Bloqueado (AJAX) ----------
// Bloqueado = a linha some da Evolução geral e do Detalhe do componente (pra ver
// o estoque "sem esse pedido", ex.: fornecedor atrasando). NÃO muda nada no
// Planejamento de Compras / MRP, que continua considerando a chegada.
// ---------- Produção só mexe no que ELA importou ou incluiu ----------
// Dono da linha = coluna criado_por (gravada na inclusão manual e na importação CSV).
// Comprador e Administrador mexem em tudo. Linha de outro usuário, ou sem autor
// (importação antiga, sincronização com Processos), a Produção só consulta.
function autorLinhaProgramacao(mysqli $conn, int $id): string
{
    if ($id <= 0 || !programacaoTemCriadoPor($conn)) {
        return '';
    }
    $stmt = mysqli_prepare($conn, "SELECT COALESCE(TRIM(criado_por), '') AS autor FROM programacao WHERE id = ?");
    mysqli_stmt_bind_param($stmt, 'i', $id);
    mysqli_stmt_execute($stmt);
    $autor = (string) (mysqli_fetch_assoc(mysqli_stmt_get_result($stmt))['autor'] ?? '');
    mysqli_stmt_close($stmt);
    return $autor;
}
function ehMinhaLinhaProgramacao(string $autor): bool
{
    $eu = (string) (loginUsuarioLogado() ?? '');
    return $autor !== '' && $eu !== '' && mb_strtolower($autor, 'UTF-8') === mb_strtolower($eu, 'UTF-8');
}
// null = pode mexer; texto = motivo do bloqueio (só pra Produção)
function bloqueioProducaoLinha(mysqli $conn, int $id): ?string
{
    if (!function_exists('ehProducao') || !ehProducao()) {
        return null;
    }
    $autor = autorLinhaProgramacao($conn, $id);
    if (ehMinhaLinhaProgramacao($autor)) {
        return null;
    }
    return '🔒 Seu acesso é Produção: só pode alterar linhas que você importou ou incluiu'
        . ($autor !== '' ? ' (esta foi incluída por ' . $autor . ')' : ' (esta não tem autor — veio de importação antiga ou da sincronização)')
        . '. Peça a um Comprador ou Administrador.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'ajax_alternar_bloqueio') {
    header('Content-Type: application/json; charset=UTF-8');
    if (!ehComprador()) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'erro' => 'Você está como Visualizador e não pode editar.']);
        exit;
    }
    $idBloq = (int) ($_POST['id'] ?? 0);
    if (($motivoProd = bloqueioProducaoLinha($conn, $idBloq)) !== null) {
        echo json_encode(['ok' => false, 'erro' => $motivoProd]);
        exit;
    }
    try {
        $stmtBloq = mysqli_prepare($conn, "UPDATE programacao SET bloqueado = 1 - COALESCE(bloqueado, 0) WHERE id = ?");
        mysqli_stmt_bind_param($stmtBloq, 'i', $idBloq);
        mysqli_stmt_execute($stmtBloq);
        mysqli_stmt_close($stmtBloq);
        $stmtBloqLe = mysqli_prepare($conn, "SELECT COALESCE(bloqueado, 0) AS bloqueado FROM programacao WHERE id = ?");
        mysqli_stmt_bind_param($stmtBloqLe, 'i', $idBloq);
        mysqli_stmt_execute($stmtBloqLe);
        $linhaBloq = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtBloqLe));
        mysqli_stmt_close($stmtBloqLe);
        if (!$linhaBloq) {
            echo json_encode(['ok' => false, 'erro' => 'Registro não encontrado.']);
            exit;
        }
        echo json_encode(['ok' => true, 'bloqueado' => (int) $linhaBloq['bloqueado'] === 1]);
    } catch (Throwable $erroBloq) {
        echo json_encode(['ok' => false, 'erro' => 'Erro ao alterar o status (a coluna "bloqueado" já foi criada no banco?): ' . $erroBloq->getMessage()]);
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'ajax_alternar_atendido') {
    header('Content-Type: application/json; charset=UTF-8');
    if (!ehComprador()) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'erro' => 'Você está como Visualizador e não pode editar.']);
        exit;
    }

    $idAlternar = (int) ($_POST['id'] ?? 0);
    if ($idAlternar <= 0) {
        echo json_encode(['ok' => false, 'erro' => 'Requisição inválida.']);
        exit;
    }

    $stmtBuscaItem = mysqli_prepare($conn, "SELECT codigo_componente, quantidade, quantidade_recebida, atendido, data, planta FROM programacao WHERE id = ?");
    mysqli_stmt_bind_param($stmtBuscaItem, 'i', $idAlternar);
    mysqli_stmt_execute($stmtBuscaItem);
    $itemProg = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtBuscaItem));
    mysqli_stmt_close($stmtBuscaItem);

    if (!$itemProg) {
        echo json_encode(['ok' => false, 'erro' => 'Registro não encontrado.']);
        exit;
    }

    $jaAtendido = (int) $itemProg['atendido'] === 1;

    // Pedido finalizado (Atendido) não reabre — só o Administrador pode voltar para Pendente.
    if ($jaAtendido && !ehAdministrador()) {
        echo json_encode(['ok' => false, 'erro' => '🔒 Esta linha já está Atendida (finalizada) e não pode ser reaberta (só Administrador).']);
        exit;
    }
    if (($motivoProd = bloqueioProducaoLinha($conn, $idAlternar)) !== null) {
        echo json_encode(['ok' => false, 'erro' => $motivoProd]);
        exit;
    }

    // Sem planta preenchida não marca Atendido (a quantidade não vai para o estoque).
    if (!$jaAtendido && trim((string) ($itemProg['planta'] ?? '')) === '') {
        echo json_encode(['ok' => false, 'erro' => '⚠️ Preencha a Planta desta linha antes de marcar como Atendido — sem planta a quantidade não vai para o estoque.']);
        exit;
    }
    // Sem Quantidade Recebida preenchida não dá baixa (não sabe quanto entrou no estoque).
    if (!$jaAtendido && $itemProg['quantidade_recebida'] === null) {
        echo json_encode(['ok' => false, 'erro' => '⚠️ Preencha a Quantidade Recebida desta linha (duplo clique na coluna) antes de marcar como Atendido.']);
        exit;
    }

    mysqli_begin_transaction($conn);
    try {
        if ($jaAtendido) {
            // Reabrir: remove a linha de estoque que essa programação gerou
            $stmtDelEstoque = mysqli_prepare($conn, "DELETE FROM estoque WHERE origem_programacao_id = ?");
            mysqli_stmt_bind_param($stmtDelEstoque, 'i', $idAlternar);
            mysqli_stmt_execute($stmtDelEstoque);
            mysqli_stmt_close($stmtDelEstoque);

            $stmtProgOff = mysqli_prepare($conn, "UPDATE programacao SET atendido = 0 WHERE id = ?");
            mysqli_stmt_bind_param($stmtProgOff, 'i', $idAlternar);
            mysqli_stmt_execute($stmtProgOff);
            mysqli_stmt_close($stmtProgOff);
        } else {
            // Marcar atendido: soma no estoque físico o valor de Quantidade Recebida
            // (não a Quantidade pedida/programada) — se ainda não foi preenchida,
            // entra com 0 (nada físico ainda confirmado).
            $codigoComponente = trim((string) $itemProg['codigo_componente']);
            $quantidadeRecebida = $itemProg['quantidade_recebida'] !== null ? (float) $itemProg['quantidade_recebida'] : 0.0;

            $stmtDesc = mysqli_prepare($conn, "
                SELECT COALESCE(MAX(CASE WHEN mrp IS NULL OR UPPER(TRIM(mrp)) <> 'N' THEN NULLIF(TRIM(descricao), '') END), MAX(NULLIF(TRIM(descricao), '')), '') AS descricao
                FROM bomnova
                WHERE TRIM(codigo_componente) = ?
            ");
            mysqli_stmt_bind_param($stmtDesc, 's', $codigoComponente);
            mysqli_stmt_execute($stmtDesc);
            $descricaoComponente = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtDesc))['descricao'] ?? '';
            mysqli_stmt_close($stmtDesc);

            $plantaRecebimento = trim((string) ($itemProg['planta'] ?? '')) !== '' ? trim((string) $itemProg['planta']) : null; // planta da programação (obrigatória)
            $stmtInsEstoque = mysqli_prepare($conn, "INSERT INTO estoque (codigo_componente, descricao, estoque, planta, origem_programacao_id) VALUES (?, ?, ?, ?, ?)");
            mysqli_stmt_bind_param($stmtInsEstoque, 'ssdsi', $codigoComponente, $descricaoComponente, $quantidadeRecebida, $plantaRecebimento, $idAlternar);
            mysqli_stmt_execute($stmtInsEstoque);
            mysqli_stmt_close($stmtInsEstoque);

            $stmtProgOn = mysqli_prepare($conn, "UPDATE programacao SET atendido = 1 WHERE id = ?");
            mysqli_stmt_bind_param($stmtProgOn, 'i', $idAlternar);
            mysqli_stmt_execute($stmtProgOn);
            mysqli_stmt_close($stmtProgOn);
        }
        mysqli_commit($conn);
    } catch (Throwable $erroToggle) {
        mysqli_rollback($conn);
        error_log('Erro ao alternar atendido na programação (ajax): ' . $erroToggle->getMessage());
        echo json_encode(['ok' => false, 'erro' => 'Erro ao atualizar. Tente novamente.']);
        exit;
    }

    $novoAtendido = !$jaAtendido;
    echo json_encode([
        'ok' => true,
        'atendido' => $novoAtendido,
        'texto' => $novoAtendido ? 'Atendido' : 'Pendente',
        'classe' => $novoAtendido ? 'is-atendido' : 'is-pendente',
        'title' => $novoAtendido
            ? (ehAdministrador() ? 'Atendido — clique para voltar para Pendente (Administrador: tira a entrada do estoque)' : 'Atendido — finalizado, não pode ser reaberto')
            : 'Pendente — clique para marcar como atendido (soma no estoque da planta)',
        'dataFormatada' => $itemProg['data'] ? (new DateTimeImmutable($itemProg['data']))->format('d/m/Y') : '',
        'quantidadeFormatada' => number_format((float) $itemProg['quantidade'], 2, ',', ''),
    ]);
    exit;
}

// Exclui uma entrada de programação específica. Se ela já estava "Atendido"
// (já tinha gerado uma linha em estoque), remove primeiro essa linha de
// estoque vinculada — mesma limpeza que "reabrir" já faz — pra não sobrar
// estoque órfão sem origem depois que a programação some.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'excluir_programacao') {
    exigirComprador();
    $idExcluir = (int) ($_POST['id'] ?? 0);
    if ($idExcluir > 0 && ($motivoProd = bloqueioProducaoLinha($conn, $idExcluir)) !== null) {
        if (($_POST['ajax'] ?? '') === '1') {
            header('Content-Type: application/json; charset=UTF-8');
            echo json_encode(['ok' => false, 'erro' => $motivoProd]);
            exit;
        }
        header('Location: programacao.php?flash=erro_producao#linha-' . $idExcluir);
        exit;
    }
    if ($idExcluir > 0) {
        $stmtDelEstoqueExcluir = mysqli_prepare($conn, "DELETE FROM estoque WHERE origem_programacao_id = ?");
        mysqli_stmt_bind_param($stmtDelEstoqueExcluir, 'i', $idExcluir);
        mysqli_stmt_execute($stmtDelEstoqueExcluir);
        mysqli_stmt_close($stmtDelEstoqueExcluir);

        $stmtExcluirProg = mysqli_prepare($conn, "DELETE FROM programacao WHERE id = ?");
        mysqli_stmt_bind_param($stmtExcluirProg, 'i', $idExcluir);
        mysqli_stmt_execute($stmtExcluirProg);
        mysqli_stmt_close($stmtExcluirProg);
    }

    // Exclusão via AJAX (clique no ✕): responde JSON e a linha some da tela sem recarregar.
    if (($_POST['ajax'] ?? '') === '1') {
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['ok' => $idExcluir > 0]);
        exit;
    }

    header('Location: programacao.php?' . http_build_query([
        'pagina'     => $_POST['pagina_atual'] ?? 1,
        'busca'      => $_POST['busca_atual'] ?? '',
        'filtro'     => $_POST['filtro_atual'] ?? '',
        'processo'   => $_POST['processo_atual'] ?? '',
        'fornecedor' => $_POST['fornecedor_atual'] ?? '',
        'mes'        => $_POST['mes_atual'] ?? '',
        'sync'       => $_POST['sync_atual'] ?? '',
        'excluido'   => 1,
    ]));
    exit;
}

// Mantido como fallback caso o JS não carregue (reload completo da página).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'alternar_atendido') {
    exigirComprador();
    $idAlternar = (int) ($_POST['id'] ?? 0);

    if ($idAlternar > 0) {
        $stmtBuscaItem = mysqli_prepare($conn, "SELECT codigo_componente, quantidade, quantidade_recebida, atendido, planta FROM programacao WHERE id = ?");
        mysqli_stmt_bind_param($stmtBuscaItem, 'i', $idAlternar);
        mysqli_stmt_execute($stmtBuscaItem);
        $itemProg = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtBuscaItem));
        mysqli_stmt_close($stmtBuscaItem);

        // Pedido finalizado (Atendido) não reabre: fica como está.
        if ($itemProg && (int) $itemProg['atendido'] === 1 && !ehAdministrador()) {
            header('Location: programacao.php?flash=erro_reabrir#linha-' . $idAlternar);
            exit;
        }
        if ($itemProg && bloqueioProducaoLinha($conn, $idAlternar) !== null) {
            header('Location: programacao.php?flash=erro_producao#linha-' . $idAlternar);
            exit;
        }
        if ($itemProg && (int) $itemProg['atendido'] !== 1 && trim((string) ($itemProg['planta'] ?? '')) === '') {
            header('Location: programacao.php?flash=erro_sem_planta#linha-' . $idAlternar);
            exit;
        }
        if ($itemProg && (int) $itemProg['atendido'] !== 1 && $itemProg['quantidade_recebida'] === null) {
            header('Location: programacao.php?flash=erro_sem_qtd_recebida#linha-' . $idAlternar);
            exit;
        }

        if ($itemProg) {
            $jaAtendido = (int) $itemProg['atendido'] === 1;

            mysqli_begin_transaction($conn);
            try {
                if ($jaAtendido) {
                    // Reabrir: remove a linha de estoque que essa programação gerou
                    $stmtDelEstoque = mysqli_prepare($conn, "DELETE FROM estoque WHERE origem_programacao_id = ?");
                    mysqli_stmt_bind_param($stmtDelEstoque, 'i', $idAlternar);
                    mysqli_stmt_execute($stmtDelEstoque);
                    mysqli_stmt_close($stmtDelEstoque);

                    $stmtProgOff = mysqli_prepare($conn, "UPDATE programacao SET atendido = 0 WHERE id = ?");
                    mysqli_stmt_bind_param($stmtProgOff, 'i', $idAlternar);
                    mysqli_stmt_execute($stmtProgOff);
                    mysqli_stmt_close($stmtProgOff);
                } else {
                    // Marcar atendido: soma no estoque físico o valor de Quantidade Recebida
                    // (não a Quantidade pedida/programada) — se ainda não foi preenchida,
                    // entra com 0 (nada físico ainda confirmado).
                    $codigoComponente = trim((string) $itemProg['codigo_componente']);
                    $quantidadeRecebida = $itemProg['quantidade_recebida'] !== null ? (float) $itemProg['quantidade_recebida'] : 0.0;

                    $stmtDesc = mysqli_prepare($conn, "
                        SELECT COALESCE(MAX(CASE WHEN mrp IS NULL OR UPPER(TRIM(mrp)) <> 'N' THEN NULLIF(TRIM(descricao), '') END), MAX(NULLIF(TRIM(descricao), '')), '') AS descricao
                        FROM bomnova
                        WHERE TRIM(codigo_componente) = ?
                    ");
                    mysqli_stmt_bind_param($stmtDesc, 's', $codigoComponente);
                    mysqli_stmt_execute($stmtDesc);
                    $descricaoComponente = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtDesc))['descricao'] ?? '';
                    mysqli_stmt_close($stmtDesc);

                    $plantaRecebimento = trim((string) ($itemProg['planta'] ?? '')) !== '' ? trim((string) $itemProg['planta']) : null; // planta da programação (obrigatória)
                    $stmtInsEstoque = mysqli_prepare($conn, "INSERT INTO estoque (codigo_componente, descricao, estoque, planta, origem_programacao_id) VALUES (?, ?, ?, ?, ?)");
                    mysqli_stmt_bind_param($stmtInsEstoque, 'ssdsi', $codigoComponente, $descricaoComponente, $quantidadeRecebida, $plantaRecebimento, $idAlternar);
                    mysqli_stmt_execute($stmtInsEstoque);
                    mysqli_stmt_close($stmtInsEstoque);

                    $stmtProgOn = mysqli_prepare($conn, "UPDATE programacao SET atendido = 1 WHERE id = ?");
                    mysqli_stmt_bind_param($stmtProgOn, 'i', $idAlternar);
                    mysqli_stmt_execute($stmtProgOn);
                    mysqli_stmt_close($stmtProgOn);
                }
                mysqli_commit($conn);
            } catch (Throwable $erroToggle) {
                mysqli_rollback($conn);
                error_log('Erro ao alternar atendido na programação: ' . $erroToggle->getMessage());
            }
        }
    }

    header('Location: programacao.php?' . http_build_query([
        'pagina'     => $_POST['pagina_atual'] ?? 1,
        'busca'      => $_POST['busca_atual'] ?? '',
        'filtro'     => $_POST['filtro_atual'] ?? '',
        'processo'   => $_POST['processo_atual'] ?? '',
        'fornecedor' => $_POST['fornecedor_atual'] ?? '',
        'mes'        => $_POST['mes_atual'] ?? '',
        'sync'       => $_POST['sync_atual'] ?? '',
    ]) . '#linha-' . $idAlternar);
    exit;
}

// ---------- Situação em lote (por Processo ou PO) ----------
// Digita um Processo (ex.: Y26A3P0011) ou um PO (ex.: 5500157663) e muda a
// Situação de TODAS as linhas dele de uma vez. A busca é EXATA (não "contém")
// pra não pegar pedidos parecidos sem querer. Cada linha passa pela mesma
// regra do clique individual:
// - Atendido: soma no estoque físico a Quantidade Recebida (vazia = 0) e grava
//   origem_programacao_id; linhas que já estavam atendidas ficam como estão;
// - Pendente (reabrir): remove a linha de estoque que aquela programação gerou;
//   linhas que já estavam pendentes ficam como estão.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'situacao_em_lote') {
    exigirComprador();
    $chaveLote = trim($_POST['chave_lote'] ?? '');
    $situacaoLote = trim($_POST['situacao_lote'] ?? '');
    $flashLote = 'lote_erro';
    $qtdLote = 0;

    // Produção: o lote só roda se TODAS as linhas desse Processo/PO forem dela
    if ($chaveLote !== '' && function_exists('ehProducao') && ehProducao()) {
        $stmtDonosLote = mysqli_prepare($conn, "SELECT id FROM programacao WHERE TRIM(COALESCE(processo, '')) = ? OR TRIM(COALESCE(po, '')) = ?");
        mysqli_stmt_bind_param($stmtDonosLote, 'ss', $chaveLote, $chaveLote);
        mysqli_stmt_execute($stmtDonosLote);
        $idsDonosLote = array_map(fn($r) => (int) $r['id'], mysqli_fetch_all(mysqli_stmt_get_result($stmtDonosLote), MYSQLI_ASSOC));
        mysqli_stmt_close($stmtDonosLote);
        $deOutrosLote = 0;
        foreach ($idsDonosLote as $idDonoLote) {
            if (!ehMinhaLinhaProgramacao(autorLinhaProgramacao($conn, $idDonoLote))) { $deOutrosLote++; }
        }
        if ($deOutrosLote > 0) {
            header('Location: programacao.php?' . http_build_query(['processo' => $chaveLote, 'filtro' => '', 'flash' => 'erro_producao_lote', 'lote_qtd' => $deOutrosLote]));
            exit;
        }
    }

    // Alterar a DATA de todas as linhas PENDENTES do Processo/PO de uma vez.
    // Linhas já atendidas não mudam (a data delas fica travada, igual na edição
    // individual) — reabra antes se precisar.
    if ($chaveLote !== '' && $situacaoLote === 'data') {
        $novaDataLote = parseDataProgramacao(trim((string) ($_POST['data_lote'] ?? '')));
        if ($novaDataLote === null) {
            $flashLote = 'lote_data_invalida';
        } else {
            $stmtDataLote = mysqli_prepare($conn, "
                UPDATE programacao SET data = ?
                WHERE (TRIM(COALESCE(processo, '')) = ? OR TRIM(COALESCE(po, '')) = ?)
                  AND COALESCE(atendido, 0) = 0
            ");
            mysqli_stmt_bind_param($stmtDataLote, 'sss', $novaDataLote, $chaveLote, $chaveLote);
            mysqli_stmt_execute($stmtDataLote);
            $qtdLote = max(0, mysqli_stmt_affected_rows($stmtDataLote));
            mysqli_stmt_close($stmtDataLote);
            $flashLote = $qtdLote > 0 ? 'lote_data' : 'lote_nada';
        }
    }

    // Status Liberado / Bloqueado de TODAS as linhas do Processo/PO (pendentes e
    // atendidas). Bloqueado só some da Evolução geral e do Detalhe do componente —
    // não mexe no estoque nem no Planejamento de Compras.
    if ($chaveLote !== '' && in_array($situacaoLote, ['liberado', 'bloqueado'], true)) {
        $valorBloqLote = $situacaoLote === 'bloqueado' ? 1 : 0;
        try {
            $stmtBloqLote = mysqli_prepare($conn, "
                UPDATE programacao SET bloqueado = ?
                WHERE (TRIM(COALESCE(processo, '')) = ? OR TRIM(COALESCE(po, '')) = ?)
                  AND COALESCE(bloqueado, 0) <> ?
            ");
            mysqli_stmt_bind_param($stmtBloqLote, 'issi', $valorBloqLote, $chaveLote, $chaveLote, $valorBloqLote);
            mysqli_stmt_execute($stmtBloqLote);
            $qtdLote = max(0, mysqli_stmt_affected_rows($stmtBloqLote));
            mysqli_stmt_close($stmtBloqLote);
            $flashLote = $qtdLote > 0 ? ($valorBloqLote ? 'lote_bloqueado' : 'lote_liberado') : 'lote_nada';
        } catch (Throwable $erroBloqLote) {
            error_log('Erro ao bloquear/liberar em lote na programação: ' . $erroBloqLote->getMessage());
            $flashLote = 'lote_erro';
        }
    }

    // Excluir TODAS as linhas do Processo/PO (pendentes e atendidas). Para as
    // atendidas, apaga antes a entrada de estoque que elas geraram — mesma
    // limpeza da exclusão individual, pra não sobrar estoque órfão.
    if ($chaveLote !== '' && $situacaoLote === 'excluir') {
        $stmtIdsExcluir = mysqli_prepare($conn, "
            SELECT id FROM programacao
            WHERE (TRIM(COALESCE(processo, '')) = ? OR TRIM(COALESCE(po, '')) = ?)
        ");
        mysqli_stmt_bind_param($stmtIdsExcluir, 'ss', $chaveLote, $chaveLote);
        mysqli_stmt_execute($stmtIdsExcluir);
        $idsExcluir = array_map(fn($l) => (int) $l['id'], mysqli_fetch_all(mysqli_stmt_get_result($stmtIdsExcluir), MYSQLI_ASSOC));
        mysqli_stmt_close($stmtIdsExcluir);

        if (empty($idsExcluir)) {
            $flashLote = 'lote_nada';
        } else {
            mysqli_begin_transaction($conn);
            try {
                foreach (array_chunk($idsExcluir, 500) as $blocoExcluir) {
                    $phExcluir = implode(',', array_fill(0, count($blocoExcluir), '?'));
                    $tiposExcluir = str_repeat('i', count($blocoExcluir));

                    $stmtDelEstLote = mysqli_prepare($conn, "DELETE FROM estoque WHERE origem_programacao_id IN ($phExcluir)");
                    mysqli_stmt_bind_param($stmtDelEstLote, $tiposExcluir, ...$blocoExcluir);
                    mysqli_stmt_execute($stmtDelEstLote);
                    mysqli_stmt_close($stmtDelEstLote);

                    $stmtDelProgLote = mysqli_prepare($conn, "DELETE FROM programacao WHERE id IN ($phExcluir)");
                    mysqli_stmt_bind_param($stmtDelProgLote, $tiposExcluir, ...$blocoExcluir);
                    mysqli_stmt_execute($stmtDelProgLote);
                    mysqli_stmt_close($stmtDelProgLote);
                }
                mysqli_commit($conn);
                $flashLote = 'lote_excluido';
                $qtdLote = count($idsExcluir);
            } catch (Throwable $erroExcluirLote) {
                mysqli_rollback($conn);
                error_log('Erro ao excluir em lote na programação: ' . $erroExcluirLote->getMessage());
                $flashLote = 'lote_erro';
            }
        }
    }

    // "Assumir quantidade → Atendido": copia Quantidade → Quantidade Recebida e Data →
    // Data Recebida das linhas PENDENTES e marca Atendido (entra no estoque com essa quantidade).
    // Reabrir em lote foi desligado: linha Atendida (finalizada) fica como está.
    // Administrador pode reabrir em lote (tira as entradas de estoque geradas).
    if ($situacaoLote === 'pendente' && !ehAdministrador()) {
        $flashLote = 'erro_reabrir_lote';
    }
    if ($chaveLote !== '' && (in_array($situacaoLote, ['atendido', 'assumir_atendido'], true) || ($situacaoLote === 'pendente' && ehAdministrador()))) {
        $assumirQuantidade = $situacaoLote === 'assumir_atendido';
        $marcarAtendido = $situacaoLote === 'atendido' || $assumirQuantidade;
        // Assumir: só as linhas da DATA informada (o mesmo pedido tem várias datas — as futuras não podem ser baixadas)
        $dataAssumir = $assumirQuantidade ? parseDataProgramacao(trim((string) ($_POST['data_lote'] ?? ''))) : null;
        $atendidoAtual = $marcarAtendido ? 0 : 1; // só mexe em quem está na situação oposta

        $stmtLinhasLote = mysqli_prepare($conn, "
            SELECT id, codigo_componente, quantidade, data, quantidade_recebida, planta
            FROM programacao
            WHERE (TRIM(COALESCE(processo, '')) = ? OR TRIM(COALESCE(po, '')) = ?)
              AND COALESCE(atendido, 0) = ?
        ");
        mysqli_stmt_bind_param($stmtLinhasLote, 'ssi', $chaveLote, $chaveLote, $atendidoAtual);
        mysqli_stmt_execute($stmtLinhasLote);
        $resLinhasLote = mysqli_stmt_get_result($stmtLinhasLote);
        $linhasLote = [];
        while ($l = mysqli_fetch_assoc($resLinhasLote)) {
            if ($assumirQuantidade && (string) $l['data'] !== (string) $dataAssumir) { continue; }
            $linhasLote[] = $l;
        }
        mysqli_stmt_close($stmtLinhasLote);

        $semPlantaLote = $marcarAtendido
            ? count(array_filter($linhasLote, fn($l) => trim((string) ($l['planta'] ?? '')) === ''))
            : 0;
        // "Situação → Atendido" exige Quantidade Recebida preenchida em todas as linhas
        // ("Assumir quantidade" preenche sozinho, então não entra nessa trava)
        $semQtdRecebidaLote = ($marcarAtendido && !$assumirQuantidade)
            ? count(array_filter($linhasLote, fn($l) => $l['quantidade_recebida'] === null))
            : 0;

        if ($assumirQuantidade && $dataAssumir === null) {
            $flashLote = 'lote_data_invalida';
            $linhasLote = [];
        } elseif (empty($linhasLote)) {
            $flashLote = 'lote_nada';
        } elseif ($semPlantaLote > 0) {
            // Bloqueia o lote inteiro: nenhuma linha vai para o estoque enquanto houver linha sem planta.
            $flashLote = 'lote_sem_planta';
            $qtdLote = $semPlantaLote;
        } elseif ($semQtdRecebidaLote > 0) {
            // Bloqueia o lote inteiro: linha sem Quantidade Recebida não dá baixa.
            $flashLote = 'lote_sem_qtd_recebida';
            $qtdLote = $semQtdRecebidaLote;
        } else {
            mysqli_begin_transaction($conn);
            try {
                foreach ($linhasLote as $l) {
                    $idLote = (int) $l['id'];
                    if ($marcarAtendido) {
                        $codigoLote = trim((string) $l['codigo_componente']);
                        $qtdRecebidaLote = $l['quantidade_recebida'] !== null ? (float) $l['quantidade_recebida'] : 0.0;
                        if ($assumirQuantidade) {
                            // Recebido = exatamente o programado (quantidade e data)
                            $qtdRecebidaLote = (float) $l['quantidade'];
                            $dataRecebidaLote = $l['data'];
                            $stmtAssume = mysqli_prepare($conn, "UPDATE programacao SET quantidade_recebida = ?, data_recebida = ? WHERE id = ?");
                            mysqli_stmt_bind_param($stmtAssume, 'dsi', $qtdRecebidaLote, $dataRecebidaLote, $idLote);
                            mysqli_stmt_execute($stmtAssume);
                            mysqli_stmt_close($stmtAssume);
                        }

                        $stmtDescLote = mysqli_prepare($conn, "SELECT COALESCE(MAX(CASE WHEN mrp IS NULL OR UPPER(TRIM(mrp)) <> 'N' THEN NULLIF(TRIM(descricao), '') END), MAX(NULLIF(TRIM(descricao), '')), '') AS descricao FROM bomnova WHERE TRIM(codigo_componente) = ?");
                        mysqli_stmt_bind_param($stmtDescLote, 's', $codigoLote);
                        mysqli_stmt_execute($stmtDescLote);
                        $descLote = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtDescLote))['descricao'] ?? '';
                        mysqli_stmt_close($stmtDescLote);

                        $plantaLote = trim((string) ($l['planta'] ?? '')) !== '' ? trim((string) $l['planta']) : null; // planta da programação (obrigatória)
                        $stmtInsLote = mysqli_prepare($conn, "INSERT INTO estoque (codigo_componente, descricao, estoque, planta, origem_programacao_id) VALUES (?, ?, ?, ?, ?)");
                        mysqli_stmt_bind_param($stmtInsLote, 'ssdsi', $codigoLote, $descLote, $qtdRecebidaLote, $plantaLote, $idLote);
                        mysqli_stmt_execute($stmtInsLote);
                        mysqli_stmt_close($stmtInsLote);

                        $stmtOnLote = mysqli_prepare($conn, "UPDATE programacao SET atendido = 1 WHERE id = ?");
                        mysqli_stmt_bind_param($stmtOnLote, 'i', $idLote);
                        mysqli_stmt_execute($stmtOnLote);
                        mysqli_stmt_close($stmtOnLote);
                    } else {
                        $stmtDelLote = mysqli_prepare($conn, "DELETE FROM estoque WHERE origem_programacao_id = ?");
                        mysqli_stmt_bind_param($stmtDelLote, 'i', $idLote);
                        mysqli_stmt_execute($stmtDelLote);
                        mysqli_stmt_close($stmtDelLote);

                        $stmtOffLote = mysqli_prepare($conn, "UPDATE programacao SET atendido = 0 WHERE id = ?");
                        mysqli_stmt_bind_param($stmtOffLote, 'i', $idLote);
                        mysqli_stmt_execute($stmtOffLote);
                        mysqli_stmt_close($stmtOffLote);
                    }
                }
                mysqli_commit($conn);
                $flashLote = $assumirQuantidade ? 'lote_assumido' : ($marcarAtendido ? 'lote_atendido' : 'lote_pendente');
                $qtdLote = count($linhasLote);
            } catch (Throwable $erroLote) {
                mysqli_rollback($conn);
                error_log('Erro na situação em lote da programação: ' . $erroLote->getMessage());
                $flashLote = 'lote_erro';
            }
        }
    }

    header('Location: programacao.php?' . http_build_query([
        'busca'      => '',
        'filtro'     => '',
        'processo'   => $flashLote === 'lote_excluido' ? '' : $chaveLote,
        'fornecedor' => '',
        'mes'        => '', // mostra a PO/processo inteira, sem limitar ao mês
        'flash'      => $flashLote,
        'lote_qtd'   => $qtdLote,
        'lote_data'  => !empty($dataAssumir) ? (new DateTimeImmutable($dataAssumir))->format('d/m/Y') : '',
    ]));
    exit;
}

// ---------- Sincronizar com os Processos (site de Importação) ----------
// Lê os processos em ABERTO com Estoque = Sim e garante que cada combinação
// PROCESSO + PO + COMPONENTE exista na Programação:
//   - já existe com os três iguais → não mexe (não duplica);
//   - existe o mesmo componente com o mesmo processo e PO em branco (ou o mesmo
//     PO e processo em branco) → só completa o que faltava;
//   - senão → cria a linha (quantidade, preço e moeda do processo; Data = ETA
//     prevista no Follow). Processo sem ETA no Follow fica de fora e é avisado.
function conectarImportacaoProgramacao(): mysqli
{
    $host = getenv('IMPORT_DB_HOST') ?: '';
    $port = (int) (getenv('IMPORT_DB_PORT') ?: 4000);
    $dbname = getenv('IMPORT_DB_NAME') ?: 'controle_importacao';
    $user = getenv('IMPORT_DB_USER') ?: '';
    $password = getenv('IMPORT_DB_PASSWORD') ?: '';
    $sslCa = getenv('IMPORT_DB_SSL_CA') ?: '/etc/ssl/certs/ca-certificates.crt';
    if ($host === '' || $user === '' || $password === '') {
        throw new RuntimeException('Configuração do banco de importação incompleta (IMPORT_DB_*).');
    }
    $connImp = mysqli_init();
    mysqli_options($connImp, MYSQLI_OPT_CONNECT_TIMEOUT, 8);
    mysqli_ssl_set($connImp, null, null, $sslCa, null, null);
    if (!@mysqli_real_connect($connImp, $host, $user, $password, $dbname, $port, null, MYSQLI_CLIENT_SSL)) {
        throw new RuntimeException('Não consegui conectar ao banco de importação: ' . mysqli_connect_error());
    }
    mysqli_set_charset($connImp, 'utf8mb4');
    return $connImp;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'sincronizar_processos') {
    exigirComprador();
    // A sincronização cria, altera e exclui linhas de todos — Produção não roda
    if (function_exists('ehProducao') && ehProducao()) {
        header('Location: programacao.php?flash=erro_producao_sinc');
        exit;
    }
    $sincCriadas = 0;
    $sincCompletadas = 0;
    $sincExistentes = 0;
    $sincSemData = [];
    $idsCriadas = [];
    $idsCompletadas = [];
    $idsAtualizadas = [];
    $sincSemPo = [];
    $sincSemMudanca = 0;
    $sincRemovidas = 0;
    $sincRemovidasLista = [];
    // Sobras: outras linhas do mesmo componente no mesmo processo (PO em branco) ou na
    // mesma PO (processo em branco) — a soma tem que bater com Processos, então saem.
    $sincConsolidadas = 0;
    $sincConsolidadasLista = [];
    $sincConflitoAtendida = [];
    $sincPoDiferente = [];
    $flashSinc = 'sinc_ok';
    // Carimbo desta sincronização (horário de Brasília) — vai em cada linha
    // criada/alterada, pra dar pra filtrar depois ("Sincronização" na busca).
    $syncEm = (new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d H:i:s');
    try {
        $connImp = conectarImportacaoProgramacao();

        // ETA prevista de cada processo (a mais cedo, se houver mais de um embarque)
        $etaPorProcesso = [];
        $resEta = mysqli_query($connImp, "
            SELECT TRIM(processo) AS processo, MIN(prevista) AS prevista
            FROM follow
            WHERE prevista IS NOT NULL AND processo IS NOT NULL AND TRIM(processo) <> ''
            GROUP BY TRIM(processo)
        ");
        while ($l = mysqli_fetch_assoc($resEta)) {
            $etaPorProcesso[$l['processo']] = substr((string) $l['prevista'], 0, 10);
        }

        // Quem incluiu o processo (coluna criado_por em Processos, se já existir) vai
        // como Comprador da linha criada na Programação; sem ela, vale quem sincronizou.
        $resColCriadoImp = @mysqli_query($connImp, "SHOW COLUMNS FROM processos LIKE 'criado_por'");
        $exprCriadoImp = ($resColCriadoImp && mysqli_num_rows($resColCriadoImp) > 0) ? "MAX(NULLIF(TRIM(criado_por), ''))" : 'NULL';
        $resProc = mysqli_query($connImp, "
            SELECT TRIM(processo) AS processo, TRIM(COALESCE(po, '')) AS po, TRIM(codigo_componente) AS componente,
                   SUM(COALESCE(quantidade, 0)) AS quantidade, MAX(preco) AS preco, MAX(NULLIF(TRIM(moeda), '')) AS moeda,
                   MAX(NULLIF(TRIM(planta), '')) AS planta, $exprCriadoImp AS criado_por
            FROM processos
            WHERE processo IS NOT NULL AND TRIM(processo) <> ''
              AND codigo_componente IS NOT NULL AND TRIM(codigo_componente) <> ''
              AND COALESCE(NULLIF(LOWER(TRIM(status)), ''), 'aberto') = 'aberto'
              -- Mesma regra do Confirmar entrega: controla estoque = tudo que não for 'nao' (vazio conta como sim)
              AND LOWER(TRIM(COALESCE(controla_estoque, 'sim'))) <> 'nao'
            GROUP BY TRIM(processo), TRIM(COALESCE(po, '')), TRIM(codigo_componente)
        ");
        $linhasProc = [];
        while ($l = mysqli_fetch_assoc($resProc)) {
            $linhasProc[] = $l;
        }

        // Mapa do que existe hoje em Processos (qualquer status), pra limpar da
        // Programação o componente que foi EXCLUÍDO (ou cancelado) de um processo.
        //   $procExiste[P]       = o processo P ainda existe em Processos
        //   $procAberto[P]       = P tem pelo menos uma linha em aberto
        //   $compAberto[P][C]    = o componente C está em aberto dentro de P
        $procExiste = [];
        $procAberto = [];
        $compAberto = [];
        $resMapa = mysqli_query($connImp, "
            SELECT UPPER(TRIM(processo)) AS p, UPPER(TRIM(COALESCE(codigo_componente, ''))) AS c,
                   MAX(CASE WHEN COALESCE(NULLIF(LOWER(TRIM(status)), ''), 'aberto') = 'aberto' THEN 1 ELSE 0 END) AS aberto,
                   MAX(CASE WHEN LOWER(TRIM(COALESCE(status, ''))) = 'cancelado' THEN 0 ELSE 1 END) AS nao_cancelado
            FROM processos
            WHERE processo IS NOT NULL AND TRIM(processo) <> ''
            GROUP BY UPPER(TRIM(processo)), UPPER(TRIM(COALESCE(codigo_componente, '')))
        ");
        // $procNaoCancelado[P] = P tem pelo menos uma linha que NÃO está cancelada
        // (processo existente fora desse mapa = processo TODO cancelado)
        $procNaoCancelado = [];
        while ($l = mysqli_fetch_assoc($resMapa)) {
            $procExiste[$l['p']] = true;
            if ((int) $l['nao_cancelado'] === 1) { $procNaoCancelado[$l['p']] = true; }
            if ((int) $l['aberto'] === 1) {
                $procAberto[$l['p']] = true;
                if ($l['c'] !== '') { $compAberto[$l['p']][$l['c']] = true; }
            }
        }
        mysqli_close($connImp);

        // A CHAVE é o PROCESSO (+ componente): se já existe linha desse componente com esse
        // processo — qualquer PO, qualquer comprador/autor — ela é usada (e o PO é
        // completado/corrigido com o de Processos), nunca é criada outra. Sem processo na
        // linha, vale a PO (processo em branco + mesma PO). Ordem: processo+PO iguais,
        // depois só processo igual, depois só PO; empate = a mais antiga.
        $stmtBusca = mysqli_prepare($conn, "
            SELECT id, TRIM(COALESCE(processo, '')) AS processo, TRIM(COALESCE(po, '')) AS po, COALESCE(atendido, 0) AS atendido
            FROM programacao
            WHERE TRIM(codigo_componente) = ?
              AND (
                    UPPER(TRIM(COALESCE(processo, ''))) = UPPER(?)
                 OR (TRIM(COALESCE(processo, '')) = '' AND TRIM(COALESCE(po, '')) = ? AND ? <> '')
              )
            ORDER BY (UPPER(TRIM(COALESCE(processo, ''))) = UPPER(?) AND TRIM(COALESCE(po, '')) = ?) DESC,
                     (UPPER(TRIM(COALESCE(processo, ''))) = UPPER(?)) DESC, id
            LIMIT 1
        ");
        // Outras linhas do mesmo componente + processo com OUTRA PO preenchida: não são
        // apagadas sozinhas (pode ter data/quantidade ajustada à mão) — vão pro aviso.
        $stmtPoDiferente = mysqli_prepare($conn, "
            SELECT id, TRIM(COALESCE(po, '')) AS po, data, COALESCE(atendido, 0) AS atendido
            FROM programacao
            WHERE TRIM(codigo_componente) = ? AND id <> ? AND UPPER(TRIM(COALESCE(processo, ''))) = UPPER(?)
              AND TRIM(COALESCE(po, '')) <> '' AND TRIM(COALESCE(po, '')) <> ?
        ");
        $stmtCompleta = mysqli_prepare($conn, "UPDATE programacao SET processo = ?, po = COALESCE(NULLIF(?, ''), po) WHERE id = ?");
        // Linha que já existe (chave = Processo + Componente): NÃO cria outra — atualiza
        // com os dados do processo: PO, Data (ETA prevista do Follow), quantidade, preço,
        // moeda e planta.
        // Linha já Atendida não é tocada (o estoque já foi lançado com ela).
        $stmtAtualizaSinc = mysqli_prepare($conn, "
            UPDATE programacao
            SET quantidade = ?, preco = COALESCE(?, preco), moeda = COALESCE(?, moeda), planta = COALESCE(?, planta)
            WHERE id = ? AND COALESCE(atendido, 0) = 0
        ");
        // Se o mesmo componente + processo + PO estiver dividido em VÁRIAS linhas
        // (ex.: 1.076 + 924), a quantidade NÃO é trocada (senão a 1ª viraria o total
        // e somaria em dobro) — aí só preço, moeda e planta são atualizados em todas.
        $stmtContaIguais = mysqli_prepare($conn, "
            SELECT COUNT(*) AS n FROM programacao
            WHERE TRIM(codigo_componente) = ? AND TRIM(COALESCE(processo, '')) = ? AND TRIM(COALESCE(po, '')) = ?
        ");
        $stmtAtualizaSemQtd = mysqli_prepare($conn, "
            UPDATE programacao
            SET preco = COALESCE(?, preco), moeda = COALESCE(?, moeda), planta = COALESCE(?, planta)
            WHERE TRIM(codigo_componente) = ? AND TRIM(COALESCE(processo, '')) = ? AND TRIM(COALESCE(po, '')) = ?
              AND COALESCE(atendido, 0) = 0
        ");
        // Data = ETA prevista do Follow, em todas as linhas PENDENTES do componente + processo
        $stmtAtualizaDataSinc = mysqli_prepare($conn, "
            UPDATE programacao SET data = ?
            WHERE TRIM(codigo_componente) = ? AND UPPER(TRIM(COALESCE(processo, ''))) = UPPER(?)
              AND COALESCE(atendido, 0) = 0 AND (data IS NULL OR data <> ?)
        ");
        $stmtInsere = mysqli_prepare($conn, "INSERT INTO programacao (codigo_componente, po, processo, data, quantidade, preco, moeda, planta) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
        $stmtSobras = mysqli_prepare($conn, "
            SELECT id, COALESCE(atendido, 0) AS atendido, data
            FROM programacao
            WHERE TRIM(codigo_componente) = ? AND id <> ?
              AND (
                    (TRIM(COALESCE(processo, '')) = ? AND TRIM(COALESCE(po, '')) = '')
                 OR (TRIM(COALESCE(processo, '')) = '' AND TRIM(COALESCE(po, '')) = ? AND ? <> '')
              )
        ");
        $stmtDelSobra = mysqli_prepare($conn, "DELETE FROM programacao WHERE id = ? AND COALESCE(atendido, 0) = 0");

        $temSync = programacaoTemColunasSync($conn);
        $stmtMarcaId = $temSync ? mysqli_prepare($conn, "UPDATE programacao SET origem = COALESCE(origem, 'sync'), sync_em = ?, sync_acao = ? WHERE id = ?") : null;
        $stmtMarcaChave = $temSync ? mysqli_prepare($conn, "
            UPDATE programacao SET sync_em = ?, sync_acao = 'atualizada'
            WHERE TRIM(codigo_componente) = ? AND TRIM(COALESCE(processo, '')) = ? AND TRIM(COALESCE(po, '')) = ?
              AND COALESCE(atendido, 0) = 0
        ") : null;
        $marcarSync = function (int $id, string $acao) use ($stmtMarcaId, $syncEm) {
            if ($stmtMarcaId === null || $id <= 0) return;
            mysqli_stmt_bind_param($stmtMarcaId, 'ssi', $syncEm, $acao, $id);
            mysqli_stmt_execute($stmtMarcaId);
        };

        mysqli_begin_transaction($conn);
        foreach ($linhasProc as $l) {
            $proc = (string) $l['processo'];
            $po = (string) $l['po'];
            $comp = (string) $l['componente'];
            $qtd = (float) $l['quantidade'];
            $preco = $l['preco'] !== null ? (float) $l['preco'] : null;
            $moedaSinc = $l['moeda'] !== null ? strtoupper((string) $l['moeda']) : null;
            $plantaSinc = $l['planta'] !== null ? (string) $l['planta'] : null;

            // PO é obrigatório pra sincronizar (o processo já vem sempre preenchido)
            if ($po === '') {
                $sincSemPo[$proc] = true;
                continue;
            }

            mysqli_stmt_bind_param($stmtBusca, 'sssssss', $comp, $proc, $po, $po, $proc, $po, $proc);
            mysqli_stmt_execute($stmtBusca);
            $existente = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtBusca));

            if ($existente) {
                $idExistente = (int) $existente['id'];
                if ($existente['processo'] !== $proc || $existente['po'] !== $po) {
                    mysqli_stmt_bind_param($stmtCompleta, 'ssi', $proc, $po, $idExistente);
                    mysqli_stmt_execute($stmtCompleta);
                    $sincCompletadas++;
                    $idsCompletadas[] = $idExistente;
                    $marcarSync($idExistente, 'completada');
                }
                // Valores têm que bater por processo: as OUTRAS linhas do mesmo componente
                // com esse processo e PO em branco (ou essa PO e processo em branco) são
                // sobra — a pendente é excluída; a Atendida fica e é avisada (resolver à mão).
                mysqli_stmt_bind_param($stmtSobras, 'sisss', $comp, $idExistente, $proc, $po, $po);
                mysqli_stmt_execute($stmtSobras);
                foreach (mysqli_fetch_all(mysqli_stmt_get_result($stmtSobras), MYSQLI_ASSOC) as $sobra) {
                    $dataSobraTxt = $sobra['data'] ? (new DateTimeImmutable($sobra['data']))->format('d/m/Y') : 'sem data';
                    if ((int) $sobra['atendido'] === 1) {
                        $sincConflitoAtendida[] = $comp . ' (' . $proc . ', ' . $dataSobraTxt . ')';
                        continue;
                    }
                    $idSobra = (int) $sobra['id'];
                    mysqli_stmt_bind_param($stmtDelSobra, 'i', $idSobra);
                    mysqli_stmt_execute($stmtDelSobra);
                    if (mysqli_stmt_affected_rows($stmtDelSobra) > 0) {
                        $sincConsolidadas++;
                        $sincConsolidadasLista[] = $comp . ' (' . $proc . ', ' . $dataSobraTxt . ')';
                    }
                }
                // Mesmo processo + componente com OUTRA PO (duplicado de antes): a chave é
                // Processo + Componente, então fica uma linha só — a pendente que sobra é
                // excluída; a Atendida fica (já entrou no estoque) e vai pro aviso.
                mysqli_stmt_bind_param($stmtPoDiferente, 'siss', $comp, $idExistente, $proc, $po);
                mysqli_stmt_execute($stmtPoDiferente);
                foreach (mysqli_fetch_all(mysqli_stmt_get_result($stmtPoDiferente), MYSQLI_ASSOC) as $pd) {
                    $dataPdTxt = $pd['data'] ? (new DateTimeImmutable($pd['data']))->format('d/m/Y') : 'sem data';
                    if ((int) $pd['atendido'] === 1) {
                        $sincPoDiferente[] = $comp . ' (' . $proc . ': PO ' . $pd['po'] . ' × ' . $po . ', ' . $dataPdTxt . ', atendida)';
                        continue;
                    }
                    $idPd = (int) $pd['id'];
                    mysqli_stmt_bind_param($stmtDelSobra, 'i', $idPd);
                    mysqli_stmt_execute($stmtDelSobra);
                    if (mysqli_stmt_affected_rows($stmtDelSobra) > 0) {
                        $sincConsolidadas++;
                        $sincConsolidadasLista[] = $comp . ' (' . $proc . ', PO ' . $pd['po'] . ', ' . $dataPdTxt . ')';
                    }
                }
                // Data = ETA prevista do Follow (se tiver)
                $dataEtaExist = $etaPorProcesso[$proc] ?? null;
                $dataMudou = false;
                if ($dataEtaExist !== null && $dataEtaExist !== '' && $dataEtaExist !== '0000-00-00') {
                    mysqli_stmt_bind_param($stmtAtualizaDataSinc, 'ssss', $dataEtaExist, $comp, $proc, $dataEtaExist);
                    mysqli_stmt_execute($stmtAtualizaDataSinc);
                    $dataMudou = mysqli_stmt_affected_rows($stmtAtualizaDataSinc) > 0;
                }
                $foiCompletada = in_array($idExistente, $idsCompletadas, true);
                mysqli_stmt_bind_param($stmtContaIguais, 'sss', $comp, $proc, $po);
                mysqli_stmt_execute($stmtContaIguais);
                $qtdLinhasIguais = (int) (mysqli_fetch_assoc(mysqli_stmt_get_result($stmtContaIguais))['n'] ?? 1);
                if ($qtdLinhasIguais > 1) {
                    mysqli_stmt_bind_param($stmtAtualizaSemQtd, 'dsssss', $preco, $moedaSinc, $plantaSinc, $comp, $proc, $po);
                    mysqli_stmt_execute($stmtAtualizaSemQtd);
                    // Só conta como "atualizada" se algum valor mudou de verdade
                    if (mysqli_stmt_affected_rows($stmtAtualizaSemQtd) > 0) {
                        $sincExistentes++;
                        $idsAtualizadas[] = $idExistente;
                        if ($stmtMarcaChave !== null && !$foiCompletada) {
                            mysqli_stmt_bind_param($stmtMarcaChave, 'ssss', $syncEm, $comp, $proc, $po);
                            mysqli_stmt_execute($stmtMarcaChave);
                        }
                    } elseif (!$foiCompletada && $dataMudou) {
                        $sincExistentes++;
                        $idsAtualizadas[] = $idExistente;
                        $marcarSync($idExistente, 'atualizada');
                    } elseif (!$foiCompletada) {
                        $sincSemMudanca++;
                    }
                } elseif ((int) $existente['atendido'] === 0) {
                    mysqli_stmt_bind_param($stmtAtualizaSinc, 'ddssi', $qtd, $preco, $moedaSinc, $plantaSinc, $idExistente);
                    mysqli_stmt_execute($stmtAtualizaSinc);
                    if (mysqli_stmt_affected_rows($stmtAtualizaSinc) > 0) {
                        $sincExistentes++;
                        $idsAtualizadas[] = $idExistente;
                        if (!$foiCompletada) {
                            $marcarSync($idExistente, 'atualizada');
                        }
                    } elseif (!$foiCompletada && $dataMudou) {
                        $sincExistentes++;
                        $idsAtualizadas[] = $idExistente;
                        $marcarSync($idExistente, 'atualizada');
                    } elseif (!$foiCompletada) {
                        $sincSemMudanca++;
                    }
                } elseif (!$foiCompletada) {
                    $sincSemMudanca++;
                }
                continue;
            }

            $dataEta = $etaPorProcesso[$proc] ?? null;
            if ($dataEta === null || $dataEta === '0000-00-00') {
                $sincSemData[$proc] = true;
                continue;
            }
            $moeda = $moedaSinc ?? 'BRL';
            mysqli_stmt_bind_param($stmtInsere, 'ssssddss', $comp, $po, $proc, $dataEta, $qtd, $preco, $moeda, $plantaSinc);
            mysqli_stmt_execute($stmtInsere);
            $sincCriadas++;
            $idNova = (int) mysqli_stmt_insert_id($stmtInsere);
            $idsCriadas[] = $idNova;
            $marcarSync($idNova, 'criada');
            marcarCriadoPorProgramacao($conn, $idNova, ($l['criado_por'] ?? null) ?: null);
        }

        // Remoção: linha PENDENTE da Programação cujo componente não está mais no
        // processo (foi excluído ou cancelado em Processos) é apagada.
        //   - processo ainda em aberto em Processos, mas sem esse componente → apaga;
        //   - processo que nem existe mais em Processos → apaga só se a linha veio
        //     da sincronização (origem = sync), pra não mexer em lançamento manual.
        // Linha Atendida nunca é apagada (o estoque já foi lançado com ela), e
        // processo finalizado também não é tocado.
        $resPendentes = mysqli_query($conn, "
            SELECT id, UPPER(TRIM(processo)) AS p, UPPER(TRIM(codigo_componente)) AS c,
                   TRIM(processo) AS processo_original, TRIM(codigo_componente) AS componente_original,
                   " . ($temSync ? "COALESCE(origem, '')" : "''") . " AS origem
            FROM programacao
            WHERE COALESCE(atendido, 0) = 0
              AND processo IS NOT NULL AND TRIM(processo) <> ''
        ");
        $stmtRemove = mysqli_prepare($conn, "DELETE FROM programacao WHERE id = ? AND COALESCE(atendido, 0) = 0");
        while ($pend = mysqli_fetch_assoc($resPendentes)) {
            $pKey = (string) $pend['p'];
            $cKey = (string) $pend['c'];
            $remover = false;
            $motivoRemocao = '';
            if (isset($procAberto[$pKey])) {
                $remover = !isset($compAberto[$pKey][$cKey]);
            } elseif (isset($procExiste[$pKey]) && !isset($procNaoCancelado[$pKey])) {
                // Processo TODO cancelado em Processos: a linha pendente sai (qualquer origem)
                $remover = true;
                $motivoRemocao = ' – processo cancelado';
            } elseif (!isset($procExiste[$pKey]) && !empty($procExiste) && $pend['origem'] === 'sync') {
                $remover = true;
            }
            if ($remover) {
                $idRemover = (int) $pend['id'];
                mysqli_stmt_bind_param($stmtRemove, 'i', $idRemover);
                mysqli_stmt_execute($stmtRemove);
                if (mysqli_stmt_affected_rows($stmtRemove) > 0) {
                    $sincRemovidas++;
                    $sincRemovidasLista[] = $pend['componente_original'] . ' (' . $pend['processo_original'] . $motivoRemocao . ')';
                }
            }
        }
        mysqli_stmt_close($stmtRemove);

        // Linhas ATENDIDAS de processo TODO cancelado: não são excluídas (já entraram
        // no estoque) — vão pro aviso "Resolver à mão".
        if (!empty($procExiste)) {
            $resAtendCanc = mysqli_query($conn, "
                SELECT UPPER(TRIM(processo)) AS p, TRIM(processo) AS processo_original,
                       TRIM(codigo_componente) AS componente_original, data
                FROM programacao
                WHERE COALESCE(atendido, 0) = 1 AND processo IS NOT NULL AND TRIM(processo) <> ''
            ");
            while ($resAtendCanc && ($ac = mysqli_fetch_assoc($resAtendCanc))) {
                if (isset($procExiste[$ac['p']]) && !isset($procNaoCancelado[$ac['p']])) {
                    $dataAcTxt = $ac['data'] ? (new DateTimeImmutable($ac['data']))->format('d/m/Y') : 'sem data';
                    $sincConflitoAtendida[] = $ac['componente_original'] . ' (' . $ac['processo_original'] . ' cancelado, ' . $dataAcTxt . ')';
                }
            }
        }

        mysqli_commit($conn);
        mysqli_stmt_close($stmtBusca);
        mysqli_stmt_close($stmtPoDiferente);
        mysqli_stmt_close($stmtCompleta);
        mysqli_stmt_close($stmtAtualizaSinc);
        mysqli_stmt_close($stmtContaIguais);
        mysqli_stmt_close($stmtAtualizaSemQtd);
        mysqli_stmt_close($stmtInsere);
        mysqli_stmt_close($stmtSobras);
        mysqli_stmt_close($stmtDelSobra);
        if ($stmtMarcaId !== null) { mysqli_stmt_close($stmtMarcaId); }
        if ($stmtMarcaChave !== null) { mysqli_stmt_close($stmtMarcaChave); }
    } catch (Throwable $erroSinc) {
        try { mysqli_rollback($conn); } catch (Throwable $e) { /* nada a desfazer */ }
        error_log('Erro ao sincronizar programação com processos: ' . $erroSinc->getMessage());
        $flashSinc = 'sinc_erro';
    }

    header('Location: programacao.php?' . http_build_query([
        'flash'        => $flashSinc,
        'sinc_criadas' => $sincCriadas,
        'sinc_compl'   => $sincCompletadas,
        'sinc_exist'   => $sincExistentes,
        'sinc_semmud'  => $sincSemMudanca,
        'sinc_rem'     => $sincRemovidas,
        'sinc_rem_lista' => implode(', ', array_slice($sincRemovidasLista, 0, 30)),
        'sinc_cons'    => $sincConsolidadas,
        'sinc_cons_lista' => implode('; ', array_slice($sincConsolidadasLista, 0, 30)),
        'sinc_conf'    => implode('; ', array_slice($sincConflitoAtendida, 0, 30)),
        'sinc_podif'   => implode('; ', array_slice(array_values(array_unique($sincPoDiferente)), 0, 30)),
        // link "Ver tudo desta sincronização" (filtro por carimbo)
        'sinc_em'      => (isset($temSync) && $temSync && ($sincCriadas + $sincCompletadas + $sincExistentes) > 0) ? $syncEm : '',
        'sinc_semdata' => implode(', ', array_slice(array_keys($sincSemData), 0, 30)),
        // ids das linhas criadas/completadas, pros links "ver quais" da mensagem
        'sinc_ids_c'   => implode(',', array_slice($idsCriadas, 0, 400)),
        'sinc_ids_u'   => implode(',', array_slice($idsCompletadas, 0, 400)),
        'sinc_ids_a'   => implode(',', array_slice($idsAtualizadas, 0, 400)),
        'sinc_sempo'   => implode(', ', array_slice(array_keys($sincSemPo), 0, 30)),
    ]));
    exit;
}

// Inserção manual de uma nova programação direto pelo site, sem CSV
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'inserir_manual') {
    exigirComprador();
    $componenteManual = trim($_POST['componente_manual'] ?? '');
    $processoManual = trim($_POST['processo_manual'] ?? '');
    $processoManual = $processoManual !== '' ? $processoManual : null;
    $poManual = trim($_POST['po_manual'] ?? '');
    $poManual = $poManual !== '' ? $poManual : null;
    $dataManual = parseDataProgramacao(trim($_POST['data_manual'] ?? ''));
    // Data retroativa (antes de hoje) não entra
    // (Administrador pode lançar pedido retroativo)
    $dataManualRetroativa = $dataManual !== null && !ehAdministrador()
        && $dataManual < (new DateTimeImmutable('today', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d');
    $quantidadeManual = parseQuantidade(trim($_POST['quantidade_manual'] ?? ''));
    // Preço é opcional na entrada manual — Data Recebida/Quantidade Recebida não entram
    // aqui porque, nesse momento, ainda não chegou nada; ficam pra editar depois com
    // duplo clique, quando o material realmente for recebido.
    $precoManualBruto = trim($_POST['preco_manual'] ?? '');
    $precoManual = $precoManualBruto !== '' ? parseQuantidade($precoManualBruto) : null;
    $moedaManual = strtoupper(trim($_POST['moeda_manual'] ?? ''));
    $moedaManual = $moedaManual !== '' ? $moedaManual : 'BRL'; // padrão
    $plantaManual = trim($_POST['planta_manual'] ?? '');
    $plantaManual = $plantaManual !== '' ? $plantaManual : null;

    // Não deixa reaproveitar um número de PO/Processo já FINALIZADO (todas as
    // linhas com esse número estão Atendidas). O número digitado é procurado
    // tanto na coluna PO quanto na coluna Processo. Se ainda houver linha
    // pendente com esse número, o pedido está em aberto e a inclusão é liberada
    // (ex.: nova parcela do mesmo pedido).
    $numeroRepetido = '';
    foreach ([$poManual, $processoManual] as $numeroDigitado) {
        if ($numeroDigitado === null || $numeroRepetido !== '') {
            continue;
        }
        $stmtRepetido = mysqli_prepare($conn, "
            SELECT COUNT(*) AS total, SUM(CASE WHEN COALESCE(atendido, 0) = 1 THEN 0 ELSE 1 END) AS pendentes
            FROM programacao
            WHERE UPPER(TRIM(COALESCE(po, ''))) = UPPER(?)
               OR UPPER(TRIM(COALESCE(processo, ''))) = UPPER(?)
        ");
        mysqli_stmt_bind_param($stmtRepetido, 'ss', $numeroDigitado, $numeroDigitado);
        mysqli_stmt_execute($stmtRepetido);
        $resRepetido = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtRepetido));
        mysqli_stmt_close($stmtRepetido);
        if ((int) ($resRepetido['total'] ?? 0) > 0 && (int) ($resRepetido['pendentes'] ?? 0) === 0) {
            $numeroRepetido = $numeroDigitado;
        }
    }

    // Já existe linha PENDENTE do mesmo componente, na MESMA DATA e com o mesmo
    // Processo/PO (em branco = em branco) e planta? A quantidade é SOMADA nela.
    $linhaSomar = null;
    if ($componenteManual !== '' && $dataManual !== null && $quantidadeManual !== null && !$dataManualRetroativa && $numeroRepetido === '') {
        $procSomaM = (string) ($processoManual ?? '');
        $poSomaM = (string) ($poManual ?? '');
        $plantaSomaM = (string) ($plantaManual ?? '');
        $stmtSomaM = mysqli_prepare($conn, "
            SELECT id FROM programacao
            WHERE TRIM(codigo_componente) = ? AND data = ? AND COALESCE(atendido, 0) = 0
              AND UPPER(TRIM(COALESCE(processo, ''))) = UPPER(?) AND TRIM(COALESCE(po, '')) = ?
              AND TRIM(COALESCE(planta, '')) = ?
            ORDER BY id LIMIT 1
        ");
        mysqli_stmt_bind_param($stmtSomaM, 'sssss', $componenteManual, $dataManual, $procSomaM, $poSomaM, $plantaSomaM);
        mysqli_stmt_execute($stmtSomaM);
        $linhaSomar = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtSomaM)) ?: null;
        mysqli_stmt_close($stmtSomaM);
        if ($linhaSomar !== null && bloqueioProducaoLinha($conn, (int) $linhaSomar['id']) !== null) {
            $linhaSomar = ['id' => (int) $linhaSomar['id'], 'bloqueada' => true];
        }
    }

    // Já existe linha PENDENTE do mesmo componente com esse Processo (ou essa PO)
    // NA MESMA DATA? Não inclui outra — a pessoa edita a existente. Data diferente =
    // outra entrega (parcela) do mesmo pedido: inclui normalmente.
    $linhaJaExiste = null;
    if ($linhaSomar === null && $numeroRepetido === '' && $componenteManual !== '' && $dataManual !== null && ($processoManual !== null || $poManual !== null)) {
        $procChaveM = (string) ($processoManual ?? '');
        $poChaveM = (string) ($poManual ?? '');
        $stmtJaExiste = mysqli_prepare($conn, "
            SELECT id, data, quantidade, TRIM(COALESCE(processo, '')) AS processo, TRIM(COALESCE(po, '')) AS po
            FROM programacao
            WHERE TRIM(codigo_componente) = ? AND COALESCE(atendido, 0) = 0
              AND ((? <> '' AND UPPER(TRIM(COALESCE(processo, ''))) = UPPER(?))
                OR (? <> '' AND TRIM(COALESCE(po, '')) = ?))
              AND data = ?
            ORDER BY id LIMIT 1
        ");
        mysqli_stmt_bind_param($stmtJaExiste, 'ssssss', $componenteManual, $procChaveM, $procChaveM, $poChaveM, $poChaveM, $dataManual);
        mysqli_stmt_execute($stmtJaExiste);
        $linhaJaExiste = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtJaExiste)) ?: null;
        mysqli_stmt_close($stmtJaExiste);
    }

    $flash = 'erro_dados';
    if ($componenteManual !== '' && !componenteLiberadoCompradorBom($componenteManual)) {
        $flash = 'erro_comprador_bom';
    } elseif ($plantaManual === null) {
        $flash = 'erro_sem_planta_manual';
    } elseif ($dataManualRetroativa) {
        $flash = 'erro_data_retroativa';
    } elseif ($linhaSomar !== null && !empty($linhaSomar['bloqueada'])) {
        $flash = 'erro_producao';
    } elseif ($linhaSomar !== null) {
        $idSomaM = (int) $linhaSomar['id'];
        $stmtSomaUp = mysqli_prepare($conn, "UPDATE programacao SET quantidade = COALESCE(quantidade, 0) + ? WHERE id = ? AND COALESCE(atendido, 0) = 0");
        mysqli_stmt_bind_param($stmtSomaUp, 'di', $quantidadeManual, $idSomaM);
        mysqli_stmt_execute($stmtSomaUp);
        mysqli_stmt_close($stmtSomaUp);
        $flash = 'somado';
    } elseif ($numeroRepetido !== '') {
        $flash = 'erro_numero_existente';
    } elseif ($linhaJaExiste !== null) {
        $flash = 'erro_linha_existente';
    } elseif ($componenteManual !== '' && $dataManual !== null && $quantidadeManual !== null) {
        $stmtInsManual = mysqli_prepare($conn, "INSERT INTO programacao (codigo_componente, po, processo, data, quantidade, preco, moeda, planta) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
        mysqli_stmt_bind_param($stmtInsManual, "ssssddss", $componenteManual, $poManual, $processoManual, $dataManual, $quantidadeManual, $precoManual, $moedaManual, $plantaManual);
        mysqli_stmt_execute($stmtInsManual);
        $idNovoManual = (int) mysqli_stmt_insert_id($stmtInsManual);
        marcarOrigemProgramacao($conn, $idNovoManual, 'manual');
        marcarCriadoPorProgramacao($conn, $idNovoManual);
        mysqli_stmt_close($stmtInsManual);
        $flash = 'inserido';
    }

    header('Location: programacao.php?' . http_build_query([
        'pagina'     => $_POST['pagina_atual'] ?? 1,
        'busca'      => $_POST['busca_atual'] ?? '',
        'filtro'     => $_POST['filtro_atual'] ?? '',
        'processo'   => $_POST['processo_atual'] ?? '',
        'fornecedor' => $_POST['fornecedor_atual'] ?? '',
        'mes'        => $_POST['mes_atual'] ?? '',
        'sync'       => $_POST['sync_atual'] ?? '',
        'flash'      => $flash,
        'num_rep'    => $numeroRepetido,
        'ja_id'      => $linhaJaExiste['id'] ?? '',
        'ja_txt'     => $linhaJaExiste
            ? $componenteManual . ' · ' . trim(($linhaJaExiste['processo'] !== '' ? 'Processo ' . $linhaJaExiste['processo'] : '') . ($linhaJaExiste['po'] !== '' ? ' · PO ' . $linhaJaExiste['po'] : ''), ' ·')
                . ' · ' . ($linhaJaExiste['data'] ? (new DateTimeImmutable($linhaJaExiste['data']))->format('d/m/Y') : 'sem data')
                . ' · qtd ' . number_format((float) $linhaJaExiste['quantidade'], 0, ',', '.')
            : '',
    ]) . ($linhaJaExiste ? '#linha-' . (int) $linhaJaExiste['id'] : ($linhaSomar !== null ? '#linha-' . (int) $linhaSomar['id'] : '')));
    exit;
}

// Edição direta de data/quantidade de uma programação já existente, sem CSV.
// Bloqueada se o item já estiver atendido (já virou estoque físico — editar
// aqui deixaria a quantidade da programação e a do estoque dessincronizadas;
// é preciso reabrir primeiro).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'ajax_editar_campo') {
    header('Content-Type: application/json; charset=UTF-8');
    if (!ehComprador()) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'erro' => 'Você está como Visualizador e não pode editar.']);
        exit;
    }

    $id = (int) ($_POST['id'] ?? 0);
    $campo = (string) ($_POST['campo'] ?? '');
    $valor = trim((string) ($_POST['valor'] ?? ''));

    $camposAceitos = ['data', 'quantidade', 'po', 'processo', 'preco', 'moeda', 'data_recebida', 'quantidade_recebida', 'planta', 'codigo_componente', 'fornecedor_sap'];
    if ($id <= 0 || !in_array($campo, $camposAceitos, true)) {
        echo json_encode(['ok' => false, 'erro' => 'Requisição inválida.']);
        exit;
    }

    $stmtCheck = mysqli_prepare($conn, "SELECT atendido, quantidade, quantidade_recebida, preco FROM programacao WHERE id = ?");
    mysqli_stmt_bind_param($stmtCheck, 'i', $id);
    mysqli_stmt_execute($stmtCheck);
    $item = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtCheck));
    mysqli_stmt_close($stmtCheck);

    if (!$item) {
        echo json_encode(['ok' => false, 'erro' => 'Registro não encontrado.']);
        exit;
    }
    // Preço, Data Recebida e Quantidade Recebida não afetam o estoque (não têm a
    // mesma trava de "atendido" que Processo/Data/Quantidade têm), então podem ser
    // editados a qualquer momento, mesmo com o item já atendido.
    $camposComTravaAtendido = ['po', 'processo', 'data', 'quantidade', 'codigo_componente', 'fornecedor_sap'];
    if (in_array($campo, $camposComTravaAtendido, true) && (int) $item['atendido'] === 1) {
        echo json_encode(['ok' => false, 'erro' => '🔒 Linha Atendida (finalizada) — não pode ser editada.']);
        exit;
    }

    // Produção só altera linhas que ELA importou ou incluiu (qualquer campo)
    if (($motivoProd = bloqueioProducaoLinha($conn, $id)) !== null) {
        echo json_encode(['ok' => false, 'erro' => $motivoProd]);
        exit;
    }

    if ($campo === 'codigo_componente') {
        // Só código da BOM; grava exatamente como está na BOM. PN, Descrição, Fornecedor,
        // Período e Comprador vêm da BOM pelo código (a tela recarrega e já mostra os novos).
        if ($valor === '') {
            echo json_encode(['ok' => false, 'erro' => 'Informe o componente.']);
            exit;
        }
        $stmtBom = mysqli_prepare($conn, "SELECT TRIM(codigo_componente) AS c FROM bomnova WHERE UPPER(TRIM(codigo_componente)) = UPPER(?)
            ORDER BY CASE WHEN mrp IS NULL OR UPPER(TRIM(mrp)) <> 'N' THEN 0 ELSE 1 END LIMIT 1");
        mysqli_stmt_bind_param($stmtBom, 's', $valor);
        mysqli_stmt_execute($stmtBom);
        $codBom = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtBom))['c'] ?? null;
        mysqli_stmt_close($stmtBom);
        if ($codBom === null) {
            echo json_encode(['ok' => false, 'erro' => 'Componente ' . $valor . ' não está na BOM.']);
            exit;
        }
        if (!componenteLiberadoCompradorBom($codBom)) {
            echo json_encode(['ok' => false, 'erro' => mensagemCompradorBom($codBom)]);
            exit;
        }
        $stmt = mysqli_prepare($conn, "UPDATE programacao SET codigo_componente = ? WHERE id = ?");
        mysqli_stmt_bind_param($stmt, 'si', $codBom, $id);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        echo json_encode(['ok' => true, 'exibido' => $codBom, 'recarregar' => true]);
        exit;
    }

    if ($campo === 'fornecedor_sap') {
        // Fornecedor do PEDIDO (código SAP do cadastro de fornecedores). É ele que o
        // Portal do Fornecedor usa. A mesma PO fica toda com o mesmo fornecedor.
        if (!tabelaTemColunaMrp($conn, 'programacao', 'fornecedor_sap')) {
            echo json_encode(['ok' => false, 'erro' => 'A coluna fornecedor_sap ainda não existe na Programação (rode o SQL).']);
            exit;
        }
        $nomeFornNovo = '';
        if ($valor !== '') {
            $stmtFc = mysqli_prepare($conn, "SELECT TRIM(sap) AS sap, TRIM(COALESCE(company, '')) AS company FROM fornecedores WHERE TRIM(sap) = ? LIMIT 1");
            mysqli_stmt_bind_param($stmtFc, 's', $valor);
            mysqli_stmt_execute($stmtFc);
            $fornNovo = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtFc));
            mysqli_stmt_close($stmtFc);
            if (!$fornNovo) {
                echo json_encode(['ok' => false, 'erro' => 'Fornecedor ' . $valor . ' não está no cadastro de fornecedores.']);
                exit;
            }
            $valor = (string) $fornNovo['sap'];
            $nomeFornNovo = $fornNovo['company'] !== '' ? $fornNovo['company'] : $valor;
        }
        $sapGravar = $valor !== '' ? $valor : null;
        $stmt = mysqli_prepare($conn, "UPDATE programacao SET fornecedor_sap = ? WHERE id = ?");
        mysqli_stmt_bind_param($stmt, 'si', $sapGravar, $id);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);

        $outrasForn = 0;
        $poForn = '';
        if ($sapGravar !== null && !(function_exists('ehProducao') && ehProducao())) {
            $stmtPoF = mysqli_prepare($conn, "SELECT TRIM(COALESCE(po, '')) AS po FROM programacao WHERE id = ?");
            mysqli_stmt_bind_param($stmtPoF, 'i', $id);
            mysqli_stmt_execute($stmtPoF);
            $poForn = (string) (mysqli_fetch_assoc(mysqli_stmt_get_result($stmtPoF))['po'] ?? '');
            mysqli_stmt_close($stmtPoF);
            if ($poForn !== '') {
                $stmtMesmaPo = mysqli_prepare($conn, "UPDATE programacao SET fornecedor_sap = ? WHERE TRIM(COALESCE(po, '')) = ? AND id <> ? AND (fornecedor_sap IS NULL OR TRIM(fornecedor_sap) <> ?)");
                mysqli_stmt_bind_param($stmtMesmaPo, 'ssis', $sapGravar, $poForn, $id, $sapGravar);
                mysqli_stmt_execute($stmtMesmaPo);
                $outrasForn = max(0, mysqli_stmt_affected_rows($stmtMesmaPo));
                mysqli_stmt_close($stmtMesmaPo);
            }
        }
        echo json_encode([
            'ok' => true,
            'exibido' => $nomeFornNovo,
            'outras' => $outrasForn,
            'aviso' => $outrasForn > 0 ? 'Outras ' . $outrasForn . ' linha(s) da PO ' . $poForn . ' também passaram para ' . $nomeFornNovo . ' (a mesma PO fica com o mesmo fornecedor).' : '',
        ]);
        exit;
    }

    if ($campo === 'po') {
        $poEditado = $valor !== '' ? $valor : null;
        $stmt = mysqli_prepare($conn, "UPDATE programacao SET po = ? WHERE id = ?");
        mysqli_stmt_bind_param($stmt, 'si', $poEditado, $id);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        echo json_encode(['ok' => true, 'exibido' => $poEditado ?? '']);
        exit;
    }

    if ($campo === 'planta') {
        // Onde o material vai ser recebido. Não afeta estoque: editável sempre.
        $plantaEditada = $valor !== '' ? $valor : null;
        $stmt = mysqli_prepare($conn, "UPDATE programacao SET planta = ? WHERE id = ?");
        mysqli_stmt_bind_param($stmt, 'si', $plantaEditada, $id);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        echo json_encode(['ok' => true, 'exibido' => $plantaEditada ?? '']);
        exit;
    }

    if ($campo === 'processo') {
        $processoEditado = $valor !== '' ? $valor : null;
        $stmt = mysqli_prepare($conn, "UPDATE programacao SET processo = ? WHERE id = ?");
        mysqli_stmt_bind_param($stmt, 'si', $processoEditado, $id);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        echo json_encode(['ok' => true, 'exibido' => $processoEditado ?? '']);
        exit;
    }

    if ($campo === 'data') {
        $dataEditada = parseDataProgramacao($valor);
        if ($dataEditada === null) {
            echo json_encode(['ok' => false, 'erro' => 'Data inválida. Use dd/mm/aaaa.']);
            exit;
        }
        $stmt = mysqli_prepare($conn, "UPDATE programacao SET data = ? WHERE id = ?");
        mysqli_stmt_bind_param($stmt, 'si', $dataEditada, $id);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        echo json_encode(['ok' => true, 'exibido' => (new DateTimeImmutable($dataEditada))->format('d/m/Y')]);
        exit;
    }

    if ($campo === 'data_recebida') {
        // Campo opcional: apagar o valor (deixar em branco) grava NULL.
        if ($valor === '') {
            $stmt = mysqli_prepare($conn, "UPDATE programacao SET data_recebida = NULL WHERE id = ?");
            mysqli_stmt_bind_param($stmt, 'i', $id);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);
            echo json_encode(['ok' => true, 'exibido' => '']);
            exit;
        }
        $dataRecebidaEditada = parseDataProgramacao($valor);
        if ($dataRecebidaEditada === null) {
            echo json_encode(['ok' => false, 'erro' => 'Data inválida. Use dd/mm/aaaa.']);
            exit;
        }
        $stmt = mysqli_prepare($conn, "UPDATE programacao SET data_recebida = ? WHERE id = ?");
        mysqli_stmt_bind_param($stmt, 'si', $dataRecebidaEditada, $id);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        echo json_encode(['ok' => true, 'exibido' => (new DateTimeImmutable($dataRecebidaEditada))->format('d/m/Y')]);
        exit;
    }

    if ($campo === 'moeda') {
        // Texto curto (USD, BRL, EUR...), sempre em maiúsculas. Padrão BRL; a
        // confirmação de entrega no site de Importação substitui pela moeda do processo. Não afeta estoque,
        // então fica editável mesmo com a linha já Atendida (igual ao Preço).
        $moedaEditada = strtoupper($valor);
        if (mb_strlen($moedaEditada) > 10) {
            echo json_encode(['ok' => false, 'erro' => 'Moeda com no máximo 10 caracteres (ex.: USD).']);
            exit;
        }
        $moedaEditada = $moedaEditada !== '' ? $moedaEditada : 'BRL'; // apagou -> volta pro padrão
        $stmt = mysqli_prepare($conn, "UPDATE programacao SET moeda = ? WHERE id = ?");
        mysqli_stmt_bind_param($stmt, 'si', $moedaEditada, $id);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        echo json_encode(['ok' => true, 'exibido' => $moedaEditada ?? '']);
        exit;
    }

    if ($campo === 'preco') {
        // Campo opcional: apagar o valor grava NULL (Total Pedido some/zera na hora).
        if ($valor === '') {
            $stmt = mysqli_prepare($conn, "UPDATE programacao SET preco = NULL WHERE id = ?");
            mysqli_stmt_bind_param($stmt, 'i', $id);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);
            echo json_encode(['ok' => true, 'exibido' => '', 'totalPedido' => '']);
            exit;
        }
        $precoEditado = parseQuantidade($valor);
        if ($precoEditado === null) {
            echo json_encode(['ok' => false, 'erro' => 'Preço inválido.']);
            exit;
        }
        $stmt = mysqli_prepare($conn, "UPDATE programacao SET preco = ? WHERE id = ?");
        mysqli_stmt_bind_param($stmt, 'di', $precoEditado, $id);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        $totalPedidoEditado = $precoEditado * (float) $item['quantidade'];
        echo json_encode([
            'ok' => true,
            'exibido' => number_format($precoEditado, 4, ',', '.'),
            'totalPedido' => number_format($totalPedidoEditado, 2, ',', '.'),
        ]);
        exit;
    }

    if ($campo === 'quantidade_recebida') {
        // Campo opcional: apagar o valor (ou digitar 0) grava NULL — "não recebido".
        // Com 0 gravado, a Evolução/MRP tratavam como "recebido 0" e a entrega sumia.
        if ($valor === '' || (parseQuantidade($valor) !== null && abs((float) parseQuantidade($valor)) < 0.0001)) {
            $stmt = mysqli_prepare($conn, "UPDATE programacao SET quantidade_recebida = NULL WHERE id = ?");
            mysqli_stmt_bind_param($stmt, 'i', $id);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);
            $saldoEditado = 0.0 - (float) $item['quantidade'];
            echo json_encode(['ok' => true, 'exibido' => '', 'saldo' => number_format($saldoEditado, 2, ',', '.')]);
            exit;
        }
        $quantidadeRecebidaEditada = parseQuantidade($valor);
        if ($quantidadeRecebidaEditada === null) {
            echo json_encode(['ok' => false, 'erro' => 'Quantidade recebida inválida.']);
            exit;
        }
        $stmt = mysqli_prepare($conn, "UPDATE programacao SET quantidade_recebida = ? WHERE id = ?");
        mysqli_stmt_bind_param($stmt, 'di', $quantidadeRecebidaEditada, $id);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        $saldoEditado = $quantidadeRecebidaEditada - (float) $item['quantidade'];
        echo json_encode([
            'ok' => true,
            'exibido' => number_format($quantidadeRecebidaEditada, 2, ',', '.'),
            'saldo' => number_format($saldoEditado, 2, ',', '.'),
        ]);
        exit;
    }

    // campo === 'quantidade'
    $quantidadeEditada = parseQuantidade($valor);
    if ($quantidadeEditada === null) {
        echo json_encode(['ok' => false, 'erro' => 'Quantidade inválida.']);
        exit;
    }
    $stmt = mysqli_prepare($conn, "UPDATE programacao SET quantidade = ? WHERE id = ?");
    mysqli_stmt_bind_param($stmt, 'di', $quantidadeEditada, $id);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
    // Quantidade mudou: Total Pedido (preço × quantidade) e Saldo (recebida − quantidade)
    // dependem dela — manda os dois recalculados junto, pro JS atualizar as células na
    // hora sem precisar recarregar a página (mas os dois continuam corretos mesmo sem
    // JS nenhum tratar isso, porque são sempre recalculados do zero a cada carregamento).
    $precoAtualLinha = $item['preco'] !== null ? (float) $item['preco'] : null;
    $quantidadeRecebidaAtualLinha = $item['quantidade_recebida'] !== null ? (float) $item['quantidade_recebida'] : 0.0;
    $totalPedidoRecalc = $precoAtualLinha !== null ? $precoAtualLinha * $quantidadeEditada : null;
    $saldoRecalc = $quantidadeRecebidaAtualLinha - $quantidadeEditada;
    echo json_encode([
        'ok' => true,
        'exibido' => number_format($quantidadeEditada, 2, ',', '.'),
        'totalPedido' => $totalPedidoRecalc !== null ? number_format($totalPedidoRecalc, 2, ',', '.') : '',
        'saldo' => number_format($saldoRecalc, 2, ',', '.'),
    ]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'editar_registro') {
    exigirComprador();
    $idEditar = (int) ($_POST['id'] ?? 0);
    $dataEditada = parseDataProgramacao(trim($_POST['data_editada'] ?? ''));
    $quantidadeEditada = parseQuantidade(trim($_POST['quantidade_editada'] ?? ''));

    $flash = 'erro_dados';
    if ($idEditar > 0 && $dataEditada !== null && $quantidadeEditada !== null) {
        $stmtCheckAtendido = mysqli_prepare($conn, "SELECT atendido FROM programacao WHERE id = ?");
        mysqli_stmt_bind_param($stmtCheckAtendido, 'i', $idEditar);
        mysqli_stmt_execute($stmtCheckAtendido);
        $itemCheck = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtCheckAtendido));
        mysqli_stmt_close($stmtCheckAtendido);

        if ($itemCheck && (int) $itemCheck['atendido'] === 1) {
            $flash = 'erro_atendido';
        } elseif ($itemCheck && bloqueioProducaoLinha($conn, $idEditar) !== null) {
            $flash = 'erro_producao';
        } elseif ($itemCheck) {
            $stmtEditar = mysqli_prepare($conn, "UPDATE programacao SET data = ?, quantidade = ? WHERE id = ?");
            mysqli_stmt_bind_param($stmtEditar, "sdi", $dataEditada, $quantidadeEditada, $idEditar);
            mysqli_stmt_execute($stmtEditar);
            mysqli_stmt_close($stmtEditar);
            $flash = 'editado';
        }
    }

    header('Location: programacao.php?' . http_build_query([
        'pagina'     => $_POST['pagina_atual'] ?? 1,
        'busca'      => $_POST['busca_atual'] ?? '',
        'filtro'     => $_POST['filtro_atual'] ?? '',
        'processo'   => $_POST['processo_atual'] ?? '',
        'fornecedor' => $_POST['fornecedor_atual'] ?? '',
        'mes'        => $_POST['mes_atual'] ?? '',
        'sync'       => $_POST['sync_atual'] ?? '',
        'flash'      => $flash,
    ]) . '#linha-' . $idEditar);
    exit;
}

function h(mixed $valor): string
{
    return htmlspecialchars((string) $valor, ENT_QUOTES, 'UTF-8');
}

$porPagina = 50;
$pagina = isset($_GET['pagina']) ? max(1, (int)$_GET['pagina']) : 1;
$offset = ($pagina - 1) * $porPagina;

$busca  = isset($_GET['busca']) ? trim($_GET['busca']) : '';
// Ao ENTRAR na tela (sem o parâmetro na URL), já abre filtrando só as Pendentes.
// Se o usuário escolher "Todas as situações" ou "Atendido", o parâmetro vem na URL
// (mesmo vazio) e a escolha dele é respeitada.
$filtro = isset($_GET['filtro']) ? trim($_GET['filtro']) : 'pendente'; // '', 'pendente', 'atendido'
$processoFiltro = isset($_GET['processo']) ? trim($_GET['processo']) : '';
$fornecedorFiltro = isset($_GET['fornecedor']) ? trim($_GET['fornecedor']) : '';
// Filtro de mês pela coluna Data (formato AAAA-MM, vindo do <input type="month">)
// Ao entrar, NÃO filtra mês: mostra todos os pendentes, de qualquer data.
// O filtro de mês continua disponível pra quem quiser escolher um.
$mesFiltro = isset($_GET['mes']) ? trim($_GET['mes']) : '';
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $mesFiltro)) {
    $mesFiltro = '';
}
// Filtro "Sincronização": carimbo exato (aaaa-mm-dd hh:mm:ss) de uma sincronização
$syncFiltro = trim((string) ($_GET['sync'] ?? ''));
// Filtro de Período (Lead Time + Transit Time de Parâmetros): firmado | checar | pendente
// (regra em classificarFrozenZone, mrp_calculo.php)
$periodoFiltro = trim((string) ($_GET['periodo'] ?? ''));
if (!in_array($periodoFiltro, ['firmado', 'checar', 'pendente'], true)) {
    $periodoFiltro = '';
}
if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $syncFiltro) || !programacaoTemColunasSync($conn)) {
    $syncFiltro = '';
}
// Últimas sincronizações, pro dropdown (cada linha conta na ÚLTIMA sincronização que a criou/alterou)
$sincronizacoesDisponiveis = [];
if (programacaoTemColunasSync($conn)) {
    $resSyncs = mysqli_query($conn, "
        SELECT sync_em,
               SUM(sync_acao = 'criada') AS criadas,
               SUM(sync_acao = 'atualizada') AS atualizadas,
               SUM(sync_acao = 'completada') AS completadas
        FROM programacao
        WHERE sync_em IS NOT NULL
        GROUP BY sync_em
        ORDER BY sync_em DESC
        LIMIT 20
    ");
    while ($resSyncs && ($ls = mysqli_fetch_assoc($resSyncs))) {
        $sincronizacoesDisponiveis[] = $ls;
    }
}
$editando = isset($_GET['editar']) ? (int) $_GET['editar'] : 0;
$flash = isset($_GET['flash']) ? trim($_GET['flash']) : '';

$flashMap = [
    'inserido'      => ['success', '✅ Programação adicionada com sucesso.'],
    'editado'       => ['success', '✅ Registro atualizado.'],
    'erro_dados'    => ['danger', '❌ Componente, data ou quantidade inválidos.'],
    'erro_sem_planta_manual' => ['danger', '❌ Planta obrigatória: informe onde o material vai ser recebido (ex.: 2401). Nada foi incluído.'],
    'erro_producao' => ['warning', '🔒 Seu acesso é Produção: só pode alterar linhas que você importou ou incluiu. Peça a um Comprador ou Administrador.'],
    'erro_producao_lote' => ['warning', '🔒 Seu acesso é Produção: esse Processo/PO tem ' . (int) ($_GET['lote_qtd'] ?? 0) . ' linha(s) de outro usuário (ou sem autor) — nada foi alterado. Peça a um Comprador ou Administrador.'],
    'erro_producao_sinc' => ['warning', '🔒 Seu acesso é Produção: a sincronização com Processos mexe em linhas de todos — só Comprador ou Administrador podem rodar.'],
    'erro_reabrir_lote' => ['warning', '🔒 Reabrir (voltar para Pendente) não é permitido — linhas Atendidas ficam como estão.'],
    'erro_reabrir'  => ['warning', '🔒 Linha Atendida (finalizada) não pode ser reaberta — fica como está.'],
    'erro_comprador_bom' => ['warning', mensagemCompradorBom()],
    'somado'        => ['success', '➕ Já existia uma linha pendente desse componente na mesma data (mesmo Processo/PO e planta) — a quantidade foi SOMADA nela.'],
    'erro_data_retroativa' => ['danger', '❌ Data retroativa: a data da programação não pode ser anterior a hoje (só Administrador pode lançar retroativo). Nada foi incluído.'],
    'erro_linha_existente' => ['warning', '⚠️ Já existe uma linha pendente desse componente com esse Processo/PO: <strong>' . htmlspecialchars((string) ($_GET['ja_txt'] ?? ''), ENT_QUOTES, 'UTF-8') . '</strong>. Nada foi incluído — edite a linha existente (duplo clique na quantidade ou na data). <a class="alert-link" href="programacao.php?filtro=&ids=' . (int) ($_GET['ja_id'] ?? 0) . '">Ver a linha</a>'],
    'erro_numero_existente' => ['danger', '❌ Pedido com número já existente: <strong>' . htmlspecialchars((string) ($_GET['num_rep'] ?? ''), ENT_QUOTES, 'UTF-8') . '</strong> já foi usado como PO/Processo e está finalizado (todas as linhas Atendidas). Use outro número — nada foi incluído.'],
    'erro_atendido' => ['warning', '🔒 Esse item já está Atendido (finalizado) e não pode ser editado.'],
    'lote_atendido' => ['success', '✅ ' . (int) ($_GET['lote_qtd'] ?? 0) . ' linha(s) marcada(s) como Atendido (somadas no estoque pela Quantidade Recebida).'],
    'lote_assumido' => ['success', '✅ ' . (int) ($_GET['lote_qtd'] ?? 0) . ' linha(s) de ' . htmlspecialchars((string) ($_GET['lote_data'] ?? ''), ENT_QUOTES, 'UTF-8') . ' com a quantidade e a data assumidas (Quantidade Recebida = Quantidade, Data Recebida = Data) e marcada(s) como Atendido.'],
    'lote_pendente' => ['success', '✅ ' . (int) ($_GET['lote_qtd'] ?? 0) . ' linha(s) reaberta(s) como Pendente (entradas de estoque removidas).'],
    'lote_data'     => ['success', '✅ Data alterada em ' . (int) ($_GET['lote_qtd'] ?? 0) . ' linha(s) pendente(s).'],
    'lote_bloqueado' => ['success', '⛔ ' . (int) ($_GET['lote_qtd'] ?? 0) . ' linha(s) Bloqueada(s) — não aparecem mais na Evolução geral nem no Detalhe do componente (o Planejamento continua considerando).'],
    'lote_liberado' => ['success', '✅ ' . (int) ($_GET['lote_qtd'] ?? 0) . ' linha(s) Liberada(s) — voltam a aparecer na Evolução geral e no Detalhe do componente.'],
    'lote_excluido' => ['success', '🗑️ ' . (int) ($_GET['lote_qtd'] ?? 0) . ' linha(s) excluída(s) (e as entradas de estoque geradas por elas removidas).'],
    'lote_data_invalida' => ['danger', '❌ Data inválida. Use dd/mm/aaaa.'],
    'erro_sem_qtd_recebida' => ['warning', '⚠️ Preencha a Quantidade Recebida desta linha (duplo clique na coluna) antes de marcar como Atendido.'],
    'lote_sem_qtd_recebida' => ['warning', '⚠️ ' . (int) ($_GET['lote_qtd'] ?? 0) . ' linha(s) desse Processo/PO estão sem Quantidade Recebida. Preencha antes de marcar como Atendido (ou use "Assumir quantidade → Atendido") — nada foi baixado.'],
    'erro_sem_planta' => ['warning', '⚠️ Preencha a Planta desta linha antes de marcar como Atendido — sem planta a quantidade não vai para o estoque.'],
    'lote_sem_planta' => ['warning', '⚠️ ' . (int) ($_GET['lote_qtd'] ?? 0) . ' linha(s) desse Processo/PO estão sem Planta. Preencha a Planta antes de marcar como Atendido — nada foi enviado ao estoque.'],
    'lote_nada'     => ['warning', '⚠️ Nenhuma linha pra alterar — confira se o Processo/PO foi digitado exatamente igual, ou se as linhas já estão nessa situação.'],
    'lote_erro'     => ['danger', '❌ Não foi possível alterar a situação em lote. Informe o Processo/PO e a situação.'],
    'sinc_ok'       => [
        (trim((string) ($_GET['sinc_semdata'] ?? '')) !== '' || trim((string) ($_GET['sinc_sempo'] ?? '')) !== '' || trim((string) ($_GET['sinc_conf'] ?? '')) !== '' || trim((string) ($_GET['sinc_podif'] ?? '')) !== '') ? 'warning' : 'success',
        '🔄 Sincronização com os Processos: ' . (int) ($_GET['sinc_criadas'] ?? 0) . ' linha(s) criada(s), '
            . (int) ($_GET['sinc_compl'] ?? 0) . ' completada(s) com processo/PO, '
            . (int) ($_GET['sinc_exist'] ?? 0) . ' atualizada(s) com mudança (quantidade, preço, moeda ou planta), '
            . (int) ($_GET['sinc_semmud'] ?? 0) . ' já existiam sem nenhuma mudança.'
            . ((int) ($_GET['sinc_rem'] ?? 0) > 0
                ? ' 🗑️ ' . (int) $_GET['sinc_rem'] . ' removida(s) por não estarem mais no processo ou por processo cancelado: <strong>' . htmlspecialchars((string) ($_GET['sinc_rem_lista'] ?? ''), ENT_QUOTES, 'UTF-8') . '</strong>.'
                : '')
            . ((int) ($_GET['sinc_cons'] ?? 0) > 0
                ? ' 🧹 ' . (int) $_GET['sinc_cons'] . ' linha(s) duplicada(s) excluída(s) — mesmo componente no mesmo processo com outra PO, ou com PO/processo em branco (fica uma linha só por processo + componente): <strong>' . htmlspecialchars((string) ($_GET['sinc_cons_lista'] ?? ''), ENT_QUOTES, 'UTF-8') . '</strong>.'
                : '')
            . (trim((string) ($_GET['sinc_em'] ?? '')) !== ''
                ? ' <a class="alert-link" href="programacao.php?filtro=&mes=&sync=' . htmlspecialchars(urlencode((string) $_GET['sinc_em']), ENT_QUOTES, 'UTF-8') . '">Ver tudo desta sincronização</a> •'
                : '')
            . (trim((string) ($_GET['sinc_ids_c'] ?? '')) !== ''
                ? ' <a class="alert-link" href="programacao.php?filtro=todos&ids=' . htmlspecialchars(urlencode((string) $_GET['sinc_ids_c']), ENT_QUOTES, 'UTF-8') . '">Ver as criadas</a>'
                : '')
            . (trim((string) ($_GET['sinc_ids_u'] ?? '')) !== ''
                ? ' • <a class="alert-link" href="programacao.php?filtro=todos&ids=' . htmlspecialchars(urlencode((string) $_GET['sinc_ids_u']), ENT_QUOTES, 'UTF-8') . '">Ver as completadas</a>'
                : '')
            . (trim((string) ($_GET['sinc_ids_a'] ?? '')) !== ''
                ? ' • <a class="alert-link" href="programacao.php?filtro=todos&ids=' . htmlspecialchars(urlencode((string) $_GET['sinc_ids_a']), ENT_QUOTES, 'UTF-8') . '">Ver as atualizadas</a>'
                : '')
            . (trim((string) ($_GET['sinc_sempo'] ?? '')) !== ''
                ? '<br>⚠️ Ficaram de fora por não ter PO no processo: <strong>' . htmlspecialchars((string) $_GET['sinc_sempo'], ENT_QUOTES, 'UTF-8') . '</strong> — preencha o PO em Processos e sincronize de novo.'
                : '')
            . (trim((string) ($_GET['sinc_podif'] ?? '')) !== ''
                ? '<br>⚠️ <strong>Mesmo processo com PO diferente, já Atendida</strong> (não foi excluída porque já entrou no estoque — resolver à mão): <strong>' . htmlspecialchars((string) $_GET['sinc_podif'], ENT_QUOTES, 'UTF-8') . '</strong>.'
                : '')
            . (trim((string) ($_GET['sinc_conf'] ?? '')) !== ''
                ? '<br>⚠️ <strong>Resolver à mão:</strong> linha(s) <strong>Atendida(s)</strong> sobrando no mesmo processo (PO ou processo em branco) ou de processo cancelado — não foram excluídas porque já entraram no estoque: <strong>' . htmlspecialchars((string) $_GET['sinc_conf'], ENT_QUOTES, 'UTF-8') . '</strong>.'
                : '')
            . (trim((string) ($_GET['sinc_semdata'] ?? '')) !== ''
                ? '<br>⚠️ Ficaram de fora por não ter ETA prevista no Follow: <strong>' . htmlspecialchars((string) $_GET['sinc_semdata'], ENT_QUOTES, 'UTF-8') . '</strong> — preencha a data prevista no Follow e sincronize de novo.'
                : ''),
    ],
    'planej_ok'     => [
        (int) ($_GET['pl_sp'] ?? 0) > 0 ? 'warning' : 'success',
        '✅ Planejamento de Compras: ' . (int) ($_GET['pl_n'] ?? 0) . ' linha(s) criada(s)'
            . ((int) ($_GET['pl_dup'] ?? 0) > 0 ? ' e ' . (int) $_GET['pl_dup'] . ' que já existia(m) (mesmo componente e data)' : '')
            . '. <strong>Preencha a PO</strong> com duplo clique na coluna PO.'
            . ((int) ($_GET['pl_sp'] ?? 0) > 0 ? '<br>⚠️ ' . (int) $_GET['pl_sp'] . ' ficou(aram) de fora por não ter uma planta única — inclua por "Nova programação" informando a planta.' : ''),
    ],
    'sinc_erro'     => ['danger', '❌ Não foi possível sincronizar com os Processos (conexão com o banco de importação). Tente de novo.'],
];

// Lista de componentes existentes na BOM, pra sugerir no campo de entrada manual
$componentesDisponiveis = [];
$resComp = mysqli_query($conn, "SELECT DISTINCT TRIM(codigo_componente) AS codigo FROM bomnova WHERE codigo_componente IS NOT NULL AND TRIM(codigo_componente) <> '' ORDER BY codigo");
if ($resComp) {
    while ($linhaComp = mysqli_fetch_assoc($resComp)) {
        $componentesDisponiveis[] = $linhaComp['codigo'];
    }
}

// Lista de processos existentes na programação, pro filtro
$processosDisponiveis = [];
$resProc = mysqli_query($conn, "
    SELECT DISTINCT valor AS processo FROM (
        SELECT TRIM(processo) AS valor FROM programacao WHERE processo IS NOT NULL AND TRIM(processo) <> ''
        UNION
        SELECT TRIM(po) AS valor FROM programacao WHERE po IS NOT NULL AND TRIM(po) <> ''
    ) t ORDER BY valor
");
if ($resProc) {
    while ($linhaProc = mysqli_fetch_assoc($resProc)) {
        $processosDisponiveis[] = $linhaProc['processo'];
    }
}

// Lista de fornecedores existentes na BOM, pro filtro
$fornecedoresDisponiveis = [];
$resForn = mysqli_query($conn, "SELECT DISTINCT TRIM(fornecedor) AS fornecedor FROM bomnova WHERE fornecedor IS NOT NULL AND TRIM(fornecedor) <> '' ORDER BY fornecedor");
if ($resForn) {
    while ($linhaForn = mysqli_fetch_assoc($resForn)) {
        $fornecedoresDisponiveis[] = $linhaForn['fornecedor'];
    }
}

// ---------- Fornecedor da linha (coluna fornecedor_sap) ----------
// O PEDIDO define o fornecedor (é ele que o Portal do Fornecedor usa). A cada
// carregamento, as linhas PENDENTES ainda sem fornecedor são preenchidas sozinhas:
//   1) mesma PO de uma linha que já tem fornecedor → o mesmo fornecedor;
//   2) componente com UM fornecedor só na BOM, cadastrado (Nome na BOM) → ele.
// Com 2+ fornecedores na BOM (ex.: "GRAMPA, MASTERKRAFT") fica em branco: escolher na lista.
$temFornecedorSap = tabelaTemColunaMrp($conn, 'programacao', 'fornecedor_sap');
// Fornecedores alternativos (fornecedores_alternativos.php): componente com alternativo
// não é preenchido sozinho — o pedido escolhe entre o da BOM e os alternativos.
$temFornAlt = tabelaTemColunaMrp($conn, 'componente_fornecedor_alt', 'fornecedor_sap');
$qtdEscolherFornecedor = 0;
// Roda no máximo a cada 5 minutos (e sempre depois de importar CSV): são UPDATEs na
// tabela inteira e pesam no servidor se rodarem a cada clique.
$arqAutoForn = sys_get_temp_dir() . '/mrp_auto_fornecedor.txt';
$rodarAutoForn = $_SERVER['REQUEST_METHOD'] === 'POST' || !is_file($arqAutoForn) || (time() - (int) @filemtime($arqAutoForn)) > 300;
if ($temFornecedorSap && $rodarAutoForn) {
    @touch($arqAutoForn);
    try {
        mysqli_query($conn, "
            UPDATE programacao p
            JOIN (SELECT TRIM(po) AS po, MAX(TRIM(fornecedor_sap)) AS f
                  FROM programacao
                  WHERE TRIM(COALESCE(po, '')) <> '' AND TRIM(COALESCE(fornecedor_sap, '')) <> ''
                  GROUP BY TRIM(po)
                  HAVING COUNT(DISTINCT TRIM(fornecedor_sap)) = 1) x ON x.po = TRIM(p.po)
            SET p.fornecedor_sap = x.f
            WHERE TRIM(COALESCE(p.fornecedor_sap, '')) = '' AND COALESCE(p.atendido, 0) = 0
        ");
        mysqli_query($conn, "
            UPDATE programacao p
            JOIN (SELECT bu.c, MAX(TRIM(f.sap)) AS sap
                  FROM (SELECT TRIM(codigo_componente) AS c, MAX(UPPER(TRIM(fornecedor))) AS nome
                        FROM bomnova
                        WHERE fornecedor IS NOT NULL AND TRIM(fornecedor) <> ''" . ($temFornAlt ? " AND TRIM(codigo_componente) NOT IN (SELECT TRIM(codigo_componente) FROM componente_fornecedor_alt)" : "") . "
                        GROUP BY TRIM(codigo_componente)
                        HAVING COUNT(DISTINCT UPPER(TRIM(fornecedor))) = 1) bu
                  JOIN fornecedores f ON UPPER(TRIM(f.nome_bom)) = bu.nome AND TRIM(COALESCE(f.sap, '')) <> ''
                  GROUP BY bu.c
                  HAVING COUNT(DISTINCT TRIM(f.sap)) = 1) x ON x.c = TRIM(p.codigo_componente)
            SET p.fornecedor_sap = x.sap
            WHERE TRIM(COALESCE(p.fornecedor_sap, '')) = '' AND COALESCE(p.atendido, 0) = 0
        ");
    } catch (Throwable $erroAutoForn) {
        error_log('Programação: preenchimento automático do fornecedor: ' . $erroAutoForn->getMessage());
    }
    try {
        $resEscolher = mysqli_query($conn, "SELECT COUNT(*) AS n FROM programacao WHERE COALESCE(atendido, 0) = 0 AND TRIM(COALESCE(po, '')) <> '' AND TRIM(COALESCE(processo, '')) = '' AND TRIM(COALESCE(fornecedor_sap, '')) = ''");
        $qtdEscolherFornecedor = (int) (mysqli_fetch_assoc($resEscolher)['n'] ?? 0);
    } catch (Throwable $e) {
        $qtdEscolherFornecedor = 0;
    }
}

// Lista do filtro de fornecedor: cada nome separado (célula antiga "A, B" vira A e B),
// mais os fornecedores alternativos e os que já estão nos pedidos (pelo Nome na BOM).
$nomesFiltroForn = [];
foreach ($fornecedoresDisponiveis as $fdisp) {
    foreach (preg_split('/\s*[,;]\s*/u', (string) $fdisp) as $nomeFd) {
        $nomeFd = trim($nomeFd);
        if ($nomeFd !== '') { $nomesFiltroForn[mb_strtoupper($nomeFd, 'UTF-8')] = $nomeFd; }
    }
}
if ($temFornecedorSap) {
    try {
        $resNomesPed = mysqli_query($conn, "
            SELECT DISTINCT TRIM(f.nome_bom) AS n FROM fornecedores f
            WHERE TRIM(COALESCE(f.nome_bom, '')) <> ''
              AND (TRIM(f.sap) IN (SELECT TRIM(fornecedor_sap) FROM programacao WHERE TRIM(COALESCE(fornecedor_sap, '')) <> '')"
              . ($temFornAlt ? " OR TRIM(f.sap) IN (SELECT TRIM(fornecedor_sap) FROM componente_fornecedor_alt)" : '') . ")
        ");
        while ($resNomesPed && ($np = mysqli_fetch_assoc($resNomesPed))) {
            $nomesFiltroForn[mb_strtoupper((string) $np['n'], 'UTF-8')] = (string) $np['n'];
        }
    } catch (Throwable $e) {
        // segue só com os nomes da BOM
    }
}
ksort($nomesFiltroForn);
$fornecedoresDisponiveis = array_values($nomesFiltroForn);

$condicoes = [];
$params = [];
$tipos = '';

// Filtro por lista de ids (links "Ver as criadas/completadas" da sincronização).
$idsFiltro = array_values(array_unique(array_filter(array_map('intval', explode(',', (string) ($_GET['ids'] ?? ''))), fn($i) => $i > 0)));
if (!empty($idsFiltro)) {
    $condicoes[] = 'p.id IN (' . implode(',', $idsFiltro) . ')'; // só inteiros — seguro
    $porPagina = 500; // mostra tudo numa página só
}

// Busca LIVRE — procura em qualquer coluna: componente, PO, processo, planta, moeda,
// data (dd/mm/aaaa), comprador (quem incluiu ou o da BOM), descrição, PN e fornecedor
// (da BOM). Vários termos separados por ; , ou quebra de linha (ex.: "12058499; 12058500",
// ou colado de uma coluna do Excel) — mostra o que bate com QUALQUER um. Espaço faz
// parte do termo (ex.: "CIE JARDIM"). Não diferencia maiúsculas de minúsculas.
if ($busca !== '') {
    $termosBusca = array_values(array_unique(array_filter(array_map('trim', preg_split('/[;,\r\n]+/', $busca)), fn($t) => $t !== '')));
    if (!empty($termosBusca)) {
        $camposProg = ["p.codigo_componente", "p.po", "p.processo", "p.planta", "p.moeda", "DATE_FORMAT(p.data, '%d/%m/%Y')"];
        if (programacaoTemCriadoPor($conn)) { $camposProg[] = 'p.criado_por'; }
        if ($temFornecedorSap) {
            $camposProg[] = 'p.fornecedor_sap';
            $camposProg[] = '(SELECT MAX(fz.company) FROM fornecedores fz WHERE TRIM(fz.sap) = TRIM(p.fornecedor_sap))';
        }
        $camposBom = [];
        foreach (['descricao', 'pn', 'fornecedor', 'comprador'] as $colBomBusca) {
            if (tabelaTemColunaMrp($conn, 'bomnova', $colBomBusca)) { $camposBom[] = 'bb.' . $colBomBusca; }
        }
        $partesTermo = [];
        foreach ($termosBusca as $termo) {
            $ors = [];
            foreach ($camposProg as $campoBusca) {
                $ors[] = "UPPER(COALESCE($campoBusca, '')) LIKE UPPER(?)";
                $params[] = "%$termo%";
                $tipos .= 's';
            }
            if ($camposBom) {
                $ors[] = "EXISTS (SELECT 1 FROM bomnova bb WHERE TRIM(bb.codigo_componente) = TRIM(p.codigo_componente) AND ("
                    . implode(' OR ', array_map(fn($c) => "UPPER(COALESCE($c, '')) LIKE UPPER(?)", $camposBom)) . "))";
                foreach ($camposBom as $c) {
                    $params[] = "%$termo%";
                    $tipos .= 's';
                }
            }
            $partesTermo[] = '(' . implode(' OR ', $ors) . ')';
        }
        $condicoes[] = '(' . implode(' OR ', $partesTermo) . ')';
    }
}

if ($filtro === 'pendente') {
    $condicoes[] = "(p.atendido = 0 OR p.atendido IS NULL)";
} elseif ($filtro === 'atendido') {
    $condicoes[] = "p.atendido = 1";
}
// ('parcial' saiu do filtro: link antigo com filtro=parcial mostra todas as situações)

if ($processoFiltro !== '') {
    // Caixa de texto: aceita parte do código (ex.: "Y26A" ou "001"), sem diferenciar
    // maiúscula/minúscula (o banco compara letra a letra: "y27s1cp09" não achava "Y27S1CP09")
    $condicoes[] = "(UPPER(TRIM(p.processo)) LIKE ? OR UPPER(TRIM(p.po)) LIKE ?)";
    $params[] = '%' . mb_strtoupper($processoFiltro, 'UTF-8') . '%';
    $params[] = '%' . mb_strtoupper($processoFiltro, 'UTF-8') . '%';
    $tipos .= 'ss';
}

if ($periodoFiltro !== '') {
    // Mesma regra da coluna Período (classificarFrozenZone em mrp_calculo.php): só linhas
    // pendentes de componente com Lead Time e Transit Time em Parâmetros.
    // Começa a produzir = chegada − TT − LT (BASE = LT + TT dias):
    //   firmado  = já começou a produzir (chegada até hoje + BASE)
    //   checar   = do início do Checar (30 dias antes de produzir) até começar a produzir
    //   pendente = antes do Checar
    $antesChecar = (int) MRP_DIAS_CHECAR_ANTES_PRODUCAO;
    // Janela de N dias corridos contando o 1º dia (ex.: 5 dias = 21/12 a 25/12)
    $fimChecar = $antesChecar - max(0, (int) MRP_DIAS_JANELA_CHECAR - 1);
    $exprBase = "(pcf.frozen_zone_dias + pcf.transit_time_dias)";
    $condPeriodo = [
        'firmado'  => "p.data <= DATE_ADD(?, INTERVAL $exprBase DAY)",
        'checar'   => "p.data > DATE_ADD(?, INTERVAL $exprBase DAY) AND p.data <= DATE_ADD(?, INTERVAL $exprBase + $antesChecar DAY)",
        'pendente' => "p.data > DATE_ADD(?, INTERVAL $exprBase + $antesChecar DAY)",
    ][$periodoFiltro];
    $condicoes[] = "COALESCE(p.atendido, 0) = 0 AND EXISTS (SELECT 1 FROM parametros_compra pcf WHERE TRIM(pcf.codigo_componente) = TRIM(p.codigo_componente) AND pcf.frozen_zone_dias IS NOT NULL AND pcf.transit_time_dias IS NOT NULL AND $condPeriodo)";
    $hojeFiltroPeriodo = (new DateTimeImmutable('today'))->format('Y-m-d');
    $qtdDatas = ['firmado' => 1, 'checar' => 2, 'pendente' => 1][$periodoFiltro];
    for ($iPer = 0; $iPer < $qtdDatas; $iPer++) {
        $params[] = $hojeFiltroPeriodo;
        $tipos .= 's';
    }
}

if ($syncFiltro !== '') {
    $condicoes[] = "p.sync_em = ?";
    $params[] = $syncFiltro;
    $tipos .= 's';
    $porPagina = 500; // mostra tudo numa página só
}

if ($fornecedorFiltro === '__escolher__') {
    // Pendentes com PO e sem fornecedor definido no pedido
    if ($temFornecedorSap) {
        // (sem Processo: linha de importação não usa o Portal)
        $condicoes[] = "COALESCE(p.atendido, 0) = 0 AND TRIM(COALESCE(p.po, '')) <> '' AND TRIM(COALESCE(p.processo, '')) = '' AND TRIM(COALESCE(p.fornecedor_sap, '')) = ''";
    }
} elseif ($fornecedorFiltro !== '' && $temFornecedorSap) {
    // Pelo fornecedor do PEDIDO (quem tem esse Nome na BOM no cadastro); linha ainda sem
    // fornecedor: pela BOM (aceita célula antiga "A, B")
    $condicoes[] = "(TRIM(COALESCE(p.fornecedor_sap, '')) IN (SELECT TRIM(fz.sap) FROM fornecedores fz WHERE UPPER(TRIM(fz.nome_bom)) = UPPER(?))
        OR (TRIM(COALESCE(p.fornecedor_sap, '')) = '' AND EXISTS (SELECT 1 FROM bomnova b2 WHERE TRIM(b2.codigo_componente) = TRIM(p.codigo_componente)
            AND CONCAT(',', REPLACE(REPLACE(UPPER(b2.fornecedor), ' ', ''), ';', ','), ',') LIKE CONCAT('%,', REPLACE(UPPER(?), ' ', ''), ',%'))))";
    $params[] = $fornecedorFiltro;
    $params[] = $fornecedorFiltro;
    $tipos .= 'ss';
} elseif ($fornecedorFiltro !== '') {
    $condicoes[] = "EXISTS (SELECT 1 FROM bomnova b2 WHERE TRIM(b2.codigo_componente) = TRIM(p.codigo_componente) AND TRIM(b2.fornecedor) = ?)";
    $params[] = $fornecedorFiltro;
    $tipos .= 's';
}

if ($mesFiltro !== '') {
    $inicioMes = $mesFiltro . '-01';
    $inicioProximoMes = date('Y-m-d', strtotime($inicioMes . ' +1 month'));
    // Só o mês escolhido, em qualquer situação (pra ver os atrasados, é só limpar o mês).
    $condicoes[] = "p.data >= ? AND p.data < ?";
    $params[] = $inicioMes;
    $params[] = $inicioProximoMes;
    $tipos .= 'ss';
}

$where = $condicoes ? ('WHERE ' . implode(' AND ', $condicoes)) : '';

// Comprador de cada componente, direto da BOM (coluna comprador). Se o componente
// tiver mais de um comprador na BOM, mostra todos separados por vírgula.
function compradoresBomProgramacao(mysqli $conn): array
{
    $mapa = [];
    try {
        $res = mysqli_query($conn, "
            SELECT TRIM(codigo_componente) AS c,
                   GROUP_CONCAT(DISTINCT NULLIF(TRIM(comprador), '') ORDER BY TRIM(comprador) SEPARATOR ', ') AS comprador
            FROM bomnova
            WHERE codigo_componente IS NOT NULL AND TRIM(codigo_componente) <> ''
            GROUP BY TRIM(codigo_componente)
        ");
        while ($res && ($l = mysqli_fetch_assoc($res))) {
            $mapa[$l['c']] = (string) ($l['comprador'] ?? '');
        }
    } catch (Throwable $e) {
        // coluna comprador ainda não existe na BOM: fica tudo em branco
    }
    return $mapa;
}
$compradoresBom = compradoresBomProgramacao($conn);

$sqlTotal = "SELECT COUNT(*) AS total FROM programacao p $where";
if (!empty($params)) {
    $stmtTotal = mysqli_prepare($conn, $sqlTotal);
    mysqli_stmt_bind_param($stmtTotal, $tipos, ...$params);
    mysqli_stmt_execute($stmtTotal);
    $resultTotal = mysqli_stmt_get_result($stmtTotal);
} else {
    $resultTotal = mysqli_query($conn, $sqlTotal);
}
$total = mysqli_fetch_assoc($resultTotal)['total'];
$totalPaginas = max(1, ceil($total / $porPagina));

$sqlSoma = "SELECT SUM(COALESCE(CAST(p.quantidade AS DECIMAL(18,4)), 0)) AS soma FROM programacao p $where";
if (!empty($params)) {
    $stmtSoma = mysqli_prepare($conn, $sqlSoma);
    mysqli_stmt_bind_param($stmtSoma, $tipos, ...$params);
    mysqli_stmt_execute($stmtSoma);
    $resultSoma = mysqli_stmt_get_result($stmtSoma);
} else {
    $resultSoma = mysqli_query($conn, $sqlSoma);
}
$somaProgramacao = (float) (mysqli_fetch_assoc($resultSoma)['soma'] ?? 0);

// Exportação CSV: traz TODOS os registros filtrados

// Ordem da lista: por DATA (da mais antiga/próxima até o futuro). Na MESMA data, as
// linhas do mesmo pedido ficam juntas: PO (sem PO, o Processo), depois componente.
$chavePedidoSql = "COALESCE(NULLIF(UPPER(TRIM(p.po)), ''), NULLIF(UPPER(TRIM(p.processo)), ''), '~')";
$colOrdemPedido = "$chavePedidoSql AS ordem_pedido_chave";
$ordemPedido = "p.data, ordem_pedido_chave, p.codigo_componente, p.id";

if (($_GET['exportar'] ?? '') === 'csv') {
    $sqlExport = "SELECT $colOrdemPedido, p.codigo_componente, p.po, p.processo, p.planta, p.data, p.quantidade, p.importado, p.atendido,
                         p.preco, p.moeda, p.data_recebida, p.quantidade_recebida, bg.pn,
                         " . (programacaoTemCriadoPor($conn) ? "p.criado_por" : "NULL AS criado_por") . "
                  FROM programacao p
                  LEFT JOIN (
                      SELECT TRIM(codigo_componente) AS codigo_componente,
                             MAX(COALESCE(NULLIF(TRIM(pn), ''), '')) AS pn
                      FROM bomnova
                      GROUP BY TRIM(codigo_componente)
                  ) bg ON bg.codigo_componente = TRIM(p.codigo_componente)
                  $where ORDER BY $ordemPedido";
    if (!empty($params)) {
        $stmtExport = mysqli_prepare($conn, $sqlExport);
        mysqli_stmt_bind_param($stmtExport, $tipos, ...$params);
        mysqli_stmt_execute($stmtExport);
        $resultExport = mysqli_stmt_get_result($stmtExport);
    } else {
        $resultExport = mysqli_query($conn, $sqlExport);
    }
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="programacao-' . date('Y-m-d-His') . '.csv"');
    echo "\xEF\xBB\xBF";
    $saida = fopen('php://output', 'w');
    fputcsv($saida, ['Componente', 'PN', 'PO', 'Processo', 'Planta', 'Preço', 'Moeda', 'Data', 'Quantidade', 'Importado', 'Total Pedido', 'Comprador', 'Data Recebida', 'Quantidade Recebida', 'Saldo', 'Atendido'], ';', '"', '');
    while ($linha = mysqli_fetch_assoc($resultExport)) {
        $data = $linha['data'] ? (new DateTimeImmutable($linha['data']))->format('d/m/Y') : '';
        $dataRecebidaExportada = $linha['data_recebida'] ? (new DateTimeImmutable($linha['data_recebida']))->format('d/m/Y') : '';

        $quantidadeExportada = number_format((float) $linha['quantidade'], 0, ',', '');

        $importadoExportado = $linha['importado'] !== null
            ? number_format((float) $linha['importado'], 0, ',', '')
            : '';

        $precoExportado = $linha['preco'] !== null ? number_format((float) $linha['preco'], 4, ',', '') : '';
        $quantidadeRecebidaExportada = $linha['quantidade_recebida'] !== null
            ? number_format((float) $linha['quantidade_recebida'], 0, ',', '')
            : '';
        $totalPedidoExportado = $linha['preco'] !== null
            ? number_format((float) $linha['preco'] * (float) $linha['quantidade'], 2, ',', '')
            : '';
        $saldoExportado = number_format(
            ($linha['quantidade_recebida'] !== null ? (float) $linha['quantidade_recebida'] : 0.0) - (float) $linha['quantidade'],
            0, ',', ''
        );

        fputcsv(
            $saida,
            [
                $linha['codigo_componente'], $linha['pn'] ?? '', $linha['po'] ?? '', $linha['processo'] ?? '', $linha['planta'] ?? '', $precoExportado, $linha['moeda'] ?? '', $data,
                $quantidadeExportada, $importadoExportado, $totalPedidoExportado,
                trim((string) ($linha['criado_por'] ?? '')) !== '' ? trim((string) $linha['criado_por']) : ($compradoresBom[trim((string) $linha['codigo_componente'])] ?? ''), $dataRecebidaExportada,
                $quantidadeRecebidaExportada, $saldoExportado, ((int) ($linha['atendido'] ?? 0) === 1) ? 'Sim' : 'Não',
            ],
            ';',
            '"',
            ''
        );
    }
    fclose($saida);
    exit;
}

$sql = "SELECT $colOrdemPedido, p.id, p.codigo_componente, p.po, p.processo, p.planta, p.data, p.quantidade, p.importado, p.atendido, COALESCE(p.bloqueado, 0) AS bloqueado,
               p.preco, p.moeda, p.data_recebida, p.quantidade_recebida,
               " . (programacaoTemColunasSync($conn) ? "p.origem, p.sync_em, p.sync_acao" : "NULL AS origem, NULL AS sync_em, NULL AS sync_acao") . ",
               " . (programacaoTemCriadoPor($conn) ? "p.criado_por" : "NULL AS criado_por") . ",
               " . ($temFornecedorSap ? "TRIM(COALESCE(p.fornecedor_sap, '')) AS fornecedor_sap" : "'' AS fornecedor_sap") . ",
               bg.descricao, bg.fornecedores, bg.pn
        FROM programacao p
        LEFT JOIN (
            SELECT TRIM(codigo_componente) AS codigo_componente,
                   COALESCE(MAX(CASE WHEN mrp IS NULL OR UPPER(TRIM(mrp)) <> 'N' THEN NULLIF(TRIM(descricao), '') END), MAX(NULLIF(TRIM(descricao), '')), '') AS descricao,
                   MAX(COALESCE(NULLIF(TRIM(pn), ''), '')) AS pn,
                   GROUP_CONCAT(DISTINCT NULLIF(TRIM(fornecedor), '') ORDER BY TRIM(fornecedor) SEPARATOR ', ') AS fornecedores
            FROM bomnova
            GROUP BY TRIM(codigo_componente)
        ) bg ON bg.codigo_componente = TRIM(p.codigo_componente)
        $where
        ORDER BY $ordemPedido
        LIMIT ? OFFSET ?";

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

// Fornecedores possíveis de cada componente da página: nomes da BOM (vários na mesma
// célula separados por vírgula ou ponto e vírgula) ligados ao cadastro pelo Nome na BOM.
$fornecedoresCadastro = [];          // sap => nome (company)
$opcoesFornecedor = [];              // componente => [sap => nome]
$nomesSemCadastroFornecedor = [];    // componente => [nome da BOM sem cadastro => true]
if ($temFornecedorSap && !empty($rows)) {
    $sapPorNomeBom = [];
    $resFc = mysqli_query($conn, "SELECT TRIM(sap) AS sap, TRIM(COALESCE(company, '')) AS company, UPPER(TRIM(COALESCE(nome_bom, ''))) AS nome FROM fornecedores WHERE sap IS NOT NULL AND TRIM(sap) <> '' ORDER BY TRIM(COALESCE(company, '')), TRIM(sap)");
    while ($resFc && ($fc = mysqli_fetch_assoc($resFc))) {
        $fornecedoresCadastro[$fc['sap']] = $fc['company'] !== '' ? $fc['company'] : $fc['sap'];
        if ($fc['nome'] !== '') {
            $sapPorNomeBom[$fc['nome']][] = $fc['sap'];
        }
    }
    $codigosForn = array_values(array_unique(array_filter(array_map(fn($r) => trim((string) ($r['codigo_componente'] ?? '')), $rows))));
    if (!empty($codigosForn)) {
        $phForn = implode(',', array_fill(0, count($codigosForn), '?'));
        $stmtForn = mysqli_prepare($conn, "SELECT DISTINCT TRIM(codigo_componente) AS c, TRIM(fornecedor) AS f FROM bomnova WHERE TRIM(codigo_componente) IN ($phForn) AND fornecedor IS NOT NULL AND TRIM(fornecedor) <> ''");
        mysqli_stmt_bind_param($stmtForn, str_repeat('s', count($codigosForn)), ...$codigosForn);
        mysqli_stmt_execute($stmtForn);
        foreach (mysqli_fetch_all(mysqli_stmt_get_result($stmtForn), MYSQLI_ASSOC) as $bf) {
            foreach (preg_split('/\s*[,;]\s*/u', (string) $bf['f']) as $nomeF) {
                $nomeF = mb_strtoupper(trim($nomeF), 'UTF-8');
                if ($nomeF === '') { continue; }
                if (isset($sapPorNomeBom[$nomeF])) {
                    foreach ($sapPorNomeBom[$nomeF] as $sapF) {
                        $opcoesFornecedor[$bf['c']][$sapF] = $fornecedoresCadastro[$sapF];
                    }
                } else {
                    $nomesSemCadastroFornecedor[$bf['c']][$nomeF] = true;
                }
            }
        }
        mysqli_stmt_close($stmtForn);
    }
}
if ($temFornecedorSap && $temFornAlt && !empty($codigosForn ?? [])) {
    $phAlt = implode(',', array_fill(0, count($codigosForn), '?'));
    $stmtAlt = mysqli_prepare($conn, "SELECT TRIM(codigo_componente) AS c, TRIM(fornecedor_sap) AS s FROM componente_fornecedor_alt WHERE TRIM(codigo_componente) IN ($phAlt)");
    mysqli_stmt_bind_param($stmtAlt, str_repeat('s', count($codigosForn)), ...$codigosForn);
    mysqli_stmt_execute($stmtAlt);
    foreach (mysqli_fetch_all(mysqli_stmt_get_result($stmtAlt), MYSQLI_ASSOC) as $alt) {
        if (isset($fornecedoresCadastro[$alt['s']])) {
            $opcoesFornecedor[$alt['c']][$alt['s']] = $fornecedoresCadastro[$alt['s']];
        }
    }
    mysqli_stmt_close($stmtAlt);
}

// Período: começa a produzir = chegada − Transit Time − Lead Time (Parâmetros de Compra).
// Pendente → Checar (30 dias antes de produzir, por 5 dias: confirmar ou alterar) →
// Pendente → Firmado (começou a produzir; segue firmado até chegar).
// Ver classificarFrozenZone() em mrp_calculo.php. Sem Lead Time / Transit Time: "—".
$congelamentoPorComponente = [];
$codigosPeriodo = array_values(array_unique(array_filter(array_map(fn($r) => trim((string) ($r['codigo_componente'] ?? '')), $rows))));
if (!empty($codigosPeriodo)) {
    $phPeriodo = implode(',', array_fill(0, count($codigosPeriodo), '?'));
    $stmtPeriodo = mysqli_prepare($conn, "SELECT TRIM(codigo_componente) AS c, MAX(frozen_zone_dias) AS lt, MAX(transit_time_dias) AS tt, MAX(congelamento_dias) AS fz FROM parametros_compra WHERE TRIM(codigo_componente) IN ($phPeriodo) AND frozen_zone_dias IS NOT NULL AND transit_time_dias IS NOT NULL GROUP BY TRIM(codigo_componente)");
    mysqli_stmt_bind_param($stmtPeriodo, str_repeat('s', count($codigosPeriodo)), ...$codigosPeriodo);
    mysqli_stmt_execute($stmtPeriodo);
    foreach (mysqli_fetch_all(mysqli_stmt_get_result($stmtPeriodo), MYSQLI_ASSOC) as $lp) {
        $congelamentoPorComponente[$lp['c']] = ['lt' => (int) $lp['lt'], 'tt' => (int) $lp['tt'], 'fz' => $lp['fz'] !== null ? (int) $lp['fz'] : null];
    }
    mysqli_stmt_close($stmtPeriodo);
}
$hojePeriodo = new DateTimeImmutable('today');
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <title>📅 Programação</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        body { background: #f4f6f9; padding: 20px 12px; }
        .card { border-radius: 15px; box-shadow: 0 2px 20px rgba(0,0,0,0.08); }
        .bg-primary { background: linear-gradient(135deg, #667eea 0%, #764ba2 100%) !important; }
        .table th {
            background: #f8f9fa;
            white-space: normal;
            overflow-wrap: normal;
            word-break: normal;
            vertical-align: middle;
            text-align: center;
            line-height: 1.25;
            padding-top: 10px;
            padding-bottom: 10px;
        }
        .table td { white-space: nowrap; vertical-align: middle; }
        /* Tabela principal: cabeçalho e conteúdo centralizados na mesma linha */
        .tabela-programacao > thead > tr > th,
        .tabela-programacao > tbody > tr > td { text-align: center !important; }
        /* Mais respiro entre as colunas e linhas da tabela (estava amontoado) */
        .table.table-sm > :not(caption) > * > * { padding: 9px 14px; }
        .table.table-sm > thead > tr > th { padding-top: 12px; padding-bottom: 12px; }
        .form-check { padding: 10px; border: 1px solid #e0e0e0; border-radius: 8px; margin-bottom: 8px; }
        .form-check:hover { background: #f8f9fa; }
        summary { cursor: pointer; font-weight: 700; color: #405164; }

        /* Situação = só uma bolinha (laranja = Pendente, verde = Atendido). O texto
           continua no title (passar o mouse) e escondido pra leitores de tela. */
        .situacao-toggle {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 28px;
            height: 28px;
            padding: 0;
            border: none;
            border-radius: 50%;
            background: transparent;
            cursor: pointer;
            transition: background .15s ease, transform .05s ease;
        }
        .situacao-toggle:hover { background: #eef1f5; }
        .situacao-toggle:active { transform: scale(0.9); }
        /* Bolinha com efeito 3D: brilho no canto superior esquerdo (radial-gradient)
           + sombra embaixo (box-shadow) */
        .situacao-toggle .dot {
            width: 16px; height: 16px; border-radius: 50%; flex: 0 0 auto;
            box-shadow: 0 2px 4px rgba(0, 0, 0, .25), inset 0 -2px 3px rgba(0, 0, 0, .15);
        }
        .situacao-toggle.is-pendente .dot { background: radial-gradient(circle at 32% 30%, #ffd2a6 0%, #ff9a52 35%, #f0602a 100%); }
        .badge-firmado { background: #4d9be6; color: #fff; font-weight: 700; }
        .badge-periodo-pendente { background: #f28c28; color: #fff; font-weight: 700; }
        .badge-periodo-checar { background: #ffd43b; color: #5c4400; font-weight: 700; }
        .situacao-toggle.is-atendido .dot { background: radial-gradient(circle at 32% 30%, #b6ffe0 0%, #3fe0a0 35%, #12a86e 100%); }

        /* Larguras fixas por coluna (definidas no <colgroup> da tabela): antes o
           navegador distribuía sozinho e algumas colunas ficavam largas demais
           (PO, Descrição) e outras espremidas. Texto maior que a coluna vira "…"
           e aparece inteiro passando o mouse. */
        .tabela-programacao { table-layout: fixed; width: 100%; min-width: 2050px; }
        /* Menos padding lateral nesta tabela: datas e números cabem inteiros, sem "…" */
        .tabela-programacao.table.table-sm > :not(caption) > * > * { padding: 9px 8px; }
        .tabela-programacao > tbody > tr > td { overflow: hidden; text-overflow: ellipsis; }
        .tabela-programacao .text-truncate-cell { max-width: 100%; }

        .text-truncate-cell {
            display: inline-block;
            max-width: 220px;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
            vertical-align: middle;
        }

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
                <h1 class="h4 m-0">📅 Programação de Entradas</h1>
                <span><?php echo number_format($total, 0, ',', '.'); ?> registro(s) na base • soma das quantidades: <?php echo number_format($somaProgramacao, 2, ',', '.'); ?></span>
            </div>
        </div>

        <!-- Barra de ações compacta: um botão abre cada painel logo abaixo (um de cada vez) -->
        <div class="card p-2 mb-3 barra-acoes-prog" data-aberto="<?php echo !empty($mensagens) ? 'importar' : ''; ?>">
            <div class="d-flex flex-wrap align-items-center gap-2">
                <button type="button" class="btn btn-sm btn-outline-primary btn-painel" data-painel="importar">📥 Importar CSV</button>
                <button type="button" class="btn btn-sm btn-outline-success btn-painel" data-painel="lote">✔️ Em lote (Processo/PO)</button>
                <button type="button" class="btn btn-sm btn-outline-secondary btn-painel" data-painel="novo">➕ Nova programação</button>
                <a class="btn btn-sm btn-outline-secondary" href="fornecedores_alternativos.php" title="Quem mais pode fornecer cada componente, além do fornecedor da BOM">🔁 Fornecedores alternativos</a>
                <div class="ms-auto">
                <form method="POST" class="m-0" title="Traz da Importação os processos em aberto com Estoque = Sim. Precisa ter Processo e PO. Mesmo componente + processo + PO já na Programação = não duplica, só atualiza quantidade, preço, moeda e planta (linha Atendida não muda). Componente em outro processo/PO = cria linha nova (data = ETA prevista no Follow)." onsubmit="return confirm('Sincronizar com os Processos em aberto (Estoque = Sim)? Linhas que já existem (mesmo componente + processo + PO) não são duplicadas — só atualizadas.');">
                    <input type="hidden" name="acao" value="sincronizar_processos">
                    <button type="submit" class="btn btn-outline-secondary btn-sm">🔄 Sincronizar com Processos</button>
                </form>
                </div>
            </div>
            <div class="painel-prog px-2 pb-2" data-painel="importar" hidden>

                <div class="mt-3">
                    <?php if (!empty($mensagens)): ?>
                    <div class="mb-3">
                        <?php foreach ($mensagens as $msg): ?>
                            <div><?php echo htmlspecialchars($msg); ?></div>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>

                    <form method="POST" enctype="multipart/form-data">
                        <div class="mb-3">
                            <label class="form-label">Arquivo CSV</label>
                            <input type="file" name="arquivo_csv" accept=".csv" class="form-control" required>
                        </div>

                        <input type="hidden" name="modo" value="sem_duplicar">
                        <p class="small text-muted mb-1"><strong>Adicionar sem duplicar</strong> — a chave é <strong>Componente + Processo e/ou PO + Data</strong>. Se já existir linha nessa mesma data, a <strong>quantidade é atualizada</strong> com a da planilha (linha Atendida não muda); com <strong>data diferente</strong>, entra como <strong>nova entrega</strong> do mesmo pedido.</p>

                        <button type="submit" class="btn btn-primary mt-2">Importar</button>
                    </form>

                    <hr>
                    <small class="text-muted">
                        <strong>Formato simples</strong> (uma programação por linha):<br>
                        <code>codigo_componente, po, processo, planta, data, quantidade, preco, moeda</code><br>
                        A coluna <code>planta</code> é <strong>obrigatória</strong> (ex.: 2401, 2402): linha sem planta é recusada, com aviso. As colunas <code>po</code>, <code>processo</code>, <code>preco</code> e <code>moeda</code> são opcionais (sem moeda, entra como BRL).<br><br>
                        <strong>Formato da planilha</strong> (várias programações na mesma linha, como no Excel):<br>
                        <code>Componente, ..., Programação 1, Quantidade, Preço, Programação 2, Quantidade 2, Preço 2, Programação 3, Quantidade...</code><br>
                        Qualquer coluna com "quantidade" no nome é pareada automaticamente com a coluna de data logo antes dela. Se a coluna logo depois da Quantidade tiver "preco" no nome, ela é pareada com aquele lançamento (opcional — sem ela, o Preço fica em branco pra editar depois). Deixe em branco as programações que não existirem.<br><br>
                        Data em DD/MM/AAAA ou AAAA-MM-DD. Separador: vírgula ou ponto e vírgula (detectado automaticamente).
                    </small>
                </div>
            </div>
            <div class="painel-prog px-2 pb-2" data-painel="lote" hidden>
                <div class="small fw-bold text-success mt-2 mb-2">✔️ Situação / Data em lote — todos os itens de um Processo ou PO</div>

            <form method="POST" class="row g-2 align-items-end" onsubmit="if (this.situacao_lote.value === 'excluir') { return confirm('EXCLUIR TODAS as linhas de \'' + this.chave_lote.value.trim() + '\' (pendentes e atendidas)?\n\nAs entradas de estoque geradas pelas linhas atendidas também serão removidas. Essa ação não pode ser desfeita.'); } if (this.situacao_lote.value === 'assumir_atendido') { if (!this.data_lote.value.trim()) { alert('Informe a data do pedido que vai ser baixado (dd/mm/aaaa). Só as linhas com essa data serão marcadas como Atendido.'); return false; } return confirm('Baixar as linhas PENDENTES de \'' + this.chave_lote.value.trim() + '\' com data ' + this.data_lote.value.trim() + '?\n\nQuantidade Recebida = Quantidade, Data Recebida = Data, e marca Atendido. As outras datas não mudam.'); } if (this.situacao_lote.value === 'data') { if (!this.data_lote.value.trim()) { alert('Informe a nova data (dd/mm/aaaa).'); return false; } return confirm('Alterar a DATA de todas as linhas PENDENTES de \'' + this.chave_lote.value.trim() + '\' para ' + this.data_lote.value.trim() + '?'); } return confirm('Alterar a situação de TODAS as linhas de \'' + this.chave_lote.value.trim() + '\' para ' + this.situacao_lote.options[this.situacao_lote.selectedIndex].text + '?');">
                <input type="hidden" name="acao" value="situacao_em_lote">
                <div class="col-auto">
                    <label class="form-label small mb-1">Processo ou PO</label>
                    <input type="text" name="chave_lote" list="lista-processos" autocomplete="off" class="form-control form-control-sm" placeholder="Ex.: Y26A3P0011 ou 5500157663" required>
                </div>
                <div class="col-auto">
                    <label class="form-label small mb-1">O que alterar</label>
                    <select name="situacao_lote" class="form-select form-select-sm" onchange="document.getElementById('campo_data_lote').style.display = (this.value === 'data' || this.value === 'assumir_atendido') ? '' : 'none'; document.getElementById('rotulo_data_lote').textContent = this.value === 'assumir_atendido' ? 'Data do pedido a baixar' : 'Nova data';">
                        <option value="atendido">Situação → Atendido</option>
                        <option value="assumir_atendido">Assumir quantidade → Atendido</option>
                        <?php if (ehAdministrador()): ?><option value="pendente">Situação → Pendente (reabrir — Administrador)</option><?php endif; ?>
                        <option value="data">Data (pendentes)</option>
                        <option value="liberado">Status → ✅ Liberado</option>
                        <option value="bloqueado">Status → ⛔ Bloqueado</option>
                        <option value="excluir">🗑️ Excluir todas as linhas</option>
                    </select>
                </div>
                <div class="col-auto" id="campo_data_lote" style="display:none;">
                    <label class="form-label small mb-1" id="rotulo_data_lote">Nova data</label>
                    <input type="text" name="data_lote" class="form-control form-control-sm" placeholder="dd/mm/aaaa" autocomplete="off">
                </div>
                <div class="col-auto">
                    <button type="submit" class="btn btn-success btn-sm">Aplicar a todos</button>
                </div>
            </form>
            <small class="text-muted d-block mt-2">Busca exata pelo Processo ou PO. Atendido soma no estoque a Quantidade Recebida de cada linha — se alguma linha estiver sem Quantidade Recebida, nada é baixado (igual ao clique individual). "Assumir quantidade → Atendido" pede a data: só as linhas pendentes com essa data têm a Quantidade e a Data copiadas para Quantidade Recebida e Data Recebida e são marcadas Atendido (as outras datas do pedido não mudam). "Data" troca a data de todas as linhas <strong>pendentes</strong> do Processo/PO (as já atendidas não mudam). "Excluir" apaga todas as linhas do Processo/PO e as entradas de estoque que elas geraram. "Status" Liberado/Bloqueado vale pra todas as linhas (Bloqueado só some da Evolução geral e do Detalhe do componente).</small>
            </div>
            <div class="painel-prog px-2 pb-2" data-painel="novo" hidden>
                <div class="small fw-bold mt-2 mb-2">➕ Nova programação (entrada manual)</div>

            <form method="POST" class="row g-2 align-items-end">
                <input type="hidden" name="acao" value="inserir_manual">
                <input type="hidden" name="pagina_atual" value="<?php echo $pagina; ?>">
                <input type="hidden" name="busca_atual" value="<?php echo h($busca); ?>">
                <input type="hidden" name="filtro_atual" value="<?php echo h($filtro); ?>">
                <input type="hidden" name="processo_atual" value="<?php echo h($processoFiltro); ?>">
                <input type="hidden" name="fornecedor_atual" value="<?php echo h($fornecedorFiltro); ?>">
                <input type="hidden" name="mes_atual" value="<?php echo h($mesFiltro); ?>">
                                            <input type="hidden" name="sync_atual" value="<?php echo h($syncFiltro); ?>">
                <div class="col-auto">
                    <label class="form-label small mb-1">Componente</label>
                    <input type="text" name="componente_manual" list="lista_componentes" class="form-control form-control-sm" placeholder="Ex.: 12000586" required>
                </div>
                <div class="col-auto">
                    <label class="form-label small mb-1">PO</label>
                    <input type="text" name="po_manual" class="form-control form-control-sm" placeholder="Opcional">
                </div>
                <div class="col-auto">
                    <label class="form-label small mb-1">Processo</label>
                    <input type="text" name="processo_manual" class="form-control form-control-sm" placeholder="Opcional (ex.: Y26A3P0011)">
                </div>
                <div class="col-auto">
                    <label class="form-label small mb-1">Planta</label>
                    <input type="text" name="planta_manual" class="form-control form-control-sm" placeholder="Ex.: 2401" style="width: 100px;" required>
                </div>
                <div class="col-auto">
                    <label class="form-label small mb-1">Data</label>
                    <input type="text" name="data_manual" class="form-control form-control-sm" placeholder="dd/mm/aaaa" required>
                </div>
                <div class="col-auto">
                    <label class="form-label small mb-1">Quantidade</label>
                    <input type="text" name="quantidade_manual" class="form-control form-control-sm text-end" placeholder="Ex.: 1500" required>
                </div>
                <div class="col-auto">
                    <label class="form-label small mb-1">Preço</label>
                    <input type="text" name="preco_manual" class="form-control form-control-sm text-end" placeholder="Opcional">
                </div>
                <div class="col-auto">
                    <label class="form-label small mb-1">Moeda</label>
                    <input type="text" name="moeda_manual" class="form-control form-control-sm" placeholder="BRL" maxlength="10" style="width: 90px; text-transform: uppercase;">
                </div>
                <div class="col-auto">
                    <button type="submit" class="btn btn-primary btn-sm">Adicionar</button>
                </div>
            </form>
            <small class="text-muted d-block mt-2">PN e Descrição vêm automaticamente da BOM pelo código do componente. Data Recebida, Quantidade Recebida e Saldo ficam disponíveis pra editar (duplo clique) depois que o material chegar.</small>
            </div>
        </div>
        <script>
            (function () {
                const barra = document.querySelector('.barra-acoes-prog');
                const abrir = (nome) => {
                    barra.querySelectorAll('.painel-prog').forEach((p) => { p.hidden = p.dataset.painel !== nome; });
                    barra.querySelectorAll('.btn-painel').forEach((b) => b.classList.toggle('active', b.dataset.painel === nome));
                };
                barra.querySelectorAll('.btn-painel').forEach((b) => b.addEventListener('click', () => {
                    abrir(b.classList.contains('active') ? '' : b.dataset.painel);
                }));
                if (barra.dataset.aberto) abrir(barra.dataset.aberto);
            })();
        </script>

        <?php if ($flash !== '' && isset($flashMap[$flash])): ?>
            <div class="alert alert-<?php echo $flashMap[$flash][0]; ?> py-2"><?php echo $flashMap[$flash][1]; ?></div>
        <?php endif; ?>
        <?php if (!empty($idsFiltro)): ?>
            <div class="alert alert-info py-2">🔎 Mostrando só as <?php echo count($idsFiltro); ?> linha(s) <?php echo $flash === 'planej_ok' ? 'confirmadas no Planejamento de Compras' : 'da sincronização'; ?>. <a class="alert-link" href="programacao.php">Ver tudo</a></div>
        <?php endif; ?>
        <?php if (isset($_GET['excluido'])): ?>
            <div class="alert alert-success py-2">✅ Programação excluída.</div>
        <?php endif; ?>

        <datalist id="lista_componentes">
            <?php foreach ($componentesDisponiveis as $c): ?>
                <option value="<?php echo h($c); ?>">
            <?php endforeach; ?>
        </datalist>

        <div class="card p-2 mb-3">
            <form method="GET" class="row g-2 align-items-center">
                <div class="col-auto flex-grow-1">
                    <input type="text" name="busca" class="form-control" placeholder="Buscar qualquer coisa (componente, PO, processo, descrição, comprador...) — vários: 12058499; 12058500" value="<?php echo h($busca); ?>">
                </div>
                <div class="col-auto">
                    <input type="text" name="processo" class="form-control form-control-sm" placeholder="PO ou processo..." list="lista-processos" autocomplete="off" value="<?php echo h($processoFiltro); ?>" onchange="this.form.submit()">
                    <datalist id="lista-processos">
                        <?php foreach ($processosDisponiveis as $p): ?>
                            <option value="<?php echo h($p); ?>"></option>
                        <?php endforeach; ?>
                    </datalist>
                </div>
                <div class="col-auto">
                    <select name="fornecedor" class="form-select form-select-sm" onchange="this.form.submit()">
                        <option value="">Todos os fornecedores</option>
                        <?php foreach ($fornecedoresDisponiveis as $f): ?>
                            <option value="<?php echo h($f); ?>" <?php echo $fornecedorFiltro === $f ? 'selected' : ''; ?>><?php echo h($f); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-auto">
                    <input type="month" name="mes" class="form-control form-control-sm" title="Mês (pela coluna Data): mostra só as linhas desse mês. Pra ver os atrasados, limpe o mês." value="<?php echo h($mesFiltro); ?>" onchange="this.form.submit()">
                </div>
                <?php if (!empty($sincronizacoesDisponiveis) || $syncFiltro !== ''): ?>
                <div class="col-auto">
                    <select name="sync" class="form-select form-select-sm" onchange="this.form.submit()" title="Mostra só as linhas criadas/alteradas numa sincronização com os Processos">
                        <option value="">Todas as sincronizações</option>
                        <?php foreach ($sincronizacoesDisponiveis as $sd): ?>
                            <?php
                                $rotSync = (new DateTimeImmutable($sd['sync_em']))->format('d/m H:i') . ' — '
                                    . (int) $sd['criadas'] . ' nova(s), ' . (int) $sd['atualizadas'] . ' atualizada(s)'
                                    . ((int) $sd['completadas'] > 0 ? ', ' . (int) $sd['completadas'] . ' completada(s)' : '');
                            ?>
                            <option value="<?php echo h($sd['sync_em']); ?>" <?php echo $syncFiltro === $sd['sync_em'] ? 'selected' : ''; ?>>🔄 <?php echo h($rotSync); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endif; ?>
                <div class="col-auto">
                    <select name="periodo" class="form-select form-select-sm" onchange="this.form.submit()" title="Período (chegada − Transit Time − Lead Time de Parâmetros) — só linhas pendentes">
                        <option value="" <?php echo $periodoFiltro === '' ? 'selected' : ''; ?>>Todos os períodos</option>
                        <option value="firmado" <?php echo $periodoFiltro === 'firmado' ? 'selected' : ''; ?>>🔵 Firmado</option>
                        <option value="checar" <?php echo $periodoFiltro === 'checar' ? 'selected' : ''; ?>>🟡 Checar</option>
                        <option value="pendente" <?php echo $periodoFiltro === 'pendente' ? 'selected' : ''; ?>>🟠 Pendente</option>
                    </select>
                </div>
                <div class="col-auto">
                    <select name="filtro" class="form-select form-select-sm" onchange="this.form.submit()" title="Situação">
                        <option value="" <?php echo $filtro === '' ? 'selected' : ''; ?>>Todas as situações</option>
                        <option value="pendente" <?php echo $filtro === 'pendente' ? 'selected' : ''; ?>>Pendente</option>
                        <option value="atendido" <?php echo $filtro === 'atendido' ? 'selected' : ''; ?>>Atendido</option>
                    </select>
                </div>
                <div class="col-auto">
                    <button type="submit" class="btn btn-primary">Buscar</button>
                    <a href="programacao.php?filtro=&mes=" class="btn btn-outline-secondary" title="Tira todos os filtros (todas as situações e todos os meses)">Limpar</a>
                    <a href="?busca=<?php echo urlencode($busca); ?>&filtro=<?php echo urlencode($filtro); ?>&processo=<?php echo urlencode($processoFiltro); ?>&fornecedor=<?php echo urlencode($fornecedorFiltro); ?>&mes=<?php echo urlencode($mesFiltro); ?>&sync=<?php echo urlencode($syncFiltro); ?>&periodo=<?php echo urlencode($periodoFiltro); ?>&exportar=csv" class="btn btn-outline-primary">Exportar CSV</a>
                </div>
            </form>
        </div>

        <div class="card">
            <div class="card-body table-responsive">
                <table class="table table-hover table-sm tabela-programacao">
                    <colgroup>
                        <col style="width: 72px"> <!-- Situação -->
                        <col style="width: 88px"> <!-- Período -->
                        <col style="width: 195px"> <!-- PO -->
                        <col style="width: 115px"> <!-- Processo -->
                        <col style="width: 65px"> <!-- Planta -->
                        <col style="width: 105px"> <!-- Componente -->
                        <col style="width: 170px"> <!-- Descrição -->
                        <col style="width: 140px"> <!-- Fornecedor -->
                        <col style="width: 95px"> <!-- Preço -->
                        <col style="width: 65px"> <!-- Moeda -->
                        <col style="width: 105px"> <!-- Data -->
                        <col style="width: 110px"> <!-- Quantidade -->
                        <col style="width: 115px"> <!-- Total Pedido -->
                        <col style="width: 105px"> <!-- Comprador -->
                        <col style="width: 105px"> <!-- Data Recebida -->
                        <col style="width: 110px"> <!-- Quantidade Recebida -->
                        <col style="width: 115px"> <!-- Saldo -->
                        <col style="width: 115px"> <!-- Status -->
                        <col style="width: 60px"> <!-- Excluir -->
                    </colgroup>
                    <thead>
                        <tr>
                            <th>Situação</th>
                            <th title="Começa a produzir = chegada − Transit Time − Lead Time. Pendente = ainda não chegou no Checar; Checar = a partir de 30 dias antes de produzir, até começar a produzir (confirmar ou alterar); Firmado = começou a produzir (não pode alterar)">Período</th>
                            <th>PO</th>
                            <th title="Processo do site de Importação (ex.: Y26A3P0011)">Processo</th>
                            <th title="Onde o material vai ser recebido">Planta</th>
                            <th>Componente</th>
                            <th>Descrição</th>
                            <th class="text-start" title="Fornecedor do pedido (é o que aparece no Portal do Fornecedor). Um fornecedor só na BOM: preenchido sozinho. Dois ou mais, ou fornecedor fora da BOM: escolha na lista (linhas sem Processo). A mesma PO fica toda com o mesmo fornecedor.">Fornecedor</th>
                            <th class="text-end">Preço</th>
                            <th>Moeda</th>
                            <th class="text-center">Data</th>
                            <th class="text-end">Quantidade</th>
                            <th class="text-end" title="Preço × Quantidade">Total Pedido</th>
                            <th title="Login de quem incluiu a linha (CSV, manual ou sincronização). Em cinza: linha antiga, comprador da BOM">Comprador</th>
                            <th>Data Recebida</th>
                            <th class="text-end">Quantidade Recebida</th>
                            <th class="text-end" title="Quantidade Recebida − Quantidade">Saldo</th>
                            <th title="Liberado = aparece na Evolução geral e no Detalhe do componente · Bloqueado = some dessas telas (o Planejamento de Compras continua considerando)">Status</th>
                            <th title="Excluir">Excluir</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($rows)): ?>
                            <tr><td colspan="19" class="text-center text-muted">Nenhum registro encontrado.</td></tr>
                        <?php else: ?>
                            <?php foreach ($rows as $row): ?>
                                <?php
                                $estaAtendido = (int) ($row['atendido'] ?? 0) === 1;
                                $idLinha = (int) $row['id'];
                                $emEdicao = ($editando === $idLinha);
                                $linkVoltar = '?pagina=' . $pagina . '&busca=' . urlencode($busca) . '&filtro=' . urlencode($filtro) . '&processo=' . urlencode($processoFiltro) . '&fornecedor=' . urlencode($fornecedorFiltro) . '&mes=' . urlencode($mesFiltro) . '&sync=' . urlencode($syncFiltro);
                                ?>
                                <tr id="linha-<?php echo $idLinha; ?>">
                                    <td>
                                        <form method="POST" class="m-0">
                                            <input type="hidden" name="acao" value="alternar_atendido">
                                            <input type="hidden" name="id" value="<?php echo $idLinha; ?>">
                                            <input type="hidden" name="pagina_atual" value="<?php echo $pagina; ?>">
                                            <input type="hidden" name="busca_atual" value="<?php echo h($busca); ?>">
                                            <input type="hidden" name="filtro_atual" value="<?php echo h($filtro); ?>">
                                            <input type="hidden" name="processo_atual" value="<?php echo h($processoFiltro); ?>">
                                            <input type="hidden" name="fornecedor_atual" value="<?php echo h($fornecedorFiltro); ?>">
                                            <input type="hidden" name="mes_atual" value="<?php echo h($mesFiltro); ?>">
                                            <input type="hidden" name="sync_atual" value="<?php echo h($syncFiltro); ?>">
                                            <button type="submit"
                                                    class="situacao-toggle <?php echo $estaAtendido ? 'is-atendido' : 'is-pendente'; ?>"
                                                    <?php echo ($estaAtendido && !ehAdministrador()) ? 'disabled style="cursor: not-allowed;"' : ''; ?>
                                                    title="<?php echo $estaAtendido ? (ehAdministrador() ? 'Atendido — clique para voltar para Pendente (Administrador: tira a entrada do estoque)' : 'Atendido — finalizado, não pode ser reaberto') : 'Pendente — clique para marcar como atendido (soma no estoque da planta)'; ?>">
                                                <span class="dot"></span>
                                                <span class="visually-hidden"><?php echo $estaAtendido ? 'Atendido' : 'Pendente'; ?></span>
                                            </button>
                                        </form>
                                        <?php
                                            $acaoSyncLinha = (string) ($row['sync_acao'] ?? '');
                                            $origemLinha = (string) ($row['origem'] ?? '');
                                            $quandoSyncLinha = !empty($row['sync_em']) ? (new DateTimeImmutable($row['sync_em']))->format('d/m H:i') : '';
                                            $seloSync = ['criada' => ['🆕 Nova', '#0a7d3b'], 'atualizada' => ['↻ Atualizada', '#9a6700'], 'completada' => ['🔗 Completada', '#0b5cad']][$acaoSyncLinha] ?? null;
                                            $seloOrigem = ['manual' => '✍️ Manual', 'csv' => '📄 CSV'][$origemLinha] ?? null;
                                        ?>
                                        <?php if ($seloSync): ?>
                                            <div style="font-size:.7rem; color:<?php echo $seloSync[1]; ?>; white-space:nowrap;" title="Última sincronização com os Processos que mexeu nesta linha">
                                                <?php echo $seloSync[0]; ?> · <?php echo h($quandoSyncLinha); ?>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                    <?php
                                        $congLinha = $congelamentoPorComponente[trim((string) ($row['codigo_componente'] ?? ''))] ?? null;
                                        $fzLinha = null;
                                        if (!$estaAtendido && $congLinha !== null && !empty($row['data'])) {
                                            $fzLinha = classificarFrozenZone(new DateTimeImmutable($row['data']), $hojePeriodo, $congLinha['lt'], $congLinha['tt'], $congLinha['fz']);
                                            // Depois da janela do Checar e antes de produzir: continua CHECAR (ainda
                                            // dá pra confirmar/alterar) até firmar.
                                            if ($fzLinha['situacao'] === 'aguardando' || $fzLinha['situacao'] === 'checar') {
                                                $fzLinha['situacao'] = 'checar';
                                                $fzLinha['texto'] = preg_replace('/ • Checar .*$/u', ' • Checar a partir de ' . $fzLinha['checar_inicio']->format('d/m/Y') . ' — CHECAR: confirmar ou alterar — firma em ' . $fzLinha['inicio_producao']->format('d/m/Y'), $fzLinha['texto']);
                                            }
                                        }
                                        $tituloPeriodo = $fzLinha !== null ? $fzLinha['texto']
                                            : ($congLinha !== null ? '' : 'Sem Lead Time / Transit Time em Parâmetros');
                                    ?>
                                    <td class="col-periodo" data-lt="<?php echo $congLinha !== null && !$estaAtendido ? (int) $congLinha['lt'] : ''; ?>" data-tt="<?php echo $congLinha !== null ? (int) $congLinha['tt'] : ''; ?>"<?php if ($tituloPeriodo !== ''): ?> title="<?php echo h($tituloPeriodo); ?>"<?php endif; ?>>
                                        <?php if ($fzLinha === null): ?><?php echo $estaAtendido ? '' : '—'; ?>
                                        <?php elseif ($fzLinha['situacao'] === 'firmado'): ?><span class="badge badge-firmado">Firmado</span>
                                        <?php elseif ($fzLinha['situacao'] === 'checar'): ?><span class="badge badge-periodo-checar">Checar</span>
                                        <?php elseif (in_array($fzLinha['situacao'], ['pendente', 'aguardando'], true)): ?><span class="badge badge-periodo-pendente">Pendente</span>
                                        <?php endif; ?>
                                    </td>
                                    <?php $podeEditarLinha = !$estaAtendido; ?>
                                    <td class="<?php echo $podeEditarLinha ? 'celula-editavel' : ''; ?>"
                                        <?php if ($podeEditarLinha): ?>
                                        data-id="<?php echo $idLinha; ?>" data-campo="po"
                                        data-valor-bruto="<?php echo h($row['po'] ?? ''); ?>"
                                        title="Duplo clique para editar"
                                        <?php endif; ?>
                                    ><?php echo h($row['po'] ?? ''); ?></td>
                                    <td class="<?php echo $podeEditarLinha ? 'celula-editavel' : ''; ?>"
                                        <?php if ($podeEditarLinha): ?>
                                        data-id="<?php echo $idLinha; ?>" data-campo="processo"
                                        data-valor-bruto="<?php echo h($row['processo'] ?? ''); ?>"
                                        title="Duplo clique para editar"
                                        <?php endif; ?>
                                    ><?php echo h($row['processo'] ?? ''); ?></td>
                                    <td class="celula-editavel"
                                        data-id="<?php echo $idLinha; ?>" data-campo="planta"
                                        data-valor-bruto="<?php echo h($row['planta'] ?? ''); ?>"
                                        title="Duplo clique para editar"
                                    ><?php echo h($row['planta'] ?? ''); ?></td>
                                    <td class="<?php echo $podeEditarLinha ? 'celula-editavel' : ''; ?>"
                                        <?php if ($podeEditarLinha): ?>
                                        data-id="<?php echo $idLinha; ?>" data-campo="codigo_componente"
                                        data-valor-bruto="<?php echo h($row['codigo_componente'] ?? ''); ?>"
                                        title="Duplo clique para trocar o componente (PN, descrição e fornecedor vêm da BOM)"
                                        <?php endif; ?>
                                    ><strong><?php echo h($row['codigo_componente'] ?? ''); ?></strong></td>
                                    <td title="<?php echo h($row['descricao'] ?? ''); ?>"><span class="text-truncate-cell"><?php echo h($row['descricao'] ?? ''); ?></span></td>
                                    <?php
                                        $compForn = trim((string) ($row['codigo_componente'] ?? ''));
                                        $sapForn = trim((string) ($row['fornecedor_sap'] ?? ''));
                                        $opcoesBomForn = $opcoesFornecedor[$compForn] ?? [];
                                        $foraBomForn = $sapForn !== '' && !isset($opcoesBomForn[$sapForn]);
                                        $outrosForn = array_diff_key($fornecedoresCadastro, $opcoesBomForn);
                                        $semCadForn = array_keys($nomesSemCadastroFornecedor[$compForn] ?? []);
                                        $tituloForn = 'Na BOM: ' . (trim((string) ($row['fornecedores'] ?? '')) !== '' ? $row['fornecedores'] : '—')
                                            . (!empty($semCadForn) ? ' • sem cadastro (Portal → Nome na BOM): ' . implode(', ', $semCadForn) : '');
                                        // Lista só em linha nacional (sem Processo) que pode ser editada; importação não usa o Portal
                                        $ehImportacaoForn = trim((string) ($row['processo'] ?? '')) !== '';
                                        $mostraListaForn = $temFornecedorSap && $podeEditarLinha && ehComprador() && !$ehImportacaoForn && !empty($fornecedoresCadastro);
                                    ?>
                                    <?php if (!$temFornecedorSap): ?>
                                        <td title="<?php echo h($row['fornecedores'] ?? ''); ?>"><span class="text-truncate-cell"><?php echo h($row['fornecedores'] ?? ''); ?></span></td>
                                    <?php elseif ($mostraListaForn): ?>
                                        <?php // Com fornecedor: só o nome (duplo clique abre a lista). Sem: lista amarela pra escolher. ?>
                                        <td class="<?php echo $sapForn !== '' ? 'js-forn-trocar' : ''; ?>" title="<?php echo h(($sapForn === '' ? 'Escolha o fornecedor deste pedido. ' : 'SAP ' . $sapForn . ' — fornecedor do pedido' . ($foraBomForn ? ' (fora da BOM)' : '') . '. Duplo clique para trocar. ') . $tituloForn); ?>" style="<?php echo $sapForn === '' ? 'background:#fff3cd;' : ''; ?>">
                                            <?php if ($sapForn !== ''): ?><span class="text-truncate-cell js-forn-texto"><?php echo h($fornecedoresCadastro[$sapForn] ?? $sapForn); ?></span><?php endif; ?>
                                            <select class="form-select form-select-sm js-fornecedor" data-id="<?php echo $idLinha; ?>" data-atual="<?php echo h($sapForn); ?>" style="font-size:.75rem; padding:1px 22px 1px 4px;"<?php echo $sapForn !== '' ? ' hidden' : ''; ?>>
                                                <?php if ($sapForn === ''): ?><option value="">⚠️ Escolha…</option><?php endif; ?>
                                                <?php if (!empty($opcoesBomForn)): ?>
                                                    <optgroup label="Na BOM">
                                                        <?php foreach ($opcoesBomForn as $sapOp => $nomeOp): ?>
                                                            <option value="<?php echo h($sapOp); ?>" <?php echo (string) $sapOp === $sapForn ? 'selected' : ''; ?>><?php echo h($nomeOp); ?></option>
                                                        <?php endforeach; ?>
                                                    </optgroup>
                                                <?php endif; ?>
                                                <optgroup label="<?php echo !empty($opcoesBomForn) ? 'Outros fornecedores (fora da BOM)' : 'Fornecedores cadastrados'; ?>">
                                                    <?php foreach ($outrosForn as $sapOp => $nomeOp): ?>
                                                        <option value="<?php echo h($sapOp); ?>" <?php echo (string) $sapOp === $sapForn ? 'selected' : ''; ?>><?php echo h($nomeOp); ?></option>
                                                    <?php endforeach; ?>
                                                </optgroup>
                                            </select>
                                            <div class="js-fora-bom" style="font-size:.68rem; color:#b35c00;<?php echo $foraBomForn ? '' : ' display:none;'; ?>">⚠️ fora da BOM</div>
                                        </td>
                                    <?php elseif ($sapForn !== ''): ?>
                                        <td title="<?php echo h('SAP ' . $sapForn . ' — fornecedor do pedido. ' . $tituloForn); ?>"><span class="text-truncate-cell"><?php echo h($fornecedoresCadastro[$sapForn] ?? $sapForn); ?></span></td>
                                    <?php else: ?>
                                        <td class="text-muted fst-italic" title="<?php echo h('Sem fornecedor no pedido. ' . $tituloForn); ?>"><span class="text-truncate-cell"><?php echo h(trim((string) ($row['fornecedores'] ?? '')) !== '' ? $row['fornecedores'] : '—'); ?></span></td>
                                    <?php endif; ?>

                                    <?php
                                        // Preço, Data Recebida e Quantidade Recebida não têm relação com o
                                        // estoque físico (isso é só Situação/Data/Quantidade), então continuam
                                        // editáveis por duplo clique mesmo com a linha já Atendida.
                                        $precoLinha = $row['preco'] !== null ? (float) $row['preco'] : null;
                                        $quantidadeLinha = (float) $row['quantidade'];
                                        $quantidadeRecebidaLinha = $row['quantidade_recebida'] !== null ? (float) $row['quantidade_recebida'] : null;
                                        $totalPedidoLinha = $precoLinha !== null ? $precoLinha * $quantidadeLinha : null;
                                        $saldoLinha = ($quantidadeRecebidaLinha ?? 0.0) - $quantidadeLinha;
                                    ?>
                                    <td class="text-end celula-editavel"
                                        data-id="<?php echo $idLinha; ?>" data-campo="preco"
                                        data-valor-bruto="<?php echo $precoLinha !== null ? h(number_format($precoLinha, 4, ',', '')) : ''; ?>"
                                        title="Duplo clique para editar"
                                    ><?php echo $precoLinha !== null ? number_format($precoLinha, 4, ',', '.') : '—'; ?></td>
                                    <td class="celula-editavel"
                                        data-id="<?php echo $idLinha; ?>" data-campo="moeda"
                                        data-valor-bruto="<?php echo h($row['moeda'] ?? ''); ?>"
                                        title="Duplo clique para editar"
                                    ><?php echo h($row['moeda'] ?? ''); ?></td>

                                    <td class="text-center <?php echo $podeEditarLinha ? 'celula-editavel' : ''; ?>"
                                        <?php if ($podeEditarLinha): ?>
                                        data-id="<?php echo $idLinha; ?>" data-campo="data"
                                        data-valor-bruto="<?php echo h(formatarDataBrProgramacao($row['data'] ?? null)); ?>"
                                        title="Duplo clique para editar"
                                        <?php endif; ?>
                                    ><?php echo $row['data'] ? h((new DateTimeImmutable($row['data']))->format('d/m/Y')) : ''; ?></td>
                                    <td class="text-end <?php echo $podeEditarLinha ? 'celula-editavel' : ''; ?>"
                                        <?php if ($podeEditarLinha): ?>
                                        data-id="<?php echo $idLinha; ?>" data-campo="quantidade"
                                        data-valor-bruto="<?php echo h(number_format((float) $row['quantidade'], 2, ',', '')); ?>"
                                        title="Duplo clique para editar"
                                        <?php endif; ?>
                                    ><?php echo number_format((float) $row['quantidade'], 2, ',', '.'); ?></td>
                                    <td class="text-end text-muted js-total-pedido" data-total-id="<?php echo $idLinha; ?>" title="Calculado automaticamente: Preço × Quantidade">
                                        <?php echo $totalPedidoLinha !== null ? number_format($totalPedidoLinha, 2, ',', '.') : '—'; ?>
                                    </td>
                                    <?php
                                        // Comprador = login de quem incluiu a linha. Linha antiga (sem esse
                                        // registro) mostra o comprador da BOM, em cinza.
                                        $criadoPorLinha = trim((string) ($row['criado_por'] ?? ''));
                                        $compradorBomLinha = $compradoresBom[trim((string) ($row['codigo_componente'] ?? ''))] ?? '';
                                    ?>
                                    <?php if ($criadoPorLinha !== ''): ?>
                                        <td title="Incluído por <?php echo h($criadoPorLinha); ?>"><?php echo h($criadoPorLinha); ?></td>
                                    <?php else: ?>
                                        <td class="text-muted fst-italic" title="<?php echo h($compradorBomLinha !== '' ? 'Da BOM — linha incluída antes de registrar quem incluiu' : 'Sem registro de quem incluiu'); ?>"><?php echo $compradorBomLinha !== '' ? h($compradorBomLinha) : '—'; ?></td>
                                    <?php endif; ?>
                                    <td class="text-center celula-editavel"
                                        data-id="<?php echo $idLinha; ?>" data-campo="data_recebida"
                                        data-valor-bruto="<?php echo h(formatarDataBrProgramacao($row['data_recebida'] ?? null)); ?>"
                                        title="Duplo clique para editar"
                                    ><?php echo $row['data_recebida'] ? h((new DateTimeImmutable($row['data_recebida']))->format('d/m/Y')) : ''; ?></td>
                                    <td class="text-center celula-editavel"
                                        data-id="<?php echo $idLinha; ?>" data-campo="quantidade_recebida"
                                        data-valor-bruto="<?php echo $quantidadeRecebidaLinha !== null ? h(number_format($quantidadeRecebidaLinha, 2, ',', '')) : ''; ?>"
                                        title="Duplo clique para editar"
                                    ><?php echo $quantidadeRecebidaLinha !== null ? number_format($quantidadeRecebidaLinha, 2, ',', '.') : '—'; ?></td>
                                    <td class="text-end text-muted js-saldo" data-saldo-id="<?php echo $idLinha; ?>" title="Calculado automaticamente: Quantidade Recebida − Quantidade">
                                        <?php echo number_format($saldoLinha, 2, ',', '.'); ?>
                                    </td>
                                    <td class="text-center">
                                        <?php $bloqueadoLinha = (int) ($row['bloqueado'] ?? 0) === 1; ?>
                                        <button type="button" class="btn btn-sm js-bloqueio <?php echo $bloqueadoLinha ? 'btn-danger' : 'btn-outline-success'; ?>" data-id="<?php echo $idLinha; ?>"
                                            title="<?php echo $bloqueadoLinha ? 'Bloqueado: não aparece na Evolução geral nem no Detalhe do componente (o Planejamento continua considerando). Clique para liberar.' : 'Liberado: aparece na Evolução geral e no Detalhe do componente. Clique para bloquear.'; ?>"
                                            style="font-size:.72rem; padding:2px 8px; white-space:nowrap;"><?php echo $bloqueadoLinha ? '⛔ Bloqueado' : '✅ Liberado'; ?></button>
                                    </td>
                                    <td>
                                        <form method="POST" class="m-0" onsubmit="return confirm('Excluir esta programação? Essa ação não pode ser desfeita.');">
                                            <input type="hidden" name="acao" value="excluir_programacao">
                                            <input type="hidden" name="id" value="<?php echo $idLinha; ?>">
                                            <input type="hidden" name="pagina_atual" value="<?php echo $pagina; ?>">
                                            <input type="hidden" name="busca_atual" value="<?php echo h($busca); ?>">
                                            <input type="hidden" name="filtro_atual" value="<?php echo h($filtro); ?>">
                                            <input type="hidden" name="processo_atual" value="<?php echo h($processoFiltro); ?>">
                                            <input type="hidden" name="fornecedor_atual" value="<?php echo h($fornecedorFiltro); ?>">
                                            <input type="hidden" name="mes_atual" value="<?php echo h($mesFiltro); ?>">
                                            <input type="hidden" name="sync_atual" value="<?php echo h($syncFiltro); ?>">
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
                    <a href="?pagina=<?php echo $pagina - 1; ?>&busca=<?php echo urlencode($busca); ?>&filtro=<?php echo urlencode($filtro); ?>&processo=<?php echo urlencode($processoFiltro); ?>&fornecedor=<?php echo urlencode($fornecedorFiltro); ?>&mes=<?php echo urlencode($mesFiltro); ?>&sync=<?php echo urlencode($syncFiltro); ?>&periodo=<?php echo urlencode($periodoFiltro); ?>" class="btn btn-outline-primary btn-sm">← Anterior</a>
                <?php endif; ?>
            </div>
            <div class="text-muted">Página <?php echo $pagina; ?> de <?php echo $totalPaginas; ?></div>
            <div>
                <?php if ($pagina < $totalPaginas): ?>
                    <a href="?pagina=<?php echo $pagina + 1; ?>&busca=<?php echo urlencode($busca); ?>&filtro=<?php echo urlencode($filtro); ?>&processo=<?php echo urlencode($processoFiltro); ?>&fornecedor=<?php echo urlencode($fornecedorFiltro); ?>&mes=<?php echo urlencode($mesFiltro); ?>&sync=<?php echo urlencode($syncFiltro); ?>&periodo=<?php echo urlencode($periodoFiltro); ?>" class="btn btn-outline-primary btn-sm">Próxima →</a>
                <?php endif; ?>
            </div>
        </div>

        <div class="text-center mt-4">
            <a href="index.php" class="btn btn-outline-secondary">Voltar ao Dashboard</a>
        </div>
    </div>
    <script>
        window.INLINE_EDIT_ENDPOINT = 'programacao.php';
        window.INLINE_EDIT_ACAO = 'ajax_editar_campo';
        window.FILTRO_ATUAL = <?php echo json_encode($filtro); ?>;
    </script>
    <script src="assets/inline-edit.js"></script>
    <script>
        // Alterna "Pendente"/"Atendido" via AJAX, sem recarregar a página:
        // atualiza o botão e a editabilidade das células de data/quantidade.
        // Se a linha deixar de bater com o filtro atual (ex.: filtro=pendente
        // e a linha virou atendida), ela é removida da tabela na hora.
        document.addEventListener('submit', function (evento) {
            const form = evento.target;
            const acaoInput = form.querySelector('input[name="acao"]');
            if (!acaoInput || acaoInput.value !== 'alternar_atendido') return;

            evento.preventDefault();
            const dados = new URLSearchParams(new FormData(form));
            dados.set('acao', 'ajax_alternar_atendido');

            fetch('programacao.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: dados.toString()
            })
                .then(r => r.json())
                .then(json => {
                    if (!json.ok) { alert(json.erro || 'Não foi possível atualizar.'); return; }

                    const linha = form.closest('tr');
                    const filtroAtual = window.FILTRO_ATUAL || '';
                    if ((filtroAtual === 'pendente' && json.atendido) || (filtroAtual === 'atendido' && !json.atendido)) {
                        linha.remove();
                        return;
                    }

                    const botao = form.querySelector('button[type="submit"]');
                    if (botao) {
                        botao.classList.remove('is-atendido', 'is-pendente');
                        botao.classList.add(json.classe);
                        botao.title = json.title;
                        botao.innerHTML = '<span class="dot"></span><span class="visually-hidden">' + json.texto + '</span>';
                    }

                    const idLinha = form.querySelector('input[name="id"]').value;
                    const celulaPo = linha.children[2];
                    const celulaProcesso = linha.children[3];
                    // Ordem atual das colunas: 0 Situação, 1 Período, 2 PO, 3 Processo, 4 Planta, 5 Componente,
                    // 6 Descrição, 7 Fornecedor, 8 Preço, 9 Moeda, 10 Data, 11 Quantidade,
                    // 12 Total Pedido, 13 Comprador, 14 Data Recebida, 15 Quantidade Recebida,
                    // 16 Saldo, 17 Status, 18 Excluir.
                    const celulaData = linha.children[10];
                    const celulaQtd = linha.children[11];
                    const celulaComp = linha.children[5];
                    if (celulaComp) {
                        if (json.atendido) {
                            celulaComp.className = '';
                            ['data-id', 'data-campo', 'data-valor-bruto', 'title'].forEach((a) => celulaComp.removeAttribute(a));
                        } else {
                            celulaComp.className = 'celula-editavel';
                            celulaComp.setAttribute('data-id', idLinha);
                            celulaComp.setAttribute('data-campo', 'codigo_componente');
                            celulaComp.setAttribute('data-valor-bruto', celulaComp.textContent.trim());
                            celulaComp.setAttribute('title', 'Duplo clique para trocar o componente (PN, descrição e fornecedor vêm da BOM)');
                        }
                    }
                    if (celulaPo && celulaProcesso && celulaData && celulaQtd) {
                        if (json.atendido) {
                            celulaPo.className = '';
                            celulaPo.removeAttribute('data-id');
                            celulaPo.removeAttribute('data-campo');
                            celulaPo.removeAttribute('data-valor-bruto');
                            celulaPo.removeAttribute('title');
                            celulaProcesso.className = '';
                            celulaProcesso.removeAttribute('data-id');
                            celulaProcesso.removeAttribute('data-campo');
                            celulaProcesso.removeAttribute('data-valor-bruto');
                            celulaProcesso.removeAttribute('title');
                            celulaData.className = '';
                            celulaData.removeAttribute('data-id');
                            celulaData.removeAttribute('data-campo');
                            celulaData.removeAttribute('data-valor-bruto');
                            celulaData.removeAttribute('title');
                            celulaQtd.className = 'text-end';
                            celulaQtd.removeAttribute('data-id');
                            celulaQtd.removeAttribute('data-campo');
                            celulaQtd.removeAttribute('data-valor-bruto');
                            celulaQtd.removeAttribute('title');
                        } else {
                            celulaPo.className = 'celula-editavel';
                            celulaPo.setAttribute('data-id', idLinha);
                            celulaPo.setAttribute('data-campo', 'po');
                            celulaPo.setAttribute('data-valor-bruto', celulaPo.textContent.trim());
                            celulaPo.setAttribute('title', 'Duplo clique para editar');
                            celulaProcesso.className = 'celula-editavel';
                            celulaProcesso.setAttribute('data-id', idLinha);
                            celulaProcesso.setAttribute('data-campo', 'processo');
                            celulaProcesso.setAttribute('data-valor-bruto', celulaProcesso.textContent.trim());
                            celulaProcesso.setAttribute('title', 'Duplo clique para editar');
                            celulaData.className = 'celula-editavel';
                            celulaData.setAttribute('data-id', idLinha);
                            celulaData.setAttribute('data-campo', 'data');
                            celulaData.setAttribute('data-valor-bruto', json.dataFormatada);
                            celulaData.setAttribute('title', 'Duplo clique para editar');
                            celulaQtd.className = 'text-end celula-editavel';
                            celulaQtd.setAttribute('data-id', idLinha);
                            celulaQtd.setAttribute('data-campo', 'quantidade');
                            celulaQtd.setAttribute('data-valor-bruto', json.quantidadeFormatada);
                            celulaQtd.setAttribute('title', 'Duplo clique para editar');
                        }
                    }
                })
                .catch(() => alert('Erro de conexão ao atualizar. Tente de novo.'));
        });
    </script>
    <script>
        // Fornecedor do pedido: grava ao escolher na lista. Se outras linhas da mesma PO
        // também mudarem, recarrega a página (mantendo a rolagem) pra mostrar todas.
        document.addEventListener('change', function (e) {
            const sel = e.target.closest('select.js-fornecedor');
            if (!sel) return;
            const dados = new URLSearchParams({ acao: 'ajax_editar_campo', id: sel.dataset.id, campo: 'fornecedor_sap', valor: sel.value });
            sel.disabled = true;
            fetch('programacao.php', { method: 'POST', body: dados })
                .then(r => r.json())
                .then(json => {
                    if (!json.ok) { alert(json.erro || 'Não foi possível gravar o fornecedor.'); sel.value = sel.dataset.atual || ''; return; }
                    sel.dataset.atual = sel.value;
                    const td = sel.closest('td');
                    const avisoFora = td ? td.querySelector('.js-fora-bom') : null;
                    if (avisoFora) {
                        const grupo = sel.selectedOptions[0] ? sel.selectedOptions[0].parentElement : null;
                        avisoFora.style.display = (grupo && grupo.tagName === 'OPTGROUP' && grupo.label.indexOf('Outros') === 0) ? '' : 'none';
                    }
                    if (td && sel.value !== '') {
                        td.style.background = '';
                        const vazia = sel.querySelector('option[value=""]');
                        if (vazia) vazia.remove();
                        // Volta a mostrar só o nome (duplo clique abre a lista de novo)
                        let texto = td.querySelector('.js-forn-texto');
                        if (!texto) {
                            texto = document.createElement('span');
                            texto.className = 'text-truncate-cell js-forn-texto';
                            td.insertBefore(texto, sel);
                        }
                        texto.textContent = sel.selectedOptions[0] ? sel.selectedOptions[0].textContent.trim() : '';
                        texto.hidden = false;
                        sel.hidden = true;
                        td.classList.add('js-forn-trocar');
                    }
                    if (json.outras > 0) {
                        alert(json.aviso);
                        sessionStorage.setItem('prog_scroll', String(window.scrollY));
                        window.location.reload();
                    }
                })
                .catch(() => { alert('Erro de conexão ao gravar o fornecedor.'); sel.value = sel.dataset.atual || ''; })
                .finally(() => { sel.disabled = false; });
        });
    </script>
    <script>
        // Fornecedor já definido: duplo clique troca o nome pela lista; sair sem trocar volta o nome
        document.addEventListener('dblclick', function (e) {
            const td = e.target.closest('td.js-forn-trocar');
            if (!td) return;
            const sel = td.querySelector('select.js-fornecedor');
            const texto = td.querySelector('.js-forn-texto');
            if (!sel || !sel.hidden) return;
            if (texto) texto.hidden = true;
            sel.hidden = false;
            sel.focus();
        });
        document.addEventListener('focusout', function (e) {
            const sel = e.target.closest ? e.target.closest('select.js-fornecedor') : null;
            if (!sel) return;
            const td = sel.closest('td.js-forn-trocar');
            const texto = td ? td.querySelector('.js-forn-texto') : null;
            if (!texto) return;
            setTimeout(() => {
                if (sel.disabled || document.activeElement === sel) return;
                sel.value = sel.dataset.atual || sel.value;
                sel.hidden = true;
                texto.hidden = false;
            }, 150);
        });
    </script>
    <script>
        // Liberado ⇄ Bloqueado (sem recarregar a página)
        document.addEventListener('click', function (e) {
            const botao = e.target.closest('button.js-bloqueio');
            if (!botao) return;
            const dados = new URLSearchParams({ acao: 'ajax_alternar_bloqueio', id: botao.dataset.id });
            botao.disabled = true;
            fetch('programacao.php', { method: 'POST', body: dados })
                .then(r => r.json())
                .then(json => {
                    if (!json.ok) { alert(json.erro || 'Erro ao alterar o status.'); return; }
                    botao.classList.toggle('btn-danger', json.bloqueado);
                    botao.classList.toggle('btn-outline-success', !json.bloqueado);
                    botao.textContent = json.bloqueado ? '⛔ Bloqueado' : '✅ Liberado';
                    botao.title = json.bloqueado
                        ? 'Bloqueado: não aparece na Evolução geral nem no Detalhe do componente (o Planejamento continua considerando). Clique para liberar.'
                        : 'Liberado: aparece na Evolução geral e no Detalhe do componente. Clique para bloquear.';
                })
                .catch(() => alert('Erro de conexão ao alterar o status.'))
                .finally(() => { botao.disabled = false; });
        });
    </script>
    <script>
        // Exclusão sem recarregar a página: depois do "OK" na confirmação, apaga
        // via AJAX e só remove a linha da tabela — a tela fica parada onde está.
        document.addEventListener('submit', function (evento) {
            const form = evento.target;
            const acaoInput = form.querySelector('input[name="acao"]');
            if (!acaoInput || acaoInput.value !== 'excluir_programacao') return;
            if (evento.defaultPrevented) return; // clicou em "Cancelar" na confirmação
            evento.preventDefault();

            const botao = form.querySelector('button[type="submit"]');
            if (botao) botao.disabled = true;
            const dados = new URLSearchParams(new FormData(form));
            dados.set('ajax', '1');

            fetch('programacao.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: dados.toString()
            })
                .then(r => r.json())
                .then(json => {
                    if (!json.ok) { alert(json.erro || 'Não foi possível excluir.'); if (botao) botao.disabled = false; return; }
                    const linha = form.closest('tr');
                    if (linha) linha.remove();
                })
                .catch(() => { alert('Erro de conexão ao excluir.'); if (botao) botao.disabled = false; });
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
    <script>
        // Total Pedido (Preço × Quantidade) e Saldo (Quantidade Recebida − Quantidade)
        // são calculados aqui no navegador a partir do texto das células, e recalculados
        // toda vez que Preço, Quantidade ou Quantidade Recebida mudam de valor — inclusive
        // quando a edição vem do inline-edit.js genérico, que só sabe atualizar a própria
        // célula editada e não teria como saber que precisa também atualizar essas duas
        // colunas calculadas. Assim funciona sem precisar recarregar a página.
        window.addEventListener('DOMContentLoaded', function () {
            function parseNumeroBr(texto) {
                if (texto === null || texto === undefined) return null;
                texto = texto.trim();
                if (texto === '' || texto === '—') return null;
                const limpo = texto.replace(/\./g, '').replace(',', '.');
                const numero = parseFloat(limpo);
                return isNaN(numero) ? null : numero;
            }

            function formatarNumeroBr(numero) {
                return numero.toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
            }

            document.querySelectorAll('tbody tr[id^="linha-"]').forEach(function (linha) {
                const celulaPreco = linha.querySelector('td[data-campo="preco"]');
                const celulaQtd = linha.querySelector('td[data-campo="quantidade"]') || linha.children[11];
                const celulaQtdRecebida = linha.querySelector('td[data-campo="quantidade_recebida"]');
                const celulaTotal = linha.querySelector('td.js-total-pedido');
                const celulaSaldo = linha.querySelector('td.js-saldo');

                function recalcular() {
                    const preco = celulaPreco ? parseNumeroBr(celulaPreco.textContent) : null;
                    const qtd = celulaQtd ? parseNumeroBr(celulaQtd.textContent) : null;
                    const qtdRecebida = celulaQtdRecebida ? parseNumeroBr(celulaQtdRecebida.textContent) : null;

                    if (celulaTotal) {
                        celulaTotal.textContent = (preco !== null && qtd !== null)
                            ? formatarNumeroBr(preco * qtd)
                            : '—';
                    }
                    if (celulaSaldo) {
                        celulaSaldo.textContent = formatarNumeroBr((qtdRecebida || 0) - (qtd || 0));
                    }
                }

                [celulaPreco, celulaQtd, celulaQtdRecebida].forEach(function (celula) {
                    if (!celula) return;
                    new MutationObserver(recalcular).observe(celula, {
                        childList: true,
                        characterData: true,
                        subtree: true,
                    });
                });
            });
        });
    </script>
    <script>
        // Período: ao mudar a Data da linha com duplo clique, recalcula o badge na hora
        // (mesma regra do servidor, classificarFrozenZone em mrp_calculo.php):
        // começa a produzir = chegada − Transit Time − Lead Time.
        const DIAS_CHECAR_ANTES = <?php echo (int) MRP_DIAS_CHECAR_ANTES_PRODUCAO; ?>;
        const DIAS_JANELA_CHECAR = <?php echo (int) MRP_DIAS_JANELA_CHECAR; ?>;
        const fmtData = d => String(d.getDate()).padStart(2, '0') + '/' + String(d.getMonth() + 1).padStart(2, '0') + '/' + d.getFullYear();
        const somaDias = (d, n) => { const r = new Date(d); r.setDate(r.getDate() + n); return r; };
        // Trocou o componente: recarrega pra puxar PN/Descrição/Fornecedor/Período/Comprador da BOM (mantém a rolagem)
        document.addEventListener('inline-edit:salvo', function (evento) {
            if (!evento.detail || evento.detail.campo !== 'codigo_componente') return;
            sessionStorage.setItem('prog_scroll', String(window.scrollY));
            setTimeout(() => window.location.reload(), 300);
        });
        (() => {
            const y = sessionStorage.getItem('prog_scroll');
            if (y !== null) { sessionStorage.removeItem('prog_scroll'); window.addEventListener('load', () => window.scrollTo(0, parseInt(y, 10) || 0)); }
        })();
        document.addEventListener('inline-edit:salvo', function (evento) {
            if (!evento.detail || evento.detail.campo !== 'data') return;
            const linha = evento.target.closest('tr');
            const celPeriodo = linha ? linha.querySelector('td.col-periodo') : null;
            if (!celPeriodo || celPeriodo.dataset.lt === '') return;
            const m = String(evento.detail.valorBruto || '').trim().match(/^(\d{1,2})\/(\d{1,2})\/(\d{2,4})$/);
            if (!m) return;
            const ano = m[3].length === 2 ? 2000 + parseInt(m[3], 10) : parseInt(m[3], 10);
            const chegada = new Date(ano, parseInt(m[2], 10) - 1, parseInt(m[1], 10));
            const hoje = new Date(); hoje.setHours(0, 0, 0, 0);
            const lt = parseInt(celPeriodo.dataset.lt, 10) || 0;
            const tt = parseInt(celPeriodo.dataset.tt, 10) || 0;
            const embarque = somaDias(chegada, -tt);
            const producao = somaDias(embarque, -lt);
            const checarIni = somaDias(producao, -DIAS_CHECAR_ANTES);
            const checarFim = somaDias(checarIni, Math.max(0, DIAS_JANELA_CHECAR - 1)); // 5 dias corridos contando o 1º
            let html = '', fim;
            if (hoje >= producao) { html = '<span class="badge badge-firmado">Firmado</span>'; fim = ' — FIRMADO, não pode alterar'; }
            else if (hoje >= checarIni && hoje <= checarFim) { html = '<span class="badge badge-periodo-checar">Checar</span>'; fim = ' — CHECAR: confirmar ou alterar até ' + fmtData(checarFim); }
            else if (hoje < checarIni) { html = '<span class="badge badge-periodo-pendente">Pendente</span>'; fim = ' — pode alterar'; }
            else { html = '<span class="badge badge-periodo-checar">Checar</span>'; fim = ' — CHECAR: confirmar ou alterar — firma em ' + fmtData(producao); }
            celPeriodo.innerHTML = html;
            celPeriodo.title = 'Chegada ' + fmtData(chegada) + ' • embarque ' + fmtData(embarque) + ' (−' + tt + 'd TT)'
                + ' • começa a produzir ' + fmtData(producao) + ' (−' + lt + 'd LT)'
                + ' • Checar a partir de ' + fmtData(checarIni) + fim;
        });
    </script>
</body>
</html>
