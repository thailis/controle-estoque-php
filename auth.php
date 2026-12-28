<?php
// auth.php
//
// Inclua este arquivo no topo de TODA página que exige login, logo depois do
// require_once 'conexao.php'. Ele cuida da sessão e oferece os helpers:
//   exigirLogin()        -> redireciona pro login.php se não estiver logado
//   ehComprador()        -> true se o usuário logado pode editar dados (comprador, administrador OU produção)
//   exigirComprador()    -> bloqueia (403) qualquer ação de escrita se não puder editar
//   ehAdministrador()    -> true só pro papel administrador
//   exigirAdministrador()-> bloqueia (403) quem não for administrador (usado em usuarios.php)
//
// Papéis existentes:
//   'administrador' -> acessa e edita tudo (igual comprador) + gerencia usuários
//   'comprador'     -> acessa e edita tudo, EXCETO gerenciar usuários
//   'producao'      -> igual ao comprador, EXCETO: não acessa as telas de Parâmetros
//                      (Compra e Importação), não altera a BOM (só enxerga) e
//                      não pode usar "Limpar tabela antes de importar" (nem "Limpar
//                      tudo" / "Excluir e substituir") em nenhuma importação
//   'visualizador'  -> só enxerga, não pode alterar nada nem ver a tela de usuários
//
// O perfil (papel), o nome e o status (ativo) são RELIDOS do banco a cada página:
// mudar o perfil em Usuários vale no próximo clique, sem sair e entrar de novo; usuário
// desativado ou excluído é deslogado na hora.
//
// Também aplica em todas as telas o idioma escolhido no login (Português / English / 中文).

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Diagnóstico: acrescente ?tempo=1 (ou &tempo=1) no endereço de qualquer tela e aparece,
// no canto de baixo, quanto tempo o servidor levou pra montar a página. Sem isso, nada muda.
if (PHP_SAPI !== 'cli' && isset($_GET['tempo'])) {
    $inicioTempoPagina = (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true));
    register_shutdown_function(function () use ($inicioTempoPagina): void {
        echo '<div style="position:fixed;bottom:8px;right:8px;z-index:99999;background:#14213d;color:#fff;padding:4px 10px;border-radius:6px;font:12px monospace">⏱ servidor: '
            . number_format((microtime(true) - $inicioTempoPagina) * 1000, 0, ',', '.') . ' ms</div>';
    });
}

// Diagnóstico: acrescente ?tempo=1 (ou &tempo=1) no endereço de qualquer tela e aparece,
// no canto de baixo, quanto tempo o servidor levou pra montar a página. Sem isso, nada muda.
if (PHP_SAPI !== 'cli' && isset($_GET['tempo'])) {
    $inicioTempoPagina = (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true));
    register_shutdown_function(function () use ($inicioTempoPagina): void {
        echo '<div style="position:fixed;bottom:8px;right:8px;z-index:99999;background:#14213d;color:#fff;padding:4px 10px;border-radius:6px;font:12px monospace">⏱ servidor: '
            . number_format((microtime(true) - $inicioTempoPagina) * 1000, 0, ',', '.') . ' ms</div>';
    });
}

// Diagnóstico: acrescente ?tempo=1 (ou &tempo=1) no endereço de qualquer tela e aparece,
// no canto de baixo, quanto tempo o servidor levou pra montar a página. Sem isso, nada muda.
if (PHP_SAPI !== 'cli' && isset($_GET['tempo'])) {
    $inicioTempoPagina = (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true));
    register_shutdown_function(function () use ($inicioTempoPagina): void {
        echo '<div style="position:fixed;bottom:8px;right:8px;z-index:99999;background:#14213d;color:#fff;padding:4px 10px;border-radius:6px;font:12px monospace">⏱ servidor: '
            . number_format((microtime(true) - $inicioTempoPagina) * 1000, 0, ',', '.') . ' ms</div>';
    });
}

// ---------- Perfil sempre atualizado (relido do banco a cada página) ----------
// Telas do MRP: usa a conexão $conn da própria página (banco do MRP).
// Telas da Importação: a $conn delas é do banco da Importação, então abre uma conexão
// rápida com o banco do MRP (variáveis DB_*, as mesmas do conexao.php do MRP).
// Se o banco não responder, segue com o perfil que já estava na sessão (não derruba a tela).
// Conexão com o banco do MRP (usuarios, bomnova). Nas telas do MRP é a própria $conn;
// nas da Importação abre uma conexão rápida com as variáveis DB_* (fechada no fim).
function conexaoMrpAuth(): ?mysqli
{
    static $c = false;
    if ($c !== false) {
        return $c;
    }
    $c = null;
    $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_FILENAME'] ?? ''));
    if (!str_contains($script, '/importacao/') && isset($GLOBALS['conn']) && $GLOBALS['conn'] instanceof mysqli) {
        return $c = $GLOBALS['conn'];
    }
    try {
        $host = getenv('DB_HOST') ?: '';
        $user = getenv('DB_USER') ?: '';
        if ($host === '' || $user === '') {
            return null;
        }
        $x = mysqli_init();
        mysqli_options($x, MYSQLI_OPT_CONNECT_TIMEOUT, 5);
        mysqli_ssl_set($x, null, null, getenv('DB_SSL_CA') ?: '/etc/ssl/certs/ca-certificates.crt', null, null);
        if (@mysqli_real_connect($x, (getenv('DB_PERSISTENTE') === '1' ? 'p:' : '') . $host, $user, getenv('DB_PASSWORD') ?: '', getenv('DB_NAME') ?: 'controle_mrp', (int) (getenv('DB_PORT') ?: 4000), null, MYSQLI_CLIENT_SSL)) {
            mysqli_set_charset($x, 'utf8mb4');
            $c = $x;
        }
    } catch (Throwable $e) {
        $c = null;
    }
    return $c;
}

function atualizarPerfilDaSessao(): void
{
    if (PHP_SAPI === 'cli' || empty($_SESSION['usuario_id'])) {
        return;
    }
    try {
        $connPerfil = conexaoMrpAuth();
        if ($connPerfil === null) {
            return;
        }
        $idUsuario = (int) $_SESSION['usuario_id'];
        // comprador_bom = nome do usuário na coluna Comprador da BOM (perfil Produção).
        // DESEMPENHO: 1 consulta só (antes: SHOW COLUMNS + SELECT a cada página). Se a coluna
        // ainda não existir no banco, cai na consulta sem ela.
        try {
            $stmt = mysqli_prepare($connPerfil, "SELECT nome, papel, ativo, comprador_bom FROM usuarios WHERE id = ?");
        } catch (Throwable $e) {
            $stmt = false;
        }
        if (!$stmt) {
            $stmt = mysqli_prepare($connPerfil, "SELECT nome, papel, ativo, NULL AS comprador_bom FROM usuarios WHERE id = ?");
        }
        mysqli_stmt_bind_param($stmt, 'i', $idUsuario);
        mysqli_stmt_execute($stmt);
        $usuarioBanco = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);
    } catch (Throwable $e) {
        error_log('atualizarPerfilDaSessao: ' . $e->getMessage());
        return; // banco fora: mantém o perfil da sessão
    }

    // Excluído ou desativado: sai na hora
    if (!$usuarioBanco || (int) $usuarioBanco['ativo'] !== 1) {
        $_SESSION = [];
        session_destroy();
        $mensagem = 'Seu acesso foi desativado. Fale com um Administrador.';
        if (str_starts_with((string) ($_POST['acao'] ?? ''), 'ajax') || isset($_GET['ajax'])) {
            http_response_code(401);
            header('Content-Type: application/json; charset=UTF-8');
            echo json_encode(['ok' => false, 'erro' => $mensagem]);
        } else {
            header('Location: /login.php');
        }
        exit;
    }

    $_SESSION['papel'] = (string) $usuarioBanco['papel'];
    $_SESSION['usuario_nome'] = (string) $usuarioBanco['nome'];
    $_SESSION['comprador_bom'] = trim((string) ($usuarioBanco['comprador_bom'] ?? ''));
}
atualizarPerfilDaSessao();

// ---------- Tradução das telas (Português / English / 中文) ----------
// O idioma é escolhido na tela de LOGIN (login.php) e fica guardado no navegador;
// aqui o Google Tradutor só APLICA esse idioma em todas as telas (MRP e Importação),
// sem mostrar seletor. Fica aqui porque toda página inclui o auth.php. Traduz títulos, menus,
// botões, rótulos e cabeçalhos de tabela; os DADOS (linhas das tabelas, campos
// digitados, listas de sugestão) ficam de fora (classe notranslate), pra códigos,
// descrições e nomes de fornecedor não serem "traduzidos" errado.
// O idioma escolhido fica guardado no navegador e vale pras outras telas.
// Só mexe em páginas HTML (CSV, JSON e PDF não são tocados).
// DESEMPENHO: o tradutor só entra quando o idioma escolhido no login NÃO é português
// (cookie googtrans = "/pt/en" ou "/pt/zh-CN"; em português o login apaga o cookie).
// Em português a tela fica mais leve: sem o script externo do Google e sem a varredura
// de siglas em todas as linhas das tabelas (pesada na Evolução geral e na Programação).
$idiomaSite = strtolower(trim((string) substr((string) strrchr((string) ($_COOKIE['googtrans'] ?? ''), '/'), 1)));
if (PHP_SAPI !== 'cli' && $idiomaSite !== '' && $idiomaSite !== 'pt') {
    ob_start(function (string $html): string {
        if (stripos($html, '</body>') === false || stripos($html, 'id="seletor-idioma-site"') !== false) {
            return $html;
        }
        $widget = <<<'HTML'
<div id="seletor-idioma-site" class="notranslate no-print" style="display:none"><div id="google_translate_element"></div></div>
<style>
    /* esconde a barra do Google no topo, que empurrava o site pra baixo */
    .goog-te-banner-frame, body > .skiptranslate { display: none !important; }
    body { top: 0 !important; }
</style>
<script>
    (function () {
        // dados ficam sem traduzir
        document.querySelectorAll('tbody, datalist, input, textarea, .component-code').forEach(function (el) { el.classList.add('notranslate'); });

        // Siglas nunca traduzidas (ex.: BOM virava "GOOD"). Só em MAIÚSCULAS, como palavra inteira.
        var siglas = /\b(BOM|MRP|EDI|MOQ|NCM|SAP|PO|FFW|ETA|ETD|TT|FT|CI|PL|CBM|RB|OA|UnM|U\.M\.)\b/g;
        var walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT, {
            acceptNode: function (n) {
                var pai = n.parentNode;
                if (!pai || /^(SCRIPT|STYLE|TEXTAREA|OPTION)$/.test(pai.nodeName) || pai.closest('.notranslate')) return NodeFilter.FILTER_REJECT;
                siglas.lastIndex = 0;
                return siglas.test(n.nodeValue) ? NodeFilter.FILTER_ACCEPT : NodeFilter.FILTER_REJECT;
            }
        });
        var nos = [];
        while (walker.nextNode()) nos.push(walker.currentNode);
        nos.forEach(function (n) {
            var frag = document.createDocumentFragment();
            var texto = n.nodeValue, ultimo = 0, m;
            siglas.lastIndex = 0;
            while ((m = siglas.exec(texto)) !== null) {
                if (m.index > ultimo) frag.appendChild(document.createTextNode(texto.slice(ultimo, m.index)));
                var span = document.createElement('span');
                span.className = 'notranslate';
                span.textContent = m[0];
                frag.appendChild(span);
                ultimo = m.index + m[0].length;
            }
            if (ultimo < texto.length) frag.appendChild(document.createTextNode(texto.slice(ultimo)));
            n.parentNode.replaceChild(frag, n);
        });

        // O idioma é escolhido na tela de LOGIN (cookie "googtrans"); aqui só é aplicado.
    })();
    function googleTranslateElementInit() {
        new google.translate.TranslateElement({ pageLanguage: 'pt', includedLanguages: 'pt,en,zh-CN', autoDisplay: false }, 'google_translate_element');
    }
</script>
<script src="https://translate.google.com/translate_a/element.js?cb=googleTranslateElementInit" async></script>
HTML;
        return str_ireplace('</body>', $widget . '</body>', $html);
    });
}

// ---------- Restrições do papel Produção (valem pra TODAS as telas, MRP e Importação) ----------
// Ficam aqui no auth.php pra não depender de cada tela: toda página já inclui este arquivo.
if (($_SESSION['papel'] ?? '') === 'producao') {
    $scriptAtualProducao = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    $ehPostProducao = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
    $bloqueioProducao = null;

    // Telas de Parâmetros (MRP e Importação): Produção não acessa (nem ver, nem alterar)
    $telasParametrosProducao = ['parametros_compra.php', 'parametros_importacao.php'];
    if (in_array($scriptAtualProducao, $telasParametrosProducao, true)) {
        http_response_code(403);
        if ($ehPostProducao || isset($_GET['ajax'])) {
            header('Content-Type: application/json; charset=UTF-8');
            echo json_encode(['ok' => false, 'erro' => 'Seu acesso é Produção: sem acesso aos Parâmetros.']);
        } else {
            echo '<!DOCTYPE html><html lang="pt-BR"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Sem acesso</title>'
                . '<link href="assets/bootstrap.min.css" rel="stylesheet"></head>'
                . '<body style="background:#f5f8fb"><div class="container py-5" style="max-width:520px"><div class="alert alert-warning">'
                . '🔒 Seu acesso é <strong>Produção</strong>: a tela de Parâmetros é só para Comprador e Administrador.</div>'
                . '<a href="javascript:history.back()" class="btn btn-outline-secondary">Voltar</a> <a href="/index.php" class="btn btn-primary">Ir para o Dashboard</a></div></body></html>';
        }
        exit;
    }

    if ($ehPostProducao && $scriptAtualProducao === 'bomnova.php') {
        $bloqueioProducao = 'Seu acesso é Produção: a BOM é só para consulta.';
    }
    if ($ehPostProducao && $bloqueioProducao === null) {
        foreach ($_POST as $chavePost => $valorPost) {
            $marcado = !in_array(strtolower(trim((string) (is_array($valorPost) ? '' : $valorPost))), ['', '0', 'false', 'off'], true);
            if (str_starts_with((string) $chavePost, 'limpar') && $marcado) {
                $bloqueioProducao = 'Seu acesso é Produção: não é permitido limpar a tabela antes de importar.';
                break;
            }
        }
        if (($_POST['modo_importacao'] ?? '') === 'substituir') {
            $bloqueioProducao = 'Seu acesso é Produção: não é permitido "Excluir e substituir" na importação.';
        }
    }
    if ($bloqueioProducao !== null) {
        http_response_code(403);
        if (str_starts_with((string) ($_POST['acao'] ?? ''), 'ajax')) {
            header('Content-Type: application/json; charset=UTF-8');
            echo json_encode(['ok' => false, 'erro' => $bloqueioProducao]);
        } else {
            echo $bloqueioProducao;
        }
        exit;
    }

    // Na tela: desabilita as opções de limpar (e deixa a BOM só leitura no clique),
    // pra quem é Produção nem conseguir marcar. Só mexe em páginas HTML.
    ob_start(function (string $html) use ($scriptAtualProducao): string {
        if (stripos($html, '</body>') === false) {
            return $html;
        }
        $script = <<<'JS'
<script>
(function () {
    var aviso = 'Indisponível para o acesso Produção';
    // Esconde os links/atalhos para as telas de Parâmetros
    // (dentro de tabelas, ex.: "Cadastrado/Cadastrar" da BOM, vira só texto, sem link)
    document.querySelectorAll('a[href*="parametros_compra.php"], a[href*="parametros_importacao.php"]').forEach(function (a) {
        if (a.closest('td')) {
            var span = document.createElement('span');
            span.className = a.className;
            span.style.cssText = a.style.cssText;
            span.textContent = a.textContent;
            span.title = 'Parâmetros: só Comprador e Administrador';
            a.replaceWith(span);
            return;
        }
        (a.closest('li') || a).style.display = 'none';
    });
    document.querySelectorAll('input[name^="limpar"], input[name="modo_importacao"][value="substituir"]').forEach(function (campo) {
        campo.checked = false;
        campo.disabled = true;
        campo.title = aviso;
        var rotulo = campo.id ? document.querySelector('label[for="' + campo.id + '"]') : campo.closest('label');
        if (rotulo) { rotulo.style.opacity = '.5'; rotulo.title = aviso; }
    });
})();
</script>
JS;
        if ($scriptAtualProducao === 'bomnova.php') {
            $script .= "<script>document.querySelectorAll('.celula-editavel').forEach(function (c) { c.classList.remove('celula-editavel'); c.removeAttribute('title'); });</script>";
        }
        return str_ireplace('</body>', $script . '</body>', $html);
    });
}

function exigirLogin(): void
{
    if (empty($_SESSION['usuario_id'])) {
        header('Location: login.php');
        exit;
    }
    // Libera a sessão logo depois de conferir o login. O PHP trava a sessão
    // enquanto a página roda — sem isso, um 2º clique (ou um AJAX, como o
    // duplo clique de edição) fica esperando a tela anterior terminar.
    // $_SESSION continua legível normalmente; só não grava mais nesta página
    // (nenhuma página que chama exigirLogin() grava na sessão).
    session_write_close();
}

function ehComprador(): bool
{
    return in_array($_SESSION['papel'] ?? '', ['comprador', 'administrador', 'producao'], true);
}

function ehProducao(): bool
{
    return ($_SESSION['papel'] ?? '') === 'producao';
}

function ehAdministrador(): bool
{
    return ($_SESSION['papel'] ?? '') === 'administrador';
}

// Chame isso como a PRIMEIRA linha de qualquer bloco que trata uma ação de
// escrita (POST que insere/atualiza/apaga dado). Se o usuário for
// 'visualizador', a ação é barrada aqui, mesmo que ele tente forçar a URL
// ou reenviar o formulário manualmente.
function exigirComprador(): void
{
    if (!ehComprador()) {
        http_response_code(403);
        die('Você está como Visualizador e não tem permissão para alterar dados. Fale com um Comprador ou Administrador.');
    }
}

// Chame no topo de usuarios.php (e em cada ação de escrita lá dentro). Só
// Administrador gerencia usuários — Comprador não tem mais esse acesso.
function exigirAdministrador(): void
{
    if (!ehAdministrador()) {
        http_response_code(403);
        die('Só Administradores podem gerenciar usuários.');
    }
}

// ---------- Produção compra só os itens dela (coluna Comprador da BOM) ----------
// Usuário Produção tem um "Comprador na BOM" (tela Usuários; pode ter vários nomes
// separados por vírgula). Ele só vê no Planejamento e só inclui na Programação,
// Pedido de Compra e Processos os componentes em que a BOM tem esse comprador.
// Componente com vários compradores na BOM: qualquer um deles pode. Sem nome
// configurado, a Produção não tem nenhum componente liberado.
// Comprador e Administrador: sem restrição (as funções devolvem "tudo liberado").
function restringeCompradorBom(): bool
{
    return ehProducao();
}

function nomesCompradorBomUsuario(): array
{
    $txt = (string) ($_SESSION['comprador_bom'] ?? '');
    return array_values(array_unique(array_filter(array_map(fn($n) => mb_strtoupper(trim($n), 'UTF-8'), preg_split('/[;,]+/', $txt)), fn($n) => $n !== '')));
}

// Códigos de componente liberados para o usuário (null = todos liberados).
function componentesLiberadosCompradorBom(): ?array
{
    static $cache = null;
    if (!restringeCompradorBom()) {
        return null;
    }
    if ($cache !== null) {
        return $cache;
    }
    $cache = [];
    $nomes = nomesCompradorBomUsuario();
    $c = conexaoMrpAuth();
    if (empty($nomes) || $c === null) {
        return $cache;
    }
    try {
        $ph = implode(',', array_fill(0, count($nomes), '?'));
        $stmt = mysqli_prepare($c, "SELECT DISTINCT TRIM(codigo_componente) AS cod FROM bomnova
            WHERE codigo_componente IS NOT NULL AND TRIM(codigo_componente) <> '' AND UPPER(TRIM(comprador)) IN ($ph)");
        mysqli_stmt_bind_param($stmt, str_repeat('s', count($nomes)), ...$nomes);
        mysqli_stmt_execute($stmt);
        foreach (mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC) as $l) {
            $cache[mb_strtoupper((string) $l['cod'], 'UTF-8')] = true;
        }
        mysqli_stmt_close($stmt);
    } catch (Throwable $e) {
        error_log('componentesLiberadosCompradorBom: ' . $e->getMessage());
    }
    return $cache;
}

function componenteLiberadoCompradorBom(?string $codigo): bool
{
    $lib = componentesLiberadosCompradorBom();
    if ($lib === null) {
        return true;
    }
    return isset($lib[mb_strtoupper(trim((string) $codigo), 'UTF-8')]);
}

function mensagemCompradorBom(string $codigo = ''): string
{
    $nomes = nomesCompradorBomUsuario();
    return '🔒 Seu acesso é Produção: só pode comprar componentes em que você é o Comprador na BOM'
        . ($codigo !== '' ? ' (' . $codigo . ' é de outro comprador)' : '')
        . (empty($nomes) ? ' — seu usuário ainda não tem "Comprador na BOM" configurado (peça a um Administrador).' : '.');
}

function nomeUsuarioLogado(): string
{
    return (string) ($_SESSION['usuario_nome'] ?? '');
}

// Produção só altera o que ELE incluiu (coluna criado_por). Registro sem criado_por
// (antigo/sincronizado) pode ser alterado por todos. Comprador/Administrador: tudo.
function podeAlterarRegistroDe(?string $criadoPor): bool
{
    if (!ehProducao()) {
        return true;
    }
    $dono = trim((string) $criadoPor);
    return $dono === '' || mb_strtoupper($dono, 'UTF-8') === mb_strtoupper(trim(nomeUsuarioLogado()), 'UTF-8');
}

// Mesma regra em SQL, pra ações em lote: '' (sem restrição) ou " AND (...)".
function condicaoDonoSql(mysqli $conn, string $coluna = 'criado_por'): string
{
    if (!ehProducao() || !preg_match('/^[A-Za-z_][A-Za-z0-9_.]*$/', $coluna)) {
        return '';
    }
    $login = mysqli_real_escape_string($conn, mb_strtoupper(trim(nomeUsuarioLogado()), 'UTF-8'));
    return " AND ({$coluna} IS NULL OR TRIM({$coluna}) = '' OR UPPER(TRIM({$coluna})) = '{$login}')";
}

function rotuloPapel(string $papel): string
{
    return match ($papel) {
        'administrador' => 'Administrador',
        'comprador' => 'Comprador',
        'producao' => 'Produção',
        default => 'Visualizador',
    };
}
