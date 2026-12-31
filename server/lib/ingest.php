<?php
// Accepts signed data from the logger. Plain functions, so tests can call them directly.

declare(strict_types=1);

const INGEST_MAX_BYTES = 4194304;
const CLIP_MAX_BYTES = 8388608;
const CLOCK_SKEW_SECONDS = 300;
const STATES = ['on', 'off', 'unknown', 'fault'];
const FAULTS = ['no_audio', 'digital_silence', 'below_floor', 'below_baseline', 'clipping'];
const EVENT_KINDS = ['wide', 'band', 'tone'];
// live.json carries this much of the latest minutes, so the page's chart is current
// between rollups. It needs to outlast the rollup's interval with room to spare.
const LIVE_RECENT_SECONDS = 5400;
const UNMARK_MAX_SECONDS = 31 * 86400;
// A smaller correction than this isn't worth telling a reader about
const MAINS_NOTE_DB = 0.5;

function signature_valid(string $secret, string $timestamp, string $signature, string $body, int $now): bool
{
    if ($secret === '' || !ctype_digit($timestamp) || abs($now - (int) $timestamp) > CLOCK_SKEW_SECONDS) {
        return false;
    }
    $expected = hash_hmac('sha256', $timestamp . "\n" . hash('sha256', $body), $secret);
    return hash_equals($expected, $signature);
}

function number_or_null($value): ?float
{
    return (is_int($value) || is_float($value)) && is_finite((float) $value) ? (float) $value : null;
}

function valid_mic_period($value): bool
{
    return is_string($value) && preg_match('/^[A-Za-z0-9._-]{1,64}$/', $value) === 1;
}

function valid_time($value, int $now): bool
{
    // Backlogs can be long after an outage, but not from another decade
    return is_int($value) && $value > $now - 400 * 86400 && $value < $now + CLOCK_SKEW_SECONDS;
}

function clean_tones($tones): array
{
    $clean = [];
    foreach (is_array($tones) ? array_slice($tones, 0, 64) : [] as $tone) {
        if (!is_array($tone) || number_or_null($tone['hz'] ?? null) === null) {
            continue;
        }
        $clean[] = [
            'low' => number_or_null($tone['low'] ?? null),
            'high' => number_or_null($tone['high'] ?? null),
            'hz' => number_or_null($tone['hz']),
            'db' => number_or_null($tone['db'] ?? null),
            'excess' => number_or_null($tone['excess'] ?? null),
            'present' => ($tone['present'] ?? false) === true,
        ];
    }
    return $clean;
}

function store_minute(PDOStatement $insert, array $row, int $now): bool
{
    $fault = $row['fault'] ?? null;
    if (
        !valid_time($row['t'] ?? null, $now)
        || !valid_mic_period($row['mic_period'] ?? null)
        || !in_array($row['state'] ?? null, STATES, true)
        || ($fault !== null && !in_array($fault, FAULTS, true))
    ) {
        return false;
    }
    $groups = $row['groups_present'] ?? null;
    $wind = $row['wind'] ?? null;
    $pulsing = $row['pulsing'] ?? null;
    $insert->execute([
        $row['t'],
        $row['mic_period'],
        min(max((int) ($row['n_frames'] ?? 0), 0), 65535),
        $row['state'],
        ($row['provisional'] ?? false) === true ? 1 : 0,
        $fault,
        ($row['calibrated'] ?? false) === true ? 1 : 0,
        number_or_null($row['l90'] ?? null),
        number_or_null($row['l50'] ?? null),
        number_or_null($row['leq'] ?? null),
        number_or_null($row['lmax'] ?? null),
        number_or_null($row['wide_l90'] ?? null),
        number_or_null($row['wide_leq'] ?? null),
        number_or_null($row['sub_l50'] ?? null),
        number_or_null($row['hiss_l50'] ?? null),
        number_or_null($row['pulse_hz'] ?? null),
        number_or_null($row['pulse_db'] ?? null),
        is_bool($pulsing) ? ($pulsing ? 1 : 0) : null,
        number_or_null($row['excess'] ?? null),
        number_or_null($row['mains_cut'] ?? null),
        number_or_null($row['mains_over'] ?? null),
        $wind === null ? null : ($wind === true ? 1 : 0),
        is_int($groups) && $groups >= 0 && $groups <= 255 ? $groups : null,
        json_encode(clean_tones($row['tones'] ?? [])),
    ]);
    return true;
}

function store_event(PDOStatement $insert, array $event, int $now): bool
{
    if (
        !valid_event_id($event['id'] ?? null)
        || !valid_time($event['t'] ?? null, $now)
        || !in_array($event['kind'] ?? null, EVENT_KINDS, true)
        || !valid_mic_period($event['mic_period'] ?? null)
    ) {
        return false;
    }
    $insert->execute([
        $event['id'],
        $event['t'],
        $event['kind'],
        $event['mic_period'],
        number_or_null($event['band_db'] ?? null),
        number_or_null($event['wide_db'] ?? null),
        ($event['has_clip'] ?? false) === true ? 1 : 0,
    ]);
    return true;
}

function valid_event_id($id): bool
{
    return is_string($id) && preg_match('/^[0-9]{1,12}-(wide|band|tone)$/', $id) === 1;
}

// Returns [status, body]. Repeats are harmless: a batch whose reply was lost is simply sent again.
function handle_ingest(PDO $db, array $config, string $body, string $timestamp, string $signature, int $now): array
{
    if (strlen($body) > INGEST_MAX_BYTES) {
        return [413, ['error' => 'too large']];
    }
    if (!signature_valid($config['ingest_secret'], $timestamp, $signature, $body, $now)) {
        return [401, ['error' => 'bad signature']];
    }
    $data = json_decode($body, true);
    if (!is_array($data)) {
        return [400, ['error' => 'bad json']];
    }

    $minutes = is_array($data['minutes'] ?? null) ? $data['minutes'] : [];
    $events = is_array($data['events'] ?? null) ? $data['events'] : [];
    $rejected = 0;

    $db->beginTransaction();
    try {
        $insertMinute = $db->prepare(
            'INSERT INTO minutes (t, mic_period, n_frames, state, provisional, fault, calibrated,
                l90, l50, leq, lmax, wide_l90, wide_leq, sub_l50, hiss_l50, pulse_hz, pulse_db, pulsing,
                excess, mains_cut, mains_over, wind, groups_present, tones)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE mic_period=VALUES(mic_period), n_frames=VALUES(n_frames),
                state=VALUES(state), provisional=VALUES(provisional), fault=VALUES(fault),
                calibrated=VALUES(calibrated), l90=VALUES(l90), l50=VALUES(l50), leq=VALUES(leq),
                lmax=VALUES(lmax), wide_l90=VALUES(wide_l90), wide_leq=VALUES(wide_leq),
                sub_l50=VALUES(sub_l50), hiss_l50=VALUES(hiss_l50), pulse_hz=VALUES(pulse_hz),
                pulse_db=VALUES(pulse_db), pulsing=VALUES(pulsing), excess=VALUES(excess),
                mains_cut=VALUES(mains_cut), mains_over=VALUES(mains_over), wind=VALUES(wind),
                groups_present=VALUES(groups_present), tones=VALUES(tones)'
        );
        $insertEvent = $db->prepare(
            'INSERT INTO events (id, t, kind, mic_period, band_db, wide_db, has_clip)
             VALUES (?,?,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE has_clip=VALUES(has_clip)'
        );
        $period = $db->prepare(
            'INSERT INTO mic_periods (id, first_t, last_t, calibrated) VALUES (?,?,?,?)
             ON DUPLICATE KEY UPDATE first_t=LEAST(first_t, VALUES(first_t)),
                last_t=GREATEST(last_t, VALUES(last_t)), calibrated=VALUES(calibrated)'
        );
        foreach ($minutes as $row) {
            if (!is_array($row) || !store_minute($insertMinute, $row, $now)) {
                $rejected++;
                continue;
            }
            $period->execute([
                $row['mic_period'], $row['t'], $row['t'], ($row['calibrated'] ?? false) === true ? 1 : 0,
            ]);
        }
        foreach ($events as $event) {
            if (!is_array($event) || !store_event($insertEvent, $event, $now)) {
                $rejected++;
            }
        }
        $db->commit();
    } catch (Throwable $error) {
        $db->rollBack();
        throw $error;
    }

    $live = $data['live'] ?? null;
    if (is_array($live) && valid_time($live['t'] ?? null, $now)) {
        $public = clean_live($live, $now);
        $public['recent'] = recent_minutes($db, (int) $live['t']);
        write_public_json($config['public_data_dir'], 'live.json', $public);
    }
    return [200, ['ok' => true, 'minutes' => count($minutes) - $rejected, 'rejected' => $rejected]];
}

// Tells the next rollup to rebuild from a minute whose scoring changed. Call inside a transaction.
function redo_rollup_from(PDO $db, int $earliest): void
{
    $pending = $db->query("SELECT v FROM meta WHERE k = 'rescore_from' FOR UPDATE")->fetchColumn();
    $from = $pending === false || $pending === '' ? $earliest : min((int) $pending, $earliest);
    $db->prepare("INSERT INTO meta (k, v) VALUES ('rescore_from', ?) ON DUPLICATE KEY UPDATE v = VALUES(v)")
        ->execute([(string) $from]);
}

// Minutes judged again on the logger with newer settings. Their scoring changes, and their
// L90 if mains hum is being taken out of it; the other levels stay as they were sent.
// Minutes the server doesn't hold, and faults, are left alone. The next rollup rebuilds runs
// and blocks from the earliest one.
function handle_rescore(PDO $db, array $config, string $body, string $timestamp, string $signature, int $now): array
{
    if (strlen($body) > INGEST_MAX_BYTES) {
        return [413, ['error' => 'too large']];
    }
    if (!signature_valid($config['ingest_secret'], $timestamp, $signature, $body, $now)) {
        return [401, ['error' => 'bad signature']];
    }
    $data = json_decode($body, true);
    if (!is_array($data) || !is_array($data['minutes'] ?? null)) {
        return [400, ['error' => 'bad json']];
    }

    $update = $db->prepare(
        "UPDATE minutes SET state = ?, provisional = ?, excess = ?, l90 = COALESCE(?, l90), mains_cut = ?, mains_over = ?,
            wind = ?, groups_present = ?, tones = ?
         WHERE t = ? AND mic_period = ? AND state <> 'fault'"
    );
    $find = $db->prepare("SELECT 1 FROM minutes WHERE t = ? AND mic_period = ? AND state <> 'fault'");
    $rejected = 0;
    $updated = 0;
    $earliest = null;
    $db->beginTransaction();
    try {
        foreach ($data['minutes'] as $row) {
            $groups = is_array($row) ? ($row['groups_present'] ?? null) : null;
            $wind = is_array($row) ? ($row['wind'] ?? null) : null;
            if (
                !is_array($row)
                || !valid_time($row['t'] ?? null, $now)
                || !valid_mic_period($row['mic_period'] ?? null)
                || !in_array($row['state'] ?? null, ['on', 'off', 'unknown'], true)
                || ($groups !== null && !(is_int($groups) && $groups >= 0 && $groups <= 255))
                || ($wind !== null && !is_bool($wind))
            ) {
                $rejected++;
                continue;
            }
            $find->execute([$row['t'], $row['mic_period']]);
            if ($find->fetchColumn() === false) {
                $rejected++;
                continue;
            }
            $update->execute([
                $row['state'],
                ($row['provisional'] ?? false) === true ? 1 : 0,
                number_or_null($row['excess'] ?? null),
                number_or_null($row['l90'] ?? null),
                number_or_null($row['mains_cut'] ?? null),
                number_or_null($row['mains_over'] ?? null),
                $wind === null ? null : ($wind ? 1 : 0),
                $groups,
                json_encode(clean_tones($row['tones'] ?? [])),
                $row['t'],
                $row['mic_period'],
            ]);
            $updated++;
            $earliest = $earliest === null ? $row['t'] : min($earliest, $row['t']);
        }
        if ($earliest !== null) {
            redo_rollup_from($db, $earliest);
        }
        $db->commit();
    } catch (Throwable $error) {
        $db->rollBack();
        throw $error;
    }
    return [200, ['ok' => true, 'minutes' => $updated, 'rejected' => $rejected]];
}

// Checks a signed request about a range of minutes. Returns [error reply or null, the request].
function fault_request(array $config, string $body, string $timestamp, string $signature, int $now): array
{
    if (strlen($body) > INGEST_MAX_BYTES) {
        return [[413, ['error' => 'too large']], []];
    }
    if (!signature_valid($config['ingest_secret'], $timestamp, $signature, $body, $now)) {
        return [[401, ['error' => 'bad signature']], []];
    }
    $data = json_decode($body, true);
    $from = is_array($data) ? ($data['from'] ?? null) : null;
    $until = is_array($data) ? ($data['until'] ?? null) : null;
    if (
        !is_array($data)
        || !valid_mic_period($data['mic_period'] ?? null)
        || !valid_time($from, $now)
        || !valid_time($until, $now)
        || $from >= $until
    ) {
        return [[400, ['error' => 'bad range']], []];
    }
    return [null, $data];
}

// A mic fault someone found out about afterwards. The minutes from 'from' up to 'until' become
// faults, which the chart and records leave out and re-scoring won't touch. Levels are kept.
function handle_mark_fault(PDO $db, array $config, string $body, string $timestamp, string $signature, int $now): array
{
    [$refused, $data] = fault_request($config, $body, $timestamp, $signature, $now);
    if ($refused !== null) {
        return $refused;
    }

    $where = "mic_period = ? AND t >= ? AND t < ? AND state <> 'fault'";
    $range = [$data['mic_period'], $data['from'], $data['until']];
    $db->beginTransaction();
    try {
        $first = $db->prepare("SELECT MIN(t) FROM minutes WHERE $where");
        $first->execute($range);
        $earliest = $first->fetchColumn();
        $update = $db->prepare(
            "UPDATE minutes SET state = 'fault', fault = 'marked', provisional = 0, excess = NULL, wind = NULL,
                groups_present = NULL, tones = '[]' WHERE $where"
        );
        $update->execute($range);
        if ($earliest !== null && $earliest !== false) {
            redo_rollup_from($db, (int) $earliest);
        }
        $db->commit();
    } catch (Throwable $error) {
        $db->rollBack();
        throw $error;
    }
    return [200, ['ok' => true, 'minutes' => $update->rowCount()]];
}

// Undoes a fault marked by hand. Faults the logger caught itself stay. The minutes read
// 'unknown' until the logger re-scores them. The reply lists every minute in the range that
// is a reading and not a fault, so the logger can match it even if it missed an earlier reply.
function handle_unmark_fault(PDO $db, array $config, string $body, string $timestamp, string $signature, int $now): array
{
    [$refused, $data] = fault_request($config, $body, $timestamp, $signature, $now);
    if ($refused !== null) {
        return $refused;
    }
    if ($data['until'] - $data['from'] > UNMARK_MAX_SECONDS) {
        return [400, ['error' => 'range too long']];
    }
    $where = 'mic_period = ? AND t >= ? AND t < ? AND l90 IS NOT NULL';
    $range = [$data['mic_period'], $data['from'], $data['until']];
    $readable = $db->prepare("SELECT t FROM minutes WHERE $where AND (state <> 'fault' OR fault = 'marked') ORDER BY t");
    $readable->execute($range);
    $times = array_map('intval', $readable->fetchAll(PDO::FETCH_COLUMN));
    if (($data['dry_run'] ?? false) === true) {
        return [200, ['ok' => true, 'times' => $times]];
    }

    $db->beginTransaction();
    try {
        $first = $db->prepare("SELECT MIN(t) FROM minutes WHERE $where AND fault = 'marked'");
        $first->execute($range);
        $earliest = $first->fetchColumn();
        $db->prepare("UPDATE minutes SET state = 'unknown', fault = NULL WHERE $where AND fault = 'marked'")->execute($range);
        if ($earliest !== null && $earliest !== false) {
            redo_rollup_from($db, (int) $earliest);
        }
        $db->commit();
    } catch (Throwable $error) {
        $db->rollBack();
        throw $error;
    }
    return [200, ['ok' => true, 'times' => $times]];
}

// Only named fields ever reach the public file.
function clean_live(array $live, int $now): array
{
    $state = in_array($live['state'] ?? null, STATES, true) ? $live['state'] : 'unknown';
    $fault = $live['fault'] ?? null;
    return [
        't' => $live['t'],
        'received_at' => $now,
        'state' => $state,
        'provisional' => ($live['provisional'] ?? false) === true,
        'mic_ok' => $fault === null,
        'calibrated' => ($live['calibrated'] ?? false) === true,
        'level' => number_or_null($live['level'] ?? null),
        'l90' => number_or_null($live['l90'] ?? null),
        'excess' => number_or_null($live['excess'] ?? null),
        // Whether mains hum on the mic's lead was taken out of these levels
        'corrected' => (number_or_null($live['mains_cut'] ?? null) ?? 0.0) >= MAINS_NOTE_DB,
        'tones' => clean_tones($live['tones'] ?? []),
        'hiss' => clean_hiss($live),
        'band_hz' => clean_band($live['band_hz'] ?? null),
    ];
}

// The rhythmic hiss, when the logger measured one
function clean_hiss(array $live): ?array
{
    $hz = number_or_null($live['pulse_hz'] ?? null);
    $db = number_or_null($live['pulse_db'] ?? null);
    if ($hz === null || $db === null || !is_bool($live['pulsing'] ?? null)) {
        return null;
    }
    return ['pulsing' => $live['pulsing'], 'hz' => $hz, 'db' => $db, 'level' => number_or_null($live['hiss_l50'] ?? null)];
}

function clean_band($band): ?array
{
    if (!is_array($band) || count($band) !== 2) {
        return null;
    }
    [$low, $high] = [number_or_null($band[0] ?? null), number_or_null($band[1] ?? null)];
    return $low !== null && $high !== null && 0 < $low && $low < $high && $high <= 24000 ? [$low, $high] : null;
}

// The latest mic period's minutes up to $until, without faults: the same minutes the chart uses
function recent_minutes(PDO $db, int $until): array
{
    $latest = $db->prepare('SELECT mic_period FROM minutes WHERE t <= ? ORDER BY t DESC LIMIT 1');
    $latest->execute([$until]);
    $period = $latest->fetchColumn();
    if ($period === false) {
        return [];
    }
    $query = $db->prepare(
        "SELECT t, state, l90 FROM minutes
         WHERE mic_period = ? AND t > ? AND t <= ? AND state <> 'fault' AND l90 IS NOT NULL ORDER BY t"
    );
    $query->execute([$period, $until - LIVE_RECENT_SECONDS, $until]);
    return array_map(fn($row) => [
        't' => (int) $row['t'],
        'l90' => round((float) $row['l90'], 1),
        'on' => $row['state'] === 'on' ? 1 : 0,
    ], $query->fetchAll());
}

function handle_clip(PDO $db, array $config, string $body, string $timestamp, string $signature, string $eventId, int $now): array
{
    if (strlen($body) > CLIP_MAX_BYTES) {
        return [413, ['error' => 'too large']];
    }
    if (!signature_valid($config['ingest_secret'], $timestamp, $signature, $body, $now)) {
        return [401, ['error' => 'bad signature']];
    }
    if (!valid_event_id($eventId) || substr($body, 0, 4) !== 'fLaC') {
        return [400, ['error' => 'bad clip']];
    }
    $find = $db->prepare('SELECT id FROM events WHERE id = ?');
    $find->execute([$eventId]);
    if ($find->fetch() === false) {
        return [409, ['error' => 'unknown event']];
    }
    $dir = $config['clips_dir'];
    if (!is_dir($dir)) {
        mkdir($dir, 0700, true);
    }
    $name = $eventId . '.flac';
    if (file_put_contents($dir . '/' . $name, $body, LOCK_EX) === false) {
        return [500, ['error' => 'could not save']];
    }
    $db->prepare('UPDATE events SET clip_file = ?, has_clip = 1 WHERE id = ?')->execute([$name, $eventId]);
    return [200, ['ok' => true]];
}
