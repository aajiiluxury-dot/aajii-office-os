/* AAJII Office OS — WordPress adapter.
   Gives the app a small Firestore-style database that is stored in WordPress (wp_aajii_docs table)
   and refreshed every few seconds. Login is the normal WordPress login. */
window.FB_MODE = true;
(function () {
  const W = window.AAJII_WP || {};
  const cache = {};            // { collection: { id: data } }
  const subs = {};             // { collection: [callback] }
  let lastSeen = 0, reloading = false;

  const genId = () => { const a = "abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789"; let s = ""; const r = crypto.getRandomValues(new Uint8Array(20)); for (const b of r) s += a[b % 62]; return s; };
  const emit = c => { const list = Object.entries(cache[c] || {}).map(([id, v]) => ({ id, data: () => v })); (subs[c] || []).forEach(fn => { try { fn({ docs: list }); } catch (e) { console.warn(e); } }); };

  async function api(path, opts = {}) {
    const r = await fetch(W.rest + path, { credentials: "same-origin", ...opts, headers: { "X-WP-Nonce": W.nonce, "Content-Type": "application/json", ...(opts.headers || {}) } });
    if ((r.status === 401 || r.status === 403) && !reloading) {
      const j = await r.json().catch(() => ({}));
      if (j.code === "rest_cookie_invalid_nonce" || r.status === 401) { reloading = true; location.reload(); throw new Error("session"); }
      const err = new Error(j.message || "Not allowed"); err.code = j.code; throw err;
    }
    const j = await r.json().catch(() => ({}));
    if (!r.ok) { const err = new Error(j.message || ("Error " + r.status)); err.code = j.code; throw err; }
    return j;
  }

  async function sync() {
    const since = Math.max(0, lastSeen - 5000); // small overlap so no write is missed
    const res = await api("sync?since=" + since);
    const changed = new Set();
    for (const d of res.docs) {
      cache[d.c] = cache[d.c] || {};
      if (d.x) { if (d.c in cache && d.id in cache[d.c]) { delete cache[d.c][d.id]; changed.add(d.c); } }
      else { const before = JSON.stringify(cache[d.c][d.id]); const after = JSON.stringify(d.d); if (before !== after) { cache[d.c][d.id] = d.d; changed.add(d.c); } }
      if (d.u > lastSeen) lastSeen = d.u;
    }
    changed.forEach(emit);
  }

  let queue = Promise.resolve();
  function write(op) {
    // apply on screen at once, then save in order
    const c = op.c; cache[c] = cache[c] || {};
    if (op.op === "delete") delete cache[c][op.id];
    else if (op.op === "set") cache[c][op.id] = JSON.parse(JSON.stringify(op.data));
    else cache[c][op.id] = { ...(cache[c][op.id] || {}), ...JSON.parse(JSON.stringify(op.data)) };
    emit(c);
    const p = queue.then(() => api("write", { method: "POST", body: JSON.stringify({ ops: [op] }) }))
      .catch(e => { if (e.message !== "session") { showToast("Not saved: " + (e.message || "network problem")); resync(); } throw e; });
    queue = p.catch(() => {});
    return p;
  }
  function resync() { lastSeen = 0; Object.keys(cache).forEach(k => { cache[k] = {}; }); sync().then(() => Object.keys(cache).forEach(emit)).catch(() => {}); }
  function showToast(t) { try { toast(t); } catch (e) { console.warn(t); } }

  const db = {
    collection(c) {
      return {
        onSnapshot(cb) { (subs[c] = subs[c] || []).push(cb); setTimeout(() => emit(c), 0); return () => { subs[c] = subs[c].filter(f => f !== cb); }; },
        async add(v) { const id = genId(); await write({ op: "set", c, id, data: v }); return { id }; },
        doc(id) {
          return {
            set: (v, o) => write({ op: o && o.merge ? "update" : "set", c, id, data: v }),
            update: v => write({ op: "update", c, id, data: v }),
            delete: () => write({ op: "delete", c, id }),
            async get() { const v = (cache[c] || {})[id]; return { exists: !!v, data: () => v }; }
          };
        }
      };
    }
  };

  window.aajiiApi = api;
  window.aajiiUpload = (file, onProgress) => new Promise((res, rej) => {
    const fd = new FormData(); fd.append("file", file, file.name);
    const x = new XMLHttpRequest(); x.open("POST", W.rest + "upload"); x.setRequestHeader("X-WP-Nonce", W.nonce); x.withCredentials = true;
    x.upload.onprogress = e => { if (e.lengthComputable && onProgress) onProgress(Math.round(e.loaded / e.total * 100)); };
    x.onload = () => { let j = {}; try { j = JSON.parse(x.responseText); } catch (_) {} if (x.status >= 200 && x.status < 300) res(j); else rej(new Error(j.message || ("Upload failed (" + x.status + ")"))); };
    x.onerror = () => rej(new Error("Upload failed — check the internet"));
    x.send(fd);
  });
  window.aajiiSyncNow = () => sync().catch(() => {});
  // logout + small parts of the Firebase API the app calls
  const logout = () => { location.href = W.logout; return new Promise(() => {}); };
  window.firebase = { auth: () => ({ signOut: logout }) };

  function notLinked(msg) {
    document.getElementById("root").innerHTML = `<div class="login"><div class="login-card"><h2>Account not active</h2><p class="muted">${msg}</p><button class="btn" id="wpOut">Log out</button></div></div>`;
    document.getElementById("wpOut").onclick = logout;
  }

  window.fbBoot = async () => {
    try {
      const me = await api("me");
      if (!me.staffId) { notLinked(W.admin ? "Your WordPress account is not linked to a team member yet. Make sure the team list has one person with the Founder role, then reload." : "Your login works, but it isn't linked to an active team member. Ask the founder to check you in Settings → Staff."); return null; }
      await sync();
      setInterval(() => { if (!document.hidden) sync().catch(() => {}); }, W.poll || 15000);
      document.addEventListener("visibilitychange", () => { if (!document.hidden) sync().catch(() => {}); });
      return { db, staffId: me.staffId };
    } catch (e) {
      if (e.message === "session") return null;
      notLinked(e.code === "rest_forbidden" ? "Your account is not active in the Office OS. Ask the founder." : "Couldn't reach the office database. Check the internet and reload.");
      return null;
    }
  };

  // founder creates a login from Settings → Staff (username = 10-digit number)
  window.fbCreateUser = async (phone, pw) => (await api("user", { method: "POST", body: JSON.stringify({ phone, password: pw, name: (document.getElementById("st-name") || {}).value || "" }) })).uid;
  window.fbResetUser = (uid, phone, pw) => api("reset", { method: "POST", body: JSON.stringify({ uid, phone, password: pw || "" }) });
  window.fbLinkUser = (uid, data) => api("link", { method: "POST", body: JSON.stringify({ uid, staffId: data.staffId }) });
  window.fbChangePassword = async (oldPw, newPw) => { await api("password", { method: "POST", body: JSON.stringify({ old: oldPw, new: newPw }) }); setTimeout(() => location.reload(), 1200); };
})();
