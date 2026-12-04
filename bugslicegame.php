<?php
/**
 * BUG SLICE — Single-File Game + Built-In Uncensored Web Image Search (No API Key Needed)
 *
 * Just upload this file to https://525a.lt/game.php (any filename) and open it.
 */

// ============================================================================
// HELPER: Server-side cURL GET
// ============================================================================
function http_get_raw($url, $headers = [], $cookie = '') {
    $ch = curl_init($url);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 4,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_ENCODING       => '',
        CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
    ];
    if (!empty($headers)) {
        $opts[CURLOPT_HTTPHEADER] = $headers;
    }
    if ($cookie !== '') {
        $opts[CURLOPT_COOKIE] = $cookie;
    }
    curl_setopt_array($ch, $opts);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $type = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    curl_close($ch);
    return [$code, $body, $type];
}

// ============================================================================
// SEARCH ENGINES (All SafeSearch OFF, no API keys required)
// ============================================================================
function search_bing_images($query) {
    $url = 'https://www.bing.com/images/async?q=' . urlencode($query)
         . '&first=1&count=60&adlt=off&qft=+filterui:imagesize-large';
    $headers = [
        'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
        'Accept-Language: en-US,en;q=0.9',
        'Referer: https://www.bing.com/images/search?q=' . urlencode($query),
    ];
    $cookie = 'SRCHHPGUSR=ADLT=OFF&NRSLT=50; _EDGE_S=F=1';
    list($code, $html) = http_get_raw($url, $headers, $cookie);
    if ($code !== 200 || !$html) return [];

    $urls = [];
    $seen = [];
    if (preg_match_all('/murl&quot;:&quot;(https?:\/\/[^&]+?)&quot;/i', $html, $matches)) {
        foreach ($matches[1] as $raw) {
            $clean = html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if (!isset($seen[$clean]) && stripos($clean, '.svg') === false) {
                $seen[$clean] = true;
                $urls[] = $clean;
            }
        }
    }
    return $urls;
}

function search_google_images($query) {
    $url = 'https://www.google.com/search?q=' . urlencode($query)
         . '&tbm=isch&safe=off&hl=en&gl=us&igu=1';
    $headers = [
        'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
        'Accept-Language: en-US,en;q=0.9',
    ];
    $cookie = 'CONSENT=PENDING+987; SOCS=CAESHAgBEhJnd3NfMjAyMzA4MTAtMF9SQzIaAmVuIAEaBgiAo_CmBg';
    list($code, $html) = http_get_raw($url, $headers, $cookie);
    if ($code !== 200 || !$html) return [];

    $urls = [];
    $seen = [];
    $blocked = ['gstatic.com', 'google.com', 'googleusercontent.com', 'ggpht.com'];
    if (preg_match_all('/\["(https?:\/\/[^"\\\\]+)",\s*(\d+),\s*(\d+)\]/', $html, $matches, PREG_SET_ORDER)) {
        foreach ($matches as $m) {
            $h = (int)$m[2];
            $w = (int)$m[3];
            if ($h < 200 || $w < 200) continue;
            $clean = stripcslashes($m[1]);
            $lower = strtolower($clean);
            if (strpos($lower, '.svg') !== false) continue;
            $skip = false;
            foreach ($blocked as $b) {
                if (strpos($lower, $b) !== false) { $skip = true; break; }
            }
            if ($skip || isset($seen[$clean])) continue;
            $seen[$clean] = true;
            $urls[] = $clean;
        }
    }
    return $urls;
}

function search_ddg_images($query) {
    $tokenUrl = 'https://duckduckgo.com/?q=' . urlencode($query) . '&iax=images&ia=images&kp=-2';
    list($code, $html) = http_get_raw($tokenUrl, ['Accept-Language: en-US,en;q=0.9']);
    if ($code !== 200 || !$html) return [];

    $vqd = '';
    if (preg_match('/vqd=["\']?([0-9a-zA-Z_-]+)["\']?/', $html, $m)) {
        $vqd = $m[1];
    }
    if ($vqd === '') return [];

    $apiUrl = 'https://duckduckgo.com/i.js?l=us-en&o=json&q=' . urlencode($query)
            . '&vqd=' . urlencode($vqd) . '&f=,,,&p=-2';
    $headers = [
        'Accept: application/json, text/javascript, */*; q=0.01',
        'Referer: https://duckduckgo.com/',
        'X-Requested-With: XMLHttpRequest',
    ];
    list($code2, $jsonStr) = http_get_raw($apiUrl, $headers);
    if ($code2 !== 200 || !$jsonStr) return [];

    $data = json_decode($jsonStr, true);
    $urls = [];
    $seen = [];
    foreach ($data['results'] ?? [] as $item) {
        $img = $item['image'] ?? '';
        if ($img && !isset($seen[$img]) && stripos($img, '.svg') === false) {
            $seen[$img] = true;
            $urls[] = $img;
        }
    }
    return $urls;
}

// ============================================================================
// ROUTE 1: IMAGE PROXY (?proxy=...) — Bypasses CORS / hotlink blocks for canvas
// ============================================================================
if (isset($_GET['proxy'])) {
    $url = trim((string)$_GET['proxy']);
    $parts = parse_url($url);

    if (!$parts || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) || empty($parts['host'])) {
        http_response_code(400);
        exit('Invalid URL');
    }

    // SSRF protection: block private / localhost / reserved IP ranges
    $ip = gethostbyname($parts['host']);
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
        http_response_code(403);
        exit('Blocked host');
    }

    $referer = $parts['scheme'] . '://' . $parts['host'] . '/';
    list($code, $data, $type) = http_get_raw($url, [
        'Accept: image/avif,image/webp,image/apng,image/*,*/*;q=0.8',
        'Referer: ' . $referer,
    ]);

    if ($code !== 200 || $data === false || strlen($data) < 512) {
        http_response_code(502);
        exit('Image fetch failed');
    }

    $mime = strtolower(trim(explode(';', $type)[0]));
    if (strpos($mime, 'image/') !== 0 || strpos($mime, 'svg') !== false) {
        http_response_code(400);
        exit('Not a raster image');
    }

    header('Content-Type: ' . $mime);
    header('Cache-Control: public, max-age=86400');
    header('X-Content-Type-Options: nosniff');
    echo $data;
    exit;
}

// ============================================================================
// ROUTE 2: UNCENSORED IMAGE SEARCH (?q=...)
// ============================================================================
if (isset($_GET['q'])) {
    header('Content-Type: application/json; charset=utf-8');

    $q = trim((string)$_GET['q']);
    if ($q === '') {
        http_response_code(400);
        echo json_encode(['error' => 'Missing search query']);
        exit;
    }

    // 1. Try Google Images (safe=off)
    $urls = search_google_images($q);
    $source = 'Google';

    // 2. Fallback to Bing Images (adlt=off) if Google blocked/empty
    if (count($urls) < 6) {
        $bing = search_bing_images($q);
        if (count($bing) > count($urls)) {
            $urls = $bing;
            $source = 'Bing';
        }
    }

    // 3. Fallback to DuckDuckGo Images (p=-2)
    if (count($urls) < 4) {
        $ddg = search_ddg_images($q);
        if (count($ddg) > count($urls)) {
            $urls = $ddg;
            $source = 'DuckDuckGo';
        }
    }

    if (empty($urls)) {
        http_response_code(404);
        echo json_encode(['error' => 'No images found for "' . $q . '"']);
        exit;
    }

    shuffle($urls);
    echo json_encode(['images' => $urls, 'count' => count($urls), 'source' => $source]);
    exit;
}

// ============================================================================
// ROUTE 3: SERVE THE BUG SLICE GAME
// ============================================================================
header('Content-Type: text/html; charset=utf-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no" />
<meta name="referrer" content="no-referrer" />
<title>BUG SLICE</title>
<style>
  * {
    box-sizing: border-box;
    user-select: none;
    -webkit-user-select: none;
    -webkit-tap-highlight-color: transparent;
  }

  html, body {
    margin: 0;
    padding: 0;
    width: 100%;
    height: 100dvh;
    background: #080c14;
    color: #f1f5f9;
    font-family: system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
    overflow: hidden;
    overscroll-behavior: none;
    display: flex;
    flex-direction: column;
  }

  header {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 6px 10px;
    padding: 7px 10px;
    background: #0f172a;
    border-bottom: 1px solid #1e293b;
    flex-shrink: 0;
    z-index: 20;
  }

  .brand {
    font-weight: 900;
    letter-spacing: 0.06em;
    font-size: 15px;
    background: linear-gradient(90deg, #38bdf8, #a855f7);
    -webkit-background-clip: text;
    -webkit-text-fill-color: transparent;
  }

  .search-form {
    display: flex;
    align-items: center;
    gap: 5px;
    flex: 1 1 210px;
    max-width: 440px;
  }

  .search-form input {
    flex: 1;
    min-width: 90px;
    height: 32px;
    padding: 0 10px;
    border-radius: 8px;
    border: 1px solid #334155;
    background: #020617;
    color: #f8fafc;
    font-size: 13px;
    outline: none;
    user-select: text;
    -webkit-user-select: text;
  }

  .search-form input:focus { border-color: #38bdf8; }

  .btn {
    height: 32px;
    padding: 0 10px;
    border-radius: 8px;
    border: 1px solid #334155;
    background: #1e293b;
    color: #e2e8f0;
    font-size: 12px;
    font-weight: 700;
    cursor: pointer;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 4px;
    white-space: nowrap;
    transition: background 0.12s, transform 0.08s;
  }

  .btn:hover { background: #334155; }
  .btn:active { transform: scale(0.96); }
  .btn-primary { background: #0284c7; border-color: #38bdf8; color: #fff; }
  .btn-primary:hover { background: #0369a1; }

  .controls-group { display: flex; align-items: center; gap: 5px; }

  .hud {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    padding: 5px 12px;
    background: #0b1120;
    border-bottom: 1px solid #1e293b;
    font-size: 12px;
    font-weight: 700;
    flex-shrink: 0;
  }

  .hud-group { display: flex; align-items: center; gap: 12px; }

  .hud-item span {
    color: #94a3b8;
    font-weight: 600;
    margin-right: 4px;
    font-size: 11px;
    text-transform: uppercase;
  }

  .hud-val { color: #f8fafc; font-variant-numeric: tabular-nums; }
  .hud-pct { color: #38bdf8; }
  .hud-lives { color: #fb7185; letter-spacing: 2px; }

  .progress-wrap {
    flex: 1;
    max-width: 180px;
    height: 8px;
    background: #1e293b;
    border-radius: 999px;
    overflow: hidden;
    position: relative;
  }

  .progress-bar {
    height: 100%;
    width: 0%;
    background: linear-gradient(90deg, #06b6d4, #22c55e);
    transition: width 0.15s ease;
  }

  .progress-target {
    position: absolute;
    left: 75%;
    top: 0;
    bottom: 0;
    width: 2px;
    background: #facc15;
  }

  .stage {
    flex: 1;
    min-height: 0;
    position: relative;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 8px;
    touch-action: none;
    overflow: hidden;
  }

  .canvas-frame {
    position: relative;
    max-width: 100%;
    max-height: 100%;
    aspect-ratio: 3 / 2;
    width: min(100%, calc((100dvh - 115px) * 1.5));
    border-radius: 10px;
    overflow: hidden;
    box-shadow: 0 0 0 2px #1e293b, 0 18px 40px rgba(0, 0, 0, 0.65);
    background: #020617;
  }

  canvas {
    display: block;
    width: 100%;
    height: 100%;
    touch-action: none;
  }

  .status-toast {
    position: absolute;
    top: 10px;
    left: 50%;
    transform: translateX(-50%);
    background: rgba(15, 23, 42, 0.92);
    border: 1px solid #334155;
    color: #e2e8f0;
    padding: 5px 12px;
    border-radius: 999px;
    font-size: 12px;
    font-weight: 600;
    pointer-events: none;
    opacity: 0;
    transition: opacity 0.2s;
    z-index: 15;
    max-width: 90%;
    text-align: center;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
  }
  .status-toast.show { opacity: 1; }
  .status-toast.err { border-color: #f43f5e; color: #fda4af; }

  .overlay {
    position: absolute;
    inset: 0;
    background: rgba(2, 6, 23, 0.72);
    backdrop-filter: blur(4px);
    display: none;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    text-align: center;
    padding: 20px;
    z-index: 10;
  }
  .overlay.show { display: flex; }
  .overlay.clear-bg {
    background: linear-gradient(180deg, rgba(2,6,23,0.12) 0%, rgba(2,6,23,0.78) 100%);
    backdrop-filter: none;
    justify-content: flex-end;
    padding-bottom: 24px;
  }

  .overlay h2 {
    margin: 0 0 6px;
    font-size: clamp(22px, 5vw, 34px);
    font-weight: 900;
    letter-spacing: 0.04em;
    text-shadow: 0 2px 12px rgba(0, 0, 0, 0.85);
  }
  .overlay p {
    margin: 0 0 14px;
    color: #cbd5e1;
    font-size: 13px;
    max-width: 360px;
    text-shadow: 0 1px 6px rgba(0, 0, 0, 0.85);
  }
  .overlay .btn-big { height: 40px; padding: 0 22px; font-size: 14px; border-radius: 10px; }

  .swipe-hint {
    position: absolute;
    bottom: 8px;
    right: 10px;
    font-size: 11px;
    color: rgba(148, 163, 184, 0.7);
    pointer-events: none;
  }

  @media (max-width: 640px) {
    header { padding: 6px 8px; }
    .hud { padding: 4px 8px; font-size: 11px; }
    .hud-group { gap: 8px; }
    .progress-wrap { max-width: 90px; }
    .canvas-frame { width: min(100%, calc((100dvh - 135px) * 1.5)); }
  }
</style>
</head>
<body>

<header>
  <div class="brand">BUG SLICE</div>

  <form class="search-form" id="searchForm">
    <input id="searchInput" type="text" placeholder="Type anything to search images..." autocomplete="off" />
    <button type="submit" class="btn btn-primary" id="searchBtn">Go</button>
    <button type="button" class="btn" id="shuffleBtn" title="Next random image">Shuffle</button>
  </form>

  <div class="controls-group">
    <label class="btn" title="Upload local images">
      Local
      <input id="fileInput" type="file" accept="image/*" multiple hidden />
    </label>
    <button type="button" class="btn" id="pauseBtn" title="Pause (P)">Pause</button>
    <button type="button" class="btn" id="muteBtn" title="Toggle sound">SFX: On</button>
  </div>
</header>

<div class="hud">
  <div class="hud-group">
    <div class="hud-item"><span>LVL</span><strong class="hud-val" id="hudLevel">1</strong></div>
    <div class="hud-item"><span>SCORE</span><strong class="hud-val" id="hudScore">0</strong></div>
    <div class="hud-item"><span>BUGS</span><strong class="hud-val" id="hudBugs">2</strong></div>
  </div>

  <div class="progress-wrap" title="Target: 75%">
    <div class="progress-bar" id="progressBar"></div>
    <div class="progress-target"></div>
  </div>

  <div class="hud-group">
    <div class="hud-item"><strong class="hud-val hud-pct" id="hudPct">0%</strong></div>
    <div class="hud-item"><strong class="hud-lives" id="hudLives">♥♥♥</strong></div>
  </div>
</div>

<div class="stage" id="stage">
  <div class="canvas-frame" id="canvasFrame">
    <canvas id="gameCanvas" width="960" height="640"></canvas>
    <div class="status-toast" id="toast"></div>

    <div class="overlay" id="overlay">
      <h2 id="ovTitle">BUG SLICE</h2>
      <p id="ovSub">Type any keyword in the search box above, then slice 75% of the board!</p>
      <button type="button" class="btn btn-primary btn-big" id="ovBtn">Start Game</button>
    </div>

    <div class="swipe-hint">Arrows / WASD / Swipe</div>
  </div>
</div>

<script>
(() => {
  'use strict';

  const ENDPOINT = window.location.pathname;
  const COLS = 120;
  const ROWS = 80;
  const CELL = 8;
  const TARGET_PCT = 75;

  const COVERED = 0;
  const REVEALED = 1;
  const TRAIL = 2;

  const canvas = document.getElementById('gameCanvas');
  const ctx = canvas.getContext('2d');

  const bgCanvas = document.createElement('canvas');
  bgCanvas.width = COLS * CELL;
  bgCanvas.height = ROWS * CELL;
  const bgCtx = bgCanvas.getContext('2d');

  const coverCanvas = document.createElement('canvas');
  coverCanvas.width = COLS * CELL;
  coverCanvas.height = ROWS * CELL;
  const coverCtx = coverCanvas.getContext('2d');

  const hudLevel = document.getElementById('hudLevel');
  const hudScore = document.getElementById('hudScore');
  const hudBugs = document.getElementById('hudBugs');
  const hudPct = document.getElementById('hudPct');
  const hudLives = document.getElementById('hudLives');
  const progressBar = document.getElementById('progressBar');
  const overlay = document.getElementById('overlay');
  const ovTitle = document.getElementById('ovTitle');
  const ovSub = document.getElementById('ovSub');
  const ovBtn = document.getElementById('ovBtn');
  const toastEl = document.getElementById('toast');
  const searchForm = document.getElementById('searchForm');
  const searchInput = document.getElementById('searchInput');
  const shuffleBtn = document.getElementById('shuffleBtn');
  const fileInput = document.getElementById('fileInput');
  const pauseBtn = document.getElementById('pauseBtn');
  const muteBtn = document.getElementById('muteBtn');

  let audioCtx = null;
  let muted = false;

  function ensureAudio() {
    if (muted) return null;
    if (!audioCtx) {
      const AC = window.AudioContext || window.webkitAudioContext;
      if (AC) audioCtx = new AC();
    }
    if (audioCtx && audioCtx.state === 'suspended') audioCtx.resume();
    return audioCtx;
  }

  function beep(freq, dur, type = 'sine', gainVal = 0.08, endFreq = null) {
    const ac = ensureAudio();
    if (!ac) return;
    const t = ac.currentTime;
    const osc = ac.createOscillator();
    const g = ac.createGain();
    osc.type = type;
    osc.frequency.setValueAtTime(freq, t);
    if (endFreq !== null) osc.frequency.exponentialRampToValueAtTime(Math.max(20, endFreq), t + dur);
    g.gain.setValueAtTime(gainVal, t);
    g.gain.exponentialRampToValueAtTime(0.001, t + dur);
    osc.connect(g);
    g.connect(ac.destination);
    osc.start(t);
    osc.stop(t + dur);
  }

  function sfxSlice(pctGain) { const b = 360 + Math.min(400, pctGain * 14); beep(b, 0.14, 'triangle', 0.1, b * 1.45); }
  function sfxSquash() { beep(240, 0.12, 'sawtooth', 0.12, 70); setTimeout(() => beep(520, 0.16, 'triangle', 0.09, 880), 60); }
  function sfxHit() { beep(180, 0.28, 'sawtooth', 0.14, 55); }
  function sfxWin() { [523, 659, 784, 1046].forEach((f, i) => setTimeout(() => beep(f, 0.2, 'triangle', 0.1), i * 85)); }
  function sfxGameOver() { [330, 277, 220, 146].forEach((f, i) => setTimeout(() => beep(f, 0.25, 'sawtooth', 0.1), i * 110)); }

  let toastTimer = null;
  function showToast(msg, isErr = false) {
    toastEl.textContent = msg;
    toastEl.classList.toggle('err', isErr);
    toastEl.classList.add('show');
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => toastEl.classList.remove('show'), isErr ? 4200 : 2200);
  }

  let imagePool = [];
  let poolIndex = 0;
  let activeQuery = '';
  let loadToken = 0;

  function drawProceduralArt(lvl) {
    const w = bgCanvas.width, h = bgCanvas.height;
    const idx = (lvl - 1) % 6;
    const hueShift = Math.floor((lvl - 1) / 6) * 47;
    bgCtx.save();
    if (idx === 0) {
      const g = bgCtx.createLinearGradient(0, 0, 0, h);
      g.addColorStop(0, `hsl(${(265 + hueShift) % 360}, 70%, 14%)`);
      g.addColorStop(0.55, `hsl(${(325 + hueShift) % 360}, 85%, 42%)`);
      g.addColorStop(1, `hsl(${(24 + hueShift) % 360}, 95%, 52%)`);
      bgCtx.fillStyle = g; bgCtx.fillRect(0, 0, w, h);
      const sun = bgCtx.createLinearGradient(0, h * 0.15, 0, h * 0.65);
      sun.addColorStop(0, '#fde047'); sun.addColorStop(1, '#f43f5e');
      bgCtx.fillStyle = sun; bgCtx.beginPath(); bgCtx.arc(w / 2, h * 0.44, 155, 0, Math.PI * 2); bgCtx.fill();
      bgCtx.fillStyle = '#0f172a'; bgCtx.fillRect(0, h * 0.56, w, h * 0.44);
      bgCtx.strokeStyle = 'rgba(56, 189, 248, 0.55)'; bgCtx.lineWidth = 2;
      for (let i = -12; i <= 12; i++) { bgCtx.beginPath(); bgCtx.moveTo(w / 2 + i * 35, h * 0.56); bgCtx.lineTo(w / 2 + i * 150, h); bgCtx.stroke(); }
      for (let y = 0; y < 10; y++) { const py = h * 0.56 + Math.pow(y / 10, 1.7) * (h * 0.44); bgCtx.beginPath(); bgCtx.moveTo(0, py); bgCtx.lineTo(w, py); bgCtx.stroke(); }
    } else if (idx === 1) {
      const g = bgCtx.createLinearGradient(0, 0, 0, h);
      g.addColorStop(0, '#020617'); g.addColorStop(0.6, '#0f2942'); g.addColorStop(1, '#064e3b');
      bgCtx.fillStyle = g; bgCtx.fillRect(0, 0, w, h);
      for (let i = 0; i < 6; i++) {
        const ag = bgCtx.createLinearGradient(0, 60 + i * 45, w, 240 + i * 35);
        ag.addColorStop(0, 'rgba(34,211,238,0)'); ag.addColorStop(0.5, `hsla(${(150 + i * 24 + hueShift) % 360}, 90%, 55%, 0.35)`); ag.addColorStop(1, 'rgba(168,85,247,0)');
        bgCtx.fillStyle = ag; bgCtx.beginPath(); bgCtx.moveTo(0, 180 + i * 40);
        for (let x = 0; x <= w; x += 60) bgCtx.lineTo(x, 160 + i * 35 + Math.sin(x * 0.008 + i) * 65);
        bgCtx.lineTo(w, h); bgCtx.lineTo(0, h); bgCtx.fill();
      }
    } else if (idx === 2) {
      bgCtx.fillStyle = '#05030f'; bgCtx.fillRect(0, 0, w, h);
      for (let i = 0; i < 8; i++) {
        const rx = (i * 157 + 120) % w, ry = (i * 193 + 90) % h;
        const rg = bgCtx.createRadialGradient(rx, ry, 20, rx, ry, 260);
        rg.addColorStop(0, `hsla(${(200 + i * 35 + hueShift) % 360}, 95%, 60%, 0.42)`); rg.addColorStop(1, 'rgba(0,0,0,0)');
        bgCtx.fillStyle = rg; bgCtx.fillRect(0, 0, w, h);
      }
      bgCtx.fillStyle = '#fff';
      for (let i = 0; i < 160; i++) { bgCtx.globalAlpha = 0.3 + (i % 7) * 0.1; bgCtx.fillRect((i * 97 + 13) % w, (i * 173 + 29) % h, (i % 3) + 1, (i % 3) + 1); }
    } else if (idx === 3) {
      const g = bgCtx.createRadialGradient(w / 2, h / 2, 50, w / 2, h / 2, 550);
      g.addColorStop(0, '#0e7490'); g.addColorStop(1, '#082f49');
      bgCtx.fillStyle = g; bgCtx.fillRect(0, 0, w, h);
      for (let i = 0; i < 12; i++) { bgCtx.fillStyle = i % 2 ? '#f97316' : '#fef2f2'; bgCtx.beginPath(); bgCtx.ellipse((i * 131 + 90) % w, (i * 107 + 70) % h, 52, 20, i * 0.7, 0, Math.PI * 2); bgCtx.fill(); }
    } else if (idx === 4) {
      const g = bgCtx.createLinearGradient(0, 0, 0, h);
      g.addColorStop(0, '#1e1b4b'); g.addColorStop(1, '#4c1d95');
      bgCtx.fillStyle = g; bgCtx.fillRect(0, 0, w, h);
      for (let x = 0; x < w; x += 64) {
        const bh = 160 + ((x * 37) % 320);
        bgCtx.fillStyle = '#0f172a'; bgCtx.fillRect(x + 4, h - bh, 56, bh);
        bgCtx.fillStyle = (x % 128 === 0) ? '#38bdf8' : '#f472b6';
        for (let wy = h - bh + 14; wy < h - 20; wy += 24)
          for (let wx = x + 12; wx < x + 50; wx += 16)
            if (((wx + wy) % 3) !== 0) bgCtx.fillRect(wx, wy, 8, 12);
      }
    } else {
      const g = bgCtx.createLinearGradient(0, 0, 0, h);
      g.addColorStop(0, '#0284c7'); g.addColorStop(1, '#0f172a');
      bgCtx.fillStyle = g; bgCtx.fillRect(0, 0, w, h);
      for (let i = 0; i < 24; i++) {
        bgCtx.fillStyle = `hsla(${(i * 29 + hueShift) % 360}, 85%, 60%, 0.75)`;
        bgCtx.beginPath(); bgCtx.arc((i * 83 + 40) % w, h - ((i * 53) % 240), 30 + (i % 5) * 14, 0, Math.PI * 2); bgCtx.fill();
      }
    }
    bgCtx.restore();
  }

  function drawCoverFitImage(img) {
    const cw = bgCanvas.width, ch = bgCanvas.height;
    const iw = img.naturalWidth || img.width, ih = img.naturalHeight || img.height;
    const scale = Math.max(cw / iw, ch / ih);
    const dw = iw * scale, dh = ih * scale;
    bgCtx.fillStyle = '#020617';
    bgCtx.fillRect(0, 0, cw, ch);
    bgCtx.drawImage(img, (cw - dw) / 2, (ch - dh) / 2, dw, dh);
  }

  function loadNextPoolImage(attempt = 0) {
    if (!imagePool.length) { drawProceduralArt(state.level); return; }
    if (attempt >= Math.min(imagePool.length, 10)) {
      showToast('Image load failed — using built-in art', true);
      drawProceduralArt(state.level);
      return;
    }

    const token = ++loadToken;
    const item = imagePool[poolIndex % imagePool.length];
    poolIndex = (poolIndex + 1) % imagePool.length;

    const img = new Image();
    let settled = false;
    const timer = setTimeout(() => {
      if (settled || token !== loadToken) return;
      settled = true; img.src = ''; loadNextPoolImage(attempt + 1);
    }, 7000);

    img.onload = () => {
      if (settled || token !== loadToken) return;
      settled = true; clearTimeout(timer);
      if (img.naturalWidth < 120 || img.naturalHeight < 120) { loadNextPoolImage(attempt + 1); return; }
      drawCoverFitImage(img);
    };

    img.onerror = () => {
      if (settled || token !== loadToken) return;
      settled = true; clearTimeout(timer);
      loadNextPoolImage(attempt + 1);
    };

    img.src = item.isObjectUrl ? item.url : `${ENDPOINT}?proxy=${encodeURIComponent(item.url)}`;
  }

  function extractQuery(raw) {
    const trimmed = raw.trim();
    if (!trimmed) return '';
    if (/^https?:\/\//i.test(trimmed)) {
      try {
        const u = new URL(trimmed);
        const q = u.searchParams.get('q') || u.searchParams.get('query') || u.searchParams.get('p');
        if (q) return q.trim();
      } catch (_) {}
    }
    return trimmed;
  }

  async function runSearch(rawInput) {
    const query = extractQuery(rawInput);
    if (!query) return;

    showToast(`Searching "${query}"...`);
    try {
      const res = await fetch(`${ENDPOINT}?q=${encodeURIComponent(query)}`);
      const data = await res.json();
      if (!res.ok || !data.images || !data.images.length) {
        showToast(data.error || 'No images found', true);
        return;
      }

      imagePool.forEach(item => { if (item.isObjectUrl) URL.revokeObjectURL(item.url); });
      activeQuery = query;
      imagePool = data.images.map(u => ({ url: u, isObjectUrl: false }));
      poolIndex = 0;
      showToast(`Loaded ${imagePool.length} ${data.source || ''} images for "${query}"`);
      loadNextPoolImage(0);
    } catch (err) {
      showToast('Search failed — make sure PHP cURL is enabled', true);
    }
  }

  function buildCoverCanvas() {
    coverCtx.fillStyle = '#1e293b';
    coverCtx.fillRect(0, 0, coverCanvas.width, coverCanvas.height);
    coverCtx.strokeStyle = 'rgba(15, 23, 42, 0.45)';
    coverCtx.lineWidth = 1;
    for (let x = 0; x < coverCanvas.width; x += CELL * 2) { coverCtx.beginPath(); coverCtx.moveTo(x, 0); coverCtx.lineTo(x, coverCanvas.height); coverCtx.stroke(); }
    for (let y = 0; y < coverCanvas.height; y += CELL * 2) { coverCtx.beginPath(); coverCtx.moveTo(0, y); coverCtx.lineTo(coverCanvas.width, y); coverCtx.stroke(); }
  }
  buildCoverCanvas();

  const state = {
    mode: 'MENU',
    level: 1,
    score: 0,
    lives: 3,
    grid: new Uint8Array(COLS * ROWS),
    totalInner: (COLS - 4) * (ROWS - 4),
    revealedInner: 0,
    pct: 0,
    player: { x: Math.floor(COLS / 2), y: 0, dx: 0, dy: 0, nextDx: 0, nextDy: 0, drawing: false, trail: [], moveAcc: 0, invuln: 0 },
    bugs: [],
    particles: [],
    popups: [],
    shake: 0,
    flash: 0,
    swipeIndicator: null,
  };

  function idxOf(x, y) { return y * COLS + x; }

  function initGrid() {
    state.grid.fill(COVERED);
    for (let y = 0; y < ROWS; y++)
      for (let x = 0; x < COLS; x++)
        if (x < 2 || x >= COLS - 2 || y < 2 || y >= ROWS - 2) state.grid[idxOf(x, y)] = REVEALED;
    state.revealedInner = 0;
    state.pct = 0;
  }

  function spawnBugs(level) {
    const count = Math.min(12, 2 + Math.floor((level - 1) * 1.2));
    const speed = Math.min(36, 13 + (level - 1) * 2.2);
    state.bugs = [];
    for (let i = 0; i < count; i++) {
      const angle = (Math.PI / 4) + (i * 1.37) + (Math.random() - 0.5) * 0.4;
      state.bugs.push({
        x: 12 + Math.random() * (COLS - 24),
        y: 12 + Math.random() * (ROWS - 24),
        vx: Math.cos(angle) * speed,
        vy: Math.sin(angle) * speed,
        legPhase: Math.random() * Math.PI * 2,
        hue: (i * 55 + level * 25) % 360,
      });
    }
  }

  function resetPlayerToBorder() {
    const p = state.player;
    p.x = Math.floor(COLS / 2); p.y = 0;
    p.dx = 0; p.dy = 0; p.nextDx = 0; p.nextDy = 0;
    p.drawing = false; p.trail = []; p.moveAcc = 0;
  }

  function startLevel(level, keepImage = false) {
    state.level = level;
    state.mode = 'PLAYING';
    state.particles = []; state.popups = [];
    state.shake = 0; state.flash = 0;
    initGrid();
    resetPlayerToBorder();
    state.player.invuln = 1.2;
    spawnBugs(level);
    if (!keepImage) loadNextPoolImage(0);
    hideOverlay();
    updateHud();
  }

  function startNewGame() {
    state.score = 0;
    state.lives = 3;
    startLevel(1, imagePool.length > 0 && poolIndex > 0);
  }

  function showOverlay(title, sub, btnText, clearBg = false) {
    ovTitle.textContent = title; ovSub.textContent = sub; ovBtn.textContent = btnText;
    overlay.classList.toggle('clear-bg', clearBg);
    overlay.classList.add('show');
  }
  function hideOverlay() { overlay.classList.remove('show'); }

  function updateHud() {
    hudLevel.textContent = state.level;
    hudScore.textContent = state.score;
    hudBugs.textContent = state.bugs.length;
    hudPct.textContent = `${Math.floor(state.pct)}%`;
    hudLives.textContent = '♥'.repeat(Math.max(0, state.lives)) || '—';
    progressBar.style.width = `${Math.min(100, state.pct)}%`;
  }

  function spawnExplosion(gx, gy, color, count = 18) {
    const px = (gx + 0.5) * CELL, py = (gy + 0.5) * CELL;
    for (let i = 0; i < count; i++) {
      const a = Math.random() * Math.PI * 2, spd = 40 + Math.random() * 190;
      state.particles.push({ x: px, y: py, vx: Math.cos(a) * spd, vy: Math.sin(a) * spd, life: 0.45 + Math.random() * 0.4, maxLife: 0.85, size: 2.5 + Math.random() * 4, color });
    }
  }

  function addPopup(gx, gy, text, color = '#facc15') {
    state.popups.push({ x: (gx + 0.5) * CELL, y: (gy + 0.5) * CELL, text, color, life: 1.15, maxLife: 1.15 });
  }

  function completeCut() {
    const grid = state.grid;
    const trail = state.player.trail;
    let newlyRevealed = 0;

    for (let i = 0; i < trail.length; i++) {
      const idx = idxOf(trail[i].x, trail[i].y);
      if (grid[idx] !== REVEALED) { grid[idx] = REVEALED; newlyRevealed++; }
    }
    state.player.trail = [];
    state.player.drawing = false;

    const compId = new Int32Array(COLS * ROWS).fill(-1);
    const compCells = [];
    const queue = new Int32Array(COLS * ROWS);

    for (let y = 2; y < ROWS - 2; y++) {
      for (let x = 2; x < COLS - 2; x++) {
        const startIdx = idxOf(x, y);
        if (grid[startIdx] !== COVERED || compId[startIdx] !== -1) continue;
        const cid = compCells.length;
        const cells = [];
        let head = 0, tail = 0;
        queue[tail++] = startIdx;
        compId[startIdx] = cid;

        while (head < tail) {
          const cur = queue[head++];
          cells.push(cur);
          const cx = cur % COLS, cy = (cur - cx) / COLS;
          if (cx > 0 && grid[cur - 1] === COVERED && compId[cur - 1] === -1) { compId[cur - 1] = cid; queue[tail++] = cur - 1; }
          if (cx < COLS - 1 && grid[cur + 1] === COVERED && compId[cur + 1] === -1) { compId[cur + 1] = cid; queue[tail++] = cur + 1; }
          if (cy > 0 && grid[cur - COLS] === COVERED && compId[cur - COLS] === -1) { compId[cur - COLS] = cid; queue[tail++] = cur - COLS; }
          if (cy < ROWS - 1 && grid[cur + COLS] === COVERED && compId[cur + COLS] === -1) { compId[cur + COLS] = cid; queue[tail++] = cur + COLS; }
        }
        compCells.push(cells);
      }
    }

    const compBugs = compCells.map(() => []);
    for (let i = 0; i < state.bugs.length; i++) {
      const b = state.bugs[i];
      const bx = Math.max(2, Math.min(COLS - 3, Math.floor(b.x)));
      const by = Math.max(2, Math.min(ROWS - 3, Math.floor(b.y)));
      let cid = compId[idxOf(bx, by)];
      if (cid === -1) {
        for (const [ox, oy] of [[1,0],[-1,0],[0,1],[0,-1],[1,1],[-1,-1],[1,-1],[-1,1]]) {
          const nx = bx + ox, ny = by + oy;
          if (nx >= 0 && nx < COLS && ny >= 0 && ny < ROWS && compId[idxOf(nx, ny)] !== -1) { cid = compId[idxOf(nx, ny)]; break; }
        }
      }
      if (cid !== -1) compBugs[cid].push(i);
    }

    const buggedComps = [];
    for (let cid = 0; cid < compCells.length; cid++) if (compBugs[cid].length > 0) buggedComps.push(cid);

    let survivorComp = -1;
    if (buggedComps.length >= 2) {
      buggedComps.sort((a, b) => compCells[b].length - compCells[a].length);
      survivorComp = buggedComps[0];
    } else if (buggedComps.length === 1 && compCells[buggedComps[0]].length >= state.totalInner * 0.02) {
      survivorComp = buggedComps[0];
    }

    const deadBugSet = new Set();
    for (let cid = 0; cid < compCells.length; cid++) {
      if (cid === survivorComp) continue;
      for (const cellIdx of compCells[cid]) { grid[cellIdx] = REVEALED; newlyRevealed++; }
      for (const bi of compBugs[cid]) deadBugSet.add(bi);
    }

    if (deadBugSet.size > 0) {
      const survivors = [];
      for (let i = 0; i < state.bugs.length; i++) {
        const b = state.bugs[i];
        if (deadBugSet.has(i)) {
          spawnExplosion(b.x, b.y, `hsl(${b.hue}, 95%, 60%)`, 28);
          addPopup(b.x, b.y, '+250 BUG KILLED!', '#4ade80');
          state.score += 250;
        } else survivors.push(b);
      }
      state.bugs = survivors;
      sfxSquash();
      state.shake = Math.max(state.shake, 7);
    }

    let rev = 0;
    for (let y = 2; y < ROWS - 2; y++)
      for (let x = 2; x < COLS - 2; x++)
        if (grid[idxOf(x, y)] === REVEALED) rev++;

    state.revealedInner = rev;
    const prevPct = state.pct;
    state.pct = (rev / state.totalInner) * 100;
    if (newlyRevealed > 0) {
      state.score += Math.round(newlyRevealed * 0.5);
      if (deadBugSet.size === 0) sfxSlice(Math.max(0, state.pct - prevPct));
    }

    updateHud();
    if (state.pct >= TARGET_PCT || state.bugs.length === 0) triggerLevelWin();
  }

  function triggerLevelWin() {
    state.mode = 'LEVEL_CLEAR';
    for (const b of state.bugs) spawnExplosion(b.x, b.y, `hsl(${b.hue}, 95%, 60%)`, 30);
    state.bugs = [];
    state.grid.fill(REVEALED);
    state.pct = 100;
    state.score += 500 + state.level * 100;
    sfxWin();
    updateHud();
    showOverlay(`LEVEL ${state.level} CLEARED!`, '100% Revealed — Ready for faster bugs?', `Next Level (${state.level + 1})`, true);
  }

  function handlePlayerHit() {
    if (state.player.invuln > 0) return;
    for (const c of state.player.trail) state.grid[idxOf(c.x, c.y)] = COVERED;
    spawnExplosion(state.player.x, state.player.y, '#fb7185', 24);
    state.lives -= 1;
    state.shake = 12; state.flash = 0.45;
    sfxHit();

    if (state.lives <= 0) {
      state.mode = 'GAME_OVER';
      resetPlayerToBorder();
      sfxGameOver();
      updateHud();
      showOverlay('GAME OVER', `Final Score: ${state.score} (Reached Level ${state.level})`, 'Play Again', false);
    } else {
      resetPlayerToBorder();
      state.player.invuln = 1.6;
      updateHud();
    }
  }

  function setDirection(dx, dy) {
    if (state.mode !== 'PLAYING') return;
    const p = state.player;
    if (p.drawing && dx === -p.dx && dy === -p.dy) return;
    p.nextDx = dx; p.nextDy = dy;
  }

  window.addEventListener('keydown', (e) => {
    if (document.activeElement === searchInput) { if (e.key === 'Escape') searchInput.blur(); return; }
    if (e.key === 'ArrowUp' || e.key === 'w' || e.key === 'W') { e.preventDefault(); setDirection(0, -1); }
    else if (e.key === 'ArrowDown' || e.key === 's' || e.key === 'S') { e.preventDefault(); setDirection(0, 1); }
    else if (e.key === 'ArrowLeft' || e.key === 'a' || e.key === 'A') { e.preventDefault(); setDirection(-1, 0); }
    else if (e.key === 'ArrowRight' || e.key === 'd' || e.key === 'D') { e.preventDefault(); setDirection(1, 0); }
    else if (e.key === 'p' || e.key === 'P') { togglePause(); }
    else if (e.key === 'Enter' || e.key === ' ') {
      if (state.mode === 'MENU' || state.mode === 'GAME_OVER') { e.preventDefault(); startNewGame(); }
      else if (state.mode === 'LEVEL_CLEAR') { e.preventDefault(); startLevel(state.level + 1); }
      else if (state.mode === 'PAUSED') { e.preventDefault(); togglePause(); }
    }
  });

  let swipeAnchor = null;
  const stageEl = document.getElementById('stage');

  stageEl.addEventListener('pointerdown', (e) => {
    if (state.mode !== 'PLAYING') return;
    swipeAnchor = { x: e.clientX, y: e.clientY };
  });

  stageEl.addEventListener('pointermove', (e) => {
    if (!swipeAnchor || state.mode !== 'PLAYING') return;
    const dx = e.clientX - swipeAnchor.x, dy = e.clientY - swipeAnchor.y;
    if (Math.hypot(dx, dy) >= 18) {
      let dirX = 0, dirY = 0;
      if (Math.abs(dx) > Math.abs(dy)) dirX = dx > 0 ? 1 : -1;
      else dirY = dy > 0 ? 1 : -1;
      setDirection(dirX, dirY);
      swipeAnchor = { x: e.clientX, y: e.clientY };

      const rect = canvas.getBoundingClientRect();
      state.swipeIndicator = {
        x: ((e.clientX - rect.left) / rect.width) * canvas.width,
        y: ((e.clientY - rect.top) / rect.height) * canvas.height,
        dx: dirX, dy: dirY, life: 0.35,
      };
    }
  });

  window.addEventListener('pointerup', () => { swipeAnchor = null; });
  window.addEventListener('pointercancel', () => { swipeAnchor = null; });

  function togglePause() {
    if (state.mode === 'PLAYING') {
      state.mode = 'PAUSED'; pauseBtn.textContent = 'Resume';
      showOverlay('PAUSED', 'Press P or Resume to continue', 'Resume', false);
    } else if (state.mode === 'PAUSED') {
      state.mode = 'PLAYING'; pauseBtn.textContent = 'Pause';
      hideOverlay();
    }
  }

  ovBtn.addEventListener('click', () => {
    ensureAudio();
    if (state.mode === 'MENU' || state.mode === 'GAME_OVER') startNewGame();
    else if (state.mode === 'LEVEL_CLEAR') startLevel(state.level + 1);
    else if (state.mode === 'PAUSED') togglePause();
  });

  pauseBtn.addEventListener('click', () => { pauseBtn.blur(); togglePause(); });
  muteBtn.addEventListener('click', () => { muteBtn.blur(); muted = !muted; muteBtn.textContent = muted ? 'SFX: Off' : 'SFX: On'; });

  searchForm.addEventListener('submit', (e) => {
    e.preventDefault();
    searchInput.blur();
    runSearch(searchInput.value);
  });

  shuffleBtn.addEventListener('click', () => {
    shuffleBtn.blur();
    if (imagePool.length > 0) {
      loadNextPoolImage(0);
      showToast(activeQuery ? `Shuffled "${activeQuery}"` : 'Next local image');
    } else {
      drawProceduralArt(state.level + Math.floor(Math.random() * 6));
      showToast('Shuffled built-in artwork');
    }
  });

  fileInput.addEventListener('change', (e) => {
    const files = Array.from(e.target.files || []);
    if (!files.length) return;
    imagePool.forEach(item => { if (item.isObjectUrl) URL.revokeObjectURL(item.url); });
    activeQuery = '';
    imagePool = files.map(f => ({ url: URL.createObjectURL(f), isObjectUrl: true })).sort(() => Math.random() - 0.5);
    poolIndex = 0;
    showToast(`Loaded ${imagePool.length} local image(s)`);
    loadNextPoolImage(0);
    fileInput.value = '';
  });

  function update(dt) {
    for (let i = state.particles.length - 1; i >= 0; i--) {
      const pt = state.particles[i];
      pt.x += pt.vx * dt; pt.y += pt.vy * dt; pt.vx *= 0.94; pt.vy *= 0.94; pt.life -= dt;
      if (pt.life <= 0) state.particles.splice(i, 1);
    }
    for (let i = state.popups.length - 1; i >= 0; i--) {
      const pp = state.popups[i];
      pp.y -= 34 * dt; pp.life -= dt;
      if (pp.life <= 0) state.popups.splice(i, 1);
    }
    if (state.swipeIndicator) { state.swipeIndicator.life -= dt; if (state.swipeIndicator.life <= 0) state.swipeIndicator = null; }
    if (state.shake > 0) state.shake = Math.max(0, state.shake - dt * 28);
    if (state.flash > 0) state.flash = Math.max(0, state.flash - dt * 1.8);
    if (state.mode !== 'PLAYING') return;

    const p = state.player;
    if (p.invuln > 0) p.invuln = Math.max(0, p.invuln - dt);

    p.moveAcc += dt * 42;
    while (p.moveAcc >= 1) {
      p.moveAcc -= 1;
      if (p.nextDx !== 0 || p.nextDy !== 0) {
        if (!p.drawing || !(p.nextDx === -p.dx && p.nextDy === -p.dy)) { p.dx = p.nextDx; p.dy = p.nextDy; }
      }
      if (p.dx !== 0 || p.dy !== 0) {
        const nx = p.x + p.dx, ny = p.y + p.dy;
        if (nx < 0 || nx >= COLS || ny < 0 || ny >= ROWS) {
          p.dx = 0; p.dy = 0; p.nextDx = 0; p.nextDy = 0;
        } else {
          const cell = state.grid[idxOf(nx, ny)];
          if (cell === TRAIL) { handlePlayerHit(); return; }
          p.x = nx; p.y = ny;
          if (cell === COVERED) {
            state.grid[idxOf(nx, ny)] = TRAIL;
            p.trail.push({ x: nx, y: ny });
            p.drawing = true;
          } else if (cell === REVEALED && p.drawing) {
            completeCut();
            p.dx = 0; p.dy = 0; p.nextDx = 0; p.nextDy = 0;
            if (state.mode !== 'PLAYING') return;
          }
        }
      }
    }

    const grid = state.grid;
    for (let i = 0; i < state.bugs.length; i++) {
      const b = state.bugs[i];
      b.legPhase += dt * 18;
      const nx = b.x + b.vx * dt, ny = b.y + b.vy * dt;

      const cx = Math.floor(nx), cy = Math.floor(b.y);
      if (cx < 2 || cx >= COLS - 2 || grid[idxOf(cx, cy)] === REVEALED) b.vx = -b.vx;
      else b.x = nx;

      const cx2 = Math.floor(b.x), cy2 = Math.floor(ny);
      if (cy2 < 2 || cy2 >= ROWS - 2 || grid[idxOf(cx2, cy2)] === REVEALED) b.vy = -b.vy;
      else b.y = ny;

      const bx = Math.floor(b.x), by = Math.floor(b.y);
      let hit = false;
      for (let oy = -1; oy <= 1 && !hit; oy++)
        for (let ox = -1; ox <= 1 && !hit; ox++) {
          const tx = bx + ox, ty = by + oy;
          if (tx >= 0 && tx < COLS && ty >= 0 && ty < ROWS && grid[idxOf(tx, ty)] === TRAIL) hit = true;
        }
      if (!hit && p.drawing && Math.hypot(b.x - p.x, b.y - p.y) < 1.8) hit = true;
      if (hit) { handlePlayerHit(); return; }
    }
  }

  function render() {
    ctx.save();
    if (state.shake > 0) ctx.translate((Math.random() - 0.5) * state.shake, (Math.random() - 0.5) * state.shake);

    ctx.drawImage(bgCanvas, 0, 0);

    const grid = state.grid;
    for (let y = 0; y < ROWS; y++) {
      let x = 0;
      while (x < COLS) {
        if (grid[idxOf(x, y)] === COVERED) {
          const startX = x;
          while (x < COLS && grid[idxOf(x, y)] === COVERED) x++;
          const runW = (x - startX) * CELL;
          ctx.drawImage(coverCanvas, startX * CELL, y * CELL, runW, CELL, startX * CELL, y * CELL, runW, CELL);
        } else x++;
      }
    }

    ctx.strokeStyle = 'rgba(56, 189, 248, 0.35)';
    ctx.lineWidth = 2;
    ctx.strokeRect(CELL * 2, CELL * 2, (COLS - 4) * CELL, (ROWS - 4) * CELL);

    if (state.player.trail.length > 0) {
      ctx.fillStyle = '#38bdf8'; ctx.shadowColor = '#38bdf8'; ctx.shadowBlur = 10;
      for (const c of state.player.trail) ctx.fillRect(c.x * CELL + 1, c.y * CELL + 1, CELL - 2, CELL - 2);
      ctx.shadowBlur = 0;
    }

    for (const b of state.bugs) {
      ctx.save();
      ctx.translate(b.x * CELL, b.y * CELL);
      ctx.rotate(Math.atan2(b.vy, b.vx));
      ctx.strokeStyle = '#e2e8f0'; ctx.lineWidth = 1.6;
      for (const side of [-1, 1]) {
        for (let leg = -1; leg <= 1; leg++) {
          const swing = Math.sin(b.legPhase + leg * 1.4 + (side > 0 ? 0 : Math.PI)) * 3;
          ctx.beginPath(); ctx.moveTo(leg * 4, side * 4); ctx.lineTo(leg * 4 + swing, side * 11); ctx.stroke();
        }
      }
      ctx.fillStyle = `hsl(${b.hue}, 88%, 55%)`;
      ctx.beginPath(); ctx.ellipse(0, 0, 9.5, 6.8, 0, 0, Math.PI * 2); ctx.fill();
      ctx.strokeStyle = '#0f172a'; ctx.lineWidth = 1.5; ctx.stroke();
      ctx.fillStyle = '#0f172a'; ctx.beginPath(); ctx.arc(8.5, 0, 4.2, 0, Math.PI * 2); ctx.fill();
      ctx.fillStyle = '#fef08a'; ctx.fillRect(9.5, -2.5, 2, 1.8); ctx.fillRect(9.5, 0.7, 2, 1.8);
      ctx.restore();
    }

    const p = state.player;
    if (!(p.invuln > 0 && Math.floor(p.invuln * 14) % 2 === 0) && state.mode !== 'LEVEL_CLEAR') {
      ctx.fillStyle = p.drawing ? '#facc15' : '#22d3ee';
      ctx.shadowColor = p.drawing ? '#facc15' : '#22d3ee'; ctx.shadowBlur = 12;
      ctx.beginPath(); ctx.arc((p.x + 0.5) * CELL, (p.y + 0.5) * CELL, 6.5, 0, Math.PI * 2); ctx.fill();
      ctx.shadowBlur = 0; ctx.strokeStyle = '#0f172a'; ctx.lineWidth = 2; ctx.stroke();
    }

    for (const pt of state.particles) {
      ctx.globalAlpha = Math.max(0, pt.life / pt.maxLife);
      ctx.fillStyle = pt.color;
      ctx.beginPath(); ctx.arc(pt.x, pt.y, pt.size, 0, Math.PI * 2); ctx.fill();
    }
    ctx.globalAlpha = 1;

    ctx.font = '800 15px system-ui, sans-serif'; ctx.textAlign = 'center';
    for (const pp of state.popups) {
      ctx.globalAlpha = Math.max(0, pp.life / pp.maxLife);
      ctx.fillStyle = '#020617'; ctx.fillText(pp.text, pp.x + 1, pp.y + 1);
      ctx.fillStyle = pp.color; ctx.fillText(pp.text, pp.x, pp.y);
    }
    ctx.globalAlpha = 1;

    if (state.swipeIndicator) {
      const si = state.swipeIndicator;
      ctx.save();
      ctx.globalAlpha = Math.min(1, si.life * 3) * 0.65;
      ctx.translate(si.x, si.y);
      ctx.rotate(Math.atan2(si.dy, si.dx));
      ctx.strokeStyle = '#38bdf8'; ctx.lineWidth = 4; ctx.lineCap = 'round'; ctx.lineJoin = 'round';
      ctx.beginPath(); ctx.moveTo(-10, -12); ctx.lineTo(8, 0); ctx.lineTo(-10, 12); ctx.stroke();
      ctx.restore();
    }

    if (state.flash > 0) {
      ctx.fillStyle = `rgba(244, 63, 94, ${state.flash * 0.5})`;
      ctx.fillRect(0, 0, canvas.width, canvas.height);
    }

    ctx.restore();
  }

  let lastTime = performance.now();
  function loop(now) {
    const dt = Math.min(0.05, (now - lastTime) / 1000);
    lastTime = now;
    update(dt);
    render();
    requestAnimationFrame(loop);
  }

  drawProceduralArt(1);
  initGrid();
  updateHud();
  showOverlay('BUG SLICE', 'Type any keyword in the search box above, then slice 75% of the board!', 'Start Game', false);
  requestAnimationFrame(loop);
})();
</script>
</body>
</html>
