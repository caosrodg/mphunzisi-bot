<?php
declare(strict_types=1);
session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS'])]);
session_start();
if (empty($_SESSION['uid'])) { header('Location: index.php'); exit; }        // not logged in: back to the home page
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');                                           // after log out, the Back button must not show the chat
$me = ['username' => $_SESSION['username'], 'role' => $_SESSION['role'], 'share_location' => (bool)($_SESSION['share'] ?? false)];
$meJson = json_encode($me, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#a8dcf5">
<title>Chat · Mphuzisi Chatbot</title>
<link rel="stylesheet" href="assets/style.css">
<style>
  .mwbar{height:6px;background:linear-gradient(to right,#000 0 33.33%,#ce1126 33.33% 66.66%,#339e35 66.66%);-webkit-print-color-adjust:exact;print-color-adjust:exact}
  .chatcard header .flag{width:38px;height:26px;flex:none;border-radius:2px;box-shadow:0 0 0 1px rgba(0,0,0,.15);margin-right:4px}
  .gfilters { display:grid; grid-template-columns:1fr 1fr; gap:8px; margin:10px 0; }
  .gsub { margin:14px 0 6px; font-size:1rem; color:#0f766e; }
  .ggrid { display:grid; grid-template-columns:repeat(auto-fill,minmax(210px,1fr)); gap:10px; }
  .gcard { border:1px solid #dde4e2; border-radius:8px; padding:10px 12px; background:#fff; display:flex; flex-direction:column; gap:6px; }
  .gcard strong { font-size:.95rem; }
  .gcard small { color:#555; }
  .gtags span { display:inline-block; font-size:.72rem; background:#e4f3ef; color:#0f766e; border-radius:999px; padding:2px 8px; margin:0 4px 4px 0; }
  .gcard a.btn { text-align:center; text-decoration:none; margin-top:auto; }
</style>
</head>
<body>
<?php readfile(__DIR__ . '/partials/scene.html'); ?>

<div id="app">
  <div class="chatcard card">
    <div class="mwbar" aria-hidden="true"></div>
    <header><svg class="flag" viewBox="0 0 46 31" role="img" aria-label="Flag of Malawi"><rect width="46" height="10.34" fill="#000"/><rect y="10.33" width="46" height="10.34" fill="#ce1126"/><rect y="20.66" width="46" height="10.34" fill="#339e35"/><g fill="#ce1126" stroke="#ce1126" stroke-width="1" stroke-linecap="round"><path d="M16.5 10.3a6.5 6.5 0 0 1 13 0z" stroke="none"/><path d="M23 1.6v1.6M17.3 3.4l1 1.2M28.7 3.4l-1 1.2M13.4 6.4l1.4.8M32.6 6.4l-1.4.8"/></g></svg><h1>Mphuzisi Chatbot<small>A teacher that never sleeps</small></h1><span id="who"></span>
      <button id="rep" type="button" style="display:none">Admin</button><button id="openLib" type="button">Resources</button><button id="openGames" type="button">Games</button><button id="openAbout" type="button">About</button><button id="out" type="button">Log out</button></header>
    <div id="chat" aria-live="polite"></div>
    <form id="f"><input id="q" placeholder="Ask me anything…" autocomplete="off" aria-label="Your question"><button class="btn" type="submit">Ask</button></form>
    <div class="cfoot">2026 - NED INNOVATIONS<span id="aboutLink" style="display:none"> · <a href="#">About</a></span></div>
  </div>
</div>

<!-- Resources (books) -->
<div class="backdrop" id="lib"><div class="modal wide" role="dialog" aria-modal="true" aria-labelledby="lt">
  <button class="x" type="button" data-close="lib" aria-label="Close">×</button>
  <h2 id="lt">Learning resources</h2>
  <div id="adm" style="display:none"><p class="note">Add books or notes (PDF or .txt). Mphuzisi looks in these first, then on the internet.</p>
    <div class="grid2"><input id="sj" class="fld" placeholder="Subject (e.g. English)" aria-label="Subject"><select id="bc" class="fld" aria-label="Class"><option value="">All classes</option><option>Std 1</option><option>Std 2</option><option>Std 3</option><option>Std 4</option><option>Std 5</option><option>Std 6</option><option>Std 7</option><option>Std 8</option><option>Form 1</option><option>Form 2</option><option>Form 3</option><option>Form 4</option></select></div>
    <label class="btn" style="display:inline-block">Add a book<input id="file" type="file" accept=".pdf,.txt,application/pdf,text/plain" hidden></label></div>
  <p id="prog" class="note"></p><div id="docs"></div>
</div></div>

<!-- Games: filter by class and subject -->
<div class="backdrop" id="gamesBk"><div class="modal wide" role="dialog" aria-modal="true" aria-labelledby="gt" style="max-height:85vh;overflow-y:auto">
  <button class="x" type="button" data-close="gamesBk" aria-label="Close">×</button>
  <h2 id="gt">Learning games</h2>
  <div class="gfilters">
    <select id="gClass" class="fld" aria-label="Class"><option value="">All classes</option><option>Std 1</option><option>Std 2</option><option>Std 3</option><option>Std 4</option><option>Std 5</option><option>Std 6</option><option>Std 7</option><option>Std 8</option><option>Form 1</option><option>Form 2</option><option>Form 3</option><option>Form 4</option></select>
    <select id="gSubject" class="fld" aria-label="Subject"><option value="">All subjects</option></select>
  </div>
  <div id="gList"></div>
</div></div>

<!-- Game player overlay (opens game inside the same page) -->
<div class="backdrop" id="gamePlayBk" style="padding:0">
  <div style="position:absolute;inset:0;display:flex;flex-direction:column;background:#fff">
    <div style="display:flex;align-items:center;gap:10px;padding:10px 14px;background:#0f766e;color:#fff;flex-shrink:0">
      <strong id="gamePlayTitle" style="flex:1;font-size:1rem">Game</strong>
      <button type="button" id="gamePlayClose" style="width:40px;height:40px;border:0;border-radius:50%;background:rgba(255,255,255,.2);color:#fff;font-size:24px;line-height:1;cursor:pointer" aria-label="Close">×</button>
    </div>
    <iframe id="gameFrame" title="Learning game" style="flex:1;width:100%;border:0;background:#e8f5e9"></iframe>
  </div>
</div>

<!-- About Mphuzisi -->
<div class="backdrop" id="aboutBk"><div class="modal wide" role="dialog" aria-modal="true" aria-labelledby="abt" style="max-height:85vh;overflow-y:auto">
  <button class="x" type="button" data-close="aboutBk" aria-label="Close">×</button>
  <h2 id="abt">About Mphuzisi</h2>
  <p><strong>Mphuzisi is a teacher that never sleeps.</strong> Its main aim is to help students learn at all times, giving them AI answers that are contextualised to Malawi and to their class, through a smartphone and through SMS.</p>
  <p><strong>Learning for everyone.</strong> We are working to guarantee quality education for all. A learner with a smartphone can chat with Mphuzisi on the website. A learner with a simple button phone (<em>yamabani</em>) can do the same by sending an SMS, and the answer comes back to the same phone. Every phone can now reach advanced AI.</p>
  <p><strong>Learn in English or Chichewa</strong>, from Std 1 to Form 4, with examples that learners know from daily life in Malawi.</p>
  <p>Mphuzisi is built by NED Innovations in partnership with Applinc Technology.</p>
  <p>This system was created by <strong>Rodger Nyirenda</strong>: BAE in Edu, BSc ICT and MSc Instruction Tech.</p>
  <p><a href="https://caosrodg.github.io/applinctech/" target="_blank" rel="noopener noreferrer">Visit Applinc Technology &rarr;</a></p>
</div></div>

<script src="assets/common.js"></script>
<script>
const ME = <?= $meJson ?>;
const toHome = () => { location.href = 'index.php'; };

$('#who').textContent = ME.username;
if (ME.role === 'admin') { $('#adm').style.display = ''; $('#rep').style.display = ''; }
else {                                   // a learner sees only the AI chat and Games (plus Log out)
  $('#openLib').style.display = 'none';
  $('#openAbout').style.display = 'none';
  $('#aboutLink').style.display = '';    // About stays reachable from the footer, not as a header button
  $('#aboutLink a').onclick = e => { e.preventDefault(); openM('aboutBk'); };
}
$('#openAbout').onclick = () => openM('aboutBk');
$('#rep').onclick = () => { location.href = 'dashboard.php'; };
$('#out').onclick = async () => { await post('auth.php?action=logout'); toHome(); };

// ---- location (only if the user agreed when creating the account) ----
let pos = null, posAt = 0;
function getPos() {
  return new Promise(res => {
    if (!ME.share_location || !navigator.geolocation) return res(null);
    if (pos && Date.now() - posAt < 6e5) return res(pos);
    navigator.geolocation.getCurrentPosition(p => { pos = {lat: +p.coords.latitude.toFixed(3), lng: +p.coords.longitude.toFixed(3)}; posAt = Date.now(); res(pos); }, () => res(null), {timeout: 5000, maximumAge: 6e5});
  });
}

// ---- chat ----
function add(cls, text, srcs, web) {
  const m = document.createElement('div'); m.className = 'm ' + cls; m.textContent = text;
  if ((srcs && srcs.length) || (web && web.length)) {
    const s = document.createElement('div'); s.className = 'src'; s.textContent = 'Where this came from';
    (srcs || []).forEach(x => { const d = document.createElement('details'), sm = document.createElement('summary'), p = document.createElement('p');
      sm.textContent = x.title + ', page ' + x.page; p.textContent = x.excerpt || x.content || ''; d.append(sm, p); s.appendChild(d); });
    (web || []).forEach(w => { if (!/^https?:\/\//.test(w.url)) return; const a = document.createElement('a');
      a.href = w.url; a.target = '_blank'; a.rel = 'noopener noreferrer'; a.textContent = 'Web: ' + (w.title || w.url); s.appendChild(a); });
    m.appendChild(s);
  }
  $('#chat').appendChild(m); $('#chat').scrollTop = 1e9; return m;
}
add('b', 'Hello, I’m Mphuzisi, a teacher that never sleeps. Ask me anything you are learning, in English or Chichewa. I look in the books first, then on the internet, and I use Malawian examples to help you understand.');
{
  const s = document.createElement('div'); s.className = 'starts';
  ['What is photosynthesis?', 'Explain fractions with an example', 'Tell me about Lake Malawi'].forEach(t => {
    const b = document.createElement('button'); b.type = 'button'; b.textContent = t;
    b.onclick = () => { s.remove(); $('#q').value = t; $('#f').requestSubmit(); }; s.appendChild(b);
  });
  $('#chat').appendChild(s);
}
$('#f').onsubmit = async e => {
  e.preventDefault(); const q = $('#q').value.trim(); if (!q) return;
  document.querySelectorAll('.starts').forEach(x => x.remove());
  add('u', q); $('#q').value = '';
  const wait = add('b', 'Looking in the books and on the internet…');
  const r = await post('cheza.php', {question: q, ...(await getPos() || {})});
  wait.remove();
  if (r.status === 401) { toHome(); return; }
  add('b', r.d.answer || r.d.error || 'Something went wrong.', r.d.sources, r.d.web);
};

// ---- games (grouped by subject, filtered by class and subject) ----
let GAMES = null;
function renderGames() {
  const cls = $('#gClass').value, sub = $('#gSubject').value, el = $('#gList'); el.innerHTML = '';
  const list = (GAMES || []).filter(g => (!cls || !(g.classes || []).length || g.classes.includes(cls)) && (!sub || g.subject === sub));
  if (!list.length) {
    const p = document.createElement('p'); p.className = 'note'; p.style.cssText = 'text-align:center;padding:16px';
    p.textContent = (GAMES && GAMES.length) ? 'No games for this class and subject yet.' : 'No games added yet.'; el.appendChild(p); return;
  }
  const bySubject = {};
  list.forEach(g => { (bySubject[g.subject || 'Other'] = bySubject[g.subject || 'Other'] || []).push(g); });
  Object.keys(bySubject).sort().forEach(name => {
    const h = document.createElement('h3'); h.className = 'gsub'; h.textContent = name; el.appendChild(h);
    const grid = document.createElement('div'); grid.className = 'ggrid';
    bySubject[name].forEach(g => {
      const c = document.createElement('div'); c.className = 'gcard';
      const t = document.createElement('strong'); t.textContent = g.title || 'Game';
      const d = document.createElement('small'); d.textContent = g.description || '';
      const tags = document.createElement('div'); tags.className = 'gtags';
      const cl = (g.classes || []).length ? g.classes : ['All classes'];
      cl.forEach(x => { const s = document.createElement('span'); s.textContent = x; tags.appendChild(s); });
      c.append(t, d, tags);
      if (/^(https:\/\/|games\/)/.test(g.url || '')) {
        const a = document.createElement('button'); a.type = 'button'; a.className = 'btn'; a.textContent = 'Play';
        a.onclick = () => openGame(g);
        c.appendChild(a);
      }
      grid.appendChild(c);
    });
    el.appendChild(grid);
  });
}
async function loadGames() {
  const r = await fetch('games.php', {credentials: 'same-origin'});
  if (r.status === 401) { toHome(); return; }
  const d = await r.json().catch(() => ({}));
  GAMES = Array.isArray(d.games) ? d.games : [];
  const subs = [...new Set(GAMES.map(g => g.subject).filter(Boolean))].sort(), sel = $('#gSubject'), keep = sel.value;
  sel.innerHTML = '<option value="">All subjects</option>';
  subs.forEach(s => { const o = document.createElement('option'); o.textContent = s; sel.appendChild(o); });
  sel.value = subs.includes(keep) ? keep : '';
  renderGames();
}
function openGame(g) {
  const frame = $('#gameFrame');
  const title = $('#gamePlayTitle');
  if (title) title.textContent = g.title || 'Learning game';
  if (frame) {
    frame.src = g.url;
    openM('gamePlayBk');
    // Keep the games list closed so the player is full screen
    closeM('gamesBk');
  }
}
$('#gamePlayClose').onclick = () => {
  closeM('gamePlayBk');
  const frame = $('#gameFrame');
  if (frame) frame.src = 'about:blank';
  openM('gamesBk'); // return to the games list
};
$('#openGames').onclick = () => { openM('gamesBk'); loadGames(); };
$('#gClass').onchange = renderGames; $('#gSubject').onchange = renderGames;

// ---- library ----
async function loadDocs() {
  const r = await fetch('documents.php', {credentials: 'same-origin'});
  if (r.status === 401) { toHome(); return; }
  const d = await r.json().catch(() => ({})), el = $('#docs'); el.innerHTML = '';
  if (!d.documents || !d.documents.length) { el.innerHTML = '<p class="note" style="text-align:center;padding:16px">No books added yet.</p>'; return; }
  d.documents.forEach(x => {
    const row = document.createElement('div'); row.className = 'doc';
    const t = document.createElement('span'); t.textContent = x.title + (x.subject ? ' · ' + x.subject : '') + (x.class_level ? ' · ' + x.class_level : '');
    const n = document.createElement('small'); n.textContent = (x.passages || 0) + ' passages';
    row.append(t, n);
    if (ME.role === 'admin') {
      const b = document.createElement('button'); b.className = 'del'; b.type = 'button'; b.textContent = 'Remove';
      b.onclick = async () => { if (confirm('Remove “' + x.title + '”?')) { await post('documents.php?action=delete', {id: x.id}); loadDocs(); } };
      row.appendChild(b);
    }
    el.appendChild(row);
  });
}
$('#openLib').onclick = () => { openM('lib'); loadDocs(); };
$('#file').onchange = async e => {
  const f = e.target.files[0]; if (!f) return;
  const fd = new FormData(); fd.append('file', f); fd.append('subject', $('#sj').value); fd.append('class_level', $('#bc').value);
  $('#prog').textContent = 'Uploading and reading ' + f.name + '…';
  const r = await fetch('upload.php', {method: 'POST', credentials: 'same-origin', headers: H, body: fd});
  const raw = await r.text(); let d;
  try { d = JSON.parse(raw); } catch (err) {                // show the real reason instead of a vague message
    d = {error: 'Server error (HTTP ' + r.status + ').' + (['localhost', '127.0.0.1'].includes(location.hostname)
      ? ' PHP said: ' + (raw.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 300) || '(blank page, see the PHP error log)') : '')};
  }
  $('#prog').textContent = r.ok ? 'Added ' + d.title + ' (' + d.passages + ' passages).' : (d.error || 'Upload failed.');
  e.target.value = ''; loadDocs();
};
</script>
</body>
</html>