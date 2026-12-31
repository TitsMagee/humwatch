# Design

How HumWatch works and why. Written for people changing the code or adapting it to another site.

## Overview

```
Mic -> Pi: analyse -> minute summaries -> local SQLite queue
                                               |  signed HTTPS, outbound only
                                               v
Web hosting: PHP API -> MySQL -> cron rollup -> live.json, history.json -> public pages
                         |
                         +-> private review page (login) -> clips, stored outside the web root
```

- **The Pi only calls out.** No ports are opened at home, and it never holds database credentials. A signed request can add rows, and nothing else.
- **Visitors read static JSON files.** Traffic doesn't touch the database, so cheap hosting can cope.
- **Raw audio is never public.**

## Measurement

Audio runs at 48 kHz through a 2 s Hann FFT once a second, giving 0.5 Hz resolution. Levels are dB re full scale, where a full-scale sine reads 0 dB, plus `spl_offset_db` if that has been measured. A mic's calibration file corrects its frequency response.

Per minute, the logger keeps:

| Figure | Use |
|---|---|
| Hum-band L90, L50, Leq, Lmax | L90 ignores passing sounds, so it best reflects the hum |
| Wide-band L90 and Leq | Sounds outside the hum |
| Sub-band L50 | Experimental wind flag |
| Hiss-band L50, and the pulse in its loudness: rate and height | A rhythmic hiss, such as a sieve, that no tone shows |
| Each tone group's peak, excess and frequency | Fingerprint |
| Median spectrum (kept only on the Pi) | Learning and re-analysis |

Figures are unweighted. A-weighting would discount the low frequencies this project exists to measure.

The hum band defaults to 30-450 Hz, wide enough for the tones up to about 450 Hz found at the development site. It was 30-260 Hz before. A band change makes levels incomparable, so it needs a new mic period and baseline, and a baseline from another band is refused.

### The rhythmic hiss

Some sources add a broadband hiss that swells and fades at a steady rate. At the development site a sifting sound pulses about 4.9 times a second, carried between about 3 and 16 kHz, where each pulse swells the hiss by 15-25%. It has no tone to fingerprint, so its rhythm is measured instead. Each analysis window is filtered to `hiss.band_hz` (3-12 kHz), its envelope taken at 200 Hz, and the envelope's spectrum kept from 1 to 20 Hz, relative to the envelope's mean so the figure doesn't depend on loudness. Per minute, the median of those spectra gives the strongest pulse within `hiss.pulse_hz` (3-8 Hz), placed between bins with a parabola, and its height above the median from 1 to 20 Hz. It counts as pulsing at `pulse_db` (6 dB) or more. On a 29 second phone recording of the mill this read 4.9 Hz at 13 dB, and plain noise reads about 1 dB.

The pulse is logged and published, but it isn't yet part of deciding ON or OFF: it hasn't been checked across a stop, or against other rhythmic sounds such as rain on the housing.

## Is the source running?

**A tone is present** in a minute when its group's peak in the median spectrum is at least `excess_db` above the stopped baseline and at least `prominence_db` above neighbouring frequencies. Both are needed: excess alone fires when everything gets louder, and prominence alone fired on a dead mic.

**Another source can share tones.** At the development site, church bells made two of the mill's tones and switched the detector to ON during a stop. `fingerprint.interference` lists such sources by marker tones the monitored source doesn't make. When enough markers stand out in a minute, the shared tone groups don't count as present in it, and the other groups still do. A shared tone with no markers beside it still counts.

**A minute counts** when at least `min_groups` tone groups are present. Individual tones drift over weeks, so the rule relies on the set rather than any one tone.

**The state** comes from the trailing `window_minutes`:

- ON when at least `on_fraction` of minutes count
- OFF when at most `off_fraction` count, and the level is also `off_level_drop_db` under its median over the last `reference_days`
- Otherwise it holds its last state
- UNKNOWN with too little data, no baseline, or just after a fault

Level alone doesn't work. At the development site, a low-load night was only about 1.5 dB above a stop, while the tone counts differed clearly (about 3 groups against about 0).

### Evidence so far

Tested at one site on about 49 days of outdoor data, using a previous mic and pipeline:

| Measure | Result |
|---|---|
| Confirmed stop minutes wrongly showing ON | 8.1% |
| Clearly running minutes showing OFF | 0.11% |
| Typical delay in spotting a change | 7-21 minutes |

**These figures don't fully carry over.** They come from replaying this detector over tone presence logged by the old pipeline, which used a different mic and a fixed 14 dB threshold. Other limits:

- Only five confirmed stops, and two of those were found by the detector itself
- The new per-minute tone measure, and its `excess_db` and `prominence_db` defaults, have not been tested against a real stop
- It has not been tried at any other site, or on any other type of source

So every OFF is marked `provisional` until `detector.validated` is set by someone who has checked it against stops they witnessed themselves.

### Sites with no recorded stop

`interim-baseline` estimates a baseline with the source running: for each frequency, the floor either side of it (about 40 Hz wide), at its 10th percentile across the minutes used. A tone must then stand clear of that floor, so `excess` and `prominence` measure nearly the same thing. This is the baseline-free test that fired on a dead mic, so it is weaker than a real baseline. It is limited in these ways:

- ON and OFF are always `provisional`, and the page says so
- `excess` is published as null, because there is no stopped level to compare with
- The below-baseline fault allows an extra 10 dB, as a real stop sits under the running level this baseline holds. A dead mic should still fall below that
- It has not been tested against a real stop

`find-stops` looks for candidates in the saved spectra: at most one tone group standing out for 20 minutes or more, with the level at least 3 dB below the two hours either side. A stretch with no level drop is `weak`, and a drop of 20 dB or more is `check_mic`. Run over the five weeks of archived readings from the development site, which were scored by an older tone measure, it marked six stretches `likely`: both confirmed stops, two more suspected stops, and two mornings when clips showed the source still running. So a person has to judge each one before it becomes a baseline.

## Mic faults

A dead mic and a stopped source look alike: no tones, low level. At the development site, a rain-damaged mic read about 28 dB below a real stop. So every minute is checked for no audio, digital silence, clipping, a level under `health.floor_db`, or a level far below the stopped baseline. Faulty minutes report `fault`, are never counted as OFF, and clear the detector's memory of the source being off.

## Mains hum

Pickup on the mic's lead is electrical, at exact multiples of the mains frequency. For each multiple in the band, the power within 1.5 Hz is counted as hum, less what the sound 2 to 6 Hz either side would put there. Two levels come from that:

- **The published level** has only the hum above `mains.normal_db` taken off, so it stays on the same scale as the baseline and older readings. It is never raised, and never cut below normal hum
- **The detector's level** is everything except the hum bins, from the minute's median spectrum. A stop drops this much further, so it uses its own `mains.off_level_drop_db`

The Pi stores the level as measured and works corrections out from the saved spectra, so they can be redone. The server stores the corrected `l90` with `mains_cut` (how much was taken off) and `mains_over` (how far the hum stood above normal). `l50`, `leq` and `lmax` are never corrected.

Checked at the development site on December 2026's readings. At one 5 dB jump in hum, the level changed by 4.3 dB before correction and 0.1 dB after; at others up to about 1 dB was left. With `off_level_drop_db` at 4, all four confirmed stops were caught at least as well as before, with 7 more OFF minutes outside them. At 2 there were about an hour more.

`lib/mic.php` warns when the 15-minute median of `mains_over` reaches `mic_alert_db`, or when the mic gives no usable reading for 2 minutes. Raised hum doesn't prove a wet connection: a nearby appliance or cable can cause it too.

## Mic periods

Changing the mic, its position, housing or gain makes old levels incomparable. Each row records its `mic_period`, a baseline only applies to the period it came from, and public records only compare within the current period.

## Reliability

- **SQLite in WAL mode**, because appended CSVs were corrupted by power cuts in the earlier system.
- **Uploads resend until acknowledged.** The server treats repeats as updates.
- **Devices are found by name**, because USB card numbers change between boots. If audio stops, the logger reopens the device and reports `no_audio` meanwhile.
- **Nothing is logged before NTP sync.** A Pi has no battery clock and boots with a stale time.

## Server

| Part | Job |
|---|---|
| `api/ingest.php` | Checks the signature, stores minutes and events, writes `live.json` (with the last 90 minutes' L90 and state) |
| `api/clip.php` | Stores a FLAC clip outside the web root |
| `cron/rollup.php` | Builds runs and 15-minute blocks, writes `history.json` (with the week's chart series and day and night backgrounds), deletes old clips |
| `review/` | Password-protected page to listen to and label events |

Signatures are HMAC-SHA256 over the timestamp and the body's hash, and requests over 5 minutes old are refused.

**Runs** are unbroken stretches of one state. Gaps up to `max_gap_minutes` are ignored. `ended_by` records what ended each run, so a run cut short by a monitoring gap (`data_gap`) or a mic change (`new_mic`) isn't presented as the source stopping.

**The record** is the loudest clock-aligned 15-minute block in the current mic period, measured by the median of its one-minute L90s. It needs at least 12 logged minutes, all ON, with no wind flag.

## Public pages

`public/index.html` is a static page that reads `data/live.json`, `data/history.json` and `site.json`. It has no cookies, analytics or third-party requests. Add `?demo=on`, `off`, `unknown`, `fault`, `stale`, `none` or `bare` (no background yet) to preview each state with sample data, which is always bannered.

**The live readout** is the latest minute's hum-band L90 against the background for the time of day. L90 is used because passing sounds hardly move it, and it is the figure the rest of the page uses. The strongest tone's height above the background at its own pitch is given beside it, but it isn't the headline, as a single narrow tone doesn't compare with the band.

**The trend chart** sets the hum-band level in each 15-minute block of the last week, running or not, against the background without the source. It shows 3 days by default. Day is 07:00 to 23:00 and night 23:00 to 07:00, as BS 4142 divides them, by the `timezone` in `config.php`. Each background is the median L90 of minutes logged as OFF in that part of the day, in the current mic period, without wind. Until there are at least 30 such minutes, it falls back to the stopped reference the logger compares each minute with, and the page says which was used. The rollup builds the week's blocks, and the page brings the latest ones up to the minute from the recent readings in `live.json`, by the same rule, each time it fetches the live reading. So the chart's right-hand edge is the latest minute, not the last rollup. The chart has no numbered axis, only bounding lines and a 10 dB scale bar, because the levels are relative and the gap between the lines is the point.

**Reference lines** can be switched on, at 5 and 10 dB above the background: BS 4142's benchmarks for adverse and significant adverse impact. They are labelled as a guide, as BS 4142 assesses A-weighted levels with tonal penalties. Everyday sounds such as a library or a motorway are deliberately not shown: their familiar figures are absolute dB(A), and these readings are relative and unweighted, so placing them would be invented. Revisit this only once `spl_offset_db` is measured, and even then with the weighting difference stated.

**A tone penalty** can be chosen beside them: none, +2 dB or +4 dB, BS 4142's subjective penalties for a just perceptible and a clearly perceptible tone (it also has +6 dB for highly perceptible, left out as the hum isn't expected to reach it). The penalty is added to the hum's level in blocks where the source was running against a background, drawn as a dashed line with a faint band down to the hum, so the rating level can be read against the reference lines. The averages, the latest gap and the pointer readout give the penalised figure too. Nothing decides the penalty from the data: whether a tone is perceptible is judged by listening, so the page leaves the choice to the reader.

**The hiss** gets its own line under the readout while it's pulsing, giving the rate. `hiss_label` in `site.json` names it.

**Headlines** say only what's known. A fault or a stale reading hides the figures and states that it says nothing about the source.

**Sound** is generated in the browser, from the tones present in a reading. Ratios between tones and background follow the measured levels. No harmonics are added, and playback can't reproduce real loudness. The background is a band-limited noise at the measured level, with synthesised birdsong added for scale: the birdsong is an illustration, not a measurement.

**Set `source_label`** in `site.json` to how the page should refer to the source, such as "the factory". Think about what that reveals, and whether you want to name anyone.

## Other sounds

Sustained rises in the wide band or hum band become events. They are only candidates: at this level a lorry, a yard machine and a plane look alike, so a person labels them. Clips are off by default.

## Privacy

Clips can capture voices. They're off by default, down-sampled, kept out of the web root, served only after login and deleted after `retention_days`. The public files only carry fields named in `clean_live()` and `build_history()`, so anything added to the logger's data stays private unless it's added there.

## Open questions

- Sources with no stops: is a reference recording from a similar quiet location good enough?
- The wind flag has never been tested against measured wind.
- `off_level_drop_db` was lowered from 3 to 2 dB in December 2026: at the development site a confirmed stop sat only about 2.3 dB under the usual level, so ON never cleared.
- `off_level_drop_db` and the tone thresholds may well need changing per site.
- Other mains frequencies and wider bands are configurable, but untested.
