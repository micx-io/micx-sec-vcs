# MICX Sec VCS

Docker-Worker für Git-Operationen über RabbitMQ. Repository-URL, Branch und
Checkout-Verzeichnis werden vom Client festgelegt; der SSH-Key bleibt im
Worker. Die PHP-Nutzung steht im
[SDK-Beispiel](https://github.com/micx-io/micx-sec-vcs-sdk/blob/main/examples/mixed-repositories.php)
und in der [SDK-README](https://github.com/micx-io/micx-sec-vcs-sdk).

## Docker Swarm

Das [Stack-Beispiel](stack.example.yml) startet RabbitMQ und den VCS-Worker
ohne veröffentlichte Ports. Es verwendet das veröffentlichte Image
`ghcr.io/micx-io/micx-sec-vcs:latest`.

Vor dem Deploy den SSH-Private-Key als Docker-Secret anlegen:

```sh
docker swarm init
docker secret create vcs_ssh_key /path/to/id_ed25519
docker stack deploy -c stack.example.yml micx
```

Die im Beispiel eingesetzten RabbitMQ-Zugangsdaten `micx/change-me`
sind nur Platzhalter und müssen vor dem Einsatz ersetzt werden.
Der Beispielstack setzt beide Services auf einen Manager-Node, weil die
lokalen Docker-Volumes nicht automatisch zwischen Swarm-Nodes geteilt
werden. Der Client benötigt dasselbe `vcs-data`-Volume, beispielsweise
unter `/vcs-share`; bei mehreren Nodes wird ein gemeinsames
Filesystem mit funktionierendem `flock` benötigt. Das Verzeichnis
`/data` enthält Checkouts einschließlich `.git` und Git-Locks.

### Environment des Workers

`CONF_MOCK_MODE=true` aktiviert den serverseitigen Testmodus. Der Worker
validiert weiterhin Repository, Branch und Pfad. Das angegebene
Arbeitsverzeichnis muss bei allen Repository-Operationen bereits existieren;
`pull` erstellt es im Mock Mode nicht. Fehlt es, liefert der Worker
`NOT_FOUND` mit dem vollständigen Pfad und dem Hinweis, den beabsichtigten
Development- oder Production-Modus zu prüfen. Für Production ist
`CONF_MOCK_MODE=false` in der Worker-Konfiguration zu setzen.
Der Worker ruft im Mock Mode niemals Git oder SSH auf und erstellt keine
`.git`-Metadaten. Die Historie bleibt simuliert; `status` vergleicht
die tatsächlichen Dateinamen und Inhaltsprüfsummen mit einem Snapshot.
Der erste Pull initialisiert ihn, weitere Pulls und Commits lassen ihn
unverändert, ein Push aktualisiert ihn. Ohne Snapshot gilt der Status
vorsorglich als geändert. Mock-Snapshot und Mock-Locks liegen unter
`/tmp/micx-vcs-mock-*` (bzw. im PHP-Temp-Verzeichnis), nicht auf dem
Data-Share. Sie dürfen beim Container-Neustart verloren gehen; der nächste
Pull initialisiert den Ausgangsstand. Mehrere Mock-Worker teilen den Status
nur bei gemeinsamem Temp-Dateisystem. Symlinks und interne
VCS-Metadaten sind ausgenommen; Git-Ignore-Regeln gelten hier nicht.
RPC-Erfolgs- und Fehlerantworten enthalten `mockMode: true`. Der Client kann den Modus
nicht ändern. `ping` bleibt eine reine Erreichbarkeitsprüfung.


| Variable | Beispiel | Zweck |
|---|---|---|
| `CONF_AMQ_CONNECTION` | `rabbitmq://micx:change-me@rabbitmq:5672/` | Einzige RabbitMQ-Verbindungskonfiguration |
| `CONF_SSH_KEY_FILE` | `/run/secrets/vcs_ssh_key` | Pfad zum Docker-SSH-Secret |
| `CONF_SSH_KEY` | optional (nicht empfohlen) | SSH-Private-Key als Environment-Wert, wenn kein Key-File gesetzt ist |
| `CONF_DATA_DIR` | `/data` (Beispiel; verpflichtend) | Extern gemountetes, bereits vorhandenes Checkout-Verzeichnis |
| `CONF_MOCK_MODE` | `false` oder `true` | Git-freier serverseitiger Testbetrieb |

Alle Worker-Optionen verwenden das Präfix `CONF_`.
Die SSH-Key-Varianten sind alternativ: `CONF_SSH_KEY_FILE` hat Vorrang
vor `CONF_SSH_KEY`. Für Production das Docker-Secret via
`CONF_SSH_KEY_FILE` nutzen; private Keys nicht direkt als Environment-
Wert hinterlegen. Vorherige Variablen `VCS_SSH_KEY_FILE`,
`VCS_SSH_KEY` und `CONF_VCS_MOCK_MODE` werden nicht mehr ausgewertet.

Die Connection-URI akzeptiert `rabbitmq://` und `amqp://`. Der Pfad
steht für den **RabbitMQ-VHost** (Standard `/`), nicht für den
RPC-Exchange `micx.vcs.v1`. Sonderzeichen in Credentials und VHost
müssen URL-encoded sein. `amqps://` wird derzeit nicht unterstützt.

### Startup und Volume-Mount

Das Image enthält kein `/data` und legt den Daten-Root nicht an.
`CONF_DATA_DIR` muss beim Start gesetzt sein und auf ein bereits
vorhandenes, von außen gemountetes Verzeichnis zeigen. Der Entrypoint
prüft Existenz sowie Lese-, Schreib- und Betretungsrechte. Bei fehlendem
Zugriff zeigt er zusätzlich die effektive Worker-UID/GID und Gruppen, die
Owner-UID/GID, den Unix-Modus (`ls -ld`-ähnliche Metadaten) und welche
Zugriffsart konkret fehlt. Lesbare direkte Unterverzeichnisse werden auch bei
fehlendem Schreibzugriff gelistet. Fehlt der Pfad oder die Variable, endet
der Container mit einer Fehlermeldung, bevor der Worker beziehungsweise
RabbitMQ gestartet wird. Für den Mount muss UID/GID `10001:10001`
Zugriff haben. Das Volume wird beim Start absichtlich nicht mit `chmod`
oder `chown` verändert: Rechte auf dem Host beziehungsweise über Volume-
Ownership, Gruppen oder ACLs korrekt bereitstellen. Unterhalb des
bereitgestellten Daten-Roots legt der Worker im regulären Git-Modus bei
der ersten Sperre das gemeinsame `.mix-vcs-locks`-Verzeichnis an.

### Herkunft von vorhandenen /data-Inhalten

Das Image erstellt weder `/data` noch `/data/state` oder
`/data/workspaces`. Der Docker-Build bricht ab, falls `/data`
im fertigen Image vorhanden ist. Ein Bind-Mount überdeckt im Image
vorhandene Inhalte; bei einem neuen benannten Docker-Volume kann Docker
anfangs Image-Inhalte an das Mount-Ziel kopieren. Bereits vorhandene
Volume-Inhalte bleiben auch bei einem Image-Update erhalten. Tauchen
`state` oder `workspaces` im laufenden Container auf, daher zuerst
das tatsächlich verwendete Image und die Mounts/Volumes des Containers
prüfen. Das Image oder der Entrypoint löscht keine Volume-Daten.

### Einmaliges Startup-Log

Der Entrypoint protokolliert vor dem Supervisor-Start einmal pro Containerstart
`CONF_DATA_DIR`, `CONF_MOCK_MODE`, die effektive UID/GID und ergänzende
Gruppen-IDs des Workers, Eigentümer-UID/GID, Unix-Modus sowie die tatsächlich
ermittelten Lese-, Schreib- und Betretungsrechte des Datenverzeichnisses.
Außerdem werden ausschließlich direkte Unterverzeichnisse aufgelistet
(keine Dateien, keine rekursiven Inhalte, keine Symlinks auf Verzeichnisse).
Das Listing wird als JSON-Array ausgegeben, damit Sonderzeichen in
Verzeichnisnamen keine zusätzlichen Logzeilen erzeugen. Weitere Environment-
Variablen und Zugangsdaten werden nicht ausgegeben.

Bei aktiviertem `CONF_MOCK_MODE` erscheint zusätzlich ein großer
Warnblock, dass Git und SSH deaktiviert sind und Production explizit
`CONF_MOCK_MODE=false` setzen muss. Ein Supervisor-Restart des Workers
wiederholt diese Startdiagnose nicht. Unix-Rechte und IDs beschreiben den
sichtbaren Zugriff, bilden jedoch mögliche ACL-Sonderregeln nicht vollständig ab.

### Berechtigungen der Checkouts

Der Worker ändert weder Eigentümer noch Dateiberechtigungen im gemeinsamen
Volume. Vor Git-Operationen auf bestehenden Checkouts sowie nach dem ersten
Checkout und einem erfolgreichen `pull` prüft er, ob sein Prozess die
Verzeichnisse lesen, beschreiben und betreten sowie reguläre Dateien lesen und
beschreiben kann. Dateien unter `.git/objects/` müssen nur lesbar sein:
Git speichert unveränderliche Objekte üblicherweise schreibgeschützt, etwa
mit `0444`. Bei unzureichenden Rechten meldet der Worker einen `IO_ERROR`
mit dem betroffenen Dateipfad beziehungsweise Verzeichnispfad. Symlinks
werden nicht verfolgt.

Der Worker läuft standardmäßig als UID/GID `10001:10001` und verwendet
`umask 0000` für Git-Operationen. Neue Checkouts werden dadurch im
Normalfall für alle Benutzer lesbar und beschreibbar angelegt:
reguläre Dateien mit `0666`, Verzeichnisse mit `0777` und ausführbare
Dateien mit `0777`. Programme (einschließlich Git) können für einzelne
Dateien oder Metadaten ausdrücklich restriktivere Modi vorgeben; die
`umask` garantiert daher nicht für jeden Pfad diese Berechtigungen.

Andere Container und Prozesse, die in dieses Volume schreiben, müssen
ebenfalls auf world-readable und world-writable Berechtigungen achten.
Dafür sollte der jeweilige Schreibprozess `umask 0000` verwenden, damit
neu angelegte Dateien normalerweise `0666` und Verzeichnisse `0777`
erhalten. Eine abweichende `umask` (etwa `0022` oder `0007`) kann dazu
führen, dass der VCS-Worker neue oder geänderte Dateien nicht mehr
beschreiben kann. Die `umask` ändert bestehende Berechtigungen nicht.

Der gemeinsame Lock-Ordner `.mix-vcs-locks` im Git-Modus ist von der
Checkout-Prüfung ausgenommen. Lock-Verzeichnisse erhalten `01777`
(world-writable mit Sticky-Bit), Lock- und Mock-Snapshot-Dateien `0666`.
Vorhandene Lock-Dateien werden bei Verwendung korrigiert, soweit der
Worker die Rechte ändern darf. Das Volume darf nur von vertrauenswürdigen
Prozessen beschrieben werden. Git-Metadaten unter `.git` und SSH-Schlüssel
unter `/run/micx` bleiben ausdrücklich geschützt.

### Temporäre SSH-Host-Keys

Der Worker legt bei jedem Containerstart eine **leere** Datei
`/run/micx/known_hosts` im tmpfs an. Bei der ersten SSH-Verbindung
werden unbekannte Host-Keys mit `StrictHostKeyChecking=accept-new`
aufgenommen. Ein bereits bekannter, danach geänderter Host-Key wird
abgewiesen. Beim Neustart des Containers wird die temporäre Host-Liste
verworfen und neu angelegt. Es gibt weder ein persistent gespeichertes
`known_hosts`-Secret noch eine eigene Environment-Option dafür.

**Sicherheit:** Der erste Host-Key wird ohne vorherigen
Authentizitätsnachweis akzeptiert (Trust on First Use). Das eignet sich
nur für vertrauenswürdige Netzwerkumgebungen; ein Angreifer beim ersten
Verbindungsaufbau könnte einen falschen Key präsentieren.

## Pull und lokale Änderungen

`pull()` ist der normale Weg, um einen Checkout erstmals anzulegen oder
einen vorhandenen Checkout für die Dateibearbeitung zu aktualisieren.
Lokale Änderungen werden temporär gestasht und nach der Remote-Integration
wieder als uncommitteter Entwurf hergestellt. Bei Konflikten gewinnt
die lokale Seite (Accept Mine), konfliktfreie Remote-Änderungen bleiben
erhalten. `push($message)` erstellt bei Bedarf einen Commit und pusht
ohne Force; neuere Remote-Commits werden mit lokaler Konfliktpräferenz
integriert. `sync()` kombiniert beide Operationen.
Siehe [ARCHITECTURE.md](../ARCHITECTURE.md).

Im serverseitigen Mock Mode wird Git nicht ausgeführt; das gewünschte
Verzeichnis muss bereits existieren.

## RPC und Fehlerbehandlung

Die Methoden `ping`, `pull`, `push`, `commit`, `status`, `log`
und `branches` entsprechen dem SDK. `commit` und `push` akzeptieren zusätzlich
`authorName` und `authorEmail` (zusammen mit `message`); der Worker
verwendet beide Angaben ausschließlich für den betreffenden Git-Commit
als Author und Committer. Ohne Angaben bleibt die Identität
`MICX <micx@localhost>`. Die Einstellung erfolgt über das SDK mit
`$repo->setCommitUser($name, $email)`. Jeder Aufruf enthält Repository-URL,
Branch und relativen Checkout-Pfad. Es gibt keinen State-Mount, keine
Workspace-Registry und kein Request-Journal.

Normale Git-Fehler liefern eine RPC-Fehlerantwort und werden nach
bestätigter Antwort mit RabbitMQ-`ack` abgeschlossen; fehlerhafte
Nachrichten werden nicht wieder in die Queue gestellt. Ein
Verbindungsabbruch vor `ack` kann jedoch zur erneuten Zustellung führen.

Weitere technische Details:
[RPC-Protokoll](docs/2026-09-12-secure-vcs-rpc.md).
