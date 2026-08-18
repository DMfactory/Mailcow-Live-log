<?php
/**
 * mailcow_live_logs_web.php
 *
 * Pagina web singola per monitorare "live" i log di Mailcow via API ufficiale.
 * Il PHP fa da proxy verso l'API di Mailcow (così l'API key non è mai esposta
 * al browser) e il frontend fa polling via fetch() ogni pochi secondi.
 *
 * ATTENZIONE SICUREZZA:
 * Questa pagina, una volta online, permette a chiunque la raggiunga di leggere
 * i log del tuo mail server. Proteggila SEMPRE con autenticazione. Qui sotto
 * trovi un blocco di HTTP Basic Auth pronto: cambia utente/password prima di
 * mettere il file online, oppure mettilo dietro una autenticazione a livello
 * di webserver (.htaccess, auth_basic di nginx, VPN, ecc.).
 *
 * CONFIGURAZIONE: modifica le costanti qui sotto.
 */

// ---------------------------------------------------------------------
// CONFIGURAZIONE — modifica questi valori
// ---------------------------------------------------------------------
const MAILCOW_URL     = 'https://tuomail.dominio.it'; // niente slash finale
const MAILCOW_API_KEY = 'INSERISCI_LA_TUA_API_KEY';

const BASIC_AUTH_USER = 'admin';
const BASIC_AUTH_PASS = 'cambia-questa-password';
const BASIC_AUTH_ENABLED = true; // metti false SOLO se proteggi l'accesso in altro modo

const AVAILABLE_SERVICES = [
    'postfix', 'dovecot', 'rspamd-history', 'netfilter', 'autodiscover', 'sogo', 'api',
];
const DEFAULT_COUNT = 100; // quante righe recuperare ad ogni polling

// ---------------------------------------------------------------------
// AUTENTICAZIONE HTTP BASIC
// ---------------------------------------------------------------------
if (BASIC_AUTH_ENABLED) {
    $providedUser = $_SERVER['PHP_AUTH_USER'] ?? '';
    $providedPass = $_SERVER['PHP_AUTH_PW'] ?? '';
    if ($providedUser !== BASIC_AUTH_USER || $providedPass !== BASIC_AUTH_PASS) {
        header('WWW-Authenticate: Basic realm="Mailcow Live Logs"');
        header('HTTP/1.1 401 Unauthorized');
        echo 'Accesso negato.';
        exit;
    }
}

/**
 * Trasforma un'entry grezza di rspamd-history (JSON con sender, rcpt,
 * symbols, thresholds, ecc.) in un riepilogo leggibile per la UI.
 */
function normalize_rspamd_entry(array $entry): array {
    $ts = $entry['unix_time'] ?? null;
    $timeStr = is_numeric($ts) ? date('H:i:s', (int)$ts) : '';

    $from = $entry['sender_smtp'] ?? ($entry['sender_mime'] ?? '(sconosciuto)');
    $to = '(sconosciuto)';
    if (isset($entry['rcpt_smtp']) && is_array($entry['rcpt_smtp'])) {
        $to = implode(', ', $entry['rcpt_smtp']);
    } elseif (isset($entry['rcpt_mime']) && is_array($entry['rcpt_mime'])) {
        $to = implode(', ', $entry['rcpt_mime']);
    }

    $subject = $entry['subject'] ?? '(nessun oggetto)';
    $score = isset($entry['score']) ? round((float)$entry['score'], 2) : null;
    $required = $entry['required_score'] ?? ($entry['thresholds']['reject'] ?? null);
    $action = $entry['action'] ?? 'sconosciuta';
    $ip = $entry['ip'] ?? '';

    // Prendiamo i simboli che hanno effettivamente contribuito al punteggio
    // (metric_score diverso da zero), ordinati per peso assoluto decrescente.
    $symbols = [];
    if (isset($entry['symbols']) && is_array($entry['symbols'])) {
        foreach ($entry['symbols'] as $symName => $symData) {
            $sc = 0;
            if (is_array($symData)) {
                $sc = $symData['metric_score'] ?? $symData['score'] ?? 0;
            }
            if ((float)$sc != 0.0) {
                $symbols[] = [$symName, round((float)$sc, 2)];
            }
        }
        usort($symbols, fn($a, $b) => abs($b[1]) <=> abs($a[1]));
        $symbols = array_slice($symbols, 0, 6);
    }
    $symbolsStr = implode(', ', array_map(
        fn($s) => $s[0] . '(' . ($s[1] > 0 ? '+' : '') . $s[1] . ')',
        $symbols
    ));

    $lines = [];
    $lines[] = "{$from}  →  {$to}";
    $lines[] = "Oggetto: {$subject}";
    $scoreStr = $score !== null ? $score : '?';
    $reqStr = $required !== null ? $required : '?';
    $lines[] = "Score: {$scoreStr} / {$reqStr}" . ($ip ? "   ·   IP: {$ip}" : '');
    if ($symbolsStr !== '') {
        $lines[] = "Simboli: {$symbolsStr}";
    }

    return [
        'key'   => md5(json_encode($entry)),
        'time'  => $timeStr,
        'epoch' => is_numeric($ts) ? (int)$ts : null,
        'msg'   => implode("\n", $lines),
        'meta'  => [
            'action' => $action,
            'score'  => $score,
        ],
    ];
}

// ---------------------------------------------------------------------
// ENDPOINT AJAX: ?action=poll&service=postfix&count=100
// Restituisce JSON con le righe di log, il JS lato client fa il dedup.
// ---------------------------------------------------------------------
if (isset($_GET['action']) && $_GET['action'] === 'poll') {
    header('Content-Type: application/json; charset=utf-8');

    $service = $_GET['service'] ?? '';
    if (!in_array($service, AVAILABLE_SERVICES, true)) {
        http_response_code(400);
        echo json_encode(['error' => 'Servizio non valido']);
        exit;
    }
    $count = isset($_GET['count']) ? max(1, min(500, (int)$_GET['count'])) : DEFAULT_COUNT;

    // --- Filtro temporale ---
    // "since" = timestamp unix: vogliamo solo log più recenti di questo istante.
    // Se non è passato "since" (prima chiamata), usiamo "lookback" (minuti da
    // guardare indietro rispetto ad ORA, calcolato lato server per evitare
    // problemi di fuso orario/clock skew tra client e server).
    $now = time();
    if (isset($_GET['since']) && is_numeric($_GET['since'])) {
        $since = (int)$_GET['since'];
    } else {
        $lookbackMin = isset($_GET['lookback']) ? max(0, (int)$_GET['lookback']) : 5;
        $since = $now - ($lookbackMin * 60);
    }

    $url = MAILCOW_URL . "/api/v1/get/logs/{$service}/{$count}";
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => ['X-API-Key: ' . MAILCOW_API_KEY],
        CURLOPT_TIMEOUT        => 8,
        CURLOPT_SSL_VERIFYPEER => true,
    ]);
    $response = curl_exec($ch);
    $errno = curl_errno($ch);
    $error = curl_error($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($errno !== 0) {
        http_response_code(502);
        echo json_encode(['error' => "Errore di rete verso Mailcow: {$error}"]);
        exit;
    }
    if ($httpCode >= 400) {
        http_response_code($httpCode);
        echo json_encode(['error' => "Mailcow ha risposto HTTP {$httpCode}", 'body' => $response]);
        exit;
    }

    $data = json_decode($response, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        http_response_code(502);
        echo json_encode(['error' => 'Risposta non valida da Mailcow (JSON malformato)']);
        exit;
    }
    if (is_array($data) && isset($data['logs']) && is_array($data['logs'])) {
        $data = $data['logs'];
    }
    if (!is_array($data)) {
        $data = [];
    }

    // Normalizziamo ogni entry in {key, time, epoch, message, meta} lato server,
    // così il JS deve solo disegnare, senza doversi occupare del formato Mailcow.
    $normalized = [];
    foreach ($data as $entry) {
        // --- Caso speciale: rspamd-history è un oggetto ricco (mittente,
        // destinatario, punteggio, simboli...), lo riassumiamo in modo leggibile.
        if ($service === 'rspamd-history' && is_array($entry) && isset($entry['action'])) {
            $normalized[] = normalize_rspamd_entry($entry);
            continue;
        }

        if (is_array($entry) && array_keys($entry) === range(0, count($entry) - 1)) {
            // lista tipo [timestamp, ...resto] (es. postfix, dovecot)
            $ts = $entry[0] ?? null;
            $msg = count($entry) > 1 ? implode(' ', array_slice($entry, 1)) : json_encode($entry);
        } elseif (is_array($entry)) {
            $ts = $entry['time'] ?? $entry['timestamp'] ?? null;
            $msg = $entry['message'] ?? $entry['msg'] ?? json_encode($entry);
        } else {
            $ts = null;
            $msg = (string)$entry;
        }

        // L'epoch può arrivare come numero unix già pronto, oppure come
        // stringa data leggibile: proviamo entrambe le strade.
        $epoch = null;
        if (is_numeric($ts)) {
            $epoch = (int)$ts;
        } elseif (is_string($ts) && $ts !== '') {
            $parsed = strtotime($ts);
            if ($parsed !== false) {
                $epoch = $parsed;
            }
        }

        $timeStr = $epoch !== null ? date('H:i:s', $epoch) : (string)($ts ?: '');
        $normalized[] = [
            'key'   => md5(json_encode($entry)),
            'time'  => $timeStr,
            'epoch' => $epoch,
            'msg'   => $msg,
            'meta'  => null,
        ];
    }
    // Ordine cronologico crescente (Mailcow di solito dà i più recenti per primi)
    $normalized = array_reverse($normalized);

    // --- Applica il filtro temporale ---
    // Le entry senza epoch riconoscibile le teniamo comunque (raro, meglio
    // mostrarle che perderle), tutte le altre solo se più recenti di "since".
    $filtered = array_values(array_filter($normalized, function ($e) use ($since) {
        return $e['epoch'] === null || $e['epoch'] > $since;
    }));

    $latestEpoch = $since;
    foreach ($filtered as $e) {
        if ($e['epoch'] !== null && $e['epoch'] > $latestEpoch) {
            $latestEpoch = $e['epoch'];
        }
    }

    echo json_encode([
        'service'     => $service,
        'entries'     => $filtered,
        'server_time' => $now,
        'latest_epoch'=> $latestEpoch,
    ]);
    exit;
}

// ---------------------------------------------------------------------
// PAGINA HTML
// ---------------------------------------------------------------------
?>
<!DOCTYPE html>
<html lang="it">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Mailcow · Log live</title>
<style>
  :root{
    --bg: #0b0f0d;
    --panel: #101512;
    --line: #1d2622;
    --text: #d7e4dc;
    --dim: #6d7d74;
    --accent: #5eff9c;
    --amber: #ffb454;
    --red: #ff6b6b;
    --mono: "JetBrains Mono","Fira Code",ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;
  }
  *{box-sizing:border-box;}
  html,body{height:100%;}
  body{
    margin:0;
    background:var(--bg);
    color:var(--text);
    font-family:var(--mono);
    font-size:13.5px;
    display:flex;
    flex-direction:column;
  }

  header{
    padding:14px 20px;
    border-bottom:1px solid var(--line);
    display:flex;
    align-items:center;
    gap:14px;
    flex-wrap:wrap;
    background:linear-gradient(180deg, #0d1210, #0b0f0d);
  }
  .brand{
    display:flex; align-items:baseline; gap:10px;
    font-weight:600; letter-spacing:.02em;
  }
  .brand .prompt{ color:var(--accent); }
  .brand .cursor{
    display:inline-block; width:8px; height:15px; background:var(--accent);
    margin-left:2px; animation: blink 1.1s steps(1) infinite; vertical-align:-2px;
  }
  @keyframes blink{ 50%{opacity:0;} }
  @media (prefers-reduced-motion: reduce){ .cursor{ animation:none; } }

  .status{
    display:flex; align-items:center; gap:6px;
    font-size:12px; color:var(--dim);
    margin-left:auto;
  }
  .dot{ width:8px; height:8px; border-radius:50%; background:var(--dim); }
  .dot.live{ background:var(--accent); box-shadow:0 0 6px var(--accent); }
  .dot.paused{ background:var(--amber); }
  .dot.error{ background:var(--red); }

  .controls{
    display:flex; align-items:center; gap:16px; flex-wrap:wrap;
    padding:10px 20px;
    border-bottom:1px solid var(--line);
    background:var(--panel);
  }
  .services{ display:flex; gap:8px; flex-wrap:wrap; }
  .svc-toggle{
    display:flex; align-items:center; gap:6px;
    padding:4px 10px; border:1px solid var(--line); border-radius:20px;
    cursor:pointer; user-select:none; font-size:12px; color:var(--dim);
    transition:border-color .15s, color .15s;
  }
  .svc-toggle input{ display:none; }
  .svc-toggle .swatch{ width:8px; height:8px; border-radius:50%; }
  .svc-toggle.active{ color:var(--text); border-color:currentColor; }

  button{
    font-family:var(--mono); font-size:12px;
    background:transparent; color:var(--text);
    border:1px solid var(--line); border-radius:6px;
    padding:6px 12px; cursor:pointer;
    transition:background .15s, border-color .15s;
  }
  button:hover{ border-color:var(--accent); }
  button:focus-visible{ outline:2px solid var(--accent); outline-offset:2px; }
  button.active{ color:var(--accent); border-color:var(--accent); }

  select{
    font-family:var(--mono); font-size:12px;
    background:var(--bg); color:var(--text);
    border:1px solid var(--line); border-radius:6px;
    padding:6px 10px; cursor:pointer;
  }
  select:focus-visible{ outline:2px solid var(--accent); outline-offset:2px; }
  .lookback-label{ font-size:11px; color:var(--dim); }

  #console{
    flex:1; overflow-y:auto;
    padding:14px 20px 40px;
  }
  .row{
    display:grid;
    grid-template-columns:70px 130px 1fr;
    gap:14px;
    padding:2px 0;
    line-height:1.55;
    border-bottom:1px solid rgba(255,255,255,0.02);
  }
  .row .t{ color:var(--dim); }
  .row .s{ font-weight:600; }
  .row .m{ white-space:pre-wrap; word-break:break-word; }
  .row.new{ animation: fadein .4s ease-out; }
  @keyframes fadein{ from{ background:rgba(94,255,156,0.08);} to{ background:transparent; } }
  @media (prefers-reduced-motion: reduce){ .row.new{ animation:none; } }

  .empty{ color:var(--dim); padding:30px 0; }

  footer{
    padding:8px 20px; border-top:1px solid var(--line);
    font-size:11px; color:var(--dim);
    display:flex; justify-content:space-between;
  }

  @media (max-width: 700px){
    .row{ grid-template-columns:60px 1fr; }
    .row .s{ grid-column:2; }
    .row .m{ grid-column:1 / -1; }
  }
</style>
</head>
<body>

<header>
  <div class="brand">
    <span class="prompt">mailcow@logs</span>:~$ tail -f<span class="cursor"></span>
  </div>
  <div class="status">
    <span class="dot" id="statusDot"></span>
    <span id="statusText">connessione…</span>
  </div>
</header>

<div class="controls">
  <div class="services" id="services"></div>
  <span class="lookback-label">Mostra a partire da:</span>
  <select id="lookbackSelect">
    <option value="0">Solo da adesso</option>
    <option value="5" selected>Ultimi 5 minuti</option>
    <option value="15">Ultimi 15 minuti</option>
    <option value="60">Ultima ora</option>
    <option value="1440">Ultime 24 ore</option>
  </select>
  <button id="restartBtn">↺ Riavvia</button>
  <button id="pauseBtn">⏸ Pausa</button>
  <button id="autoscrollBtn" class="active">↓ Autoscroll</button>
  <button id="clearBtn">✕ Pulisci</button>
</div>

<div id="console">
  <div class="empty">In attesa dei primi log…</div>
</div>

<footer>
  <span>Polling ogni <span id="intervalLabel"></span>s · endpoint locale, chiave API non esposta al browser</span>
  <span id="countLabel">0 righe</span>
</footer>

<script>
const SERVICES = <?php echo json_encode(AVAILABLE_SERVICES); ?>;
const POLL_INTERVAL_MS = 2000;
const MAX_ROWS = 1000;

const COLORS = {
  'postfix':        '#5eff9c',
  'dovecot':        '#7cc4ff',
  'rspamd-history': '#d99cff',
  'netfilter':      '#ff6b6b',
  'autodiscover':   '#ffb454',
  'sogo':           '#54c7ff',
  'api':            '#9aa8a0',
};

// Colori per l'esito dello scan antispam (campo "action" di rspamd)
const ACTION_COLORS = {
  'no action':      '#5eff9c', // ok, consegnata
  'add header':     '#ffb454', // sospetta, taggata
  'rewrite subject':'#ffb454',
  'greylist':       '#ffb454',
  'soft reject':    '#ff6b6b',
  'reject':         '#ff6b6b',
};
function colorForAction(action) {
  return ACTION_COLORS[action] || '#9aa8a0';
}

const state = {
  paused: false,
  autoscroll: true,
  seen: {},          // service -> Set of keys already shown
  since: {},         // service -> epoch dell'ultimo log già mostrato
  activeServices: new Set(SERVICES),
  totalRows: 0,
};
SERVICES.forEach(s => { state.seen[s] = new Set(); state.since[s] = null; });

const consoleEl = document.getElementById('console');
const statusDot = document.getElementById('statusDot');
const statusText = document.getElementById('statusText');
const servicesEl = document.getElementById('services');
const countLabel = document.getElementById('countLabel');
const lookbackSelect = document.getElementById('lookbackSelect');
document.getElementById('intervalLabel').textContent = (POLL_INTERVAL_MS / 1000).toFixed(1);

// --- costruzione toggle servizi ---
SERVICES.forEach(svc => {
  const label = document.createElement('label');
  label.className = 'svc-toggle active';
  label.style.color = COLORS[svc] || '#ffffff';
  label.innerHTML = `
    <input type="checkbox" checked data-service="${svc}">
    <span class="swatch" style="background:${COLORS[svc] || '#fff'}"></span>
    ${svc}
  `;
  const checkbox = label.querySelector('input');
  checkbox.addEventListener('change', () => {
    if (checkbox.checked) {
      state.activeServices.add(svc);
      label.classList.add('active');
    } else {
      state.activeServices.delete(svc);
      label.classList.remove('active');
    }
    applyServiceFilter();
  });
  servicesEl.appendChild(label);
});

function applyServiceFilter() {
  document.querySelectorAll('.row').forEach(row => {
    const svc = row.dataset.service;
    row.style.display = state.activeServices.has(svc) ? '' : 'none';
  });
}

// --- pausa / autoscroll / pulisci ---
document.getElementById('pauseBtn').addEventListener('click', (e) => {
  state.paused = !state.paused;
  e.target.textContent = state.paused ? '▶ Riprendi' : '⏸ Pausa';
  e.target.classList.toggle('active', state.paused);
  updateStatus();
});
document.getElementById('autoscrollBtn').addEventListener('click', (e) => {
  state.autoscroll = !state.autoscroll;
  e.target.classList.toggle('active', state.autoscroll);
});
document.getElementById('clearBtn').addEventListener('click', () => {
  consoleEl.innerHTML = '';
  state.totalRows = 0;
  countLabel.textContent = '0 righe';
});
document.getElementById('restartBtn').addEventListener('click', () => {
  consoleEl.innerHTML = '<div class="empty">In attesa dei primi log…</div>';
  state.totalRows = 0;
  countLabel.textContent = '0 righe';
  SERVICES.forEach(s => { state.seen[s] = new Set(); state.since[s] = null; });
});

function updateStatus(errorMsg) {
  if (errorMsg) {
    statusDot.className = 'dot error';
    statusText.textContent = errorMsg;
  } else if (state.paused) {
    statusDot.className = 'dot paused';
    statusText.textContent = 'in pausa';
  } else {
    statusDot.className = 'dot live';
    statusText.textContent = 'live';
  }
}

function addRow(service, entry) {
  const empty = consoleEl.querySelector('.empty');
  if (empty) empty.remove();

  const row = document.createElement('div');
  row.className = 'row new';
  row.dataset.service = service;
  row.style.display = state.activeServices.has(service) ? '' : 'none';
  const color = COLORS[service] || '#ffffff';

  const tEl = document.createElement('span');
  tEl.className = 't';
  tEl.textContent = entry.time;
  if (entry.epoch) {
    row.title = new Date(entry.epoch * 1000).toLocaleString('it-IT');
  }

  const sEl = document.createElement('span');
  sEl.className = 's';
  sEl.style.color = color;
  sEl.textContent = service;

  const mEl = document.createElement('span');
  mEl.className = 'm';

  if (entry.meta && entry.meta.action) {
    // Log rspamd-history: badge colorato con l'esito, poi il riepilogo multi-riga
    const badge = document.createElement('span');
    badge.textContent = entry.meta.action;
    badge.style.cssText = `
      display:inline-block; padding:1px 8px; border-radius:10px;
      font-size:11px; font-weight:600; margin-right:8px;
      color:#0b0f0d; background:${colorForAction(entry.meta.action)};
      vertical-align:1px;
    `;
    mEl.appendChild(badge);
    const textNode = document.createElement('span');
    textNode.textContent = entry.msg; // textContent = niente HTML injection
    mEl.appendChild(textNode);
  } else {
    mEl.textContent = entry.msg;
  }

  row.appendChild(tEl);
  row.appendChild(sEl);
  row.appendChild(mEl);
  consoleEl.appendChild(row);

  state.totalRows++;
  // Limita il numero di righe tenute nel DOM
  while (consoleEl.children.length > MAX_ROWS) {
    consoleEl.removeChild(consoleEl.firstChild);
  }
}

async function pollService(service) {
  let url = `?action=poll&service=${encodeURIComponent(service)}&count=200`;
  if (state.since[service] !== null) {
    url += `&since=${state.since[service]}`;
  } else {
    url += `&lookback=${encodeURIComponent(lookbackSelect.value)}`;
  }

  const res = await fetch(url);
  if (!res.ok) {
    const body = await res.json().catch(() => ({}));
    throw new Error(body.error || `HTTP ${res.status}`);
  }
  const data = await res.json();
  const seenSet = state.seen[service];

  // Il server ha già filtrato per data: qui facciamo solo un dedup di
  // sicurezza sulle chiavi, in caso di sovrapposizione tra due polling.
  for (const entry of data.entries) {
    if (!seenSet.has(entry.key)) {
      seenSet.add(entry.key);
      addRow(service, entry);
    }
  }

  // Avanziamo il puntatore temporale: il prossimo polling chiederà solo
  // log più recenti di questo istante.
  state.since[service] = data.latest_epoch ?? state.since[service] ?? data.server_time;

  // Limita la crescita infinita del set di chiavi viste
  if (seenSet.size > 5000) {
    const arr = Array.from(seenSet);
    state.seen[service] = new Set(arr.slice(-2000));
  }
}

async function pollAll() {
  if (state.paused) return;
  try {
    await Promise.all(SERVICES.map(pollService));
    updateStatus();
    countLabel.textContent = `${state.totalRows} righe`;
    if (state.autoscroll) {
      consoleEl.scrollTop = consoleEl.scrollHeight;
    }
  } catch (err) {
    updateStatus(err.message || 'errore di connessione');
  }
}

pollAll();
setInterval(pollAll, POLL_INTERVAL_MS);
</script>

</body>
</html>
