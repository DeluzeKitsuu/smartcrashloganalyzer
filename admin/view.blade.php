<div class="row">
    <div class="col-md-7">
        <div class="box box-primary">
            <div class="box-header with-border">
                <h3 class="box-title">Smart Crash &amp; Log Analyzer</h3>
            </div>
            <div class="box-body">
                <p>
                    The <strong>Smart Crash &amp; Log Analyzer</strong> extension is active across all <strong>Server Console</strong> pages.
                </p>
                <p class="text-muted">
                    It automatically detects crashes when a server unexpectedly transitions to <code>offline</code> or prints fatal error patterns in the console output, displaying root-cause summaries and fix steps directly to users.
                </p>
                <hr>
                <h4>Supported Automatic Detections:</h4>
                <ul>
                    <li><strong>Memory / OOM:</strong> Java Heap Space, Metaspace, GC Overhead, and Container Exit Code 137.</li>
                    <li><strong>Java Version Mismatch:</strong> Automatic class file version mapping (Java 8, 11, 16, 17, 21, 24).</li>
                    <li><strong>Mod &amp; Plugin Conflicts:</strong> Fabric, Forge, NeoForge, and Spigot/Paper missing dependencies &amp; mixin errors.</li>
                    <li><strong>Network &amp; Config:</strong> Port <code>BindException</code>, YAML/JSON/TOML syntax errors, and EULA prompts.</li>
                    <li><strong>Other Runtimes:</strong> Node.js (<code>Cannot find module</code>), Python (<code>ModuleNotFoundError</code>), Discord Intents, &amp; File Permissions.</li>
                </ul>
            </div>
        </div>
    </div>

    <div class="col-md-5">
        <div class="box box-info">
            <div class="box-header with-border">
                <h3 class="box-title">Panel Crash Statistics</h3>
            </div>
            <div class="box-body" id="crash-admin-stats">
                <p class="text-muted">Loading statistics...</p>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    fetch('/api/client/extensions/smartcrashloganalyzer/admin/stats', {
        headers: { 'Accept': 'application/json' }
    })
    .then(r => r.json())
    .then(res => {
        const d = res.data || {};
        const container = document.getElementById('crash-admin-stats');
        let topHtml = '';
        if (Array.isArray(d.top_causes) && d.top_causes.length > 0) {
            topHtml = '<h5><strong>Most Common Crash Causes:</strong></h5><ul>' +
                d.top_causes.map(item => `<li>${item.title} <span class="label label-danger">${item.total}x</span></li>`).join('') +
                '</ul>';
        }
        container.innerHTML = `
            <p><strong>Total Recorded Crash Reports:</strong> ${d.total_reports ?? 0}</p>
            <p><strong>Unresolved Reports:</strong> ${d.unresolved_reports ?? 0}</p>
            ${topHtml}
        `;
    })
    .catch(() => {
        document.getElementById('crash-admin-stats').innerHTML = '<p class="text-danger">Failed to load statistics.</p>';
    });
});
</script>