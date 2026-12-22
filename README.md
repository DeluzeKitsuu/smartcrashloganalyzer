<div align="center">
  <img src="./icon.jpg" alt="Smart Crash & Log Analyzer Icon" width="110" height="110" style="border-radius: 18px;" />
  <h1>Smart Crash &amp; Log Analyzer</h1>
  <p>
    A Pterodactyl Blueprint extension that automatically scans server console logs upon crashes (<strong>OutOfMemoryError</strong>, <strong>Java version mismatch</strong>, <strong>mod/plugin conflicts</strong>, <strong>port bind errors</strong>, and more) and displays root-cause summaries with actionable fix suggestions directly in the console UI.
  </p>

  <p>
    <img src="https://img.shields.io/badge/Version-1.0.0-06b6d4?style=for-the-badge" alt="Version 1.0.0" />
    <img src="https://img.shields.io/badge/Blueprint-beta--2026--08-6366f1?style=for-the-badge" alt="Blueprint Target" />
    <img src="https://img.shields.io/badge/License-MIT-10b981?style=for-the-badge" alt="MIT License" />
  </p>
</div>

---

## ✨ Features

- **⚡ Real-Time Auto-Crash Detection**
  - Monitors live console WebSocket streams and server power state transitions (`starting`/`running` → `offline`).
  - Automatically triggers log analysis after a 3.5-second stack trace flush delay whenever an unexpected shutdown or fatal error pattern is detected.
  - Built-in cooldown and duplicate suppression to prevent redundant alerts.

- **🔍 Deep Log Inspection & Manual Scan**
  - Automatically reads `/logs/latest.log` (when present on Java/Minecraft servers) alongside the live console buffer for other runtimes (Node.js, Python, Discord bots, FiveM, Rust, etc.).
  - Includes a one-click **Scan Logs Now** button right above the server console terminal.

- **🩺 Root-Cause Diagnosis & Actionable Fix Steps**
  - Extracts the exact matched error lines from your logs for immediate context.
  - Displays clear, step-by-step troubleshooting instructions directly inside a diagnosis card in the console UI.

- **📜 Per-Server Crash History & Admin Overview**
  - Stores crash reports in the database so crashes that occur while you are offline are ready to review as soon as you open the console.
  - Supports **Mark Resolved**, a collapsible per-server **History** drawer, and an **Admin Extension** dashboard showing panel-wide crash statistics and top crash causes.

---

## 🧠 Supported Automatic Detections

- **Memory / OOM:** `OutOfMemoryError`, Java Heap Space, Metaspace, GC Overhead, and Container OOM Kill (`Exit code 137`).
- **Java Version Mismatch:** Maps `UnsupportedClassVersionError` class file versions (`52.0` → Java 8, `55.0` → Java 11, `60.0` → Java 16, `61.0` → Java 17, `65.0` → Java 21, `68.0` → Java 24).
- **Mod & Plugin Conflicts:** Fabric/Quilt incompatible mods & missing dependencies, Forge/NeoForge missing libraries & client-side Mixin crashes, and Spigot/Paper/Purpur `UnknownDependencyException`.
- **Network & Configuration:** Port `BindException` / `EADDRINUSE`, YAML/JSON/TOML syntax errors, and unaccepted Minecraft `eula.txt`.
- **World & Other Runtimes:** Watchdog tick timeouts, corrupted `session.lock` / `level.dat`, missing Node.js (`Cannot find module`) or Python (`ModuleNotFoundError`) packages, Discord Privileged Gateway Intents, and file permission errors (`EACCES` / `AccessDeniedException`).

---

## 📋 Requirements

- **Pterodactyl Panel** (`v1.11+`)
- **Blueprint Framework** (`beta-2026-08` or compatible)

---

## 🚀 Installation

1. Download the latest `smartcrashloganalyzer.blueprint` file from the [Releases](https://github.com/DeluzeKitsuu/smartcrashloganalyzer/releases) page.
2. Upload `smartcrashloganalyzer.blueprint` to your Pterodactyl root directory (`/var/www/pterodactyl`).
3. Navigate to your Pterodactyl directory and install the extension using Blueprint:
   ```bash
   cd /var/www/pterodactyl
   blueprint -install smartcrashloganalyzer