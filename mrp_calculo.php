<?php

// Folga entre o RECEBIMENTO do material e o dia da DEMANDA (receber, conferir e
// disponibilizar): data de necessidade = data da demanda − este número de dias.
// Era 30; passou pra 20; agora 15. Nos comentários abaixo, "folga de recebimento" = esta
// constante. NÃO confundir com MRP_DIAS_COBERTURA_MINIMA_PARCELA (30, regra dos 30 dias)
// nem com MRP_DIAS_CHECAR_ANTES_PRODUCAO (30, início do Checar) — são coisas diferentes.
if (!defined('MRP_DIAS_RECEBIMENTO_ANTES_DEMANDA')) {
    define('MRP_DIAS_RECEBIMENTO_ANTES_DEMANDA', 15);
}

// Cobertura mínima de uma parcela (dias): não sugere compra que dure menos que isso
// depois de chegar. Se der pra adiar sem faltar, a necessidade é empurrada pra próxima
// parcela; se adiar causaria falta, esta parcela é aumentada pra cobrir esses dias.
if (!defined('MRP_DIAS_COBERTURA_MINIMA_PARCELA')) {
    define('MRP_DIAS_COBERTURA_MINIMA_PARCELA', 30);
}

// Demanda que fica descoberta ANTES da compra poder chegar (atraso/backlog do EDI):
//   false = não repõe (comportamento atual): a falta é "baixada" da simulação e a compra
//           cobre só a demanda a partir da chegada. ATENÇÃO: a linha do EDI continua
//           atendido = 0, então a Evolução geral segue mostrando o saldo negativo e
//           nenhuma revisão futura compra essa quantidade.
//   true  = repõe: a compra cobre também o atraso (o EDI em aberto ainda vai ser cobrado).
if (!defined('MRP_REPOR_ATRASO')) {
    define('MRP_REPOR_ATRASO', false);
}

// ---------- Frozen Zone / Checar (pedidos da Programação) ----------
// Lead Time = tempo de PRODUÇÃO. A partir da data de CHEGADA do pedido:
//   embarque           = chegada − Transit Time
//   começa a produzir  = embarque − Lead Time   → a partir daqui o pedido está FIRMADO
//   Frozen Zone        = período firmado a partir do início da produção (dias em Parâmetros);
//                        depois dele o pedido segue firmado até chegar (já embarcou)
//   Checar             = começa MRP_DIAS_CHECAR_ANTES_PRODUCAO dias antes de produzir e dura
//                        MRP_DIAS_JANELA_CHECAR dias: prazo pra confirmar ou alterar o pedido
// Situações (pela data de HOJE, muda sozinha conforme os dias passam):
//   'pendente'   antes do Checar — pode alterar
//   'checar'     dentro da janela do Checar — confirmar ou alterar
//   'aguardando' depois do Checar e antes de produzir — fica em branco
//   'firmado'    começou a produzir (ou já embarcou) — não pode alterar
// Ex.: chegada 05/04/2027, LT 30, TT 45, FZ 30 → embarque 19/02/2027, produção 20/01/2027,
// Checar 21/12 a 25/12/2026, firmado a partir de 20/01/2027 (Frozen Zone 20/01 a 18/02/2027).
if (!defined('MRP_DIAS_CHECAR_ANTES_PRODUCAO')) {
    define('MRP_DIAS_CHECAR_ANTES_PRODUCAO', 30);
}
if (!defined('MRP_DIAS_JANELA_CHECAR')) {
    define('MRP_DIAS_JANELA_CHECAR', 5);
}
if (!function_exists('classificarFrozenZone')) {
    function classificarFrozenZone(
        DateTimeImmutable $chegada,
        DateTimeImmutable $hoje,
        int $leadDias,
        int $transitDias,
        ?int $frozenDias = null
    ): array {
        $leadDias = max(0, $leadDias);
        $transitDias = max(0, $transitDias);
        $chegada = $chegada->setTime(0, 0);
        $hoje = $hoje->setTime(0, 0);
        $embarque = $chegada->modify("-{$transitDias} days");
        $inicioProducao = $embarque->modify("-{$leadDias} days");
        $checarInicio = $inicioProducao->modify('-' . MRP_DIAS_CHECAR_ANTES_PRODUCAO . ' days');
        // 5 dias corridos contando o 1º dia (ex.: 21/12 a 25/12)
        $checarFim = $checarInicio->modify('+' . max(0, MRP_DIAS_JANELA_CHECAR - 1) . ' days');
        $frozenFim = ($frozenDias !== null && $frozenDias > 0) ? $inicioProducao->modify('+' . ($frozenDias - 1) . ' days') : null;

        if ($hoje >= $inicioProducao) {
            $situacao = 'firmado';
        } elseif ($hoje >= $checarInicio && $hoje <= $checarFim) {
            $situacao = 'checar';
        } elseif ($hoje < $checarInicio) {
            $situacao = 'pendente';
        } else {
            $situacao = 'aguardando';
        }

        $texto = 'Chegada ' . $chegada->format('d/m/Y')
            . ' • embarque ' . $embarque->format('d/m/Y') . ' (−' . $transitDias . 'd TT)'
            . ' • começa a produzir ' . $inicioProducao->format('d/m/Y') . ' (−' . $leadDias . 'd LT)'
            . ($frozenFim !== null ? ' • Frozen Zone ' . $inicioProducao->format('d/m/Y') . ' a ' . $frozenFim->format('d/m/Y') : '')
            . ' • Checar ' . $checarInicio->format('d/m/Y') . ' a ' . $checarFim->format('d/m/Y');
        $texto .= [
            'firmado' => ' — FIRMADO, não pode alterar',
            'checar' => ' — CHECAR: confirmar ou alterar até ' . $checarFim->format('d/m/Y'),
            'pendente' => ' — pode alterar',
            'aguardando' => ' — Checar já passou; firma em ' . $inicioProducao->format('d/m/Y'),
        ][$situacao];

        return [
            'situacao' => $situacao,
            'embarque' => $embarque,
            'inicio_producao' => $inicioProducao,
            'checar_inicio' => $checarInicio,
            'checar_fim' => $checarFim,
            'frozen_fim' => $frozenFim,
            'texto' => $texto,
        ];
    }
}

// ---------- Planta (EDI por planta: 2401 GVT / 2402 GUA) ----------
// Normaliza o texto da planta vindo de planilha/formulário: "2401", "2401 — GVT",
// "GVT", "gvt" → "2401"; "2402", "GUA" → "2402". Outros valores voltam só sem espaços.
if (!function_exists('normalizarPlantaMrp')) {
    function normalizarPlantaMrp(?string $planta): string
    {
        $p = strtoupper(trim((string) $planta));
        if ($p === '') {
            return '';
        }
        if (preg_match('/\b(24\d{2})\b/', $p, $m)) {
            return $m[1];
        }
        $porSigla = ['GVT' => '2401', 'GUA' => '2402', 'GRU' => '2402', 'AMC' => '2403', 'CMC' => '2404'];
        return $porSigla[$p] ?? trim((string) $planta);
    }
}

// true se a coluna existe na tabela (resultado guardado por requisição). Usado pra
// telas funcionarem antes e depois de um ALTER TABLE (ex.: coluna "planta" no EDI).
if (!function_exists('tabelaTemColunaMrp')) {
    function tabelaTemColunaMrp(mysqli $conn, string $tabela, string $coluna): bool
    {
        static $mapas = [];   // por conexão: 'tabela.coluna' => true (null = information_schema indisponível)
        static $avulso = [];  // plano B: uma consulta por coluna (como era antes)
        if (!preg_match('/^[A-Za-z0-9_]+$/', $tabela) || !preg_match('/^[A-Za-z0-9_]+$/', $coluna)) {
            return false;
        }
        // DESEMPENHO: na 1ª chamada lê de uma vez TODAS as colunas de TODAS as tabelas do banco
        // (1 ida ao banco). Antes era um SHOW COLUMNS por coluna consultada — 20 a 40 idas ao
        // banco por tela só pra isso. Vale só durante a requisição: o próximo clique lê de novo,
        // então um ALTER TABLE continua valendo na hora.
        $idConn = spl_object_id($conn);
        if (!array_key_exists($idConn, $mapas)) {
            $mapas[$idConn] = null;
            try {
                $res = mysqli_query($conn, "SELECT LOWER(TABLE_NAME) AS t, LOWER(COLUMN_NAME) AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()");
                $mapa = [];
                while ($res && ($l = mysqli_fetch_assoc($res))) {
                    $mapa[$l['t'] . '.' . $l['c']] = true;
                }
                if (!empty($mapa)) {
                    $mapas[$idConn] = $mapa;
                }
            } catch (Throwable $e) {
                $mapas[$idConn] = null;
            }
        }
        if ($mapas[$idConn] !== null) {
            return isset($mapas[$idConn][strtolower($tabela) . '.' . strtolower($coluna)]);
        }
        $chave = $idConn . '|' . $tabela . '.' . $coluna;
        if (!array_key_exists($chave, $avulso)) {
            try {
                $res = mysqli_query($conn, "SHOW COLUMNS FROM `$tabela` LIKE '" . mysqli_real_escape_string($conn, $coluna) . "'");
                $avulso[$chave] = $res !== false && mysqli_num_rows($res) > 0;
            } catch (Throwable $e) {
                $avulso[$chave] = false;
            }
        }
        return $avulso[$chave];
    }
}

// Filtro de PLANTA entre EDI e BOM (pra usar logo depois de
// "JOIN edi e ON TRIM(b.material) = TRIM(e.material)"): EDI da 2401 só gera demanda
// pras linhas da BOM da 2401 (e pras linhas da BOM sem planta); EDI sem planta vale
// pra todas. Retorna '' se a tabela edi ou bomnova ainda não tiver a coluna planta.
if (!function_exists('condicaoPlantaEdiBomSql')) {
    function condicaoPlantaEdiBomSql(mysqli $conn, string $aliasBom = 'b', string $aliasEdi = 'e'): string
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $aliasBom) || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $aliasEdi)) {
            return '';
        }
        if (!tabelaTemColunaMrp($conn, 'edi', 'planta') || !tabelaTemColunaMrp($conn, 'bomnova', 'planta')) {
            return '';
        }
        return " AND (NULLIF(TRIM({$aliasEdi}.planta), '') IS NULL OR NULLIF(TRIM({$aliasBom}.planta), '') IS NULL OR TRIM({$aliasBom}.planta) = TRIM({$aliasEdi}.planta))";
    }
}

// ---------- Janelas de entrega (fornecedor × planta) ----------
// Alguns fornecedores só entregam em semanas definidas (planilha de janelas, tela
// "Janelas de entrega"). A data da janela = CHEGADA na Yapp. Fornecedor/planta sem
// janela cadastrada entrega a qualquer momento (comportamento normal).
// Depois da última data cadastrada, o padrão se repete sozinho: o intervalo mais
// comum (mediana, em semanas) entre as janelas cadastradas daquele fornecedor/planta.
if (!function_exists('chaveJanelaEntrega')) {
    function chaveJanelaEntrega(string $fornecedor, string $planta): string
    {
        return mb_strtoupper(trim(preg_replace('/\s+/', ' ', $fornecedor)), 'UTF-8') . '|' . normalizarPlantaMrp($planta);
    }
}
if (!function_exists('projetarJanelasEntrega')) {
    // $datas = ['Y-m-d', ...] ordenadas. Devolve as datas cadastradas + as projetadas até $fim.
    function projetarJanelasEntrega(array $datas, DateTimeImmutable $fim): array
    {
        $datas = array_values(array_unique($datas));
        sort($datas);
        $n = count($datas);
        if ($n === 0) {
            return [];
        }
        $passoSemanas = 1;
        if ($n >= 2) {
            $gaps = [];
            for ($i = 1; $i < $n; $i++) {
                $gaps[] = max(1, (int) round((strtotime($datas[$i]) - strtotime($datas[$i - 1])) / 86400 / 7));
            }
            sort($gaps);
            // Mediana SUPERIOR de propósito: com nº par de intervalos (ex.: 2, 3, 4, 8) fica
            // o maior dos dois do meio (4, e não 3,5) — precisa ser um nº inteiro de semanas,
            // e errar pra um intervalo maior é mais seguro que inventar janela que não existe.
            $passoSemanas = $gaps[intdiv(count($gaps), 2)];
        }
        $cursor = new DateTimeImmutable($datas[$n - 1]);
        $fimChave = $fim->format('Y-m-d');
        for ($guarda = 0; $guarda < 200; $guarda++) {
            $cursor = $cursor->modify('+' . ($passoSemanas * 7) . ' days');
            if ($cursor->format('Y-m-d') > $fimChave) {
                break;
            }
            $datas[] = $cursor->format('Y-m-d');
        }
        return $datas;
    }
}
if (!function_exists('gerarJanelasRegra')) {
    // Regra "a cada N semanas a partir de dd/mm": todas as datas da regra entre $de e $ate.
    function gerarJanelasRegra(string $inicio, int $semanas, DateTimeImmutable $de, DateTimeImmutable $ate): array
    {
        $semanas = max(1, $semanas);
        $passo = $semanas * 7;
        $ini = new DateTimeImmutable($inicio);
        $diff = (int) floor(($de->getTimestamp() - $ini->getTimestamp()) / 86400);
        $cursor = $diff > 0 ? $ini->modify('+' . (intdiv($diff, $passo) * $passo) . ' days') : $ini;
        $datas = [];
        for ($g = 0; $g < 400 && $cursor <= $ate; $g++) {
            if ($cursor >= $de) {
                $datas[] = $cursor->format('Y-m-d');
            }
            $cursor = $cursor->modify("+{$passo} days");
        }
        return $datas;
    }
}
if (!function_exists('aprenderJanelasHistorico')) {
    // Aprende a janela pelas ENTREGAS já recebidas (Programação Atendida ou com data
    // recebida) dos últimos 6 meses, por fornecedor (da BOM) e planta. Cada entrega conta
    // pela segunda-feira da semana. Só vale com 4+ semanas de entrega e intervalo regular
    // (60%+ dos intervalos iguais ao mais comum); senão o fornecedor fica "livre".
    // Devolve 'FORNECEDOR|planta' => ['passo' => semanas, 'ancora' => 'Y-m-d', 'entregas' => n, 'regular' => %].
    function aprenderJanelasHistorico(mysqli $conn, DateTimeImmutable $hoje): array
    {
        if (!tabelaTemColunaMrp($conn, 'programacao', 'planta')) {
            return [];
        }
        $temRecebida = tabelaTemColunaMrp($conn, 'programacao', 'data_recebida');
        $exprData = $temRecebida ? 'COALESCE(p.data_recebida, p.data)' : 'p.data';
        $condRecebida = $temRecebida ? 'OR p.data_recebida IS NOT NULL' : '';
        $desde = $hoje->modify('-6 months')->format('Y-m-d');
        $res = mysqli_query($conn, "
            SELECT b.fornecedor, TRIM(p.planta) AS planta, $exprData AS data
            FROM programacao p
            JOIN (SELECT TRIM(codigo_componente) AS c, MAX(UPPER(TRIM(fornecedor))) AS fornecedor
                  FROM bomnova WHERE fornecedor IS NOT NULL AND TRIM(fornecedor) <> ''
                  GROUP BY TRIM(codigo_componente)
                  HAVING COUNT(DISTINCT UPPER(TRIM(fornecedor))) = 1) b ON b.c = TRIM(p.codigo_componente)
            WHERE (COALESCE(p.atendido, 0) = 1 $condRecebida)
              AND NULLIF(TRIM(p.planta), '') IS NOT NULL
              AND $exprData >= '$desde' AND $exprData <= '" . $hoje->format('Y-m-d') . "'
        ");
        $semanasPorChave = [];
        while ($res && ($l = mysqli_fetch_assoc($res))) {
            $d = new DateTimeImmutable(substr((string) $l['data'], 0, 10));
            $segunda = $d->modify('-' . ((int) $d->format('N') - 1) . ' days')->format('Y-m-d');
            $semanasPorChave[chaveJanelaEntrega((string) $l['fornecedor'], (string) $l['planta'])][$segunda] = true;
        }
        $aprendidas = [];
        foreach ($semanasPorChave as $chave => $semanas) {
            $datas = array_keys($semanas);
            sort($datas);
            if (count($datas) < 4) {
                continue;
            }
            $gaps = [];
            for ($i = 1; $i < count($datas); $i++) {
                $gaps[] = max(1, (int) round((strtotime($datas[$i]) - strtotime($datas[$i - 1])) / 86400 / 7));
            }
            $contagem = array_count_values($gaps);
            arsort($contagem);
            $passo = (int) array_key_first($contagem);
            $regular = (int) round(reset($contagem) / count($gaps) * 100);
            if ($regular < 60 || $passo <= 1) {
                continue; // irregular, ou entrega toda semana = sem restrição
            }
            $aprendidas[$chave] = ['passo' => $passo, 'ancora' => end($datas), 'entregas' => count($datas), 'regular' => $regular];
        }
        return $aprendidas;
    }
}
if (!function_exists('carregarJanelasEntrega')) {
    // Mapa 'FORNECEDOR|planta' => ['Y-m-d', ...] até $fim. Prioridade:
    //   1) regra cadastrada (tela Janelas de entrega: a cada N semanas a partir de uma data);
    //   2) planilha importada (com o padrão repetido depois da última data);
    //   3) aprendida do histórico de entregas.
    // Sem nada disso, o fornecedor entrega a qualquer momento.
    function carregarJanelasEntrega(mysqli $conn, DateTimeImmutable $fim): array
    {
        // Cache por horizonte (antes ignorava $fim: 2ª chamada com outro horizonte reusava a 1ª)
        static $caches = [];
        $chaveFim = $fim->format('Y-m-d');
        if (isset($caches[$chaveFim])) {
            return $caches[$chaveFim];
        }
        $cache = &$caches[$chaveFim];
        $cache = [];
        $hoje = new DateTimeImmutable('today');
        $de = $hoje->modify('-14 days');
        foreach (aprenderJanelasHistorico($conn, $hoje) as $chave => $a) {
            $cache[$chave] = gerarJanelasRegra($a['ancora'], $a['passo'], $de, $fim);
        }
        if (tabelaTemColunaMrp($conn, 'janela_entrega', 'data')) {
            $res = mysqli_query($conn, "SELECT fornecedor, planta, data FROM janela_entrega ORDER BY data");
            $porChave = [];
            while ($res && ($l = mysqli_fetch_assoc($res))) {
                $porChave[chaveJanelaEntrega((string) $l['fornecedor'], (string) $l['planta'])][] = substr((string) $l['data'], 0, 10);
            }
            foreach ($porChave as $chave => $datas) {
                $cache[$chave] = projetarJanelasEntrega($datas, $fim);
            }
        }
        if (tabelaTemColunaMrp($conn, 'janela_regra', 'intervalo_semanas')) {
            $res = mysqli_query($conn, "SELECT fornecedor, planta, intervalo_semanas, data_inicio FROM janela_regra");
            while ($res && ($l = mysqli_fetch_assoc($res))) {
                $cache[chaveJanelaEntrega((string) $l['fornecedor'], (string) $l['planta'])] =
                    gerarJanelasRegra(substr((string) $l['data_inicio'], 0, 10), (int) $l['intervalo_semanas'], $de, $fim);
            }
        }
        return $cache;
    }
}
if (!function_exists('janelasDoComponente')) {
    // Janelas que valem pro componente: o primeiro fornecedor da lista (BOM, separados
    // por vírgula) que tiver janela cadastrada naquela planta. [] = entrega livre.
    function janelasDoComponente(array $mapaJanelas, ?string $fornecedores, ?string $planta): array
    {
        $planta = normalizarPlantaMrp((string) $planta);
        if ($planta === '' || empty($mapaJanelas)) {
            return [];
        }
        foreach (explode(',', (string) $fornecedores) as $forn) {
            $chave = chaveJanelaEntrega($forn, $planta);
            if (trim($forn) !== '' && !empty($mapaJanelas[$chave])) {
                return $mapaJanelas[$chave];
            }
        }
        return [];
    }
}
if (!function_exists('ajustarDataNaJanela')) {
    // Chegada na janela: a última janela ATÉ $data (antes, pra não chegar atrasado),
    // desde que não seja antes de $minimo (não dá pra chegar antes disso). Se não houver,
    // a primeira janela a partir de $minimo. Sem janelas, devolve $data.
    function ajustarDataNaJanela(array $janelas, string $data, string $minimo): string
    {
        if (empty($janelas)) {
            return $data;
        }
        $escolhida = null;
        foreach ($janelas as $j) {
            if ($j > $data) {
                break;
            }
            if ($j >= $minimo) {
                $escolhida = $j;
            }
        }
        if ($escolhida === null) {
            foreach ($janelas as $j) {
                if ($j >= $minimo) {
                    $escolhida = $j;
                    break;
                }
            }
        }
        return $escolhida ?? $data;
    }
}

// ---------- Lote de compra (MOQ × unit pack da importação) ----------
// Arredonda pra cima pro próximo múltiplo e garante o mínimo. Sem mínimo separado,
// o próprio múltiplo é o mínimo (regra antiga: MOQ como lote fechado).
if (!function_exists('arredondarLoteMrp')) {
    function arredondarLoteMrp(float $quantidade, float $multiplo, float $minimo = 0.0): float
    {
        $minimo = $minimo > 0 ? $minimo : $multiplo;
        $q = $multiplo > 0 ? ceil(round($quantidade / $multiplo, 6)) * $multiplo : $quantidade;
        return max($minimo, $q);
    }
}

// Conexão (só leitura) com o banco do site de Importação — mesmas variáveis IMPORT_DB_*
// do importacao/conexao.php. null se não configurado/indisponível (o MRP segue sem).
if (!function_exists('conectarImportacaoMrp')) {
    function conectarImportacaoMrp(): ?mysqli
    {
        static $c = false;
        if ($c !== false) {
            return $c;
        }
        $c = null;
        try {
            $host = getenv('IMPORT_DB_HOST') ?: '';
            $user = getenv('IMPORT_DB_USER') ?: '';
            if ($host === '' || $user === '') {
                return null;
            }
            $x = mysqli_init();
            mysqli_options($x, MYSQLI_OPT_CONNECT_TIMEOUT, 5);
            mysqli_ssl_set($x, null, null, getenv('IMPORT_DB_SSL_CA') ?: '/etc/ssl/certs/ca-certificates.crt', null, null);
            if (@mysqli_real_connect($x, (getenv('DB_PERSISTENTE') === '1' ? 'p:' : '') . $host, $user, getenv('IMPORT_DB_PASSWORD') ?: '', getenv('IMPORT_DB_NAME') ?: 'controle_importacao', (int) (getenv('IMPORT_DB_PORT') ?: 4000), null, MYSQLI_CLIENT_SSL)) {
                mysqli_set_charset($x, 'utf8mb4');
                $c = $x;
            }
        } catch (Throwable $e) {
            $c = null;
        }
        return $c;
    }
}

// Parâmetros de Importação por componente: unit pack (múltiplo de compra), medidas da
// embalagem (cm), peso. cbm_pack = L × W × H ÷ 1.000.000 (mesma conta da Release).
if (!function_exists('carregarParametrosImportacaoMrp')) {
    function carregarParametrosImportacaoMrp(): array
    {
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }
        $cache = [];
        $sqlParamImp = "SELECT TRIM(codigo_componente) AS c, unit_pack, length_cm, width_cm, height_cm, peso_unitario, g_weight, u_price FROM %s";
        $res = false;
        // DESEMPENHO: MRP e Importação estão no MESMO cluster (mesmo host e usuário). Aí a consulta
        // vai pela conexão do MRP que já está aberta (controle_importacao.parametros_importacao),
        // sem abrir uma 2ª conexão SSL a cada tela. Se não der (outro host, sem permissão),
        // usa a conexão própria da Importação, como antes.
        $connMrpAtual = $GLOBALS['conn'] ?? null;
        $bancoImp = getenv('IMPORT_DB_NAME') ?: 'controle_importacao';
        if ($connMrpAtual instanceof mysqli && preg_match('/^[A-Za-z0-9_]+$/', $bancoImp)
            && (getenv('IMPORT_DB_HOST') ?: '') !== '' && (getenv('IMPORT_DB_HOST') ?: '') === (getenv('DB_HOST') ?: '')
            && (getenv('IMPORT_DB_USER') ?: '') === (getenv('DB_USER') ?: '')) {
            try {
                $res = mysqli_query($connMrpAtual, sprintf($sqlParamImp, "`{$bancoImp}`.parametros_importacao"));
            } catch (Throwable $e) {
                $res = false;
            }
        }
        if (!$res) {
            $ci = conectarImportacaoMrp();
            if ($ci === null) {
                return $cache;
            }
        }
        try {
            if (!$res) {
                $res = mysqli_query($ci, sprintf($sqlParamImp, 'parametros_importacao'));
            }
            while ($res && ($l = mysqli_fetch_assoc($res))) {
                $up = (float) ($l['unit_pack'] ?? 0);
                $L = (float) ($l['length_cm'] ?? 0); $W = (float) ($l['width_cm'] ?? 0); $H = (float) ($l['height_cm'] ?? 0);
                $cache[(string) $l['c']] = [
                    'unit_pack' => $up > 0 ? $up : null,
                    'length' => $L, 'width' => $W, 'height' => $H,
                    'cbm_pack' => ($L > 0 && $W > 0 && $H > 0) ? $L * $W * $H / 1000000 : null,
                    'peso' => $l['peso_unitario'] !== null ? (float) $l['peso_unitario'] : null,
                    'g_weight' => $l['g_weight'] !== null ? (float) $l['g_weight'] : null,
                    'u_price' => $l['u_price'] !== null ? (float) $l['u_price'] : null,
                ];
            }
        } catch (Throwable $e) {
            $cache = [];
        }
        return $cache;
    }
}

// Lote efetivo: com unit pack na Importação, ele é o MÚLTIPLO e o MOQ vira o MÍNIMO
// (arredondado pra pack fechado). Sem unit pack, vale a regra antiga (MOQ = múltiplo).
if (!function_exists('loteCompraMrp')) {
    function loteCompraMrp(float $moq, ?array $paramImp): array
    {
        $up = (float) ($paramImp['unit_pack'] ?? 0);
        // Unit pack MAIOR que o MOQ (ex.: MOQ 12.000, pack 120.000): o fornecedor aceita
        // pedido de MOQ, sem fechar o pack — vale o MOQ como mínimo e múltiplo.
        if ($up > 0 && !($moq > 0 && $up > $moq + 0.0001)) {
            $min = $moq > 0 ? ceil(round($moq / $up, 6)) * $up : $up;
            return ['multiplo' => $up, 'minimo' => $min, 'origem' => 'unit_pack'];
        }
        return ['multiplo' => $moq, 'minimo' => $moq, 'origem' => 'moq'];
    }
}

// CBM de uma quantidade: PACK = quantidade ÷ unit pack; CBM = PACK × volume do pack.
if (!function_exists('cbmQuantidadeMrp')) {
    function cbmQuantidadeMrp(?array $paramImp, float $quantidade): ?float
    {
        if (!$paramImp || empty($paramImp['unit_pack']) || empty($paramImp['cbm_pack'])) {
            return null;
        }
        return ceil(round($quantidade / $paramImp['unit_pack'], 6)) * $paramImp['cbm_pack'];
    }
}

// ---------- Notas do componente (tela Detalhe) ----------
// Tipos: nota (só aviso), defeito (a quantidade sai do estoque do MRP — compra repõe),
// parado (não sugere compra; o consumo continua contando). Só notas ATIVAS valem.
if (!function_exists('carregarNotasComponentes')) {
    function carregarNotasComponentes(mysqli $conn): array
    {
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }
        $cache = [];
        try {
        if (!tabelaTemColunaMrp($conn, 'componente_nota', 'tipo')) {
            return $cache;
        }
        // Notas por Processo / PO (coluna referencia preenchida) são livres e não entram no MRP
        $soComponente = tabelaTemColunaMrp($conn, 'componente_nota', 'referencia') ? " AND (referencia IS NULL OR TRIM(referencia) = '' OR referencia = 'componente')" : '';
        // Nota finalizada (Controle) não tem mais efeito: defeito volta pro estoque, parado volta a sugerir compra
        if (tabelaTemColunaMrp($conn, 'componente_nota', 'finalizado')) { $soComponente .= " AND COALESCE(finalizado, 0) = 0"; }
        $res = mysqli_query($conn, "SELECT id, TRIM(codigo_componente) AS c, COALESCE(TRIM(planta), '') AS planta, tipo, quantidade, texto, criado_por, criado_em FROM componente_nota WHERE ativo = 1{$soComponente} ORDER BY criado_em DESC");
        while ($res && ($l = mysqli_fetch_assoc($res))) {
            $c = (string) $l['c'];
            $cache[$c] ??= ['defeito' => 0.0, 'defeito_planta' => [], 'parado' => false, 'notas' => []];
            if ($l['tipo'] === 'defeito' && (float) $l['quantidade'] > 0) {
                $cache[$c]['defeito'] += (float) $l['quantidade'];
                $pl = normalizarPlantaMrp($l['planta']);
                $cache[$c]['defeito_planta'][$pl] = ($cache[$c]['defeito_planta'][$pl] ?? 0.0) + (float) $l['quantidade'];
            }
            if ($l['tipo'] === 'parado') {
                $cache[$c]['parado'] = true;
            }
            $cache[$c]['notas'][] = $l;
        }
        } catch (Throwable $e) {
            error_log('carregarNotasComponentes: ' . $e->getMessage());
            $cache = [];
        }
        return $cache;
    }
}

// Texto curto das notas ativas (tooltip das telas)
if (!function_exists('textoNotasComponente')) {
    function textoNotasComponente(?array $info): string
    {
        if (!$info) {
            return '';
        }
        $rot = ['nota' => 'Nota', 'defeito' => 'Defeito', 'parado' => 'Parado'];
        $partes = [];
        foreach ($info['notas'] as $n) {
            $t = ($rot[$n['tipo']] ?? $n['tipo']);
            if ($n['tipo'] === 'defeito') {
                $t .= ' ' . rtrim(rtrim(number_format((float) $n['quantidade'], 2, ',', '.'), '0'), ',');
            }
            $partes[] = $t . ': ' . trim((string) $n['texto']);
        }
        return implode(' | ', $partes);
    }
}

// ---------- Volumes do projeto (tela Controle) ----------
// Tabela projeto_volume: uma linha por SAP PN (= material da BOM/EDI) com SOP/EOP.
// Fim do material = 31/12 do ano do EOP. Retorna [material => 'AAAA-12-31'].
if (!function_exists('carregarFimPorMaterialMrp')) {
    function carregarFimPorMaterialMrp(mysqli $conn): array
    {
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }
        $cache = [];
        try {
            if (!tabelaTemColunaMrp($conn, 'projeto_volume', 'sap_pn') || !tabelaTemColunaMrp($conn, 'projeto_volume', 'eop')) {
                return $cache;
            }
            // Com mês (eop_mes): fim = último dia do mês do EOP. Só com ano: 31/12 do EOP.
            $temMes = tabelaTemColunaMrp($conn, 'projeto_volume', 'eop_mes');
            $res = mysqli_query($conn, "SELECT TRIM(sap_pn) AS m, MAX(eop) AS eop" . ($temMes ? ", MAX(eop_mes) AS eop_mes" : '') . " FROM projeto_volume
                WHERE sap_pn IS NOT NULL AND TRIM(sap_pn) <> '' AND (eop IS NOT NULL" . ($temMes ? " OR eop_mes IS NOT NULL" : '') . ") GROUP BY TRIM(sap_pn)");
            while ($res && ($l = mysqli_fetch_assoc($res))) {
                $mes = $temMes && !empty($l['eop_mes']) ? substr((string) $l['eop_mes'], 0, 10) : null;
                if ($mes !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $mes)) {
                    $cache[(string) $l['m']] = (new DateTimeImmutable($mes))->format('Y-m-t');
                    continue;
                }
                $ano = (int) $l['eop'];
                if ($ano >= 2000 && $ano <= 2100) {
                    $cache[(string) $l['m']] = sprintf('%04d-12-31', $ano);
                }
            }
        } catch (Throwable $e) {
            error_log('carregarFimPorMaterialMrp: ' . $e->getMessage());
            $cache = [];
        }
        return $cache;
    }
}

// ---------- Fim de projeto (tela Excesso e obsolescência) ----------
// Demanda do EDI DEPOIS do fim do projeto da linha da BOM é ignorada. Usar logo
// depois do JOIN edi (junto com condicaoPlantaEdiBomSql). '' se a tabela não existir.
if (!function_exists('condicaoFimProjetoSql')) {
    function condicaoFimProjetoSql(mysqli $conn, string $aliasBom = 'b', string $aliasEdi = 'e'): string
    {
        // Sem subconsulta dentro do JOIN (o TiDB não aceita bem): as datas de fim são
        // lidas aqui e entram como condição fixa. Qualquer erro → sem filtro (não derruba a tela).
        static $cache = [];
        $chave = $aliasBom . '|' . $aliasEdi;
        if (isset($cache[$chave])) {
            return $cache[$chave];
        }
        $cache[$chave] = '';
        try {
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $aliasBom) || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $aliasEdi)
                || !tabelaTemColunaMrp($conn, 'edi', 'data_inicio')) {
                return '';
            }
            $partes = [];
            // Antigo: fim por nome de projeto (projeto_fim), se a tabela existir
            if (tabelaTemColunaMrp($conn, 'projeto_fim', 'data_fim') && tabelaTemColunaMrp($conn, 'projeto_fim', 'projeto')
                && tabelaTemColunaMrp($conn, 'bomnova', 'projeto')) {
                // Hierarquia única (igual a carregarFimProjetoComponentes): material com EOP em
                // Projetos e volumes segue o EOP dele; o fim por projeto só vale pros materiais SEM EOP.
                $matsComEop = array_map(fn($m) => "'" . mysqli_real_escape_string($conn, (string) $m) . "'", array_keys(carregarFimPorMaterialMrp($conn)));
                $semEopMaterial = (!empty($matsComEop) && tabelaTemColunaMrp($conn, 'edi', 'material'))
                    ? " AND TRIM({$aliasEdi}.material) NOT IN (" . implode(',', $matsComEop) . ")" : '';
                $res = mysqli_query($conn, "SELECT TRIM(projeto) AS projeto, data_fim FROM projeto_fim WHERE projeto IS NOT NULL AND TRIM(projeto) <> '' AND data_fim IS NOT NULL");
                while ($res && ($l = mysqli_fetch_assoc($res))) {
                    $proj = mysqli_real_escape_string($conn, mb_strtoupper((string) $l['projeto'], 'UTF-8'));
                    $fim = substr((string) $l['data_fim'], 0, 10);
                    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fim)) { continue; }
                    $partes[] = "(UPPER(TRIM(COALESCE({$aliasBom}.projeto, ''))) = '{$proj}' AND {$aliasEdi}.data_inicio > '{$fim}'{$semEopMaterial})";
                }
            }
            // Novo: fim por material (SAP PN + EOP da tabela projeto_volume), agrupado por data
            if (tabelaTemColunaMrp($conn, 'edi', 'material')) {
                $porData = [];
                foreach (carregarFimPorMaterialMrp($conn) as $mat => $fim) {
                    $porData[$fim][] = "'" . mysqli_real_escape_string($conn, (string) $mat) . "'";
                }
                foreach ($porData as $fim => $mats) {
                    $partes[] = "(TRIM({$aliasEdi}.material) IN (" . implode(',', $mats) . ") AND {$aliasEdi}.data_inicio > '{$fim}')";
                }
            }
            if (!empty($partes)) {
                $cache[$chave] = ' AND NOT (' . implode(' OR ', $partes) . ')';
            }
        } catch (Throwable $e) {
            error_log('condicaoFimProjetoSql: ' . $e->getMessage());
            $cache[$chave] = '';
        }
        return $cache[$chave];
    }
}

// Componente cujas linhas da BOM (que planejam) TODAS têm fim → data do último fim.
// Fim da linha = EOP do material (projeto_volume) ou, se não tiver, fim do projeto (projeto_fim).
// Depois dela não sugere compra. Quem tem alguma linha sem fim fica de fora.
if (!function_exists('carregarFimProjetoComponentes')) {
    function carregarFimProjetoComponentes(mysqli $conn): array
    {
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }
        $cache = [];
        try {
            foreach ([['bomnova', 'codigo_componente'], ['bomnova', 'material'], ['bomnova', 'projeto'], ['bomnova', 'mrp']] as [$tbF, $colF]) {
                if (!tabelaTemColunaMrp($conn, $tbF, $colF)) {
                    error_log("carregarFimProjetoComponentes: falta a coluna {$tbF}.{$colF}");
                    return $cache;
                }
            }
            $fimMat = carregarFimPorMaterialMrp($conn);
            $fimProj = [];
            if (tabelaTemColunaMrp($conn, 'projeto_fim', 'data_fim') && tabelaTemColunaMrp($conn, 'projeto_fim', 'projeto')) {
                $res = mysqli_query($conn, "SELECT TRIM(projeto) AS p, MAX(data_fim) AS f FROM projeto_fim WHERE projeto IS NOT NULL AND data_fim IS NOT NULL GROUP BY TRIM(projeto)");
                while ($res && ($l = mysqli_fetch_assoc($res))) { $fimProj[mb_strtoupper((string) $l['p'], 'UTF-8')] = substr((string) $l['f'], 0, 10); }
            }
            if (empty($fimMat) && empty($fimProj)) {
                return $cache;
            }
            $res = mysqli_query($conn, "SELECT DISTINCT TRIM(codigo_componente) AS c, TRIM(COALESCE(material, '')) AS m, TRIM(COALESCE(projeto, '')) AS p
                FROM bomnova
                WHERE codigo_componente IS NOT NULL AND TRIM(codigo_componente) <> '' AND (mrp IS NULL OR UPPER(TRIM(mrp)) <> 'N')");
            $semFim = [];
            $maxFim = [];
            while ($res && ($l = mysqli_fetch_assoc($res))) {
                $c = (string) $l['c'];
                $f = $fimMat[(string) $l['m']] ?? ($fimProj[mb_strtoupper((string) $l['p'], 'UTF-8')] ?? null);
                if ($f === null) { $semFim[$c] = true; continue; }
                if (!isset($maxFim[$c]) || $f > $maxFim[$c]) { $maxFim[$c] = $f; }
            }
            foreach ($maxFim as $c => $f) {
                if (!isset($semFim[$c])) { $cache[(string) $c] = $f; }
            }
        } catch (Throwable $e) {
            error_log('carregarFimProjetoComponentes: ' . $e->getMessage());
            $cache = [];
        }
        return $cache;
    }
}

// Data de horizonte que É o fim do projeto. É uma data normal (DateTimeImmutable), só
// "marcada": calcularParcelasCompraPlanejamento() reconhece a marca e, nesse caso,
// sugere só a quantidade exata que falta até o fim (sem MOQ / lote, sem sobra).
if (!class_exists('MrpDataFimProjeto')) {
    class MrpDataFimProjeto extends DateTimeImmutable {}
}

// Horizonte de cálculo limitado ao fim do projeto (componente só de projetos encerrados)
if (!function_exists('horizonteComFimProjeto')) {
    function horizonteComFimProjeto(DateTimeImmutable $horizonte, ?string $fim): DateTimeImmutable
    {
        if (!$fim) {
            return $horizonte;
        }
        $f = new MrpDataFimProjeto($fim);
        return $f < $horizonte ? $f : $horizonte;
    }
}

if (!function_exists('distribuirDemandaMensalSemanal')) {
    // EDI com previsão MENSAL (o mês inteiro lançado no dia 1, sem outra data no mês):
    // divide em partes iguais pelas semanas do mês (dia 1, 8, 15, 22, 29). Usado no
    // cálculo da compra de fornecedor COM janela semanal, pra compra seguir as janelas
    // em lotes semanais em vez de um lote grande por mês. O EDI e as telas de saldo
    // continuam mostrando a demanda como veio.
    function distribuirDemandaMensalSemanal(array $demandaPorData): array
    {
        $porMes = [];
        foreach ($demandaPorData as $d => $q) {
            $porMes[substr((string) $d, 0, 7)][] = (string) $d;
        }
        $saida = [];
        foreach ($demandaPorData as $d => $q) {
            $d = (string) $d;
            $q = (float) $q;
            $mensal = substr($d, 8, 2) === '01' && count($porMes[substr($d, 0, 7)]) === 1 && $q > 0;
            if (!$mensal) {
                $saida[$d] = ($saida[$d] ?? 0.0) + $q;
                continue;
            }
            $ini = new DateTimeImmutable($d);
            $semanas = [];
            for ($c = $ini; $c->format('Y-m') === $ini->format('Y-m'); $c = $c->modify('+7 days')) {
                $semanas[] = $c->format('Y-m-d');
            }
            $parte = $q / count($semanas);
            foreach ($semanas as $s) {
                $saida[$s] = ($saida[$s] ?? 0.0) + $parte;
            }
        }
        ksort($saida);
        return $saida;
    }
}

// DESEMPENHO: dias de $inicio até $fim (inclusive) como [objetos de data, textos 'Y-m-d'].
// Montado uma vez por requisição e reaproveitado (os objetos são imutáveis, dá pra dividir).
if (!function_exists('diasDoHorizonteMrp')) {
    function diasDoHorizonteMrp(DateTimeImmutable $inicio, DateTimeImmutable $fim): array
    {
        static $cache = [];
        $chaveIni = $inicio->format('Y-m-d H:i:s e');
        if (!isset($cache[$chaveIni])) {
            $cache[$chaveIni] = ['dias' => [], 'chaves' => [], 'proximo' => $inicio];
        }
        $c = &$cache[$chaveIni];
        while ($c['proximo'] <= $fim) {
            $c['dias'][] = $c['proximo'];
            $c['chaves'][] = $c['proximo']->format('Y-m-d');
            $c['proximo'] = $c['proximo']->modify('+1 day');
        }
        $fimChave = $fim->format('Y-m-d');
        $n = count($c['chaves']);
        while ($n > 0 && ($c['chaves'][$n - 1] > $fimChave || $c['dias'][$n - 1] > $fim)) {
            $n--;
        }
        return [array_slice($c['dias'], 0, $n), array_slice($c['chaves'], 0, $n)];
    }
}

// DESEMPENHO: dias de $inicio até $fim (inclusive) como [objetos de data, textos 'Y-m-d'].
// Montado uma vez por requisição e reaproveitado (os objetos são imutáveis, dá pra dividir).
if (!function_exists('diasDoHorizonteMrp')) {
    function diasDoHorizonteMrp(DateTimeImmutable $inicio, DateTimeImmutable $fim): array
    {
        static $cache = [];
        $chaveIni = $inicio->format('Y-m-d H:i:s e');
        if (!isset($cache[$chaveIni])) {
            $cache[$chaveIni] = ['dias' => [], 'chaves' => [], 'proximo' => $inicio];
        }
        $c = &$cache[$chaveIni];
        while ($c['proximo'] <= $fim) {
            $c['dias'][] = $c['proximo'];
            $c['chaves'][] = $c['proximo']->format('Y-m-d');
            $c['proximo'] = $c['proximo']->modify('+1 day');
        }
        $fimChave = $fim->format('Y-m-d');
        $n = count($c['chaves']);
        while ($n > 0 && ($c['chaves'][$n - 1] > $fimChave || $c['dias'][$n - 1] > $fim)) {
            $n--;
        }
        return [array_slice($c['dias'], 0, $n), array_slice($c['chaves'], 0, $n)];
    }
}

// DESEMPENHO: dias de $inicio até $fim (inclusive) como [objetos de data, textos 'Y-m-d'].
// Montado uma vez por requisição e reaproveitado (os objetos são imutáveis, dá pra dividir).
if (!function_exists('diasDoHorizonteMrp')) {
    function diasDoHorizonteMrp(DateTimeImmutable $inicio, DateTimeImmutable $fim): array
    {
        static $cache = [];
        $chaveIni = $inicio->format('Y-m-d H:i:s e');
        if (!isset($cache[$chaveIni])) {
            $cache[$chaveIni] = ['dias' => [], 'chaves' => [], 'proximo' => $inicio];
        }
        $c = &$cache[$chaveIni];
        while ($c['proximo'] <= $fim) {
            $c['dias'][] = $c['proximo'];
            $c['chaves'][] = $c['proximo']->format('Y-m-d');
            $c['proximo'] = $c['proximo']->modify('+1 day');
        }
        $fimChave = $fim->format('Y-m-d');
        $n = count($c['chaves']);
        while ($n > 0 && ($c['chaves'][$n - 1] > $fimChave || $c['dias'][$n - 1] > $fim)) {
            $n--;
        }
        return [array_slice($c['dias'], 0, $n), array_slice($c['chaves'], 0, $n)];
    }
}

// Funções de cálculo do MRP compartilhadas entre telas (Planejamento de Compras e
// Evolução do Estoque). Ficam num arquivo só pra qualquer ajuste na lógica (piso,
// MOQ, Estoque Máximo, timing de disponibilização etc.) valer pras duas telas ao
// mesmo tempo, sem risco de uma ficar desatualizada em relação à outra.

// Calcula o estoque de segurança automaticamente (mesma lógica do dashboard, index.php):
// Z × desvio-padrão da demanda semanal × raiz(lead time em semanas), onde o desvio-padrão
// usa o setup% cadastrado em Parâmetros de Compra como proxy da variabilidade da demanda.
// Sem setup cadastrado (0%), o resultado é 0 — nenhuma margem extra. Z vem de conexao.php
// (MRP_Z_NIVEL_SERVICO).
// $leadProducaoDias = Lead Time de PRODUÇÃO (coluna frozen_zone_dias de parametros_compra,
// que apesar do nome guarda o Lead Time). A Frozen Zone de verdade é congelamento_dias
// e só é usada em classificarFrozenZone().
function calcularEstoqueSegurancaQtd(
    array $demandaPorData,
    DateTimeImmutable $hoje,
    int $leadProducaoDias,
    int $transitDias,
    float $setupPercentual
): float {
    if ($setupPercentual <= 0 || ($leadProducaoDias + $transitDias) <= 0) {
        return 0.0;
    }

    $hojeChave = $hoje->format('Y-m-d');
    $fimJanela90 = $hoje->modify('+90 days')->format('Y-m-d');
    $demanda90Dias = 0.0;
    foreach ($demandaPorData as $d => $q) {
        if ($d >= $hojeChave && $d <= $fimJanela90) {
            $demanda90Dias += $q;
        }
    }

    $demandaSemanalMedia = ($demanda90Dias / 90) * 7;
    if ($demandaSemanalMedia <= 0) {
        return 0.0;
    }

    $desvioPadrao = $demandaSemanalMedia * ($setupPercentual / 100);
    $leadTimeSemanas = ($leadProducaoDias + $transitDias) / 7;

    return MRP_Z_NIVEL_SERVICO * $desvioPadrao * sqrt($leadTimeSemanas);
}

// Dias de cobertura: quantos dias uma quantidade dura contra a demanda, a partir
// de $inicio (dia a dia, até a demanda acumulada passar da quantidade).
//  - $incluirAtrasada = true: demanda com data antes de $inicio entra no 1º dia
//    (é o caso do estoque de hoje, que já precisa cobrir o que está em atraso).
//  - Retorna null quando não existe demanda nenhuma no período (não dá pra medir)
//    e $limiteDias + 1 quando a quantidade dura mais que o limite.
// Usado em "Dias de estoque" (estoque de hoje) e "Dias de forecast" (quanto dura
// a compra sugerida a partir da data em que ela chega).
function diasDeCobertura(array $demandaPorData, DateTimeImmutable $inicio, float $quantidade, bool $incluirAtrasada = false, int $limiteDias = 365): ?int
{
    $inicioChave = $inicio->format('Y-m-d');
    $fimChave = $inicio->modify("+{$limiteDias} days")->format('Y-m-d');
    $atrasada = 0.0;
    $temDemanda = false;
    foreach ($demandaPorData as $d => $q) {
        if ($q <= 0) { continue; }
        if ($d < $inicioChave) {
            if ($incluirAtrasada) { $atrasada += $q; $temDemanda = true; }
        } elseif ($d <= $fimChave) {
            $temDemanda = true;
        }
    }
    if (!$temDemanda) {
        return null;
    }
    if ($quantidade <= 0) {
        return 0;
    }
    $acumulado = $atrasada;
    if ($acumulado > $quantidade) {
        return 0;
    }
    // DESEMPENHO: anda dia a dia pelo número da data em UTC (sem criar um objeto de data por dia)
    $tsDia = gmmktime(0, 0, 0, (int) substr($inicioChave, 5, 2), (int) substr($inicioChave, 8, 2), (int) substr($inicioChave, 0, 4));
    for ($k = 0; $k <= $limiteDias; $k++) {
        $acumulado += (float) ($demandaPorData[gmdate('Y-m-d', $tsDia + $k * 86400)] ?? 0.0);
        if ($acumulado > $quantidade + 0.0001) {
            return $k;
        }
    }
    return $limiteDias + 1;
}

// Texto da célula de dias de cobertura (null = sem demanda; acima do limite = "> 365")
function textoDiasCobertura(?int $dias, int $limiteDias = 365): string
{
    if ($dias === null) {
        return 'sem demanda';
    }
    return $dias > $limiteDias ? '> ' . $limiteDias : number_format($dias, 0, ',', '.');
}

// Simula o saldo dia a dia (estoque + programação − demanda) e revisa a situação MÊS A MÊS
// (hoje, +1 mês, +2 meses...) em vez de tentar cobrir tudo de uma vez com uma única compra
// gigante — isso evita concentrar o pagamento de meses de estoque numa parcela só quando o
// problema real só aparece mais à frente.
//
// Em cada revisão mensal:
//   1) Só gera uma parcela se houver necessidade dentro do prazo de reação (até a PRÓXIMA
//      revisão + Lead Time do fornecedor) — uma necessidade mais distante é decidida na
//      revisão do mês em que ela realmente estiver chegando, não antecipada agora.
//   2) O gatilho (piso) não é só "saldo negativo": é a demanda da janela do Estoque Mínimo
//      (dias) cadastrado SOMADA ao Estoque de Segurança calculado (ver
//      calcularEstoqueSegurancaQtd) — ou seja, a compra não só cobre a demanda conhecida,
//      como também RECOMPÕE a folga de segurança depois que essa demanda for consumida.
//      Sem isso, uma compra "resolvida" podia deixar o saldo projetado zerado (sem
//      nenhuma margem), mesmo cobrindo o buraco.
//   3) A quantidade cobre o PIOR déficit dentro da janela de urgência do checkpoint, mas
//      sem passar do teto do Estoque Máximo (dias) cadastrado — a não ser que o MOQ do
//      fornecedor sozinho já exija mais que isso (aí o MOQ vence, é o mínimo que dá pra
//      pedir, mesmo passando do Máximo).
//   4) O MOQ é tratado como MÚLTIPLO (lote fechado): a quantidade (já com setup) é
//      arredondada pra cima pro próximo múltiplo do MOQ. Ex.: déficit de 8.464 com MOQ
//      100 vira 8.500; déficit de 120 com MOQ 500 vira 500. Depois injeta de volta na
//      simulação, pra próxima revisão já considerar
//      essa compra — na data em que o material realmente fica disponível (ver
//      "$iDisponibilidade" mais abaixo), não no dia em que o piso apenas detectou o
//      problema, nem no dia da demanda que gerou a necessidade.
//
// Retorna ['parcelas' => [...], 'saldo_por_dia' => ['Y-m-d' => saldo]] — o segundo campo
// é a simulação final (já com todas as parcelas injetadas), útil pra telas que queiram
// mostrar uma pré-visualização de "como ficaria o saldo com a(s) compra(s) sugerida(s)".
// $leadProducaoDias = Lead Time de PRODUÇÃO (coluna frozen_zone_dias — ver acima).
function calcularParcelasCompraPlanejamento(
    float $estoqueAtual,
    array $programacaoPorData,
    array $demandaPorData,
    DateTimeImmutable $hoje,
    DateTimeImmutable $horizonteFim,
    float $moq,
    int $leadProducaoDias,
    int $transitDias,
    int $minDias,
    int $maxDias,
    float $setupPercentual = 0.0,
    float $segurancaQtd = 0.0,
    array $janelasChegada = [], // ['Y-m-d', ...] janelas de entrega do fornecedor (chegada); [] = entrega livre
    float $minimoCompra = 0.0 // > 0 = pedido mínimo separado do múltiplo (MOQ com unit pack da importação)
): array {
    // SETUP = só margem de segurança: entra no Estoque de Segurança (calcularEstoqueSegurancaQtd),
    // NÃO aumenta a quantidade da compra. A perda não é lançada no estoque real — antes a compra
    // levava +setup% e a simulação tratava essa sobra como estoque bom (o setup se anulava).
    $setupPercentual = 0.0;
    sort($janelasChegada);
    // Fornecedor com janela: previsão mensal do EDI vira semanal (compra segue as janelas)
    if (!empty($janelasChegada)) {
        $demandaPorData = distribuirDemandaMensalSemanal($demandaPorData);
    }
    // Horizonte cortado no fim do projeto (ver horizonteComFimProjeto): compra só o que
    // falta pra chegar ao fim, sem sobra.
    $ateFimProjeto = $horizonteFim instanceof MrpDataFimProjeto;
    // DESEMPENHO: lista de dias reaproveitada entre componentes (ver diasDoHorizonteMrp)
    [$dias, $chavesDias] = diasDoHorizonteMrp($hoje, $horizonteFim);
    $n = count($dias);
    if ($n === 0) {
        return ['parcelas' => [], 'saldo_por_dia' => []];
    }

    $hojeChave = $hoje->format('Y-m-d');
    $entradaAtrasada = 0.0;
    foreach ($programacaoPorData as $d => $q) {
        if ($d < $hojeChave) { $entradaAtrasada += $q; }
    }
    $saidaAtrasada = 0.0;
    foreach ($demandaPorData as $d => $q) {
        if ($d < $hojeChave) { $saidaAtrasada += $q; }
    }

    $saldoPorDia = [];
    $demandaPorDia = [];
    $saldoAnterior = $estoqueAtual + $entradaAtrasada - $saidaAtrasada;
    $saldoInicialPlanejamento = $saldoAnterior;
    foreach ($dias as $i => $dia) {
        $chave = $chavesDias[$i];
        $entrada = $programacaoPorData[$chave] ?? 0.0;
        $saida = $demandaPorData[$chave] ?? 0.0;
        $saldo = $saldoAnterior + $entrada - $saida;
        $saldoPorDia[$i] = $saldo;
        $demandaPorDia[$i] = $saida;
        $saldoAnterior = $saldo;
    }

    $indicePorData = array_flip($chavesDias);

    // Prefixo de demanda: soma rápida de "quanto de demanda existe do dia k em diante,
    // por N dias" — usado pra calcular o piso do Estoque Mínimo de forma DINÂMICA, dia a
    // dia (ver comentário mais abaixo), sem precisar refazer a soma em cada iteração.
    $prefixoDemanda = array_fill(0, $n + 1, 0.0);
    for ($i = 0; $i < $n; $i++) {
        $prefixoDemanda[$i + 1] = $prefixoDemanda[$i] + $demandaPorDia[$i];
    }
    // Soma a demanda da janela ao Estoque de Segurança (em vez de só o maior entre os
    // dois) — assim a compra cobre a demanda conhecida E ainda deixa a folga de segurança
    // de pé depois que essa demanda for consumida (recomposição do mínimo, como no
    // exemplo de referência: Necessidade = Demanda + Estoque mínimo − Saldo).
    // CORREÇÃO: o saldo do dia k JÁ desconta a demanda do próprio dia k, então o piso olha
    // a demanda dos $minDias dias SEGUINTES (k+1 até k+$minDias). Antes somava também a
    // demanda do dia k — ela pesava duas vezes (no saldo e no piso) e, no dia de uma
    // demanda grande, o saldo parecia abaixo do mínimo e gerava compra "urgente" falsa
    // (ex.: 12010952 — 70 un urgentes por 20 un "abaixo do piso" em 01/02).
    $pisoNoDia = function (int $indiceDia) use ($prefixoDemanda, $n, $minDias, $segurancaQtd): float {
        $ini = min($n, $indiceDia + 1);
        $fim = min($n, $indiceDia + 1 + $minDias);
        $minQtdNoDia = $prefixoDemanda[$fim] - $prefixoDemanda[$ini];
        return $minQtdNoDia + $segurancaQtd;
    };

    $leadDias = $leadProducaoDias + $transitDias;

    // Primeira chegada POSSÍVEL (pedido hoje + Lead Time + Transit Time; com janelas, a
    // 1ª janela a partir daí). Só a falta ANTES dela é atraso — nenhuma compra chega a
    // tempo. Com MRP_REPOR_ATRASO = false essa falta é baixada UMA vez, já no começo,
    // a partir da 1ª chegada possível. Antes a baixa era feita dentro de cada revisão:
    //  - se a revisão não gerava compra, a baixa era descartada e o saldo seguia
    //    "devendo" o atraso — as revisões seguintes erravam a conta e o saldo ficava
    //    negativo depois da 1ª chegada (ex.: furo de 12/01 a 02/03 sem compra);
    //  - uma compra movida pra mesma janela via de novo o negativo de antes da 1ª
    //    chegada e baixava o atraso duas vezes — o Estoque Mínimo furava entre janelas.
    // Se nenhuma chegada cabe no horizonte (Lead Time maior que o horizonte, ou nenhuma
    // janela possível dentro dele), não existe "1ª chegada" → não baixa atraso nenhum.
    $iPrimeiraChegadaPossivel = $leadDias < $n ? $leadDias : null;
    if ($iPrimeiraChegadaPossivel !== null && !empty($janelasChegada)) {
        $chaveMinChegada = $dias[$iPrimeiraChegadaPossivel]->format('Y-m-d');
        $iPrimeiraChegadaPossivel = null;
        foreach ($janelasChegada as $j) {
            if ($j >= $chaveMinChegada && isset($indicePorData[$j])) {
                $iPrimeiraChegadaPossivel = $indicePorData[$j];
                break;
            }
        }
    }
    $atrasoInicial = 0.0;
    if (!MRP_REPOR_ATRASO && $iPrimeiraChegadaPossivel !== null) {
        $saldoAntesPrimeira = $iPrimeiraChegadaPossivel > 0 ? $saldoPorDia[$iPrimeiraChegadaPossivel - 1] : $saldoInicialPlanejamento;
        $atrasoInicial = max(0.0, -$saldoAntesPrimeira);
        if ($atrasoInicial > 0) {
            for ($k = $iPrimeiraChegadaPossivel; $k < $n; $k++) {
                $saldoPorDia[$k] += $atrasoInicial;
            }
        }
    }

    // Estoque Mínimo furado ANTES da 1ª chegada possível: nenhuma compra chega a tempo
    // (nem o ajuste "Mínimo manda na chegada" consegue — o retroativo leva a chegada pra
    // hoje + Lead Time). Só informa, pra tela avisar: 1º dia abaixo do Mínimo e se zera.
    $minimoAntesChegada = ['dias' => 0, 'primeiro' => null, 'zera' => false];
    $fimAntesChegada = $iPrimeiraChegadaPossivel ?? $n;
    for ($k = 0; $k < $fimAntesChegada; $k++) {
        if ($pisoNoDia($k) - $saldoPorDia[$k] > 0.0001) {
            $minimoAntesChegada['dias']++;
            $minimoAntesChegada['primeiro'] ??= $dias[$k]->format('Y-m-d');
            if ($saldoPorDia[$k] <= 0.0001 && $prefixoDemanda[$n] - $prefixoDemanda[$k] > 0) {
                $minimoAntesChegada['zera'] = true;
            }
        }
    }

    // Ritmo da revisão: normalmente MENSAL. Se o Estoque Máximo for menor que 30 dias,
    // a revisão passa a ser a cada "Estoque Máximo" dias (mínimo 7 = semanal) — senão
    // cada compra teria que cobrir 1 mês inteiro até a próxima revisão poder chegar,
    // e o Máximo cadastrado (ex.: 5 dias) era ignorado na prática.
    $maxCurto = $maxDias > 0 && $maxDias < 30;
    // Regra dos 30 dias (cobertura mínima da parcela) desligada quando o Máximo é
    // menor que 30 dias — senão a compra era inflada pra 30 dias, passando do Máximo.
    $diasCoberturaMinimaParcela = $maxCurto ? 0 : MRP_DIAS_COBERTURA_MINIMA_PARCELA;

    // Pontos de revisão (mensal, ou no ritmo do Estoque Máximo curto), do hoje até o fim do horizonte.
    // CORREÇÃO: "+1 month" do PHP estoura o mês nos dias 29/30/31 (31/01 + 1 mês = 03/03,
    // pulando fevereiro). Agora a revisão N = hoje + N meses, no mesmo dia, limitado ao
    // último dia do mês (31/01 → 28/02 → 31/03 → 30/04...).
    // FORNECEDOR COM JANELA DE ENTREGA: a revisão acompanha as janelas, não o mês. Cada
    // revisão cai em "janela − Lead Time" (último dia pra pedir e chegar naquela janela),
    // então cada janela recebe a sua compra. Antes, com revisão mensal e janela a cada
    // 5 semanas, uma revisão não alcançava a janela seguinte e a compra anterior era
    // inflada pra cobrir as duas (ex.: 12010877 — compra de abril cobrindo maio).
    $revisoesJanela = [];
    $passoJanelaDias = 30;
    if (!empty($janelasChegada)) {
        $revisoesJanela[$hoje->format('Y-m-d')] = $hoje;
        $datasJanelaFuturas = [];
        foreach ($janelasChegada as $j) {
            $dj = new DateTimeImmutable($j);
            if ($dj < $hoje) {
                continue;
            }
            $datasJanelaFuturas[] = $dj;
            $dPedido = $dj->modify("-{$leadDias} days");
            if ($dPedido > $hoje && $dPedido <= $horizonteFim) {
                $revisoesJanela[$dPedido->format('Y-m-d')] = $dPedido;
            }
        }
        ksort($revisoesJanela);
        $revisoesJanela = array_values($revisoesJanela);
        $qJ = count($datasJanelaFuturas);
        if ($qJ >= 2) {
            $passoJanelaDias = max(7, (int) round(($datasJanelaFuturas[$qJ - 1]->getTimestamp() - $datasJanelaFuturas[0]->getTimestamp()) / 86400 / ($qJ - 1)));
        }
    }
    $revisaoN = function (int $nRev) use ($hoje, $maxCurto, $maxDias, $revisoesJanela, $passoJanelaDias): DateTimeImmutable {
        if (!empty($revisoesJanela)) {
            if (isset($revisoesJanela[$nRev])) {
                return $revisoesJanela[$nRev];
            }
            // Depois da última: segue no ritmo das janelas (só serve de "próxima revisão")
            $ultima = $revisoesJanela[count($revisoesJanela) - 1];
            return $ultima->modify('+' . ($passoJanelaDias * ($nRev - count($revisoesJanela) + 1)) . ' days');
        }
        if ($maxCurto) {
            return $hoje->modify('+' . ($nRev * max(7, $maxDias)) . ' days');
        }
        $primeiroDia = $hoje->modify('first day of this month')->modify('+' . $nRev . ' months');
        return $primeiroDia->setDate((int) $primeiroDia->format('Y'), (int) $primeiroDia->format('m'), min((int) $hoje->format('d'), (int) $primeiroDia->format('t')));
    };
    $checkpoints = [];
    for ($nRev = 0; ($cursorCheckpoint = $revisaoN($nRev)) <= $horizonteFim; $nRev++) {
        $checkpoints[] = $cursorCheckpoint;
    }

    $parcelas = [];
    foreach ($checkpoints as $nRevisao => $checkpoint) {
        $proximaRevisao = $revisaoN($nRevisao + 1);
        $chaveCheckpoint = $checkpoint->format('Y-m-d');
        $iCheckpoint = $indicePorData[$chaveCheckpoint] ?? null;
        if ($iCheckpoint === null) {
            continue;
        }

        // Só age agora se o furo acontecer dentro do prazo de reação (até a próxima
        // revisão mensal + Lead Time + a folga de recebimento) — um furo mais distante
        // espera a revisão do mês dele. A folga entra aqui porque a cadeia completa é:
        // evento de demanda → − folga de recebimento = data de necessidade
        // (recebimento) → −Lead Time = data sugerida do pedido. Sem somar a folga, a
        // janela cortava o evento antes do ponto em que a DECISÃO de compra (data sugerida)
        // ainda cairia dentro do prazo desta revisão, deixando a necessidade escapar pra
        // revisão seguinte mesmo quando já era hora de agir.
        $fimUrgencia = min($horizonteFim, $proximaRevisao->modify("+{$leadDias} days")->modify('+' . MRP_DIAS_RECEBIMENTO_ANTES_DEMANDA . ' days'));
        $iFimUrgencia = $indicePorData[$fimUrgencia->format('Y-m-d')] ?? ($n - 1);

        // Piso do Estoque Mínimo calculado DIA A DIA, olhando pra frente a partir de CADA
        // dia (não fixo a partir da data da revisão) — se calculássemos uma vez só a partir
        // do checkpoint, um evento grande de demanda dentro da janela de min dias inflava o
        // piso a ponto de um saldo positivo logo após esse mesmo evento (já coberto, sem
        // furar) parecer "abaixo do mínimo" só porque aquele evento generoso fazia parte da
        // conta do próprio piso. Calculando a partir do dia sendo avaliado, o piso reflete
        // só a demanda que ainda ESTÁ POR VIR dali pra frente.
        $piorDeficit = null;
        $iPior = null;
        $iPrimeiroDeficit = null;
        for ($k = $iCheckpoint; $k <= $iFimUrgencia; $k++) {
            $deficit = $pisoNoDia($k) - $saldoPorDia[$k];
            if ($piorDeficit === null || $deficit > $piorDeficit) {
                $piorDeficit = $deficit;
                $iPior = $k;
            }
            if ($deficit > 0 && $iPrimeiroDeficit === null) {
                $iPrimeiroDeficit = $k; // primeiro dia que já fura, não só o pior
            }
        }

        if ($piorDeficit === null || $piorDeficit <= 0) {
            continue; // nenhum dia fura o piso dinâmico nesta janela — nada a fazer
        }

        // (Removida a antiga checagem "recupera sozinho": era calculada e descartada.
        // Quem decide se compra agora é a regra "precisa agora?" mais abaixo, que já
        // considera a programação colocada — ex.: furo do 12051184.)

        // O evento de demanda real que gera a necessidade: caminha a partir do PRIMEIRO
        // furo ($iPrimeiroDeficit) — não do pior — até achar o primeiro dia com demanda
        // real. Antes, a busca partia do pior dia e podia correr sem limite até o fim do
        // horizonte de 12 meses atrás de um evento real, gerando datas de necessidade fora
        // do escopo da própria revisão mensal.
        //
        // O limite da busca NÃO é só $iFimUrgencia: pisoNoDia($iPrimeiroDeficit) soma a
        // demanda de [$iPrimeiroDeficit, $iPrimeiroDeficit + $minDias) — ou seja, o piso já
        // "enxergou" um evento de demanda até $minDias dias à frente pra disparar o furo
        // logo em $iPrimeiroDeficit. Se essa janela de $minDias for maior que o que sobra
        // até $iFimUrgencia, o evento real existe mas fica fora do alcance da busca, cai no
        // fallback e gera uma data de necessidade artificial (baseada no dia em que o piso
        // apenas acusou o problema, não num dia de demanda de verdade). Por isso a busca vai
        // até o maior entre os dois limites — garante achar o evento que efetivamente
        // motivou o furo detectado por pisoNoDia, e só cai no fallback quando o furo é
        // mesmo por erosão pura de segurança, sem nenhuma demanda futura associada.
        $limiteBuscaEvento = min($n - 1, max($iFimUrgencia, $iPrimeiroDeficit + $minDias));
        $iEvento = $iPrimeiroDeficit;
        while ($iEvento < $n && $iEvento <= $limiteBuscaEvento && $demandaPorDia[$iEvento] <= 0) {
            $iEvento++;
        }
        if ($iEvento > $limiteBuscaEvento || $iEvento >= $n) {
            $iEvento = $iPrimeiroDeficit; // furo por erosão de segurança, sem demanda real associada
        }
        $dataNecessidade = $dias[$iEvento]->modify('-' . MRP_DIAS_RECEBIMENTO_ANTES_DEMANDA . ' days');
        // Necessidade ORIGINAL = a que vem do evento de demanda, antes de qualquer ajuste
        // (Mínimo manda na chegada, retroativo, janela).
        $dataNecessidadeOriginal = $dataNecessidade;
        $dataSugerida = $dataNecessidade->modify("-{$leadDias} days");

        // $iEvento é o dia da DEMANDA, não o dia em que o material fica disponível — a
        // disponibilidade (receber + conferir) acontece a folga de recebimento ANTES da
        // demanda, que é exatamente o que $dataNecessidade já calcula acima. $iDisponibilidade
        // é o índice correspondente a essa mesma data dentro de $dias (os dias são
        // consecutivos a partir de $hoje, então "N dias antes" em data = "−N" em índice).
        // Usar $iEvento aqui — como o código fazia antes — descreve a disponibilidade como
        // se fosse o próprio dia da demanda, sem nenhuma folga: o teto do Máximo e a
        // injeção no saldo ficavam atrasados (a folga inteira) em relação à data de necessidade já
        // calculada, deixando o saldo simulado artificialmente baixo durante esse período
        // (o material já estaria fisicamente disponível, mas a simulação não "sabia" disso).
        $iDisponibilidade = max(0, $iEvento - MRP_DIAS_RECEBIMENTO_ANTES_DEMANDA);

        // DATA RETROATIVA: se a data sugerida de pedido já passou (ex.: era pra pedir
        // em agosto com chegada em 18/09 e nada foi programado), não adianta mostrar
        // uma chegada no passado. Recalcula a situação REAL de hoje: pedido colocado
        // hoje → chega em hoje + Lead Time + Transit Time. A quantidade passa a cobrir
        // tudo o que falta até essa nova chegada (o saldo negativo acumulado) MAIS a
        // demanda futura da janela do Estoque Mínimo a partir da nova chegada.
        // O pedido não pode ser colocado antes da própria revisão: na revisão de hoje,
        // o mais cedo é hoje; numa revisão futura (simulada), o mais cedo é a data dela.
        // Antes, revisões futuras comparavam só com "hoje" e podiam sugerir uma chegada
        // ANTERIOR à própria revisão (ex.: revisão de 08/11 com chegada em 22/10), o que
        // gerava parcelas fantasmas (só o MOQ) e deixava a falta real sem cobertura.
        // ESTOQUE MÍNIMO MANDA NA CHEGADA: se o saldo já fura o Estoque Mínimo antes de
        // "demanda − 15 dias", a compra tem que chegar no PRIMEIRO dia que fura — senão o
        // saldo ficava abaixo do mínimo (até zerado) entre uma compra e outra.
        if ($iPrimeiroDeficit !== null && $iPrimeiroDeficit < $iDisponibilidade) {
            $iDisponibilidade = $iPrimeiroDeficit;
            $dataNecessidade = $dias[$iDisponibilidade];
            $dataSugerida = $dataNecessidade->modify("-{$leadDias} days");
        }

        $recalculadaRetroativa = false;
        if ($dataSugerida < $checkpoint) {
            $recalculadaRetroativa = $dataSugerida < $hoje;
            $dataSugerida = $checkpoint;
            $dataNecessidade = $checkpoint->modify("+{$leadDias} days");
            $iDisponibilidade = min($n - 1, $iCheckpoint + $leadDias);
        }

        // JANELA DE ENTREGA: com janelas cadastradas, a chegada vai pra última janela ATÉ a
        // data de necessidade (mais cedo, nunca atrasado), desde que ainda dê tempo A PARTIR
        // DA PRÓPRIA REVISÃO: revisão + Lead Time + Transit Time. Se não der, usa a primeira
        // janela possível depois disso.
        // CORREÇÃO: antes o mínimo era HOJE + lead, mesmo numa revisão futura — a janela
        // podia cair antes da chegada mínima da revisão (ex.: hoje 01/01, revisão 01/02,
        // lead 30 → podia escolher a janela de 31/01), jogando o pedido pra antes da própria
        // revisão (até pra hoje) e gerando compra antecipada/"urgente" fantasma.
        $dataNecessidadeSemJanela = $dataNecessidade;
        $ajustadaJanela = false;
        if (!empty($janelasChegada)) {
            $minimoChegada = $checkpoint->modify("+{$leadDias} days")->format('Y-m-d');
            $janelaChegada = ajustarDataNaJanela($janelasChegada, $dataNecessidade->format('Y-m-d'), $minimoChegada);
            if (isset($indicePorData[$janelaChegada]) && $janelaChegada !== $dataNecessidade->format('Y-m-d')) {
                $ajustadaJanela = true;
                $dataNecessidade = new DateTimeImmutable($janelaChegada);
                $dataSugerida = $dataNecessidade->modify("-{$leadDias} days");
                $iDisponibilidade = $indicePorData[$janelaChegada];
            }
        }
        // Proteção: o pedido nunca fica antes da própria revisão (não deveria acontecer com
        // o mínimo acima; se acontecer, volta pra chegada mínima da revisão sem janela —
        // $semJanelaPossivel abaixo avisa na tela que não é uma janela do fornecedor).
        if ($dataSugerida < $checkpoint) {
            $ajustadaJanela = false;
            $dataSugerida = $checkpoint;
            $dataNecessidade = $checkpoint->modify("+{$leadDias} days");
            $iDisponibilidade = min($n - 1, $iCheckpoint + $leadDias);
        }
        // FIM DE PROJETO: compra que só chegaria DEPOIS do EOP não serve pra nada (o projeto
        // acabou) — não sugere. A falta até o fim aparece como atraso (Atenção — fora do lead time).
        if ($ateFimProjeto && $dataNecessidade > $horizonteFim) {
            continue;
        }
        // Fornecedor com janela, mas nenhuma janela possível até o fim do horizonte: a
        // chegada fica na data de necessidade e a tela avisa (não é uma janela do fornecedor).
        $semJanelaPossivel = !empty($janelasChegada) && !in_array($dataNecessidade->format('Y-m-d'), $janelasChegada, true);

        // Direção da janela: 'antes' (chega mais cedo que a necessidade — normal) ou
        // 'depois' (não havia janela possível até a necessidade; a chegada atrasa).
        // Com 'depois', avisa o que acontece no saldo entre a necessidade e a chegada:
        // 'falta' (saldo negativo) ou 'abaixo_minimo' (positivo, mas abaixo do Mínimo).
        // A compra continua cobrindo a demanda desse intervalo: o EDI segue pendente até
        // ser atendido, ou seja, essa demanda ainda vai ser entregue (não é perdida).
        $janelaDirecao = '';
        $janelaDias = 0;
        $janelaDescoberto = '';
        if ($ajustadaJanela) {
            $janelaDias = (int) $dataNecessidadeSemJanela->diff($dataNecessidade)->days;
            $janelaDirecao = $dataNecessidade > $dataNecessidadeSemJanela ? 'depois' : 'antes';
            if ($janelaDirecao === 'depois') {
                $iOriginal = $indicePorData[$dataNecessidadeSemJanela->format('Y-m-d')] ?? null;
                if ($iOriginal !== null) {
                    for ($k = $iOriginal; $k < $iDisponibilidade; $k++) {
                        if ($saldoPorDia[$k] < -0.0001) { $janelaDescoberto = 'falta'; break; }
                        if ($pisoNoDia($k) - $saldoPorDia[$k] > 0.0001) { $janelaDescoberto = 'abaixo_minimo'; }
                    }
                }
            }
        }

        // Próxima compra possível: próxima revisão + Lead Time + Transit Time; com janelas,
        // a primeira janela a partir daí (a compra de agora tem que durar até ela chegar).
        $iProximaChegada = min($n - 1, ($indicePorData[$proximaRevisao->format('Y-m-d')] ?? ($n - 1)) + $leadDias);
        if (!empty($janelasChegada)) {
            $proxChegadaChave = $dias[$iProximaChegada]->format('Y-m-d');
            $iProximaChegada = $n - 1;
            foreach ($janelasChegada as $j) {
                if ($j >= $proxChegadaChave && isset($indicePorData[$j])) {
                    $iProximaChegada = $indicePorData[$j];
                    break;
                }
            }
        }
        $iLimiteReacao = min($n - 1, $iProximaChegada + MRP_DIAS_RECEBIMENTO_ANTES_DEMANDA);

        // QUANTIDADE A PARTIR DA CHEGADA: o pior déficit usado pra dimensionar a compra
        // é procurado SÓ do dia em que o material chega ($iDisponibilidade) em diante —
        // até o fim da janela da revisão (ou, no mínimo, a janela do Estoque Mínimo
        // depois da chegada). Antes, a busca começava na data da revisão e podia
        // dimensionar a compra por um furo que acontece ANTES da chegada (que esse pedido
        // não resolve fisicamente). Como o saldo é acumulado, o saldo do dia da chegada
        // já carrega tudo o que faltou antes dela — então nada fica sem cobrir.
        $fimQuantidade = min($n - 1, max($iFimUrgencia, $iDisponibilidade + max($minDias, 1)));
        if (!empty($janelasChegada)) {
            // Com janelas, a compra cobre até a próxima janela possível (+ recebimento)
            $fimQuantidade = max($fimQuantidade, $iLimiteReacao);
        }
        $piorDeficit = null;
        for ($k = $iDisponibilidade; $k <= $fimQuantidade; $k++) {
            $deficitK = $pisoNoDia($k) - $saldoPorDia[$k];
            if ($piorDeficit === null || $deficitK > $piorDeficit) {
                $piorDeficit = $deficitK;
                $iPior = $k;
            }
        }

        // Quantidade: cobre o pior déficit dentro da PRÓPRIA janela de urgência (mês da
        // revisão + Lead Time) — o lote fica proporcional ao problema real desse mês, sem
        // olhar mais além (é isso que faz o lote ficar pequeno/mensal em vez de somar tudo
        // de uma janela larga).
        $quantidadeAlvo = (float) ($piorDeficit ?? 0.0);
        if ($quantidadeAlvo <= 0) {
            continue;
        }

        // Teto do Estoque Máximo (dias): não compra mais do que o necessário pra chegar
        // nesse teto, calculado a partir de $iDisponibilidade — o dia em que a compra
        // efetivamente chega na simulação (ver injeção mais abaixo). Se o MOQ sozinho já
        // exigir mais que esse teto, o MOQ vence — é o mínimo que o fornecedor aceita,
        // mesmo passando do Máximo.
        // CORREÇÃO: o teto soma o Estoque de Segurança, igual ao piso (pisoNoDia). Antes,
        // com segurança > 0 e Máximo perto do Mínimo, o teto ficava ABAIXO do piso: a compra
        // nunca levava o saldo ao mínimo e toda revisão gerava mais uma compra pequena.
        // CORREÇÃO: Estoque Máximo = 0 significa "sem teto" (antes virava teto zero e a
        // compra só cobria saldo negativo, nunca o Estoque Mínimo).
        // (mesma correção do piso: o saldo do dia da chegada já desconta a demanda desse dia,
        // então o teto olha os $maxDias dias SEGUINTES)
        $maxQtdNoDia = $maxDias > 0
            ? ($prefixoDemanda[min($n, $iDisponibilidade + 1 + $maxDias)] - $prefixoDemanda[min($n, $iDisponibilidade + 1)]) + $segurancaQtd
            : INF;

        // CORREÇÃO: os ajustes abaixo (baixa do atraso) são feitos numa CÓPIA do saldo e só
        // gravados se a parcela for de fato criada. Antes a baixa era gravada direto em
        // $saldoPorDia e várias saídas ("continue") mais abaixo deixavam o saldo alterado sem
        // nenhuma compra — a revisão seguinte e o 'saldo_por_dia' devolvido ficavam errados.
        $saldoLocal = $saldoPorDia;

        // (O atraso de antes da 1ª chegada possível é baixado UMA vez, no começo — ver
        // $atrasoInicial. Aqui nenhuma revisão baixa atraso.)
        $tetoCompra = max(0.0, $maxQtdNoDia - $saldoLocal[$iDisponibilidade]);
        $tetoMaximo = $tetoCompra; // só o Estoque Máximo, antes das prioridades (falta e mínimo)

        // O Estoque Máximo nunca pode CAUSAR falta: a compra tem que ser no mínimo o
        // suficiente pra o saldo não ficar negativo até a próxima compra poder atender.
        // CORREÇÃO: "poder atender" = chegada da próxima compra (próxima revisão + Lead
        // Time + Transit Time) MAIS os dias de recebimento (MRP_DIAS_RECEBIMENTO_ANTES_DEMANDA).
        // Como toda demanda precisa do material recebido X dias antes, uma demanda que cai
        // nesses X dias depois da próxima chegada já não pode ser atendida por ela com a
        // folga de recebimento. Antes esse limite não somava a folga (a janela de urgência,
        // $fimUrgencia, já somava): a revisão adiava, a seguinte caía no caminho
        // "retroativo" e a folga de recebimento era perdida.
        $coberturaMinima = 0.0;
        for ($k = $iDisponibilidade; $k <= $iLimiteReacao; $k++) {
            if (-$saldoLocal[$k] > $coberturaMinima) {
                $coberturaMinima = -$saldoLocal[$k];
            }
        }
        // O ESTOQUE MÍNIMO tem prioridade sobre o Máximo: a compra tem que manter o saldo
        // no piso (Estoque Mínimo + segurança) até a próxima compra poder atender — não só
        // acima de zero. Antes o teto do Máximo podia deixar o saldo zerado entre compras.
        $coberturaPiso = 0.0;
        for ($k = $iDisponibilidade; $k <= $iLimiteReacao; $k++) {
            $faltaPiso = $pisoNoDia($k) - $saldoLocal[$k];
            if ($faltaPiso > $coberturaPiso) {
                $coberturaPiso = $faltaPiso;
            }
        }
        $tetoCompra = max($tetoCompra, $coberturaMinima, $coberturaPiso);

        // PRECISA AGORA? Só cria a parcela nesta revisão se o saldo furar o piso antes da
        // próxima compra poder atender (ver $iLimiteReacao). Se o furo só acontece depois
        // disso, a próxima revisão ainda resolve a tempo — evita antecipar compra.
        $precisaAgora = false;
        for ($k = $iDisponibilidade; $k <= $iLimiteReacao; $k++) {
            if ($pisoNoDia($k) - $saldoLocal[$k] > 0.0001) {
                $precisaAgora = true;
                break;
            }
        }
        if (!$precisaAgora) {
            continue;
        }

        // Estoque já no teto do Máximo e sem risco de ficar negativo: não há o que
        // comprar. Sem isso, o MOQ forçava compras "picadas" (só o MOQ, ex.: 100 un).
        // ($tetoCompra já é >= $coberturaMinima, então basta olhar o teto.)
        if ($tetoCompra <= 0.0001) {
            continue;
        }

        // Necessidade = déficit sem passar do teto do Máximo.
        $quantidadeBase = min($quantidadeAlvo, $tetoCompra);

        // Setup (% de perda/scrap) aplicado sobre a necessidade.
        $quantidadeComSetup = $setupPercentual > 0
            ? $quantidadeBase * (1 + $setupPercentual / 100)
            : $quantidadeBase;

        // MOQ como MÚLTIPLO (lote fechado): arredonda PRA CIMA pro próximo múltiplo do
        // MOQ, já com o setup incluído — assim a quantidade final é sempre um pedido
        // válido pro fornecedor. Ex.: MOQ 500, necessidade 1.320 → 1.500; necessidade
        // 120 → 500. A quantidade FÍSICA que chega é a final — é ela que volta pra
        // simulação pra achar a próxima parcela (a sobra do arredondamento já entra
        // no saldo e adia/reduz a próxima compra).
        $quantidadeFinal = arredondarLoteMrp($quantidadeComSetup, $moq, $minimoCompra);

        // REGRA DOS 30 DIAS: não sugere parcela que dure menos de
        // MRP_DIAS_COBERTURA_MINIMA_PARCELA dias contando SÓ a quantidade da compra contra
        // a demanda a partir da data de entrega (mesma conta da coluna "Dias (programação)"
        // da tela), mesmo que o saldo esteja abaixo do Estoque Mínimo.
        //  - Se adiar NÃO furasse o Estoque Mínimo, a revisão já teria sido pulada no
        //    "PRECISA AGORA?" (a próxima parcela absorve a necessidade).
        //  - Como adiar fura: aumenta ESTA parcela o suficiente pra que ESTOQUE +
        //    COMPRA cubram os 30 dias a partir da entrega (saldo >= 0). Antes a regra
        //    exigia que a compra SOZINHA cobrisse os 30 dias, ignorando o estoque que já
        //    existia — inflava a compra (ex.: 12008619 precisava de ~92 e pedia 4.000).
        $ajustada30Dias = false;
        // CORREÇÃO: a conta roda SEMPRE (antes só rodava se compra < demanda dos 30 dias).
        // Com saldo negativo na chegada, uma compra igual à demanda dos 30 dias (ex.: MOQ
        // 100, demanda 100, saldo −10) passava direto e deixava faltar 10 no fim dos 30 dias.
        // O que vale é estoque + programação + compra cobrirem os 30 dias.
        if ($diasCoberturaMinimaParcela > 0) {
            // ("Adiar" não existe aqui: só chega neste ponto quem passou pelo "PRECISA
            // AGORA?" acima — ou seja, adiar já furaria o Estoque Mínimo antes da próxima
            // compra poder atender. Então a parcela é AUMENTADA pra cobrir 30 dias.)
            // Quanto precisa chegar pra o saldo (estoque + programação + esta compra) não
            // ficar negativo nos 30 dias a partir da entrega.
            $fimCoberturaMinima = min($n - 1, $iDisponibilidade + $diasCoberturaMinimaParcela - 1);
            $necessidadeMinima = 0.0;
            for ($k = $iDisponibilidade; $k <= $fimCoberturaMinima; $k++) {
                if (-$saldoLocal[$k] > $necessidadeMinima) {
                    $necessidadeMinima = -$saldoLocal[$k];
                }
            }
            // CORREÇÃO: setup aplicado POR CIMA da necessidade, igual ao caminho normal
            // (antes aqui o setup era descontado de dentro da necessidade).
            $necessidadeMinimaComSetup = $setupPercentual > 0
                ? $necessidadeMinima * (1 + $setupPercentual / 100)
                : $necessidadeMinima;
            if ($quantidadeFinal + 0.0001 < $necessidadeMinimaComSetup) {
                $quantidadeBase = $necessidadeMinima;
                $quantidadeComSetup = $necessidadeMinimaComSetup;
                $quantidadeFinal = arredondarLoteMrp($quantidadeComSetup, $moq, $minimoCompra);
                $ajustada30Dias = true;
            }
        }

        // FIM DE PROJETO: a compra não pode deixar sobra depois do fim. A quantidade fica
        // limitada ao que falta pro saldo não ficar negativo da chegada até o fim do projeto
        // (+ setup), MESMO FORA DO MOQ / unit pack. Estoque Mínimo, segurança, regra dos 30
        // dias e lote não aumentam a compra além disso. Se não falta nada até o fim, não compra.
        $ajustadaFimProjeto = false;
        if ($ateFimProjeto) {
            $faltaAteFim = 0.0;
            for ($k = $iDisponibilidade; $k < $n; $k++) {
                if (-$saldoLocal[$k] > $faltaAteFim) {
                    $faltaAteFim = -$saldoLocal[$k];
                }
            }
            $exataAteFim = ceil(round(($setupPercentual > 0 ? $faltaAteFim * (1 + $setupPercentual / 100) : $faltaAteFim), 6));
            if ($exataAteFim <= 0) {
                continue;
            }
            if ($quantidadeFinal > $exataAteFim + 0.0001) {
                $quantidadeFinal = $exataAteFim;
                $quantidadeComSetup = $exataAteFim;
                $quantidadeBase = min($quantidadeBase, $faltaAteFim);
                $ajustadaFimProjeto = true;
            }
        }

        // Acima do Estoque Máximo? Motivo pra tela: 'abastecimento' = a necessidade (falta,
        // Estoque Mínimo ou regra dos 30 dias) já passa do Máximo; 'lote' = só o
        // arredondamento do MOQ / unit pack passou. Prioridade: não faltar > Mínimo >
        // Máximo; o lote do fornecedor sempre é respeitado.
        $acimaMaximo = '';
        if ($quantidadeFinal > $tetoMaximo + 0.0001) {
            $acimaMaximo = $quantidadeComSetup > $tetoMaximo + 0.0001 ? 'abastecimento' : 'lote';
        }

        // Urgente =a data sugerida já passou OU cai dentro dos próximos 7 dias (ainda dá
        // tempo de agir esta semana, mas não sobra folga pra esperar a próxima revisão
        // mensal). A partir de 8 dias de folga, entra como "planejar" — normal, com tempo
        // de decidir.
        $status = $dataSugerida <= $hoje->modify('+7 days') ? 'urgente' : 'programada';

        // Com janelas, duas revisões podem cair na MESMA janela: junta numa parcela só
        // (mesma chegada = um pedido; senão o Confirmar acharia a 2ª "duplicada").
        $ultimaParcela = empty($parcelas) ? null : array_key_last($parcelas);
        if ($ultimaParcela !== null && !empty($janelasChegada)
            && $parcelas[$ultimaParcela]['data_necessidade']->format('Y-m-d') === $dataNecessidade->format('Y-m-d')) {
            // Mesmo pedido: o pedido mínimo já foi atendido pela parcela anterior, então esta
            // parte só arredonda pelo múltiplo (antes reaplicava o mínimo → ex.: 1.000 + 1.000 em vez de 1.100).
            if (!$ajustadaFimProjeto) {
                $quantidadeFinal = arredondarLoteMrp($quantidadeComSetup, $moq);
            }
            $parcelas[$ultimaParcela]['quantidade'] += $quantidadeFinal;
            $parcelas[$ultimaParcela]['quantidade_base'] += $quantidadeBase;
            $parcelas[$ultimaParcela]['ajustada_30_dias'] = $parcelas[$ultimaParcela]['ajustada_30_dias'] || $ajustada30Dias;
            $parcelas[$ultimaParcela]['ajustada_fim_projeto'] = !empty($parcelas[$ultimaParcela]['ajustada_fim_projeto']) || $ajustadaFimProjeto;
            if ($acimaMaximo !== '' && ($parcelas[$ultimaParcela]['acima_maximo'] ?? '') !== 'abastecimento') {
                $parcelas[$ultimaParcela]['acima_maximo'] = $acimaMaximo;
            }
            // Avisos da janela: 'depois' vence 'antes' (com o maior atraso em dias) e o
            // descoberto mais grave vence ('falta' > 'abaixo_minimo' > '').
            $pu = &$parcelas[$ultimaParcela];
            if ($janelaDirecao === 'depois') {
                if (($pu['janela_direcao'] ?? '') !== 'depois' || $janelaDias > ($pu['janela_dias'] ?? 0)) {
                    $pu['janela_dias'] = $janelaDias;
                    $pu['data_necessidade_sem_janela'] = $dataNecessidadeSemJanela;
                }
                $pu['janela_direcao'] = 'depois';
            } elseif (($pu['janela_direcao'] ?? '') === '' && $janelaDirecao !== '') {
                $pu['janela_direcao'] = $janelaDirecao;
                $pu['janela_dias'] = $janelaDias;
            }
            $gravidade = ['' => 0, 'abaixo_minimo' => 1, 'falta' => 2];
            if ($gravidade[$janelaDescoberto] > $gravidade[$pu['janela_descoberto'] ?? '']) {
                $pu['janela_descoberto'] = $janelaDescoberto;
            }
            $pu['janela_ajustada'] = !empty($pu['janela_ajustada']) || $ajustadaJanela;
            unset($pu);
            $saldoPorDia = $saldoLocal;
            for ($k = $iDisponibilidade; $k < $n; $k++) {
                $saldoPorDia[$k] += $quantidadeFinal;
            }
            continue;
        }

        $parcelas[] = [
            'status' => $status,
            'data' => $status === 'urgente' ? $hoje : $dataSugerida,
            'data_necessidade' => $dataNecessidade,
            'data_disponibilidade' => $dias[$iDisponibilidade],
            // true = a data original já tinha passado sem pedido; a data acima foi
            // recalculada como hoje + Lead Time + Transit Time.
            'recalculada' => $recalculadaRetroativa,
            'data_necessidade_original' => $dataNecessidadeOriginal,
            'quantidade' => $quantidadeFinal,
            'quantidade_base' => $quantidadeBase,
            'setup' => $setupPercentual,
            // true = aumentada pra cobrir 30 dias (adiar pra próxima causaria falta)
            'ajustada_30_dias' => $ajustada30Dias,
            // true = reduzida pra quantidade exata até o fim do projeto (fora do MOQ)
            'ajustada_fim_projeto' => $ajustadaFimProjeto,
            // Quanto de demanda em atraso foi BAIXADO (não reposto) nesta parcela —
            // pra tela avisar (só com MRP_REPOR_ATRASO = false)
            'atraso_nao_reposto' => 0.0, // a 1ª parcela recebe o $atrasoInicial no fim
            // Janela de entrega do fornecedor: true = a chegada foi movida pra uma janela
            'janela_ajustada' => $ajustadaJanela,
            'sem_janela_possivel' => $semJanelaPossivel,
            'janela_direcao' => $janelaDirecao,
            'janela_dias' => $janelaDias,
            'janela_descoberto' => $janelaDescoberto,
            'acima_maximo' => $acimaMaximo,
            'data_necessidade_sem_janela' => $dataNecessidadeSemJanela,
        ];

        // Injeta a quantidade a partir de $iDisponibilidade — o dia em que o material
        // realmente fica disponível (dataSugerida + Lead Time = $dataNecessidade, que é o
        // recebimento físico; + a folga de recebimento seria a demanda, então a
        // disponibilidade em si é a folga ANTES do dia da demanda, $iEvento) — e
        // não a partir do dia da demanda em si, nem do dia em que o piso apenas DETECTOU
        // o problema ($iPrimeiroDeficit). Injetar em $iEvento (como o código fazia antes)
        // atrasava a disponibilidade (a folga inteira), deixando o saldo simulado artificialmente
        // baixo nesse intervalo mesmo com o material já fisicamente disponível.
        // Grava a cópia ajustada (baixa do atraso, se houver) e injeta a compra.
        $saldoPorDia = $saldoLocal;
        for ($k = $iDisponibilidade; $k < $n; $k++) {
            $saldoPorDia[$k] += $quantidadeFinal;
        }
    }

    $saldoPorDiaChave = [];
    foreach ($chavesDias as $i => $chaveDia) {
        $saldoPorDiaChave[$chaveDia] = $saldoPorDia[$i];
    }

    // Fim de projeto sem nenhuma chegada possível antes do EOP: toda a falta até o fim vira
    // "atraso" (nenhuma compra resolve) — pra tela mostrar em Atenção — fora do lead time.
    if ($ateFimProjeto && $iPrimeiraChegadaPossivel === null) {
        $atrasoInicial = max(0.0, -min($saldoPorDia));
    }
    // Aviso na tela: o atraso baixado aparece na 1ª compra sugerida
    if ($atrasoInicial > 0 && !empty($parcelas)) {
        $parcelas[0]['atraso_nao_reposto'] += $atrasoInicial;
    }

    // 'atraso_baixado': devolvido mesmo sem parcela, pra tela avisar a demanda baixada
    return ['parcelas' => $parcelas, 'saldo_por_dia' => $saldoPorDiaChave, 'atraso_baixado' => $atrasoInicial, 'minimo_antes_chegada' => $minimoAntesChegada];
}
