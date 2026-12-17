// Dashboard: live cards, alert strip and charts. Needs app.js and Chart.js (both loaded before this file).
"use strict";
window.OWN_POLLING = true;   // this page refreshes alerts together with the stats (app.js skips its own polling)

const REFRESH_MS = 5000;
const STALE_FACTOR = 3;          // "stale" after missing about 3 packets
const $ = id => document.getElementById(id);
const fmt = (v, d) => (v === null || v === undefined || Number.isNaN(v)) ? "--" : Number(v).toFixed(d);
const canAck = $("dash").dataset.canAck === "1";

// ---------------- charts ----------------
function cssVar(name) { return getComputedStyle(document.documentElement).getPropertyValue(name).trim(); }
function axis(position, title) {
  return { position, display: true, title: { display: true, text: title, color: cssVar("--muted") },
           ticks: { color: cssVar("--muted") }, grid: { color: cssVar("--grid"), drawOnChartArea: position === "left" } };
}
function series(label, color, yAxisID, hidden = false) {
  return { label, data: [], borderColor: color, backgroundColor: color + "33", yAxisID, hidden,
           tension: 0.3, pointRadius: 2, borderWidth: 2 };
}
function makeChart(canvas, datasets, scales) {
  return new Chart(canvas, {
    type: "line",
    data: { labels: [], datasets },
    options: {
      responsive: true, maintainAspectRatio: false, animation: false,
      interaction: { mode: "index", intersect: false },
      plugins: { legend: { display: false } },
      scales: { x: { ticks: { color: cssVar("--muted"), maxTicksLimit: 8 }, grid: { color: cssVar("--grid") } }, ...scales },
    },
  });
}

const envChart = makeChart($("envChart"), [
  series("Temp BMP280 (°C)", "#ef4444", "yT"),
  series("Temp DHT11 (°C)", "#f97316", "yT", true),
  series("Humidity (%)", "#10b981", "yH"),
  series("Pressure (hPa)", "#3b82f6", "yP"),
], { yT: axis("left", "°C"), yH: axis("right", "% RH"), yP: axis("right", "hPa") });

const linkChart = makeChart($("linkChart"), [
  series("RSSI (dBm)", "#a855f7", "yR"),
  series("SNR (dB)", "#eab308", "yS"),
], { yR: axis("left", "RSSI dBm"), yS: axis("right", "SNR dB") });

window.addEventListener("themechange", () => {
  for (const ch of [envChart, linkChart]) {
    for (const ax of Object.values(ch.options.scales)) {
      ax.ticks.color = cssVar("--muted");
      ax.grid.color = cssVar("--grid");
      if (ax.title) ax.title.color = cssVar("--muted");
    }
    ch.update("none");
  }
});

// Toggle switches: hide a series and its axis (pressure has its own scale so it doesn't flatten the others)
function buildToggles(container, chart) {
  chart.data.datasets.forEach((ds, i) => {
    const label = document.createElement("label");
    label.className = "switch";
    const input = document.createElement("input");
    input.type = "checkbox";
    input.checked = !ds.hidden;
    input.style.setProperty("--c", ds.borderColor);
    input.onchange = () => {
      chart.setDatasetVisibility(i, input.checked);
      const axisId = ds.yAxisID;
      chart.options.scales[axisId].display = chart.data.datasets.some((d, j) => d.yAxisID === axisId && chart.isDatasetVisible(j));
      chart.update("none");
    };
    label.append(input, document.createTextNode(ds.label));
    container.append(label);
  });
}
buildToggles($("envToggles"), envChart);
buildToggles($("linkToggles"), linkChart);

// ---------------- state ----------------
let selectedNode = localStorage.getItem("node") || "";
$("limitSelect").value = localStorage.getItem("limit") || "50";
$("nodeSelect").onchange = e => { selectedNode = e.target.value; localStorage.setItem("node", selectedNode); refresh(); };
$("limitSelect").onchange = e => { localStorage.setItem("limit", e.target.value); refresh(); };

function quality(el, cls) { el.classList.remove("good", "fair", "poor"); if (cls) el.classList.add(cls); }
function ago(s) {
  if (s === null || s === undefined) return "--";
  if (s < 60) return `${s} s ago`;
  if (s < 3600) return `${Math.floor(s / 60)} min ago`;
  return `${(s / 3600).toFixed(1)} h ago`;
}

function updateNodes(nodes) {
  const sel = $("nodeSelect");
  const ids = nodes.map(n => n.node_id);
  if (!ids.includes(selectedNode)) selectedNode = ids[0] || "";
  const want = nodes.map(n => `${n.node_id}|${n.name}`).join();
  if (sel.dataset.sig !== want) {
    sel.replaceChildren(...nodes.map(n => new Option(n.name === n.node_id ? n.node_id : `${n.name} (${n.node_id})`, n.node_id)));
    sel.dataset.sig = want;
  }
  sel.value = selectedNode;
}

// ---------------- alerts strip ----------------
function renderAlerts(alerts) {
  const strip = $("alertStrip");
  strip.replaceChildren();
  for (const a of alerts.slice(0, 6)) {
    const row = document.createElement("div");
    row.className = `alert-item ${a.severity}` + (a.acknowledged_at ? " acked" : "");
    const pill = document.createElement("span");
    pill.className = `pill ${a.severity}`;
    pill.textContent = a.severity;
    const msg = document.createElement("span");
    msg.className = "msg";
    msg.textContent = a.message;
    const when = document.createElement("span");
    when.className = "when";
    when.textContent = `since ${a.started_at.slice(5, 16)}` + (a.acknowledged_by ? ` · seen by ${a.acknowledged_by}` : "");
    row.append(pill, msg, when);
    if (canAck && !a.acknowledged_at) {
      const btn = document.createElement("button");
      btn.type = "button";
      btn.className = "btn small";
      btn.textContent = "Acknowledge";
      btn.onclick = async () => {
        btn.disabled = true;
        try { await App.postJson("api/alerts.php", { action: "ack", id: a.id }); refresh(); }
        catch (e) { App.toast("Could not acknowledge", e.message, "critical"); btn.disabled = false; }
      };
      row.append(btn);
    }
    strip.append(row);
  }
  if (alerts.length > 6) {
    const more = document.createElement("a");
    more.href = "alerts.php";
    more.textContent = `+ ${alerts.length - 6} more active alerts →`;
    strip.append(more);
  }

  // Outline the cards of the selected node that have an active alert.
  const metricCard = { temperature: "card-temperature", humidity: "card-humidity", pressure: "card-pressure",
                       rssi: "card-rssi", snr: "card-rssi", pdr: "card-pdr", battery: "card-battery" };
  document.querySelectorAll(".card.alarm").forEach(c => c.classList.remove("alarm"));
  for (const a of alerts) {
    if (a.node_id !== selectedNode) continue;
    const id = metricCard[a.metric];
    if (id) $(id).classList.add("alarm");
  }
}

// ---------------- status + cards ----------------
function updateStatus(stats) {
  $("rejected").textContent = stats.rejected_requests;
  const n = stats.nodes.find(x => x.node_id === selectedNode);
  const badge = $("liveBadge");
  if (!n) {
    badge.className = "badge wait"; badge.textContent = "NO DATA";
    $("nodeName").textContent = "no sender has reported yet";
    return;
  }
  const limit = Math.max(30, (n.interval_s || 10) * STALE_FACTOR);
  const stale = n.seconds_since_last > limit;
  badge.className = "badge " + (stale ? "stale" : "ok");
  badge.textContent = stale ? "STALE" : "LIVE";
  badge.title = stale ? `No packet for more than ${limit} s` : "";
  $("nodeName").textContent = n.name + (n.location ? ` · ${n.location}` : "");
  $("lastSeen").textContent = `${n.last.reg_date} (${ago(n.seconds_since_last)})`;
  $("interval").textContent = n.interval_s ? `${n.interval_s} s` : "--";
  $("seqInfo").textContent = `boot ${n.last.boot_id} · #${n.last.seq}`;

  const l = n.last;
  $("tBmp").textContent = fmt(l.t_bmp, 1);
  $("tDht").textContent = fmt(l.t_dht, 1);
  $("hum").textContent = fmt(l.humidity, 1);
  $("pres").textContent = fmt(l.pressure, 1);

  $("rssi").textContent = fmt(l.rssi, 0);
  $("snr").textContent = fmt(l.snr, 1);
  $("avgRssi").textContent = fmt(n.avg_rssi, 1);
  $("sf").textContent = l.sf ?? "--";
  quality($("rssiBox"), l.rssi === null ? null : l.rssi > -90 ? "good" : l.rssi > -110 ? "fair" : "poor");

  $("pdr").textContent = fmt(n.pdr, 1);
  $("pdrDetail").textContent = `${n.received} of ${n.expected} packets received (${n.lost} lost) in the last ${n.window} readings`;
  quality($("pdrBox"), n.pdr === null ? null : n.pdr >= 95 ? "good" : n.pdr >= 80 ? "fair" : "poor");

  $("vbat").textContent = l.vbat_mv === null ? "--" : (l.vbat_mv / 1000).toFixed(2);
  $("vbatNote").textContent = l.vbat_mv === null ? "Not measured (no divider on GPIO35)" : "Measured on GPIO35 divider";
  quality($("vbatBox"), l.vbat_mv === null ? null : l.vbat_mv > 3600 ? "good" : l.vbat_mv > 3400 ? "fair" : "poor");
}

function updateCharts(rows) {
  const multiDay = rows.length > 1 && rows[0].reg_date.slice(0, 10) !== rows[rows.length - 1].reg_date.slice(0, 10);
  const labels = rows.map(r => multiDay ? r.reg_date.slice(5, 16) : r.reg_date.slice(11, 19));
  const cols = [["t_bmp", "t_dht", "humidity", "pressure"], ["rssi", "snr"]];
  [envChart, linkChart].forEach((ch, c) => {
    ch.data.labels = labels;
    cols[c].forEach((key, i) => ch.data.datasets[i].data = rows.map(r => r[key]));
    ch.update("none");
  });
}

async function refresh() {
  try {
    const stats = await App.getJson("api/stats.php");
    updateNodes(stats.nodes);
    updateStatus(stats);
    App.handleAlerts(stats.alerts);
    renderAlerts(stats.alerts);
    const q = `node=${encodeURIComponent(selectedNode)}&limit=${$("limitSelect").value}`;
    $("csvLink").href = `api/readings.php?format=csv&${q}`;
    if (selectedNode) {
      const data = await App.getJson(`api/readings.php?${q}`);
      updateCharts(data.readings);
    }
    $("updated").textContent = new Date().toLocaleTimeString();
    $("errorBanner").classList.add("hidden");
  } catch (err) {
    $("errorBanner").textContent = `⚠ Cannot load data from the server: ${err.message}`;
    $("errorBanner").classList.remove("hidden");
    $("liveBadge").className = "badge stale";
    $("liveBadge").textContent = "OFFLINE";
  }
}

refresh();
setInterval(refresh, REFRESH_MS);
