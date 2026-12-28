# LoxBerry-Plugin: Spotpreis Tibber

Version 0.9.57

Holt die stündlichen Strompreise aus dem eigenen **Tibber-Konto**, dazu die
Verbrauchshistorie samt Kosten und — mit einer **Tibber Pulse** — die
Momentanleistung im Sekundentakt. Alles geht an Loxone: über einen
tokengeschützten HTTP-Endpunkt (der Weg der Baustein-Listen) oder über MQTT
(ab Werk aus); beide Wege liefern dieselben Werte.

Reines PHP, kein venv, kein PEP-668-Umweg. Läuft mit PHP 7.4 und 8.x,
LoxBerry 3.x und 4.

## Neu in 0.9.57

- **Keine rote Meldung mehr vor der Einrichtung:** Direkt nach der Installation meldete das Plugin „es ist kein Zugangstoken hinterlegt“, bevor man eines eintragen konnte. Jetzt kommt diese Meldung nur noch, wenn das Token fehlt, obwohl schon Preise geholt wurden. Das gilt auch für SignalBot und die Ansage.
- **Kein Fehlalarm nach einem Stromausfall:** War der LoxBerry länger als zwei Stunden aus, genügte ein einziger misslungener Abruf nach dem Start für die Meldung „der Preisabruf misslingt“. Jetzt zählt nur noch die Zeit, in der das Plugin lief: Gemeldet wird, wenn der Abruf nach dem Start zwei Stunden lang (oder drei Abruftakte) nicht gelingt.
- **Eine Störung wird nur noch einmal gemeldet:** Änderte sich während eines Ausfalls der Wortlaut des Fehlers, etwa von „Serverfehler 502“ auf „503“, kam jedes Mal eine neue rote Meldung. Jetzt gibt es eine Meldung je Störung; die nächste kommt erst, wenn der Abruf dazwischen wieder gelungen ist.
- Gelingt der Abruf wieder, während die Störungsmeldung an SignalBot oder die Ansage noch wartet, entfällt sie.
- **SignalBot zu Beginn der Ansagezeit:** Begann eine Störung kurz vor der Ansagezeit, während noch eine andere Ansage lief, konnte ihre Meldung an SignalBot verloren gehen und nur die Ansage kam. Jetzt kommen beide.
- Fällt ein Ereignis an, während gerade eine Ansage oder Meldung hinausgeht, folgt es jetzt unmittelbar danach. Bisher blieb es liegen, bis das nächste Ereignis kam, und verfiel nach zehn Minuten.
- **Dieselbe Meldung nicht mehr bei jedem Lauf:** War der Datenordner voll oder nur lesbar, kam die Störungsmeldung bei jedem Lauf wieder. Jetzt kommt sie einmal.
- **Ansagen oder SignalBot während einer Störung eingeschaltet:** Die Störung steht dann schon im Benachrichtigungsbereich des LoxBerry und wird nicht ein zweites Mal gemeldet. Gemeldet wird erst die nächste.
- **Ansagen und SignalBot:** Tritt dieselbe Störung nach einer Entwarnung bald wieder ein und hält an, kommt die zweite Meldung, sobald die eingestellte Sperre („Dieselbe Meldung frühestens wieder nach“) vorbei ist; bisher blieb sie aus. Wer die Ansage ausschaltet, während eine Meldung noch auf das Ende der Sperre wartet, bekommt sie über SignalBot, sofern das eingeschaltet ist.
- Die Merker früherer Monatsberichte werden aufgeräumt.
- **Healthcheck bei voller oder gesperrter Speicherkarte:** Lassen sich Daten- oder Konfigurationsordner des Plugins nicht beschreiben, nennt der Healthcheck das jetzt als Warnung.
- **Behoben – „Günstigstes Fenster beginnt“ bei jedem Fenster:** Die Sperre („Dieselbe Meldung frühestens wieder nach“) hielt auch die Ansage und die Meldung an SignalBot für das nächste Fenster zurück, wenn die Fenster kurz hintereinander lagen. Jetzt kommt für jedes Fenster genau eine.
- **SignalBot ohne Broker:** Ist der MQTT-Broker gerade nicht erreichbar, holt das Plugin die Meldung einer anhaltenden Störung nach, sobald er wieder da ist. Bisher ging sie verloren.
- **LoxBerry-Benachrichtigung geht nicht mehr verloren:** Nimmt der Webserver des LoxBerry sie gerade nicht an, etwa kurz nach einem Stromausfall, versucht es das Plugin später erneut. Sie zählt im LoxBerry jetzt als Meldung dieses Plugins; bisher zählte sie als Meldung des Systems. Danach richtet sich, ob der LoxBerry dazu eine E-Mail schickt.

## Neu in 0.9.56

- **Healthcheck in allen Plugins gleich:** Der Healthcheck läuft jetzt über ein gemeinsames Modul. Die Meldungen gibt es in Deutsch und Englisch, ein Fehler nennt den Namen des Plugins, und bricht die Selbstprüfung ab, steht das da statt eines Fragezeichens. Fehlende Haken im MQTT-Gateway V2 sind nur noch ein Hinweis, keine Warnung mehr.
- Fehlt in der `general.json` die Angabe, ob das MQTT-Gateway von selbst startet (LoxBerry 3.0), gilt es jetzt wie bei LoxBerry selbst als eingeschaltet. Bisher meldete das Plugin dort zu Unrecht, das Gateway sei aus.
- Geht die Datei mit dem Tibber-Token verloren oder ist sie beschädigt, holt das Öffnen der Seite sie aus der Zweitschrift zurück. Bisher musste das Token neu eingetragen werden.
- Ist eine Einstellungsdatei beim Update leer oder beschädigt oder steht nur `{}` darin, bleibt die Zweitschrift erhalten und die Einstellungen kommen aus ihr zurück. Bisher überschrieb das Update die Zweitschrift, wenn in der Datei nur `{}` stand.
- Meldungen zum MQTT-Broker nennen den Grund in Worten statt mit einer Kennung.
- Während einer Aktualisierung fassen „Starten“ und „Neu starten“ den Dienst nicht an und sagen es. Die Installation startet ihn am Ende selbst, wenn er vorher lief; „Anhalten“ wirkt weiterhin und gilt auch danach.
- Wird eine abgebrochene Aktualisierung wiederholt, etwa nach einem Stromausfall, kommen Einstellungen und Daten auf den Stand davor zurück.
- Springt die Uhr des LoxBerry während einer Aktualisierung zurück, ruht der Hintergrundlauf trotzdem bis zu ihrem Ende. Bisher konnte er mitten in der Aktualisierung anlaufen.

## Neu in 0.9.55

- **Berichtigt:** Im Reiter *Test* war die Zeile zum Schutzmerkmal der Formulare rot, obwohl jedes Formular eines trägt. Gezählt wird jetzt je Formular statt über die ganze Seite.
- **Berichtigt:** Die Zeile „Nennt die Themenliste, was wirklich gesendet wird?“ war rot, weil sie die drei Themen `schwelle/…` unter ihrem früheren Namen suchte. Gesendet werden sie unverändert.

## Neu in 0.9.54

- Reiter *Test*: Eine neue Zeile prüft, ob das Entfernungsskript des Plugins noch da ist. LoxBerry löscht es mit, wenn das Plugin Spotpreis aWATTar entfernt wird; dann hilft es, Spotpreis Tibber in derselben Fassung noch einmal zu installieren.
- Beim Start des Pulse-Dienstes wird seine Ausgabe in `tibber_start.log` festgehalten, bei jedem Start neu. Scheitert ein Start, steht dort der Grund.
- **Berichtigt – ungültige Angaben zur Sprachausgabe:** Steht in der Konfigurationsdatei ein ungültiger Wert (etwa der Port 0 nach einer Bearbeitung von Hand), gilt die Ansage als ausgeschaltet. Bisher arbeitete das Plugin mit dem ungültigen Wert weiter. Der gelbe Kasten über den Reitern nennt das Feld und den Stand, der wirklich gilt.
- Das Entfernungsskript und das Dienstskript erkennen das LoxBerry-Verzeichnis nur noch an, wenn darin `config/system/general.json` liegt.
- **Neuer Reiter „Schaubild“:** Er zeigt die Preise der nächsten Stunden, den Fahrplan der Schaltregeln und den eigenen Verbrauch der letzten 30 Tage; die Schwellen „günstig“ und „teuer“ und die Länge des günstigsten Fensters lassen sich dort ziehen und übernehmen. Schaltbefehle hat dieses Plugin nicht; das Schaubild ändert nur diese drei Einstellungen.
- Beschriftungen sind mit ihrem Eingabefeld verbunden: Ein Klick auf den Text setzt den Cursor in das Feld, und ein Vorleseprogramm nennt es.
- Kommt ein Eingabewert als Liste statt als Text, antwortet das Plugin mit „400“ und einer Erklärung statt mit einer PHP-Meldung.
- Reiter *Test*: Ist ein Eintrag der Sprachausgabe ungültig, nennt die Prüfzeile ihn samt Grund. Bisher stand dort nur, dass die Ansage aus ist.

## Neu in 0.9.53

- Gemeinsames Sprachmodul 1.5.1 (Beitrag von Liver64, AWM-Abfuhr PR #4): Ist das Plugin Sonos4Lox auf demselben LoxBerry installiert und sind dort Zonen eingerichtet, wird die Sonos-Zone (Sprachausgabe und weitere Ausgabeziele) aus einer Liste gewählt statt von Hand eingetippt. Ohne Sonos4Lox bleibt das Eingabefeld. Ein gespeicherter Zonenname, den Sonos4Lox nicht mehr kennt, bleibt erhalten und wählbar.
- Interne Verweise in Kommentaren vereinheitlicht; am Verhalten ändert sich nichts.

## Neu in 0.9.51

- **Themen-Präfix auf einem gemeinsamen Bereich (Entscheidung des Hausherrn 23.11.2026 „Nur gemeinsame Bereiche“):** Ein MQTT-Präfix, das einer der gemeinsamen Bereiche unter `haus/` ist oder darin beginnt (`haus/<bereich>` bzw. `haus/<bereich>/…` für abfahrt, abfuhr, alarm, ansage, anwesenheit, energie, fahrzeug, kalender, klima, pv, raumklima, sonne, speicher, strompreis, szene, tag, tuer, usv, wetter), weisen Speichern im Reiter *MQTT* und das Zurückspielen einer Sicherung jetzt mit Namen ab: Dort liefern die Plugins einander Zustände ohne eigenes Präfix. `haus` allein und andere Präfixe unter `haus/` (etwa `haus/fenster`) bleiben erlaubt; Groß und Klein zählen wie bei MQTT. Ist ein solches Präfix schon gespeichert, ändert sich am Betrieb nichts – das Plugin sendet weiter darunter, nennt es einmal im Protokoll, und der Reiter *Test* zeigt die Zeile „Liegt das Themen-Präfix außerhalb der gemeinsamen Bereiche unter haus/?“ rot. Liste und Texte kommen aus dem gemeinsamen Modul `haus_bereiche.php`.
- **Gespeicherte Einstellungen, die beim Laden nicht gelten (Entscheidung des Hausherrn 23./24.11.2026, Regeln/05 „Lade-Beanstandungen“):** Trägt die Konfigurationsdatei einen ungültigen Wert, rechnet das Plugin weiter mit einem Wert in seinen Grenzen, sagt es aber jetzt. Ein gelber Kasten über den Reitern nennt jetzt jedes Feld mit gespeichertem und verwendetem Wert, die Selbstprüfung im Reiter *Test* zeigt die Zeile „Gelten die gespeicherten Einstellungen beim Laden so, wie sie gespeichert sind?“ rot, und das Protokoll nennt die Namen einmal je Änderung. Bis 0.9.50 geschah das still – Grenzen des Fahrplans und der Regeln wurden geklemmt, PV-Quelle und -Einheit, Art und Frist einer Regel auf die Vorgabe gesetzt –, und der Minutenlauf und jedes Speichern schrieben die bereinigte Konfiguration in die Datei. Speichern behält bei einem genannten Feld, das Sie nicht ändern, den gespeicherten Wert, und die angezeigten Werte übernimmt nur der Knopf „Angezeigte Werte übernehmen“ mit gesetztem Haken. Token und Zugangsdaten erscheinen in keiner Meldung mit ihrem Wert, das Protokoll nennt keinen Wert. Gemeinsames Sicherungsmodul 1.3.0.
- **Meldung auch ohne geöffnete Oberfläche (Entscheidung des Hausherrn 24.11.2026):** Gespeicherte Einstellungen, die beim Laden nicht gelten, meldet jetzt auch der Minutenlauf einmal ins Protokoll – bisher erfuhr davon nur, wer die Oberfläche öffnete. Der Minutenlauf schreibt dabei nichts in die Konfiguration; ergänzt und übernommen wird weiterhin nur über die Oberfläche.
- **Statusmeldungen an SignalBot (Auftrag des Hausherrn 23.11.2026):** Im Reiter *Einstellungen* steht unter den Sprachansagen der neue Block „Meldungen an SignalBot“, ab Werk aus. Eingeschaltet schickt das Plugin dieselben Anlässe, die es ansagen kann – je Anlass eigener Haken, auch ohne eingerichtete Ansage – als Nachricht über MQTT an das Plugin SignalBot (Thema `haus/meldung/<ordner>`, nie retained; SignalBot ab 0.9.44 mit „Meldungen unter haus/meldung annehmen“ und diesem Ordner unter „Meldungen anderer Plugins annehmen von“). Dieselbe Meldung frühestens wieder nach der eingestellten Sperre (Vorgabe 60 Minuten), „wieder da“ nur nach einer gemeldeten Störung, höchstens 10 Nachrichten je Stunde, darüber eine Sammelzeile; die Nachtruhe stellt SignalBot. Ein Text, der wie ein Zugangsdatum aussieht, geht nicht hinaus. Der Knopf „Testmeldung senden“ prüft den Weg mit Quittung, die Zeile darunter nennt die letzte. Gemeinsames Modul `meldung.php`, Texte im Abschnitt `[SIGNALMELDUNG]`.

## Neu in 0.9.50

- Gemeinsames Sprachmodul 1.5.0 (Entscheidung des Hausherrn 22.11.2026): Die Nachtruhe der Ansagen kann an Nicht-Schultagen (Samstag, Sonntag, Feiertage, Ferien) später enden. Neues Feld „Nachtruhe an Nicht-Schultagen bis“ bei „Wann gesprochen wird“, ab Werk leer: Dann gilt die Zeit, die im Plugin Ferien und Feiertage eingestellt ist (MQTT-Thema `haus/ansage/nachtruhe_frei_bis`); ohne sie endet die Nachtruhe wie an Schultagen. Ob heute ein Schultag ist, sagt `haus/kalender/heute/frei` (nur bei `haus/kalender/datum` = heute); ohne diese Aussage zählen nur Samstag und Sonntag. Dringende Ansagen übergehen die Nachtruhe wie bisher. Ohne Vorgabe und ohne eigene Zeit ändert sich nichts.
- Reiter Test: neue Zeile zum Ende der Nachtruhe an Nicht-Schultagen (Quelle der Zeit, Art des heutigen Tages).
- Nach einer Beanstandung zeigt das Formular auch das neue Feld mit dem eingegebenen Wert wieder an.

## Neu in 0.9.49

- Die Kopfzeile zeigt jetzt die installierte Fassung, einheitlich in allen Plugins.

## Neu in 0.9.48

- **Neu – Prüfzeile „Ist die Systemuhr synchron?“ (gemeinsames Uhrmodul):** Der Reiter „Test“ vergleicht die Systemuhr des LoxBerry mit der Kopfzeile Date der Antworten von Tibber und meldet nur: Haken bis 30 s Abweichung, gelber Punkt darüber, ohne Messung „nicht feststellbar“. `timedatectl` steht nur als Hinweis dabei. Die letzte Abweichung liegt in `data/plugins/spotpreistibber/uhr.json`; dafür liest das Plugin bei den Abfragen über curl die Kopfzeile Date mit, am Abruf selbst ändert sich nichts. Ob eine falsche Uhr die Anmeldung bricht, ist nicht gemessen. Gemessen auf dem Arbeitsrechner: Selbsttest des Moduls unter PHP 7.4, 8.4 und 8.5 und mit Python, Kreuzprobe PHP/Python, Syntax aller geänderten Dateien; die Messung gegen die echte Cloud und am Gerät ist nicht gemessen.

## Neu in 0.9.47

- **Behoben – Takt lief während des Updates:** Während einer Aktualisierung ruht jetzt der Minutentakt, bevor irgendetwas angelegt wird. Bis 0.9.46 lief er in der Lücke zwischen dem Löschen der alten Fassung und `postinstall.sh` und legte im Datenordner `.letzter_preise`, `.letzter_verbrauch`, `.meld_kein_notify`, `.meld_preise`, `.meld_verbrauch`, `.notify_token`, `ansage_anlaesse.json`, `ansage_senden.lock`, `ansage_warte.json`, `stand.json` neu an. Ist die Marke eine Stunde oder älter, liegt sie in der Zukunft oder enthält sie keine Unixzeit, gilt sie nicht, damit eine abgebrochene Aktualisierung den Takt nicht dauerhaft stilllegt. Alle Plugins dieser Reihe fragen die Marke mit demselben Block ab. Es wirkt schon beim Update auf diese Fassung, denn der Installer legt die Takte der neuen Fassung vor der Lücke an, und das `preupgrade.sh` der neuen Fassung legt die Marke an. Gemessen in einer Nachstellung des Update-Ablaufs auf dem Arbeitsrechner (WSL); am Gerät nicht gemessen.
- **Gemeinsames Sprachmodul 1.4.4:** Das Modul bringt einen gemeinsamen Weg mit, die Einstellungen der Sprachausgabe in der Konfiguration zu prüfen: unbekannte Einträge verwerfen, jeden ungültigen Eintrag einzeln nennen und alles mit denselben Sätzen melden. Dieses Plugin ruft diesen Weg nicht auf; an seinem Verhalten ändert sich dadurch nichts. Gemessen auf dem Arbeitsrechner: Abschrift byte-gleich mit der Stammfassung 1.4.4, Abschnitt [ANSAGE] der Sprachdateien um die drei Sätze dieses Wegs ergänzt und gleich der Textdatei 1.4.4 (317 Schlüssel), Syntax unter PHP 7.4 und 8.4; am Gerät nicht gemessen.

## Neu in 0.9.46

- **Einstellungen sichern und zurückspielen mit dem gemeinsamen Sicherungsmodul 1.2.11 statt 1.2.9:** Neu in 1.2.10 ist, dass ein leerer Wert auch in einem Teil der Sicherung, der nur aus einem einzelnen Wert besteht (etwa einem Zugangsschlüssel in einer eigenen Datei), einen gesetzten Wert nicht mehr überschreibt; er bleibt stehen und wird in der Meldung genannt. Dieses Plugin führt keinen solchen Teil; an seinem Verhalten ändert sich dadurch nichts. Gemessen mit dem Prüfstand auf dem Arbeitsrechner unter PHP 7.4 und 8.4 (3 Vorfassungen zurückgespielt). Am Gerät nicht gemessen.
- **Sicherungsmodul 1.2.11:** Wandelt ein Plugin beim Zurückspielen eine Sicherung aus einer Textdatei um, sagt die Meldung das jetzt mit einem gemeinsamen Satz, und Mängel darin werden in allen Plugins mit denselben Bezeichnungen genannt. Dieses Plugin wandelt keine Textdateien um; an seinem Verhalten ändert sich dadurch nichts. Gemessen mit dem Prüfstand auf dem Arbeitsrechner unter PHP 7.4 und 8.4. Am Gerät nicht gemessen.

## Neu in 0.9.45

- **Verhalten geändert – Einstellungen sichern und zurückspielen mit dem gemeinsamen Sicherungsmodul 1.2.9 statt 1.2.2:**
  - Eine Sicherungsdatei, die ein Editor mit einer unsichtbaren Markierung am Anfang (UTF-8-BOM) gespeichert hat, wird jetzt gelesen wie ohne sie. Bis 0.9.44 wurde sie als nicht lesbare Sicherung abgewiesen.
  - Einträge der geltenden Einstellungen, die diese Fassung nicht kennt (etwa aus einer Bearbeitung von Hand), fallen beim Zurückspielen weiter weg, werden jetzt aber mit ihrem Namen genannt, nie mit ihrem Wert. Bis 0.9.44 fielen sie still weg.
  - Jede unbekannte Einstellung wird in der Meldung genau einmal genannt.
  - Die übrigen Neuerungen der Modulfassungen bis 1.2.9 betreffen Fähigkeiten, die dieses Plugin nicht nutzt; an ihm ändert sich dadurch nichts.
- **Knopf „Dokumentation“:** `plugin.cfg` nennt jetzt `WEBSITE=` mit diesem Repository; LoxBerry übernimmt die Adresse bei der Installation und zeigt sie in der Plugin-Verwaltung als Knopf.
- Sicherungen der früheren Fassungen werden weiter angenommen wie bisher; gemessen mit dem Prüfstand auf dem Arbeitsrechner unter PHP 7.4 und 8.4, der über einen Webserver die echten Knöpfe drückt und 3 Vorfassungen zurückspielt. Am Gerät nicht gemessen.

## Neu in 0.9.44

- **Verhalten geändert – Einstellungen sichern und zurückspielen nach der gemeinsamen Vorlage:** Die Knöpfe im Reiter *Einstellungen* arbeiten jetzt mit demselben Sicherungsmodul (1.2.2) wie die übrigen Plugins dieser Reihe. Für den Anwender ändert sich:
  - **Zurückspielen nur mit Haken:** Zwischen dem Feld für die Sicherungsdatei und dem Knopf „Einstellungen zurückspielen“ steht ein Haken „Ja, die geltenden Einstellungen durch die Sicherung ersetzen“, ab Werk aus. Ohne ihn wird die Datei nicht gelesen und nichts geändert, und die Meldung sagt es. Haken, Text und die Prüfung der hochgeladenen Datei (über das Formular gekommen, höchstens 256 KB) kommen aus dem Modul und sind in allen Plugins dieser Reihe gleich.
  - Eine Einstellung, die diese Fassung nicht kennt, wird nicht übernommen und mit ihrem Namen gemeldet, nie mit ihrem Wert – oben in der Datei und in den Blöcken (Schaltregeln, Sprachausgabe, Regeln für die Ansagen). Die übrigen Einstellungen werden zurückgespielt. Bis 0.9.43 wies ein unbekannter Name die ganze Datei ab.
  - Ein leerer Wert in der Sicherung überschreibt keinen bestehenden; der bisherige Wert bleibt, und die Meldung nennt den Namen. Bis 0.9.43 galt das nur für das Aktionstoken; ein leeres MQTT-Thema etwa wies die ganze Datei ab.
  - Eine Datei ohne das Kennzeichen `_plugin` wird als Ganzes abgewiesen; bis 0.9.43 wurde sie als Sicherung einer Fassung vor 0.9.7 angenommen. Jede Sicherung dieses Plugins seit 0.9.7 trägt das Kennzeichen `spotpreistibber`; es bleibt.
  - Fehlt in einer Sicherung einer älteren Fassung eine später hinzugekommene Einstellung, behält sie wie bisher ihren geltenden Wert; die Meldung nennt sie jetzt mit dem Satz des Moduls. Neu gilt das auch für die Einstellungen des Fahrplaners (Schaltregeln, Hysterese, PV- und Speicherquelle, Budgets): Sicherungen aus 0.9.7 bis 0.9.10, die sie noch nicht kannten, wurden bis 0.9.43 abgewiesen und werden jetzt angenommen.
  - Ein Vermerk, der nie aus einer Sicherungsdatei kommt (dass ein Sprechtoken aus einem Nachbar-Plugin übernommen wurde), behält beim Zurückspielen seinen geltenden Wert, auch wenn eine Datei einen anderen trägt. Bis 0.9.43 fiel er dann auf leer.
  - Die Warnung am Knopf „Einstellungen sichern“ (Werte, die das Zurückspielen abweisen würde) entsteht jetzt aus derselben Prüfung wie beim Zurückspielen.
- **Gateway-Aussage berichtigt** (Reiter *Einbindung in Loxone*, Schritt 1): Die Virtuellen Eingänge für den MQTT-Weg legt man in Loxone Config mit genau dem Titel aus der Tabelle an; das Gateway ordnet nur über den Namen zu. Bis 0.9.43 stand dort, das Gateway erzeuge die Namen der Eingänge selbst.
- Unverändert: Eine Datei mit einem unzulässigen Wert ändert gar nichts, und alle Beanstandungen werden genannt. Das Aktionstoken und das Tibber-Zugangstoken gehören in die Datei, die Sprechtoken nicht; das Zugangstoken geht beim Zurückspielen in seine eigene Datei. Der Merker „war Anbieter“ für `haus/strompreis` bleibt, die Zweitschrift zieht mit, und die Meldung sagt, was mit dem Pulse-Dienst geschah.
- Gemessen mit einem Prüfstand auf dem Arbeitsrechner unter PHP 7.4 und 8.4, der über einen Webserver die echten Knöpfe drückt, mit den Sicherungen aller 37 Vorfassungen von 0.9.7 bis 0.9.43 (alle angenommen); am Gerät nicht gemessen.

## Neu in 0.9.43

- **Schwellen-Push** (ab Werk aus), im Reiter *Einstellungen* unter „Schwellen-Push (unabhängig von den Stunden)“: eine Meldung, wenn der Preis `CUR` unter eine eigene Schwelle fällt, und eine, wenn er wieder über Schwelle + Hysterese steigt – unabhängig von `LEVEL`/`TLEVEL` und den Ansagezeiten. Je Richtung kommt in der Sperrzeit (Vorgabe 60 Minuten) höchstens eine Meldung. Nach dem Einschalten und nach jeder Änderung von Schwelle oder Hysterese wird der Ausgangszustand ohne Meldung übernommen; gemeldet wird ein Wechsel. Ohne gültigen Preis (Abruf zu alt, keine Preise) wird nicht gerechnet.
- Neue Felder der Statuszeile `SCHWELLE_UNTER` (1 = Preis unter der Schwelle), `SCHWELLE_MELDUNG_UNTER` und `SCHWELLE_MELDUNG_UEBER` (je fünf Minuten 1 nach einer Meldung); über MQTT `schwelle/unter` (zurückbehalten), `schwelle/meldung_unter` und `schwelle/meldung_ueber` – dieselben Namen wie in Spotpreis aWATTar und Octopus Dynamic. Den Push verschickt der Miniserver: einen Benachrichtigungsbaustein an `SCHWELLE_MELDUNG_UNTER` hängen. Unter Gateway V2 stehen die drei Themen nur bei eingeschaltetem Schwellen-Push in der Hakenliste.
- Jede Auslösung steht als Zeile im Protokoll, auch eine gesperrte. Der Reiter *Test* rechnet die Zustandsfolge an einer Preisreihe nach und prüft, ob der Minutenlauf die Schwelle rechnet und der abgelegte Zustand zum Preis passt.
- Eine Sicherung aus 0.9.42 oder früher wird weiter angenommen; die vier neuen Einstellungen behalten dann ihren geltenden Wert.

## Neu in 0.9.42

- Gemeinsames Sprachmodul 1.4.3: Als LoxBerry-Wurzel aus `LBHOMEDIR` gilt für die Sprachausgabe nur noch ein Ordner mit `config/plugins`, `data/plugins` und `config/system/general.json`; bis 1.4.2 genügte `config/system`, und ein Prüfstand oder Rest mit diesem Ordner wurde wie ein LoxBerry gelesen. Auf einem LoxBerry ändert sich nichts.

## Neu in 0.9.41

- Zwei Kommentare in `bin/tb_cron.php` und `bin/tb_pulse.php` nennen keinen Windows-Benutzerpfad mehr. Am Verhalten des Plugins ändert sich nichts.

## Neu in 0.9.40

- Gemeinsames Sprachmodul 1.4.2: Wird eine Ansage bewusst nicht gesprochen (gerade eben schon gesagt, gesperrt oder Ruhezeit), steht das im Protokoll jetzt so – und nicht mehr als Fehler.

## Neu in 0.9.39

- PV-Prognose: Unter der Adresse der PV-Prognose steht ein Link zum Azimut-Werkzeug (azimut.polka-umwelt.de). Dort das Haus im Luftbild suchen und mit „Orthogonales Messen“ am First entlang klicken. Die angezeigte Gradzahl („Abweichung von Süden“, 0 = Süden, Osten negativ, Westen positiv) zählt wie forecast.solar und kommt unverändert an die Stelle „Ausrichtung“ in der Adresse.

## Neu in 0.9.38

- **Update:** Scheitert die Sicherung oder die Marke, bricht das Update ab und die bisherige Fassung bleibt.
- **Sprechtoken:** Ein von Hand eingetragenes Alexa- oder Google-Token wird nicht mehr vom Token des Nachbar-Plugins überschrieben.
- **Formular:** Tafel- und HomePod-Felder gehören jetzt zu den Feldern, die eine Beanstandung im Formular mitführt und markiert. Ein beanstandeter Tafel- oder HomePod-Name bleibt zur Korrektur im Feld stehen.
- **Planer:** Eine Regel mit Frist läuft jetzt nur noch die bestellte Dauer, sobald die Preise bis zur Frist bekannt sind; vorher lief sie bei steigenden Preisen bis zur Frist durch.

## Neu in 0.9.37

- Vor einem Download wird jeder offene Ausgabepuffer geleert: PHP-Warnungen oder Reste landen nicht mehr in der heruntergeladenen Datei.

## Neu in 0.9.36

* **Ansagen auch auf den offenen Dashboard-Tafeln, ab Werk an.** Mit Dashboard ab 0.9.40 und einer offenen Tafel kommt jede Ansage dieses Plugins auch dort an: Gong, Sprache und der Text groß. Ohne Dashboard oder ohne offene Tafel wird das Ziel ohne Fehler übergangen. Ausschalten: Reiter *Einstellungen*, Haken „Auch auf offenen Dashboard-Tafeln ansagen“; ein gespeichertes Aus bleibt. Es gelten dieselben Regeln wie für die Lautsprecher.
* **Gemeinsame Sprachausgabe 1.4.0.** Einstellungen und ein gespeichertes Aus bleiben, wie sie sind; am Gerät ist nichts einzurichten.

## Neu in 0.9.35

**Ab dieser Fassung sind die Sprachansagen ab Werk an, auch nach einem Update, wenn Sie die Ausgabeart nie gespeichert haben.** Eine gespeicherte Einstellung bleibt, wie sie ist, auch „aus“. **Ausschalten:** Reiter *Einstellungen*, Abschnitt Sprachausgabe, Ausgabeart **„aus“** wählen und speichern; das bleibt auch nach jedem weiteren Update aus.

* **Was angesagt wird:** das günstigste Fenster beginnt, Preisabruf gestört, jeder Anlass mit eigenem Haken; nachts schweigt beides. Eine gesetzte Ansagezeit gilt weiter.
* **Wohin:** ab Werk zugleich Loxone Music Server (braucht seine Adresse), Google-Lautsprecher über Chromecast4lox (braucht dort ein Standardgerät oder hier den Namen) und Amazon Echo über Alexa-NG. Ein Ziel, das nicht bereitsteht, wird ohne Fehler übergangen; der Reiter *Test* sagt, was ihm fehlt. Das Sprechtoken der beiden Plugins müssen Sie nicht abschreiben: Es wird übernommen, in der Konfiguration gespeichert und nachgezogen; ein von Hand eingetragenes bleibt.
* **Wann nicht:** Nachtruhe 22 bis 7 Uhr (einstellbar, wird nicht nachgeholt; dieses Plugin hat nichts Dringendes), dieselbe Ansage höchstens einmal in 30 Minuten (einstellbar) und solange Loxone das retained MQTT-Thema `haus/ansage/ruhe` auf 1 setzt. Die Testansage im Reiter *Test* spricht immer.
* **Der Minutenlauf wartet nicht auf Lautsprecher:** Gesprochen wird in einem eigenen Vorgang.
* **Berichtigt:** Der Leser der Haus-Themen hat jetzt auch beim Lesen eines Pakets eine feste Frist.


## Neu in 0.9.34

Bilder der Einbindung erneuert: Die Seitenbilder zeigen jetzt die Musterprojekt-Seiten in der Hausform (MQTT-Gateway V2 und Befehlsbrücke statt der früheren HTTP-Vorlagen). Sonst keine Änderung gegen 0.9.33.

## Neu in 0.9.33

Gruppe 43 (Hausform). Alles Neue ist ab Werk aus; wer die HTTP-Vorlage nutzt, ändert nichts – der Endpunkt bleibt
beim Update offen, eine Neuinstallation hat ihn aus.

- **MQTT-Gateway V2:** Reiter MQTT mit der Tabelle der anzuhakenden Datenpunkte (Thema, Name in Loxone, Noncached
  genau bei `status/ok`, `status/zaehler` und den 24 Stundenpreisen `stunde/N/ct`) aus einer Quelle; Reiter Test
  prüft die Haken (einheitliche Prüfzeile). Bestehende Themen bleiben – `tibber/rank`, `tibber/rankd`,
  `tibber/status/*` liest auch das BYD-Plugin.
- **Anbieter `haus/strompreis`** (Haken „Strompreis an andere Plugins geben“, wirkt nur mit MQTT): Endpreise wie
  im Plugin gezeigt ab der laufenden Stunde, Raster 900 oder 3600 wie Tibber liefert, höchstens 36 Stunden,
  `anbieter` = `tibber`, Lebenszeichen `haus/strompreis/zaehler`. Kurze Sitzung direkt am Broker, Abräumen mit
  Rücklesen – nur, wenn diese Installation Anbieter war.
- **Anbieterregel:** Nur ein Spotpreis-Plugin im Haus ist Anbieter. Diese Installation beginnt von selbst nur, wenn
  niemand Anbieter ist; sonst wartet sie. Der Knopf „Diese Installation soll Anbieter sein“ übernimmt; der bisherige
  Anbieter hört selbst auf, wenn er die Regel kennt (aWATTar bis 1.2.39 kennt sie noch
  nicht – dort den Haken ausschalten). Schweigt ein Anbieter, wird nicht von selbst umgeschaltet. Die Regel steht im
  gemeinsamen Stück `haus_anbieter.php` (in allen Anbieter-Linien gleich).
- **Speicherstand vom Speicher-Plugin** (`haus/speicher`, Reiter Fahrplaner) für die Speichergrenzen der
  Schaltregeln; schweigt die Quelle, gilt die Speicher-Adresse wie bisher.
- **HTTP-Endpunkt abschaltbar** (`endpunkt_ein`): aus → `FEHLER;OK=0;GRUND=ENDPUNKT_AUS`; der Selbsttest bleibt offen.
- **Healthcheck** nach Hausform: ohne Token „nicht eingerichtet“ (Hinweis statt Fehler), stehender Minutenlauf
  (Lebenszeichen älter als 10 min) Fehler, fehlende V2-Haken Warnung.
- **Sprachmodul 1.2.1** (Stamm): Ausgabearten jetzt auch Sonos4Lox und SonoX.
* **Mehrere Lautsprecher gleichzeitig (Sprachmodul 1.2.1):** Unter der Ausgabeart (jetzt „Ziel 1“) nimmt die Tabelle
  *Weitere Ausgabeziele (gleichzeitig)* bis zu fünf weitere Ziele auf – etwa Google-Lautsprecher (Chromecast 4 Lox NG)
  in einem Raum und Amazon Echo (Alexa-NG) in einem anderen neben dem Loxone Music Server. Die Ansage geht an alle
  eingeschalteten Ziele zugleich (eine Ansage dauert so lange wie das langsamste Ziel, höchstens 10 s, mit Sonos 30 s);
  scheitert eines, sprechen die anderen. Protokoll und Reiter Test nennen jedes Ziel, im Reiter Test gibt es je Ziel
  eine Testansage. Die bestehende Einstellung ist unverändert Ziel 1; ohne weitere Ziele verhält sich alles wie in
  0.9.32. Antwort an Loxone, MQTT-Themen und Brückenbefehl `ansage` bleiben, wie sie sind.
* **Vor einem Zurückgehen** auf 0.9.32 oder älter die weiteren Ziele entfernen: ältere Fassungen kennen die Liste nicht
  und fielen beim Laden auf die Werkseinstellung der Sprachausgabe zurück.
* **Reiter Test:** *Testansage* spricht wie bisher an alle Ziele; die Knöpfe *Testansage an Ziel n* daneben sprechen
  den Testsatz nur an diesem Ziel.
- **PV-Prognose mit Altersgrenze:** liefert die Quelle nicht mehr, zählt die letzte Prognose nur noch für die Stunden, die sie abdeckt, und höchstens 24 Stunden lang – danach rechnet der Fahrplan wie ohne Prognose (keine PV-Sperre aus einem Altwert), mit Hinweis im Reiter Fahrplaner, im Reiter Test und im Protokoll.
- **−1-Regel:** ein Messwert ohne Aussage kommt über MQTT als −1 an statt gar nicht (bisher stand in Loxone der
  letzte Wert). Preise und andere Werte, die −1 wirklich annehmen können, gehen weiter gar nicht hinaus; Themen,
  die eine Einstellung abschaltet, ebenso. Schaltsignale (R1–R4, NEG, MORGEN_OK) kommen ohne Aussage als 0, nie
  als −1 – am digitalen Eingang hieße −1 „Ein“. HTTP unverändert.
- **Update:** der Monatsbericht, das Lebenszeichen, der Zustand der Ansage und der Anbieterregel sowie die
  Meldungsmerker überstehen ein Update.

## Neu in 0.9.32

Einbindung in Loxone in Vollausstattung: fünf Seiten aus dem LoxBerry-Plugins Musterprojekt mit fünf Bildern
und je einer Schritt-für-Schritt-Anleitung, dazu die 24 Stundenpreise für den Spotpreis-Optimierer.

* **Reiter „Einbindung in Loxone“, Schritt 6:** statt einer Tabelle mit 33 Zeilen fünf Seiten – „Spotpreis
  Tibber“ (34 Zeilen: läuft es, Preis jetzt, Verbraucher in günstigen Stunden freigeben), „Steuerung“ (35: die
  vier Schaltregeln des Fahrplaners), „Werte“ (34: heute, morgen, Fenster, Fahrplaner), „Verbrauch“ (26: Tibber
  Pulse, Konto, Tarifvergleich) und „Stundenprofil“ (27: Loxone-Baustein Spotpreis-Optimierer). Jede mit
  Kasten „So übernehmen Sie diese Seite“, Hinweisen, Bild und Link auf die Projektdatei.
* **Berichtigt in der Liste:** ein stehender LoxBerry wurde nicht erkannt (ALTER und OK frieren in Loxone
  ein) – jetzt überwacht eine Analogwertvalidierung den Laufzähler ZAEHLER, und Freigabe und Schaltausgänge
  fallen ab. Der Impulsgeber hinter „Fenster beginnt“ (meldete laut Doku außerhalb des Fensters im
  Zweisekundentakt) ist durch eine Einschaltverzögerung ersetzt; die Zeile „Statistik“ ist kein Baustein
  mehr, sondern die Eigenschaft an TIBBER_CUR und TIBBER_PULSE. Typnamen wie in Loxone Config (Kleiner,
  Kleiner oder gleich, Größer oder gleich, Gleich, Virtueller Eingang (Schieberegler/Schalter)).
* **Neu in der Statuszeile und in der Importvorlage: TIBBER_PH00 … TIBBER_PH23** – der Endpreis jeder Stunde
  von heute in ct/kWh (bei Viertelstundenpreisen das Mittel der Stunde, eine fehlende Stunde als Strich),
  hinten angehängt; kein bestehender Suchtext ändert sich. Über MQTT gibt es dieselben Werte weiter als
  `stunde/N/ct`, dort ändert sich nichts. Die Vorlage hat jetzt 100 statt 76 Befehle.
* **Grenzen der Importvorlage:** MinVal -100 statt 0 an CUR, NEXT, AVG_HEUTE, MAX_HEUTE, AVG_MORGEN,
  MAX_MORGEN, FENSTER_CT, FENSTER2_CT, FENSTER_MORGEN_CT und AVG_30T (ein negativer Endpreis kam in Loxone
  als 0 an); MaxVal 96 statt 48 an RANK, RANKD und R1VERD … R4VERD (Viertelstundenpreise).
* **In Loxone:** die Grenzen und die 24 Stundenpreise wirken nur bei einem neuen Import. Wer nicht neu
  importieren will, setzt MinVal/MaxVal an den genannten Eingängen von Hand und legt die Befehle TIBBER_PH00 …
  TIBBER_PH23 von Hand an (Befehlserkennung wie in Schritt 3, MinVal -100, MaxVal 200).
* Texte: Schritt 1, die Zusammenfassung im Reiter Einstellungen und die Einleitung dieser README nennen
  HTTP und MQTT gleichwertig (HTTP ist der Weg der Baustein-Listen, MQTT ab Werk aus); die Liste nennt für
  die Schaltregeln den Reiter Fahrplaner; Schritt 5
  den Laufzähler, FENSTER_IN „0 = läuft oder beginnt in weniger als 30 Minuten“.
* Englische Oberfläche: die Bausteinnamen stehen deutsch wie im Musterprojekt.
* Gerendert unter PHP 7.4, 8.4 und 8.5, nicht am Gerät angesehen (kein Tibber-Konto im Haus).

## Neu in 0.9.31

Baustein-Liste in der Schreibweise des Leitungswerkzeugs, gemeinsame Sprachausgabe 1.1.2.

* **Baustein-Liste (Reiter Einbindung in Loxone):** Die Spalte „Eingänge verbinden mit“ schreibt
  `Ausgang von #7` statt „I ← #7“ und `I1 = #9, I2 = #10` statt „I1 ← #9, I2 ← #10“, am
  Statusbaustein `V1`/`V2` wie in Loxone Config. Gleiche Bausteine, gleiche Verbindungen.
* **Sprachausgabe 1.1.2:** gemeinsames Modul und Abschnitt [ANSAGE] mit 157 Sätzen. Den Satz zu einem
  unbekannten Eintrag im Block der Sprachausgabe bringt jetzt das Modul mit; die eigene Umlenkung ist
  gestrichen (gleicher Wortlaut). Dazu aus dem Modul: Zeichenzahl bei kaputtem UTF-8 in Zeichen, die
  Meldung „Port abgewiesen“ nennt das Feld nicht mehr doppelt.
* Gerendert unter PHP 7.4, 8.4 und 8.5, nicht am Gerät angesehen.

## Neu in 0.9.30

Kopf wie alle Hausplugins: Statusübersicht über den Reitern, Zusammenfassung oben im ersten Reiter.

* **Zusammenfassung** des Plugins in einem grünen Kasten oben im Reiter Einstellungen.
* Die Statuskacheln über den Reitern (Preis jetzt, Rang, Fenster, letzter Abruf, Pulse, MQTT) bleiben,
  wie sie sind.
* Nur Oberfläche; gerendert unter PHP 7.4, 8.4 und 8.5, nicht am Gerät angesehen.

## Neu in 0.9.29

Schutz beim Deinstallieren eines anderen Plugins (Präfix-1). Gemessen im Sandkasten mit der alten und der neuen
Deinstallation; nicht am Gerät.

* **Behoben: Die Deinstallation von Spotpreis aWATTar startete auch die Deinstallation dieses Plugins.** LoxBerry
  ruft beim Deinstallieren jedes Skript auf, dessen Name mit dem Plugin-Namen beginnt – `spotpreis` trifft also
  auch `spotpreistibber`. Bis 0.9.28 lief das Skript dann im Ordner von aWATTar (im Sandkasten löschte es dort die
  Dienstkennung). Jetzt prüft es Namen und Ordner und tut für ein anderes Plugin nichts.
* Die eigene Deinstallation läuft unverändert (im Sandkasten Ausgabe und verbliebene Dateien gleich).

## Neu in 0.9.28

Eigene Sprachausgabe, ab Werk aus (Entscheidung 36/40; Anlass „günstiges Fenster“ nach Entscheidung 30).
Gemessen unter PHP 7.4 und 8.5 gegen Attrappen (Music Server, Alexa-NG) mit dem echten Minutenlauf; nicht am Gerät,
nicht an einem echten Lautsprecher, nicht mit einem Tibber-Konto.

* **Neu: Sprachausgabe (ab Werk aus).** Reiter Einstellungen, Abschnitt „Sprachausgabe“: Loxone Music Server,
  MusicServer4Home, eine eigene Adressvorlage, Alexa-NG oder Google-Lautsprecher (Chromecast 4 Lox NG).
* Zwei Anlässe, je mit eigenem Haken, je einmal beim Eintritt: **das günstigste Fenster beginnt** (nur mit
  mindestens 12 künftigen Preisstunden; solange das angesagte Fenster läuft, keine zweite Ansage) und **der
  Preisabruf ist gestört** (kein Token, Anmeldung abgewiesen, Stand zu alt – dieselbe Lage wie die
  Benachrichtigung; erst nach „läuft wieder“ eine neue Ansage).
* **Ansagezeit „von–bis“** (ab Werk leer = immer, über Mitternacht möglich): Beginnt das günstigste Fenster
  außerhalb, entfällt die Ansage; eine Störung wartet und wird zu Beginn der Ansagezeit angesagt, wenn sie dann
  noch anhält. Die Testansage gilt immer.
* Adresse und Vorlage müssen im Heimnetz liegen. Die Sätze kommen aus der Sprachdatei, in der Sprache des LoxBerry.
* Testansage und Prüfzeile im Reiter Test. Die Sprechtoken stehen nie in Seite, Protokoll oder Sicherung; eine
  Sicherung aus 0.9.26 oder älter wird weiter angenommen, ebenso eine aus dem Vorabbau 0.9.27.
* Gemeinsame Dateien: Fahrplaner `planer.php` 1.1.9, Sprachmodul 1.1.1. Ein direkter Aufruf von `planer.php`,
  `sprachausgabe.php` oder der Bibliothek `tb_lib.php` über den Webserver bekommt jetzt 403 statt einer leeren Seite.
* Benachrichtigungen, MQTT, Endpunkt und Importvorlage sind unverändert.

**In Loxone:** nichts zu tun; wer die Ansagen will, wählt im Reiter Einstellungen eine Ausgabeart.

## Neu in 0.9.26

Rang ohne Preise ist −1 (Verbesserungsliste Tibber-k2, Entscheidung 30 sinngemäß).
Gemessen mit Proben unter PHP 7.4 und 8.5 und am Selbsttest (19 Fälle); nicht am Gerät.

* **Rang ohne Preise:** `RANK` ist jetzt auch dann −1 („kein Rang“), wenn noch gar kein Preis vorliegt, etwa nach der Installation vor dem ersten Abruf. Bisher kam dann ein Strich, und Loxone behielt den alten Rang; eine Regel „laden bei Rang ≤ N“ lief mit dem Wert von gestern weiter. −1 ist dieselbe Aussage wie bei weniger als 12 künftigen Preisstunden (seit 0.9.25). Die Kachel „Rang“ zeigt „kein Rang: keine Preise bekannt“.
* **Selbsttest:** Der Rechenkern prüft jetzt 19 Fälle; neu ist „Rang ohne Preise: −1 von 0“.

**In Loxone:** nichts zu tun; eine Regel „Rang ≤ N“ mit dem Baustein „Rang bekannt“ aus der Baustein-Liste schaltet bei −1 nicht.

## Neu in 0.9.25

Rang und Fahrplaner nur mit 12 Preisstunden, Baustein-Liste nach A4 (Planer-30, Entscheidung 30).
Gemessen am Fahrplaner-Selbsttest (195 Fälle) und mit Proben abends/morgens unter PHP 7.4 und 8.5; nicht am Gerät.

* **Rang nur mit 12 künftigen Preisstunden (Entscheidung 30):** `RANK` ist −1, solange weniger als 12 künftige Preisstunden bekannt sind, also abends, bevor die Preise für morgen da sind. Bisher galt dann die teure Abendstunde als „Rang 1 von 4“. Es kommt bewusst −1 und kein Strich, denn bei einem Strich behält Loxone den alten Rang. Die Importvorlage erlaubt deshalb jetzt −1 bis 48. Die Kachel „Rang“ nennt den Grund. `RANKD` zählt weiter die bekannten Einträge.
* **Schaltregeln:** „günstigste Stunden“, „Fenster“ und „günstigste Viertelstunden“ stehen dann auf 0 (Fahrplaner 1.1.8). Die Vorschau zeigt „aus: nur 4 künftige Preisstunden bekannt, nötig sind 12“.
* **Baustein-Liste (Schritt 6), bitte in Loxone nachziehen:** Neu sind #18 „Rang bekannt“ (RANK ≥ 1) und #19 „Rang gilt“ (UND), weil −1 auch „kleiner gleich“ erfüllt. Die Freigabe läuft über zwei UND-Bausteine (#22, #23), weil ein UND höchstens zwei Eingänge hat. Ab #18 verschieben sich die Nummern.
* **PV-Prognose:** Eine Antwort mit unendlich großen oder negativen Werten wird verworfen und in der Fahrplan-Vorschau gemeldet. Es gilt dann der zuletzt gemessene Wert.

## Neu in 0.9.24

Durchgang mit vier Prüfern (Befunde: `Pruefung-Durchgang-2026-09-29/Tibber_BEFUNDE_UND_VERBESSERUNGEN.md`, Entscheidungen 1, 4, 8, 16, 19 und 26).
Gemessen mit Attrappen für die Tibber-Schnittstelle, Broker und Gateway unter PHP 7.4, 8.3 und 8.5 sowie im Installer-Prüfstand; nicht am Gerät, nicht mit echtem Tibber-Konto.

* **Preis der laufenden Stunde:** Aktueller Preis, nächste Stunde, Stufe, Rang, Fenster
  und Tageswerte werden jetzt beim Lesen aus der Preisliste gerechnet. Bisher blieben sie
  bis zum nächsten Abruf auf der Vorstunde stehen (ab Werk bis zu 30 min) – eine Regel
  „laden bei Rang 1“ konnte so in der teuersten Stunde laufen. Über MQTT geht der neue
  Wert gleich nach dem Stundenwechsel hinaus.
* **`OK` mit Alter:** `OK=0` ab dem Dreifachen des Abruftakts (bisher blieb `OK=1` auch
  bei totem Cron). Ein einzelner Fehlabruf wird nach 5 Minuten wiederholt statt sofort als
  Störung gemeldet; der Healthcheck nutzt dieselbe Schranke. Ein Speicherstand gilt
  höchstens 1 h.
* **Endpunkt:** 503 `KONFIG_KAPUTT` bei unlesbarer Konfiguration, 403 bei einem Merkwort
  als Liste.
* **Speichern:** PRG; bei einer Beanstandung wird nichts gespeichert, die Eingaben kommen
  markiert zurück, nichts wird still berichtigt; keine Scheinbeanstandungen mehr aus dem
  Fahrplaner. Zurückspielen prüft dieselben Regeln, ein leeres Merkwort behält das
  geltende, der Pulse-Dienst wird nachgezogen; „Einstellungen sichern“ warnt.
* **MQTT:** nur Änderungen, voller Satz alle 30 Minuten (eine Pulse-Änderung schickt nicht
  mehr den ganzen Satz); Abräumen bei Präfixwechsel und „MQTT aus“, auch für die
  Deinstallation vorgemerkt.
* **Installer:** Neuinstallation legt Reste einer früheren Installation nach `.alt`;
  ein Update rettet Preisverlauf, Hysterese und Berichtsmarken (bisher war der Verlauf
  nach jedem Update weg); nur lesbare Konfigurationen werden gesichert; die Deinstallation
  findet den Pulse-Dienst auch ohne PID-Datei.
* PHP 8.5 ohne Abkündigung (`$http_response_header` ersetzt).
* **In Loxone:** Die Ausfallerkennung auf `OK` prüfen – es fällt jetzt nach dem
  Dreifachen des Takts auf 0.

## Neu in 0.9.23

Sammelnachzug vom 30.09.2026, sonst keine Änderung: `curl_close()` wird nur
noch unter PHP 7 aufgerufen. Ab PHP 8.0 wirkt der Aufruf nicht mehr, und
PHP 8.5 meldet ihn zur Laufzeit als veraltet. Bei eingeschalteter
Fehleranzeige konnte diese Meldung vor einer Antwort an Loxone landen. Am
LoxBerry mit PHP 7.4 ändert sich nichts.

## Neu in 0.9.22

Die Rückfrage beim Broker, ob früher zurückbehaltene Werte noch dastehen, liest
jetzt die Antwort auf das Abonnement (SUBACK). Lehnt der Broker das Lesen ab
(Rückgabe 0x80, etwa durch eine Zugriffsregel) oder antwortet er nicht zu jedem
Thema, gilt er als „nicht zu fragen“: es entsteht kein Merker „vom Broker
bestätigt“, die Altwerte werden weiter unmittelbar vor dem gültigen Wert
gelöscht, und die Deinstallation leert, statt „nichts zu leeren“ zu melden. Bis
0.9.21 galt eine Ablehnung als „nichts belegt“ (gemessen in WSL,
`Pruefung-Spotpreis-Tibber-0.9.22`, Fälle S3, S4, S7, S9, S11).

## Neu in 0.9.21

Eine Zweitschrift ohne Inhalt (`token.json` ohne Token, `tibber.json` ohne einen
einzigen Wert) wird bei der Installation nicht mehr kopiert und als
„wiederhergestellt“ gemeldet, sondern mit „Sicherung ohne Einstellungen - nichts
zurueckgespielt“; eine vorhandene Datei wird wie bisher nie überschrieben
(gemessen in WSL, `Pruefung-Spotpreis-Tibber-0.9.21/postinstall_hinweis.md`).

## Neu in 0.9.20

Die Aufforderung am Ende der Installation, das Zugangstoken einzutragen
(`postinstall.sh` und der Block „NOCH EIN SCHRITT“ in `postroot.sh`), erscheint
nur noch, wenn `token.json` nach dem Zurückspielen kein Token trägt – also bei
der Erstinstallation oder wenn die Rückholung gescheitert ist; nach einem
gelungenen Update steht stattdessen
`<OK> Aktualisierung abgeschlossen, Einstellungen uebernommen.` (gemessen in WSL,
`Pruefung-Spotpreis-Tibber-0.9.20/postinstall_hinweis.md`).

## Neu in 0.9.19

- **Die Deinstallation räumt die zurückbehaltenen MQTT-Themen ab.** Bis 0.9.18
  blieben `morgen_ok`, `fix` und die Tages- und Monatswerte nach dem Entfernen
  im Broker stehen, und nach jedem Neustart von Broker oder Gateway bekam der
  Miniserver sie wieder. Jetzt fragt die Deinstallation den Broker (mit
  Benutzer und Kennwort aus der LoxBerry-Konfiguration), welche Themen der
  Linie unter dem eingestellten Präfix noch zurückbehalten stehen, schickt
  für genau diese eine leere zurückbehaltene Nachricht über den UDP-Eingang
  des Gateways und liest nach — höchstens dreimal. Das Protokoll der
  Deinstallation sagt, ob der Broker bestätigt hat, was noch steht, oder dass
  er sich nicht fragen ließ. Mitgeleert werden `status/ok` (bis 0.9.17
  zurückbehalten) und `status/ts`/`status/pulse_ts` (in 0.9.13). Themen unter
  einem früher eingestellten Präfix räumt sie nicht ab.
- **Die Anzeige „Pulse-Dienst läuft" prüft argumentweise** — wie `dienst.sh`
  seit 0.9.18: ein PHP, genau das Dienstskript dieser Anlage als einziges
  Argument, der Dienstbenutzer. Bis 0.9.18 genügte der Dateiname, und die
  Kachel, der Reiter *Test*, der Healthcheck und der Selbsttest meldeten
  „läuft, PID n" auch für einen Einmallauf, ein `tb_pulse.php` einer zweiten
  Installation oder den Prozess eines anderen Benutzers.
- **Ein ausgepacktes Archiv schreibt nicht mehr in die Anlage.** Die Pfade der
  Anlage gelten nur noch, wenn die Bibliothek dort installiert liegt oder
  `LBHOMEDIR` **und** `LBPPLUGINDIR` ausdrücklich gesetzt sind. Bis 0.9.18
  arbeitete `bin/tb_cron.php` aus einem Archiv unterhalb einer echten Wurzel
  — oder mit `LBHOMEDIR` allein, wie es am LoxBerry immer gesetzt ist — auf
  der Anlage, mit deren Token und deren Daten; `bin/tb_pulse.php` lief dort
  als zweiter Dienst. Jetzt steigen beide mit einer Meldung aus, und die
  „Bekannte Grenze" aus 0.9.18 entfällt.
- **Keine Pfade mehr ab der Laufwerkswurzel.** Ohne LoxBerry-Wurzel lasen die
  Sprachtexte, die Benachrichtigung und die Suche nach der Bibliothek (in der
  Oberfläche, in `tb_cron.php`, `tb_pulse.php` und im Healthcheck) Dateien
  unter `/templates`, `/libs`, `/html` bzw. `/webfrontend` — was dort lag,
  galt oder lief als Teil des Plugins. Jetzt entscheidet der eigene Ablageort.
- **Nur noch der Festpreis `fix` geht zurückbehalten hinaus.** Alles mit
  Zeitbezug ist flüchtig: `morgen_ok` und die Werte von gestern
  (`verbr_gestern`, `kosten_gestern`, `ersparnis_gestern`, `guenstiganteil`)
  werden um Mitternacht falsch, die des laufenden Monats (`verbr_monat`,
  `kosten_monat`, `dyn_monat`, `diff_monat`, `euro_monat`) zum Monatswechsel,
  `avg_30t` mit jedem Tag und `rank_30t` (der Rang der laufenden Stunde) zur
  nächsten Stunde — ohne dass eine neue Nachricht käme, wenn das Plugin nicht
  mehr läuft. Die alten zurückbehaltenen Werte dieser zwölf Themen und der
  Lebenszeichen früherer Fassungen (`status/ok`, `status/ts`,
  `status/pulse_ts`) werden einmal gelöscht: das Plugin fragt den Broker; was
  dort noch steht, geht mit einer leeren zurückbehaltenen Nachricht
  unmittelbar vor dem gültigen Wert hinaus, bis der Broker bestätigt, dass
  nichts mehr dasteht. Erst dann wird ein Merker gesetzt. Nach einem Neustart
  von Broker oder Gateway fehlen diese Werte, bis sich einer ändert.
- **`bin/dienst.sh` aus einem Archiv verwaltet die Anlage nur noch, wenn
  `LBHOMEDIR` und `LBPPLUGINDIR` beide gesetzt sind** — dieselbe Regel wie
  die Bibliothek. Bis 0.9.18 genügte `LBPPLUGINDIR`: ein `stop` aus einem
  Prüfarchiv unterhalb der Wurzel hielt den Dienst der Anlage an.
- **Nebenbei:** die Warnung `Undefined array key 3` bei jedem Minutenlauf mit
  MQTT aus (und `… key 2` ohne UDP-Port) ist fort; eine aus der Zweitschrift
  geheilte Konfiguration und die beiseitegelegte unlesbare Datei tragen 0600
  statt der Rechte der umask.

Gemessen in WSL (nicht am Gerät), Prüfstand unter
`Pruefung-Spotpreis-Tibber-0.9.19/`: 65 Fälle in zwei Runden, vorher 27 und 12
rot, nachher 0; jede Korrektur einzeln zurückgebaut und rot geeicht.

## Neu in 0.9.18

- **Die Kachel „MQTT" zeigt jetzt, ob dieses Plugin veröffentlicht.** Bis 0.9.17
  stand dort als großer Wert der Autostart des MQTT-Gateways von LoxBerry, und
  „MQTT ein" las sich, als sende das Plugin — auch wenn es im Reiter MQTT
  ausgeschaltet war. Der Autostart des Gateways steht jetzt klein darunter;
  fehlt der MQTT-Abschnitt in der LoxBerry-Konfiguration, heißt er dort
  „nicht feststellbar" statt „aus".
- **`status/ok` geht nicht mehr zurückbehalten hinaus.** Es sagt nur, dass der
  *laufende* Dienst seinen letzten eigenen Preisabruf für gelungen hält. Bis
  0.9.17 blieb die letzte `1` im Broker stehen, auch wenn das Plugin gar nicht
  mehr lief, und nach einem Neustart von Broker oder Gateway las Loxone daraus
  „in Ordnung". Der alte Wert wird einmal gelöscht: das Plugin fragt den
  Broker (mit Benutzer und Kennwort aus der LoxBerry-Konfiguration), ob unter
  `<präfix>/status/ok` noch ein zurückbehaltener Wert steht; steht einer da,
  geht eine leere zurückbehaltene Nachricht hinaus, unmittelbar gefolgt vom
  gültigen Wert — so lange, bis der Broker bestätigt, dass nichts mehr
  dasteht. Erst dann wird ein Merker gesetzt. Nach dem Update kann ein
  Loxone-Eingang auf `status/ok` deshalb einen Augenblick lang leer sein.
  Nach einem Neustart von Broker oder Gateway fehlt `status/ok`, bis der
  nächste Minutenlauf sendet. `morgen_ok`, `fix` und die Tages- und
  Monatswerte bleiben zurückbehalten. Eine neue Zeile im Reiter *Test* prüft,
  dass kein Lebenszeichen-Thema zurückbehalten gesendet wird.
- **Die LoxBerry-Wurzel wird gelesen, nicht geraten.** `bin/dienst.sh`,
  die Programme unter `bin/`, die Bibliothek und alle Hakenskripte nehmen
  `$LBHOMEDIR` (bzw. das fünfte Argument des Installers) und suchen sonst
  aufwärts nach einem Verzeichnis mit `config/plugins`, `data/plugins` **und**
  `config/system/general.json`. Einen festen Rückfall danach gibt es nicht
  mehr: ohne Wurzel melden sie einen Fehler, tun nichts und enden mit einem
  Rückgabewert ungleich 0 (`dienst.sh status`: 4). Der Ordnername kommt aus
  `$LBPPLUGINDIR`, sonst aus dem Ablageort. Ein `dienst.sh` aus einem
  ausgepackten Archiv legt nichts mehr an und verwaltet, wenn überhaupt, den
  Dienst der Anlage; `status` legt keinen Ordner mehr an. Bis 0.9.17 legte
  schon ein `status` aus einem Prüfarchiv unter der Wurzel in der Installation
  `data/plugins/bin` an, und `uninstall` räumte ohne fünftes Argument nichts
  ab. Im Normalbetrieb ändert sich nichts: der Installer übergibt die Wurzel,
  und eine installierte Anlage findet sie selbst.
- **Die Marke einer laufenden Aktualisierung gilt auch, wenn sie bis 300 s
  „aus der Zukunft" stammt** — die Uhr kann nach dem Setzen ein Stück
  zurückspringen. Bis 0.9.17 fiel sie schon bei 2 s aus. Der Reiter *Test*
  zeigt sie nach derselben Regel als gültig an; bis 0.9.17 hieß eine
  vorauseilende Marke dort „verfallen".
- **Der Pulse-Dienst wird argumentweise erkannt.** `bin/dienst.sh` hält einen
  Prozess nur dann für den eigenen Dienst, wenn er ein PHP ist, genau das
  Dienstskript dieser Anlage als einziges Argument trägt und dem
  Dienstbenutzer gehört. Bis 0.9.17 genügte der Dateiname: unter der Nummer
  aus der PID-Datei galt auch ein `tb_pulse.php` einer zweiten Installation
  oder ein Einmallauf als Dienst — `status` meldete „läuft", `start` startete
  nichts, `stop` beendete den fremden Prozess. Fehlt `dienst.sh`, beendeten
  `preupgrade.sh` und die Deinstallation jeden Prozess unter der Nummer
  (auch ein `tail -f` auf das Skript); jetzt prüfen sie vor jedem Signal
  genauso.

**Bekannte Grenze:** `bin/tb_cron.php` aus einem ausgepackten Archiv, das
*unterhalb* einer echten LoxBerry-Wurzel liegt (etwa ein Prüfarchiv im
Heimatverzeichnis), findet diese Wurzel und arbeitet auf der Anlage — mit
deren Token und deren Daten. Prüfarchive gehören nach `/tmp`, nicht unter die
Wurzel. `bin/dienst.sh` sagt in dieser Lage ab. *(Seit 0.9.19 behoben, siehe
oben.)*

Gemessen in WSL (nicht am Gerät), Prüfstand unter
`Pruefung-Spotpreis-Tibber-0.9.18/`: 54 + 21 + 22 + 15 + 12 Fälle, vorher
25 + 13 + 11 + 7 + 4 rot, nachher 0; jede Korrektur einzeln zurückgebaut und
rot geeicht.

## Neu in 0.9.17

- **Der Dienst startet nicht mehr mitten in einer Aktualisierung.** Zwischen
  der neuen Cron-Datei und `postinstall.sh` liegt fast eine Minute; in dieser
  Lücke sind `config/plugins/<ordner>/` und `data/plugins/<ordner>/` bereits
  gelöscht. `preupgrade.sh` legt jetzt als Erstes eine Marke neben den
  Datenordner, `bin/dienst.sh` startet nicht, solange sie gilt (höchstens eine
  Stunde; ohne lesbare Uhr gilt sie), `postroot.sh` entfernt sie als Letztes,
  und `uninstall` räumt sie weg. Der Reiter Test zeigt in einer Zeile, ob eine
  Marke liegt und wie alt sie ist.

  **Vorsorge, kein behobener Schaden.** Am 18.09.2026 ist in WSL gemessen, dass
  in dieser Lücke bei diesem Plugin nichts anläuft: der Wächter verlangt
  `soll_laufen`, und `dienst.sh start` verlangt `token.json` — beide Dateien
  sind in der Lücke gelöscht. Die Marke deckt die Wege ab, die dort nicht
  gemessen sind: ein Systemstart mitten in der Aktualisierung, ein Aufruf aus
  einem Hakenskript, und der Knopf „Dienst starten" in der Oberfläche, nachdem
  ein Minutenlauf die Konfiguration aus der Zweitschrift geheilt hat. Die
  Oberfläche wird bei liegender Marke **nicht** gesperrt — gemessen wurde, dass
  weder ein Seitenaufruf noch ein Speichern noch der Knopf „Neues Merkwort
  erzeugen" in der Lücke etwas verliert: Einstellungen, Zweitschrift und
  Merkwort waren vorher und nachher gleich.

- **`bin/dienst.sh` verschmutzt das Protokoll nicht mehr.** Beginnt das zweite
  Argument eines fremden Prozesses mit einem Strich, hielt `basename` es für
  einen eigenen Schalter und schrieb `basename: invalid option -- 'r'` nach
  stderr — bei jedem `dienst.sh status` und `dienst.sh stop`. Das Urteil war
  schon vorher richtig; jetzt bleibt auch die Fehlerausgabe leer.

## Neu in 0.9.16

- **PHP-Fehler des laufenden Dienstes gehen ins Protokoll.** Bisher schrieb der
  Dienst Warnungen und Absturzgründe auf seine Fehlerausgabe. Die zeigt auf eine
  Datei, die die Protokollwartung von LoxBerry löschen kann — danach gingen die
  Meldungen ungelesen verloren (am Gerät gemessen an BatterieBMS, 17.09.2026).
  Jetzt stehen sie im Protokoll des Plugins.

## Verhältnis zu den Plugins aWATTar und Octopus

Dieses Plugin ist das dritte in derselben Reihe. Wo es dieselben Größen sind,
tragen die Werte für Loxone **dieselben Namen** — `CUR`, `LEVEL`, `RANK`,
`FENSTER_*`, `MIN_HEUTE`, `ALTER`, `OK`. Wer den Anbieter wechselt, tauscht das
Plugin und lässt die Bausteine stehen.

Der wesentliche Unterschied liegt beim Preis selbst:

| | aWATTar, Octopus | **Tibber** |
|---|---|---|
| Was die Schnittstelle liefert | Börsenpreis | **Endpreis** inkl. Steuern und Abgaben |
| Preisbestandteile | müssen einzeln eingestellt und aufgeschlagen werden | rechnet Tibber selbst |
| Eigener Aufschlag | Netzentgelt, Stromsteuer, Umlagen, USt, §14a | **ein Feld**, ab Werk 0 |
| Verbrauch | nicht verfügbar | **aus dem Konto**, samt Kosten |
| Momentanleistung | nicht verfügbar | **Tibber Pulse**, im Sekundentakt |

Deshalb gibt es hier keinen Preisrechner. Was es gibt, ist ein Aufschlag für
den Fall, dass Tibber etwas nicht mitrechnet — er steht ab Werk auf 0.

## Funktionen

- **Preise** für heute und morgen: Endpreis, Energieanteil, Steueranteil je
  Stunde. Aktuelle Stunde, nächste Stunde, **Rang** in den nächsten 24 h,
  günstigste und teuerste Stunde, Tagesdurchschnitt für beide Tage; die
  Stundenpreise von heute auch einzeln (`PH00` … `PH23`, seit 0.9.32) für den
  Loxone-Baustein Spotpreis-Optimierer
- **Günstigstes zusammenhängendes X-Stunden-Fenster**, Länge einstellbar —
  gesucht wird ab *jetzt*, nicht ab Mitternacht
- **Zwei Preisniveaus**: `LEVEL` nach den eigenen Schwellen, `TLEVEL` so wie
  Tibber es selbst einstuft. Tibber vergleicht mit den letzten Tagen, Ihre
  Schwelle mit einer festen Zahl — beides ist nützlich
- **Flag für negative Preise.** Negativ werden kann nur der *Energieanteil*,
  nie der Endpreis. Wer darauf reagieren will, wertet `NEG` aus, nicht `CUR`
- **Verbrauchshistorie** aus dem Konto: Tagesverbrauch und Kosten
- **Tarifvergleich** dynamisch gegen fest, aus **Kosten geteilt durch
  Verbrauch** — also nach dem eigenen Lastprofil gewichtet, nicht als Mittelwert
  der Stundenpreise
- **Monatsbericht** am Ersten ab 8 Uhr, mit Erledigt-Marker: fällt der Lauf um
  8 Uhr aus, holt der nächste ihn nach
- **Sprachausgabe** (seit 0.9.28, ab Werk aus): über die gemeinsame Sprachausgabe
  der Plugins dieses Hauses an den Loxone Music Server, MusicServer4Home, eine
  eigene Adressvorlage, Alexa-NG oder Google-Lautsprecher (Chromecast 4 Lox NG).
  Angesagt werden – je einmal beim Eintritt, einzeln abwählbar – der Beginn des
  günstigsten Fensters (nur mit mindestens 12 künftigen Preisstunden) und ein
  gestörter Preisabruf. Eine Ansagezeit „von–bis“ hält die Nacht frei (ab Werk
  leer = immer). Adresse und Vorlage müssen im Heimnetz liegen; die
  Sprechtoken stehen in keiner Sicherung. Testansage und Prüfzeile im Reiter Test
- **Tibber Pulse**: Momentanleistung, Einspeisung, Tagesverbrauch, Tageskosten,
  Phasenströme und -spannungen über eine dauerhafte WebSocket-Verbindung
- **MQTT** über das LoxBerry-Gateway, **HTTP-Endpunkt** mit fünf Abfragen
- Preisdiagramm für heute und morgen in der Oberfläche
- Sieben Reiter: Einstellungen, Schaubild, Fahrplaner, MQTT, Einbindung in Loxone (Schritt für Schritt
  mit **fünf Seiten aus dem LoxBerry-Plugins Musterprojekt**, je mit Anleitung,
  Tabelle und Bild), Test, Logdateien
- **Viertelstundenpreise.** Seit dem 01.10.2025 gibt es in Deutschland
  Viertelstundenprodukte. Die Schrittweite wird nicht mehr angenommen,
  sondern **aus der gelieferten Liste gemessen** — Fenstersuche, Rang und
  „Preis zur Zeit“ rechnen mit dem, was ankommt
- **Zweites günstiges Fenster** und ein **Fenster für morgen**, sobald die
  Preise für morgen da sind. Ein Waschgang, der nicht mehr in das erste
  Fenster passt, muss nicht bis übermorgen warten
- **30-Tage-Verlauf**: Durchschnitt und Rang des jetzigen Preises darin.
  Der Rang in den nächsten 24 h sagt „günstig für heute“; erst der Rang im
  Monat sagt „günstig überhaupt“
- **Günstiganteil und Ersparnis von gestern** aus dem eigenen Verbrauch:
  wie viel davon in die günstige Hälfte des Tages fiel, und was das
  gegenüber dem Tagesdurchschnitt ausgemacht hat
- **Sicherung und Zurückspielen** über zwei Knöpfe. Die Datei trägt
  **beide** Geheimnisse — das Tibber-Token und das Merkwort des Endpunkts.
  Ohne sie stünden nach dem Zurückspielen alle Felder richtig, und das
  Plugin käme trotzdem weder an die Preise noch an den Miniserver
- **Lebenszeichen über MQTT**: ein Zeitstempel, auch wenn sich sonst nichts
  geändert hat. Unveränderte Werte werden sonst nicht erneut gesendet
- **Gesundheitsprüfung** für die LoxBerry-Oberfläche (`bin/healthcheck`)
- Konfiguration und Token überleben ein Update. Eine Neuinstallation fängt
  frisch an: Reste einer früheren Installation werden beiseitegelegt (`.alt`,
  mit einer Warnung im Installationsprotokoll) und von der Deinstallation
  abgeräumt

## Voraussetzungen

- Ein **Tibber-Vertrag**. Ohne laufenden Vertrag liefert die Schnittstelle
  keine Preise, auch wenn das Token gültig ist
- Ein **persönliches Zugangstoken** von `developer.tibber.com`
- `php-curl` empfohlen (sonst Ersatzweg über `file_get_contents`, wird
  angezeigt), `php-openssl` für die Pulse
- **`php-sockets` wird nicht gebraucht.** Bis 0.9.6 hat `tb_mqtt_senden()`
  wirklich `socket_create()` benutzt; seit 0.9.7 läuft der Weg zum
  MQTT-Gateway über `stream_socket_client()`, und das steckt im Kern von PHP.
  `postroot.sh` installiert die Erweiterung deshalb nicht mehr mit. Seit
  0.9.10 ist sie auch aus der Selbstprüfung, aus dem Reiter Test, aus dem
  MQTT-Reiter und aus `postinstall.sh` verschwunden — eine Anzeigezeile, die
  nichts bedeutet, ist schlimmer als keine, weil der Anwender dort sucht
- Eine **Tibber Pulse** oder **Watty** nur für die Echtzeitwerte. Preise und
  Verbrauch laufen ohne

## Der Endpunkt für Loxone

```
/plugins/spotpreistibber/index.php?token=<TOKEN>&aktion=<Befehl>
```

| Aktion | Liefert |
|---|---|
| `status` | alle Kennzahlen in einer Zeile — die Adresse für den virtuellen Eingang |
| `stunden` | alle Stundenpreise von heute und morgen, eine Zeile je Stunde |
| `verbrauch` | Tagesverbrauch und Kosten aus der Historie |
| `pulse` | Momentanwerte. `OK=0` heißt: der letzte Wert ist älter als zwei Minuten |
| `json` | alles auf einmal, für eigene Auswertungen |

Dazu eine Abfrage ohne `aktion`:

```
/plugins/spotpreistibber/index.php?selftest=1&token=<TOKEN>
```

Sie beantwortet die eine Frage, die man sonst nur durch Ausprobieren klärt:
**stimmt das Token, das im Miniserver steht, mit dem hier hinterlegten
überein?** Die Antwort nennt zusätzlich die Fassung. Ein falsches Token
bekommt 403 und `ERR=TOKEN`; ist gar keines eingerichtet, sagt sie das
ausdrücklich — das ist etwas anderes als ein falsches.

**Rein lesend.** Es gibt hier nichts zu schalten, und ein Endpunkt im
unangemeldeten Bereich, der mehr könnte als lesen, wäre eine Angriffsfläche
ohne Gegenwert. Verglichen wird mit `hash_equals`, also in gleichbleibender
Zeit; unbekannte Aktionen werden abgewiesen, nicht zurechtgebogen.

Ein **Strich** statt einer Zahl heißt: dieser Wert liegt nicht vor. Es wird
bewusst keine 0 gesendet — bei einem Strompreis ganz besonders, weil 0 ct nach
einem sehr guten Preis aussieht.

Die Bausteine der fünf Baustein-Listen aus dem Reiter „Einbindung in Loxone“ stehen
fertig verbunden auf den Seiten „Spotpreis Tibber“, „Spotpreis Tibber Steuerung“,
„Spotpreis Tibber Werte“, „Spotpreis Tibber Verbrauch“ und „Spotpreis Tibber
Stundenprofil“ im [LoxBerry-Plugins Musterprojekt](https://github.com/timanders22/LoxBerry-Plugins-Musterprojekt),
einer gemeinsamen Projektdatei mit allen Plugin-Seiten und Vorlagen.

## Umgang mit dem Token

Das Tibber-Token liegt in einer **eigenen Datei** mit Rechten 0600, nicht in
der Konfiguration, die die Oberfläche anzeigt. Es wird **nie angezeigt** und
**nie ins Protokoll geschrieben**; beurteilt wird nur seine *Form* — zu kurz,
Leerraum mittendrin, oder das versehentlich mitkopierte Wort `Bearer`. Ein
leeres Eingabefeld ändert nichts; zum Entfernen gibt es einen eigenen Haken.

Beim Deinstallieren werden Token und Sicherung **überschrieben**, bevor sie
gelöscht werden.

## Was geprüft ist

| Prüfung | Verfahren | Ergebnis |
|---|---|---|
| Rechenwege | Preisliste, Kennzahlen, günstigstes Fenster, Rang, Aufschlag, Preisniveau gegen einen konstruierten Tag mit bekanntem Verlauf | im Selbsttest, alle richtig |
| **WebSocket-Handschlag** | der Prüffall aus RFC 6455 Abschnitt 1.3 (`dGhlIHNhbXBsZSBub25jZQ==` → `s3pPLMBiTxaQ9kYGzzhZRbK+xOo=`) | stimmt |
| **WebSocket-Rahmenbau** | byteweise gegen eine unabhängige RFC-6455-Umsetzung, 2000 Proben × 4 Opcodes, alle Längengrenzen (0, 125, 126, 65535, 65536) | byteweise gleich |
| Rundlauf Schreiben/Lesen | über dieselben Längengrenzen | gleich |
| Loxone-Importdatei | wohlgeformt, CRLF, Tabulator, Attributreihenfolge wie `ap_xml_virtual_in_http()` | bestanden |
| Sprachdateien | 483 Werte je Sprache (gemessen am 02.09.2026 mit `parse_ini_file`), deckungsgleich, jede Wertzeile genau zwei Anführungszeichen, alle drei Lesarten gleich | vollständig |
| Syntax | `php -l` unter **7.4 und 8.4**, jede PHP-Datei | fehlerfrei |
| Doppelte Maskierung | `tb_e(tb_t(...))` gegen Werte mit HTML-Entitäten | keine Stelle |
| **Eindeutigkeit der Suchtexte** | jeder der 48 Feldnamen gegen die echte Statuszeile — welches Feld liest welchen Wert | eindeutig, geeicht |
| **Sicherung, Rundlauf** | die eigene Datei zurückspielen, 19 Fälle: Kopf, beide Geheimnisse, halb gültig, fremd, kein JSON, Zeilenumbruch im Thema | 19/19 |
| **Meldung beim Update** | `preupgrade.sh` im Wegwerfhof wirklich ausgeführt, Dienstskript als Attrappe, vier Lagen: Dienst an/aus × PID-Datei da/fehlt/veraltet | keine falsche Meldung, angehalten wird in jeder Lage |
| **Eichung** | jede neue Prüfung wird in einer Kopie einzeln zerbrochen und **muss** rot werden — an der richtigen Zeile | bestanden |

Die Prüfstücke selbst gehören **nicht** ins Plugin-Paket. Sie liegen im
Arbeitsordner daneben, unter `Pruefung-Spotpreis-Tibber-<Fassung>/`, samt
einer eigenen `README.md`, die zu jeder Prüfung den Aufruf **und ihre
Grenzen** nennt. Wer die Zeilen dieser Tabelle nachmessen will, findet sie
dort — aus dem Plugin-Ordner allein sind sie nicht belegbar.

## Umstieg von 0.9.6 — die Importdatei muss neu eingelesen werden

Bis 0.9.6 lautete der Suchtext eines Feldes `\i NAME=\i\v`. Loxone sucht
**wörtlich** und nimmt den ersten Treffer. Damit las `ALTER` in Wahrheit
`PULSE_ALTER` und `OK` las `MORGEN_OK` — die beiden Namen sind Endungen der
anderen. Behoben ist das durch ein `;` vor dem Namen.

Der Suchtext steckt aber in den **schon importierten** virtuellen Eingängen,
nicht im Plugin. Er ändert sich dort nicht von selbst:

1. Reiter **Einbindung in Loxone**, Importdatei neu erzeugen
2. In Loxone Config die alten Eingänge löschen und die Datei neu einlesen
3. Speichern in den Miniserver

Wer das überspringt, behält zwei falsch gelesene Werte — ohne Fehlermeldung,
denn beide Felder liefern ja eine plausible Zahl.

## Was diese Fassung nicht belegen kann

Sie ist an **keinem** Tibber-Konto gemessen worden. Offen bleibt:

- ob das Token angenommen wird;
- ob das Konto einen laufenden Vertrag hat — ohne Vertrag keine Preise;
- ob die Feldnamen dieser Fassung der Schnittstelle noch entsprechen;
- ob die Pulse-Verbindung mit einem echten Konto zustande kommt und ob Tibber
  das Unterprotokoll `graphql-transport-ws` bestätigt;
- in welcher Währung das Konto abrechnet — hier wird durchgehend ct/kWh
  angenommen.

Der Knopf **Kontodaten prüfen** im Reiter Test beantwortet die ersten vier
Punkte in einer Zeile. Das ist der erste Schritt nach dem Eintragen des Tokens.

## Herkunft der Schnittstellenangaben

Die öffentliche Tibber-Beschreibung (`developer.tibber.com`), gegengelesen an
zwei unabhängigen Umsetzungen: `github.com/terjesannum/tibber-exporter` und der
Node-RED-Erweiterung `node-red-contrib-tibber-api`. Felder, die dort nicht
stehen, stehen auch hier nicht.

## Fassung 0.9.15 — die Meldung „Dienst angehalten" sagt die Wahrheit

Beim Update hält `preupgrade.sh` den Pulse-Dienst an, damit er während des
Auspackens keine WebSocket-Verbindung offen hält. Woran es erkannte, **ob**
überhaupt einer lief, war bis 0.9.14 die PID-Datei
`data/plugins/<ordner>/pulse.pid` — und zwar allein an ihrer Anwesenheit. Das
ist kein Beleg, dass ein Prozess lebt. Zwei Lagen gingen daneben, beide am
15.09.2026 im Wegwerfhof des Prüfstands gemessen:

| Lage | bis 0.9.14 | ab 0.9.15 |
|---|---|---|
| Dienst läuft, PID-Datei da | angehalten, Meldung richtig | unverändert richtig |
| Dienst steht, PID-Datei **veraltet** | „Laufender Pulse-Dienst angehalten." — es lief keiner | angehalten, **keine** Meldung |
| Dienst läuft, PID-Datei **fehlt** | **gar nichts** — die Verbindung blieb offen | angehalten, Meldung richtig |

Eine veraltete PID-Datei entsteht nach einem Stromausfall oder einem Neustart
ohne saubere Abmeldung. Die dritte Zeile ist die teurere von beiden: dort wurde
der Dienst vor dem Auspacken überhaupt nicht angehalten.

Gefragt wird jetzt `bin/dienst.sh status`. Das prüft **argumentweise** über
`/proc/<pid>/cmdline`, ob die Nummer wirklich zu `tb_pulse.php` gehört — `argv[1]`
ist das Skript, `argv[0]` ein PHP-Interpreter — und fällt damit weder auf eine
recycelte Prozessnummer noch auf einen Editor herein, der die Datei gerade
offen hat. Angehalten wird anschließend **in jedem Fall**; gemeldet wird nur,
was die Antwort hergibt.

Am Sollmerker ändert das nichts. `soll_laufen` wird weiterhin **vor** dem
Anhalten nach `data/plugins/<ordner>.lief_vorher` gerettet — neben den Ordner,
den der Installer beim Upgrade vollständig abräumt — und `postinstall.sh` legt
ihn zurück.

## Fassung 0.9.13 und 0.9.14 — was im Broker stehenbleibt

Ein Broker kann den letzten Wert eines Themas festhalten (*retained*). Loxone
hat ihn dann nach einem Neustart des Miniservers oder des Brokers sofort wieder.
Bis 0.9.12 ging **jedes** Thema flüchtig hinaus; nach einem Neustart standen
alle virtuellen Eingänge leer, bis zum nächsten fälligen Abruf — ab Werk bis zu
30 Minuten.

Die Entscheidung fällt **je Thema**, nicht je Absendung: dieses Plugin schickt
Lebenszeichen und Zustände in einem Durchgang, und wer am Aufruf entscheidet,
macht entweder das Lebenszeichen dauerhaft oder die Zustände flüchtig.

| | Themen |
|---|---|
| **zurückbehalten** | bis 0.9.18: `morgen_ok`, `fix`, `verbr_gestern`, `kosten_gestern`, `verbr_monat`, `kosten_monat`, `dyn_monat`, `diff_monat`, `euro_monat`, `ersparnis_gestern`, `guenstiganteil`, `avg_30t`, `rank_30t` — **seit 0.9.19 nur noch `fix`** (Abschnitt „Neu in 0.9.19") |
| **flüchtig** | der laufende Preis, Niveau und Rang, die Fenster, die Pulse-Momentanwerte, die Stundenpreise, die Tageskennzahlen — und das Lebenszeichen: `status/ok`, `status/zaehler`, `status/ts`, `status/pulse_ts` |

**Seit 0.9.18:** `status/ok` stand von 0.9.13 bis 0.9.17 bei den
zurückbehaltenen Themen. Es ist eine Aussage des Dienstes über sich selbst und
geht seither flüchtig hinaus (Abschnitt „Neu in 0.9.18").

**In 0.9.14 berichtigt:** `status/ts` und `status/pulse_ts` standen in 0.9.13
bei den zurückbehaltenen Themen. Das war falsch. Beide gehören zum
**Lebenszeichen**, und ein Lebenszeichen wird nie zurückbehalten — es stünde
sonst für immer im Broker und sähe aus wie ein laufendes Plugin. Der
Unterschied, auf den es ankommt: ein *inhaltlicher* Zeitstempel ist ein Zustand
und darf bleiben; einer, der nur sagt „ich lief gerade", ist die halbe Aussage
des Lebenszeichens — und die andere Hälfte, der umlaufende Zähler, geht
flüchtig hinaus.

Die Spalte *Zurückbehalten* im Reiter *MQTT* fragt dieselbe Funktion, die auch
sendet. Ein Wert aus lauter Leerzeichen geht gar nicht hinaus: eine leere
Nutzlast *löscht* ein zurückbehaltenes Thema im Broker.

Beim Update räumt der Installer `.mqtt_gesendet.json` ab (bis 0.9.24
`.mqtt_signatur`) — sonst würde alles, was
sich seither nicht geändert hat, nicht gesendet und stünde damit auch nicht im
Broker. Nachsehen: `mosquitto_sub -t '<präfix>/#' --retained-only`.

Dazu in 0.9.14: die Fahrplaner-Einstellungen werden beim Speichern mit denselben
Typen abgelegt, die beim Lesen ohnehin gelten. Bis 0.9.13 schrieb das
Fahrplaner-Formular Zeichenketten (`"0"`, `"500"`) und jedes andere Formular
Zahlen — je nachdem, welches zuletzt gespeichert hatte, sah die
Konfigurationsdatei anders aus.

## Fassung 0.9.11 — der Fahrplaner

Bis 0.9.10 konnte dieses Plugin sagen, **welche Stunden günstig sind**. Es
konnte nicht sagen, **welches Gerät sie bekommt**. Solange nur ein Verbraucher
am Preis hängt, ist das dasselbe; sobald Wärmepumpe, Wallbox und Waschmaschine
mitspielen, ist es das nicht mehr — sie finden alle dieselbe billigste Stunde
und schalten gemeinsam ein.

Der Fahrplaner ist dieselbe Rechnung, die in *Spotpreis aWATTar* und
*Spotpreis Octopus* seit deren 1.2.0 beziehungsweise 1.1.0 steckt:
`webfrontend/html/planer.php`, in allen drei Linien **byteweise dieselbe
Datei**. Diese Linie hatte sie als einzige nicht.

### Was er kann

| | |
|---|---|
| **Frist** | „Die Waschmaschine braucht 2,5 h und muss um 7 Uhr fertig sein." Bisher gab es ein Zeitfenster und einen Horizont, aber keinen Endtermin und keine Energiemenge. |
| **Rangfolge und Leistungsbudget** | Alle Regeln teilen sich eine gleichzeitige Leistung. Rang 1 sucht zuerst aus; was eine höher gereihte Regel belegt hat, steht den übrigen nicht mehr zur Verfügung. |
| **Zweites Budget** | Für steuerbare Verbrauchseinrichtungen nach §14a EnWG: innerhalb eines Zeitfensters gilt zusätzlich eine kleinere Grenze. |
| **PV-Prognose** | Liegt für eine Stunde eine Prognose vor, wird eine Gutschrift vom Preis abgezogen — so gewinnt die sonnige Mittagsstunde gegen die billige Nachtstunde. Quellen: forecast.solar, Solcast, oder jede JSON-Auskunft mit Pfadangabe. |
| **Speicherstand** | Eine Regel kann erst ab oder nur bis zu einem Ladezustand laufen. |
| **Taktschutz** | Mindestlaufzeit und Mindestpause, damit Wärmepumpe und Kompressor nicht takten. |
| **Hysterese** | Ein begonnener Block läuft zu Ende, auch wenn inzwischen eine Stunde billiger geworden ist. |

Das Verfahren ist bewusst einfach — es ist ein gieriges, kein optimales. Dafür
lässt es sich in einem Satz erklären: *wer vorne steht, sucht sich zuerst aus.*
Genau das braucht, wer um drei Uhr nachts wissen will, warum die Wallbox nicht
lädt.

### Was nach Loxone geht

Vier Schaltregeln, je sechs Werte, dazu vier Größen zum Fahrplan als Ganzes —
**28 neue Felder**, hinten an die bestehende Statuszeile angehängt. Bestehende
virtuelle Eingänge merken davon nichts: Loxone sucht Textstellen, keine Zeilen.

| Feld | Bedeutung |
|---|---|
| `R1` … `R4` | läuft gerade (0/1) — daran gehört der digitale Eingang |
| `R1IN` … | Stunden bis zum nächsten Block; -1 = keiner im Horizont |
| `R1REST` … | verbleibende Stunden des laufenden Blocks |
| `R1CT` … | Durchschnittspreis der gewählten Stunden |
| `R1VERD` … | wie viele Stunden das Budget dieser Regel weggenommen hat |
| `R1SPERRE` … | 0 frei, 1 PV-Prognose, 2 Speicher zu leer, 3 Speicher zu voll |
| `PVSUM` | erwarteter PV-Ertrag der nächsten 24 h in kWh |
| `SOC` | Ladezustand des Speichers in Prozent |
| `BUDGET` | das eingestellte Leistungsbudget in kW |
| `PLANLAST` | wie viele kW in der laufenden Stunde verplant sind |

Die Namen sind **wortgleich** mit denen der Schwesterlinien. Damit gilt die
Zusage aus dem Kopf dieser Datei auch für den Fahrplaner: wer den Anbieter
wechselt, tauscht das Plugin und lässt die Bausteine im Miniserver stehen.

`PVSUM` und `SOC` gehen als Strich hinaus, solange keine Quelle eingerichtet
ist — nicht als 0. Eine 0 wäre eine Aussage über die Sonne, die niemand
gemacht hat, und Loxone behält beim Strich den letzten Wert.

### Ab Werk ändert sich nichts

Die Regelliste ist leer, kein Budget, keine Prognosequelle. Wer nichts
einstellt, bekommt das Verhalten von 0.9.10 — kein zusätzlicher Netzabruf,
keine zusätzliche Datei, keine Zeile mehr im Protokoll. Die 28 neuen Felder
stehen in der Statuszeile und melden 0 beziehungsweise einen Strich.

Beim ersten Speichern im neuen Reiter wird die Regelliste einmal auf vier
Einträge vervollständigt. Das ist der Aktualisierungsfall und der einzige
Schreibvorgang, den das Update auslöst.

### Zwei Entscheidungen, die von den Schwesterlinien abweichen

**Gerechnet wird zur Lesezeit, nicht im Minutentakt.** `stand.json` wird bei
dieser Linie nur geschrieben, wenn wirklich Preise geholt wurden — ab Werk
alle 30 Minuten, einstellbar bis 1440. Ein im Cron gerechneter Fahrplan stünde
also bis zu einen Tag still, während `IN` und `REST` herunterzählen müssen.
Die Rechnung ist reine Arithmetik über höchstens 48 Werte.

**Die PV-Prognose holt nur der Minutentakt.** Die Lesefunktion liest bloß den
Zwischenspeicher. Sonst hätte ein Miniserver, der alle fünf Minuten fragt, bei
kaltem Speicher auf zwei fremde Dienste gewartet — und der unangemeldete
Endpunkt hätte einen Netzabruf ausgelöst.

### Was im Reiter *Test* dazukommt

Fünf Fragen, und zwei davon sind Zeilen, die genau die Fehler künftig von
selbst finden, die beim Bau dieser Fassung aufgetreten sind:

- Rechnet der Fahrplaner richtig? (170 Fälle, ohne Netz und ohne Preise)
- Liegt in den Schwesterlinien dieselbe Rechnung? (drei Ausgänge: gleich,
  verschieden, nicht installiert)
- Wie viele Schaltregeln sind eingeschaltet?
- Bleibt jeder Wert in dem Bereich, den die Importvorlage Loxone zusagt?
- Sagen Formularprüfung und Kappung beim Lesen dasselbe?

### Nebenher berichtigt

- **`simplexml_load_string()` stand ohne Wache.** Fehlt dem LoxBerry die
  PHP-Erweiterung für XML, starb der Reiter *Test* mit einem Fatal error — und
  mit ihm alles darunter, auch der Reiter *Logdateien*. In derselben Datei
  waren `curl_init` und `mb_strlen` bewacht. Jetzt gibt es einen dritten
  Ausgang: „nicht prüfbar" ist kein Kreuz.
- **Der Selbsttest des Fahrplaners hing an der Zeitzone des Geräts.** Sieben
  seiner Fälle prüfen die Zeitumstellung und stehen als feste Zeitpunkte da;
  auf einem LoxBerry ohne Sommerzeit gingen sie rot, ohne dass am Plugin etwas
  falsch war. Gemessen unter PHP 8.4.21: mit `date.timezone=UTC` sieben
  Fehlschläge von 170, mit `Europe/Berlin` null. Der Selbsttest setzt die Zone
  jetzt selbst und nennt beide.

## Fassung 0.9.10 — was sich geändert hat

Eine Durchsicht Zeile für Zeile, mit vier unabhängigen Prüfern. Das Wichtigste
in der Reihenfolge dessen, was der Anwender davon merkt:

**Rechenwege**

- **Der eigene Aufschlag fehlte in allen Kostenkennzahlen.** `CUR` trug ihn,
  `DYN_MONAT`, `DIFF_MONAT`, `EURO_MONAT` und `ERSPARNIS_GESTERN` nicht — bei
  3 ct Aufschlag und 300 kWh wies das Plugin damit rund 9 Euro Ersparnis je
  Monat aus, die es nicht gab.
- **`FENSTER2_IN` wurde gegen das Ende des ersten Fensters gerechnet**, nicht
  gegen jetzt. Gemessen: um 11:01 stand dort 0, während das zweite Fenster
  wirklich in 17 Stunden begann. Eine Loxone-Regel „laden, wenn
  `FENSTER2_IN` = 0" löste damit mittags aus.
- **Keine Zeile setzte eine Zeitzone.** Debian liefert `php.ini` mit
  auskommentiertem `date.timezone`; PHP fällt dann still auf UTC zurück, und
  alle Stundenfelder stehen ein bis zwei Stunden daneben. Gesetzt wird jetzt
  aus `/etc/timezone`, aber **nur**, wenn keine eingestellt ist.
- **Tage mit Kosten, aber ohne Verbrauch** verzerrten den Durchschnittspreis:
  Kosten aus mehr Tagen geteilt durch Verbrauch aus weniger.
- **`NEXT`** rechnete mit einer festen Stunde statt mit der gemessenen
  Schrittweite.

**Was das Plugin über sich selbst sagte**

- **`OK` blieb auf 1**, wenn der Abruf an zwei von drei Stellen scheiterte —
  „kein laufender Vertrag" und „null Preisstunden" fassten `stand.json` gar
  nicht an. Über MQTT ging weiter eine 1 hinaus.
- **`ALTER` konnte 9999 senden, während die Importvorlage `MaxVal="1440"`
  zusagte.** Genau im Ausfall lag das Feld außerhalb des Bereichs, an dem die
  Ausfallerkennung hängt. Beides ist jetzt aufeinander abgestimmt und wird
  aus **einer** Quelle gedeckelt.
- **Die Themenzeile im Reiter Test konnte nie grün werden**: die Positivliste
  zählte drei Lebenszeichen auf, gesendet werden vier. Sie kommt jetzt aus
  der Funktion, die sie wirklich sendet.
- **Der Monatsbericht erfand einen Satz**, wenn Tageszeilen ohne Verbrauch
  vorlagen: „0.0 kWh an 31 Tagen … draufgezahlt 0.00 Euro."

**Speichern und Oberfläche**

- **Ein einziger Tippfehler verwarf alle übrigen Eingaben.** Jetzt gilt, was
  der Hausstandard verlangt: die beanstandete Zeile wird übergangen, alles
  Übrige gespeichert.
- **Ein gescheitertes Speichern im MQTT-Reiter blieb stumm**, ebenso ein
  gescheitertes „Protokoll leeren" — beides meldete Erfolg.
- **Eine beschädigte Konfiguration riss die Zweitschrift mit.** Ein einziges
  Öffnen der Seite nach einem Stromausfall genügte: Einstellungen auf Werk,
  Merkwort neu, und der Rettungsanker daneben ebenfalls überschrieben. Eine
  unlesbare Datei wird jetzt als `tibber.json.kaputt.<Zeit>` beiseitegelegt.
- **Die Sicherung eines Schwesterplugins wurde ohne Beanstandung
  übernommen** — aWATTar und Octopus benutzen dieselben Feldnamen. Der
  lesbare Kopf `_plugin` wird jetzt geprüft.
- **`tb_aktionstoken()` gab ein Merkwort zurück, das nie gespeichert wurde**,
  und beim nächsten Aufruf ein anderes. Jetzt fail closed.
- **Das Formularmerkmal blieb leer, wenn das Merkwort gerade erst entstand.**
  Bei einer `tibber.json` mit Schlüsseln, aber ohne `aktionstoken` — dem
  Zustand jeder Anlage, die aus einer älteren Sicherung kommt — trugen alle
  15 Formulare `value=""`. Der erste Klick lief danach in den Wachposten
  („kein gültiges Merkmal"), obwohl der Anwender alles richtig gemacht hatte;
  erst ein Neuladen half.
- Die Legende steht oben im Reiter Einstellungen, nicht in seiner Mitte.

**Dienst und Installation**

- **Der Pulse-Dienst hatte keine Totmann-Schaltung für den Fall, dass die
  Verbindung bestätigt und nie liefert** — die Schleife lief unbegrenzt
  weiter, während `live.json` leer blieb.
- **Ein halb gelesener WebSocket-Rahmenkopf ging verloren**; der nächste
  Aufruf setzte an der falschen Byte-Grenze auf.
- **Nach einer Sitzung, die gleich nach dem Handschlag starb, gab es keinen
  Rückzug**: rund zwanzig Verbindungsversuche je Minute, jeder mit einer
  GraphQL-Anfrage davor.
- **`preupgrade.sh` und die Deinstallation schickten `kill -9` an eine nackte
  Prozessnummer.** Bei veralteter PID-Datei traf das einen fremden Prozess.
  Beide gehen jetzt über `bin/dienst.sh stop`, das argumentweise prüft.
- **Der Wächter hatte keine Obergrenze**: startete der Dienst dauerhaft
  nicht, versuchte er es jede Minute neu und schrieb dabei an der
  Protokollkappung vorbei. Jetzt mit Rückzug 1, 2, 4 … 60 Minuten.
- **Die Sperre des Cron wurde gezogen, bevor die Schalter ausgewertet
  waren.** „Selbsttest" lieferte während eines laufenden Minutentakts ein
  leeres Feld, und „Preise jetzt holen" meldete danach den **alten** Stand
  als Erfolg.
- **Der Umstiegshinweis aus 0.9.6 erschien bei jedem Update.** Er hängt jetzt
  an der Vorgängerfassung aus der Plugin-Datenbank.

**Kleineres**

`json_encode` wird an neun Stellen geprüft (der Endpunkt `aktion=json` gab
sonst HTTP 200 mit leerem Rumpf; die MQTT-Signatur fiel auf `md5('')`
zusammen und hätte den Doppelt-senden-Filter eingefroren); `INF` und `NAN`
gehen als Strich hinaus statt als Wert; die Themen-Ausschlussliste, die
Fensterlänge, die Mindestpunktzahl des Verlaufs, die Altersschranke und die
Endpunktadresse stehen jetzt an je **einer** Stelle statt an zwei bis drei;
der Verlauf liest alle Monatsdateien des eingestellten Zeitraums statt nur
zwei; `Cache-Control: no-store` am Endpunkt; drei tote Sprachschlüssel
entfernt.

## Fassung 0.9.8 — der Stat-Zwischenspeicher
Die Protokollkappung (512 000 Byte) stand in
`webfrontend/html/tb_lib.php:570`. PHP merkt sich aber die Antworten von
`stat()`: innerhalb **eines** Prozesses sieht `filesize()` die erste Größe
und danach nie wieder eine neue — `file_put_contents(…, FILE_APPEND)` macht
den Eintrag nicht ungültig. Die Kappung fällt dann still aus.

Gemessen am 29.08.2026, 20 000 Zeilen im selben Prozess:

| | ohne `clearstatcache` | mit |
|---|---|---|
| PHP 7.4.33 | 1 220 000 Byte, **nicht gekappt** | 220 332 Byte, gekappt |
| PHP 8.4.24 | 220 332 Byte, gekappt | 220 332 Byte, gekappt |

Die beiden PHP-Fassungen verhalten sich also verschieden — und LoxBerry 3.x
fährt 7.4. Wer nur unter 8.4 misst, sieht den Fehler nie. Folgen hatte das
hier nicht: die Aufrufer sind kurzlebig, und ein **frischer** Prozess kappt
richtig. Eine Funktion darf aber nicht davon abhängen, wer sie wie oft ruft.

Abhilfe: `clearstatcache(true, …)` **vor** dem Tor; der zweite Parameter
beschränkt das Leeren auf diese eine Datei. Dasselbe Muster tragen Robonect,
Saugroboter, SignalBot, Octopus, Sprachsteuerung und WärmepumpeCloud schon
länger — es ist am 29.08.2026 im ganzen Bestand nachgezogen worden.

## Lizenz

MIT.
