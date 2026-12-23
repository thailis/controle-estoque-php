<?php
// portal/linhas_lib.php — linhas da Programação em aberto de uma empresa (código SAP).
// Mesma regra da lista do portal: linha COM PO; fornecedor = programacao.fornecedor_sap ou,
// se vazio, o da BOM quando o componente tem um fornecedor só (ligado pelo "Nome na BOM").

function portalLinhasAbertas(mysqli $conn, string $sap): array
{
    $sql = "SELECT p.id, TRIM(p.po) AS po, TRIM(COALESCE(p.planta, '')) AS planta, TRIM(p.codigo_componente) AS componente,
                   p.data, p.quantidade, COALESCE(p.quantidade_recebida, 0) AS recebido, p.preco, p.moeda,
                   bi.descricao
            FROM programacao p
            LEFT JOIN (SELECT TRIM(codigo_componente) AS c, MAX(UPPER(TRIM(fornecedor))) AS f
                       FROM bomnova WHERE fornecedor IS NOT NULL AND TRIM(fornecedor) <> ''
                         AND TRIM(codigo_componente) NOT IN (SELECT TRIM(codigo_componente) FROM componente_fornecedor_alt WHERE codigo_componente IS NOT NULL)
                       GROUP BY TRIM(codigo_componente)
                       HAVING COUNT(DISTINCT UPPER(TRIM(fornecedor))) = 1) bu ON bu.c = TRIM(p.codigo_componente)
            LEFT JOIN fornecedores fa ON NULLIF(TRIM(p.fornecedor_sap), '') IS NULL AND UPPER(TRIM(fa.nome_bom)) = bu.f
            LEFT JOIN (SELECT TRIM(codigo_componente) AS c, MAX(NULLIF(TRIM(descricao), '')) AS descricao
                       FROM bomnova GROUP BY TRIM(codigo_componente)) bi ON bi.c = TRIM(p.codigo_componente)
            WHERE TRIM(COALESCE(p.po, '')) <> '' AND COALESCE(p.atendido, 0) = 0
              AND COALESCE(NULLIF(TRIM(p.fornecedor_sap), ''), TRIM(fa.sap)) = ?
            ORDER BY TRIM(p.codigo_componente), p.data, p.po";
    $st = mysqli_prepare($conn, $sql);
    mysqli_stmt_bind_param($st, 's', $sap);
    mysqli_stmt_execute($st);
    $linhas = [];
    foreach (mysqli_fetch_all(mysqli_stmt_get_result($st), MYSQLI_ASSOC) as $l) {
        $l['saldo'] = (float) $l['quantidade'] - (float) $l['recebido'];
        if ($l['saldo'] <= 0.0001) {
            continue; // já recebida por completo (ou fechada com "Não" ao aprovar): não aceita outra NF
        }
        $l['pendente'] = 0.0; // já informado em aviso aguardando aprovação
        $linhas[(int) $l['id']] = $l;
    }
    mysqli_stmt_close($st);
    if ($linhas) {
        $ids = array_keys($linhas);
        foreach (array_chunk($ids, 500) as $bloco) {
            $ph = implode(',', array_fill(0, count($bloco), '?'));
            $st = mysqli_prepare($conn, "SELECT i.programacao_id, SUM(i.quantidade) AS q FROM portal_aviso_item i
                JOIN portal_aviso a ON a.id = i.aviso_id WHERE a.status = 'pendente' AND i.programacao_id IN ($ph) GROUP BY i.programacao_id");
            mysqli_stmt_bind_param($st, str_repeat('i', count($bloco)), ...$bloco);
            mysqli_stmt_execute($st);
            foreach (mysqli_fetch_all(mysqli_stmt_get_result($st), MYSQLI_ASSOC) as $p) {
                $linhas[(int) $p['programacao_id']]['pendente'] = (float) $p['q'];
            }
            mysqli_stmt_close($st);
        }
    }
    // Linha já toda recebida e sem aviso pendente não é oferecida pra nova entrega
    return array_filter($linhas, fn($l) => $l['saldo'] > 0.0001 || $l['pendente'] > 0.0001);
}
