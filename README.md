# Mailcow Live Logs

Monitor "live" per i log di [Mailcow](https://mailcow.email) tramite la sua API ufficiale — via terminale (Python o PHP) o come pagina web con dashboard in stile console.

Nessuna dipendenza da Docker, syslog o accesso SSH al server: basta una API key di Mailcow.

## ✨ Funzionalità

- **Polling ravvicinato** (1–2s) su più servizi contemporaneamente: `postfix`, `dovecot`, `rspamd-history`, `netfilter`, `autodiscover`, `sogo`, `api`
- **Filtro temporale**: mostra solo i log da un certo istante in poi (es. ultimi 5 minuti, ultima ora), niente storico "vecchio" a ogni refresh
- **Formattazione leggibile per rspamd-history**: mittente → destinatario, oggetto, punteggio spam/soglia, IP, simboli di scoring più rilevanti — invece del JSON grezzo
- **Output colorato** per servizio, con badge dedicato per l'esito antispam (`no action` / `add header` / `greylist` / `reject`)
- Tre modalità d'uso: script CLI in **Python**, script CLI in **PHP**, oppure **dashboard web** (PHP, un solo file, nessun framework)

## 📦 Cosa contiene

| File | Descrizione |
|---|---|
| `mailcow_live_logs.py` | Script CLI Python, output stile `tail -f` colorato |
| `mailcow_live_logs.php` | Stesso script in PHP, per chi non ha/vuole Python |
| `mailcow_live_logs_web.php` | Dashboard web (backend + frontend in un unico file), con filtri, pausa, autoscroll |

## 🔑 Requisiti

- Un'istanza Mailcow con API abilitata
- Una API key generata da **Configuration → Access → Edit administrator details → API** (basta una chiave **read-only** per la sola lettura dei log)
- Python 3 + `requests`, oppure PHP CLI/webserver con estensione `curl`

## 🚀 Uso rapido

### CLI (Python)

```bash
pip install requests
export MAILCOW_URL="https://tuomail.dominio.it"
export MAILCOW_API_KEY="xxxxxxxxxxxxxxxx"
python3 mailcow_live_logs.py
```

### CLI (PHP)

```bash
export MAILCOW_URL="https://tuomail.dominio.it"
export MAILCOW_API_KEY="xxxxxxxxxxxxxxxx"
php mailcow_live_logs.php
```

Entrambi supportano parametri opzionali: `--services`, `--interval`, `--count`.

### Dashboard web

1. Carica `mailcow_live_logs_web.php` su un webserver con PHP + curl
2. Configura in cima al file:
   ```php
   const MAILCOW_URL     = 'https://tuomail.dominio.it';
   const MAILCOW_API_KEY = 'la-tua-api-key';
   const BASIC_AUTH_USER = 'admin';
   const BASIC_AUTH_PASS = 'cambia-questa-password';
   ```
3. Apri `https://tuoserver/mailcow_live_logs_web.php`

## ⚠️ Sicurezza

- La dashboard web include **HTTP Basic Auth attiva di default** — cambia utente/password prima di pubblicarla, o mettila dietro VPN/reverse proxy con auth
- L'API key resta sempre lato server: il browser non la vede mai (la pagina PHP fa da proxy verso l'API di Mailcow)
- Usa sempre HTTPS in produzione

## 📄 Licenza

MIT — usa, modifica e distribuisci liberamente.
