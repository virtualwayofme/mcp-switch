# MCP Switch

Mu-plugin WordPress che tiene **spento** l'accesso MCP finché non lo accendi tu, per un tempo limitato.

- **OFF (default):** le application password sono sospese (non cancellate) e le route REST `/mcp` e `/elementor/mcp` rispondono 403.
- **ON:** si accende dalla admin bar per X ore (default 3), prolungabile; poi si spegne da solo. La scadenza si verifica a ogni richiesta, senza wp-cron.
- Interruttore nella admin bar con il tempo residuo, pagina in **Impostazioni → MCP Switch**, solo amministratori.
- Le risposte MCP e di stato non vengono messe in cache (LiteSpeed incluso).

Requisiti: WordPress 6.9+, PHP 8.0+.

## Installazione

1. Scarica `mcp-switch.php` dall'[ultima release](https://github.com/virtualwayofme/mcp-switch/releases/latest).
2. Caricalo via FTP/File Manager in `wp-content/mu-plugins/` (crea la cartella se non c'è).
3. Non serve attivarlo: compare **MCP: OFF** nella admin bar.

## Aggiornamenti automatici

Due volte al giorno il plugin controlla l'ultima release di questo repository e, se c'è una versione più recente, **si sostituisce da solo**. Installa il file solo se:

- la firma Ed25519 (`mcp-switch.php.sig`) è valida per la chiave pubblica scritta nel plugin;
- la versione è più alta di quella installata (niente downgrade);
- il file è davvero MCP Switch e non ha errori di sintassi.

La sostituzione è atomica e la versione precedente resta in `mcp-switch.php.bak`. Se qualcosa va storto, rinomina il `.bak` in `mcp-switch.php` via FTP.

In **Impostazioni → MCP Switch → Aggiornamenti** vedi versione installata, ultima disponibile ed eventuali errori, puoi disattivare l'installazione automatica e forzare un controllo con **Controlla e installa ora**. Da terminale: `wp mcp-switch update`.

Serve che PHP possa scrivere in `wp-content/mu-plugins/`; altrimenti la pagina lo segnala e l'aggiornamento va fatto a mano.

## Opzioni in wp-config.php

```php
define( 'MCP_SWITCH_FORCE_OFF', true );       // Emergenza: sempre OFF.
define( 'MCP_SWITCH_DISABLE_UPDATES', true ); // Niente aggiornamenti automatici.
```

Altri prefissi REST da bloccare: filtro `mcp_switch_blocked_route_prefixes`.

## WP-CLI

```
wp mcp-switch status | on | extend | off | update
```

## Pubblicare una nuova versione

1. Alza il numero in `Version:` (intestazione) **e** in `const VERSION` dentro `mcp-switch.php`.
2. Fai commit.
3. Lancia `./release.sh` (facoltativo: `RELEASE_NOTES="..." ./release.sh`).

Lo script esegue i test, firma il file con la chiave privata in `~/.config/mcp-switch/ed25519.key`, crea il tag e la release con `mcp-switch.php` e `mcp-switch.php.sig` allegati.

La chiave privata **non deve mai finire nel repository**: senza di lei nessuno, nemmeno chi entrasse nell'account GitHub, può far installare codice sui siti. Tienine una copia di backup sicura: se la perdi, dovrai generare una nuova coppia di chiavi e aggiornare a mano tutti i siti.

## Test

```
php tests/smoke.php          # logica dello switch e dell'updater, senza WordPress
MCP_URL=https://sito.it/wp-json/mcp/mcp-adapter-default-server ./test-mcp.sh UTENTE
```

## Licenza

GPL-2.0-or-later.
