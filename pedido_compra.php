<?php
// pedido_compra.php
// Tela pra montar um Pedido de Compra (Purchase Order) no layout padrão da
// empresa e exportar em PDF. Não depende de nenhuma biblioteca de PDF no
// servidor — o "Baixar PDF" chama a função de imprimir do navegador
// (window.print), com uma folha de estilo própria pra impressão que esconde
// os botões e ajusta a página pra ficar igual ao documento original.
//
// Os valores digitados NÃO são salvos no banco — essa tela é só uma
// "máquina de escrever" formatada pro PO, pensada pra gerar o PDF na hora.
// Se no futuro for necessário guardar histórico de pedidos emitidos, dá pra
// acrescentar uma tabela e um botão de "salvar" sem mexer no layout.
require_once 'conexao.php';

require_once 'auth.php';
exigirLogin();

// Filiais cadastradas (endereço de entrega). A tabela "filiais" precisa
// existir no banco — veja sql_filiais.sql. Cada opção do dropdown carrega o
// endereço/CEP já formatados, aplicados nos campos "Delivery at" via JS.
$filiais = [];
// "telefone" = Phone do Buyer. Se a coluna ainda não existir, busca sem ela.
try {
    $resFiliais = mysqli_query($conn, "SELECT id, nome, razao_social, cnpj, endereco, cep, responsavel, email, telefone FROM filiais ORDER BY nome");
} catch (Throwable $erroFiliais) {
    $resFiliais = mysqli_query($conn, "SELECT id, nome, razao_social, cnpj, endereco, cep, responsavel, email FROM filiais ORDER BY nome");
}
if ($resFiliais) {
    while ($linhaFilial = mysqli_fetch_assoc($resFiliais)) {
        $filiais[] = $linhaFilial;
    }
}

// Fornecedores cadastrados (tabela "fornecedores" — veja sql_fornecedores.sql).
// Ao digitar o código SAP no campo ao lado de "Supplier", o JS procura aqui e
// preenche Company, TAX ID, Adress, Zip Code, Commercial, Phone, Email e
// também Payment, Incoterms, ICMS, PIS, COFINS e IPI (colunas pis, cofins e incoterm
// são opcionais: se ainda não existirem na tabela, esses campos ficam com o padrão da tela).
// Se a tabela ainda não existir, a lista fica vazia e a tela continua funcionando com
// preenchimento manual.
$fornecedores = [];
try {
    $colsFornExtra = [];
    $resColsForn = mysqli_query($conn, "SHOW COLUMNS FROM fornecedores");
    while ($resColsForn && ($c = mysqli_fetch_assoc($resColsForn))) {
        if (in_array(strtolower($c['Field']), ['pis', 'cofins', 'incoterm'], true)) { $colsFornExtra[] = strtolower($c['Field']); }
    }
    $resFornecedores = mysqli_query($conn, "SELECT sap, company, tax_id, endereco, cep, comercial, telefone, email, pagamento, icms, ipi"
        . ($colsFornExtra ? ', ' . implode(', ', $colsFornExtra) : '') . " FROM fornecedores ORDER BY company");
    if ($resFornecedores) {
        while ($linhaFornecedor = mysqli_fetch_assoc($resFornecedores)) {
            $linhaFornecedor['sap'] = trim((string) $linhaFornecedor['sap']);
            $fornecedores[] = $linhaFornecedor;
        }
    }
} catch (Throwable $erroFornecedores) {
    error_log('Tabela fornecedores indisponível: ' . $erroFornecedores->getMessage());
}

// Parâmetros de compra de um componente, usados no modo "Release":
//   lead_total   = Transit Time (transit_time_dias) → Pick up = ETA − Transit Time − 10 dias
//                  (só no Formato internacional; no nacional, Pick up = ETA at YAPP)
//                  (10 = folga de recebimento; o Lead Time / frozen zone NÃO entra no Pick up)
//   congelamento = Frozen Zone (dias) → Status F (congelado) / P (pode alterar)
function parametrosReleasePo(mysqli $conn, string $codigo): array
{
    $stmt = mysqli_prepare($conn, "
        SELECT MAX(transit_time_dias) AS lead_total,
               MAX(congelamento_dias) AS congelamento, MAX(frozen_zone_dias) AS lead_producao
        FROM parametros_compra
        WHERE TRIM(codigo_componente) = ?
    ");
    mysqli_stmt_bind_param($stmt, 's', $codigo);
    mysqli_stmt_execute($stmt);
    $l = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt)) ?: [];
    mysqli_stmt_close($stmt);
    return [
        'lead_total' => isset($l['lead_total']) ? (int) $l['lead_total'] : null,
        'congelamento' => isset($l['congelamento']) ? (int) $l['congelamento'] : null,
        'lead_producao' => isset($l['lead_producao']) ? (int) $l['lead_producao'] : null, // Lead Time de produção (coluna frozen_zone_dias)
    ];
}

// Endpoint chamado via JS (fetch) quando o usuário digita/sai do campo "Part
// Number" — busca a descrição do componente na BOM, se existir. Se não
// encontrar, devolve null e o campo Description continua livre pra digitar
// na mão (não é um erro, é o caminho normal pra item que ainda não tem BOM).
if (isset($_GET['ajax']) && $_GET['ajax'] === 'buscar_descricao') {
    header('Content-Type: application/json; charset=utf-8');
    $codigo = trim($_GET['codigo'] ?? '');
    $descricao = null;
    if ($codigo !== '') {
        $stmt = mysqli_prepare($conn, "
            -- Prefere a descrição de linhas ativas (MRP ≠ N); se o componente só
            -- tiver linhas com MRP = N na BOM, usa a descrição delas mesmo.
            SELECT COALESCE(
                MAX(CASE WHEN mrp IS NULL OR UPPER(TRIM(mrp)) <> 'N' THEN NULLIF(TRIM(descricao), '') END),
                MAX(NULLIF(TRIM(descricao), ''))
            ) AS descricao, MAX(NULLIF(TRIM(um), '')) AS um
            FROM bomnova
            WHERE TRIM(codigo_componente) = ?
        ");
        mysqli_stmt_bind_param($stmt, 's', $codigo);
        mysqli_stmt_execute($stmt);
        $linhaDesc = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt)) ?: [];
        $descricao = $linhaDesc['descricao'] ?? null;
        $umBom = $linhaDesc['um'] ?? null;
        mysqli_stmt_close($stmt);
    }
    $paramsRelease = $codigo !== '' ? parametrosReleasePo($conn, $codigo) : ['lead_total' => null, 'congelamento' => null, 'lead_producao' => null];
    echo json_encode(['descricao' => $descricao, 'um' => $umBom ?? null] + $paramsRelease);
    exit;
}

// Endpoint chamado via JS (fetch) ao escolher um Processo no dropdown do
// cabeçalho — busca os componentes lançados na Programação (tabela
// "programacao") pra esse processo, um item por linha (codigo_componente,
// quantidade, preco), já com a descrição puxada da BOM (mesma regra do
// buscar_descricao acima: ignora linhas com mrp='N'). Se o processo não
// tiver nenhum item, devolve lista vazia — o JS trata isso como "processo
// sem componentes" e mostra um aviso, sem travar a tela.
if (isset($_GET['ajax']) && $_GET['ajax'] === 'buscar_processo_programacao') {
    header('Content-Type: application/json; charset=utf-8');
    $processo = trim($_GET['processo'] ?? '');
    $itens = [];
    if ($processo !== '') {
        $stmt = mysqli_prepare($conn, "
            SELECT p.codigo_componente, p.quantidade, p.preco, p.data, p.processo, TRIM(COALESCE(p.moeda, '')) AS moeda,
                (
                    SELECT MAX(NULLIF(TRIM(b2.um), '')) FROM bomnova b2 WHERE TRIM(b2.codigo_componente) = TRIM(p.codigo_componente)
                ) AS um,
                (
                    SELECT COALESCE(
                        MAX(CASE WHEN b.mrp IS NULL OR UPPER(TRIM(b.mrp)) <> 'N' THEN NULLIF(TRIM(b.descricao), '') END),
                        MAX(NULLIF(TRIM(b.descricao), ''))
                    )
                    FROM bomnova b
                    WHERE TRIM(b.codigo_componente) = TRIM(p.codigo_componente)
                ) AS descricao
            FROM programacao p
            WHERE UPPER(TRIM(p.po)) = UPPER(TRIM(?))
              AND COALESCE(p.atendido, 0) = 0  -- só o que falta receber (itens Atendidos ficam de fora)
            -- Agrupa pela coluna Order (Processo): itens do mesmo processo ficam juntos.
            -- Linha sem processo vai pro fim; dentro do processo, mantém a ordem de lançamento.
            ORDER BY (TRIM(COALESCE(p.processo, '')) = ''), TRIM(p.processo), p.id
        ");
        mysqli_stmt_bind_param($stmt, 's', $processo);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        while ($linha = mysqli_fetch_assoc($res)) {
            // Produção: item de outro comprador na BOM não entra no pedido
            if (!componenteLiberadoCompradorBom((string) ($linha['codigo_componente'] ?? ''))) { continue; }
            $paramsRelease = parametrosReleasePo($conn, trim((string) ($linha['codigo_componente'] ?? '')));
            $itens[] = $paramsRelease + [
                'part' => (string) ($linha['codigo_componente'] ?? ''),
                'processo' => trim((string) ($linha['processo'] ?? '')),
                'desc' => (string) ($linha['descricao'] ?? ''),
                'qtd' => $linha['quantidade'] !== null ? number_format((float) $linha['quantidade'], 0, ',', '') : '',
                'preco' => $linha['preco'] !== null ? number_format((float) $linha['preco'], 4, ',', '') : '',
                'eta' => $linha['data'] !== null && $linha['data'] !== '' ? date('d/m/Y', strtotime((string) $linha['data'])) : '',
                'um' => (string) ($linha['um'] ?? ''),
                'moeda' => (string) ($linha['moeda'] ?? ''),
            ];
        }
        mysqli_stmt_close($stmt);
    }
    echo json_encode(['itens' => $itens]);
    exit;
}

// Lista de processos lançados na Programação, pro dropdown do cabeçalho que
// puxa os componentes/preços — mesmo padrão do filtro de Processo já usado
// em programacao.php.
// Só entram processos que ainda têm pelo menos 1 item pendente (atendido=0
// ou NULL) — um processo com todos os itens já atendidos (já virou estoque
// físico) não faz mais sentido aparecer aqui pra montar um novo Pedido de Compra.
$processosProgramacao = [];
// Agora o dropdown lista as POs (coluna "po" da Programação), não mais o Processo.
// "Em aberto" = PO com pelo menos UMA linha ainda não atendida. PO com parte já
// recebida continua na lista — ao escolher, só os itens em aberto vêm pro pedido
// (ver buscar_processo_programacao). PO com tudo Atendido sai da lista.
$resProcessosProgramacao = mysqli_query($conn, "
    SELECT TRIM(po) AS processo
    FROM programacao
    WHERE po IS NOT NULL AND TRIM(po) <> ''
    GROUP BY TRIM(po)
    HAVING SUM(CASE WHEN COALESCE(atendido, 0) = 0 THEN 1 ELSE 0 END) > 0
    ORDER BY TRIM(po)
");
if ($resProcessosProgramacao) {
    while ($linhaProc = mysqli_fetch_assoc($resProcessosProgramacao)) {
        $processosProgramacao[] = $linhaProc['processo'];
    }
}
// Produção: só as POs em que TODOS os itens em aberto são de componentes em que ela é a
// compradora na BOM (não monta pedido com item de outro comprador)
if (componentesLiberadosCompradorBom() !== null && !empty($processosProgramacao)) {
    $posBloqueadas = [];
    $resItensPo = mysqli_query($conn, "SELECT DISTINCT TRIM(po) AS po, TRIM(codigo_componente) AS c FROM programacao WHERE po IS NOT NULL AND TRIM(po) <> '' AND COALESCE(atendido, 0) = 0");
    while ($resItensPo && ($li = mysqli_fetch_assoc($resItensPo))) {
        if (!componenteLiberadoCompradorBom((string) $li['c'])) { $posBloqueadas[$li['po']] = true; }
    }
    $processosProgramacao = array_values(array_filter($processosProgramacao, fn($po) => !isset($posBloqueadas[$po])));
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Pedido de Compra (PO)</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="assets/dashboard.css" rel="stylesheet">
    <style>
        :root {
            --navy: #12304a;
            --destaque: #c0504d;
            --borda: #dce4ec;
            --cinza-label: #f3f6f9;
        }
        body {
            background: #eef1f5;
            font-family: Inter, ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif;
            font-size: 13px;
            color: #17212b;
        }

        .po-sheet {
            max-width: 900px;
            margin: 16px auto 40px;
            background: #fff;
            border: 1px solid var(--borda);
            box-shadow: 0 6px 20px rgba(18,48,74,.10);
        }

        .po-header {
            background: var(--navy);
            color: #fff;
            text-align: center;
            padding: 10px 16px;
            font-size: 1.05rem;
            font-weight: 700;
        }
        .po-header .numero {
            color: #ff9b7a;
            font-weight: 750;
        }
        .po-header input {
            background: transparent;
            border: 1px solid #4a6178;
            border-radius: 3px;
            color: #ff9b7a;
            font-weight: 750;
            text-align: center;
            width: 220px;
            font-size: .95rem;
        }
        .po-header input::placeholder { color: #ffd0bd; }
        .po-header select {
            background: var(--navy);
            border: 1px solid #4a6178;
            color: #ff9b7a;
            font-weight: 750;
            text-align: center;
            text-align-last: center;
            max-width: 260px;
            font-size: .95rem;
            padding: 2px 6px;
            border-radius: 3px;
        }
        .po-header select option { color: #17212b; background: #fff; }

        .po-secao-titulo {
            font-weight: 750;
            padding: 8px 16px 2px;
            font-size: .95rem;
        }

        table.po-info { width: 100%; border-collapse: collapse; padding: 0 16px; table-layout: fixed; }
        table.po-info td { padding: 1px 6px; vertical-align: top; font-size: .85rem; overflow: hidden; }
        table.po-info td.lbl { font-weight: 700; font-size: .78rem; color: #3c4c5c; width: 90px; white-space: nowrap; }
        table.po-info td.lbl-2 { font-weight: 700; font-size: .78rem; color: #3c4c5c; width: 70px; white-space: nowrap; }
        table.po-info input {
            border: none;
            border-bottom: 1px solid transparent;
            background: transparent;
            width: 100%;
            padding: 1px 2px;
            font-size: .85rem;
            box-sizing: border-box;
        }
        table.po-info input:focus {
            outline: none;
            border-bottom: 1px solid var(--navy);
            background: #f7faff;
        }
        .po-info-wrap { padding: 4px 16px 10px; }
        table.po-outer { width: 100%; border-collapse: collapse; table-layout: fixed; }
        table.po-outer td { vertical-align: top; padding: 0; overflow: hidden; }
        table.po-outer td.po-logo-cell { width: 130px; text-align: right; padding-right: 4px; }
        .po-logo-cell img { max-height: 55px; }

        .po-material-titulo {
            text-align: center;
            font-weight: 750;
            background: var(--cinza-label);
            border-top: 1px solid var(--borda);
            border-bottom: 1px solid var(--borda);
            padding: 6px;
            font-size: .9rem;
        }
        .po-material-titulo { position: relative; }
        .po-formato-intl {
            position: absolute; right: 12px; top: 50%; transform: translateY(-50%);
            font-weight: 600; font-size: .75rem; color: #3c4c5c;
            display: flex; align-items: center; gap: 5px; cursor: pointer; margin: 0;
        }
        .po-formato-intl input { cursor: pointer; }
        .po-release { left: 12px; right: auto; }
        /* Modo Release: troca Net Price/Total por Pick up / Order / Status */
        table.po-tabela .col-release { display: none; }
        table.po-tabela.modo-release .col-release { display: table-cell; }
        table.po-tabela.modo-release .col-normal { display: none; }
        /* Os rótulos trocados dentro do cabeçalho (ETA at YAPP, QTY) são <span>:
           ficam "inline" pra não virar célula de tabela e sair do centro. */
        table.po-tabela.modo-release th span.col-release { display: inline; }
        /* Conteúdo centralizado embaixo do cabeçalho (Detail e Release, tela e PDF) */
        table.po-tabela tbody td,
        table.po-tabela tbody td input { text-align: center !important; }
        /* Description: texto alinhado à esquerda (o cabeçalho continua centralizado) */
        table.po-tabela tbody td.f-desc,
        table.po-tabela tbody td.f-desc input { text-align: left !important; }
        table.po-tabela tbody td.f-desc { padding-left: 20px; }
        table.po-tabela th.w-part { width: 12%; }
        table.po-tabela th.w-desc { width: 23%; }
        table.po-tabela th.w-data { width: 13%; }
        table.po-tabela th.w-unm { width: 6%; }
        table.po-tabela th.w-qtd { width: 10%; }
        table.po-tabela th.w-preco { width: 12%; }
        table.po-tabela.modo-release th.w-desc { width: 18%; }
        table.po-tabela th.w-week, table.po-tabela th.w-un { width: 6%; }
        table.po-tabela.modo-release th.w-data { width: 11%; }
        table.po-tabela th.w-order { width: 12%; }
        table.po-tabela th.w-status { width: 7%; }
        .status-f { color: #1f5fbf; font-weight: 750; }   /* F = azul */
        .status-p { color: #f4a259; font-weight: 750; }   /* P = laranja claro */
        /* DELAYED = Pick up (ou ETA) já passou: célula inteira em vermelho */
        table.po-tabela td.status-delayed { background: #dc3545 !important; color: #fff !important; font-weight: 800; font-size: .7rem; white-space: nowrap; letter-spacing: .02em; }
        .modo-release-sem-preco { display: none !important; }
        table.po-tabela { width: 100%; border-collapse: collapse; font-size: .8rem; table-layout: fixed; }
        table.po-tabela th {
            background: var(--cinza-label);
            padding: 6px 8px;
            font-size: .72rem;
            text-transform: uppercase;
            letter-spacing: .03em;
            border-bottom: 1px solid var(--borda);
            text-align: center;
        }
        table.po-tabela td { padding: 4px 8px; border-bottom: 1px solid #eef1f5; vertical-align: middle; }
        table.po-tabela tbody tr:nth-child(even) { background: #f9fbfd; }
        table.po-tabela input {
            border: none;
            background: transparent;
            width: 100%;
            padding: 2px 3px;
            font-size: .8rem;
        }
        table.po-tabela input:focus { outline: none; background: #f0f6ff; }
        table.po-tabela .num { text-align: right; }
        table.po-tabela .num input { text-align: right; }
        table.po-tabela .center { text-align: center; }
        table.po-tabela .center input { text-align: center; }
        table.po-tabela .col-idx { width: 28px; text-align: center; color: #66788a; }
        table.po-tabela .col-acao { width: 34px; text-align: center; }
        table.po-tabela .btn-remover-linha {
            border: none; background: none; color: #c53535; font-size: .95rem; cursor: pointer; line-height: 1;
        }
        /* Células puxadas da Programação (Part Number, Description, Quantity)
           — mostram texto simples e só entram em modo de edição com DUPLO
           clique, pra evitar alteração sem querer ao rolar a tela (mesmo
           padrão usado na Commercial Invoice). */
        table.po-tabela .celula-pull {
            cursor: cell;
            min-height: 20px;
        }
        table.po-tabela .celula-pull:hover {
            background: #eef4fb;
            box-shadow: inset 0 0 0 1px #b9d3ef;
        }
        table.po-tabela .celula-pull input {
            width: 100%;
        }

        .po-pagamento-titulo {
            text-align: center;
            font-weight: 750;
            background: var(--navy);
            color: #fff;
            padding: 6px;
            font-size: .9rem;
        }
        table.po-totais { width: 100%; border-collapse: collapse; padding: 10px 16px; }
        table.po-totais td { padding: 2px 8px; vertical-align: top; }
        .po-totais-linha { display: table; width: 100%; table-layout: fixed; margin-bottom: 2px; }
        .po-totais-linha .lado-a, .po-totais-linha .lado-b { display: table-cell; vertical-align: middle; }
        .po-totais-linha .lado-a { width: 55%; text-align: right; font-weight: 700; font-size: .78rem; color: #3c4c5c; padding-right: 6px; }
        .po-totais-linha input {
            border: none; border-bottom: 1px solid transparent; background: transparent;
            text-align: right; font-size: .85rem; padding: 1px 2px; width: 100%;
        }
        .po-totais-linha input:focus { outline: none; border-bottom: 1px solid var(--navy); background: #f7faff; }
        .po-total-final .lado-a { font-weight: 750; font-size: .95rem; }
        .po-total-final input { font-weight: 750; font-size: 1rem; }

        table.po-rodape { width: 100%; border-collapse: collapse; border-top: 1px solid var(--borda); }
        table.po-rodape td { padding: 10px 16px; vertical-align: top; width: 50%; }
        table.po-rodape td:first-child { border-right: 1px solid var(--borda); }
        .po-rodape-linha { display: table; width: 100%; table-layout: fixed; margin-bottom: 4px; }
        .po-rodape-linha .lado-a { display: table-cell; width: 90px; font-weight: 700; font-size: .78rem; color: #3c4c5c; vertical-align: middle; }
        .po-rodape-linha .lado-b { display: table-cell; vertical-align: middle; }
        .po-rodape-linha input {
            border: none; border-bottom: 1px solid transparent; background: transparent; width: 100%; font-size: .82rem; padding: 1px 2px;
        }
        .po-rodape-linha input:focus { outline: none; border-bottom: 1px solid var(--navy); background: #f7faff; }
        .rodape-textarea {
            border: none; border-bottom: 1px solid transparent; background: transparent; width: 100%;
            font-size: .82rem; padding: 1px 2px; font-family: inherit; resize: vertical; line-height: 1.3;
        }
        .rodape-textarea:focus { outline: none; border-bottom: 1px solid var(--navy); background: #f7faff; }
        .po-invoice-titulo { text-align: center; font-weight: 700; font-size: .82rem; margin-bottom: 6px; }
        .po-invoice-texto { text-align: center; }
        .po-invoice-texto textarea { text-align: center; color: var(--destaque); font-weight: 700; width: 100%; padding: 8px 10px; font-size: .85rem; resize: vertical; font-family: inherit; }

        .po-assinatura { text-align: center; padding: 40px 16px 24px; }
        .po-assinatura input {
            border: none; border-top: 1px solid #333; background: transparent; text-align: center;
            width: 260px; padding-top: 4px; font-size: .85rem;
        }
        .po-assinatura input:focus { outline: none; background: #f7faff; }

        .po-assinatura-img { display: block; max-height: 60px; margin: 0 auto 6px; }
        .po-assinatura-upload-wrap { text-align: center; margin-bottom: 6px; }
        .po-assinatura-upload-wrap label { font-size: .78rem; color: #3c4c5c; cursor: pointer; }

        .btn-add-linha { font-size: .78rem; }

        /* Linha "Supplier + código SAP": fica dentro da mesma tabela dos dados
           do fornecedor, então o código começa exatamente na mesma coluna do
           nome da empresa (alinhado com a 1ª letra do Company). */
        table.po-info td.sup-titulo { font-weight: 750; font-size: .95rem; color: #17212b; padding-left: 0; padding-bottom: 4px; vertical-align: middle; }
        table.po-info input.sup-ref { color: #1f5fbf; font-weight: 700; font-size: .95rem; width: 220px; }
        .sup-status { font-size: .72rem; color: #8a96a3; margin-left: 8px; }

        @media print {
            * { -webkit-print-color-adjust: exact; print-color-adjust: exact; color-adjust: exact; }
            body { background: #fff; }
            .no-print { display: none !important; }
            .linha-vazia-print { display: none !important; }
            .po-sheet { box-shadow: none; border: none; margin: 0; max-width: 100%; }
            table.po-tabela .col-acao { display: none; }
            table.po-tabela .col-acao-largura { display: none; }
            /* menos respiro nas células no PDF pra data (dd/mm/aaaa) caber inteira */
            table.po-tabela td { padding: 4px 4px; }
            table.po-tabela input { padding: 2px 0; }
            input { color: #000 !important; }
            .rodape-textarea { color: #000 !important; }
            .po-header input, .po-header select { color: var(--destaque) !important; border: none !important; }
            .po-invoice-texto textarea { color: var(--destaque) !important; }
            table.po-info input.sup-ref { color: #1f5fbf !important; }
            table.po-info input.sup-ref::-webkit-calendar-picker-indicator { display: none !important; }
            /* Texto de exemplo (placeholder) nunca sai no PDF: campo vazio = em branco */
            input::placeholder, textarea::placeholder { color: transparent !important; opacity: 0 !important; }
        }
    </style>
</head>
<body>
    <header class="topbar no-print">
        <div class="container-fluid dashboard-container d-flex flex-wrap align-items-center justify-content-between gap-3">
            <div>
                <span class="eyebrow">Supply Chain • Compras</span>
                <h1>Pedido de Compra</h1>
                <p class="mb-0">Preencha os dados e gere o PDF direto pelo navegador</p>
            </div>
            <nav class="d-flex flex-wrap gap-2" aria-label="Ações do sistema">
                <a class="btn btn-outline-light btn-sm" href="index.php">🏠 Dashboard</a>
                <a class="btn btn-outline-light btn-sm" href="estoque.php">Estoque</a>
                <a class="btn btn-outline-light btn-sm" href="edi.php">EDI</a>
                <a class="btn btn-outline-light btn-sm" href="bomnova.php">BOM</a>
                <a class="btn btn-outline-light btn-sm" href="programacao.php">Programação</a>
                <a class="btn btn-outline-light btn-sm" href="parametros_compra.php">Parâmetros</a>
                <a class="btn btn-outline-light btn-sm" href="evolucao_geral.php">Evolução geral</a>
                <a class="btn btn-outline-light btn-sm" href="planejamento_compras.php">Planejamento de compras</a>
                <a class="btn btn-light btn-sm" href="pedido_compra.php">📄 Pedido de Compra</a>
                <a class="btn btn-outline-light btn-sm" href="excesso.php">📦 Controle</a>
                <button type="button" class="btn btn-warning btn-sm" onclick="window.print()">⬇️ Baixar PDF</button>
            </nav>
        </div>
    </header>

    <div class="po-sheet" id="po-sheet">
        <div class="po-header">
            Purchase Order:
            <input type="text" id="select_processo" list="lista-pos" autocomplete="off" placeholder="Digite a PO..." onchange="carregarProcessoProgramacao()">
            <datalist id="lista-pos">
                <?php foreach ($processosProgramacao as $p): ?><option value="<?php echo htmlspecialchars($p); ?>"><?php endforeach; ?>
            </datalist>
            <small id="po_aviso" class="no-print" style="display:block; font-size:.72rem; font-weight:400; color:#cfe0f1;"></small>
        </div>

        <div class="po-secao-titulo">Customer</div>
        <div class="po-info-wrap">
            <table class="po-outer">
                <tr>
                    <td>
                        <table class="po-info">
                            <tr class="no-print">
                                <td class="lbl">Filial</td>
                                <td colspan="3">
                                    <select id="filial_selecionada" class="form-select form-select-sm" onchange="aplicarFilial()">
                                        <option value="">Selecione...</option>
                                        <?php foreach ($filiais as $f): ?>
                                            <option value="<?php echo (int) $f['id']; ?>"><?php echo htmlspecialchars($f['nome']); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </td>
                            </tr>
                            <tr><td class="lbl">Company</td><td colspan="3"><input type="text" id="cli_company" placeholder="Selecione a filial acima"></td></tr>
                            <tr><td class="lbl">TAX ID</td><td colspan="3"><input type="text" id="cli_taxid" placeholder="00.000.000/0000-00"></td></tr>
                            <tr><td class="lbl">Adress</td><td colspan="3"><input type="text" id="cli_adress" placeholder="Endereço"></td></tr>
                            <tr><td class="lbl">Zip Code</td><td colspan="3"><input type="text" id="cli_zip" placeholder="00.000-000"></td></tr>
                        </table>
                    </td>
                    <td class="po-logo-cell">
                        <img src="assets/logo_yapp.jpeg" alt="Logo" onerror="this.style.display='none'">
                    </td>
                </tr>
            </table>
            <table class="po-info">
                <tr class="no-print">
                    <td class="lbl">Comprador</td>
                    <td colspan="3">
                        <select id="comprador_selecionado" class="form-select form-select-sm" onchange="aplicarComprador()">
                            <option value="">Selecione...</option>
                            <option value="thailis">Thailis Domingues</option>
                            <option value="emanoele">Emanoele Costa</option>
                            <option value="maria">Maria Lima</option>
                            <option value="ana">Ana Borges</option>
                            <option value="jenifer">Jenifer Jeronimo</option>
                        </select>
                    </td>
                </tr>
                <tr>
                    <td class="lbl">Buyer</td><td><input type="text" id="cli_buyer" placeholder="Nome do comprador" oninput="document.getElementById('assinatura_nome').value = this.value"></td>
                    <td class="lbl-2">Phone</td><td><input type="text" id="cli_phone" placeholder="+55 00 00000-0000"></td>
                </tr>
                <tr>
                    <td class="lbl">Email</td><td colspan="3"><input type="text" id="cli_email" placeholder="email@yapp.com"></td>
                </tr>
            </table>
        </div>

        <div class="po-info-wrap" style="padding-top:8px;">
            <table class="po-info">
                <tr>
                    <td class="lbl sup-titulo">Supplier</td>
                    <td colspan="3">
                        <input type="text" id="sup_ref" class="sup-ref" list="lista-fornecedores" autocomplete="off" placeholder="Código SAP do fornecedor" oninput="aplicarFornecedor()" onchange="aplicarFornecedor()">
                        <span id="sup_status" class="sup-status no-print"></span>
                        <datalist id="lista-fornecedores">
                            <?php foreach ($fornecedores as $forn): ?>
                                <option value="<?php echo htmlspecialchars($forn['sap']); ?>"><?php echo htmlspecialchars((string) $forn['company']); ?></option>
                            <?php endforeach; ?>
                        </datalist>
                    </td>
                </tr>
                <tr><td class="lbl">Company</td><td colspan="3"><input type="text" id="sup_company" placeholder="Razão social do fornecedor"></td></tr>
                <tr><td class="lbl">TAX ID</td><td colspan="3"><input type="text" id="sup_taxid" placeholder="00.000.000/0000-00"></td></tr>
                <tr><td class="lbl">Adress</td><td colspan="3"><input type="text" id="sup_adress" placeholder="Endereço"></td></tr>
                <tr><td class="lbl">Zip Code</td><td colspan="3"><input type="text" id="sup_zip" placeholder="00.000-000"></td></tr>
            </table>
            <table class="po-info">
                <tr>
                    <td class="lbl">Commercial</td><td><input type="text" id="sup_contato" placeholder="Nome do contato comercial"></td>
                    <td class="lbl-2">Phone</td><td><input type="text" id="sup_phone" placeholder="+55 00 00000-0000"></td>
                </tr>
                <tr>
                    <td class="lbl">Email</td><td colspan="3"><input type="text" id="sup_email" placeholder="email@fornecedor.com"></td>
                </tr>
            </table>
        </div>

        <div class="po-material-titulo">
            <label class="po-formato-intl po-release no-print" title="Release: troca Net Price/Total por Pick up (ETA − Transit Time − 10 dias), Week, UN, Order e Status (F = firmado: já começou a produzir — ETA − Transit Time − Lead Time, igual à Programação / P = pode alterar / DELAYED = data retroativa)">
                <input type="checkbox" id="modo_release" onchange="alternarRelease()">
                Release
            </label>
            <span id="titulo_material">Material Detail</span>
            <label class="po-formato-intl no-print" title="Desmarcado: 1.000,00 e 05/10/2026 — Marcado: 1,000.00 e 10/05/2026">
                <input type="checkbox" id="formato_internacional" onchange="alternarFormatoInternacional()">
                Formato internacional
            </label>
        </div>
        <table class="po-tabela" id="tabela-itens">
            <thead>
                <tr>
                    <th class="col-idx">#</th>
                    <th class="w-part">Part Number</th>
                    <th class="w-desc">Description</th>
                    <th class="w-data col-release">Pick up</th>
                    <th class="w-data"><span class="col-normal">ETA</span><span class="col-release">ETA at YAPP</span></th>
                    <th class="w-unm col-normal">UnM</th>
                    <th class="w-week col-release" title="Semana (ISO) da ETA — ex.: 05/01/2027 = 01">Week</th>
                    <th class="w-qtd"><span class="col-normal">Quantity</span><span class="col-release">QTY</span></th>
                    <th class="w-un col-release" title="Unidade de medida (da BOM)">UN</th>
                    <th class="w-preco col-normal">Net Price</th>
                    <th class="w-preco col-normal">Total</th>
                    <th class="w-order col-release">Order</th>
                    <th class="w-status col-release" title="F = firmado: já começou a produzir (ETA − Transit Time − Lead Time, igual à Programação) · P = pode alterar · DELAYED = Pick up (ou ETA) já passou">Status</th>
                    <th class="col-acao no-print"></th>
                </tr>
            </thead>
            <tbody id="corpo-itens"></tbody>
        </table>
        <div class="p-2 no-print">
            <button type="button" class="btn btn-outline-secondary btn-add-linha" onclick="adicionarLinha()">➕ Adicionar linha</button>
        </div>

        <div class="po-pagamento-titulo">Payment and Freight information</div>
        <table class="po-totais">
            <tr>
                <td style="width:50%">
                    <div class="po-totais-linha"><span class="lado-a">ICMS</span><span class="lado-b"><input type="text" id="tax_icms" value="18%" oninput="recalcularTotal()"></span></div>
                    <div class="po-totais-linha"><span class="lado-a">PIS</span><span class="lado-b"><input type="text" id="tax_pis" value="1,65%" oninput="recalcularTotal()"></span></div>
                    <div class="po-totais-linha"><span class="lado-a">COFINS</span><span class="lado-b"><input type="text" id="tax_cofins" value="7,60%" oninput="recalcularTotal()"></span></div>
                    <div class="po-totais-linha"><span class="lado-a">IPI</span><span class="lado-b"><input type="text" id="tax_ipi" value="0%" oninput="recalcularTotal()"></span></div>
                </td>
                <td style="width:50%">
                    <div class="po-totais-linha"><span class="lado-a">Currency:</span><span class="lado-b"><input type="text" id="moeda" value="R$"></span></div>
                    <div class="po-totais-linha"><span class="lado-a">Net:</span><span class="lado-b"><input type="text" id="valor_net" readonly></span></div>
                    <div class="po-totais-linha"><span class="lado-a">Advanced Cash:</span><span class="lado-b"><input type="text" id="valor_adiantamento" value="0,00" oninput="recalcularTotal()"></span></div>
                    <div class="po-totais-linha"><span class="lado-a">Taxes <small style="font-weight:400;">(ICMS+PIS+COFINS+IPI)</small>:</span><span class="lado-b"><input type="text" id="valor_taxes" readonly></span></div>
                    <div class="po-totais-linha"><span class="lado-a">Frete:</span><span class="lado-b"><input type="text" id="valor_frete" value="0,00" oninput="recalcularTotal()"></span></div>
                    <div class="po-totais-linha po-total-final"><span class="lado-a">Total:</span><span class="lado-b"><input type="text" id="valor_total" readonly></span></div>
                </td>
            </tr>
        </table>

        <table class="po-rodape">
            <tr>
                <td>
                    <div class="po-rodape-linha"><span class="lado-a">Payment:</span><span class="lado-b"><input type="text" id="rodape_payment" value="28 DDL"></span></div>
                    <div class="po-rodape-linha"><span class="lado-a">Incoterms:</span><span class="lado-b"><input type="text" id="rodape_incoterms" value="CIF"></span></div>
                    <div class="po-rodape-linha"><span class="lado-a">Delivery at:</span><span class="lado-b"><textarea id="rodape_delivery1" rows="2" class="rodape-textarea" placeholder="Selecione a filial acima"></textarea></span></div>
                    <div class="po-rodape-linha"><span class="lado-a"></span><span class="lado-b"><input type="text" id="rodape_delivery2" placeholder="00.000-000"></span></div>
                </td>
                <td>
                    <div class="po-invoice-titulo">Commercial Invoice must contain:</div>
                    <div class="po-invoice-texto">
                        <textarea id="rodape_invoice" rows="3" placeholder="PO 0000000000 PROJETO"></textarea>
                    </div>
                </td>
            </tr>
        </table>

        <div class="po-assinatura">
            <div class="po-assinatura-upload-wrap no-print">
                <label for="assinatura_upload">📎 Importar assinatura (JPG/PNG)</label>
                <input type="file" id="assinatura_upload" accept="image/jpeg,image/png" onchange="importarAssinatura(event)" style="display:block; margin:2px auto 0;">
            </div>
            <img id="assinatura_img" class="po-assinatura-img" alt="Assinatura" style="display:none;">
            <input type="text" id="assinatura_nome" placeholder="Nome do responsável">
        </div>
    </div>

    <script>
        // Antes de imprimir/exportar o PDF, esconde linhas de material que
        // ficaram em branco (sem Part Number nem Description preenchidos) —
        // linhas adicionadas mas não usadas não devem aparecer no documento
        // final. Depois de imprimir, volta tudo ao normal pra continuar editando.
        // Reforço pro PDF: além do CSS de impressão, tira o texto de exemplo
        // (placeholder) de TODOS os campos antes de imprimir e devolve depois.
        // Assim campo vazio sai em branco mesmo em navegador que ignore o CSS.
        window.addEventListener('beforeprint', () => {
            document.querySelectorAll('input[placeholder], textarea[placeholder]').forEach((campo) => {
                campo.dataset.placeholderOriginal = campo.getAttribute('placeholder');
                campo.setAttribute('placeholder', '');
            });
        });
        window.addEventListener('afterprint', () => {
            document.querySelectorAll('[data-placeholder-original]').forEach((campo) => {
                campo.setAttribute('placeholder', campo.dataset.placeholderOriginal);
                delete campo.dataset.placeholderOriginal;
            });
        });

        window.addEventListener('beforeprint', () => {
            let numeroVisivel = 0;
            document.querySelectorAll('#corpo-itens tr').forEach((linha) => {
                const part = (linha.querySelector('.f-part')?.dataset.valor ?? '').trim();
                const desc = (linha.querySelector('.f-desc')?.dataset.valor ?? '').trim();
                const vazia = part === '' && desc === '';
                linha.classList.toggle('linha-vazia-print', vazia);

                const celIdx = linha.querySelector('.col-idx');
                if (celIdx) {
                    celIdx.dataset.numeroOriginal = celIdx.textContent;
                    if (!vazia) {
                        numeroVisivel++;
                        celIdx.textContent = numeroVisivel;
                    }
                }
            });
        });
        window.addEventListener('afterprint', () => {
            document.querySelectorAll('#corpo-itens tr').forEach((linha) => {
                linha.classList.remove('linha-vazia-print');
                const celIdx = linha.querySelector('.col-idx');
                if (celIdx && celIdx.dataset.numeroOriginal) {
                    celIdx.textContent = celIdx.dataset.numeroOriginal;
                    delete celIdx.dataset.numeroOriginal;
                }
            });
        });

        let contadorLinhas = 0;
        const POS_PROGRAMACAO = <?php
            $mapaPos = [];
            foreach ($processosProgramacao as $p) { $mapaPos[mb_strtoupper(trim((string) $p), 'UTF-8')] = trim((string) $p); }
            echo json_encode($mapaPos ?: new stdClass(), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
        ?>;

        const filiaisMap = <?php echo json_encode(array_column($filiais, null, 'id'), JSON_HEX_APOS | JSON_HEX_QUOT); ?>;

        function aplicarFilial() {
            const id = document.getElementById('filial_selecionada').value;
            const filial = filiaisMap[id];
            if (!filial) return;
            document.getElementById('cli_company').value = filial.razao_social;
            document.getElementById('cli_taxid').value = filial.cnpj;
            document.getElementById('cli_adress').value = filial.endereco;
            document.getElementById('cli_zip').value = filial.cep;
            document.getElementById('cli_buyer').value = filial.responsavel;
            document.getElementById('assinatura_nome').value = filial.responsavel;
            document.getElementById('cli_email').value = filial.email;
            document.getElementById('cli_phone').value = filial.telefone || '';
            document.getElementById('rodape_delivery1').value = filial.nome + ' - ' + filial.endereco;
            document.getElementById('rodape_delivery2').value = filial.cep;
            // Comprador escolhido no dropdown tem prioridade sobre o responsável da filial
            aplicarComprador();
        }

        // Compradores: preenchem Buyer, Email, Phone e o nome da assinatura
        const compradoresMap = {
            thailis: { nome: 'Thailis Domingues', email: 'thailisdomingues.br@yapp.com', phone: '+55 19 99946-2526' },
            emanoele: { nome: 'Emanoele Costa', email: 'emanoelecosta.br@yapp.com', phone: '+55 11 96496-8608' },
            maria: { nome: 'Maria Lima', email: 'marialima.br@yapp.com', phone: '+55 51 9325-7300' },
            ana: { nome: 'Ana Borges', email: 'anaborges.br@yapp.com', phone: '+55 51 99594-0159' },
            jenifer: { nome: 'Jenifer Jeronimo', email: 'jenifersoares.br@yapp.com', phone: '+55 51 99531-7342' },
        };

        function aplicarComprador() {
            const c = compradoresMap[document.getElementById('comprador_selecionado').value];
            if (!c) return;
            document.getElementById('cli_buyer').value = c.nome;
            document.getElementById('cli_email').value = c.email;
            document.getElementById('cli_phone').value = c.phone;
            document.getElementById('assinatura_nome').value = c.nome;
        }

        // Fornecedores indexados pelo código SAP (coluna "SAP" da planilha).
        const fornecedoresMap = <?php echo json_encode(array_column($fornecedores, null, 'sap'), JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP); ?>;

        // Percentual vindo do banco (ex.: 12 / 8.8 / 3.25) → "12%", "8,8%", "3,25%"
        // respeitando o formato nacional/internacional da tela.
        function formatarPercentualFornecedor(valor) {
            if (valor === null || valor === undefined || valor === '') return null;
            const n = parseFloat(valor);
            if (isNaN(n)) return null;
            const texto = String(Number(n.toFixed(4)));
            const decimais = texto.includes('.') ? texto.split('.')[1].length : 0;
            return formatarNumeroPo(n, decimais, formatoInternacional) + '%';
        }

        // Ao digitar o código SAP no campo do Supplier: se existir no cadastro,
        // preenche todos os dados do fornecedor. Se não existir, não apaga nada
        // (dá pra continuar digitando os dados na mão).
        function aplicarFornecedor() {
            const codigo = document.getElementById('sup_ref').value.trim();
            const status = document.getElementById('sup_status');
            const f = fornecedoresMap[codigo];
            if (!f) {
                status.textContent = codigo === '' ? '' : 'código não cadastrado';
                return;
            }
            status.textContent = '';
            const preencher = (id, valor) => { if (valor !== null && valor !== undefined) document.getElementById(id).value = valor; };
            preencher('sup_company', f.company || '');
            preencher('sup_taxid', f.tax_id || '');
            preencher('sup_adress', f.endereco || '');
            preencher('sup_zip', f.cep || '');
            preencher('sup_contato', f.comercial || '');
            preencher('sup_phone', f.telefone || '');
            preencher('sup_email', f.email || '');
            if (f.pagamento) preencher('rodape_payment', f.pagamento);
            if (f.incoterm) preencher('rodape_incoterms', f.incoterm);
            preencher('tax_icms', formatarPercentualFornecedor(f.icms));
            preencher('tax_ipi', formatarPercentualFornecedor(f.ipi));
            // PIS/COFINS: só se a coluna existir e estiver preenchida no cadastro (vazio = mantém o da tela)
            if (f.pis !== undefined && f.pis !== null && String(f.pis).trim() !== '') preencher('tax_pis', formatarPercentualFornecedor(f.pis));
            if (f.cofins !== undefined && f.cofins !== null && String(f.cofins).trim() !== '') preencher('tax_cofins', formatarPercentualFornecedor(f.cofins));
            recalcularTotal();
        }

        function importarAssinatura(evento) {
            const arquivo = evento.target.files[0];
            if (!arquivo) return;
            const leitor = new FileReader();
            leitor.onload = () => {
                const img = document.getElementById('assinatura_img');
                img.src = leitor.result;
                img.style.display = 'block';
            };
            leitor.readAsDataURL(arquivo);
        }

        // Formato dos números/datas da tela:
        //   nacional (padrão)      → 1.000,00  e  05/10/2026 (dd/mm/aaaa)
        //   internacional (check)  → 1,000.00  e  10/05/2026 (mm/dd/aaaa)
        // Todos os cálculos leem o texto conforme o formato ATUAL da tela.
        let formatoInternacional = false;

        function limparNumeroTexto(texto) {
            return String(texto ?? '').trim().replace(/\s/g, '').replace('%', '');
        }

        function parseNumeroPo(texto, internacional) {
            let t = limparNumeroTexto(texto);
            if (!t) return 0;
            if (internacional) {
                t = t.replace(/,/g, '');
            } else if (t.includes(',')) {
                t = t.replace(/\./g, '').replace(',', '.');
            } else if (/^-?\d{1,3}(\.\d{3})+$/.test(t)) {
                t = t.replace(/\./g, ''); // "1.000" nacional = mil
            }
            const n = parseFloat(t);
            return isNaN(n) ? 0 : n;
        }

        function contarDecimaisPo(texto, internacional) {
            const t = limparNumeroTexto(texto);
            let i = t.lastIndexOf(internacional ? '.' : ',');
            if (i < 0 && !internacional && /^-?\d+\.\d+$/.test(t) && !/^-?\d{1,3}(\.\d{3})+$/.test(t)) {
                i = t.lastIndexOf('.');
            }
            return i < 0 ? 0 : Math.min(t.length - i - 1, 6);
        }

        function formatarNumeroPo(n, decimais, internacional) {
            return n.toLocaleString(internacional ? 'en-US' : 'pt-BR', { minimumFractionDigits: decimais, maximumFractionDigits: decimais });
        }

        // Converte um texto numérico de um formato pro outro, mantendo as casas
        // decimais que ele já tinha (ex.: 0,0200 → 0.0200) e o "%" se houver.
        function converterNumeroPo(texto, deInternacional, paraInternacional) {
            if (String(texto ?? '').trim() === '') return '';
            const temPct = String(texto).includes('%');
            const n = parseNumeroPo(texto, deInternacional);
            const dec = contarDecimaisPo(texto, deInternacional);
            return formatarNumeroPo(n, dec, paraInternacional) + (temPct ? '%' : '');
        }

        // dd/mm/aaaa ⇄ mm/dd/aaaa (é só trocar as duas primeiras partes)
        function trocarDiaMesPo(texto) {
            const m = String(texto ?? '').trim().match(/^(\d{1,2})\/(\d{1,2})\/(\d{2,4})$/);
            return m ? `${m[2]}/${m[1]}/${m[3]}` : texto;
        }

        function parseNumeroBrPo(texto) {
            return parseNumeroPo(texto, formatoInternacional);
        }

        function formatarNumeroBrPo(n) {
            return formatarNumeroPo(n, 2, formatoInternacional);
        }

        function alternarFormatoInternacional() {
            const novo = document.getElementById('formato_internacional').checked;
            const antigo = formatoInternacional;
            if (novo === antigo) return;

            document.querySelectorAll('#corpo-itens tr').forEach((linha) => {
                const celQtd = linha.querySelector('.f-qtd');
                if (celQtd && !celQtd.querySelector('input')) {
                    definirValorPull(celQtd, converterNumeroPo(celQtd.dataset.valor, antigo, novo));
                }
                const preco = linha.querySelector('.f-preco');
                if (preco) preco.value = converterNumeroPo(preco.value, antigo, novo);
                const eta = linha.querySelector('.f-eta');
                if (eta) eta.value = trocarDiaMesPo(eta.value);
                const pickup = linha.querySelector('.f-pickup');
                if (pickup && !pickup.querySelector('input')) definirValorPull(pickup, trocarDiaMesPo(pickup.dataset.valor || ''));
            });
            ['tax_icms', 'tax_pis', 'tax_cofins', 'tax_ipi', 'valor_adiantamento', 'valor_frete'].forEach((id) => {
                const campo = document.getElementById(id);
                if (campo) campo.value = converterNumeroPo(campo.value, antigo, novo);
            });
            document.querySelectorAll('.f-eta').forEach((campo) => {
                campo.placeholder = novo ? 'mm/dd/yyyy' : 'dd/mm/aaaa';
            });

            formatoInternacional = novo;
            document.querySelectorAll('#corpo-itens tr').forEach((linha) => {
                recalcularLinha(Number(linha.id.replace('linha-', '')));
                recalcularRelease(Number(linha.id.replace('linha-', '')));
            });
            recalcularNet();
        }

        // Transforma uma célula em "editável por duplo clique" — mostra texto
        // simples, e só vira um <input> quando o usuário dá duplo clique. Isso
        // é só visual/local (não salva em lugar nenhum, essa tela não usa
        // banco) — serve pra corrigir um valor puxado da Programação sem
        // risco de editar sem querer (mesmo padrão da Commercial Invoice).
        function tornarPull(celula, aoSalvar) {
            celula.classList.add('celula-pull');
            celula.addEventListener('dblclick', function () {
                if (celula.querySelector('input')) return;
                const valorAtual = celula.dataset.valor || '';
                celula.textContent = '';
                const input = document.createElement('input');
                input.type = 'text';
                input.value = valorAtual;
                celula.appendChild(input);
                input.focus();
                input.select();
                let resolvido = false;
                function commit() {
                    if (resolvido) return;
                    resolvido = true;
                    const novo = input.value.trim();
                    definirValorPull(celula, novo);
                    if (aoSalvar) aoSalvar(novo);
                }
                input.addEventListener('blur', commit);
                input.addEventListener('keydown', function (e) {
                    if (e.key === 'Enter') { e.preventDefault(); input.blur(); }
                    else if (e.key === 'Escape') { e.preventDefault(); resolvido = true; definirValorPull(celula, valorAtual); }
                });
            });
        }

        function definirValorPull(celula, valor) {
            celula.dataset.valor = valor;
            // Pick up e Status ficam em branco quando vazios (sai limpo no PDF)
            celula.textContent = valor === '' ? (celula.dataset.vazio ?? '—') : valor;
        }

        function adicionarLinha(dados) {
            contadorLinhas++;
            const idx = contadorLinhas;
            const tr = document.createElement('tr');
            tr.id = 'linha-' + idx;
            tr.innerHTML = `
                <td class="col-idx">${idx}</td>
                <td class="f-part"></td>
                <td class="f-desc"></td>
                <td class="center col-release f-pickup" data-vazio=""></td>
                <td class="center"><input type="text" class="f-eta" placeholder="${formatoInternacional ? 'mm/dd/yyyy' : 'dd/mm/aaaa'}" oninput="recalcularRelease(${idx})" onchange="ordenarPorEta()"></td>
                <td class="center col-normal"><input type="text" class="f-unm" value="UN" oninput="sincronizarUn(${idx}, this.value)"></td>
                <td class="center col-release f-week" data-vazio=""></td>
                <td class="num f-qtd"></td>
                <td class="center col-release"><input type="text" class="f-un" value="UN" oninput="sincronizarUn(${idx}, this.value)"></td>
                <td class="num col-normal"><input type="text" class="f-preco" placeholder="0,00" oninput="recalcularLinha(${idx})"></td>
                <td class="num col-normal"><input type="text" class="f-total" readonly></td>
                <td class="center col-release"><input type="text" class="f-order"></td>
                <td class="center col-release f-status" data-vazio=""></td>
                <td class="col-acao no-print"><button type="button" class="btn-remover-linha" onclick="removerLinha(${idx})" title="Remover linha">✕</button></td>
            `;
            document.getElementById('corpo-itens').appendChild(tr);

            const celPart = tr.querySelector('.f-part');
            const celDesc = tr.querySelector('.f-desc');
            const celQtd = tr.querySelector('.f-qtd');

            definirValorPull(celPart, dados && dados.part ? dados.part : '');
            definirValorPull(celDesc, dados && dados.desc ? dados.desc : '');
            definirValorPull(celQtd, dados && dados.qtd ? converterNumeroPo(dados.qtd, false, formatoInternacional) : '');

            tornarPull(celPart, () => buscarDescricaoBom(idx));
            tornarPull(celDesc);
            tornarPull(celQtd, () => recalcularLinha(idx));

            // Pick up e Status: calculados, mas dá pra trocar com DUPLO CLIQUE.
            // O valor digitado fica valendo (não é recalculado depois). Apagando
            // o campo, volta pro cálculo automático.
            const celPickup = tr.querySelector('.f-pickup');
            const celStatus = tr.querySelector('.f-status');
            definirValorPull(celPickup, '');
            definirValorPull(celStatus, '');
            tornarPull(celPickup, (novo) => {
                celPickup.dataset.manual = novo === '' ? '' : '1';
                celPickup.title = novo === '' ? '' : 'Alterado manualmente (apague pra voltar ao cálculo)';
                recalcularRelease(idx);
            });
            tornarPull(celStatus, (novo) => {
                const valor = novo.toUpperCase();
                celStatus.dataset.manual = valor === '' ? '' : '1';
                definirValorPull(celStatus, valor);
                pintarStatus(celStatus);
                celStatus.title = valor === '' ? '' : 'Alterado manualmente (apague pra voltar ao cálculo)';
                recalcularRelease(idx);
            });

            if (dados && dados.um) {
                tr.querySelector('.f-unm').value = dados.um;
                tr.querySelector('.f-un').value = dados.um;
            }
            definirValorPull(tr.querySelector('.f-week'), '');
            if (dados && dados.preco) {
                tr.querySelector('.f-preco').value = converterNumeroPo(dados.preco, false, formatoInternacional);
            }
            if (dados && dados.eta) {
                tr.querySelector('.f-eta').value = formatoInternacional ? trocarDiaMesPo(dados.eta) : dados.eta;
            }
            // Parâmetros do componente pro modo Release (Pick up e Status)
            aplicarParametrosRelease(tr, dados);
            // Order = Processo da linha na Programação (ex.: Y26S3P0010)
            tr.querySelector('.f-order').value = (dados && dados.processo) ? dados.processo : '';

            if (dados) { recalcularLinha(idx); }
            recalcularRelease(idx);
        }

        // Disparado ao confirmar (duplo clique + Enter/blur) o Part Number de
        // uma linha — busca a descrição do componente na BOM. Se encontrar,
        // preenche a Description (sobrescreve, já que a BOM é a fonte
        // oficial). Se não encontrar, não faz nada — a Description continua
        // livre pra digitar na mão, não é tratado como erro.
        function buscarDescricaoBom(idx) {
            const linha = document.getElementById('linha-' + idx);
            if (!linha) return;
            const codigo = (linha.querySelector('.f-part').dataset.valor || '').trim();
            if (!codigo) return;

            fetch('pedido_compra.php?ajax=buscar_descricao&codigo=' + encodeURIComponent(codigo))
                .then(r => r.json())
                .then(dados => {
                    if (dados.descricao) {
                        definirValorPull(linha.querySelector('.f-desc'), dados.descricao);
                    }
                    if (dados.um) { sincronizarUn(idx, dados.um); }
                    aplicarParametrosRelease(linha, dados);
                    recalcularRelease(idx);
                })
                .catch(() => { /* falha de rede — deixa o campo como está, sem travar o preenchimento manual */ });
        }

        function removerLinha(idx) {
            const linha = document.getElementById('linha-' + idx);
            if (linha) linha.remove();
            renumerarLinhas();
            recalcularNet();
        }

        // ETA at YAPP: do mais antigo pro mais novo. Linhas sem ETA válida vão pro fim
        // (na ordem em que estavam). Roda ao carregar a PO e ao sair do campo ETA.
        function ordenarPorEta() {
            const corpo = document.getElementById('corpo-itens');
            const linhas = Array.from(corpo.querySelectorAll('tr'));
            const chave = (tr) => {
                const d = lerDataPo(tr.querySelector('.f-eta').value);
                return d ? d.getTime() : Infinity;
            };
            linhas
                .map((tr, i) => ({ tr, i, k: chave(tr) }))
                .sort((a, b) => (a.k - b.k) || (a.i - b.i))
                .forEach(({ tr }) => corpo.appendChild(tr));
            renumerarLinhas();
        }

        function renumerarLinhas() {
            const linhas = document.querySelectorAll('#corpo-itens tr');
            linhas.forEach((linha, i) => {
                linha.querySelector('.col-idx').textContent = i + 1;
            });
        }

        function recalcularLinha(idx) {
            const linha = document.getElementById('linha-' + idx);
            if (!linha) return;
            const qtd = parseNumeroBrPo(linha.querySelector('.f-qtd').dataset.valor);
            const preco = parseNumeroBrPo(linha.querySelector('.f-preco').value);
            linha.querySelector('.f-total').value = formatarNumeroBrPo(qtd * preco);
            recalcularNet();
        }

        // Ao escolher um Processo no dropdown do cabeçalho, busca os
        // componentes lançados nele na Programação e substitui as linhas
        // atuais por eles — Part Number, Description e Quantity vêm da
        // Programação (editáveis por duplo clique), e o Net Price já vem
        // preenchido também, mas continua sempre editável direto.
        function carregarProcessoProgramacao() {
            // PO digitada (sem diferenciar maiúscula/minúscula) → código como está na Programação.
            // PO que não está na lista fica como digitada (itens preenchidos à mão).
            const campoPo = document.getElementById('select_processo');
            const aviso = document.getElementById('po_aviso');
            const digitado = campoPo.value.trim();
            aviso.textContent = '';
            if (!digitado) return;
            const processo = POS_PROGRAMACAO[digitado.toUpperCase()];
            if (!processo) {
                document.title = 'PO_' + digitado.replace(/\s+/g, '_');
                aviso.textContent = <?php echo json_encode(componentesLiberadosCompradorBom() !== null ? 'PO não está em aberto na Programação (ou tem item de outro comprador na BOM) — preencha os itens à mão' : 'PO não está em aberto na Programação — preencha os itens à mão'); ?>;
                return;
            }
            campoPo.value = processo;

            // O nome sugerido pelo navegador ao "Baixar PDF" (window.print → Salvar
            // como PDF) vem do <title> da página — atualiza aqui pro PDF já sair com
            // o nome certo pra subir no site, sem precisar renomear na mão depois.
            document.title = 'PO_' + processo.replace(/\s+/g, '_');

            fetch('pedido_compra.php?ajax=buscar_processo_programacao&processo=' + encodeURIComponent(processo))
                .then(r => r.json())
                .then(dados => {
                    document.getElementById('corpo-itens').innerHTML = '';
                    contadorLinhas = 0;
                    if (dados.itens && dados.itens.length) {
                        dados.itens.forEach(item => adicionarLinha(item));
                        ordenarPorEta();
                        // Currency = coluna Moeda da Programação (várias moedas: todas, separadas por /)
                        const moedas = [...new Set(dados.itens.map(i => (i.moeda || '').trim().toUpperCase()).filter(Boolean))];
                        if (moedas.length) document.getElementById('moeda').value = moedas.join(' / ');
                    } else {
                        adicionarLinha();
                        alert('Essa PO não tem componentes lançados na Programação ainda.');
                    }
                })
                .catch(() => alert('Erro de conexão ao buscar os componentes dessa PO.'));
        }

        function recalcularNet() {
            let net = 0;
            document.querySelectorAll('#corpo-itens .f-total').forEach(campo => {
                net += parseNumeroBrPo(campo.value);
            });
            document.getElementById('valor_net').value = formatarNumeroBrPo(net);
            recalcularTotal();
        }

        // ICMS e PIS/COFINS são calculados "por dentro": o percentual incide sobre o
        // preço BRUTO da nota, não sobre o Net. Por isso, pra achar o preço bruto que,
        // depois de descontados esses impostos, resulta de volta no Net informado, é
        // preciso "regrossar" (dividir), não multiplicar:
        //   preçoBruto = Net ÷ (1 − PIS% − COFINS%) ÷ (1 − ICMS%)
        // O IPI é "por fora": incide sobre esse preço bruto e é somado por cima
        // (não é descontado de dentro do preço, é um valor adicional na nota).
        //   valorIpi = preçoBruto × IPI%
        // Taxes (exibido) = (preçoBruto + valorIpi) − Net.
        // Total = Net + Taxes + Frete − Advanced Cash.
        function parsePercentualPo(texto) {
            return parseNumeroBrPo(String(texto || '').replace('%', ''));
        }

        function recalcularTotal() {
            const net = parseNumeroBrPo(document.getElementById('valor_net').value);
            const icms = parsePercentualPo(document.getElementById('tax_icms').value);
            const ipi = parsePercentualPo(document.getElementById('tax_ipi').value);
            const pis = parsePercentualPo(document.getElementById('tax_pis').value);
            const cofins = parsePercentualPo(document.getElementById('tax_cofins').value);

            const fatorPisCofins = 1 - (pis + cofins) / 100;
            const precoBrutoSemIcms = fatorPisCofins > 0 ? net / fatorPisCofins : net;

            const fatorIcms = 1 - icms / 100;
            const precoBruto = fatorIcms > 0 ? precoBrutoSemIcms / fatorIcms : precoBrutoSemIcms;

            const valorIpi = precoBruto * ipi / 100;
            const taxes = (precoBruto + valorIpi) - net;
            document.getElementById('valor_taxes').value = formatarNumeroBrPo(taxes);

            const frete = parseNumeroBrPo(document.getElementById('valor_frete').value);
            const adiantamento = parseNumeroBrPo(document.getElementById('valor_adiantamento').value);
            const total = net + taxes + frete - adiantamento;
            document.getElementById('valor_total').value = formatarNumeroBrPo(total);
        }

        // ---------- Modo Release ----------
        // Pick up = ETA − Transit Time (de Parâmetros; o Lead Time não entra).
        // Status  = "F" se a ETA cair dentro do Frozen Zone contado da data do
        //           pedido (hoje + Frozen Zone dias) → congelado; senão "P".
        // Os parâmetros vêm por componente (Parâmetros de Compra). Sem parâmetro
        // cadastrado, Pick up e Status ficam em branco (dá pra digitar o Pick up).
        function aplicarParametrosRelease(linha, dados) {
            if (!linha || !dados) return;
            if (dados.lead_total !== undefined) linha.dataset.leadTotal = dados.lead_total ?? '';
            if (dados.congelamento !== undefined) linha.dataset.congelamento = dados.congelamento ?? '';
            if (dados.lead_producao !== undefined) linha.dataset.leadProducao = dados.lead_producao ?? '';
        }

        function lerDataPo(texto) {
            const m = String(texto ?? '').trim().match(/^(\d{1,2})\/(\d{1,2})\/(\d{4})$/);
            if (!m) return null;
            const dia = parseInt(formatoInternacional ? m[2] : m[1], 10);
            const mes = parseInt(formatoInternacional ? m[1] : m[2], 10);
            const d = new Date(parseInt(m[3], 10), mes - 1, dia);
            return (d.getMonth() === mes - 1 && d.getDate() === dia) ? d : null;
        }

        function escreverDataPo(d) {
            const dd = String(d.getDate()).padStart(2, '0');
            const mm = String(d.getMonth() + 1).padStart(2, '0');
            return formatoInternacional ? `${mm}/${dd}/${d.getFullYear()}` : `${dd}/${mm}/${d.getFullYear()}`;
        }

        // Pick up = ETA − Transit Time − 10 dias (folga de recebimento)
        const FOLGA_PICKUP_DIAS = 10;

        // Semana ISO (segunda a domingo; semana 1 = a que tem a 1ª quinta-feira do ano)
        function semanaIsoPo(d) {
            const t = new Date(Date.UTC(d.getFullYear(), d.getMonth(), d.getDate()));
            const diaSemana = t.getUTCDay() || 7;
            t.setUTCDate(t.getUTCDate() + 4 - diaSemana);
            const inicioAno = new Date(Date.UTC(t.getUTCFullYear(), 0, 1));
            return Math.ceil(((t - inicioAno) / 86400000 + 1) / 7);
        }

        // UN (Release) e UnM (Detail) são o mesmo valor
        function sincronizarUn(idx, valor) {
            const linha = document.getElementById('linha-' + idx);
            if (!linha) return;
            linha.querySelectorAll('.f-unm, .f-un').forEach((c) => { if (c.value !== valor) c.value = valor; });
        }

        function recalcularRelease(idx) {
            const linha = document.getElementById('linha-' + idx);
            if (!linha) return;
            const eta = lerDataPo(linha.querySelector('.f-eta').value);
            const celWeek = linha.querySelector('.f-week');
            if (celWeek) {
                definirValorPull(celWeek, eta ? String(semanaIsoPo(eta)).padStart(2, '0') : '');
                celWeek.title = eta ? 'Semana ' + semanaIsoPo(eta) + ' de ' + eta.getFullYear() : '';
            }
            const lead = linha.dataset.leadTotal !== undefined && linha.dataset.leadTotal !== '' ? parseInt(linha.dataset.leadTotal, 10) : null;
            const cong = linha.dataset.congelamento !== undefined && linha.dataset.congelamento !== '' ? parseInt(linha.dataset.congelamento, 10) : null;

            const campoPickup = linha.querySelector('.f-pickup');
            if (campoPickup.dataset.manual !== '1' && !campoPickup.querySelector('input')) {
                if (eta && !formatoInternacional) {
                    // Formato nacional (sem frete internacional): Pick up = a própria ETA at YAPP
                    definirValorPull(campoPickup, escreverDataPo(eta));
                    campoPickup.title = 'Formato nacional: Pick up = ETA at YAPP — duplo clique pra alterar';
                } else if (eta && lead !== null && !isNaN(lead)) {
                    // Formato internacional: Pick up = ETA − Transit Time − 10 dias
                    const pickup = new Date(eta);
                    pickup.setDate(pickup.getDate() - lead - FOLGA_PICKUP_DIAS);
                    definirValorPull(campoPickup, escreverDataPo(pickup));
                    campoPickup.title = 'ETA − ' + lead + ' dias (Transit Time) − ' + FOLGA_PICKUP_DIAS + ' dias — duplo clique pra alterar';
                } else {
                    definirValorPull(campoPickup, '');
                }
            }

            const celStatus = linha.querySelector('.f-status');
            if (celStatus.dataset.manual === '1' || celStatus.querySelector('input')) {
                pintarStatus(celStatus);
                return;
            }
            celStatus.classList.remove('status-f', 'status-p', 'status-delayed');
            // DELAYED: data retroativa — o Pick up (ou a ETA, se não houver Pick up) já passou
            const hojeRel = new Date(); hojeRel.setHours(0, 0, 0, 0);
            const pickupData = lerDataPo(campoPickup.dataset.valor || '');
            const dataRef = pickupData || eta;
            if (dataRef && dataRef < hojeRel) {
                definirValorPull(celStatus, 'DELAYED');
                celStatus.classList.add('status-delayed');
                celStatus.title = (pickupData ? 'Pick up ' : 'ETA ') + escreverDataPo(dataRef) + ' já passou (data retroativa)';
                return;
            }
            // Mesma regra da Programação: F (firmado) a partir do início da produção = ETA − Transit Time − Lead Time
            const leadProd = linha.dataset.leadProducao !== undefined && linha.dataset.leadProducao !== '' ? parseInt(linha.dataset.leadProducao, 10) : null;
            if (eta && leadProd !== null && !isNaN(leadProd) && lead !== null && !isNaN(lead)) {
                const hoje = new Date(); hoje.setHours(0, 0, 0, 0);
                const tt = (lead !== null && !isNaN(lead)) ? lead : 0;
                const limite = new Date(eta); limite.setDate(limite.getDate() - tt - leadProd); // começa a produzir
                const congelado = hoje >= limite;
                definirValorPull(celStatus, congelado ? 'F' : 'P');
                celStatus.classList.add(congelado ? 'status-f' : 'status-p');
                celStatus.title = (congelado ? 'Firmado' : 'Pode alterar') + ': começa a produzir em ' + escreverDataPo(limite) + ' (ETA − ' + tt + 'd Transit Time − ' + leadProd + 'd Lead Time) — mesma regra da Programação';
            } else {
                definirValorPull(celStatus, '');
                celStatus.title = 'Sem Lead Time / Transit Time cadastrado em Parâmetros ou sem ETA';
            }
        }

        // F = azul, P = laranja claro (vale também pro Status digitado à mão)
        function pintarStatus(cel) {
            cel.classList.remove('status-f', 'status-p', 'status-delayed');
            const v = (cel.dataset.valor || '').toUpperCase();
            if (v === 'F') cel.classList.add('status-f');
            if (v === 'P') cel.classList.add('status-p');
            if (v === 'DELAYED') cel.classList.add('status-delayed');
        }

        function alternarRelease() {
            const release = document.getElementById('modo_release').checked;
            document.getElementById('tabela-itens').classList.toggle('modo-release', release);
            // Release não leva preço: esconde o bloco de pagamento/totais
            document.querySelectorAll('.po-pagamento-titulo, table.po-totais').forEach((el) => el.classList.toggle('modo-release-sem-preco', release));
            document.getElementById('titulo_material').textContent = release ? 'Material Release' : 'Material Detail';
            document.querySelectorAll('#corpo-itens tr').forEach((linha) => recalcularRelease(Number(linha.id.replace('linha-', ''))));
        }

        // Começa com 3 linhas em branco, prontas pra preencher
        adicionarLinha();
        adicionarLinha();
        adicionarLinha();
        recalcularNet();
    </script>
</body>
</html>
