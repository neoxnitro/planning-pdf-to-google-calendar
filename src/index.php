<?php
declare(strict_types=1);
require __DIR__ . '/lib/ScheduleParser.php';
require __DIR__ . '/lib/GoogleCalendar.php';

// Configuration : variables d'environnement (fichier .env via docker-compose)
$calendarId = getenv('CALENDAR_ID') ?: '';
$keyFile    = getenv('GOOGLE_KEY_FILE') ?: '/config/service-account.json';
$timeZone   = getenv('TZ') ?: 'Europe/Brussels';
$password   = getenv('APP_PASSWORD') ?: '';
$prefix     = getenv('TITLE_PREFIX') !== false ? getenv('TITLE_PREFIX') : 'Travail'; // titre : "<prefix> - 08:00 -> 16:30"
date_default_timezone_set($timeZone);

// Protection simple (optionnelle) par mot de passe
if ($password !== '') {
    $u = $_SERVER['PHP_AUTH_USER'] ?? '';
    $p = $_SERVER['PHP_AUTH_PW'] ?? '';
    if (!hash_equals($password, $p)) {
        header('WWW-Authenticate: Basic realm="Planning"');
        http_response_code(401);
        exit('Accès refusé');
    }
}

session_start();
$h = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$error = null;
$result = null;
$parsed = null;
$saEmail = GoogleCalendar::serviceAccountEmail($keyFile);

try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'upload') {
        $f = $_FILES['pdf'] ?? null;
        if (!$f || $f['error'] !== UPLOAD_ERR_OK) {
            throw new RuntimeException('Aucun fichier reçu.');
        }
        if (strtolower(pathinfo($f['name'], PATHINFO_EXTENSION)) !== 'pdf') {
            throw new RuntimeException('Le fichier doit être un PDF.');
        }
        $p = ScheduleParser::parse(ScheduleParser::pdfToText($f['tmp_name']), $prefix);
        if (!$p['events']) {
            throw new RuntimeException("Aucun horaire trouvé dans ce PDF.");
        }
        $parsed = $p;
        $parsed['file'] = $f['name'];
        $_SESSION['parsed'] = $parsed;
    } elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'confirm') {
        $parsed = $_SESSION['parsed'] ?? null;
        if (!$parsed) {
            throw new RuntimeException('Session expirée, renvoie le PDF.');
        }
        $selected = array_map('intval', $_POST['keep'] ?? []);
        $events = array_values(array_intersect_key($parsed['events'], array_flip($selected)));
        if ($calendarId === '') {
            throw new RuntimeException('CALENDAR_ID manquant : renseigne-le dans le fichier .env.');
        }
        set_time_limit(180); // un appel Google par événement
        $cal = new GoogleCalendar($keyFile, $calendarId, $timeZone);
        $result = $cal->sync($events, $parsed['range'][0], $parsed['range'][1]);
        unset($_SESSION['parsed']);
        $parsed = null;
    }
} catch (Throwable $e) {
    $error = $e->getMessage();
}

$embed = 'https://calendar.google.com/calendar/embed?src=' . rawurlencode($calendarId) . '&ctz=' . rawurlencode($timeZone) . '&mode=AGENDA';
$weekdays = ['dim.', 'lun.', 'mar.', 'mer.', 'jeu.', 'ven.', 'sam.'];
?>
<!doctype html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Planning → Google Agenda</title>
<style>
  :root { --bg:#f5f6f8; --card:#fff; --ink:#1d2330; --muted:#6b7280; --accent:#1a73e8; --ok:#137333; --err:#c5221f; --line:#e5e7eb; }
  * { box-sizing: border-box; }
  body { margin:0; font:15px/1.5 system-ui, -apple-system, "Segoe UI", sans-serif; background:var(--bg); color:var(--ink); }
  main { max-width: 860px; margin: 0 auto; padding: 32px 16px 64px; }
  h1 { font-size: 22px; margin: 0 0 4px; }
  p.sub { color: var(--muted); margin: 0 0 24px; }
  .card { background:var(--card); border:1px solid var(--line); border-radius:12px; padding:20px; margin-bottom:20px; }
  .drop { display:block; border:2px dashed #c7ccd6; border-radius:10px; padding:28px; text-align:center; cursor:pointer; color:var(--muted); }
  .drop.over { border-color: var(--accent); background:#eef4fe; }
  .drop strong { color: var(--ink); }
  input[type=file] { display:none; }
  button { background:var(--accent); color:#fff; border:0; border-radius:8px; padding:10px 18px; font-size:15px; cursor:pointer; }
  button:disabled { opacity:.5; cursor:default; }
  .row { display:flex; gap:16px; align-items:center; flex-wrap:wrap; margin-top:16px; }
  label.chk { color: var(--muted); }
  .msg { padding:12px 16px; border-radius:8px; margin-bottom:20px; }
  .msg.err { background:#fce8e6; color:var(--err); }
  .msg.ok { background:#e6f4ea; color:var(--ok); }
  .msg.warn { background:#fef7e0; color:#8a5a00; }
  table { width:100%; border-collapse:collapse; }
  td, th { text-align:left; padding:7px 8px; border-bottom:1px solid var(--line); font-variant-numeric: tabular-nums; }
  th { font-size:13px; color:var(--muted); font-weight:600; }
  tr.off td { color: var(--muted); }
  iframe { width:100%; height:480px; border:0; border-radius:8px; }
  code { background:#f1f3f4; padding:1px 5px; border-radius:4px; font-size:13px; }
</style>
</head>
<body>
<main>
  <h1>Planning PDF → Google Agenda</h1>
  <p class="sub">Envoie le PDF du planning : les horaires sont ajoutés au calendrier dédié. Si tu renvoies un planning plus récent, il remplace l'ancien sur la même période.</p>

  <?php if (!$saEmail): ?>
    <div class="msg warn">Clé Google absente : place le fichier <code>service-account.json</code> dans le dossier <code>config/</code> (voir README).</div>
  <?php endif; ?>
  <?php if ($calendarId === ''): ?>
    <div class="msg warn">Calendrier non configuré : renseigne <code>CALENDAR_ID</code> dans le fichier <code>.env</code> (voir README).</div>
  <?php endif; ?>
  <?php if ($error): ?><div class="msg err"><?= $h($error) ?></div><?php endif; ?>
  <?php if ($result): ?>
    <div class="msg ok">Agenda à jour : <?= $h($result['created']) ?> ajouté(s), <?= $h($result['deleted']) ?> supprimé(s), <?= $h($result['unchanged']) ?> déjà présent(s) et inchangé(s).</div>
    <?php if ($result['failed']): ?>
      <div class="msg warn"><?= $h($result['failed']) ?> ancien(s) événement(s) n'ont pas pu être supprimés (erreur Google passagère) : renvoie le PDF pour terminer.</div>
    <?php endif; ?>
  <?php endif; ?>

  <?php if ($parsed): ?>
    <form method="post" class="card">
      <input type="hidden" name="action" value="confirm">
      <strong><?= $h($parsed['file']) ?></strong>
      <?php if ($parsed['owner']): ?> — <?= $h($parsed['owner']) ?><?php endif; ?><br>
      <span style="color:var(--muted)">Les jours sans travail (Day Off, Bank Holiday) sont décochés : ils ne seront pas ajoutés.</span><br>
      <span style="color:var(--muted)">Période : du <?= $h(date('d/m/Y', strtotime($parsed['range'][0]))) ?> au <?= $h(date('d/m/Y', strtotime($parsed['range'][1]))) ?> · <?= count($parsed['events']) ?> événements</span>
      <table style="margin-top:12px">
        <tr><th></th><th>Date</th><th>Heure</th><th>Événement</th></tr>
        <?php foreach ($parsed['events'] as $i => $e): $ts = strtotime($e['date']); ?>
          <tr class="<?= $e['kind'] === 'off' ? 'off' : '' ?>">
            <td><input type="checkbox" name="keep[]" value="<?= $i ?>" <?= $e['kind'] === 'off' ? '' : 'checked' ?>></td>
            <td><?= $weekdays[(int) date('w', $ts)] ?> <?= date('d/m', $ts) ?></td>
            <td><?= $e['allDay'] ? 'journée' : $h(substr($e['start'], 11, 5) . ' – ' . substr($e['end'], 11, 5)) ?></td>
            <?php $note = $e['location'] ?: ($e['kind'] === 'off' ? $e['details'] : ''); ?>
            <td><?= $h($e['title']) ?><?= $note ? ' <span style="color:var(--muted)">· ' . $h($note) . '</span>' : '' ?></td>
          </tr>
        <?php endforeach; ?>
      </table>
      <div class="row">
        <button type="submit" <?= $saEmail ? '' : 'disabled' ?>>Ajouter au calendrier</button>
        <a href="./">Annuler</a>
      </div>
    </form>
  <?php else: ?>
    <form method="post" enctype="multipart/form-data" class="card" id="up">
      <input type="hidden" name="action" value="upload">
      <label class="drop" id="drop">
        <input type="file" name="pdf" accept="application/pdf,.pdf" id="file">
        <strong>Choisir le PDF</strong> ou le glisser ici
        <div id="fname"></div>
      </label>
      <div class="row">
        <button type="submit" id="go" disabled>Lire le PDF</button>
      </div>
    </form>
  <?php endif; ?>

  <?php if ($calendarId !== ''): ?>
    <div class="card">
      <iframe src="<?= $h($embed) ?>" title="Calendrier"></iframe>
    </div>
  <?php endif; ?>

  <?php if ($saEmail): ?>
    <p class="sub" style="font-size:13px">Compte de service : <code><?= $h($saEmail) ?></code></p>
  <?php endif; ?>
</main>
<script>
  const file = document.getElementById('file'), drop = document.getElementById('drop'), go = document.getElementById('go');
  if (file) {
    const show = () => { document.getElementById('fname').textContent = file.files[0]?.name || ''; go.disabled = !file.files.length; };
    file.addEventListener('change', show);
    ['dragover', 'dragenter'].forEach(t => drop.addEventListener(t, e => { e.preventDefault(); drop.classList.add('over'); }));
    ['dragleave', 'drop'].forEach(t => drop.addEventListener(t, () => drop.classList.remove('over')));
    drop.addEventListener('drop', e => { e.preventDefault(); file.files = e.dataTransfer.files; show(); });
  }
</script>
</body>
</html>
