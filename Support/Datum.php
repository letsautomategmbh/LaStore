<?php

namespace Modules\LaStore\Support;

/**
 * Datum und Uhrzeit für die Anzeige, nach den FreeScout-Einstellungen des
 * Nutzers (seit 19.12.2026, in allen La-Modulen gleich).
 *
 * FreeScout kennt je Nutzer Sprache, Zeitzone und 12/24 Stunden, aber keine
 * Datumsreihenfolge. Darum:
 *
 * - Das MUSTER kommt aus dem Land der Zeitzone, die Wörter aus der Sprache.
 *   «de» + Europe/Zurich → de_CH «25.12.2026», «de» + Europe/Berlin →
 *   de_DE «25.12.2026», «en» + America/New_York → en_US «12/25/2026»,
 *   «en» + Europe/London → en_GB «25/12/2026». Das Muster liefert ICU
 *   (CLDR, Stil SHORT), das Jahr immer vierstellig. Eine Zone ohne Land
 *   (UTC, Etc/GMT) nimmt das Land der Zeitzone der App.
 * - Zeitpunkte (created_at, *_at) rechnet tagVon(), zeitpunkt() und
 *   uhrzeit() aus der Zeitzone der App in die des Nutzers um. Ein reiner
 *   Kalendertag (DATE-Spalte, Fälligkeit, Leistungsdatum) wird nie
 *   umgerechnet: tag(). Sonst rutscht der 25.12. in New York auf den 24.12.
 * - Die Uhrzeit nach seiner Wahl 12 oder 24 Stunden.
 *
 * Ohne angemeldeten Nutzer (Warteschlange, Konsole, öffentliche Seite)
 * gelten Sprache und Zeitzone der App; wer für einen bestimmten Nutzer
 * schreibt (Mail an einen Agenten), gibt ihn als $nutzer mit. Ohne die
 * PHP-Erweiterung intl: «25.12.2026», «25.12.2026 14:30».
 *
 * Nur für die Anzeige. Formularwerte, data-Attribute, Dateinamen, iCal,
 * Exporte und Texte, die an Kunden oder nach Bexio gehen, bleiben fest.
 *
 * Quelle: FreeScout-Modules/_gemeinsam/datum/Datum.php, verteilt mit
 * _gemeinsam/datum/verteilen.py. Jedes Modul hat eine eigene Kopie, damit
 * es ohne die anderen läuft. Hier nicht von Hand ändern.
 */
final class Datum
{
    /** @var array Muster je Sprache, Art und Stundenwahl. */
    private static $muster = [];

    /** @var array Formatierer je Sprache, Zeitzone und Muster. */
    private static $formatierer = [];

    /** Ein Kalendertag: «25.12.2026». Ohne Umrechnung der Zeitzone. */
    public static function tag($wert, $nutzer = null): string
    {
        return self::formatieren($wert, 'tag', false, $nutzer);
    }

    /** Der Tag eines Zeitpunkts (created_at …), in der Zeitzone des Nutzers. */
    public static function tagVon($wert, $nutzer = null): string
    {
        return self::formatieren($wert, 'tag', true, $nutzer);
    }

    /**
     * Datum und Uhrzeit eines Zeitpunkts: «25.12.2026, 14:30».
     * $umrechnen = false für eine Wandzeit, die schon als Ortszeit
     * gespeichert ist (z. B. ein eingegebener Termin ohne Zeitzone).
     */
    public static function zeitpunkt($wert, bool $umrechnen = true, bool $sekunden = false, $nutzer = null): string
    {
        return self::formatieren($wert, $sekunden ? 'zeitpunkt_s' : 'zeitpunkt', $umrechnen, $nutzer);
    }

    /** Nur die Uhrzeit: «14:30» oder «2:30 PM». */
    public static function uhrzeit($wert, bool $umrechnen = true, bool $sekunden = false, $nutzer = null): string
    {
        return self::formatieren($wert, $sekunden ? 'uhrzeit_s' : 'uhrzeit', $umrechnen, $nutzer);
    }

    /** Tag und Monat ohne Jahr: «25.12.», «12/25». */
    public static function tagMonat($wert, bool $umrechnen = false, $nutzer = null): string
    {
        return self::formatieren($wert, 'tagmonat', $umrechnen, $nutzer);
    }

    /** Ausgeschrieben: «25. Dezember 2026», mit $wochentag «Freitag, 25. Dezember 2026». */
    public static function lang($wert, bool $wochentag = false, bool $umrechnen = false, $nutzer = null): string
    {
        return self::formatieren($wert, $wochentag ? 'lang_w' : 'lang', $umrechnen, $nutzer);
    }

    /** Die ICU-Sprache, nach der formatiert wird, z. B. «de_CH». */
    public static function sprache($nutzer = null): string
    {
        return self::locale(self::nutzer($nutzer));
    }

    private static function formatieren($wert, string $art, bool $umrechnen, $nutzer): string
    {
        $datum = self::carbon($wert);
        if (!$datum) {
            return '';
        }
        $n = self::nutzer($nutzer);
        $zwoelf = self::zwoelf($n);
        if ($umrechnen) {
            $datum->setTimezone(self::zeitzone($n));
        }

        if (!class_exists('IntlDateFormatter')) {
            return $datum->format(self::ersatz($art, $zwoelf));
        }

        $locale = self::locale($n);
        $zone = self::zonenname($datum->getTimezone());
        $muster = self::muster($locale, $art, $zwoelf);
        $schluessel = $locale.'|'.$zone.'|'.$muster;
        if (!isset(self::$formatierer[$schluessel])) {
            self::$formatierer[$schluessel] = new \IntlDateFormatter(
                $locale, \IntlDateFormatter::NONE, \IntlDateFormatter::NONE,
                $zone, \IntlDateFormatter::GREGORIAN, $muster
            );
        }
        $text = self::$formatierer[$schluessel]->format($datum->getTimestamp());

        return $text === false ? $datum->format(self::ersatz($art, $zwoelf)) : $text;
    }

    /** Eine eigene Kopie, damit das Umrechnen den Wert des Aufrufers nicht ändert. */
    private static function carbon($wert)
    {
        if ($wert === null || $wert === '' || $wert === false) {
            return null;
        }
        try {
            if ($wert instanceof \DateTimeInterface) {
                return \Carbon\Carbon::instance(new \DateTime($wert->format('Y-m-d H:i:s.u'), $wert->getTimezone()));
            }
            if (is_int($wert)) {
                return \Carbon\Carbon::createFromTimestamp($wert);
            }

            return \Carbon\Carbon::parse((string) $wert);
        } catch (\Throwable $e) {
            return null;
        }
    }

    private static function nutzer($nutzer)
    {
        if ($nutzer) {
            return $nutzer;
        }
        try {
            return auth()->check() ? auth()->user() : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** App\User::TIME_FORMAT_12 = 1; ohne Wahl 24 Stunden wie im Kern. */
    private static function zwoelf($n): bool
    {
        return $n && (int) ($n->time_format ?? 0) === 1;
    }

    private static function zeitzone($n): string
    {
        foreach ([$n ? ($n->timezone ?? null) : null, config('app.timezone'), 'UTC'] as $zone) {
            if (!$zone) {
                continue;
            }
            try {
                new \DateTimeZone($zone);

                return $zone;
            } catch (\Throwable $e) {
                continue;
            }
        }

        return 'UTC';
    }

    /** «+01:00» versteht ICU nicht, «GMT+01:00» schon. */
    private static function zonenname(\DateTimeZone $zone): string
    {
        $name = $zone->getName();

        return ($name !== '' && ($name[0] === '+' || $name[0] === '-')) ? 'GMT'.$name : $name;
    }

    /**
     * Sprache des Nutzers + Land seiner Zeitzone: «de_CH». Hat die Zone
     * kein Land (UTC, Etc/GMT), gilt das Land der Sprache («pt-BR») und
     * sonst das der Zeitzone der App: «en» allein hiesse amerikanisch.
     */
    private static function locale($n): string
    {
        $sprache = $n && !empty($n->locale) ? (string) $n->locale : (string) app()->getLocale();
        $teile = explode('_', str_replace('-', '_', $sprache ?: 'en'));
        $basis = strtolower($teile[0]) ?: 'en';

        $land = self::land(self::zeitzone($n));
        if ($land === '' && isset($teile[1])) {
            $land = strtoupper($teile[1]);
        }
        if ($land === '') {
            $land = self::land((string) config('app.timezone'));
        }

        return $land !== '' ? $basis.'_'.$land : $basis;
    }

    private static function land(string $zone): string
    {
        try {
            $ort = (new \DateTimeZone($zone))->getLocation();
            $land = is_array($ort) ? (string) ($ort['country_code'] ?? '') : '';
        } catch (\Throwable $e) {
            $land = '';
        }

        return $land === '??' ? '' : $land;
    }

    private static function muster(string $locale, string $art, bool $zwoelf): string
    {
        $schluessel = $locale.'|'.$art.'|'.($zwoelf ? 12 : 24);
        if (isset(self::$muster[$schluessel])) {
            return self::$muster[$schluessel];
        }

        $kurz = \IntlDateFormatter::SHORT;
        $ohne = \IntlDateFormatter::NONE;
        $tag = self::vierstellig(self::icu($locale, $kurz, $ohne));

        switch ($art) {
            case 'tag':
                $muster = $tag;
                break;
            case 'tagmonat':
                $muster = self::ohneJahr($tag);
                break;
            case 'lang':
                $muster = self::icu($locale, \IntlDateFormatter::LONG, $ohne);
                break;
            case 'lang_w':
                $muster = self::icu($locale, \IntlDateFormatter::FULL, $ohne);
                break;
            case 'uhrzeit':
            case 'uhrzeit_s':
                $muster = self::stunden(self::icu($locale, $ohne, $art === 'uhrzeit_s' ? \IntlDateFormatter::MEDIUM : $kurz), $zwoelf);
                break;
            default:
                // zeitpunkt / zeitpunkt_s: Datum und Zeit mit dem Bindeglied
                // der Sprache («, » im Deutschen, « » im Französischen).
                $d = self::icu($locale, $kurz, $ohne);
                $t = self::icu($locale, $ohne, $kurz);
                $beide = self::icu($locale, $kurz, $kurz);
                $zeit = self::stunden(self::icu($locale, $ohne, $art === 'zeitpunkt_s' ? \IntlDateFormatter::MEDIUM : $kurz), $zwoelf);
                $pd = $d !== '' ? strpos($beide, $d) : false;
                $pt = $t !== '' ? strpos($beide, $t) : false;
                if ($pd !== false && $pt !== false && $pt > $pd) {
                    $muster = $tag.substr($beide, $pd + strlen($d), $pt - $pd - strlen($d)).$zeit;
                } elseif ($pd !== false && $pt !== false) {
                    $muster = $zeit.substr($beide, $pt + strlen($t), $pd - $pt - strlen($t)).$tag;
                } else {
                    $muster = $tag.' '.$zeit;
                }
        }

        return self::$muster[$schluessel] = $muster !== '' ? $muster : 'dd.MM.y';
    }

    private static function icu(string $locale, int $datum, int $zeit): string
    {
        $f = new \IntlDateFormatter($locale, $datum, $zeit, 'UTC', \IntlDateFormatter::GREGORIAN);

        return (string) $f->getPattern();
    }

    /** «dd.MM.yy» → «dd.MM.y»: ICU schreibt «y» als volles Jahr. */
    private static function vierstellig(string $muster): string
    {
        return self::ausserhalbZitat($muster, function ($teil) {
            return preg_replace('/y+/', 'y', $teil);
        });
    }

    /**
     * Nur ausserhalb von '…' ändern: fr_CA schreibt die Stunde als
     * «HH 'h' mm», und das «h» darin ist Text, kein Feld.
     */
    private static function ausserhalbZitat(string $muster, callable $aendern): string
    {
        $teile = preg_split("/('(?:[^']|'')*')/", $muster, -1, PREG_SPLIT_DELIM_CAPTURE);
        foreach ($teile as $i => $teil) {
            if ($i % 2 === 0) {
                $teile[$i] = $aendern($teil);
            }
        }

        return implode('', $teile);
    }

    /** «dd.MM.y» → «dd.MM.», «M/d/y» → «M/d», «y/MM/dd» → «MM/dd». */
    private static function ohneJahr(string $muster): string
    {
        $ohne = preg_replace('/[\s\/\-,]*y+$/u', '', $muster);
        $ohne = preg_replace('/^y+[\s\/\-.,年년]*/u', '', $ohne);
        $ohne = preg_replace('/y+[\s\/\-.,]?/u', '', $ohne);

        return trim($ohne) !== '' ? trim($ohne) : $muster;
    }

    /** Stunden nach der Wahl des Nutzers: 24 h ohne AM/PM, 12 h mit. */
    private static function stunden(string $muster, bool $zwoelf): string
    {
        $raum = '[\s\x{00A0}\x{202F}]*';
        if ($zwoelf) {
            $hatMarke = false;
            $muster = self::ausserhalbZitat($muster, function ($teil) use (&$hatMarke) {
                if (preg_match('/[aBb]/', $teil)) {
                    $hatMarke = true;
                }

                return preg_replace('/H+|k+/', 'h', $teil);
            });

            return $hatMarke ? $muster : $muster.' a';
        }
        $muster = self::ausserhalbZitat($muster, function ($teil) use ($raum) {
            $teil = preg_replace('/'.$raum.'[aBb]+'.$raum.'/u', ' ', $teil);

            return preg_replace('/h+|K+/', 'HH', $teil);
        });

        return trim($muster);
    }

    private static function ersatz(string $art, bool $zwoelf): string
    {
        $zeit = $zwoelf ? 'g:i a' : 'H:i';
        $zeitS = $zwoelf ? 'g:i:s a' : 'H:i:s';
        switch ($art) {
            case 'zeitpunkt':
                return 'd.m.Y '.$zeit;
            case 'zeitpunkt_s':
                return 'd.m.Y '.$zeitS;
            case 'uhrzeit':
                return $zeit;
            case 'uhrzeit_s':
                return $zeitS;
            case 'tagmonat':
                return 'd.m.';
            default:
                return 'd.m.Y';
        }
    }
}
