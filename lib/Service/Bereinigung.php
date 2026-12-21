<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Service;

/**
 * Entfernt versteckte Metadaten aus Anhängen (Byte-Ebene, das Bild selbst bleibt unverändert). Gleiche Regeln wie
 * src/bereinigung/bereinigung.ts (PLAN-A 5.5):
 *  JPEG: APP1 (EXIF/XMP), APP13 (IPTC), COM und alle APPn außer APP0/APP14 entfernen; Ausrichtung als minimales EXIF neu;
 *        alles nach dem Bildende abschneiden.
 *  PNG, WebP: nur bekannte Bild-Chunks behalten.
 *  DOCX/XLSX/PPTX: docProps/core.xml, app.xml, custom.xml leeren.   ODT/ODS/ODP: meta.xml leeren.
 *  Office allgemein: eingebettete Fotos bereinigen; Namen, Konten, Speicherort und Druckername ersetzen; feste ZIP-Zeiten.
 *  PDF: ohne Werkzeug nicht bereinigbar (Status „nicht bereinigt“).
 * Status: bereinigt | teilweise | nicht_bereinigt | nicht_noetig.
 *
 * @psalm-api
 */
class Bereinigung {
	public const BEREINIGT = 'bereinigt';
	public const TEILWEISE = 'teilweise';
	public const NICHT = 'nicht_bereinigt';
	public const UNNOETIG = 'nicht_noetig';
	/** Größter XML-Teil eines Office-ZIPs, der zum Bereinigen entpackt wird (Schutz vor ZIP-Bomben). */
	public const ZIP_TEIL_MAX = 16777216;
	/** Zeitangabe aller Einträge bereinigter Office-Dateien (1.1.1980 12:00 UTC) */
	private const ZIP_ZEIT = 315576000;

	/** @return array{daten: string, status: string, typ: string, endung: string} */
	public function bereinigen(string $daten): array {
		$typ = self::typ($daten);
		try {
			return match ($typ) {
				'jpeg' => ['daten' => $this->jpeg($daten), 'status' => self::BEREINIGT, 'typ' => 'image/jpeg', 'endung' => 'jpg'],
				'png' => ['daten' => $this->png($daten), 'status' => self::BEREINIGT, 'typ' => 'image/png', 'endung' => 'png'],
				'webp' => ['daten' => $this->webp($daten), 'status' => self::BEREINIGT, 'typ' => 'image/webp', 'endung' => 'webp'],
				'ooxml', 'odf' => $this->buero($daten, $typ),
				'pdf' => ['daten' => $daten, 'status' => self::NICHT, 'typ' => 'application/pdf', 'endung' => 'pdf'],
				'text' => ['daten' => $daten, 'status' => self::UNNOETIG, 'typ' => 'text/plain', 'endung' => 'txt'],
				default => ['daten' => $daten, 'status' => self::NICHT, 'typ' => 'application/octet-stream', 'endung' => 'bin'],
			};
		} catch (\Throwable) {
			// kaputte Datei: unverändert, aber ehrlich markiert
			return ['daten' => $daten, 'status' => self::NICHT, 'typ' => 'application/octet-stream', 'endung' => 'bin'];
		}
	}

	/** Typ nach Inhalt (nie nach Dateiname oder Angabe des Browsers). */
	public static function typ(string $d): string {
		if (str_starts_with($d, "\xFF\xD8\xFF")) {
			return 'jpeg';
		}
		if (str_starts_with($d, "\x89PNG\r\n\x1A\n")) {
			return 'png';
		}
		if (str_starts_with($d, 'RIFF') && substr($d, 8, 4) === 'WEBP') {
			return 'webp';
		}
		if (str_starts_with($d, '%PDF-')) {
			return 'pdf';
		}
		if (str_starts_with($d, "PK\x03\x04")) {
			if (str_contains(substr($d, 0, 200), 'mimetypeapplication/vnd.oasis.opendocument')) {
				return 'odf';
			}
			return str_contains($d, '[Content_Types].xml') ? 'ooxml' : 'zip';
		}
		if ($d !== '' && mb_check_encoding($d, 'UTF-8') && preg_match('/[\x00-\x08\x0E-\x1F]/', $d) !== 1) {
			return 'text';
		}
		return 'unbekannt';
	}

	/**
	 * Nach dem Bildende (EOI) wird abgeschnitten: Handys hängen dort weitere Bilder mit eigenem EXIF (MPF: Vorschau,
	 * HDR-Karte) oder Aufnahmedaten an. Bildprofile (ICC) fallen wie in allen Formaten weg, sie nennen oft das Gerät.
	 */
	public function jpeg(string $d): string {
		$teile = [];
		$nachApp0 = 0; // Index in $teile, vor dem das neue minimale EXIF steht
		$p = 2;
		$n = strlen($d);
		$ausrichtung = null;
		$scan = false;
		while ($p + 4 <= $n) {
			if ($d[$p] !== "\xFF") {
				throw new \RuntimeException('jpeg');
			}
			$marker = ord($d[$p + 1]);
			if (($marker >= 0xD0 && $marker <= 0xD7) || $marker === 0x01) {
				$teile[] = substr($d, $p, 2);
				$p += 2;
				continue;
			}
			if ($marker === 0xFF) {
				$p++;
				continue;
			}
			$laenge = (ord($d[$p + 2]) << 8) | ord($d[$p + 3]);
			if ($marker === 0xD9) {
				// Bildende: alles danach fällt weg (siehe oben)
				break;
			}
			if ($marker === 0xDA) {
				// Start of Scan: Kopf und Bilddaten bis zum nächsten echten Marker (nicht 0x00, RST0–7, Füllbyte)
				$ende = preg_match('/\xFF[^\x00\xD0-\xD7\xFF]/', $d, $treffer, PREG_OFFSET_CAPTURE, min($n, $p + 2 + $laenge)) === 1 ? $treffer[0][1] : $n;
				$teile[] = substr($d, $p, $ende - $p);
				$scan = true;
				$p = $ende;
				continue;
			}
			$segment = substr($d, $p, 2 + $laenge);
			$weg = ($marker >= 0xE1 && $marker <= 0xEF && $marker !== 0xEE) || $marker === 0xFE;
			if ($marker === 0xE1 && $ausrichtung === null) {
				$ausrichtung = self::exifAusrichtung(substr($segment, 4));
			}
			if (!$weg) {
				$teile[] = $segment;
				if ($marker === 0xE0) {
					$nachApp0 = count($teile);
				}
			}
			$p += 2 + $laenge;
		}
		if (!$scan) {
			// abgeschnitten oder kaputt: lieber „nicht bereinigt“ als ein halbes Bild
			throw new \RuntimeException('jpeg');
		}
		if ($ausrichtung !== null && $ausrichtung > 1) {
			array_splice($teile, $nachApp0, 0, [self::minimalesExif($ausrichtung)]);
		}
		return "\xFF\xD8" . implode('', $teile) . "\xFF\xD9";
	}

	private static function exifAusrichtung(string $s): ?int {
		if (!str_starts_with($s, "Exif\x00\x00")) {
			return null;
		}
		$t = substr($s, 6);
		$le = str_starts_with($t, 'II');
		$u16 = fn (int $o): int => $le ? (ord($t[$o]) | (ord($t[$o + 1]) << 8)) : ((ord($t[$o]) << 8) | ord($t[$o + 1]));
		$u32 = fn (int $o): int => $le
			? (ord($t[$o]) | (ord($t[$o + 1]) << 8) | (ord($t[$o + 2]) << 16) | (ord($t[$o + 3]) << 24))
			: ((ord($t[$o]) << 24) | (ord($t[$o + 1]) << 16) | (ord($t[$o + 2]) << 8) | ord($t[$o + 3]));
		if (strlen($t) < 8) {
			return null;
		}
		$ifd = $u32(4);
		if ($ifd + 2 > strlen($t)) {
			return null;
		}
		$anzahl = $u16($ifd);
		for ($i = 0; $i < $anzahl; $i++) {
			$e = $ifd + 2 + 12 * $i;
			if ($e + 12 > strlen($t)) {
				return null;
			}
			if ($u16($e) === 0x0112) {
				$v = $u16($e + 8);
				return $v >= 1 && $v <= 8 ? $v : null;
			}
		}
		return null;
	}

	/** APP1 mit genau einem Eintrag: Orientation. */
	private static function minimalesExif(int $ausrichtung): string {
		$tiff = "MM\x00\x2A\x00\x00\x00\x08" . "\x00\x01" . "\x01\x12\x00\x03\x00\x00\x00\x01" . pack('n', $ausrichtung) . "\x00\x00" . "\x00\x00\x00\x00";
		$inhalt = "Exif\x00\x00" . $tiff;
		return "\xFF\xE1" . pack('n', strlen($inhalt) + 2) . $inhalt;
	}

	public function png(string $d): string {
		$aus = substr($d, 0, 8);
		$p = 8;
		$n = strlen($d);
		while ($p + 12 <= $n) {
			/** @var array{1: int} $l */
			$l = unpack('N', substr($d, $p, 4));
			$typ = substr($d, $p + 4, 4);
			$chunk = substr($d, $p, 12 + $l[1]);
			// nur Bild-Chunks behalten (wie im Browser): Text, Zeit, EXIF, Bildprofil und Unbekanntes fallen weg
			if (in_array($typ, ['IHDR', 'PLTE', 'IDAT', 'IEND', 'tRNS', 'gAMA', 'cHRM', 'sRGB', 'cICP', 'sBIT', 'bKGD', 'pHYs', 'acTL', 'fcTL', 'fdAT'], true)) {
				$aus .= $chunk;
			}
			$p += 12 + $l[1];
			if ($typ === 'IEND') {
				break;
			}
		}
		return $aus;
	}

	public function webp(string $d): string {
		$p = 12;
		$n = strlen($d);
		$chunks = '';
		$vp8x = null;
		while ($p + 8 <= $n) {
			$typ = substr($d, $p, 4);
			/** @var array{1: int} $l */
			$l = unpack('V', substr($d, $p + 4, 4));
			$gesamt = 8 + $l[1] + ($l[1] % 2);
			$chunk = substr($d, $p, $gesamt);
			if ($typ === 'VP8X') {
				$vp8x = strlen($chunks);
			}
			if (in_array($typ, ['VP8 ', 'VP8L', 'VP8X', 'ALPH', 'ANIM', 'ANMF'], true)) {
				$chunks .= $chunk;
			}
			$p += $gesamt;
		}
		// abgeschnittener VP8X-Block: kein Zugriff hinter das Ende (die PHP-Warnung käme sonst mit IP ins Log, Prüfung 2 Nr. 35)
		if ($vp8x !== null && strlen($chunks) < $vp8x + 9) {
			throw new \RuntimeException('webp');
		}
		if ($vp8x !== null) {
			// Flags: ICC (0x20), EXIF (0x08) und XMP (0x04) löschen
			$flags = ord($chunks[$vp8x + 8]) & ~0x2C;
			$chunks[$vp8x + 8] = chr($flags);
		}
		return 'RIFF' . pack('V', 4 + strlen($chunks)) . 'WEBP' . $chunks;
	}

	/**
	 * Ein Teil eines Office-Dokuments (OOXML oder ODF) ohne Personendaten, null = unverändert. Eingebettete Fotos
	 * verlieren ihr EXIF (Word behält es, samt Standort), Namen und Konten in Kommentaren, Änderungen und Personenlisten
	 * werden ersetzt, dazu der Speicherort (oft mit dem Benutzernamen) und der Druckername. Gleiche Regeln im Browser.
	 */
	private function bueroTeil(string $name, string $d): ?string {
		$art = self::typ($d);
		if (in_array($art, ['jpeg', 'png', 'webp'], true)) {
			try {
				return match ($art) {
					'jpeg' => $this->jpeg($d),
					'png' => $this->png($d),
					'webp' => $this->webp($d),
				};
			} catch (\Throwable) {
				return null;
			}
		}
		if (preg_match('#^(word|xl|ppt)/.*\.(xml|rels)$|^(content|styles|settings)\.xml$#', $name) !== 1) {
			return null;
		}
		$ersetzen = [
			'/\b(w:author|author|w:initials|initials)="[^"]*"/' => '$1="Author"',
			'/\buserId="[^"]*"/' => 'userId="Author"',
			'/\bproviderId="[^"]*"/' => 'providerId="None"',
			'#<author>[^<]*</author>#' => '<author>Author</author>',
			'#<(dc:creator|meta:creator-initials|loext:sender-initials)>[^<]*</\1>#' => '<$1>Author</$1>',
			'/(<x15ac:absPath\b[^>]*\burl=")[^"]*/' => '$1',
			'/(<config:config-item\b[^>]*config:name="(?:PrinterName|PrinterSetup)"[^>]*>)[^<]*/' => '$1',
		];
		if (preg_match('#^(xl/persons/|ppt/commentAuthors\.xml$|ppt/authors\.xml$)#', $name) === 1) {
			$ersetzen['/\b(displayName|name)="[^"]*"/'] = '$1="Author"';
		}
		$neu = preg_replace(array_keys($ersetzen), array_values($ersetzen), $d);
		if (is_string($neu) && str_ends_with($name, '.rels')) {
			// Pfad der Dokumentvorlage, z. B. file:///C:/Users/<name>/…
			$neu = preg_replace_callback('#<Relationship\b[^>]*/attachedTemplate"[^>]*>#', static fn (array $m): string => (string)preg_replace('/\bTarget="[^"]*"/', 'Target="Normal.dotm"', $m[0]), $neu);
		}
		return is_string($neu) && $neu !== $d ? $neu : null;
	}

	/** @return array{daten: string, status: string, typ: string, endung: string} */
	private function buero(string $d, string $art): array {
		if (!class_exists(\ZipArchive::class)) {
			return ['daten' => $d, 'status' => self::NICHT, 'typ' => 'application/octet-stream', 'endung' => 'bin'];
		}
		$tmp = tempnam(sys_get_temp_dir(), 'msb');
		if ($tmp === false) {
			throw new \RuntimeException('tmp');
		}
		try {
			file_put_contents($tmp, $d);
			$zip = new \ZipArchive();
			if ($zip->open($tmp) !== true) {
				throw new \RuntimeException('zip');
			}
			$endung = 'zip';
			$typ = 'application/zip';
			// ehrlich „teilweise“ wie im Browser: Office-Dateien kennen zu viele Stellen für Personendaten
			$status = self::TEILWEISE;
			if ($art === 'odf') {
				$mime = (string)$zip->getFromName('mimetype', 200);
				[$typ, $endung] = match (true) {
					str_contains($mime, 'spreadsheet') => [$mime, 'ods'],
					str_contains($mime, 'presentation') => [$mime, 'odp'],
					default => [$mime, 'odt'],
				};
				if ($zip->locateName('meta.xml') !== false) {
					$zip->addFromString('meta.xml', '<?xml version="1.0" encoding="UTF-8"?><office:document-meta xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0" office:version="1.2"><office:meta/></office:document-meta>');
				}
			} else {
				[$typ, $endung] = match (true) {
					$zip->locateName('xl/workbook.xml') !== false => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'xlsx'],
					$zip->locateName('ppt/presentation.xml') !== false => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'pptx'],
					default => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'docx'],
				};
				$leer = [
					'docProps/core.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"/>',
					'docProps/app.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties"/>',
					'docProps/custom.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/custom-properties"/>',
				];
				foreach ($leer as $name => $inhalt) {
					if ($zip->locateName($name) !== false) {
						$zip->addFromString($name, $inhalt);
					}
				}
			}
			for ($i = 0; $i < $zip->numFiles; $i++) {
				$name = (string)$zip->getNameIndex($i);
				// feste Zeit: Das ZIP hielte sonst fest, wann das Dokument gespeichert oder gemeldet wurde
				$zip->setMtimeIndex($i, self::ZIP_ZEIT);
				if (preg_match('#\.(xml|rels|jpe?g|png|webp)$#i', $name) !== 1) {
					continue;
				}
				// ZIP-Bombe: entpackte Größe vorher prüfen, zu große Teile nicht entpacken
				$st = $zip->statIndex($i);
				if ($st === false || $st['size'] > self::ZIP_TEIL_MAX) {
					continue;
				}
				$x = $zip->getFromIndex($i);
				$neu = is_string($x) ? $this->bueroTeil($name, $x) : null;
				if ($neu !== null) {
					$zip->addFromString($name, $neu);
					$zip->setMtimeName($name, self::ZIP_ZEIT);
				}
			}
			$zip->close();
			$neu = file_get_contents($tmp);
			return ['daten' => $neu === false ? $d : $neu, 'status' => $status, 'typ' => $typ, 'endung' => $endung];
		} finally {
			// Klartext-Kopie überschreiben und löschen (Fund N4)
			MeldungDienst::tmpVernichten($tmp);
		}
	}
}
