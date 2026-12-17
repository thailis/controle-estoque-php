<?php
// portal/auth_portal.php — sessão e login do PORTAL DO FORNECEDOR.
// Separado do login interno (auth.php): outro cookie de sessão (PORTALSESS, só em /portal/),
// outra tabela (portal_usuario) e outra chave de sessão. Um login do portal NUNCA abre as
// telas internas (elas exigem $_SESSION['usuario_id'] da sessão interna).
// Usuário, ativo e empresas (códigos SAP) são relidos do banco a cada página: desativar ou
// tirar uma empresa vale no próximo clique.
require_once __DIR__ . '/../conexao.php';

if (session_status() === PHP_SESSION_NONE) {
    $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'
        || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    session_name('PORTALSESS');
    session_set_cookie_params(['path' => '/portal/', 'httponly' => true, 'secure' => $https, 'samesite' => 'Lax']);
    session_start();
}

function ph(mixed $v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
}

function pnum(mixed $v, int $dec = 0): string
{
    return number_format((float) $v, $dec, ',', '.');
}

function pdata(?string $d): string
{
    return $d ? date('d/m/Y', strtotime(substr($d, 0, 10))) : '—';
}

// Token contra envio de formulário por outro site
function portalCsrf(): string
{
    if (empty($_SESSION['portal_csrf'])) {
        $_SESSION['portal_csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['portal_csrf'];
}

function portalConferirCsrf(): void
{
    if (!hash_equals((string) ($_SESSION['portal_csrf'] ?? ''), (string) ($_POST['csrf'] ?? ''))) {
        http_response_code(400);
        die('Sessão expirada. Volte e tente de novo.');
    }
}

// Exige login do portal. Devolve ['usuario' => [...], 'empresas' => [sap => [...]]].
function portalExigirLogin(mysqli $conn): array
{
    $id = (int) ($_SESSION['portal_usuario_id'] ?? 0);
    $usuario = null;
    if ($id > 0) {
        $st = mysqli_prepare($conn, "SELECT id, nome, email, ativo FROM portal_usuario WHERE id = ?");
        mysqli_stmt_bind_param($st, 'i', $id);
        mysqli_stmt_execute($st);
        $usuario = mysqli_fetch_assoc(mysqli_stmt_get_result($st)) ?: null;
        mysqli_stmt_close($st);
    }
    if (!$usuario || (int) $usuario['ativo'] !== 1) {
        $_SESSION = [];
        session_destroy();
        header('Location: login.php' . ($id > 0 ? '?saiu=1' : ''));
        exit;
    }
    $empresas = [];
    $st = mysqli_prepare($conn, "SELECT TRIM(f.sap) AS sap, f.company, f.nome_bom, f.tax_id
        FROM portal_usuario_fornecedor uf JOIN fornecedores f ON TRIM(f.sap) = TRIM(uf.fornecedor_sap)
        WHERE uf.usuario_id = ? ORDER BY f.company");
    mysqli_stmt_bind_param($st, 'i', $id);
    mysqli_stmt_execute($st);
    foreach (mysqli_fetch_all(mysqli_stmt_get_result($st), MYSQLI_ASSOC) as $e) {
        $empresas[(string) $e['sap']] = $e;
    }
    mysqli_stmt_close($st);
    // Libera a sessão (só o login grava nela)
    session_write_close();
    return ['usuario' => $usuario, 'empresas' => $empresas];
}

// Só dígitos (CNPJ)
function portalSoDigitos(?string $v): string
{
    return preg_replace('/\D/', '', (string) $v);
}

// Planta da Yapp pelo CNPJ de destino da NF
const PORTAL_CNPJ_PLANTA = ['27690132000149' => '2401', '27690132000220' => '2402', '27690132000300' => '2403'];
