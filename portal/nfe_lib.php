<?php
// portal/nfe_lib.php — leitura do XML da NF-e (modelo 55) enviado pelo fornecedor.
// Não valida assinatura: o que vale é a aprovação do comprador.

const NFE_NS = 'http://www.portalfiscal.inf.br/nfe';
// CFOPs que não são entrega de pedido (vêm marcados "Não se refere a pedido")
const NFE_CFOP_SEM_PEDIDO = ['5920', '6920', '5921', '6921', '5902', '6902', '5903', '6903'];

function nfeTexto(SimpleXMLElement $no, string $caminho): string
{
    $no->registerXPathNamespace('n', NFE_NS);
    $r = $no->xpath($caminho);
    return $r ? trim((string) $r[0]) : '';
}

// Devolve ['erro' => '...'] ou os dados da NF com 'itens' => [...]
function lerNfePortal(string $xml): array
{
    if ($xml === '' || strlen($xml) > 3 * 1024 * 1024) {
        return ['erro' => 'Arquivo vazio ou maior que 3 MB.'];
    }
    if (stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) {
        return ['erro' => 'XML inválido.'];
    }
    libxml_use_internal_errors(true);
    $x = simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NONET);
    libxml_clear_errors();
    if ($x === false) {
        return ['erro' => 'O arquivo não é um XML válido.'];
    }
    $x->registerXPathNamespace('n', NFE_NS);
    $inf = $x->xpath('//n:infNFe')[0] ?? null;
    if (!$inf) {
        return ['erro' => 'Não é o XML de uma NF-e (não encontrei o grupo infNFe).'];
    }
    $chave = preg_replace('/\D/', '', (string) ($inf['Id'] ?? ''));
    if (strlen($chave) !== 44) {
        $chave = preg_replace('/\D/', '', nfeTexto($x, '//n:protNFe//n:chNFe'));
    }
    $dados = [
        'chave' => strlen($chave) === 44 ? $chave : '',
        'modelo' => nfeTexto($inf, 'n:ide/n:mod'),
        'numero' => nfeTexto($inf, 'n:ide/n:nNF'),
        'serie' => nfeTexto($inf, 'n:ide/n:serie'),
        'emissao' => substr(nfeTexto($inf, 'n:ide/n:dhEmi') ?: nfeTexto($inf, 'n:ide/n:dEmi'), 0, 10),
        'natureza' => nfeTexto($inf, 'n:ide/n:natOp'),
        'emit_cnpj' => preg_replace('/\D/', '', nfeTexto($inf, 'n:emit/n:CNPJ')),
        'emit_nome' => nfeTexto($inf, 'n:emit/n:xNome'),
        'dest_cnpj' => preg_replace('/\D/', '', nfeTexto($inf, 'n:dest/n:CNPJ')),
        'dest_nome' => nfeTexto($inf, 'n:dest/n:xNome'),
        'xped' => nfeTexto($inf, 'n:compra/n:xPed'),
        'inf_cpl' => nfeTexto($inf, 'n:infAdic/n:infCpl'),
        'cstat' => nfeTexto($x, '//n:protNFe//n:cStat'),
        'itens' => [],
    ];
    if ($dados['modelo'] !== '' && $dados['modelo'] !== '55') {
        return ['erro' => 'O XML não é de NF-e modelo 55.'];
    }
    $inf->registerXPathNamespace('n', NFE_NS);
    foreach ($inf->xpath('n:det') as $det) {
        $cfop = nfeTexto($det, 'n:prod/n:CFOP');
        $dados['itens'][] = [
            'n' => (int) ($det['nItem'] ?? 0),
            'codigo' => nfeTexto($det, 'n:prod/n:cProd'),
            'descricao' => nfeTexto($det, 'n:prod/n:xProd'),
            'cfop' => $cfop,
            'unidade' => nfeTexto($det, 'n:prod/n:uCom'),
            'quantidade' => (float) nfeTexto($det, 'n:prod/n:qCom'),
            'valor_unitario' => (float) nfeTexto($det, 'n:prod/n:vUnCom'),
            'xped' => nfeTexto($det, 'n:prod/n:xPed'),
            'n_item_ped' => nfeTexto($det, 'n:prod/n:nItemPed'),
            'inf_ad' => nfeTexto($det, 'n:infAdProd'),
            'sem_pedido' => in_array($cfop, NFE_CFOP_SEM_PEDIDO, true),
        ];
    }
    if (!$dados['itens']) {
        return ['erro' => 'A NF não tem itens.'];
    }
    return $dados;
}
