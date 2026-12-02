# KI-Bewertungsassistenz (local_assignmentaifeedback) – Hochschulanpassung

Moodle-Local-Plugin, das die **Bewertung schriftlicher Hochschularbeiten** (Exposés, Studien- und Seminararbeiten) durch Dozierende unterstützt. Die KI liefert eine **nicht bindende, kriterienbezogene Punkteempfehlung mit Begründung**. Sie vergibt **keine Note** – die finale Bewertung nehmen die Dozierenden vor.

> Diese Version ist eine Anpassung des Plugins „AI Grade" von Brian A. Pool (National Trail Local Schools) an den Hochschulkontext (Deutsch, kriterienbezogen, ohne US-K-12-Spezifika). Siehe [`ANPASSUNGEN-FHGR.md`](ANPASSUNGEN-FHGR.md).

## Funktionen

- **Bewertungsunterstützung** über [`local_ai_manager`](https://github.com/bycs-lp/moodle-local_ai_manager) (lokale Modelle) oder wahlweise das Moodle-Core-AI-Subsystem
- **Abgabetypen**: Online-Text sowie Datei-Uploads (PDF, DOCX, DOC, TXT, PPTX, PPT, ODT)
- **Beurteilungsraster**: Upload eines Rasters (PDF, DOCX, DOC, TXT), das die Bewertung steuert
- **Zwei Instruktionsfelder**: getrennte KI-Anweisungen mit bzw. ohne Raster – diese steuern das Verhalten der KI vollständig
- **Punkteempfehlung statt Note**: Der Vorschlag wird separat gespeichert und im Feedback-Panel angezeigt; es wird **keine** Zahl in den Gradebook geschrieben
- **Einzel- und Sammelbewertung** sowie optional **automatische Bewertung bei Abgabe** (asynchron über den Cron)
- **Volle Kontrolle der Dozierenden** über alle KI-Ausgaben
- Optional **Feedback direkt an Studierende** für formative Abgaben: Das Feedback erscheint nach der Abgabe ohne Prüfung durch Dozierende in der Tabelle „Abgabestatus", mit eigenem Prompt und begrenzter Anzahl Läufe

## Anforderungen

- Moodle 4.5 oder neuer
- **[`local_ai_manager`](https://github.com/bycs-lp/moodle-local_ai_manager)** (ISB Bayern) – wird **separat installiert** und ist als Plugin-Abhängigkeit deklariert
- Alternativ (Backend „Moodle Core AI"): Moodle-AI-Subsystem mit konfiguriertem KI-Anbieter
- Für PDF-Raster/-Abgaben: `pdftotext` (Paket `poppler-utils`), ausser PDF-Abgaben gehen über Open WebUI; ohne lesbaren Text bricht der Lauf mit einer Meldung ab
- PHP-ZipArchive-Erweiterung (für DOCX, PPTX, ODT)

## Installation

Zuerst `local_ai_manager` installieren (siehe dessen Dokumentation), danach dieses Plugin:

```bash
git clone https://github.com/BLC-FHGR/moodle-local_assignmentaifeedback /pfad/zu/moodle/local/assignmentaifeedback
```

Anschliessend **Website-Administration → Benachrichtigungen** aufrufen und das Upgrade
ausführen. Alternativ als ZIP über **Website-Administration → Plugins → Plugins installieren**
hochladen (Ordnername im ZIP muss `assignmentaifeedback` lauten).

**Wichtig:** Bei bestehenden Installationen **nur aktualisieren, nicht deinstallieren** –
Deinstallieren löscht die Plugin-Datenbanktabellen (Konfiguration, gespeicherte Vorschläge).

### Umstieg von `local_aigrade` (Versionen vor v3.0.0-fhgr)

Das Plugin hiess bis und mit v2.6.0-fhgr `local_aigrade` und lag in `moodle/local/aigrade`.
Mit der Umbenennung ist es für Moodle ein **neues Plugin** – die alten Tabellen werden nicht
automatisch weiterverwendet. Der Umstieg läuft so:

1. Verzeichnis umbenennen: `moodle/local/aigrade` → `moodle/local/assignmentaifeedback`
   (bzw. das neue Repository an den neuen Pfad klonen und das alte Verzeichnis entfernen).
2. **Website-Administration → Benachrichtigungen** aufrufen und das Upgrade ausführen.
   `db/install.php` übernimmt dabei einmalig aus `local_aigrade`: Aufgaben-Konfiguration,
   gespeicherte Vorschläge, Plugin-Einstellungen, hochgeladene Beurteilungsraster,
   Capability-Overrides und noch eingereihte Hintergrund-Tasks.
3. Das alte Plugin erscheint danach als **„Fehlt auf dem Datenträger"**. Erst **nachdem** die
   Übernahme geprüft ist, unter **Website-Administration → Plugins → Plugin-Übersicht**
   `local_aigrade` deinstallieren – das löscht die alten Tabellen `local_aigrade_config`
   und `local_aigrade_feedback`.

Die Übernahme überspringt Datensätze, die im Ziel bereits vorhanden sind, und kann ohne
Doppeleinträge wiederholt werden.

> **Hinweis zum `local_ai_manager`:** Die FHGR-Installation nutzt eine minimal gepatchte
> Fassung, die **frei eingebbare Modellnamen** erlaubt (Upstream bietet nur ein Dropdown der
> einprogrammierten Modelle). Wer eigene/lokale Modellnamen wie `gemma4-31b-reasoning`
> verwenden will, braucht diesen Patch – siehe [`docs/local_ai_manager-patch.md`](docs/local_ai_manager-patch.md).

## Konfiguration

### Globale Einstellungen
**Website-Administration → Plugins → Lokale Plugins → KI-Bewertungsassistenz**
- **Name der KI-Assistenz** (Standard: „KI")
- **Standard-Anweisungen (mit Raster)** und **(ohne Raster)** – werden in neue Aufgaben übernommen
- **Standard-Anweisungen (Feedback an Studierende)** – formativer Prompt für Aufgaben mit Feedback direkt an Studierende
- **Konto für automatische Bewertung** und **Zeitlimit für Hintergrund-Anfragen**
- **Verarbeitung von Datei-Abgaben** (siehe unten)

> **Hinweis:** Alle KI-Anfragen laufen im Hintergrund (Moodle-Ad-hoc-Task) – auch die über
> die Bewertungs-Buttons ausgelösten. Der Klick reiht den Lauf ein und antwortet sofort; der
> Vorschlag erscheint im Panel, sobald er fertig ist. Ein laufender **Cron** ist damit
> Voraussetzung für jede KI-Bewertung, nicht nur für die automatische.

### KI-Backend wählen
In den globalen Einstellungen lässt sich das Backend wählen:
- **Local AI Manager (Standard):** nutzt die Modelle des Plugins `local_ai_manager` – ideal für lokal gehostete Modelle. Zusätzlich den **Purpose** wählen (Standard `feedback`); das Modell wird im `local_ai_manager` pro Purpose/Rolle festgelegt. Voraussetzungen: Tool/Modell einem Purpose zugewiesen, Tenant aktiviert, Dozierende mit Capability `local/ai_manager:use` und einmalig bestätigter KI-Nutzung.
- **Moodle Core AI-Subsystem:** nutzt die unter **Website-Administration → KI → KI-Anbieter** eingerichteten Anbieter.

Beachten Sie die Datenschutzvorgaben Ihrer Hochschule (siehe unten).

### Datei-Abgaben über Open WebUI

Standardmässig liest Moodle den Text von Datei-Abgaben selbst aus (PDF mit `pdftotext`).
Alternativ lädt der Modus **„Text von Open WebUI extrahieren lassen"** jede **PDF-, DOCX-
und PPTX-Datei** einer Abgabe zu Open WebUI hoch, lässt den Inhalt mit der dort
konfigurierten Engine auslesen (Standard-Loader, Docling, Tika, OCR …), holt den Text über
`/api/v1/files/{id}/data/content` zurück und löscht die Datei wieder, auch wenn ein Schritt
fehlschlägt. Der Text steht danach im Prompt wie jeder andere Abgabetext, und die
Bewertungsanfrage läuft wie gewohnt über den `local_ai_manager` (mit Protokoll und
Kontingent). Die **RAG-Vorlage** von Open WebUI ist nicht beteiligt: Ihre Regeln
(Quellenangaben `[1]`, keine Tags in der Antwort) kämen sonst dem Bewertungsprompt in die
Quere. Beurteilungsraster, Onlinetext und andere Dateitypen (TXT, ODT, DOC, PPT) werden
immer in Moodle extrahiert.

Wie viel Struktur (Überschriften, Tabellen, Kursivschrift) beim Modell ankommt, bestimmt
die Engine in Open WebUI, nicht das Plugin. Der Standard-Loader liefert etwa reinen Text
wie `pdftotext`; Docling liefert Markdown mit Überschriften und Tabellen.

Voraussetzungen:
- Backend **Local AI Manager**. Mit dem Moodle-Core-AI-Subsystem ist die Einstellung
  ausgeblendet und ohne Wirkung.
- Das KI-Tool, das dem gewählten Purpose zugewiesen ist, nutzt den **ChatGPT-Connector**
  (ohne Azure) mit einem Open-WebUI-Endpunkt, der auf `/api/chat/completions` endet.
  **Endpunkt und API-Schlüssel** werden aus diesem Tool übernommen, für die Rolle des
  Kontos, unter dem der Lauf läuft. Es gibt keine eigenen Zugangsdaten im Plugin.
- Vor dem Hochladen gelten dieselben Prüfungen wie im `local_ai_manager` (Capability,
  Tenant, Sperre, bestätigte Nutzungsbedingungen, Kurs-Scope, Kontingent). Hochladen,
  Auslesen und Löschen gehen **direkt** an Open WebUI und werden im `local_ai_manager`
  weder protokolliert noch gezählt.
- Liegt Open WebUI auf einer internen Adresse oder einem anderen Port als 80/443, muss es
  unter *Website-Administration → Allgemein → Sicherheit → HTTP-Sicherheit* erlaubt sein
  (sonst „The URL is blocked").

Verbindung testen (lädt die Datei hoch, wartet auf die Verarbeitung, zeigt Anfang und Ende
des ausgelesenen Texts und löscht die Datei wieder):

```bash
sudo -u www-data php local/assignmentaifeedback/cli/test_openwebui.php --file=/pfad/test.pdf --user=<benutzername>
```

Steht am Ende der letzte Abschnitt des Dokuments, hat Open WebUI das ganze Dokument ausgelesen.

### Rechte (Capabilities)

| Capability | Erlaubt | Standard |
| --- | --- | --- |
| `local/assignmentaifeedback:grade` | Die KI auf einer Aufgabe **nutzen**: Bewertungs-Schaltflächen, Vorschlags-Panel, automatische Bewertung bei Abgabe | Dozent/in, Dozent/in ohne Bearbeitungsrecht, Manager/in |
| `local/assignmentaifeedback:configure` | Die KI für eine Aufgabe **aktivieren** und deren Einstellungen bearbeiten (Prompts, Beurteilungsraster, automatische Bewertung) | nur Manager/in |
| `local/assignmentaifeedback:viewownfeedback` | Das KI-Feedback zur **eigenen** Abgabe sehen, wenn die Aufgabe es direkt an Studierende gibt | Studierende |

Die Trennung ist gewollt: Wer die Einstellungen bearbeitet, entscheidet, welche Abgaben mit
welchem Prompt an den KI-Anbieter gehen. Ohne `:configure` erscheint der Abschnitt
**KI-Bewertung** im Aufgaben-Formular gar nicht; eine bereits gespeicherte Konfiguration
bleibt beim Speichern der Aufgabe unverändert erhalten.

**Freigabe für einen Kursbereich** (statt site-weit): *Kursbereich → Rechte ändern* →
`local/assignmentaifeedback:configure` für die gewünschte Rolle **erlauben**. Das gilt
dann für alle Kurse und Unterbereiche darunter. Soll auch das blosse Nutzen auf den
Bereich beschränkt sein, zusätzlich `local/assignmentaifeedback:grade` unter
*Website-Administration → Nutzer/innen → Rechte → Rollen verwalten* aus den
Dozierenden-Rollen entfernen und im Kursbereich gezielt erlauben.

## Verwendung

### Aktivieren pro Aufgabe
> Benötigt `local/assignmentaifeedback:configure`.

1. Aufgabe erstellen/bearbeiten → Abschnitt **KI-Bewertung**
2. **KI-Bewertung** aktivieren
3. Optional **„Automatisch bei Abgabe bewerten"** aktivieren (läuft im Cron)
4. Optional die KI-Anweisungen für diese Aufgabe anpassen
5. Optional ein Beurteilungsraster hochladen
6. Speichern

> Mit **„Automatisch bei Abgabe bewerten"** entfällt die Sammelbewertung: Jede Abgabe wird
> ohnehin eingereiht, auch erneut, wenn die studierende Person sie ändert. Die Schaltfläche
> der Einzelbewertung erscheint nur, wenn der Vorschlag zu einer älteren Fassung gehört oder
> der letzte Lauf endgültig fehlgeschlagen ist. Das Vorschlags-Panel in der Einzelansicht
> bleibt – dort erscheint das Ergebnis des automatischen Laufs.

### Einzelbewertung
Abgabe öffnen → Schaltfläche **„Mit KI bewerten"**. Der Vorschlag erscheint im Panel rechts.
Beim Öffnen einer Abgabe ist das Panel **eingeklappt**: Nur die Kopfleiste ist zu sehen, den
Vorschlag öffnen die Dozierenden selbst über **⟨**. Ausgeklappt erscheint es nur, wenn sie den
Lauf gerade selbst über die Schaltfläche gestartet haben.
Mit **„Ins Feedback-Feld übernehmen"** lässt er sich in Moodles Feedback-Editor übertragen;
gespeichert wird er nur durch die Dozierenden selbst.

Das Panel zeigt zusätzlich:
- einen **gelben Hinweis**, wenn die Abgabe nach dem Vorschlag geändert wurde (Vergleich über
  einen Fingerabdruck aus Onlinetext und Datei-Hashes; eine identische Datei erneut
  hochzuladen gilt nicht als Änderung),
- einen **roten Hinweis**, wenn der letzte Bewertungslauf fehlgeschlagen ist, mit der
  Fehlermeldung und dem Vermerk, ob Moodle den Lauf automatisch wiederholt.

### Sammelbewertung
In der Abgabenübersicht **„Alle mit KI bewerten"**. Es werden nur Abgaben verarbeitet, für die noch **kein** KI-Vorschlag vorliegt oder deren Vorschlag zu einer älteren Fassung der Abgabe gehört.

### Feedback direkt an Studierende (formative Abgaben)
Gedacht für Übungen, etwa in der Vorbereitungsphase: Die Studierenden geben ab und erhalten
nach wenigen Minuten ein KI-Feedback, ohne dass Dozierende es prüfen.

1. Im Abschnitt **KI-Bewertung** zusätzlich **„Feedback direkt an Studierende"** aktivieren.
2. Die **KI-Anweisungen (Feedback an Studierende)** anpassen. Sie ersetzen die beiden
   anderen Anweisungsfelder; ein hochgeladenes Raster wird mitgegeben. Soll das Feedback
   z. B. auf Englisch erfolgen, gehört das in diese Anweisungen.
3. Die **maximale Anzahl Feedbacks pro Person** wählen (Standard 5).
4. Für mehrere Versuche müssen Studierende ihre Abgabe nach dem Abgeben noch ändern können,
   etwa mit „Abgabe muss bestätigt werden: Nein".

Ablauf:
- Jede Abgabe (Texteingabe oder Datei) reiht einen Lauf ein, auch ohne „Automatisch bei
  Abgabe bewerten". Ohne Abgabe-Button löst bereits das Speichern die Abgabe aus.
- Die Studierenden sehen auf der Aufgabenseite in der Tabelle **„Abgabestatus"** eine Zeile
  **„KI-Feedback"**: zuerst „wird erstellt" (die Seite fragt selbst nach), danach das
  Feedback mit Hinweis „unverbindlich", Zeitpunkt und Zähler („Feedback 2 von 5"). Findet
  das Skript die Tabelle nicht (z. B. nach einer Änderung in Moodle), erscheint das
  Feedback als eigener Block darunter.
- Ändern sie die Abgabe, bleibt das alte Feedback abgeschwächt sichtbar, bis das neue da ist.
  Ist die Anzahl erreicht, wird kein neues erstellt; ein Hinweis erklärt das.
- Nur Läufe durch Abgeben zählen. Läufe, die Dozierende über die Schaltflächen starten,
  zählen nicht, sind für die studierende Person aber sofort sichtbar. Das Panel der
  Dozierenden weist darauf hin.
- Der Rahmen des Prompts wechselt: Das Feedback spricht die studierende Person mit „Sie" an,
  vergibt keine Punkte (ausser die Anweisungen verlangen es) und ist auf Deutsch, sofern die
  Anweisungen keine andere Sprache verlangen.

Das Feedback wird vor der Anzeige mit Moodles `format_text()` bereinigt. Es setzt keine Note
und erscheint nicht im offiziellen Feedback-Bereich.

## Funktionsweise

1. Die KI liest den eingereichten Text.
2. Sie berücksichtigt Raster bzw. Aufgabenbeschreibung und die Dozierenden-Anweisungen.
3. Sie erstellt eine begründete Punkteempfehlung samt Feedback.
4. Der Vorschlag wird in `local_assignmentaifeedback_feedback` gespeichert – **ohne** Note, **ohne** Eintrag im Kommentarfeld.
5. Die Dozierenden prüfen, übernehmen bei Bedarf und entscheiden final.

## Datenschutz

- Abgabetexte werden an den im `local_ai_manager` (bzw. im Moodle-AI-Subsystem) konfigurierten KI-Anbieter übermittelt. Bei lokal gehosteten Modellen bleiben sie in der eigenen Infrastruktur. Klären Sie die Vereinbarkeit mit den Datenschutzvorgaben Ihrer Hochschule (in der Schweiz insb. revDSG) und informieren Sie die Studierenden.
- Der `local_ai_manager` protokolliert Prompt und Antwort in `local_ai_manager_request_log` (Zugriff über Capabilities steuern).
- Dieses Plugin speichert pro Abgabe nur den KI-Vorschlag, einen Fingerabdruck der Abgabe (SHA-1, kein Inhalt), die Anzahl Feedback-Läufe durch Abgeben und die Fehlermeldung des letzten fehlgeschlagenen Laufs (ohne Abgabeinhalt). Es implementiert die Moodle-Privacy-API.
- Mit **Feedback direkt an Studierende** sehen die Studierenden die KI-Ausgabe ungeprüft. Informieren Sie sie, dass das Feedback KI-generiert ist und Fehler enthalten kann; die Anzeige trägt einen entsprechenden Hinweis.
- Im Modus „Text von Open WebUI extrahieren lassen" werden PDF-, DOCX- und PPTX-Dateien zu Open WebUI hochgeladen und nach dem Auslesen wieder gelöscht. Wird der Prozess hart abgebrochen (z. B. Zeitlimit), kann eine Datei in Open WebUI liegen bleiben. Hochladen und Auslesen erscheinen **nicht** im Protokoll des `local_ai_manager`; die Bewertungsanfrage mit dem Text schon.
- Diese Version enthält **kein** Debug-Logging von Abgaben und **keinen** externen Google-Docs-Abruf (in der Ursprungsversion vorhanden, aus Datenschutzgründen entfernt).

## Grenzen

- Nur **Textinhalte** werden bewertet; Bilder, Formatierung, Layout, Tabellen/Diagramme und Folien-Design können nicht beurteilt werden. Im Open-WebUI-Modus hängt das von der dort eingestellten Engine ab (z. B. Docling: Überschriften und Tabellen).
- Kann eine Datei der Abgabe oder das Raster nicht gelesen werden (z. B. `pdftotext` fehlt, eingescanntes PDF ohne Text, alte `.doc`-Datei), bricht der Lauf ab, ohne die KI anzufragen. Die Meldung erscheint im Panel der Dozierenden (Studierende sehen bei direktem Feedback den allgemeinen Hinweis, dass das Feedback nicht erstellt werden konnte); der Lauf wird nicht automatisch wiederholt.
- Gut geeignet für textlastige Arbeiten; nicht geeignet, wenn visuelle Gestaltung Bewertungskriterium ist.

## Dokumentation

- [`ANPASSUNGEN-FHGR.md`](ANPASSUNGEN-FHGR.md) – Änderungen gegenüber dem Upstream „AI Grade"
- [`CHANGELOG.md`](CHANGELOG.md) – Änderungen der FHGR-Fassung
- [`CHANGELOG-upstream.md`](CHANGELOG-upstream.md) – Changelog des Upstream-Plugins bis v1.7.2
- [`docs/ROADMAP.md`](docs/ROADMAP.md) – Weiterentwicklung
- Systemprompts und Beurteilungsraster sind kurs- bzw. aufgabenspezifisch und werden **nicht** in diesem Repository gepflegt (`docs/prompt-und-raster/` ist in `.gitignore`). Sie werden pro Aufgabe im Feld „KI-Anweisungen“ bzw. als Raster-Datei hinterlegt.
- [`docs/local_ai_manager-patch.md`](docs/local_ai_manager-patch.md) – benötigter Patch am `local_ai_manager`

## Credits & Lizenz

- **Ursprünglicher Autor**: Brian A. Pool, National Trail Local Schools (© 2025/2026)
- **Hochschulanpassung**: FH Graubünden (© 2026)
- **Lizenz**: GNU GPL v3 oder später

Dieses Programm ist freie Software gemäss GNU General Public License v3 (oder später). Es wird ohne jede Gewährleistung bereitgestellt. Siehe <https://www.gnu.org/licenses/>.
