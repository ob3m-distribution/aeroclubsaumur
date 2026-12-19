/* Tableaux du back-office sur mobile : chaque ligne devient une carte, un tap
   ouvre un tiroir (du bas vers le haut) avec tout le détail de la ligne.
   - Tableaux concernés : .tableau--cartes et .tableau--matrice.
   - <th data-mc="titre"> désigne la colonne-titre ; <th data-mc="resume"> les
     colonnes affichées sur la carte. Par défaut : titre = 1re colonne hors case ;
     résumé = cellules contenant une pastille .etat.
   - Le tiroir DÉPLACE les vrais éléments des cellules (formulaires, cases,
     boutons) puis les remet en place à la fermeture : rien n'est dupliqué.
   - Sur ordinateur, le tableau reste un tableau. S'il est trop large pour
     son cadre, les colonnes secondaires sont repliées (de droite à gauche, ou
     selon <th data-prio="N"> : N le plus grand replié en premier ; la colonne
     titre, la case de sélection et une colonne d'actions sans titre restent
     toujours visibles) et un bouton « Voir tout » ouvre le même tiroir, en
     panneau latéral. Une matrice trop large passe en cartes.
   - Classes posées par ce script sur .tableau : mc-cartes (vue cartes),
     mc-repli (colonnes repliées). Sans JS : simple défilement horizontal. */
(function () {
  'use strict';
  var mq = window.matchMedia('(max-width: 760px)');
  var feuille = null, courant = null;

  function libelle(th) {
    if (!th) return '';
    var c = th.cloneNode(true);
    [].forEach.call(c.querySelectorAll('button'), function (b) { b.remove(); });
    return c.textContent.replace(/[▾▴▲▼]/g, '').replace(/\s+/g, ' ').trim();
  }

  function preparer(wrap) {
    var table = wrap.querySelector('table');
    if (!table || !table.tHead || !table.tBodies[0]) return;
    var ths = table.tHead.rows[0].cells;
    var matrice = wrap.classList.contains('tableau--matrice');
    var titre = -1, resume = {};
    [].forEach.call(ths, function (th, i) {
      var m = th.getAttribute('data-mc');
      if (m === 'titre') titre = i;
      if (m === 'resume') resume[i] = true;
    });
    wrap.classList.add('mc');
    [].forEach.call(table.tBodies[0].rows, function (tr) {
      if (tr.dataset.mcOk) return;
      tr.dataset.mcOk = '1';
      var t = titre;
      if (matrice) t = 0;
      if (t < 0) {
        for (var i = 0; i < tr.cells.length; i++) {
          if (!tr.cells[i].classList.contains('col-case')) { t = i; break; }
        }
      }
      [].forEach.call(tr.cells, function (td, i) {
        td.setAttribute('data-mc-libelle', libelle(ths[i]) || 'Actions');
        if (td.classList.contains('col-case')) td.classList.add('mc-case');
        else if (i === t) td.classList.add('mc-titre');
        else if (!matrice && (resume[i] || (!Object.keys(resume).length && td.querySelector('.etat')))) {
          td.classList.add('mc-resume');
        }
      });
      if (matrice) {
        var pastille = document.createElement('span');
        pastille.className = 'mc-compte';
        tr.cells[0].appendChild(pastille);
        compter(tr);
      }
      if (!matrice && t >= 0 && tr.cells[t]) {
        var plus = document.createElement('button');
        plus.type = 'button';
        plus.className = 'mc-plus';
        plus.textContent = 'Voir tout';
        plus.setAttribute('aria-label', 'Voir toutes les informations de la ligne');
        tr.cells[t].appendChild(plus);
      }
      var bouton = document.createElement('button');
      bouton.type = 'button';
      bouton.className = 'mc-ouvrir';
      bouton.textContent = matrice ? 'Choisir les dossiers' : 'Détails';
      tr.appendChild(bouton);
    });
    if (matrice) barreGroupee(wrap, table, ths);
    wrap.addEventListener('click', function (ev) {
      if (!wrap.classList.contains('mc-cartes') && !ev.target.closest('.mc-plus')) return;
      var tr = ev.target.closest('tr');
      if (!tr || !wrap.contains(tr) || tr.parentNode.tagName !== 'TBODY') return;
      if (ev.target.closest('a, input, select, textarea, label, button') && !ev.target.closest('.mc-ouvrir, .mc-plus')) return;
      ouvrir(tr, wrap);
    });
  }

  /* Mobile : cocher / décocher un dossier (ou tous) pour TOUTES les lignes d'un coup. */
  function barreGroupee(wrap, table, ths) {
    var barre = document.createElement('div');
    barre.className = 'mc-barre';
    var sel = document.createElement('select');
    sel.setAttribute('aria-label', 'Dossier concerné');
    var tous = document.createElement('option'); tous.value = '*'; tous.textContent = 'Tous les dossiers'; sel.appendChild(tous);
    for (var i = 1; i < ths.length; i++) {
      var o = document.createElement('option'); o.value = String(i); o.textContent = libelle(ths[i]); sel.appendChild(o);
    }
    function appliquer(etat) {
      [].forEach.call(table.tBodies[0].rows, function (tr) {
        [].forEach.call(tr.cells, function (td, i) {
          if (i === 0 || (sel.value !== '*' && String(i) !== sel.value)) return;
          [].forEach.call(td.querySelectorAll('input[type=checkbox]'), function (c) { if (!c.disabled) c.checked = etat; });
        });
        compter(tr);
      });
    }
    var t = document.createElement('span'); t.textContent = 'Pour toutes les lignes :';
    var b1 = document.createElement('button'); b1.type = 'button'; b1.className = 'btn btn--contour btn--petit'; b1.textContent = 'Cocher';
    var b2 = document.createElement('button'); b2.type = 'button'; b2.className = 'btn btn--contour btn--petit'; b2.textContent = 'Décocher';
    b1.addEventListener('click', function () { appliquer(true); });
    b2.addEventListener('click', function () { appliquer(false); });
    [t, sel, b1, b2].forEach(function (x) { barre.appendChild(x); });
    wrap.parentNode.insertBefore(barre, wrap);
  }

  function compter(tr) {
    var p = tr.querySelector('.mc-compte');
    if (!p) return;
    var boxes = tr.querySelectorAll('input[type=checkbox]');
    if (!boxes.length && courant && courant.tr === tr) boxes = courant.feuille.querySelectorAll('input[type=checkbox]');
    var n = [].filter.call(boxes, function (b) { return b.checked; }).length;
    p.textContent = n + ' / ' + boxes.length + ' dossiers';
  }

  function creerFeuille(parent) {
    var fond = document.createElement('div');
    fond.className = 'mc-fond';
    fond.innerHTML =
      '<div class="mc-feuille" role="dialog" aria-modal="true">' +
        '<div class="mc-feuille__tete"><strong class="mc-feuille__titre"></strong>' +
        '<button type="button" class="mc-feuille__fermer" aria-label="Fermer">✕</button></div>' +
        '<div class="mc-feuille__outils"></div>' +
        '<div class="mc-feuille__corps"></div>' +
        '<div class="mc-feuille__pied"><button type="button" class="btn mc-feuille__ok">Terminé</button></div>' +
      '</div>';
    parent.appendChild(fond);
    fond.addEventListener('click', function (ev) { if (ev.target === fond) fermer(); });
    fond.querySelector('.mc-feuille__fermer').addEventListener('click', fermer);
    fond.querySelector('.mc-feuille__ok').addEventListener('click', fermer);
    return fond;
  }

  function ouvrir(tr, wrap) {
    if (courant) fermer();
    // Dans un <form> (matrice) la feuille y est rattachée : les cases restent dans le formulaire.
    var parent = wrap.closest('form') || document.body;
    var fond = creerFeuille(parent);
    var corps = fond.querySelector('.mc-feuille__corps');
    var deplaces = [];
    fond.querySelector('.mc-feuille__titre').textContent =
      (tr.querySelector('.mc-titre strong') || tr.querySelector('.mc-titre') || tr).childNodes[0].textContent.replace(/\s+/g, ' ').trim().slice(0, 80);

    [].forEach.call(tr.cells, function (td) {
      // La case de sélection et le titre restent sur la carte (le titre est repris dans l'en-tête du tiroir).
      if (td.classList.contains('mc-case') || td.classList.contains('mc-titre')) return;
      if (!td.childNodes.length) return;
      var sec = document.createElement('div');
      sec.className = 'mc-section' + (td.classList.contains('cell-check') ? ' mc-section--case' : '');
      var lib = document.createElement('div');
      lib.className = 'mc-section__lib';
      lib.textContent = td.getAttribute('data-mc-libelle') || '';
      var val = document.createElement('div');
      val.className = 'mc-section__val';
      sec.appendChild(lib); sec.appendChild(val); corps.appendChild(sec);
      var noeuds = [].slice.call(td.childNodes);
      noeuds.forEach(function (n) { val.appendChild(n); });
      deplaces.push({ td: td, noeuds: noeuds });
    });

    if (wrap.classList.contains('tableau--matrice')) {
      var outils = fond.querySelector('.mc-feuille__outils');
      [['Tout cocher', true], ['Tout décocher', false]].forEach(function (d) {
        var b = document.createElement('button');
        b.type = 'button'; b.className = 'btn btn--contour btn--petit'; b.textContent = d[0];
        b.addEventListener('click', function () {
          [].forEach.call(corps.querySelectorAll('input[type=checkbox]'), function (c) { if (!c.disabled) c.checked = d[1]; });
        });
        outils.appendChild(b);
      });
    }
    courant = { tr: tr, fond: fond, feuille: fond, deplaces: deplaces };
    document.documentElement.classList.add('mc-verrou');
    requestAnimationFrame(function () { fond.classList.add('mc-ouvert'); });
    fond.querySelector('.mc-feuille__ok').focus({ preventScroll: true });
  }

  function fermer() {
    if (!courant) return;
    var c = courant; courant = null;
    c.deplaces.forEach(function (d) { d.noeuds.forEach(function (n) { d.td.appendChild(n); }); });
    compter(c.tr);
    c.fond.remove();
    document.documentElement.classList.remove('mc-verrou');
    var w = c.tr.closest('.tableau');
    if (w) ajuster(w);
  }

  /* Choisit la présentation d'un tableau selon la place disponible. */
  function ajuster(wrap) {
    var table = wrap.querySelector('table');
    if (!table || !table.tHead || !wrap.classList.contains('mc')) return;
    if (courant && wrap.contains(courant.tr)) return;   // tiroir ouvert : on ne touche à rien
    var matrice = wrap.classList.contains('tableau--matrice');
    [].forEach.call(table.querySelectorAll('.mc-masque'), function (el) { el.classList.remove('mc-masque'); });
    wrap.classList.remove('mc-repli', 'mc-cartes');
    if (mq.matches) { wrap.classList.add('mc-cartes'); return; }
    if (!wrap.clientWidth) return;                        // tableau caché (onglet…)
    function deborde() { return Math.max(table.offsetWidth, wrap.scrollWidth) > wrap.clientWidth + 1; }
    if (!deborde()) return;
    if (matrice) { wrap.classList.add('mc-cartes'); return; }

    var ths = [].slice.call(table.tHead.rows[0].cells), n = ths.length;
    var ligne = table.tBodies[0] && table.tBodies[0].rows[0];
    function role(i) {
      var td = ligne && ligne.cells[i];
      if (ths[i].classList.contains('col-case') || (td && (td.classList.contains('mc-case') || td.classList.contains('mc-titre')))) return 'fixe';
      if (i === n - 1 && !libelle(ths[i])) return 'fixe';    // colonne d'actions
      return ths[i].getAttribute('data-mc') === 'resume' ? 'resume' : 'second';
    }
    var ordre = [];
    for (var i = n - 1; i >= 0; i--) { var r = role(i); if (r !== 'fixe') ordre.push({ i: i, r: r, p: parseFloat(ths[i].getAttribute('data-prio')) || 0 }); }
    ordre.sort(function (a, b) {
      if (a.r !== b.r) return a.r === 'second' ? -1 : 1;    // résumé replié en dernier
      if (a.p !== b.p) return b.p - a.p;
      return b.i - a.i;                                    // de droite à gauche
    });
    wrap.classList.add('mc-repli');
    function masquer(col, etat) {
      ths[col].classList.toggle('mc-masque', etat);
      [].forEach.call(table.tBodies[0].rows, function (tr) { if (tr.cells[col]) tr.cells[col].classList.toggle('mc-masque', etat); });
    }
    var caches = [];
    for (var k = 0; k < ordre.length && deborde(); k++) { masquer(ordre[k].i, true); caches.push(ordre[k].i); }
    // Une colonne repliée plus tôt (plus étroite) tient peut-être à nouveau : on la réaffiche.
    for (var j = caches.length - 2; j >= 0 && !deborde(); j--) {
      masquer(caches[j], false);
      if (deborde()) masquer(caches[j], true);
    }
    if (deborde()) {                                       // même replié, trop large : cartes
      [].forEach.call(table.querySelectorAll('.mc-masque'), function (el) { el.classList.remove('mc-masque'); });
      wrap.classList.remove('mc-repli');
      wrap.classList.add('mc-cartes');
    }
  }
  function toutAjuster() { [].forEach.call(document.querySelectorAll('.tableau.mc'), ajuster); }

  document.addEventListener('keydown', function (ev) { if (ev.key === 'Escape') fermer(); });
  var minuterie = null;
  window.addEventListener('resize', function () { clearTimeout(minuterie); minuterie = setTimeout(toutAjuster, 120); });
  mq.addEventListener && mq.addEventListener('change', function () { fermer(); toutAjuster(); });
  function init() {
    [].forEach.call(document.querySelectorAll('.tableau--cartes, .tableau--matrice'), preparer);
    toutAjuster();
    if (document.fonts && document.fonts.ready) document.fonts.ready.then(toutAjuster);
    window.addEventListener('load', toutAjuster);
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})();
