<?php
// portal/entrega.php — o fornecedor informa uma entrega: sobe o XML da NF-e, liga cada item
// da NF a uma linha do pedido (pode Dividir um item entre linhas), informa a data de entrega e,
// se entregar menos que o saldo, se haverá entrega do restante (com a previsão).
// Fica PENDENTE até o comprador aprovar (portal_avisos.php) — nada muda na Programação aqui.
require_once __DIR__ . '/auth_portal.php';
require_once __DIR__ . '/nfe_lib.php';
require_once __DIR__ . '/linhas_lib.php';
$csrf = portalCsrf(); // antes do portalExigirLogin (ele fecha a sessão)
$sessao = portalExigirLogin($conn);
$usuario = $sessao['usuario'];
$empresas = $sessao['empresas'];
$hoje = new DateTimeImmutable('today', new DateTimeZone('America/Sao_Paulo'));

$erros = [];
$nf = null;
$xml = '';
$empresaSap = '';
$linhas = [];
$valores = ['alo' => [], 'ignorar' => [], 'data_entrega' => $hoje->format('d/m/Y')];

$numeroPost = fn($v): float => (float) str_replace(',', '.', trim((string) $v));
$dataValida = function (?string $d): ?string {
    // Datas digitadas como dd/mm/aaaa (campo de texto) ou aaaa-mm-dd
    $d = trim((string) $d);
    foreach (['!d/m/Y', '!Y-m-d'] as $formato) {
        $o = DateTimeImmutable::createFromFormat($formato, $d);
        if ($o && $o->format(substr($formato, 1)) === $d) {
            return $o->format('Y-m-d');
        }
    }
    return null;
};

// Empresa da NF: a do CNPJ emitente entre as do login; com uma empresa só, ela.
$empresaDaNf = function (array $nf, string $escolhida) use ($empresas): string {
    if ($escolhida !== '' && isset($empresas[$escolhida])) {
        return $escolhida;
    }
    foreach ($empresas as $sap => $e) {
        if (portalSoDigitos($e['tax_id'] ?? '') !== '' && portalSoDigitos($e['tax_id']) === $nf['emit_cnpj']) {
            return (string) $sap;
        }
    }
    return count($empresas) === 1 ? (string) array_key_first($empresas) : '';
};

$nfJaEnviada = function (array $nfLida) use ($conn): ?array {
    if ($nfLida['chave'] !== '') {
        $st = mysqli_prepare($conn, "SELECT id, status FROM portal_aviso WHERE nf_chave = ? AND status IN ('pendente', 'aprovado') LIMIT 1");
        mysqli_stmt_bind_param($st, 's', $nfLida['chave']);
    } else {
        // XML sem chave de acesso: confere pelo CNPJ emitente + número + série (antes passava direto)
        $st = mysqli_prepare($conn, "SELECT id, status FROM portal_aviso WHERE cnpj_emitente = ? AND nf_numero = ? AND nf_serie = ? AND status IN ('pendente', 'aprovado') LIMIT 1");
        mysqli_stmt_bind_param($st, 'sss', $nfLida['emit_cnpj'], $nfLida['numero'], $nfLida['serie']);
    }
    mysqli_stmt_execute($st);
    $r = mysqli_fetch_assoc(mysqli_stmt_get_result($st)) ?: null;
    mysqli_stmt_close($st);
    return $r;
};

// Fornecedor cancela um envio que ainda aguarda a Yapp (ex.: NF cancelada)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'cancelar_envio') {
    portalConferirCsrf();
    $idCanc = (int) ($_POST['aviso'] ?? 0);
    $sapsCanc = array_map('strval', array_keys($empresas));
    $okCanc = false;
    if ($idCanc > 0 && $sapsCanc) {
        $phCanc = implode(',', array_fill(0, count($sapsCanc), '?'));
        $motivoCanc = 'Cancelado pelo fornecedor';
        $quemCanc = mb_substr((string) $usuario['nome'], 0, 100);
        $agoraCanc = (new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d H:i:s');
        $st = mysqli_prepare($conn, "UPDATE portal_aviso SET status = 'cancelado', motivo_recusa = ?, analisado_por = ?, analisado_em = ?
            WHERE id = ? AND status = 'pendente' AND fornecedor_sap IN ($phCanc)");
        mysqli_stmt_bind_param($st, 'sssi' . str_repeat('s', count($sapsCanc)), $motivoCanc, $quemCanc, $agoraCanc, $idCanc, ...$sapsCanc);
        mysqli_stmt_execute($st);
        $okCanc = mysqli_stmt_affected_rows($st) > 0;
        mysqli_stmt_close($st);
    }
    header('Location: entrega.php?' . ($okCanc ? 'cancelado=1' : 'cancelar_erro=1'));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    portalConferirCsrf();
    $acao = (string) ($_POST['acao'] ?? '');
    $tmpXml = $_FILES['xml']['tmp_name'] ?? '';
    if (is_array($tmpXml)) { $tmpXml = (string) ($tmpXml[0] ?? ''); } // vários arquivos: a fila (JS) manda um por vez
    if ($tmpXml !== '' && is_uploaded_file($tmpXml)) {
        $xml = (string) file_get_contents($tmpXml);
    } else {
        $xml = (string) base64_decode((string) ($_POST['xml_b64'] ?? ''), true);
    }
    $nf = lerNfePortal($xml);
    if (isset($nf['erro'])) {
        $erros[] = $nf['erro'];
        $nf = null;
    } else {
        $empresaSap = $empresaDaNf($nf, (string) ($_POST['empresa'] ?? ''));
        $ja = $nfJaEnviada($nf);
        if ($ja) {
            $erros[] = 'Esta NF (' . $nf['numero'] . ') já foi enviada e está ' . ($ja['status'] === 'pendente' ? 'aguardando a Yapp' : 'aprovada') . '.';
            $nf = null;
        }
    }
    if ($nf && $empresaSap !== '') {
        $linhas = portalLinhasAbertas($conn, $empresaSap);
    }

    if ($nf && $empresaSap !== '' && $acao === 'enviar') {
        $valores = [
            'alo' => (array) ($_POST['alo'] ?? []),
            'ignorar' => (array) ($_POST['ignorar'] ?? []),
            'data_entrega' => (string) ($_POST['data_entrega'] ?? ''),
        ];
        $dataEntrega = $dataValida($valores['data_entrega']);
        if ($dataEntrega === null) {
            $erros[] = 'Informe a data de entrega.';
        }
        $gravar = [];      // linhas a gravar em portal_aviso_item
        $porLinha = [];    // programacao_id => ['qtd' => ..., 'rest' => ?, 'prev' => ?]
        foreach ($nf['itens'] as $it) {
            $n = (string) $it['n'];
            if ($it['sem_pedido']) {
                continue; // vasilhame / retorno de material (CFOP): não é entrega de pedido
            }
            $soma = 0.0;
            $temLinha = false;
            foreach ((array) ($valores['alo'][$n] ?? []) as $a) {
                $idL = (int) ($a['linha'] ?? 0);
                $q = $numeroPost($a['qtd'] ?? '');
                if ($idL <= 0 && $q <= 0) { continue; }
                if ($idL <= 0 || !isset($linhas[$idL])) {
                    $erros[] = 'Item ' . $n . ': escolha a linha do pedido.';
                    continue;
                }
                if ($q <= 0) {
                    $erros[] = 'Item ' . $n . ': informe a quantidade.';
                    continue;
                }
                $temLinha = true;
                $soma += $q;
                $rest = isset($a['rest']) && $a['rest'] !== '' ? (int) $a['rest'] : null;
                $prev = $dataValida($a['prev'] ?? ''); // previsão do restante por componente/linha
                $porLinha[$idL]['qtd'] = ($porLinha[$idL]['qtd'] ?? 0.0) + $q;
                if ($rest !== null) { $porLinha[$idL]['rest'] = $rest; }
                if ($prev !== null) { $porLinha[$idL]['prev'] = $prev; }
                $gravar[] = ['linha' => $idL, 'item' => $it, 'qtd' => $q];
            }
            if (!$temLinha) {
                $erros[] = 'Item ' . $n . ' (' . $it['descricao'] . '): indique a linha do pedido.';
            } elseif (abs($soma - $it['quantidade']) > 0.0001) {
                $erros[] = 'Item ' . $n . ': a soma ligada (' . pnum($soma, 2) . ') tem de ser igual à quantidade da NF (' . pnum($it['quantidade'], 2) . ').';
            }
        }
        if (!$gravar && !$erros) {
            $erros[] = 'Nenhum item desta NF é entrega de pedido — ela não precisa ser enviada.';
        }

        // Restante e avisos por linha
        $alertas = [];
        $restPorLinha = [];
        foreach ($porLinha as $idL => $pl) {
            $l = $linhas[$idL];
            $disp = $l['saldo'] - $l['pendente'];
            if ($pl['qtd'] < $disp - 0.0001) {
                if (!isset($pl['rest'])) {
                    $erros[] = 'Linha ' . $l['componente'] . ' (PO ' . $l['po'] . '): responda se haverá entrega do restante (' . pnum($disp - $pl['qtd']) . ').';
                } elseif ((int) $pl['rest'] === 1 && empty($pl['prev'])) {
                    $erros[] = 'Linha ' . $l['componente'] . ' (PO ' . $l['po'] . '): informe a previsão de entrega do restante.';
                } elseif ((int) $pl['rest'] === 1 && $dataEntrega !== null && $pl['prev'] < $dataEntrega) {
                    $erros[] = 'Linha ' . $l['componente'] . ': a previsão do restante não pode ser antes da data de entrega.';
                }
                $restPorLinha[$idL] = [(int) ($pl['rest'] ?? 0), (int) ($pl['rest'] ?? 0) === 1 ? ($pl['prev'] ?? null) : null];
            } else {
                $restPorLinha[$idL] = [null, null];
                if ($pl['qtd'] > $disp + 0.0001) {
                    $alertas[] = $l['componente'] . ' acima do saldo (' . pnum($pl['qtd']) . ' para ' . pnum($disp) . ')';
                }
            }
            $plantaNf = PORTAL_CNPJ_PLANTA[$nf['dest_cnpj']] ?? '';
            if ($plantaNf !== '' && $l['planta'] !== '' && $plantaNf !== $l['planta']) {
                $alertas[] = $l['componente'] . ': NF para ' . $plantaNf . ', linha da ' . $l['planta'];
            }
        }
        foreach ($gravar as $g) {
            $l = $linhas[$g['linha']];
            if ($l['preco'] !== null && (float) $l['preco'] > 0 && strtoupper((string) $l['moeda']) === 'BRL'
                && abs($g['item']['valor_unitario'] - (float) $l['preco']) / (float) $l['preco'] > 0.005) {
                $alertas[] = $l['componente'] . ': preço NF ' . pnum($g['item']['valor_unitario'], 4) . ' × pedido ' . pnum($l['preco'], 4);
            }
        }
        $taxId = portalSoDigitos($empresas[$empresaSap]['tax_id'] ?? '');
        if ($taxId !== '' && $taxId !== $nf['emit_cnpj']) {
            $alertas[] = 'CNPJ emitente ' . $nf['emit_cnpj'] . ' diferente do cadastro (' . $taxId . ')';
        }
        if ($nf['cstat'] !== '' && $nf['cstat'] !== '100') {
            $alertas[] = 'NF com situação ' . $nf['cstat'] . ' (não é "autorizada")';
        }

        if (!$erros) {
            $agora = (new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d H:i:s');
            $alertasTxt = $alertas ? mb_substr(implode(' | ', array_unique($alertas)), 0, 500) : null;
            $idU = (int) $usuario['id'];
            $emissao = $dataValida($nf['emissao']);
            mysqli_begin_transaction($conn);
            try {
                $st = mysqli_prepare($conn, "INSERT INTO portal_aviso (fornecedor_sap, usuario_id, nf_numero, nf_serie, nf_chave, nf_emissao,
                    cnpj_emitente, cnpj_destinatario, xml, data_entrega, status, alertas, enviado_em) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pendente', ?, ?)");
                $chave = $nf['chave'] !== '' ? $nf['chave'] : null;
                mysqli_stmt_bind_param($st, 'sissssssssss', $empresaSap, $idU, $nf['numero'], $nf['serie'], $chave, $emissao,
                    $nf['emit_cnpj'], $nf['dest_cnpj'], $xml, $dataEntrega, $alertasTxt, $agora);
                mysqli_stmt_execute($st);
                $avisoId = (int) mysqli_stmt_insert_id($st);
                mysqli_stmt_close($st);
                $st = mysqli_prepare($conn, "INSERT INTO portal_aviso_item (aviso_id, programacao_id, nf_item, codigo_nf, descricao_nf, quantidade,
                    unidade, valor_unitario, xped, havera_restante, previsao_restante) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                foreach ($gravar as $g) {
                    $it = $g['item'];
                    [$rest, $prev] = $restPorLinha[$g['linha']];
                    $xpedItem = mb_substr($it['xped'] !== '' ? $it['xped'] : $nf['xped'], 0, 30);
                    $codigo = mb_substr($it['codigo'], 0, 60);
                    $desc = mb_substr($it['descricao'], 0, 255);
                    $un = mb_substr($it['unidade'], 0, 10);
                    mysqli_stmt_bind_param($st, 'iiissdsdsis', $avisoId, $g['linha'], $it['n'], $codigo, $desc, $g['qtd'],
                        $un, $it['valor_unitario'], $xpedItem, $rest, $prev);
                    mysqli_stmt_execute($st);
                }
                mysqli_stmt_close($st);
                mysqli_commit($conn);
                header('Location: entrega.php?enviado=' . urlencode($nf['numero']));
                exit;
            } catch (Throwable $e) {
                mysqli_rollback($conn);
                error_log('Portal entrega: ' . $e->getMessage());
                $erros[] = 'Não foi possível gravar. Tente de novo.';
            }
        }
    }
}


// Sugestão de componente para cada item (só sugestão — o fornecedor digita): código Yapp que
// aparece na NF (ex.: "ITEM CLIENTE: 12010954") ou PN da BOM na descrição (ex.: 7461-3601-00).
// Prioriza os componentes com pedido em aberto da empresa.
$sugestoes = [];
if ($nf && $linhas) {
    $abertos = array_flip(array_map(fn($l) => mb_strtoupper($l['componente'], 'UTF-8'), $linhas));
    $pnParaComp = [];
    $resPn = mysqli_query($conn, "SELECT DISTINCT TRIM(codigo_componente) AS c, TRIM(pn) AS pn FROM bomnova
        WHERE pn IS NOT NULL AND TRIM(pn) <> '' AND codigo_componente IS NOT NULL AND TRIM(codigo_componente) <> ''");
    while ($resPn && ($lp = mysqli_fetch_assoc($resPn))) {
        $chavePn = preg_replace('/[^A-Z0-9]/', '', mb_strtoupper((string) $lp['pn'], 'UTF-8'));
        if (strlen($chavePn) >= 6) { $pnParaComp[$chavePn][mb_strtoupper((string) $lp['c'], 'UTF-8')] = true; }
    }
    foreach ($nf['itens'] as $it) {
        $texto = mb_strtoupper($it['descricao'] . ' ' . $it['inf_ad'] . ' ' . $it['codigo'], 'UTF-8');
        $achados = [];
        if (preg_match_all('/(?<!\d)(\d{8})(?!\d)/', $texto, $m)) {
            foreach ($m[1] as $cod) { if (isset($abertos[$cod])) { $achados[$cod] = 'código na NF'; } }
        }
        $textoLimpo = preg_replace('/[^A-Z0-9]/', '', $texto);
        foreach ($pnParaComp as $chavePn => $comps) {
            if (str_contains($textoLimpo, $chavePn)) {
                foreach (array_keys($comps) as $cod) { if (isset($abertos[$cod]) && !isset($achados[$cod])) { $achados[$cod] = 'PN ' . $chavePn . ' na BOM'; } }
            }
        }
        if (count($achados) === 1) { $sugestoes[(string) $it['n']] = [array_key_first($achados), reset($achados)]; }
    }
}
// Últimos envios (todas as empresas do login)
$envios = [];
if ($empresas) {
    $saps = array_map('strval', array_keys($empresas));
    $ph = implode(',', array_fill(0, count($saps), '?'));
    $st = mysqli_prepare($conn, "SELECT a.id, a.fornecedor_sap, a.nf_numero, a.nf_emissao, a.data_entrega, a.status, a.motivo_recusa, a.enviado_em,
            (SELECT SUM(quantidade) FROM portal_aviso_item WHERE aviso_id = a.id) AS q
        FROM portal_aviso a WHERE a.fornecedor_sap IN ($ph) ORDER BY a.id DESC LIMIT 20");
    mysqli_stmt_bind_param($st, str_repeat('s', count($saps)), ...$saps);
    mysqli_stmt_execute($st);
    $envios = mysqli_fetch_all(mysqli_stmt_get_result($st), MYSQLI_ASSOC);
    mysqli_stmt_close($st);
}

?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Informar entrega | Portal do Fornecedor</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        body { background: #f5f8fb; }
        .topo { background: #14213d; color: #fff; }
        .topo img { height: 34px; background: #fff; border-radius: 6px; padding: 2px 6px; }
        .item-nf { background: #fff; border: 1px solid #dfe6ee; border-radius: 10px; padding: 12px 14px; margin-bottom: 12px; }
        .item-nf.ignorado { opacity: .55; }
        .ref { font-size: .78rem; color: #6c7a89; }
        .alo .js-linha { width: auto; min-width: 300px; max-width: 520px; }
        /* Fonte de largura fixa: saldo, data e PO ficam em colunas alinhadas dentro da lista */
        .alo .js-linha, .alo .js-linha option { font-family: Consolas, 'Courier New', ui-monospace, monospace; font-size: .85rem; }
        .sugestao { font-size: .78rem; color: #0a58ca; }
        .alo .qtd { width: 120px; }
    </style>
</head>
<body>
    <header class="topo py-3 mb-4">
        <div class="container-fluid px-4 d-flex flex-wrap align-items-center justify-content-between gap-2">
            <div class="d-flex align-items-center gap-3">
                <img src="/assets/logo_yapp.jpeg" alt="Yapp">
                <div><div class="small text-white-50 text-uppercase">Portal do Fornecedor</div><div class="fw-bold">Informar entrega</div></div>
            </div>
            <div class="small"><a class="link-light" href="index.php">← Pedidos</a> · <?php echo ph($usuario['nome']); ?> · <a class="link-light" href="logout.php">Sair</a></div>
        </div>
    </header>
    <main class="container-fluid px-4 pb-5">
        <?php if (isset($_GET['cancelado'])): ?><div class="alert alert-secondary">🚫 Envio cancelado. Se for o caso, envie a NF substituta.</div><?php endif; ?>
        <?php if (isset($_GET['cancelar_erro'])): ?><div class="alert alert-warning">Não foi possível cancelar: o envio já foi analisado pela Yapp. Fale com o comprador.</div><?php endif; ?>
        <?php if (isset($_GET['enviado'])): ?>
            <div class="alert alert-success">✅ NF <?php echo ph($_GET['enviado']); ?> enviada. Ela fica <strong>aguardando a confirmação da Yapp</strong> (⏳ na lista de pedidos).</div>
        <?php endif; ?>
        <?php foreach ($erros as $e): ?><div class="alert alert-danger py-2"><?php echo ph($e); ?></div><?php endforeach; ?>

        <?php if (!$nf): ?>
            <section class="item-nf">
                <h2 class="h6">1. Envie o XML da NF-e</h2>
                <form method="POST" enctype="multipart/form-data" class="d-flex flex-wrap gap-2 align-items-end">
                    <input type="hidden" name="csrf" value="<?php echo ph($csrf); ?>">
                    <input type="hidden" name="acao" value="ler">
                    <input type="file" name="xml" id="xml-arquivos" accept=".xml" multiple class="form-control" style="max-width:420px" required>
                    <button class="btn btn-primary">Ler a(s) NF(s)</button>
                </form>
                <p class="ref mt-2 mb-0">Pode selecionar <strong>várias NFs de uma vez</strong> (Ctrl ou Shift): elas abrem uma de cada vez, na ordem, e depois de enviar uma a próxima abre sozinha. O portal lê os itens da NF. Depois você indica, item por item, a qual pedido e componente ele se refere (todos os itens precisam de um pedido). NF só de vasilhame ou retorno de material não precisa ser enviada.</p>
            </section>
        <?php elseif ($empresaSap === ''): ?>
            <section class="item-nf">
                <h2 class="h6">NF <?php echo ph($nf['numero']); ?> · emitente <?php echo ph($nf['emit_nome']); ?></h2>
                <p class="small">O CNPJ desta NF não está no cadastro das suas empresas. De qual empresa é a entrega?</p>
                <form method="POST" class="d-flex gap-2">
                    <input type="hidden" name="csrf" value="<?php echo ph($csrf); ?>">
                    <input type="hidden" name="acao" value="ler">
                    <input type="hidden" name="xml_b64" value="<?php echo ph(base64_encode($xml)); ?>">
                    <select name="empresa" class="form-select" style="max-width:360px" required>
                        <option value="">— escolha —</option>
                        <?php foreach ($empresas as $sap => $e): ?><option value="<?php echo ph($sap); ?>"><?php echo ph($e['company']); ?></option><?php endforeach; ?>
                    </select>
                    <button class="btn btn-primary">Continuar</button>
                </form>
            </section>
        <?php else: ?>
            <?php $plantaNf = PORTAL_CNPJ_PLANTA[$nf['dest_cnpj']] ?? ''; ?>
            <form method="POST" id="form-entrega">
                <input type="hidden" name="csrf" value="<?php echo ph($csrf); ?>">
                <input type="hidden" name="acao" value="enviar">
                <input type="hidden" name="empresa" value="<?php echo ph($empresaSap); ?>">
                <input type="hidden" name="xml_b64" value="<?php echo ph(base64_encode($xml)); ?>">
                <section class="item-nf">
                    <div class="d-flex flex-wrap gap-4 align-items-end">
                        <div><div class="ref">NF</div><strong><?php echo ph($nf['numero'] . '/' . $nf['serie']); ?></strong></div>
                        <div><div class="ref">Emissão</div><?php echo pdata($nf['emissao']); ?></div>
                        <div><div class="ref">Emitente</div><?php echo ph($nf['emit_nome']); ?> <span class="ref">(<?php echo ph($empresas[$empresaSap]['company']); ?>)</span></div>
                        <div><div class="ref">Destino</div><?php echo ph($plantaNf !== '' ? 'Yapp ' . $plantaNf : $nf['dest_nome']); ?></div>
                        <div><div class="ref">Natureza</div><?php echo ph($nf['natureza']); ?></div>
                        <div>
                            <label class="ref d-block" for="data_entrega">Data de entrega na Yapp *</label>
                            <span class="d-inline-flex align-items-center gap-1"><input type="text" class="form-control form-control-sm js-data-br" style="width:115px" id="data_entrega" name="data_entrega" value="<?php echo ph($valores['data_entrega']); ?>" placeholder="dd/mm/aaaa" maxlength="10" inputmode="numeric" required><button type="button" class="btn btn-sm btn-outline-secondary js-cal" title="Calendário">📅</button></span>
                        </div>
                    </div>
                </section>
                <?php if (!$linhas): ?><div class="alert alert-warning">Esta empresa não tem nenhuma linha de pedido em aberto.</div><?php endif; ?>

                <?php foreach ($nf['itens'] as $it):
                    $n = (string) $it['n'];
                    $ignorar = $it['sem_pedido'];
                    $alos = array_values((array) ($valores['alo'][$n] ?? []));
                    if (!$alos) { $alos = [['linha' => '', 'comp' => '', 'qtd' => $it['quantidade'], 'rest' => '']]; } ?>
                    <div class="item-nf <?php echo $ignorar ? 'ignorado' : ''; ?>" <?php echo $ignorar ? '' : 'data-item="' . ph($n) . '"'; ?> data-qtd="<?php echo $it['quantidade']; ?>">
                        <div class="d-flex flex-wrap justify-content-between gap-2">
                            <div>
                                <strong>Item <?php echo ph($n); ?> · <?php echo ph($it['descricao']); ?></strong>
                                <div class="ref">Código <?php echo ph($it['codigo']); ?> · CFOP <?php echo ph($it['cfop']); ?> · <?php echo pnum($it['quantidade'], 2) . ' ' . ph($it['unidade']); ?> × <?php echo pnum($it['valor_unitario'], 4); ?>
                                    <?php if ($it['xped'] !== ''): ?> · pedido na NF: <?php echo ph($it['xped']); ?><?php endif; ?>
                                    <?php if ($it['inf_ad'] !== ''): ?><br>Obs. do item: <?php echo ph($it['inf_ad']); ?><?php endif; ?></div>
                            </div>
                            <?php if ($ignorar): ?><span class="badge bg-secondary-subtle text-dark border align-self-start">Vasilhame / retorno (CFOP <?php echo ph($it['cfop']); ?>) — não entra</span><?php endif; ?>
                        </div>
                        <?php if (!$ignorar): ?>
                        <?php if (isset($sugestoes[$n])): ?><div class="sugestao mt-1">💡 Componente sugerido: <strong><?php echo ph($sugestoes[$n][0]); ?></strong> (<?php echo ph($sugestoes[$n][1]); ?>) — já preenchido abaixo; confira e troque se não for este</div><?php endif; ?>
                        <div class="js-alos mt-2">
                            <?php foreach ($alos as $k => $a): ?>
                                <div class="alo d-flex flex-wrap gap-2 align-items-center mb-1">
                                    <?php $idSel = (int) ($a['linha'] ?? 0); $compAlo = trim((string) ($a['comp'] ?? '')) ?: ($linhas[$idSel]['componente'] ?? '') ?: ($sugestoes[$n][0] ?? ''); // já vem com a sugestão ?>
                                    <?php $sug = $sugestoes[$n][0] ?? ''; ?>
                                    <input type="text" class="form-control form-control-sm js-comp" style="width:170px;<?php echo $k > 0 ? 'visibility:hidden' : ''; ?>" name="alo[<?php echo ph($n); ?>][<?php echo (int) $k; ?>][comp]" value="<?php echo ph($compAlo); ?>" placeholder="Código do componente" autocomplete="off" title="Digite o código Yapp do componente">
                                    <select class="form-select form-select-sm js-linha" name="alo[<?php echo ph($n); ?>][<?php echo (int) $k; ?>][linha]" data-sel="<?php echo $idSel; ?>"></select>
                                    <input type="number" step="any" min="0" class="form-control form-control-sm qtd js-qtd" name="alo[<?php echo ph($n); ?>][<?php echo (int) $k; ?>][qtd]" value="<?php echo ph($a['qtd'] ?? ''); ?>" title="Quantidade deste item para esta linha">
                                    <span class="js-rest small" style="display:none">
                                        Haverá entrega do restante?
                                        <label class="ms-1"><input type="radio" class="js-rest-sim" name="alo[<?php echo ph($n); ?>][<?php echo (int) $k; ?>][rest]" value="1" <?php echo ($a['rest'] ?? '') === '1' ? 'checked' : ''; ?>> Sim</label>
                                        <label class="ms-1"><input type="radio" name="alo[<?php echo ph($n); ?>][<?php echo (int) $k; ?>][rest]" value="0" <?php echo ($a['rest'] ?? '') === '0' ? 'checked' : ''; ?>> Não</label>
                                        <span class="js-prev ms-2" style="display:none">previsão <input type="text" class="form-control form-control-sm d-inline-block js-data-br" style="width:115px" name="alo[<?php echo ph($n); ?>][<?php echo (int) $k; ?>][prev]" value="<?php echo ph($a['prev'] ?? ''); ?>" placeholder="dd/mm/aaaa" maxlength="10" inputmode="numeric"> <button type="button" class="btn btn-sm btn-outline-secondary js-cal" title="Calendário">📅</button></span>
                                    </span>
                                    <button type="button" class="btn btn-sm btn-link text-danger js-remover" title="Remover esta divisão">✕</button>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        <div class="d-flex gap-3 align-items-center">
                            <button type="button" class="btn btn-sm btn-outline-secondary js-dividir">➗ Dividir entre outra linha</button>
                            <span class="small js-soma"></span>
                        </div>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
                <button class="btn btn-success btn-lg">Enviar para a Yapp</button>
                <a class="btn btn-link" href="entrega.php">Cancelar</a>
            </form>
        <?php endif; ?>

        <?php if ($envios && !$nf): ?>
            <h2 class="h6 mt-4">Seus últimos envios</h2>
            <div class="table-responsive">
                <style>.tabela-envios{table-layout:fixed;width:100%;min-width:760px}.tabela-envios th,.tabela-envios td{text-align:center;vertical-align:middle;padding:8px 12px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}</style><table class="table table-sm bg-white tabela-envios"><colgroup><col style="width:14%"><col style="width:16%"><col style="width:16%"><col style="width:16%"><col style="width:20%"><col style="width:18%"></colgroup>
                    <thead><tr><th>NF</th><th>Emissão</th><th>Entrega</th><th>Quantidade</th><th>Situação</th><th>Enviado em</th></tr></thead>
                    <tbody>
                    <?php foreach ($envios as $e): ?>
                        <tr>
                            <td><?php echo ph($e['nf_numero']); ?><?php echo count($empresas) > 1 ? ' <span class="ref">' . ph($empresas[$e['fornecedor_sap']]['company'] ?? '') . '</span>' : ''; ?></td>
                            <td><?php echo pdata($e['nf_emissao']); ?></td>
                            <td><?php echo pdata($e['data_entrega']); ?></td>
                            <td><?php echo pnum($e['q']); ?></td>
                            <td><?php echo ['pendente' => '⏳ Aguardando Yapp', 'aprovado' => '✅ Confirmado', 'recusado' => '❌ Recusado', 'cancelado' => '🚫 Cancelado'][$e['status']] ?? ph($e['status']); ?>
                                <?php if ($e['status'] === 'pendente'): ?>
                                    <form method="POST" class="m-0" onsubmit="return confirm('Cancelar o envio da NF <?php echo ph($e['nf_numero']); ?>? Use se a NF foi cancelada ou enviada errada.');">
                                        <input type="hidden" name="csrf" value="<?php echo ph($csrf); ?>"><input type="hidden" name="acao" value="cancelar_envio"><input type="hidden" name="aviso" value="<?php echo (int) $e['id']; ?>">
                                        <button class="btn btn-link btn-sm text-danger p-0">cancelar envio</button>
                                    </form>
                                <?php endif; ?>
                                <?php if (in_array($e['status'], ['recusado', 'cancelado'], true) && $e['motivo_recusa']): ?><div class="ref">Motivo: <?php echo ph($e['motivo_recusa']); ?></div><?php endif; ?></td>
                            <td class="small"><?php echo ph(date('d/m/Y H:i', strtotime($e['enviado_em']))); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </main>
    <script>
    (function () {
        // Datas sempre dd/mm/aaaa (o campo de data do navegador segue o idioma do Chrome)
        document.addEventListener('input', (ev) => {
            if (!ev.target.classList || !ev.target.classList.contains('js-data-br')) return;
            const d = ev.target.value.replace(/\D/g, '').slice(0, 8);
            ev.target.value = d.length > 4 ? d.slice(0, 2) + '/' + d.slice(2, 4) + '/' + d.slice(4) : (d.length > 2 ? d.slice(0, 2) + '/' + d.slice(2) : d);
        });
        document.addEventListener('click', (ev) => {
            const btn = ev.target.closest && ev.target.closest('.js-cal');
            if (!btn) return;
            const campo = btn.previousElementSibling;
            const oculto = document.createElement('input');
            oculto.type = 'date';
            oculto.style.cssText = 'position:fixed;opacity:0;width:1px;height:1px;left:' + btn.getBoundingClientRect().left + 'px;top:' + btn.getBoundingClientRect().bottom + 'px';
            const m = campo.value.match(/^(\d{2})\/(\d{2})\/(\d{4})$/);
            if (m) oculto.value = m[3] + '-' + m[2] + '-' + m[1];
            document.body.appendChild(oculto);
            oculto.addEventListener('change', () => {
                const p = oculto.value.split('-');
                if (p.length === 3) { campo.value = p[2] + '/' + p[1] + '/' + p[0]; campo.dispatchEvent(new Event('input', { bubbles: true })); }
                oculto.remove();
            });
            oculto.addEventListener('blur', () => setTimeout(() => oculto.remove(), 300));
            if (oculto.showPicker) { oculto.showPicker(); } else { oculto.focus(); oculto.click(); }
        });
    })();
    (function () {
        const form = document.getElementById('form-entrega');
        if (!form) return;
        const fmt = (v) => Number(v).toLocaleString('pt-BR', { maximumFractionDigits: 4 });
        let seq = 1000;
        const LINHAS = <?php echo json_encode(array_values(array_map(fn($l) => ['id' => (int) $l['id'], 'c' => $l['componente'], 's' => $l['saldo'] - $l['pendente'],
            't' => pnum($l['saldo'] - $l['pendente']) . ' un' . ($l['pendente'] > 0 ? ' (' . pnum($l['pendente']) . ' já informado)' : '') . ' · ' . pdata($l['data']) . ' · ' . $l['po']], $linhas)), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        // Só as linhas do componente digitado (código exato; se não houver, as que começam com ele)
        function montarOpcoes(alo) {
            const comp = alo.querySelector('.js-comp').value.trim().toUpperCase();
            const sel = alo.querySelector('.js-linha');
            const atual = sel.value || sel.dataset.sel || '';
            let lista = comp === '' ? [] : LINHAS.filter((l) => l.c.toUpperCase() === comp);
            if (comp !== '' && !lista.length) { lista = LINHAS.filter((l) => l.c.toUpperCase().startsWith(comp)); }
            const blocoAlo = alo.closest('.item-nf');
            if (blocoAlo) {
                const usados = new Set();
                blocoAlo.querySelectorAll('.alo').forEach((outro) => {
                    if (outro === alo) return;
                    const v = outro.querySelector('.js-linha').value;
                    if (v) usados.add(String(v));
                });
                lista = lista.filter((l) => !usados.has(String(l.id)) || String(l.id) === String(atual));
            }
            sel.innerHTML = '';
            const ph = document.createElement('option');
            ph.value = '';
            ph.textContent = comp === '' ? '← digite o componente' : (lista.length ? '— escolha o pedido (' + lista.length + ') —' : 'nenhum pedido em aberto para este componente');
            sel.appendChild(ph);
            // Colunas alinhadas: saldo à direita com a mesma largura, depois data e PO
            const partes = lista.map((l) => l.t.split(' · '));
            const larg = partes.reduce((m, p) => Math.max(m, p[0].length), 0);
            lista.forEach((l, i) => { l.tAlinhado = partes[i][0].padStart(larg, '\u00A0') + ' · ' + partes[i].slice(1).join(' · '); });
            lista.forEach((l) => {
                const o = document.createElement('option');
                o.value = l.id; o.dataset.saldo = l.s; o.textContent = l.tAlinhado; // o componente já foi digitado ao lado
                if (String(l.id) === String(atual)) { o.selected = true; }
                sel.appendChild(o);
            });
            if (lista.length === 1 && !sel.value) { sel.selectedIndex = 1; }
            sel.dataset.sel = '';
        }
        // Dividir: a ÚLTIMA divisão recebe sozinha o que falta (total do item − as de cima)
        function preencherRestante(bloco) {
            const alos = Array.from(bloco.querySelectorAll('.alo'));
            if (alos.length < 2) return;
            const total = parseFloat(bloco.dataset.qtd);
            let acima = 0;
            alos.slice(0, -1).forEach((a) => { acima += parseFloat(a.querySelector('.js-qtd').value || '0') || 0; });
            const resto = Math.round((total - acima) * 10000) / 10000;
            alos[alos.length - 1].querySelector('.js-qtd').value = resto > 0 ? String(resto) : '';
        }
        function atualizar(bloco) {
            const ignorado = false;
            const total = parseFloat(bloco.dataset.qtd);
            let soma = 0;
            bloco.querySelectorAll('.alo').forEach((alo) => {
                const sel = alo.querySelector('.js-linha');
                const qtd = parseFloat(alo.querySelector('.js-qtd').value || '0');
                soma += qtd;
                const opt = sel.options[sel.selectedIndex];
                const saldo = opt && opt.dataset.saldo !== undefined ? parseFloat(opt.dataset.saldo) : null;
                const parcial = !ignorado && saldo !== null && qtd > 0 && qtd < saldo - 0.0001;
                alo.querySelector('.js-rest').style.display = parcial ? '' : 'none';
                const mostrarPrev = parcial && alo.querySelector('.js-rest-sim').checked;
                alo.querySelector('.js-prev').style.display = mostrarPrev ? '' : 'none';
                alo.querySelector('.js-prev .js-data-br').required = mostrarPrev;
            });
            const s = bloco.querySelector('.js-soma');
            if (ignorado) { s.textContent = ''; return; }
            const ok = Math.abs(soma - total) < 0.0001;
            s.textContent = 'Ligado ' + fmt(soma) + ' de ' + fmt(total) + (ok ? ' ✔' : '');
            s.className = 'small js-soma ' + (ok ? 'text-success' : 'text-danger');
        }
        form.querySelectorAll('.item-nf[data-item]').forEach((bloco) => {
            bloco.querySelectorAll('.alo').forEach((alo) => montarOpcoes(alo));
            bloco.addEventListener('input', (ev) => {
                if (ev.target.classList.contains('js-comp')) {
                    // o mesmo componente vale para todas as divisões do item
                    bloco.querySelectorAll('.alo').forEach((alo) => {
                        alo.querySelector('.js-comp').value = ev.target.value;
                        montarOpcoes(alo);
                    });
                }
                if (ev.target.classList.contains('js-qtd')) {
                    const alos = Array.from(bloco.querySelectorAll('.alo'));
                    if (ev.target.closest('.alo') !== alos[alos.length - 1]) preencherRestante(bloco);
                }
                atualizar(bloco);
            });
            bloco.addEventListener('change', (ev) => {
                if (ev.target.classList && ev.target.classList.contains('js-linha')) {
                    bloco.querySelectorAll('.alo').forEach((alo) => { if (!alo.contains(ev.target)) montarOpcoes(alo); });
                }
                atualizar(bloco);
            });
            bloco.querySelector('.js-dividir').addEventListener('click', () => {
                const base = bloco.querySelector('.alo');
                const novo = base.cloneNode(true);
                const k = seq++;
                novo.querySelectorAll('[name]').forEach((c) => { c.name = c.name.replace(/\]\[\d+\]\[/, '][' + k + ']['); });
                novo.querySelector('.js-comp').value = base.querySelector('.js-comp').value; // mesmo componente
                novo.querySelector('.js-comp').style.visibility = 'hidden'; // ocupa o espaço: alinha com a linha de cima
                novo.querySelector('.js-linha').innerHTML = ''; // a nova divisão começa sem pedido escolhido
                novo.querySelector('.js-linha').dataset.sel = '';
                novo.querySelector('.js-qtd').value = '';
                novo.querySelectorAll('input[type=radio]').forEach((r) => { r.checked = false; });
                novo.querySelector('.js-prev .js-data-br').value = '';
                montarOpcoes(novo);
                bloco.querySelector('.js-alos').appendChild(novo);
                preencherRestante(bloco);
                atualizar(bloco);
            });
            bloco.querySelector('.js-alos').addEventListener('click', (ev) => {
                if (!ev.target.classList.contains('js-remover')) return;
                if (bloco.querySelectorAll('.alo').length > 1) { ev.target.closest('.alo').remove(); atualizar(bloco); }
            });
            atualizar(bloco);
        });
        form.addEventListener('submit', (ev) => {
            if (!confirm('Enviar esta NF para a Yapp? Ela fica aguardando confirmação.')) ev.preventDefault();
        });
    })();
    </script>
    <script>
    // ---------- Fila de NFs: várias NFs selecionadas abrem uma de cada vez ----------
    // A fila fica no navegador (sessionStorage): pf_fila = NFs que faltam, pf_total, pf_pos.
    (function () {
        const K = { fila: 'pf_fila', total: 'pf_total', pos: 'pf_pos' };
        const ler = () => { try { return JSON.parse(sessionStorage.getItem(K.fila) || '[]'); } catch (e) { return []; } };
        const limpar = () => { Object.values(K).forEach((k) => sessionStorage.removeItem(k)); };
        const csrf = () => (document.querySelector('input[name=csrf]') || {}).value || '';
        async function paraBase64(arquivo) {
            const buf = new Uint8Array(await arquivo.arrayBuffer());
            let bin = '';
            for (let i = 0; i < buf.length; i += 0x8000) { bin += String.fromCharCode.apply(null, buf.subarray(i, i + 0x8000)); }
            return btoa(bin);
        }
        function abrirXml(b64) {
            const f = document.createElement('form');
            f.method = 'POST'; f.action = 'entrega.php'; f.style.display = 'none';
            [['csrf', csrf()], ['acao', 'ler'], ['xml_b64', b64]].forEach(([n, v]) => {
                const i = document.createElement('input'); i.type = 'hidden'; i.name = n; i.value = v; f.appendChild(i);
            });
            document.body.appendChild(f);
            f.submit();
        }
        function proxima() {
            const fila = ler();
            if (!fila.length) { limpar(); window.location.href = 'entrega.php'; return; }
            const nf = fila.shift();
            sessionStorage.setItem(K.fila, JSON.stringify(fila));
            sessionStorage.setItem(K.pos, String((parseInt(sessionStorage.getItem(K.pos) || '0', 10) || 0) + 1));
            abrirXml(nf.b);
        }

        // 1) Escolheu várias NFs: guarda a fila e abre a primeira
        const campo = document.getElementById('xml-arquivos');
        if (campo) {
            campo.form.addEventListener('submit', async (ev) => {
                limpar();
                if (campo.files.length <= 1) return; // uma NF só: segue normal
                ev.preventDefault();
                const botao = campo.form.querySelector('button');
                if (botao) { botao.disabled = true; botao.textContent = 'Lendo ' + campo.files.length + ' NFs...'; }
                const fila = [];
                for (const arq of campo.files) { fila.push({ n: arq.name, b: await paraBase64(arq) }); }
                const primeira = fila.shift();
                try {
                    sessionStorage.setItem(K.fila, JSON.stringify(fila));
                    sessionStorage.setItem(K.total, String(fila.length + 1));
                    sessionStorage.setItem(K.pos, '1');
                } catch (e) {
                    alert('São muitas NFs de uma vez para o navegador guardar. Selecione menos arquivos.');
                    limpar(); if (botao) { botao.disabled = false; botao.textContent = 'Ler a(s) NF(s)'; }
                    return;
                }
                abrirXml(primeira.b);
            });
        }

        // 2) Fila em andamento: mostra a barra e anda sozinha depois de cada envio
        const total = parseInt(sessionStorage.getItem(K.total) || '0', 10);
        if (!total) return;
        const pos = parseInt(sessionStorage.getItem(K.pos) || '1', 10);
        const restantes = ler().length;
        const main = document.querySelector('main');
        const barra = document.createElement('div');
        barra.className = 'alert alert-primary d-flex flex-wrap align-items-center gap-2 py-2';
        const btn = (txt, cls, fn) => { const b = document.createElement('button'); b.type = 'button'; b.className = 'btn btn-sm ' + cls; b.textContent = txt; b.addEventListener('click', fn); return b; };
        const cancelar = () => { if (confirm('Cancelar a fila? As NFs que ainda não foram enviadas ficam de fora.')) { limpar(); window.location.href = 'entrega.php'; } };
        const naNf = document.getElementById('form-entrega') || document.querySelector('select[name=empresa]');
        const enviado = new URLSearchParams(window.location.search).has('enviado');
        const teveErro = !!document.querySelector('.alert-danger');

        if (naNf) {
            barra.innerHTML = '<span>📑 <strong>NF ' + pos + ' de ' + total + '</strong> na fila' + (restantes ? ' · depois desta: ' + restantes : ' · esta é a última') + '</span>';
            if (restantes) barra.appendChild(btn('Pular esta NF ⏭', 'btn-outline-primary', () => { if (confirm('Pular esta NF sem enviar?')) proxima(); }));
            barra.appendChild(btn('Cancelar fila', 'btn-outline-secondary', cancelar));
            // "Cancelar" desta NF também encerra a fila
            document.querySelectorAll('a[href="entrega.php"]').forEach((a) => a.addEventListener('click', limpar));
        } else if (!restantes) {
            barra.className = 'alert alert-success py-2';
            barra.textContent = '✅ Fila concluída: ' + total + ' NF(s) processada(s). Confira abaixo em "Seus últimos envios".';
            limpar();
        } else if (enviado && !teveErro) {
            barra.textContent = '⏳ Abrindo a próxima NF (' + (pos + 1) + ' de ' + total + ')...';
            setTimeout(proxima, 1200);
        } else {
            barra.innerHTML = '<span>⚠️ A NF ' + pos + ' de ' + total + ' não pôde seguir (veja a mensagem). Faltam ' + restantes + '.</span>';
            barra.appendChild(btn('Ir para a próxima NF ⏭', 'btn-primary', proxima));
            barra.appendChild(btn('Cancelar fila', 'btn-outline-secondary', cancelar));
        }
        if (main) main.prepend(barra);
    })();
    </script>
</body>
</html>
