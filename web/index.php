<?php
declare(strict_types=1);
require __DIR__ . '/lib/layout.php';

$user = require_login_page();
page_header('Dashboard', 'dashboard');
$prev = $_SESSION['prev_login'] ?? null;
?>
<div id="dash" data-can-ack="<?= can($user, 'ack_alerts') ? '1' : '0' ?>">

  <div class="dash-head">
    <div>
      <h1>Live monitoring</h1>
      <p class="muted small">ESP32 + SX1278 (433 MHz) → gateway → PHP/MySQL<?php if ($prev): ?> · your previous login: <?= h($prev) ?><?php endif; ?></p>
    </div>
    <div class="controls">
      <label>Node <select id="nodeSelect" aria-label="Sender node"></select></label>
      <label>History
        <select id="limitSelect" aria-label="Number of readings">
          <option value="50">Last 50</option><option value="200">Last 200</option><option value="1000">Last 1000</option>
        </select>
      </label>
      <a class="btn" id="csvLink" href="api/readings.php?format=csv&amp;limit=1000">⬇ CSV</a>
    </div>
  </div>

  <div class="error-banner hidden" id="errorBanner"></div>
  <div class="alert-strip" id="alertStrip"></div>

  <div class="status-bar">
    <span id="liveBadge" class="badge wait">WAITING</span>
    <span>Node: <b id="nodeName">--</b></span>
    <span>Last packet: <b id="lastSeen">--</b></span>
    <span>Send interval: <b id="interval">--</b></span>
    <span>Packet seq: <b id="seqInfo">--</b></span>
    <span>Rejected API requests: <b id="rejected">--</b></span>
    <span>Updated: <b id="updated">--</b></span>
  </div>

  <div class="cards">
    <div class="card temp" id="card-temperature">
      <h2>🌡 Temperature (BMP280)</h2>
      <div class="value"><span id="tBmp">--</span><small>°C</small></div>
      <div class="sub">DHT11: <span id="tDht">--</span> °C</div>
    </div>
    <div class="card hum" id="card-humidity">
      <h2>💧 Humidity (DHT11)</h2>
      <div class="value"><span id="hum">--</span><small>%</small></div>
      <div class="sub">Relative humidity</div>
    </div>
    <div class="card pres" id="card-pressure">
      <h2>🧭 Pressure (BMP280)</h2>
      <div class="value"><span id="pres">--</span><small>hPa</small></div>
      <div class="sub">Station pressure</div>
    </div>
  </div>

  <div class="cards">
    <div class="card sys" id="card-rssi">
      <h2>📶 Signal (last packet)</h2>
      <div class="value" id="rssiBox"><span id="rssi">--</span><small>dBm</small></div>
      <div class="sub">SNR <span id="snr">--</span> dB · avg RSSI <span id="avgRssi">--</span> dBm · SF<span id="sf">--</span></div>
    </div>
    <div class="card sys" id="card-pdr">
      <h2>📦 Packet delivery ratio</h2>
      <div class="value" id="pdrBox"><span id="pdr">--</span><small>%</small></div>
      <div class="sub"><span id="pdrDetail">--</span></div>
    </div>
    <div class="card sys" id="card-battery">
      <h2>🔋 Sender battery</h2>
      <div class="value" id="vbatBox"><span id="vbat">--</span><small>V</small></div>
      <div class="sub" id="vbatNote">Measured on GPIO35 divider</div>
    </div>
  </div>

  <div class="charts">
    <div class="chart-box">
      <h3>Environment history</h3>
      <div class="toggles" id="envToggles"></div>
      <div class="chart-wrap"><canvas id="envChart"></canvas></div>
    </div>
    <div class="chart-box">
      <h3>Link quality history</h3>
      <div class="toggles" id="linkToggles"></div>
      <div class="chart-wrap"><canvas id="linkChart"></canvas></div>
    </div>
  </div>
</div>
<?php
page_footer(['https://cdn.jsdelivr.net/npm/chart.js@4.4.7/dist/chart.umd.min.js', 'assets/dashboard.js']);
