<?php
/**
 * Lit un planning PDF (export Peopleware "Schedule for ...") et le transforme
 * en liste d'événements.
 */
class ScheduleParser
{
    private const MONTHS = [
        // en
        'january' => 1, 'february' => 2, 'march' => 3, 'april' => 4, 'may' => 5, 'june' => 6,
        'july' => 7, 'august' => 8, 'september' => 9, 'october' => 10, 'november' => 11, 'december' => 12,
        // fr
        'janvier' => 1, 'février' => 2, 'fevrier' => 2, 'mars' => 3, 'avril' => 4, 'mai' => 5, 'juin' => 6,
        'juillet' => 7, 'août' => 8, 'aout' => 8, 'septembre' => 9, 'octobre' => 10, 'novembre' => 11, 'décembre' => 12, 'decembre' => 12,
        // nl
        'januari' => 1, 'februari' => 2, 'maart' => 3, 'mei' => 5, 'juni' => 6, 'juli' => 7, 'augustus' => 8, 'oktober' => 10,
    ];

    private const WEEKDAYS = 'monday|tuesday|wednesday|thursday|friday|saturday|sunday'
        . '|lundi|mardi|mercredi|jeudi|vendredi|samedi|dimanche'
        . '|maandag|dinsdag|woensdag|donderdag|vrijdag|zaterdag|zondag';

    /** Convertit le PDF en texte (pdftotext -layout). */
    public static function pdfToText(string $pdfPath): string
    {
        $cmd = 'pdftotext -layout -enc UTF-8 ' . escapeshellarg($pdfPath) . ' -';
        $out = shell_exec($cmd);
        if (!is_string($out) || trim($out) === '') {
            throw new RuntimeException("Impossible de lire le PDF (pdftotext n'a rien renvoyé).");
        }
        return $out;
    }

    /**
     * Un événement par jour de travail, du début du 1er shift à la fin du dernier.
     * Son titre suit $titleFormat : {start} et {end} sont remplacés par les heures (ex. "✈️/{start}-{end}" → "✈️/13:30-17:45").
     * Les lignes « tag (Non-shift) » sont ignorées (ce ne sont pas des shifts).
     * Les lignes sans travail (Day Off, Bank Holiday…) sortent en kind "off" : décochées dans l'aperçu.
     *
     * @return array{range: ?array{0:string,1:string}, owner: ?string, events: list<array>}
     */
    public static function parse(string $text, string $titleFormat = 'Travail {start}-{end}'): array
    {
        $text = str_replace("\r", '', $text);
        $lines = explode("\n", $text);

        $owner = null;
        if (preg_match('/Schedule for (.+)/i', $text, $m)) {
            $owner = trim($m[1]);
        }

        // Plage couverte par le PDF (ligne d'en-tête "Tuesday 17. November 2026 - Thursday 31. December 2026")
        $range = null;
        $datePat = '(\d{1,2})\.?\s+([[:alpha:]éû]+)\s+(\d{4})';
        if (preg_match('/' . $datePat . '\s*-\s*(?:[[:alpha:]]+\s+)?' . $datePat . '/u', $text, $m)) {
            $a = self::toDate($m[1], $m[2], $m[3]);
            $b = self::toDate($m[4], $m[5], $m[6]);
            if ($a && $b) {
                $range = [$a, $b];
            }
        }

        // Découpe en blocs : chaque bloc commence par un nom de jour en début de ligne.
        $days = [];
        $current = null;
        $started = false;
        foreach ($lines as $line) {
            if (preg_match('/^\s*Date\s+Schedule/i', $line)) {
                $started = true;
                continue;
            }
            if (!$started) {
                continue;
            }
            if (preg_match('/^\s*Page \d+\/\d+|Peopleware|All rights reserved|^\s*Schedule for/i', $line)) {
                $started = false; // en-tête de page suivante : on attend le prochain "Date Schedule"
                continue;
            }
            // (poppler récent met un espace avant le nom du jour)
            if (preg_match('/^\s*(' . self::WEEKDAYS . ')\b/iu', $line)) {
                if ($current) {
                    $days[] = $current;
                }
                $current = ['date' => null, 'entries' => []];
            }
            if (!$current) {
                continue;
            }
            if ($current['date'] === null && preg_match('/^\s*' . $datePat . '/u', $line, $m)) {
                $current['date'] = self::toDate($m[1], $m[2], $m[3]);
            }
            if (preg_match('/(\d{1,2}:\d{2})\s*-\s*(\d{1,2}:\d{2})\s+(.+?)\s*$/u', $line, $m)) {
                $current['entries'][] = ['start' => $m[1], 'end' => $m[2], 'label' => $m[3]];
            } elseif (preg_match('/\b(?:All day|Toute la journée|Hele dag)\s+(.+?)\s*$/iu', $line, $m)) {
                $current['entries'][] = ['allDay' => true, 'label' => $m[1]];
            }
        }
        if ($current) {
            $days[] = $current;
        }

        $events = [];
        foreach ($days as $day) {
            if (!$day['date']) {
                continue;
            }
            $work = [];
            $dayEvents = [];
            foreach ($day['entries'] as $e) {
                $allDay = !empty($e['allDay']);
                $kind = self::classify($e['label']);
                if ($kind === 'ignore') {
                    continue;
                }
                if ($kind === 'work' && !$allDay) {
                    $work[] = $e;
                    continue;
                }
                $line = $allDay ? 'All day ' . $e['label'] : "{$e['start']} - {$e['end']} {$e['label']}";
                if ($kind === 'off') {
                    // Pas de travail : ignoré par défaut (décoché) ; si on le coche, journée entière.
                    $dayEvents[] = ['date' => $day['date'], 'allDay' => true, 'kind' => 'off',
                        'title' => self::offTitle($e['label']), 'location' => '', 'details' => $line];
                } elseif ($allDay) {
                    $dayEvents[] = ['date' => $day['date'], 'allDay' => true, 'kind' => 'other',
                        'title' => $e['label'], 'location' => '', 'details' => $line];
                } else {
                    $dayEvents[] = self::timed($day['date'], $e['start'], $e['end'], 'other', $e['label'], '', $line);
                }
            }

            if ($work) {
                // Tous les shifts du jour = un seul événement,
                // du début du premier shift à la fin du dernier.
                $first = $last = null;
                $lines = $places = [];
                foreach ($work as $w) {
                    [$s, $end] = self::span($day['date'], $w['start'], $w['end']);
                    $first = ($first === null || $s < $first) ? $s : $first;
                    $last = ($last === null || $end > $last) ? $end : $last;
                    $lines[] = "{$w['start']} - {$w['end']} {$w['label']}";
                    $places[$w['label']] = true;
                }
                array_unshift($dayEvents, [
                    'date' => $day['date'], 'allDay' => false, 'kind' => 'work',
                    'title' => strtr($titleFormat, ['{start}' => $first->format('H:i'), '{end}' => $last->format('H:i')]),
                    'location' => implode(', ', array_keys($places)),
                    'details' => implode("\n", $lines),
                    'start' => $first->format('Y-m-d\TH:i:s'),
                    'end' => $last->format('Y-m-d\TH:i:s'),
                ]);
            }
            array_push($events, ...$dayEvents);
        }

        if (!$range && $events) {
            $dates = array_column($events, 'date');
            $range = [min($dates), max($dates)];
        }

        return ['range' => $range, 'owner' => $owner, 'events' => $events];
    }

    /**
     * ignore = « AM/MID/PM tag (Non-shift) » (pas un shift) ; work = Airport ;
     * off = pas de travail (Day Off, Bank Holiday…) ; other = libellé inconnu (montré tel quel).
     */
    private static function classify(string $label): string
    {
        if (preg_match('/\btag\b.*non-shift/i', $label)) {
            return 'ignore';
        }
        if (preg_match('/day off|holiday|congé|férié|repos|vrij|feestdag|verlof/iu', $label)) {
            return 'off';
        }
        if (preg_match('/airport/i', $label)) {
            return 'work';
        }
        return 'other';
    }

    private static function offTitle(string $label): string
    {
        return preg_match('/bank holiday|férié|feestdag/iu', $label) ? 'Férié' : 'Congé';
    }

    /** Début et fin d'une plage horaire (heure locale « murale ») ; la fin passe au lendemain si elle franchit minuit. */
    private static function span(string $date, string $start, string $end): array
    {
        $utc = new DateTimeZone('UTC'); // pas de changement d'heure ici : ce sont des heures murales
        $s = new DateTimeImmutable($date . ' ' . self::hm($start), $utc);
        $e = new DateTimeImmutable($date . ' ' . self::hm($end), $utc);
        if ($e <= $s) {
            $e = $e->modify('+1 day'); // shift de nuit
        }
        return [$s, $e];
    }

    private static function timed(string $date, string $start, string $end, string $kind, string $title, string $location, string $details): array
    {
        [$s, $e] = self::span($date, $start, $end);
        return [
            'date' => $date, 'allDay' => false, 'kind' => $kind, 'title' => $title, 'location' => $location, 'details' => $details,
            'start' => $s->format('Y-m-d\TH:i:s'),
            'end' => $e->format('Y-m-d\TH:i:s'),
        ];
    }

    private static function hm(string $t): string
    {
        [$h, $m] = explode(':', $t);
        return sprintf('%02d:%02d', $h, $m);
    }

    private static function toDate(string $d, string $month, string $y): ?string
    {
        $mon = self::MONTHS[mb_strtolower($month)] ?? null;
        return $mon ? sprintf('%04d-%02d-%02d', $y, $mon, $d) : null;
    }
}
