<?php
// portal_usuarios.php — Logins do Portal do Fornecedor (só Administrador).
// Cada login (e-mail) pode ter uma ou mais empresas (códigos SAP do cadastro de
// fornecedores). O fornecedor entra em /portal/ e vê só os pedidos dessas empresas.
require_once 'conexao.php';
require_once 'auth.php';
exigirLogin();
exigirAdministrador();

function hu(mixed $v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
}

$temTabela = (bool) mysqli_query($conn, "SHOW TABLES LIKE 'portal_usuario_fornecedor'")->num_rows;
$quem = mb_substr(trim(nomeUsuarioLogado()), 0, 100);
$agora = (new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d H:i:s');

// Fornecedores do cadastro (empresas que podem ser liberadas)
$fornecedores = [];
$res = mysqli_query($conn, "SELECT TRIM(sap) AS sap, company, nome_bom FROM fornecedores WHERE sap IS NOT NULL AND TRIM(sap) <> '' ORDER BY company");
while ($res && ($f = mysqli_fetch_assoc($res))) {
    $fornecedores[(string) $f['sap']] = $f;
}

// Nomes de fornecedor da BOM (quantos componentes cada um tem) — pra conferir o "Nome na BOM"
$nomesBom = [];
$res = mysqli_query($conn, "SELECT UPPER(TRIM(fornecedor)) AS f, MAX(TRIM(fornecedor)) AS nome, COUNT(DISTINCT TRIM(codigo_componente)) AS n
    FROM bomnova WHERE fornecedor IS NOT NULL AND TRIM(fornecedor) <> '' GROUP BY UPPER(TRIM(fornecedor)) ORDER BY f");
while ($res && ($nb = mysqli_fetch_assoc($res))) {
    $nomesBom[(string) $nb['f']] = ['nome' => (string) $nb['nome'], 'n' => (int) $nb['n']];
}

$gravarEmpresas = function (int $idU, array $saps) use ($conn, $fornecedores): void {
    $st = mysqli_prepare($conn, "DELETE FROM portal_usuario_fornecedor WHERE usuario_id = ?");
    mysqli_stmt_bind_param($st, 'i', $idU);
    mysqli_stmt_execute($st);
    mysqli_stmt_close($st);
    $st = mysqli_prepare($conn, "INSERT INTO portal_usuario_fornecedor (usuario_id, fornecedor_sap) VALUES (?, ?)");
    foreach (array_unique($saps) as $sap) {
        $sap = trim((string) $sap);
        if (!isset($fornecedores[$sap])) { continue; }
        mysqli_stmt_bind_param($st, 'is', $idU, $sap);
        mysqli_stmt_execute($st);
    }
    mysqli_stmt_close($st);
};

$msg = null;
$erro = null;
if ($temTabela && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $acao = (string) ($_POST['acao'] ?? '');
    $idU = (int) ($_POST['id'] ?? 0);
    $saps = array_map('strval', (array) ($_POST['empresas'] ?? []));
    try {
        if ($acao === 'criar') {
            $nome = mb_substr(trim((string) ($_POST['nome'] ?? '')), 0, 100);
            $email = mb_strtolower(trim((string) ($_POST['email'] ?? '')), 'UTF-8');
            $senha = (string) ($_POST['senha'] ?? '');
            if ($nome === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $erro = 'Informe o nome e um e-mail válido.';
            } elseif (strlen($senha) < 8) {
                $erro = 'A senha precisa ter pelo menos 8 caracteres.';
            } elseif (!$saps) {
                $erro = 'Marque pelo menos uma empresa.';
            } else {
                $hash = password_hash($senha, PASSWORD_DEFAULT);
                $st = mysqli_prepare($conn, "INSERT INTO portal_usuario (nome, email, senha_hash, ativo, criado_por, criado_em) VALUES (?, ?, ?, 1, ?, ?)");
                mysqli_stmt_bind_param($st, 'sssss', $nome, $email, $hash, $quem, $agora);
                mysqli_stmt_execute($st);
                $novoId = (int) mysqli_stmt_insert_id($st);
                mysqli_stmt_close($st);
                $gravarEmpresas($novoId, $saps);
                $msg = 'Login criado para ' . $email . '. Envie o endereço /portal/ e a senha ao fornecedor.';
            }
        } elseif ($acao === 'nome_bom') {
            $sapNb = trim((string) ($_POST['sap'] ?? ''));
            $nomeNb = mb_substr(trim(preg_replace('/\s+/', ' ', (string) ($_POST['nome_bom'] ?? ''))), 0, 100);
            if (!isset($fornecedores[$sapNb])) {
                $erro = 'Fornecedor não encontrado.';
            } else {
                $st = mysqli_prepare($conn, "UPDATE fornecedores SET nome_bom = NULLIF(?, '') WHERE TRIM(sap) = ?");
                mysqli_stmt_bind_param($st, 'ss', $nomeNb, $sapNb);
                mysqli_stmt_execute($st);
                mysqli_stmt_close($st);
                $achadoNb = $nomeNb !== '' && isset($nomesBom[mb_strtoupper($nomeNb, 'UTF-8')]);
                $msg = 'Nome na BOM de ' . $fornecedores[$sapNb]['company'] . ': ' . ($nomeNb !== '' ? '"' . $nomeNb . '"' . ($achadoNb ? '' : ' — atenção: esse nome não aparece na BOM') : '(vazio)') . '.';
            }
        } elseif ($acao === 'empresas' && $idU > 0) {
            if (!$saps) {
                $erro = 'Marque pelo menos uma empresa (ou desative o login).';
            } else {
                $gravarEmpresas($idU, $saps);
                $msg = 'Empresas atualizadas.';
            }
        } elseif ($acao === 'ativo' && $idU > 0) {
            $ativo = (int) ($_POST['ativo'] ?? 0) === 1 ? 1 : 0;
            $st = mysqli_prepare($conn, "UPDATE portal_usuario SET ativo = ? WHERE id = ?");
            mysqli_stmt_bind_param($st, 'ii', $ativo, $idU);
            mysqli_stmt_execute($st);
            mysqli_stmt_close($st);
            $msg = $ativo ? 'Login reativado.' : 'Login desativado (sai do portal no próximo clique).';
        } elseif ($acao === 'senha' && $idU > 0) {
            $senha = (string) ($_POST['senha'] ?? '');
            if (strlen($senha) < 8) {
                $erro = 'A senha precisa ter pelo menos 8 caracteres.';
            } else {
                $hash = password_hash($senha, PASSWORD_DEFAULT);
                $st = mysqli_prepare($conn, "UPDATE portal_usuario SET senha_hash = ? WHERE id = ?");
                mysqli_stmt_bind_param($st, 'si', $hash, $idU);
                mysqli_stmt_execute($st);
                mysqli_stmt_close($st);
                $msg = 'Senha alterada.';
            }
        }
    } catch (mysqli_sql_exception $e) {
        $erro = str_contains($e->getMessage(), 'Duplicate') ? 'Já existe um login com esse e-mail.' : 'Erro ao gravar: ' . $e->getMessage();
    }
    if ($erro === null) {
        header('Location: portal_usuarios.php?msg=' . urlencode((string) $msg));
        exit;
    }
}
if (isset($_GET['msg']) && $_GET['msg'] !== '') {
    $msg = (string) $_GET['msg'];
}

$logins = [];
$empresasPorLogin = [];
if ($temTabela) {
    $res = mysqli_query($conn, "SELECT id, nome, email, ativo, criado_por, criado_em, ultimo_acesso FROM portal_usuario ORDER BY ativo DESC, nome");
    while ($res && ($l = mysqli_fetch_assoc($res))) { $logins[] = $l; }
    $res = mysqli_query($conn, "SELECT usuario_id, TRIM(fornecedor_sap) AS sap FROM portal_usuario_fornecedor");
    while ($res && ($l = mysqli_fetch_assoc($res))) { $empresasPorLogin[(int) $l['usuario_id']][] = (string) $l['sap']; }
}

$caixasEmpresas = function (array $marcadas, string $prefixo) use ($fornecedores): string {
    $html = '<div class="caixas-empresas border rounded p-2">';
    foreach ($fornecedores as $sap => $f) {
        $id = $prefixo . '-' . preg_replace('/\W/', '', $sap);
        $html .= '<div class="form-check"><input class="form-check-input" type="checkbox" name="empresas[]" value="' . hu($sap) . '" id="' . hu($id) . '"'
            . (in_array((string) $sap, $marcadas, true) ? ' checked' : '') . '>'
            . '<label class="form-check-label small" for="' . hu($id) . '">' . hu($sap . ' · ' . $f['company'])
            . ($f['nome_bom'] ? ' <span class="text-muted">(BOM: ' . hu($f['nome_bom']) . ')</span>' : ' <span class="text-danger">(sem Nome na BOM)</span>')
            . '</label></div>';
    }
    return $html . '</div>';
};
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Logins do Portal do Fornecedor</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="assets/dashboard.css" rel="stylesheet">
    <style>
        .caixas-empresas { max-height: 220px; overflow-y: auto; background: #fff; }
    </style>
</head>
<body>
    <header class="topbar">
        <div class="container-fluid dashboard-container d-flex flex-wrap align-items-center justify-content-between gap-3">
            <div>
                <span class="eyebrow">Supply Chain • Portal do Fornecedor</span>
                <h1>Logins do Portal</h1>
                <p class="mb-0">Quem acessa o portal e de quais empresas (código SAP) vê os pedidos</p>
            </div>
            <nav class="d-flex flex-wrap gap-2">
                <a class="btn btn-light btn-sm" href="index.php">🏠 Dashboard</a>
                <a class="btn btn-outline-light btn-sm" href="usuarios.php">👤 Usuários internos</a>
                <a class="btn btn-outline-light btn-sm" href="/portal/" target="_blank">Abrir o portal ↗</a>
            </nav>
        </div>
    </header>
    <main class="container-fluid dashboard-container py-4">
        <?php if (!$temTabela): ?>
            <div class="alert alert-warning">Falta criar a tabela <code>portal_usuario_fornecedor</code> no banco.</div>
        <?php else: ?>
        <?php if ($msg): ?><div class="alert alert-success py-2"><?php echo hu($msg); ?></div><?php endif; ?>
        <?php if ($erro): ?><div class="alert alert-danger py-2"><?php echo hu($erro); ?></div><?php endif; ?>

        <section class="filter-panel mb-4">
            <h2 class="h6 mb-3">➕ Novo login</h2>
            <form method="POST" class="row g-3">
                <input type="hidden" name="acao" value="criar">
                <div class="col-12 col-md-3">
                    <label class="form-label">Nome</label>
                    <input name="nome" class="form-control" required value="<?php echo hu($_POST['nome'] ?? ''); ?>">
                </div>
                <div class="col-12 col-md-3">
                    <label class="form-label">E-mail (é o login)</label>
                    <input name="email" type="email" class="form-control" required value="<?php echo hu($_POST['email'] ?? ''); ?>">
                </div>
                <div class="col-12 col-md-2">
                    <label class="form-label">Senha inicial</label>
                    <input name="senha" type="text" class="form-control" minlength="8" required autocomplete="new-password">
                </div>
                <div class="col-12 col-md-4">
                    <label class="form-label">Empresas que este login vê</label>
                    <?php echo $caixasEmpresas(array_map('strval', (array) ($_POST['empresas'] ?? [])), 'novo'); ?>
                </div>
                <div class="col-12"><button class="btn btn-primary">Criar login</button></div>
            </form>
        </section>

        <details class="filter-panel mb-4" <?php echo isset($_GET['nb']) ? 'open' : ''; ?>>
            <summary class="fw-bold" style="cursor:pointer">📝 Nome na BOM dos fornecedores</summary>
            <p class="small text-muted mt-2">O "Nome na BOM" tem de ser <strong>igual</strong> ao nome do fornecedor na coluna Fornecedor da BOM (maiúscula/minúscula não importa). É por ele que o portal sabe quais pedidos são de cada fornecedor. Trocou o nome na BOM? Troque aqui também.</p>
            <datalist id="nomes-bom"><?php foreach ($nomesBom as $nb): ?><option value="<?php echo hu($nb['nome']); ?>"><?php endforeach; ?></datalist>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead><tr><th>SAP</th><th>Fornecedor</th><th>Nome na BOM</th><th>Na BOM</th></tr></thead>
                    <tbody>
                    <?php foreach ($fornecedores as $sapF => $f):
                        $chaveNb = mb_strtoupper(trim((string) $f['nome_bom']), 'UTF-8'); ?>
                        <tr>
                            <td><?php echo hu($sapF); ?></td>
                            <td><?php echo hu($f['company']); ?></td>
                            <td>
                                <form method="POST" action="portal_usuarios.php?nb=1" class="d-flex gap-1">
                                    <input type="hidden" name="acao" value="nome_bom"><input type="hidden" name="sap" value="<?php echo hu($sapF); ?>">
                                    <input name="nome_bom" list="nomes-bom" class="form-control form-control-sm" style="max-width:260px" value="<?php echo hu($f['nome_bom']); ?>" placeholder="como está na BOM">
                                    <button class="btn btn-sm btn-outline-primary">Salvar</button>
                                </form>
                            </td>
                            <td class="small">
                                <?php if ($chaveNb === ''): ?><span class="text-muted">—</span>
                                <?php elseif (isset($nomesBom[$chaveNb])): ?><span class="text-success">✔ <?php echo (int) $nomesBom[$chaveNb]['n']; ?> componente(s)</span>
                                <?php else: ?><span class="text-danger">✖ não existe na BOM</span><?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </details>

        <section class="table-card">
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead><tr><th>Nome</th><th>E-mail</th><th>Empresas</th><th>Situação</th><th>Último acesso</th><th>Criado</th><th>Ações</th></tr></thead>
                    <tbody>
                    <?php if (!$logins): ?><tr><td colspan="7" class="text-center text-muted py-4">Nenhum login criado ainda.</td></tr><?php endif; ?>
                    <?php foreach ($logins as $l): $idL = (int) $l['id']; $marc = $empresasPorLogin[$idL] ?? []; ?>
                        <tr class="<?php echo (int) $l['ativo'] === 1 ? '' : 'text-muted'; ?>">
                            <td><?php echo hu($l['nome']); ?></td>
                            <td><?php echo hu($l['email']); ?></td>
                            <td class="small"><?php echo hu(implode(', ', array_map(fn($s) => ($fornecedores[$s]['company'] ?? $s), $marc)) ?: '—'); ?></td>
                            <td><?php echo (int) $l['ativo'] === 1 ? '<span class="badge bg-success">Ativo</span>' : '<span class="badge bg-secondary">Desativado</span>'; ?></td>
                            <td class="small"><?php echo $l['ultimo_acesso'] ? hu(date('d/m/Y H:i', strtotime($l['ultimo_acesso']))) : '—'; ?></td>
                            <td class="small"><?php echo hu(($l['criado_por'] ?: '—') . ' · ' . date('d/m/Y', strtotime($l['criado_em']))); ?></td>
                            <td>
                                <details>
                                    <summary class="small" style="cursor:pointer">Editar</summary>
                                    <form method="POST" class="mt-2">
                                        <input type="hidden" name="acao" value="empresas"><input type="hidden" name="id" value="<?php echo $idL; ?>">
                                        <?php echo $caixasEmpresas($marc, 'u' . $idL); ?>
                                        <button class="btn btn-sm btn-outline-primary mt-1">Salvar empresas</button>
                                    </form>
                                    <form method="POST" class="d-flex gap-1 mt-2">
                                        <input type="hidden" name="acao" value="senha"><input type="hidden" name="id" value="<?php echo $idL; ?>">
                                        <input name="senha" type="text" class="form-control form-control-sm" placeholder="nova senha (8+)" minlength="8" required autocomplete="new-password">
                                        <button class="btn btn-sm btn-outline-secondary">Trocar senha</button>
                                    </form>
                                    <form method="POST" class="mt-2" onsubmit="return confirm('Confirma?');">
                                        <input type="hidden" name="acao" value="ativo"><input type="hidden" name="id" value="<?php echo $idL; ?>">
                                        <input type="hidden" name="ativo" value="<?php echo (int) $l['ativo'] === 1 ? 0 : 1; ?>">
                                        <button class="btn btn-sm <?php echo (int) $l['ativo'] === 1 ? 'btn-outline-danger' : 'btn-outline-success'; ?>"><?php echo (int) $l['ativo'] === 1 ? 'Desativar' : 'Reativar'; ?></button>
                                    </form>
                                </details>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
        <?php endif; ?>
    </main>
</body>
</html>
