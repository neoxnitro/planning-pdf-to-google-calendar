<?php
// Usage :
//   php tests/parse_test.php                 -> tests du parseur
//   php tests/parse_test.php planning.pdf    -> affiche ce qui est lu dans un PDF (nécessite pdftotext)
//   php tests/parse_test.php planning.pdf "✈️/{start}-{end}"   -> idem, avec un format de titre
require __DIR__ . '/../src/lib/ScheduleParser.php';

if (isset($argv[1])) {
    $res = ScheduleParser::parse(ScheduleParser::pdfToText($argv[1]), $argv[2] ?? 'Travail {start}-{end}');
    echo "Owner : {$res['owner']}\nRange : {$res['range'][0]} -> {$res['range'][1]}\nEvents: " . count($res['events']) . "\n\n";
    foreach ($res['events'] as $e) {
        $when = $e['allDay'] ? 'journée    ' : substr($e['start'], 11, 5) . '-' . substr($e['end'], 11, 5);
        printf("%-6s %s  %s  %s%s\n", $e['kind'], $e['date'], $when, $e['title'], $e['location'] ? " @ {$e['location']}" : '');
    }
    exit;
}

$fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $fail;
    echo ($ok ? 'OK    ' : 'FAIL  ') . $name . ($detail !== '' ? "  ($detail)" : '') . "\n";
    $fail += $ok ? 0 : 1;
}

// Planning fictif sur 2 pages, au format de pdftotext -layout récent (poppler 25 : espace en début de ligne).
$text = <<<TXT
Schedule for Jane Doe

Monday 04. January 2027 - Sunday 10. January 2027
 Date                       Schedule

 Monday                     07:45 - 08:00 AM tag (Non-shift)
 04. January 2027           08:00 - 16:30 Airport

 Tuesday                    All day Day Off
 05. January 2027

 Wednesday                  08:00 - 08:15 AM tag (Non-shift)
 06. January 2027           08:15 - 12:00 Airport
                            14:00 - 18:00 Airport

 Page 1/2 - Downloaded on Sunday 03. January 2027.
 © 2027 Peopleware GmbH. All rights reserved.
Schedule for Jane Doe

Monday 04. January 2027 - Sunday 10. January 2027
 Date                       Schedule

 Thursday                   21:45 - 22:00 PM tag (Non-shift)
 07. January 2027           22:00 - 06:00 Airport

 Friday                     05:00 - 09:00 Bank Holiday
 08. January 2027

 Saturday                   09:00 - 12:00 Training
 09. January 2027

 Sunday                     All day Day Off
 10. January 2027

 Page 2/2 - Downloaded on Sunday 03. January 2027.
 © 2027 Peopleware GmbH. All rights reserved.
TXT;

// Attendu : [date, kind, titre, début, fin] (journée entière : début/fin vides)
$expected = [
    ['2027-01-04', 'work', '✈️/08:00-16:30', '2027-01-04T08:00:00', '2027-01-04T16:30:00'], // le tag est ignoré
    ['2027-01-05', 'off', 'Congé', '', ''],                                                 // Day Off
    ['2027-01-06', 'work', '✈️/08:15-18:00', '2027-01-06T08:15:00', '2027-01-06T18:00:00'], // 2 shifts le même jour
    ['2027-01-07', 'work', '✈️/22:00-06:00', '2027-01-07T22:00:00', '2027-01-08T06:00:00'], // nuit : fin le lendemain
    ['2027-01-08', 'off', 'Férié', '', ''],                                                       // Bank Holiday
    ['2027-01-09', 'other', 'Training', '2027-01-09T09:00:00', '2027-01-09T12:00:00'],            // libellé inconnu
    ['2027-01-10', 'off', 'Congé', '', ''],
];

// Même planning au format de l'ancien pdftotext (poppler 4 : pas d'espace en début de ligne).
$layouts = ['pdftotext récent' => $text, 'pdftotext ancien' => preg_replace('/^ /m', '', $text)];
foreach ($layouts as $name => $txt) {
    $res = ScheduleParser::parse($txt, '✈️/{start}-{end}');
    $got = array_map(fn($e) => [$e['date'], $e['kind'], $e['title'], $e['start'] ?? '', $e['end'] ?? ''], $res['events']);
    check("$name : 7 jours lus correctement", $got === $expected, count($got) . ' événements');
    check("$name : en-tête (nom, période)", $res['owner'] === 'Jane Doe' && $res['range'] === ['2027-01-04', '2027-01-10']);
}

$res = ScheduleParser::parse($text);
check('lieu et détail du jour de travail (sans le tag)',
    $res['events'][0]['location'] === 'Airport'
    && $res['events'][0]['details'] === '08:00 - 16:30 Airport');
check('format de titre par défaut', $res['events'][0]['title'] === 'Travail 08:00-16:30', $res['events'][0]['title']);
$custom = ScheduleParser::parse($text, 'Shift {start} → {end} ({start})')['events'][0]['title'];
check('format de titre libre', $custom === 'Shift 08:00 → 16:30 (08:00)', $custom);

$tagOnly = "Schedule for Jane Doe\n\n Date      Schedule\n\n Monday    09:00 - 09:15 MID tag (Non-shift)\n 11. January 2027\n";
check('jour avec seulement un tag = aucun événement', ScheduleParser::parse($tagOnly)['events'] === []);

// Optionnel : vrais plannings (non publiés, voir .gitignore) extraits avec deux versions de pdftotext.
$fixtures = glob(__DIR__ . '/fixtures/*.txt') ?: [];
if (count($fixtures) >= 2) {
    $results = array_map(fn($f) => ScheduleParser::parse(file_get_contents($f)), $fixtures);
    check('fixtures locales : même résultat pour chaque version de pdftotext',
        count(array_unique(array_map('serialize', $results))) === 1 && count($results[0]['events']) > 0,
        count($fixtures) . ' fichiers, ' . count($results[0]['events']) . ' événements');
}

exit($fail ? 1 : 0);
