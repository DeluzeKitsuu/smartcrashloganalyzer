<?php

namespace Pterodactyl\BlueprintFramework\Extensions\smartcrashloganalyzer;

class LogAnalyzerService
{
    /**
     * Maps Java class file major version numbers to required Java release versions.
     */
    private static function mapJavaClassVersion(int $major): string
    {
        return match ($major) {
            52 => 'Java 8',
            55 => 'Java 11',
            60 => 'Java 16',
            61 => 'Java 17',
            65 => 'Java 21',
            68 => 'Java 24',
            default => "Java (Class File {$major}.0)",
        };
    }

    /**
     * Extracts surrounding log lines around the first matching pattern for diagnostic evidence.
     */
    private static function extractContextLines(string $log, string $pattern, int $contextLines = 3): string
    {
        $lines = preg_split("/\r\n|\n|\r/", $log) ?: [];
        foreach ($lines as $idx => $line) {
            if (@preg_match($pattern, $line)) {
                $start = max(0, $idx - 1);
                $slice = array_slice($lines, $start, $contextLines + 1);
                return mb_substr(implode("\n", $slice), 0, 700);
            }
        }
        return '';
    }

    /**
     * Analyzes raw log content and returns a structured diagnosis if a crash/error pattern is found.
     *
     * @return array{
     *   detected: bool,
     *   rule_key?: string,
     *   severity?: string,
     *   title?: string,
     *   summary?: string,
     *   matched_log?: string,
     *   suggestions?: array<int, string>
     * }
     */
    public static function analyze(string $rawLog): array
    {
        $log = trim($rawLog);
        if ($log === '') {
            return ['detected' => false];
        }

        // 1. Java Version Mismatch (UnsupportedClassVersionError)
        if (preg_match('/UnsupportedClassVersionError:.*class file version (\d+)\.0/i', $log, $m)) {
            $classVer = (int) $m[1];
            $requiredJava = self::mapJavaClassVersion($classVer);

            return [
                'detected' => true,
                'rule_key' => 'java_version_mismatch',
                'severity' => 'critical',
                'title' => "Java Version Mismatch (Requires {$requiredJava})",
                'summary' => "The server or one of its plugins/mods was compiled with {$requiredJava} (class version {$classVer}.0), while the active Java runtime is older.",
                'matched_log' => self::extractContextLines($log, '/UnsupportedClassVersionError/i', 3),
                'suggestions' => [
                    "Open the Startup tab in your panel and switch the Docker Image to {$requiredJava}.",
                    "Alternatively, downgrade the plugin or mod triggering this error to a build compatible with your current Java version.",
                    "Restart the server after saving the Docker Image change.",
                ],
            ];
        }

        // 2. OutOfMemoryError / Container OOM Kill (Exit Code 137)
        if (preg_match('/(java\.lang\.OutOfMemoryError|Java heap space|GC overhead limit exceeded|Metaspace|Exit code 137|killed by OOM)/i', $log, $m)) {
            $detail = $m[1];
            return [
                'detected' => true,
                'rule_key' => 'out_of_memory',
                'severity' => 'critical',
                'title' => 'Out of Memory (OutOfMemoryError / OOM Kill)',
                'summary' => "The server process was terminated because RAM usage exceeded the container memory allocation ({$detail}).",
                'matched_log' => self::extractContextLines($log, '/(OutOfMemoryError|Exit code 137|killed by OOM)/i', 3),
                'suggestions' => [
                    'Reduce memory load: lower view-distance / simulation-distance in server.properties, or remove heavy unused plugins/mods.',
                    'Ensure startup flags leave sufficient container memory overhead (reserve 1–1.5 GB below your total container RAM limit).',
                    'If your player count or modpack legitimately requires more memory, upgrade your server RAM allocation.',
                ],
            ];
        }

        // 3. Fabric / Quilt Mod Dependency or Conflict
        if (preg_match('/Incompatible mods found!|Could not find required mod:\s*([^\s\r\n]+)|Mod \'([^\']+)\'.*requires.*mod \'([^\']+)\'/i', $log, $m)) {
            $modTarget = $m[1] ?? $m[3] ?? 'required mod';
            return [
                'detected' => true,
                'rule_key' => 'fabric_mod_conflict',
                'severity' => 'critical',
                'title' => "Fabric Mod Conflict / Missing Dependency ({$modTarget})",
                'summary' => "Fabric Loader failed to initialize the server due to incompatible mods or a missing required dependency ({$modTarget}).",
                'matched_log' => self::extractContextLines($log, '/(Incompatible mods found|Could not find required mod|requires.*mod)/i', 5),
                'suggestions' => [
                    'Check the exact mod IDs and version constraints listed in the matched log snippet above.',
                    'Open File Manager -> /mods and upload the missing dependency (such as Fabric API, Cloth Config, or the listed library).',
                    'Verify that all mods in /mods match your exact Minecraft and Fabric Loader versions.',
                ],
            ];
        }

        // 4. Forge / NeoForge Missing Dependency or Mixin Crash
        if (preg_match('/Missing or unsupported mandatory dependencies:|Mod ID:\s*\'([^\']+)\',\s*Requested by:\s*\'([^\']+)\'|Mixin apply failed\s+([^\s]+)/i', $log, $m)) {
            $info = !empty($m[1]) ? "Mod '{$m[1]}' requested by '{$m[2]}'" : ($m[3] ?? 'Forge/NeoForge Mod');
            return [
                'detected' => true,
                'rule_key' => 'forge_mod_error',
                'severity' => 'critical',
                'title' => "Mod Dependency / Mixin Failure ({$info})",
                'summary' => 'Forge/NeoForge detected a missing library dependency or failed to apply a Mixin patch during startup.',
                'matched_log' => self::extractContextLines($log, '/(Missing or unsupported mandatory|Requested by:|Mixin apply failed)/i', 5),
                'suggestions' => [
                    'Upload the missing library mod listed under Requested by / Missing dependencies into your /mods folder.',
                    'If the failure comes from Mixin apply failed, a client-only mod (e.g., Oculus, Sodium, Rubidium, or a client minimap) was likely uploaded to the server—remove client-side mods from /mods.',
                ],
            ];
        }

        // 5. Spigot / Paper / Purpur Plugin Dependency or Load Error
        if (preg_match('/UnknownDependencyException:.*\[([^\]]+)\]|Could not load \'([^\']+)\' in folder \'plugins\'/i', $log, $m)) {
            $target = $m[1] ?? $m[2] ?? 'Plugin';
            return [
                'detected' => true,
                'rule_key' => 'bukkit_plugin_error',
                'severity' => 'warning',
                'title' => "Failed to Load Plugin ({$target})",
                'summary' => "A plugin failed to load due to a missing dependency or incompatible server API version ({$target}).",
                'matched_log' => self::extractContextLines($log, '/(UnknownDependencyException|Could not load .* in folder)/i', 4),
                'suggestions' => [
                    'Install the required dependency plugin (such as Vault, PlaceholderAPI, or ProtocolLib) into the /plugins folder.',
                    'Confirm that the plugin .jar supports your current Minecraft server version.',
                ],
            ];
        }

        // 6. Port Already in Use (BindException / EADDRINUSE)
        if (preg_match('/(FAILED TO BIND TO PORT|Address already in use|EADDRINUSE)/i', $log)) {
            return [
                'detected' => true,
                'rule_key' => 'port_bind_error',
                'severity' => 'critical',
                'title' => 'Port Already in Use / Failed to Bind Port',
                'summary' => 'The application attempted to bind to a network port that is already occupied or does not match your Pterodactyl allocation.',
                'matched_log' => self::extractContextLines($log, '/(FAILED TO BIND TO PORT|Address already in use|EADDRINUSE)/i', 3),
                'suggestions' => [
                    'Open the Network tab to check the primary Port assigned to your server.',
                    'Ensure server-port in server.properties (or your application config) matches the assigned port exactly, and leave server-ip blank (0.0.0.0).',
                ],
            ];
        }

        // 7. Invalid YAML / JSON / TOML Configuration Syntax
        if (preg_match('/(YAMLException|ScannerException|ParserException|JsonSyntaxException|TomlParsingException|while parsing a block mapping)/i', $log)) {
            return [
                'detected' => true,
                'rule_key' => 'config_syntax_error',
                'severity' => 'warning',
                'title' => 'Configuration File Syntax Error (YAML / JSON / TOML)',
                'summary' => 'The server failed to parse a configuration file due to invalid indentation, unclosed quotes, or malformed syntax.',
                'matched_log' => self::extractContextLines($log, '/(YAMLException|ScannerException|ParserException|JsonSyntaxException|TomlParsingException)/i', 4),
                'suggestions' => [
                    'Check the file name and line number referenced in the matched error log above.',
                    'In .yml files, never use Tab characters—use spaces for indentation and verify that all quotes and colons are properly formatted.',
                ],
            ];
        }

        // 8. Minecraft EULA Not Accepted
        if (preg_match('/You need to agree to the EULA in order to run the server/i', $log)) {
            return [
                'detected' => true,
                'rule_key' => 'eula_not_accepted',
                'severity' => 'warning',
                'title' => 'Minecraft EULA Not Accepted',
                'summary' => 'The server stopped immediately because eula=true has not been set in eula.txt.',
                'matched_log' => self::extractContextLines($log, '/agree to the EULA/i', 2),
                'suggestions' => [
                    'Open File Manager, edit eula.txt, change eula=false to eula=true, and save the file.',
                    'Start your server again.',
                ],
            ];
        }

        // 9. Watchdog Tick Timeout / Corrupted Session Lock
        if (preg_match('/(A single server tick took .* seconds|Failed to check session lock|Not in GZIP format)/i', $log, $m)) {
            $isCorrupt = stripos($m[1], 'GZIP') !== false || stripos($m[1], 'session lock') !== false;
            return [
                'detected' => true,
                'rule_key' => $isCorrupt ? 'world_corrupt_lock' : 'server_watchdog_freeze',
                'severity' => 'critical',
                'title' => $isCorrupt ? 'World Session Lock / Corrupted Data' : 'Server Freeze / Watchdog Crash (Tick Timeout)',
                'summary' => $isCorrupt
                    ? 'World data files (level.dat / session.lock) are locked or corrupted from a previous unclean shutdown.'
                    : 'The server froze for longer than the maximum tick threshold, causing the Watchdog thread to terminate the server.',
                'matched_log' => self::extractContextLines($log, '/(single server tick took|session lock|Not in GZIP format)/i', 4),
                'suggestions' => $isCorrupt
                    ? [
                        'Create a full backup of your world directory before modifying any files.',
                        'Delete session.lock inside the world folder; if level.dat is corrupted, replace it with level.dat_old.',
                    ]
                    : [
                        'Inspect the thread dump below the Watchdog message to identify which plugin, mod, or entity caused the main thread to hang.',
                        'Use a profiler such as Spark to diagnose TPS drops and tick bottlenecks.',
                    ],
            ];
        }

        // 10. Node.js / Python / Discord Bot Runtime Errors
        if (preg_match('/Cannot find module \'([^\']+)\'|ModuleNotFoundError: No module named \'([^\']+)\'|Used disallowed intents/i', $log, $m)) {
            $pkg = $m[1] ?? $m[2] ?? 'Disallowed Intents';
            $isIntent = stripos($log, 'disallowed intents') !== false;
            return [
                'detected' => true,
                'rule_key' => $isIntent ? 'discord_disallowed_intents' : 'missing_runtime_package',
                'severity' => 'critical',
                'title' => $isIntent ? 'Discord Bot: Privileged Gateway Intents Disabled' : "Missing Runtime Package / Module ({$pkg})",
                'summary' => $isIntent
                    ? 'Discord rejected the bot connection because required Privileged Gateway Intents (Message Content, Server Members, or Presence) are not enabled.'
                    : "The application crashed because dependency '{$pkg}' is not installed in the server environment.",
                'matched_log' => self::extractContextLines($log, '/(Cannot find module|ModuleNotFoundError|disallowed intents)/i', 3),
                'suggestions' => $isIntent
                    ? [
                        'Open the Discord Developer Portal -> select your application -> go to the Bot tab.',
                        'Enable Presence Intent, Server Members Intent, and Message Content Intent, then click Save Changes.',
                    ]
                    : [
                        "Add '{$pkg}' to your package.json (Node.js) or requirements.txt (Python).",
                        'Restart the server so the container installs the missing dependency automatically.',
                    ],
            ];
        }

        // 11. Permission Denied (EACCES / AccessDeniedException)
        if (preg_match('/(java\.nio\.file\.AccessDeniedException|EACCES: permission denied)/i', $log)) {
            return [
                'detected' => true,
                'rule_key' => 'file_permission_denied',
                'severity' => 'warning',
                'title' => 'File Permission Denied (EACCES / AccessDenied)',
                'summary' => 'The server process lacks read/write permissions for one or more files inside the container.',
                'matched_log' => self::extractContextLines($log, '/(AccessDeniedException|permission denied)/i', 3),
                'suggestions' => [
                    'Ensure no files in the server directory are locked or owned by root.',
                    'Contact your panel administrator to run Fix Permissions on your server if the issue persists.',
                ],
            ];
        }

        return ['detected' => false];
    }
}