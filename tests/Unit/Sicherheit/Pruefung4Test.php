<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Meldestelle\Tests\Unit\Sicherheit;

use OCA\Meldestelle\Controller\FallController;
use OCA\Meldestelle\Db\FallRepo;
use OCA\Meldestelle\Db\KanalRepo;
use OCA\Meldestelle\Db\Rolle;
use OCA\Meldestelle\Notification\Hinweise;
use OCA\Meldestelle\Service\AnhangSpeicher;
use OCA\Meldestelle\Service\AusschlussAntrag;
use OCA\Meldestelle\Service\Benachrichtigung;
use OCA\Meldestelle\Service\DrosselDienst;
use OCA\Meldestelle\Service\KanalDienst;
use OCA\Meldestelle\Service\Krypto;
use OCA\Meldestelle\Service\LoeschDienst;
use OCA\Meldestelle\Service\PostfachDienst;
use OCA\Meldestelle\Service\ProtokollDienst;
use OCA\Meldestelle\Service\WechselEmpfehlung;
use OCA\Meldestelle\Service\ZugriffDienst;
use OCP\AppFramework\Http\Attribute\PasswordConfirmationRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\Files\Cache\ICache;
use OCP\Files\Cache\ICacheEntry;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\SimpleFS\ISimpleFile;
use OCP\Files\SimpleFS\ISimpleFolder;
use OCP\Files\Storage\IStorage;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Notification\INotification;
use OCP\Notification\UnknownNotificationException;

/**
 * Vierte Sicherheitsprüfung (PRUEFUNG-SICHERHEIT-4), Befunde zur Meldestelle: je Nummer ein Test, der den Angriff
 * nachstellt (97, 98, 107 und der Rest von 13).
 */
class Pruefung4Test extends SicherheitTestCase {
	/** Benachrichtigung mit Kanal anna/bert/carl; bert ist vom Fall ausgeschlossen. */
	private function glockeMitAusschluss(): Benachrichtigung {
		$this->glocke();
		$this->kanalRepo($this->kanal(), [$this->rolle('anna', Rolle::BEARBEITER), $this->rolle('bert', Rolle::BEARBEITER), $this->rolle('carl', Rolle::BEARBEITER)]);
		$faelle = $this->createMock(FallRepo::class);
		$faelle->method('ausgeschlossen')->willReturnCallback(fn (int $id, string $u) => $u === 'bert');
		$this->teile[FallRepo::class] = $faelle;
		return $this->baue(Benachrichtigung::class);
	}

	// ---- Nr. 97: Ausgeschlossene bekommen weiter Hinweise zu ihrem Fall ----

	public function testNr97NachrichtDesMeldersErreichtAusgeschlosseneNicht(): void {
		$b = $this->glockeMitAusschluss();
		$k = $this->kanal();
		$k->einstellungen['verzoegerung'] = false;
		$b->nachrichtVomMelder($k, $this->fall());
		self::assertEqualsCanonicalizing(['anna', 'carl'], $this->gesendet, 'bert erfährt nicht, dass der Melder schreibt');
	}

	public function testNr97AuchNichtAlsZustaendigerOderUeberFristen(): void {
		$b = $this->glockeMitAusschluss();
		$f = $this->fall();
		$f->zustaendig = 'bert';
		$k = $this->kanal();
		$k->einstellungen['verzoegerung'] = false;
		$b->nachrichtVomMelder($k, $f);
		$b->frist(['bert', 'anna'], $f, 'rueckmeldung', 3);
		// seit 0.12.2: Darf die zuständige Person den Fall nicht sehen, geht die Nachricht an die anderen statt an niemanden
		self::assertEqualsCanonicalizing(['anna', 'carl', 'anna'], $this->gesendet, 'Nachricht an anna und carl, Frist nur an anna, bert nie');
	}

	/** @return array{INotification, Hinweise} */
	private function alterHinweis(string $typ, string $objektId, string $an): array {
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnCallback(fn (string $s, array $p = []) => vsprintf($s, $p));
		$fab = $this->createMock(IFactory::class);
		$fab->method('get')->willReturn($l);
		$faelle = $this->createMock(FallRepo::class);
		$faelle->method('finde')->willReturn($this->fall());
		$faelle->method('ausgeschlossen')->willReturnCallback(fn (int $id, string $u) => $id === 5 && $u === 'bert');
		$n = $this->createMock(INotification::class);
		$n->method('getApp')->willReturn('meldestelle');
		$n->method('getObjectType')->willReturn($typ);
		$n->method('getObjectId')->willReturn($objektId);
		$n->method('getUser')->willReturn($an);
		$n->method('getSubject')->willReturn('nachricht');
		$n->method('getSubjectParameters')->willReturn(['nummer' => 'MS-AAAA-0005', 'kanal' => 'Nord', 'von' => 'anna']);
		$n->method('setParsedSubject')->willReturnSelf();
		return [$n, new Hinweise($fab, $this->createMock(IURLGenerator::class), $faelle, $this->createMock(\OCP\IDateTimeFormatter::class))];
	}

	public function testNr97AlteHinweiseWerdenBeimAnzeigenVerworfen(): void {
		foreach ([['fall', '5'], ['fall', '5:rueckmeldung'], ['kanal', '7:ausschluss:5:1796778000']] as [$typ, $id]) {
			[$n, $h] = $this->alterHinweis($typ, $id, 'bert');
			try {
				$h->prepare($n, 'de');
				self::fail("$typ $id: Hinweis an den Ausgeschlossenen hätte verworfen werden müssen");
			} catch (UnknownNotificationException) {
			}
			[$n, $h] = $this->alterHinweis($typ, $id, 'anna');
			self::assertSame($n, $h->prepare($n, 'de'), 'andere sehen ihn weiter');
		}
		self::assertNull(Hinweise::fallBezug('kanal', '7:drossel'));
	}

	// ---- Nr. 98 a: Antrag bleibt gültig, wenn der Antragsteller seine Rolle verliert oder ausgeschlossen wird ----

	private function antragsLage(): void {
		$this->appWerte();
		$this->teile[AusschlussAntrag::class] = $this->baue(AusschlussAntrag::class);
	}

	public function testNr98aAntragstellerOhneRolleZaehltNicht(): void {
		$this->antragsLage();
		$d = $this->fallDienst($this->fall(), [], []);
		/** @var FallRepo&\PHPUnit\Framework\MockObject\MockObject $faelle */
		$faelle = $this->teile[FallRepo::class];
		$faelle->expects(self::never())->method('ausschlussAufheben');
		self::assertFalse($d->ausschlussAufheben('carl', 5, 'bert'));
		$this->ohneTeilen = ['carl'];
		self::assertFalse($d->ausschlussAufheben('dora', 5, 'bert'), 'dora stellt nur einen neuen Antrag');
		self::assertSame('dora', $this->baue(AusschlussAntrag::class)->von(5, 'bert', 100));
	}

	public function testNr98aSelbstAusgeschlossenerAntragstellerZaehltNicht(): void {
		$this->antragsLage();
		$d = $this->fallDienst($this->fall(), [], []);
		self::assertFalse($d->ausschlussAufheben('carl', 5, 'bert'));
		$this->ausgeschlosseneNutzer = ['bert', 'carl'];
		self::assertFalse($d->ausschlussAufheben('dora', 5, 'bert'));
	}

	public function testNr98aAntragZurueckziehenNurDurchDenAntragsteller(): void {
		$this->antragsLage();
		$prot = $this->createMock(ProtokollDienst::class);
		$aktionen = [];
		$prot->method('schreiben')->willReturnCallback(function (int $k, ?string $n, ?string $wer, string $aktion, ?string $betrifft = null) use (&$aktionen): void {
			$aktionen[] = "$wer:$aktion:$betrifft";
		});
		$this->teile[ProtokollDienst::class] = $prot;
		$d = $this->fallDienst($this->fall(), [], []);
		$d->ausschlussAufheben('carl', 5, 'bert');
		self::assertSame(404, $this->fehler(fn () => $d->antragZurueckziehen('dora', 5, 'bert'))->status, 'fremder Antrag');
		$d->antragZurueckziehen('carl', 5, 'bert');
		self::assertNull($this->baue(AusschlussAntrag::class)->von(5, 'bert', 100));
		self::assertSame(['carl:ausschluss_antrag:bert', 'carl:ausschluss_antrag_zurueck:bert'], $aktionen, 'betroffene Person im Protokoll');
		$m = new \ReflectionMethod(FallController::class, 'antragZurueckziehen');
		self::assertNotEmpty($m->getAttributes(UserRateLimit::class));
		self::assertEmpty($m->getAttributes(PasswordConfirmationRequired::class), 'Zurückziehen macht nichts lockerer');
	}

	// ---- Nr. 98 b: Zweitkonto (delegierter Admin) bestätigt den eigenen Antrag ----

	public function testNr98bNachDemAusschlussEingetrageneBestaetigenNicht(): void {
		$this->antragsLage();
		$d = $this->fallDienst($this->fall(), [], []);
		/** @var FallRepo&\PHPUnit\Framework\MockObject\MockObject $faelle */
		$faelle = $this->teile[FallRepo::class];
		$faelle->expects(self::never())->method('ausschlussAufheben');
		$this->teilenSeitWerte = ['zweitkonto' => 150];
		$d->ausschlussAufheben('carl', 5, 'bert');
		self::assertSame('zweite_person_neu', $this->fehler(fn () => $d->ausschlussAufheben('zweitkonto', 5, 'bert'))->kuerzel);
	}

	public function testNr98bTeilenSeitNimmtDieAeltesteRolleMitTeilenRecht(): void {
		$alt = $this->rolle('anna', Rolle::BEARBEITER);
		$alt->createdAt = 300;
		$aelter = $this->rolle('anna', Rolle::BEARBEITER);
		$aelter->createdAt = 200;
		$pruefer = $this->rolle('anna', Rolle::PRUEFER);
		$pruefer->createdAt = 10;
		$kanaele = $this->createMock(KanalRepo::class);
		$kanaele->method('rollenVonNutzer')->willReturn([$alt, $aelter, $pruefer]);
		$this->teile[KanalRepo::class] = $kanaele;
		$z = $this->baue(ZugriffDienst::class);
		self::assertSame(200, $z->teilenSeit('anna', $this->fall()), 'Prüfer-Rolle gibt kein Teilen-Recht');
		$aw = $this->fall();
		$aw->ausweich = true;
		self::assertNull($z->teilenSeit('anna', $aw));
	}

	public function testNr98bNeueBearbeiterWerdenAllenGemeldet(): void {
		$this->plus = true;
		$k = $this->kanal();
		$kanaele = $this->kanalRepo($k, [$this->rolle('anna', Rolle::BEARBEITER)]);
		$kanaele->method('rolleAnlegen')->willReturnArgument(0);
		$um = $this->createMock(IUserManager::class);
		$um->method('get')->willReturn($this->createMock(IUser::class));
		$this->teile[IUserManager::class] = $um;
		$prot = $this->createMock(ProtokollDienst::class);
		$prot->expects(self::once())->method('schreiben')->with(7, null, 'deleg', 'rolle', 'zweitkonto');
		$this->teile[ProtokollDienst::class] = $prot;
		$ben = $this->createMock(Benachrichtigung::class);
		$ben->expects(self::once())->method('rolleNeu')->with($k, 'zweitkonto', Rolle::BEARBEITER, 'deleg');
		$this->teile[Benachrichtigung::class] = $ben;
		$this->baue(KanalDienst::class)->rolleHinzu(7, 'zweitkonto', Rolle::BEARBEITER, null, null, 'deleg');
	}

	public function testNr98bRolleNeuGehtAnBearbeiterUndAdmins(): void {
		$this->glocke();
		$k = $this->kanal();
		$this->kanalRepo($k, [$this->rolle('anna', Rolle::BEARBEITER), $this->rolle('zweitkonto', Rolle::BEARBEITER), $this->rolle('deleg', Rolle::BEARBEITER)]);
		$this->baue(Benachrichtigung::class)->rolleNeu($k, 'zweitkonto', Rolle::BEARBEITER, 'deleg');
		self::assertEqualsCanonicalizing(['anna', 'admin'], $this->gesendet);
		self::assertSame(['rolle_neu'], array_values(array_unique($this->betreffe)));
	}

	// ---- Nr. 107: „Alle Daten löschen“ lässt Anträge stehen; Postfach bucht Budget vor der Dialog-Prüfung ----

	public function testNr107AllesLoeschenEntferntAntraegeUndEmpfehlungen(): void {
		$geloescht = [];
		$app = $this->createMock(IAppConfig::class);
		$app->method('deleteKey')->willReturnCallback(function (string $a, string $s) use (&$geloescht): void {
			$geloescht[] = $s;
		});
		// ohne Konstruktor: eine Attrappe von IDBConnection braucht Doctrine, das hier fehlt
		$r = new \ReflectionClass(LoeschDienst::class);
		$d = $r->newInstanceWithoutConstructor();
		$r->getProperty('appConfig')->setValue($d, $app);
		$d->appZustandLoeschen();
		self::assertStringContainsString('$this->appZustandLoeschen();', (string)file_get_contents((string)$r->getFileName()), 'allesLoeschen ruft es auf');
		self::assertContains(AusschlussAntrag::SCHLUESSEL, $geloescht);
		self::assertContains(WechselEmpfehlung::SCHLUESSEL, $geloescht);
	}

	public function testNr107PostfachOhneDialogBuchtKeinBudget(): void {
		$this->plus = true;
		$faelle = $this->createMock(FallRepo::class);
		$faelle->method('huellen')->willReturn([]);
		$this->teile[FallRepo::class] = $faelle;
		$drossel = $this->createMock(DrosselDienst::class);
		$drossel->expects(self::never())->method('tagesGrenzeUeberschritten');
		$this->teile[DrosselDienst::class] = $drossel;
		$tmp = (string)tempnam(sys_get_temp_dir(), 'ms4');
		file_put_contents($tmp, str_repeat('x', 100));
		$e = $this->fehler(fn () => $this->baue(PostfachDienst::class)->antworten($this->kanal(), $this->fall(), Krypto::neuerSchluessel(), 'Hallo', [['tmp' => $tmp, 'groesse' => 100]]));
		@unlink($tmp);
		self::assertSame('kein_dialog', $e->kuerzel);
	}

	// ---- Rest von Nr. 13: Wurzeleintrag in oc_filecache behält die Sekunde ----

	public function testNr13WurzeleintragImDateicacheAufVolleStunde(): void {
		$ordner = $this->createMock(ISimpleFolder::class);
		$ordner->method('newFile')->willReturn($this->createMock(ISimpleFile::class));
		$appData = $this->createMock(\OCP\Files\IAppData::class);
		$appData->method('getFolder')->willReturn($ordner);
		$this->teile[\OCP\Files\IAppData::class] = $appData;
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueString')->willReturn('ocabc');
		$this->teile[IConfig::class] = $config;
		$eintrag = $this->createMock(ICacheEntry::class);
		$eintrag->method('getId')->willReturn(1);
		$eintrag->method('getMTime')->willReturn(self::JETZT);
		$cache = $this->createMock(ICache::class);
		$cache->method('get')->with('')->willReturn($eintrag);
		$stunde = self::JETZT - self::JETZT % 3600;
		$cache->expects(self::once())->method('update')->with(1, ['mtime' => $stunde]);
		$speicher = $this->createMock(IStorage::class);
		$speicher->method('getCache')->willReturn($cache);
		$wurzel = $this->createMock(IRootFolder::class);
		$wurzel->method('get')->willReturnCallback(function (string $pfad) use ($speicher): Folder {
			$n = $this->createMock(Folder::class);
			$n->method('getStorage')->willReturn($speicher);
			return $n;
		});
		$this->teile[IRootFolder::class] = $wurzel;
		$this->baue(AnhangSpeicher::class)->schreiben(7, 9, 11, 'chiffrat');
	}
}
