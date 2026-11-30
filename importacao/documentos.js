        // Campos com o MESMO id nas duas telas, copiados de uma pra outra ao digitar.
        const CAMPOS_COMUNS = [
            'exp_supplier', 'exp_cnpj', 'exp_address', 'exp_cep', 'exp_contato', 'exp_email',
            'imp_taxid', 'imp_address', 'imp_cep', 'imp_contato', 'imp_email', 'imp_phone',
            'moeda', 'valor_frete', 'valor_seguro',
            'rodape_payment', 'rodape_ffw', 'rodape_pickup', 'rodape_incoterms', 'rodape_adicional',
            'remarks',
            'assinatura_nome', 'assinatura_depto', 'assinatura_data',
        ];
        const frames = { ci: document.getElementById('frame-ci'), pl: document.getElementById('frame-pl') };
        let copiando = false; // evita "eco" (uma tela copiando de volta pra outra sem fim)

        function docDe(chave) {
            try { return frames[chave].contentDocument; } catch (e) { return null; }
        }
        function janelaDe(chave) {
            try { return frames[chave].contentWindow; } catch (e) { return null; }
        }
        function outra(chave) { return chave === 'ci' ? 'pl' : 'ci'; }
        function sincronizando() { return document.getElementById('sincronizar').checked; }

        // Deixa cada tela mais enxuta dentro do quadro: esconde título e links de
        // navegação do cabeçalho (ficam só os botões/campos, ex.: PTAX e Exportar Planilha).
        function enxugar(chave) {
            const doc = docDe(chave);
            if (!doc || doc.getElementById('estilo-embutido')) return;
            const estilo = doc.createElement('style');
            estilo.id = 'estilo-embutido';
            estilo.textContent = `
                .topbar { padding: 6px 0 !important; }
                .topbar .eyebrow, .topbar h1, .topbar p, .topbar nav a { display: none !important; }
                /* PDF só pelo botão único "PDF Invoice + Packing" desta tela */
                .topbar nav button.btn-warning { display: none !important; }
                .doc-sheet { margin-top: 8px !important; }
            `;
            doc.head.appendChild(estilo);
        }

        function aplicarZoom() {
            const z = document.getElementById('zoom').value;
            ['ci', 'pl'].forEach(chave => {
                const doc = docDe(chave);
                if (doc && doc.body) doc.body.style.zoom = z;
            });
        }

        function aplicarLayout() {
            document.getElementById('quadros').classList.toggle('empilhado', document.getElementById('layout').value === 'empilhado');
        }

        // Prefixa cada seletor do CSS de uma tela (ex.: "#pdf-ci .doc-tabela td"), pra
        // juntar o estilo das duas telas no mesmo PDF sem uma bagunçar a outra.
        function prefixarCss(css, prefixo) {
            let saida = '';
            let i = 0;
            css = css.replace(/\/\*[\s\S]*?\*\//g, '');
            while (i < css.length) {
                const abre = css.indexOf('{', i);
                if (abre === -1) break;
                const cabeca = css.slice(i, abre).trim();
                if (cabeca.startsWith('@media') || cabeca.startsWith('@supports')) {
                    // acha o fechamento do bloco @media (com regras dentro)
                    let nivel = 1, k = abre + 1;
                    while (k < css.length && nivel > 0) { if (css[k] === '{') nivel++; else if (css[k] === '}') nivel--; k++; }
                    saida += cabeca + '{' + prefixarCss(css.slice(abre + 1, k - 1), prefixo) + '}';
                    i = k;
                    continue;
                }
                const fecha = css.indexOf('}', abre);
                const corpo = css.slice(abre + 1, fecha);
                const seletores = cabeca.split(',').map(sel => {
                    sel = sel.trim();
                    if (sel === '' ) return '';
                    if (sel === ':root' || sel === 'html' || sel === 'body' || sel === '*') return prefixo;
                    if (sel.startsWith('body ')) return prefixo + ' ' + sel.slice(5);
                    return prefixo + ' ' + sel;
                }).filter(Boolean).join(', ');
                if (seletores) saida += seletores + '{' + corpo + '}';
                i = fecha + 1;
            }
            return saida;
        }

        // Copia a folha (.doc-sheet) de uma tela, trocando os campos pelo que está digitado.
        function copiarFolha(chave) {
            const doc = docDe(chave);
            const original = doc && doc.getElementById('doc-sheet');
            if (!original) return null;
            const copia = original.cloneNode(true);
            const camposOrig = original.querySelectorAll('input, textarea, select');
            const camposCopia = copia.querySelectorAll('input, textarea, select');
            camposOrig.forEach((campo, n) => {
                const alvo = camposCopia[n];
                if (campo.tagName === 'SELECT') {
                    const span = doc.createElement('span');
                    span.textContent = campo.selectedIndex >= 0 ? campo.options[campo.selectedIndex].text : '';
                    if (campo.value === '') span.textContent = '';
                    alvo.replaceWith(span);
                } else if (campo.tagName === 'TEXTAREA') {
                    alvo.textContent = campo.value;
                } else if (campo.type === 'file') {
                    alvo.remove();
                } else {
                    alvo.setAttribute('value', campo.value);
                    alvo.removeAttribute('placeholder');
                }
            });
            copia.querySelectorAll('.no-print').forEach(el => el.remove());
            copia.removeAttribute('id');
            return copia.outerHTML;
        }

        function cssDe(chave) {
            const doc = docDe(chave);
            return Array.from(doc.querySelectorAll('style:not(#estilo-embutido)')).map(st => st.textContent).join('\n');
        }

        // UM PDF: Commercial Invoice na 1ª página, Packing List na 2ª.
        function imprimirJuntos() {
            const folhaCi = copiarFolha('ci');
            const folhaPl = copiarFolha('pl');
            if (!folhaCi || !folhaPl) { alert('As duas telas ainda estão carregando. Tente de novo em instantes.'); return; }
            const docCi = docDe('ci');
            const selProc = docCi.getElementById('select_processo');
            const processo = selProc && selProc.value ? selProc.value : 'documentos';
            const base = location.href.replace(/[^\/]*$/, '');
            const html = `<!DOCTYPE html><html lang="pt-BR"><head><meta charset="UTF-8">
                <base href="${base}">
                <title>CI_PL_${processo}</title>
                <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
                <link href="assets/dashboard.css" rel="stylesheet">
                <style>
                    body { background: #fff; margin: 0; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
                    * { -webkit-print-color-adjust: exact !important; print-color-adjust: exact !important; }
                    ${prefixarCss(cssDe('ci'), '#pdf-ci')}
                    ${prefixarCss(cssDe('pl'), '#pdf-pl')}
                    #pdf-ci .doc-sheet, #pdf-pl .doc-sheet { box-shadow: none !important; border: none !important; margin: 0 !important; max-width: 100% !important; }
                    #pdf-pl { break-before: page; page-break-before: always; }
                    input, textarea { color: #000 !important; }
                    .doc-header input { color: #fff !important; -webkit-text-fill-color: #fff !important; }
                    .col-acao { display: none !important; }
                </style></head><body>
                <div id="pdf-ci">${folhaCi}</div>
                <div id="pdf-pl">${folhaPl}</div>
                </body></html>`;

            let quadro = document.getElementById('quadro-pdf');
            if (quadro) quadro.remove();
            quadro = document.createElement('iframe');
            quadro.id = 'quadro-pdf';
            quadro.style.cssText = 'position:fixed; right:0; bottom:0; width:0; height:0; border:0;';
            document.body.appendChild(quadro);
            const docPdf = quadro.contentDocument;
            docPdf.open();
            docPdf.write(html);
            docPdf.close();
            const tituloAntes = document.title;
            quadro.onload = function () {
                // O nome sugerido do arquivo PDF vem do título da página
                document.title = 'CI_PL_' + processo;
                setTimeout(function () {
                    quadro.contentWindow.focus();
                    quadro.contentWindow.print();
                    document.title = tituloAntes;
                }, 300);
            };
        }

        // Copia o valor de um campo pra tela vizinha e dispara o "input" lá
        // (pra ela recalcular o que depende dele, ex.: Total da Invoice).
        function copiarCampo(origem, id) {
            const docOrigem = docDe(origem);
            const docDestino = docDe(outra(origem));
            if (!docOrigem || !docDestino) return;
            const campoOrigem = docOrigem.getElementById(id);
            const campoDestino = docDestino.getElementById(id);
            if (!campoOrigem || !campoDestino || campoDestino.value === campoOrigem.value) return;
            copiando = true;
            campoDestino.value = campoOrigem.value;
            campoDestino.dispatchEvent(new Event('input', { bubbles: true }));
            copiando = false;
        }

        // Totais calculados no Packing List (pesos, Volume, CBM, Dimensions) → Cargo summary da Invoice
        function copiarPesosPL() {
            const docPl = docDe('pl'), docCi = docDe('ci');
            if (!docPl || !docCi) return;
            ['cargo_net_weight', 'cargo_gross_weight', 'cargo_volume', 'cargo_cbm'].forEach(id => {
                const de = docPl.getElementById(id), para = docCi.getElementById(id);
                if (de && para && de.value !== '' && de.value !== '0,00') para.value = de.value;
            });
        }

        function ligarSincronia(chave) {
            const doc = docDe(chave);
            const jan = janelaDe(chave);
            if (!doc || !jan || doc.body.dataset.sincroniaLigada) return;
            doc.body.dataset.sincroniaLigada = '1';

            doc.addEventListener('input', function (ev) {
                if (copiando || !sincronizando()) return;
                const id = ev.target && ev.target.id;
                if (id && CAMPOS_COMUNS.includes(id)) copiarCampo(chave, id);
                if (chave === 'pl') copiarPesosPL();
            });

            // Processo e Filial: escolher numa tela escolhe na outra também
            const selProcesso = doc.getElementById('select_processo');
            if (selProcesso) {
                selProcesso.addEventListener('change', function () {
                    if (copiando || !sincronizando()) return;
                    const docOutra = docDe(outra(chave));
                    const janOutra = janelaDe(outra(chave));
                    const selOutra = docOutra && docOutra.getElementById('select_processo');
                    if (!selOutra || selOutra.value === selProcesso.value) return;
                    // Só repassa processo que existe (já convertido pro código cadastrado)
                    const existe = Array.from(doc.querySelectorAll('#lista-processos-doc option')).some(o => o.value === selProcesso.value);
                    if (!existe) return;
                    copiando = true;
                    selOutra.value = selProcesso.value;
                    if (janOutra && typeof janOutra.carregarProcesso === 'function') janOutra.carregarProcesso();
                    copiando = false;
                });
            }
            const selFilial = doc.getElementById('select_filial');
            if (selFilial) {
                selFilial.addEventListener('change', function () {
                    if (copiando || !sincronizando()) return;
                    const docOutra = docDe(outra(chave));
                    const janOutra = janelaDe(outra(chave));
                    const selOutra = docOutra && docOutra.getElementById('select_filial');
                    if (!selOutra) return;
                    // As duas telas listam as mesmas filiais, mas com "value" diferente
                    // (índice x nome) — casa pelo texto visível da opção.
                    const texto = selFilial.options[selFilial.selectedIndex].text.trim();
                    const opcao = Array.from(selOutra.options).find(o => o.text.trim() === texto);
                    if (!opcao) return;
                    copiando = true;
                    selOutra.value = opcao.value;
                    if (janOutra && typeof janOutra.aplicarFilial === 'function') janOutra.aplicarFilial();
                    copiando = false;
                });
            }
        }

        // Valores CALCULADOS (sem digitação, então sem evento): a cada 1s copia
        // Net Price/Total da Invoice pro Packing List e os pesos do Packing List
        // pro Cargo summary da Invoice.
        setInterval(function () {
            if (!sincronizando()) return;
            const docCi = docDe('ci'), docPl = docDe('pl');
            if (!docCi || !docPl) return;
            ['valor_net', 'valor_total'].forEach(id => {
                const de = docCi.getElementById(id), para = docPl.getElementById(id);
                if (de && para && para.value !== de.value && docPl.activeElement !== para) para.value = de.value;
            });
            copiarPesosPL();
        }, 1000);

        ['ci', 'pl'].forEach(chave => {
            frames[chave].addEventListener('load', function () {
                enxugar(chave);
                aplicarZoom();
                ligarSincronia(chave);
            });
        });
