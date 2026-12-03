# Nexus POS — showcase excerpt

## What it is

Nexus POS is a point-of-sale system for small retail businesses in Mexico (hardware stores, farm supply, grocery, stationery and similar). It covers counter sales, inventory, purchasing, customers and store credit, layaways, cash-register sessions and end-of-shift counts, reports, and CFDI 4.0 electronic invoicing. It is local-first: a store can sell all day without internet. It ships two ways. One is a portable Windows install with embedded PHP and a SQLite database. The other is a store server running MariaDB/MySQL that several cash registers on the same LAN share. It is white-label, so the business name, logo and colors come from the database rather than the code. An optional AI assistant add-on answers business questions in plain Spanish.

## My role

I'm the lead developer and maintain the codebase. That covers the architecture, the dual database layer, the sales, inventory and cash-register logic, the CFDI integration, the AI assistant add-on, and the test and CI setup. The product is co-owned with a business partner.

## Tech stack

- **Backend:** PHP 8.2 (no framework), PDO over SQLite or MariaDB/MySQL
- **Frontend:** server-rendered PHP pages plus vanilla JavaScript calling JSON endpoints in `pages/ajax_*.php`
- **Invoicing:** CFDI 4.0 via a PAC (authorized certification provider) behind an interface, with FacturAPI as the current adapter
- **Multi-register / multi-branch:** shared MySQL on the LAN, a local SQLite mirror for degraded mode, and an event log with Lamport clocks for branch sync
- **AI add-on:** closed intent catalog, SQL run locally, and an LLM gateway used only to classify the question and narrate the answer
- **Dev / CI:** Docker (PHP 8.2 + Apache running rootless on port 8080), Caddy for local HTTPS, GitHub Actions running PHP, Python (pytest) and Node test suites. The full repo has about 990 test files.
- **Distribution (not included):** a Windows launcher and installer with an embedded PHP runtime

## Architecture

```mermaid
flowchart LR
    subgraph Register["Cash register (browser UI)"]
        UI["POS screen<br/>vanilla JS"]
    end

    subgraph App["PHP 8.2 app"]
        R["router.php<br/>static allowlist, path hardening"]
        P["pages/ajax_*.php<br/>JSON endpoints: auth, CSRF, permissions"]
        D["includes/<br/>domain logic: sales, inventory ledger,<br/>cash sessions, taxes, CFDI"]
        DB["includes/db.php<br/>engine selection + SQLiteCompatPDO"]
        A["asistente/<br/>intent catalog, local SQL, narration"]
    end

    subgraph Storage
        S[("SQLite<br/>portable mode")]
        M[("MariaDB/MySQL<br/>store server")]
        E[("SQLite mirror<br/>degraded mode")]
    end

    PAC["PAC (CFDI stamping)"]
    LLM["AI gateway<br/>classify + narrate only"]
    Peer["Other branches<br/>event log sync"]

    UI --> R --> P --> D --> DB
    P --> A --> DB
    DB --> S
    DB --> M
    DB -. server unreachable .-> E
    D -- invoice payload --> PAC
    A -- question + intent catalog --> LLM
    A -- projected result rows --> LLM
    D <-- sync events (Lamport clock) --> Peer
```

Every request goes through a fixed chain of guards before any page code runs: session, database, tunnel access, licensing, forced password change, the first-run setup wizard, then login and per-permission checks. Domain logic lives in `includes/`. Endpoints stay thin and call into it.

## Notable problems solved

1. **One SQL dialect, two engines.** The schema and queries are written in MySQL flavor. In portable mode `SQLiteCompatPDO` (`includes/db.php`) translates DDL and DML on the fly: `AUTO_INCREMENT`, `ENUM`, `INSERT IGNORE`, `CONCAT`, `NOW()`, `SHOW COLUMNS` and so on. That keeps one canonical schema (`db/install.sql`) instead of two drifting copies. `tests/sqlite_affinity/insert_ignore_test.php` pins the translator's behavior.

2. **Registers keep selling when the store server goes down.** In LAN mode each register connects to the shared MySQL server with a short timeout. If the server is unreachable, as opposed to misconfigured, `nx_bd_abrir_lan()` falls back to a local SQLite mirror and marks the session as degraded, and features that are unsafe without the server are gated off. See `includes/db.php`, `includes/espejo.php` and `includes/modo_multicaja.php`. The mirror deliberately never copies login tokens or sync bookkeeping.

3. **Checkout that can't double-charge.** Each sale attempt carries an idempotency key. A double Enter or a network retry returns the sale that was already recorded. If the lookup itself fails, the sale is refused instead of risking a second charge. Price level, discounts and promotions are re-derived on the server and never trusted from the payload. See `pages/ajax_process_sale.php` and `includes/venta_proceso.php`.

4. **Taxes stored to the cent at sale time.** Each line keeps a fiscal snapshot (taxable base, IVA, IEPS, exempt flag, tax object). Invoices and fiscal exports later read that snapshot, never the live product, so editing a product doesn't silently change past tax figures. Cent comparisons use integer cents to avoid float drift. See `includes/impuestos.php` and `includes/venta_proceso.php`.

5. **An inventory ledger that stays in step with stock.** Every stock change goes through `nx_inv_aplicar()` and records a movement with its source document. Kits are blocked from holding their own stock, and an opening-balance plan reconciles stock with the ledger for existing databases. See `includes/inventario_ledger.php`.

6. **Branch sync that converges.** Each branch writes events (`sync_log`) stamped with a Lamport clock and a globally unique id (`<register>-<local pk>`). Applying events is idempotent, and events that arrive before their dependencies are deferred and retried. `tests/sync/convergencia_test.php` checks that two registers applying the same events in different orders end in the same state. See `includes/sync/`.

7. **CFDI 4.0 invoicing behind a PAC interface.** `CfdiBuilder` builds individual invoices, global (public-at-large) invoices, payment complements (REP) and credit notes from the sale snapshot. The PAC sits behind `PacInterface`. The adapter tells test accounts from live ones, and the API key is stored encrypted, with only a hash of it recorded next to each stamped invoice. See `includes/cfdi/`, `includes/pac/`, `tests/cfdi/nota_credito_builder_test.php` and `tests/lib/cfdi_fixture.php`. No certificates or credentials are included.

8. **An AI assistant that never writes SQL.** The model only picks an intent from a closed catalog and fills typed parameters. The POS validates them, runs its own prewritten query locally, and sends back only the columns listed for narration (for example, unit cost never leaves the machine). The model then writes a short answer. No conversation is stored, and follow-ups carry only the previous intent and parameters, re-validated. See `asistente/includes/intents.php`, `orquestador.php`, `llm_client.php` and `consultas.php`, plus `tests/asistente/`.

9. **Cash sessions and blind counts.** Cashiers open and close their own register session. A close outside the configured tolerance is rolled back, and the cashier only learns that it didn't balance. The attempt is logged, and from then on every close in that session needs a supervisor's approval. See `includes/caja_sesiones.php`.

10. **A hardened router for PHP's built-in server.** In portable mode there's no Apache, so `.htaccess` doesn't apply. `router.php` and `includes/router_guard.php` block traversal, dotfiles, database and log files, NTFS alternate data streams, and Windows' silent trimming of trailing dots and spaces. Only an allowlist of static file types is served. See `tests/router/router_guard_test.php`.

## What's in this excerpt / what's left out

Included is a curated set of about 40 files, kept at their original paths. Code comments are in Spanish, as in the source. `includes/db.php` is cut down to the compatibility layer and the connection logic, and marked where code was removed. The excerpt shows the design; it isn't meant to run on its own. Many files require modules that aren't included.

Left out: licensing, the Windows launcher and installer, deployment secrets, customer-specific code and data, most migrations, the UI pages and assets, and most of the test suite.

## Resumen en español

Nexus POS es un punto de venta para comercios pequeños en México: ventas de mostrador, inventario, compras, clientes y crédito, apartados, cortes de caja, reportes y facturación CFDI 4.0. Funciona sin internet. Se instala en Windows como aplicación portable (PHP embebido + SQLite) o como servidor de tienda con MariaDB/MySQL para varias cajas en red. Es marca blanca y tiene un complemento opcional de asistente con IA.

Soy el desarrollador principal y mantengo el código. Este extracto muestra la capa de datos que corre igual en SQLite y MySQL, el modo degradado cuando la caja pierde el servidor, el cobro idempotente con desglose fiscal al centavo, el kárdex de inventario, la sincronización entre sucursales con relojes de Lamport, la generación de CFDI detrás de una interfaz de PAC, y el asistente de IA de intenciones cerradas: el modelo solo clasifica y narra, el SQL corre en la máquina y no se guarda la conversación. Se omiten el licenciamiento, los secretos de despliegue y el código específico de clientes.

---

Curated excerpt of a private codebase, shared for portfolio review. © Daniel Zamudio. All rights reserved.
