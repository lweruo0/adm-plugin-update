<?php
/**
 * Ermittelt den installierten und den auf GitHub verfügbaren Stand der eigenen Plugins.
 *
 * Verglichen werden zwei Merkmale:
 * - Versionsnummer: aus einer Versionsdatei im Plugin (z. B. system/version.php mit
 *   $plugin_version/$plugin_stand oder composer.json mit "version"). Die Dateien werden nur
 *   per regulärem Ausdruck bzw. JSON ausgewertet, nie per include ausgeführt.
 * - Commit-Stand: der Updater schreibt bei jeder Installation die Datei .plugin-update.json
 *   mit dem Commit-Hash in den Plugin-Ordner; auf GitHub wird der neueste Commit des Branches
 *   abgefragt.
 *
 * Die GitHub-Abfragen laufen parallel (curl_multi) und werden zwischengespeichert, damit das
 * API-Limit nicht bei jedem Seitenaufruf belastet wird.
 */
final class GitHubVersionChecker
{
    /** Datei im Plugin-Ordner, in der der Updater den installierten Stand festhält */
    public const MARKER_FILE = '.plugin-update.json';

    /** Versionsdateien, nach denen ohne Angabe von version_file gesucht wird (in dieser Reihenfolge) */
    public const VERSION_FILE_CANDIDATES = ['system/version.php', 'version.php', 'composer.json'];

    /** Gültigkeit des Zwischenspeichers in Sekunden */
    public const CACHE_TTL = 600;

    /**
     * @param string $owner       GitHub-Benutzer oder -Organisation
     * @param string $token       Personal Access Token (leer für öffentliche Repos)
     * @param string $pluginsPath Absoluter Pfad zum Admidio-Plugin-Verzeichnis
     * @param string $cacheFile   Datei für den Zwischenspeicher der GitHub-Abfragen
     */
    public function __construct(
        private readonly string $owner,
        private readonly string $token,
        private readonly string $pluginsPath,
        private readonly string $cacheFile,
    ) {
    }

    /** Liefert den Zielordner eines Plugins aus seiner Konfiguration. */
    public static function folderOf(array $plugin): string
    {
        return (string) ($plugin['folder'] ?? strtolower((string) ($plugin['repo'] ?? '')));
    }

    /**
     * Sucht die Versionsdatei in einem Plugin-Ordner.
     *
     * @param string $dir        Plugin-Ordner
     * @param string $configured Pfad aus der Konfiguration (version_file); leer = automatisch suchen
     * @return string relativer Pfad der gefundenen Datei oder leer
     */
    public static function findVersionFile(string $dir, string $configured = ''): string
    {
        $candidates = $configured !== '' ? [$configured] : self::VERSION_FILE_CANDIDATES;
        foreach ($candidates as $relative) {
            $relative = trim(str_replace('\\', '/', $relative), '/');
            if ($relative === '' || in_array('..', explode('/', $relative), true)) {
                continue;
            }
            if (is_file($dir . DIRECTORY_SEPARATOR . $relative)) {
                return $relative;
            }
        }
        return '';
    }

    /**
     * Liest Versionsnummer und Datum aus dem Inhalt einer Versionsdatei.
     *
     * @param string $content Dateiinhalt
     * @param string $path    Pfad der Datei (entscheidet über JSON- oder PHP-Auswertung)
     * @return array{version: string, date: string}
     */
    public static function parseVersion(string $content, string $path): array
    {
        $result = ['version' => '', 'date' => ''];

        if (str_ends_with(strtolower($path), '.json')) {
            $json = json_decode($content, true);
            if (is_array($json) && is_string($json['version'] ?? null)) {
                $result['version'] = trim($json['version']);
            }
            return $result;
        }

        if (preg_match('/\$plugin_version\s*=\s*[\'"]([^\'"]+)[\'"]/', $content, $match) === 1) {
            $result['version'] = trim($match[1]);
        }
        if (preg_match('/\$plugin_stand\s*=\s*[\'"]([^\'"]+)[\'"]/', $content, $match) === 1) {
            $result['date'] = trim($match[1]);
        }
        return $result;
    }

    /**
     * Liefert den installierten Stand eines Plugins.
     *
     * @return array{installed: bool, version: string, date: string, versionFile: string,
     *               commit: string, commitDate: string, installedAt: string}
     */
    public function getLocalState(array $plugin): array
    {
        $dir   = $this->pluginsPath . DIRECTORY_SEPARATOR . self::folderOf($plugin);
        $state = [
            'installed'   => is_dir($dir),
            'version'     => '',
            'date'        => '',
            'versionFile' => '',
            'commit'      => '',
            'commitDate'  => '',
            'installedAt' => '',
        ];
        if (!$state['installed']) {
            return $state;
        }

        $versionFile = self::findVersionFile($dir, (string) ($plugin['version_file'] ?? ''));
        if ($versionFile !== '') {
            $info = self::parseVersion((string) @file_get_contents($dir . DIRECTORY_SEPARATOR . $versionFile), $versionFile);
            $state['versionFile'] = $versionFile;
            $state['version']     = $info['version'];
            $state['date']        = $info['date'];
        }

        $marker = json_decode((string) @file_get_contents($dir . DIRECTORY_SEPARATOR . self::MARKER_FILE), true);
        if (is_array($marker)) {
            $state['commit']      = (string) ($marker['commit'] ?? '');
            $state['commitDate']  = (string) ($marker['commitDate'] ?? '');
            $state['installedAt'] = (string) ($marker['installedAt'] ?? '');
        }

        return $state;
    }

    /**
     * Liefert den Stand der Plugins auf GitHub (neuester Commit und Versionsnummer).
     *
     * @param array<string, array>  $plugins      Plugin-Konfigurationen (Schlüssel => Konfiguration)
     * @param array<string, string> $versionFiles Schlüssel => Pfad der Versionsdatei im Repository
     * @param bool                  $forceRefresh Zwischenspeicher übergehen
     * @return array<string, array{version: string, date: string, commit: string, commitDate: string,
     *                             error: string, fetchedAt: int}>
     */
    public function getRemoteStates(array $plugins, array $versionFiles, bool $forceRefresh = false): array
    {
        $cache   = $this->loadCache();
        $results = [];
        $pending = [];

        foreach ($plugins as $key => $plugin) {
            $key       = (string) $key;
            $signature = md5(implode('|', [
                $this->owner,
                (string) ($plugin['repo'] ?? ''),
                (string) ($plugin['ref'] ?? ''),
                $versionFiles[$key] ?? '',
            ]));
            $entry = $cache[$key] ?? null;
            if (!$forceRefresh
                && is_array($entry)
                && ($entry['signature'] ?? '') === $signature
                && (int) ($entry['data']['fetchedAt'] ?? 0) > time() - self::CACHE_TTL
            ) {
                $results[$key] = $entry['data'];
                continue;
            }
            $pending[$key] = $signature;
        }

        if ($pending !== []) {
            $fetched = $this->fetchRemoteStates(
                array_intersect_key($plugins, $pending),
                $versionFiles
            );
            foreach ($fetched as $key => $data) {
                $results[$key] = $data;
                // Fehler nicht zwischenspeichern, damit der nächste Aufruf es erneut versucht.
                if ($data['error'] === '') {
                    $cache[$key] = ['signature' => $pending[$key], 'data' => $data];
                } else {
                    unset($cache[$key]);
                }
            }
            $this->saveCache($cache);
        }

        return $results;
    }

    /**
     * Vergleicht installierten Stand und GitHub-Stand.
     *
     * @return array{type: string, text: string, hint: string} Bootstrap-Farbe, Badge-Text, Tooltip
     */
    public static function compare(array $local, array $remote): array
    {
        if (!$local['installed']) {
            return ['type' => 'secondary', 'text' => 'nicht installiert', 'hint' => ''];
        }
        if (($remote['error'] ?? '') !== '') {
            return ['type' => 'secondary', 'text' => 'nicht abrufbar', 'hint' => $remote['error']];
        }

        $commitKnown = $local['commit'] !== '' && $remote['commit'] !== '';
        $commitEqual = $commitKnown && str_starts_with(strtolower($remote['commit']), strtolower($local['commit']));

        if ($local['version'] !== '' && $remote['version'] !== '') {
            $cmp = version_compare(ltrim($local['version'], 'vV'), ltrim($remote['version'], 'vV'));
            if ($cmp < 0) {
                return ['type' => 'warning', 'text' => 'Update verfügbar', 'hint' => 'Auf GitHub liegt eine neuere Version.'];
            }
            if ($cmp > 0) {
                return ['type' => 'info', 'text' => 'lokal neuer', 'hint' => 'Die installierte Version ist neuer als die auf GitHub.'];
            }
            if ($commitKnown && !$commitEqual) {
                return [
                    'type' => 'warning',
                    'text' => 'neuere Commits',
                    'hint' => 'Gleiche Versionsnummer, aber der Commit-Stand auf GitHub weicht ab.',
                ];
            }
            return ['type' => 'success', 'text' => 'aktuell', 'hint' => ''];
        }

        if ($commitKnown) {
            return $commitEqual
                ? ['type' => 'success', 'text' => 'aktuell', 'hint' => 'Commit-Stand ist identisch.']
                : ['type' => 'warning', 'text' => 'Update verfügbar', 'hint' => 'Auf GitHub gibt es einen neueren Commit-Stand.'];
        }

        return [
            'type' => 'light text-dark border',
            'text' => 'unbekannt',
            'hint' => 'Kein Vergleich möglich. Nach dem nächsten Update über dieses Plugin wird der Commit-Stand angezeigt.',
        ];
    }

    /**
     * Fragt für jedes Plugin den neuesten Commit und die Versionsdatei parallel ab.
     *
     * @return array<string, array{version: string, date: string, commit: string, commitDate: string,
     *                             error: string, fetchedAt: int}>
     */
    private function fetchRemoteStates(array $plugins, array $versionFiles): array
    {
        $results = [];
        foreach ($plugins as $key => $plugin) {
            $results[(string) $key] = [
                'version'    => '',
                'date'       => '',
                'commit'     => '',
                'commitDate' => '',
                'error'      => '',
                'fetchedAt'  => time(),
            ];
        }

        if (!function_exists('curl_multi_init')) {
            foreach (array_keys($results) as $key) {
                $results[$key]['error'] = 'Die PHP-Erweiterung cURL ist nicht verfügbar.';
            }
            return $results;
        }

        $requests = [];
        foreach ($plugins as $key => $plugin) {
            $key  = (string) $key;
            $repo = (string) ($plugin['repo'] ?? '');
            $ref  = (string) ($plugin['ref'] ?? '');
            $base = sprintf('https://api.github.com/repos/%s/%s', rawurlencode($this->owner), rawurlencode($repo));

            // Ohne ref steht HEAD für den Default-Branch des Repositories.
            $requests[] = [
                'key'    => $key,
                'kind'   => 'commit',
                'url'    => $base . '/commits/' . ($ref !== '' ? self::encodePath($ref) : 'HEAD'),
                'accept' => 'application/vnd.github+json',
            ];

            $versionFile = $versionFiles[$key] ?? '';
            if ($versionFile !== '') {
                $requests[] = [
                    'key'    => $key,
                    'kind'   => 'version',
                    'path'   => $versionFile,
                    'url'    => $base . '/contents/' . self::encodePath($versionFile)
                        . ($ref !== '' ? '?ref=' . rawurlencode($ref) : ''),
                    'accept' => 'application/vnd.github.raw',
                ];
            }
        }

        foreach ($this->fetchAll($requests) as $index => $response) {
            $request = $requests[$index];
            $key     = $request['key'];

            if ($request['kind'] === 'commit') {
                if ($response['status'] !== 200) {
                    $results[$key]['error'] = self::describeError($response, 'Repository oder Branch nicht gefunden');
                    continue;
                }
                $json = json_decode($response['body'], true);
                $results[$key]['commit']     = is_array($json) ? (string) ($json['sha'] ?? '') : '';
                $results[$key]['commitDate'] = is_array($json)
                    ? (string) ($json['commit']['committer']['date'] ?? $json['commit']['author']['date'] ?? '')
                    : '';
                continue;
            }

            // Fehlende Versionsdatei (404) ist kein Fehler: dann wird nur der Commit-Stand verglichen.
            if ($response['status'] === 200) {
                $info = self::parseVersion($response['body'], $request['path']);
                $results[$key]['version'] = $info['version'];
                $results[$key]['date']    = $info['date'];
            } elseif ($response['status'] !== 404 && $results[$key]['error'] === '') {
                $results[$key]['error'] = self::describeError($response, 'Versionsdatei nicht gefunden');
            }
        }

        return $results;
    }

    /**
     * Führt mehrere GET-Anfragen parallel aus.
     *
     * @param array<int, array{url: string, accept: string}> $requests
     * @return array<int, array{status: int, body: string, error: string}>
     */
    private function fetchAll(array $requests): array
    {
        $multi   = curl_multi_init();
        $handles = [];
        foreach ($requests as $index => $request) {
            $headers = [
                'Accept: ' . $request['accept'],
                'X-GitHub-Api-Version: 2022-11-28',
            ];
            if ($this->token !== '') {
                $headers[] = 'Authorization: Bearer ' . $this->token;
            }

            $handle = curl_init($request['url']);
            curl_setopt_array($handle, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS      => 5,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT        => 20,
                CURLOPT_USERAGENT      => 'admidio-plugin-updater',
                CURLOPT_HTTPHEADER     => $headers,
            ]);
            curl_multi_add_handle($multi, $handle);
            $handles[$index] = $handle;
        }

        // Bei curl_multi liefert curl_error() keinen Text; die Ergebniscodes kommen über curl_multi_info_read().
        $errors = [];
        do {
            $status = curl_multi_exec($multi, $running);
            while (($info = curl_multi_info_read($multi)) !== false) {
                if ($info['result'] !== CURLE_OK) {
                    $errors[spl_object_id($info['handle'])] = curl_strerror($info['result']);
                }
            }
            if ($running > 0) {
                curl_multi_select($multi, 1.0);
            }
        } while ($running > 0 && $status === CURLM_OK);

        $responses = [];
        foreach ($handles as $index => $handle) {
            $responses[$index] = [
                'status' => (int) curl_getinfo($handle, CURLINFO_HTTP_CODE),
                'body'   => (string) curl_multi_getcontent($handle),
                'error'  => $errors[spl_object_id($handle)] ?? curl_error($handle),
            ];
            curl_multi_remove_handle($multi, $handle);
        }
        curl_multi_close($multi);

        return $responses;
    }

    /** Baut aus einer fehlgeschlagenen Antwort eine lesbare Fehlermeldung. */
    private static function describeError(array $response, string $notFoundText): string
    {
        if ($response['status'] === 0) {
            return 'Verbindungsfehler: ' . ($response['error'] !== '' ? $response['error'] : 'keine Antwort');
        }
        $hint = match ($response['status']) {
            401     => 'Token ungültig oder abgelaufen',
            403     => 'Zugriff verweigert oder API-Rate-Limit erreicht',
            404     => $notFoundText . ' (privates Repo ohne Token?)',
            default => '',
        };
        $text = 'HTTP-Status ' . $response['status'] . ($hint !== '' ? ' (' . $hint . ')' : '');

        $json = json_decode($response['body'], true);
        if (is_array($json) && isset($json['message'])) {
            $text .= '. GitHub: ' . $json['message'];
        }
        return $text;
    }

    /** Kodiert einen Pfad segmentweise für die URL, die Schrägstriche bleiben erhalten. */
    private static function encodePath(string $path): string
    {
        return implode('/', array_map('rawurlencode', explode('/', trim($path, '/'))));
    }

    /** @return array<string, array{signature: string, data: array}> */
    private function loadCache(): array
    {
        $cache = json_decode((string) @file_get_contents($this->cacheFile), true);
        return is_array($cache) ? $cache : [];
    }

    private function saveCache(array $cache): void
    {
        @file_put_contents($this->cacheFile, json_encode($cache, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX);
    }
}
