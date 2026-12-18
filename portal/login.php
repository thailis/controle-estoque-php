<?php
// portal/login.php — entrada do Portal do Fornecedor (login = e-mail)
require_once __DIR__ . '/auth_portal.php';

if (!empty($_SESSION['portal_usuario_id'])) {
    header('Location: index.php');
    exit;
}

$erro = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = mb_strtolower(trim((string) ($_POST['email'] ?? '')), 'UTF-8');
    $senha = (string) ($_POST['senha'] ?? '');
    // Senha errada contada POR E-MAIL num arquivo do servidor (antes era na sessão: bastava
    // apagar o cookie pra zerar). 5 erros em 15 minutos bloqueiam aquele e-mail por 15 minutos.
    $arqFalhas = sys_get_temp_dir() . '/portal_falhas_' . sha1($email) . '.json';
    $falhas = is_file($arqFalhas) ? json_decode((string) @file_get_contents($arqFalhas), true) : [];
    $falhas = array_values(array_filter(is_array($falhas) ? $falhas : [], fn($t) => is_int($t) && $t > time() - 900));
    $tentativas = count($falhas);
    if ($tentativas >= 5) {
        sleep(1);
        $erro = 'Muitas tentativas com senha errada. Aguarde 15 minutos ou fale com o comprador da Yapp.';
    } elseif ($email === '' || $senha === '') {
        $erro = 'Preencha e-mail e senha.';
    } else {
        $st = mysqli_prepare($conn, "SELECT id, senha_hash FROM portal_usuario WHERE LOWER(TRIM(email)) = ? AND ativo = 1");
        mysqli_stmt_bind_param($st, 's', $email);
        mysqli_stmt_execute($st);
        $l = mysqli_fetch_assoc(mysqli_stmt_get_result($st));
        mysqli_stmt_close($st);
        if ($l && password_verify($senha, (string) $l['senha_hash'])) {
            session_regenerate_id(true);
            $_SESSION['portal_usuario_id'] = (int) $l['id'];
            @unlink($arqFalhas);
            $agora = (new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d H:i:s');
            $st = mysqli_prepare($conn, "UPDATE portal_usuario SET ultimo_acesso = ? WHERE id = ?");
            $idL = (int) $l['id'];
            mysqli_stmt_bind_param($st, 'si', $agora, $idL);
            mysqli_stmt_execute($st);
            mysqli_stmt_close($st);
            header('Location: index.php');
            exit;
        }
        $falhas[] = time();
        @file_put_contents($arqFalhas, json_encode($falhas), LOCK_EX);
        sleep(1);
        $erro = 'E-mail ou senha incorretos.';
    }
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Portal do Fornecedor | Yapp</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        body { background: #f5f8fb; min-height: 100vh; display: flex; align-items: center; justify-content: center; }
        .card-login { max-width: 400px; width: 100%; background: #fff; border-radius: 16px; padding: 32px; box-shadow: 0 8px 30px rgba(20,30,50,.08); }
        .card-login img { height: 42px; }
    </style>
</head>
<body>
    <div class="card-login">
        <img src="/assets/logo_yapp.jpeg" alt="Yapp" class="mb-3">
        <p class="text-muted small text-uppercase mb-1">Portal do Fornecedor</p>
        <h1 class="h5 mb-1">Entrar</h1>
        <p class="text-muted small mb-4">Pedidos em aberto e envio de notas fiscais.</p>
        <?php if (isset($_GET['saiu'])): ?><div class="alert alert-warning py-2 small">Seu acesso foi desativado ou a sessão expirou.</div><?php endif; ?>
        <?php if ($erro): ?><div class="alert alert-danger py-2"><?php echo ph($erro); ?></div><?php endif; ?>
        <form method="POST" autocomplete="on">
            <div class="mb-3">
                <label class="form-label" for="email">E-mail</label>
                <input type="email" class="form-control" id="email" name="email" value="<?php echo ph($_POST['email'] ?? ''); ?>" autofocus required>
            </div>
            <div class="mb-3">
                <label class="form-label" for="senha">Senha</label>
                <input type="password" class="form-control" id="senha" name="senha" autocomplete="current-password" required>
            </div>
            <button class="btn btn-primary w-100" type="submit">Entrar</button>
        </form>
        <p class="text-muted small mt-3 mb-0">Sem acesso ou esqueceu a senha? Fale com o comprador da Yapp.</p>
    </div>
</body>
</html>
