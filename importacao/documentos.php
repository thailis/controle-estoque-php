<?php
// importacao/documentos.php
// Commercial Invoice + Packing List na MESMA janela (lado a lado ou um embaixo
// do outro). Cada documento continua sendo a sua própria tela
// (commercial_invoice.php / packing_list.php), carregada num quadro (iframe);
// esta página só junta as duas e SINCRONIZA o que é comum entre elas:
//   - Processo escolhido (carrega os itens nos dois)
//   - Filial (Supplier) escolhida
//   - Exporter, Importer, Currency, Freight/Insurance, Payment Terms, Freight
//     Forwarder, Pick Up, Incoterms, Additional Information, Remarks, Cargo
//     summary (Volume, CBM, Dimensions) e assinatura (nome/depto/data)
//   - Net/Gross Weight calculados no Packing List vão pro Cargo summary da Invoice
// Nada é salvo no banco (igual às telas originais).
require_once 'conexao.php';
require_once __DIR__ . '/auth_importacao.php'; // exige login (o mesmo do MRP)
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Commercial Invoice + Packing List</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="assets/dashboard.css" rel="stylesheet">
    <style>
        html, body { height: 100%; }
        body { background: #eef1f5; display: flex; flex-direction: column; }
        .topbar { padding-top: 10px; padding-bottom: 10px; }
        .topbar h1 { font-size: 1.35rem; margin: 0; }
        .barra-docs {
            display: flex; flex-wrap: wrap; align-items: center; gap: 8px;
            padding: 8px 16px; background: #fff; border-bottom: 1px solid #dce4ec;
            font-size: .85rem;
        }
        .barra-docs .form-select, .barra-docs .form-control { width: auto; min-height: auto; }
        .barra-docs .sep { width: 1px; height: 24px; background: #dce4ec; margin: 0 4px; }
        .quadros { flex: 1; display: flex; gap: 8px; padding: 8px; min-height: 0; }
        .quadros.empilhado { flex-direction: column; }
        .quadro { flex: 1; display: flex; flex-direction: column; min-width: 0; min-height: 0;
                  background: #fff; border: 1px solid #dce4ec; border-radius: 6px; overflow: hidden; }
        .quadro-titulo { padding: 4px 10px; font-weight: 700; font-size: .8rem; background: #12304a; color: #fff;
                         display: flex; justify-content: space-between; align-items: center; }
        .quadro-titulo a { color: #cfe0f1; font-weight: 400; font-size: .75rem; }
        .quadro iframe { flex: 1; width: 100%; border: 0; min-height: 0; }
        .quadros.empilhado .quadro { min-height: 85vh; }
        .quadros.empilhado { overflow-y: auto; }
    </style>
</head>
<body>
    <header class="topbar">
        <div class="container-fluid d-flex flex-wrap align-items-center justify-content-between gap-3">
            <div>
                <span class="eyebrow">Controle de Importação • Documentos</span>
                <h1>CI / PL — Commercial Invoice + Packing List</h1>
            </div>
            <nav class="d-flex flex-wrap gap-2" aria-label="Ações do sistema">
                <a class="btn btn-outline-light btn-sm" href="follow.php">Follow</a>
                <a class="btn btn-outline-light btn-sm" href="processos.php">Processos</a>
                <a class="btn btn-outline-light btn-sm" href="pagamento.php">Pagamento</a>
                <a class="btn btn-outline-light btn-sm" href="confirmar_entrega.php">Confirmar entrega</a>
                <a class="btn btn-outline-light btn-sm" href="comparativos.php">Comparativos</a>
                <a class="btn btn-light btn-sm" href="documentos.php">📄 CI / PL</a>
                <a class="btn btn-outline-light btn-sm" href="release.php">🚚 Release</a>
                <a class="btn btn-outline-light btn-sm" href="parametros_importacao.php">⚙️ Parâmetros</a>
            </nav>
        </div>
    </header>

    <div class="barra-docs">
        <label class="fw-bold">Layout:</label>
        <select id="layout" class="form-select form-select-sm" onchange="aplicarLayout()">
            <option value="lado">Lado a lado</option>
            <option value="empilhado">Um embaixo do outro</option>
        </select>
        <label class="fw-bold ms-2">Zoom:</label>
        <select id="zoom" class="form-select form-select-sm" onchange="aplicarZoom()">
            <option value="0.7">70%</option>
            <option value="0.8" selected>80%</option>
            <option value="0.9">90%</option>
            <option value="1">100%</option>
        </select>
        <span class="sep"></span>
        <label class="form-check-label d-flex align-items-center gap-1">
            <input type="checkbox" id="sincronizar" class="form-check-input mt-0" checked>
            Sincronizar campos comuns
        </label>
        <span class="text-muted" style="font-size:.78rem;">(processo, filial, exporter, importer, frete, rodapé, remarks, cargo e assinatura)</span>
        <span class="sep"></span>
        <button type="button" class="btn btn-warning btn-sm fw-bold" onclick="imprimirJuntos()" title="Um único PDF: Commercial Invoice na 1ª página e Packing List na 2ª">⬇️ PDF Invoice + Packing</button>
    </div>

    <div class="quadros" id="quadros">
        <div class="quadro">
            <div class="quadro-titulo">📄 Commercial Invoice</div>
            <iframe id="frame-ci" src="commercial_invoice.php" title="Commercial Invoice"></iframe>
        </div>
        <div class="quadro">
            <div class="quadro-titulo">📦 Packing List</div>
            <iframe id="frame-pl" src="packing_list.php" title="Packing List"></iframe>
        </div>
    </div>

    <script src="documentos.js?v=20261130"></script>
</body>
</html>
