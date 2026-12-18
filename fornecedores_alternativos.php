<?php
// fornecedores_alternativos.php — Fornecedores alternativos de um componente.
// A BOM continua com UM fornecedor (o principal). Aqui se cadastra quem MAIS pode
// fornecer o componente. A Programação usa os dois na lista de fornecedor do pedido
// (grupo "Na BOM") e não preenche sozinha quando há alternativo: o pedido escolhe.
// O MRP não usa esta tabela (consumo e compra continuam pelo componente).
require_once 'conexao.php';
require_once 'mrp_calculo.php';
require_once 'auth.php';
exigirLogin();

function hfa(mixed $v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
}

$temTabela = tabelaTemColunaMrp($conn, 'componente_fornecedor_alt', 'fornecedor_sap');
$msg = '';
$tipoMsg = 'success';

// Cadastro de fornecedores (código SAP → nome)
$fornecedores = [];
$res = mysqli_query($conn, "SELECT TRIM(sap) AS sap, TRIM(COALESCE(company, '')) AS company, TRIM(COALESCE(nome_bom, '')) AS nome_bom
                            FROM fornecedores WHERE sap IS NOT NULL AND TRIM(sap) <> '' ORDER BY TRIM(COALESCE(company, '')), TRIM(sap)");
while ($res && ($f = mysqli_fetch_assoc($res))) {
    $fornecedores[(string) $f['sap']] = $f;
}
$nomeForn = fn(string $sap): string => ($fornecedores[$sap]['company'] ?? '') !== '' ? $fornecedores[$sap]['company'] : $sap;

if ($temTabela && $_SERVER['REQUEST_METHOD'] === 'POST') {
    exigirComprador();
    $acao = (string) ($_POST['acao'] ?? '');
    if ($acao === 'adicionar') {
        $comp = trim((string) ($_POST['componente'] ?? ''));
        $sap = trim((string) ($_POST['fornecedor_sap'] ?? ''));
        $st = mysqli_prepare($conn, "SELECT TRIM(codigo_componente) AS c, GROUP_CONCAT(DISTINCT UPPER(TRIM(fornecedor))) AS f
                                     FROM bomnova WHERE UPPER(TRIM(codigo_componente)) = UPPER(?) GROUP BY TRIM(codigo_componente) LIMIT 1");
        mysqli_stmt_bind_param($st, 's', $comp);
        mysqli_stmt_execute($st);
        $bom = mysqli_fetch_assoc(mysqli_stmt_get_result($st));
        mysqli_stmt_close($st);
        if ($comp === '' || !$bom) {
            $msg = '❌ Componente ' . $comp . ' não está na BOM.';
            $tipoMsg = 'danger';
        } elseif (!isset($fornecedores[$sap])) {
            $msg = '❌ Escolha um fornecedor do cadastro.';
            $tipoMsg = 'danger';
        } elseif (!componenteLiberadoCompradorBom((string) $bom['c'])) {
            $msg = '🔒 ' . mensagemCompradorBom((string) $bom['c']);
            $tipoMsg = 'warning';
        } else {
            $comp = (string) $bom['c'];
            $nomeBomForn = mb_strtoupper($fornecedores[$sap]['nome_bom'], 'UTF-8');
            $principais = array_map('trim', explode(',', (string) $bom['f']));
            if ($nomeBomForn !== '' && in_array($nomeBomForn, $principais, true)) {
                $msg = '⚠️ ' . $nomeForn($sap) . ' já é o fornecedor da BOM do componente ' . $comp . ' — não precisa cadastrar como alternativo.';
                $tipoMsg = 'warning';
            } else {
                $quem = function_exists('nomeUsuarioLogado') ? mb_substr(trim((string) nomeUsuarioLogado()), 0, 100) : '';
                $st = mysqli_prepare($conn, "INSERT IGNORE INTO componente_fornecedor_alt (codigo_componente, fornecedor_sap, criado_por) VALUES (?, ?, ?)");
                mysqli_stmt_bind_param($st, 'sss', $comp, $sap, $quem);
                mysqli_stmt_execute($st);
                $novo = mysqli_stmt_affected_rows($st) > 0;
                mysqli_stmt_close($st);
                $msg = $novo
                    ? '✅ ' . $nomeForn($sap) . ' cadastrado como alternativo do componente ' . $comp . '.'
                    : 'ℹ️ ' . $nomeForn($sap) . ' já era alternativo do componente ' . $comp . '.';
            }
        }
    } elseif ($acao === 'excluir') {
        $id = (int) ($_POST['id'] ?? 0);
        $st = mysqli_prepare($conn, "DELETE FROM componente_fornecedor_alt WHERE id = ?");
        mysqli_stmt_bind_param($st, 'i', $id);
        mysqli_stmt_execute($st);
        mysqli_stmt_close($st);
        $msg = '🗑️ Alternativo removido. Os pedidos que já estão com esse fornecedor continuam com ele.';
    }
}

$busca = trim((string) ($_GET['busca'] ?? ''));
$linhas = [];
if ($temTabela) {
    $sql = "SELECT a.id, TRIM(a.codigo_componente) AS componente, TRIM(a.fornecedor_sap) AS sap, a.criado_por, a.criado_em,
                   bi.descricao, bi.principal
            FROM componente_fornecedor_alt a
            LEFT JOIN (SELECT TRIM(codigo_componente) AS c, MAX(NULLIF(TRIM(descricao), '')) AS descricao,
                              GROUP_CONCAT(DISTINCT NULLIF(TRIM(fornecedor), '') SEPARATOR ', ') AS principal
                       FROM bomnova GROUP BY TRIM(codigo_componente)) bi ON bi.c = TRIM(a.codigo_componente)
            LEFT JOIN fornecedores f ON TRIM(f.sap) = TRIM(a.fornecedor_sap)";
    $params = [];
    if ($busca !== '') {
        $sql .= " WHERE UPPER(CONCAT_WS(' ', a.codigo_componente, a.fornecedor_sap, f.company, f.nome_bom, bi.descricao, bi.principal)) LIKE UPPER(?)";
        $params[] = '%' . $busca . '%';
    }
    $sql .= " ORDER BY TRIM(a.codigo_componente), TRIM(COALESCE(f.company, ''))";
    $st = mysqli_prepare($conn, $sql);
    if ($params) {
        mysqli_stmt_bind_param($st, 's', ...$params);
    }
    mysqli_stmt_execute($st);
    $linhas = mysqli_fetch_all(mysqli_stmt_get_result($st), MYSQLI_ASSOC);
    mysqli_stmt_close($st);
}

$componentesBom = [];
$res = mysqli_query($conn, "SELECT DISTINCT TRIM(codigo_componente) AS c FROM bomnova WHERE TRIM(COALESCE(codigo_componente, '')) <> '' ORDER BY c");
while ($res && ($c = mysqli_fetch_assoc($res))) {
    $componentesBom[] = $c['c'];
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <title>🔁 Fornecedores alternativos</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        body { background: #f4f6f9; padding: 20px 12px; }
        .card { border-radius: 15px; box-shadow: 0 2px 20px rgba(0,0,0,0.08); }
        .bg-primary { background: linear-gradient(135deg, #667eea 0%, #764ba2 100%) !important; }
        .table th { background: #f8f9fa; text-align: center; vertical-align: middle; }
        .table td { text-align: center; vertical-align: middle; }
        .table td.esq { text-align: left; }
    </style>
</head>
<body>
<div class="container-fluid" style="max-width: 1200px;">
    <nav class="d-flex flex-wrap gap-2 mb-3">
        <a class="btn btn-outline-secondary btn-sm" href="index.php">🏠 Dashboard</a>
        <a class="btn btn-outline-secondary btn-sm" href="bomnova.php">BOM</a>
        <a class="btn btn-outline-secondary btn-sm" href="programacao.php">Programação</a>
        <a class="btn btn-outline-secondary btn-sm" href="planejamento_compras.php">Planejamento de compras</a>
    </nav>
    <div class="card bg-primary text-white px-4 py-3 mb-3">
        <h1 class="h4 m-0">🔁 Fornecedores alternativos</h1>
        <div class="small">A BOM fica com o fornecedor principal. Aqui entra quem mais pode fornecer o componente — aparece na lista de fornecedor do pedido, na Programação.</div>
    </div>

    <?php if (!$temTabela): ?>
        <div class="alert alert-danger">A tabela <code>componente_fornecedor_alt</code> ainda não existe — rode o SQL de criação.</div>
    <?php else: ?>
        <?php if ($msg !== ''): ?><div class="alert alert-<?php echo $tipoMsg; ?> py-2"><?php echo hfa($msg); ?></div><?php endif; ?>

        <?php if (ehComprador()): ?>
        <div class="card p-3 mb-3">
            <form method="POST" class="row g-2 align-items-end">
                <input type="hidden" name="acao" value="adicionar">
                <div class="col-auto">
                    <label class="form-label small mb-1">Componente</label>
                    <input type="text" name="componente" list="lista_comp_alt" class="form-control form-control-sm" placeholder="Ex.: 0001CXCW427" required autocomplete="off">
                    <datalist id="lista_comp_alt">
                        <?php foreach ($componentesBom as $c): ?><option value="<?php echo hfa($c); ?>"><?php endforeach; ?>
                    </datalist>
                </div>
                <div class="col-auto">
                    <label class="form-label small mb-1">Fornecedor alternativo</label>
                    <select name="fornecedor_sap" class="form-select form-select-sm" required>
                        <option value="">Escolha…</option>
                        <?php foreach ($fornecedores as $sap => $f): ?>
                            <option value="<?php echo hfa($sap); ?>"><?php echo hfa($nomeForn((string) $sap) . ' (' . $sap . ')'); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-auto">
                    <button type="submit" class="btn btn-primary btn-sm">Adicionar</button>
                </div>
            </form>
            <small class="text-muted d-block mt-2">Para aparecer no Portal, o fornecedor também precisa ter acesso cadastrado em Portal → Usuários.</small>
        </div>
        <?php endif; ?>

        <div class="card p-3">
            <form method="GET" class="row g-2 mb-2">
                <div class="col"><input type="text" name="busca" class="form-control form-control-sm" placeholder="Buscar componente, fornecedor, descrição..." value="<?php echo hfa($busca); ?>"></div>
                <div class="col-auto"><button class="btn btn-sm btn-primary">Buscar</button> <a class="btn btn-sm btn-outline-secondary" href="fornecedores_alternativos.php">Limpar</a></div>
            </form>
            <table class="table table-sm table-hover mb-0">
                <thead>
                    <tr>
                        <th>Componente</th>
                        <th>Descrição</th>
                        <th>Fornecedor na BOM (principal)</th>
                        <th>Fornecedor alternativo</th>
                        <th>Incluído por</th>
                        <?php if (ehComprador()): ?><th>Excluir</th><?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($linhas)): ?>
                    <tr><td colspan="6" class="text-muted">Nenhum fornecedor alternativo cadastrado.</td></tr>
                <?php endif; ?>
                <?php foreach ($linhas as $l): ?>
                    <tr>
                        <td><strong><?php echo hfa($l['componente']); ?></strong></td>
                        <td class="esq"><?php echo hfa($l['descricao'] ?? ''); ?></td>
                        <td><?php echo hfa($l['principal'] ?? '—'); ?></td>
                        <td><?php echo hfa($nomeForn((string) $l['sap'])); ?> <span class="text-muted small">(<?php echo hfa($l['sap']); ?>)</span></td>
                        <td class="small text-muted"><?php echo hfa(trim(($l['criado_por'] ?? '') . ' ' . ($l['criado_em'] ? (new DateTimeImmutable($l['criado_em']))->format('d/m/Y') : ''))); ?></td>
                        <?php if (ehComprador()): ?>
                        <td>
                            <form method="POST" class="m-0" onsubmit="return confirm('Remover este fornecedor alternativo?');">
                                <input type="hidden" name="acao" value="excluir">
                                <input type="hidden" name="id" value="<?php echo (int) $l['id']; ?>">
                                <button class="btn btn-sm btn-link text-danger p-0">✕</button>
                            </form>
                        </td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
</body>
</html>
