<?php
// Testes automáticos da compra sugerida (calcularParcelasCompraPlanejamento, mrp_calculo.php).
// Rodar no terminal:  php tests/teste_mrp.php
// Não acessa o banco. Só roda pelo terminal (no navegador não faz nada).
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if (!defined('MRP_Z_NIVEL_SERVICO')) { define('MRP_Z_NIVEL_SERVICO', 1.65); }
require __DIR__ . '/../mrp_calculo.php';

$hoje = new DateTimeImmutable('2027-01-04'); // segunda-feira, data fixa pra o teste dar sempre o mesmo resultado
$falhas = 0;
$total = 0;

function d(DateTimeImmutable $base, int $dias): string { return $base->modify("+{$dias} days")->format('Y-m-d'); }
function demandaDiaria(DateTimeImmutable $ini, int $dias, float $qtd, int $inicio = 0): array
{
    $r = [];
    for ($i = $inicio; $i < $inicio + $dias; $i++) { $r[d($ini, $i)] = $qtd; }
    return $r;
}
function checar(string $nome, bool $ok, string $detalhe = ''): void
{
    global $falhas, $total;
    $total++;
    if (!$ok) { $falhas++; }
    echo ($ok ? '  ✅ ' : '  ❌ ') . $nome . ($detalhe !== '' ? "  ($detalhe)" : '') . "\n";
}
function resumo(array $parcelas): string
{
    return implode(' | ', array_map(fn($p) => $p['data_necessidade']->format('d/m/Y') . ' = ' . number_format($p['quantidade'], 0, ',', '.'), $parcelas)) ?: 'sem compra';
}

// ---------------------------------------------------------------------------
echo "\n1) Estoque negativo hoje\n";
$h = $hoje->modify('+365 days');
$r = calcularParcelasCompraPlanejamento(-500, [], demandaDiaria($hoje, 365, 10), $hoje, $h, 100, 20, 10, 7, 60);
$p = $r['parcelas'];
$minChegada = $hoje->modify('+30 days');
checar('gera compra', !empty($p), resumo($p));
checar('nenhuma chegada antes de hoje + LT + TT (' . $minChegada->format('d/m/Y') . ')', !empty($p) && min(array_map(fn($x) => $x['data_necessidade'], $p)) >= $minChegada);
checar('nenhum pedido com data antes de hoje', !empty($p) && min(array_map(fn($x) => $x['data'], $p)) >= $hoje);
checar('atraso antes da 1ª chegada é informado (não reposto)', $r['atraso_baixado'] > 0, 'atraso = ' . $r['atraso_baixado']);

// ---------------------------------------------------------------------------
echo "\n2) Lead Time maior que o horizonte\n";
// a) Horizonte curto normal (ex.: Dashboard, 90 dias): a compra que chega depois do horizonte
//    é proposital — serve de sinal "pedir agora".
$h = $hoje->modify('+60 days');
$r = calcularParcelasCompraPlanejamento(0, [], demandaDiaria($hoje, 365, 10), $hoje, $h, 100, 80, 10, 7, 60);
checar('horizonte normal: sinaliza compra urgente (pedir agora)', !empty($r['parcelas']) && $r['parcelas'][0]['status'] === 'urgente', resumo($r['parcelas']));
// b) Fim de projeto antes da 1ª chegada possível: compra chegaria depois do EOP → não sugere.
$fim = horizonteComFimProjeto($hoje->modify('+365 days'), d($hoje, 60));
$r = calcularParcelasCompraPlanejamento(0, [], demandaDiaria($hoje, 365, 10), $hoje, $fim, 100, 80, 10, 7, 60);
checar('EOP antes da chegada: nenhuma compra depois do fim do projeto', empty($r['parcelas']), resumo($r['parcelas']));
checar('EOP antes da chegada: a falta aparece como atraso (Atenção)', $r['atraso_baixado'] > 0, 'atraso = ' . $r['atraso_baixado']);
// c) EOP depois da 1ª chegada: compra só o que falta até o fim.
$fim = horizonteComFimProjeto($hoje->modify('+365 days'), d($hoje, 120));
$r = calcularParcelasCompraPlanejamento(0, [], demandaDiaria($hoje, 365, 10), $hoje, $fim, 100, 80, 10, 7, 60);
$ultimaChegada = empty($r['parcelas']) ? null : max(array_map(fn($x) => $x['data_necessidade'], $r['parcelas']));
checar('EOP depois da chegada: compra chega até o EOP', $ultimaChegada !== null && $ultimaChegada <= $fim, resumo($r['parcelas']));

// ---------------------------------------------------------------------------
echo "\n3) MOQ maior que o Estoque Máximo\n";
$h = $hoje->modify('+365 days');
// Máximo 60 dias = 600 un; a necessidade cabe no Máximo, mas o MOQ (1.000) passa dele.
$r = calcularParcelasCompraPlanejamento(0, [], demandaDiaria($hoje, 365, 10), $hoje, $h, 1000, 10, 0, 7, 60);
$p = $r['parcelas'];
checar('respeita o MOQ (1ª compra = 1.000)', !empty($p) && abs($p[0]['quantidade'] - 1000) < 0.01, resumo(array_slice($p, 0, 3)));
checar('avisa que passou do Máximo pelo lote', !empty($p) && $p[0]['acima_maximo'] === 'lote', 'acima_maximo = ' . ($p[0]['acima_maximo'] ?? '—'));

// ---------------------------------------------------------------------------
echo "\n4) Duas revisões na mesma janela (pedido mínimo 1.000, múltiplo 100)\n";
// Janelas: hoje+30 e hoje+86. Lead 14 → revisões em hoje e hoje+16 caem na MESMA janela (hoje+30).
$h = $hoje->modify('+120 days');
$janelas = [d($hoje, 30), d($hoje, 86)];
$dem = demandaDiaria($hoje, 45, 100) + demandaDiaria($hoje, 75, 2, 45); // 100/dia até o dia 45, depois só 2/dia
$rMin = calcularParcelasCompraPlanejamento(0, [], $dem, $hoje, $h, 100, 14, 0, 7, 90, 0, 0, $janelas, 1000);
$rSem = calcularParcelasCompraPlanejamento(0, [], $dem, $hoje, $h, 100, 14, 0, 7, 90, 0, 0, $janelas, 0);
$naJanela = array_values(array_filter($rMin['parcelas'], fn($x) => $x['data_necessidade']->format('Y-m-d') === $janelas[0]));
$naJanelaSem = array_values(array_filter($rSem['parcelas'], fn($x) => $x['data_necessidade']->format('Y-m-d') === $janelas[0]));
checar('um pedido só na janela ' . $janelas[0], count($naJanela) === 1, resumo($rMin['parcelas']));
checar('pedido mínimo não é repetido na parte juntada', !empty($naJanela) && !empty($naJanelaSem) && abs($naJanela[0]['quantidade'] - $naJanelaSem[0]['quantidade']) < 0.01,
    'com mínimo ' . number_format($naJanela[0]['quantidade'] ?? 0, 0, ',', '.') . ' / sem mínimo ' . number_format($naJanelaSem[0]['quantidade'] ?? 0, 0, ',', '.'));
checar('quantidade em múltiplo de 100', !empty($naJanela) && fmod($naJanela[0]['quantidade'], 100) == 0);

// ---------------------------------------------------------------------------
echo "\n5) Fornecedor sem janela\n";
$h = $hoje->modify('+180 days');
$r = calcularParcelasCompraPlanejamento(200, [], demandaDiaria($hoje, 180, 10), $hoje, $h, 100, 10, 5, 7, 45);
$p = $r['parcelas'];
checar('gera compra', !empty($p), resumo(array_slice($p, 0, 3)));
checar('nenhuma compra movida pra janela', !empty($p) && !array_filter($p, fn($x) => $x['janela_ajustada'] || $x['sem_janela_possivel']));

// ---------------------------------------------------------------------------
echo "\n6) Janela depois da necessidade\n";
// Estoque dura ~20 dias; a única janela é hoje+60 → chegada atrasa e o período fica descoberto.
$h = $hoje->modify('+120 days');
$r = calcularParcelasCompraPlanejamento(2000, [], demandaDiaria($hoje, 120, 100), $hoje, $h, 100, 10, 0, 7, 60, 0, 0, [d($hoje, 60), d($hoje, 100)]);
$p = $r['parcelas'];
checar('chegada na janela de ' . d($hoje, 60), !empty($p) && $p[0]['data_necessidade']->format('Y-m-d') === d($hoje, 60), resumo($p));
checar('marca que a janela é DEPOIS da necessidade', !empty($p) && $p[0]['janela_direcao'] === 'depois', 'direção = ' . ($p[0]['janela_direcao'] ?? '—') . ', ' . ($p[0]['janela_dias'] ?? 0) . ' dias');
checar('identifica o período descoberto', !empty($p) && in_array($p[0]['janela_descoberto'], ['falta', 'abaixo_minimo'], true), 'descoberto = ' . ($p[0]['janela_descoberto'] ?? '—'));

// ---------------------------------------------------------------------------
echo "\n7) Fim de projeto (EOP em hoje+90)\n";
$fim = horizonteComFimProjeto($hoje->modify('+365 days'), d($hoje, 90));
$r = calcularParcelasCompraPlanejamento(0, [], demandaDiaria($hoje, 365, 10), $hoje, $fim, 500, 10, 0, 7, 60);
$saldoFinal = end($r['saldo_por_dia']);
checar('horizonte termina no EOP', array_key_last($r['saldo_por_dia']) === d($hoje, 90));
checar('não sobra estoque no fim do projeto', $saldoFinal >= -0.0001 && $saldoFinal < 1, 'saldo no EOP = ' . number_format($saldoFinal, 2, ',', '.') . ' • ' . resumo($r['parcelas']));

// ---------------------------------------------------------------------------
echo "\n8) EDI mensal\n";
$dm = distribuirDemandaMensalSemanal(['2027-02-01' => 400]);
checar('previsão mensal (só o dia 1 no mês) vira semanal', $dm === ['2027-02-01' => 100.0, '2027-02-08' => 100.0, '2027-02-15' => 100.0, '2027-02-22' => 100.0], json_encode($dm));
$dm = distribuirDemandaMensalSemanal(['2027-03-01' => 500, '2027-03-15' => 200]);
checar('mês com mais de uma data NÃO é dividido', $dm === ['2027-03-01' => 500.0, '2027-03-15' => 200.0], json_encode($dm));
$dm = distribuirDemandaMensalSemanal(['2027-04-05' => 300]);
checar('data que não é dia 1 NÃO é dividida', $dm === ['2027-04-05' => 300.0], json_encode($dm));
$h = $hoje->modify('+120 days');
$rSemJ = calcularParcelasCompraPlanejamento(0, [], ['2027-02-01' => 400, '2027-03-01' => 400], $hoje, $h, 1, 7, 0, 0, 0);
checar('sem janela, a demanda mensal continua no dia 1 (não é dividida)', !empty($rSemJ['parcelas']) && in_array($rSemJ['parcelas'][0]['data_necessidade']->format('Y-m-d'), [d(new DateTimeImmutable('2027-02-01'), -15), '2027-01-17'], true), resumo($rSemJ['parcelas']));

echo "\n" . ($falhas === 0 ? "✅ Todos os $total testes passaram." : "❌ $falhas de $total testes falharam.") . "\n\n";
exit($falhas === 0 ? 0 : 1);
