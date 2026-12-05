#!/usr/bin/env python3
"""Build php/index.php from index.html (the app) + tools/server.php (the PHP server).

The standalone index.html stays the single source for the UI and browser-side logic.
This script swaps its localStorage Store and local API for a server bridge, then wraps
the page in the PHP front controller.  Run from the repo root:  python3 tools/build_php.py
"""
import pathlib, re, sys

ROOT = pathlib.Path(__file__).resolve().parent.parent
html = (ROOT / 'index.html').read_text(encoding='utf-8')
server = (ROOT / 'tools' / 'server.php').read_text(encoding='utf-8')

BRIDGE_STORE = r"""/* ---- Server bridge (PHP build): persistence, auth and users live on the server ---- */
window.SERVER_MODE = true;
const CSRF = '__CSRF__';
async function srv(action, payload = {}, file){
  const opt = {method: 'POST', headers: {'X-CSRF': CSRF}, credentials: 'same-origin'};
  if(file){ const fd = new FormData(); fd.append('file', file); fd.append('payload', JSON.stringify(payload)); opt.body = fd; }
  else { opt.headers['Content-Type'] = 'application/json'; opt.body = JSON.stringify(payload); }
  const res = await fetch('?action=' + encodeURIComponent(action), opt);
  let j; try { j = await res.json(); } catch(e){ j = {error: 'Server error (HTTP ' + res.status + ')'}; }
  if(!res.ok || j.error){ const e = new Error(j.error || ('HTTP ' + res.status)); e.status = res.status; throw e; }
  return j;
}
const Store = {
  data: null, ver: 0, demo: true, mem: false,
  async load(){ this.apply(await srv('state.load')); },
  apply(s){
    this.demo = !!s.demo; this.ver = s.version || 0;
    this.data = {version: 1, users: s.users || [], currentUserId: s.me ? s.me.id : null, currentProjectId: s.project ? s.project.id : null,
      projects: (s.projects || []).map(x => (s.project && x.id === s.project.id) ? s.project : {id: x.id, name: x.name, _stub: true})};
    if(!this.data.projects.length) this.data.projects = [blankProject('—')];
  },
  save(){ /* persistence happens in API.call */ }
};
"""

BRIDGE_API = r"""const SERVER_ACTIONS = new Set(['auth.login','auth.logout','users.save','users.delete','projects.create','projects.select','projects.delete','data.import','data.reset']);
const API = {
  async call(action, payload = {}){
    if(SERVER_ACTIONS.has(action)){ const r = await srv(action, payload); if(r.state) Store.apply(r.state); return r.result; }
    const h = Handlers[action]; if(!h) throw new Error('Unknown action ' + action);
    const p = P(), idx = D().projects.indexOf(p), snap = JSON.stringify(p);
    const restore = () => { D().projects[idx] = JSON.parse(snap); };
    let result;
    try { result = h(payload); } catch(e){ restore(); throw e; }
    try {
      const r = await srv('project.save', {action, actionPayload: action === 'reqs.update' ? payload : {}, projectId: P().id, baseVersion: Store.ver, project: P()});
      Store.ver = r.version; if(r.project) D().projects[idx] = r.project;
    } catch(e){
      restore();
      if(e.status === 409){ await Store.load(); render(); throw new Error('Someone else just changed this proposal. The latest version is loaded — please repeat your change.'); }
      if(e.status === 401 || e.status === 419){ await Store.load().catch(() => {}); render(); }
      throw e;
    }
    return result;
  }
};
"""

BRIDGE_LOGIN = r"""function loginView(){
  const head = `<div class="brand">${LOGO}Proposal Workbench <small>Proposal management</small></div><h1>Sign in</h1>`;
  if(Store.demo) return `<div class="authwrap"><div class="login">${head}<p class="sub">Demo mode: pick a user, no password needed. Set DEMO_MODE to false in index.php to require sign-in.</p>
    ${D().users.map(u => `<div class="u" onclick="act('auth.login',{userId:'${u.id}'})"><div><b>${esc(u.name)}</b><div class="small muted">${esc(u.email)}</div></div><span class="chip">${esc(u.role)}</span></div>`).join('')}</div></div>`;
  return `<div class="authwrap"><div class="login">${head}
    <form onsubmit="event.preventDefault();act('auth.login',{email:this.email.value,password:this.password.value})">
    <label class="f">User name or e-mail</label><input name="email" type="email" autocomplete="username" required>
    <label class="f">Password</label><input name="password" type="password" autocomplete="current-password" required>
    <button class="btn pri big" style="margin-top:14px;width:100%">Sign in</button></form></div></div>`;
}
"""

BOOT = r"""(async () => {
  try { await Store.load(); }
  catch(e){ $('#root').innerHTML = `<div class="login"><h1>Can't reach the server</h1><p class="sub">${esc(e.message)}</p></div>`; return; }
  render();
})();
</script>"""

def swap(src, start, end, new, keep_end=True):
    i = src.find(start); j = src.find(end, i)
    if i < 0 or j < 0: sys.exit(f'build_php: marker not found: {start[:40]!r} … {end[:40]!r}')
    return src[:i] + new + (src[j:] if keep_end else src[j + len(end):])

out = html
out = swap(out, "const KEY = 'proposal_workbench_poc_v1';", "function blankProject(", BRIDGE_STORE)
out = swap(out, "const API = {", "async function act(", BRIDGE_API)
out = swap(out, "function loginView(){", "function newProject(){", BRIDGE_LOGIN)
out = swap(out, "Store.load(); render();\n</script>", "</script>", BOOT, keep_end=False)
out = out.replace('<title>Proposal Workbench — POC</title>', '<title>Proposal Workbench</title>')
if '\nHTML;' in out: sys.exit('build_php: HTML contains the heredoc terminator')

php = server.rstrip() + "\n\n/* ---------------- App (generated from index.html) ---------------- */\n$HTML = <<<'HTML'\n" + out + "\nHTML;\n\nmain($HTML);\n"
(ROOT / 'php').mkdir(exist_ok=True)
(ROOT / 'php' / 'index.php').write_text(php, encoding='utf-8')
print(f'php/index.php written ({len(php)//1024} KB)')
