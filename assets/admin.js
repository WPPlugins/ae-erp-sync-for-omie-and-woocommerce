/* AE ERP Sync for Omie: travas de digitação, botões com carregamento, cópia de URL e progresso das sincronizações */
(function () {
  var T = window.aeesoTxt || {};

  /* Travas de digitação (o servidor valida de novo ao salvar) */
  var mascaras = {
    numero: function (v) { return v.replace(/\D/g, ''); },
    categoria: function (v) { return v.replace(/[^\d.]/g, ''); },
    decimal: function (v) { return v.replace(/[^\d,.]/g, '').slice(0, 10); },
    peso: function (v) { return v.replace(/[^\d,.]/g, ''); },
    cfop: function (v) { var d = v.replace(/\D/g, '').slice(0, 4); return d.length > 1 ? d[0] + '.' + d.slice(1) : d; },
    ncm: function (v) {
      var d = v.replace(/\D/g, '').slice(0, 8);
      return d.length > 6 ? d.slice(0, 4) + '.' + d.slice(4, 6) + '.' + d.slice(6) : d.length > 4 ? d.slice(0, 4) + '.' + d.slice(4) : d;
    },
    cest: function (v) {
      var d = v.replace(/\D/g, '').slice(0, 7);
      return d.length > 5 ? d.slice(0, 2) + '.' + d.slice(2, 5) + '.' + d.slice(5) : d.length > 2 ? d.slice(0, 2) + '.' + d.slice(2) : d;
    }
  };
  document.querySelectorAll('[data-aeeso-mascara]').forEach(function (i) {
    var f = mascaras[i.getAttribute('data-aeeso-mascara')];
    if (f) i.addEventListener('input', function () { var v = f(i.value); if (v !== i.value) i.value = v; });
  });

  /* Segredo salvo (máscara ••••••••1234): ao focar seleciona tudo, então colar ou digitar substitui */
  document.querySelectorAll('[data-aeeso-segredo]').forEach(function (i) {
    i.addEventListener('focus', function () { if (i.value) setTimeout(function () { i.select(); }, 0); });
  });

  /* Botões da lista de produtos: ao lado de "Adicionar novo" */
  var caixa = document.getElementById('aeeso-botoes'), ref = document.querySelector('.wrap .page-title-action');
  if (caixa && ref) Array.prototype.slice.call(caixa.children).reverse().forEach(function (a) { ref.parentNode.insertBefore(a, ref.nextSibling); });

  /* Carregamento: spinner + "Aguarde…" e trava contra clique duplo (a Omie bloqueia consulta repetida) */
  var carregar = function (b) {
    if (!b || b.classList.contains('is-carregando')) return;
    b.classList.add('is-carregando');
    b.setAttribute('aria-busy', 'true');
    if (b.tagName === 'BUTTON' || b.tagName === 'INPUT') {
      // Espera o envio do formulário começar antes de desabilitar (botão desabilitado não envia o próprio valor)
      setTimeout(function () { b.disabled = true; }, 0);
    }
    var txt = b.tagName === 'INPUT' ? 'value' : 'textContent';
    b.setAttribute('data-aeeso-txt', b[txt]);
    if (T.aguarde && b.tagName !== 'INPUT') b.innerHTML = '<span class="aeeso-spin" aria-hidden="true"></span>' + T.aguarde;
    else if (T.aguarde) b.value = T.aguarde;
  };
  // Voltar pelo histórico (página em cache): botões voltam ao normal
  window.addEventListener('pageshow', function (e) {
    if (!e.persisted) return;
    document.querySelectorAll('.is-carregando').forEach(function (b) {
      b.classList.remove('is-carregando'); b.removeAttribute('aria-busy'); b.disabled = false;
      var t = b.getAttribute('data-aeeso-txt'); if (t !== null) { if (b.tagName === 'INPUT') b.value = t; else b.textContent = t; }
    });
  });
  /* Modal de confirmação (no lugar do confirm() do navegador) */
  var modal = function (opcoes, aoConfirmar) {
    var d = document.createElement('dialog');
    d.className = 'aeeso-modal';
    d.setAttribute('aria-labelledby', 'aeeso-modal-tit');
    d.innerHTML = '<form method="dialog"><h2 id="aeeso-modal-tit"></h2><p class="aeeso-modal-txt"></p>'
      + '<div class="aeeso-modal-acoes"><button type="button" class="button js-cancelar"></button><button type="button" class="button button-primary js-ok"></button></div></form>';
    d.querySelector('h2').textContent = opcoes.titulo || T.confirmar || '';
    d.querySelector('.aeeso-modal-txt').textContent = opcoes.texto || '';
    d.querySelector('.js-cancelar').textContent = T.cancelar || 'Cancel';
    d.querySelector('.js-ok').textContent = opcoes.ok || T.continuar || 'OK';
    document.body.appendChild(d);
    var fechar = function () { d.classList.add('is-saindo'); setTimeout(function () { d.close(); d.remove(); }, 150); };
    d.querySelector('.js-cancelar').addEventListener('click', fechar);
    d.addEventListener('cancel', function (ev) { ev.preventDefault(); fechar(); }); // Esc
    d.addEventListener('click', function (ev) { if (ev.target === d) fechar(); }); // clique fora
    d.querySelector('.js-ok').addEventListener('click', function () { carregar(this); aoConfirmar(); });
    d.showModal();
    d.querySelector('.js-ok').focus();
  };
  document.addEventListener('click', function (e) {
    var c = e.target.closest('[data-aeeso-confirmar]');
    if (c && !c.hasAttribute('data-aeeso-ok-dado')) {
      e.preventDefault();
      modal({ titulo: c.getAttribute('data-aeeso-titulo'), texto: c.getAttribute('data-aeeso-confirmar'), ok: c.getAttribute('data-aeeso-ok') }, function () {
        c.setAttribute('data-aeeso-ok-dado', '1');
        carregar(c);
        if (c.tagName === 'A') window.location.href = c.href;
        else if (c.form) { if (c.form.requestSubmit) c.form.requestSubmit(c); else c.form.submit(); }
      });
      return;
    }
    var a = e.target.closest('a');
    if (a && !e.defaultPrevented && !a.target && /admin-post\.php\?action=aeeso_/.test(a.href || '')) carregar(a);
  });
  document.addEventListener('submit', function (e) {
    var f = e.target;
    if (e.defaultPrevented) return;
    var dentro = f.closest('.aeeso') || f.querySelector('[name="action"][value^="aeeso_"]') || document.getElementById('woocommerce_aeeso_ambiente');
    if (!dentro) return;
    carregar(e.submitter || f.querySelector('button[type=submit], button:not([type]), input[type=submit]'));
  });

  /* Copiar URL (webhook) */
  document.querySelectorAll('[data-aeeso-copiar]').forEach(function (b) {
    b.addEventListener('click', function () {
      var t = b.getAttribute('data-aeeso-copiar'), txt = b.textContent;
      var ok = function () { b.textContent = b.getAttribute('data-ok') || txt; b.classList.add('is-ok'); setTimeout(function () { b.textContent = txt; b.classList.remove('is-ok'); }, 1800); };
      if (navigator.clipboard) navigator.clipboard.writeText(t).then(ok);
      else { var i = document.createElement('textarea'); i.value = t; document.body.appendChild(i); i.select(); document.execCommand('copy'); i.remove(); ok(); }
    });
  });

  /* Marcar/desmarcar todos nas tabelas da sincronização */
  document.querySelectorAll('[data-aeeso-todos]').forEach(function (c) {
    c.addEventListener('change', function () { c.closest('table').querySelectorAll('tbody input[type=checkbox]').forEach(function (i) { i.checked = c.checked; }); });
  });

  /* Progresso da sincronização: consulta a cada 3 s enquanto roda */
  var box = document.querySelector('[data-aeeso-job]');
  if (!box || box.getAttribute('data-estado') !== 'rodando') return;
  var nomes = {};
  try { nomes = JSON.parse(box.getAttribute('data-nomes') || '{}'); } catch (err) { nomes = {}; }
  var el = function (s) { return box.querySelector(s); };
  var pintar = function (j) {
    var tot = parseInt(j.total, 10) || 0, feitos = parseInt(j.feitos, 10) || 0, pct = tot ? Math.min(100, Math.round(feitos / tot * 100)) : 0;
    box.classList.toggle('is-indeterminado', !!j.rodando && tot < 1);
    el('.js-barra').style.width = (j.rodando ? pct : 100) + '%';
    el('.aeeso-barra').setAttribute('aria-valuenow', String(j.rodando ? pct : 100));
    el('.js-pct').textContent = tot ? feitos + ' / ' + tot + ' · ' + pct + '%' : '';
    el('.js-etapa').textContent = j.etapa || '';
    el('.js-cont').innerHTML = Object.keys(j.cont || {}).map(function (k) {
      var s = document.createElement('span'); s.className = 'is-' + k;
      var b = document.createElement('b'); b.textContent = j.cont[k]; s.appendChild(b); s.appendChild(document.createTextNode(' ' + (nomes[k] || k))); return s.outerHTML;
    }).join('');
    el('.js-linhas').innerHTML = (j.linhas || []).map(function (l) { var li = document.createElement('li'); li.textContent = l; return li.outerHTML; }).join('');
  };
  var tick = function () {
    var f = new FormData(); f.append('action', 'aeeso_job'); f.append('_ajax_nonce', box.getAttribute('data-aeeso-job'));
    fetch(box.getAttribute('data-ajax'), { method: 'POST', body: f, credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (r) {
      if (!r || !r.success) { setTimeout(tick, 6000); return; }
      pintar(r.data);
      if (r.data.rodando) { setTimeout(tick, 3000); return; }
      var erro = r.data.status === 'erro';
      box.classList.remove('is-rodando', 'is-indeterminado'); box.classList.add(erro ? 'is-erro' : 'is-concluido');
      el('.js-status').textContent = erro ? (T.erro || '') : (T.concluido || '');
      setTimeout(function () { window.location.reload(); }, 1500);
    }).catch(function () { setTimeout(tick, 6000); });
  };
  setTimeout(tick, 1500);
})();
/* Perfil do usuário: dados e financeiro da Omie sob demanda */
(function () {
  var box = document.getElementById('aeeso-usuario'), bt = box && box.querySelector('.js-aeeso-usuario-carregar');
  if (!bt) return;
  var alvo = box.querySelector('.js-aeeso-usuario-dados');
  var esc = function (t) { var d = document.createElement('div'); d.textContent = t == null ? '' : String(t); return d.innerHTML; };
  bt.addEventListener('click', function () {
    var txt = bt.textContent; bt.disabled = true; bt.classList.add('is-carregando');
    bt.innerHTML = '<span class="aeeso-spin" aria-hidden="true"></span>' + esc((window.aeesoTxt || {}).aguarde || txt);
    var f = new FormData(); f.append('action', 'aeeso_usuario'); f.append('uid', box.getAttribute('data-uid')); f.append('_ajax_nonce', box.getAttribute('data-nonce'));
    fetch(box.getAttribute('data-ajax'), { method: 'POST', body: f, credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (r) {
      bt.disabled = false; bt.classList.remove('is-carregando'); bt.textContent = txt;
      if (!r || !r.success) { alvo.innerHTML = '<p class="aeeso-erro">' + esc(r && r.data && r.data.msg) + '</p>'; return; }
      var d = r.data, h = '';
      if (d.alerta) h += '<p><span class="aeeso-st aeeso-st--erro">' + esc(d.alerta) + '</span></p>';
      var dl = box.getAttribute('data-dl') || '';
      h += '<div class="aeeso-usuario-grade"><div><h3>' + esc(d.rotulos.dados) + '</h3><dl class="' + esc(dl) + '">';
      Object.keys(d.dados || {}).forEach(function (k) { h += dl ? '<div><dt>' + esc(k) + '</dt><dd>' + esc(d.dados[k]) + '</dd></div>' : '<dt>' + esc(k) + '</dt><dd>' + esc(d.dados[k]) + '</dd>'; });
      h += '</dl></div><div><h3>' + esc(d.rotulos.fin) + '</h3>';
      if (d.financeiro.erro) h += '<p class="aeeso-erro">' + esc(d.financeiro.erro) + '</p>';
      else h += '<p>' + esc(d.financeiro.aberto) + '</p>' + (d.financeiro.vencido ? '<p><span class="aeeso-st aeeso-st--erro">' + esc(d.financeiro.vencido) + '</span></p>' : '');
      h += '<p class="aeeso-data">' + esc(d.rotulos.em) + ' ' + esc(d.em) + '</p></div></div>';
      alvo.innerHTML = h;
    }).catch(function () { bt.disabled = false; bt.classList.remove('is-carregando'); bt.textContent = txt; });
  });
})();
/* Kit (produto): adicionar e tirar itens */
(function () {
  document.addEventListener('click', function (e) {
    var mais = e.target.closest('.js-aeeso-kit-mais');
    if (mais) {
      var tb = document.querySelector('.js-aeeso-kit-linhas'); if (!tb) return;
      tb.insertAdjacentHTML('beforeend', mais.getAttribute('data-modelo'));
      if (window.jQuery) window.jQuery(document.body).trigger('wc-enhanced-select-init');
      return;
    }
    var tirar = e.target.closest('.js-aeeso-kit-tirar');
    if (tirar) tirar.closest('tr').remove();
  });
})();
/* NCM: confere na tabela da Omie e busca pela descrição */
(function () {
  var T = window.aeesoTxt || {};
  if (!T.ncmAtivo || !T.ncmSel) return;
  var esc = function (t) { var d = document.createElement('div'); d.textContent = t == null ? '' : String(t); return d.innerHTML; };
  var post = function (dados) {
    var f = new FormData(); f.append('action', 'aeeso_ncm'); f.append('_ajax_nonce', T.ncmNonce);
    Object.keys(dados).forEach(function (k) { f.append(k, dados[k]); });
    return fetch(T.ajax, { method: 'POST', body: f, credentials: 'same-origin' }).then(function (r) { return r.json(); });
  };
  document.querySelectorAll(T.ncmSel).forEach(function (campo) {
    if (campo.dataset.aeesoNcm) return; campo.dataset.aeesoNcm = '1';
    var caixa = document.createElement('div'); caixa.className = 'aeeso-ncm';
    caixa.innerHTML = '<span class="aeeso-ncm-info" aria-live="polite"></span> <button type="button" class="button-link aeeso-ncm-abrir">' + esc(T.ncmBuscar) + '</button>'
      + '<div class="aeeso-ncm-busca" hidden><input type="search" class="regular-text" placeholder="' + esc(T.ncmBuscaPh) + '"><ul></ul></div>';
    campo.insertAdjacentElement('afterend', caixa);
    // NCM vindo da Omie (trava ligada): mostra a descrição, sem a busca para trocar
    if ((T.travas || []).indexOf('fiscal') > -1) caixa.querySelector('.aeeso-ncm-abrir').hidden = true;
    var info = caixa.querySelector('.aeeso-ncm-info'), busca = caixa.querySelector('.aeeso-ncm-busca'), q = busca.querySelector('input'), ul = busca.querySelector('ul');
    var conferir = function () {
      var d = campo.value.replace(/\D/g, '');
      if (d.length !== 8) { info.textContent = ''; info.className = 'aeeso-ncm-info'; return; }
      post({ ncm: d }).then(function (r) {
        if (!r || !r.success || r.data.estado === 'desconhecido') { info.textContent = ''; return; }
        info.className = 'aeeso-ncm-info is-' + r.data.estado;
        info.textContent = r.data.estado === 'ok' ? r.data.descricao : T.ncmInexistente;
      });
    };
    campo.addEventListener('change', conferir); campo.addEventListener('blur', conferir); conferir();
    caixa.querySelector('.aeeso-ncm-abrir').addEventListener('click', function () { busca.hidden = !busca.hidden; if (!busca.hidden) q.focus(); });
    var t;
    q.addEventListener('input', function () {
      clearTimeout(t);
      if (q.value.trim().length < 3) { ul.innerHTML = ''; return; }
      t = setTimeout(function () {
        post({ busca: q.value.trim() }).then(function (r) {
          if (r && !r.success) { ul.innerHTML = '<li class="aeeso-erro">' + esc((r.data && r.data.msg) || '') + '</li>'; return; }
          var l = r && r.success ? r.data.lista : [];
          ul.innerHTML = l.length ? l.map(function (n) { return '<li><button type="button" class="button-link" data-c="' + esc(n.c) + '"><code>' + esc(n.c) + '</code> ' + esc(n.d) + '</button></li>'; }).join('') : '<li>' + esc(T.ncmNada) + '</li>';
        });
      }, 400);
    });
    ul.addEventListener('click', function (e) {
      var b = e.target.closest('[data-c]'); if (!b) return;
      campo.value = b.getAttribute('data-c'); campo.dispatchEvent(new Event('input', { bubbles: true })); campo.dispatchEvent(new Event('change', { bubbles: true }));
      busca.hidden = true; ul.innerHTML = ''; q.value = '';
    });
  });
})();

/* Campos que vêm da Omie (trava ligada nas configurações): só leitura, com o aviso. O servidor reverte de qualquer jeito. */
(function () {
  var T = window.aeesoTxt || {}, S = T.travaSel || {};
  if (!T.travaTxt) return;
  function travar(raiz, grupos, prefixo) {
    grupos.forEach(function (g) {
      var sel = S[prefixo + g];
      if (!sel) return;
      raiz.querySelectorAll(sel).forEach(function (el) {
        if (el.dataset.aeesoTravado) return;
        el.dataset.aeesoTravado = '1';
        if (el.tagName === 'SELECT' || el.type === 'checkbox' || el.type === 'radio') el.disabled = true; else el.readOnly = true;
        el.classList.add('aeeso-travado');
        el.title = T.travaTxt;
        var c = el.closest('.form-field, p, label') || el.parentElement;
        if (c && !c.querySelector('.aeeso-trava-aviso')) { var a = document.createElement('span'); a.className = 'aeeso-trava-aviso'; a.textContent = T.travaTxt; c.appendChild(a); }
      });
    });
  }
  if ((T.travas || []).length) travar(document, T.travas, '');
  if (!window.jQuery) return;
  // Variações chegam por ajax: cada uma diz o que está travado nela
  window.jQuery('#woocommerce-product-data').on('woocommerce_variations_loaded woocommerce_variations_added', function () {
    document.querySelectorAll('.woocommerce_variation').forEach(function (v) {
      var m = v.querySelector('[data-aeeso-travas]');
      if (m) travar(v, m.getAttribute('data-aeeso-travas').split(','), 'v_');
    });
  });
  // Edição rápida da lista de produtos
  window.jQuery('#the-list').on('click', '.editinline', function () {
    var tr = this.closest('tr'), m = tr && tr.querySelector('[data-aeeso-travas]');
    if (!m) return;
    var g = m.getAttribute('data-aeeso-travas').split(','), id = tr.id.replace('post-', '');
    setTimeout(function () { var ed = document.getElementById('edit-' + id); if (ed) travar(ed, g, 'q_'); }, 60);
  });
})();
