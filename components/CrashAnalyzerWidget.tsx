import React, { useCallback, useEffect, useRef, useState } from 'react';
import { ServerContext } from '@/state/server';
import http from '@/api/http';
import { FontAwesomeIcon } from '@fortawesome/react-fontawesome';
import {
    faShieldAlt,
    faExclamationTriangle,
    faSearch,
    faCheckCircle,
    faHistory,
    faTrash,
    faLightbulb,
    faTerminal,
    faTimes,
} from '@fortawesome/free-solid-svg-icons';

interface CrashReport {
    id: number;
    server_id: number;
    rule_key: string;
    severity: 'critical' | 'warning' | 'info';
    title: string;
    summary: string;
    matched_log: string | null;
    suggestions: string[];
    is_resolved: boolean | number;
    created_at: string;
}

const FATAL_TRIGGERS = [
    /OutOfMemoryError/i,
    /UnsupportedClassVersionError/i,
    /Incompatible mods found/i,
    /Missing or unsupported mandatory dependencies/i,
    /Mixin apply failed/i,
    /FAILED TO BIND TO PORT/i,
    /Address already in use/i,
    /EADDRINUSE/i,
    /Minecraft has crashed/i,
    /A single server tick took/i,
    /Cannot find module/i,
    /ModuleNotFoundError/i,
    /Used disallowed intents/i,
];

export default () => {
    const uuid = ServerContext.useStoreState((state) => state.server.data?.uuid);
    const status = ServerContext.useStoreState((state) => state.status.value);
    const instance = ServerContext.useStoreState((state) => state.socket.instance);

    const [reports, setReports] = useState<CrashReport[]>([]);
    const [scanning, setScanning] = useState(false);
    const [scanNotice, setScanNotice] = useState<string | null>(null);
    const [showHistory, setShowHistory] = useState(false);

    // Stores the latest 300 lines of console output in browser memory
    const logBufferRef = useRef<string[]>([]);
    const prevStatusRef = useRef<string | null>(null);
    const debounceTimerRef = useRef<ReturnType<typeof setTimeout> | null>(null);
    const lastAutoScanAtRef = useRef<number>(0);

    const fetchReports = useCallback(async () => {
        if (!uuid) return;
        try {
            const res = await http.get(`/api/client/extensions/smartcrashloganalyzer/servers/${uuid}/reports`);
            setReports(res.data?.data || []);
        } catch (err) {
            console.error('[SmartCrashAnalyzer] Failed to fetch crash reports:', err);
        }
    }, [uuid]);

    useEffect(() => {
        fetchReports();
    }, [fetchReports]);

    const runLogAnalysis = useCallback(
        async (isManual = false) => {
            if (!uuid || scanning) return;

            setScanning(true);
            if (isManual) setScanNotice(null);

            try {
                let combinedLog = logBufferRef.current.join('\n');

                // Attempt to fetch /logs/latest.log for Java/Minecraft servers (silently ignore if 404)
                try {
                    const fileRes = await http.get(`/api/client/servers/${uuid}/files/contents`, {
                        params: { file: '/logs/latest.log' },
                        transformResponse: [(data) => data],
                    });
                    if (typeof fileRes.data === 'string' && fileRes.data.trim().length > 0) {
                        const tailLatestLog = fileRes.data.slice(-80000);
                        combinedLog = `${tailLatestLog}\n\n--- LIVE CONSOLE BUFFER ---\n${combinedLog}`;
                    }
                } catch {
                    // Not a server with /logs/latest.log; proceed with live console buffer
                }

                if (!combinedLog.trim()) {
                    if (isManual) {
                        setScanNotice('No console log output available to scan yet.');
                    }
                    return;
                }

                const res = await http.post(
                    `/api/client/extensions/smartcrashloganalyzer/servers/${uuid}/analyze`,
                    {
                        log_content: combinedLog.slice(-200000),
                        source: isManual ? 'manual' : 'auto',
                    }
                );

                if (res.data?.detected) {
                    await fetchReports();
                    if (isManual) {
                        setScanNotice(null);
                    }
                } else if (isManual) {
                    setScanNotice('Scan complete: No crash indicators or critical errors detected.');
                }
            } catch (err) {
                console.error('[SmartCrashAnalyzer] Error during log scan:', err);
                if (isManual) {
                    setScanNotice('Failed to run log scan.');
                }
            } finally {
                setScanning(false);
            }
        },
        [uuid, scanning, fetchReports]
    );

    const scheduleAutoScan = useCallback(() => {
        const now = Date.now();
        // Enforce a 15-second cooldown between automatic scans to avoid API spam
        if (now - lastAutoScanAtRef.current < 15000) return;

        if (debounceTimerRef.current) {
            clearTimeout(debounceTimerRef.current);
        }

        // Wait 3.5 seconds so the full stack trace finishes printing to console
        debounceTimerRef.current = setTimeout(() => {
            lastAutoScanAtRef.current = Date.now();
            runLogAnalysis(false);
        }, 3500);
    }, [runLogAnalysis]);

    // Listen to real-time console WebSocket output
    useEffect(() => {
        if (!instance) return;

        const handleConsoleOutput = (line: string) => {
            // Strip ANSI color codes for accurate regex matching
            const cleanLine = line.replace(/\u001b\[[0-9;]*m/g, '');
            logBufferRef.current.push(cleanLine);
            if (logBufferRef.current.length > 300) {
                logBufferRef.current.shift();
            }

            if (FATAL_TRIGGERS.some((regex) => regex.test(cleanLine))) {
                scheduleAutoScan();
            }
        };

        instance.addListener('console output', handleConsoleOutput);
        return () => {
            instance.removeListener('console output', handleConsoleOutput);
        };
    }, [instance, scheduleAutoScan]);

    // Detect unexpected server shutdown transitions (starting/running -> offline)
    useEffect(() => {
        const prev = prevStatusRef.current;
        if ((prev === 'running' || prev === 'starting') && status === 'offline') {
            scheduleAutoScan();
        }
        prevStatusRef.current = status || null;
    }, [status, scheduleAutoScan]);

    const handleResolve = async (id: number) => {
        if (!uuid) return;
        try {
            await http.patch(`/api/client/extensions/smartcrashloganalyzer/servers/${uuid}/reports/${id}/resolve`);
            setReports((prev) =>
                prev.map((r) => (r.id === id ? { ...r, is_resolved: true } : r))
            );
        } catch (err) {
            console.error('[SmartCrashAnalyzer] Failed to mark report as resolved:', err);
        }
    };

    const handleClearHistory = async () => {
        if (!uuid || !window.confirm('Delete all crash analysis history for this server?')) return;
        try {
            await http.delete(`/api/client/extensions/smartcrashloganalyzer/servers/${uuid}/reports`);
            setReports([]);
            setShowHistory(false);
        } catch (err) {
            console.error('[SmartCrashAnalyzer] Failed to clear history:', err);
        }
    };

    const activeReport = reports.find((r) => !Boolean(r.is_resolved)) || null;

    return (
        <div className="w-full mb-4 space-y-3">
            {/* Top Status & Action Bar */}
            <div className="flex flex-wrap items-center justify-between gap-2 px-4 py-2.5 rounded bg-neutral-800 border border-neutral-700 shadow-sm">
                <div className="flex items-center space-x-2.5">
                    <FontAwesomeIcon
                        icon={activeReport ? faExclamationTriangle : faShieldAlt}
                        className={activeReport ? 'text-red-400' : 'text-cyan-400'}
                    />
                    <span className="text-xs font-semibold text-neutral-100 tracking-wide">
                        Smart Crash &amp; Log Analyzer
                    </span>
                    <span
                        className={`px-2 py-0.5 rounded-full text-[10px] font-medium border ${
                            activeReport
                                ? 'bg-red-500 bg-opacity-15 text-red-300 border-red-500 border-opacity-40'
                                : 'bg-emerald-500 bg-opacity-15 text-emerald-300 border-emerald-500 border-opacity-40'
                        }`}
                    >
                        {activeReport ? 'Crash Detected' : 'Auto-Scan Active'}
                    </span>
                </div>

                <div className="flex items-center space-x-2">
                    {reports.length > 0 && (
                        <button
                            type="button"
                            onClick={() => setShowHistory((v) => !v)}
                            className="inline-flex items-center space-x-1.5 px-2.5 py-1.5 rounded bg-neutral-700 hover:bg-neutral-600 text-neutral-200 text-xs transition"
                        >
                            <FontAwesomeIcon icon={faHistory} />
                            <span>History ({reports.length})</span>
                        </button>
                    )}

                    <button
                        type="button"
                        disabled={scanning}
                        onClick={() => runLogAnalysis(true)}
                        className="inline-flex items-center space-x-1.5 px-3 py-1.5 rounded bg-cyan-600 hover:bg-cyan-500 disabled:opacity-50 text-white text-xs font-semibold transition"
                    >
                        <FontAwesomeIcon icon={faSearch} spin={scanning} />
                        <span>{scanning ? 'Scanning Logs...' : 'Scan Logs Now'}</span>
                    </button>
                </div>
            </div>

            {/* Manual Scan Notice (When Clean / No Errors Found) */}
            {scanNotice && (
                <div className="flex items-center justify-between px-4 py-2.5 rounded bg-neutral-800 border border-neutral-700 border-l-4 border-l-emerald-500 text-xs text-neutral-200">
                    <div className="flex items-center space-x-2">
                        <FontAwesomeIcon icon={faCheckCircle} className="text-emerald-400" />
                        <span>{scanNotice}</span>
                    </div>
                    <button
                        type="button"
                        onClick={() => setScanNotice(null)}
                        className="text-neutral-400 hover:text-neutral-200"
                    >
                        <FontAwesomeIcon icon={faTimes} />
                    </button>
                </div>
            )}

            {/* Primary Diagnosis Card (Automatically Shown When a Crash Is Detected) */}
            {activeReport && (
                <div
                    className={`rounded bg-neutral-800 border border-neutral-700 shadow-md overflow-hidden border-l-4 ${
                        activeReport.severity === 'critical'
                            ? 'border-l-red-500'
                            : 'border-l-amber-500'
                    }`}
                >
                    <div className="flex flex-wrap items-center justify-between gap-2 px-4 py-3 bg-neutral-900 bg-opacity-60 border-b border-neutral-700">
                        <div className="flex items-center space-x-2.5">
                            <span
                                className={`px-2 py-0.5 rounded text-[10px] font-bold uppercase ${
                                    activeReport.severity === 'critical'
                                        ? 'bg-red-600 text-white'
                                        : 'bg-amber-500 text-neutral-900'
                                }`}
                            >
                                {activeReport.severity}
                            </span>
                            <h4 className="text-sm font-bold text-neutral-100">
                                {activeReport.title}
                            </h4>
                        </div>

                        <button
                            type="button"
                            onClick={() => handleResolve(activeReport.id)}
                            className="inline-flex items-center space-x-1.5 px-3 py-1 rounded bg-emerald-600 hover:bg-emerald-500 text-white text-xs font-semibold transition"
                        >
                            <FontAwesomeIcon icon={faCheckCircle} />
                            <span>Mark Resolved</span>
                        </button>
                    </div>

                    <div className="p-4 space-y-3 text-xs">
                        {/* Root Cause Summary */}
                        <div>
                            <p className="font-semibold text-neutral-300 uppercase tracking-wider text-[11px] mb-1">
                                Root Cause Summary:
                            </p>
                            <p className="text-neutral-200 leading-relaxed">{activeReport.summary}</p>
                        </div>

                        {/* Matched Log Snippet */}
                        {activeReport.matched_log && (
                            <div>
                                <p className="font-semibold text-neutral-400 uppercase tracking-wider text-[11px] mb-1 flex items-center space-x-1.5">
                                    <FontAwesomeIcon icon={faTerminal} />
                                    <span>Matched Error Log:</span>
                                </p>
                                <pre className="p-2.5 rounded bg-neutral-950 border border-neutral-700 text-red-300 font-mono text-[11px] overflow-x-auto whitespace-pre-wrap">
                                    {activeReport.matched_log}
                                </pre>
                            </div>
                        )}

                        {/* Actionable Fix Suggestions */}
                        {activeReport.suggestions.length > 0 && (
                            <div className="p-3 rounded bg-neutral-900 border border-neutral-700">
                                <p className="font-semibold text-cyan-400 uppercase tracking-wider text-[11px] mb-1.5 flex items-center space-x-1.5">
                                    <FontAwesomeIcon icon={faLightbulb} />
                                    <span>Suggested Fixes:</span>
                                </p>
                                <ol className="list-decimal list-inside space-y-1 text-neutral-200 leading-relaxed">
                                    {activeReport.suggestions.map((step, i) => (
                                        <li key={i}>{step}</li>
                                    ))}
                                </ol>
                            </div>
                        )}
                    </div>
                </div>
            )}

            {/* Past Crash History Drawer */}
            {showHistory && reports.length > 0 && (
                <div className="rounded bg-neutral-800 border border-neutral-700 p-4 space-y-2.5">
                    <div className="flex items-center justify-between">
                        <span className="text-xs font-semibold text-neutral-200">
                            Server Crash Detection History
                        </span>
                        <button
                            type="button"
                            onClick={handleClearHistory}
                            className="inline-flex items-center space-x-1 text-xs text-red-400 hover:text-red-300"
                        >
                            <FontAwesomeIcon icon={faTrash} />
                            <span>Clear History</span>
                        </button>
                    </div>

                    <div className="space-y-2 max-h-56 overflow-y-auto pr-1">
                        {reports.map((item) => (
                            <div
                                key={item.id}
                                className="p-2.5 rounded bg-neutral-900 border border-neutral-700 text-xs flex items-start justify-between gap-3"
                            >
                                <div>
                                    <div className="flex items-center gap-2">
                                        <span className="font-semibold text-neutral-100">
                                            {item.title}
                                        </span>
                                        {Boolean(item.is_resolved) && (
                                            <span className="px-1.5 py-0.5 text-[10px] rounded bg-neutral-700 text-neutral-300">
                                                Resolved
                                            </span>
                                        )}
                                    </div>
                                    <p className="text-neutral-400 mt-0.5">{item.summary}</p>
                                    <span className="text-[10px] text-neutral-500">
                                        {item.created_at}
                                    </span>
                                </div>
                            </div>
                        ))}
                    </div>
                </div>
            )}
        </div>
    );
};