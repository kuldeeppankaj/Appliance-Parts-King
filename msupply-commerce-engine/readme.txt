=== mSupply Commerce Engine ===
Tags: woocommerce, msupply, inventory, sync, b2b, pricing
Requires at least: 5.8
Tested up to: 6.5
Requires PHP: 7.4
WC requires at least: 6.0
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Enterprise-grade WooCommerce integration with mSupply: large inventory imports, daily supplier price file processing, real-time inventory validation, order placement, and queue-based sync.

== Description ==

mSupply Commerce Engine is a scalable WordPress + WooCommerce plugin built to handle 600k+ product records, daily supplier price file ingestion, queue-based background processing, real-time inventory validation at checkout, and bi-directional sync with mSupply APIs.

== Phase Roadmap ==

* Phase 1 — Plugin core, PSR-4 architecture, system health checker, admin dashboard, custom database schema.
* Phase 2 — Import engine (CSV/Excel/SFTP), batch processing.
* Phase 3 — Product sync with WooCommerce + variation handling.
* Phase 4 — mSupply REST client, order placement, retry/backoff.
* Phase 5 — Real-time inventory validation, queue workers, cron jobs.
* Phase 6 — Reporting, alerting, audit logs.

== Changelog ==

= 1.0.0 =
* Phase 1: Plugin architecture, system health checker, dashboard, database schema (8 tables with composite indexes).
