<?php
// importacao/processos.php
require_once 'conexao.php';
require_once __DIR__ . '/auth_importacao.php'; // exige login (o mesmo do MRP)

// NCM automático: linha de processo (aberta) com NCM em branco recebe o NCM
// cadastrado em Parâmetros da Importação pro mesmo componente. Só preenche o que
// está vazio — NCM digitado/importado em Processos nunca é sobrescrito. Roda a cada
// abertura da tela, então vale também pra NCM cadastrado depois em Parâmetros.
// (A Commercial Invoice lê o NCM daqui, então ela também passa a sair preenchida.)
try {
    mysqli_query($conn, "
        UPDATE processos p
        JOIN parametros_importacao pi ON TRIM(pi.codigo_componente) = TRIM(p.codigo_componente)
        SET p.ncm = TRIM(pi.ncm)
        WHERE (p.ncm IS NULL OR TRIM(p.ncm) = '')
          AND pi.ncm IS NOT NULL AND TRIM(pi.ncm) <> ''
          AND LOWER(TRIM(COALESCE(p.status, 'aberto'))) <> 'finalizado'
    ");
} catch (Throwable $e) {
    // coluna ncm ainda não criada em parametros_importacao: segue sem preencher
}

// ---------- Comprador = login de quem incluiu a linha (coluna criado_por) ----------
// Mesmo login do MRP (sessão). Sem a coluna no banco, nada é gravado e a coluna
// Comprador segue mostrando o comprador da BOM.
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

function processosTemCriadoPor(mysqli $conn): bool
{
    static $tem = null;
    if ($tem === null) {
        try {
            $res = @mysqli_query($conn, "SHOW COLUMNS FROM processos LIKE 'criado_por'");
            $tem = $res && mysqli_num_rows($res) > 0;
        } catch (Throwable $e) {
            $tem = false;
        }
    }
    return $tem;
}

function h(mixed $valor): string
{
    return htmlspecialchars((string) $valor, ENT_QUOTES, 'UTF-8');
}

function numeroBr($valor, int $decimais = 2): string
{
    return $valor === null || $valor === '' ? '—' : number_format((float) $valor, $decimais, ',', '.');
}

function dataBr(?string $data): string
{
    if ($data === null || $data === '') {
        return '—';
    }
    $obj = DateTimeImmutable::createFromFormat('!Y-m-d', $data);
    return $obj ? $obj->format('d/m/Y') : $data;
}

// Aceita dd/mm/aaaa (formato mais comum vindo de Excel-BR) ou aaaa-mm-dd (ISO).
// Devolve sempre no formato aaaa-mm-dd (o que o banco espera), ou null se não reconhecer.
function parseDataProcessos(string $valor): ?string
{
    $valor = trim($valor);
    if ($valor === '') {
        return null;
    }
    $formatos = ['d/m/Y', 'Y-m-d'];
    foreach ($formatos as $formato) {
        $obj = DateTimeImmutable::createFromFormat('!' . $formato, $valor);
        if ($obj !== false) {
            return $obj->format('Y-m-d');
        }
    }
    return null;
}

// Mesma lógica de parse numérico BR usada no resto do sistema (aceita "1.234,56" e "1234.56").
function parseNumeroBrProcessos(string $valor): ?float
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

function normalizarTextoProcessos(string $texto): string
{
    // O Excel ("CSV UTF-8") grava um BOM invisível no início do arquivo, que
    // gruda na 1ª coluna ("\xEF\xBB\xBFprocesso") e impedia de achar "processo".
    // Remove BOM, espaço não-quebrável e caracteres de largura zero.
    $texto = preg_replace('/^\xEF\xBB\xBF/', '', $texto);
    $texto = str_replace(["\xC2\xA0", "\xE2\x80\x8B", "\xE2\x80\x8C", "\xE2\x80\x8D", "\xEF\xBB\xBF"], ['', '', '', '', ''], $texto);
    $texto = mb_strtolower(trim($texto), 'UTF-8');
    $mapa = [
        'á' => 'a', 'à' => 'a', 'ã' => 'a', 'â' => 'a', 'ä' => 'a',
        'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
        'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i',
        'ó' => 'o', 'ò' => 'o', 'õ' => 'o', 'ô' => 'o', 'ö' => 'o',
        'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u',
        'ç' => 'c', ' ' => '_', '-' => '_',
    ];
    return strtr($texto, $mapa);
}

// Gera o código do processo automaticamente (só usado no cadastro manual —
// a importação de CSV continua trazendo o processo pronto do arquivo).
// Formato: Y + ano(2) + modal(1) + planta(1) + categoria(1) + sequencial(4+)
// Ex.: Y26A1P0001 = Y, 2026, Aéreo, planta terminada em 1, Project, sequencial 0001.
// O sequencial é um contador ÚNICO GERAL (não reinicia por ano/modal/planta/categoria)
// — pega o maior sequencial já usado em qualquer processo gerado nesse formato
// (inclusive os que vieram prontos da planilha, contanto que sigam o mesmo
// formato) e soma 1, então nunca colide mesmo se a combinação se repetir.
// Sempre com no mínimo 4 dígitos (0001, 0002... 0046... 0099, 0100... 0999,
// 1000, 1001...) — cresce sozinho sem zero à esquerda quando passar de 4
// dígitos, e a busca abaixo aceita qualquer quantidade de dígitos no final
// (não só 4), então continua contando certo mesmo depois de passar de 9999.
// Sigla do fornecedor pra categoria RELEASE (tabela siglas_fornecedor, cadastrada
// em ⚙️ Parâmetros). Procura o nome exato; se não achar, aceita o fornecedor que
// CONTÉM o nome cadastrado (ex.: "KURARAY CO., LTD." → KURARAY → KR). Também
// aceita a própria sigla digitada no campo Fornecedor.
function siglaFornecedorRelease(mysqli $conn, string $fornecedor): ?string
{
    $fornecedor = trim($fornecedor);
    if ($fornecedor === '') {
        return null;
    }
    try {
        $stmt = mysqli_prepare($conn, "
            SELECT sigla FROM siglas_fornecedor
            WHERE UPPER(TRIM(fornecedor)) = UPPER(?) OR UPPER(TRIM(sigla)) = UPPER(?)
               OR UPPER(?) LIKE CONCAT('%', UPPER(TRIM(fornecedor)), '%')
            ORDER BY (UPPER(TRIM(fornecedor)) = UPPER(?)) DESC, CHAR_LENGTH(fornecedor) DESC
            LIMIT 1
        ");
        mysqli_stmt_bind_param($stmt, 'ssss', $fornecedor, $fornecedor, $fornecedor, $fornecedor);
        mysqli_stmt_execute($stmt);
        $linha = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);
        return $linha ? strtoupper(trim((string) $linha['sigla'])) : null;
    } catch (Throwable $e) {
        return null; // tabela ainda não criada
    }
}

// Formato RELEASE (produtivo): Y + ano(2) + modal(1) + planta(1) + SIGLA do
// fornecedor (2 letras) + sequencial de 2 dígitos — ex.: Y26S1KR01.
// O sequencial conta POR FORNECEDOR NO ANO (KR01, KR02... e YP01, YP02...),
// independente de modal/planta, e passa pra 3 dígitos depois do 99.
function gerarCodigoRelease(mysqli $conn, string $modalLetra, string $plantaDigito, string $sigla): string
{
    $ano = date('y');
    $padrao = '^Y' . $ano . '[A-Z][0-9]' . $sigla . '[0-9]+$';
    $inicioSeq = 6 + strlen($sigla); // Y + 2 do ano + modal + planta = 5 caracteres
    $stmt = mysqli_prepare($conn, "SELECT MAX(CAST(SUBSTRING(processo, $inicioSeq) AS UNSIGNED)) AS max_seq FROM processos WHERE processo REGEXP ?");
    mysqli_stmt_bind_param($stmt, 's', $padrao);
    mysqli_stmt_execute($stmt);
    $maxSeq = (int) (mysqli_fetch_assoc(mysqli_stmt_get_result($stmt))['max_seq'] ?? 0);
    mysqli_stmt_close($stmt);
    return 'Y' . $ano . $modalLetra . $plantaDigito . $sigla . str_pad((string) ($maxSeq + 1), 2, '0', STR_PAD_LEFT);
}

function gerarCodigoProcesso(mysqli $conn, string $modal, string $planta, string $categoria, string $fornecedor = ''): array
{
    $modalMapa = [
        'aereo' => 'A', 'aéreo' => 'A', 'air' => 'A',
        'sea' => 'S', 'maritimo' => 'S', 'marítimo' => 'S',
        'road' => 'R', 'rodoviario' => 'R', 'rodoviário' => 'R',
        'courrier' => 'C', 'courier' => 'C',
    ];
    $modalChave = mb_strtolower(trim($modal), 'UTF-8');
    if (!isset($modalMapa[$modalChave])) {
        return ['codigo' => null, 'erro' => "Modal \"$modal\" não reconhecido. Use: aereo, sea/maritimo, road ou courier."];
    }
    $modalLetra = $modalMapa[$modalChave];

    $plantaTrim = trim($planta);
    if ($plantaTrim === '' || !ctype_digit(substr($plantaTrim, -1))) {
        return ['codigo' => null, 'erro' => "Planta \"$planta\" inválida — não consegui extrair o dígito final."];
    }
    $plantaDigito = substr($plantaTrim, -1);

    $categoriaMapa = [
        'tooling' => 'T', 'project' => 'P', 'other' => 'O',
    ];
    $categoriaChave = mb_strtolower(trim($categoria), 'UTF-8');
    if ($categoriaChave === 'release') {
        $sigla = siglaFornecedorRelease($conn, $fornecedor);
        if (trim($fornecedor) === '') {
            return ['codigo' => null, 'erro' => 'Release: preencha o Fornecedor (o código usa a sigla dele).'];
        }
        if ($sigla === null) {
            return ['codigo' => null, 'erro' => "Release: o fornecedor \"$fornecedor\" não tem sigla cadastrada em ⚙️ Parâmetros (Siglas de fornecedor)."];
        }
        return ['codigo' => gerarCodigoRelease($conn, $modalLetra, $plantaDigito, $sigla), 'erro' => null];
    }
    if (!isset($categoriaMapa[$categoriaChave])) {
        return ['codigo' => null, 'erro' => "Categoria \"$categoria\" não reconhecida. Use: tooling, project, other ou release."];
    }
    $categoriaLetra = $categoriaMapa[$categoriaChave];

    $ano = date('y'); // 2 dígitos

    // Maior sequencial já usado em qualquer processo no formato
    // Y+AA+letra+dígito+letra+dígitos, sem filtrar por ano/modal/planta/
    // categoria — é um contador único pra todos. O prefixo (Y+ano+modal+
    // planta+categoria) sempre tem 6 caracteres fixos, então SUBSTRING a
    // partir da posição 7 pega o sequencial inteiro — 3, 4, 5 dígitos, tanto
    // faz — em vez de travar num tamanho fixo (era isso que fazia o contador
    // "esquecer" os códigos assim que passassem de 999/9999).
    $resultado = mysqli_query($conn, "
        SELECT MAX(CAST(SUBSTRING(processo, 7) AS UNSIGNED)) AS max_seq
        FROM processos
        WHERE processo REGEXP '^Y[0-9]{2}[A-Z][0-9][A-Z][0-9]+$'
    ");
    $maxSeq = (int) (mysqli_fetch_assoc($resultado)['max_seq'] ?? 0);
    $proximoSeq = $maxSeq + 1;

    $codigo = 'Y' . $ano . $modalLetra . $plantaDigito . $categoriaLetra . str_pad((string) $proximoSeq, 4, '0', STR_PAD_LEFT);
    return ['codigo' => $codigo, 'erro' => null];
}

// ---------- Preview do código do processo (AJAX, antes de salvar) ----------
// Chama a mesma gerarCodigoProcesso() usada no cadastro de verdade, só que
// sem gravar nada — é só pra mostrar na tela o que o código VAI ficar, à
// medida que Modal/Planta/Categoria vão sendo preenchidos. O sequencial é
// sempre "o maior já usado + 1" na hora da consulta, então esse preview pode
// mudar se outra pessoa cadastrar um processo entre o preview e o Salvar de
// verdade — por isso o código final de fato só é gerado (e gravado) no
// cadastro_manual abaixo, nunca reaproveitando o que veio desse preview.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'ajax_preview_codigo_processo') {
    header('Content-Type: application/json; charset=UTF-8');

    $modalPreview = trim($_POST['modal'] ?? '');
    $plantaPreview = trim($_POST['planta'] ?? '');
    $categoriaPreview = trim($_POST['categoria'] ?? '');
    $fornecedorPreview = trim($_POST['fornecedor'] ?? '');

    if ($modalPreview === '' || $plantaPreview === '' || $categoriaPreview === '') {
        echo json_encode(['ok' => false, 'erro' => 'Preencha Categoria, Planta e Modal pra ver o código.']);
        exit;
    }

    $geracaoPreview = gerarCodigoProcesso($conn, $modalPreview, $plantaPreview, $categoriaPreview, $fornecedorPreview);
    if ($geracaoPreview['codigo'] === null) {
        echo json_encode(['ok' => false, 'erro' => $geracaoPreview['erro']]);
        exit;
    }

    echo json_encode(['ok' => true, 'codigo' => $geracaoPreview['codigo']]);
    exit;
}

// ---------- Descrição do componente pela BOM do MRP (AJAX) ----------
// Os bancos são diferentes: abre uma conexão só de leitura com o MRP usando
// as mesmas credenciais MRP_DB_* do confirmar_entrega.php / commercial_invoice.php.
// Prefere a descrição de linhas com MRP ≠ N; se só houver linhas N, usa elas.
// Se não achar (ou o MRP estiver fora), devolve null e o campo fica livre.
if (isset($_GET['ajax']) && $_GET['ajax'] === 'descricao_bom') {
    header('Content-Type: application/json; charset=UTF-8');
    $codigoBusca = trim($_GET['codigo'] ?? '');
    $descricaoBom = null;
    if ($codigoBusca !== '') {
        try {
            $hostMrp = getenv('MRP_DB_HOST') ?: '';
            $userMrp = getenv('MRP_DB_USER') ?: '';
            $passMrp = getenv('MRP_DB_PASSWORD') ?: '';
            if ($hostMrp !== '' && $userMrp !== '' && $passMrp !== '') {
                $connMrp = mysqli_init();
                mysqli_options($connMrp, MYSQLI_OPT_CONNECT_TIMEOUT, 8);
                mysqli_ssl_set($connMrp, null, null, getenv('MRP_DB_SSL_CA') ?: '/etc/ssl/certs/ca-certificates.crt', null, null);
                mysqli_real_connect($connMrp, $hostMrp, $userMrp, $passMrp, getenv('MRP_DB_NAME') ?: 'controle_mrp', (int) (getenv('MRP_DB_PORT') ?: 4000), null, MYSQLI_CLIENT_SSL);
                mysqli_set_charset($connMrp, 'utf8mb4');
                $stmtBom = mysqli_prepare($connMrp, "
                    SELECT COALESCE(
                        MAX(CASE WHEN mrp IS NULL OR UPPER(TRIM(mrp)) <> 'N' THEN NULLIF(TRIM(descricao), '') END),
                        MAX(NULLIF(TRIM(descricao), ''))
                    ) AS descricao
                    FROM bomnova
                    WHERE TRIM(codigo_componente) = ?
                ");
                mysqli_stmt_bind_param($stmtBom, 's', $codigoBusca);
                mysqli_stmt_execute($stmtBom);
                $descricaoBom = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtBom))['descricao'] ?? null;
                mysqli_stmt_close($stmtBom);
                mysqli_close($connMrp);
            }
        } catch (Throwable $erroBom) {
            error_log('Busca de descrição na BOM do MRP falhou: ' . $erroBom->getMessage());
        }
    }
    echo json_encode(['descricao' => $descricaoBom]);
    exit;
}

$mensagens = [];

// ---------- Produção só altera as linhas que ELE incluiu (Comprador = login dele) ----------
// Linha sem criado_por (antiga) qualquer um altera. Vale no servidor, não só na tela.
//  - ações de uma linha (editar, estoque sim/não, excluir): checa a linha;
//  - cancelar/reabrir o processo inteiro: só se TODAS as linhas forem dele (ou sem dono);
//  - atualização em massa: tratada lá (pula as dos outros).
$condDonoProc = processosTemCriadoPor($conn) ? condicaoDonoSql($conn, 'criado_por') : '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $condDonoProc !== '') {
    $acaoDono = (string) ($_POST['acao'] ?? '');
    $bloqueiaDono = null;
    if (in_array($acaoDono, ['ajax_toggle_controla_estoque', 'toggle_controla_estoque', 'excluir_processo', 'ajax_editar_campo'], true)) {
        $idDono = (int) ($_POST['id'] ?? 0);
        $stmtDono = mysqli_prepare($conn, "SELECT criado_por FROM processos WHERE id = ?");
        mysqli_stmt_bind_param($stmtDono, 'i', $idDono);
        mysqli_stmt_execute($stmtDono);
        $donoP = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtDono));
        mysqli_stmt_close($stmtDono);
        if ($donoP && !podeAlterarRegistroDe($donoP['criado_por'] ?? null)) {
            $bloqueiaDono = 'Linha de ' . trim((string) $donoP['criado_por']) . ' — seu acesso é Produção: você só pode alterar as linhas que você incluiu.';
        }
    } elseif (in_array($acaoDono, ['ajax_toggle_status_processo', 'toggle_status_processo'], true)) {
        $procDono = trim((string) ($_POST['processo'] ?? ''));
        $stmtDono = mysqli_prepare($conn, "SELECT COUNT(*) AS n FROM processos WHERE processo = ? AND NOT (1 = 1{$condDonoProc})");
        mysqli_stmt_bind_param($stmtDono, 's', $procDono);
        mysqli_stmt_execute($stmtDono);
        $outrosDono = (int) (mysqli_fetch_assoc(mysqli_stmt_get_result($stmtDono))['n'] ?? 0);
        mysqli_stmt_close($stmtDono);
        if ($outrosDono > 0) {
            $bloqueiaDono = "O processo $procDono tem $outrosDono linha(s) de outra pessoa — seu acesso é Produção: só pode cancelar/reabrir processo que for todo seu.";
        }
    }
    if ($bloqueiaDono !== null) {
        if (str_starts_with($acaoDono, 'ajax')) {
            header('Content-Type: application/json; charset=UTF-8');
            http_response_code(403);
            echo json_encode(['ok' => false, 'erro' => $bloqueiaDono]);
            exit;
        }
        header('Location: processos.php?bloq_dono=' . rawurlencode($bloqueiaDono));
        exit;
    }
}
$importados = 0;
$erros = 0;

// ---------- Toggle Aberto / Cancelado (AJAX — sem recarregar a página) ----------
// Mesma regra da versão com reload abaixo, só que devolve JSON pra JS trocar
// a badge no lugar, sem sair da posição de scroll.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'ajax_toggle_status_processo') {
    header('Content-Type: application/json; charset=UTF-8');

    $processoToggle = trim($_POST['processo'] ?? '');
    if ($processoToggle === '') {
        echo json_encode(['ok' => false, 'erro' => 'Processo inválido.']);
        exit;
    }

    $stmtAtual = mysqli_prepare($conn, "SELECT status FROM processos WHERE processo = ? ORDER BY (LOWER(TRIM(COALESCE(status, ''))) = 'finalizado'), id LIMIT 1");
    mysqli_stmt_bind_param($stmtAtual, 's', $processoToggle);
    mysqli_stmt_execute($stmtAtual);
    $statusAtual = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtAtual))['status'] ?? 'aberto';
    mysqli_stmt_close($stmtAtual);

    if (strtolower(trim($statusAtual)) === 'finalizado') {
        echo json_encode(['ok' => false, 'erro' => 'Esse processo já foi finalizado (entrega confirmada) — não é possível cancelar nem reabrir.']);
        exit;
    }

    $novoStatus = strtolower(trim($statusAtual)) === 'cancelado' ? 'aberto' : 'cancelado';

    $stmtUpdateProc = mysqli_prepare($conn, "UPDATE processos SET status = ? WHERE processo = ? AND LOWER(TRIM(COALESCE(status, ''))) <> 'finalizado'");
    mysqli_stmt_bind_param($stmtUpdateProc, 'ss', $novoStatus, $processoToggle);
    mysqli_stmt_execute($stmtUpdateProc);
    mysqli_stmt_close($stmtUpdateProc);

    $stmtUpdatePag = mysqli_prepare($conn, "UPDATE pagamento SET status = ? WHERE processo = ?");
    mysqli_stmt_bind_param($stmtUpdatePag, 'ss', $novoStatus, $processoToggle);
    mysqli_stmt_execute($stmtUpdatePag);
    mysqli_stmt_close($stmtUpdatePag);

    echo json_encode([
        'ok' => true,
        'texto' => $novoStatus === 'cancelado' ? 'Cancelado' : 'Aberto',
        'classe' => $novoStatus === 'cancelado' ? 'status-critico' : 'status-atencao',
    ]);
    exit;
}

// ---------- Toggle Controla Estoque (AJAX — sem recarregar a página) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'ajax_toggle_controla_estoque') {
    header('Content-Type: application/json; charset=UTF-8');

    $idToggle = (int) ($_POST['id'] ?? 0);
    if ($idToggle <= 0) {
        echo json_encode(['ok' => false, 'erro' => 'Registro inválido.']);
        exit;
    }

    $stmtAtualCE = mysqli_prepare($conn, "SELECT controla_estoque, status FROM processos WHERE id = ?");
    mysqli_stmt_bind_param($stmtAtualCE, 'i', $idToggle);
    mysqli_stmt_execute($stmtAtualCE);
    $linhaAtualCE = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtAtualCE));
    mysqli_stmt_close($stmtAtualCE);

    if (!$linhaAtualCE) {
        echo json_encode(['ok' => false, 'erro' => 'Registro não encontrado.']);
        exit;
    }
    if (strtolower(trim((string) $linhaAtualCE['status'])) === 'finalizado') {
        echo json_encode(['ok' => false, 'erro' => 'Esse item já foi finalizado (entrega confirmada) — não é possível mudar o controle de estoque agora.']);
        exit;
    }

    $novoControla = strtolower(trim((string) $linhaAtualCE['controla_estoque'])) === 'sim' ? 'nao' : 'sim';
    $stmtToggleCE = mysqli_prepare($conn, "UPDATE processos SET controla_estoque = ? WHERE id = ?");
    mysqli_stmt_bind_param($stmtToggleCE, 'si', $novoControla, $idToggle);
    mysqli_stmt_execute($stmtToggleCE);
    mysqli_stmt_close($stmtToggleCE);

    echo json_encode([
        'ok' => true,
        'texto' => $novoControla === 'sim' ? 'Sim' : 'Não',
        'classe' => $novoControla === 'sim' ? 'status-ok' : 'status-sem_demanda',
    ]);
    exit;
}

// ---------- Toggle Aberto / Cancelado ----------
// Age por "processo" (não por id de uma linha só), porque um mesmo processo
// pode ter várias linhas (vários componentes) — cancelar o processo cancela
// todas elas juntas, e também "alimenta" (cascata) o status em Pagamento.
// O Follow não guarda cópia do status — ele mostra ao vivo, direto de
// Processos, então não precisa de cascata lá.
// Uma vez "finalizado" (via confirmar_entrega.php), o botão trava — não dá
// pra cancelar nem reabrir um processo que já foi entregue de verdade.
// (Mantido como fallback caso o JS não carregue — recarrega a página normalmente.)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'toggle_status_processo') {
    $processoToggle = trim($_POST['processo'] ?? '');
    if ($processoToggle === '') {
        $mensagens[] = '❌ Processo inválido.';
    } else {
        $stmtAtual = mysqli_prepare($conn, "SELECT status FROM processos WHERE processo = ? ORDER BY (LOWER(TRIM(COALESCE(status, ''))) = 'finalizado'), id LIMIT 1");
        mysqli_stmt_bind_param($stmtAtual, 's', $processoToggle);
        mysqli_stmt_execute($stmtAtual);
        $statusAtual = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtAtual))['status'] ?? 'aberto';
        mysqli_stmt_close($stmtAtual);

        if (strtolower(trim($statusAtual)) === 'finalizado') {
            $mensagens[] = '❌ Esse processo já foi finalizado (entrega confirmada) — não é possível cancelar nem reabrir.';
        } else {
            $novoStatus = strtolower(trim($statusAtual)) === 'cancelado' ? 'aberto' : 'cancelado';

            $stmtUpdateProc = mysqli_prepare($conn, "UPDATE processos SET status = ? WHERE processo = ? AND LOWER(TRIM(COALESCE(status, ''))) <> 'finalizado'");
            mysqli_stmt_bind_param($stmtUpdateProc, 'ss', $novoStatus, $processoToggle);
            mysqli_stmt_execute($stmtUpdateProc);
            mysqli_stmt_close($stmtUpdateProc);

            // Cascata pro Pagamento (guarda uma cópia do status, não é ao vivo)
            $stmtUpdatePag = mysqli_prepare($conn, "UPDATE pagamento SET status = ? WHERE processo = ?");
            mysqli_stmt_bind_param($stmtUpdatePag, 'ss', $novoStatus, $processoToggle);
            mysqli_stmt_execute($stmtUpdatePag);
            mysqli_stmt_close($stmtUpdatePag);

            $paginaVolta = (int) ($_POST['pagina_atual'] ?? 1);
            $buscaVolta = (string) ($_POST['busca_atual'] ?? '');
            $plantaVolta = (string) ($_POST['planta_atual'] ?? '');
            $componenteVolta = (string) ($_POST['componente_atual'] ?? '');
            $categoriaVolta = (string) ($_POST['categoria_atual'] ?? '');
            $fornecedorVolta = (string) ($_POST['fornecedor_atual'] ?? '');
            $statusVolta = (string) ($_POST['status_atual'] ?? '');
            header('Location: processos.php?pagina=' . $paginaVolta . '&busca=' . urlencode($buscaVolta) . '&planta=' . urlencode($plantaVolta) . '&componente=' . urlencode($componenteVolta) . '&categoria=' . urlencode($categoriaVolta) . '&fornecedor=' . urlencode($fornecedorVolta) . '&status=' . urlencode($statusVolta) . '&status_alterado=1');
            exit;
        }
    }
}

// ---------- Toggle Controla Estoque (Sim / Não) ----------
// Diferente do toggle de Status acima, esse age por LINHA específica (id),
// não pelo processo inteiro — porque um mesmo processo pode ter itens que
// controlam estoque (entram na fila do Confirmar Entrega) e itens que não
// controlam (tooling, amostra), misturados.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'toggle_controla_estoque') {
    $idToggle = (int) ($_POST['id'] ?? 0);
    if ($idToggle <= 0) {
        $mensagens[] = '❌ Registro inválido.';
    } else {
        $stmtAtualCE = mysqli_prepare($conn, "SELECT controla_estoque, status FROM processos WHERE id = ?");
        mysqli_stmt_bind_param($stmtAtualCE, 'i', $idToggle);
        mysqli_stmt_execute($stmtAtualCE);
        $linhaAtualCE = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtAtualCE));
        mysqli_stmt_close($stmtAtualCE);

        if (!$linhaAtualCE) {
            $mensagens[] = '❌ Registro não encontrado.';
        } elseif (strtolower(trim((string) $linhaAtualCE['status'])) === 'finalizado') {
            $mensagens[] = '❌ Esse item já foi finalizado (entrega confirmada) — não é possível mudar o controle de estoque agora.';
        } else {
            $novoControla = strtolower(trim((string) $linhaAtualCE['controla_estoque'])) === 'sim' ? 'nao' : 'sim';
            $stmtToggleCE = mysqli_prepare($conn, "UPDATE processos SET controla_estoque = ? WHERE id = ?");
            mysqli_stmt_bind_param($stmtToggleCE, 'si', $novoControla, $idToggle);
            mysqli_stmt_execute($stmtToggleCE);
            mysqli_stmt_close($stmtToggleCE);

            $paginaVolta = (int) ($_POST['pagina_atual'] ?? 1);
            $buscaVolta = (string) ($_POST['busca_atual'] ?? '');
            $plantaVolta = (string) ($_POST['planta_atual'] ?? '');
            $componenteVolta = (string) ($_POST['componente_atual'] ?? '');
            $categoriaVolta = (string) ($_POST['categoria_atual'] ?? '');
            $fornecedorVolta = (string) ($_POST['fornecedor_atual'] ?? '');
            $statusVolta = (string) ($_POST['status_atual'] ?? '');
            header('Location: processos.php?pagina=' . $paginaVolta . '&busca=' . urlencode($buscaVolta) . '&planta=' . urlencode($plantaVolta) . '&componente=' . urlencode($componenteVolta) . '&categoria=' . urlencode($categoriaVolta) . '&fornecedor=' . urlencode($fornecedorVolta) . '&status=' . urlencode($statusVolta) . '&controla_alterado=1');
            exit;
        }
    }
}

// ---------- Excluir ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'excluir_processo') {
    $idExcluir = (int) ($_POST['id'] ?? 0);
    $excluiuProc = 0;
    if ($idExcluir > 0) {
        // Linha FINALIZADA (entrega confirmada, já lançada no estoque do MRP) não é excluída
        $stmtExcluir = mysqli_prepare($conn, "DELETE FROM processos WHERE id = ? AND LOWER(TRIM(COALESCE(status, ''))) <> 'finalizado'");
        mysqli_stmt_bind_param($stmtExcluir, 'i', $idExcluir);
        mysqli_stmt_execute($stmtExcluir);
        $excluiuProc = mysqli_stmt_affected_rows($stmtExcluir) > 0 ? 1 : 0;
        mysqli_stmt_close($stmtExcluir);
    }
    $paginaVolta = (int) ($_POST['pagina_atual'] ?? 1);
    $buscaVolta = (string) ($_POST['busca_atual'] ?? '');
    $plantaVolta = (string) ($_POST['planta_atual'] ?? '');
    $componenteVolta = (string) ($_POST['componente_atual'] ?? '');
    $categoriaVolta = (string) ($_POST['categoria_atual'] ?? '');
    $fornecedorVolta = (string) ($_POST['fornecedor_atual'] ?? '');
    $statusVolta = (string) ($_POST['status_atual'] ?? '');
    header('Location: processos.php?pagina=' . $paginaVolta . '&busca=' . urlencode($buscaVolta) . '&planta=' . urlencode($plantaVolta) . '&componente=' . urlencode($componenteVolta) . '&categoria=' . urlencode($categoriaVolta) . '&fornecedor=' . urlencode($fornecedorVolta) . '&status=' . urlencode($statusVolta) . '&excluido=' . $excluiuProc);
    exit;
}

// ---------- Atualização em massa (por Processo ou PO) ----------
// Age em TODAS as linhas do Processo ou da PO informados (busca exata, sem
// diferenciar maiúscula/minúscula). Linhas já FINALIZADAS (entrega confirmada)
// nunca são alteradas nem excluídas — são só contadas no aviso.
//   excluir  → apaga as linhas (Follow/Pagamento não são mexidos)
//   data     → troca a Solicitação
//   po       → preenche/troca o PO
//   processo → troca o código do Processo. Alvo = Processo: renomeia o
//              processo inteiro (e leva junto Follow, Pagamento e Comparativos);
//              bloqueia se tiver linha finalizada ou se o novo código já existir.
//              Alvo = PO: passa as linhas abertas da PO pro processo informado
//              (Follow/Pagamento não mudam).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'massa_processos') {
    $alvoTipo = ($_POST['alvo_tipo'] ?? '') === 'po' ? 'po' : 'processo';
    $alvoValor = trim((string) ($_POST['alvo_valor'] ?? ''));
    $operacaoMassa = (string) ($_POST['operacao_massa'] ?? '');
    $valorMassa = trim((string) ($_POST['valor_massa'] ?? ''));
    $rotuloAlvo = ($alvoTipo === 'po' ? 'PO' : 'Processo') . " \"$alvoValor\"";

    $erroMassa = null;
    if ($alvoValor === '' || !in_array($operacaoMassa, ['excluir', 'data', 'po', 'processo', 'cancelar', 'reabrir', 'estoque_sim', 'estoque_nao'], true)) {
        $erroMassa = 'Informe o Processo ou a PO e escolha a ação.';
    } elseif ($operacaoMassa === 'data') {
        $valorMassa = parseDataProcessos($valorMassa);
        if ($valorMassa === null) { $erroMassa = 'Data inválida. Use dd/mm/aaaa.'; }
    } elseif ($operacaoMassa === 'po' && $valorMassa === '') {
        $erroMassa = 'Informe o PO.';
    } elseif ($operacaoMassa === 'processo') {
        $valorMassa = mb_strtoupper($valorMassa, 'UTF-8');
        if ($valorMassa === '') {
            $erroMassa = 'Informe o novo Processo.';
        } elseif ($alvoTipo === 'processo' && $valorMassa === mb_strtoupper($alvoValor, 'UTF-8')) {
            $erroMassa = 'O novo Processo é igual ao atual.';
        } else {
            $stmtDest = mysqli_prepare($conn, "SELECT COUNT(*) AS n, SUM(CASE WHEN LOWER(TRIM(COALESCE(status, ''))) IN ('finalizado', 'cancelado') THEN 1 ELSE 0 END) AS fechadas FROM processos WHERE UPPER(TRIM(processo)) = ?");
            mysqli_stmt_bind_param($stmtDest, 's', $valorMassa);
            mysqli_stmt_execute($stmtDest);
            $dest = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtDest));
            mysqli_stmt_close($stmtDest);
            if ($alvoTipo === 'processo' && (int) $dest['n'] > 0) {
                $erroMassa = "Já existe o processo \"$valorMassa\" — pra não misturar Follow/Pagamento, a troca foi bloqueada.";
            } elseif ((int) $dest['n'] > 0 && (int) $dest['fechadas'] > 0) {
                $erroMassa = "O processo de destino \"$valorMassa\" está finalizado/cancelado.";
            }
        }
    }

    if ($erroMassa !== null) {
        $mensagens[] = '❌ ' . $erroMassa;
    } else {
        $colunaAlvo = $alvoTipo === 'po' ? 'po' : 'processo';
        $condAlvo = "UPPER(TRIM(COALESCE($colunaAlvo, ''))) = ?";
        $condAberto = "LOWER(TRIM(COALESCE(status, ''))) <> 'finalizado'";
        $alvoUpper = mb_strtoupper($alvoValor, 'UTF-8');

        $stmtConta = mysqli_prepare($conn, "SELECT COUNT(*) AS total, SUM(CASE WHEN $condAberto THEN 0 ELSE 1 END) AS finalizadas FROM processos WHERE $condAlvo");
        mysqli_stmt_bind_param($stmtConta, 's', $alvoUpper);
        mysqli_stmt_execute($stmtConta);
        $conta = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtConta));
        mysqli_stmt_close($stmtConta);
        $finalizadasMassa = (int) ($conta['finalizadas'] ?? 0);
        // Produção: linhas de outra pessoa nesse Processo/PO são puladas
        $puladosMassa = 0;
        if ($condDonoProc !== '') {
            $stmtPulM = mysqli_prepare($conn, "SELECT COUNT(*) AS n FROM processos WHERE $condAlvo AND $condAberto AND NOT (1 = 1{$condDonoProc})");
            mysqli_stmt_bind_param($stmtPulM, 's', $alvoUpper);
            mysqli_stmt_execute($stmtPulM);
            $puladosMassa = (int) (mysqli_fetch_assoc(mysqli_stmt_get_result($stmtPulM))['n'] ?? 0);
            mysqli_stmt_close($stmtPulM);
        }

        if ((int) ($conta['total'] ?? 0) === 0) {
            $mensagens[] = "❌ Nenhuma linha encontrada para $rotuloAlvo.";
        } elseif ($puladosMassa > 0 && $alvoTipo === 'processo' && in_array($operacaoMassa, ['processo', 'cancelar', 'reabrir'], true)) {
            $mensagens[] = "🔒 $rotuloAlvo tem $puladosMassa linha(s) de outra pessoa — seu acesso é Produção: trocar o código, cancelar ou reabrir só vale pra processo que for todo seu.";
        } elseif ($operacaoMassa === 'processo' && $alvoTipo === 'processo' && $finalizadasMassa > 0) {
            $mensagens[] = "❌ $rotuloAlvo tem $finalizadasMassa linha(s) finalizada(s) — não dá pra trocar o código só de parte do processo.";
        } else {
            $sqlMassa = [
                'excluir'  => "DELETE FROM processos WHERE $condAlvo AND $condAberto",
                'data'     => "UPDATE processos SET solicitacao = ? WHERE $condAlvo AND $condAberto",
                'po'       => "UPDATE processos SET po = ? WHERE $condAlvo AND $condAberto",
                'processo' => "UPDATE processos SET processo = ? WHERE $condAlvo AND $condAberto",
                // Cancelar só mexe em quem não está cancelado; Reabrir só nos cancelados
                'cancelar' => "UPDATE processos SET status = 'cancelado' WHERE $condAlvo AND $condAberto AND LOWER(TRIM(COALESCE(status, ''))) <> 'cancelado'",
                'reabrir'  => "UPDATE processos SET status = 'aberto' WHERE $condAlvo AND LOWER(TRIM(COALESCE(status, ''))) = 'cancelado'",
                'estoque_sim' => "UPDATE processos SET controla_estoque = 'sim' WHERE $condAlvo AND $condAberto AND LOWER(TRIM(COALESCE(controla_estoque, ''))) <> 'sim'",
                'estoque_nao' => "UPDATE processos SET controla_estoque = 'nao' WHERE $condAlvo AND $condAberto AND LOWER(TRIM(COALESCE(controla_estoque, ''))) <> 'nao'",
            ][$operacaoMassa] . $condDonoProc;
            mysqli_begin_transaction($conn);
            try {
                $stmtMassa = mysqli_prepare($conn, $sqlMassa);
                if (in_array($operacaoMassa, ['excluir', 'cancelar', 'reabrir', 'estoque_sim', 'estoque_nao'], true)) {
                    mysqli_stmt_bind_param($stmtMassa, 's', $alvoUpper);
                } else {
                    mysqli_stmt_bind_param($stmtMassa, 'ss', $valorMassa, $alvoUpper);
                }
                mysqli_stmt_execute($stmtMassa);
                $afetadasMassa = mysqli_stmt_affected_rows($stmtMassa);
                mysqli_stmt_close($stmtMassa);

                // Renomeou o processo inteiro → leva junto Follow, Pagamento e Comparativos
                if ($operacaoMassa === 'processo' && $alvoTipo === 'processo') {
                    foreach (['follow', 'pagamento', 'comparativos'] as $tabelaRef) {
                        try {
                            $stmtRef = mysqli_prepare($conn, "UPDATE `$tabelaRef` SET processo = ? WHERE UPPER(TRIM(processo)) = ?");
                            mysqli_stmt_bind_param($stmtRef, 'ss', $valorMassa, $alvoUpper);
                            mysqli_stmt_execute($stmtRef);
                            mysqli_stmt_close($stmtRef);
                        } catch (Throwable $erroRef) {
                            error_log("Trocar processo em $tabelaRef: " . $erroRef->getMessage());
                        }
                    }
                }
                // Cancelar/Reabrir o processo inteiro → Pagamento acompanha (igual ao botão da tabela)
                if (in_array($operacaoMassa, ['cancelar', 'reabrir'], true) && $alvoTipo === 'processo') {
                    $novoStatusPag = $operacaoMassa === 'cancelar' ? 'cancelado' : 'aberto';
                    try {
                        $stmtPagM = mysqli_prepare($conn, "UPDATE pagamento SET status = ? WHERE UPPER(TRIM(processo)) = ?");
                        mysqli_stmt_bind_param($stmtPagM, 'ss', $novoStatusPag, $alvoUpper);
                        mysqli_stmt_execute($stmtPagM);
                        mysqli_stmt_close($stmtPagM);
                    } catch (Throwable $erroPagM) {
                        error_log('Cancelar em massa (pagamento): ' . $erroPagM->getMessage());
                    }
                }
                mysqli_commit($conn);

                $descricaoAcao = [
                    'cancelar' => 'linha(s) canceladas' . ($alvoTipo === 'processo' ? ' (Pagamento também)' : ''),
                    'reabrir'  => 'linha(s) reabertas' . ($alvoTipo === 'processo' ? ' (Pagamento também)' : ''),
                    'estoque_sim' => 'linha(s) com Estoque = Sim',
                    'estoque_nao' => 'linha(s) com Estoque = Não',
                    'excluir'  => 'linha(s) excluída(s)',
                    'data'     => 'linha(s) com Solicitação alterada para ' . dataBr($valorMassa),
                    'po'       => "linha(s) com PO = $valorMassa",
                    'processo' => "linha(s) passaram para o processo $valorMassa" . ($alvoTipo === 'processo' ? ' (Follow/Pagamento também)' : ''),
                ][$operacaoMassa];
                $mensagens[] = "✅ $rotuloAlvo: $afetadasMassa $descricaoAcao."
                    . ($finalizadasMassa > 0 ? " $finalizadasMassa linha(s) finalizada(s) não foram alteradas." : '')
                    . ($puladosMassa > 0 ? " 🔒 $puladosMassa linha(s) de outra pessoa não foram alteradas (acesso Produção)." : '');
            } catch (Throwable $erroExec) {
                mysqli_rollback($conn);
                $mensagens[] = '❌ Erro na atualização em massa: ' . $erroExec->getMessage();
            }
        }
    }
}

// ---------- Trocar o código do Processo (duplo clique na coluna Processo) ----------
// Renomeia o processo INTEIRO (todas as linhas) e leva junto Follow, Pagamento e
// Comparativos — mesma regra da Atualização em massa "Trocar Processo".
// Bloqueia: processo com linha finalizada, código novo que já existe e (Produção)
// processo com linha de outra pessoa.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'ajax_renomear_processo') {
    header('Content-Type: application/json; charset=UTF-8');
    $procAtual = trim((string) ($_POST['processo_atual'] ?? ''));
    $procNovo = mb_strtoupper(trim((string) ($_POST['processo_novo'] ?? '')), 'UTF-8');
    $atualUpper = mb_strtoupper($procAtual, 'UTF-8');
    if ($procAtual === '' || $procNovo === '') {
        echo json_encode(['ok' => false, 'erro' => 'Informe o novo código do processo.']);
        exit;
    }
    if ($procNovo === $atualUpper) {
        echo json_encode(['ok' => true, 'novo' => $procAtual, 'sem_mudanca' => true]);
        exit;
    }
    $stmtR = mysqli_prepare($conn, "SELECT COUNT(*) AS n,
            SUM(CASE WHEN LOWER(TRIM(COALESCE(status, ''))) = 'finalizado' THEN 1 ELSE 0 END) AS fin
        FROM processos WHERE UPPER(TRIM(processo)) = ?");
    mysqli_stmt_bind_param($stmtR, 's', $atualUpper);
    mysqli_stmt_execute($stmtR);
    $infoR = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtR));
    mysqli_stmt_close($stmtR);
    if ((int) ($infoR['n'] ?? 0) === 0) {
        echo json_encode(['ok' => false, 'erro' => "Processo \"$procAtual\" não encontrado."]);
        exit;
    }
    if ((int) ($infoR['fin'] ?? 0) > 0) {
        echo json_encode(['ok' => false, 'erro' => "O processo $procAtual tem linha finalizada (entrega confirmada) — o código não pode mais ser trocado."]);
        exit;
    }
    if ($condDonoProc !== '') {
        $stmtDR = mysqli_prepare($conn, "SELECT COUNT(*) AS n FROM processos WHERE UPPER(TRIM(processo)) = ? AND NOT (1 = 1{$condDonoProc})");
        mysqli_stmt_bind_param($stmtDR, 's', $atualUpper);
        mysqli_stmt_execute($stmtDR);
        $outrosR = (int) (mysqli_fetch_assoc(mysqli_stmt_get_result($stmtDR))['n'] ?? 0);
        mysqli_stmt_close($stmtDR);
        if ($outrosR > 0) {
            echo json_encode(['ok' => false, 'erro' => "O processo $procAtual tem $outrosR linha(s) de outra pessoa — seu acesso é Produção: só pode trocar o código de processo que for todo seu."]);
            exit;
        }
    }
    $stmtEx = mysqli_prepare($conn, "SELECT COUNT(*) AS n FROM processos WHERE UPPER(TRIM(processo)) = ?");
    mysqli_stmt_bind_param($stmtEx, 's', $procNovo);
    mysqli_stmt_execute($stmtEx);
    $jaExisteR = (int) (mysqli_fetch_assoc(mysqli_stmt_get_result($stmtEx))['n'] ?? 0) > 0;
    mysqli_stmt_close($stmtEx);
    if ($jaExisteR) {
        echo json_encode(['ok' => false, 'erro' => "Já existe o processo $procNovo — pra não misturar Follow/Pagamento, a troca foi bloqueada. (Pra juntar linhas num processo existente, use Atualização em massa por PO.)"]);
        exit;
    }
    mysqli_begin_transaction($conn);
    try {
        foreach (['processos', 'follow', 'pagamento', 'comparativos'] as $tabelaR) {
            try {
                $stmtUpR = mysqli_prepare($conn, "UPDATE `$tabelaR` SET processo = ? WHERE UPPER(TRIM(processo)) = ?");
                mysqli_stmt_bind_param($stmtUpR, 'ss', $procNovo, $atualUpper);
                mysqli_stmt_execute($stmtUpR);
                mysqli_stmt_close($stmtUpR);
            } catch (Throwable $erroTabR) {
                if ($tabelaR === 'processos') { throw $erroTabR; }
                error_log("Trocar processo em $tabelaR: " . $erroTabR->getMessage()); // tabela opcional
            }
        }
        mysqli_commit($conn);
    } catch (Throwable $erroR) {
        mysqli_rollback($conn);
        echo json_encode(['ok' => false, 'erro' => 'Erro ao trocar o processo: ' . $erroR->getMessage()]);
        exit;
    }
    echo json_encode(['ok' => true, 'novo' => $procNovo]);
    exit;
}

// Produção só compra componentes em que é a compradora na BOM (usuarios.comprador_bom).
// Componente vazio ou N/A (frete, amostra, tooling sem código) continua liberado.
function componenteBloqueadoCompradorBomProc(?string $comp): bool
{
    $c = trim((string) $comp);
    if ($c === '' || in_array(mb_strtoupper($c, 'UTF-8'), ['N/A', 'NA', 'N.A.', '-', '--'], true)) {
        return false;
    }
    return !componenteLiberadoCompradorBom($c);
}

// ---------- Edição inline (duplo clique) ----------
// Identifica a linha por "id". Quantidade e Preço, ao serem editados,
// recalculam e gravam o Total também (nunca é digitado diretamente).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'ajax_editar_campo') {
    header('Content-Type: application/json; charset=UTF-8');

    $id = (int) ($_POST['id'] ?? 0);
    $campo = (string) ($_POST['campo'] ?? '');
    $valor = trim((string) ($_POST['valor'] ?? ''));

    $camposTexto = ['categoria', 'planta', 'po', 'modal', 'projeto', 'material', 'codigo_componente', 'descricao', 'hscode', 'ncm', 'fornecedor', 'moeda', 'tipo', 'ffw', 'obs'];
    $camposData = ['solicitacao'];
    $camposNumericos = ['quantidade', 'preco'];
    $todosCampos = array_merge($camposTexto, $camposData, $camposNumericos);

    if ($id <= 0 || !in_array($campo, $todosCampos, true)) {
        echo json_encode(['ok' => false, 'erro' => 'Requisição inválida.']);
        exit;
    }

    $stmtCheck = mysqli_prepare($conn, "SELECT status FROM processos WHERE id = ?");
    mysqli_stmt_bind_param($stmtCheck, 'i', $id);
    mysqli_stmt_execute($stmtCheck);
    $linhaAtual = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtCheck));
    mysqli_stmt_close($stmtCheck);

    if (!$linhaAtual) {
        echo json_encode(['ok' => false, 'erro' => 'Registro não encontrado.']);
        exit;
    }
    if (strtolower(trim((string) $linhaAtual['status'])) === 'finalizado') {
        echo json_encode(['ok' => false, 'erro' => 'Esse processo já foi finalizado — não é possível editar mais.']);
        exit;
    }
    if ($campo === 'codigo_componente' && componenteBloqueadoCompradorBomProc($valor)) {
        echo json_encode(['ok' => false, 'erro' => mensagemCompradorBom($valor)]);
        exit;
    }

    if (in_array($campo, $camposData, true)) {
        $valorSalvo = $valor === '' ? null : parseDataProcessos($valor);
        if ($valor !== '' && $valorSalvo === null) {
            echo json_encode(['ok' => false, 'erro' => 'Data inválida. Use dd/mm/aaaa.']);
            exit;
        }
        $stmt = mysqli_prepare($conn, "UPDATE processos SET `$campo` = ? WHERE id = ?");
        mysqli_stmt_bind_param($stmt, 'si', $valorSalvo, $id);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        echo json_encode(['ok' => true, 'exibido' => dataBr($valorSalvo)]);
        exit;
    }

    if (in_array($campo, $camposNumericos, true)) {
        $valorSalvo = $valor === '' ? null : parseNumeroBrProcessos($valor);
        if ($valor !== '' && $valorSalvo === null) {
            echo json_encode(['ok' => false, 'erro' => 'Valor numérico inválido.']);
            exit;
        }
        $stmt = mysqli_prepare($conn, "UPDATE processos SET `$campo` = ? WHERE id = ?");
        mysqli_stmt_bind_param($stmt, 'di', $valorSalvo, $id);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);

        // Total nunca é digitado — recalcula e grava de novo (quantidade × preço)
        // sempre que um dos dois muda.
        $stmtAtuais = mysqli_prepare($conn, "SELECT quantidade, preco FROM processos WHERE id = ?");
        mysqli_stmt_bind_param($stmtAtuais, 'i', $id);
        mysqli_stmt_execute($stmtAtuais);
        $atuais = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtAtuais));
        mysqli_stmt_close($stmtAtuais);

        $novoTotal = ($atuais['quantidade'] !== null && $atuais['preco'] !== null)
            ? (float) $atuais['quantidade'] * (float) $atuais['preco']
            : null;

        $stmtTotal = mysqli_prepare($conn, "UPDATE processos SET total = ? WHERE id = ?");
        mysqli_stmt_bind_param($stmtTotal, 'di', $novoTotal, $id);
        mysqli_stmt_execute($stmtTotal);
        mysqli_stmt_close($stmtTotal);

        $exibido = $campo === 'quantidade' ? numeroBr($valorSalvo, 0) : numeroBr($valorSalvo);
        echo json_encode(['ok' => true, 'exibido' => $exibido]);
        exit;
    }

    // Modal / Planta / Categoria fazem parte do CÓDIGO do processo
    // (Y + ano + MODAL + PLANTA + CATEGORIA + sequencial). Ao mudar um deles, o
    // código é refeito mantendo o ano e o sequencial (ex.: Y26S1P0059 → sea
    // vira air → Y26A1P0059), e a mudança vale pra TODAS as linhas do processo.
    // O novo código também é aplicado no Follow, Pagamento e Comparativos.
    // Processos com código fora desse padrão (vindos de CSV) só têm o campo
    // atualizado, sem mexer no código.
    if (in_array($campo, ['modal', 'planta', 'categoria'], true)) {
        $stmtLinha = mysqli_prepare($conn, "SELECT processo, modal, planta, categoria FROM processos WHERE id = ?");
        mysqli_stmt_bind_param($stmtLinha, 'i', $id);
        mysqli_stmt_execute($stmtLinha);
        $linhaCod = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtLinha));
        mysqli_stmt_close($stmtLinha);

        $codigoAtual = trim((string) ($linhaCod['processo'] ?? ''));
        $valorSalvo = $valor === '' ? null : $valor;

        $ehRelease = (bool) preg_match('/^Y(\d{2})[A-Z]\d([A-Z]{2,3})(\d+)$/', $codigoAtual, $partesRelease);
        $vaiPraRelease = $campo === 'categoria' && mb_strtolower(trim((string) $valor), 'UTF-8') === 'release';
        if ($campo === 'categoria' && ($ehRelease xor $vaiPraRelease)) {
            echo json_encode(['ok' => false, 'erro' => 'Não dá pra trocar entre Release e Tooling/Project/Other num processo já criado (o formato do código é diferente). Cadastre um processo novo.']);
            exit;
        }
        if ($ehRelease && in_array($campo, ['modal', 'planta'], true)) {
            // Release: refaz só modal/planta, mantendo ano + sigla + sequencial
            $mapaModalR = ['aereo' => 'A', 'aéreo' => 'A', 'air' => 'A', 'sea' => 'S', 'maritimo' => 'S', 'marítimo' => 'S', 'road' => 'R', 'rodoviario' => 'R', 'rodoviário' => 'R', 'courrier' => 'C', 'courier' => 'C'];
            $letraModalR = $campo === 'modal' ? ($mapaModalR[mb_strtolower(trim((string) $valor), 'UTF-8')] ?? null) : substr($codigoAtual, 3, 1);
            $plantaR = $campo === 'planta' ? trim((string) $valor) : '';
            $digitoPlantaR = $campo === 'planta' ? (($plantaR !== '' && ctype_digit(substr($plantaR, -1))) ? substr($plantaR, -1) : null) : substr($codigoAtual, 4, 1);
            if ($letraModalR === null) {
                echo json_encode(['ok' => false, 'erro' => 'Modal não reconhecido. Use: aereo/air, sea/maritimo, road ou courier.']);
                exit;
            }
            if ($digitoPlantaR === null) {
                echo json_encode(['ok' => false, 'erro' => 'Planta inválida — precisa terminar com um número (ex.: 2401).']);
                exit;
            }
            $codigoRefeitoRelease = 'Y' . $partesRelease[1] . $letraModalR . $digitoPlantaR . $partesRelease[2] . $partesRelease[3];
            // reaproveita o fluxo abaixo (checagem de duplicado + renomear em todas as tabelas)
            $partesCod = null;
        }
        if ($ehRelease && in_array($campo, ['modal', 'planta'], true) || preg_match('/^Y(\d{2})[A-Z]\d[A-Z](\d+)$/', $codigoAtual, $partesCod)) {
            $novos = [
                'modal' => (string) ($linhaCod['modal'] ?? ''),
                'planta' => (string) ($linhaCod['planta'] ?? ''),
                'categoria' => (string) ($linhaCod['categoria'] ?? ''),
            ];
            $novos[$campo] = (string) $valor;
            $mapaModal = ['aereo' => 'A', 'aéreo' => 'A', 'air' => 'A', 'sea' => 'S', 'maritimo' => 'S', 'marítimo' => 'S', 'road' => 'R', 'rodoviario' => 'R', 'rodoviário' => 'R', 'courrier' => 'C', 'courier' => 'C'];
            $mapaCategoria = ['tooling' => 'T', 'project' => 'P', 'other' => 'O'];
            $letraModal = $mapaModal[mb_strtolower(trim($novos['modal']), 'UTF-8')] ?? null;
            $letraCategoria = $mapaCategoria[mb_strtolower(trim($novos['categoria']), 'UTF-8')] ?? null;
            $plantaTrim = trim($novos['planta']);
            $digitoPlanta = ($plantaTrim !== '' && ctype_digit(substr($plantaTrim, -1))) ? substr($plantaTrim, -1) : null;

            if ($campo === 'modal' && $letraModal === null) {
                echo json_encode(['ok' => false, 'erro' => 'Modal não reconhecido. Use: aereo/air, sea/maritimo, road ou courier.']);
                exit;
            }
            if ($campo === 'categoria' && $letraCategoria === null) {
                echo json_encode(['ok' => false, 'erro' => 'Categoria não reconhecida. Use: tooling, project ou other.']);
                exit;
            }
            if ($campo === 'planta' && $digitoPlanta === null) {
                echo json_encode(['ok' => false, 'erro' => 'Planta inválida — precisa terminar com um número (ex.: 2401).']);
                exit;
            }

            $novoCodigo = $codigoAtual;
            if (isset($codigoRefeitoRelease)) {
                $novoCodigo = $codigoRefeitoRelease;
            } elseif ($letraModal !== null && $letraCategoria !== null && $digitoPlanta !== null) {
                $novoCodigo = 'Y' . $partesCod[1] . $letraModal . $digitoPlanta . $letraCategoria . $partesCod[2];
            }

            if ($novoCodigo !== $codigoAtual) {
                $stmtExiste = mysqli_prepare($conn, "SELECT COUNT(*) AS total FROM processos WHERE processo = ?");
                mysqli_stmt_bind_param($stmtExiste, 's', $novoCodigo);
                mysqli_stmt_execute($stmtExiste);
                $jaExiste = (int) mysqli_fetch_assoc(mysqli_stmt_get_result($stmtExiste))['total'] > 0;
                mysqli_stmt_close($stmtExiste);
                if ($jaExiste) {
                    echo json_encode(['ok' => false, 'erro' => "Já existe um processo com o código $novoCodigo — nada foi alterado."]);
                    exit;
                }
            }

            mysqli_begin_transaction($conn);
            try {
                $stmtTodos = mysqli_prepare($conn, "UPDATE processos SET `$campo` = ?, processo = ? WHERE processo = ?");
                mysqli_stmt_bind_param($stmtTodos, 'sss', $valorSalvo, $novoCodigo, $codigoAtual);
                mysqli_stmt_execute($stmtTodos);
                mysqli_stmt_close($stmtTodos);

                if ($novoCodigo !== $codigoAtual) {
                    foreach (['follow', 'pagamento', 'comparativos'] as $tabelaRef) {
                        try {
                            $stmtRef = mysqli_prepare($conn, "UPDATE `$tabelaRef` SET processo = ? WHERE processo = ?");
                            mysqli_stmt_bind_param($stmtRef, 'ss', $novoCodigo, $codigoAtual);
                            mysqli_stmt_execute($stmtRef);
                            mysqli_stmt_close($stmtRef);
                        } catch (Throwable $erroRef) {
                            // tabela pode não existir (ex.: comparativos) — segue
                            error_log("Renomear processo em $tabelaRef: " . $erroRef->getMessage());
                        }
                    }
                }
                mysqli_commit($conn);
            } catch (Throwable $erroRenomear) {
                mysqli_rollback($conn);
                echo json_encode(['ok' => false, 'erro' => 'Erro ao atualizar o processo: ' . $erroRenomear->getMessage()]);
                exit;
            }

            echo json_encode([
                'ok' => true,
                'exibido' => $valorSalvo ?? '—',
                'novo_codigo' => $novoCodigo,
                'recarregar' => $novoCodigo !== $codigoAtual,
            ]);
            exit;
        }
    }

    // Campos de texto simples
    $valorSalvo = $valor === '' ? null : $valor;
    $stmt = mysqli_prepare($conn, "UPDATE processos SET `$campo` = ? WHERE id = ?");
    mysqli_stmt_bind_param($stmt, 'si', $valorSalvo, $id);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
    echo json_encode(['ok' => true, 'exibido' => $valorSalvo ?? '—']);
    exit;
}

// ---------- Importação de CSV ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['arquivo_csv'])) {
    if ($_FILES['arquivo_csv']['error'] !== UPLOAD_ERR_OK) {
        $mensagens[] = '❌ Falha no envio do arquivo.';
    } else {
        $caminho = $_FILES['arquivo_csv']['tmp_name'];
        $handle = fopen($caminho, 'r');
        if ($handle) {
            $primeiraLinha = fgets($handle);
            $separador = substr_count($primeiraLinha, ';') >= substr_count($primeiraLinha, ',') ? ';' : ',';
            rewind($handle);

            $cabecalhoOriginal = fgetcsv($handle, 0, $separador, '"', '\\');
            if ($cabecalhoOriginal === false) {
                $mensagens[] = '❌ Não consegui ler o cabeçalho do arquivo.';
            } else {
                $cabecalho = array_map('normalizarTextoProcessos', $cabecalhoOriginal);

                $mapaColunas = [
                    'processo' => ['processo'],
                    'solicitacao' => ['solicitacao'],
                    'categoria' => ['categoria'],
                    'planta' => ['planta'],
                    'po' => ['po'],
                    'modal' => ['modal'],
                    'projeto' => ['projeto'],
                    'material' => ['material'],
                    'codigo_componente' => ['codigo_componente', 'componente'],
                    'descricao' => ['descricao'],
                    'quantidade' => ['quantidade'],
                    'hscode' => ['hscode'],
                    'ncm' => ['ncm'],
                    'fornecedor' => ['fornecedor'],
                    'preco' => ['preco'],
                    'total' => ['total'],
                    'moeda' => ['moeda'],
                    'tipo' => ['tipo'],
                    'ffw' => ['ffw'],
                    'obs' => ['obs', 'observacao', 'observacoes'],
                    'controla_estoque' => ['controla_estoque', 'controla estoque', 'estoque'],
                ];

                $indices = [];
                foreach ($mapaColunas as $campo => $candidatos) {
                    $indices[$campo] = null;
                    foreach ($candidatos as $c) {
                        $pos = array_search($c, $cabecalho, true);
                        if ($pos !== false) { $indices[$campo] = $pos; break; }
                    }
                }

                if ($indices['processo'] === null) {
                    $mensagens[] = "❌ Não encontrei a coluna do processo. Use 'processo' no cabeçalho.";
                } else {
                    // Só limpa a tabela DEPOIS de confirmar que o arquivo tem a coluna
                    // "processo" — antes limpava primeiro e, se o cabeçalho falhasse,
                    // a tabela ficava vazia sem importar nada.
                    // Modo de importação (igual ao EDI). A chave de "mesma linha" é
                    // Processo + Material + Componente.
                    //  - adicionar:     insere tudo (pode duplicar)
                    //  - sem_duplicar:  pula linha cuja chave já existe (no banco ou antes no arquivo)
                    //  - atualizar:     se a chave já existe, atualiza os dados; senão insere
                    //  - substituir:    apaga tudo e importa só o arquivo
                    // Modo ÚNICO: "Adicionar sem duplicar". Chave = Processo + Componente +
                    // Data (solicitação). Se a chave já existe no banco NÃO duplica:
                    // processo em aberto → atualiza os demais campos (PO, quantidade,
                    // preço, moeda, descrição…; coluna vazia no CSV não apaga; a data
                    // gravada fica); finalizado/cancelado → ignora.
                    // Mesmo Processo + Componente + Data repetido NO ARQUIVO → vira 1 linha
                    // com a quantidade (e o total) somados — igual na próxima importação.
                    // Componente vazio ou "N/A" não agrupa: chave antiga (Processo + PO +
                    // Data + Componente) e repetições no arquivo continuam entrando.
                    //  - sem_duplicar: regra acima
                    //  - substituir:   APAGA todas as linhas que NÃO estão finalizadas
                    //                  (abertas e canceladas) e importa o arquivo. Linhas
                    //                  finalizadas ficam intactas; se o arquivo trouxer uma
                    //                  linha igual a uma finalizada, ela é ignorada (não duplica).
                    //                  Tudo numa transação: se der erro, nada é apagado.
                    $modo = ($_POST['modo_importacao'] ?? '') === 'substituir' ? 'substituir' : 'sem_duplicar';
                    if ($modo === 'substituir') {
                        mysqli_begin_transaction($conn);
                        mysqli_query($conn, "DELETE FROM processos WHERE COALESCE(NULLIF(LOWER(TRIM(status)), ''), 'aberto') <> 'finalizado'");
                        $apagadasSubst = mysqli_affected_rows($conn);
                    }

                    $compAgrupavel = fn($comp) => trim((string) $comp) !== '' && !in_array(mb_strtoupper(trim((string) $comp), 'UTF-8'), ['N/A', 'NA', 'N.A.', '-', '--'], true);
                    $chaveProcesso = fn($proc, $po, $data, $comp) => mb_strtolower($compAgrupavel($comp)
                        ? trim((string) $proc) . '|' . trim((string) $comp) . '|' . trim((string) $data)
                        : trim((string) $proc) . '|' . trim((string) $po) . '|' . trim((string) $data) . '|' . trim((string) $comp) . '|na', 'UTF-8');
                    $existentes = []; // chave => [id, status]
                    $qtdPorChave = []; // chave => quantas linhas no banco têm essa chave
                    $resExist = mysqli_query($conn, "SELECT id, processo, po, solicitacao, codigo_componente, status FROM processos");
                    while ($le = mysqli_fetch_assoc($resExist)) {
                        $chaveExist = $chaveProcesso($le['processo'], $le['po'], $le['solicitacao'], $le['codigo_componente']);
                        $existentes[$chaveExist] = [(int) $le['id'], strtolower(trim((string) $le['status']))];
                        $qtdPorChave[$chaveExist] = ($qtdPorChave[$chaveExist] ?? 0) + 1;
                    }
                    // Linha que já existe e está EM ABERTO: atualiza os demais campos (a
                    // data de solicitação gravada fica). Finalizada/cancelada: não mexe.
                    // Coluna vazia no CSV não apaga o valor gravado.
                    $stmtAtualizaQtdCsv = mysqli_prepare($conn, "
                        UPDATE processos
                        SET categoria = COALESCE(?, categoria), planta = COALESCE(?, planta), po = COALESCE(?, po),
                            modal = COALESCE(?, modal), projeto = COALESCE(?, projeto), material = COALESCE(?, material),
                            descricao = COALESCE(?, descricao), hscode = COALESCE(?, hscode), ncm = COALESCE(?, ncm),
                            fornecedor = COALESCE(?, fornecedor), tipo = COALESCE(?, tipo), ffw = COALESCE(?, ffw), obs = COALESCE(?, obs),
                            controla_estoque = IF(? = '1', ?, controla_estoque),
                            quantidade = COALESCE(?, quantidade),
                            preco = COALESCE(?, preco),
                            moeda = COALESCE(?, moeda),
                            total = COALESCE(?, COALESCE(?, quantidade) * COALESCE(?, preco), total)
                        WHERE id = ? AND COALESCE(NULLIF(LOWER(TRIM(status)), ''), 'aberto') = 'aberto'
                    ");
                    $ignorados = 0;
                    $atualizados = 0;
                    $somadas = 0;          // linhas do arquivo somadas em outra (mesmo Processo + Componente + Data)
                    $linhasArquivo = [];   // chave => linha (já somada)
                    $temColunaEstoque = $indices['controla_estoque'] !== null;
                    $stmtAtualizaCsv = null;
                    $lote = [];
                    $flushLote = function () use ($conn, &$lote, &$importados, &$erros, &$mensagens) {
                        if (empty($lote)) return;
                        $campos = ['processo', 'status', 'solicitacao', 'categoria', 'planta', 'po', 'modal', 'projeto', 'material', 'codigo_componente', 'descricao', 'quantidade', 'hscode', 'ncm', 'fornecedor', 'preco', 'total', 'moeda', 'tipo', 'ffw', 'obs', 'controla_estoque'];
                        // Comprador = login de quem importou o CSV
                        $gravarCriadoPor = processosTemCriadoPor($conn);
                        if ($gravarCriadoPor) {
                            $campos[] = 'criado_por';
                        }
                        $loginImportacao = loginUsuarioLogado();
                        $linhasSql = [];
                        $todosValores = [];
                        foreach ($lote as $linhaLote) {
                            $linhasSql[] = '(' . implode(',', array_fill(0, count($campos), '?')) . ')';
                            foreach ($linhaLote as $v) { $todosValores[] = $v; }
                            if ($gravarCriadoPor) { $todosValores[] = $loginImportacao; }
                        }
                        $sql = 'INSERT INTO processos (' . implode(',', $campos) . ') VALUES ' . implode(', ', $linhasSql);
                        $stmt = mysqli_prepare($conn, $sql);
                        $tipos = str_repeat('s', count($todosValores));
                        mysqli_stmt_bind_param($stmt, $tipos, ...$todosValores);
                        if (mysqli_stmt_execute($stmt)) {
                            $importados += count($lote);
                        } else {
                            $erros += count($lote);
                            $mensagens[] = '❌ Erro ao gravar lote: ' . mysqli_stmt_error($stmt);
                        }
                        mysqli_stmt_close($stmt);
                        $lote = [];
                    };

                    while (($linha = fgetcsv($handle, 0, $separador, '"', '\\')) !== false) {
                        if (count(array_filter($linha, fn($v) => trim((string) $v) !== '')) === 0) {
                            continue;
                        }
                        $get = fn($campo) => $indices[$campo] !== null ? trim((string) ($linha[$indices[$campo]] ?? '')) : '';

                        $processo = $get('processo');
                        if ($processo === '') { continue; }

                        $quantidade = parseNumeroBrProcessos($get('quantidade'));
                        $preco = parseNumeroBrProcessos($get('preco'));
                        // Se o CSV não trouxer "total" (coluna ausente ou vazia), calcula
                        // sozinho Quantidade × Preço — mesma regra do cadastro manual.
                        // Se o CSV trouxer um valor de "total", usa esse valor tal como
                        // está (não sobrescreve o que veio pronto da planilha).
                        $total = parseNumeroBrProcessos($get('total'));
                        if ($total === null && $quantidade !== null && $preco !== null) {
                            $total = $quantidade * $preco;
                        }
                        $solicitacao = parseDataProcessos($get('solicitacao'));

                        // Aceita variações comuns no CSV (sim/não, s/n, yes/no, 1/0).
                        // Sem a coluna no arquivo, ou com valor não reconhecido, o padrão
                        // passa a depender da categoria: "tooling" nasce "não controla
                        // estoque" (é o padrão esperado pra tooling/amostra); as demais
                        // categorias continuam nascendo "sim" (item normal de importação).
                        // Isso é só o valor INICIAL — continua 100% editável depois, tanto
                        // na tela (toggle Sim/Não) quanto reimportando o CSV.
                        $controlaEstoqueTexto = mb_strtolower($get('controla_estoque'), 'UTF-8');
                        $categoriaTextoCsv = mb_strtolower(trim($get('categoria')), 'UTF-8');
                        if (in_array($controlaEstoqueTexto, ['sim', 's', 'yes', '1'], true)) {
                            $controlaEstoque = 'sim';
                        } elseif (in_array($controlaEstoqueTexto, ['nao', 'não', 'n', 'no', '0'], true)) {
                            $controlaEstoque = 'nao';
                        } else {
                            $controlaEstoque = $categoriaTextoCsv === 'tooling' ? 'nao' : 'sim';
                        }

                        // Produção: componente de outro comprador na BOM não entra
                        if (componenteBloqueadoCompradorBomProc($get('codigo_componente'))) {
                            $foraCompradorCsvProc[mb_strtoupper(trim($get('codigo_componente')), 'UTF-8')] = true;
                            continue;
                        }
                        $chaveLinha = $chaveProcesso($processo, $get('po'), $solicitacao ?? '', $get('codigo_componente'));
                        $reg = [
                            'chave' => $chaveLinha, 'processo' => $processo, 'solicitacao' => $solicitacao,
                            'categoria' => $get('categoria') ?: null, 'planta' => $get('planta') ?: null, 'po' => $get('po') ?: null,
                            'modal' => $get('modal') ?: null, 'projeto' => $get('projeto') ?: null, 'material' => $get('material') ?: null,
                            'codigo_componente' => $get('codigo_componente') ?: null, 'descricao' => $get('descricao') ?: null,
                            'quantidade' => $quantidade, 'hscode' => $get('hscode') ?: null, 'ncm' => $get('ncm') ?: null,
                            'fornecedor' => $get('fornecedor') ?: null, 'preco' => $preco, 'total' => $total,
                            'total_csv' => parseNumeroBrProcessos($get('total')), 'moeda' => $get('moeda') ?: null,
                            'tipo' => $get('tipo') ?: null, 'ffw' => $get('ffw') ?: null, 'obs' => $get('obs') ?: null,
                            'controla_estoque' => $controlaEstoque,
                        ];
                        if ($compAgrupavel($get('codigo_componente')) && isset($linhasArquivo[$chaveLinha])) {
                            // Mesmo Processo + Componente + Data no arquivo → soma na 1ª linha
                            $ant = &$linhasArquivo[$chaveLinha];
                            if ($reg['quantidade'] !== null) { $ant['quantidade'] = ($ant['quantidade'] ?? 0) + $reg['quantidade']; }
                            $ant['total'] = ($ant['total'] !== null && $reg['total'] !== null) ? $ant['total'] + $reg['total']
                                : (($ant['quantidade'] !== null && ($ant['preco'] ?? $reg['preco']) !== null) ? $ant['quantidade'] * ($ant['preco'] ?? $reg['preco']) : ($ant['total'] ?? $reg['total']));
                            $ant['total_csv'] = ($ant['total_csv'] !== null && $reg['total_csv'] !== null) ? $ant['total_csv'] + $reg['total_csv'] : null;
                            foreach ($reg as $kReg => $vReg) {
                                if (!in_array($kReg, ['quantidade', 'total', 'total_csv'], true) && ($ant[$kReg] === null || $ant[$kReg] === '') && $vReg !== null) { $ant[$kReg] = $vReg; }
                            }
                            unset($ant);
                            $somadas++;
                            continue;
                        }
                        // N/A (não agrupa) pode repetir no arquivo: índice próprio
                        $linhasArquivo[isset($linhasArquivo[$chaveLinha]) ? $chaveLinha . '#' . count($linhasArquivo) : $chaveLinha] = $reg;
                    }

                    // Fornecedor vem da BOM do MRP (outro banco): componente que está na BOM
                    // grava o fornecedor da BOM, ignorando o que veio no arquivo (evita coluna
                    // preenchida errada). Componente fora da BOM (ou N/A) fica com o do arquivo.
                    // Depois de importado, continua editável por duplo clique normalmente.
                    $fornecedorBomCsv = [];
                    $fornTrocadosCsv = 0;
                    $codigosCsvForn = array_values(array_unique(array_filter(array_map(fn($r) => trim((string) ($r['codigo_componente'] ?? '')), $linhasArquivo), fn($c) => $c !== '')));
                    if ($codigosCsvForn) {
                        try {
                            $hostMrpF = getenv('MRP_DB_HOST') ?: '';
                            $userMrpF = getenv('MRP_DB_USER') ?: '';
                            $passMrpF = getenv('MRP_DB_PASSWORD') ?: '';
                            if ($hostMrpF !== '' && $userMrpF !== '' && $passMrpF !== '') {
                                $connMrpF = mysqli_init();
                                mysqli_options($connMrpF, MYSQLI_OPT_CONNECT_TIMEOUT, 8);
                                mysqli_ssl_set($connMrpF, null, null, getenv('MRP_DB_SSL_CA') ?: '/etc/ssl/certs/ca-certificates.crt', null, null);
                                mysqli_real_connect($connMrpF, $hostMrpF, $userMrpF, $passMrpF, getenv('MRP_DB_NAME') ?: 'controle_mrp', (int) (getenv('MRP_DB_PORT') ?: 4000), null, MYSQLI_CLIENT_SSL);
                                mysqli_set_charset($connMrpF, 'utf8mb4');
                                foreach (array_chunk($codigosCsvForn, 500) as $blocoF) {
                                    $phF = implode(',', array_fill(0, count($blocoF), '?'));
                                    $stmtF = mysqli_prepare($connMrpF, "
                                        SELECT TRIM(codigo_componente) AS codigo,
                                            COALESCE(
                                                MAX(CASE WHEN mrp IS NULL OR UPPER(TRIM(mrp)) <> 'N' THEN NULLIF(TRIM(fornecedor), '') END),
                                                MAX(NULLIF(TRIM(fornecedor), ''))
                                            ) AS fornecedor
                                        FROM bomnova
                                        WHERE TRIM(codigo_componente) IN ($phF)
                                        GROUP BY TRIM(codigo_componente)
                                    ");
                                    mysqli_stmt_bind_param($stmtF, str_repeat('s', count($blocoF)), ...$blocoF);
                                    mysqli_stmt_execute($stmtF);
                                    $resF = mysqli_stmt_get_result($stmtF);
                                    while ($lf = mysqli_fetch_assoc($resF)) {
                                        if (($lf['fornecedor'] ?? '') !== '') { $fornecedorBomCsv[$lf['codigo']] = $lf['fornecedor']; }
                                    }
                                    mysqli_stmt_close($stmtF);
                                }
                                mysqli_close($connMrpF);
                            }
                        } catch (Throwable $erroFornBom) {
                            error_log('Fornecedor da BOM na importação de Processos falhou: ' . $erroFornBom->getMessage());
                            $mensagens[] = '⚠️ Não consegui ler o fornecedor na BOM do MRP — ficou o fornecedor do arquivo.';
                        }
                    }
                    foreach ($linhasArquivo as &$regForn) {
                        $compForn = trim((string) ($regForn['codigo_componente'] ?? ''));
                        if ($compForn !== '' && isset($fornecedorBomCsv[$compForn])) {
                            if (mb_strtoupper(trim((string) $regForn['fornecedor']), 'UTF-8') !== mb_strtoupper($fornecedorBomCsv[$compForn], 'UTF-8')) {
                                $fornTrocadosCsv++;
                            }
                            $regForn['fornecedor'] = $fornecedorBomCsv[$compForn];
                        }
                    }
                    unset($regForn);
                    if ($fornTrocadosCsv > 0) {
                        $mensagens[] = "🏷️ $fornTrocadosCsv linha(s) com o Fornecedor diferente do arquivo: foi usado o fornecedor da BOM.";
                    }

                    // Grava: chave já no banco → atualiza (aberto e única) ou ignora; senão insere
                    foreach ($linhasArquivo as $reg) {
                        $chaveLinha = $reg['chave'];
                        if (isset($existentes[$chaveLinha])) {
                            [$idExistente, $statusExistente] = $existentes[$chaveLinha];
                            $statusExistente = $statusExistente === '' ? 'aberto' : $statusExistente;
                            // Só atualiza se estiver em aberto e a chave for única no banco
                            // (ex.: várias linhas iguais antigas → não dá pra saber qual, ignora).
                            if ($statusExistente === 'aberto' && ($qtdPorChave[$chaveLinha] ?? 0) === 1) {
                                $num = fn($v) => $v !== null ? (string) $v : null;
                                $valoresAt = [
                                    $reg['categoria'], $reg['planta'], $reg['po'], $reg['modal'], $reg['projeto'], $reg['material'],
                                    $reg['descricao'], $reg['hscode'], $reg['ncm'], $reg['fornecedor'], $reg['tipo'], $reg['ffw'], $reg['obs'],
                                    $temColunaEstoque ? '1' : '0', $reg['controla_estoque'],
                                    $num($reg['quantidade']), $num($reg['preco']), $reg['moeda'],
                                    $num($reg['total_csv']), $num($reg['quantidade']), $num($reg['preco']),
                                    (string) $idExistente,
                                ];
                                mysqli_stmt_bind_param($stmtAtualizaQtdCsv, str_repeat('s', count($valoresAt)), ...$valoresAt);
                                if (mysqli_stmt_execute($stmtAtualizaQtdCsv) && mysqli_stmt_affected_rows($stmtAtualizaQtdCsv) > 0) {
                                    $atualizados++;
                                } else {
                                    $ignorados++; // nada mudou
                                }
                            } else {
                                $ignorados++;
                            }
                            continue;
                        }

                        $lote[] = [
                            $reg['processo'],
                            'aberto', // status nunca vem do CSV — só o confirmar_entrega.php fecha ele
                            $reg['solicitacao'], $reg['categoria'], $reg['planta'], $reg['po'], $reg['modal'], $reg['projeto'],
                            $reg['material'], $reg['codigo_componente'], $reg['descricao'], $reg['quantidade'], $reg['hscode'],
                            $reg['ncm'], $reg['fornecedor'], $reg['preco'], $reg['total'], $reg['moeda'], $reg['tipo'],
                            $reg['ffw'], $reg['obs'], $reg['controla_estoque'],
                        ];

                        if (count($lote) >= 200) {
                            $flushLote();
                        }
                    }
                    $flushLote();

                    if ($stmtAtualizaCsv !== null) {
                        mysqli_stmt_close($stmtAtualizaCsv);
                    }
                    mysqli_stmt_close($stmtAtualizaQtdCsv);
                    if ($modo === 'substituir') {
                        if ($erros > 0) {
                            mysqli_rollback($conn);
                            $mensagens[] = "❌ Excluir e substituir CANCELADO: $erros linha(s) com erro. Nada foi apagado nem importado — corrija o arquivo e tente de novo.";
                            $importados = 0; $atualizados = 0; $ignorados = 0;
                        } else {
                            mysqli_commit($conn);
                            $mensagens[] = "🗑️ $apagadasSubst linha(s) não finalizada(s) apagada(s) antes da importação (finalizadas mantidas).";
                        }
                    }
                    if (!empty($foraCompradorCsvProc)) {
                        $mensagens[] = '🔒 ' . count($foraCompradorCsvProc) . ' componente(s) de outro comprador na BOM não importado(s) (acesso Produção): ' . implode(', ', array_slice(array_keys($foraCompradorCsvProc), 0, 20)) . (count($foraCompradorCsvProc) > 20 ? '…' : '') . '.';
                    }
                    $mensagens[] = "✅ Importação concluída: $importados linha(s) nova(s)"
                        . ($atualizados > 0 ? ", $atualizados atualizada(s)" : '')
                        . ($ignorados > 0 ? ", $ignorados ignorada(s) (já existiam sem mudança, ou processo finalizado/cancelado)" : '')
                        . ($somadas > 0 ? ", $somadas linha(s) do arquivo somada(s) em outra (mesmo Processo + Componente + Data)" : '')
                        . '.';
                    if ($erros > 0) {
                        $mensagens[] = "⚠️ $erros linha(s) com erro.";
                    }

                    // Processo com embarque já FECHADO no Follow (entrega confirmada)
                    // e sem nenhum embarque ainda aberto → volta a ser "finalizado".
                    // Evita que uma reimportação deixe como "aberto" o que já foi
                    // entregue (e que a sincronização da Programação puxe de novo).
                    // Cancelados não são tocados.
                    $resFinaliza = mysqli_query($conn, "
                        UPDATE processos p
                        SET p.status = 'finalizado'
                        WHERE LOWER(TRIM(COALESCE(p.status, 'aberto'))) = 'aberto'
                          AND EXISTS (SELECT 1 FROM follow f
                                      WHERE UPPER(TRIM(f.processo)) = UPPER(TRIM(p.processo)) AND f.status = 'fechado')
                          AND NOT EXISTS (SELECT 1 FROM follow f2
                                      WHERE UPPER(TRIM(f2.processo)) = UPPER(TRIM(p.processo)) AND COALESCE(f2.status, 'aberto') <> 'fechado')
                    ");
                    $finalizadasAuto = $resFinaliza ? mysqli_affected_rows($conn) : 0;
                    if ($finalizadasAuto > 0) {
                        $mensagens[] = "🔒 $finalizadasAuto linha(s) marcadas como Finalizado (processo com entrega já confirmada no Follow).";
                    }
                }
            }
            fclose($handle);
        }
    }
}

// ---------- Sincronizar descrições com a BOM do MRP ----------
// Para todo processo NÃO finalizado: se o componente existe na BOM do MRP,
// a descrição da BOM substitui a que está em Processos (a BOM é a fonte
// oficial). Componente que não está na BOM fica com a descrição digitada.
// ---------- Atualizar códigos (Modal / Planta / Categoria) ----------
// Corrige processos (não finalizados) cujo código ficou diferente do Modal,
// Planta ou Categoria cadastrados — ex.: mudou de sea pra air antes dessa
// regra existir. Mantém ano + sequencial; aplica no Follow/Pagamento/Comparativos.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'recalcular_codigos') {
    $mapaModalRc = ['aereo' => 'A', 'aéreo' => 'A', 'air' => 'A', 'sea' => 'S', 'maritimo' => 'S', 'marítimo' => 'S', 'road' => 'R', 'rodoviario' => 'R', 'rodoviário' => 'R', 'courrier' => 'C', 'courier' => 'C'];
    $mapaCategoriaRc = ['tooling' => 'T', 'project' => 'P', 'other' => 'O'];
    $resRc = mysqli_query($conn, "
        SELECT processo, MAX(modal) AS modal, MAX(planta) AS planta, MAX(categoria) AS categoria
        FROM processos
        WHERE processo REGEXP '^Y[0-9]{2}[A-Z][0-9][A-Z][0-9]+$'
        GROUP BY processo
        HAVING SUM(CASE WHEN LOWER(TRIM(COALESCE(status, ''))) = 'finalizado' THEN 1 ELSE 0 END) = 0
    ");
    $renomeados = [];
    $conflitos = [];
    while ($pr = mysqli_fetch_assoc($resRc)) {
        $cod = $pr['processo'];
        $lm = $mapaModalRc[mb_strtolower(trim((string) $pr['modal']), 'UTF-8')] ?? null;
        $lc = $mapaCategoriaRc[mb_strtolower(trim((string) $pr['categoria']), 'UTF-8')] ?? null;
        $pl = trim((string) $pr['planta']);
        $dp = ($pl !== '' && ctype_digit(substr($pl, -1))) ? substr($pl, -1) : null;
        if ($lm === null || $lc === null || $dp === null) {
            continue;
        }
        $novo = 'Y' . substr($cod, 1, 2) . $lm . $dp . $lc . substr($cod, 6);
        if ($novo === $cod) {
            continue;
        }
        $stmtEx = mysqli_prepare($conn, "SELECT COUNT(*) AS total FROM processos WHERE processo = ?");
        mysqli_stmt_bind_param($stmtEx, 's', $novo);
        mysqli_stmt_execute($stmtEx);
        $existe = (int) mysqli_fetch_assoc(mysqli_stmt_get_result($stmtEx))['total'] > 0;
        mysqli_stmt_close($stmtEx);
        if ($existe) {
            $conflitos[] = "$cod → $novo";
            continue;
        }
        foreach (['processos', 'follow', 'pagamento', 'comparativos'] as $tabelaRc) {
            try {
                $stmtUp = mysqli_prepare($conn, "UPDATE `$tabelaRc` SET processo = ? WHERE processo = ?");
                mysqli_stmt_bind_param($stmtUp, 'ss', $novo, $cod);
                mysqli_stmt_execute($stmtUp);
                mysqli_stmt_close($stmtUp);
            } catch (Throwable $erroRc) {
                error_log("Recalcular código em $tabelaRc: " . $erroRc->getMessage());
            }
        }
        $renomeados[] = "$cod → $novo";
    }

    // Release (Y + ano + modal + planta + SIGLA + seq): mesma correção de modal/planta,
    // mantendo ano, sigla do fornecedor e sequencial.
    $resRcRel = mysqli_query($conn, "
        SELECT processo, MAX(modal) AS modal, MAX(planta) AS planta
        FROM processos
        WHERE processo REGEXP '^Y[0-9]{2}[A-Z][0-9][A-Z]{2,3}[0-9]+$'
        GROUP BY processo
        HAVING SUM(CASE WHEN LOWER(TRIM(COALESCE(status, ''))) = 'finalizado' THEN 1 ELSE 0 END) = 0
    ");
    while ($pr = mysqli_fetch_assoc($resRcRel)) {
        $cod = $pr['processo'];
        $lm = $mapaModalRc[mb_strtolower(trim((string) $pr['modal']), 'UTF-8')] ?? null;
        $pl = trim((string) $pr['planta']);
        $dp = ($pl !== '' && ctype_digit(substr($pl, -1))) ? substr($pl, -1) : null;
        if ($lm === null || $dp === null) {
            continue;
        }
        $novo = 'Y' . substr($cod, 1, 2) . $lm . $dp . substr($cod, 5);
        if ($novo === $cod) {
            continue;
        }
        $stmtEx = mysqli_prepare($conn, "SELECT COUNT(*) AS total FROM processos WHERE processo = ?");
        mysqli_stmt_bind_param($stmtEx, 's', $novo);
        mysqli_stmt_execute($stmtEx);
        $existe = (int) mysqli_fetch_assoc(mysqli_stmt_get_result($stmtEx))['total'] > 0;
        mysqli_stmt_close($stmtEx);
        if ($existe) {
            $conflitos[] = "$cod → $novo";
            continue;
        }
        foreach (['processos', 'follow', 'pagamento', 'comparativos'] as $tabelaRc) {
            try {
                $stmtUp = mysqli_prepare($conn, "UPDATE `$tabelaRc` SET processo = ? WHERE processo = ?");
                mysqli_stmt_bind_param($stmtUp, 'ss', $novo, $cod);
                mysqli_stmt_execute($stmtUp);
                mysqli_stmt_close($stmtUp);
            } catch (Throwable $erroRc) {
                error_log("Recalcular código (release) em $tabelaRc: " . $erroRc->getMessage());
            }
        }
        $renomeados[] = "$cod → $novo";
    }
    $mensagens[] = empty($renomeados)
        ? '🔧 Nenhum código precisava ser atualizado.'
        : '🔧 ' . count($renomeados) . ' código(s) atualizado(s): ' . implode(', ', $renomeados) . '.';
    if (!empty($conflitos)) {
        $mensagens[] = '⚠️ Não atualizados porque o código novo já existe: ' . implode(', ', $conflitos) . '.';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'sincronizar_descricoes_bom') {
    try {
        $hostMrp = getenv('MRP_DB_HOST') ?: '';
        $userMrp = getenv('MRP_DB_USER') ?: '';
        $passMrp = getenv('MRP_DB_PASSWORD') ?: '';
        if ($hostMrp === '' || $userMrp === '' || $passMrp === '') {
            throw new RuntimeException('Conexão com o MRP não configurada (MRP_DB_HOST/USER/PASSWORD).');
        }
        $connMrp = mysqli_init();
        mysqli_options($connMrp, MYSQLI_OPT_CONNECT_TIMEOUT, 8);
        mysqli_ssl_set($connMrp, null, null, getenv('MRP_DB_SSL_CA') ?: '/etc/ssl/certs/ca-certificates.crt', null, null);
        mysqli_real_connect($connMrp, $hostMrp, $userMrp, $passMrp, getenv('MRP_DB_NAME') ?: 'controle_mrp', (int) (getenv('MRP_DB_PORT') ?: 4000), null, MYSQLI_CLIENT_SSL);
        mysqli_set_charset($connMrp, 'utf8mb4');

        // Componentes dos processos não finalizados
        $codigosSync = [];
        $resCodigos = mysqli_query($conn, "
            SELECT DISTINCT TRIM(codigo_componente) AS codigo
            FROM processos
            WHERE codigo_componente IS NOT NULL AND TRIM(codigo_componente) <> ''
              AND LOWER(TRIM(COALESCE(status, ''))) <> 'finalizado'
        ");
        while ($l = mysqli_fetch_assoc($resCodigos)) { $codigosSync[] = $l['codigo']; }

        // Descrições na BOM, em blocos de 500 códigos
        $descricoesBom = [];
        foreach (array_chunk($codigosSync, 500) as $bloco) {
            $marcadores = implode(',', array_fill(0, count($bloco), '?'));
            $stmtBom = mysqli_prepare($connMrp, "
                SELECT TRIM(codigo_componente) AS codigo,
                    COALESCE(
                        MAX(CASE WHEN mrp IS NULL OR UPPER(TRIM(mrp)) <> 'N' THEN NULLIF(TRIM(descricao), '') END),
                        MAX(NULLIF(TRIM(descricao), ''))
                    ) AS descricao
                FROM bomnova
                WHERE TRIM(codigo_componente) IN ($marcadores)
                GROUP BY TRIM(codigo_componente)
            ");
            mysqli_stmt_bind_param($stmtBom, str_repeat('s', count($bloco)), ...$bloco);
            mysqli_stmt_execute($stmtBom);
            $resBom = mysqli_stmt_get_result($stmtBom);
            while ($l = mysqli_fetch_assoc($resBom)) {
                if ($l['descricao'] !== null && $l['descricao'] !== '') { $descricoesBom[$l['codigo']] = $l['descricao']; }
            }
            mysqli_stmt_close($stmtBom);
        }
        mysqli_close($connMrp);

        $linhasAtualizadas = 0;
        $stmtUpd = mysqli_prepare($conn, "
            UPDATE processos SET descricao = ?
            WHERE TRIM(codigo_componente) = ?
              AND LOWER(TRIM(COALESCE(status, ''))) <> 'finalizado'
              AND (descricao IS NULL OR descricao <> ?)
        ");
        foreach ($descricoesBom as $codigoSync => $descSync) {
            mysqli_stmt_bind_param($stmtUpd, 'sss', $descSync, $codigoSync, $descSync);
            mysqli_stmt_execute($stmtUpd);
            $linhasAtualizadas += mysqli_stmt_affected_rows($stmtUpd);
        }
        mysqli_stmt_close($stmtUpd);

        $semBom = count($codigosSync) - count($descricoesBom);
        $mensagens[] = "🔄 Sincronização com a BOM: $linhasAtualizadas linha(s) com descrição atualizada."
            . ($semBom > 0 ? " $semBom componente(s) não estão na BOM e mantiveram a descrição digitada." : '');
    } catch (Throwable $erroSync) {
        error_log('Sincronização de descrições com a BOM falhou: ' . $erroSync->getMessage());
        $mensagens[] = '❌ Não consegui sincronizar com a BOM do MRP: ' . $erroSync->getMessage();
    }
}

// ---------- Cadastro manual ----------
// Dois caminhos:
//  1) "Novo processo" (padrão): o código é gerado automaticamente a partir de
//     Categoria, Planta e Modal (Solicitação também é obrigatória).
//  2) "Incluir em processo existente": escolhe um processo já cadastrado (em
//     aberto) e a linha nova entra com o MESMO código — não gera outro. Os
//     campos do cabeçalho que ficarem em branco (Solicitação, Categoria,
//     Planta, Modal, PO, Projeto, Fornecedor, Moeda, Tipo, FFW) são copiados
//     do processo escolhido.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'cadastro_manual') {
    $processoExistente = trim($_POST['processo_existente'] ?? '');
    $categoria = trim($_POST['categoria_manual'] ?? '') ?: null;
    $planta = trim($_POST['planta_manual'] ?? '') ?: null;
    $solicitacaoTexto = trim($_POST['solicitacao_manual'] ?? '');
    $modal = trim($_POST['modal_manual'] ?? '') ?: null;
    $fornecedor = trim($_POST['fornecedor_manual'] ?? '') ?: null;
    $po = trim($_POST['po_manual'] ?? '') ?: null;
    $projeto = trim($_POST['projeto_manual'] ?? '') ?: null;
    $moeda = trim($_POST['moeda_manual'] ?? '') ?: null;
    $tipo = trim($_POST['tipo_manual'] ?? '') ?: null;
    $ffw = trim($_POST['ffw_manual'] ?? '') ?: null;
    $solicitacao = $solicitacaoTexto !== '' ? parseDataProcessos($solicitacaoTexto) : null;

    $processo = null;
    $status = 'aberto'; // nunca digitado — só o confirmar_entrega.php fecha (vira "finalizado")

    $componenteManualCb = trim($_POST['codigo_componente_manual'] ?? '');
    if (componenteBloqueadoCompradorBomProc($componenteManualCb)) {
        $mensagens[] = '❌ ' . mensagemCompradorBom($componenteManualCb);
    } elseif ($processoExistente !== '') {
        $stmtBase = mysqli_prepare($conn, "
            SELECT MAX(status) AS status, MIN(solicitacao) AS solicitacao, MAX(categoria) AS categoria,
                   MAX(planta) AS planta, MAX(modal) AS modal, MAX(po) AS po, MAX(projeto) AS projeto,
                   MAX(fornecedor) AS fornecedor, MAX(moeda) AS moeda, MAX(tipo) AS tipo, MAX(ffw) AS ffw,
                   COUNT(*) AS linhas, MAX(TRIM(processo)) AS codigo
            FROM processos WHERE UPPER(TRIM(processo)) = UPPER(TRIM(?))
        ");
        mysqli_stmt_bind_param($stmtBase, 's', $processoExistente);
        mysqli_stmt_execute($stmtBase);
        $base = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtBase));
        mysqli_stmt_close($stmtBase);

        $statusBase = strtolower(trim((string) ($base['status'] ?? '')));
        if (!$base || (int) $base['linhas'] === 0) {
            $mensagens[] = "❌ O processo \"$processoExistente\" não existe.";
        } elseif ($statusBase === 'finalizado' || $statusBase === 'cancelado') {
            $mensagens[] = "❌ O processo \"$processoExistente\" está $statusBase — não dá pra incluir componentes nele.";
        } else {
            // código como está gravado (o digitado pode vir em minúscula)
            $processo = (string) ($base['codigo'] ?: $processoExistente);
            $solicitacao = $solicitacao ?? $base['solicitacao'];
            $categoria = $categoria ?? $base['categoria'];
            $planta = $planta ?? $base['planta'];
            $modal = $modal ?? $base['modal'];
            $po = $po ?? $base['po'];
            $projeto = $projeto ?? $base['projeto'];
            $fornecedor = $fornecedor ?? $base['fornecedor'];
            $moeda = $moeda ?? $base['moeda'];
            $tipo = $tipo ?? $base['tipo'];
            $ffw = $ffw ?? $base['ffw'];
        }
    } else {
        $faltando = [];
        if ($categoria === null) { $faltando[] = 'Categoria'; }
        if ($planta === null) { $faltando[] = 'Planta'; }
        if ($solicitacaoTexto === '') { $faltando[] = 'Solicitação'; }
        if ($modal === null) { $faltando[] = 'Modal'; }

        if (!empty($faltando)) {
            $mensagens[] = '❌ Preencha os campos obrigatórios antes de salvar: ' . implode(', ', $faltando) . '.';
        } else {
            $geracao = gerarCodigoProcesso($conn, $modal, $planta, $categoria, (string) $fornecedor);
            if ($geracao['codigo'] === null) {
                $mensagens[] = '❌ ' . $geracao['erro'];
            } else {
                $processo = $geracao['codigo'];
            }
        }
    }

    if ($processo !== null) {
        $stmt = mysqli_prepare($conn, "
            INSERT INTO processos (processo, status, solicitacao, categoria, planta, po, modal, projeto, material, codigo_componente, descricao, quantidade, hscode, ncm, fornecedor, preco, total, moeda, tipo, ffw, obs, controla_estoque)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $material = trim($_POST['material_manual'] ?? '') ?: null;
        $codigoComponente = trim($_POST['codigo_componente_manual'] ?? '') ?: null;
        $descricao = trim($_POST['descricao_manual'] ?? '') ?: null;
        $quantidade = parseNumeroBrProcessos(trim($_POST['quantidade_manual'] ?? ''));
        $hscode = trim($_POST['hscode_manual'] ?? '') ?: null;
        $ncm = trim($_POST['ncm_manual'] ?? '') ?: null;
        $preco = parseNumeroBrProcessos(trim($_POST['preco_manual'] ?? ''));
        // Total nunca é digitado — sempre calculado: quantidade × preço.
        $total = ($quantidade !== null && $preco !== null) ? $quantidade * $preco : null;
        $obs = trim($_POST['obs_manual'] ?? '') ?: null;
        // Checkbox desmarcado não vem no POST — ausência = "nao".
        $controlaEstoqueManual = isset($_POST['controla_estoque_manual']) ? 'sim' : 'nao';

        mysqli_stmt_bind_param(
            $stmt, 'sssssssssssdsssddsssss',
            $processo, $status, $solicitacao, $categoria, $planta, $po, $modal, $projeto, $material, $codigoComponente,
            $descricao, $quantidade, $hscode, $ncm, $fornecedor, $preco, $total, $moeda, $tipo, $ffw, $obs,
            $controlaEstoqueManual
        );
        if (mysqli_stmt_execute($stmt)) {
            // Comprador = login de quem cadastrou
            $idNovoProc = (int) mysqli_stmt_insert_id($stmt);
            $loginCadastro = loginUsuarioLogado();
            if ($idNovoProc > 0 && $loginCadastro !== null && processosTemCriadoPor($conn)) {
                $stmtCriado = mysqli_prepare($conn, "UPDATE processos SET criado_por = ? WHERE id = ?");
                mysqli_stmt_bind_param($stmtCriado, 'si', $loginCadastro, $idNovoProc);
                mysqli_stmt_execute($stmtCriado);
                mysqli_stmt_close($stmtCriado);
            }
            $mensagens[] = $processoExistente !== ''
                ? "✅ Componente incluído no processo \"$processo\"."
                : "✅ Processo \"$processo\" cadastrado (código gerado automaticamente).";
        } else {
            $mensagens[] = '❌ Erro ao cadastrar: ' . mysqli_stmt_error($stmt);
        }
        mysqli_stmt_close($stmt);
    }
}

// Processos em aberto (não finalizados nem cancelados), pro dropdown
// "Incluir em processo existente" do cadastro manual. Leva junto os dados do
// cabeçalho, pro JS preencher o formulário ao escolher um.
$processosAbertos = [];
$resAbertos = mysqli_query($conn, "
    SELECT processo, MIN(solicitacao) AS solicitacao, MAX(categoria) AS categoria, MAX(planta) AS planta,
           MAX(modal) AS modal, MAX(po) AS po, MAX(projeto) AS projeto, MAX(fornecedor) AS fornecedor,
           MAX(moeda) AS moeda, MAX(tipo) AS tipo, MAX(ffw) AS ffw
    FROM processos
    WHERE processo IS NOT NULL AND TRIM(processo) <> ''
    GROUP BY processo
    HAVING SUM(CASE WHEN LOWER(TRIM(COALESCE(status, ''))) IN ('finalizado', 'cancelado') THEN 1 ELSE 0 END) = 0
    ORDER BY processo DESC
");
if ($resAbertos) {
    while ($linhaAberto = mysqli_fetch_assoc($resAbertos)) {
        $linhaAberto['solicitacao'] = $linhaAberto['solicitacao'] ? dataBr($linhaAberto['solicitacao']) : '';
        $processosAbertos[$linhaAberto['processo']] = $linhaAberto;
    }
}

// Siglas de fornecedor (cadastradas em ⚙️ Parâmetros) — só consulta aqui
$siglasFornecedor = [];
try {
    $resSiglas = mysqli_query($conn, "SELECT fornecedor, sigla FROM siglas_fornecedor ORDER BY fornecedor");
    while ($resSiglas && ($ls = mysqli_fetch_assoc($resSiglas))) { $siglasFornecedor[] = $ls; }
} catch (Throwable $e) {
    $siglasFornecedor = []; // tabela ainda não criada
}

// Filtro de Status: "aberto" inclui status vazio/nulo (a tela mostra esses como Aberto)
function condicaoStatusProcesso(string $status): ?string {
    switch ($status) {
        case 'aberto':     return "LOWER(TRIM(COALESCE(status, ''))) NOT IN ('finalizado', 'cancelado')";
        case 'cancelado':  return "LOWER(TRIM(status)) = 'cancelado'";
        case 'finalizado': return "LOWER(TRIM(status)) = 'finalizado'";
        default:           return null;
    }
}

// ---------- Filtros da listagem (usados na tela e no Exportar CSV) ----------
// - Busca livre: vários termos separados por ; (ou quebra de linha),
//   procura em processo, componente, fornecedor, descrição e PROJETO, sem
//   diferenciar maiúscula/minúscula. Qualquer termo que bater já entra (OR).
// - Componente: também aceita vários separados por ;
// - Planta, Categoria e Fornecedor: sem diferenciar maiúscula/minúscula
//   ("project" e "PROJECT" são a mesma opção).
function termosBuscaProcessos(string $texto): array
{
    return array_values(array_unique(array_filter(array_map('trim', preg_split('/[;\r\n\t]+/', $texto)), fn($t) => $t !== '')));
}

function montarFiltrosProcessos(array $get): array
{
    $condicoes = [];
    $params = [];
    $tipos = '';

    $busca = trim((string) ($get['busca'] ?? ''));
    if ($busca !== '') {
        $partes = [];
        foreach (termosBuscaProcessos($busca) as $termo) {
            $partes[] = "(LOWER(COALESCE(processo, '')) LIKE ? OR LOWER(COALESCE(codigo_componente, '')) LIKE ? OR LOWER(COALESCE(fornecedor, '')) LIKE ? OR LOWER(COALESCE(descricao, '')) LIKE ? OR LOWER(COALESCE(projeto, '')) LIKE ? OR LOWER(COALESCE(po, '')) LIKE ?)";
            $like = '%' . mb_strtolower($termo, 'UTF-8') . '%';
            array_push($params, $like, $like, $like, $like, $like, $like);
            $tipos .= 'ssssss';
        }
        if ($partes) {
            $condicoes[] = '(' . implode(' OR ', $partes) . ')';
        }
    }

    $componente = trim((string) ($get['componente'] ?? ''));
    if ($componente !== '') {
        $partes = [];
        foreach (termosBuscaProcessos($componente) as $termo) {
            $partes[] = "LOWER(COALESCE(codigo_componente, '')) LIKE ?";
            $params[] = '%' . mb_strtolower($termo, 'UTF-8') . '%';
            $tipos .= 's';
        }
        if ($partes) {
            $condicoes[] = '(' . implode(' OR ', $partes) . ')';
        }
    }

    foreach (['planta', 'categoria', 'fornecedor'] as $coluna) {
        $valor = trim((string) ($get[$coluna] ?? ''));
        if ($valor !== '') {
            $condicoes[] = "UPPER(TRIM(COALESCE($coluna, ''))) = ?";
            $params[] = mb_strtoupper($valor, 'UTF-8');
            $tipos .= 's';
        }
    }

    $condStatus = condicaoStatusProcesso(trim((string) ($get['status'] ?? '')));
    if ($condStatus !== null) {
        $condicoes[] = $condStatus;
    }

    // Follow: Sim = processo já tem embarque no Follow; Não = ainda falta cadastrar
    $filtroFollowGet = trim((string) ($get['follow'] ?? ''));
    if ($filtroFollowGet === 'sim') {
        $condicoes[] = "EXISTS (SELECT 1 FROM follow fw WHERE UPPER(TRIM(fw.processo)) = UPPER(TRIM(processos.processo)))";
    } elseif ($filtroFollowGet === 'nao') {
        $condicoes[] = "NOT EXISTS (SELECT 1 FROM follow fw WHERE UPPER(TRIM(fw.processo)) = UPPER(TRIM(processos.processo)))";
    }

    // Produção: só os processos do comprador dela na BOM (usuarios.comprador_bom).
    // Mostra as linhas de componente liberado; linhas sem componente / N/A aparecem
    // se o processo tiver algum componente dela, ou se foi ela quem incluiu.
    $liberadosBom = componentesLiberadosCompradorBom();
    if ($liberadosBom !== null) {
        $semComp = "(codigo_componente IS NULL OR UPPER(TRIM(codigo_componente)) IN ('', 'N/A', 'NA', 'N.A.', '-', '--'))";
        $codigosLib = array_keys($liberadosBom);
        $partesProd = [];
        if ($codigosLib) {
            $ph = implode(',', array_fill(0, count($codigosLib), '?'));
            $partesProd[] = "UPPER(TRIM(codigo_componente)) IN ($ph)";
            $partesProd[] = "($semComp AND UPPER(TRIM(processo)) IN (SELECT UPPER(TRIM(p2.processo)) FROM processos p2 WHERE UPPER(TRIM(p2.codigo_componente)) IN ($ph)))";
            foreach ([1, 2] as $_) {
                foreach ($codigosLib as $cl) { $params[] = $cl; $tipos .= 's'; }
            }
        }
        if (isset($GLOBALS['conn']) && $GLOBALS['conn'] instanceof mysqli && processosTemCriadoPor($GLOBALS['conn'])) {
            $partesProd[] = "($semComp AND UPPER(TRIM(COALESCE(criado_por, ''))) = ?)";
            $params[] = mb_strtoupper(trim((string) nomeUsuarioLogado()), 'UTF-8');
            $tipos .= 's';
        }
        $condicoes[] = $partesProd ? '(' . implode(' OR ', $partesProd) . ')' : '1 = 0';
    }

    return [$condicoes, $params, $tipos];
}

// Opções únicas de um dropdown, sem repetir por maiúscula/minúscula
function opcoesUnicasProcessos(mysqli $conn, string $coluna): array
{
    $opcoes = [];
    $res = mysqli_query($conn, "SELECT UPPER(TRIM($coluna)) AS v FROM processos WHERE $coluna IS NOT NULL AND TRIM($coluna) <> '' GROUP BY UPPER(TRIM($coluna)) ORDER BY v");
    while ($linha = mysqli_fetch_assoc($res)) { $opcoes[] = $linha['v']; }
    return $opcoes;
}

// Ao ENTRAR na tela (sem filtro de Status na URL), já abre filtrado nos pendentes
// (status Aberto). Escolher "Todos" no filtro manda status= vazio e mostra tudo.
if (!isset($_GET['status'])) {
    $_GET['status'] = 'aberto';
}

// ---------- Exportação CSV ----------
if (isset($_GET['exportar'])) {
    [$condicoesExp, $paramsExp, $tiposExp] = montarFiltrosProcessos($_GET);
    $where = !empty($condicoesExp) ? ('WHERE ' . implode(' AND ', $condicoesExp)) : '';

    $sqlExport = "SELECT * FROM processos $where ORDER BY criado_em DESC";
    if (!empty($paramsExp)) {
        $stmtExport = mysqli_prepare($conn, $sqlExport);
        mysqli_stmt_bind_param($stmtExport, $tiposExp, ...$paramsExp);
        mysqli_stmt_execute($stmtExport);
        $resultExport = mysqli_stmt_get_result($stmtExport);
    } else {
        $resultExport = mysqli_query($conn, $sqlExport);
    }

    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="processos.csv"');
    echo "\xEF\xBB\xBF";
    $saida = fopen('php://output', 'w');
    fputcsv($saida, ['processo', 'status', 'solicitacao', 'categoria', 'planta', 'po', 'modal', 'projeto', 'codigo_componente', 'descricao', 'quantidade', 'ncm', 'fornecedor', 'preco', 'total', 'moeda', 'tipo', 'ffw', 'obs'], ';', '"', '');
    while ($linha = mysqli_fetch_assoc($resultExport)) {
        fputcsv($saida, [
            $linha['processo'], $linha['status'], $linha['solicitacao'], $linha['categoria'], $linha['planta'],
            $linha['po'], $linha['modal'], $linha['projeto'], $linha['codigo_componente'], $linha['descricao'],
            $linha['quantidade'] !== null ? number_format((float) $linha['quantidade'], 2, ',', '') : '',
            $linha['ncm'], $linha['fornecedor'],
            $linha['preco'] !== null ? number_format((float) $linha['preco'], 2, ',', '') : '',
            $linha['total'] !== null ? number_format((float) $linha['total'], 2, ',', '') : '',
            $linha['moeda'], $linha['tipo'], $linha['ffw'], $linha['obs'],
        ], ';', '"', '');
    }
    fclose($saida);
    exit;
}

// ---------- Listagem ----------
$porPagina = 50;
$pagina = isset($_GET['pagina']) ? max(1, (int) $_GET['pagina']) : 1;
$offset = ($pagina - 1) * $porPagina;
$busca = isset($_GET['busca']) ? trim($_GET['busca']) : '';
$filtroPlanta = trim($_GET['planta'] ?? '');
$filtroComponente = trim($_GET['componente'] ?? '');
$filtroCategoria = trim($_GET['categoria'] ?? '');
$filtroFornecedor = trim($_GET['fornecedor'] ?? '');
$filtroStatus = trim($_GET['status'] ?? '');
if (condicaoStatusProcesso($filtroStatus) === null) { $filtroStatus = ''; }
$filtroFollow = in_array($_GET['follow'] ?? '', ['sim', 'nao'], true) ? $_GET['follow'] : '';

// Listas pros filtros em dropdown (só valores que já existem de verdade na base)
$plantasDisponiveis = opcoesUnicasProcessos($conn, 'planta');
$categoriasDisponiveis = opcoesUnicasProcessos($conn, 'categoria');
$fornecedoresDisponiveis = opcoesUnicasProcessos($conn, 'fornecedor');

[$condicoes, $params, $tipos] = montarFiltrosProcessos($_GET);

$where = !empty($condicoes) ? ('WHERE ' . implode(' AND ', $condicoes)) : '';

$stmtTotal = mysqli_prepare($conn, "SELECT COUNT(*) AS total FROM processos $where");
if (!empty($params)) { mysqli_stmt_bind_param($stmtTotal, $tipos, ...$params); }
mysqli_stmt_execute($stmtTotal);
$total = (int) mysqli_fetch_assoc(mysqli_stmt_get_result($stmtTotal))['total'];
mysqli_stmt_close($stmtTotal);
$totalPaginas = max(1, (int) ceil($total / $porPagina));

// tem_follow: o processo já tem embarque cadastrado no Follow? (coluna "Follow")
$sql = "SELECT processos.*,
        EXISTS (SELECT 1 FROM follow fw WHERE UPPER(TRIM(fw.processo)) = UPPER(TRIM(processos.processo))) AS tem_follow
    FROM processos $where ORDER BY criado_em DESC LIMIT ? OFFSET ?";
$stmt = mysqli_prepare($conn, $sql);
if (!empty($params)) {
    mysqli_stmt_bind_param($stmt, $tipos . 'ii', ...array_merge($params, [$porPagina, $offset]));
} else {
    mysqli_stmt_bind_param($stmt, 'ii', $porPagina, $offset);
}
mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);
$rows = [];
while ($row = mysqli_fetch_assoc($result)) { $rows[] = $row; }

// Comprador de cada componente, direto da BOM do MRP (outro banco — mesma conexão
// MRP_DB_* usada na busca de descrição). Só busca os componentes desta página.
// Se o componente tiver mais de um comprador na BOM, mostra todos separados por
// vírgula. Se o MRP estiver fora (ou a coluna não existir), a coluna fica "—".
$compradoresBom = [];
$codigosPagina = array_values(array_unique(array_filter(array_map(fn($r) => trim((string) ($r['codigo_componente'] ?? '')), $rows))));
if (!empty($codigosPagina)) {
    try {
        $hostMrp = getenv('MRP_DB_HOST') ?: '';
        $userMrp = getenv('MRP_DB_USER') ?: '';
        $passMrp = getenv('MRP_DB_PASSWORD') ?: '';
        // DESEMPENHO: usa a conexão com o MRP que o login (auth.php) já abriu nesta página;
        // só abre uma nova se ela não existir.
        $connMrpComp = function_exists('conexaoMrpAuth') ? conexaoMrpAuth() : null;
        $connMrpCompPropria = false;
        if ($connMrpComp === null && $hostMrp !== '' && $userMrp !== '' && $passMrp !== '') {
            $connMrpComp = mysqli_init();
            mysqli_options($connMrpComp, MYSQLI_OPT_CONNECT_TIMEOUT, 8);
            mysqli_ssl_set($connMrpComp, null, null, getenv('MRP_DB_SSL_CA') ?: '/etc/ssl/certs/ca-certificates.crt', null, null);
            mysqli_real_connect($connMrpComp, $hostMrp, $userMrp, $passMrp, getenv('MRP_DB_NAME') ?: 'controle_mrp', (int) (getenv('MRP_DB_PORT') ?: 4000), null, MYSQLI_CLIENT_SSL);
            mysqli_set_charset($connMrpComp, 'utf8mb4');
            $connMrpCompPropria = true;
        }
        if ($connMrpComp !== null) {
            $phComp = implode(',', array_fill(0, count($codigosPagina), '?'));
            $stmtComp = mysqli_prepare($connMrpComp, "
                SELECT TRIM(codigo_componente) AS codigo,
                       GROUP_CONCAT(DISTINCT NULLIF(TRIM(comprador), '') ORDER BY TRIM(comprador) SEPARATOR ', ') AS comprador
                FROM bomnova
                WHERE TRIM(codigo_componente) IN ($phComp)
                GROUP BY TRIM(codigo_componente)
            ");
            mysqli_stmt_bind_param($stmtComp, str_repeat('s', count($codigosPagina)), ...$codigosPagina);
            mysqli_stmt_execute($stmtComp);
            $resComp = mysqli_stmt_get_result($stmtComp);
            while ($lc = mysqli_fetch_assoc($resComp)) {
                $compradoresBom[$lc['codigo']] = (string) ($lc['comprador'] ?? '');
            }
            mysqli_stmt_close($stmtComp);
            if ($connMrpCompPropria) {
                mysqli_close($connMrpComp); // a conexão do login continua aberta pro resto da página
            }
        }
    } catch (Throwable $erroComp) {
        error_log('Busca de comprador na BOM do MRP falhou: ' . $erroComp->getMessage());
    }
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Processos | Controle de Importação</title>
    <link href="assets/bootstrap.min.css" rel="stylesheet">
    <link href="assets/dashboard.css" rel="stylesheet">
    <style>
        /* Mesma largura da tela de Programação (98% da janela). O dashboard.css
           compartilhado trava .dashboard-container em 1780px — sobrescrito só aqui. */
        .dashboard-container { max-width: 98vw; }
        /* Espaçamento extra — a tabela tem muitas colunas, então o padding
           padrão do dashboard.css (12px) fica meio apertado nessa tela. */
        #tabela-processos td, #tabela-processos th { padding: 14px 16px; }
        #tabela-processos td { font-size: .85rem; }
        /* Descrição e Obs podem vir com texto longo sem espaço nenhum (ex.: uma
           palavra gigante) — sem isso, o texto "vaza" por cima da célula vizinha
           em vez de truncar com reticências. */
        #tabela-processos .description-cell {
            max-width: 220px;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
            /* dashboard.css define .description-cell com "display: block", o que
               tira a célula do alinhamento vertical normal da tabela (o texto sobe
               pro topo em vez de ficar centralizado como as outras colunas). Aqui
               a gente sobrescreve isso só nesta tabela, voltando pro comportamento
               padrão de célula. */
            display: table-cell;
            vertical-align: middle;
        }
        #tabela-processos .btn-remover-linha {
            border: none;
            background: none;
            color: #c53535;
            font-size: 1.05rem;
            cursor: pointer;
            line-height: 1;
        }
        #tabela-processos .btn-remover-linha:hover {
            color: #a12727;
        }
        /* Importar CSV / Siglas / Novo / Massa: botões lado a lado; o painel abre abaixo */
        .painel-acao > details > summary { display: none; }
        .painel-acao > details > :not(summary):first-of-type { margin-top: 0 !important; }
        #barra-acoes-processos .btn-painel { background: #fff; }
        #barra-acoes-processos .btn-painel.active { color: #fff; }
        #barra-acoes-processos .btn-outline-primary.active { background: var(--bs-primary); }
        #barra-acoes-processos .btn-outline-secondary.active { background: var(--bs-secondary); }
        #barra-acoes-processos .btn-outline-warning.active { background: var(--bs-warning); color: #000; }
        #tabela-processos td.celula-processo { cursor: cell; }
        #tabela-processos td.celula-processo:hover { background: #eef4fb; box-shadow: inset 0 0 0 1px #b9d3ef; }
        /* Estoque = Não (2ª coluna): vermelho, igual ao Follow = Não */
        #tabela-processos tbody td:nth-child(2) .status-sem_demanda { background: #fde2e2; color: #c53535; }
        /* Follow = Não (19ª coluna): vermelho */
        #tabela-processos tbody td:nth-child(19) .status-sem_demanda { background: #fde2e2; color: #c53535; }
        /* Status, Estoque e Excluir: cabeçalho centralizado em cima do conteúdo (os outros não mudam) */
        #tabela-processos th:nth-child(1), #tabela-processos th:nth-child(2), #tabela-processos th:last-child,
        #tabela-processos td:nth-child(1):not(:only-child), #tabela-processos td:nth-child(2),
        #tabela-processos td:last-child:not(:only-child) { text-align: center; }
        /* Fornecedor longo: uma linha só, corta com reticências (nome completo no title) */
        td.col-fornecedor { max-width: 160px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    </style>
</head>
<body>
    <header class="topbar">
        <div class="container-fluid dashboard-container d-flex flex-wrap align-items-center justify-content-between gap-3">
            <div>
                <span class="eyebrow">Controle de Importação • Processos</span>
                <h1>Processos</h1>
                <p class="mb-0"><?php echo numeroBr($total, 0); ?> processo(s) na base</p>
            </div>
            <nav class="d-flex flex-wrap gap-2" aria-label="Ações do sistema">
                <a class="btn btn-outline-light btn-sm" href="follow.php">Follow</a>
                <a class="btn btn-light btn-sm" href="processos.php">Processos</a>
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

        <?php if (isset($_GET['status_alterado'])): ?>
            <div class="alert alert-success">✅ Status do processo atualizado.</div>
        <?php endif; ?>

        <?php if (isset($_GET['bloq_dono'])): ?><div class="alert alert-warning py-2">🔒 <?php echo htmlspecialchars((string) $_GET['bloq_dono'], ENT_QUOTES, 'UTF-8'); ?></div><?php endif; ?>
        <?php if (isset($_GET['excluido'])): ?>
            <?php if ($_GET['excluido'] === '0'): ?>
                <div class="alert alert-warning">🔒 Linha não excluída: ela está Finalizada (entrega já confirmada e lançada no estoque do MRP).</div>
            <?php else: ?>
                <div class="alert alert-success">✅ Processo excluído.</div>
            <?php endif; ?>
        <?php endif; ?>

        <?php if (!empty($mensagens)): ?>
            <div class="alert alert-info">
                <?php foreach ($mensagens as $msg): ?>
                    <div><?php echo h($msg); ?></div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
        <?php if (componentesLiberadosCompradorBom() !== null): ?>
            <div class="alert alert-info py-2 small">🔒 Acesso Produção: aparecem só os processos com componentes em que você é o <strong>Comprador na BOM</strong><?php echo nomesCompradorBomUsuario() ? ' (' . h(implode(', ', nomesCompradorBomUsuario())) . ')' : ' — seu usuário ainda não tem esse nome configurado (peça a um Administrador em Usuários)'; ?>.</div>
        <?php endif; ?>

        <?php $abrirMassa = (($_POST['acao'] ?? '') === 'massa_processos'); ?>
        <div class="d-flex flex-wrap gap-2 mb-3" id="barra-acoes-processos">
            <button type="button" class="btn btn-sm btn-outline-primary btn-painel" data-painel="painel-importar">📤 Importar CSV</button>
            <button type="button" class="btn btn-sm btn-outline-secondary btn-painel" data-painel="painel-siglas">🔤 Siglas (<?php echo count($siglasFornecedor); ?>)</button>
            <button type="button" class="btn btn-sm btn-outline-secondary btn-painel" data-painel="painel-novo">➕ Novo processo / componente</button>
            <button type="button" class="btn btn-sm btn-outline-warning btn-painel<?php echo $abrirMassa ? ' active' : ''; ?>" data-painel="painel-massa">⚡ Atualização em massa</button>
        </div>

        <section class="filter-panel mb-4 painel-acao" id="painel-importar" style="display:none">
            <details open>
                <summary class="fw-bold" style="cursor:pointer;">📤 Importar novo arquivo CSV</summary>
                <form method="POST" enctype="multipart/form-data" class="row g-3 align-items-end mt-3"
                      onsubmit="const m = this.querySelector('input[name=modo_importacao]:checked'); return !m || m.value !== 'substituir' || confirm('ATENÇÃO: Excluir e substituir vai APAGAR todas as linhas NÃO finalizadas (abertas e canceladas) e deixar só o que está no arquivo. As finalizadas ficam. Continuar?');">
                    <div class="col-md-6">
                        <label class="form-label">Arquivo CSV</label>
                        <input type="file" name="arquivo_csv" class="form-control" accept=".csv" required>
                    </div>
                    <div class="col-md-3">
                        <button type="submit" class="btn btn-primary w-100">Importar</button>
                    </div>
                    <div class="col-12">
                        <label class="form-label fw-bold mb-2">O que fazer com os dados?</label>
                        <div class="list-group" style="font-size:.9rem;">
                            <label class="list-group-item d-flex gap-2">
                                <input class="form-check-input flex-shrink-0" type="radio" name="modo_importacao" value="sem_duplicar" checked>
                                <span><strong>Adicionar sem duplicar</strong> — só entram as linhas novas. Se já existir no banco uma linha com o mesmo
                                <strong>Processo + Componente + Data (solicitação)</strong>, ela não é duplicada: se o processo estiver <strong>em aberto</strong>,
                                atualiza os <strong>demais campos</strong> (PO, Quantidade, Preço, Moeda, Descrição…; a data gravada fica; coluna vazia não apaga); se estiver finalizado ou cancelado, é ignorada.
                                O mesmo componente repetido no arquivo (mesmo Processo + Data) vira <strong>1 linha com a quantidade somada</strong>. Componente vazio ou N/A não é somado.</span>
                            </label>
                            <label class="list-group-item d-flex gap-2">
                                <input class="form-check-input flex-shrink-0" type="radio" name="modo_importacao" value="substituir">
                                <span><strong>Excluir e substituir</strong> — apaga <strong>todas as linhas não finalizadas</strong> (abertas e canceladas) e importa o arquivo.
                                As <strong>finalizadas não são mexidas</strong> (linha igual a uma finalizada no arquivo é ignorada). Se alguma linha der erro, nada é apagado.</span>
                            </label>
                        </div>
                        <small class="text-muted d-block mt-2">Nos dois modos, depois da importação, processos com entrega já confirmada no Follow ficam como <strong>Finalizado</strong>.</small>
                    </div>
                </form>
                <p class="mt-3 mb-0" style="font-size:.8rem; color:var(--muted);">
                    Colunas esperadas (primeira linha = cabeçalho, qualquer ordem):<br>
                    <code>estoque, processo, solicitacao, categoria, planta, po, modal, projeto, componente, descricao, quantidade, ncm, fornecedor, preco, total, moeda</code><br>
                    Só <code>processo</code> é obrigatório — as demais colunas podem faltar. <strong>Não existe coluna <code>status</code></strong>: todo processo nasce "aberto" automaticamente, e só vira "finalizado" quando o embarque correspondente é confirmado na tela Confirmar Entrega. Separador: vírgula ou ponto e vírgula (detectado automaticamente).<br>
                    <strong>Coluna <code>estoque</code></strong> (aceita também <code>controla_estoque</code>): use <code>sim</code>/<code>não</code> (ou <code>s</code>/<code>n</code>, <code>yes</code>/<code>no</code>, <code>1</code>/<code>0</code>) pra já subir cada linha com o Estoque certo, sem precisar alternar depois — se a coluna faltar ou vier com um valor não reconhecido, categoria "tooling" nasce "Não" e as demais nascem "Sim". É só o valor inicial: o botão Sim/Não na tabela continua liberado pra alternar a qualquer momento (menos em processo já finalizado).
                </p>
            </details>
        </section>

        <section class="filter-panel mb-4 painel-acao" id="painel-siglas" style="display:none">
            <details open>
                <summary class="fw-bold" style="cursor:pointer;">🔤 Siglas de fornecedor (Release) — <?php echo count($siglasFornecedor); ?> cadastrada(s)</summary>
                <div class="mt-2">
                    <input type="search" id="busca-sigla" class="form-control form-control-sm mb-2" style="max-width:320px" placeholder="Buscar fornecedor ou sigla...">
                    <div class="table-responsive" style="max-height:320px; overflow:auto;">
                        <table class="table table-sm mb-0" id="tabela-siglas" style="max-width:520px">
                            <thead><tr><th>Fornecedor</th><th class="text-center">Sigla</th></tr></thead>
                            <tbody>
                            <?php foreach ($siglasFornecedor as $sg): ?>
                                <tr><td><?php echo h($sg['fornecedor']); ?></td><td class="text-center"><strong><?php echo h($sg['sigla']); ?></strong></td></tr>
                            <?php endforeach; ?>
                            <?php if (!$siglasFornecedor): ?><tr><td colspan="2" class="text-muted">Nenhuma sigla cadastrada.</td></tr><?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                    <small class="text-muted d-block mt-2">Só consulta. Para cadastrar ou trocar uma sigla: <a href="parametros_importacao.php">⚙️ Parâmetros</a> → Siglas de fornecedor. O código do processo Release usa a sigla (ex.: Y26S3SM01).</small>
                </div>
            </details>
        </section>

        <section class="filter-panel mb-4 painel-acao" id="painel-novo" style="display:none">
            <details open>
                <summary class="fw-bold" style="cursor:pointer;">➕ Novo processo / incluir componente (cadastro manual)</summary>
                <form method="POST" class="row g-3 mt-3">
                    <input type="hidden" name="acao" value="cadastro_manual">
                    <div class="col-md-4">
                        <label class="form-label">Incluir em</label>
                        <input type="text" name="processo_existente" id="processo_existente" class="form-control" list="lista-processos-abertos" autocomplete="off"
                               placeholder="Em branco = novo processo (gera código novo)" oninput="escolherProcessoExistente()" onchange="escolherProcessoExistente()">
                        <datalist id="lista-processos-abertos">
                            <?php foreach ($processosAbertos as $codAberto => $pa): ?>
                                <option value="<?php echo h($codAberto); ?>"><?php echo h(($pa['po'] ? 'PO ' . $pa['po'] : '') . ($pa['fornecedor'] ? ' — ' . $pa['fornecedor'] : '')); ?></option>
                            <?php endforeach; ?>
                        </datalist>
                        <small class="text-muted" id="aviso_processo_existente">Digite um processo em aberto pra adicionar um componente nele, com o mesmo código. Em branco = processo novo.</small>
                    </div>
                    <div class="col-md-8"></div>
                    <div class="col-md-2">
                        <label class="form-label">Processo <small class="text-muted">(prévia — só confirma ao salvar)</small></label>
                        <input type="text" id="preview_codigo_processo" class="form-control" value="Preencha Categoria, Planta e Modal" disabled>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label">Solicitação *</label>
                        <input type="text" name="solicitacao_manual" class="form-control" placeholder="dd/mm/aaaa" required>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label">Categoria *</label>
                        <input type="text" name="categoria_manual" id="categoria_manual" class="form-control" placeholder="tooling / project / other / release" required oninput="aplicarPadraoControlaEstoqueTooling(); atualizarPreviewCodigoProcesso();">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label">Planta *</label>
                        <input type="text" name="planta_manual" id="planta_manual" class="form-control" required oninput="atualizarPreviewCodigoProcesso()">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label">PO</label>
                        <input type="text" name="po_manual" class="form-control">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label">Modal *</label>
                        <input type="text" name="modal_manual" id="modal_manual" class="form-control" placeholder="aereo / sea / road / courier" required oninput="atualizarPreviewCodigoProcesso()">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label">Projeto</label>
                        <input type="text" name="projeto_manual" class="form-control">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label">Componente</label>
                        <input type="text" name="codigo_componente_manual" id="codigo_componente_manual" class="form-control" oninput="buscarDescricaoBomProcesso()" onchange="buscarDescricaoBomProcesso(true)">
                        <small id="status_descricao_bom" class="text-muted"></small>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Descrição</label>
                        <input type="text" name="descricao_manual" id="descricao_manual" class="form-control" oninput="this.dataset.auto = ''">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label">Quantidade</label>
                        <input type="text" name="quantidade_manual" id="quantidade_manual" class="form-control" oninput="calcularTotalProcesso()">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label">NCM</label>
                        <input type="text" name="ncm_manual" class="form-control">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label">Fornecedor</label>
                        <input type="text" name="fornecedor_manual" id="fornecedor_manual" class="form-control" list="lista-siglas-fornecedor" autocomplete="off" oninput="atualizarPreviewCodigoProcesso();" title="Na categoria Release, o código usa a sigla deste fornecedor">
                        <datalist id="lista-siglas-fornecedor">
                            <?php foreach ($siglasFornecedor as $sg): ?><option value="<?php echo h($sg['fornecedor']); ?>">sigla <?php echo h($sg['sigla']); ?></option><?php endforeach; ?>
                        </datalist>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label">Preço</label>
                        <input type="text" name="preco_manual" id="preco_manual" class="form-control" oninput="calcularTotalProcesso()">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label">Total <small class="text-muted">(qtd × preço)</small></label>
                        <input type="text" id="total_manual_display" class="form-control" readonly placeholder="—">
                        <input type="hidden" name="total_manual" id="total_manual">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label">Moeda</label>
                        <input type="text" name="moeda_manual" class="form-control" placeholder="usd">
                    </div>
                    <div class="col-md-12">
                        <label class="form-label">Observações</label>
                        <input type="text" name="obs_manual" class="form-control">
                    </div>
                    <div class="col-md-3">
                        <div class="form-check mt-4">
                            <input type="checkbox" name="controla_estoque_manual" id="controla_estoque_manual" class="form-check-input" checked onchange="controlaEstoqueManualTocadoPeloUsuario = true;">
                            <label class="form-check-label" for="controla_estoque_manual">Controla estoque (entra no Confirmar Entrega)</label>
                        </div>
                        <small class="text-muted">Desmarque pra tooling, amostra e itens que não devem alimentar o estoque do MRP.</small>
                    </div>
                    <div class="col-md-2">
                        <button type="submit" class="btn btn-primary w-100">Salvar</button>
                    </div>
                </form>
            </details>
        </section>

        <section class="filter-panel mb-4 painel-acao" id="painel-massa" style="<?php echo $abrirMassa ? '' : 'display:none'; ?>">
            <details open>
                <summary class="fw-bold" style="cursor:pointer;">⚡ Atualização em massa (por Processo ou PO)</summary>
                <form method="POST" class="row g-2 align-items-end mt-2" id="form-massa-processos">
                    <input type="hidden" name="acao" value="massa_processos">
                    <div class="col-auto">
                        <label class="form-label small mb-1">Alvo</label>
                        <select name="alvo_tipo" id="massa-alvo-tipo" class="form-select form-select-sm">
                            <option value="processo">Processo</option>
                            <option value="po">PO</option>
                        </select>
                    </div>
                    <div class="col-auto">
                        <label class="form-label small mb-1">Processo ou PO</label>
                        <input type="text" name="alvo_valor" id="massa-alvo-valor" class="form-control form-control-sm" list="massa-lista-processos" autocomplete="off" required style="width:200px">
                    </div>
                    <div class="col-auto">
                        <label class="form-label small mb-1">Ação</label>
                        <select name="operacao_massa" id="massa-operacao-proc" class="form-select form-select-sm" required>
                            <option value="">Escolha...</option>
                            <option value="data">Alterar Solicitação (data)</option>
                            <option value="po">Incluir / trocar PO</option>
                            <option value="processo">Trocar Processo</option>
                            <option value="cancelar">⛔ Cancelar</option>
                            <option value="reabrir">↩️ Reabrir (cancelados → aberto)</option>
                            <option value="estoque_sim">Estoque → Sim</option>
                            <option value="estoque_nao">Estoque → Não</option>
                            <option value="excluir">🗑️ Excluir linhas</option>
                        </select>
                    </div>
                    <div class="col-auto" id="massa-valor-proc-box" style="display:none">
                        <label class="form-label small mb-1" id="massa-valor-proc-label">Novo valor</label>
                        <input type="text" name="valor_massa" id="massa-valor-proc" class="form-control form-control-sm" style="width:200px">
                    </div>
                    <div class="col-auto">
                        <button type="submit" class="btn btn-warning btn-sm">Aplicar</button>
                    </div>
                </form>
                <small class="text-muted d-block mt-2">Age em <strong>todas as linhas</strong> do Processo ou da PO (sem diferenciar maiúscula/minúscula). Linhas já <strong>finalizadas</strong> nunca são alteradas nem excluídas. Excluir não mexe no Follow nem no Pagamento. Trocar Processo com alvo = Processo leva junto Follow e Pagamento; com alvo = PO, só as linhas da PO mudam. Cancelar/Reabrir com alvo = Processo também muda o Pagamento. Lembre: linha que já estava na Programação do MRP não sai de lá sozinha.</small>
                <datalist id="massa-lista-processos">
                    <?php foreach ($processosAbertos as $codAberto => $_dadosAberto): ?><option value="<?php echo h($codAberto); ?>"><?php endforeach; ?>
                </datalist>
                <script>
                    (function () {
                        const op = document.getElementById('massa-operacao-proc');
                        const box = document.getElementById('massa-valor-proc-box');
                        const lbl = document.getElementById('massa-valor-proc-label');
                        const inp = document.getElementById('massa-valor-proc');
                        const alvoTipo = document.getElementById('massa-alvo-tipo');
                        op.addEventListener('change', function () {
                            const rotulos = { data: 'Nova Solicitação (dd/mm/aaaa)', po: 'PO', processo: 'Novo Processo' };
                            box.style.display = rotulos[op.value] ? '' : 'none';
                            lbl.textContent = rotulos[op.value] || '';
                            inp.required = !!rotulos[op.value];
                            inp.value = '';
                        });
                        document.getElementById('form-massa-processos').addEventListener('submit', function (e) {
                            const alvo = (alvoTipo.value === 'po' ? 'PO ' : 'Processo ') + document.getElementById('massa-alvo-valor').value;
                            let msg = 'Aplicar "' + op.options[op.selectedIndex].text + '" em TODAS as linhas de ' + alvo + '?';
                            if (op.value === 'excluir') msg += '\n\nATENÇÃO: a exclusão não pode ser desfeita.';
                            if (!confirm(msg)) e.preventDefault();
                        });
                    })();
                </script>
            </details>
        </section>

        <section class="filter-panel mb-4">
            <form method="GET" class="row g-3 align-items-end">
                <div class="col-md-4">
                    <label class="form-label">Buscar por processo, PO, projeto, componente, fornecedor ou descrição</label>
                    <input type="text" name="busca" class="form-control" value="<?php echo h($busca); ?>" placeholder="Vários: separe com ; (ex.: Y26S3P0010; VWB)">
                </div>
                <div class="col-md-2">
                    <label class="form-label">Planta</label>
                    <select name="planta" class="form-select">
                        <option value="">Todas</option>
                        <?php foreach ($plantasDisponiveis as $pl): ?>
                            <option value="<?php echo h($pl); ?>" <?php echo mb_strtoupper($filtroPlanta, 'UTF-8') === $pl ? 'selected' : ''; ?>><?php echo h($pl); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label">Componente</label>
                    <input type="text" name="componente" class="form-control" value="<?php echo h($filtroComponente); ?>" placeholder="Ex.: 11001199; 12003225">
                </div>
                <div class="col-md-2">
                    <label class="form-label">Categoria</label>
                    <select name="categoria" class="form-select">
                        <option value="">Todas</option>
                        <?php foreach ($categoriasDisponiveis as $cat): ?>
                            <option value="<?php echo h($cat); ?>" <?php echo mb_strtoupper($filtroCategoria, 'UTF-8') === $cat ? 'selected' : ''; ?>><?php echo h($cat); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label">Fornecedor</label>
                    <select name="fornecedor" class="form-select">
                        <option value="">Todos</option>
                        <?php foreach ($fornecedoresDisponiveis as $forn): ?>
                            <option value="<?php echo h($forn); ?>" <?php echo mb_strtoupper($filtroFornecedor, 'UTF-8') === $forn ? 'selected' : ''; ?>><?php echo h($forn); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label">Status</label>
                    <select name="status" class="form-select">
                        <option value="">Todos</option>
                        <?php foreach (['aberto' => 'Aberto', 'cancelado' => 'Cancelado', 'finalizado' => 'Finalizado'] as $valorSt => $rotuloSt): ?>
                            <option value="<?php echo $valorSt; ?>" <?php echo $filtroStatus === $valorSt ? 'selected' : ''; ?>><?php echo $rotuloSt; ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label">Follow</label>
                    <select name="follow" class="form-select">
                        <option value="">Todos</option>
                        <option value="sim" <?php echo $filtroFollow === 'sim' ? 'selected' : ''; ?>>Sim (já no Follow)</option>
                        <option value="nao" <?php echo $filtroFollow === 'nao' ? 'selected' : ''; ?>>Não (falta cadastrar)</option>
                    </select>
                </div>
                <div class="col-md-2">
                    <button type="submit" class="btn btn-primary w-100">Buscar</button>
                </div>
                <div class="col-md-2">
                    <a href="processos.php?status=" class="btn btn-outline-secondary w-100" title="Tira todos os filtros (mostra todos os status)">Limpar filtros</a>
                </div>
                <div class="col-md-2">
                    <a href="?exportar=1&busca=<?php echo urlencode($busca); ?>&planta=<?php echo urlencode($filtroPlanta); ?>&componente=<?php echo urlencode($filtroComponente); ?>&categoria=<?php echo urlencode($filtroCategoria); ?>&fornecedor=<?php echo urlencode($filtroFornecedor); ?>&status=<?php echo urlencode($filtroStatus); ?>&follow=<?php echo urlencode($filtroFollow); ?>" class="btn btn-outline-secondary w-100">Exportar CSV</a>
                </div>
                <div class="col-md-2">
                    <button type="submit" form="form-sync-bom" class="btn btn-outline-primary w-100" title="Atualiza a descrição dos processos não finalizados com a descrição da BOM do MRP (componentes que não estão na BOM ficam como estão)">🔄 Sincronizar descrições com a BOM</button>
                </div>
                <div class="col-md-2">
                    <button type="submit" form="form-recalcular-codigos" class="btn btn-outline-primary w-100" title="Refaz o código dos processos não finalizados de acordo com o Modal, Planta e Categoria cadastrados (mantém ano e sequencial)">🔧 Atualizar códigos</button>
                </div>
            </form>
            <form method="POST" id="form-recalcular-codigos" class="d-none" onsubmit="return confirm('Atualizar o código dos processos não finalizados de acordo com Modal/Planta/Categoria? O Follow, Pagamento e Comparativos acompanham.');">
                <input type="hidden" name="acao" value="recalcular_codigos">
            </form>
            <form method="POST" id="form-sync-bom" class="d-none" onsubmit="return confirm('Atualizar a descrição dos processos não finalizados com a descrição da BOM do MRP?');">
                <input type="hidden" name="acao" value="sincronizar_descricoes_bom">
            </form>
        </section>

        <section class="table-card">
            <div class="table-toolbar">
                <div>
                    <span class="eyebrow text-primary">Resultado</span>
                    <h2>Processos</h2>
                    <p><?php echo numeroBr($total, 0); ?> encontrado(s)</p>
                </div>
            </div>
            <div class="table-responsive">
                <table class="table mrp-table mb-0" id="tabela-processos" style="min-width: 2150px;">
                    <thead>
                        <tr>
                            <th>Status</th>
                            <th>Estoque</th>
                            <th>Processo</th>
                            <th>Solicitação</th>
                            <th>Categoria</th>
                            <th>Planta</th>
                            <th>PO</th>
                            <th>Modal</th>
                            <th>Projeto</th>
                            <th>Componente</th>
                            <th>Descrição</th>
                            <th>Quantidade</th>
                            <th>NCM</th>
                            <th>Fornecedor</th>
                            <th>Preço</th>
                            <th>Total</th>
                            <th>Moeda</th>
                            <th title="Login de quem incluiu a linha (cadastro manual ou CSV). Em cinza: linha antiga, comprador da BOM do MRP">Comprador</th>
                            <th class="text-center" title="Sim = processo já cadastrado no Follow; Não = ainda falta cadastrar">Follow</th>
                            <th>Obs</th>
                            <th class="no-print">Excluir</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($rows)): ?>
                            <tr><td colspan="21" class="empty-state">Nenhum processo encontrado.</td></tr>
                        <?php else: ?>
                            <?php foreach ($rows as $r): ?>
                                <?php
                                    $id = (int) $r['id'];
                                    $statusAtualRow = strtolower(trim((string) ($r['status'] ?? '')));
                                    $statusFinalizado = $statusAtualRow === 'finalizado';
                                    $statusCancelado = $statusAtualRow === 'cancelado';
                                    $controlaEstoqueRow = strtolower(trim((string) ($r['controla_estoque'] ?? 'sim'))) === 'sim';
                                    // Produção: linha de outra pessoa fica só leitura (o servidor também barra)
                                    $donoOkRow = podeAlterarRegistroDe($r['criado_por'] ?? null);
                                    if (!$donoOkRow) { ob_start(); }
                                ?>
                                <tr>
                                    <td>
                                        <?php if ($statusFinalizado): ?>
                                            <span class="status-badge status-ok" title="Finalizado (entrega confirmada) — não pode mais mudar">Finalizado</span>
                                        <?php else: ?>
                                            <form method="POST" class="d-inline m-0">
                                                <input type="hidden" name="acao" value="toggle_status_processo">
                                                <input type="hidden" name="processo" value="<?php echo h($r['processo']); ?>">
                                                <input type="hidden" name="pagina_atual" value="<?php echo $pagina; ?>">
                                                <input type="hidden" name="busca_atual" value="<?php echo h($busca); ?>">
                                                <input type="hidden" name="planta_atual" value="<?php echo h($filtroPlanta); ?>">
                                                <input type="hidden" name="componente_atual" value="<?php echo h($filtroComponente); ?>">
                                                <input type="hidden" name="categoria_atual" value="<?php echo h($filtroCategoria); ?>">
                                                <input type="hidden" name="fornecedor_atual" value="<?php echo h($filtroFornecedor); ?>">
                                                <input type="hidden" name="status_atual" value="<?php echo h($filtroStatus); ?>">
                                                <button type="submit" class="status-badge border-0 <?php echo $statusCancelado ? 'status-critico' : 'status-atencao'; ?>" style="cursor:pointer;" title="Clique pra alternar entre Aberto e Cancelado">
                                                    <?php echo $statusCancelado ? 'Cancelado' : 'Aberto'; ?>
                                                </button>
                                            </form>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($statusFinalizado): ?>
                                            <span class="status-badge <?php echo $controlaEstoqueRow ? 'status-ok' : 'status-sem_demanda'; ?>" title="Finalizado — não é possível mudar">
                                                <?php echo $controlaEstoqueRow ? 'Sim' : 'Não'; ?>
                                            </span>
                                        <?php else: ?>
                                            <form method="POST" class="d-inline m-0">
                                                <input type="hidden" name="acao" value="toggle_controla_estoque">
                                                <input type="hidden" name="id" value="<?php echo $id; ?>">
                                                <input type="hidden" name="pagina_atual" value="<?php echo $pagina; ?>">
                                                <input type="hidden" name="busca_atual" value="<?php echo h($busca); ?>">
                                                <input type="hidden" name="planta_atual" value="<?php echo h($filtroPlanta); ?>">
                                                <input type="hidden" name="componente_atual" value="<?php echo h($filtroComponente); ?>">
                                                <input type="hidden" name="categoria_atual" value="<?php echo h($filtroCategoria); ?>">
                                                <input type="hidden" name="fornecedor_atual" value="<?php echo h($filtroFornecedor); ?>">
                                                <input type="hidden" name="status_atual" value="<?php echo h($filtroStatus); ?>">
                                                <button type="submit" class="status-badge border-0 <?php echo $controlaEstoqueRow ? 'status-ok' : 'status-sem_demanda'; ?>" style="cursor:pointer;" title="Clique pra alternar — 'Não' significa que esse item não entra no Confirmar Entrega (ex.: tooling, amostra)">
                                                    <?php echo $controlaEstoqueRow ? 'Sim' : 'Não'; ?>
                                                </button>
                                            </form>
                                        <?php endif; ?>
                                    </td>
                                    <td class="<?php echo $statusFinalizado ? '' : 'celula-processo'; ?>" title="<?php echo $statusFinalizado ? 'Processo finalizado — o código não pode mais ser trocado' : 'Duplo clique para trocar o código do processo (todas as linhas, Follow e Pagamento)'; ?>"><span class="component-code"><?php echo h($r['processo']); ?></span></td>
                                    <td class="celula-editavel" data-id="<?php echo $id; ?>" data-campo="solicitacao" data-valor-bruto="<?php echo $r['solicitacao'] ? h(dataBr($r['solicitacao'])) : ''; ?>"><?php echo dataBr($r['solicitacao']); ?></td>
                                    <td class="celula-editavel" data-id="<?php echo $id; ?>" data-campo="categoria" data-valor-bruto="<?php echo h($r['categoria'] ?? ''); ?>"><?php echo h($r['categoria'] ?: '—'); ?></td>
                                    <td class="celula-editavel" data-id="<?php echo $id; ?>" data-campo="planta" data-valor-bruto="<?php echo h($r['planta'] ?? ''); ?>"><?php echo h($r['planta'] ?: '—'); ?></td>
                                    <td class="celula-editavel" data-id="<?php echo $id; ?>" data-campo="po" data-valor-bruto="<?php echo h($r['po'] ?? ''); ?>"><?php echo h($r['po'] ?: '—'); ?></td>
                                    <td class="celula-editavel" data-id="<?php echo $id; ?>" data-campo="modal" data-valor-bruto="<?php echo h($r['modal'] ?? ''); ?>"><?php echo h($r['modal'] ?: '—'); ?></td>
                                    <td class="celula-editavel" data-id="<?php echo $id; ?>" data-campo="projeto" data-valor-bruto="<?php echo h($r['projeto'] ?? ''); ?>"><?php echo h($r['projeto'] ?: '—'); ?></td>
                                    <td class="celula-editavel" data-id="<?php echo $id; ?>" data-campo="codigo_componente" data-valor-bruto="<?php echo h($r['codigo_componente'] ?? ''); ?>"><?php echo h($r['codigo_componente'] ?: '—'); ?></td>
                                    <td class="celula-editavel description-cell" data-id="<?php echo $id; ?>" data-campo="descricao" data-valor-bruto="<?php echo h($r['descricao'] ?? ''); ?>" title="<?php echo h($r['descricao'] ?? ''); ?>"><?php echo h($r['descricao'] ?: '—'); ?></td>
                                    <td class="celula-editavel col-quantidade" data-id="<?php echo $id; ?>" data-campo="quantidade" data-valor-bruto="<?php echo $r['quantidade'] !== null ? numeroBr($r['quantidade'], 0) : ''; ?>"><?php echo numeroBr($r['quantidade'], 0); ?></td>
                                    <td class="celula-editavel" data-id="<?php echo $id; ?>" data-campo="ncm" data-valor-bruto="<?php echo h($r['ncm'] ?? ''); ?>"><?php echo h($r['ncm'] ?: '—'); ?></td>
                                    <td class="celula-editavel col-fornecedor" data-id="<?php echo $id; ?>" data-campo="fornecedor" data-valor-bruto="<?php echo h($r['fornecedor'] ?? ''); ?>" title="<?php echo h($r['fornecedor'] ?? ''); ?>"><?php echo h($r['fornecedor'] ?: '—'); ?></td>
                                    <td class="celula-editavel col-preco" data-id="<?php echo $id; ?>" data-campo="preco" data-valor-bruto="<?php echo $r['preco'] !== null ? numeroBr($r['preco']) : ''; ?>"><?php echo numeroBr($r['preco']); ?></td>
                                    <td class="col-total"><?php echo numeroBr($r['total']); ?></td>
                                    <td class="celula-editavel" data-id="<?php echo $id; ?>" data-campo="moeda" data-valor-bruto="<?php echo h($r['moeda'] ?? ''); ?>"><?php echo h($r['moeda'] ?: '—'); ?></td>
                                    <?php
                                        // Comprador = login de quem incluiu a linha. Linha antiga (sem esse
                                        // registro) mostra o comprador da BOM do MRP, em cinza.
                                        $criadoPorRow = trim((string) ($r['criado_por'] ?? ''));
                                        $compradorRow = $compradoresBom[trim((string) ($r['codigo_componente'] ?? ''))] ?? '';
                                    ?>
                                    <?php if ($criadoPorRow !== ''): ?>
                                        <td title="Incluído por <?php echo h($criadoPorRow); ?>"><?php echo h($criadoPorRow); ?></td>
                                    <?php else: ?>
                                        <td class="text-muted fst-italic" title="<?php echo h($compradorRow !== '' ? 'Da BOM do MRP — linha incluída antes de registrar quem incluiu' : 'Sem registro de quem incluiu'); ?>"><?php echo $compradorRow !== '' ? h($compradorRow) : '—'; ?></td>
                                    <?php endif; ?>
                                    <td class="text-center">
                                        <?php if (!empty($r['tem_follow'])): ?>
                                            <span class="status-badge status-ok" title="Processo já cadastrado no Follow">Sim</span>
                                        <?php else: ?>
                                            <span class="status-badge status-sem_demanda" title="Ainda não cadastrado no Follow">Não</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="celula-editavel description-cell" data-id="<?php echo $id; ?>" data-campo="obs" data-valor-bruto="<?php echo h($r['obs'] ?? ''); ?>" title="<?php echo h($r['obs'] ?? ''); ?>"><?php echo h($r['obs'] ?: '—'); ?></td>
                                    <td class="no-print">
                                        <form method="POST" class="d-inline m-0" onsubmit="return confirm('Excluir este processo? Essa ação não pode ser desfeita.');">
                                            <input type="hidden" name="acao" value="excluir_processo">
                                            <input type="hidden" name="id" value="<?php echo $id; ?>">
                                            <input type="hidden" name="pagina_atual" value="<?php echo $pagina; ?>">
                                            <input type="hidden" name="busca_atual" value="<?php echo h($busca); ?>">
                                            <input type="hidden" name="planta_atual" value="<?php echo h($filtroPlanta); ?>">
                                            <input type="hidden" name="componente_atual" value="<?php echo h($filtroComponente); ?>">
                                            <input type="hidden" name="categoria_atual" value="<?php echo h($filtroCategoria); ?>">
                                            <input type="hidden" name="fornecedor_atual" value="<?php echo h($filtroFornecedor); ?>">
                                                <input type="hidden" name="status_atual" value="<?php echo h($filtroStatus); ?>">
                                            <button type="submit" class="btn-remover-linha" title="Excluir">✕</button>
                                        </form>
                                    </td>
                                </tr>
                                <?php if (!$donoOkRow) {
                                    // Tira o duplo clique, trava os botões e troca o ✕ por 🔒
                                    $tituloDonoRow = h('Linha de ' . trim((string) $r['criado_por']) . ' — você só pode alterar as suas');
                                    $htmlRow = ob_get_clean();
                                    $htmlRow = str_replace(['celula-editavel', 'celula-processo', 'style="cursor:pointer;"'], ['', '', 'style="cursor:not-allowed;" disabled'], $htmlRow);
                                    $htmlRow = preg_replace('#<button type="submit" class="btn-remover-linha"[^>]*>✕</button>#u', '<span class="text-muted" title="' . $tituloDonoRow . '">🔒</span>', $htmlRow);
                                    $htmlRow = preg_replace('#<tr>#', '<tr title="' . $tituloDonoRow . '">', $htmlRow, 1);
                                    echo $htmlRow;
                                } ?>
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
                                    <a class="page-link" href="?pagina=<?php echo $p; ?>&busca=<?php echo urlencode($busca); ?>&planta=<?php echo urlencode($filtroPlanta); ?>&componente=<?php echo urlencode($filtroComponente); ?>&categoria=<?php echo urlencode($filtroCategoria); ?>&fornecedor=<?php echo urlencode($filtroFornecedor); ?>&status=<?php echo urlencode($filtroStatus); ?>&follow=<?php echo urlencode($filtroFollow); ?>"><?php echo $p; ?></a>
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
        // Converte texto em formato BR ("1.234,56") ou número puro em float JS.
        function parseNumeroBrProcJs(texto) {
            if (!texto) return 0;
            texto = String(texto).trim();
            if (texto.includes(',')) {
                texto = texto.replace(/\./g, '').replace(',', '.');
            }
            const n = parseFloat(texto);
            return isNaN(n) ? 0 : n;
        }

        // Categoria "tooling" pré-marca Controla estoque como "Não" ao digitar
        // no cadastro manual — só um valor inicial sugerido: o checkbox continua
        // 100% editável, e paramos de mexer nele assim que o usuário mesmo o tocar.
        let controlaEstoqueManualTocadoPeloUsuario = false;
        function aplicarPadraoControlaEstoqueTooling() {
            if (controlaEstoqueManualTocadoPeloUsuario) return;
            const campoCategoria = document.getElementById('categoria_manual');
            const checkboxControlaEstoque = document.getElementById('controla_estoque_manual');
            if (!campoCategoria || !checkboxControlaEstoque) return;
            const categoria = campoCategoria.value.trim().toLowerCase();
            checkboxControlaEstoque.checked = categoria !== 'tooling';
        }

        // Prévia do código do processo — consulta o servidor (o sequencial
        // depende do maior já usado no banco, não dá pra calcular só no
        // navegador) sempre que Categoria/Planta/Modal mudam. É só uma
        // prévia: o código de verdade é gerado (e gravado) só ao clicar em
        // Salvar, então pode mudar se outra pessoa cadastrar um processo
        // entre a prévia e o salvamento. Debounce de 400ms pra não disparar
        // uma requisição a cada letra digitada.
        let debouncePreviewCodigoProcesso = null;
        function atualizarPreviewCodigoProcesso() {
            clearTimeout(debouncePreviewCodigoProcesso);
            debouncePreviewCodigoProcesso = setTimeout(buscarPreviewCodigoProcesso, 400);
        }

        // Processos em aberto (cabeçalho de cada um), pro "Incluir em".
        const processosAbertos = <?php echo json_encode($processosAbertos, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;
        const camposCabecalhoProcesso = {
            solicitacao: 'solicitacao_manual', categoria: 'categoria_manual', planta: 'planta_manual',
            modal: 'modal_manual', po: 'po_manual', projeto: 'projeto_manual', fornecedor: 'fornecedor_manual',
            moeda: 'moeda_manual', tipo: 'tipo_manual', ffw: 'ffw_manual',
        };

        // Ao escolher um processo existente: mostra o código dele na prévia,
        // preenche o cabeçalho com os dados dele (dá pra mudar se quiser) e
        // tira a obrigatoriedade de Solicitação/Categoria/Planta/Modal.
        // Voltando pra "Novo processo", limpa o cabeçalho e volta ao normal.
        // Mapa MAIÚSCULO → código como está gravado (digitação sem diferenciar maiúscula/minúscula)
        const processosAbertosMapa = {};
        Object.keys(processosAbertos).forEach((c) => { processosAbertosMapa[c.trim().toUpperCase()] = c; });
        let processoExistenteAnterior = null;

        function escolherProcessoExistente() {
            const campoExistente = document.getElementById('processo_existente');
            const digitado = campoExistente.value.trim();
            const codigo = digitado ? (processosAbertosMapa[digitado.toUpperCase()] || '') : '';
            const aviso = document.getElementById('aviso_processo_existente');
            if (aviso) {
                aviso.textContent = digitado && !codigo
                    ? '⚠️ Processo não encontrado entre os abertos — confira o código (ou deixe em branco pra criar um novo).'
                    : 'Digite um processo em aberto pra adicionar um componente nele, com o mesmo código. Em branco = processo novo.';
                aviso.classList.toggle('text-danger', !!(digitado && !codigo));
            }
            // só mexe no cabeçalho quando o processo reconhecido muda (evita limpar a cada letra)
            if (codigo === processoExistenteAnterior) return;
            processoExistenteAnterior = codigo;
            if (codigo && campoExistente.value !== codigo && document.activeElement !== campoExistente) campoExistente.value = codigo;
            const form = campoExistente.form;
            const dados = codigo ? processosAbertos[codigo] : null;
            Object.entries(camposCabecalhoProcesso).forEach(([chave, nome]) => {
                const campo = form.querySelector('[name="' + nome + '"]');
                if (!campo) return;
                campo.value = dados ? (dados[chave] || '') : '';
                if (['solicitacao_manual', 'categoria_manual', 'planta_manual', 'modal_manual'].includes(nome)) {
                    campo.required = !dados;
                }
            });
            if (dados) {
                aplicarPadraoControlaEstoqueTooling();
                document.getElementById('preview_codigo_processo').value = codigo;
            } else {
                buscarPreviewCodigoProcesso();
            }
        }

        function buscarPreviewCodigoProcesso() {
            const campoPreview = document.getElementById('preview_codigo_processo');
            const existente = document.getElementById('processo_existente');
            const codigoExistente = existente && existente.value.trim() ? (processosAbertosMapa[existente.value.trim().toUpperCase()] || '') : '';
            if (codigoExistente) {
                if (campoPreview) campoPreview.value = codigoExistente;
                return;
            }
            const categoria = (document.getElementById('categoria_manual').value || '').trim();
            const planta = (document.getElementById('planta_manual').value || '').trim();
            const modal = (document.getElementById('modal_manual').value || '').trim();

            if (!campoPreview) return;
            if (!categoria || !planta || !modal) {
                campoPreview.value = 'Preencha Categoria, Planta e Modal';
                return;
            }

            campoPreview.value = 'Calculando...';
            const dados = new URLSearchParams({
                acao: 'ajax_preview_codigo_processo',
                categoria: categoria,
                planta: planta,
                modal: modal,
                fornecedor: (document.getElementById('fornecedor_manual').value || '').trim(),
            });

            fetch('processos.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: dados.toString(),
            })
                .then((resposta) => resposta.json())
                .then((json) => {
                    campoPreview.value = json.ok ? json.codigo : (json.erro || 'Não foi possível calcular.');
                })
                .catch(() => {
                    campoPreview.value = 'Erro ao calcular a prévia.';
                });
        }

        // Ao digitar o Componente, busca a descrição na BOM do MRP (outro
        // banco — o servidor faz a ponte). Só preenche se a Descrição estiver
        // vazia ou tiver sido preenchida automaticamente antes; se você
        // digitou a descrição na mão, ela é mantida.
        let debounceDescricaoBom = null;
        function buscarDescricaoBomProcesso(imediato) {
            clearTimeout(debounceDescricaoBom);
            debounceDescricaoBom = setTimeout(() => {
                const codigo = document.getElementById('codigo_componente_manual').value.trim();
                const campoDesc = document.getElementById('descricao_manual');
                const status = document.getElementById('status_descricao_bom');
                const podeSobrescrever = campoDesc.value.trim() === '' || campoDesc.dataset.auto === '1';
                if (!codigo) { status.textContent = ''; if (campoDesc.dataset.auto === '1') { campoDesc.value = ''; } return; }
                status.textContent = 'buscando na BOM...';
                fetch('processos.php?ajax=descricao_bom&codigo=' + encodeURIComponent(codigo))
                    .then((r) => r.json())
                    .then((json) => {
                        if (document.getElementById('codigo_componente_manual').value.trim() !== codigo) return;
                        if (json.descricao) {
                            status.textContent = 'descrição da BOM';
                            if (podeSobrescrever) { campoDesc.value = json.descricao; campoDesc.dataset.auto = '1'; }
                        } else {
                            status.textContent = 'não encontrado na BOM — digite a descrição';
                            if (campoDesc.dataset.auto === '1') { campoDesc.value = ''; campoDesc.dataset.auto = ''; }
                        }
                    })
                    .catch(() => { status.textContent = ''; });
            }, imediato ? 0 : 500);
        }

        // Total = Quantidade × Preço. Nunca digitado — sempre recalculado.
        function calcularTotalProcesso() {
            const quantidade = parseNumeroBrProcJs(document.getElementById('quantidade_manual').value);
            const preco = parseNumeroBrProcJs(document.getElementById('preco_manual').value);
            const total = quantidade * preco;
            const textoTotal = total.toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
            document.getElementById('total_manual_display').value = textoTotal;
            document.getElementById('total_manual').value = textoTotal;
        }

        // A tabela recalcula o Total da linha ao vivo (sem reload) sempre que
        // Quantidade ou Preço são editados por duplo clique — o servidor também
        // já grava o total recalculado, isso só evita esperar a página recarregar.
        document.addEventListener('inline-edit:salvo', function (evento) {
            const campo = evento.detail && evento.detail.campo;
            if (campo !== 'quantidade' && campo !== 'preco') return;
            const linha = evento.target.closest('tr');
            if (!linha) return;
            const celQtd = linha.querySelector('.col-quantidade');
            const celPreco = linha.querySelector('.col-preco');
            const celTotal = linha.querySelector('.col-total');
            if (!celQtd || !celPreco || !celTotal) return;
            const quantidade = parseNumeroBrProcJs(celQtd.dataset.valorBruto);
            const preco = parseNumeroBrProcJs(celPreco.dataset.valorBruto);
            const total = quantidade * preco;
            celTotal.textContent = total.toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        });
    </script>
    <script>
        // Status e Controla estoque agora trocam a badge por AJAX (sem
        // recarregar a página, então o scroll nem se mexe). Excluir continua
        // recarregando (a linha some da lista), então só ele guarda/restaura
        // a posição do scroll.
        document.addEventListener('submit', function (evento) {
            const form = evento.target;
            const acaoInput = form.querySelector('input[name="acao"]');
            if (!acaoInput) return;
            const acao = acaoInput.value;

            if (acao === 'toggle_status_processo' || acao === 'toggle_controla_estoque') {
                evento.preventDefault();
                const dados = new URLSearchParams(new FormData(form));
                dados.set('acao', 'ajax_' + acao);

                fetch('processos.php', {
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
                        const botao = form.querySelector('button[type="submit"]');
                        if (!botao) return;
                        botao.textContent = json.texto;
                        botao.classList.remove('status-ok', 'status-atencao', 'status-critico', 'status-sem_demanda');
                        botao.classList.add(json.classe);
                    })
                    .catch(() => {
                        alert('Erro de conexão ao atualizar. Tente de novo.');
                    });
                return;
            }

            if (acao === 'excluir_processo') {
                sessionStorage.setItem('processos_scroll', String(window.scrollY));
            }
        });
        window.addEventListener('DOMContentLoaded', function () {
            const scrollSalvo = sessionStorage.getItem('processos_scroll');
            if (scrollSalvo !== null) {
                window.scrollTo(0, parseInt(scrollSalvo, 10) || 0);
                sessionStorage.removeItem('processos_scroll');
            }
        });
    </script>
    <script>
        // Botões Importar CSV / Siglas / Novo / Massa: abre um painel por vez (clicar de novo fecha)
        document.querySelectorAll('#barra-acoes-processos .btn-painel').forEach((btn) => {
            btn.addEventListener('click', () => {
                const alvo = document.getElementById(btn.dataset.painel);
                const abrir = alvo.style.display === 'none';
                document.querySelectorAll('.painel-acao').forEach((p) => { p.style.display = 'none'; });
                document.querySelectorAll('#barra-acoes-processos .btn-painel').forEach((b) => b.classList.remove('active'));
                if (abrir) { alvo.style.display = ''; btn.classList.add('active'); }
            });
        });
    </script>
    <script>
        // Duplo clique na coluna Processo: troca o código do processo inteiro
        // (todas as linhas dele na tela, Follow, Pagamento e Comparativos).
        document.addEventListener('dblclick', function (e) {
            const celula = e.target.closest('#tabela-processos td.celula-processo');
            if (!celula || celula.querySelector('input')) return;
            const span = celula.querySelector('.component-code');
            const antigo = (span ? span.textContent : '').trim();
            if (!antigo) return;
            const htmlOriginal = celula.innerHTML;
            const input = document.createElement('input');
            input.type = 'text';
            input.value = antigo;
            input.className = 'form-control form-control-sm';
            input.style.minWidth = '130px';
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
                if (!confirm('Trocar o processo ' + antigo + ' para ' + novo + '?\n\nVale para TODAS as linhas desse processo e também para Follow, Pagamento e Comparativos.')) { voltar(); return; }
                input.disabled = true;
                fetch('processos.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: new URLSearchParams({ acao: 'ajax_renomear_processo', processo_atual: antigo, processo_novo: novo }).toString(),
                })
                    .then((r) => r.json())
                    .then((json) => {
                        voltar();
                        if (!json.ok) { alert(json.erro || 'Não foi possível trocar o processo.'); return; }
                        document.querySelectorAll('#tabela-processos tbody tr').forEach((tr) => {
                            const s = tr.querySelector('.component-code');
                            if (s && s.textContent.trim().toUpperCase() === antigo.toUpperCase()) {
                                s.textContent = json.novo;
                                tr.querySelectorAll('input[name="processo"]').forEach((inp) => { inp.value = json.novo; });
                            }
                        });
                    })
                    .catch(() => { voltar(); alert('Erro de conexão. Tente de novo.'); });
            };
            input.addEventListener('blur', salvar);
            input.addEventListener('keydown', (ev) => {
                if (ev.key === 'Enter') { ev.preventDefault(); input.blur(); }
                else if (ev.key === 'Escape') { ev.preventDefault(); resolvido = true; voltar(); }
            });
        });
    </script>
    <script>
        // Busca na lista de siglas
        (function () {
            const busca = document.getElementById('busca-sigla');
            if (!busca) return;
            busca.addEventListener('input', () => {
                const t = busca.value.trim().toLowerCase();
                document.querySelectorAll('#tabela-siglas tbody tr').forEach((tr) => {
                    tr.style.display = tr.textContent.toLowerCase().includes(t) ? '' : 'none';
                });
            });
        })();
    </script>
    <script>
        window.INLINE_EDIT_ENDPOINT = 'processos.php';
        window.INLINE_EDIT_ACAO = 'ajax_editar_campo';
    </script>
    <script src="assets/inline-edit.js"></script>
    <script>
        // Modal / Planta / Categoria: edição por duplo clique PRÓPRIA (no lugar
        // do inline-edit.js só nessas 3 colunas), pra poder atualizar NA HORA,
        // sem recarregar: o valor em todas as linhas do processo e o código
        // novo (ex.: Y26S1P0059 → Y26A1P0059). Enter/sair salva; Esc cancela.
        (function () {
            const camposCodigo = ['modal', 'planta', 'categoria'];

            function linhasDoProcesso(codigo) {
                return Array.from(document.querySelectorAll('#tabela-processos tbody tr')).filter((tr) => {
                    const span = tr.querySelector('.component-code');
                    return span && span.textContent.trim() === codigo;
                });
            }

            function aplicarNaTela(codigoAntigo, codigoNovo, campo, exibido, valorBruto) {
                linhasDoProcesso(codigoAntigo).forEach((tr) => {
                    const celula = tr.querySelector('td[data-campo="' + campo + '"]');
                    if (celula) {
                        celula.textContent = exibido;
                        celula.dataset.valorBruto = valorBruto;
                    }
                    if (codigoNovo && codigoNovo !== codigoAntigo) {
                        const span = tr.querySelector('.component-code');
                        if (span) span.textContent = codigoNovo;
                        tr.querySelectorAll('input[name="processo"]').forEach((inp) => { inp.value = codigoNovo; });
                    }
                });
            }

            document.addEventListener('dblclick', (e) => {
                const celula = e.target.closest('#tabela-processos td.celula-editavel');
                if (!celula || !camposCodigo.includes(celula.dataset.campo)) return;
                e.stopImmediatePropagation();
                e.preventDefault();
                if (celula.querySelector('input')) return;

                const tr = celula.closest('tr');
                const codigoAntigo = (tr.querySelector('.component-code') || {}).textContent?.trim() || '';
                const htmlOriginal = celula.innerHTML;
                const valorAtual = celula.dataset.valorBruto || '';
                const input = document.createElement('input');
                input.type = 'text';
                input.value = valorAtual;
                input.className = 'form-control form-control-sm';
                input.style.minWidth = '90px';
                celula.innerHTML = '';
                celula.appendChild(input);
                input.focus();
                input.select();

                let resolvido = false;
                const voltar = () => { celula.innerHTML = htmlOriginal; };
                const salvar = () => {
                    if (resolvido) return;
                    resolvido = true;
                    const novo = input.value.trim();
                    input.disabled = true;
                    fetch('processos.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                        body: new URLSearchParams({ acao: 'ajax_editar_campo', id: celula.dataset.id, campo: celula.dataset.campo, valor: novo }).toString(),
                    })
                        .then((r) => r.json())
                        .then((json) => {
                            if (!json.ok) { voltar(); alert(json.erro || 'Não foi possível salvar.'); return; }
                            celula.innerHTML = '';
                            aplicarNaTela(codigoAntigo, json.novo_codigo || codigoAntigo, celula.dataset.campo, json.exibido ?? (novo || '—'), novo);
                            // garante a própria célula (caso o código esteja fora do padrão)
                            celula.textContent = json.exibido ?? (novo || '—');
                            celula.dataset.valorBruto = novo;
                        })
                        .catch(() => { voltar(); alert('Erro de conexão. Tente de novo.'); });
                };
                input.addEventListener('blur', salvar);
                input.addEventListener('keydown', (ev) => {
                    if (ev.key === 'Enter') { ev.preventDefault(); input.blur(); }
                    else if (ev.key === 'Escape') { ev.preventDefault(); resolvido = true; voltar(); }
                });
            }, true);
        })();
    </script>
</body>
</html>
