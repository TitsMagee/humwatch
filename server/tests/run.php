<?php
// Tests for the server code. They need a real, EMPTY database, because they create and
// wipe the tables. Never point this at a live site's database.
//
//   HUMWATCH_TEST_DSN='mysql:host=localhost;dbname=humwatch_test;charset=utf8mb4' \
//   HUMWATCH_TEST_USER=... HUMWATCH_TEST_PASS=... php tests/run.php
declare(strict_types=1);

require dirname(__DIR__) . '/lib/bootstrap.php';
require dirname(__DIR__) . '/lib/review.php';

$dsn = getenv('HUMWATCH_TEST_DSN');
if ($dsn === false || stripos($dsn, 'test') === false) {
    fwrite(STDERR, "Set HUMWATCH_TEST_DSN to a database with 'test' in its name\n");
    exit(2);
}
$db = new PDO($dsn, (string) getenv('HUMWATCH_TEST_USER'), (string) getenv('HUMWATCH_TEST_PASS'), [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);

$failures = 0;
function check(string $name, bool $passed): void
{
    global $failures;
    echo($passed ? 'ok    ' : 'FAIL  ') . $name . "\n";
    $failures += $passed ? 0 : 1;
}

function reset_tables(PDO $db): void
{
    foreach (['events', 'quarters', 'runs', 'minutes', 'mic_periods', 'login_attempts', 'meta'] as $table) {
        $db->exec("DROP TABLE IF EXISTS $table");
    }
    foreach (array_filter(array_map('trim', explode(';', (string) file_get_contents(dirname(__DIR__) . '/schema.sql')))) as $statement) {
        $db->exec($statement);
    }
}

$temp = sys_get_temp_dir() . '/humwatch-test-' . bin2hex(random_bytes(4));
mkdir($temp);
$config = [
    'ingest_secret' => str_repeat('s', 40),
    'review_password_hash' => password_hash('right', PASSWORD_DEFAULT),
    'clips_dir' => $temp . '/clips',
    'clip_retention_days' => 30,
    'public_data_dir' => $temp . '/data',
    'max_gap_minutes' => 5,
    'event_labels' => ['lorry', 'other'],
];

function signed(array $config, string $body, int $now): array
{
    $timestamp = (string) $now;
    return [$timestamp, hash_hmac('sha256', $timestamp . "\n" . hash('sha256', $body), $config['ingest_secret'])];
}

function send(PDO $db, array $config, array $payload, int $now): array
{
    $body = (string) json_encode($payload);
    [$timestamp, $signature] = signed($config, $body, $now);
    return handle_ingest($db, $config, $body, $timestamp, $signature, $now);
}

function minute_row(int $t, string $state = 'on', array $extra = []): array
{
    return $extra + [
        't' => $t, 'mic_period' => 'mic-1', 'n_frames' => 60, 'state' => $state, 'provisional' => false,
        'fault' => null, 'calibrated' => false, 'l90' => 40.0, 'l50' => 41.0, 'leq' => 42.0, 'lmax' => 50.0,
        'wide_l90' => 30.0, 'wide_leq' => 32.0, 'sub_l50' => 20.0, 'excess' => 6.0, 'wind' => false,
        'groups_present' => 3,
        'tones' => [['low' => 66, 'high' => 68, 'hz' => 67.0, 'db' => 30.0, 'excess' => 10.0, 'present' => true]],
    ];
}

$now = 1800000000;
reset_tables($db);

// Signatures
$body = '{"minutes":[]}';
[$timestamp, $signature] = signed($config, $body, $now);
check('valid signature accepted', handle_ingest($db, $config, $body, $timestamp, $signature, $now)[0] === 200);
check('wrong signature refused', handle_ingest($db, $config, $body, $timestamp, str_repeat('0', 64), $now)[0] === 401);
check('changed body refused', handle_ingest($db, $config, $body . ' ', $timestamp, $signature, $now)[0] === 401);
check('old timestamp refused', handle_ingest($db, $config, $body, $timestamp, $signature, $now + 301)[0] === 401);
check('empty secret refuses everything', handle_ingest($db, ['ingest_secret' => ''] + $config, $body, $timestamp, hash_hmac('sha256', $timestamp . "\n" . hash('sha256', $body), ''), $now)[0] === 401);

// Ingest
$result = send($db, $config, ['minutes' => [minute_row($now - 120), minute_row($now - 60)]], $now);
check('minutes stored', $result[1]['minutes'] === 2 && (int) $db->query('SELECT COUNT(*) FROM minutes')->fetchColumn() === 2);
send($db, $config, ['minutes' => [minute_row($now - 120)]], $now);
check('a resent minute is not duplicated', (int) $db->query('SELECT COUNT(*) FROM minutes')->fetchColumn() === 2);
$result = send($db, $config, ['minutes' => [
    minute_row($now - 30, 'hacked'),
    minute_row(5),
    minute_row($now - 40, 'on', ['mic_period' => "x'; DROP TABLE minutes;--"]),
    'not a row',
]], $now);
check('bad rows rejected, not stored', $result[1]['rejected'] === 4 && (int) $db->query('SELECT COUNT(*) FROM minutes')->fetchColumn() === 2);

// Public live file only carries named fields
send($db, $config, ['live' => ['t' => $now, 'state' => 'on', 'fault' => 'below_floor', 'level' => 40.5,
    'mic_period' => 'private-note', 'secret' => 'x', 'tones' => []]], $now);
$live = json_decode((string) file_get_contents($temp . '/data/live.json'), true);
check('live file written', $live['state'] === 'on' && $live['level'] === 40.5 && $live['mic_ok'] === false);
check('live file leaks nothing extra', !isset($live['mic_period']) && !isset($live['secret']) && !isset($live['fault']));
check('live file without hiss figures says so', $live['hiss'] === null && $live['band_hz'] === null);
send($db, $config, ['minutes' => [minute_row($now - 180, 'on', ['hiss_l50' => -62.5, 'pulse_hz' => 4.9, 'pulse_db' => 13.0, 'pulsing' => true])],
    'live' => ['t' => $now, 'state' => 'on', 'tones' => [], 'hiss_l50' => -62.5, 'pulse_hz' => 4.9, 'pulse_db' => 13.0,
    'pulsing' => true, 'band_hz' => [30, 450]]], $now);
$live = json_decode((string) file_get_contents($temp . '/data/live.json'), true);
check('live file carries the hiss and the band', $live['hiss'] === ['pulsing' => true, 'hz' => 4.9, 'db' => 13.0, 'level' => -62.5]
    && $live['band_hz'] === [30, 450]);
$stored = $db->query('SELECT hiss_l50, pulse_hz, pulse_db, pulsing FROM minutes WHERE t = ' . ($now - 180))->fetch();
check('hiss figures stored', abs((float) $stored['pulse_hz'] - 4.9) < 0.01 && (int) $stored['pulsing'] === 1);
$db->exec('DELETE FROM minutes WHERE t = ' . ($now - 180));
check('live file carries the recent minutes', $live['recent'] === [
    ['t' => $now - 120, 'l90' => 40.0, 'on' => 1], ['t' => $now - 60, 'l90' => 40.0, 'on' => 1],
]);
send($db, $config, ['minutes' => [
    minute_row($now - 7200),
    minute_row($now - 50, 'fault', ['fault' => 'below_floor']),
    minute_row($now - 100, 'on', ['mic_period' => 'mic-0']),
], 'live' => ['t' => $now, 'state' => 'on', 'tones' => []]], $now);
$live = json_decode((string) file_get_contents($temp . '/data/live.json'), true);
check('recent minutes skip faults, old minutes and other mics', array_column($live['recent'], 't') === [$now - 120, $now - 60]);

// Run logic
reset_tables($db);
$rows = [];
$start = 1800000000 - 1800000000 % 900;
for ($i = 0; $i < 30; $i++) {
    $rows[] = minute_row($start + $i * 60);                // running 30 minutes
}
for ($i = 33; $i < 40; $i++) {
    $rows[] = minute_row($start + $i * 60);                // short gap: still the same run
}
for ($i = 40; $i < 60; $i++) {
    $rows[] = minute_row($start + $i * 60, 'off', ['provisional' => true, 'l90' => 34.0, 'excess' => 0.0, 'groups_present' => 0]);
}
for ($i = 75; $i < 95; $i++) {
    $rows[] = minute_row($start + $i * 60, 'on', ['l90' => 45.0]);  // after a long gap, louder
}
$later = $start + 95 * 60;
send($db, $config, ['minutes' => $rows], $later);
$history = run_rollup($db, $config, $later);
$runs = $db->query('SELECT state, start_t, end_t, provisional, ended_by FROM runs ORDER BY start_t')->fetchAll();
check('three runs', count($runs) === 3);
check('short gap does not break a run', $runs[0]['state'] === 'on' && (int) $runs[0]['end_t'] === $start + 39 * 60);
check('run ended by off', $runs[0]['ended_by'] === 'off');
check('off run is provisional and ended by a data gap', $runs[1]['state'] === 'off' && (int) $runs[1]['provisional'] === 1 && $runs[1]['ended_by'] === 'data_gap');
check('latest run stays open', end($runs)['ended_by'] === null);
check('history shows the current run', $history['current_run']['state'] === 'on' && $history['current_run']['start_t'] === $start + 75 * 60 && $history['current_run']['after_gap'] === true);
check('longest run found', $history['longest_run']['start_t'] === $start && $history['longest_run']['ended_by'] === 'off');
check('record is the loudest all-on block', $history['record'] !== null && $history['record']['l90'] === 45.0 && $history['record']['tones'] !== []);
check('on-percent counts known minutes', $history['recent']['minutes_off'] === 20 && $history['recent']['minutes_on'] === 57);
check('average excess counts running minutes only', $history['recent']['mean_excess'] === 6.0);
$chart = $history['chart'];
check('chart starts at the first block and steps by 15 minutes', $chart['start'] === $start && $chart['step'] === 900);
check('chart block holds its median level and state', $chart['l90'][0] === 40.0 && $chart['on'][0] === 1);
check('chart shows stopped blocks too', $chart['l90'][3] === 34.0 && $chart['on'][3] === 0);
check('chart leaves gaps empty', $chart['l90'][4] === null && $chart['on'][4] === null);
check('too few stopped minutes fall back to the reference', $chart['background']['day']['from'] === 'reference');

// Rollup again changes nothing, and a later backlog is picked up
run_rollup($db, $config, $later + 300);
check('rollup can repeat safely', count($db->query('SELECT start_t FROM runs')->fetchAll()) === count($runs));
$backlogStart = $start + 90 * 60;
$rows = [];
for ($i = 0; $i < 20; $i++) {
    $rows[] = minute_row($backlogStart + (5 + $i) * 60, 'on', ['l90' => 47.0]);
}
send($db, $config, ['minutes' => $rows], $later + 1500);
$history = run_rollup($db, $config, $later + 3000);
check('backlog after an outage reaches the record', $history['record']['l90'] === 47.0);

// Readings that have stopped: nothing is called current, and the figures stay
$stoppedAt = $start + 114 * 60 + 2 * 86400;
$history = build_history($db, $stoppedAt);
check('an open run is not called current once readings stop', $history['current_run'] === null && $history['monitoring_stopped'] === true);
check('the last run reads as cut off', $history['longest_run']['ended_by'] === 'off' || $history['longest_run']['ended_by'] === 'data_gap');
check('figures are kept after readings stop', $history['recent']['on_percent'] !== null && $history['record'] !== null);
check('wind is reported as checked when logged', $history['record']['wind_checked'] === true);
$open = $db->query("SELECT start_t FROM runs WHERE ended_by IS NULL")->fetchColumn();
check('nothing is stored differently by reading the history', $open !== false);

// A new mic starts afresh
send($db, $config, ['minutes' => [minute_row($later + 3000, 'on', ['mic_period' => 'mic-2', 'l90' => 10.0])]], $later + 3060);
$history = run_rollup($db, $config, $later + 3060);
$ended = $db->query("SELECT ended_by FROM runs WHERE mic_period='mic-1' ORDER BY start_t DESC LIMIT 1")->fetchColumn();
check('new mic ends the old run', $ended === 'new_mic');
check('history moves to the new mic', $history['current_run']['start_t'] === $later + 3000 && $history['current_run']['after_gap'] === true && $history['record'] === null);

check('a mic with a stopped level needs no earlier figures', $history['earlier'] === null);
send($db, $config, ['minutes' => [minute_row($later + 3120, 'unknown', ['mic_period' => 'mic-3', 'excess' => null])]], $later + 3180);
$history = run_rollup($db, $config, $later + 3180);
check('a mic with no stopped level keeps the earlier figures', $history['earlier'] !== null && $history['earlier']['last_t'] === $later + 3000);
check('the earlier figures do not change the current ones', $history['current_run']['start_t'] === $later + 3120 && $history['record'] === null);

// Typical reading: only a minute whose tones account for its level
check('tones that fall short are not a fair example', !tones_explain_level([['db' => 30.0, 'present' => true]], 34.0, 40.0));
check('tones that add up are', tones_explain_level([['db' => 39.0, 'present' => true]], 34.0, 40.0));
check('tones not present are ignored', !tones_explain_level([['db' => 39.0, 'present' => false]], 34.0, 40.0));
check('no typical reading when no minute is a fair example', typical_reading($db, 'mic-1', 0, $later + 5000) === null);
$rows = [];
for ($i = 0; $i < 20; $i++) {
    $rows[] = minute_row($later + 4000 + $i * 60, 'on', ['mic_period' => 'mic-3', 'excess' => 6.0 + ($i % 3) * 0.1,
        'tones' => [['low' => 66, 'high' => 68, 'hz' => 67.0, 'db' => 39.0, 'excess' => 10.0, 'present' => true]]]);
}
send($db, $config, ['minutes' => $rows], $later + 5300);
$typical = typical_reading($db, 'mic-3', 0, $later + 6000);
check('typical reading is near the usual level', $typical !== null && abs($typical['excess'] - $typical['usual_excess']) <= 0.5 && $typical['tones'] !== []);

// Day and night backgrounds
$utc = new DateTimeZone('UTC');
$midnight = $start - $start % 86400;
check('night runs from 23:00 to 07:00', is_night($midnight + 3600, $utc) && is_night($midnight + 23 * 3600, $utc) && !is_night($midnight + 7 * 3600, $utc));
check('day and night follow the local clock', is_night($midnight + 22 * 3600 + 1800, new DateTimeZone('Europe/Berlin')));
$rows = [minute_row($midnight + 12 * 3600 - 60, 'on', ['mic_period' => 'mic-bg', 'l90' => 44.0, 'excess' => 6.0])];
for ($i = 0; $i < 40; $i++) {
    $rows[] = minute_row($midnight + 3600 + $i * 60, 'off', ['mic_period' => 'mic-bg', 'l90' => 30.0, 'excess' => null]);
}
for ($i = 0; $i < 10; $i++) {
    $rows[] = minute_row($midnight + 12 * 3600 + $i * 60, 'off', ['mic_period' => 'mic-bg', 'l90' => 36.0, 'excess' => null]);
}
send($db, $config, ['minutes' => $rows], $later + 6000);
$backgrounds = backgrounds($db, 'mic-bg', $utc);
check('night background comes from logged stops', $backgrounds['night'] === ['db' => 30.0, 'from' => 'stops', 'minutes' => 40]);
check('day background falls back to the stopped reference', $backgrounds['day']['db'] === 38.0 && $backgrounds['day']['from'] === 'reference');
check('no background without stops or a reference', backgrounds($db, 'mic-none', $utc) === ['day' => null, 'night' => null]);

// Clips
$flac ='fLaC' . str_repeat('x', 100);
$event = ['id' => $now . '-wide', 't' => $now, 'kind' => 'wide', 'mic_period' => 'mic-1', 'band_db' => 40.0, 'wide_db' => 50.0, 'has_clip' => true];
[$timestamp, $signature] = signed($config, $flac, $now);
check('clip for an unknown event waits', handle_clip($db, $config, $flac, $timestamp, $signature, $event['id'], $now)[0] === 409);
send($db, $config, ['events' => [$event]], $now);
check('clip saved', handle_clip($db, $config, $flac, $timestamp, $signature, $event['id'], $now)[0] === 200 && is_file($config['clips_dir'] . '/' . $event['id'] . '.flac'));
check('path tricks refused', handle_clip($db, $config, $flac, $timestamp, $signature, '../../evil', $now)[0] === 400);
[$timestamp2, $signature2] = signed($config, 'not flac', $now);
check('non-FLAC refused', handle_clip($db, $config, 'not flac', $timestamp2, $signature2, $event['id'], $now)[0] === 400);
check('old clips deleted', delete_old_clips($db, $config, $now + 31 * 86400) === 1 && !is_file($config['clips_dir'] . '/' . $event['id'] . '.flac'));

// Review
check('wrong password refused', !review_login($db, $config, 'wrong', '1.2.3.4', $now));
for ($i = 0; $i < 5; $i++) {
    review_login($db, $config, 'wrong', '5.6.7.8', $now);
}
check('lockout blocks even the right password', !review_login($db, $config, 'right', '5.6.7.8', $now));
check('event appears for review', count(pending_events($db)) === 1);
check('unknown label refused', !label_event($db, $config, $event['id'], 'nonsense', '', $now));
check('label saved', label_event($db, $config, $event['id'], 'lorry', 'reversing', $now) && pending_events($db) === []);
$tone = ['id' => $now . '-tone', 't' => $now, 'kind' => 'tone', 'mic_period' => 'mic-1', 'band_db' => 40.0, 'wide_db' => 50.0, 'has_clip' => true];
send($db, $config, ['events' => [$tone]], $now);
check('tone clip saved', handle_clip($db, $config, $flac, $timestamp, $signature, $tone['id'], $now)[0] === 200);
check('tone event appears for review', count(pending_events($db)) === 1);

// Re-scoring: a stop the logger missed at the time, found later
reset_tables($db);
function send_rescore(PDO $db, array $config, array $rows, int $now): array
{
    $body = (string) json_encode(['minutes' => $rows]);
    [$timestamp, $signature] = signed($config, $body, $now);
    return handle_rescore($db, $config, $body, $timestamp, $signature, $now);
}
$start = (int) (floor(($now - 86400) / 900) * 900);
$rows = [];
for ($i = 0; $i < 120; $i++) {
    $rows[] = minute_row($start + $i * 60, 'on', $i >= 60 && $i < 100 ? ['l90' => 34.0] : []);
}
send($db, $config, ['minutes' => $rows], $start + 120 * 60);
run_rollup($db, $config, $start + 120 * 60);
check('before re-scoring, one long run', count($db->query('SELECT start_t FROM runs')->fetchAll()) === 1);

$stopped = [];
for ($i = 60; $i < 100; $i++) {
    $stopped[] = ['t' => $start + $i * 60, 'mic_period' => 'mic-1', 'state' => 'off', 'provisional' => true,
        'excess' => 0.0, 'wind' => false, 'groups_present' => 0, 'tones' => []];
}
[$status, $reply] = send_rescore($db, $config, array_merge($stopped, [
    ['t' => $start + 500 * 60, 'mic_period' => 'mic-1', 'state' => 'off'],  // not held
    ['t' => $start, 'mic_period' => 'mic-1', 'state' => 'fault'],           // can't be re-scored into a fault
]), $start + 120 * 60);
check('re-scored minutes accepted', $status === 200 && $reply['minutes'] === 40 && $reply['rejected'] === 2);
$minute = $db->query('SELECT state, provisional, groups_present, excess, leq, tones FROM minutes WHERE t = ' . ($start + 70 * 60))->fetch();
check('re-scoring changes the scoring only', $minute['state'] === 'off' && (int) $minute['provisional'] === 1
    && (int) $minute['groups_present'] === 0 && (float) $minute['excess'] === 0.0 && (float) $minute['leq'] === 42.0 && $minute['tones'] === '[]');
check('re-scoring marks where the rollup must redo', meta_get($db, 'rescore_from') === (string) ($start + 60 * 60));
check('an empty re-score changes nothing', send_rescore($db, $config, [], $start + 120 * 60)[1]['minutes'] === 0
    && meta_get($db, 'rescore_from') === (string) ($start + 60 * 60));
$wrong = ['minutes' => [['t' => $start, 'mic_period' => 'mic-1', 'state' => 'off']]];
check('re-scoring needs a signature', handle_rescore($db, $config, (string) json_encode($wrong), (string) $now, 'bad', $now)[0] === 401);

$history = run_rollup($db, $config, $start + 120 * 60);
$runs = $db->query('SELECT state, start_t, end_t, ended_by FROM runs ORDER BY start_t')->fetchAll();
check('runs rebuilt around the found stop', count($runs) === 3 && $runs[0]['ended_by'] === 'off'
    && $runs[1]['state'] === 'off' && (int) $runs[1]['start_t'] === $start + 60 * 60 && (int) $runs[1]['end_t'] === $start + 99 * 60
    && $runs[1]['ended_by'] === 'on' && $runs[2]['ended_by'] === null);
check('blocks rebuilt too', (int) $db->query('SELECT minutes_on FROM quarters WHERE t = ' . ($start + 60 * 60))->fetchColumn() === 0);
check('chart shows the found stop', $history['chart']['on'][4] === 0 && $history['chart']['on'][3] === 1);
check('the rewind happens once', meta_get($db, 'rescore_from') === '');
run_rollup($db, $config, $start + 125 * 60);
check('rollup after a re-score repeats safely', count($db->query('SELECT start_t FROM runs')->fetchAll()) === 3);

$running = array_map(fn($row) => ['state' => 'on', 'provisional' => false] + $row, $stopped);
send_rescore($db, $config, $running, $start + 130 * 60);
run_rollup($db, $config, $start + 130 * 60);
$runs = $db->query('SELECT state, ended_by FROM runs ORDER BY start_t')->fetchAll();
check('re-scoring back joins the run again', count($runs) === 1 && $runs[0]['state'] === 'on' && $runs[0]['ended_by'] === null);

// A mic fault found out about later
function send_fault(PDO $db, array $config, array $range, int $now): array
{
    $body = (string) json_encode($range);
    [$timestamp, $signature] = signed($config, $body, $now);
    return handle_mark_fault($db, $config, $body, $timestamp, $signature, $now);
}
$later = $start + 130 * 60;
$range = ['mic_period' => 'mic-1', 'from' => $start + 60 * 60, 'until' => $start + 100 * 60];
check('marking a fault needs a signature', handle_mark_fault($db, $config, (string) json_encode($range), (string) $later, 'bad', $later)[0] === 401);
foreach ([['until' => $start], ['until' => $later + 86400], ['from' => '1'], ['mic_period' => 'x y']] as $wrong) {
    check('bad fault range refused: ' . json_encode($wrong), send_fault($db, $config, $wrong + $range, $later)[0] === 400);
}
check('another mic period is left alone', send_fault($db, $config, ['mic_period' => 'mic-2'] + $range, $later)[1]['minutes'] === 0
    && meta_get($db, 'rescore_from') === '');
[$status, $reply] = send_fault($db, $config, $range, $later);
check('fault marked over the range', $status === 200 && $reply['minutes'] === 40
    && (int) $db->query("SELECT COUNT(*) FROM minutes WHERE state = 'fault' AND fault = 'marked'")->fetchColumn() === 40);
$minute = $db->query('SELECT l90, leq, excess, groups_present, tones FROM minutes WHERE t = ' . ($start + 70 * 60))->fetch();
check('a marked minute keeps its level and loses its scoring', (float) $minute['l90'] === 34.0 && (float) $minute['leq'] === 42.0
    && $minute['excess'] === null && $minute['groups_present'] === null && $minute['tones'] === '[]');
check('marking sets where the rollup must redo', meta_get($db, 'rescore_from') === (string) ($start + 60 * 60));
$history = run_rollup($db, $config, $later);
$runs = $db->query('SELECT state, start_t, end_t, ended_by FROM runs ORDER BY start_t')->fetchAll();
check('the fault splits the run', count($runs) === 3 && $runs[0]['state'] === 'on' && $runs[0]['ended_by'] === 'fault'
    && (int) $runs[0]['end_t'] === $start + 59 * 60 && $runs[2]['state'] === 'on' && (int) $runs[2]['start_t'] === $start + 100 * 60);
check('faulty levels leave the chart', $history['chart']['l90'][4] === null && $history['chart']['l90'][3] !== null);
check('marking again changes nothing', send_fault($db, $config, $range, $later)[1]['minutes'] === 0 && meta_get($db, 'rescore_from') === '');
check('re-scoring leaves a marked fault alone', send_rescore($db, $config, $running, $later)[1]['minutes'] === 0);

// Undoing it
function send_unmark(PDO $db, array $config, array $range, int $now): array
{
    $body = (string) json_encode($range);
    [$timestamp, $signature] = signed($config, $body, $now);
    return handle_unmark_fault($db, $config, $body, $timestamp, $signature, $now);
}
$real = $start + 80 * 60;
$db->exec("UPDATE minutes SET fault = 'below_floor' WHERE t = $real");
$db->exec('UPDATE minutes SET l90 = NULL WHERE t = ' . ($real + 60));
check('unmarking needs a signature', handle_unmark_fault($db, $config, (string) json_encode($range), (string) $later, 'bad', $later)[0] === 401);
check('unmarking refuses a bad range', send_unmark($db, $config, ['until' => $start] + $range, $later)[0] === 400);
check('unmarking refuses a very long range', send_unmark($db, $config, ['from' => $later - 40 * 86400] + $range, $later)[0] === 400);
$dry = send_unmark($db, $config, ['dry_run' => true] + $range, $later);
$marked = "SELECT COUNT(*) FROM minutes WHERE fault = 'marked'";
check('a dry run lists the minutes and changes nothing', count($dry[1]['times']) === 38 && (int) $db->query($marked)->fetchColumn() === 39
    && meta_get($db, 'rescore_from') === '');
$undone = send_unmark($db, $config, $range, $later);
check('unmarking gives the same list', $undone[1]['times'] === $dry[1]['times'] && !in_array($real, $undone[1]['times'], true));
$minute = $db->query('SELECT state, fault, l90 FROM minutes WHERE t = ' . ($start + 70 * 60))->fetch();
check('an unmarked minute waits to be scored', $minute['state'] === 'unknown' && $minute['fault'] === null && (float) $minute['l90'] === 34.0);
$minute = $db->query("SELECT state, fault FROM minutes WHERE t = $real")->fetch();
check('a fault the logger caught stays', $minute['state'] === 'fault' && $minute['fault'] === 'below_floor');
check('unmarking sets where the rollup must redo', meta_get($db, 'rescore_from') === (string) ($start + 60 * 60));
run_rollup($db, $config, $later);
check('unmarking again repeats the list and redoes nothing', send_unmark($db, $config, $range, $later)[1]['times'] === $undone[1]['times']
    && meta_get($db, 'rescore_from') === '');

// Mains hum taken out of a level
$fixed = array_map(fn($row) => ['l90' => 31.5, 'mains_cut' => 2.5, 'mains_over' => 4.0] + $row, $running);
check('unmarked minutes can be re-scored', send_rescore($db, $config, $fixed, $later)[1]['minutes'] === 38);
$minute = $db->query('SELECT state, l90, leq, mains_cut, mains_over FROM minutes WHERE t = ' . ($start + 70 * 60))->fetch();
check('a re-score can correct the level', $minute['state'] === 'on' && (float) $minute['l90'] === 31.5 && (float) $minute['leq'] === 42.0
    && (float) $minute['mains_cut'] === 2.5 && (float) $minute['mains_over'] === 4.0);
$history = run_rollup($db, $config, $later);
check('the chart says levels were corrected', $history['chart']['corrected'] === true);
send_rescore($db, $config, array_map(fn($row) => ['l90' => null] + $row, $running), $later);
check('a re-score with no level keeps the one there', (float) $db->query('SELECT l90 FROM minutes WHERE t = ' . ($start + 70 * 60))->fetchColumn() === 31.5);
check('with no correction nothing is claimed', run_rollup($db, $config, $later)['chart']['corrected'] === false);
send($db, $config, ['live' => ['t' => $now, 'state' => 'on', 'tones' => [], 'mains_cut' => 0.6]], $now);
$live = json_decode((string) file_get_contents($temp . '/data/live.json'), true);
check('the live file says it was corrected, not by how much', $live['corrected'] === true && !isset($live['mains_cut']));
send($db, $config, ['live' => ['t' => $now, 'state' => 'on', 'tones' => [], 'mains_cut' => 0.2]], $now);
$live = json_decode((string) file_get_contents($temp . '/data/live.json'), true);
check('a tiny correction goes unmentioned', $live['corrected'] === false);

// Watching the mic
$hum = fn(int $from, int $to, float $over) => array_map(fn($i) => [$i * 60, $over], range($from, $to - 1));
check('steady hum is no warning', hum_spells($hum(0, 200, 1.0)) === []);
check('a short burst is no warning', hum_spells(array_merge($hum(0, 60, 0.0), $hum(60, 66, 9.0), $hum(66, 120, 0.0))) === []);
$spells = hum_spells(array_merge($hum(0, 60, 0.0), $hum(60, 120, 5.0), $hum(120, 180, 0.0)));
check('raised hum is one spell from when it rose', count($spells) === 1 && $spells[0]['start'] === 3600 && !$spells[0]['open']
    && $spells[0]['peak'] === 5.0 && abs($spells[0]['end'] - 7200) <= 600);
$spells = hum_spells(array_merge($hum(0, 60, 3.0), $hum(60, 120, 2.0), $hum(120, 180, 3.0)));
check('hovering near the limit stays one spell', count($spells) === 1 && $spells[0]['open']);
$spells = hum_spells(array_merge($hum(0, 60, 5.0), $hum(600, 660, 5.0)));
check('a long gap splits a spell', count($spells) === 2 && !$spells[0]['open'] && $spells[1]['start'] === 36000);
check('one faulty minute is no dropout', dropout_spells([60, 6000]) === []);
check('dropouts are counted', dropout_spells([60, 120, 6000, 6060, 6180]) === [
    ['start' => 60, 'end' => 120, 'minutes' => 2], ['start' => 6000, 'end' => 6180, 'minutes' => 3],
]);

reset_tables($db);
$mails = [];
$works = true;
$mail = function (string $to, string $subject, string $text) use (&$mails, &$works): bool {
    $mails[] = [$to, $subject, $text];
    return $works;
};
$hums = fn(int $from, int $to, float $over) => array_map(fn($i) => minute_row($now + $i * 60, 'on', ['mains_over' => $over]), range($from, $to - 1));
$emailing = ['alert_email' => 'me@example.org'] + $config;
send($db, $config, ['minutes' => $hums(-90, -30, 0.0)], $now);
check('normal hum sends nothing', send_mic_warnings($db, $emailing, $now - 1800, $mail) === [] && $mails === []);
send($db, $config, ['minutes' => $hums(-30, 0, 5.0)], $now);
check('no address, no email', send_mic_warnings($db, $config, $now, $mail) === [] && $mails === []);
$works = false;
check('a failed email is not counted as sent', send_mic_warnings($db, $emailing, $now, $mail) === [] && count($mails) === 1);
$works = true;
check('raised hum is emailed', send_mic_warnings($db, $emailing, $now, $mail) === ['hum'] && $mails[1][0] === 'me@example.org'
    && str_contains($mails[1][2], '5.0 dB'));
check('and only once', send_mic_warnings($db, $emailing, $now + 300, $mail) === []);
send($db, $config, ['minutes' => $hums(0, 60, 5.0)], $now + 3600);
check('a spell still going is not emailed again', send_mic_warnings($db, $emailing, $now + 8 * 3600, $mail) === []);
$dead = fn(int $from, int $to) => array_map(fn($i) => minute_row($now + $i * 60, 'fault', ['fault' => 'below_floor', 'l90' => -70.0]), range($from, $to - 1));
send($db, $config, ['minutes' => $dead(60, 63)], $now + 3800);
check('a dropout is emailed', send_mic_warnings($db, $emailing, $now + 3800, $mail) === ['dropout'] && str_contains(end($mails)[2], '3 minutes'));
send($db, $config, ['minutes' => $dead(63, 200)], $now + 12000);
check('the same dropout is not emailed again', send_mic_warnings($db, $emailing, $now + 12000, $mail) === []);
$db->exec("UPDATE minutes SET fault = 'marked' WHERE state = 'fault'");
check('faults marked by hand are not dropouts', mic_health($db, $now - 86400)['dropouts'] === []);
reset_tables($db);
send($db, $config, ['minutes' => array_merge($hums(-600, -500, 5.0), $dead(-400, -390))], $now);
check('old minutes sent late stay quiet', send_mic_warnings($db, $emailing, $now, $mail) === []);
$health = mic_health($db, $now - 86400);
check('but the review page lists them', count($health['hum']) === 1 && count($health['dropouts']) === 1 && $health['last'] === 5.0);

echo $failures === 0 ? "All passed\n" : "$failures failed\n";
exit($failures === 0 ? 0 : 1);
