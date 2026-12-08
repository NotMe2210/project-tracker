# Protrac auf dem Raspberry Pi hosten

Diese Anleitung macht aus einem **Raspberry Pi 3B** (oder neuer) einen kleinen Server für Protrac. Danach speichern alle deine Geräte automatisch auf dem Pi: kein Exportieren und Importieren mehr, frühere Stände lassen sich wiederherstellen, und die täglichen Erinnerungen kommen als Mitteilung.

Das Installationsskript [`install.sh`](install.sh) erledigt die Einrichtung in einem Rutsch:

- **Apache, PHP und SQLite** installieren (schlank eingestellt für 1 GB RAM)
- Protrac nach `/var/www/protrac` kopieren
- Die **Datenbank außerhalb des Web-Ordners** ablegen (`/var/lib/protrac`)
- `config.php` anlegen; das Passwort wird nur als Hash gespeichert
- Einen **Cronjob** für die täglichen Erinnerungen einrichten
- Ein **tägliches Backup** einrichten (14 Tage aufbewahrt)
- Den Befehl `sudo protrac-update` für spätere Updates anlegen
- Optional **HTTPS** per Let's Encrypt einrichten

> **Kurzfassung** (auf dem Pi, per SSH):
> ```bash
> curl -fsSLO https://raw.githubusercontent.com/NotMe2210/project-tracker/main/raspberry-pi/install.sh
> sudo bash install.sh
> ```

---

## 1. Was du brauchst

| | Empfehlung |
|---|---|
| Raspberry Pi | 3B, 3B+, 4 oder 5 (1 GB RAM reicht) |
| microSD-Karte | ab 16 GB, Markenkarte mit „A1“ oder „A2“ (hält länger durch) |
| Netzteil | offizielles Netzteil, beim Pi 3B 5 V / 2,5 A |
| Netzwerk | LAN-Kabel empfohlen, WLAN geht auch |
| Ein Computer | zum Beschreiben der Karte und für SSH |

## 2. Raspberry Pi OS auf die Karte schreiben

1. Den **Raspberry Pi Imager** herunterladen: <https://www.raspberrypi.com/software/>
2. Auswählen:
   - **Gerät:** Raspberry Pi 3
   - **Betriebssystem:** *Raspberry Pi OS (other)* → **Raspberry Pi OS Lite (64-bit)**. Lite hat keinen Desktop und braucht deshalb weniger Speicher.
   - **SD-Karte:** deine Karte
3. Bei der Frage nach den **Einstellungen** auf *Einstellungen bearbeiten* klicken:
   - **Hostname:** `protrac` (der Pi ist dann als `protrac.local` erreichbar)
   - **Benutzername und Passwort** festlegen
   - **WLAN** eintragen (falls kein Kabel), Land: DE
   - **Zeitzone:** Europe/Berlin
   - Reiter *Dienste*: **SSH aktivieren** (mit Passwort)
4. Schreiben, Karte in den Pi stecken, einschalten und etwa 2 Minuten warten.

## 3. Mit dem Pi verbinden

Unter Windows (PowerShell), macOS oder Linux (Terminal):

```bash
ssh DEIN-BENUTZER@protrac.local
```

Falls `protrac.local` nicht gefunden wird, nimmst du die IP-Adresse des Pi. Du findest sie in der Geräteübersicht deines Routers, z. B. FRITZ!Box › Heimnetz › Netzwerk.

System auf den neuesten Stand bringen:

```bash
sudo apt update && sudo apt full-upgrade -y
```

## 4. Protrac installieren

```bash
curl -fsSLO https://raw.githubusercontent.com/NotMe2210/project-tracker/main/raspberry-pi/install.sh
sudo bash install.sh
```

Das Skript fragt nach einem **Passwort** für die Anmeldung in Protrac (mindestens 10 Zeichen). Auf dem Pi 3B dauert die Installation etwa 3 bis 5 Minuten. Am Ende zeigt es die Adresse an.

Weitere Optionen (`sudo bash install.sh --help`):

| Option | Wirkung |
|---|---|
| `--domain NAME --email ADRESSE` | HTTPS mit eigener Domain einrichten (siehe Abschnitt 6, Weg B) |
| `--password PW` | Passwort direkt angeben statt Abfrage |
| `-y` | Keine Rückfragen; ohne Passwort wird eines erzeugt und angezeigt |
| `--no-cron`, `--no-backup` | Erinnerungs-Cronjob oder Backup weglassen |
| `--branch NAME` | Einen anderen Git-Branch installieren |

## 5. Im Heimnetz öffnen

Im Browser **`http://protrac.local`** aufrufen (oder `http://IP-DES-PI`) und mit dem Passwort anmelden.

> **Wichtig:** Ohne HTTPS funktionieren **Offline-Modus, „Zum Home-Bildschirm“ als App und Mitteilungen nicht**. Das ist eine Sicherheitsregel der Browser. Speichern und Synchronisieren gehen auch so. Für den Alltag solltest du einen der Wege aus Abschnitt 6 einrichten.

### Bestehende Daten mitnehmen

Jede Adresse hat ihren eigenen Speicher im Browser. Daten, die du bisher z. B. über GitHub Pages benutzt hast, tauchen auf dem Pi deshalb nicht von selbst auf. So nimmst du sie mit:

1. In der **alten** Version: *Einstellungen › Datensicherung › Backup exportieren (JSON)*
2. In der **neuen** Version auf dem Pi anmelden, dann *Einstellungen › Server-Speicherung › Backup importieren* und die Datei wählen

Danach liegen die Daten auf dem Pi. Alle weiteren Geräte melden sich einfach an.

## 6. HTTPS und Zugriff von unterwegs

### Weg A: Tailscale (empfohlen, ohne Portfreigabe im Router)

Tailscale verbindet deine Geräte über ein privates, verschlüsseltes Netz. Der Pi bekommt dabei automatisch eine HTTPS-Adresse. Er ist **nicht öffentlich im Internet** erreichbar, sondern nur für deine eigenen Geräte. Für den privaten Gebrauch ist Tailscale kostenlos.

1. Auf dem Pi:
   ```bash
   curl -fsSL https://tailscale.com/install.sh | sh
   sudo tailscale up
   ```
   Den angezeigten Link öffnen und mit deinem Konto anmelden (Google, Microsoft, GitHub …).
2. In der Tailscale-Verwaltung unter <https://login.tailscale.com/admin/dns> **MagicDNS** und **HTTPS Certificates** einschalten.
3. Auf dem Pi:
   ```bash
   sudo tailscale serve --bg 80
   ```
   Der Befehl zeigt die Adresse an, z. B. `https://protrac.tail1234.ts.net`.
4. Auf iPhone, iPad, Android und PC die **Tailscale-App** installieren und mit demselben Konto anmelden.
5. Protrac unter der `https://…ts.net`-Adresse öffnen. Auf dem iPhone: *Teilen › Zum Home-Bildschirm*.

### Weg B: Eigene Domain mit Let's Encrypt (öffentlich erreichbar)

Voraussetzungen:
- Eine **Domain oder Subdomain**, die auf deinen Internetanschluss zeigt. Bei wechselnder IP brauchst du dafür DynDNS, z. B. MyFRITZ!, DuckDNS oder das DynDNS deines Domain-Anbieters.
- Im Router eine **Portfreigabe für die Ports 80 und 443** auf den Pi. Gib dem Pi dafür im Router eine feste IP.

Dann:

```bash
sudo bash install.sh --domain tracker.deine-domain.de --email du@deine-domain.de
```

Das Skript holt ein Zertifikat von Let's Encrypt, leitet HTTP auf HTTPS um und erneuert das Zertifikat automatisch.

> Ein öffentlich erreichbarer Server sollte immer aktuell sein. Richte deshalb automatische Sicherheitsupdates ein:
> ```bash
> sudo apt install -y unattended-upgrades && sudo dpkg-reconfigure -plow unattended-upgrades
> ```
> Protrac sperrt die Anmeldung nach 10 falschen Passwörtern in 15 Minuten für die jeweilige IP.

*Weitere Möglichkeit:* Ein **Cloudflare Tunnel** funktioniert ebenfalls ohne Portfreigabe, setzt aber eine Domain bei Cloudflare voraus. Er leitet auf `http://localhost:80` weiter.

## 7. Tägliche Erinnerungen

Der Cronjob (`/etc/cron.d/protrac`) prüft alle 5 Minuten, ob Erinnerungen fällig sind. In Protrac schaltest du sie unter *Einstellungen › Nicht vergessen: Erinnerung & Schnellzugriff* ein (Abschnitt „Tägliche Erinnerung als Mitteilung“).
Mitteilungen gibt es nur über **HTTPS** (Weg A oder B). Auf iPhone und iPad muss Protrac dafür vom Home-Bildschirm aus geöffnet werden (ab iOS 16.4).

## 8. Updates

```bash
sudo protrac-update
```

Der Befehl holt die neueste Version von GitHub. Passwort, Einstellungen und Daten bleiben erhalten. Im Browser erscheint danach die Leiste *„Neue Version verfügbar“*.

Das Betriebssystem aktualisierst du gelegentlich mit:

```bash
sudo apt update && sudo apt full-upgrade -y
```

## 9. Backup und Wiederherstellung

- Jede Nacht landet eine Kopie der Datenbank in **`/var/backups/protrac/`** (14 Tage).
- Zusätzlich speichert Protrac selbst frühere Stände. Diese stellst du unter *Einstellungen › Server-Speicherung › Frühere Stände* wieder her.
- **Sicherung auf einen anderen Rechner kopieren** (SD-Karten können ausfallen):
  ```bash
  scp 'DEIN-BENUTZER@protrac.local:/var/backups/protrac/*.sqlite' .
  ```
  Dafür braucht der Benutzer Leserechte: `sudo chmod 755 /var/backups/protrac`. Alternativ kopierst du mit `sudo` in dein Home-Verzeichnis.
- **Wiederherstellen** einer Sicherung:
  ```bash
  sudo systemctl stop apache2
  sudo cp /var/backups/protrac/tracker-2026-12-01.sqlite /var/lib/protrac/tracker.sqlite
  sudo chown www-data:www-data /var/lib/protrac/tracker.sqlite
  sudo systemctl start apache2
  ```

## 10. Passwort ändern

```bash
sudo protrac-update --change-password
```

Bereits angemeldete Geräte bleiben angemeldet. Neue Anmeldungen brauchen das neue Passwort.

## 11. Fehlerbehebung

| Problem | Lösung |
|---|---|
| `protrac.local` wird nicht gefunden | IP-Adresse des Pi verwenden (`hostname -I` auf dem Pi). Manche Android-Geräte und Windows-Rechner kennen `.local` nicht. |
| Seite lädt nicht | `systemctl status apache2` und `sudo tail -n 50 /var/log/apache2/protrac-error.log` |
| „Datenbank-Fehler“ in der App | `ls -la /var/lib/protrac` – der Ordner muss `www-data` gehören, sonst `sudo protrac-update` erneut ausführen |
| Erinnerungen kommen nicht | Läuft Protrac über HTTPS? Test: `sudo runuser -u www-data -- php /var/www/protrac/api.php push-run` |
| Zertifikat (Weg B) schlägt fehl | Zeigt die Domain auf deine aktuelle IP? Sind Port 80 und 443 im Router freigegeben? `sudo certbot renew --dry-run` |
| Pi ist langsam | Lite-System verwenden, gute SD-Karte, LAN statt WLAN. Für Protrac reicht ein Pi 3B auch mit mehreren Geräten. |

## 12. Wo liegt was?

| Pfad | Inhalt |
|---|---|
| `/var/www/protrac/` | Die App (wird bei Updates ersetzt) |
| `/var/www/protrac/config.php` | Passwort-Hash und Einstellungen (bleibt erhalten) |
| `/var/lib/protrac/tracker.sqlite` | **Deine Daten** |
| `/var/backups/protrac/` | Tägliche Sicherungen |
| `/opt/protrac/src/` | Git-Kopie für Updates |
| `/etc/apache2/sites-available/protrac.conf` | Webserver-Einstellungen |
| `/etc/cron.d/protrac` | Erinnerungen alle 5 Minuten |

## 13. Deinstallieren

```bash
sudo a2dissite protrac && sudo a2disconf zz-protrac-pi && sudo systemctl reload apache2
sudo rm -rf /var/www/protrac /opt/protrac /etc/protrac \
  /etc/cron.d/protrac /etc/cron.daily/protrac-backup /usr/local/sbin/protrac-update \
  /etc/apache2/sites-available/protrac.conf /etc/apache2/conf-available/zz-protrac-pi.conf
# Deine Daten erst löschen, wenn du sie gesichert hast:
# sudo rm -rf /var/lib/protrac /var/backups/protrac
```
