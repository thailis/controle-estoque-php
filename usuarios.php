<?php
require_once 'conexao.php';
require_once 'auth.php';

exigirLogin();
// Só Comprador gerencia usuários. Visualizador nem carrega esta tela.
exigirAdministrador();

function h(mixed $valor): string
{
    return htmlspecialchars((string) $valor, ENT_QUOTES, 'UTF-8');
}

$mensagens = [];
$erros = [];

// Coluna "Comprador na BOM" (perfil Produção só compra os itens desse comprador)
$temCompradorBom = false;
try {
    $resColCb = mysqli_query($conn, "SHOW COLUMNS FROM usuarios LIKE 'comprador_bom'");
    $temCompradorBom = $resColCb && mysqli_num_rows($resColCb) > 0;
} catch (Throwable $e) { $temCompradorBom = false; }

// Nomes que existem na coluna Comprador da BOM (sugestões do campo)
$compradoresNaBom = [];
try {
    $resCbBom = mysqli_query($conn, "SELECT DISTINCT UPPER(TRIM(comprador)) AS c FROM bomnova WHERE comprador IS NOT NULL AND TRIM(comprador) <> '' ORDER BY c");
    while ($resCbBom && ($lcb = mysqli_fetch_assoc($resCbBom))) { $compradoresNaBom[] = $lcb['c']; }
} catch (Throwable $e) { $compradoresNaBom = []; }

// Salvar o "Comprador na BOM" de um usuário (vários nomes: separe com vírgula)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'salvar_comprador_bom' && $temCompradorBom) {
    exigirAdministrador();
    $id = (int) ($_POST['id'] ?? 0);
    $nomesCb = array_values(array_unique(array_filter(array_map(fn($n) => mb_strtoupper(trim($n), 'UTF-8'), preg_split('/[;,]+/', (string) ($_POST['comprador_bom'] ?? ''))), fn($n) => $n !== '')));
    $valorCb = $nomesCb ? mb_substr(implode(', ', $nomesCb), 0, 200) : null;
    $stmt = mysqli_prepare($conn, "UPDATE usuarios SET comprador_bom = ? WHERE id = ?");
    mysqli_stmt_bind_param($stmt, 'si', $valorCb, $id);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
    $foraDaBom = array_diff($nomesCb, $compradoresNaBom);
    $mensagens[] = 'Comprador na BOM atualizado.' . ($foraDaBom ? ' Atenção: ' . implode(', ', $foraDaBom) . ' não aparece na coluna Comprador da BOM.' : '');
}

// Criar novo usuário
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'criar') {
    exigirAdministrador();

    $nome = trim($_POST['nome'] ?? '');
    $usuario = trim($_POST['usuario'] ?? '');
    $senha = (string) ($_POST['senha'] ?? '');
    $papel = in_array($_POST['papel'] ?? '', ['comprador', 'administrador', 'producao'], true) ? $_POST['papel'] : 'visualizador';

    if ($nome === '' || $usuario === '' || $senha === '') {
        $erros[] = 'Preencha nome, usuário e senha.';
    } elseif (strlen($senha) < 6) {
        $erros[] = 'A senha precisa ter pelo menos 6 caracteres.';
    } else {
        $hash = password_hash($senha, PASSWORD_DEFAULT);
        try {
            $stmt = mysqli_prepare($conn, "INSERT INTO usuarios (nome, usuario, senha_hash, papel) VALUES (?, ?, ?, ?)");
            mysqli_stmt_bind_param($stmt, 'ssss', $nome, $usuario, $hash, $papel);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);
            $mensagens[] = "Usuário \"$usuario\" criado com sucesso.";
        } catch (mysqli_sql_exception $e) {
            $erros[] = str_contains($e->getMessage(), 'Duplicate')
                ? "Já existe um usuário com o login \"$usuario\"."
                : 'Não foi possível criar o usuário.';
        }
    }
}

// Trocar o papel (visualizador / comprador / produção / administrador)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'trocar_papel') {
    exigirAdministrador();
    $id = (int) ($_POST['id'] ?? 0);
    $novoPapel = in_array($_POST['novo_papel'] ?? '', ['comprador', 'administrador', 'producao'], true) ? $_POST['novo_papel'] : 'visualizador';
    $stmt = mysqli_prepare($conn, "UPDATE usuarios SET papel = ? WHERE id = ?");
    mysqli_stmt_bind_param($stmt, 'si', $novoPapel, $id);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
    $mensagens[] = 'Papel atualizado.';
}

// Ativar/desativar (em vez de excluir de vez, é mais seguro)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'alternar_ativo') {
    exigirAdministrador();
    $id = (int) ($_POST['id'] ?? 0);
    if ($id === (int) ($_SESSION['usuario_id'] ?? 0)) {
        $erros[] = 'Você não pode desativar seu próprio usuário.';
    } else {
        $stmt = mysqli_prepare($conn, "UPDATE usuarios SET ativo = NOT ativo WHERE id = ?");
        mysqli_stmt_bind_param($stmt, 'i', $id);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        $mensagens[] = 'Status atualizado.';
    }
}

// Redefinir senha
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'redefinir_senha') {
    exigirAdministrador();
    $id = (int) ($_POST['id'] ?? 0);
    $novaSenha = (string) ($_POST['nova_senha'] ?? '');
    if (strlen($novaSenha) < 6) {
        $erros[] = 'A nova senha precisa ter pelo menos 6 caracteres.';
    } else {
        $hash = password_hash($novaSenha, PASSWORD_DEFAULT);
        $stmt = mysqli_prepare($conn, "UPDATE usuarios SET senha_hash = ? WHERE id = ?");
        mysqli_stmt_bind_param($stmt, 'si', $hash, $id);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        $mensagens[] = 'Senha redefinida.';
    }
}

$usuarios = [];
$res = mysqli_query($conn, "SELECT id, nome, usuario, papel, ativo, criado_em" . ($temCompradorBom ? ", comprador_bom" : ", NULL AS comprador_bom") . " FROM usuarios ORDER BY nome");
while ($linha = mysqli_fetch_assoc($res)) {
    $usuarios[] = $linha;
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Usuários | Controle MRP</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="assets/dashboard.css" rel="stylesheet">
</head>
<body>
    <header class="topbar">
        <div class="container-fluid dashboard-container d-flex flex-wrap align-items-center justify-content-between gap-3">
            <div>
                <span class="eyebrow">Supply Chain • Planejamento de materiais</span>
                <h1>Usuários</h1>
                <p class="mb-0">Logado como <?php echo h(nomeUsuarioLogado()); ?> (Administrador)</p>
            </div>
            <nav class="d-flex flex-wrap gap-2" aria-label="Ações do sistema">
                <a class="btn btn-light btn-sm" href="index.php">🏠 Dashboard</a>
                <a class="btn btn-outline-light btn-sm" href="trocar_senha.php">🔑 Alterar senha</a>
                <a class="btn btn-outline-light btn-sm" href="logout.php">Sair</a>
            </nav>
        </div>
    </header>

    <main class="container-fluid dashboard-container py-4">
        <?php foreach ($mensagens as $msg): ?>
            <div class="alert alert-success"><?php echo h($msg); ?></div>
        <?php endforeach; ?>
        <?php foreach ($erros as $err): ?>
            <div class="alert alert-danger"><?php echo h($err); ?></div>
        <?php endforeach; ?>

        <section class="table-card mb-4">
            <div class="table-toolbar">
                <div>
                    <span class="eyebrow text-primary">Novo</span>
                    <h2>Cadastrar usuário</h2>
                </div>
            </div>
            <form method="POST" class="row g-2 p-3">
                <input type="hidden" name="acao" value="criar">
                <div class="col-md-3">
                    <label class="form-label">Nome</label>
                    <input type="text" name="nome" class="form-control" required>
                </div>
                <div class="col-md-3">
                    <label class="form-label">Usuário (login)</label>
                    <input type="text" name="usuario" class="form-control" required>
                </div>
                <div class="col-md-3">
                    <label class="form-label">Senha</label>
                    <input type="password" name="senha" class="form-control" minlength="6" required>
                </div>
                <div class="col-md-2">
                    <label class="form-label">Papel</label>
                    <select name="papel" class="form-select">
                        <option value="visualizador">Visualizador</option>
                        <option value="comprador">Comprador</option>
                        <option value="producao">Produção</option>
                        <option value="administrador">Administrador</option>
                    </select>
                </div>
                <div class="col-md-1 d-grid align-items-end">
                    <button type="submit" class="btn btn-primary">Criar</button>
                </div>
            </form>
        </section>

        <?php if (!$temCompradorBom): ?>
            <div class="alert alert-warning py-2">Para usar o <strong>Comprador na BOM</strong> (Produção só compra os itens dela), rode uma vez no banco:
                <code>ALTER TABLE usuarios ADD COLUMN comprador_bom VARCHAR(200) NULL;</code></div>
        <?php endif; ?>
        <datalist id="lista-compradores-bom">
            <?php foreach ($compradoresNaBom as $cbOp): ?><option value="<?php echo h($cbOp); ?>"><?php endforeach; ?>
        </datalist>

        <section class="table-card">
            <div class="table-toolbar">
                <div>
                    <span class="eyebrow text-primary">Cadastrados</span>
                    <h2><?php echo count($usuarios); ?> usuário(s)</h2>
                </div>
            </div>
            <table class="table mb-0">
                <thead>
                    <tr>
                        <th>Nome</th>
                        <th>Usuário</th>
                        <th>Papel</th>
                        <th title="Só vale para o perfil Produção: ele só vê no Planejamento e só compra (Programação, Pedido de Compra, Processos) os componentes em que a BOM tem este comprador. Vários: separe com vírgula.">Comprador na BOM</th>
                        <th>Status</th>
                        <th>Redefinir senha</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($usuarios as $u): ?>
                        <tr>
                            <td><?php echo h($u['nome']); ?></td>
                            <td><?php echo h($u['usuario']); ?></td>
                            <td>
                                <form method="POST" class="d-flex gap-2 align-items-center">
                                    <input type="hidden" name="acao" value="trocar_papel">
                                    <input type="hidden" name="id" value="<?php echo (int) $u['id']; ?>">
                                    <select name="novo_papel" class="form-select form-select-sm" onchange="this.form.submit()" style="width:auto;">
                                        <option value="visualizador" <?php echo $u['papel'] === 'visualizador' ? 'selected' : ''; ?>>Visualizador</option>
                                        <option value="comprador" <?php echo $u['papel'] === 'comprador' ? 'selected' : ''; ?>>Comprador</option>
                                        <option value="producao" <?php echo $u['papel'] === 'producao' ? 'selected' : ''; ?>>Produção</option>
                                        <option value="administrador" <?php echo $u['papel'] === 'administrador' ? 'selected' : ''; ?>>Administrador</option>
                                    </select>
                                </form>
                            </td>
                            <td>
                                <?php if ($temCompradorBom): ?>
                                <form method="POST" class="d-flex gap-2 align-items-center">
                                    <input type="hidden" name="acao" value="salvar_comprador_bom">
                                    <input type="hidden" name="id" value="<?php echo (int) $u['id']; ?>">
                                    <input type="text" name="comprador_bom" list="lista-compradores-bom" class="form-control form-control-sm" style="width:170px;"
                                           value="<?php echo h($u['comprador_bom'] ?? ''); ?>" placeholder="<?php echo $u['papel'] === 'producao' ? 'ex.: MANU' : 'só p/ Produção'; ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-secondary">Salvar</button>
                                </form>
                                <?php if ($u['papel'] === 'producao' && trim((string) ($u['comprador_bom'] ?? '')) === ''): ?><small class="text-danger">Sem nome: não compra nada</small><?php endif; ?>
                                <?php else: ?><span class="text-muted">—</span><?php endif; ?>
                            </td>
                            <td>
                                <form method="POST" class="d-inline">
                                    <input type="hidden" name="acao" value="alternar_ativo">
                                    <input type="hidden" name="id" value="<?php echo (int) $u['id']; ?>">
                                    <button type="submit" class="btn btn-sm <?php echo $u['ativo'] ? 'btn-outline-danger' : 'btn-outline-success'; ?>">
                                        <?php echo $u['ativo'] ? 'Desativar' : 'Ativar'; ?>
                                    </button>
                                </form>
                            </td>
                            <td>
                                <form method="POST" class="d-flex gap-2">
                                    <input type="hidden" name="acao" value="redefinir_senha">
                                    <input type="hidden" name="id" value="<?php echo (int) $u['id']; ?>">
                                    <input type="password" name="nova_senha" class="form-control form-control-sm" placeholder="Nova senha" minlength="6" style="width:160px;">
                                    <button type="submit" class="btn btn-sm btn-outline-secondary">Redefinir</button>
                                </form>
                            </td>
                            <td><?php echo $u['ativo'] ? '' : '<span class="text-muted">Inativo</span>'; ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </section>
    </main>
</body>
</html>
