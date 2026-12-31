<?php
// Watches the microphone itself: mains hum getting in through its lead, and dropouts.
// Both point to a bad or wet connection. Private: shown on the review page and emailed.

declare(strict_types=1);

const MIC_ALERT_DB = 2.5;
// Hum is judged by the median of this many minutes, so a passing blip is no warning
const MIC_HUM_MINUTES = 15;
const MIC_HUM_MIN_READINGS = 8;
// A warning ends this far below the level that starts one, so it doesn't flicker
const MIC_CLEAR_DB = 1.0;
const MIC_DROPOUT_MINUTES = 2;
const MIC_GAP_SECONDS = 3600;
const MIC_LOOKBACK_SECONDS = 172800;
const MIC_EMAIL_EVERY_SECONDS = 21600;

// Spells of raised hum from [time, dB above normal] pairs in time order.
// Each is [start, end, peak, open]; open means it hadn't ended by the last reading.
function hum_spells(iterable $readings, float $alertDb = MIC_ALERT_DB): array
{
    $spells = [];
    $spell = null;
    $window = [];
    foreach ($readings as [$t, $over]) {
        $t = (int) $t;
        if ($spell !== null && $t - $spell['end'] > MIC_GAP_SECONDS) {
            $spells[] = ['open' => false] + $spell;
            $spell = null;
        }
        $window[] = [$t, (float) $over];
        while ($window[0][0] <= $t - MIC_HUM_MINUTES * 60) {
            array_shift($window);
        }
        if (count($window) < MIC_HUM_MIN_READINGS) {
            continue;
        }
        $level = (float) median_of(array_column($window, 1));
        if ($spell === null && $level >= $alertDb) {
            // The median only crosses once half the window has: go back to where it rose
            $first = current(array_filter($window, fn($reading) => $reading[1] >= $alertDb));
            $spell = ['start' => $first[0], 'end' => $t, 'peak' => $level, 'open' => true];
        } elseif ($spell !== null && $level < $alertDb - MIC_CLEAR_DB) {
            $spells[] = ['open' => false] + $spell;
            $spell = null;
        } elseif ($spell !== null) {
            $spell['end'] = $t;
            $spell['peak'] = max($spell['peak'], $level);
        }
    }
    if ($spell !== null) {
        $spells[] = $spell;
    }
    return $spells;
}

// Runs of faulty minutes, from their times in order. A single one can be a glitch.
function dropout_spells(array $times): array
{
    $spells = [];
    foreach ($times as $t) {
        $last = count($spells) - 1;
        if ($last >= 0 && $t - $spells[$last]['end'] <= 180) {
            $spells[$last]['end'] = $t;
            $spells[$last]['minutes']++;
        } else {
            $spells[] = ['start' => $t, 'end' => $t, 'minutes' => 1];
        }
    }
    return array_values(array_filter($spells, fn($spell) => $spell['minutes'] >= MIC_DROPOUT_MINUTES));
}

// ['last' => latest dB above normal or null, 'last_t', 'hum' => spells, 'dropouts' => spells], oldest first
function mic_health(PDO $db, int $since, float $alertDb = MIC_ALERT_DB): array
{
    $query = $db->prepare('SELECT t, mains_over FROM minutes WHERE t >= ? AND mains_over IS NOT NULL ORDER BY t');
    $query->execute([$since]);
    $last = [null, null];
    $readings = (function () use ($query, &$last) {
        while ($row = $query->fetch(PDO::FETCH_NUM)) {
            $last = $row;
            yield $row;
        }
    })();
    $hum = hum_spells($readings, $alertDb);
    // Faults a person marked afterwards aren't dropouts the mic had
    $faults = $db->prepare(
        "SELECT t FROM minutes WHERE t >= ? AND state = 'fault' AND fault IS NOT NULL AND fault <> 'marked' ORDER BY t"
    );
    $faults->execute([$since]);
    return [
        'last' => $last[1] === null ? null : (float) $last[1],
        'last_t' => $last[0] === null ? null : (int) $last[0],
        'hum' => $hum,
        'dropouts' => dropout_spells(array_map('intval', $faults->fetchAll(PDO::FETCH_COLUMN))),
    ];
}

function mic_alert_db(array $config): float
{
    return (float) ($config['mic_alert_db'] ?? MIC_ALERT_DB);
}

// Emails a warning when a spell of hum starts or the mic drops out, at most one of each
// every few hours. Only for what is happening now: old minutes sent again stay quiet.
function send_mic_warnings(PDO $db, array $config, int $now, ?callable $mail = null): array
{
    $to = (string) ($config['alert_email'] ?? '');
    if ($to === '') {
        return [];
    }
    $mail ??= fn(string $to, string $subject, string $text): bool => mail($to, $subject, $text);
    $zone = site_zone((string) ($config['timezone'] ?? 'UTC'));
    $clock = fn(int $t): string => (new DateTimeImmutable('@' . $t))->setTimezone($zone)->format('D j M, H:i');
    $health = mic_health($db, $now - MIC_LOOKBACK_SECONDS, mic_alert_db($config));
    $sent = [];

    $send = function (string $kind, string $subject, string $text) use ($db, $now, $mail, $to, &$sent): bool {
        if ($now - (int) meta_get($db, "mic_mail_$kind", '0') < MIC_EMAIL_EVERY_SECONDS) {
            return false;
        }
        if (!$mail($to, $subject, $text . "\n\nWater in an outdoor connection is one possible cause. The review page has the history.\n")) {
            error_log("humwatch: could not send the $kind warning");
            return false;
        }
        meta_set($db, "mic_mail_$kind", (string) $now);
        $sent[] = $kind;
        return true;
    };

    $spell = end($health['hum']);
    $open = $spell !== false && $spell['open'] && $now - $spell['end'] <= MIC_GAP_SECONDS;
    if (!$open) {
        meta_set($db, 'mic_hum_warned', '');
    } elseif (meta_get($db, 'mic_hum_warned') === '' && $send(
        'hum',
        'HumWatch: electrical hum on the microphone',
        sprintf("Mains hum on the microphone's signal has been above normal since %s, by up to %.1f dB.", $clock($spell['start']), $spell['peak'])
    )) {
        meta_set($db, 'mic_hum_warned', '1');
    }

    // Everything up to 'seen' has had its chance of a warning, so a long dropout warns once
    $dropout = end($health['dropouts']);
    if ($dropout !== false && $dropout['end'] > (int) meta_get($db, 'mic_drop_seen', '0')) {
        $new = $dropout['start'] > (int) meta_get($db, 'mic_drop_seen', '0') && $now - $dropout['end'] <= MIC_GAP_SECONDS;
        $due = $now - (int) meta_get($db, 'mic_mail_dropout', '0') >= MIC_EMAIL_EVERY_SECONDS;
        $done = !$new || !$due || $send(
            'dropout',
            'HumWatch: the microphone dropped out',
            sprintf('The microphone stopped giving usable readings at %s, for %d minutes so far.', $clock($dropout['start']), $dropout['minutes'])
        );
        if ($done) {
            meta_set($db, 'mic_drop_seen', (string) $dropout['end']);
        }
    }
    return $sent;
}
