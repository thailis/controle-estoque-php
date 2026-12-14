<?php
require_once 'conexao.php';

require_once 'auth.php';
require_once __DIR__ . '/edi_historico_lib.php';
require_once __DIR__ . '/mrp_calculo.php'; // normalizarPlantaMrp(), tabelaTemColunaMrp()

// Normaliza modelo/item pra comparar (filtro "Só estes modelos" x planilha x BOM):
// tira TODO tipo de espaço (normal, duplo, não separável do Excel/SAP, tab,
// invisíveis), maiúsculas e zeros à esquerda. Ex.: " 2GX  201021E " = "2GX201021E".
function normalizarModeloImportacaoEdi(?string $modelo): string
{
    $m = (string) $modelo;
    if ($m !== '' && !mb_check_encoding($m, 'UTF-8')) {
        $m = mb_convert_encoding($m, 'UTF-8', 'Windows-1252');
    }
    $m = preg_replace('/[\s\x{00A0}\x{1680}\x{2000}-\x{200D}\x{202F}\x{205F}\x{2060}\x{3000}\x{FEFF}\x{00AD}]+/u', '', $m) ?? $m;
    $m = mb_strtoupper($m, 'UTF-8');
    $semZeros = ltrim($m, '0');
    return $semZeros === '' ? $m : $semZeros;
}

// EDI por planta (2401 GVT / 2402 GUA). Funciona antes do ALTER TABLE: sem a
// coluna "planta" na tabela edi, tudo continua como era (sem planta).
$ediTemPlanta = tabelaTemColunaMrp($conn, 'edi', 'planta');
// Plantas do combo (lançamento manual e filtro): 2401/2402 fixas + todas as plantas
// que já existem no EDI ou na BOM (ex.: 2403) — planta nova aparece sozinha.
$plantasEdiOpcoes = ['2401' => '2401', '2402' => '2402'];
foreach ([['edi', $ediTemPlanta], ['bomnova', tabelaTemColunaMrp($conn, 'bomnova', 'planta')]] as [$tabPl, $temPl]) {
    if (!$temPl) { continue; }
    $resPlOp = @mysqli_query($conn, "SELECT DISTINCT TRIM(planta) AS planta FROM `$tabPl` WHERE planta IS NOT NULL AND TRIM(planta) <> ''");
    while ($resPlOp && ($lpo = mysqli_fetch_assoc($resPlOp))) {
        $plOp = normalizarPlantaMrp((string) $lpo['planta']);
        if ($plOp !== '' && !isset($plantasEdiOpcoes[$plOp])) { $plantasEdiOpcoes[$plOp] = $plOp; }
    }
}
uksort($plantasEdiOpcoes, fn($a, $b) => strnatcmp((string) $a, (string) $b));
exigirLogin();
set_time_limit(300);

$mensagens = [];
$importados = 0;
$atualizados = 0;
$ignorados = 0;
$erros = 0;
$linhasProcessadas = [];
$totalProcessadas = 0;
$limiteExibicao = 500;

function registrarLinhaProcessada(
    array &$linhasProcessadas,
    int &$totalProcessadas,
    int $limiteExibicao,
    array $dados,
    string $resultado
): void {
    $totalProcessadas++;

    if (count($linhasProcessadas) >= $limiteExibicao) {
        return;
    }

    $linhasProcessadas[] = [
        'resultado' => $resultado,
        'material' => $dados['material'] ?? '',
        'pn2' => $dados['pn2'] ?? '',
        'projeto' => $dados['projeto'] ?? '',
        'evento' => $dados['evento'] ?? '',
        'semana' => $dados['semana'] ?? '',
        'ano' => $dados['ano'] ?? '',
        'quantidade' => $dados['quantidade'] ?? '',
        'data_inicio' => $dados['data_inicio'] ?? '',
        'data_fim' => $dados['data_fim'] ?? '',
    ];
}

// PN, Tipo, Projeto e Modelo do EDI vêm da BOM (bomnova), pelo Material — não são
// digitados nem lidos do CSV. Regra, por material:
//  - PN: a linha da BOM cujo COMPONENTE é o próprio material (a linha do
//    tanque) -> PN dela; senão, se o material tiver um único PN na BOM, esse;
//    senão vazio. (PN vazio ou "0" é ignorado.)
//  - Tipo, Projeto e Modelo: os da linha do tanque, se existir; senão o valor que mais
//    aparece nas linhas da BOM daquele material.
// Recebe vários materiais de uma vez. Devolve [material => ['pn','tipo','projeto']].
function buscarDadosBom(mysqli $conn, array $materiais): array
{
    $materiais = array_values(array_unique(array_filter(array_map(fn($m) => trim((string) $m), $materiais), fn($m) => $m !== '')));
    if (empty($materiais)) {
        return [];
    }
    $ph = implode(',', array_fill(0, count($materiais), '?'));
    $tipos = str_repeat('s', count($materiais));
    $dados = [];
    foreach ($materiais as $m) {
        $dados[$m] = ['pn' => null, 'tipo' => null, 'projeto' => null, 'modelo' => null];
    }

    // Todas as linhas da BOM desses materiais (mais as linhas "do tanque",
    // cujo componente = material) numa consulta só
    $stmt = mysqli_prepare($conn, "
        SELECT TRIM(material) AS material, TRIM(codigo_componente) AS componente,
               TRIM(COALESCE(pn, '')) AS pn, TRIM(COALESCE(tipo, '')) AS tipo, TRIM(COALESCE(projeto, '')) AS projeto, TRIM(COALESCE(modelo, '')) AS modelo
        FROM bomnova
        WHERE TRIM(material) IN ($ph) OR TRIM(codigo_componente) IN ($ph)
    ");
    $valores = array_merge($materiais, $materiais);
    mysqli_stmt_bind_param($stmt, $tipos . $tipos, ...$valores);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);

    $linhaTanque = [];   // material => linha onde componente = material
    $pnsDoMaterial = []; // material => [pn => true]
    $contTipo = [];      // material => [tipo => qtd]
    $contProjeto = [];
    $contModelo = [];
    while ($l = mysqli_fetch_assoc($res)) {
        if (isset($dados[$l['componente']])) {
            $linhaTanque[$l['componente']] = $l;
        }
        $m = $l['material'];
        if (!isset($dados[$m])) {
            continue;
        }
        if ($l['pn'] !== '' && $l['pn'] !== '0') { $pnsDoMaterial[$m][$l['pn']] = true; }
        if ($l['tipo'] !== '') { $contTipo[$m][$l['tipo']] = ($contTipo[$m][$l['tipo']] ?? 0) + 1; }
        if ($l['projeto'] !== '') { $contProjeto[$m][$l['projeto']] = ($contProjeto[$m][$l['projeto']] ?? 0) + 1; }
        if ($l['modelo'] !== '') { $contModelo[$m][$l['modelo']] = ($contModelo[$m][$l['modelo']] ?? 0) + 1; }
    }
    mysqli_stmt_close($stmt);

    $maisFrequente = function (?array $contagem): ?string {
        if (empty($contagem)) { return null; }
        arsort($contagem);
        return (string) array_key_first($contagem);
    };

    foreach ($materiais as $m) {
        $t = $linhaTanque[$m] ?? null;
        $pnTanque = $t !== null && $t['pn'] !== '' && $t['pn'] !== '0' ? $t['pn'] : null;
        $pnUnico = isset($pnsDoMaterial[$m]) && count($pnsDoMaterial[$m]) === 1 ? (string) array_key_first($pnsDoMaterial[$m]) : null;
        $dados[$m]['pn'] = $pnTanque ?? $pnUnico;
        $dados[$m]['tipo'] = ($t !== null && $t['tipo'] !== '') ? $t['tipo'] : $maisFrequente($contTipo[$m] ?? null);
        $dados[$m]['projeto'] = ($t !== null && $t['projeto'] !== '') ? $t['projeto'] : $maisFrequente($contProjeto[$m] ?? null);
        $dados[$m]['modelo'] = ($t !== null && $t['modelo'] !== '') ? $t['modelo'] : $maisFrequente($contModelo[$m] ?? null);
    }
    return $dados;
}

// Projeto e Tipo pela COLUNA MODELO da BOM (modelo do cliente, ex.: 1101101XKN75A).
// O modelo identifica o produto final melhor que o material: se uma linha da BOM
// estiver cadastrada no material errado, o nome do EDI continua certo.
// Devolve [MODELO em maiúsculas => ['projeto' => ..., 'tipo' => ...]] (o mais frequente).
function nomesBomPorModelo(mysqli $conn, array $modelos): array
{
    $modelos = array_values(array_unique(array_filter(array_map(fn($m) => mb_strtoupper(trim((string) $m), 'UTF-8'), $modelos), fn($m) => $m !== '')));
    if (empty($modelos)) {
        return [];
    }
    $saida = [];
    foreach (array_chunk($modelos, 500) as $lote) {
        $ph = implode(',', array_fill(0, count($lote), '?'));
        $stmt = mysqli_prepare($conn, "
            SELECT UPPER(TRIM(modelo)) AS modelo, TRIM(COALESCE(projeto, '')) AS projeto, TRIM(COALESCE(tipo, '')) AS tipo, COUNT(*) AS n
            FROM bomnova
            WHERE UPPER(TRIM(modelo)) IN ($ph)
            GROUP BY UPPER(TRIM(modelo)), TRIM(COALESCE(projeto, '')), TRIM(COALESCE(tipo, ''))
        ");
        mysqli_stmt_bind_param($stmt, str_repeat('s', count($lote)), ...$lote);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $contP = [];
        $contT = [];
        while ($l = mysqli_fetch_assoc($res)) {
            $m = (string) $l['modelo'];
            if ($l['projeto'] !== '') { $contP[$m][$l['projeto']] = ($contP[$m][$l['projeto']] ?? 0) + (int) $l['n']; }
            if ($l['tipo'] !== '') { $contT[$m][$l['tipo']] = ($contT[$m][$l['tipo']] ?? 0) + (int) $l['n']; }
        }
        mysqli_stmt_close($stmt);
        foreach ($lote as $m) {
            $p = $contP[$m] ?? [];
            $t = $contT[$m] ?? [];
            arsort($p);
            arsort($t);
            if ($p || $t) {
                $saida[$m] = ['projeto' => $p ? (string) array_key_first($p) : null, 'tipo' => $t ? (string) array_key_first($t) : null];
            }
        }
    }
    return $saida;
}

// Aplica Projeto/Tipo (coluna "marca" no banco) pelo modelo nas linhas do EDI.
// Linha sem modelo (ou modelo que não está na BOM) fica com o que já tinha.
function aplicarNomesPorModeloEdi(mysqli $conn, array &$linhas): void
{
    $mapa = nomesBomPorModelo($conn, array_map(fn($l) => (string) ($l['modelo'] ?? ''), $linhas));
    foreach ($linhas as &$l) {
        $n = $mapa[mb_strtoupper(trim((string) ($l['modelo'] ?? '')), 'UTF-8')] ?? null;
        if ($n === null) { continue; }
        if ($n['projeto'] !== null) { $l['projeto'] = $n['projeto']; }
        if ($n['tipo'] !== null) { $l['marca'] = $n['tipo']; }
    }
    unset($l);
}

// Atalho: só o PN (material => pn), pra quem só precisa dele.
function buscarPnsBom(mysqli $conn, array $materiais): array
{
    $mapa = [];
    foreach (buscarDadosBom($conn, $materiais) as $m => $d) {
        if ($d['pn'] !== null) { $mapa[$m] = $d['pn']; }
    }
    return $mapa;
}

// EDI x BOM pela planta: o EDI só gera demanda nas linhas da BOM do MESMO material
// com a MESMA planta (ou sem planta) — mesma regra de condicaoPlantaEdiBomSql().
// Devolve as combinações material|planta do arquivo que NÃO têm linha na BOM
// (MRP <> N) pra essa planta: a demanda delas não entra em nenhum cálculo.
function ediSemBomNaPlanta(mysqli $conn, array $entradas): array
{
    if (empty($entradas) || !tabelaTemColunaMrp($conn, 'bomnova', 'planta')) {
        return [];
    }
    $materiais = array_values(array_unique(array_map(fn($e) => (string) $e['material'], $entradas)));
    $plantasBom = [];   // material => [planta => true]
    $bomSemPlanta = []; // material => true (linha sem planta vale pra qualquer planta)
    $temBom = [];
    foreach (array_chunk($materiais, 400) as $bloco) {
        $ph = implode(',', array_fill(0, count($bloco), '?'));
        $stmt = mysqli_prepare($conn, "
            SELECT DISTINCT TRIM(material) AS material, TRIM(COALESCE(planta, '')) AS planta
            FROM bomnova
            WHERE TRIM(material) IN ($ph) AND (mrp IS NULL OR UPPER(TRIM(mrp)) <> 'N')
        ");
        mysqli_stmt_bind_param($stmt, str_repeat('s', count($bloco)), ...$bloco);
        mysqli_stmt_execute($stmt);
        foreach (mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC) as $l) {
            $temBom[$l['material']] = true;
            if ($l['planta'] === '') { $bomSemPlanta[$l['material']] = true; }
            else { $plantasBom[$l['material']][$l['planta']] = true; }
        }
        mysqli_stmt_close($stmt);
    }
    $problemas = []; // material|planta => [material, modelo, planta, quantidade, plantas da BOM]
    foreach ($entradas as $e) {
        $mat = (string) $e['material'];
        $pl = trim((string) ($e['planta'] ?? ''));
        if ($pl === '' || isset($bomSemPlanta[$mat]) || isset($plantasBom[$mat][$pl])) {
            continue;
        }
        $chave = $mat . '|' . $pl;
        if (!isset($problemas[$chave])) {
            $lista = array_keys($plantasBom[$mat] ?? []);
            sort($lista, SORT_STRING);
            $problemas[$chave] = [
                'material' => $mat,
                'modelo' => (string) ($e['modelo'] ?? ''),
                'planta' => $pl,
                'quantidade' => 0.0,
                'plantas_bom' => isset($temBom[$mat]) ? implode('/', $lista) : '',
            ];
        }
        $problemas[$chave]['quantidade'] += (float) $e['quantidade'];
    }
    return array_values($problemas);
}

function calcularPeriodoSemana(int $semana): ?array
{
    if ($semana >= 30 && $semana <= 53) {
        $ano = 2026;
    } elseif ($semana >= 1 && $semana <= 29) {
        $ano = 2027;
    } else {
        return null;
    }

    $inicio = (new DateTimeImmutable('now', new DateTimeZone('UTC')))
        ->setISODate($ano, $semana, 1);

    return [
        'ano' => $ano,
        'data_inicio' => $inicio->format('Y-m-d'),
        'data_fim' => $inicio->modify('+6 days')->format('Y-m-d'),
    ];
}

// Caminho inverso do calcularPeriodoSemana() acima: em vez de digitar a semana
// e o site calcular a data, agora digita-se a DATA e o site calcula a semana
// (número ISO da semana) e o ano — usando a mesma convenção já existente
// (semana 30–53 = "ano" 2026; semana 1–29 = "ano" 2027). Isso é só um rótulo
// de safra, não precisa bater com o ano civil real da data digitada.
function calcularSemanaEAno(DateTimeImmutable $data): ?array
{
    $semana = (int) $data->format('W');
    if ($semana >= 30 && $semana <= 53) {
        $ano = 2026;
    } elseif ($semana >= 1 && $semana <= 29) {
        $ano = 2027;
    } else {
        return null;
    }
    return ['semana' => $semana, 'ano' => $ano];
}

// Aceita dd/mm/aaaa (formato padrão do site) ou aaaa-mm-dd (formato nativo do
// <input type="date">, caso algum navegador force isso). Devolve sempre um
// DateTimeImmutable, ou null se não reconhecer o formato.
function parseDataEdi(string $valor): ?DateTimeImmutable
{
    $valor = trim($valor);
    if ($valor === '') {
        return null;
    }
    foreach (['d/m/Y', 'Y-m-d'] as $formato) {
        $obj = DateTimeImmutable::createFromFormat('!' . $formato, $valor);
        if ($obj !== false) {
            return $obj;
        }
    }
    return null;
}

// Interpreta a quantidade do CSV, que pode vir em formato BR (ponto de milhar,
// vírgula decimal — ex.: "1.400" = 1400, "1.234,56" = 1234.56) ou já em formato
// simples ("1400"). Sem essa conversão, "1.400" seria gravado como texto e o
// banco leria o ponto como separador decimal (virando 1,4 em vez de 1400).
function parseQuantidadeEdi(string $valor): ?string
{
    $valor = trim($valor);
    if ($valor === '') {
        return null;
    }

    if (str_contains($valor, ',')) {
        // Tem vírgula: ponto é milhar, vírgula é decimal (ex.: "1.234,56")
        $valor = str_replace('.', '', $valor);
        $valor = str_replace(',', '.', $valor);
    } elseif (substr_count($valor, '.') >= 1) {
        // Só tem ponto(s): só remove como milhar se TODOS os grupos após
        // o primeiro ponto tiverem exatamente 3 dígitos (ex.: "1.400", "45.000").
        // Caso contrário, mantém o ponto como decimal (ex.: "1.5").
        $partes = explode('.', $valor);
        $pareceMilhar = true;
        for ($i = 1; $i < count($partes); $i++) {
            if (strlen($partes[$i]) !== 3 || !ctype_digit($partes[$i])) {
                $pareceMilhar = false;
                break;
            }
        }
        if ($pareceMilhar) {
            $valor = str_replace('.', '', $valor);
        }
    }

    return is_numeric($valor) ? $valor : null;
}

function formatarDataBr(?string $data): string
{
    if ($data === null || $data === '') {
        return '-';
    }

    $objetoData = DateTimeImmutable::createFromFormat('!Y-m-d', $data);
    return $objetoData ? $objetoData->format('d/m/Y') : $data;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['arquivo_csv'])) {
    exigirComprador();
    // Importação da planilha semanal (CSV ou XLSX do cliente):
    //  - identifica o item pela coluna MODELO (ou "Item") e busca o MATERIAL na
    //    BOM (sem diferenciar espaços e zeros à esquerda). Arquivo antigo, com a
    //    coluna "material", continua funcionando.
    //  - "Substituir pendentes" (padrão): apaga só os PENDENTES dos materiais
    //    que vieram no arquivo e grava o arquivo no lugar. Atendidos ficam
    //    intactos, e linha do arquivo com mesmo material + data de um Atendido
    //    é pulada (já foi consumida — não lança a demanda de novo).
    //  - Histórico: guarda uma "foto" desses materiais ANTES (com os ajustes
    //    manuais) e DEPOIS da importação, pra janela Histórico EDI comparar.
    // Sempre substitui os pendentes dos materiais/plantas do arquivo (sem opção na tela)
    $substituirPendentes = true;
    // Campos "Só estes modelos" e "Projeto" removidos da tela: entra o arquivo
    // inteiro e só os pendentes dos materiais/plantas do arquivo são substituídos.
    $projetoImportacao = '';
    $modelosImportacao = [];
    $nomeArquivo = (string) ($_FILES['arquivo_csv']['name'] ?? '');
    // Planta vem SEMPRE da coluna "Planta" do arquivo (não há mais seleção na tela)
    $plantaImportacao = '';

    if (!$ediTemPlanta) {
        // Planta é obrigatória no EDI: sem a coluna no banco não dá pra gravar a planta
        $mensagens[] = "❌ Importação bloqueada: a tabela edi ainda não tem a coluna planta no banco. Rode uma vez: ALTER TABLE controle_mrp.edi ADD COLUMN planta VARCHAR(10) NULL; — nada foi alterado.";
    } elseif ($_FILES['arquivo_csv']['error'] !== UPLOAD_ERR_OK) {
        $mensagens[] = "❌ Erro no upload do arquivo.";
    } else {
        $planilha = lerPlanilhaEdi($_FILES['arquivo_csv']['tmp_name'], $nomeArquivo);
        if (isset($planilha['erro'])) {
            $mensagens[] = '❌ ' . $planilha['erro'];
        } else {
            // Ignora espaçamento "estranho" da planilha: espaço não separável (Alt+0160, comum
            // em células copiadas do SAP/Excel), tab, espaços duplos e caracteres invisíveis.
            // Tudo vira espaço normal e é aparado nas pontas — no modelo/item os espaços
            // nem contam (normalizarModeloEdi tira todos).
            $limparCelulaEdi = function ($v): string {
                $v = (string) $v;
                if ($v !== '' && !mb_check_encoding($v, 'UTF-8')) {
                    $v = mb_convert_encoding($v, 'UTF-8', 'Windows-1252');
                }
                $v = preg_replace('/[\x{00A0}\x{1680}\x{2000}-\x{200A}\x{202F}\x{205F}\x{3000}\t\r\n]/u', ' ', $v) ?? $v;
                $v = preg_replace('/[\x{200B}-\x{200D}\x{2060}\x{FEFF}\x{00AD}]/u', '', $v) ?? $v;
                return trim(preg_replace('/ {2,}/', ' ', $v) ?? $v);
            };
            $cab = array_map(fn($c) => normalizarCabecalhoEdi($limparCelulaEdi($c)), $planilha['cabecalho']);
            $acharColuna = function (array $nomes) use ($cab): ?int {
                foreach ($nomes as $n) {
                    $pos = array_search($n, $cab, true);
                    if ($pos !== false) { return $pos; }
                }
                return null;
            };
            $cModelo = $acharColuna(['modelo', 'item']);
            $cMaterial = $acharColuna(['material']);
            $cQtd = $acharColuna(['quantidade', 'qtde', 'qtd']);
            $cData = $acharColuna(['data', 'data coleta', 'data da coleta']);
            // Se a Data Coleta vier vazia (algumas planilhas só preenchem a de entrega), usa a Data Entrega
            $cDataEntrega = $acharColuna(['data entrega', 'data da entrega']);
            $cEvento = $acharColuna(['evento']);
            $cGeracao = $acharColuna(['geracao', 'data geracao']);
            $cPn = $acharColuna(['pn', 'pn2']);
            $cPlanta = $ediTemPlanta ? $acharColuna(['planta', 'centro', 'plant']) : null;

            // Campos obrigatórios da importação: data, modelo (ou material), evento e planta
            // (planta = coluna "Planta" do arquivo, obrigatória em todas as linhas).
            $faltandoColunas = [];
            if ($cModelo === null && $cMaterial === null) { $faltandoColunas[] = 'modelo (ou item / material)'; }
            if ($cQtd === null) { $faltandoColunas[] = 'quantidade (ou qtde)'; }
            if ($cData === null && $cDataEntrega === null) { $faltandoColunas[] = 'data (ou data coleta / data entrega)'; }
            if ($cEvento === null) { $faltandoColunas[] = 'evento'; }
            if ($ediTemPlanta && $cPlanta === null) { $faltandoColunas[] = 'planta (coluna "Planta" no arquivo)'; }
            if (!empty($faltandoColunas)) {
                $mensagens[] = "❌ Importação bloqueada — campo(s) obrigatório(s) faltando: " . implode(', ', $faltandoColunas) . ". Nada foi alterado.";
            } else {
                $mapaModelos = $cModelo !== null ? mapaModeloMaterialBom($conn) : [];
                // Mesma normalização da planilha (ignora qualquer tipo de espaço)
                $mapaModelosNorm = [];
                foreach ($mapaModelos as $infoModelo) {
                    $chaveM = normalizarModeloImportacaoEdi((string) $infoModelo['modelo']);
                    if ($chaveM !== '' && !isset($mapaModelosNorm[$chaveM])) { $mapaModelosNorm[$chaveM] = $infoModelo; }
                }
                $mapaModelos = $mapaModelosNorm + $mapaModelos;
                // Mesmo modelo com material diferente por PLANTA (ex.: 52183855 na 2401 =
                // material 10000791; na 2402 = 10000787): procura primeiro modelo + planta
                // da linha. Sem linha da BOM nessa planta, cai no mapa geral (como antes).
                $mapaModeloPlanta = [];
                if ($cModelo !== null && tabelaTemColunaMrp($conn, 'bomnova', 'planta')) {
                    $resMP = mysqli_query($conn, "
                        SELECT TRIM(modelo) AS modelo, TRIM(planta) AS planta, TRIM(material) AS material, COUNT(*) AS n
                        FROM bomnova
                        WHERE modelo IS NOT NULL AND TRIM(modelo) <> '' AND material IS NOT NULL AND TRIM(material) <> ''
                          AND planta IS NOT NULL AND TRIM(planta) <> ''
                        GROUP BY TRIM(modelo), TRIM(planta), TRIM(material)
                        ORDER BY n DESC
                    ");
                    while ($resMP && ($lMP = mysqli_fetch_assoc($resMP))) {
                        $chaveMP = normalizarModeloImportacaoEdi((string) $lMP['modelo']) . '|' . normalizarPlantaMrp((string) $lMP['planta']);
                        if (!isset($mapaModeloPlanta[$chaveMP])) {
                            $mapaModeloPlanta[$chaveMP] = ['material' => (string) $lMP['material'], 'modelo' => (string) $lMP['modelo']];
                        }
                    }
                }
                // Se o código da coluna Modelo não for um modelo da BOM, tenta como
                // MATERIAL (planilha que traz o código do material na coluna "modelo")
                $mapaMateriaisBom = [];
                if ($cModelo !== null) {
                    foreach (mapaMaterialModeloBom($conn) as $matBom => $infoMat) {
                        $mapaMateriaisBom[normalizarModeloImportacaoEdi((string) $matBom)] = ['material' => (string) $matBom, 'modelo' => $infoMat['modelo'] !== '' ? $infoMat['modelo'] : null];
                    }
                }
                $valor = fn(array $l, ?int $c) => $c === null ? '' : $limparCelulaEdi($l[$c] ?? '');

                // Data de geração da planilha (vira a data da versão no histórico)
                $geracaoObj = null;
                if ($cGeracao !== null) {
                    foreach ($planilha['linhas'] as $l) {
                        $geracaoObj = parseDataPlanilhaEdi($valor($l, $cGeracao));
                        if ($geracaoObj !== null) { break; }
                    }
                }
                $eventoPadrao = 'EDI ' . ($geracaoObj ?? new DateTimeImmutable('today'))->format('d/m/Y');

                // 1ª passada: valida tudo antes de mexer no banco
                $entradas = [];
                $indiceEntrada = []; // material|data|evento => posição (soma as linhas do mesmo dia)
                $foraDoProjeto = 0;
                // Data retroativa (antes de hoje): a linha do arquivo NÃO é importada
                // (só avisa, não bloqueia a importação)
                $hojeEdi = (new DateTimeImmutable('today', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d');
                $retroativasArquivo = 0;
                $modelosNaoAchados = [];
                $cacheDadosBom = [];
                foreach ($planilha['linhas'] as $i => $l) {
                    $linhaNum = $i + 2;
                    if (count(array_filter($l, fn($v) => trim((string) $v) !== '')) === 0) {
                        continue;
                    }
                    $modeloArquivo = $valor($l, $cModelo);
                    $material = $valor($l, $cMaterial);
                    $modeloBom = null;
                    if ($modeloArquivo !== '') {
                        $chaveModeloArquivo = normalizarModeloImportacaoEdi($modeloArquivo);
                        $plantaArquivoLinha = $cPlanta !== null ? normalizarPlantaMrp($valor($l, $cPlanta)) : '';
                        $achado = ($plantaArquivoLinha !== '' ? ($mapaModeloPlanta[$chaveModeloArquivo . '|' . $plantaArquivoLinha] ?? null) : null)
                            ?? $mapaModelos[$chaveModeloArquivo] ?? $mapaMateriaisBom[$chaveModeloArquivo] ?? null;
                        if ($achado === null && !empty($modelosImportacao) && !isset($modelosImportacao[$chaveModeloArquivo])) {
                            $foraDoProjeto++;
                            continue;
                        }
                        if ($achado === null) {
                            // Modelo fora da BOM: só ignora a linha (aviso), NÃO bloqueia a importação
                            $modelosNaoAchados[trim($modeloArquivo)] = true;
                            continue;
                        }
                        $material = $achado['material'];
                        $modeloBom = $achado['modelo'];
                    }
                    if ($material === '') {
                        $erros++;
                        $mensagens[] = "⚠️ Linha $linhaNum ignorada: sem modelo/material.";
                        continue;
                    }
                    if (!array_key_exists($material, $cacheDadosBom)) {
                        $cacheDadosBom[$material] = buscarDadosBom($conn, [$material])[$material] ?? ['pn' => null, 'tipo' => null, 'projeto' => null, 'modelo' => null];
                    }
                    $bom = $cacheDadosBom[$material];
                    if ($projetoImportacao !== '' && mb_strtoupper(trim((string) $bom['projeto'])) !== mb_strtoupper($projetoImportacao)) {
                        $foraDoProjeto++;
                        continue;
                    }
                    if (!empty($modelosImportacao)) {
                        $modeloLinha = normalizarModeloImportacaoEdi($modeloArquivo !== '' ? $modeloArquivo : (string) ($modeloBom ?? $bom['modelo'] ?? ''));
                        if (!isset($modelosImportacao[$modeloLinha])) {
                            $foraDoProjeto++;
                            continue;
                        }
                    }
                    $quantidade = parseQuantidadeEdi($valor($l, $cQtd));
                    $dataTexto = $valor($l, $cData);
                    if ($dataTexto === '') {
                        $dataTexto = $valor($l, $cDataEntrega);
                    }
                    $dataObj = parseDataPlanilhaEdi($dataTexto);
                    $periodo = $dataObj !== null ? calcularSemanaEAno($dataObj) : null;
                    if ($quantidade === null || $periodo === null) {
                        $erros++;
                        $mensagens[] = "⚠️ Linha $linhaNum ignorada: " . ($quantidade === null ? "quantidade '" . $valor($l, $cQtd) . "' inválida." : "data '" . $dataTexto . "' inválida (use dd/mm/aaaa).");
                        continue;
                    }
                    $pnCsv = $valor($l, $cPn);
                    $evento = $valor($l, $cEvento);
                    $dataIso = $dataObj->format('Y-m-d');
                    if ($dataIso < $hojeEdi) {
                        $retroativasArquivo++;
                        continue;
                    }
                    $eventoLinha = $evento;
                    $plantaLinha = $cPlanta !== null && $valor($l, $cPlanta) !== '' ? normalizarPlantaMrp($valor($l, $cPlanta)) : $plantaImportacao;
                    if ($eventoLinha === '' || ($ediTemPlanta && $plantaLinha === '')) {
                        $erros++;
                        $mensagens[] = "⚠️ Linha $linhaNum sem " . ($eventoLinha === '' ? 'evento' : 'planta') . '.';
                        continue;
                    }
                    // Várias linhas do mesmo dia (horários diferentes) viram uma só, somando a quantidade
                    $chaveDia = $material . '|' . $plantaLinha . '|' . $dataIso . '|' . $eventoLinha;
                    if (isset($indiceEntrada[$chaveDia])) {
                        $pos = $indiceEntrada[$chaveDia];
                        $entradas[$pos]['quantidade'] = (string) ((float) $entradas[$pos]['quantidade'] + (float) $quantidade);
                        continue;
                    }
                    $indiceEntrada[$chaveDia] = count($entradas);
                    $entradas[] = [
                        'pn2' => $bom['pn'] ?? ($pnCsv !== '' ? $pnCsv : null),
                        'material' => $material,
                        'marca' => $bom['tipo'],
                        'projeto' => $bom['projeto'],
                        'modelo' => $modeloBom ?? $bom['modelo'],
                        'evento' => $eventoLinha,
                        'semana' => $periodo['semana'],
                        'ano' => $periodo['ano'],
                        'quantidade' => $quantidade,
                        'data_inicio' => $dataIso,
                        'data_fim' => $dataIso,
                        'planta' => $plantaLinha,
                    ];
                }

                if ($foraDoProjeto > 0) {
                    $mensagens[] = "ℹ️ $foraDoProjeto linha(s) fora do filtro não importadas"
                        . ($projetoImportacao !== '' ? " (projeto: $projetoImportacao)" : '')
                        . (!empty($modelosImportacao) ? ' (modelo(s): ' . implode(', ', array_keys($modelosImportacao)) . ')' : '') . '.';
                }
                if ($retroativasArquivo > 0) {
                    $mensagens[] = "↩️ $retroativasArquivo linha(s) do arquivo com data retroativa (antes de " . (new DateTimeImmutable($hojeEdi))->format('d/m/Y') . ") não importadas — os pendentes retroativos que já estavam no EDI foram mantidos.";
                }
                if (!empty($modelosNaoAchados)) {
                    $lista = array_keys($modelosNaoAchados);
                    $mensagens[] = '⚠️ ' . count($lista) . ' modelo(s) não encontrado(s) na BOM (linhas ignoradas): ' . implode(', ', array_slice($lista, 0, 15)) . (count($lista) > 15 ? '…' : '');
                }

                // Linha com campo obrigatório faltando/inválido (data, modelo/material, evento,
                // planta, quantidade): bloqueia a importação inteira — nada é gravado.
                if ($erros > 0) {
                    $linhasMsg = array_values(array_filter($mensagens, fn($m) => str_starts_with($m, '⚠️ Linha')));
                    $outrasMsg = array_values(array_filter($mensagens, fn($m) => !str_starts_with($m, '⚠️ Linha')));
                    $mensagens = array_merge($outrasMsg, array_slice($linhasMsg, 0, 10));
                    if (count($linhasMsg) > 10) {
                        $mensagens[] = '… e mais ' . (count($linhasMsg) - 10) . ' linha(s) com problema.';
                    }
                    $mensagens[] = "❌ Importação bloqueada: $erros linha(s) com campo obrigatório faltando ou inválido (data, modelo/material, evento ou planta). Corrija o arquivo e importe de novo — nada foi alterado.";
                    $entradas = [];
                    $bloqueadaPorErro = true;
                }
                if (empty($entradas)) {
                    if (empty($bloqueadaPorErro)) {
                        $mensagens[] = '❌ Nenhuma linha válida no arquivo — nada foi alterado.';
                    }
                } else {
                    aplicarNomesPorModeloEdi($conn, $entradas); // Projeto/Tipo pela coluna Modelo da BOM
                    $materiaisArquivo = array_values(array_unique(array_column($entradas, 'material')));
                    $pendentesApagados = 0;
                    $puladosAtendidos = 0;
                    mysqli_begin_transaction($conn);
                    try {
                        $versaoId = criarVersaoEdi($conn, $geracaoObj ? $geracaoObj->format('Y-m-d') : null, $nomeArquivo);
                        fotografarEdi($conn, $versaoId, 'antes', $materiaisArquivo);

                        $atendidosChave = [];
                        // Substitui os pendentes POR PLANTA: importar o EDI da 2401 só troca
                        // os pendentes da 2401 (e os antigos sem planta) — a 2402 fica intacta.
                        // Arquivo sem planta: troca todos os pendentes do material (como antes).
                        $materiaisPorPlanta = [];
                        foreach ($entradas as $eImp) {
                            $materiaisPorPlanta[$eImp['planta']][$eImp['material']] = true;
                        }
                        foreach ($materiaisPorPlanta as $plantaDel => $matsPlanta) {
                            foreach (array_chunk(array_keys($matsPlanta), 400) as $bloco) {
                                $ph = implode(',', array_fill(0, count($bloco), '?'));
                                $tiposBloco = str_repeat('s', count($bloco));
                                if (!$substituirPendentes) {
                                    continue;
                                }
                                $filtroPlanta = '';
                                $paramsDel = $bloco;
                                if ($ediTemPlanta && $plantaDel !== '') {
                                    $filtroPlanta = " AND (planta IS NULL OR TRIM(planta) = '' OR TRIM(planta) = ?)";
                                    $paramsDel[] = $plantaDel;
                                }
                                // Pendente RETROATIVO (data antes de hoje) não é apagado: fica como está.
                                // Só os pendentes de hoje em diante são substituídos pelo arquivo.
                                $paramsDel[] = $hojeEdi;
                                $stmtDel = mysqli_prepare($conn, "DELETE FROM edi WHERE COALESCE(atendido, 0) = 0 AND TRIM(material) IN ($ph)" . $filtroPlanta . " AND data_inicio >= ?");
                                mysqli_stmt_bind_param($stmtDel, str_repeat('s', count($paramsDel)), ...$paramsDel);
                                mysqli_stmt_execute($stmtDel);
                                $pendentesApagados += max(0, mysqli_stmt_affected_rows($stmtDel));
                                mysqli_stmt_close($stmtDel);

                                $colPlantaAt = $ediTemPlanta ? "TRIM(COALESCE(planta, ''))" : "''";
                                $stmtAt = mysqli_prepare($conn, "SELECT TRIM(material) AS material, $colPlantaAt AS planta, data_inicio FROM edi WHERE COALESCE(atendido, 0) = 1 AND TRIM(material) IN ($ph)");
                                mysqli_stmt_bind_param($stmtAt, $tiposBloco, ...$bloco);
                                mysqli_stmt_execute($stmtAt);
                                foreach (mysqli_fetch_all(mysqli_stmt_get_result($stmtAt), MYSQLI_ASSOC) as $a) {
                                    $atendidosChave[$a['material'] . '|' . normalizarPlantaMrp($a['planta']) . '|' . $a['data_inicio']] = true;
                                }
                                mysqli_stmt_close($stmtAt);
                            }
                        }
                        // Já consumido = Atendido na mesma data: da mesma planta ou antigo sem planta.
                        // Linha do arquivo sem planta: qualquer Atendido do material na data.
                        $atendidoQualquerPlanta = [];
                        foreach (array_keys($atendidosChave) as $k) {
                            [$mK, , $dK] = explode('|', $k);
                            $atendidoQualquerPlanta[$mK . '|' . $dK] = true;
                        }
                        $jaAtendido = function (array $e) use ($atendidosChave, $atendidoQualquerPlanta): bool {
                            if ($e['planta'] === '') {
                                return isset($atendidoQualquerPlanta[$e['material'] . '|' . $e['data_inicio']]);
                            }
                            return isset($atendidosChave[$e['material'] . '|' . $e['planta'] . '|' . $e['data_inicio']])
                                || isset($atendidosChave[$e['material'] . '||' . $e['data_inicio']]);
                        };

                        $stmtInsert = $ediTemPlanta
                            ? mysqli_prepare($conn, "INSERT INTO edi (pn2, material, marca, projeto, modelo, evento, semana, quantidade, ano, data_fim, data_inicio, planta) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULLIF(?, ''))")
                            : mysqli_prepare($conn, "INSERT INTO edi (pn2, material, marca, projeto, modelo, evento, semana, quantidade, ano, data_fim, data_inicio) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                        foreach ($entradas as $e) {
                            if ($substituirPendentes && $jaAtendido($e)) {
                                $puladosAtendidos++;
                                $ignorados++;
                                registrarLinhaProcessada($linhasProcessadas, $totalProcessadas, $limiteExibicao, $e, 'ignorado');
                                continue;
                            }
                            if ($ediTemPlanta) {
                                mysqli_stmt_bind_param(
                                    $stmtInsert, "ssssssssisss",
                                    $e['pn2'], $e['material'], $e['marca'], $e['projeto'], $e['modelo'], $e['evento'],
                                    $e['semana'], $e['quantidade'], $e['ano'], $e['data_fim'], $e['data_inicio'], $e['planta']
                                );
                            } else {
                                mysqli_stmt_bind_param(
                                    $stmtInsert, "ssssssssiss",
                                    $e['pn2'], $e['material'], $e['marca'], $e['projeto'], $e['modelo'], $e['evento'],
                                    $e['semana'], $e['quantidade'], $e['ano'], $e['data_fim'], $e['data_inicio']
                                );
                            }
                            mysqli_stmt_execute($stmtInsert);
                            $importados++;
                            registrarLinhaProcessada($linhasProcessadas, $totalProcessadas, $limiteExibicao, $e, 'inserido');
                        }
                        mysqli_stmt_close($stmtInsert);

                        fotografarEdi($conn, $versaoId, 'depois', $materiaisArquivo);
                        mysqli_commit($conn);

                        if ($substituirPendentes) {
                            $mensagens[] = "🗑️ $pendentesApagados pendente(s) substituído(s) dos " . count($materiaisArquivo) . " material(is) do arquivo (Atendidos e pendentes retroativos mantidos).";
                        }
                        if ($puladosAtendidos > 0) {
                            $mensagens[] = "↪️ $puladosAtendidos linha(s) do arquivo puladas: mesma data de um EDI já Atendido.";
                        }
                        $plantasArquivo = array_values(array_filter(array_keys($materiaisPorPlanta), fn($pl) => $pl !== ''));
                        $mensagens[] = "✅ Importação concluída: $importados inserida(s), $erros erro(s)."
                            . ($plantasArquivo ? ' Planta: ' . implode(', ', $plantasArquivo) . '.' : ($ediTemPlanta ? ' (sem planta)' : ''))
                            . ($versaoId ? ' Versão guardada no Histórico EDI.' : (historicoEdiDisponivel($conn) ? '' : ' (Histórico EDI ainda não ativado — rode o SQL das tabelas.)'));

                        // Aviso: EDI numa planta que a BOM do material não tem — importado,
                        // mas a demanda NÃO entra no Planejamento / Evolução (não acha componente).
                        $semBomPlanta = ediSemBomNaPlanta($conn, $entradas);
                        if (!empty($semBomPlanta)) {
                            $itensAviso = array_map(function ($p) {
                                return $p['material'] . ($p['modelo'] !== '' ? ' (' . $p['modelo'] . ')' : '')
                                    . ' planta ' . $p['planta'] . ' — ' . number_format($p['quantidade'], 0, ',', '.') . ' un'
                                    . ($p['plantas_bom'] !== '' ? ', BOM só tem ' . $p['plantas_bom'] : ', material sem linha ativa na BOM');
                            }, array_slice($semBomPlanta, 0, 20));
                            $mensagens[] = '⚠️ ATENÇÃO: ' . count($semBomPlanta) . ' material(is) com EDI numa planta que não está na BOM — foi importado, mas a demanda NÃO entra no Planejamento nem na Evolução até a BOM ter essa planta (ou o EDI ser corrigido): '
                                . implode('; ', $itensAviso) . (count($semBomPlanta) > 20 ? '; …' : '') . '.';
                        }
                    } catch (Throwable $erroImport) {
                        mysqli_rollback($conn);
                        $mensagens[] = '❌ Erro na importação — nada foi alterado: ' . $erroImport->getMessage();
                    }
                }
            }
        }
    }
}

// Explode a BOM do "material" do evento EDI e reflete a demanda no estoque de
// cada componente:
//   - $tornandoAtendido = true  (Pendente -> Atendido): para cada componente
//     ativo (mrp <> 'N') ligado a esse material, subtrai quantidade_edi ×
//     consumo, gravando uma linha NEGATIVA com origem = 'demanda_edi'
//     (ligada ao evento via origem_edi_id). Essas linhas NUNCA são apagadas
//     nem editadas depois — são o histórico permanente usado pela coluna
//     "Demanda" em estoque.php.
//   - $tornandoAtendido = false (Atendido -> Pendente / reabrir): devolve ao
//     estoque físico o que ainda estiver pendente de devolução para esse
//     evento, componente a componente, gravando uma linha POSITIVA de
//     COMPENSAÇÃO com origem = 'reversao_edi' — sem tocar nas linhas
//     'demanda_edi' originais. Resultado: o "Total" do Estoque (soma de
//     todas as origens) volta a refletir o saldo físico real, mas a
//     "Demanda" (soma só de 'demanda_edi') continua acumulando e nunca
//     diminui, mesmo se o evento for reaberto depois.
// Calculado usando o mesmo padrão de explosão de BOM já usado em
// evolucao_geral.php / detalhe_componente.php / parametros_compra.php.
// Busca, numa única consulta (IN), a descrição já cadastrada de vários
// componentes de uma vez — evita 1 consulta por componente (era o principal
// motivo do botão Pendente/Atendido demorar vários segundos em EDIs cuja BOM
// tem muitos componentes: antes eram 2 idas ao banco por componente).
function buscarDescricoesEstoque(mysqli $conn, array $codigos): array
{
    $codigos = array_values(array_unique(array_filter($codigos, fn($c) => $c !== '')));
    if (empty($codigos)) {
        return [];
    }
    $placeholders = implode(',', array_fill(0, count($codigos), '?'));
    $tipos = str_repeat('s', count($codigos));
    $stmt = mysqli_prepare($conn, "
        SELECT codigo_componente, MAX(descricao) AS descricao
        FROM estoque
        WHERE codigo_componente IN ($placeholders)
        GROUP BY codigo_componente
    ");
    mysqli_stmt_bind_param($stmt, $tipos, ...$codigos);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $mapa = [];
    while ($linha = mysqli_fetch_assoc($res)) {
        $mapa[$linha['codigo_componente']] = $linha['descricao'];
    }
    mysqli_stmt_close($stmt);
    return $mapa;
}

function aplicarDemandaEdiNoEstoque(mysqli $conn, int $idEdi, string $material, float $quantidadeEdi, bool $tornandoAtendido): void
{
    $material = trim($material);
    if ($material === '' || $idEdi <= 0) {
        return;
    }

    // Planta do evento EDI: a baixa no estoque vai pra mesma planta
    $plantaEdi = null;
    if (tabelaTemColunaMrp($conn, 'edi', 'planta')) {
        $stmtPl = mysqli_prepare($conn, "SELECT NULLIF(TRIM(planta), '') AS planta FROM edi WHERE _tidb_rowid = ?");
        mysqli_stmt_bind_param($stmtPl, 'i', $idEdi);
        mysqli_stmt_execute($stmtPl);
        $plantaEdi = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtPl))['planta'] ?? null;
        mysqli_stmt_close($stmtPl);
    }
    $plantaSql = $plantaEdi === null ? 'NULL' : "'" . mysqli_real_escape_string($conn, normalizarPlantaMrp($plantaEdi)) . "'";

    if ($tornandoAtendido) {
        if ($quantidadeEdi <= 0) {
            return;
        }
        // EDI com planta só baixa as linhas da BOM da mesma planta (ou sem planta)
        $filtroPlantaBom = ($plantaEdi !== null && tabelaTemColunaMrp($conn, 'bomnova', 'planta'))
            ? " AND (NULLIF(TRIM(b.planta), '') IS NULL OR TRIM(b.planta) = ?)" : '';
        $stmtBom = mysqli_prepare($conn, "
            SELECT TRIM(b.codigo_componente) AS codigo_componente,
                   COALESCE(CAST(NULLIF(REPLACE(TRIM(b.consumo), ',', '.'), '') AS DECIMAL(18,6)), 0) AS consumo
            FROM bomnova b
            WHERE TRIM(b.material) = ? AND (b.mrp IS NULL OR UPPER(TRIM(b.mrp)) <> 'N')" . $filtroPlantaBom . "
        ");
        if ($filtroPlantaBom !== '') {
            $plantaEdiNorm = normalizarPlantaMrp($plantaEdi);
            mysqli_stmt_bind_param($stmtBom, 'ss', $material, $plantaEdiNorm);
        } else {
            mysqli_stmt_bind_param($stmtBom, 's', $material);
        }
        mysqli_stmt_execute($stmtBom);
        $resBom = mysqli_stmt_get_result($stmtBom);
        $itensBom = mysqli_fetch_all($resBom, MYSQLI_ASSOC);
        mysqli_stmt_close($stmtBom);

        // Monta a lista de linhas a inserir primeiro (sem tocar no banco),
        // depois busca todas as descrições de uma vez e grava tudo num único
        // INSERT com múltiplas linhas — bem mais rápido que 1 SELECT + 1
        // INSERT por componente.
        $linhasParaInserir = [];
        foreach ($itensBom as $linhaBom) {
            $codigoComponente = $linhaBom['codigo_componente'];
            $consumo = (float) $linhaBom['consumo'];
            if ($codigoComponente === '' || $consumo <= 0) {
                continue;
            }
            $quantidadeSubtrair = $quantidadeEdi * $consumo;
            if ($quantidadeSubtrair <= 0) {
                continue;
            }
            $linhasParaInserir[$codigoComponente] = -$quantidadeSubtrair;
        }

        if (empty($linhasParaInserir)) {
            return;
        }

        $descricoes = buscarDescricoesEstoque($conn, array_keys($linhasParaInserir));

        $partes = [];
        foreach ($linhasParaInserir as $codigoComponente => $estoqueNegativo) {
            $descricao = $descricoes[$codigoComponente] ?? null;
            $descricaoSql = $descricao === null ? 'NULL' : "'" . mysqli_real_escape_string($conn, (string) $descricao) . "'";
            $partes[] = "('" . mysqli_real_escape_string($conn, (string) $codigoComponente) . "', "
                . $descricaoSql . ", " . (float) $estoqueNegativo . ", " . $plantaSql . ", 'demanda_edi', " . $idEdi . ")";
        }

        $sqlInsereLote = "INSERT INTO estoque (codigo_componente, descricao, estoque, planta, origem, origem_edi_id) VALUES "
            . implode(', ', $partes);
        mysqli_query($conn, $sqlInsereLote);
    } else {
        $stmtNet = mysqli_prepare($conn, "
            SELECT codigo_componente, NULLIF(TRIM(COALESCE(planta, '')), '') AS planta, SUM(COALESCE(CAST(estoque AS DECIMAL(18,4)), 0)) AS saldo
            FROM estoque
            WHERE origem_edi_id = ? AND origem IN ('demanda_edi', 'reversao_edi')
            GROUP BY codigo_componente, NULLIF(TRIM(COALESCE(planta, '')), '')
        ");
        mysqli_stmt_bind_param($stmtNet, 'i', $idEdi);
        mysqli_stmt_execute($stmtNet);
        $pendentes = mysqli_fetch_all(mysqli_stmt_get_result($stmtNet), MYSQLI_ASSOC);
        mysqli_stmt_close($stmtNet);

        $devolucoes = [];
        foreach ($pendentes as $linhaPendente) {
            $codigoComponente = $linhaPendente['codigo_componente'];
            $saldo = (float) $linhaPendente['saldo'];
            // saldo negativo = ainda falta devolver |saldo| ao estoque físico
            if ($saldo >= -0.0001) {
                continue;
            }
            $devolucoes[] = ['codigo' => $codigoComponente, 'planta' => $linhaPendente['planta'], 'qtd' => -$saldo];
        }

        if (empty($devolucoes)) {
            return;
        }

        $descricoes = buscarDescricoesEstoque($conn, array_column($devolucoes, 'codigo'));

        $partes = [];
        foreach ($devolucoes as $dev) {
            $codigoComponente = $dev['codigo'];
            $descricao = $descricoes[$codigoComponente] ?? null;
            $descricaoSql = $descricao === null ? 'NULL' : "'" . mysqli_real_escape_string($conn, (string) $descricao) . "'";
            $plantaDevSql = $dev['planta'] === null ? 'NULL' : "'" . mysqli_real_escape_string($conn, (string) $dev['planta']) . "'";
            $partes[] = "('" . mysqli_real_escape_string($conn, (string) $codigoComponente) . "', "
                . $descricaoSql . ", " . (float) $dev['qtd'] . ", " . $plantaDevSql . ", 'reversao_edi', " . $idEdi . ")";
        }

        $sqlInsereLote = "INSERT INTO estoque (codigo_componente, descricao, estoque, planta, origem, origem_edi_id) VALUES "
            . implode(', ', $partes);
        mysqli_query($conn, $sqlInsereLote);
    }
}

// Chamado depois que a QUANTIDADE de um evento EDI já existente é editada
// (tanto pelo duplo clique quanto pelo formulário de edição completa). Se o
// evento já estiver marcado Atendido, o valor subtraído do estoque tinha
// ficado baseado na quantidade ANTIGA — aqui ele é recalculado do zero:
// reverte 100% do que estava lançado pra esse evento (como se tivesse
// reaberto) e relança já com a quantidade nova (como se tivesse marcado
// Atendido de novo). Se o evento estiver Pendente, não há nada no estoque
// pra corrigir ainda, então não faz nada.
function sincronizarQuantidadeEdiNoEstoque(mysqli $conn, int $idEdi): void
{
    $stmt = mysqli_prepare($conn, "SELECT material, quantidade, atendido FROM edi WHERE _tidb_rowid = ?");
    mysqli_stmt_bind_param($stmt, 'i', $idEdi);
    mysqli_stmt_execute($stmt);
    $item = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);

    if (!$item || (int) $item['atendido'] !== 1) {
        return;
    }

    $material = (string) ($item['material'] ?? '');
    $quantidadeAtual = (float) ($item['quantidade'] ?? 0);

    mysqli_begin_transaction($conn);
    try {
        aplicarDemandaEdiNoEstoque($conn, $idEdi, $material, $quantidadeAtual, false); // zera o que estava lançado
        aplicarDemandaEdiNoEstoque($conn, $idEdi, $material, $quantidadeAtual, true);  // relança com a quantidade nova
        mysqli_commit($conn);
    } catch (Throwable $e) {
        mysqli_rollback($conn);
    }
}

// Alternar o status "atendido" de um evento EDI, sem apagar a linha
//
// Versão AJAX: mesma lógica acima, mas responde em JSON pra atualizar o
// botão sem recarregar a página.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'ajax_alternar_atendido') {
    header('Content-Type: application/json; charset=UTF-8');
    if (!ehComprador()) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'erro' => 'Você está como Visualizador e não pode editar.']);
        exit;
    }

    $idAlternar = (int) ($_POST['id'] ?? 0);
    if ($idAlternar <= 0) {
        echo json_encode(['ok' => false, 'erro' => 'Requisição inválida.']);
        exit;
    }

    // Busca material/quantidade/estado ANTES de alternar, pra saber a direção
    // da transição (virando Atendido ou reabrindo) antes de mexer no estoque.
    $stmtAntes = mysqli_prepare($conn, "SELECT material, quantidade, atendido FROM edi WHERE _tidb_rowid = ?");
    mysqli_stmt_bind_param($stmtAntes, 'i', $idAlternar);
    mysqli_stmt_execute($stmtAntes);
    $itemAntes = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtAntes));
    mysqli_stmt_close($stmtAntes);

    if (!$itemAntes) {
        echo json_encode(['ok' => false, 'erro' => 'Registro não encontrado.']);
        exit;
    }

    $tornandoAtendido = (int) $itemAntes['atendido'] !== 1;

    mysqli_begin_transaction($conn);
    try {
        $stmtToggle = mysqli_prepare($conn, "UPDATE edi SET atendido = IF(atendido = 1, 0, 1) WHERE _tidb_rowid = ?");
        mysqli_stmt_bind_param($stmtToggle, 'i', $idAlternar);
        mysqli_stmt_execute($stmtToggle);
        mysqli_stmt_close($stmtToggle);

        aplicarDemandaEdiNoEstoque(
            $conn,
            $idAlternar,
            (string) ($itemAntes['material'] ?? ''),
            (float) ($itemAntes['quantidade'] ?? 0),
            $tornandoAtendido
        );

        mysqli_commit($conn);
    } catch (Throwable $e) {
        mysqli_rollback($conn);
        echo json_encode(['ok' => false, 'erro' => 'Erro ao atualizar estoque: ' . $e->getMessage()]);
        exit;
    }

    $novoAtendido = $tornandoAtendido;
    echo json_encode([
        'ok' => true,
        'atendido' => $novoAtendido,
        'texto' => $novoAtendido ? 'Atendido' : 'Pendente',
        'classe' => $novoAtendido ? 'is-atendido' : 'is-pendente',
        'title' => $novoAtendido ? 'Clique para reabrir' : 'Clique para marcar como atendido',
    ]);
    exit;
}

// Exclui um evento EDI específico (apaga a linha da tabela "edi"). Não mexe
// na programação (independente do EDI), mas apaga também as linhas de
// estoque geradas por ESSE evento (origem_edi_id) — tanto a demanda original
// ('demanda_edi') quanto qualquer reversão ('reversao_edi') — pra não deixar
// no estoque um desconto "órfão" de um evento que nem existe mais.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'excluir_evento_edi') {
    exigirComprador();
    $idExcluir = (int) ($_POST['id'] ?? 0);
    if ($idExcluir > 0) {
        $linhaHistExcluir = linhaEdiParaHistorico($conn, $idExcluir);
        mysqli_begin_transaction($conn);
        try {
            $stmtExcluirEstoqueEdi = mysqli_prepare($conn, "DELETE FROM estoque WHERE origem_edi_id = ?");
            mysqli_stmt_bind_param($stmtExcluirEstoqueEdi, 'i', $idExcluir);
            mysqli_stmt_execute($stmtExcluirEstoqueEdi);
            mysqli_stmt_close($stmtExcluirEstoqueEdi);

            $stmtExcluir = mysqli_prepare($conn, "DELETE FROM edi WHERE _tidb_rowid = ?");
            mysqli_stmt_bind_param($stmtExcluir, 'i', $idExcluir);
            mysqli_stmt_execute($stmtExcluir);
            mysqli_stmt_close($stmtExcluir);

            mysqli_commit($conn);
            registrarAjusteEdi($conn, $linhaHistExcluir, 'exclusao', 'quantidade', isset($linhaHistExcluir['quantidade']) ? (float) $linhaHistExcluir['quantidade'] : null, null);
        } catch (Throwable $e) {
            mysqli_rollback($conn);
        }
    }

    header('Location: edi.php?' . http_build_query([
        'pagina'   => $_POST['pagina_atual'] ?? 1,
        'busca'    => $_POST['busca_atual'] ?? '',
        'ano'      => $_POST['ano_atual'] ?? '',
        'projeto'  => $_POST['projeto_atual'] ?? '',
        'modelo'   => $_POST['modelo_atual'] ?? '',
        'evento'  => $_POST['evento_atual'] ?? '',
        'planta'  => $_POST['planta_atual'] ?? '',
        'filtro'   => $_POST['filtro_atual'] ?? '',
        'excluido' => 1,
    ]));
    exit;
}

// Mantido como fallback caso o JS não carregue (reload completo da página).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'alternar_atendido') {
    exigirComprador();
    $idAlternar = (int) ($_POST['id'] ?? 0);
    if ($idAlternar > 0) {
        $stmtAntesFallback = mysqli_prepare($conn, "SELECT material, quantidade, atendido FROM edi WHERE _tidb_rowid = ?");
        mysqli_stmt_bind_param($stmtAntesFallback, 'i', $idAlternar);
        mysqli_stmt_execute($stmtAntesFallback);
        $itemAntesFallback = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtAntesFallback));
        mysqli_stmt_close($stmtAntesFallback);

        if ($itemAntesFallback) {
            $tornandoAtendidoFallback = (int) $itemAntesFallback['atendido'] !== 1;

            mysqli_begin_transaction($conn);
            try {
                $stmtToggle = mysqli_prepare($conn, "UPDATE edi SET atendido = IF(atendido = 1, 0, 1) WHERE _tidb_rowid = ?");
                mysqli_stmt_bind_param($stmtToggle, 'i', $idAlternar);
                mysqli_stmt_execute($stmtToggle);
                mysqli_stmt_close($stmtToggle);

                aplicarDemandaEdiNoEstoque(
                    $conn,
                    $idAlternar,
                    (string) ($itemAntesFallback['material'] ?? ''),
                    (float) ($itemAntesFallback['quantidade'] ?? 0),
                    $tornandoAtendidoFallback
                );

                mysqli_commit($conn);
            } catch (Throwable $e) {
                mysqli_rollback($conn);
            }
        }
    }

    header('Location: edi.php?' . http_build_query([
        'pagina'  => $_POST['pagina_atual'] ?? 1,
        'busca'   => $_POST['busca_atual'] ?? '',
        'ano'     => $_POST['ano_atual'] ?? '',
        'projeto' => $_POST['projeto_atual'] ?? '',
        'modelo'  => $_POST['modelo_atual'] ?? '',
        'evento'  => $_POST['evento_atual'] ?? '',
        'planta'  => $_POST['planta_atual'] ?? '',
        'filtro'  => $_POST['filtro_atual'] ?? '',
    ]) . '#linha-' . $idAlternar);
    exit;
}

// Inclusão manual de um novo evento EDI direto pelo site, sem CSV.
// Semana/Ano são calculados a partir da data digitada (caminho inverso do
// que já usávamos antes — agora a data é o dado de entrada, não a semana).
// ---------- Atualizar PN / Tipo / Projeto de todos os EDIs pela BOM ----------
// Regrava nos EDIs já existentes o PN, Tipo (coluna "marca" no banco) e Projeto
// vindos da BOM, material a material. Onde a BOM não tiver o dado, mantém o que
// já estava. Útil depois de mudar a BOM, e pra acertar EDIs antigos (que tinham
// esses campos digitados/importados) — também deixa o filtro de Projeto certo.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'sincronizar_bom_edi') {
    exigirComprador();
    $resMateriaisEdi = mysqli_query($conn, "SELECT DISTINCT TRIM(material) AS material FROM edi WHERE material IS NOT NULL AND TRIM(material) <> ''");
    $materiaisEdi = [];
    while ($l = mysqli_fetch_assoc($resMateriaisEdi)) { $materiaisEdi[] = $l['material']; }
    $dadosBomTodos = buscarDadosBom($conn, $materiaisEdi);
    $linhasSync = 0;
    $semBom = 0;
    $stmtSync = mysqli_prepare($conn, "UPDATE edi SET pn2 = COALESCE(?, pn2), marca = COALESCE(?, marca), projeto = COALESCE(?, projeto), modelo = COALESCE(?, modelo) WHERE TRIM(material) = ?");
    foreach ($dadosBomTodos as $mat => $d) {
        if ($d['pn'] === null && $d['tipo'] === null && $d['projeto'] === null && $d['modelo'] === null) {
            $semBom++;
            continue;
        }
        mysqli_stmt_bind_param($stmtSync, 'sssss', $d['pn'], $d['tipo'], $d['projeto'], $d['modelo'], $mat);
        mysqli_stmt_execute($stmtSync);
        $linhasSync += max(0, mysqli_stmt_affected_rows($stmtSync));
    }
    mysqli_stmt_close($stmtSync);
    // Depois do material, Projeto/Tipo pela coluna Modelo (prevalece)
    $resModelosEdi = mysqli_query($conn, "SELECT DISTINCT UPPER(TRIM(modelo)) AS modelo FROM edi WHERE modelo IS NOT NULL AND TRIM(modelo) <> ''");
    $modelosEdi = [];
    while ($resModelosEdi && ($l = mysqli_fetch_assoc($resModelosEdi))) { $modelosEdi[] = $l['modelo']; }
    $stmtSyncMod = mysqli_prepare($conn, "UPDATE edi SET projeto = COALESCE(?, projeto), marca = COALESCE(?, marca) WHERE UPPER(TRIM(modelo)) = ?");
    foreach (nomesBomPorModelo($conn, $modelosEdi) as $mod => $n) {
        $modS = (string) $mod;
        mysqli_stmt_bind_param($stmtSyncMod, 'sss', $n['projeto'], $n['tipo'], $modS);
        mysqli_stmt_execute($stmtSyncMod);
        $linhasSync += max(0, mysqli_stmt_affected_rows($stmtSyncMod));
    }
    mysqli_stmt_close($stmtSyncMod);
    header('Location: edi.php?' . http_build_query(['flash' => 'sync_bom', 'sync_linhas' => $linhasSync, 'sync_sem_bom' => $semBom]));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'inserir_manual') {
    exigirComprador();
    $materialManual = trim($_POST['material_manual'] ?? '');
    // PN, Tipo, Projeto e Modelo não são digitados: vêm da BOM pelo material
    $dadosBomManual = buscarDadosBom($conn, [$materialManual])[$materialManual] ?? ['pn' => null, 'tipo' => null, 'projeto' => null, 'modelo' => null];
    $pn2Manual = $dadosBomManual['pn'];
    $marcaManual = $dadosBomManual['tipo'];
    $projetoManual = $dadosBomManual['projeto'];
    $modeloManual = $dadosBomManual['modelo']; // Modelo vem da BOM
    // Projeto/Tipo pela coluna Modelo da BOM (prevalece sobre o material)
    $nomeModeloManual = nomesBomPorModelo($conn, [(string) $modeloManual])[mb_strtoupper(trim((string) $modeloManual), 'UTF-8')] ?? null;
    if ($nomeModeloManual) {
        $projetoManual = $nomeModeloManual['projeto'] ?? $projetoManual;
        $marcaManual = $nomeModeloManual['tipo'] ?? $marcaManual;
    }
    $eventoManual = trim($_POST['evento_manual'] ?? '');
    $plantaManual = $ediTemPlanta ? normalizarPlantaMrp((string) ($_POST['planta_manual'] ?? '')) : '';
    $dataManualTexto = trim($_POST['data_manual'] ?? '');
    $quantidadeManual = parseQuantidadeEdi(trim($_POST['quantidade_manual'] ?? ''));
    $dataManualObj = $dataManualTexto !== '' ? parseDataEdi($dataManualTexto) : null;
    $periodoManual = $dataManualObj !== null ? calcularSemanaEAno($dataManualObj) : null;

    $flash = 'erro_dados';
    $hojeManualEdi = (new DateTimeImmutable('today', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d');
    // Administrador pode lançar evento retroativo
    if ($dataManualObj !== null && $dataManualObj->format('Y-m-d') < $hojeManualEdi && !ehAdministrador()) {
        $flash = 'erro_retroativa';
        $materialManual = ''; // não inclui
    }
    // Planta obrigatória também no lançamento manual
    if ($materialManual !== '' && $eventoManual !== '' && $quantidadeManual !== null && $periodoManual !== null && (!$ediTemPlanta || $plantaManual !== '')) {
        $dataInicioManual = $dataManualObj->format('Y-m-d');
        if ($ediTemPlanta) {
            $stmtInsManual = mysqli_prepare($conn, "INSERT INTO edi (pn2, material, marca, projeto, modelo, evento, semana, quantidade, ano, data_fim, data_inicio, planta) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULLIF(?, ''))");
            mysqli_stmt_bind_param(
                $stmtInsManual, "ssssssidisss",
                $pn2Manual, $materialManual, $marcaManual, $projetoManual, $modeloManual, $eventoManual,
                $periodoManual['semana'], $quantidadeManual, $periodoManual['ano'], $dataInicioManual, $dataInicioManual, $plantaManual
            );
        } else {
            $stmtInsManual = mysqli_prepare($conn, "INSERT INTO edi (pn2, material, marca, projeto, modelo, evento, semana, quantidade, ano, data_fim, data_inicio) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            mysqli_stmt_bind_param(
                $stmtInsManual, "ssssssidiss",
                $pn2Manual, $materialManual, $marcaManual, $projetoManual, $modeloManual, $eventoManual,
                $periodoManual['semana'], $quantidadeManual, $periodoManual['ano'], $dataInicioManual, $dataInicioManual
            );
        }
        mysqli_stmt_execute($stmtInsManual);
        mysqli_stmt_close($stmtInsManual);
        registrarAjusteEdi($conn, [
            'id' => 0, 'material' => $materialManual, 'modelo' => $modeloManual, 'projeto' => $projetoManual,
            'evento' => $eventoManual, 'data_inicio' => $dataInicioManual,
        ], 'inclusao', 'quantidade', null, (float) $quantidadeManual);
        $flash = 'inserido';
    }

    header('Location: edi.php?' . http_build_query([
        'pagina'  => $_POST['pagina_atual'] ?? 1,
        'busca'   => $_POST['busca_atual'] ?? '',
        'ano'     => $_POST['ano_atual'] ?? '',
        'projeto' => $_POST['projeto_atual'] ?? '',
        'modelo'  => $_POST['modelo_atual'] ?? '',
        'evento'  => $_POST['evento_atual'] ?? '',
        'planta'  => $_POST['planta_atual'] ?? '',
        'filtro'  => $_POST['filtro_atual'] ?? '',
        'flash'   => $flash,
    ]));
    exit;
}

// Edição direta de data e quantidade de um evento EDI já existente, sem CSV.
// A data digitada aqui recalcula sozinha a semana e o ano (mesma regra
// inversa usada na importação/cadastro manual) — não precisa mais editar
// esses dois campos separadamente.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'ajax_editar_campo') {
    header('Content-Type: application/json; charset=UTF-8');
    if (!ehComprador()) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'erro' => 'Você está como Visualizador e não pode editar.']);
        exit;
    }

    $id = (int) ($_POST['id'] ?? 0);
    $campo = (string) ($_POST['campo'] ?? '');
    $valor = trim((string) ($_POST['valor'] ?? ''));

    if ($id <= 0 || !in_array($campo, ['data', 'quantidade', 'modelo', 'evento', 'material', 'planta'], true) || ($campo === 'planta' && !$ediTemPlanta)) {
        echo json_encode(['ok' => false, 'erro' => 'Requisição inválida.']);
        exit;
    }
    // Guarda a linha como estava, pro Histórico EDI registrar "de → para"
    $linhaHist = linhaEdiParaHistorico($conn, $id);

    if ($campo === 'material') {
        // Trocar o material com duplo clique (vale só pra essa linha). Se o EDI já
        // estiver Atendido, a baixa do estoque foi feita pelos componentes do material
        // antigo — então só deixa trocar depois de voltar pra Pendente.
        if ($valor === '') {
            echo json_encode(['ok' => false, 'erro' => 'O material não pode ficar vazio.']);
            exit;
        }
        $stmtAt = mysqli_prepare($conn, "SELECT COALESCE(atendido, 0) AS atendido FROM edi WHERE _tidb_rowid = ?");
        mysqli_stmt_bind_param($stmtAt, 'i', $id);
        mysqli_stmt_execute($stmtAt);
        $linhaAt = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtAt));
        mysqli_stmt_close($stmtAt);
        if (!$linhaAt) {
            echo json_encode(['ok' => false, 'erro' => 'Linha não encontrada.']);
            exit;
        }
        if ((int) $linhaAt['atendido'] === 1) {
            echo json_encode(['ok' => false, 'erro' => 'Este EDI está Atendido (o estoque já foi baixado pelo material atual). Volte para Pendente antes de trocar o material.']);
            exit;
        }
        $materialEditado = mb_substr($valor, 0, 100);
        $stmt = mysqli_prepare($conn, "UPDATE edi SET material = ? WHERE _tidb_rowid = ?");
        mysqli_stmt_bind_param($stmt, 'si', $materialEditado, $id);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        registrarAjusteEdi($conn, $linhaHist, 'edicao', 'material', $linhaHist['material'] ?? null, $materialEditado);
        echo json_encode(['ok' => true, 'exibido' => $materialEditado]);
        exit;
    }

    if ($campo === 'planta') {
        // Trocar a planta (duplo clique). Atendido já baixou o estoque na planta
        // antiga — só deixa trocar depois de voltar pra Pendente.
        $stmtAt = mysqli_prepare($conn, "SELECT COALESCE(atendido, 0) AS atendido FROM edi WHERE _tidb_rowid = ?");
        mysqli_stmt_bind_param($stmtAt, 'i', $id);
        mysqli_stmt_execute($stmtAt);
        $linhaAt = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtAt));
        mysqli_stmt_close($stmtAt);
        if (!$linhaAt) {
            echo json_encode(['ok' => false, 'erro' => 'Linha não encontrada.']);
            exit;
        }
        if ((int) $linhaAt['atendido'] === 1) {
            echo json_encode(['ok' => false, 'erro' => 'Este EDI está Atendido (o estoque já foi baixado na planta atual). Volte para Pendente antes de trocar a planta.']);
            exit;
        }
        $plantaEditada = mb_substr(normalizarPlantaMrp($valor), 0, 10);
        if ($plantaEditada === '') {
            echo json_encode(['ok' => false, 'erro' => 'A planta é obrigatória — informe a planta (ex.: 2401, 2402, 2403).']);
            exit;
        }
        $stmt = mysqli_prepare($conn, "UPDATE edi SET planta = NULLIF(?, '') WHERE _tidb_rowid = ?");
        mysqli_stmt_bind_param($stmt, 'si', $plantaEditada, $id);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        echo json_encode(['ok' => true, 'exibido' => $plantaEditada]);
        exit;
    }

    if ($campo === 'evento') {
        // Renomear o evento com duplo clique (vale só pra essa linha).
        if ($valor === '') {
            echo json_encode(['ok' => false, 'erro' => 'O evento não pode ficar vazio.']);
            exit;
        }
        $eventoEditado = mb_substr($valor, 0, 100);
        $stmt = mysqli_prepare($conn, "UPDATE edi SET evento = ? WHERE _tidb_rowid = ?");
        mysqli_stmt_bind_param($stmt, 'si', $eventoEditado, $id);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        registrarAjusteEdi($conn, $linhaHist, 'edicao', 'evento', $linhaHist['evento'] ?? null, $eventoEditado);
        echo json_encode(['ok' => true, 'exibido' => $eventoEditado]);
        exit;
    }

    if ($campo === 'quantidade') {
        $quantidadeEditada = parseQuantidadeEdi($valor);
        if ($quantidadeEditada === null) {
            echo json_encode(['ok' => false, 'erro' => 'Quantidade inválida.']);
            exit;
        }
        $stmt = mysqli_prepare($conn, "UPDATE edi SET quantidade = ? WHERE _tidb_rowid = ?");
        mysqli_stmt_bind_param($stmt, 'di', $quantidadeEditada, $id);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        sincronizarQuantidadeEdiNoEstoque($conn, $id);
        registrarAjusteEdi($conn, $linhaHist, 'edicao', 'quantidade', isset($linhaHist['quantidade']) ? (float) $linhaHist['quantidade'] : null, (float) $quantidadeEditada);
        echo json_encode(['ok' => true, 'exibido' => (string) $quantidadeEditada]);
        exit;
    }

    if ($campo === 'modelo') {
        // Modelo editado direto no EDI (duplo clique) vale só pra ESSA linha e
        // tem prioridade sobre a BOM. Se apagar (deixar vazio), volta a mostrar
        // o Modelo da BOM.
        $modeloEditado = $valor === '' ? null : mb_substr($valor, 0, 50);
        $stmt = mysqli_prepare($conn, "UPDATE edi SET modelo = ? WHERE _tidb_rowid = ?");
        mysqli_stmt_bind_param($stmt, 'si', $modeloEditado, $id);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        registrarAjusteEdi($conn, $linhaHist, 'edicao', 'modelo', $linhaHist['modelo'] ?? null, $modeloEditado);

        $exibidoModelo = $modeloEditado ?? '';
        if ($modeloEditado === null) {
            $stmtMat = mysqli_prepare($conn, "SELECT TRIM(material) AS material FROM edi WHERE _tidb_rowid = ?");
            mysqli_stmt_bind_param($stmtMat, 'i', $id);
            mysqli_stmt_execute($stmtMat);
            $matLinha = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtMat))['material'] ?? '';
            mysqli_stmt_close($stmtMat);
            if ($matLinha !== '') {
                $exibidoModelo = buscarDadosBom($conn, [$matLinha])[$matLinha]['modelo'] ?? '';
            }
        }
        echo json_encode(['ok' => true, 'exibido' => (string) $exibidoModelo]);
        exit;
    }

    // campo === 'data'
    $dataEditadaObj = parseDataEdi($valor);
    if ($dataEditadaObj === null) {
        echo json_encode(['ok' => false, 'erro' => 'Data inválida. Use dd/mm/aaaa.']);
        exit;
    }
    $periodoEditado = calcularSemanaEAno($dataEditadaObj);
    $novaData = $dataEditadaObj->format('Y-m-d');
    $stmt = mysqli_prepare($conn, "UPDATE edi SET data_inicio = ?, data_fim = ?, semana = ?, ano = ? WHERE _tidb_rowid = ?");
    mysqli_stmt_bind_param($stmt, 'ssiii', $novaData, $novaData, $periodoEditado['semana'], $periodoEditado['ano'], $id);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
    registrarAjusteEdi($conn, $linhaHist, 'edicao', 'data', $linhaHist['data_inicio'] ?? null, $novaData);
    echo json_encode(['ok' => true, 'exibido' => $dataEditadaObj->format('d/m/Y')]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'editar_registro') {
    exigirComprador();
    $idEditar = (int) ($_POST['id'] ?? 0);
    $dataEditadaBruta = trim($_POST['data_editada'] ?? '');
    $quantidadeEditada = parseQuantidadeEdi(trim($_POST['quantidade_editada'] ?? ''));
    $dataEditadaObj = parseDataEdi($dataEditadaBruta);
    $periodoEditado = $dataEditadaObj !== null ? calcularSemanaEAno($dataEditadaObj) : null;

    $flash = 'erro_dados';
    if ($idEditar > 0 && $periodoEditado !== null && $quantidadeEditada !== null) {
        $novaDataInicio = $dataEditadaObj->format('Y-m-d');
        // Data fim não é mais necessária — mantém igual à data início, só
        // por compatibilidade com a coluna que ainda existe na tabela.
        $novaDataFim = $novaDataInicio;

        $linhaHistEditar = linhaEdiParaHistorico($conn, $idEditar);
        $stmtEditar = mysqli_prepare($conn, "UPDATE edi SET data_inicio = ?, data_fim = ?, quantidade = ?, semana = ?, ano = ? WHERE _tidb_rowid = ?");
        mysqli_stmt_bind_param(
            $stmtEditar, "ssdiii",
            $novaDataInicio, $novaDataFim, $quantidadeEditada, $periodoEditado['semana'], $periodoEditado['ano'], $idEditar
        );
        mysqli_stmt_execute($stmtEditar);
        mysqli_stmt_close($stmtEditar);
        sincronizarQuantidadeEdiNoEstoque($conn, $idEditar);
        registrarAjusteEdi($conn, $linhaHistEditar, 'edicao', 'quantidade', isset($linhaHistEditar['quantidade']) ? (float) $linhaHistEditar['quantidade'] : null, (float) $quantidadeEditada);
        registrarAjusteEdi($conn, $linhaHistEditar, 'edicao', 'data', $linhaHistEditar['data_inicio'] ?? null, $novaDataInicio);
        $flash = 'editado';
    }

    header('Location: edi.php?' . http_build_query([
        'pagina'  => $_POST['pagina_atual'] ?? 1,
        'busca'   => $_POST['busca_atual'] ?? '',
        'ano'     => $_POST['ano_atual'] ?? '',
        'projeto' => $_POST['projeto_atual'] ?? '',
        'modelo'  => $_POST['modelo_atual'] ?? '',
        'evento'  => $_POST['evento_atual'] ?? '',
        'planta'  => $_POST['planta_atual'] ?? '',
        'filtro'  => $_POST['filtro_atual'] ?? '',
        'flash'   => $flash,
    ]) . '#linha-' . $idEditar);
    exit;
}

// Projeto que aparece na tela pra cada material do EDI: o da BOM (fonte oficial);
// se a BOM não tiver, o gravado no EDI. Usado no combo "Projeto" e no filtro —
// assim, renomeou o projeto na BOM, o nome novo já aparece e filtra (sem precisar
// do botão "Atualizar pela BOM").
function projetoExibidoPorMaterialEdi(mysqli $conn): array
{
    static $mapa = null;
    if ($mapa !== null) {
        return $mapa;
    }
    $gravado = [];
    $modeloGravado = [];
    $res = mysqli_query($conn, "SELECT TRIM(material) AS material, MAX(TRIM(projeto)) AS projeto, MAX(TRIM(modelo)) AS modelo FROM edi WHERE material IS NOT NULL AND TRIM(material) <> '' GROUP BY TRIM(material)");
    while ($res && ($l = mysqli_fetch_assoc($res))) {
        $gravado[$l['material']] = (string) ($l['projeto'] ?? '');
        $modeloGravado[$l['material']] = (string) ($l['modelo'] ?? '');
    }
    $dadosBom = buscarDadosBom($conn, array_keys($gravado));
    // Modelo do material (o do EDI; se vazio, o da BOM) → projeto pela coluna Modelo
    $modeloMat = [];
    foreach ($gravado as $mat => $_) {
        $modeloMat[$mat] = $modeloGravado[$mat] !== '' ? $modeloGravado[$mat] : (string) ($dadosBom[$mat]['modelo'] ?? '');
    }
    $porModelo = nomesBomPorModelo($conn, array_values($modeloMat));
    $mapa = [];
    foreach ($gravado as $mat => $projetoGravado) {
        $projetoModelo = $porModelo[mb_strtoupper(trim($modeloMat[$mat]), 'UTF-8')]['projeto'] ?? null;
        $projeto = $projetoModelo !== null ? $projetoModelo : trim((string) ($dadosBom[$mat]['projeto'] ?? ''));
        $mapa[(string) $mat] = $projeto !== '' ? $projeto : $projetoGravado;
    }
    return $mapa;
}

// Monta o WHERE da tabela edi a partir dos filtros da tela. Usado tanto na
// listagem quanto nas ações em massa — assim a ação em massa pega exatamente
// as mesmas linhas que aparecem filtradas na tela.
function montarFiltroEdi(string $busca, string $filtro, string $anoFiltro, string $projetoFiltro, string $modeloFiltro, string $eventoFiltro, string $plantaFiltro = ''): array
{
    $condicoes = [];
    $params = [];
    $tipos = '';

    if ($busca !== '') {
        $buscaLike = "%$busca%";
        if ($GLOBALS['ediTemPlanta'] ?? false) {
            $condicoes[] = "(material LIKE ? OR pn2 LIKE ? OR projeto LIKE ? OR evento LIKE ? OR planta LIKE ?)";
            array_push($params, $buscaLike, $buscaLike, $buscaLike, $buscaLike, $buscaLike);
            $tipos .= 'sssss';
        } else {
            $condicoes[] = "(material LIKE ? OR pn2 LIKE ? OR projeto LIKE ? OR evento LIKE ?)";
            array_push($params, $buscaLike, $buscaLike, $buscaLike, $buscaLike);
            $tipos .= 'ssss';
        }
    }

    if ($filtro === 'pendente') {
        $condicoes[] = "(atendido = 0 OR atendido IS NULL)";
    } elseif ($filtro === 'atendido') {
        $condicoes[] = "atendido = 1";
    }

    if ($anoFiltro !== '' && ctype_digit($anoFiltro)) {
        $condicoes[] = "ano = ?";
        $params[] = (int) $anoFiltro;
        $tipos .= 'i';
    }

    if ($projetoFiltro !== '') {
        // Filtra pelo projeto EXIBIDO (o da BOM), não pelo nome antigo gravado no EDI
        $materiaisProjeto = array_keys(array_filter(
            projetoExibidoPorMaterialEdi($GLOBALS['conn']),
            fn($pj) => mb_strtoupper($pj) === mb_strtoupper($projetoFiltro)
        ));
        if (empty($materiaisProjeto)) {
            $condicoes[] = "1 = 0";
        } else {
            $condicoes[] = "TRIM(material) IN (" . implode(',', array_fill(0, count($materiaisProjeto), '?')) . ")";
            foreach ($materiaisProjeto as $matProj) {
                $params[] = (string) $matProj;
                $tipos .= 's';
            }
        }
    }

    if ($modeloFiltro !== '') {
        $condicoes[] = "TRIM(modelo) = ?";
        $params[] = $modeloFiltro;
        $tipos .= 's';
    }

    if ($eventoFiltro !== '') {
        $condicoes[] = "TRIM(evento) = ?";
        $params[] = $eventoFiltro;
        $tipos .= 's';
    }

    if ($plantaFiltro !== '' && ($GLOBALS['ediTemPlanta'] ?? false)) {
        if ($plantaFiltro === '__SEM__') {
            $condicoes[] = "(planta IS NULL OR TRIM(planta) = '')";
        } else {
            $condicoes[] = "TRIM(planta) = ?";
            $params[] = $plantaFiltro;
            $tipos .= 's';
        }
    }

    $where = $condicoes ? ('WHERE ' . implode(' AND ', $condicoes)) : '';
    return [$where, $params, $tipos];
}

// ---------- Ações em massa (sobre tudo que está filtrado na tela) ----------
// Por segurança só roda se tiver filtro de Projeto e/ou Evento selecionado —
// evita apagar/alterar a base inteira por engano.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'acao_massa') {
    exigirComprador();

    $mBusca   = trim((string) ($_POST['busca_atual'] ?? ''));
    $mFiltro  = trim((string) ($_POST['filtro_atual'] ?? ''));
    $mAno     = trim((string) ($_POST['ano_atual'] ?? ''));
    $mProjeto = trim((string) ($_POST['projeto_atual'] ?? ''));
    $mModelo  = trim((string) ($_POST['modelo_atual'] ?? ''));
    $mEvento  = trim((string) ($_POST['evento_atual'] ?? ''));
    $mPlanta  = trim((string) ($_POST['planta_atual'] ?? ''));
    $operacao = (string) ($_POST['operacao'] ?? '');
    $valorMassa = trim((string) ($_POST['valor_massa'] ?? ''));

    $voltar = [
        'busca'   => $mBusca,
        'ano'     => $mAno,
        'projeto' => $mProjeto,
        'modelo'  => $mModelo,
        'evento'  => $mEvento,
        'planta'  => $mPlanta,
        'filtro'  => $mFiltro,
    ];
    $redirecionar = function (array $extra) use (&$voltar) {
        header('Location: edi.php?' . http_build_query(array_merge($voltar, $extra)));
        exit;
    };

    // Ações em massa só mexem em itens PENDENTES (os Atendidos ficam intactos).
    // Ação em massa liberada: só Renomear evento
    $operacoesValidas = ['renomear_evento'];
    if (($mProjeto === '' && $mEvento === '') || !in_array($operacao, $operacoesValidas, true)) {
        $redirecionar(['flash' => 'massa_erro', 'massa_msg' => 'Selecione um Projeto e/ou Evento no filtro e escolha a ação.']);
    }

    // Valida o valor ANTES de mexer em qualquer coisa
    $novoEvento = null;
    $novaQuantidade = null;
    $novaDataObj = null;
    $novoPeriodo = null;
    if ($operacao === 'renomear_evento') {
        if ($valorMassa === '') {
            $redirecionar(['flash' => 'massa_erro', 'massa_msg' => 'Informe o novo nome do evento.']);
        }
        $novoEvento = mb_substr($valorMassa, 0, 100);
    } elseif ($operacao === 'quantidade') {
        $novaQuantidade = parseQuantidadeEdi($valorMassa);
        if ($novaQuantidade === null) {
            $redirecionar(['flash' => 'massa_erro', 'massa_msg' => 'Quantidade inválida.']);
        }
    } elseif ($operacao === 'data') {
        $novaDataObj = parseDataEdi($valorMassa);
        $novoPeriodo = $novaDataObj !== null ? calcularSemanaEAno($novaDataObj) : null;
        if ($novoPeriodo === null) {
            $redirecionar(['flash' => 'massa_erro', 'massa_msg' => 'Data inválida. Use dd/mm/aaaa.']);
        }
    }

    // Pega as linhas que batem com o filtro
    [$mWhere, $mParams, $mTipos] = montarFiltroEdi($mBusca, $mFiltro, $mAno, $mProjeto, $mModelo, $mEvento, $mPlanta);
    $stmtSel = mysqli_prepare($conn, "SELECT _tidb_rowid AS id, material, quantidade, atendido FROM edi $mWhere");
    if (!empty($mParams)) {
        mysqli_stmt_bind_param($stmtSel, $mTipos, ...$mParams);
    }
    mysqli_stmt_execute($stmtSel);
    $linhasMassa = mysqli_fetch_all(mysqli_stmt_get_result($stmtSel), MYSQLI_ASSOC);
    mysqli_stmt_close($stmtSel);

    // Só os PENDENTES entram na ação em massa; os Atendidos são só contados no aviso.
    $qtdAtendidosMantidos = count(array_filter($linhasMassa, fn($l) => (int) ($l['atendido'] ?? 0) === 1));
    $linhasMassa = array_values(array_filter($linhasMassa, fn($l) => (int) ($l['atendido'] ?? 0) !== 1));
    $ids = array_map(fn($l) => (int) $l['id'], $linhasMassa);
    if (empty($ids)) {
        $redirecionar(['flash' => 'massa_erro', 'massa_msg' => 'Nenhum registro PENDENTE com esse filtro — a ação em massa não mexe nos Atendidos.']);
    }

    // Executa um UPDATE/DELETE com "... IN (ids)" em blocos de 500
    $executarEmLotes = function (string $sqlAntesDoIn, string $tiposAntes, array $valoresAntes, array $idsAlvo) use ($conn): int {
        $afetadas = 0;
        foreach (array_chunk($idsAlvo, 500) as $bloco) {
            $ph = implode(',', array_fill(0, count($bloco), '?'));
            $stmt = mysqli_prepare($conn, $sqlAntesDoIn . " IN ($ph)");
            $valores = array_merge($valoresAntes, $bloco);
            mysqli_stmt_bind_param($stmt, $tiposAntes . str_repeat('i', count($bloco)), ...$valores);
            mysqli_stmt_execute($stmt);
            $afetadas += max(0, mysqli_stmt_affected_rows($stmt));
            mysqli_stmt_close($stmt);
        }
        return $afetadas;
    };

    $qtdAfetada = 0;
    // Guarda como estava antes, pro Histórico EDI (exclusão, data e quantidade)
    $linhasHistMassa = in_array($operacao, ['excluir', 'data', 'quantidade'], true) ? linhasEdiParaHistorico($conn, $ids) : [];
    mysqli_begin_transaction($conn);
    try {
        switch ($operacao) {
            case 'excluir':
                // Exclusão em massa só apaga eventos PENDENTES — os já Atendidos
                // (que já baixaram estoque) ficam intactos e são só contados no aviso.
                $idsPendentes = $ids;
                if (!empty($idsPendentes)) {
                    $executarEmLotes("DELETE FROM estoque WHERE origem_edi_id", '', [], $idsPendentes);
                    $qtdAfetada = $executarEmLotes("DELETE FROM edi WHERE _tidb_rowid", '', [], $idsPendentes);
                }
                break;

            case 'renomear_evento':
                $executarEmLotes("UPDATE edi SET evento = ? WHERE _tidb_rowid", 's', [$novoEvento], $ids);
                $qtdAfetada = count($ids);
                // Se o filtro era por evento, passa a filtrar pelo nome novo
                if ($mEvento !== '') {
                    $voltar['evento'] = $novoEvento;
                }
                break;

            case 'data':
                $novaData = $novaDataObj->format('Y-m-d');
                $executarEmLotes(
                    "UPDATE edi SET data_inicio = ?, data_fim = ?, semana = ?, ano = ? WHERE _tidb_rowid",
                    'ssii', [$novaData, $novaData, $novoPeriodo['semana'], $novoPeriodo['ano']], $ids
                );
                $qtdAfetada = count($ids);
                break;

            case 'quantidade':
                $executarEmLotes("UPDATE edi SET quantidade = ? WHERE _tidb_rowid", 'd', [(float) $novaQuantidade], $ids);
                $qtdAfetada = count($ids);
                break;

            case 'atendido':
                $marcarAtendido = true;
                // Só mexe nas linhas que realmente mudam de situação (as que já
                // estão na situação desejada são puladas, pra não lançar o estoque 2x)
                $alvo = array_values(array_filter($linhasMassa, fn($l) => ((int) $l['atendido'] === 1) !== $marcarAtendido));
                if (!empty($alvo)) {
                    $executarEmLotes(
                        "UPDATE edi SET atendido = ? WHERE _tidb_rowid", 'i', [$marcarAtendido ? 1 : 0],
                        array_map(fn($l) => (int) $l['id'], $alvo)
                    );
                    foreach ($alvo as $l) {
                        aplicarDemandaEdiNoEstoque($conn, (int) $l['id'], (string) $l['material'], (float) $l['quantidade'], $marcarAtendido);
                    }
                }
                $qtdAfetada = count($alvo);
                break;
        }
        mysqli_commit($conn);
        foreach ($linhasHistMassa as $lh) {
            if ($operacao === 'excluir') {
                registrarAjusteEdi($conn, $lh, 'massa', 'exclusao', (float) $lh['quantidade'], null);
            } elseif ($operacao === 'quantidade') {
                registrarAjusteEdi($conn, $lh, 'massa', 'quantidade', (float) $lh['quantidade'], (float) $novaQuantidade);
            } elseif ($operacao === 'data') {
                registrarAjusteEdi($conn, $lh, 'massa', 'data', $lh['data_inicio'], $novaDataObj->format('Y-m-d'));
            }
        }
    } catch (Throwable $e) {
        mysqli_rollback($conn);
        $redirecionar(['flash' => 'massa_erro', 'massa_msg' => 'Erro ao executar a ação em massa: ' . $e->getMessage()]);
    }

    $redirecionar(['flash' => 'massa_ok', 'massa_op' => $operacao, 'massa_qtd' => $qtdAfetada, 'massa_mantidos' => $qtdAtendidosMantidos ?? 0]);
}

$porPagina = 50;
$pagina = isset($_GET['pagina']) ? max(1, (int)$_GET['pagina']) : 1;
$offset = ($pagina - 1) * $porPagina;

$busca  = isset($_GET['busca']) ? trim($_GET['busca']) : '';
// Ao abrir a página (sem "filtro" na URL) mostra só os PENDENTES. O botão "Todos"
// manda filtro= vazio, então continua dando pra ver tudo.
$filtro = isset($_GET['filtro']) ? trim($_GET['filtro']) : 'pendente'; // '', 'pendente', 'atendido'
if (!in_array($filtro, ['', 'pendente', 'atendido'], true)) {
    $filtro = 'pendente';
}
$anoFiltro = isset($_GET['ano']) ? trim($_GET['ano']) : ''; // '', ou um ano específico
$projetoFiltro = isset($_GET['projeto']) ? trim($_GET['projeto']) : ''; // '', ou um projeto específico
$modeloFiltro = isset($_GET['modelo']) ? trim($_GET['modelo']) : ''; // '', ou um modelo específico
$eventoFiltro = isset($_GET['evento']) ? trim($_GET['evento']) : ''; // '', ou um evento específico
$plantaFiltro = isset($_GET['planta']) ? trim($_GET['planta']) : ''; // '', '__SEM__' ou uma planta
$editando = isset($_GET['editar']) ? (int) $_GET['editar'] : 0;
$flash = isset($_GET['flash']) ? trim($_GET['flash']) : '';

$flashMap = [
    'inserido'   => ['success', '✅ Evento adicionado com sucesso.'],
    'editado'    => ['success', '✅ Registro atualizado.'],
    'erro_retroativa' => ['danger', '❌ Data retroativa: a data do evento não pode ser anterior a hoje (só Administrador pode lançar retroativo). Nada foi incluído.'],
    'erro_dados' => ['danger', '❌ Confira material, evento, planta, semana (30-53/2026 ou 1-29/2027) e quantidade.'],
    'sync_bom'   => ['success', '🔄 Tipo, Projeto e Modelo atualizados pela BOM — ' . (int) ($_GET['sync_linhas'] ?? 0) . ' linha(s) de EDI alterada(s)' . ((int) ($_GET['sync_sem_bom'] ?? 0) > 0 ? '; ' . (int) $_GET['sync_sem_bom'] . ' material(is) sem dados na BOM (mantidos como estavam).' : '.')],
    'massa_erro' => ['danger', '❌ ' . (string) ($_GET['massa_msg'] ?? 'Não foi possível executar a ação em massa.')],
    'massa_ok'   => ['success', '✅ ' . ([
        'excluir'         => 'Excluído(s)',
        'renomear_evento' => 'Evento renomeado em',
        'data'            => 'Data alterada em',
        'quantidade'      => 'Quantidade alterada em',
        'atendido'        => 'Marcado(s) como Atendido',
        'pendente'        => 'Marcado(s) como Pendente',
    ][$_GET['massa_op'] ?? ''] ?? 'Ação aplicada em') . ': ' . (int) ($_GET['massa_qtd'] ?? 0) . ' registro(s).'
        . ((int) ($_GET['massa_mantidos'] ?? 0) > 0 ? ' ' . (int) $_GET['massa_mantidos'] . ' já Atendido(s) não foram alterados (a ação em massa só mexe nos pendentes).' : '')],
];

// Lista de materiais existentes na BOM, pra sugerir no campo de inclusão manual
$materiaisDisponiveis = [];
$resMat = mysqli_query($conn, "SELECT DISTINCT TRIM(material) AS material FROM bomnova WHERE material IS NOT NULL AND TRIM(material) <> '' ORDER BY material");
if ($resMat) {
    while ($linhaMat = mysqli_fetch_assoc($resMat)) {
        $materiaisDisponiveis[] = $linhaMat['material'];
    }
}

[$where, $params, $tipos] = montarFiltroEdi($busca, $filtro, $anoFiltro, $projetoFiltro, $modeloFiltro, $eventoFiltro, $plantaFiltro);

// Anos disponíveis na base, pra montar o combo de filtro dinamicamente
$anosDisponiveis = [];
$resAnos = mysqli_query($conn, "SELECT DISTINCT ano FROM edi WHERE ano IS NOT NULL ORDER BY ano DESC");
if ($resAnos) {
    while ($linhaAno = mysqli_fetch_assoc($resAnos)) {
        $anosDisponiveis[] = $linhaAno['ano'];
    }
}

// Projetos da BOM, pro combo "Projeto" da importação
$projetosBomImportacao = [];
$resProjBomImp = mysqli_query($conn, "SELECT DISTINCT TRIM(projeto) AS projeto FROM bomnova WHERE projeto IS NOT NULL AND TRIM(projeto) <> '' ORDER BY projeto");
while ($resProjBomImp && ($lpb = mysqli_fetch_assoc($resProjBomImp))) {
    $projetosBomImportacao[] = $lpb['projeto'];
}

// Projetos e modelos disponíveis na base, pra montar os combos de filtro dinamicamente
// Projetos do combo = os que aparecem na tabela (da BOM; nome antigo gravado no EDI não entra mais)
// Só projetos/modelos que estão lançados no EDI com o filtro atual de status,
// ano, planta e evento (ex.: abrindo em Pendentes, só aparecem os que têm pendente).
[$wOpc, $pOpc, $tOpc] = montarFiltroEdi('', $filtro, $anoFiltro, '', '', $eventoFiltro, $plantaFiltro);
$materiaisOpcoes = [];
$modelosDisponiveis = [];
$stmtOpc = mysqli_prepare($conn, "SELECT DISTINCT TRIM(material) AS material, TRIM(modelo) AS modelo FROM edi $wOpc");
if (!empty($pOpc)) {
    mysqli_stmt_bind_param($stmtOpc, $tOpc, ...$pOpc);
}
mysqli_stmt_execute($stmtOpc);
foreach (mysqli_fetch_all(mysqli_stmt_get_result($stmtOpc), MYSQLI_ASSOC) as $lOpc) {
    if ((string) $lOpc['material'] !== '') { $materiaisOpcoes[(string) $lOpc['material']] = true; }
    if ((string) $lOpc['modelo'] !== '') { $modelosDisponiveis[(string) $lOpc['modelo']] = true; }
}
mysqli_stmt_close($stmtOpc);
$modelosDisponiveis = array_map('strval', array_keys($modelosDisponiveis));
sort($modelosDisponiveis, SORT_NATURAL | SORT_FLAG_CASE);
if ($modeloFiltro !== '' && !in_array($modeloFiltro, $modelosDisponiveis, true)) {
    $modelosDisponiveis[] = $modeloFiltro;
}
$projetosDisponiveis = array_values(array_unique(array_filter(
    array_intersect_key(projetoExibidoPorMaterialEdi($conn), $materiaisOpcoes),
    fn($pj) => $pj !== ''
)));
sort($projetosDisponiveis, SORT_NATURAL | SORT_FLAG_CASE);
if ($projetoFiltro !== '' && !in_array($projetoFiltro, $projetosDisponiveis, true)) {
    $projetosDisponiveis[] = $projetoFiltro;
}

$eventosDisponiveis = [];
// Só eventos EM ABERTO (com pelo menos uma linha ainda Pendente). Evento com
// tudo Atendido sai da lista — mas, se estiver escolhido no filtro, continua
// aparecendo pra não sumir da tela.
$resEventos = mysqli_query($conn, "SELECT DISTINCT TRIM(evento) AS evento FROM edi WHERE evento IS NOT NULL AND TRIM(evento) <> '' AND (atendido = 0 OR atendido IS NULL) ORDER BY evento");
if ($resEventos) {
    while ($linhaEvento = mysqli_fetch_assoc($resEventos)) {
        $eventosDisponiveis[] = $linhaEvento['evento'];
    }
}
if ($eventoFiltro !== '' && !in_array($eventoFiltro, $eventosDisponiveis, true)) {
    $eventosDisponiveis[] = $eventoFiltro;
}


// Total de registros (para calcular número de páginas)
$sqlTotal = "SELECT COUNT(*) AS total FROM edi $where";
if (!empty($params)) {
    $stmtTotal = mysqli_prepare($conn, $sqlTotal);
    mysqli_stmt_bind_param($stmtTotal, $tipos, ...$params);
    mysqli_stmt_execute($stmtTotal);
    $resultTotal = mysqli_stmt_get_result($stmtTotal);
} else {
    $resultTotal = mysqli_query($conn, $sqlTotal);
}
$total = mysqli_fetch_assoc($resultTotal)['total'];
$totalPaginas = max(1, ceil($total / $porPagina));

// Quantos dos filtrados estão PENDENTES (só eles entram nas ações em massa)
$totalPendentesMassa = 0;
if ($projetoFiltro !== '' || $eventoFiltro !== '') {
    if ($filtro !== 'atendido') {
        [$wPend, $pPend, $tPend] = montarFiltroEdi($busca, 'pendente', $anoFiltro, $projetoFiltro, $modeloFiltro, $eventoFiltro, $plantaFiltro);
        $stmtPend = mysqli_prepare($conn, "SELECT COUNT(*) AS n FROM edi $wPend");
        if (!empty($pPend)) { mysqli_stmt_bind_param($stmtPend, $tPend, ...$pPend); }
        mysqli_stmt_execute($stmtPend);
        $totalPendentesMassa = (int) (mysqli_fetch_assoc(mysqli_stmt_get_result($stmtPend))['n'] ?? 0);
        mysqli_stmt_close($stmtPend);
    }
}

// Exportação CSV: traz TODOS os registros filtrados (ignora a paginação da tela)
if (($_GET['exportar'] ?? '') === 'csv') {
    $sqlExport = "SELECT pn2, material, marca, projeto, modelo, evento, semana, quantidade, ano, data_inicio, atendido" . ($ediTemPlanta ? ", planta" : ", NULL AS planta") . "
                  FROM edi $where
                  ORDER BY data_inicio ASC";
    if (!empty($params)) {
        $stmtExport = mysqli_prepare($conn, $sqlExport);
        mysqli_stmt_bind_param($stmtExport, $tipos, ...$params);
        mysqli_stmt_execute($stmtExport);
        $resultExport = mysqli_stmt_get_result($stmtExport);
    } else {
        $resultExport = mysqli_query($conn, $sqlExport);
    }

    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="edi-' . date('Y-m-d-His') . '.csv"');
    echo "\xEF\xBB\xBF";
    $saida = fopen('php://output', 'w');
    fputcsv($saida, ['Material', 'Planta', 'Tipo', 'Projeto', 'Modelo', 'Evento', 'Semana', 'Quantidade', 'Ano', 'Data', 'Atendido'], ';', '"', '');
    $linhasExport = mysqli_fetch_all($resultExport, MYSQLI_ASSOC);
    $dadosBomExport = buscarDadosBom($conn, array_map(fn($l) => $l['material'], $linhasExport));
    foreach ($linhasExport as &$linhaPre) {
        $dPre = $dadosBomExport[trim((string) $linhaPre['material'])] ?? null;
        $linhaPre['marca'] = $dPre['tipo'] ?? $linhaPre['marca'];
        $linhaPre['projeto'] = $dPre['projeto'] ?? $linhaPre['projeto'];
        $linhaPre['modelo'] = trim((string) ($linhaPre['modelo'] ?? '')) !== '' ? $linhaPre['modelo'] : ($dPre['modelo'] ?? $linhaPre['modelo']);
    }
    unset($linhaPre);
    aplicarNomesPorModeloEdi($conn, $linhasExport); // Projeto/Tipo pelo modelo
    foreach ($linhasExport as $linhaExport) {
        $dExp = $dadosBomExport[trim((string) $linhaExport['material'])] ?? null;
        $pnExport = $dExp['pn'] ?? $linhaExport['pn2'];
        fputcsv($saida, [
            $linhaExport['material'], (string) ($linhaExport['planta'] ?? ''), $linhaExport['marca'], $linhaExport['projeto'],
            $linhaExport['modelo'], $linhaExport['evento'], $linhaExport['semana'], $linhaExport['quantidade'],
            $linhaExport['ano'], formatarDataBr($linhaExport['data_inicio']),
            ((int) ($linhaExport['atendido'] ?? 0) === 1) ? 'Sim' : 'Não',
        ], ';', '"', '');
    }
    fclose($saida);
    exit;
}

// Busca os dados da página atual — ordenado pela DATA de verdade (crescente,
// mais antiga primeiro, mais recente por último), não mais pelos rótulos de
// ano/semana (que ainda
// existem, mas hoje são só derivados da data, não a fonte da ordenação).
$sql = "SELECT _tidb_rowid AS id, pn2, material, marca, projeto, modelo, evento, semana, quantidade, ano, data_inicio, data_fim, atendido" . ($ediTemPlanta ? ", planta" : ", NULL AS planta") . "
        FROM edi $where 
        ORDER BY data_inicio ASC 
        LIMIT ? OFFSET ?";

$stmt = mysqli_prepare($conn, $sql);
if (!empty($params)) {
    mysqli_stmt_bind_param($stmt, $tipos . 'ii', ...array_merge($params, [$porPagina, $offset]));
} else {
    mysqli_stmt_bind_param($stmt, 'ii', $porPagina, $offset);
}
mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);

$rows = [];
while ($row = mysqli_fetch_assoc($result)) {
    $rows[] = $row;
}
// PN / Tipo / Projeto exibidos sempre da BOM (fonte oficial); se a BOM não
// tiver o dado pra aquele material, mostra o que está gravado no EDI.
$dadosBomPagina = buscarDadosBom($conn, array_map(fn($r) => $r['material'], $rows));
foreach ($rows as &$r) {
    $d = $dadosBomPagina[trim((string) $r['material'])] ?? null;
    if ($d !== null) {
        $r['pn2'] = $d['pn'] ?? $r['pn2'];
        $r['marca'] = $d['tipo'] ?? $r['marca'];
        $r['projeto'] = $d['projeto'] ?? $r['projeto'];
        // Modelo: o que está gravado no EDI (pode ter sido editado à mão) tem
        // prioridade; se estiver vazio, mostra o da BOM.
        $r['modelo'] = trim((string) ($r['modelo'] ?? '')) !== '' ? $r['modelo'] : ($d['modelo'] ?? $r['modelo']);
    }
}
unset($r);
// Projeto e Tipo pelo MODELO (prevalece sobre o material)
aplicarNomesPorModeloEdi($conn, $rows);
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <title>📋 EDI</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        body { background: #f4f6f9; padding: 20px; }
        .card { border-radius: 15px; box-shadow: 0 2px 20px rgba(0,0,0,0.08); }
        .bg-primary { background: linear-gradient(135deg, #667eea 0%, #764ba2 100%) !important; }
        .table th { background: #f8f9fa; white-space: nowrap; }
        .table td { white-space: nowrap; vertical-align: middle; }
        .form-check { padding: 10px; border: 1px solid #e0e0e0; border-radius: 8px; margin-bottom: 8px; }
        .form-check:hover { background: #f8f9fa; }
        .resultado-table th { white-space: nowrap; background: #f8f9fa; }
        .resultado-table td { vertical-align: middle; }
        .codigo-material { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-weight: 700; }
        summary { cursor: pointer; font-weight: 700; color: #405164; }

        /* Badge-botão de situação: um único elemento clicável, sem quebrar linha */
        .situacao-toggle {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 5px 12px;
            border: none;
            border-radius: 999px;
            font-size: .74rem;
            font-weight: 700;
            line-height: 1.2;
            cursor: pointer;
            white-space: nowrap;
            transition: filter .15s ease, transform .05s ease;
        }
        .situacao-toggle:hover { filter: brightness(0.94); }
        .situacao-toggle:active { transform: scale(0.97); }
        .situacao-toggle .dot { width: 6px; height: 6px; border-radius: 50%; flex: 0 0 auto; }
        .situacao-toggle.is-pendente { background: #fff3cd; color: #a96600; }
        .situacao-toggle.is-pendente .dot { background: #d88b0b; }
        .situacao-toggle.is-atendido { background: #eaf8f0; color: #247a4d; }
        .situacao-toggle.is-atendido .dot { background: #247a4d; }

        .table-hover tbody tr:hover > * { background: #f7faff; }

        /* Tabela principal: fonte e espaçamento mais compactos pra caber mais colunas sem sobrepor */
        .edi-table { font-size: .8rem; }
        .edi-table th,
        .edi-table td { padding: 8px 10px; }
        /* Largura das colunas em % (colgroup): espaço distribuído por igual, sem
           coluna gigante; texto longo vira "..." (completo ao passar o mouse). */
        .edi-table { table-layout: fixed; width: 100%; min-width: 1100px; }
        .edi-table td { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; vertical-align: middle; }
        .edi-table td:first-child { overflow: visible; }
        /* Tudo centralizado (cabeçalho e conteúdo): com colunas mistas (esquerda/centro)
           o vão visual entre elas ficava irregular. */
        .edi-table th, .edi-table td { text-align: center !important; }
        .edi-table th { font-size: .72rem; text-transform: uppercase; letter-spacing: .03em; color: #536578; }
        .text-truncate-cell {
            display: inline-block;
            max-width: 220px;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
            vertical-align: middle;
        }

        .btn-remover-linha {
            border: none;
            background: none;
            color: #c53535;
            font-size: 1.05rem;
            cursor: pointer;
            line-height: 1;
        }
        .btn-remover-linha:hover { color: #a12727; }
    </style>
</head>
<body>
    <div class="container" style="max-width: 1700px; min-width: 1700px;">
        <nav class="d-flex flex-wrap gap-2 mb-3" aria-label="Navegação do sistema">
                <a class="btn btn-outline-secondary btn-sm" href="index.php">🏠 Dashboard</a>
            <a class="btn btn-outline-secondary btn-sm" href="estoque.php">Estoque</a>
            <a class="btn btn-outline-secondary btn-sm" href="edi.php">EDI</a>
            <a class="btn btn-outline-secondary btn-sm" href="bomnova.php">BOM</a>
            <a class="btn btn-outline-secondary btn-sm" href="programacao.php">Programação</a>
            <a class="btn btn-outline-secondary btn-sm" href="parametros_compra.php">Parâmetros</a>
            <a class="btn btn-outline-secondary btn-sm" href="evolucao_geral.php">Evolução geral</a>
            <a class="btn btn-outline-secondary btn-sm" href="planejamento_compras.php">Planejamento de compras</a>
            <a class="btn btn-outline-secondary btn-sm" href="pedido_compra.php">📄 Pedido de Compra</a>
            <a class="btn btn-outline-secondary btn-sm" href="excesso.php">📦 Controle</a>
        </nav>
        <div class="card bg-primary text-white px-4 py-3 mb-3">
            <div class="d-flex flex-wrap align-items-baseline gap-3">
                <h1 class="h4 m-0">📋 EDI</h1>
                <span><?php echo number_format($total, 0, ',', '.'); ?> registro(s) na base</span>
            </div>
        </div>

        <!-- Barra de ações compacta: um botão abre cada painel logo abaixo (um de cada vez) -->
        <div class="card p-2 mb-3 barra-acoes-edi" data-aberto="<?php echo (!empty($mensagens) || !empty($linhasProcessadas)) ? 'importar' : (($projetoFiltro !== '' || $eventoFiltro !== '') ? 'massa' : ''); ?>">
            <div class="d-flex flex-wrap align-items-center gap-2">
                <button type="button" class="btn btn-sm btn-outline-primary btn-painel" data-painel="importar">📥 Importar planilha</button>
                <button type="button" class="btn btn-sm btn-outline-warning btn-painel" data-painel="massa">⚡ Ações em massa</button>
                <button type="button" class="btn btn-sm btn-outline-secondary btn-painel" data-painel="novo">➕ Novo evento</button>
                <a class="btn btn-sm btn-outline-success" href="edi_historico.php">📈 Histórico EDI</a>
                <div class="ms-auto">
<form method="POST" class="m-0" title="Tipo, Projeto e Modelo sempre vêm da BOM pelo material. Use depois de alterar a BOM, ou pra acertar EDIs antigos." onsubmit="return confirm('Regravar Tipo, Projeto e Modelo de TODOS os EDIs com os dados da BOM?');">
                <input type="hidden" name="acao" value="sincronizar_bom_edi">
                <button type="submit" class="btn btn-outline-secondary btn-sm">🔄 Atualizar Tipo / Projeto / Modelo pela BOM</button>
                
            </form>
                </div>
            </div>
            <div class="painel-edi px-2 pb-2" data-painel="importar" hidden>

                <div class="mt-3">
                    <?php if (!empty($mensagens)): ?>
                    <div class="mb-3">
                        <?php foreach ($mensagens as $msg): ?>
                            <div<?php echo str_starts_with($msg, '⚠️ ATENÇÃO') ? ' class="alert alert-danger py-2 my-2 fw-semibold"' : ''; ?>><?php echo htmlspecialchars($msg); ?></div>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>

                    <?php if (!empty($linhasProcessadas)): ?>
                    <div class="mb-4">
                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                            <div>
                                <h2 class="h6 mb-1">Itens processados nesta importação</h2>
                                <p class="text-muted mb-0 small">
                                    <?php echo number_format($totalProcessadas, 0, ',', '.'); ?> linha(s) processada(s)
                                </p>
                            </div>
                            <div class="d-flex flex-wrap gap-2">
                                <span class="badge text-bg-success"><?php echo $importados; ?> inserido(s)</span>
                                <span class="badge text-bg-primary"><?php echo $atualizados; ?> atualizado(s)</span>
                                <span class="badge text-bg-secondary"><?php echo $ignorados; ?> ignorado(s)</span>
                                <span class="badge text-bg-danger"><?php echo $erros; ?> erro(s)</span>
                            </div>
                        </div>

                        <?php if ($totalProcessadas > $limiteExibicao): ?>
                            <div class="alert alert-info py-2">
                                A importação processou todas as linhas. Para manter a página rápida, a tabela abaixo mostra somente as primeiras <?php echo $limiteExibicao; ?>.
                            </div>
                        <?php endif; ?>

                        <div class="table-responsive">
                            <table class="table table-hover table-sm resultado-table mb-0">
                                <thead>
                                    <tr>
                                        <th>Resultado</th>
                                        <th>Material</th>
                                        <th>Projeto</th>
                                        <th>Evento</th>
                                        <th>Semana</th>
                                        <th>Ano</th>
                                        <th>Data</th>
                                        <th class="text-end">Quantidade</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php
                                    $badgesResultado = [
                                        'inserido' => ['success', 'Inserido'],
                                        'atualizado' => ['primary', 'Atualizado'],
                                        'ignorado' => ['secondary', 'Ignorado'],
                                        'erro' => ['danger', 'Erro'],
                                    ];
                                    ?>
                                    <?php foreach ($linhasProcessadas as $linhaProcessada): ?>
                                        <?php $badge = $badgesResultado[$linhaProcessada['resultado']]; ?>
                                        <tr>
                                            <td><span class="badge text-bg-<?php echo $badge[0]; ?>"><?php echo $badge[1]; ?></span></td>
                                            <td><span class="codigo-material"><?php echo htmlspecialchars($linhaProcessada['material']); ?></span></td>
                                            <td><?php echo htmlspecialchars($linhaProcessada['projeto']); ?></td>
                                            <td><?php echo htmlspecialchars($linhaProcessada['evento']); ?></td>
                                            <td><?php echo htmlspecialchars($linhaProcessada['semana']); ?></td>
                                            <td><?php echo htmlspecialchars($linhaProcessada['ano']); ?></td>
                                            <td><?php echo htmlspecialchars(formatarDataBr($linhaProcessada['data_inicio'])); ?></td>
                                            <td class="text-end"><?php echo htmlspecialchars($linhaProcessada['quantidade']); ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                    <?php endif; ?>

                    <form method="POST" enctype="multipart/form-data">
                        <div class="mb-3">
                            <label class="form-label">Planilha (XLSX ou CSV)</label>
                            <input type="file" name="arquivo_csv" accept=".csv,.xlsx" class="form-control" required>
                        </div>

                        <p class="small text-muted mb-1">A importação <strong>substitui os pendentes de hoje em diante</strong> dos materiais e plantas que vieram no arquivo (Atendidos e pendentes com data retroativa ficam intactos; linha do arquivo com data retroativa não é importada; linha na mesma data de um Atendido é pulada). Toda importação guarda uma versão no <a href="edi_historico.php">📈 Histórico EDI</a>.</p>

                        <button type="submit" class="btn btn-primary mt-2">Importar</button>
                    </form>

                    <hr>
                    <small class="text-muted">
                        <strong>Colunas</strong> (primeira linha = cabeçalho, qualquer ordem) — dá pra subir a planilha do cliente direto:<br>
                        <strong>Obrigatórias:</strong> <code>modelo</code> (ou <code>Item</code> / <code>material</code>), <code>quantidade</code> (ou <code>Qtde</code>), <code>data</code> (ou <code>Data Coleta</code>; se vier vazia, usa a <code>Data Entrega</code>), <code>evento</code> e <code>Planta</code> (ex.: 2401, 2402, 2403 — em todas as linhas). Se faltar alguma em qualquer linha, a importação é bloqueada inteira. Opcionais: <code>Geração</code>, <code>PN</code>.<br>
                        Linhas do mesmo modelo no mesmo dia (horários diferentes) viram uma só, com a quantidade somada. O <strong>Material</strong> é encontrado na BOM pelo Modelo <strong>+ Planta</strong> (mesmo modelo com material diferente em cada planta; espaços e zeros à esquerda são ignorados) — se o código não for um modelo da BOM, é aceito como código de material; Tipo, Projeto e PN também vêm da BOM. Arquivo antigo com a coluna <code>material</code> continua funcionando.<br>
                        A coluna é <code>data</code> (formato dd/mm/aaaa), não mais "semana" — o site calcula sozinho o número da semana ISO e o "ano" (rótulo de safra: semanas 30–53 = 2026; semanas 1–29 = 2027) a partir da data digitada. Separador: vírgula ou ponto e vírgula.
                    </small>
                </div>
            </div>
            <div class="painel-edi px-2 pb-2" data-painel="massa" hidden>
                <div class="small fw-bold text-warning-emphasis mt-2">⚡ Ações em massa — só nos registros PENDENTES filtrados</div>

                <?php if ($projetoFiltro === '' && $eventoFiltro === ''): ?>
                    <div class="alert alert-secondary py-2 mt-3 mb-0">
                        Selecione um <strong>Projeto</strong> e/ou um <strong>Evento</strong> nos filtros acima para liberar as ações em massa.
                        Os demais filtros (ano, modelo, situação, busca) também são respeitados.
                    </div>
                <?php else: ?>
                    <form method="POST" id="form-acao-massa" class="row g-2 align-items-end mt-2">
                        <input type="hidden" name="acao" value="acao_massa">
                        <input type="hidden" name="busca_atual" value="<?php echo htmlspecialchars($busca); ?>">
                        <input type="hidden" name="ano_atual" value="<?php echo htmlspecialchars($anoFiltro); ?>">
                        <input type="hidden" name="projeto_atual" value="<?php echo htmlspecialchars($projetoFiltro); ?>">
                        <input type="hidden" name="modelo_atual" value="<?php echo htmlspecialchars($modeloFiltro); ?>">
                        <input type="hidden" name="evento_atual" value="<?php echo htmlspecialchars($eventoFiltro); ?>">
                        <input type="hidden" name="planta_atual" value="<?php echo htmlspecialchars($plantaFiltro); ?>">
                        <input type="hidden" name="filtro_atual" value="<?php echo htmlspecialchars($filtro); ?>">
                        <div class="col-12">
                            <small class="text-muted">
                                Vai afetar <strong><?php echo number_format($totalPendentesMassa, 0, ',', '.'); ?> registro(s) pendente(s)</strong>
                                <?php if ((int) $total - $totalPendentesMassa > 0): ?>(<?php echo number_format((int) $total - $totalPendentesMassa, 0, ',', '.'); ?> Atendido(s) ficam de fora)<?php endif; ?>
                                <?php if ($projetoFiltro !== ''): ?> · Projeto: <strong><?php echo htmlspecialchars($projetoFiltro); ?></strong><?php endif; ?>
                                <?php if ($eventoFiltro !== ''): ?> · Evento: <strong><?php echo htmlspecialchars($eventoFiltro); ?></strong><?php endif; ?>
                                <?php if ($anoFiltro !== ''): ?> · Ano: <strong><?php echo htmlspecialchars($anoFiltro); ?></strong><?php endif; ?>
                                <?php if ($modeloFiltro !== ''): ?> · Modelo: <strong><?php echo htmlspecialchars($modeloFiltro); ?></strong><?php endif; ?>
                                <?php if ($filtro !== ''): ?> · Situação: <strong><?php echo htmlspecialchars(ucfirst($filtro)); ?></strong><?php endif; ?>
                                <?php if ($busca !== ''): ?> · Busca: <strong><?php echo htmlspecialchars($busca); ?></strong><?php endif; ?>
                            </small>
                        </div>
                        <div class="col-auto">
                            <label class="form-label small mb-1">Ação</label>
                            <select name="operacao" id="massa-operacao" class="form-select form-select-sm" style="width:220px" required>
                                <option value="">Escolha...</option>
                                <option value="renomear_evento">Renomear evento</option>
                            </select>
                        </div>
                        <div class="col-auto" id="massa-valor-box" style="display:none">
                            <label class="form-label small mb-1" id="massa-valor-label">Novo valor</label>
                            <input type="text" name="valor_massa" id="massa-valor" class="form-control form-control-sm" style="width:200px">
                        </div>
                        <div class="col-auto">
                            <button type="submit" class="btn btn-warning btn-sm">Aplicar</button>
                        </div>
                    </form>
                    <script>
                        (function () {
                            const sel = document.getElementById('massa-operacao');
                            const box = document.getElementById('massa-valor-box');
                            const lbl = document.getElementById('massa-valor-label');
                            const inp = document.getElementById('massa-valor');
                            const total = <?php echo (int) $totalPendentesMassa; ?>;
                            const config = {
                                renomear_evento: ['Novo nome do evento', ''],
                                data: ['Nova data', 'dd/mm/aaaa'],
                                quantidade: ['Nova quantidade', 'ex.: 1.400'],
                            };
                            sel.addEventListener('change', function () {
                                const c = config[sel.value];
                                box.style.display = c ? '' : 'none';
                                inp.required = !!c;
                                if (c) { lbl.textContent = c[0]; inp.placeholder = c[1]; inp.value = ''; inp.focus(); }
                            });
                            document.getElementById('form-acao-massa').addEventListener('submit', function (e) {
                                const texto = sel.options[sel.selectedIndex].text.replace('🗑️ ', '');
                                let msg = texto + ' em ' + total + ' registro(s) PENDENTE(S)?\n(Os Atendidos não são alterados.)';
                                if (config[sel.value]) msg += '\nNovo valor: ' + inp.value;
                                if (sel.value === 'excluir') msg += '\n\nATENÇÃO: a exclusão não pode ser desfeita.';
                                if (!confirm(msg)) e.preventDefault();
                            });
                        })();
                    </script>
                <?php endif; ?>
            </div>
            <div class="painel-edi px-2 pb-2" data-painel="novo" hidden>

                <form method="POST" class="row g-2 align-items-end mt-3">
                    <input type="hidden" name="acao" value="inserir_manual">
                    <input type="hidden" name="pagina_atual" value="<?php echo $pagina; ?>">
                    <input type="hidden" name="busca_atual" value="<?php echo htmlspecialchars($busca); ?>">
                    <input type="hidden" name="ano_atual" value="<?php echo htmlspecialchars($anoFiltro); ?>">
                    <input type="hidden" name="projeto_atual" value="<?php echo htmlspecialchars($projetoFiltro); ?>">
                    <input type="hidden" name="modelo_atual" value="<?php echo htmlspecialchars($modeloFiltro); ?>">
                    <input type="hidden" name="evento_atual" value="<?php echo htmlspecialchars($eventoFiltro); ?>">
                    <input type="hidden" name="planta_atual" value="<?php echo htmlspecialchars($plantaFiltro); ?>">
                    <input type="hidden" name="filtro_atual" value="<?php echo htmlspecialchars($filtro); ?>">
                    <div class="col-auto">
                        <label class="form-label small mb-1">Material *</label>
                        <input type="text" name="material_manual" list="lista_materiais" class="form-control form-control-sm" style="width:140px" required>
                    </div>
                    <?php if ($ediTemPlanta): ?>
                    <div class="col-auto">
                        <label class="form-label small mb-1">Planta <span class="text-danger">*</span></label>
                        <input type="text" name="planta_manual" list="lista_plantas_edi" class="form-control form-control-sm" style="width:110px" placeholder="ex.: 2403" maxlength="10" autocomplete="off" required>
                        <datalist id="lista_plantas_edi">
                            <?php foreach ($plantasEdiOpcoes as $codPlanta => $nomePlanta): ?>
                                <option value="<?php echo htmlspecialchars((string) $codPlanta); ?>"><?php echo htmlspecialchars($nomePlanta); ?></option>
                            <?php endforeach; ?>
                        </datalist>
                    </div>
                    <?php endif; ?>
                    <div class="col-auto">
                        <label class="form-label small mb-1">Evento *</label>
                        <input type="text" name="evento_manual" class="form-control form-control-sm" style="width:120px" required>
                    </div>
                    <div class="col-auto">
                        <label class="form-label small mb-1">Data *</label>
                        <input type="text" name="data_manual" class="form-control form-control-sm" style="width:120px" placeholder="dd/mm/aaaa" required>
                    </div>
                    <div class="col-auto">
                        <label class="form-label small mb-1">Quantidade *</label>
                        <input type="text" name="quantidade_manual" class="form-control form-control-sm text-end" style="width:110px" required>
                    </div>
                    <div class="col-auto">
                        <button type="submit" class="btn btn-primary btn-sm">Adicionar</button>
                    </div>
                    <div class="col-12">
                        <small class="text-muted">Semana e ano são calculados automaticamente a partir da data (rótulo de safra: semana 30–53 = 2026; 1–29 = 2027), igual ao CSV.</small>
                    </div>
                </form>
            </div>
        </div>
        <script>
            (function () {
                const barra = document.querySelector('.barra-acoes-edi');
                const abrir = (nome) => {
                    barra.querySelectorAll('.painel-edi').forEach((p) => { p.hidden = p.dataset.painel !== nome; });
                    barra.querySelectorAll('.btn-painel').forEach((b) => b.classList.toggle('active', b.dataset.painel === nome));
                };
                barra.querySelectorAll('.btn-painel').forEach((b) => b.addEventListener('click', () => {
                    abrir(b.classList.contains('active') ? '' : b.dataset.painel);
                }));
                if (barra.dataset.aberto) abrir(barra.dataset.aberto);
            })();
        </script>
        <div class="card p-2 mb-3">
            <form method="GET" class="row g-2 align-items-center">
                <input type="hidden" name="filtro" value="<?php echo htmlspecialchars($filtro); ?>">
                <div class="col-auto flex-grow-1">
                    <input type="text" name="busca" class="form-control" placeholder="Buscar por material, projeto ou evento..." value="<?php echo htmlspecialchars($busca); ?>">
                </div>
                <div class="col-auto">
                    <select name="ano" class="form-select" onchange="this.form.submit()">
                        <option value="">Todos os anos</option>
                        <?php foreach ($anosDisponiveis as $anoOpcao): ?>
                            <option value="<?php echo (int) $anoOpcao; ?>" <?php echo ((string) $anoFiltro === (string) $anoOpcao) ? 'selected' : ''; ?>><?php echo (int) $anoOpcao; ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-auto">
                    <select name="projeto" class="form-select" onchange="this.form.submit()">
                        <option value="">Todos os projetos</option>
                        <?php foreach ($projetosDisponiveis as $projetoOpcao): ?>
                            <option value="<?php echo htmlspecialchars($projetoOpcao); ?>" <?php echo ($projetoFiltro === $projetoOpcao) ? 'selected' : ''; ?>><?php echo htmlspecialchars($projetoOpcao); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php if ($ediTemPlanta): ?>
                <div class="col-auto">
                    <select name="planta" class="form-select" onchange="this.form.submit()">
                        <option value="">Todas as plantas</option>
                        <?php foreach ($plantasEdiOpcoes as $codPlantaF => $nomePlantaF): ?>
                            <option value="<?php echo htmlspecialchars($codPlantaF); ?>" <?php echo $plantaFiltro === (string) $codPlantaF ? 'selected' : ''; ?>><?php echo htmlspecialchars($nomePlantaF); ?></option>
                        <?php endforeach; ?>
                        <option value="__SEM__" <?php echo $plantaFiltro === '__SEM__' ? 'selected' : ''; ?>>Sem planta</option>
                    </select>
                </div>
                <?php endif; ?>
                <div class="col-auto">
                    <select name="modelo" class="form-select" onchange="this.form.submit()">
                        <option value="">Todos os modelos</option>
                        <?php foreach ($modelosDisponiveis as $modeloOpcao): ?>
                            <option value="<?php echo htmlspecialchars($modeloOpcao); ?>" <?php echo ($modeloFiltro === $modeloOpcao) ? 'selected' : ''; ?>><?php echo htmlspecialchars($modeloOpcao); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-auto">
                    <select name="evento" class="form-select" onchange="this.form.submit()">
                        <option value="">Todos os eventos</option>
                        <?php foreach ($eventosDisponiveis as $eventoOpcao): ?>
                            <option value="<?php echo htmlspecialchars($eventoOpcao); ?>" <?php echo ($eventoFiltro === $eventoOpcao) ? 'selected' : ''; ?>><?php echo htmlspecialchars($eventoOpcao); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-auto">
                    <div class="btn-group" role="group">
                        <a href="?busca=<?php echo urlencode($busca); ?>&ano=<?php echo urlencode($anoFiltro); ?>&projeto=<?php echo urlencode($projetoFiltro); ?>&modelo=<?php echo urlencode($modeloFiltro); ?>&evento=<?php echo urlencode($eventoFiltro); ?>&planta=<?php echo urlencode($plantaFiltro); ?>&filtro=" class="btn btn-outline-secondary btn-sm <?php echo $filtro === '' ? 'active' : ''; ?>">Todos</a>
                        <a href="?busca=<?php echo urlencode($busca); ?>&ano=<?php echo urlencode($anoFiltro); ?>&projeto=<?php echo urlencode($projetoFiltro); ?>&modelo=<?php echo urlencode($modeloFiltro); ?>&evento=<?php echo urlencode($eventoFiltro); ?>&planta=<?php echo urlencode($plantaFiltro); ?>&filtro=pendente" class="btn btn-outline-secondary btn-sm <?php echo $filtro === 'pendente' ? 'active' : ''; ?>">Pendentes</a>
                        <a href="?busca=<?php echo urlencode($busca); ?>&ano=<?php echo urlencode($anoFiltro); ?>&projeto=<?php echo urlencode($projetoFiltro); ?>&modelo=<?php echo urlencode($modeloFiltro); ?>&evento=<?php echo urlencode($eventoFiltro); ?>&planta=<?php echo urlencode($plantaFiltro); ?>&filtro=atendido" class="btn btn-outline-secondary btn-sm <?php echo $filtro === 'atendido' ? 'active' : ''; ?>">Atendidos</a>
                    </div>
                </div>
                <div class="col-auto">
                    <button type="submit" class="btn btn-primary">Buscar</button>
                    <a href="edi.php" class="btn btn-outline-secondary">Limpar</a>
                    <a href="?busca=<?php echo urlencode($busca); ?>&ano=<?php echo urlencode($anoFiltro); ?>&projeto=<?php echo urlencode($projetoFiltro); ?>&modelo=<?php echo urlencode($modeloFiltro); ?>&evento=<?php echo urlencode($eventoFiltro); ?>&planta=<?php echo urlencode($plantaFiltro); ?>&filtro=<?php echo urlencode($filtro); ?>&exportar=csv" class="btn btn-outline-primary">Exportar CSV</a>
                </div>
            </form>
        </div>

        <?php if ($flash !== '' && isset($flashMap[$flash])): ?>
            <div class="alert alert-<?php echo $flashMap[$flash][0]; ?> py-2"><?php echo htmlspecialchars($flashMap[$flash][1]); ?></div>
        <?php endif; ?>
        <?php if (isset($_GET['excluido'])): ?>
            <div class="alert alert-success py-2">✅ Evento excluído.</div>
        <?php endif; ?>

        <datalist id="lista_materiais">
            <?php foreach ($materiaisDisponiveis as $m): ?>
                <option value="<?php echo htmlspecialchars($m); ?>">
            <?php endforeach; ?>
        </datalist>


        <div class="card">
            <div class="card-body table-responsive">
                <table class="table table-hover table-sm edi-table">
                    <colgroup>
                        <col style="width:9%"><!-- Situação -->
                        <col style="width:8%"><!-- Material -->
                        <?php if ($ediTemPlanta): ?><col style="width:6%"><!-- Planta --><?php endif; ?>
                        <col style="width:<?php echo $ediTemPlanta ? 17 : 20; ?>%"><!-- Tipo -->
                        <col style="width:<?php echo $ediTemPlanta ? 11 : 12; ?>%"><!-- Projeto -->
                        <col style="width:10%"><!-- Modelo -->
                        <col style="width:<?php echo $ediTemPlanta ? 12 : 14; ?>%"><!-- Evento -->
                        <col style="width:6%"><!-- Semana -->
                        <col style="width:7%"><!-- Quantidade -->
                        <col style="width:8%"><!-- Data -->
                        <col style="width:6%"><!-- Excluir -->
                    </colgroup>
                    <thead>
                        <tr>
                            <th>Situação</th>
                            <th>Material</th>
                            <?php if ($ediTemPlanta): ?><th class="text-center">Planta</th><?php endif; ?>
                            <th>Tipo</th>
                            <th>Projeto</th>
                            <th>Modelo</th>
                            <th>Evento</th>
                            <th class="text-center">Semana</th>
                            <th class="text-center">Quantidade</th>
                            <th class="text-center">Data</th>
                            <th class="text-center" title="Excluir">Excluir</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($rows)): ?>
                            <tr><td colspan="<?php echo $ediTemPlanta ? 11 : 10; ?>" class="text-center text-muted">Nenhum registro encontrado.</td></tr>
                        <?php else: ?>
                            <?php foreach ($rows as $row): ?>
                                <?php
                                $estaAtendido = (int) ($row['atendido'] ?? 0) === 1;
                                $idLinha = (int) $row['id'];
                                $emEdicao = ($editando === $idLinha);
                                $linkVoltar = '?pagina=' . $pagina . '&busca=' . urlencode($busca) . '&ano=' . urlencode($anoFiltro) . '&projeto=' . urlencode($projetoFiltro) . '&modelo=' . urlencode($modeloFiltro) . '&evento=' . urlencode($eventoFiltro) . '&planta=' . urlencode($plantaFiltro) . '&filtro=' . urlencode($filtro);
                                ?>
                                <tr id="linha-<?php echo $idLinha; ?>">
                                    <td>
                                        <form method="POST" class="m-0">
                                            <input type="hidden" name="acao" value="alternar_atendido">
                                            <input type="hidden" name="id" value="<?php echo $idLinha; ?>">
                                            <input type="hidden" name="pagina_atual" value="<?php echo $pagina; ?>">
                                            <input type="hidden" name="busca_atual" value="<?php echo htmlspecialchars($busca); ?>">
                                            <input type="hidden" name="ano_atual" value="<?php echo htmlspecialchars($anoFiltro); ?>">
                                            <input type="hidden" name="projeto_atual" value="<?php echo htmlspecialchars($projetoFiltro); ?>">
                                            <input type="hidden" name="modelo_atual" value="<?php echo htmlspecialchars($modeloFiltro); ?>">
                    <input type="hidden" name="evento_atual" value="<?php echo htmlspecialchars($eventoFiltro); ?>">
                    <input type="hidden" name="planta_atual" value="<?php echo htmlspecialchars($plantaFiltro); ?>">
                                            <input type="hidden" name="filtro_atual" value="<?php echo htmlspecialchars($filtro); ?>">
                                            <button type="submit"
                                                    class="situacao-toggle <?php echo $estaAtendido ? 'is-atendido' : 'is-pendente'; ?>"
                                                    title="<?php echo $estaAtendido ? 'Clique para reabrir' : 'Clique para marcar como atendido'; ?>">
                                                <span class="dot"></span>
                                                <?php echo $estaAtendido ? 'Atendido' : 'Pendente'; ?>
                                            </button>
                                        </form>
                                    </td>
                                    <td class="celula-editavel" data-id="<?php echo $idLinha; ?>" data-campo="material" data-valor-bruto="<?php echo htmlspecialchars($row['material'] ?? ''); ?>" title="Duplo clique para editar"><?php echo htmlspecialchars($row['material'] ?? ''); ?></td>
                                    <?php if ($ediTemPlanta): ?>
                                    <td class="text-center celula-editavel" data-id="<?php echo $idLinha; ?>" data-campo="planta" data-valor-bruto="<?php echo htmlspecialchars($row['planta'] ?? ''); ?>" title="Duplo clique para editar (ex.: 2401 = GVT, 2402 = GUA, 2403)"><?php echo htmlspecialchars($row['planta'] ?? ''); ?></td>
                                    <?php endif; ?>
                                    <td title="<?php echo htmlspecialchars($row['marca'] ?? ''); ?>"><?php echo htmlspecialchars($row['marca'] ?? ''); ?></td>
                                    <td title="<?php echo htmlspecialchars($row['projeto'] ?? ''); ?>"><span class="text-truncate-cell"><?php echo htmlspecialchars($row['projeto'] ?? ''); ?></span></td>
                                    <td class="celula-editavel" data-id="<?php echo $idLinha; ?>" data-campo="modelo" data-valor-bruto="<?php echo htmlspecialchars($row['modelo'] ?? ''); ?>" title="Duplo clique para editar — <?php echo htmlspecialchars($row['modelo'] ?? ''); ?>"><?php echo htmlspecialchars($row['modelo'] ?? ''); ?></td>
                                    <td class="celula-editavel" data-id="<?php echo $idLinha; ?>" data-campo="evento" data-valor-bruto="<?php echo htmlspecialchars($row['evento'] ?? ''); ?>" title="Duplo clique para editar"><?php echo htmlspecialchars($row['evento'] ?? ''); ?></td>
                                    <td class="text-center"><?php echo htmlspecialchars($row['semana'] ?? ''); ?></td>

                                    <td class="text-center celula-editavel" data-id="<?php echo $idLinha; ?>" data-campo="quantidade" data-valor-bruto="<?php echo htmlspecialchars($row['quantidade'] ?? ''); ?>" title="Duplo clique para editar"><?php echo htmlspecialchars($row['quantidade'] ?? ''); ?></td>
                                    <td class="text-center celula-editavel" data-id="<?php echo $idLinha; ?>" data-campo="data" data-valor-bruto="<?php echo htmlspecialchars(formatarDataBr($row['data_inicio'] ?? null)); ?>" title="Duplo clique para editar"><?php echo htmlspecialchars(formatarDataBr($row['data_inicio'] ?? null)); ?></td>
                                    <td class="text-center">
                                        <form method="POST" class="m-0" onsubmit="return confirm('Excluir este evento EDI? Essa ação não pode ser desfeita.');">
                                            <input type="hidden" name="acao" value="excluir_evento_edi">
                                            <input type="hidden" name="id" value="<?php echo $idLinha; ?>">
                                            <input type="hidden" name="pagina_atual" value="<?php echo $pagina; ?>">
                                            <input type="hidden" name="busca_atual" value="<?php echo htmlspecialchars($busca); ?>">
                                            <input type="hidden" name="ano_atual" value="<?php echo htmlspecialchars($anoFiltro); ?>">
                                            <input type="hidden" name="projeto_atual" value="<?php echo htmlspecialchars($projetoFiltro); ?>">
                                            <input type="hidden" name="modelo_atual" value="<?php echo htmlspecialchars($modeloFiltro); ?>">
                    <input type="hidden" name="evento_atual" value="<?php echo htmlspecialchars($eventoFiltro); ?>">
                    <input type="hidden" name="planta_atual" value="<?php echo htmlspecialchars($plantaFiltro); ?>">
                                            <input type="hidden" name="filtro_atual" value="<?php echo htmlspecialchars($filtro); ?>">
                                            <button type="submit" class="btn-remover-linha" title="Excluir">✕</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="d-flex justify-content-between align-items-center mt-3">
            <div>
                <?php if ($pagina > 1): ?>
                    <a href="?pagina=<?php echo $pagina - 1; ?>&busca=<?php echo urlencode($busca); ?>&ano=<?php echo urlencode($anoFiltro); ?>&projeto=<?php echo urlencode($projetoFiltro); ?>&modelo=<?php echo urlencode($modeloFiltro); ?>&evento=<?php echo urlencode($eventoFiltro); ?>&planta=<?php echo urlencode($plantaFiltro); ?>&filtro=<?php echo urlencode($filtro); ?>" class="btn btn-outline-primary btn-sm">← Anterior</a>
                <?php endif; ?>
            </div>
            <div class="text-muted">Página <?php echo $pagina; ?> de <?php echo $totalPaginas; ?></div>
            <div>
                <?php if ($pagina < $totalPaginas): ?>
                    <a href="?pagina=<?php echo $pagina + 1; ?>&busca=<?php echo urlencode($busca); ?>&ano=<?php echo urlencode($anoFiltro); ?>&projeto=<?php echo urlencode($projetoFiltro); ?>&modelo=<?php echo urlencode($modeloFiltro); ?>&evento=<?php echo urlencode($eventoFiltro); ?>&planta=<?php echo urlencode($plantaFiltro); ?>&filtro=<?php echo urlencode($filtro); ?>" class="btn btn-outline-primary btn-sm">Próxima →</a>
                <?php endif; ?>
            </div>
        </div>

        <div class="text-center mt-4">
            <a href="index.php" class="btn btn-outline-secondary">Voltar ao Dashboard</a>
        </div>
    </div>
    <script>
        window.INLINE_EDIT_ENDPOINT = 'edi.php';
        window.INLINE_EDIT_ACAO = 'ajax_editar_campo';
        window.FILTRO_ATUAL = <?php echo json_encode($filtro); ?>;
    </script>
    <script src="assets/inline-edit.js"></script>
    <script>
        // Alterna "Pendente"/"Atendido" via AJAX, sem recarregar a página.
        // Se a linha deixar de bater com o filtro atual (ex.: filtro=pendente
        // e a linha virou atendida), ela é removida da tabela na hora.
        document.addEventListener('submit', function (evento) {
            const form = evento.target;
            const acaoInput = form.querySelector('input[name="acao"]');
            if (!acaoInput || acaoInput.value !== 'alternar_atendido') return;

            evento.preventDefault();
            const dados = new URLSearchParams(new FormData(form));
            dados.set('acao', 'ajax_alternar_atendido');

            fetch('edi.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: dados.toString()
            })
                .then(r => r.json())
                .then(json => {
                    if (!json.ok) { alert(json.erro || 'Não foi possível atualizar.'); return; }

                    const linha = form.closest('tr');
                    const filtroAtual = window.FILTRO_ATUAL || '';
                    if ((filtroAtual === 'pendente' && json.atendido) || (filtroAtual === 'atendido' && !json.atendido)) {
                        linha.remove();
                        return;
                    }

                    const botao = form.querySelector('button[type="submit"]');
                    if (botao) {
                        botao.classList.remove('is-atendido', 'is-pendente');
                        botao.classList.add(json.classe);
                        botao.title = json.title;
                        botao.innerHTML = '<span class="dot"></span> ' + json.texto;
                    }
                })
                .catch(() => alert('Erro de conexão ao atualizar. Tente de novo.'));
        });
    </script>
    <script>
        // Exclusão recarrega a página (o registro some da tabela, então não há
        // linha pra manter na tela), mas guarda a posição do scroll antes de
        // enviar e restaura depois do reload, pra não voltar pro topo.
        document.addEventListener('submit', function (evento) {
            const form = evento.target;
            const acaoInput = form.querySelector('input[name="acao"]');
            if (acaoInput && acaoInput.value === 'excluir_evento_edi') {
                sessionStorage.setItem('edi_scroll', String(window.scrollY));
            }
        });
        window.addEventListener('DOMContentLoaded', function () {
            const scrollSalvo = sessionStorage.getItem('edi_scroll');
            if (scrollSalvo !== null) {
                window.scrollTo(0, parseInt(scrollSalvo, 10) || 0);
                sessionStorage.removeItem('edi_scroll');
            }
        });
    </script>
    <script>
        // Fallback pra garantir o scroll até a linha certa — a âncora (#linha-x)
        // já deveria fazer isso sozinha, mas algumas combinações de navegador/
        // cabeçalho fixo não respeitam isso direito. Isso força o scroll de
        // verdade, centralizando a linha na tela em vez de jogar ela pro topo.
        if (window.location.hash) {
            const alvo = document.querySelector(window.location.hash);
            if (alvo) {
                alvo.scrollIntoView({ block: 'center' });
            }
        }
    </script>
</body>
</html>
