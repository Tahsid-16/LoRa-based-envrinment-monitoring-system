// Shared behaviour for every logged-in page: theme, alert badge, toast notifications, alert sound.
"use strict";

const App = (() => {
  const csrf = document.querySelector('meta[name="csrf-token"]')?.content || "";
  const POLL_MS = 15000;
  const baseTitle = document.title;
  let soundOn = localStorage.getItem("alertSound") === "on";
  let audioCtx = null;
  const listeners = [];

  // ---------------- theme (stored in a cookie so the server renders the right one, no flash) ----------------
  function setTheme(t) {
    document.documentElement.dataset.theme = t;
    document.cookie = `theme=${t}; path=/; max-age=31536000; SameSite=Lax`;
    window.dispatchEvent(new Event("themechange"));
  }

  // ---------------- requests ----------------
  async function getJson(url) {
    const res = await fetch(url, { cache: "no-store", credentials: "same-origin" });
    if (res.status === 401) { location.href = "login.php?next=" + encodeURIComponent(location.pathname.split("/").pop() || "index.php"); throw new Error("Logged out"); }
    const body = await res.json().catch(() => ({}));
    if (!res.ok) throw new Error(body.error || `HTTP ${res.status}`);
    return body;
  }
  async function postJson(url, data) {
    const res = await fetch(url, {
      method: "POST", credentials: "same-origin",
      headers: { "Content-Type": "application/json", "X-CSRF-Token": csrf },
      body: JSON.stringify(data),
    });
    const body = await res.json().catch(() => ({}));
    if (!res.ok) throw new Error(body.error || `HTTP ${res.status}`);
    return body;
  }

  // ---------------- sound ----------------
  function beep(critical) {
    if (!soundOn) return;
    try {
      audioCtx ??= new AudioContext();
      const pattern = critical ? [880, 660, 880, 660] : [740, 740];
      pattern.forEach((f, i) => {
        const o = audioCtx.createOscillator(), g = audioCtx.createGain();
        o.frequency.value = f; o.type = "square";
        g.gain.value = 0.06;
        o.connect(g); g.connect(audioCtx.destination);
        const t = audioCtx.currentTime + i * 0.22;
        o.start(t); o.stop(t + 0.16);
      });
    } catch { /* audio not available */ }
  }

  // ---------------- toasts ----------------
  function toast(title, text, kind = "warning", ms = 12000) {
    const box = document.getElementById("toasts");
    if (!box) return;
    const el = document.createElement("div");
    el.className = "toast " + kind;
    const body = document.createElement("div");
    body.className = "t-body";
    const b = document.createElement("b"); b.textContent = title;
    body.append(b, document.createTextNode(text));
    const x = document.createElement("button"); x.type = "button"; x.textContent = "✕"; x.title = "Dismiss";
    x.onclick = () => el.remove();
    el.append(body, x);
    box.append(el);
    while (box.children.length > 4) box.firstChild.remove();
    if (ms) setTimeout(() => el.remove(), ms);
  }

  // ---------------- alerts: badge, title, toasts for new ones ----------------
  const seen = new Set(JSON.parse(sessionStorage.getItem("seenAlerts") || "[]"));
  let firstLoad = !sessionStorage.getItem("seenAlerts");

  function handleAlerts(alerts) {
    const badge = document.getElementById("alertBadge");
    const unacked = alerts.filter(a => !a.acknowledged_at);
    if (badge) {
      badge.textContent = alerts.length;
      badge.classList.toggle("hidden", alerts.length === 0);
      badge.classList.toggle("critical", unacked.some(a => a.severity === "critical"));
      badge.title = `${alerts.length} active, ${unacked.length} not acknowledged`;
    }
    document.title = (unacked.length ? `(${unacked.length}) ` : "") + baseTitle;

    const fresh = alerts.filter(a => !seen.has(a.id));
    fresh.forEach(a => seen.add(a.id));
    sessionStorage.setItem("seenAlerts", JSON.stringify([...seen].slice(-300)));
    if (firstLoad) { firstLoad = false; return; }       // don't toast everything that was already open at login
    fresh.forEach(a => toast(a.severity === "critical" ? "⛔ Critical alert" : "⚠ Warning", a.message, a.severity, a.severity === "critical" ? 0 : 12000));
    if (fresh.length) beep(fresh.some(a => a.severity === "critical"));
  }

  async function pollAlerts() {
    try {
      const data = await getJson("api/alerts.php");
      handleAlerts(data.alerts);
      listeners.forEach(fn => fn(data.alerts));
    } catch { /* the dashboard shows connection errors itself */ }
  }

  // Forms with data-confirm="question" ask before submitting (e.g. deleting a user).
  document.addEventListener("submit", e => {
    const q = e.target.dataset?.confirm;
    if (q && !confirm(q)) e.preventDefault();
  });

  document.addEventListener("DOMContentLoaded", () => {
    document.getElementById("themeBtn")?.addEventListener("click", () =>
      setTheme(document.documentElement.dataset.theme === "light" ? "dark" : "light"));
    const sb = document.getElementById("soundBtn");
    if (sb) {
      const paint = () => { sb.textContent = soundOn ? "🔔" : "🔕"; sb.title = soundOn ? "Alert sound is ON" : "Alert sound is OFF"; };
      paint();
      sb.addEventListener("click", () => {
        soundOn = !soundOn;
        localStorage.setItem("alertSound", soundOn ? "on" : "off");
        paint();
        if (soundOn) beep(false);       // also unlocks audio in the browser
      });
    }
    // Pages without their own refresh loop (everything except the dashboard) poll here.
    if (document.getElementById("alertBadge") && !window.OWN_POLLING) {
      pollAlerts();
      setInterval(pollAlerts, POLL_MS);
    }
  });

  return { csrf, getJson, postJson, toast, handleAlerts, onAlerts: fn => listeners.push(fn) };
})();
