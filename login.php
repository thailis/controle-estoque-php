<?php
require_once 'conexao.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Pra onde ir depois de entrar: a tela que a pessoa tentou abrir (ex.: uma
// tela da Importação), se veio em ?voltar=. Só aceita endereço interno do
// próprio site (começa com "/" e não com "//"), nunca um site de fora.
$voltar = (string) ($_GET['voltar'] ?? '');
if ($voltar === '' || $voltar[0] !== '/' || str_starts_with($voltar, '//') || str_contains($voltar, '\\')) {
    $voltar = 'index.php';
}

// Já logado? Manda direto pra tela de destino.
if (!empty($_SESSION['usuario_id'])) {
    header('Location: ' . $voltar);
    exit;
}

function h(mixed $valor): string
{
    return htmlspecialchars((string) $valor, ENT_QUOTES, 'UTF-8');
}

$erro = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $usuario = trim($_POST['usuario'] ?? '');
    $senha = (string) ($_POST['senha'] ?? '');

    if ($usuario === '' || $senha === '') {
        $erro = 'Preencha usuário e senha.';
    } else {
        $stmt = mysqli_prepare($conn, "SELECT id, nome, senha_hash, papel FROM usuarios WHERE usuario = ? AND ativo = 1");
        mysqli_stmt_bind_param($stmt, 's', $usuario);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $linha = mysqli_fetch_assoc($res);
        mysqli_stmt_close($stmt);

        if ($linha && password_verify($senha, $linha['senha_hash'])) {
            session_regenerate_id(true);
            $_SESSION['usuario_id'] = $linha['id'];
            $_SESSION['usuario_nome'] = $linha['nome'];
            $_SESSION['papel'] = $linha['papel'];
            header('Location: ' . $voltar);
            exit;
        }

        $erro = 'Usuário ou senha incorretos.';
    }
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Entrar | Controle MRP</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        body { background: #f5f8fb; min-height: 100vh; display: flex; align-items: center; justify-content: center; }
        .login-card { max-width: 380px; width: 100%; background: #fff; border-radius: 16px; padding: 32px; box-shadow: 0 8px 30px rgba(20,30,50,.08); }
        .login-card h1 { font-size: 1.3rem; margin-bottom: 4px; }
        .login-card p.eyebrow { color: #6c7a89; font-size: .8rem; text-transform: uppercase; letter-spacing: .04em; margin-bottom: 4px; }
        .idioma-login { display: flex; align-items: center; justify-content: flex-end; gap: 6px; margin-bottom: 12px; font-size: .85rem; color: #6c7a89; }
        .idioma-login select { width: auto; }
        .goog-te-banner-frame, body > .skiptranslate { display: none !important; }
        body { top: 0 !important; }
        /* Olho para mostrar/ocultar a senha */
        .campo-senha { position: relative; }
        .campo-senha input { padding-right: 44px; }
        .campo-senha input::-ms-reveal, .campo-senha input::-ms-clear { display: none; } /* tira o olho nativo do Edge (fica só o nosso) */
        .btn-olho { position: absolute; top: 50%; right: 6px; transform: translateY(-50%); border: 0; background: transparent; padding: 4px 6px; color: #6c7a89; line-height: 0; border-radius: 6px; }
        .btn-olho:hover { color: #2f3b4a; background: #eef2f7; }
        .btn-olho:focus-visible { outline: 2px solid #4a6cf7; }
    </style>
</head>
<body>
    <div class="login-card">
        <div class="idioma-login notranslate" title="Idioma / Language / 语言">
            <span>🌐</span>
            <select id="idioma-login" class="form-select form-select-sm" aria-label="Idioma">
                <option value="pt">Português</option>
                <option value="en">English</option>
                <option value="zh-CN">中文</option>
            </select>
        </div>
        <p class="eyebrow">Supply Chain • Planejamento de materiais</p>
        <h1>Entrar no Controle MRP</h1>
        <p class="text-muted mb-4">Use seu usuário e senha cadastrados.</p>

        <?php if ($erro !== null): ?>
            <div class="alert alert-danger py-2"><?php echo h($erro); ?></div>
        <?php endif; ?>

        <form method="POST">
            <div class="mb-3">
                <label class="form-label" for="usuario">Usuário</label>
                <input type="text" class="form-control" id="usuario" name="usuario" autofocus required>
            </div>
            <div class="mb-3">
                <label class="form-label" for="senha">Senha</label>
                <div class="campo-senha">
                    <input type="password" class="form-control" id="senha" name="senha" autocomplete="current-password" required>
                    <button type="button" class="btn-olho notranslate" id="btn-olho" aria-label="Mostrar senha" title="Mostrar senha">
                        <svg id="olho-aberto" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                        <svg id="olho-fechado" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:none"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94"/><path d="M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19"/><path d="M14.12 14.12a3 3 0 1 1-4.24-4.24"/><line x1="1" y1="1" x2="23" y2="23"/></svg>
                    </button>
                </div>
            </div>
            <button type="submit" class="btn btn-primary w-100">Entrar</button>
        </form>
    </div>
    <div id="google_translate_element" style="display:none"></div>
    <script>
        // Olho: alterna a senha entre visível e oculta
        (function () {
            var campo = document.getElementById('senha');
            var botao = document.getElementById('btn-olho');
            var aberto = document.getElementById('olho-aberto');
            var fechado = document.getElementById('olho-fechado');
            botao.addEventListener('click', function () {
                var mostrar = campo.type === 'password';
                campo.type = mostrar ? 'text' : 'password';
                aberto.style.display = mostrar ? 'none' : '';
                fechado.style.display = mostrar ? '' : 'none';
                var txt = mostrar ? 'Ocultar senha' : 'Mostrar senha';
                botao.setAttribute('aria-label', txt);
                botao.title = txt;
                campo.focus();
            });
            // Ao enviar, volta para oculta (o navegador não guarda a senha como texto)
            campo.form.addEventListener('submit', function () { campo.type = 'password'; });
        })();

        // Idioma do site: escolhido aqui no login e guardado no navegador (cookie
        // "googtrans"). Vale pra todas as telas do MRP e da Importação.
        (function () {
            document.querySelectorAll('input').forEach(function (el) { el.classList.add('notranslate'); });
            // sigla MRP não é traduzida
            document.querySelectorAll('h1').forEach(function (h) { h.innerHTML = h.innerHTML.replace(/\bMRP\b/, '<span class="notranslate">MRP</span>'); });
            var atual = (document.cookie.match(/(?:^|;\s*)googtrans=\/[^\/;]*\/([^;]+)/) || [])[1] || 'pt';
            var seletor = document.getElementById('idioma-login');
            seletor.value = ['en', 'zh-CN'].indexOf(atual) >= 0 ? atual : 'pt';
            seletor.addEventListener('change', function () {
                var host = location.hostname;
                var expira = this.value === 'pt' ? '; expires=Thu, 01 Jan 1970 00:00:00 GMT' : '';
                var valor = this.value === 'pt' ? '' : '/pt/' + this.value;
                document.cookie = 'googtrans=' + valor + '; path=/' + expira;
                document.cookie = 'googtrans=' + valor + '; path=/; domain=' + host + expira;
                document.cookie = 'googtrans=' + valor + '; path=/; domain=.' + host + expira;
                location.reload();
            });
        })();
        function googleTranslateElementInit() {
            new google.translate.TranslateElement({ pageLanguage: 'pt', includedLanguages: 'pt,en,zh-CN', autoDisplay: false }, 'google_translate_element');
        }
    </script>
    <script src="https://translate.google.com/translate_a/element.js?cb=googleTranslateElementInit" async></script>
</body>
</html>
