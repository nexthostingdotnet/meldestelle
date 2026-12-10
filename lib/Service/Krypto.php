<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Service;

/**
 * Krypto-Kern (libsodium), bytegleich mit src/krypto/krypto.ts. Format siehe docs/krypto.md.
 *  - Text:    0x01 || nonce(24) || crypto_secretbox             (Base64)
 *  - Hülle:   0x01 || crypto_box_seal                           (Base64)
 *  - Datei:   0x01 || header(24) || { len(4, BE) || secretstream-Teil } … (letzter Teil mit TAG_FINAL)
 *  - Melder-Code: 15 Zufallsbytes als 24 Zeichen Crockford-Base32; daraus per BLAKE2b/KDF Zugangs-Teilschlüssel
 *    und Melder-Schlüsselpaar. Der Server speichert nur den Hash des Zugangs-Teilschlüssels.
 *
 * @psalm-api
 */
final class Krypto {
	public const VERSION = "\x01";
	public const TEIL = 1048576; // 1 MiB je Teil bei Dateien
	private const ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

	public static function b64(string $bin): string {
		return sodium_bin2base64($bin, SODIUM_BASE64_VARIANT_ORIGINAL);
	}

	public static function unb64(string $text): string {
		try {
			return sodium_base642bin($text, SODIUM_BASE64_VARIANT_ORIGINAL);
		} catch (\SodiumException) {
			throw new KryptoFehler('base64');
		}
	}

	public static function zufall(int $n): string {
		return random_bytes(max(1, $n));
	}

	public static function neuerSchluessel(): string {
		return sodium_crypto_secretbox_keygen();
	}

	/** @return array{pk: string, sk: string} roh */
	public static function schluesselpaar(): array {
		$p = sodium_crypto_box_keypair();
		return ['pk' => sodium_crypto_box_publickey($p), 'sk' => sodium_crypto_box_secretkey($p)];
	}

	public static function pkAusSk(string $sk): string {
		return sodium_crypto_box_publickey_from_secretkey($sk);
	}

	// ---- Text ----

	public static function verschluesseln(string $klartext, string $schluessel): string {
		$nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
		return self::b64(self::VERSION . $nonce . sodium_crypto_secretbox($klartext, $nonce, $schluessel));
	}

	public static function entschluesseln(string $chiffrat, string $schluessel): string {
		$roh = self::unb64($chiffrat);
		if (strlen($roh) < 1 + SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES || $roh[0] !== self::VERSION) {
			throw new KryptoFehler('format');
		}
		$k = sodium_crypto_secretbox_open(substr($roh, 1 + SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($roh, 1, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $schluessel);
		if ($k === false) {
			throw new KryptoFehler('mac');
		}
		return $k;
	}

	/** @param array<array-key, mixed> $daten */
	public static function jsonVerschluesseln(array $daten, string $schluessel): string {
		return self::verschluesseln(json_encode($daten, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), $schluessel);
	}

	/** @return array<array-key, mixed> */
	public static function jsonEntschluesseln(string $chiffrat, string $schluessel): array {
		try {
			/** @var mixed $v */
			$v = json_decode(self::entschluesseln($chiffrat, $schluessel), true, 32, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			throw new KryptoFehler('json');
		}
		return is_array($v) ? $v : [];
	}

	// ---- Hüllen ----

	public static function versiegeln(string $geheimnis, string $pk): string {
		if (strlen($pk) !== SODIUM_CRYPTO_BOX_PUBLICKEYBYTES) {
			throw new KryptoFehler('pk');
		}
		return self::b64(self::VERSION . sodium_crypto_box_seal($geheimnis, $pk));
	}

	public static function oeffnen(string $huelle, string $sk): string {
		$roh = self::unb64($huelle);
		if (strlen($roh) < 1 + SODIUM_CRYPTO_BOX_SEALBYTES || $roh[0] !== self::VERSION) {
			throw new KryptoFehler('format');
		}
		$paar = sodium_crypto_box_keypair_from_secretkey_and_publickey($sk, self::pkAusSk($sk));
		$k = sodium_crypto_box_seal_open(substr($roh, 1), $paar);
		if ($k === false) {
			throw new KryptoFehler('mac');
		}
		return $k;
	}

	/** Gültige Hülle (Format), ohne sie öffnen zu können – für Eingaben vom Browser. */
	public static function istHuelle(string $huelle): bool {
		if (strlen($huelle) > 400) {
			return false;
		}
		try {
			$roh = self::unb64($huelle);
		} catch (KryptoFehler) {
			return false;
		}
		return strlen($roh) === 1 + SODIUM_CRYPTO_BOX_SEALBYTES + 32 && $roh[0] === self::VERSION;
	}

	/** Gültiges Text-Chiffrat (Format) bis $max Bytes. */
	public static function istChiffrat(string $c, int $max = 2097152): bool {
		if ($c === '' || strlen($c) > $max) {
			return false;
		}
		try {
			$roh = self::unb64($c);
		} catch (KryptoFehler) {
			return false;
		}
		return strlen($roh) >= 1 + SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES && $roh[0] === self::VERSION;
	}

	public static function istPk(string $pkB64): bool {
		try {
			return strlen(self::unb64($pkB64)) === SODIUM_CRYPTO_BOX_PUBLICKEYBYTES;
		} catch (KryptoFehler) {
			return false;
		}
	}

	// ---- Dateien (secretstream) ----

	/**
	 * Verschlüsselt eine Datei in Teilen von 1 MiB.
	 *
	 * @param resource $ein
	 * @param resource $aus
	 */
	public static function dateiVerschluesseln($ein, $aus, string $schluessel): int {
		/** @var array{0: string, 1: string} $init */
		$init = sodium_crypto_secretstream_xchacha20poly1305_init_push($schluessel);
		[$zustand, $kopf] = $init;
		$geschrieben = (int)fwrite($aus, self::VERSION . $kopf);
		$teil = self::lesen($ein, self::TEIL);
		while (true) {
			$naechster = $teil === '' ? '' : self::lesen($ein, self::TEIL);
			$letzter = $naechster === '';
			$c = sodium_crypto_secretstream_xchacha20poly1305_push($zustand, $teil, '', $letzter ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE);
			$geschrieben += (int)fwrite($aus, pack('N', strlen($c)) . $c);
			if ($letzter) {
				break;
			}
			$teil = $naechster;
		}
		return $geschrieben;
	}

	/**
	 * Wie dateiVerschluesseln, aber aus einem String (ohne Kopie in einen Speicher-Stream): Teile per substr, das
	 * Chiffrat geht direkt nach $aus. Gleiches Format.
	 *
	 * @param resource $aus
	 */
	public static function dateiVerschluesselnText(string $klar, $aus, string $schluessel): int {
		/** @var array{0: string, 1: string} $init */
		$init = sodium_crypto_secretstream_xchacha20poly1305_init_push($schluessel);
		[$zustand, $kopf] = $init;
		$geschrieben = (int)fwrite($aus, self::VERSION . $kopf);
		$n = strlen($klar);
		$o = 0;
		do {
			$teil = substr($klar, $o, self::TEIL);
			$o += self::TEIL;
			$letzter = $o >= $n;
			$c = sodium_crypto_secretstream_xchacha20poly1305_push($zustand, $teil, '', $letzter ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE);
			sodium_memzero($teil);
			$geschrieben += (int)fwrite($aus, pack('N', strlen($c)) . $c);
		} while (!$letzter);
		return $geschrieben;
	}

	/**
	 * @param resource $ein
	 * @param resource $aus
	 */
	public static function dateiEntschluesseln($ein, $aus, string $schluessel): void {
		$v = self::lesen($ein, 1);
		$kopf = self::lesen($ein, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);
		if ($v !== self::VERSION || strlen($kopf) !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES) {
			throw new KryptoFehler('format');
		}
		$zustand = sodium_crypto_secretstream_xchacha20poly1305_init_pull($kopf, $schluessel);
		while (true) {
			$laenge = self::lesen($ein, 4);
			if (strlen($laenge) !== 4) {
				throw new KryptoFehler('abgeschnitten');
			}
			/** @var array{1: int} $n */
			$n = unpack('N', $laenge);
			if ($n[1] > self::TEIL + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES) {
				throw new KryptoFehler('format');
			}
			$r = sodium_crypto_secretstream_xchacha20poly1305_pull($zustand, self::lesen($ein, $n[1]));
			if ($r === false) {
				throw new KryptoFehler('mac');
			}
			[$klar, $tag] = $r;
			fwrite($aus, (string)$klar);
			if ($tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL) {
				return;
			}
		}
	}

	/** @param resource $ein */
	private static function lesen($ein, int $n): string {
		$aus = '';
		while (strlen($aus) < $n && !feof($ein)) {
			$t = fread($ein, $n - strlen($aus));
			if ($t === false || $t === '') {
				break;
			}
			$aus .= $t;
		}
		return $aus;
	}

	// ---- Codes ----

	public static function base32(string $bin): string {
		$bits = '';
		foreach (str_split($bin) as $c) {
			$bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
		}
		$aus = '';
		foreach (str_split($bits, 5) as $gruppe) {
			$aus .= self::ALPHABET[(int)bindec(str_pad($gruppe, 5, '0'))];
		}
		return $aus;
	}

	public static function unbase32(string $text, int $bytes): ?string {
		$text = self::normalisieren($text);
		$bits = '';
		for ($i = 0; $i < strlen($text); $i++) {
			$p = strpos(self::ALPHABET, $text[$i]);
			if ($p === false) {
				return null;
			}
			$bits .= str_pad(decbin($p), 5, '0', STR_PAD_LEFT);
		}
		if (strlen($bits) < $bytes * 8) {
			return null;
		}
		$aus = '';
		foreach (str_split(substr($bits, 0, $bytes * 8), 8) as $b) {
			$aus .= chr((int)bindec($b));
		}
		return $aus;
	}

	/** Großschreibung, Trenner weg, verwechselbare Zeichen angleichen (O→0, I/L→1). */
	public static function normalisieren(string $code): string {
		$c = strtoupper(preg_replace('/[\s\-_.]/', '', $code) ?? '');
		return strtr($c, ['O' => '0', 'I' => '1', 'L' => '1']);
	}

	public static function gruppiert(string $text, int $laenge = 4): string {
		return implode('-', str_split($text, max(1, $laenge)));
	}

	/** Neuer Melder-Code: 120 Bit, 24 Zeichen. */
	public static function neuerCode(): string {
		return self::base32(random_bytes(15));
	}

	public static function istCode(string $code): bool {
		return preg_match('/^[0-9A-HJKMNP-TV-Z]{24}$/', self::normalisieren($code)) === 1;
	}

	/** Neue Fallnummer: 40 Bit Zufall, z. B. MS-7K4Q-9XTP. */
	public static function neueNummer(): string {
		return 'MS-' . self::gruppiert(self::base32(random_bytes(5)));
	}

	public static function istNummer(string $nummer): bool {
		return preg_match('/^MS-[0-9A-HJKMNP-TV-Z]{4}-[0-9A-HJKMNP-TV-Z]{4}$/', $nummer) === 1;
	}

	public static function nummerNormalisieren(string $eingabe): string {
		$n = self::normalisieren($eingabe);
		if (str_starts_with($n, 'MS')) {
			$n = substr($n, 2);
		}
		return strlen($n) === 8 ? 'MS-' . self::gruppiert($n) : '';
	}

	/**
	 * Aus dem Melder-Code: Zugangs-Teilschlüssel (auth) und Schlüsselpaar.
	 *
	 * @return array{auth: string, auth_hash: string, pk: string, sk: string}
	 */
	public static function ausCode(string $code): array {
		$ikm = sodium_crypto_generichash('meldestelle/code/v1|' . self::normalisieren($code), '', 32);
		$auth = sodium_crypto_kdf_derive_from_key(32, 1, 'msauth01', $ikm);
		$seed = sodium_crypto_kdf_derive_from_key(32, 2, 'msbox001', $ikm);
		$paar = sodium_crypto_box_seed_keypair($seed);
		return [
			'auth' => $auth,
			'auth_hash' => self::authHash($auth),
			'pk' => sodium_crypto_box_publickey($paar),
			'sk' => sodium_crypto_box_secretkey($paar),
		];
	}

	public static function authHash(string $auth): string {
		return sodium_bin2hex(sodium_crypto_generichash($auth, '', 32));
	}

	/** Prüfwert eines öffentlichen Schlüssels: 24 Hex-Zeichen in 6 Gruppen (zum Vergleich außerhalb der Nextcloud). */
	public static function pruefwert(string $pk): string {
		return implode(' ', str_split(strtoupper(sodium_bin2hex(substr(sodium_crypto_generichash($pk, '', 32), 0, 12))), 4));
	}

	/** Hash einer Postfach-Marke (Hex) – gespeichert wird nur er. */
	public static function markeHash(string $marke): string {
		return sodium_bin2hex(sodium_crypto_generichash('meldestelle/marke/v1|' . $marke, '', 32));
	}

	/** Schlüssel zum Verschließen des Melder-Schlüssels in der Postfach-Sitzung (aus der Marke, nie gespeichert). */
	public static function markeSchluessel(string $marke): string {
		return sodium_crypto_generichash('meldestelle/sitzung/v1|' . $marke, '', 32);
	}
}
