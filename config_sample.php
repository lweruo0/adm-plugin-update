<?php
/**
 * Konfiguration für das Plugin "Update eigene GitHub-Plugins".
 *
 * Diese Datei nach config.php kopieren und anpassen. config.php ist per .gitignore
 * ausgeschlossen und bleibt bei einem Update dieses Plugins erhalten.
 */
return [
    // Ordner relativ zum Admidio-Stammverzeichnis, in dem die Plugins installiert sind
    'install_folder_name' => 'adm_plugins',

    // GitHub-Benutzer oder -Organisation, unter dem die Repositories liegen
    'github_owner' => 'lweruo0',

    // Personal Access Token (Berechtigung: Contents read). Leer lassen für öffentliche Repos.
    // Bleibt das Feld leer, wird als Fallback $githubtoken aus adm_my_files/config.php verwendet.
    'github_token' => '',

    // Dateien relativ zum Plugin-Ordner, die bei jedem Update aus der bestehenden Installation übernommen werden
    'preserve_files' => ['config.php'],

    // Plugins, die aktualisiert werden können. Der Array-Schlüssel ist ein interner Bezeichner.
    //   repo      Name des GitHub-Repositories (Pflicht)
    //   label     Anzeigename in der Übersicht (optional, Standard: repo)
    //   folder    Zielordner unterhalb des Plugin-Verzeichnisses (optional, Standard: repo in Kleinbuchstaben)
    //   ref       Branch, Tag oder Commit (optional, Standard: Default-Branch des Repositories)
    //   preserve  zusätzliche Dateien, die nur für dieses Plugin erhalten bleiben (optional)
    //   version_file  Datei mit der Versionsnummer, relativ zum Plugin-Ordner (optional). Ohne Angabe
    //             wird nach system/version.php, version.php und composer.json gesucht.
    'plugins' => [
        'winner' => [
            'label' => 'Winner Import',
            'repo'  => 'winner-import',
            'folder' => 'winner-import',
        ],
        'arbeitsdienst' => [
            'label' => 'Arbeitsdienst',
            'repo'  => 'arbeitsdienst',
            'folder' => 'arbeitsdienst',
        ],
        'wpusersync' => [
            'label' => 'WP User Sync (API)',
            'repo'  => 'WpUserSync',
            'folder' => 'WpUserSync',
        ],
        'adm-data-checks' => [
            'label' => 'Daten Checks',
            'repo'  => 'adm-data-checks',
            'folder' => 'adm-data-checks',
        ],
        'awards' => [
            'label' => 'Ehrungen',
            'repo'  => 'awards',
            'folder' => 'awards',
        ],      
         'MembershipFee' => [
            'label' => 'Mitgliedsbeitrag',
            'repo'  => 'Mitgliedsbeitrag',
            'folder' => 'MembershipFee',
            'version_file' => 'system/version.php',
        ],   
    ],
];
